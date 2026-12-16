<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\SchoolSetting;
use App\Models\User;
use App\Services\SubscriptionAiCreditService;
use App\Services\WhatsAppService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use RuntimeException;

class ParentContactValidationController extends Controller
{
    /**
     * Check Twilio configuration and school AI credit balance for WhatsApp suite.
     */
    public function status(Request $request, WhatsAppService $whatsApp, SubscriptionAiCreditService $creditService)
    {
        $schoolId = (int) Auth::user()->school_id;
        $school = SchoolSetting::find($schoolId);
        $summary = $creditService->getCreditSummary($schoolId, Auth::user());

        return response()->json([
            'twilio_configured' => $whatsApp->isConfigured(),
            'from_number' => config('services.twilio.from'),
            'whatsapp_enabled' => (bool) ($school?->whatsapp_enabled ?? false),
            'school_ai_credits' => $summary['remaining_credits'] ?? 0,
            'cost_per_test' => 1,
        ]);
    }

    /**
     * Format and save parent's validated phone and WhatsApp number (Free - 0 AI credits).
     */
    public function validatePhone(Request $request, int $parentId, WhatsAppService $whatsApp)
    {
        $parent = $this->parentForSchool($parentId);

        $validated = $request->validate([
            'phone' => 'nullable|string|max:30',
            'whatsapp_number' => 'nullable|string|max:30',
        ]);

        $rawNumber = $validated['whatsapp_number'] ?? $validated['phone'] ?? $parent->whatsapp_number ?? $parent->phone ?? '';

        try {
            $normalized = $whatsApp->formatPhone($rawNumber);
        } catch (RuntimeException $e) {
            return response()->json([
                'message' => 'Phone number is invalid. Use international format such as 08030000000 or +2348030000000.',
            ], 422);
        }

        if (! empty($validated['phone'])) {
            $parent->phone = $validated['phone'];
        }
        $parent->phone_normalized = $normalized;
        $parent->whatsapp_no = $normalized;
        $parent->whatsapp_number = $normalized;
        $parent->phone_validated_at = now();
        $parent->save();

        return response()->json([
            'message' => 'WhatsApp contact details saved successfully.',
            'parent' => $this->parentPayload($parent->fresh()),
        ]);
    }

    /**
     * Send Twilio WhatsApp verification code (consumes 1 school AI credit).
     */
    public function sendWhatsappCode(Request $request, int $parentId, WhatsAppService $whatsApp, SubscriptionAiCreditService $creditService)
    {
        $parent = $this->parentForSchool($parentId);
        $schoolId = (int) Auth::user()->school_id;
        $auth = Auth::user();

        $validated = $request->validate([
            'phone' => 'nullable|string|max:30',
        ]);

        $school = SchoolSetting::find($schoolId);
        if (! $school?->whatsapp_enabled) {
            return response()->json([
                'message' => 'WhatsApp messaging is not enabled for this school. Please enable it in School Settings.',
            ], 422);
        }

        if (! $whatsApp->isConfigured()) {
            return response()->json([
                'message' => 'Twilio WhatsApp service is not configured on the backend server. Please contact system support.',
            ], 422);
        }

        try {
            $normalized = $whatsApp->formatPhone($validated['phone'] ?? $parent->whatsapp_number ?? $parent->whatsapp_no ?? $parent->phone ?? '');
        } catch (RuntimeException $e) {
            return response()->json([
                'message' => 'WhatsApp number is invalid. Use international format such as 08030000000 or +2348030000000.',
            ], 422);
        }

        // Validate that school has sufficient AI credits (cost: 1 credit)
        try {
            $creditService->assertCreditsAvailable($schoolId, 'whatsapp_verification_test', 1, $auth);
        } catch (\Illuminate\Validation\ValidationException $ve) {
            return response()->json([
                'message' => 'Insufficient school AI credits to send WhatsApp verification. Please ask the Proprietor to top up AI credits.',
                'errors' => $ve->errors(),
            ], 422);
        }

        // Reserve 1 AI credit idempotently
        $ref = 'whatsapp-verify:' . $parentId . ':' . time() . ':' . Str::random(6);
        $creditService->reserveOrDeductCredits($schoolId, 'whatsapp_verification_test', 1, $ref, [
            'parent_id' => $parentId,
            'phone' => $normalized,
            'action' => 'verification_code',
        ], $auth);

        $code = (string) random_int(100000, 999999);
        $name = trim(($parent->firstname ?? '') . ' ' . ($parent->surname ?? '')) ?: 'Parent';
        $schoolName = $school->school_name ?? $school->name ?? 'your school';

        $sent = $whatsApp->sendToParent(
            $schoolId,
            $normalized,
            "*SchoolProfit WhatsApp Verification*\n\nHello {$name}, your verification code for {$schoolName} is *{$code}*. It expires in 10 minutes."
        );

        if (! $sent) {
            // Auto-refund AI credit on Twilio dispatch failure
            $creditService->refundCredits($ref, 'Twilio WhatsApp dispatch failed');

            return response()->json([
                'message' => 'Unable to dispatch WhatsApp code via Twilio. Ensure the recipient number is registered or sandbox joined.',
            ], 422);
        }

        // Confirm credit deduction on success
        $creditService->confirmCreditDeduction($ref);

        $numberChanged = $normalized !== ($parent->whatsapp_no ?: $parent->whatsapp_number);
        $parent->whatsapp_no = $normalized;
        $parent->whatsapp_number = $normalized;
        $parent->whatsapp_verification_code = $code;
        $parent->whatsapp_verification_expires_at = now()->addMinutes(10);

        if ($numberChanged) {
            $parent->whatsapp_verified_at = null;
        }

        $parent->save();

        $summary = $creditService->getCreditSummary($schoolId, $auth);

        return response()->json([
            'message' => 'WhatsApp verification code dispatched via Twilio (1 AI credit deducted).',
            'remaining_credits' => $summary['remaining_credits'] ?? 0,
            'parent' => $this->parentPayload($parent->fresh()),
        ]);
    }

    /**
     * Send official Twilio test WhatsApp message to parent (consumes 1 school AI credit).
     */
    public function testMessage(Request $request, int $parentId, WhatsAppService $whatsApp, SubscriptionAiCreditService $creditService)
    {
        $parent = $this->parentForSchool($parentId);
        $schoolId = (int) Auth::user()->school_id;
        $auth = Auth::user();

        $validated = $request->validate([
            'phone' => 'nullable|string|max:30',
            'message' => 'nullable|string|max:500',
        ]);

        $school = SchoolSetting::find($schoolId);
        if (! $school?->whatsapp_enabled) {
            return response()->json([
                'message' => 'WhatsApp messaging is not enabled for this school. Please enable it in School Settings.',
            ], 422);
        }

        if (! $whatsApp->isConfigured()) {
            return response()->json([
                'message' => 'Twilio WhatsApp service is not configured on the backend server.',
            ], 422);
        }

        try {
            $normalized = $whatsApp->formatPhone($validated['phone'] ?? $parent->whatsapp_number ?? $parent->whatsapp_no ?? $parent->phone ?? '');
        } catch (RuntimeException $e) {
            return response()->json([
                'message' => 'WhatsApp number is invalid. Use international format such as 08030000000 or +2348030000000.',
            ], 422);
        }

        // Check school AI credits
        try {
            $creditService->assertCreditsAvailable($schoolId, 'whatsapp_test_dispatch', 1, $auth);
        } catch (\Illuminate\Validation\ValidationException $ve) {
            return response()->json([
                'message' => 'Insufficient school AI credits to dispatch test WhatsApp. Please ask the Proprietor to top up AI credits.',
                'errors' => $ve->errors(),
            ], 422);
        }

        // Reserve 1 AI credit idempotently
        $ref = 'whatsapp-test:' . $parentId . ':' . time() . ':' . Str::random(6);
        $creditService->reserveOrDeductCredits($schoolId, 'whatsapp_test_dispatch', 1, $ref, [
            'parent_id' => $parentId,
            'phone' => $normalized,
            'action' => 'test_dispatch',
        ], $auth);

        $name = trim(($parent->firstname ?? '') . ' ' . ($parent->surname ?? '')) ?: 'Parent';
        $schoolName = $school->school_name ?? $school->name ?? 'your school';
        $body = ! empty($validated['message'])
            ? trim($validated['message'])
            : "*SchoolProfit WhatsApp Integration Test*\n\nHello {$name},\n\nThis is a verified communication test from *{$schoolName}*. Your official WhatsApp phone number is configured and active.";

        $sent = $whatsApp->sendToParent($schoolId, $normalized, $body);

        if (! $sent) {
            $creditService->refundCredits($ref, 'Twilio test message dispatch failed');

            return response()->json([
                'message' => 'Twilio dispatch failed. Please verify that Twilio credentials are valid and the recipient phone number is active.',
            ], 422);
        }

        $creditService->confirmCreditDeduction($ref);

        $parent->whatsapp_no = $normalized;
        $parent->whatsapp_number = $normalized;
        $parent->save();

        $summary = $creditService->getCreditSummary($schoolId, $auth);

        return response()->json([
            'message' => 'Test WhatsApp message sent successfully via Twilio (1 AI credit deducted).',
            'remaining_credits' => $summary['remaining_credits'] ?? 0,
            'parent' => $this->parentPayload($parent->fresh()),
        ]);
    }

    public function verifyWhatsappCode(Request $request, int $parentId)
    {
        $parent = $this->parentForSchool($parentId);

        $validated = $request->validate([
            'code' => 'required|string|min:4|max:10',
        ]);

        if (! $parent->whatsapp_verification_code || ! $parent->whatsapp_verification_expires_at) {
            return response()->json([
                'message' => 'No active WhatsApp verification code found. Send a new code first.',
            ], 422);
        }

        if (now()->greaterThan($parent->whatsapp_verification_expires_at)) {
            return response()->json([
                'message' => 'WhatsApp verification code has expired. Send a new code.',
            ], 422);
        }

        if (! hash_equals((string) $parent->whatsapp_verification_code, trim($validated['code']))) {
            return response()->json([
                'message' => 'Incorrect WhatsApp verification code.',
            ], 422);
        }

        $parent->whatsapp_verified_at = now();
        $parent->whatsapp_verification_code = null;
        $parent->whatsapp_verification_expires_at = null;
        $parent->save();

        return response()->json([
            'message' => 'WhatsApp number verified successfully.',
            'parent' => $this->parentPayload($parent->fresh()),
        ]);
    }

    private function parentForSchool(int $parentId): User
    {
        $auth = Auth::user();

        return User::where('id', $parentId)
            ->where('school_id', $auth->school_id)
            ->withRole('parent')
            ->firstOrFail();
    }

    private function parentPayload(User $parent): array
    {
        return [
            'id' => $parent->id,
            'firstname' => $parent->firstname,
            'surname' => $parent->surname,
            'email' => $parent->email,
            'phone' => $parent->phone,
            'phone_normalized' => $parent->phone_normalized,
            'phone_validated_at' => optional($parent->phone_validated_at)->toISOString(),
            'whatsapp_no' => $parent->whatsapp_no,
            'whatsapp_number' => $parent->whatsapp_number,
            'whatsapp_verified_at' => optional($parent->whatsapp_verified_at)->toISOString(),
            'whatsapp_verification_expires_at' => optional($parent->whatsapp_verification_expires_at)->toISOString(),
        ];
    }
}
