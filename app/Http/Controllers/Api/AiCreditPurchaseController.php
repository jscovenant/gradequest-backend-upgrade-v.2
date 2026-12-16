<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiCreditPurchase;
use App\Models\GradiosEduBillingPolicy;
use App\Models\SchoolStaffAiCreditAllocation;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\SubscriptionAiCreditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class AiCreditPurchaseController extends Controller
{
    public function __construct(private SubscriptionAiCreditService $credits)
    {
    }

    public function quote(Request $request): JsonResponse
    {
        $user = $request->user();
        $rawRole = strtolower(str_replace([' ', '-'], '_', trim((string) ($user?->role ?? ''))));
        $normRole = \App\Models\User::normalizeRole($user?->role);

        $adminRoles = [
            'admin', 'owner', 'proprietor', 'school_owner', 'school_admin',
            'principal', 'headteacher', 'head_teacher', 'headmaster', 'headmistress',
            'super_admin', 'superadmin', 'platform_staff'
        ];

        $purchaseRoles = [
            'admin', 'owner', 'proprietor', 'school_owner', 'school_admin',
            'principal', 'headteacher', 'head_teacher', 'headmaster', 'headmistress',
            'teacher', 'class_teacher', 'subject_teacher', 'staff',
            'bursar', 'accountant',
            'super_admin', 'superadmin', 'platform_staff'
        ];

        $isAdmin = in_array($rawRole, $adminRoles, true)
            || in_array($normRole, ['proprietor', 'principal', 'super_admin'], true);
        $canPurchase = in_array($rawRole, $purchaseRoles, true)
            || in_array($normRole, ['proprietor', 'principal', 'bursar', 'teacher', 'class_teacher', 'subject_teacher', 'super_admin'], true);

        $quantity = max(1, (int) $request->query('quantity', 1));
        $unitPrice = $this->unitPrice();
        $walletBalance = $isAdmin ? (float) (Wallet::where('user_id', $user->id)->value('balance') ?? 0) : null;

        return response()->json([
            'unit_price' => $unitPrice,
            'quantity' => $quantity,
            'total_amount' => round($quantity * $unitPrice, 2),
            'currency' => 'NGN',
            'can_purchase' => $canPurchase,
            'can_use_wallet' => $isAdmin,
            'wallet_balance' => $walletBalance,
            'user_role' => $user?->role,
        ]);
    }

    public function buyWithWallet(Request $request): JsonResponse
    {
        $user = $request->user();
        $rawRole = strtolower(str_replace([' ', '-'], '_', trim((string) ($user?->role ?? ''))));
        $normRole = \App\Models\User::normalizeRole($user?->role);

        $adminRoles = [
            'admin', 'owner', 'proprietor', 'school_owner', 'school_admin',
            'principal', 'headteacher', 'head_teacher', 'headmaster', 'headmistress',
            'super_admin', 'superadmin', 'platform_staff'
        ];

        $isAdmin = in_array($rawRole, $adminRoles, true)
            || in_array($normRole, ['proprietor', 'principal', 'super_admin'], true);

        abort_unless(
            $isAdmin,
            403,
            'Only school proprietors and administrators can purchase AI credits using the school wallet.'
        );

        $data = $request->validate(['quantity' => 'required|integer|min:1|max:1000000']);
        $quantity = (int) $data['quantity'];
        $unitPrice = $this->unitPrice();
        $amount = round($quantity * $unitPrice, 2);

        $purchase = DB::transaction(function () use ($user, $quantity, $unitPrice, $amount) {
            $wallet = Wallet::where('user_id', $user->id)->lockForUpdate()->first();
            abort_if(! $wallet || (float) $wallet->balance < $amount, 422, 'Insufficient school wallet balance.');

            $wallet->decrement('balance', $amount);
            $reference = 'AI-WALLET-' . strtoupper(Str::random(12));

            $purchase = AiCreditPurchase::create([
                'school_id' => $user->school_id,
                'user_id' => $user->id,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'amount' => $amount,
                'payment_method' => 'wallet',
                'status' => 'successful',
                'reference' => $reference,
                'paid_at' => now(),
            ]);

            WalletTransaction::create([
                'user_id' => $user->id,
                'school_id' => $user->school_id,
                'type' => 'debit',
                'amount' => $amount,
                'description' => "Purchased {$quantity} AI credits",
                'reference_id' => $reference,
            ]);

            $usage = $this->credits->addPurchasedCredits((int) $user->school_id, $quantity, 'ai-purchase:' . $reference);
            $purchase->update(['subscription_ai_usage_id' => $usage->id]);

            return $purchase->fresh();
        });

        return response()->json([
            'message' => "{$quantity} AI credits purchased successfully from school wallet.",
            'purchase' => $purchase,
            'credits' => $this->credits->getCreditSummary((int) $user->school_id, $user),
        ]);
    }

    public function initializeOnline(Request $request): JsonResponse
    {
        $this->assertCanPurchaseCredits($request);
        $data = $request->validate(['quantity' => 'required|integer|min:1|max:1000000']);
        $user = $request->user();
        $quantity = (int) $data['quantity'];
        $unitPrice = $this->unitPrice();
        $amount = round($quantity * $unitPrice, 2);

        abort_if($amount < 100, 422, 'Paystack requires a minimum payment of ₦100. Increase the credit quantity or use your wallet.');

        $reference = 'AI-ONLINE-' . strtoupper(Str::random(14));
        $purchase = AiCreditPurchase::create([
            'school_id' => $user->school_id,
            'user_id' => $user->id,
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'amount' => $amount,
            'payment_method' => 'paystack',
            'status' => 'pending',
            'reference' => $reference,
        ]);

        $response = Http::withToken(config('services.paystack.secret'))->acceptJson()
            ->post('https://api.paystack.co/transaction/initialize', [
                'email' => $user->email,
                'amount' => (int) round($amount * 100),
                'reference' => $reference,
                'callback_url' => $this->callbackUrl($request, $reference),
                'metadata' => [
                    'purpose' => 'ai_credit_purchase',
                    'purchase_id' => $purchase->id,
                    'user_id' => $user->id,
                    'user_role' => $user->role,
                ],
            ]);

        if ($response->failed() || ! $response->json('status')) {
            $purchase->update(['status' => 'failed', 'metadata' => $response->json()]);
            return response()->json(['message' => 'Unable to initialize Paystack payment.'], 502);
        }

        return response()->json([
            'authorization_url' => $response->json('data.authorization_url'),
            'reference' => $reference,
            'purchase' => $purchase,
        ]);
    }

    public function verifyOnline(Request $request, string $reference): JsonResponse
    {
        $this->assertCanPurchaseCredits($request);
        $user = $request->user();
        $purchase = AiCreditPurchase::where('reference', $reference)
            ->where('user_id', $user->id)
            ->firstOrFail();

        $this->verifyAndGrant($purchase);

        return response()->json([
            'message' => "{$purchase->quantity} AI credits purchased successfully.",
            'credits' => $this->credits->getCreditSummary((int) $user->school_id, $user),
        ]);
    }

    public function handleVerifiedWebhook(string $reference): void
    {
        $purchase = AiCreditPurchase::where('reference', $reference)->firstOrFail();
        $this->verifyAndGrant($purchase);
    }

    private function verifyAndGrant(AiCreditPurchase $purchase): void
    {
        if ($purchase->status === 'successful') {
            return;
        }

        $response = Http::withToken(config('services.paystack.secret'))->acceptJson()
            ->get('https://api.paystack.co/transaction/verify/' . urlencode($purchase->reference));
        $data = $response->json('data', []);
        $amountPaid = ((int) ($data['amount'] ?? 0)) / 100;

        abort_unless($response->ok() && $response->json('status') && ($data['status'] ?? null) === 'success', 422, 'Payment has not been completed.');
        abort_unless(abs($amountPaid - (float) $purchase->amount) < 0.01, 422, 'Paid amount does not match the AI credit purchase.');

        DB::transaction(function () use ($purchase, $data) {
            $locked = AiCreditPurchase::lockForUpdate()->findOrFail($purchase->id);
            if ($locked->status === 'successful') {
                return;
            }

            $usage = $this->credits->addPurchasedCredits((int) $locked->school_id, (int) $locked->quantity, 'ai-purchase:' . $locked->reference);
            $locked->update([
                'status' => 'successful',
                'paid_at' => now(),
                'subscription_ai_usage_id' => $usage->id,
                'metadata' => $data,
            ]);

            // If buyer is teacher or non-admin staff, credit directly to their personal quota
            $buyer = \App\Models\User::find($locked->user_id);
            if ($buyer && ! in_array(strtolower((string) ($buyer->role ?? '')), ['admin', 'owner', 'proprietor', 'super-admin', 'principal', 'headteacher', 'head_teacher'], true)) {
                $this->credits->addPersonalPurchasedCredits(
                    (int) $locked->school_id,
                    (int) $locked->user_id,
                    (int) $locked->quantity,
                    'ai-personal-purchase:' . $locked->reference
                );
            }
        });
    }

    private function callbackUrl(Request $request, string $reference): string
    {
        $origin = trim((string) $request->headers->get('origin'));
        $referer = trim((string) $request->headers->get('referer'));

        $baseUrl = $origin !== ''
            ? $origin
            : ($referer !== '' ? preg_replace('#/[^/]*$#', '', $referer) : '');

        if ($baseUrl === '') {
            $baseUrl = (string) (config('app.frontend_url') ?: config('app.url'));
        }

        return rtrim($baseUrl, '/') . '/settings/ai-credits?reference=' . urlencode($reference);
    }

    private function unitPrice(): float
    {
        return (float) (GradiosEduBillingPolicy::query()->value('ai_credit_unit_price') ?? 25);
    }

    private function assertCanPurchaseCredits(Request $request): void
    {
        $role = strtolower((string) ($request->user()?->role ?? ''));
        $normRole = \App\Models\User::normalizeRole($role);

        // School Operators cannot purchase AI credits
        abort_if(
            in_array($normRole, ['operator', 'school_operator'], true) || in_array($role, ['operator', 'school_operator'], true),
            403,
            'School Operators are not authorized to purchase AI credits. Please contact the Proprietor.'
        );

        abort_unless(
            in_array($role, ['admin', 'owner', 'proprietor', 'super-admin', 'principal', 'headteacher', 'head_teacher', 'teacher', 'class_teacher', 'subject_teacher', 'staff', 'bursar', 'accountant'], true)
            || in_array($normRole, ['proprietor', 'principal', 'bursar', 'teacher', 'class_teacher', 'subject_teacher', 'super_admin'], true),
            403,
            'Unauthorized to purchase AI credits.'
        );
    }
}
