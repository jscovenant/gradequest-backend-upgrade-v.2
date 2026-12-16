<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\AcademicSession;
use App\Models\GradiosEduInvoicePayment;
use App\Models\SchoolSetting;
use App\Models\StudentClass;
use App\Models\Term;
use App\Models\User;
use App\Services\SchoolBillingService;
use App\Services\WemaAlatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class StudentClearanceController extends Controller
{
    public function __construct(private readonly SchoolBillingService $billing)
    {
    }

    private function authorizeWalletClearanceAccess(Request $request): void
    {
        $user = $request->user();
        abort_unless(
            $user && $user->canPayStudentPlatformFeeViaWallet(),
            403,
            'Only School Proprietors, Admins, or authorized School Operators can pay or view student platform fee clearance.'
        );
    }

    private function authorizeOnlineClearanceAccess(Request $request): void
    {
        $user = $request->user();
        abort_unless(
            $user && $user->isBillingProprietor(),
            403,
            'School operators can only pay student platform fees using the school wallet. Please use School Wallet or ask the School Proprietor / Admin for online payments.'
        );
    }

    public function summary(Request $request): JsonResponse
    {
        $this->authorizeWalletClearanceAccess($request);
        $schoolId = (int) $request->user()->school_id;
        $sessionId = $request->query('session_id') ? (int) $request->query('session_id') : null;
        $termId = $request->query('term_id') ? (int) $request->query('term_id') : null;

        $summary = $this->billing->clearanceSummary($schoolId, $sessionId, $termId);

        return response()->json($summary);
    }

    public function studentsList(Request $request): JsonResponse
    {
        $this->authorizeWalletClearanceAccess($request);
        $schoolId = (int) $request->user()->school_id;
        $sessionId = $request->query('session_id') ? (int) $request->query('session_id') : null;
        $termId = $request->query('term_id') ? (int) $request->query('term_id') : null;
        $classId = $request->query('class_id') ? (int) $request->query('class_id') : null;
        $search = $request->query('search') ? trim((string) $request->query('search')) : null;
        $statusFilter = $request->query('status') ? trim((string) $request->query('status')) : 'all';
        $page = max(1, (int) $request->query('page', 1));
        $perPage = min(200, max(10, (int) $request->query('per_page', 50)));

        $data = $this->billing->studentClearanceRoster(
            $schoolId,
            $sessionId,
            $termId,
            $classId,
            $search,
            $statusFilter,
            $page,
            $perPage
        );

        return response()->json($data);
    }

    public function unpaidStudentIds(Request $request): JsonResponse
    {
        $this->authorizeWalletClearanceAccess($request);
        $schoolId = (int) $request->user()->school_id;
        [$currentSession, $currentTerm] = $this->billing->currentPeriod($schoolId);
        $sessionId = (int) ($request->query('session_id') ?: $currentSession?->id);
        $termId = (int) ($request->query('term_id') ?: $currentTerm?->id);
        $limit = $request->query('limit') ? (int) $request->query('limit') : null;

        $ids = $this->billing->unpaidStudentIdsForPeriod($schoolId, $sessionId, $termId, $limit);

        return response()->json([
            'success' => true,
            'student_ids' => $ids,
            'count' => count($ids),
        ]);
    }

    public function clearMinQuota(Request $request): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Automated quota selection is no longer supported. Please select students manually or clear the entire school.',
        ], 422);
    }

    public function clearSelected(Request $request): JsonResponse
    {
        $this->authorizeWalletClearanceAccess($request);
        $validated = $request->validate([
            'student_ids'     => 'required|array|min:1',
            'student_ids.*'   => 'required|integer',
            'session_id'      => 'required|integer',
            'term_id'         => 'nullable|integer',
            'is_full_session' => 'nullable|boolean',
        ]);

        $schoolId = (int) $request->user()->school_id;
        $actorId = (int) $request->user()->id;

        try {
            $result = $this->billing->clearSelectedStudentsFromWallet(
                $schoolId,
                $validated['student_ids'],
                (int) $validated['session_id'],
                isset($validated['term_id']) ? (int) $validated['term_id'] : null,
                (bool) ($validated['is_full_session'] ?? false),
                $actorId
            );

            return response()->json($result);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function clearStudent(Request $request): JsonResponse
    {
        $this->authorizeWalletClearanceAccess($request);
        $validated = $request->validate([
            'student_id' => 'required|integer',
            'session_id' => 'required|integer',
            'term_id'    => 'required|integer',
        ]);

        $schoolId = (int) $request->user()->school_id;
        $actorId = (int) $request->user()->id;

        try {
            $result = $this->billing->clearStudentFromWallet(
                $schoolId,
                (int) $validated['student_id'],
                (int) $validated['session_id'],
                (int) $validated['term_id'],
                $actorId
            );

            return response()->json($result);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function clearClass(Request $request): JsonResponse
    {
        $this->authorizeWalletClearanceAccess($request);
        $validated = $request->validate([
            'class_id'   => 'required|integer',
            'session_id' => 'required|integer',
            'term_id'    => 'required|integer',
        ]);

        $schoolId = (int) $request->user()->school_id;
        $actorId = (int) $request->user()->id;

        try {
            $result = $this->billing->clearClassFromWallet(
                $schoolId,
                (int) $validated['class_id'],
                (int) $validated['session_id'],
                (int) $validated['term_id'],
                $actorId
            );

            return response()->json($result);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function clearSchoolTerm(Request $request): JsonResponse
    {
        $this->authorizeWalletClearanceAccess($request);
        $validated = $request->validate([
            'session_id' => 'required|integer',
            'term_id'    => 'required|integer',
        ]);

        $schoolId = (int) $request->user()->school_id;
        $actorId = (int) $request->user()->id;

        try {
            $result = $this->billing->clearSchoolTermFromWallet(
                $schoolId,
                (int) $validated['session_id'],
                (int) $validated['term_id'],
                $actorId
            );

            return response()->json($result);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function clearSchoolSession(Request $request): JsonResponse
    {
        $this->authorizeWalletClearanceAccess($request);
        $validated = $request->validate([
            'session_id' => 'required|integer',
        ]);

        $schoolId = (int) $request->user()->school_id;
        $actorId = (int) $request->user()->id;

        try {
            $result = $this->billing->clearSchoolSessionFromWallet(
                $schoolId,
                (int) $validated['session_id'],
                $actorId
            );

            return response()->json($result);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Initiate Paystack checkout for single, selected, term, or full session student clearances.
     */
    public function initiatePaystackClearance(Request $request): JsonResponse
    {
        $this->authorizeOnlineClearanceAccess($request);
        $validated = $request->validate([
            'type'            => 'required|in:selected,single,term,session,all',
            'session_id'      => 'required|integer',
            'term_id'         => 'nullable|integer',
            'student_ids'     => 'nullable|array',
            'student_ids.*'   => 'integer',
            'is_full_session' => 'nullable|boolean',
            'callback_url'    => 'nullable|string',
        ]);

        $schoolId = (int) $request->user()->school_id;
        $actorId = (int) $request->user()->id;
        $user = $request->user();
        $isFullSession = (bool) ($validated['is_full_session'] ?? ($validated['type'] === 'session'));
        $sessionId = (int) $validated['session_id'];
        $termId = isset($validated['term_id']) ? (int) $validated['term_id'] : null;

        try {
            $feePerStudent = (float) $this->billing->pricePerStudentForSchool($schoolId);
            $session = AcademicSession::where('school_id', $schoolId)->findOrFail($sessionId);
            $terms = Term::where('school_id', $schoolId)->whereNull('archived_at')->orderBy('id')->get();

            if ($validated['type'] === 'selected' || $validated['type'] === 'single') {
                $rawIds = array_values(array_unique(array_filter(array_map('intval', $validated['student_ids'] ?? []))));
                if (empty($rawIds)) {
                    return response()->json(['success' => false, 'message' => 'No students selected for clearance.'], 422);
                }

                $students = User::where('school_id', $schoolId)
                    ->whereIn('id', $rawIds)
                    ->whereRaw('LOWER(role) = ?', ['student'])
                    ->where('status', 1)
                    ->get();
            } else {
                $students = User::where('school_id', $schoolId)
                    ->whereRaw('LOWER(role) = ?', ['student'])
                    ->where('status', 1)
                    ->get();
            }

            if ($students->isEmpty()) {
                return response()->json(['success' => false, 'message' => 'No active students found.'], 422);
            }

            // Validate 70% minimum population coverage
            $coverageCheck = $this->billing->validateMinimumCoverageForClearance(
                $schoolId,
                $students->pluck('id')->all(),
                $sessionId,
                $termId
            );
            if (!$coverageCheck['allowed']) {
                return response()->json([
                    'success' => false,
                    'minimum_coverage_unmet' => true,
                    'message' => $coverageCheck['message'],
                    'data' => $coverageCheck,
                ], 422);
            }

            $unpaidSlots = [];
            $currentSlotsCount = 0;
            $arrearsSlotsCount = 0;

            if (!$termId && !$isFullSession) {
                [$currSess, $currTerm] = $this->billing->currentPeriod($schoolId);
                $termId = (int) $currTerm?->id;
            }

            $targetTerms = [];
            if ($isFullSession) {
                $targetTerms = $terms;
            } else {
                $targetTerm = $terms->firstWhere('id', $termId) ?? Term::where('school_id', $schoolId)->findOrFail($termId);
                $targetTerms = collect([$targetTerm]);
            }

            foreach ($students as $student) {
                // 1. Auto-waive zero-activity past periods
                $this->billing->autoWaiveZeroActivityPastEntitlements($schoolId, (int) $student->id, (int) $sessionId, $termId ? (int) $termId : 0);

                // 2. Ensure current period entitlement(s)
                foreach ($targetTerms as $t) {
                    $this->billing->ensureEntitlement($schoolId, (int) $student->id, $sessionId, (int) $t->id);
                }

                // 3. Find only eligible unpaid entitlements:
                // If full session: all terms in this session (and past sessions)
                // If single term: ONLY this term (and strictly past terms/sessions: session < sessionId OR (session == sessionId AND term < termId))
                $studentUnpaidQuery = \App\Models\StudentBillingEntitlement::query()
                    ->where('school_id', $schoolId)
                    ->where('student_id', $student->id)
                    ->whereNotIn('status', ['paid', 'override']);

                if ($isFullSession) {
                    $studentUnpaidQuery->where(function ($q) use ($sessionId) {
                        $q->where('session_id', $sessionId)
                          ->orWhere('session_id', '<', $sessionId);
                    });
                } else {
                    $studentUnpaidQuery->where(function ($q) use ($sessionId, $termId) {
                        $q->where(function ($sub) use ($sessionId, $termId) {
                            $sub->where('session_id', $sessionId)
                                ->where('term_id', $termId);
                        })->orWhere(function ($sub) use ($sessionId, $termId) {
                            $sub->where('session_id', '<', $sessionId)
                                ->orWhere(function ($sub2) use ($sessionId, $termId) {
                                    $sub2->where('session_id', $sessionId)
                                         ->where('term_id', '<', $termId);
                                });
                        });
                    });
                }

                $studentUnpaid = $studentUnpaidQuery->get();

                foreach ($studentUnpaid as $ent) {
                    $isCurrent = ((int)$ent->session_id === (int)$sessionId && ($termId ? (int)$ent->term_id === (int)$termId : true));
                    if ($isCurrent) {
                        $currentSlotsCount++;
                    } else {
                        $arrearsSlotsCount++;
                    }

                    $unpaidSlots[] = [
                        'student_id' => $student->id,
                        'entitlement_id' => $ent->id,
                        'session_id' => $ent->session_id,
                        'term_id' => $ent->term_id,
                        'is_current' => $isCurrent,
                    ];
                }
            }

            $slotCount = count($unpaidSlots);
            if ($slotCount === 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'All specified students are already cleared.',
                    'already_cleared' => true,
                ], 422);
            }

            $totalFee = $slotCount * $feePerStudent;
            $studentIdsToClear = $students->pluck('id')->values()->all();

            // Ensure invoice exists for foreign key
            if ($isFullSession) {
                $invoice = $this->billing->generateSessionInvoice($schoolId, $sessionId, $actorId);
            } else {
                $invoice = $this->billing->generateOfflineInvoice($schoolId, $sessionId, $termId, $actorId);
            }

            $reference = 'SP_CLR_' . strtoupper(Str::random(14));

            $rawCallback = !empty($validated['callback_url']) ? trim($validated['callback_url']) : null;

            if ($rawCallback) {
                // Attach reference cleanly without duplicating path components like /billing
                $separator = str_contains($rawCallback, '?') ? '&' : '?';
                $callbackUrl = $rawCallback . $separator . 'reference=' . urlencode($reference);
            } else {
                $origin = $request->header('origin')
                    ?: ($request->header('referer') ? rtrim(parse_url($request->header('referer'), PHP_URL_SCHEME) . '://' . parse_url($request->header('referer'), PHP_URL_HOST), '/') : null)
                    ?: rtrim((string) (config('app.frontend_url') ?: 'https://schoolprofit.ng'), '/');

                // Strip any existing /billing or trailing slash to prevent /billing/billing
                $origin = preg_replace('#/billing/?$#i', '', rtrim($origin, '/'));
                $callbackUrl = $origin . '/billing?reference=' . urlencode($reference);
            }

            $paystackSecret = trim((string) config('services.paystack.secret'));
            if (empty($paystackSecret)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Paystack secret key is not configured on the server.',
                ], 422);
            }

            $clientPlatform = $request->header('x-client-platform')
                ?: ($rawCallback && (str_contains($rawCallback, 'mobile') || str_contains($rawCallback, 'schoolprofit://')) ? 'mobile' : 'web');

            $metadata = [
                'source' => 'student_clearance_paystack',
                'school_id' => $schoolId,
                'user_id' => $actorId,
                'type' => $validated['type'],
                'student_ids' => $studentIdsToClear,
                'session_id' => $sessionId,
                'term_id' => $termId,
                'is_full_session' => $isFullSession,
                'slot_count' => $slotCount,
                'current_slots_count' => $currentSlotsCount,
                'arrears_slots_count' => $arrearsSlotsCount,
                'fee_per_student' => $feePerStudent,
                'total_fee' => $totalFee,
                'client_platform' => $clientPlatform,
            ];

            $response = Http::withToken($paystackSecret)
                ->timeout(25)
                ->post('https://api.paystack.co/transaction/initialize', [
                    'reference' => $reference,
                    'email' => $user->email ?: 'school@schoolprofit.ng',
                    'amount' => (int) round($totalFee * 100), // in kobo
                    'callback_url' => $callbackUrl,
                    'metadata' => $metadata,
                ]);

            if (!$response->successful() || !$response->json('status')) {
                Log::error('Paystack clearance initialize error', [
                    'status' => $response->status(),
                    'body' => $response->json(),
                ]);
                return response()->json([
                    'success' => false,
                    'message' => $response->json('message') ?: 'Unable to initialize Paystack checkout.',
                ], 422);
            }

            $data = $response->json('data') ?: [];

            GradiosEduInvoicePayment::create([
                'school_id' => $schoolId,
                'invoice_id' => $invoice->id,
                'user_id' => $actorId,
                'reference' => $reference,
                'amount' => $totalFee,
                'status' => 'pending',
                'channel' => 'paystack',
                'paystack_response' => array_merge($metadata, $data),
            ]);

            return response()->json([
                'success' => true,
                'authorization_url' => $data['authorization_url'] ?? null,
                'access_code' => $data['access_code'] ?? null,
                'reference' => $reference,
                'total_fee' => $totalFee,
                'slot_count' => $slotCount,
                'current_slots_count' => $currentSlotsCount,
                'arrears_slots_count' => $arrearsSlotsCount,
                'student_count' => count($studentIdsToClear),
            ]);
        } catch (\Throwable $e) {
            Log::error('initiatePaystackClearance error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Verify Paystack clearance transaction upon callback return.
     */
    public function verifyPaystackClearance(Request $request, string $reference): JsonResponse
    {
        $this->authorizeOnlineClearanceAccess($request);
        $schoolId = (int) $request->user()->school_id;
        $actorId = (int) $request->user()->id;
        $school = SchoolSetting::find($schoolId);

        $payment = GradiosEduInvoicePayment::where('reference', $reference)
            ->where('school_id', $schoolId)
            ->first();

        if ($payment && $payment->status === 'successful') {
            $meta = is_array($payment->paystack_response) ? $payment->paystack_response : [];
            $metaData = $meta['metadata'] ?? $meta;
            $studentIds = (array) ($metaData['student_ids'] ?? []);
            $students = User::where('school_id', $schoolId)
                ->whereIn('id', $studentIds)
                ->get(['id', 'firstname', 'surname', 'reg_no']);

            return response()->json([
                'success' => true,
                'already_verified' => true,
                'message' => 'Payment has already been verified and student clearance applied.',
                'cleared_students_count' => count($studentIds),
                'cleared_slots' => (int) ($metaData['slot_count'] ?? count($studentIds)),
                'total_fee' => (float) $payment->amount,
                'payment' => [
                    'id' => $payment->id,
                    'reference' => $payment->reference,
                    'amount' => (float) $payment->amount,
                    'status' => 'successful',
                    'channel' => $payment->channel ?? 'paystack',
                    'paid_at' => $payment->paid_at ? $payment->paid_at->toIso8601String() : ($payment->updated_at?->toIso8601String() ?? now()->toIso8601String()),
                    'school_id' => $schoolId,
                    'school_name' => $school?->school_name ?? $school?->name ?? 'School',
                    'cleared_students_count' => count($studentIds),
                    'students' => $students,
                ],
            ]);
        }

        $paystackSecret = trim((string) config('services.paystack.secret'));
        if (empty($paystackSecret)) {
            return response()->json(['success' => false, 'message' => 'Paystack secret is not configured.'], 422);
        }

        try {
            $response = Http::withToken($paystackSecret)
                ->timeout(25)
                ->get("https://api.paystack.co/transaction/verify/{$reference}");

            if (!$response->successful() || !$response->json('status')) {
                return response()->json([
                    'success' => false,
                    'message' => $response->json('message') ?: 'Verification lookup failed on Paystack.',
                ], 422);
            }

            $data = $response->json('data') ?: [];
            $status = $data['status'] ?? 'abandoned';

            if ($status !== 'success') {
                return response()->json([
                    'success' => false,
                    'message' => "Payment status is {$status}. Clearance not applied.",
                    'status' => $status,
                ], 422);
            }

            $metadata = $data['metadata'] ?? [];
            $metaSchoolId = (int) ($metadata['school_id'] ?? 0);

            // Enforce tenant isolation
            if ($metaSchoolId && $metaSchoolId !== $schoolId) {
                return response()->json(['success' => false, 'message' => 'School tenant mismatch.'], 403);
            }

            $type = (string) ($metadata['type'] ?? 'selected');
            $studentIds = (array) ($metadata['student_ids'] ?? []);
            $sessionId = (int) ($metadata['session_id'] ?? 0);
            $termId = isset($metadata['term_id']) ? (int) $metadata['term_id'] : null;
            $isFullSession = (bool) ($metadata['is_full_session'] ?? false);

            $result = $this->billing->applyOnlineClearance(
                $schoolId,
                $type,
                $studentIds,
                $sessionId,
                $termId,
                $isFullSession,
                $reference,
                'paystack',
                $actorId,
                $data
            );

            if ($payment) {
                $payment->update([
                    'status' => 'successful',
                    'channel' => $data['channel'] ?? 'paystack',
                    'card_type' => $data['authorization']['card_type'] ?? null,
                    'last4' => $data['authorization']['last4'] ?? null,
                    'paystack_id' => $data['id'] ?? null,
                    'paystack_response' => $data,
                    'paid_at' => now(),
                ]);
            }

            $students = $result['cleared_students'] ?? User::where('school_id', $schoolId)->whereIn('id', $studentIds)->get(['id', 'firstname', 'surname', 'reg_no']);

            return response()->json([
                'success' => true,
                'message' => $result['message'] ?? 'Payment verified successfully and clearance applied.',
                'cleared_students_count' => $result['cleared_students_count'] ?? count($studentIds),
                'cleared_slots' => $result['cleared_slots'] ?? 0,
                'total_fee' => (float) ($result['total_fee'] ?? $payment?->amount ?? 0),
                'payment' => [
                    'id' => $payment?->id,
                    'reference' => $reference,
                    'amount' => (float) ($result['total_fee'] ?? $payment?->amount ?? 0),
                    'status' => 'successful',
                    'channel' => $data['channel'] ?? 'paystack',
                    'paid_at' => now()->toIso8601String(),
                    'school_id' => $schoolId,
                    'school_name' => $school?->school_name ?? $school?->name ?? 'School',
                    'cleared_students_count' => $result['cleared_students_count'] ?? count($studentIds),
                    'students' => $students,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('verifyPaystackClearance error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function initiateOnlineClearance(Request $request): JsonResponse
    {
        $this->authorizeOnlineClearanceAccess($request);
        $validated = $request->validate([
            'type'            => 'required|in:selected,single,term,session,all',
            'session_id'      => 'required|integer',
            'term_id'         => 'nullable|integer',
            'student_ids'     => 'nullable|array',
            'student_ids.*'   => 'integer',
            'is_full_session' => 'nullable|boolean',
        ]);

        $schoolId = (int) $request->user()->school_id;
        $actorId = (int) $request->user()->id;
        $user = $request->user();
        $isFullSession = (bool) ($validated['is_full_session'] ?? ($validated['type'] === 'session'));
        $sessionId = (int) $validated['session_id'];
        $termId = isset($validated['term_id']) ? (int) $validated['term_id'] : null;

        try {
            $feePerStudent = (float) $this->billing->pricePerStudentForSchool($schoolId);
            $session = AcademicSession::where('school_id', $schoolId)->findOrFail($sessionId);
            $terms = Term::where('school_id', $schoolId)->whereNull('archived_at')->orderBy('id')->get();

            if ($validated['type'] === 'selected' || $validated['type'] === 'single') {
                $rawIds = array_values(array_unique(array_filter(array_map('intval', $validated['student_ids'] ?? []))));
                if (empty($rawIds)) {
                    return response()->json(['success' => false, 'message' => 'No students selected for clearance.'], 422);
                }

                $students = User::where('school_id', $schoolId)
                    ->whereIn('id', $rawIds)
                    ->whereRaw('LOWER(role) = ?', ['student'])
                    ->where('status', 1)
                    ->get();
            } else {
                $students = User::where('school_id', $schoolId)
                    ->whereRaw('LOWER(role) = ?', ['student'])
                    ->where('status', 1)
                    ->get();
            }

            if ($students->isEmpty()) {
                return response()->json(['success' => false, 'message' => 'No active students found.'], 422);
            }

            // Validate 70% minimum population coverage
            $coverageCheck = $this->billing->validateMinimumCoverageForClearance(
                $schoolId,
                $students->pluck('id')->all(),
                $sessionId,
                $termId
            );
            if (!$coverageCheck['allowed']) {
                return response()->json([
                    'success' => false,
                    'minimum_coverage_unmet' => true,
                    'message' => $coverageCheck['message'],
                    'data' => $coverageCheck,
                ], 422);
            }

            $unpaidSlots = [];
            $currentSlotsCount = 0;
            $arrearsSlotsCount = 0;

            if (!$termId && !$isFullSession) {
                [$currSess, $currTerm] = $this->billing->currentPeriod($schoolId);
                $termId = (int) $currTerm?->id;
            }

            $targetTerms = [];
            if ($isFullSession) {
                $targetTerms = $terms;
            } else {
                $targetTerm = $terms->firstWhere('id', $termId) ?? Term::where('school_id', $schoolId)->findOrFail($termId);
                $targetTerms = collect([$targetTerm]);
            }

            foreach ($students as $student) {
                // 1. Auto-waive zero-activity past periods
                $this->billing->autoWaiveZeroActivityPastEntitlements($schoolId, (int) $student->id, (int) $sessionId, $termId ? (int) $termId : 0);

                // 2. Ensure current period entitlement(s)
                foreach ($targetTerms as $t) {
                    $this->billing->ensureEntitlement($schoolId, (int) $student->id, $sessionId, (int) $t->id);
                }

                // 3. Find only eligible unpaid entitlements:
                // If full session: all terms in this session (and past sessions)
                // If single term: ONLY this term (and strictly past terms/sessions: session < sessionId OR (session == sessionId AND term < termId))
                $studentUnpaidQuery = \App\Models\StudentBillingEntitlement::query()
                    ->where('school_id', $schoolId)
                    ->where('student_id', $student->id)
                    ->whereNotIn('status', ['paid', 'override']);

                if ($isFullSession) {
                    $studentUnpaidQuery->where(function ($q) use ($sessionId) {
                        $q->where('session_id', $sessionId)
                          ->orWhere('session_id', '<', $sessionId);
                    });
                } else {
                    $studentUnpaidQuery->where(function ($q) use ($sessionId, $termId) {
                        $q->where(function ($sub) use ($sessionId, $termId) {
                            $sub->where('session_id', $sessionId)
                                ->where('term_id', $termId);
                        })->orWhere(function ($sub) use ($sessionId, $termId) {
                            $sub->where('session_id', '<', $sessionId)
                                ->orWhere(function ($sub2) use ($sessionId, $termId) {
                                    $sub2->where('session_id', $sessionId)
                                         ->where('term_id', '<', $termId);
                                });
                        });
                    });
                }

                $studentUnpaid = $studentUnpaidQuery->get();

                foreach ($studentUnpaid as $ent) {
                    $isCurrent = ((int)$ent->session_id === (int)$sessionId && ($termId ? (int)$ent->term_id === (int)$termId : true));
                    if ($isCurrent) {
                        $currentSlotsCount++;
                    } else {
                        $arrearsSlotsCount++;
                    }

                    $unpaidSlots[] = [
                        'student_id' => $student->id,
                        'entitlement_id' => $ent->id,
                        'session_id' => $ent->session_id,
                        'term_id' => $ent->term_id,
                        'is_current' => $isCurrent,
                    ];
                }
            }

            $slotCount = count($unpaidSlots);
            if ($slotCount === 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'All specified students are already cleared.',
                    'already_cleared' => true,
                ], 422);
            }

            $amount = $slotCount * $feePerStudent;

            if ($isFullSession) {
                $invoice = $this->billing->generateSessionInvoice($schoolId, $sessionId, $actorId);
            } else {
                $invoice = $this->billing->generateOfflineInvoice($schoolId, $sessionId, $termId, $actorId);
            }

            // Generate or retrieve Wema Virtual Account for this invoice & specific amount
            $wemaService = app(WemaAlatService::class);
            $school = SchoolSetting::find($schoolId);
            $schoolName = trim($school?->school_name ?? $school?->name ?? 'School');

            $reference = 'SP_INV_' . strtoupper(Str::random(12));

            $va = $wemaService->generateVirtualAccount([
                'reference' => $reference,
                'amount' => $amount,
                'school_name' => $schoolName,
                'email' => $user->email ?? $school?->email ?? 'payments@schoolprofit.ng',
                'phone' => $school?->phone_number ?? $school?->phone ?? '08000000000',
                'school_code' => 'SCH' . $invoice->school_id,
            ]);

            $payment = GradiosEduInvoicePayment::create([
                'school_id' => $invoice->school_id,
                'invoice_id' => $invoice->id,
                'user_id' => $user->id,
                'reference' => $reference,
                'amount' => $amount,
                'status' => 'pending',
                'channel' => 'wema_virtual_account',
                'paystack_response' => [
                    'bank_name' => $va['bank_name'] ?? 'Wema Bank',
                    'account_number' => $va['account_number'] ?? null,
                    'account_name' => $va['account_name'] ?? 'Samaritan Technologies',
                    'reference' => $reference,
                    'amount' => $amount,
                    'expires_at' => $va['expires_at'] ?? now()->addHours(24)->toIso8601String(),
                    'mode' => $va['mode'] ?? 'live',
                    'error' => $va['error'] ?? null,
                    'metadata' => [
                        'school_id' => $schoolId,
                        'session_id' => $sessionId,
                        'term_id' => $termId,
                        'type' => $validated['type'],
                        'student_ids' => $students->pluck('id')->all(),
                        'is_full_session' => $isFullSession,
                        'slot_count' => $slotCount,
                        'current_slots_count' => $currentSlotsCount,
                        'arrears_slots_count' => $arrearsSlotsCount,
                        'channel' => 'student_clearance_wema',
                        'invoice_id' => $invoice->id,
                    ],
                ],
            ]);

            return response()->json([
                'success' => true,
                'invoice' => $invoice,
                'virtual_account' => $payment->paystack_response,
                'reference' => $reference,
                'amount' => $amount,
                'slot_count' => $slotCount,
                'current_slots_count' => $currentSlotsCount,
                'arrears_slots_count' => $arrearsSlotsCount,
                'student_count' => count($students),
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Verify Wema Bank Virtual Account transfer and activate student clearance.
     */
    public function verifyWemaClearance(Request $request, string $reference): JsonResponse
    {
        $this->authorizeOnlineClearanceAccess($request);
        $schoolId = (int) $request->user()->school_id;
        $actorId = (int) $request->user()->id;
        $cleanRef = trim($reference);

        try {
            $payment = GradiosEduInvoicePayment::where('reference', $cleanRef)
                ->where('school_id', $schoolId)
                ->first();

            if (! $payment) {
                return response()->json([
                    'success' => false,
                    'message' => 'Payment reference not found for this school.',
                ], 404);
            }

            if ($payment->status === 'successful') {
                $school = SchoolSetting::find($schoolId);
                $studentIds = (array) ($payment->paystack_response['metadata']['student_ids'] ?? []);
                $students = User::where('school_id', $schoolId)->whereIn('id', $studentIds)->get(['id', 'firstname', 'surname', 'reg_no']);

                return response()->json([
                    'success' => true,
                    'message' => 'Payment already verified and clearance activated.',
                    'already_verified' => true,
                    'cleared_students_count' => count($studentIds),
                    'total_fee' => (float) $payment->amount,
                    'payment' => [
                        'id' => $payment->id,
                        'reference' => $cleanRef,
                        'amount' => (float) $payment->amount,
                        'status' => 'successful',
                        'channel' => 'wema_virtual_account',
                        'paid_at' => $payment->paid_at ? $payment->paid_at->toIso8601String() : ($payment->updated_at?->toIso8601String() ?? now()->toIso8601String()),
                        'school_id' => $schoolId,
                        'school_name' => $school?->school_name ?? $school?->name ?? 'School',
                        'cleared_students_count' => count($studentIds),
                        'students' => $students,
                    ],
                ]);
            }

            $wemaService = app(WemaAlatService::class);
            $verification = $wemaService->verifyTransaction($cleanRef);

            if (! ($verification['verified'] ?? false)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Transfer is still processing in bank settlement queue. Please click again once your bank completes the debit.',
                    'status' => 'pending',
                ], 200);
            }

            $meta = $payment->paystack_response['metadata'] ?? [];
            $type = (string) ($meta['type'] ?? 'selected');
            $studentIds = (array) ($meta['student_ids'] ?? []);
            $sessionId = (int) ($meta['session_id'] ?? 0);
            $termId = isset($meta['term_id']) ? (int) $meta['term_id'] : null;
            $isFullSession = (bool) ($meta['is_full_session'] ?? false);

            if (empty($sessionId)) {
                [$currSess, $currTerm] = $this->billing->currentPeriod($schoolId);
                $sessionId = (int) $currSess?->id;
                $termId = $termId ?: (int) $currTerm?->id;
            }

            $result = $this->billing->applyOnlineClearance(
                $schoolId,
                $type,
                $studentIds,
                $sessionId,
                $termId,
                $isFullSession,
                $cleanRef,
                'wema_virtual_account',
                $actorId,
                $verification['raw'] ?? null
            );

            $payment->update([
                'status' => 'successful',
                'channel' => 'wema_virtual_account',
                'paid_at' => now(),
                'paystack_response' => array_merge(
                    is_array($payment->paystack_response) ? $payment->paystack_response : [],
                    ['settlement' => $verification['raw'] ?? [], 'settled_at' => now()->toIso8601String()]
                ),
            ]);

            $school = SchoolSetting::find($schoolId);
            $students = $result['cleared_students'] ?? User::where('school_id', $schoolId)->whereIn('id', $studentIds)->get(['id', 'firstname', 'surname', 'reg_no']);

            return response()->json([
                'success' => true,
                'message' => $result['message'] ?? 'Payment verified successfully and student clearance activated.',
                'cleared_students_count' => $result['cleared_students_count'] ?? count($studentIds),
                'cleared_slots' => $result['cleared_slots'] ?? 1,
                'total_fee' => (float) ($result['total_fee'] ?? $payment->amount),
                'payment' => [
                    'id' => $payment->id,
                    'reference' => $cleanRef,
                    'amount' => (float) ($result['total_fee'] ?? $payment->amount),
                    'status' => 'successful',
                    'channel' => 'wema_virtual_account',
                    'paid_at' => now()->toIso8601String(),
                    'school_id' => $schoolId,
                    'school_name' => $school?->school_name ?? $school?->name ?? 'School',
                    'cleared_students_count' => count($studentIds),
                    'students' => $students,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('verifyWemaClearance error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function studentStatus(Request $request, int $studentId): JsonResponse
    {
        $this->authorizeWalletClearanceAccess($request);
        $schoolId = (int) $request->user()->school_id;
        $clearance = $this->billing->studentAcademicClearanceStatus($schoolId, $studentId);

        return response()->json($clearance);
    }

    /**
     * Public payment confirmation lookup and auto-verification.
     * Allows mobile app or web confirmation page to verify without requiring an active Sanctum token in the browser.
     */
    public function publicPaymentConfirmation(Request $request, string $reference): JsonResponse
    {
        $cleanRef = trim($reference);
        if (empty($cleanRef)) {
            return response()->json(['success' => false, 'message' => 'Reference is required.'], 400);
        }

        $payment = GradiosEduInvoicePayment::where('reference', $cleanRef)->first();
        if (!$payment) {
            return response()->json(['success' => false, 'message' => 'Transaction reference not found.'], 404);
        }

        $school = SchoolSetting::find($payment->school_id);
        $schoolName = $school?->school_name ?? $school?->name ?? 'School';

        // If still pending and channel is Paystack, attempt backend verification via Paystack API
        if ($payment->status !== 'successful' && ($payment->channel === 'paystack' || str_starts_with($cleanRef, 'SP_CLR_'))) {
            $paystackSecret = trim((string) config('services.paystack.secret'));
            if (!empty($paystackSecret)) {
                try {
                    $response = Http::withToken($paystackSecret)
                        ->timeout(20)
                        ->get("https://api.paystack.co/transaction/verify/{$cleanRef}");

                    if ($response->successful() && $response->json('status') && ($response->json('data.status') === 'success')) {
                        $data = $response->json('data');
                        $metadata = $data['metadata'] ?? [];
                        $schoolId = (int) ($metadata['school_id'] ?? $payment->school_id);
                        $type = (string) ($metadata['type'] ?? 'selected');
                        $studentIds = (array) ($metadata['student_ids'] ?? []);
                        $sessionId = (int) ($metadata['session_id'] ?? 0);
                        $termId = isset($metadata['term_id']) ? (int) $metadata['term_id'] : null;
                        $isFullSession = (bool) ($metadata['is_full_session'] ?? false);
                        $actorId = (int) ($metadata['user_id'] ?? $payment->user_id ?? 1);

                        $result = $this->billing->applyOnlineClearance(
                            $schoolId,
                            $type,
                            $studentIds,
                            $sessionId,
                            $termId,
                            $isFullSession,
                            $cleanRef,
                            'paystack',
                            $actorId,
                            $data
                        );

                        $payment->update([
                            'status' => 'successful',
                            'channel' => $data['channel'] ?? 'paystack',
                            'card_type' => $data['authorization']['card_type'] ?? null,
                            'last4' => $data['authorization']['last4'] ?? null,
                            'paystack_id' => $data['id'] ?? null,
                            'paystack_response' => $data,
                            'paid_at' => now(),
                        ]);
                    }
                } catch (\Throwable $e) {
                    Log::warning("Public confirmation live verify exception for {$cleanRef}: " . $e->getMessage());
                }
            }
        }

        $meta = is_array($payment->paystack_response) ? $payment->paystack_response : [];
        $metaData = $meta['metadata'] ?? $meta;
        $studentIds = (array) ($metaData['student_ids'] ?? []);
        $students = User::where('school_id', $payment->school_id)
            ->whereIn('id', $studentIds)
            ->get(['id', 'firstname', 'surname', 'reg_no']);

        return response()->json([
            'success' => $payment->status === 'successful',
            'status' => $payment->status,
            'reference' => $payment->reference,
            'amount' => (float) $payment->amount,
            'channel' => $payment->channel,
            'school_name' => $schoolName,
            'paid_at' => $payment->paid_at ? $payment->paid_at->toIso8601String() : ($payment->updated_at?->toIso8601String() ?? now()->toIso8601String()),
            'cleared_students_count' => count($studentIds),
            'students' => $students,
            'client_platform' => $metaData['client_platform'] ?? 'web',
            'message' => $payment->status === 'successful' ? 'Platform fee payment confirmed successfully.' : 'Payment is still being processed.',
        ]);
    }
}

