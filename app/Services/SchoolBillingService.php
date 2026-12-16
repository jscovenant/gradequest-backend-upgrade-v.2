<?php

namespace App\Services;

use App\Models\AcademicSession;
use App\Models\SchoolProfitBillingPolicy;
use App\Models\SchoolProfitInvoicePayment;
use App\Models\SchoolProfitTermInvoice;
use App\Models\Payment;
use App\Models\SchoolBankAccount;
use App\Models\SchoolSetting;
use App\Models\SchoolBillingAuditLog;
use App\Models\SchoolBillingPeriod;
use App\Models\SchoolBillingSetting;
use App\Models\SchoolBillingTemporaryAccess;
use App\Models\SubPayment;
use App\Models\Subscription;
use App\Models\StudentClass;
use App\Models\StudentBillingEntitlement;
use App\Models\CbtExam;
use App\Models\CbtAttempt;
use App\Models\ResultBatch;
use App\Models\StudentResultV2;
use App\Models\StudentFee;
use App\Models\Term;
use App\Models\User;
use App\Services\WalletService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class SchoolBillingService
{
    public function policy(): SchoolProfitBillingPolicy
    {
        return SchoolProfitBillingPolicy::firstOrCreate([], [
            'online_grace_days' => 0,
            'online_minimum_coverage_percent' => 70,
            'online_whole_school_block_enabled' => false,
            'online_student_level_block_enabled' => true,
            'offline_grace_days' => 0,
            'offline_school_block_enabled' => false,
            'platform_fee_per_student' => 1000,
            'legacy_subscription_honor_enabled' => true,
            'per_student_billing_starts_at' => now(),
            'temporary_access_min_days' => 3,
            'temporary_access_max_days' => 7,
        ]);
    }

    public function settingsForSchool(int $schoolId): SchoolBillingSetting
    {
        $policy = $this->policy();
        $settings = SchoolBillingSetting::firstOrCreate(
            ['school_id' => $schoolId],
            [
                'payment_mode' => 'offline',
                'grace_days' => (int) $policy->offline_grace_days,
                'platform_fee_per_student' => $this->pricePerStudentForSchool($schoolId),
                'block_results_when_unpaid' => true,
            ]
        );

        if (! $settings->block_results_when_unpaid) {
            $settings->forceFill(['block_results_when_unpaid' => true])->save();
        }

        return $settings->fresh();
    }

    public function currentPeriod(int $schoolId): array
    {
        $hasSchoolId = Schema::hasColumn('academic_sessions', 'school_id');

        $session = AcademicSession::query()
            ->when($hasSchoolId, fn ($q) => $q->where('school_id', $schoolId))
            ->where('is_current', 1)
            ->orderByDesc('id')
            ->first();

        if (! $session) {
            $session = AcademicSession::query()
                ->when($hasSchoolId, fn ($q) => $q->where('school_id', $schoolId))
                ->where('status', 'Active')
                ->orderByDesc('id')
                ->first();
        }

        if (! $session) {
            $session = AcademicSession::query()
                ->when($hasSchoolId, fn ($q) => $q->where('school_id', $schoolId))
                ->orderByDesc('id')
                ->first();
        }

        $term = Term::where('school_id', $schoolId)
            ->where('status', 'Active')
            ->orderByRaw('COALESCE(sort_order, 999999) ASC')
            ->orderBy('id')
            ->first();

        return [$session, $term];
    }

    public function canSwitchPaymentMode(int $schoolId): array
    {
        return $this->canSwitchPaymentModeTo($schoolId, null);
    }

    public function canSwitchPaymentModeTo(int $schoolId, ?string $targetMode, ?int $actorId = null): array
    {
        $this->syncOpenInvoicesForSchool($schoolId);
        $this->syncCurrentPeriodEntitlementsWithSubscriptionPayments($schoolId);
        $settings = $this->settingsForSchool($schoolId);
        $legacy = $this->legacySubscriptionProtection($schoolId);

        if ($legacy['active']) {
            return [
                'can_switch' => true,
                'outstanding_invoices' => 0,
                'unpaid_entitlements' => 0,
                'transition_invoice' => null,
                'legacy_subscription' => $legacy,
                'message' => $legacy['message'],
            ];
        }

        // Pay-As-You-Go Architecture: Seamless switching between Online & Offline
        return [
            'can_switch' => true,
            'outstanding_invoices' => 0,
            'unpaid_entitlements' => 0,
            'transition_invoice' => null,
            'message' => 'Payment mode can be changed seamlessly.',
        ];
    }

    protected function syncOpenInvoicesForSchool(int $schoolId): void
    {
        $legacy = $this->legacySubscriptionProtection($schoolId);
        if ($legacy['active']) {
            $this->deferOpenLegacyInvoices($schoolId, $legacy);
            return;
        }

        SchoolProfitTermInvoice::where('school_id', $schoolId)
            ->whereIn('status', ['issued', 'partial', 'overdue', 'paid'])
            ->get()
            ->each(fn (SchoolProfitTermInvoice $invoice) => $this->syncInvoiceWithSubscriptionPayments($invoice));
    }

    protected function syncCurrentPeriodEntitlementsWithSubscriptionPayments(int $schoolId): void
    {
        // Disabled: Historical subscription payments must never automatically clear per-student platform fee entitlements.
        return;
    }

    public function updateSettings(int $schoolId, array $payload, ?int $actorId = null): SchoolBillingSetting
    {
        $settings = $this->settingsForSchool($schoolId);

        if (isset($payload['payment_mode']) && $payload['payment_mode'] !== $settings->payment_mode) {
            $switch = $this->canSwitchPaymentModeTo($schoolId, $payload['payment_mode'], $actorId);
            if (! $switch['can_switch']) {
                abort(422, $switch['message']);
            }
        }

        return DB::transaction(function () use ($schoolId, $payload, $actorId, $settings) {
            $settings = $settings->fresh();
            $before = $settings->toArray();

            if (isset($payload['payment_mode']) && $payload['payment_mode'] !== $settings->payment_mode) {
                $payload['switched_at'] = now();
                $payload['switched_by'] = $actorId;
            }

            $settings->update($payload);

            if (isset($payload['payment_mode'])) {
                $this->syncBankAccountsForPaymentMode($schoolId, $payload['payment_mode']);
            }

            $this->audit($schoolId, $actorId, 'billing_settings_updated', $settings, $before, $settings->fresh()->toArray());

            return $settings->fresh();
        });
    }

    protected function syncBankAccountsForPaymentMode(int $schoolId, string $paymentMode): void
    {
        if ($paymentMode === 'offline') {
            SchoolBankAccount::withoutGlobalScopes()
                ->where('school_id', $schoolId)
                ->update(['online_payment_enabled' => false]);

            return;
        }

        $onlineAccount = SchoolBankAccount::withoutGlobalScopes()
            ->where('school_id', $schoolId)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->latest()
            ->first();

        if (! $onlineAccount) {
            abort(422, 'Please add and verify a bank account before switching to online payment.');
        }

        SchoolBankAccount::withoutGlobalScopes()
            ->where('school_id', $schoolId)
            ->update(['online_payment_enabled' => false]);

        $onlineAccount->forceFill([
            'online_payment_enabled' => true,
            'preferred_gateway' => 'wema_alat',
        ])->save();
    }

    public function generateOfflineInvoice(int $schoolId, int $sessionId, int $termId, ?int $actorId = null): SchoolProfitTermInvoice
    {
        $legacy = $this->legacySubscriptionProtection($schoolId);
        if ($legacy['active']) {
            $this->deferOpenLegacyInvoices($schoolId, $legacy);
            throw \Illuminate\Validation\ValidationException::withMessages([
                'billing' => $legacy['message'],
            ]);
        }

        return DB::transaction(function () use ($schoolId, $sessionId, $termId, $actorId) {
            $settings = $this->settingsForSchool($schoolId);
            $students = $this->activeStudents($schoolId);
            $billingProfile = $this->billingProfile($schoolId);
            $pricePerStudent = (float) $billingProfile['price_per_student'];

            $activeStudentIds = $students->pluck('id');
            $activeStudentsById = $students->keyBy('id');

            $clearedCount = StudentBillingEntitlement::where('school_id', $schoolId)
                ->where('session_id', $sessionId)
                ->where('term_id', $termId)
                ->whereIn('student_id', $activeStudentIds)
                ->whereIn('status', ['paid', 'override'])
                ->count();

            $totalAmount = (float) ($billingProfile['current_invoice_amount'] ?? ($students->count() * $pricePerStudent));

            $invoice = SchoolProfitTermInvoice::firstOrNew([
                'school_id' => $schoolId,
                'session_id' => $sessionId,
                'term_id' => $termId,
                'billing_mode' => 'offline',
                'invoice_type' => 'term_invoice',
            ]);

            if (! $invoice->exists) {
                $invoice->invoice_no = $this->invoiceNumber();
                $invoice->amount_paid = 0;
                $invoice->created_by = $actorId;
            }

            $paidEntitlements = StudentBillingEntitlement::where('school_id', $schoolId)
                ->where('session_id', $sessionId)
                ->where('term_id', $termId)
                ->whereIn('student_id', $activeStudentIds)
                ->where('status', 'paid')
                ->get(['student_id', 'meta']);

            $paidTotalFromEntitlements = $this->sumPaidEntitlementFees($schoolId, $paidEntitlements, $activeStudentsById);

            $alreadyPaidAmount = max((float) ($invoice->amount_paid ?? 0), $paidTotalFromEntitlements);
            $amountPaid = min($alreadyPaidAmount, $totalAmount);
            $balance = max(0, $totalAmount - $amountPaid);

            $issuedAt = $invoice->exists && $invoice->issued_at
                ? $invoice->issued_at
                : now()->toDateString();
            $dueDate = $invoice->exists && $invoice->due_date
                ? $invoice->due_date
                : now()->addDays((int) $settings->grace_days)->toDateString();

            $pastArrearsRows = StudentBillingEntitlement::where('school_id', $schoolId)
                ->whereIn('student_id', $students->pluck('id'))
                ->whereNotIn('status', ['paid', 'override'])
                ->where(function ($q) use ($sessionId, $termId) {
                    $q->where('session_id', '<', $sessionId)
                      ->orWhere(function ($sub) use ($sessionId, $termId) {
                          $sub->where('session_id', '=', $sessionId)
                              ->where('term_id', '<', $termId);
                      });
                })
                ->count();

            $invoice->fill([
                'active_students_count' => $students->count(),
                'amount_due' => $totalAmount,
                'amount_paid' => $amountPaid,
                'balance' => $balance,
                'status' => $balance <= 0 ? 'paid' : ($amountPaid > 0 ? 'partial' : 'issued'),
                'issued_at' => $issuedAt,
                'due_date' => $dueDate,
                'meta' => array_merge($billingProfile, [
                    'cleared_count' => $clearedCount,
                    'pending_count' => max(0, $students->count() - $clearedCount),
                    'past_arrears_slots' => $pastArrearsRows,
                    'past_arrears_fee' => $pastArrearsRows * $pricePerStudent,
                ]),
            ])->save();

            $invoice = $invoice->fresh();
            $graceActive = (int) $settings->grace_days > 0 && $invoice->due_date && now()->lte($invoice->due_date->copy()->endOfDay());

            foreach ($students as $student) {
                $entitlement = StudentBillingEntitlement::firstOrNew(
                    [
                        'school_id' => $schoolId,
                        'student_id' => $student->id,
                        'session_id' => $sessionId,
                        'term_id' => $termId,
                    ]
                );

                if (! $entitlement->exists || in_array($entitlement->status, ['unpaid', 'grace'], true)) {
                    $entitlement->fill([
                        'billing_mode' => 'offline',
                        'status' => $graceActive ? 'grace' : 'unpaid',
                        'source' => 'offline_invoice',
                        'invoice_id' => $invoice->id,
                        'grace_until' => $graceActive ? $invoice->due_date?->copy()->endOfDay() : null,
                    ])->save();
                }
            }

            $this->allocateInvoicePayment($invoice->fresh());
            $this->audit($schoolId, $actorId, 'offline_invoice_generated', $invoice->fresh());

            return $invoice->fresh();
        });
    }

    public function generateOnlineToOfflineTransitionInvoice(int $schoolId, ?int $actorId = null): ?SchoolProfitTermInvoice
    {
        [$session, $term] = $this->currentPeriod($schoolId);

        if (! $session || ! $term) {
            return null;
        }

        return DB::transaction(function () use ($schoolId, $session, $term, $actorId) {
            $uncovered = StudentBillingEntitlement::where('school_id', $schoolId)
                ->whereIn('status', ['unpaid', 'grace'])
                ->lockForUpdate()
                ->get();

            if ($uncovered->isEmpty()) {
                return null;
            }

            $pricePerStudent = (float) $this->pricePerStudentForSchool($schoolId);
            $amountDue = $uncovered->count() * $pricePerStudent;

            $invoice = SchoolProfitTermInvoice::firstOrNew([
                'school_id' => $schoolId,
                'session_id' => $session->id,
                'term_id' => $term->id,
                'billing_mode' => 'offline',
                'invoice_type' => 'online_to_offline_transition',
            ]);

            if (! $invoice->exists) {
                $invoice->invoice_no = $this->invoiceNumber();
                $invoice->amount_paid = 0;
                $invoice->created_by = $actorId;
            }

            $paid = min((float) ($invoice->amount_paid ?? 0), $amountDue);
            $balance = max(0, $amountDue - $paid);

            $invoice->fill([
                'active_students_count' => $uncovered->count(),
                'amount_due' => $amountDue,
                'amount_paid' => $paid,
                'balance' => $balance,
                'status' => $balance <= 0 ? 'paid' : ($paid > 0 ? 'partial' : 'issued'),
                'issued_at' => now()->toDateString(),
                'due_date' => now()->toDateString(),
                'meta' => [
                    'reason' => 'online_to_offline_transition',
                    'uncovered_entitlement_ids' => $uncovered->pluck('id')->values(),
                    'uncovered_students_count' => $uncovered->count(),
                    'price_per_student' => $pricePerStudent,
                ],
            ])->save();

            $uncovered->each(function (StudentBillingEntitlement $entitlement) use ($invoice) {
                $entitlement->update([
                    'invoice_id' => $invoice->id,
                    'reason' => 'Online to offline transition invoice pending.',
                ]);
            });

            $this->audit($schoolId, $actorId, 'online_to_offline_transition_invoice_created', $invoice->fresh());

            return $invoice->fresh();
        });
    }

    public function generateSessionInvoice(int $schoolId, int $sessionId, ?int $actorId = null): SchoolProfitTermInvoice
    {
        $legacy = $this->legacySubscriptionProtection($schoolId);
        if ($legacy['active']) {
            $this->deferOpenLegacyInvoices($schoolId, $legacy);
            throw \Illuminate\Validation\ValidationException::withMessages([
                'billing' => $legacy['message'],
            ]);
        }

        return DB::transaction(function () use ($schoolId, $sessionId, $actorId) {
            $settings = $this->settingsForSchool($schoolId);
            $students = $this->activeStudents($schoolId);
            $billingProfile = $this->billingProfile($schoolId);
            $terms = Term::where('school_id', $schoolId)->whereNull('archived_at')->orderBy('id')->get();
            $termsCount = max(1, $terms->count());

            $pricePerStudent = (float) $billingProfile['price_per_student'];
            $perTermAmount = (float) ($billingProfile['current_invoice_amount'] ?? ($students->count() * $pricePerStudent));
            $totalStudentTerms = $students->count() * $termsCount;
            $amountDue = $perTermAmount * $termsCount;

            $activeStudentIds = $students->pluck('id');
            $activeStudentsById = $students->keyBy('id');
            $termIds = $terms->pluck('id');

            $clearedStudentTerms = StudentBillingEntitlement::where('school_id', $schoolId)
                ->where('session_id', $sessionId)
                ->whereIn('term_id', $termIds)
                ->whereIn('student_id', $activeStudentIds)
                ->whereIn('status', ['paid', 'override'])
                ->count();

            $paidEntitlements = StudentBillingEntitlement::where('school_id', $schoolId)
                ->where('session_id', $sessionId)
                ->whereIn('term_id', $termIds)
                ->whereIn('student_id', $activeStudentIds)
                ->where('billing_mode', 'offline')
                ->where('status', 'paid')
                ->get(['student_id', 'meta']);

            $paidAmountFromEntitlements = $this->sumPaidEntitlementFees($schoolId, $paidEntitlements, $activeStudentsById);

            $invoice = SchoolProfitTermInvoice::firstOrNew([
                'school_id' => $schoolId,
                'session_id' => $sessionId,
                'term_id' => null,
                'billing_mode' => 'offline',
                'invoice_type' => 'session_invoice',
            ]);

            if (! $invoice->exists) {
                $invoice->invoice_no = $this->invoiceNumber();
                $invoice->amount_paid = 0;
                $invoice->created_by = $actorId;
            }

            // Never count manual 'override' entries as cash paid, and sum actual paid per-student rates.
            $alreadyPaidAmount = max((float) ($invoice->amount_paid ?? 0), $paidAmountFromEntitlements);
            $amountPaid = min($alreadyPaidAmount, $amountDue);
            $balance = max(0, $amountDue - $amountPaid);

            $invoice->fill([
                'active_students_count' => $students->count(),
                'amount_due' => $amountDue,
                'amount_paid' => $amountPaid,
                'balance' => $balance,
                'status' => $balance <= 0 ? 'paid' : ($amountPaid > 0 ? 'partial' : 'issued'),
                'issued_at' => now()->toDateString(),
                'due_date' => now()->addDays((int) $settings->grace_days)->toDateString(),
                'meta' => array_merge($billingProfile, [
                    'terms_count' => $termsCount,
                    'total_student_terms' => $totalStudentTerms,
                    'cleared_student_terms' => $clearedStudentTerms,
                    'pending_student_terms' => max(0, $totalStudentTerms - $clearedStudentTerms),
                    'is_full_session' => true,
                ]),
            ])->save();

            $invoice = $invoice->fresh();

            foreach ($terms as $term) {
                foreach ($students as $student) {
                    $entitlement = StudentBillingEntitlement::firstOrNew(
                        [
                            'school_id' => $schoolId,
                            'student_id' => $student->id,
                            'session_id' => $sessionId,
                            'term_id' => $term->id,
                        ]
                    );

                    if (! $entitlement->exists || in_array($entitlement->status, ['unpaid', 'grace'], true)) {
                        $entitlement->fill([
                            'billing_mode' => 'offline',
                            'status' => now()->lte($invoice->due_date) ? 'grace' : 'unpaid',
                            'source' => 'offline_invoice',
                            'invoice_id' => $invoice->id,
                            'grace_until' => $invoice->due_date?->endOfDay(),
                        ])->save();
                    }
                }
            }

            $this->allocateInvoicePayment($invoice->fresh());
            $this->audit($schoolId, $actorId, 'session_invoice_generated', $invoice->fresh());

            return $invoice->fresh();
        });
    }

    public function recordOfflineInvoicePayment(SchoolProfitTermInvoice $invoice, float $amount, ?int $actorId = null, ?string $reason = null): SchoolProfitTermInvoice
    {
        return DB::transaction(function () use ($invoice, $amount, $actorId, $reason) {
            $invoice = SchoolProfitTermInvoice::lockForUpdate()->findOrFail($invoice->id);
            $before = $invoice->toArray();

            $paid = min((float) $invoice->amount_due, (float) $invoice->amount_paid + $amount);
            $balance = max(0, (float) $invoice->amount_due - $paid);

            $invoice->update([
                'amount_paid' => $paid,
                'balance' => $balance,
                'status' => $balance <= 0 ? 'paid' : ($paid > 0 ? 'partial' : 'issued'),
            ]);

        $this->allocateInvoicePayment($invoice->fresh());
        $this->audit($invoice->school_id, $actorId, 'offline_invoice_payment_recorded', $invoice->fresh(), $before, $invoice->fresh()->toArray(), $reason);

        try {
            app(SalesCommissionService::class)->recordTermInvoiceCommission($invoice->fresh(), (float) $amount);
        } catch (\Throwable $e) {
            // Commission logging should not break billing transaction
        }

            return $invoice->fresh();
        });
    }

    public function applyOnlineInvoicePayment(SchoolProfitTermInvoice $invoice, float $amount, ?int $actorId = null, ?string $reference = null): SchoolProfitTermInvoice
    {
        return DB::transaction(function () use ($invoice, $amount, $actorId, $reference) {
            $invoice = SchoolProfitTermInvoice::lockForUpdate()->findOrFail($invoice->id);
            $before = $invoice->toArray();

            $paid = min((float) $invoice->amount_due, (float) $invoice->amount_paid + $amount);
            $balance = max(0, (float) $invoice->amount_due - $paid);

            $invoice->update([
                'amount_paid' => $paid,
                'balance' => $balance,
                'status' => $balance <= 0 ? 'paid' : ($paid > 0 ? 'partial' : 'issued'),
            ]);

            $this->allocateInvoicePayment($invoice->fresh());
            $this->audit($invoice->school_id, $actorId, 'online_invoice_payment_confirmed', $invoice->fresh(), $before, $invoice->fresh()->toArray(), $reference);

            try {
                $payment = SchoolProfitInvoicePayment::where('reference', $reference)->first();
                app(SalesCommissionService::class)->recordTermInvoiceCommission($invoice->fresh(), (float) $amount, $payment);
            } catch (\Throwable $e) {
                // Commission logging should not break billing transaction
            }

            return $invoice->fresh();
        });
    }

    public function applyWalletInvoicePayment(SchoolProfitTermInvoice $invoice, float $amount, ?int $actorId = null): SchoolProfitTermInvoice
    {
        return DB::transaction(function () use ($invoice, $amount, $actorId) {
            $invoice = SchoolProfitTermInvoice::lockForUpdate()->findOrFail($invoice->id);
            $amount = min((float) $invoice->balance, max(1, $amount));

            $reference = 'SP_WAL_INV_' . strtoupper(Str::random(10));
            $description = "Wallet payment for Invoice #{$invoice->invoice_no} (₦" . number_format($amount, 2) . ")";

            // Debit school wallet
            app(WalletService::class)->debitSchoolWalletOrFail(
                $invoice->school_id,
                $amount,
                $actorId ?? 0,
                $description,
                $reference
            );

            // Record invoice payment
            SchoolProfitInvoicePayment::create([
                'school_id' => $invoice->school_id,
                'invoice_id' => $invoice->id,
                'user_id' => $actorId,
                'reference' => $reference,
                'amount' => $amount,
                'status' => 'successful',
                'channel' => 'wallet',
                'paid_at' => now(),
                'paystack_response' => [
                    'channel' => 'wallet',
                    'reference' => $reference,
                    'amount' => $amount,
                    'settled_at' => now()->toIso8601String(),
                ],
            ]);

            $before = $invoice->toArray();
            $paid = min((float) $invoice->amount_due, (float) $invoice->amount_paid + $amount);
            $balance = max(0, (float) $invoice->amount_due - $paid);

            $invoice->update([
                'amount_paid' => $paid,
                'balance' => $balance,
                'status' => $balance <= 0 ? 'paid' : ($paid > 0 ? 'partial' : 'issued'),
            ]);

            $this->allocateInvoicePayment($invoice->fresh());
            $this->audit($invoice->school_id, $actorId, 'wallet_invoice_payment_confirmed', $invoice->fresh(), $before, $invoice->fresh()->toArray(), $reference);

            return $invoice->fresh();
        });
    }

    public function markOnlineEntitlementFromPayment(Payment $payment): void
    {
        if ((float) $payment->platform_fee <= 0 || $payment->status !== 'success') {
            return;
        }

        $studentFee = StudentFee::find($payment->student_fee_id);
        if (! $studentFee) {
            return;
        }

        StudentBillingEntitlement::updateOrCreate(
            [
                'school_id' => $studentFee->school_id,
                'student_id' => $studentFee->student_id,
                'session_id' => $studentFee->session_id,
                'term_id' => $studentFee->term_id,
            ],
            [
                'billing_mode' => 'online',
                'status' => 'paid',
                'source' => 'online_fee',
                'student_fee_id' => $studentFee->id,
                'covered_at' => now(),
                'grace_until' => null,
            ]
        );
    }

    public function resultEntryStatus(int $schoolId, int $studentId, string $sessionName, string $termName): array
    {
        // Teachers and school staff may always enter, edit, and save raw student scores.
        // Platform fee restrictions apply exclusively at result preview, publish, check, broadsheet, transcript, and CBT stages.
        return [
            'allowed' => true,
            'status' => 'entry_unrestricted',
            'fee_amount' => $this->pricePerStudentForSchool($schoolId),
            'grace_until' => null,
            'message' => 'Teachers can freely enter and save scores; platform fee clearance is enforced when viewing or publishing results.',
        ];
    }

    public function batchAcademicClearanceSummary(
        int $schoolId,
        int $batchId,
        int $classId,
        string $sessionName,
        string $termName
    ): array {
        $savedActiveIds = DB::table('student_results_v2 as sr')
            ->join('users as u', 'u.id', '=', 'sr.user_id')
            ->where('sr.batch_id', $batchId)
            ->tap(fn ($q) => User::applyActiveStudentFilter($q, 'u'))
            ->pluck('sr.user_id');

        $studentIds = User::query()
            ->where('school_id', $schoolId)
            ->whereRaw('LOWER(role) = ?', ['student'])
            ->where('level_id', $classId)
            ->activeStudent()
            ->pluck('id')
            ->merge($savedActiveIds)
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values();

        $clearedIds = [];
        $blockedIds = [];
        $perStudent = [];

        foreach ($studentIds as $sid) {
            $status = $this->studentAcademicClearanceStatus($schoolId, $sid);
            $isCleared = (bool) ($status['allowed'] ?? false);
            $perStudent[$sid] = $isCleared;
            if ($isCleared) {
                $clearedIds[] = $sid;
            } else {
                $blockedIds[] = $sid;
            }
        }

        $total = $studentIds->count();
        $clearedCount = count($clearedIds);
        $blockedCount = count($blockedIds);

        return [
            'total_students' => $total,
            'cleared_count' => $clearedCount,
            'blocked_count' => $blockedCount,
            'cleared_student_ids' => $clearedIds,
            'blocked_student_ids' => $blockedIds,
            'per_student' => $perStudent,
            'can_publish' => $clearedCount > 0,
            'message' => $clearedCount === 0
                ? 'Platform fee has not been settled for any student in this class. Pay at least the cleared students before publishing.'
                : ($blockedCount > 0
                    ? "{$clearedCount} of {$total} student(s) cleared; {$blockedCount} unpaid student(s) will remain locked after publishing until paid."
                    : "All {$total} student(s) in this class are cleared for result publishing and viewing."),
        ];
    }

    public function studentAcademicClearanceStatus(int $schoolId, int $studentId): array
    {
        $legacy = $this->legacySubscriptionProtection($schoolId);

        if ($legacy['active']) {
            return [
                'allowed' => true,
                'status' => 'legacy_subscription_honored',
                'blocked_terms_count' => 0,
                'blocked_terms' => collect(),
                'legacy_subscription' => $legacy,
                'message' => $legacy['message'],
            ];
        }

        if ($this->activeTemporaryAccess($schoolId, 'student_academic')) {
            return [
                'allowed' => true,
                'status' => 'temporary_access',
                'blocked_terms_count' => 0,
                'blocked_terms' => collect(),
                'message' => 'Temporary access is active for student academic actions.',
            ];
        }

        [$session, $term] = $this->currentPeriod($schoolId);

        if ($session && $term) {
            $this->ensurePastActivityEntitlements($schoolId, (int) $session->id, (int) $term->id, [$studentId]);
            $this->autoWaiveZeroActivityPastEntitlements($schoolId, $studentId, (int) $session->id, (int) $term->id);
            $this->ensureEntitlement($schoolId, $studentId, $session->id, $term->id);
        }

        // Zero grace period for viewing/publishing results and taking Online/Offline CBT:
        // payment must be cleared immediately unless legacy protection or explicit temporary access is active.
        $blockedQuery = StudentBillingEntitlement::query()
            ->leftJoin('academic_sessions', 'academic_sessions.id', '=', 'student_billing_entitlements.session_id')
            ->leftJoin('terms', 'terms.id', '=', 'student_billing_entitlements.term_id')
            ->where('student_billing_entitlements.school_id', $schoolId)
            ->where('student_billing_entitlements.student_id', $studentId)
            ->whereNotIn('student_billing_entitlements.status', ['paid', 'override']);

        if ($session && $term) {
            $blockedQuery->where(function ($q) use ($session, $term) {
                $q->where('student_billing_entitlements.session_id', '<', $session->id)
                  ->orWhere(function ($sub) use ($session, $term) {
                      $sub->where('student_billing_entitlements.session_id', '=', $session->id)
                          ->where('student_billing_entitlements.term_id', '<=', $term->id);
                  });
            });
        }

        $blocked = $blockedQuery
            ->orderByDesc('student_billing_entitlements.updated_at')
            ->get([
                'student_billing_entitlements.id',
                'student_billing_entitlements.session_id',
                'student_billing_entitlements.term_id',
                'student_billing_entitlements.status',
                'student_billing_entitlements.billing_mode',
                'student_billing_entitlements.grace_until',
                'academic_sessions.name as session',
                'terms.name as term',
            ]);

        $isAllowed = $blocked->isEmpty();
        $feePerStudent = (float) $this->pricePerStudentForSchool($schoolId);
        $blockedCount = $blocked->count();
        $totalFeeRequired = $blockedCount * $feePerStudent;

        $breakdown = $blocked->map(function ($b) use ($feePerStudent, $session, $term) {
            $isCurrent = ($session && $term && (int) $b->session_id === (int) $session->id && (int) $b->term_id === (int) $term->id);
            $type = $isCurrent ? 'Current Period' : 'Past Term Arrears';
            return [
                'session' => $b->session,
                'term' => $b->term,
                'fee' => $feePerStudent,
                'is_current' => $isCurrent,
                'type' => $type,
                'description' => "{$b->session} {$b->term}: ₦" . number_format($feePerStudent, 2) . " ({$type})",
            ];
        });

        $explanatoryNote = $isAllowed
            ? 'Student billing is clear.'
            : "Total SchoolProfit platform fee required: ₦" . number_format($totalFeeRequired, 2) . " for {$blockedCount} academic period(s) [" . $breakdown->pluck('description')->implode('; ') . "].";

        return [
            'allowed' => $isAllowed,
            'status' => $isAllowed ? 'clear' : 'blocked',
            'blocked_terms_count' => $blockedCount,
            'total_fee_required' => $totalFeeRequired,
            'fee_per_student' => $feePerStudent,
            'breakdown' => $breakdown,
            'explanatory_note' => $explanatoryNote,
            'blocked_terms' => $blocked,
            'message' => $explanatoryNote,
        ];
    }

    protected function hasStudentPeriodActivity(int $schoolId, int $studentId, int $sessionId, int $termId): bool
    {
        $session = AcademicSession::find($sessionId);
        $term = Term::find($termId);
        if (!$session || !$term) {
            return false;
        }

        $batchIds = ResultBatch::where('school_id', $schoolId)
            ->where('session', $session->name)
            ->where('term', $term->name)
            ->pluck('id');

        if ($batchIds->isNotEmpty()) {
            $hasResults = StudentResultV2::whereIn('batch_id', $batchIds)
                ->where('user_id', $studentId)
                ->exists();
            if ($hasResults) {
                return true;
            }
        }

        $cbtExamIds = DB::table('cbt_exams')
            ->where('school_id', $schoolId)
            ->where('academic_session_id', $session->id)
            ->where('term_id', $term->id)
            ->pluck('id');

        if ($cbtExamIds->isNotEmpty()) {
            $hasCbt = CbtAttempt::where('school_id', $schoolId)
                ->where('student_id', $studentId)
                ->whereIn('exam_id', $cbtExamIds)
                ->exists();

            if ($hasCbt) {
                return true;
            }

            if (Schema::hasTable('offline_cbt_attempts')) {
                return DB::table('offline_cbt_attempts')
                    ->where('school_id', $schoolId)
                    ->where('student_id', $studentId)
                    ->whereIn('exam_id', $cbtExamIds)
                    ->exists();
            }
        }

        return false;
    }

    public function autoWaiveZeroActivityPastEntitlements(int $schoolId, int $studentId, int $currentSessionId, int $currentTermId): int
    {
        if ($currentSessionId <= 0) {
            return 0;
        }

        // Evaluate non-paid past entitlements: both un-waived and previously auto-waived rows
        // (so late-synced results or CBT attempts reactivate auto-waived past arrears).
        $query = StudentBillingEntitlement::query()
            ->where('school_id', $schoolId)
            ->where('student_id', $studentId)
            ->where('status', '!=', 'paid')
            ->where(function ($q) {
                $q->where('status', '!=', 'override')
                  ->orWhere('reason', 'like', 'Auto-waived by SchoolProfit:%');
            });

        if ($currentTermId > 0) {
            // Only strictly PAST terms: prior sessions, OR current session with an earlier term
            $query->where(function ($q) use ($currentSessionId, $currentTermId) {
                $q->where('session_id', '<', $currentSessionId)
                    ->orWhere(function ($sub) use ($currentSessionId, $currentTermId) {
                        $sub->where('session_id', '=', $currentSessionId)
                            ->where('term_id', '<', $currentTermId);
                    });
            });
        } else {
            // Only strictly prior sessions
            $query->where('session_id', '<', $currentSessionId);
        }

        $pastEntitlements = $query->get();

        if ($pastEntitlements->isEmpty()) {
            return 0;
        }

        $waivedCount = 0;

        foreach ($pastEntitlements as $entitlement) {
            $hasActivity = $this->hasStudentPeriodActivity(
                $schoolId,
                $studentId,
                (int) $entitlement->session_id,
                (int) $entitlement->term_id
            );

            if ($entitlement->status === 'override' && $hasActivity) {
                // Late-synced academic activity found: reactivate past arrears so it appears and can be cleared
                $entitlement->update([
                    'status' => 'unpaid',
                    'reason' => null,
                    'grace_until' => null,
                    'updated_at' => now(),
                ]);
            } elseif ($entitlement->status === 'grace' && $hasActivity) {
                // Normalize past grace entitlements with activity to unpaid arrears once the term has passed
                $entitlement->update([
                    'status' => 'unpaid',
                    'grace_until' => null,
                    'updated_at' => now(),
                ]);
            } elseif ($entitlement->status !== 'override' && ! $hasActivity) {
                // Zero-footprint rule: If zero results and zero CBT attempts, auto-waive!
                $entitlement->update([
                    'status' => 'override',
                    'reason' => 'Auto-waived by SchoolProfit: Zero academic activity / dormant in past term',
                    'grace_until' => null,
                    'updated_at' => now(),
                ]);
                $waivedCount++;
            }
        }

        return $waivedCount;
    }

    /**
     * Ensure past academic periods where students recorded results or CBT attempts
     * have entitlement rows so no historical debts are omitted when switching sessions/terms.
     */
    public function ensurePastActivityEntitlements(int $schoolId, int $currentSessionId, int $currentTermId, ?array $studentIds = null): int
    {
        if ($currentSessionId <= 0) {
            return 0;
        }

        $targetStudentIds = $studentIds !== null
            ? array_values(array_unique(array_filter(array_map('intval', $studentIds))))
            : $this->activeStudents($schoolId)->pluck('id')->all();

        if (empty($targetStudentIds)) {
            return 0;
        }

        $sessions = AcademicSession::where('school_id', $schoolId)
            ->whereNull('archived_at')
            ->where('id', '<=', $currentSessionId)
            ->get(['id', 'name'])
            ->keyBy('id');

        $terms = Term::where('school_id', $schoolId)
            ->whereNull('archived_at')
            ->get(['id', 'name'])
            ->keyBy('id');

        if ($sessions->isEmpty() || $terms->isEmpty()) {
            return 0;
        }

        $sessionByName = $sessions->keyBy('name');
        $termByName = $terms->keyBy('name');

        // Collect only strictly past (session_id, term_id) pairs that have actual result batches or CBT exams
        $candidatePairs = [];

        $batches = ResultBatch::where('school_id', $schoolId)->get(['id', 'session', 'term']);
        foreach ($batches as $batch) {
            $s = $sessionByName->get($batch->session);
            $t = $termByName->get($batch->term);
            if (! $s || ! $t) {
                continue;
            }
            $isStrictlyPast = ($s->id < $currentSessionId) || ($s->id === $currentSessionId && $currentTermId > 0 && $t->id < $currentTermId);
            if ($isStrictlyPast) {
                $candidatePairs["{$s->id}:{$t->id}"] = [
                    'session_id' => (int) $s->id,
                    'term_id' => (int) $t->id,
                    'batch_ids' => array_merge($candidatePairs["{$s->id}:{$t->id}"]['batch_ids'] ?? [], [(int) $batch->id]),
                    'exam_ids' => $candidatePairs["{$s->id}:{$t->id}"]['exam_ids'] ?? [],
                ];
            }
        }

        $exams = DB::table('cbt_exams')
            ->where('school_id', $schoolId)
            ->whereNotNull('academic_session_id')
            ->whereNotNull('term_id')
            ->get(['id', 'academic_session_id', 'term_id']);

        foreach ($exams as $exam) {
            $sId = (int) $exam->academic_session_id;
            $tId = (int) $exam->term_id;
            if (! $sessions->has($sId) || ! $terms->has($tId)) {
                continue;
            }
            $isStrictlyPast = ($sId < $currentSessionId) || ($sId === $currentSessionId && $currentTermId > 0 && $tId < $currentTermId);
            if ($isStrictlyPast) {
                $candidatePairs["{$sId}:{$tId}"] = [
                    'session_id' => $sId,
                    'term_id' => $tId,
                    'batch_ids' => $candidatePairs["{$sId}:{$tId}"]['batch_ids'] ?? [],
                    'exam_ids' => array_merge($candidatePairs["{$sId}:{$tId}"]['exam_ids'] ?? [], [(int) $exam->id]),
                ];
            }
        }

        if (empty($candidatePairs)) {
            return 0;
        }

        $existingKeys = StudentBillingEntitlement::where('school_id', $schoolId)
            ->whereIn('student_id', $targetStudentIds)
            ->get(['student_id', 'session_id', 'term_id'])
            ->mapWithKeys(fn ($row) => ["{$row->student_id}:{$row->session_id}:{$row->term_id}" => true])
            ->all();

        $settings = $this->settingsForSchool($schoolId);
        $hasOfflineAttempts = Schema::hasTable('offline_cbt_attempts');
        $created = 0;

        foreach ($candidatePairs as $pair) {
            $activeStudentIdsInPeriod = [];

            if (! empty($pair['batch_ids'])) {
                $resStudents = StudentResultV2::whereIn('batch_id', $pair['batch_ids'])
                    ->whereIn('user_id', $targetStudentIds)
                    ->distinct()
                    ->pluck('user_id')
                    ->all();
                foreach ($resStudents as $stId) {
                    $activeStudentIdsInPeriod[(int) $stId] = true;
                }
            }

            if (! empty($pair['exam_ids'])) {
                $cbtStudents = CbtAttempt::where('school_id', $schoolId)
                    ->whereIn('student_id', $targetStudentIds)
                    ->whereIn('exam_id', $pair['exam_ids'])
                    ->distinct()
                    ->pluck('student_id')
                    ->all();
                foreach ($cbtStudents as $stId) {
                    $activeStudentIdsInPeriod[(int) $stId] = true;
                }

                if ($hasOfflineAttempts) {
                    $offStudents = DB::table('offline_cbt_attempts')
                        ->where('school_id', $schoolId)
                        ->whereIn('student_id', $targetStudentIds)
                        ->whereIn('exam_id', $pair['exam_ids'])
                        ->distinct()
                        ->pluck('student_id')
                        ->all();
                    foreach ($offStudents as $stId) {
                        $activeStudentIdsInPeriod[(int) $stId] = true;
                    }
                }
            }

            foreach (array_keys($activeStudentIdsInPeriod) as $stId) {
                $key = "{$stId}:{$pair['session_id']}:{$pair['term_id']}";
                if (isset($existingKeys[$key])) {
                    continue;
                }

                $ent = StudentBillingEntitlement::firstOrCreate(
                    [
                        'school_id' => $schoolId,
                        'student_id' => $stId,
                        'session_id' => $pair['session_id'],
                        'term_id' => $pair['term_id'],
                    ],
                    [
                        'billing_mode' => $settings->payment_mode,
                        'status' => 'unpaid',
                        'source' => 'system',
                        'grace_until' => null,
                    ]
                );

                if ($settings->payment_mode === 'online') {
                    $this->syncOnlinePaidStatus($ent->fresh());
                }

                $existingKeys[$key] = true;
                $created++;
            }
        }

        return $created;
    }

    /**
     * Immediately synchronize billing period, student entitlements, past arrears assessment,
     * and offline term invoice whenever a school activates a term or academic session.
     */
    public function syncActivePeriodBilling(int $schoolId, ?int $actorId = null, string $source = 'term_activated'): array
    {
        [$session, $term] = $this->currentPeriod($schoolId);

        if (! $session || ! $term) {
            return ['synced' => false, 'reason' => 'No active academic session and term configured.'];
        }

        $period = $this->billingPeriodFor($schoolId, $session, $term, $actorId, $source);
        $legacy = $this->legacySubscriptionProtection($schoolId);

        if ($legacy['active']) {
            $this->deferOpenLegacyInvoices($schoolId, $legacy);
            return [
                'synced' => true,
                'legacy' => true,
                'period_id' => $period->id,
                'session_id' => $session->id,
                'term_id' => $term->id,
            ];
        }

        $activeStudents = $this->activeStudents($schoolId);
        $activeIds = $activeStudents->pluck('id')->all();

        $pastCreated = $this->ensurePastActivityEntitlements($schoolId, (int) $session->id, (int) $term->id, $activeIds);

        foreach ($activeIds as $stId) {
            $this->autoWaiveZeroActivityPastEntitlements($schoolId, (int) $stId, (int) $session->id, (int) $term->id);
            $this->ensureEntitlement($schoolId, (int) $stId, (int) $session->id, (int) $term->id);
        }

        $settings = $this->settingsForSchool($schoolId);
        $invoiceId = null;
        if ($settings->payment_mode === 'offline') {
            $invoice = $this->generateOfflineInvoice($schoolId, (int) $session->id, (int) $term->id, $actorId);
            $invoiceId = $invoice->id;
        }

        return [
            'synced' => true,
            'period_id' => $period->id,
            'session_id' => $session->id,
            'term_id' => $term->id,
            'active_students_count' => count($activeIds),
            'past_entitlements_created' => $pastCreated,
            'invoice_id' => $invoiceId,
        ];
    }

    protected function activeTemporaryAccess(int $schoolId, string $scope): ?SchoolBillingTemporaryAccess
    {
        return SchoolBillingTemporaryAccess::withoutGlobalScopes()
            ->where('school_id', $schoolId)
            ->where('status', 'active')
            ->where(function ($query) use ($scope) {
                $query->where('scope', $scope)->orWhere('scope', 'all');
            })
            ->where(function ($query) {
                $query->whereNull('starts_at')->orWhere('starts_at', '<=', now());
            })
            ->where('ends_at', '>', now())
            ->latest('ends_at')
            ->first();
    }

    public function billingPeriodFor(int $schoolId, AcademicSession $session, Term $term, ?int $actorId = null, string $source = 'system'): SchoolBillingPeriod
    {
        $policy = $this->policy();
        $academicStart = $term->start_date ?: $session->start_date;
        $eventDate = now()->startOfDay();
        $academicStartDate = $academicStart ? \Carbon\Carbon::parse($academicStart)->startOfDay() : null;
        $billingStart = $academicStartDate && $academicStartDate->lte($eventDate)
            ? $academicStartDate
            : $eventDate;
        $days = $this->settingsForSchool($schoolId)->payment_mode === 'online'
            ? (int) $policy->online_grace_days
            : (int) $policy->offline_grace_days;

        $flags = $this->billingPeriodFlags($academicStartDate, $eventDate, $source);

        $period = SchoolBillingPeriod::withoutGlobalScopes()->firstOrCreate(
            [
                'school_id' => $schoolId,
                'session_id' => $session->id,
                'term_id' => $term->id,
            ],
            [
                'academic_start_date' => $academicStart,
                'billing_started_at' => $billingStart,
                'billing_grace_ends_at' => $days > 0 ? $billingStart->copy()->addDays($days)->endOfDay() : null,
                'status' => 'active',
                'source' => $source,
                'term_activated_at' => $source === 'term_activated' ? now() : null,
                'first_protected_activity_at' => $source === 'protected_feature' ? now() : null,
                'locked_at' => now(),
                'locked_by' => $actorId,
                'created_by' => $actorId,
                'suspicious_flags' => $flags,
                'flagged_at' => ! empty($flags) ? now() : null,
                'meta' => [
                    'term_start_date' => $term->start_date,
                    'session_start_date' => $session->start_date,
                ],
            ]
        );

        $updates = [];
        $existingFlags = $period->suspicious_flags ?: [];
        $mergedFlags = array_values(array_unique(array_merge($existingFlags, $flags)));

        if ($source === 'term_activated' && ! $period->term_activated_at) {
            $updates['term_activated_at'] = now();
        }

        if ($source === 'protected_feature' && ! $period->first_protected_activity_at) {
            $updates['first_protected_activity_at'] = now();
        }

        if ($period->billing_started_at && $period->billing_started_at->gt($billingStart)) {
            $updates['billing_started_at'] = $billingStart;
            $updates['billing_grace_ends_at'] = $days > 0 ? $billingStart->copy()->addDays($days)->endOfDay() : null;
            $updates['source'] = $source;
            $mergedFlags[] = 'billing_start_moved_earlier_by_platform_event';
        }

        if ($period->academic_start_date && $academicStart && $period->academic_start_date->toDateString() !== $academicStartDate?->toDateString()) {
            $mergedFlags[] = 'term_start_changed_after_billing_period_created';
        }

        $mergedFlags = array_values(array_unique($mergedFlags));
        if ($mergedFlags !== $existingFlags) {
            $updates['suspicious_flags'] = $mergedFlags;
            $updates['flagged_at'] = now();
        }

        if ($updates) {
            $period->forceFill($updates)->save();
        }

        return $period->fresh();
    }

    protected function billingPeriodFlags($academicStartDate, $eventDate, string $source): array
    {
        $flags = [];

        if ($academicStartDate && $academicStartDate->gt($eventDate)) {
            $flags[] = 'declared_start_date_is_in_future';
        }

        if ($source === 'protected_feature' && $academicStartDate && $academicStartDate->gt($eventDate)) {
            $flags[] = 'protected_activity_before_declared_start_date';
        }

        if ($source === 'term_activated' && $academicStartDate && $academicStartDate->gt($eventDate)) {
            $flags[] = 'term_activated_before_declared_start_date';
        }

        return $flags;
    }

    protected function periodGraceUntil(int $schoolId, AcademicSession $session, Term $term, string $paymentMode, SchoolProfitBillingPolicy $policy)
    {
        $days = $paymentMode === 'online'
            ? (int) $policy->online_grace_days
            : (int) $policy->offline_grace_days;

        if ($days <= 0) {
            return null;
        }

        $billingPeriod = $this->billingPeriodFor($schoolId, $session, $term, null, 'protected_feature');

        if (! $billingPeriod->billing_grace_ends_at) {
            $billingPeriod->forceFill([
                'billing_grace_ends_at' => $billingPeriod->billing_started_at->copy()->addDays($days)->endOfDay(),
            ])->save();
        }

        return $billingPeriod->billing_grace_ends_at;
    }

    public function schoolCrudClearanceStatus(int $schoolId): array
    {
        [$session, $term] = $this->currentPeriod($schoolId);
        $settings = $this->settingsForSchool($schoolId);
        $policy = $this->policy();
        $legacy = $this->legacySubscriptionProtection($schoolId);

        if ($legacy['active']) {
            $this->deferOpenLegacyInvoices($schoolId, $legacy);

            return [
                'allowed' => true,
                'status' => 'legacy_subscription_honored',
                'payment_mode' => $settings->payment_mode,
                'blocked_invoices' => 0,
                'blocked_entitlements' => 0,
                'sample_students' => collect(),
                'coverage' => [
                    'current_total' => $this->activeStudents($schoolId)->count(),
                    'current_covered' => $this->activeStudents($schoolId)->count(),
                    'current_uncovered' => 0,
                    'coverage_percent' => 100,
                    'minimum_required_percent' => 100,
                    'grace_until' => $legacy['ends_at'] ?? null,
                    'grace_expired' => false,
                ],
                'legacy_subscription' => $legacy,
                'message' => $legacy['message'],
            ];
        }

        $override = $this->activeTemporaryAccess($schoolId, 'school_crud');

        if ($session && $term) {
            foreach ($this->activeStudents($schoolId) as $student) {
                $this->ensureEntitlement($schoolId, $student->id, $session->id, $term->id);
            }
        }

        $this->syncOpenInvoicesForSchool($schoolId);
        $this->syncCurrentPeriodEntitlementsWithSubscriptionPayments($schoolId);

        SchoolProfitTermInvoice::query()
            ->where('school_id', $schoolId)
            ->whereIn('status', ['issued', 'partial'])
            ->where('balance', '>', 0)
            ->whereNotNull('due_date')
            ->whereDate('due_date', '<', now()->toDateString())
            ->update(['status' => 'overdue']);

        $blockedInvoices = SchoolProfitTermInvoice::query()
            ->where('school_id', $schoolId)
            ->whereIn('status', ['issued', 'partial', 'overdue'])
            ->where('balance', '>', 0)
            ->count();

        $blockedEntitlementsQuery = StudentBillingEntitlement::query()
            ->where('school_id', $schoolId)
            ->whereNotIn('status', ['paid', 'override']);

        $blockedEntitlements = (clone $blockedEntitlementsQuery)->count();

        $currentTotal = 0;
        $currentCovered = 0;
        $currentUncovered = 0;
        $coveragePercent = 100;
        $graceUntil = null;
        $graceExpired = false;

        if ($session && $term) {
            $currentBase = StudentBillingEntitlement::query()
                ->where('school_id', $schoolId)
                ->where('session_id', $session->id)
                ->where('term_id', $term->id);

            $currentTotal = (clone $currentBase)->count();
            $currentCovered = (clone $currentBase)->whereIn('status', ['paid', 'override'])->count();
            $currentUncovered = max(0, $currentTotal - $currentCovered);
            $coveragePercent = $currentTotal > 0 ? round(($currentCovered / $currentTotal) * 100, 2) : 100;
            $graceUntil = $this->periodGraceUntil($schoolId, $session, $term, $settings->payment_mode, $policy);
            $graceExpired = $graceUntil ? now()->gt($graceUntil) : false;
        }

        $sampleStudents = StudentBillingEntitlement::query()
            ->join('users', 'users.id', '=', 'student_billing_entitlements.student_id')
            ->leftJoin('academic_sessions', 'academic_sessions.id', '=', 'student_billing_entitlements.session_id')
            ->leftJoin('terms', 'terms.id', '=', 'student_billing_entitlements.term_id')
            ->where('student_billing_entitlements.school_id', $schoolId)
            ->whereNotIn('student_billing_entitlements.status', ['paid', 'override'])
            ->orderByDesc('student_billing_entitlements.updated_at')
            ->limit(5)
            ->get([
                'users.firstname',
                'users.surname',
                'users.reg_no',
                'academic_sessions.name as session',
                'terms.name as term',
                'student_billing_entitlements.status',
            ]);

        if ($override) {
            return [
                'allowed' => true,
                'status' => 'temporary_access',
                'payment_mode' => $settings->payment_mode,
                'blocked_invoices' => $blockedInvoices,
                'blocked_entitlements' => $blockedEntitlements,
                'sample_students' => $sampleStudents,
                'coverage' => [
                    'current_total' => $currentTotal,
                    'current_covered' => $currentCovered,
                    'current_uncovered' => $currentUncovered,
                    'coverage_percent' => $coveragePercent,
                    'minimum_required_percent' => (int) $policy->online_minimum_coverage_percent,
                    'grace_until' => $graceUntil?->toDateTimeString(),
                    'grace_expired' => $graceExpired,
                ],
                'temporary_access' => $override,
                'message' => 'Temporary access is active.',
            ];
        }

        if ($settings->payment_mode === 'online') {
            $hasUncovered = $blockedEntitlements > 0 || $currentUncovered > 0;

            return [
                'allowed' => true,
                'status' => $hasUncovered ? 'student_level_enforcement' : 'clear',
                'payment_mode' => 'online',
                'blocked_invoices' => 0,
                'blocked_entitlements' => $blockedEntitlements,
                'sample_students' => $sampleStudents,
                'coverage' => [
                    'current_total' => $currentTotal,
                    'current_covered' => $currentCovered,
                    'current_uncovered' => $currentUncovered,
                    'coverage_percent' => $coveragePercent,
                    'minimum_required_percent' => (int) $policy->online_minimum_coverage_percent,
                    'grace_until' => $graceUntil?->toDateTimeString(),
                    'grace_expired' => $graceExpired,
                ],
                'message' => 'School operations are fully accessible. Student-specific academic actions (results entry, CBT, promotion) remain protected for uncovered students.',
            ];
        }

        $hasUncoveredOffline = $blockedInvoices > 0 || $blockedEntitlements > 0;

        return [
            'allowed' => true,
            'status' => $hasUncoveredOffline ? 'student_level_enforcement' : ($graceExpired ? 'clear' : 'grace_period_active'),
            'payment_mode' => 'offline',
            'blocked_invoices' => $blockedInvoices,
            'blocked_entitlements' => $blockedEntitlements,
            'sample_students' => $sampleStudents,
            'coverage' => [
                'current_total' => $currentTotal,
                'current_covered' => $currentCovered,
                'current_uncovered' => $currentUncovered,
                'coverage_percent' => $coveragePercent,
                'minimum_required_percent' => 100,
                'grace_until' => $graceUntil?->toDateTimeString(),
                'grace_expired' => $graceExpired,
            ],
            'message' => 'School operations are fully accessible. Student-specific academic actions (results entry, CBT, promotion) remain protected for uncovered students.',
        ];
    }

    public function dashboard(int $schoolId): array
    {
        [$session, $term] = $this->currentPeriod($schoolId);
        $settings = $this->settingsForSchool($schoolId);
        $billingProfile = $this->billingProfile($schoolId);
        $legacy = $this->legacySubscriptionProtection($schoolId);

        if (! $session || ! $term) {
            return [
                'settings' => $settings,
                'period' => null,
                'summary' => ['total' => 0, 'paid' => 0, 'unpaid' => 0, 'grace' => 0, 'waived' => 0, 'override' => 0],
                'package' => $billingProfile['package'],
                'price_per_student' => $billingProfile['price_per_student'],
                'active_student_count' => $billingProfile['active_student_count'],
                'billable_student_count' => $billingProfile['billable_student_count'],
                'student_limit' => $billingProfile['student_limit'],
                'current_invoice_amount' => $billingProfile['current_invoice_amount'],
                'next_billing_estimate_amount' => $billingProfile['current_invoice_amount'],
                'revenue_model' => $billingProfile['revenue_model'],
                'legacy_subscription' => $legacy['active'] ? $legacy : null,
                'online_collection' => $this->onlineCollectionSummary($schoolId, null, null),
                'unpaid_students' => [],
                'invoice' => null,
                'transition_invoice' => $this->transitionInvoiceForSchool($schoolId),
                'switch_check' => $this->canSwitchPaymentMode($schoolId),
            ];
        }

        if ($legacy['active']) {
            $this->deferOpenLegacyInvoices($schoolId, $legacy);
            $activeStudentCount = $this->activeStudents($schoolId)->count();

            return [
                'settings' => $settings,
                'period' => ['session_id' => $session->id, 'session' => $session->name, 'term_id' => $term->id, 'term' => $term->name],
                'package' => $billingProfile['package'],
                'price_per_student' => $billingProfile['price_per_student'],
                'active_student_count' => $billingProfile['active_student_count'],
                'billable_student_count' => $billingProfile['billable_student_count'],
                'student_limit' => $billingProfile['student_limit'],
                'current_invoice_amount' => $billingProfile['current_invoice_amount'],
                'next_billing_estimate_amount' => $billingProfile['current_invoice_amount'],
                'revenue_model' => $billingProfile['revenue_model'],
                'legacy_subscription' => $legacy,
                'online_collection' => $this->onlineCollectionSummary($schoolId, $session->id, $term->id),
                'current_period_online_collected_amount' => 0,
                'current_period_invoice_paid_amount' => 0,
                'current_period_subscription_credit_amount' => 0,
                'current_period_paid_amount' => 0,
                'current_period_balance_amount' => 0,
                'subscription_paid_amount' => 0,
                'outstanding_amount' => 0,
                'summary' => [
                    'total' => $activeStudentCount,
                    'paid' => $activeStudentCount,
                    'unpaid' => 0,
                    'grace' => 0,
                    'waived' => 0,
                    'override' => 0,
                ],
                'unpaid_students' => [],
                'invoice' => null,
                'transition_invoice' => null,
                'switch_check' => [
                    'can_switch' => true,
                    'outstanding_invoices' => 0,
                    'unpaid_entitlements' => 0,
                    'transition_invoice' => null,
                    'message' => $legacy['message'],
                ],
            ];
        }

        foreach ($this->activeStudents($schoolId) as $student) {
            $this->ensureEntitlement($schoolId, $student->id, $session->id, $term->id);
        }

        $subscriptionPaidAmount = 0.0;
        $outstandingAmount = (float) $billingProfile['current_invoice_amount'];
        $subscriptionCreditAmount = 0.0;

$summaryBase = StudentBillingEntitlement::query()
    ->where('student_billing_entitlements.school_id', $schoolId)
    ->where('student_billing_entitlements.session_id', $session->id)
    ->where('student_billing_entitlements.term_id', $term->id);

$summary = [
    'total' => (clone $summaryBase)->count(),
    'paid' => (clone $summaryBase)->where('status', 'paid')->count(),
    'unpaid' => (clone $summaryBase)->where('status', 'unpaid')->count(),
    'grace' => (clone $summaryBase)->where('status', 'grace')->count(),
    'waived' => (clone $summaryBase)->where('status', 'waived')->count(),
    'override' => (clone $summaryBase)->where('status', 'override')->count(),
];

$currentPeriodOnlineCollectedAmount = (float) $this->onlineCollectionSummary($schoolId, $session->id, $term->id)['current_period_collected_amount'];
$currentPeriodInvoicePaidAmount = $this->currentPeriodInvoicePaymentAmount($schoolId, $session->id, $term->id);
$currentPeriodPaidAmount = min(
    (float) $billingProfile['current_invoice_amount'],
    $currentPeriodOnlineCollectedAmount + $currentPeriodInvoicePaidAmount
);
$currentPeriodBalanceAmount = max(0, (float) $billingProfile['current_invoice_amount'] - $currentPeriodPaidAmount);

$unpaid = StudentBillingEntitlement::query()
    ->join('users', 'users.id', '=', 'student_billing_entitlements.student_id')
    ->leftJoin('student_classes', 'student_classes.id', '=', 'users.level_id')
    ->where('student_billing_entitlements.school_id', $schoolId)
    ->where('student_billing_entitlements.session_id', $session->id)
    ->where('student_billing_entitlements.term_id', $term->id)
    ->whereIn('student_billing_entitlements.status', ['unpaid', 'grace'])
    ->orderBy('users.surname')
    ->limit(100)
    ->get([
        'student_billing_entitlements.id',
        'student_billing_entitlements.status',
        'student_billing_entitlements.grace_until',
        'users.firstname',
        'users.surname',
        'users.reg_no',
        'student_classes.name as class_name',
    ]);
    
        $invoice = SchoolProfitTermInvoice::where([
            'school_id' => $schoolId,
            'session_id' => $session->id,
            'term_id' => $term->id,
            'billing_mode' => 'offline',
        ])->first();

        if ($invoice) {
            $invoice = $this->syncInvoiceWithSubscriptionPayments($invoice);
        }

        return [
            'settings' => $settings,
            'period' => ['session_id' => $session->id, 'session' => $session->name, 'term_id' => $term->id, 'term' => $term->name],
            'package' => $billingProfile['package'],
            'price_per_student' => $billingProfile['price_per_student'],
            'active_student_count' => $billingProfile['active_student_count'],
            'billable_student_count' => $billingProfile['billable_student_count'],
            'student_limit' => $billingProfile['student_limit'],
            'current_invoice_amount' => $billingProfile['current_invoice_amount'],
            'revenue_model' => $billingProfile['revenue_model'],
            'online_collection' => $this->onlineCollectionSummary($schoolId, $session->id, $term->id),
            'current_period_online_collected_amount' => $currentPeriodOnlineCollectedAmount,
            'current_period_invoice_paid_amount' => min($currentPeriodInvoicePaidAmount, max(0, (float) $billingProfile['current_invoice_amount'] - $currentPeriodOnlineCollectedAmount)),
            'current_period_subscription_credit_amount' => $subscriptionCreditAmount,
            'current_period_paid_amount' => $currentPeriodPaidAmount,
            'current_period_balance_amount' => $currentPeriodBalanceAmount,
            'subscription_paid_amount' => min((float) $billingProfile['current_invoice_amount'], $subscriptionPaidAmount),
            'outstanding_amount' => $settings->payment_mode === 'online' ? $currentPeriodBalanceAmount : $outstandingAmount,
            'summary' => $summary,
            'unpaid_students' => $unpaid,
            'invoice' => $invoice,
            'transition_invoice' => $this->transitionInvoiceForSchool($schoolId),
            'switch_check' => $this->canSwitchPaymentMode($schoolId),
        ];
    }

    protected function transitionInvoiceForSchool(int $schoolId): ?SchoolProfitTermInvoice
    {
        return SchoolProfitTermInvoice::where('school_id', $schoolId)
            ->where('invoice_type', 'online_to_offline_transition')
            ->whereIn('status', ['issued', 'partial', 'overdue'])
            ->where('balance', '>', 0)
            ->latest()
            ->first();
    }

    public function ensureEntitlement(int $schoolId, int $studentId, int $sessionId, int $termId): StudentBillingEntitlement
    {
        $settings = $this->settingsForSchool($schoolId);

        $entitlement = StudentBillingEntitlement::firstOrCreate(
            [
                'school_id' => $schoolId,
                'student_id' => $studentId,
                'session_id' => $sessionId,
                'term_id' => $termId,
            ],
            [
                'billing_mode' => $settings->payment_mode,
                'status' => $settings->grace_days > 0 ? 'grace' : 'unpaid',
                'source' => 'system',
                'grace_until' => $settings->grace_days > 0 ? now()->addDays((int) $settings->grace_days) : null,
            ]
        );

        if ($entitlement->billing_mode !== $settings->payment_mode && in_array($entitlement->status, ['unpaid', 'grace'], true)) {
            $entitlement->update(['billing_mode' => $settings->payment_mode]);
        }

        if ($settings->payment_mode === 'online') {
            $this->syncOnlinePaidStatus($entitlement->fresh());
        }

        return $entitlement->fresh();
    }

    protected function syncOnlinePaidStatus(StudentBillingEntitlement $entitlement): void
    {
        $studentFee = StudentFee::where([
            'school_id' => $entitlement->school_id,
            'student_id' => $entitlement->student_id,
            'session_id' => $entitlement->session_id,
            'term_id' => $entitlement->term_id,
        ])->whereHas('payments', fn ($q) => $q->where('status', 'success')->where('platform_fee', '>', 0))
            ->first();

        if ($studentFee) {
            $entitlement->update([
                'status' => 'paid',
                'source' => 'online_fee',
                'student_fee_id' => $studentFee->id,
                'covered_at' => now(),
                'grace_until' => null,
            ]);
        }
    }

    protected function onlineCollectionSummary(int $schoolId, ?int $sessionId, ?int $termId): array
    {
        $base = Payment::query()
            ->join('student_fees', 'student_fees.id', '=', 'payments.student_fee_id')
            ->where('payments.school_id', $schoolId)
            ->where('payments.status', 'success')
            ->where('payments.platform_fee', '>', 0);

        $current = (clone $base)
            ->when($sessionId, fn ($query) => $query->where('student_fees.session_id', $sessionId))
            ->when($termId, fn ($query) => $query->where('student_fees.term_id', $termId));

        $recent = (clone $base)
            ->orderByDesc('payments.created_at')
            ->limit(5)
            ->get([
                'payments.id',
                'payments.reference',
                'payments.platform_fee',
                'payments.created_at',
                'student_fees.student_id',
                'student_fees.session_id',
                'student_fees.term_id',
            ]);

        return [
            'current_period_collected_amount' => (float) (clone $current)->sum('payments.platform_fee'),
            'current_period_collected_count' => (int) (clone $current)->distinct('payments.student_fee_id')->count('payments.student_fee_id'),
            'total_collected_amount' => (float) (clone $base)->sum('payments.platform_fee'),
            'total_collected_count' => (int) (clone $base)->distinct('payments.student_fee_id')->count('payments.student_fee_id'),
            'recent' => $recent,
        ];
    }

    protected function currentPeriodInvoicePaymentAmount(int $schoolId, int $sessionId, int $termId): float
    {
        $invoices = SchoolProfitTermInvoice::query()
            ->where('school_id', $schoolId)
            ->where('session_id', $sessionId)
            ->where('term_id', $termId)
            ->get(['id', 'amount_due']);

        if ($invoices->isEmpty()) {
            return 0.0;
        }

        return (float) $invoices->sum(function (SchoolProfitTermInvoice $invoice) {
            $paid = SchoolProfitInvoicePayment::query()
                ->where('invoice_id', $invoice->id)
                ->where('status', 'successful')
                ->sum('amount');

            return min((float) $invoice->amount_due, (float) $paid);
        });
    }

    protected function allocateInvoicePayment(SchoolProfitTermInvoice $invoice): void
    {
        $invoiceType = $invoice->invoice_type ?? 'term_invoice';
        $isFullPaid = $invoice->status === 'paid'
            || ((float) $invoice->amount_due > 0 && (float) $invoice->balance <= 0);

        $activeStudentsById = $this->applyActiveStudentFilter(
            User::where('school_id', $invoice->school_id)
        )->get(['id', 'level_id'])->keyBy('id');

        if ($activeStudentsById->isEmpty()) {
            return;
        }

        if ($invoiceType === 'online_to_offline_transition') {
            $ids = collect($invoice->meta['uncovered_entitlement_ids'] ?? [])
                ->filter()
                ->values();

            if ($ids->isEmpty()) {
                return;
            }

            $entitlements = StudentBillingEntitlement::where('school_id', $invoice->school_id)
                ->whereIn('id', $ids)
                ->whereIn('student_id', $activeStudentsById->keys())
                ->orderBy('id')
                ->get();

            $this->allocateEntitlementPool($invoice, $entitlements, $activeStudentsById, $isFullPaid);

            return;
        }

        $query = StudentBillingEntitlement::where('school_id', $invoice->school_id)
            ->where('session_id', $invoice->session_id)
            ->whereIn('student_id', $activeStudentsById->keys())
            ->orderBy('id');

        if ($invoiceType === 'session_invoice') {
            $query->where('billing_mode', 'offline');
        } else {
            $query->where('term_id', $invoice->term_id);
        }

        $this->allocateEntitlementPool($invoice, $query->get(), $activeStudentsById, $isFullPaid);
    }

    /**
     * Sum recorded or computed platform fees across paid entitlements.
     */
    protected function sumPaidEntitlementFees(int $schoolId, $entitlements, $activeStudentsById): float
    {
        $total = 0.0;
        foreach ($entitlements as $entitlement) {
            $total += $this->effectiveEntitlementFee($schoolId, $entitlement, $activeStudentsById);
        }

        return $total;
    }

    /**
     * Resolve the fee value for a single entitlement, preferring the stored amount.
     */
    protected function effectiveEntitlementFee(
        int $schoolId,
        StudentBillingEntitlement $entitlement,
        $activeStudentsById,
        ?float $computedFee = null
    ): float {
        $meta = is_array($entitlement->meta) ? $entitlement->meta : [];
        $recordedFee = $meta['fee_amount'] ?? $meta['allocated_fee_amount'] ?? null;
        if (is_numeric($recordedFee) && (float) $recordedFee > 0) {
            return (float) $recordedFee;
        }

        if ($computedFee !== null) {
            return $computedFee;
        }

        $student = $activeStudentsById->get($entitlement->student_id);

        return (float) $this->pricePerStudentForSchool(
            $schoolId,
            $student ? (int) ($student->level_id ?? 0) : null,
            (int) $entitlement->student_id
        );
    }

    protected function allocateEntitlementPool(
        SchoolProfitTermInvoice $invoice,
        $entitlements,
        $activeStudentsById,
        bool $isFullPaid
    ): void {
        $alreadyCoveredAmount = 0.0;
        $unpaidEntitlements = [];

        foreach ($entitlements as $entitlement) {
            $student = $activeStudentsById->get($entitlement->student_id);
            $fee = (float) $this->pricePerStudentForSchool(
                (int) $invoice->school_id,
                $student ? (int) ($student->level_id ?? 0) : null,
                (int) $entitlement->student_id
            );

            $meta = is_array($entitlement->meta) ? $entitlement->meta : [];
            $hasClearedMeta = ! empty($meta['cleared_via'])
                || ! empty($meta['cleared_at'])
                || ! empty($meta['reference_id']);

            if ($entitlement->status === 'paid' || $hasClearedMeta) {
                // Never revoke an already-paid/cleared entitlement; deduct its recorded fee from invoice amount_paid.
                $alreadyCoveredAmount += $this->effectiveEntitlementFee(
                    (int) $invoice->school_id,
                    $entitlement,
                    $activeStudentsById,
                    $fee
                );
                continue;
            }

            if ($entitlement->status === 'override') {
                continue;
            }

            $unpaidEntitlements[] = [$entitlement, $fee, $meta];
        }

        $remainingFunds = max(0.0, (float) $invoice->amount_paid - $alreadyCoveredAmount);

        foreach ($unpaidEntitlements as [$entitlement, $fee, $meta]) {
            if (! $isFullPaid && ($fee <= 0 || ($remainingFunds + 0.01) < $fee)) {
                continue;
            }

            if (! $isFullPaid) {
                $remainingFunds = max(0.0, $remainingFunds - $fee);
            }

            $entitlement->update([
                'status' => 'paid',
                'source' => 'offline_invoice',
                'invoice_id' => $invoice->id,
                'covered_at' => now(),
                'grace_until' => null,
                'meta' => array_merge($meta, [
                    'allocated_fee_amount' => $fee,
                    'allocated_from_invoice_id' => $invoice->id,
                ]),
            ]);
        }
    }

    protected function syncInvoiceWithSubscriptionPayments(SchoolProfitTermInvoice $invoice): SchoolProfitTermInvoice
    {
        return $invoice->fresh();
    }

    public function activeSubscriptionRevenueCoverage(int $schoolId): array
    {
        return $this->legacySubscriptionProtection($schoolId);
    }

    protected function legacySubscriptionProtection(int $schoolId): array
    {
        return ['active' => false];
    }

    protected function isRevenueCoveringSubscription(Subscription $subscription): bool
    {
        if ($subscription->ends_at && $subscription->ends_at->lte(now())) {
            return false;
        }

        $planName = strtolower((string) ($subscription->plan?->name ?? ''));

        return str_contains($planName, 'legacy plus')
            || str_contains($planName, 'gradequestplus')
            || str_contains($planName, 'gradequest plus');
    }

    protected function subscriptionRevenueCoveragePayload(Subscription $subscription, string $status): array
    {
        return [
            'active' => true,
            'status' => $status,
            'subscription_id' => $subscription->id,
            'plan_id' => $subscription->subscription_plan_id,
            'plan_name' => $subscription->plan?->name,
            'starts_at' => $subscription->starts_at?->toDateTimeString(),
            'ends_at' => $subscription->ends_at?->toDateTimeString(),
            'message' => 'Active package subscription covers platform access for this billing period.',
        ];
    }

    protected function deferOpenLegacyInvoices(int $schoolId, array $legacy): void
    {
        SchoolProfitTermInvoice::query()
            ->where('school_id', $schoolId)
            ->where('invoice_type', 'term_invoice')
            ->whereIn('status', ['issued', 'partial', 'overdue'])
            ->get()
            ->each(function (SchoolProfitTermInvoice $invoice) use ($legacy) {
                $meta = $invoice->meta ?: [];
                $meta['legacy_subscription_protection'] = $legacy;
                $meta['deferred_reason'] = 'Existing subscription is honored until expiry.';

                $invoice->update([
                    'status' => 'cancelled',
                    'balance' => 0,
                    'meta' => $meta,
                ]);
            });
    }

    protected function subscriptionPaidAmountForSchool(int $schoolId): float
    {
        return 0.0;
    }

    protected function applyActiveStudentFilter($query)
    {
        return $query
            ->whereRaw('LOWER(role) = ?', ['student'])
            ->where('status', 1)
            ->where(function ($q) {
                $q->whereNull('student_status')
                    ->orWhereRaw("LOWER(TRIM(student_status)) = ?", ['active']);
            });
    }

    protected function activeStudents(int $schoolId)
    {
        return $this->applyActiveStudentFilter(User::where('school_id', $schoolId))
            ->orderBy('surname')
            ->orderBy('firstname')
            ->get(['id', 'firstname', 'surname', 'reg_no', 'level_id']);
    }

    public function platformFeeAmount(): int
    {
        return (int) round($this->policy()->standard_cbt_tier_price_per_student ?? ($this->policy()->platform_fee_per_student ?? 500.00));
    }

    public function promoCoverageForSchool(int $schoolId): ?array
    {
        $globalPolicy = $this->policy();
        if (! ($globalPolicy->promo_enabled ?? false)) {
            return null;
        }

        if ($globalPolicy->promo_starts_at && now()->lt($globalPolicy->promo_starts_at)) {
            return null;
        }
        if ($globalPolicy->promo_ends_at && now()->gt($globalPolicy->promo_ends_at)) {
            return null;
        }

        if ($globalPolicy->promo_max_claims && ($globalPolicy->promo_claims_count ?? 0) >= $globalPolicy->promo_max_claims) {
            return null;
        }

        $school = SchoolSetting::find($schoolId);
        $rawPolicy = $school?->fee_access_policy;
        $policyArray = is_array($rawPolicy) ? $rawPolicy : (json_decode((string) $rawPolicy, true) ?: []);
        $tier = $policyArray['active_edition_tier'] ?? ($school?->active_edition_tier ?: 'standard_cbt');

        $targetTier = (string) ($globalPolicy->promo_target_tier ?? 'all');
        if ($targetTier !== 'all' && $targetTier !== $tier) {
            return null;
        }

        $minStudents = (int) ($globalPolicy->promo_min_students ?? 0);
        $studentCount = $this->activeStudents($schoolId)->count();
        if ($minStudents > 0 && $studentCount < $minStudents) {
            return null;
        }

        $discountPercent = (float) ($globalPolicy->promo_discount_percent ?? 100.00);

        return [
            'active' => true,
            'title' => $globalPolicy->promo_title ?: 'SchoolProfit Launch Offer',
            'description' => $globalPolicy->promo_description ?: 'Platform Fee Waiver for Qualifying Schools',
            'discount_percent' => $discountPercent,
            'bonus_days' => (int) ($globalPolicy->promo_bonus_days ?? 365),
            'target_tier' => $targetTier,
        ];
    }

    /**
     * Check if CBT is disabled for a specific class in this school.
     */
    public function isClassCbtDisabled(int $schoolId, ?int $classId): bool
    {
        if (! $classId || $classId <= 0) {
            return false;
        }

        $school = SchoolSetting::find($schoolId);
        $rawPolicy = $school?->fee_access_policy;
        $policyArray = is_array($rawPolicy) ? $rawPolicy : (json_decode((string) $rawPolicy, true) ?: []);
        $disabledIds = array_map('intval', (array) ($policyArray['cbt_disabled_class_ids'] ?? []));

        if (in_array((int) $classId, $disabledIds, true)) {
            return true;
        }

        $class = StudentClass::where('school_id', $schoolId)->find($classId);
        if ($class && ! $class->isCbtEnabled($disabledIds)) {
            return true;
        }

        return false;
    }

    public function pricePerStudentForSchool(int $schoolId, ?int $classId = null, ?int $studentId = null): float
    {
        $school = SchoolSetting::find($schoolId);
        $rawPolicy = $school?->fee_access_policy;
        $policyArray = is_array($rawPolicy) ? $rawPolicy : (json_decode((string) $rawPolicy, true) ?: []);

        $tier = $policyArray['active_edition_tier'] ?? ($school?->active_edition_tier ?: 'standard_cbt');

        $globalPolicy = $this->policy();
        // Basic Plan platform fee rate is 500 naira per student
        $basicPrice = (float) ($globalPolicy->basic_tier_price_per_student ?? 500.00);
        if ($basicPrice < 500.00) {
            $basicPrice = 500.00;
        }
        $cbtPrice = (float) ($globalPolicy->standard_cbt_tier_price_per_student ?? ($globalPolicy->platform_fee_per_student ?? 1000.00));
        $annualMultiplier = (float) ($globalPolicy->annual_full_session_multiplier ?? 3.00);
        $annualDiscount = (float) ($globalPolicy->annual_session_discount_percent ?? 0.00);

        if (! $classId && $studentId) {
            $student = User::where('school_id', $schoolId)->find($studentId);
            $classId = (int) ($student?->level_id ?? 0);
        }

        // If this class has CBT disabled in a Full CBT Package, charge according to the Basic Plan rate (500 per student)
        $isClassCbtDisabled = $classId && $this->isClassCbtDisabled($schoolId, $classId);

        $basePrice = match ($tier) {
            'basic_result' => $basicPrice,
            'annual_full_session' => $isClassCbtDisabled
                ? $basicPrice
                : round($cbtPrice * $annualMultiplier * (1 - ($annualDiscount / 100)), 2),
            default => $isClassCbtDisabled ? $basicPrice : $cbtPrice,
        };

        $promo = $this->promoCoverageForSchool($schoolId);
        if ($promo && ($promo['discount_percent'] ?? 0) > 0) {
            $discount = min(100, (float) $promo['discount_percent']);
            return round($basePrice * (1 - ($discount / 100)), 2);
        }

        return $basePrice;
    }

    public function clearStudentFromWallet(int $schoolId, int $studentId, int $sessionId, int $termId, ?int $actorId = null): array
    {
        $student = User::where('school_id', $schoolId)->findOrFail($studentId);
        $feePerStudent = (float) $this->pricePerStudentForSchool($schoolId, (int) ($student->level_id ?? 0), (int) $studentId);
        $student = User::where('school_id', $schoolId)->findOrFail($studentId);
        $session = AcademicSession::where('school_id', $schoolId)->findOrFail($sessionId);
        $term = Term::where('school_id', $schoolId)->findOrFail($termId);

        // Validate 70% minimum population coverage
        $coverageCheck = $this->validateMinimumCoverageForClearance($schoolId, [$studentId], $sessionId, $termId);
        if (!$coverageCheck['allowed']) {
            throw new \RuntimeException($coverageCheck['message']);
        }

        // 1. Auto-waive zero-activity past periods
        $this->autoWaiveZeroActivityPastEntitlements($schoolId, $studentId, $sessionId, $termId);

        // 2. Ensure current period entitlement
        $this->ensureEntitlement($schoolId, $studentId, $sessionId, $termId);

        // 3. Find eligible unpaid entitlements for this student (past arrears + current)
        $unpaidEntitlements = StudentBillingEntitlement::query()
            ->leftJoin('academic_sessions', 'academic_sessions.id', '=', 'student_billing_entitlements.session_id')
            ->leftJoin('terms', 'terms.id', '=', 'student_billing_entitlements.term_id')
            ->where('student_billing_entitlements.school_id', $schoolId)
            ->where('student_billing_entitlements.student_id', $studentId)
            ->whereNotIn('student_billing_entitlements.status', ['paid', 'override'])
            ->where(function ($q) use ($sessionId, $termId) {
                $q->where(function ($sub) use ($sessionId, $termId) {
                    $sub->where('student_billing_entitlements.session_id', $sessionId)
                        ->where('student_billing_entitlements.term_id', $termId);
                })->orWhere(function ($sub) use ($sessionId, $termId) {
                    $sub->where('student_billing_entitlements.session_id', '<', $sessionId)
                        ->orWhere(function ($sub2) use ($sessionId, $termId) {
                            $sub2->where('student_billing_entitlements.session_id', $sessionId)
                                 ->where('student_billing_entitlements.term_id', '<', $termId);
                        });
                });
            })
            ->get([
                'student_billing_entitlements.id',
                'student_billing_entitlements.session_id',
                'student_billing_entitlements.term_id',
                'academic_sessions.name as session_name',
                'terms.name as term_name',
            ]);

        $slotCount = $unpaidEntitlements->count();
        $wallet = DB::table('wallets')->where('school_id', $schoolId)->first();
        $currentWalletBalance = (float) ($wallet?->balance ?? 0);

        if ($slotCount === 0) {
            return [
                'success' => true,
                'message' => "Student {$student->firstname} {$student->surname} is already cleared across all academic periods.",
                'wallet_balance' => $currentWalletBalance,
                'fee_paid' => 0,
            ];
        }

        $totalFee = $slotCount * $feePerStudent;
        if ($currentWalletBalance < $totalFee) {
            throw new \RuntimeException("Insufficient school wallet balance. Total fee required is ₦" . number_format($totalFee, 2) . " for {$slotCount} academic period(s), but current balance is ₦" . number_format($currentWalletBalance, 2) . ". Please top up your wallet.");
        }

        $breakdownItems = $unpaidEntitlements->map(function ($ent) use ($sessionId, $termId, $feePerStudent) {
            $isCurrent = ((int)$ent->session_id === (int)$sessionId && (int)$ent->term_id === (int)$termId);
            $type = $isCurrent ? 'Current Period' : 'Past Arrears';
            return ($ent->session_name ?? 'Session') . ' ' . ($ent->term_name ?? 'Term') . ' (₦' . number_format($feePerStudent, 2) . " {$type})";
        })->implode(', ');

        $referenceId = 'clear_std_' . $studentId . '_' . Str::random(8);
        $description = "SchoolProfit Student Clearance (₦" . number_format($totalFee, 2) . "): {$student->firstname} {$student->surname} ({$student->reg_no}) - [{$breakdownItems}]";

        app(WalletService::class)->debitSchoolWalletOrFail(
            $schoolId,
            $totalFee,
            $actorId ?? (int) $student->id,
            $description,
            $referenceId
        );

        foreach ($unpaidEntitlements as $ent) {
            StudentBillingEntitlement::where('id', $ent->id)->update([
                'status' => 'paid',
                'source' => 'wallet',
                'covered_at' => now(),
                'grace_until' => null,
                'meta' => [
                    'cleared_via' => 'wallet',
                    'fee_amount' => $feePerStudent,
                    'cleared_by' => $actorId,
                    'cleared_at' => now()->toIso8601String(),
                    'reference_id' => $referenceId,
                ],
            ]);
        }

        $wallet = DB::table('wallets')->where('school_id', $schoolId)->first();

        return [
            'success' => true,
            'message' => "Student {$student->firstname} {$student->surname} successfully cleared for {$slotCount} academic period(s) (Total: ₦" . number_format($totalFee, 2) . "). Breakdown: {$breakdownItems}.",
            'wallet_balance' => (float) ($wallet?->balance ?? 0),
            'fee_paid' => $totalFee,
            'cleared_periods_count' => $slotCount,
            'breakdown' => $breakdownItems,
        ];
    }

    /**
     * Build a [level_id => fee] lookup map so mixed CBT / Basic classes are priced accurately.
     */
    private function studentLevelPriceMap(int $schoolId, iterable $levelIds): array
    {
        $uniqueLevels = collect($levelIds)
            ->map(fn ($id) => (int) ($id ?? 0))
            ->unique()
            ->values();

        if (! $uniqueLevels->contains(0)) {
            $uniqueLevels->push(0);
        }

        $map = [];
        foreach ($uniqueLevels as $levelId) {
            $map[$levelId] = (float) $this->pricePerStudentForSchool($schoolId, $levelId > 0 ? $levelId : null);
        }

        return $map;
    }

    public function clearClassFromWallet(int $schoolId, int $classId, int $sessionId, int $termId, ?int $actorId = null): array
    {
        $feePerStudent = (float) $this->pricePerStudentForSchool($schoolId, $classId);
        $session = AcademicSession::where('school_id', $schoolId)->findOrFail($sessionId);
        $term = Term::where('school_id', $schoolId)->findOrFail($termId);
        $class = StudentClass::where('school_id', $schoolId)->findOrFail($classId);

        $students = $this->applyActiveStudentFilter(
            User::where('school_id', $schoolId)->where('level_id', $classId)
        )->get();

        $unpaidStudents = [];
        foreach ($students as $student) {
            $entitlement = $this->ensureEntitlement($schoolId, $student->id, $sessionId, $termId);
            if (!in_array($entitlement->status, ['paid', 'override'], true)) {
                $unpaidStudents[] = $student;
            }
        }

        $count = count($unpaidStudents);
        if ($count === 0) {
            return [
                'success' => true,
                'message' => "All students in {$class->name} are already cleared for {$session->name} {$term->name}.",
                'cleared_count' => 0,
                'total_fee' => 0,
                'wallet_balance' => (float) (DB::table('wallets')->where('school_id', $schoolId)->value('balance') ?? 0),
            ];
        }

        // Validate 70% minimum population coverage
        $coverageCheck = $this->validateMinimumCoverageForClearance($schoolId, collect($unpaidStudents)->pluck('id')->all(), $sessionId, $termId);
        if (!$coverageCheck['allowed']) {
            throw new \RuntimeException($coverageCheck['message']);
        }

        $totalFee = $count * $feePerStudent;
        $referenceId = 'clear_cls_' . $classId . '_s' . $sessionId . '_t' . $termId . '_' . Str::random(6);
        $description = "Class Bulk Clearance ({$count} students @ ₦" . number_format($feePerStudent, 2) . "): {$class->name} - {$session->name} ({$term->name})";

        app(WalletService::class)->debitSchoolWalletOrFail(
            $schoolId,
            $totalFee,
            $actorId ?? 0,
            $description,
            $referenceId
        );

        foreach ($unpaidStudents as $student) {
            $ent = $this->ensureEntitlement($schoolId, $student->id, $sessionId, $termId);
            $ent->update([
                'status' => 'paid',
                'source' => 'wallet',
                'covered_at' => now(),
                'grace_until' => null,
                'meta' => array_merge($ent->meta ?: [], [
                    'cleared_via' => 'wallet_class_bulk',
                    'fee_amount' => $feePerStudent,
                    'class_id' => $classId,
                    'cleared_by' => $actorId,
                    'cleared_at' => now()->toIso8601String(),
                    'reference_id' => $referenceId,
                ]),
            ]);
        }

        $wallet = DB::table('wallets')->where('school_id', $schoolId)->first();

        return [
            'success' => true,
            'message' => "Successfully cleared {$count} students in {$class->name} for {$session->name} {$term->name}.",
            'cleared_count' => $count,
            'total_fee' => $totalFee,
            'fee_per_student' => $feePerStudent,
            'wallet_balance' => (float) ($wallet?->balance ?? 0),
        ];
    }

    public function clearSchoolTermFromWallet(int $schoolId, int $sessionId, int $termId, ?int $actorId = null): array
    {
        $feePerStudent = (float) $this->pricePerStudentForSchool($schoolId);
        $session = AcademicSession::where('school_id', $schoolId)->findOrFail($sessionId);
        $term = Term::where('school_id', $schoolId)->findOrFail($termId);
        $school = SchoolSetting::findOrFail($schoolId);

        $students = User::where('school_id', $schoolId)
            ->whereRaw('LOWER(role) = ?', ['student'])
            ->where('status', 1)
            ->get();

        $feeMap = $this->studentLevelPriceMap($schoolId, $students->pluck('level_id'));
        $unpaidItems = [];
        $clearedStudentIdsMap = [];
        $currentSlots = 0;
        $arrearsSlots = 0;
        $totalFee = 0.0;

        foreach ($students as $student) {
            $studentFee = (float) ($feeMap[(int) ($student->level_id ?? 0)] ?? $feePerStudent);
            $this->autoWaiveZeroActivityPastEntitlements($schoolId, (int) $student->id, $sessionId, $termId);
            $this->ensureEntitlement($schoolId, $student->id, $sessionId, $termId);

            $studentUnpaid = StudentBillingEntitlement::query()
                ->where('school_id', $schoolId)
                ->where('student_id', $student->id)
                ->whereNotIn('status', ['paid', 'override'])
                ->where(function ($q) use ($sessionId, $termId) {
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
                })
                ->get();

            foreach ($studentUnpaid as $ent) {
                $unpaidItems[] = ['entitlement' => $ent, 'fee' => $studentFee];
                $totalFee += $studentFee;
                $clearedStudentIdsMap[(int) $student->id] = true;
                if ((int) $ent->session_id === $sessionId && (int) $ent->term_id === $termId) {
                    $currentSlots++;
                } else {
                    $arrearsSlots++;
                }
            }
        }

        $slotCount = count($unpaidItems);
        $count = count($clearedStudentIdsMap);
        if ($slotCount === 0) {
            return [
                'success' => true,
                'message' => "All active students in {$school->school_name} are already cleared for {$session->name} {$term->name} (with no pending arrears).",
                'cleared_count' => 0,
                'cleared_slots' => 0,
                'total_fee' => 0,
                'wallet_balance' => (float) (DB::table('wallets')->where('school_id', $schoolId)->value('balance') ?? 0),
            ];
        }

        $totalFee = round($totalFee, 2);
        $referenceId = 'clear_sch_t_' . $sessionId . '_t' . $termId . '_' . Str::random(6);
        $scopeNote = $arrearsSlots > 0
            ? "{$slotCount} term-slots ({$currentSlots} current, {$arrearsSlots} past arrears)"
            : "{$slotCount} students";
        $description = "Whole-School Term Clearance ({$scopeNote} @ ₦" . number_format($totalFee, 2) . "): {$session->name} ({$term->name})";

        app(WalletService::class)->debitSchoolWalletOrFail(
            $schoolId,
            $totalFee,
            $actorId ?? 0,
            $description,
            $referenceId
        );

        foreach ($unpaidItems as $item) {
            $ent = $item['entitlement'];
            $ent->update([
                'status' => 'paid',
                'source' => 'wallet',
                'covered_at' => now(),
                'grace_until' => null,
                'meta' => array_merge($ent->meta ?: [], [
                    'cleared_via' => 'wallet_school_term_bulk',
                    'fee_amount' => $item['fee'],
                    'cleared_by' => $actorId,
                    'cleared_at' => now()->toIso8601String(),
                    'reference_id' => $referenceId,
                ]),
            ]);
        }

        $wallet = DB::table('wallets')->where('school_id', $schoolId)->first();

        return [
            'success' => true,
            'message' => "Successfully cleared {$count} student(s) ({$slotCount} term-slot(s)) for {$session->name} {$term->name}.",
            'cleared_count' => $count,
            'cleared_slots' => $slotCount,
            'current_slots' => $currentSlots,
            'arrears_slots' => $arrearsSlots,
            'total_fee' => $totalFee,
            'fee_per_student' => $feePerStudent,
            'wallet_balance' => (float) ($wallet?->balance ?? 0),
        ];
    }

    public function clearSchoolSessionFromWallet(int $schoolId, int $sessionId, ?int $actorId = null): array
    {
        $feePerStudent = (float) $this->pricePerStudentForSchool($schoolId);
        $session = AcademicSession::where('school_id', $schoolId)->findOrFail($sessionId);
        $school = SchoolSetting::findOrFail($schoolId);

        $terms = Term::where('school_id', $schoolId)->whereNull('archived_at')->orderBy('id')->get();
        if ($terms->isEmpty()) {
            throw new \RuntimeException('No academic terms found for this session.');
        }

        $students = User::where('school_id', $schoolId)
            ->whereRaw('LOWER(role) = ?', ['student'])
            ->where('status', 1)
            ->get();

        $feeMap = $this->studentLevelPriceMap($schoolId, $students->pluck('level_id'));
        $unpaidSlots = [];
        $totalFee = 0.0;
        foreach ($terms as $term) {
            foreach ($students as $student) {
                $ent = $this->ensureEntitlement($schoolId, $student->id, $sessionId, $term->id);
                if (!in_array($ent->status, ['paid', 'override'], true)) {
                    $studentFee = (float) ($feeMap[(int) ($student->level_id ?? 0)] ?? $feePerStudent);
                    $unpaidSlots[] = ['student' => $student, 'term' => $term, 'entitlement' => $ent, 'fee' => $studentFee];
                    $totalFee += $studentFee;
                }
            }
        }

        $slotCount = count($unpaidSlots);
        if ($slotCount === 0) {
            return [
                'success' => true,
                'message' => "All active students in {$school->school_name} are already cleared for all terms in {$session->name}.",
                'cleared_slots' => 0,
                'total_fee' => 0,
                'terms_count' => $terms->count(),
                'wallet_balance' => (float) (DB::table('wallets')->where('school_id', $schoolId)->value('balance') ?? 0),
            ];
        }

        $totalFee = round($totalFee, 2);
        $referenceId = 'clear_sch_s_' . $sessionId . '_' . Str::random(6);
        $termNames = $terms->pluck('name')->join(', ');
        $description = "Full Academic Session Clearance ({$slotCount} term-slots @ ₦" . number_format($totalFee, 2) . "): {$session->name} ({$termNames})";

        app(WalletService::class)->debitSchoolWalletOrFail(
            $schoolId,
            $totalFee,
            $actorId ?? 0,
            $description,
            $referenceId
        );

        foreach ($unpaidSlots as $slot) {
            $ent = $slot['entitlement'];
            $ent->update([
                'status' => 'paid',
                'source' => 'wallet',
                'covered_at' => now(),
                'grace_until' => null,
                'meta' => array_merge($ent->meta ?: [], [
                    'cleared_via' => 'wallet_school_session_bulk',
                    'fee_amount' => $slot['fee'],
                    'cleared_by' => $actorId,
                    'cleared_at' => now()->toIso8601String(),
                    'reference_id' => $referenceId,
                ]),
            ]);
        }

        $wallet = DB::table('wallets')->where('school_id', $schoolId)->first();

        return [
            'success' => true,
            'message' => "Successfully cleared {$slotCount} student term-slots across all {$terms->count()} terms in {$session->name}.",
            'cleared_slots' => $slotCount,
            'total_fee' => $totalFee,
            'terms_count' => $terms->count(),
            'fee_per_student' => $feePerStudent,
            'wallet_balance' => (float) ($wallet?->balance ?? 0),
        ];
    }

    public function clearanceSummary(int $schoolId, ?int $sessionId = null, ?int $termId = null): array
    {
        [$currentSession, $currentTerm] = $this->currentPeriod($schoolId);
        $sessionId = $sessionId ?: $currentSession?->id;
        $termId = $termId ?: $currentTerm?->id;

        $activeStudents = $this->activeStudents($schoolId);
        $activeStudentIds = $activeStudents->pluck('id');
        $totalStudents = $activeStudentIds->count();
        $feePerStudent = (float) $this->pricePerStudentForSchool($schoolId);
        $feeMap = $this->studentLevelPriceMap($schoolId, $activeStudents->pluck('level_id'));
        $studentFeeById = [];
        foreach ($activeStudents as $st) {
            $studentFeeById[(int) $st->id] = (float) ($feeMap[(int) ($st->level_id ?? 0)] ?? $feePerStudent);
        }
        $allStudentsOneTermFee = array_sum($studentFeeById);

        $wallet = DB::table('wallets')->where('school_id', $schoolId)->first();
        $walletBalance = (float) ($wallet?->balance ?? 0);

        $clearedIdsForTerm = collect();
        $clearedCount = 0;
        $pendingCount = $totalStudents;
        $currentTermFee = $allStudentsOneTermFee;
        $legacy = $this->legacySubscriptionProtection($schoolId);

        if ($sessionId && $termId && $activeStudentIds->isNotEmpty()) {
            $this->ensurePastActivityEntitlements($schoolId, (int) $sessionId, (int) $termId, $activeStudentIds->all());

            if (! $legacy['active']) {
                $existingCurrentIds = StudentBillingEntitlement::where('school_id', $schoolId)
                    ->where('session_id', $sessionId)
                    ->where('term_id', $termId)
                    ->whereIn('student_id', $activeStudentIds)
                    ->pluck('student_id')
                    ->all();
                foreach (array_diff($activeStudentIds->all(), $existingCurrentIds) as $missingStId) {
                    $this->ensureEntitlement($schoolId, (int) $missingStId, (int) $sessionId, (int) $termId);
                }
            }

            $clearedIdsForTerm = StudentBillingEntitlement::where('school_id', $schoolId)
                ->where('session_id', $sessionId)
                ->where('term_id', $termId)
                ->whereIn('student_id', $activeStudentIds)
                ->whereIn('status', ['paid', 'override'])
                ->distinct('student_id')
                ->pluck('student_id');

            $clearedSet = array_flip($clearedIdsForTerm->map(fn ($id) => (int) $id)->all());
            $clearedCount = min($totalStudents, $clearedIdsForTerm->count());
            $pendingCount = max(0, $totalStudents - $clearedCount);
            $currentTermFee = 0.0;
            foreach ($studentFeeById as $stId => $stFee) {
                if (! isset($clearedSet[$stId])) {
                    $currentTermFee += $stFee;
                }
            }
        }

        $terms = Term::where('school_id', $schoolId)->whereNull('archived_at')->orderBy('id')->get();
        $termsCount = $terms->count();

        $sessionPendingSlots = 0;
        $sessionClearanceFee = 0.0;
        if ($sessionId && $terms->isNotEmpty() && $activeStudentIds->isNotEmpty()) {
            foreach ($terms as $t) {
                $termClearedIds = StudentBillingEntitlement::where('school_id', $schoolId)
                    ->where('session_id', $sessionId)
                    ->where('term_id', $t->id)
                    ->whereIn('student_id', $activeStudentIds)
                    ->whereIn('status', ['paid', 'override'])
                    ->distinct('student_id')
                    ->pluck('student_id');
                $termClearedSet = array_flip($termClearedIds->map(fn ($id) => (int) $id)->all());
                $sessionPendingSlots += max(0, $totalStudents - min($totalStudents, $termClearedIds->count()));
                foreach ($studentFeeById as $stId => $stFee) {
                    if (! isset($termClearedSet[$stId])) {
                        $sessionClearanceFee += $stFee;
                    }
                }
            }
        } else {
            $sessionPendingSlots = $totalStudents * max(1, $termsCount);
            $sessionClearanceFee = $allStudentsOneTermFee * max(1, $termsCount);
        }

        $pastArrearsSlots = 0;
        $pastArrearsFee = 0.0;
        $pastArrearsStudentIds = collect();
        if ($activeStudentIds->isNotEmpty()) {
            if ($sessionId && $termId) {
                foreach ($activeStudentIds as $stId) {
                    $this->autoWaiveZeroActivityPastEntitlements($schoolId, (int) $stId, (int) $sessionId, (int) $termId);
                }
            }
            $pastArrearsRows = StudentBillingEntitlement::where('school_id', $schoolId)
                ->whereIn('student_id', $activeStudentIds)
                ->whereNotIn('status', ['paid', 'override'])
                ->where(function ($q) use ($sessionId, $termId) {
                    if ($sessionId && $termId) {
                        $q->where('session_id', '<', $sessionId)
                          ->orWhere(function ($sub) use ($sessionId, $termId) {
                              $sub->where('session_id', '=', $sessionId)
                                  ->where('term_id', '<', $termId);
                          });
                    }
                })
                ->get(['id', 'student_id']);
            $pastArrearsSlots = $pastArrearsRows->count();
            foreach ($pastArrearsRows as $row) {
                $pastArrearsFee += $studentFeeById[(int) $row->student_id] ?? $feePerStudent;
            }
            $pastArrearsStudentIds = $pastArrearsRows->pluck('student_id')->unique()->values();
        }
        $currentTermFee = round($currentTermFee, 2);
        $sessionClearanceFee = round($sessionClearanceFee, 2);
        $pastArrearsFee = round($pastArrearsFee, 2);
        $pastArrearsStudentsCount = $pastArrearsStudentIds->count();
        $fullyClearedCount = $clearedIdsForTerm->diff($pastArrearsStudentIds)->count();
        $pendingWithArrearsCount = max(0, $totalStudents - $fullyClearedCount);

        $policy = $this->policy();
        $minCoveragePercent = (int) ($policy->online_minimum_coverage_percent ?? 70);
        $minStudentsRequired = (int) ceil(($totalStudents * $minCoveragePercent) / 100);
        $isMinCoverageMet = $totalStudents === 0 || $clearedCount >= $minStudentsRequired;
        $shortfallStudents = max(0, $minStudentsRequired - $clearedCount);
        $coveragePercent = $totalStudents > 0 ? round(($clearedCount / $totalStudents) * 100, 1) : 100.0;

        $session = $sessionId ? AcademicSession::where('school_id', $schoolId)->find($sessionId) : $currentSession;
        $term = $termId ? Term::where('school_id', $schoolId)->find($termId) : $currentTerm;
        $sessionName = $session?->name ?? 'Current Academic Session';
        $termName = $term?->name ?? 'Current Academic Term';
        $periodLabel = "{$sessionName} • {$termName}";
        $shortfallFee = $shortfallStudents * $feePerStudent;
        $minQuotaFee = $minStudentsRequired * $feePerStudent;

        return [
            'total_students' => $totalStudents,
            'cleared_count' => $clearedCount,
            'pending_count' => $pendingCount,
            'fully_cleared_count' => $fullyClearedCount,
            'pending_with_arrears_count' => $pendingWithArrearsCount,
            'past_arrears_students_count' => $pastArrearsStudentsCount,
            'terms_count' => $termsCount,
            'fee_per_student' => $feePerStudent,
            'current_term_fee' => $currentTermFee,
            'term_clearance_fee' => $currentTermFee,
            'session_clearance_fee' => $sessionClearanceFee,
            'session_pending_slots' => $sessionPendingSlots,
            'past_arrears_slots' => $pastArrearsSlots,
            'past_arrears_fee' => $pastArrearsFee,
            'total_term_payable' => round($currentTermFee + $pastArrearsFee, 2),
            'total_session_payable' => round($sessionClearanceFee + $pastArrearsFee, 2),
            'wallet_balance' => $walletBalance,
            'minimum_coverage_percent' => 0,
            'minimum_students_required' => 1,
            'minimum_payment_amount' => $pendingWithArrearsCount > 10 ? 5000 : 0,
            'is_minimum_coverage_met' => true,
            'shortfall_students' => 0,
            'shortfall_fee' => 0,
            'min_quota_fee' => $pendingWithArrearsCount > 10 ? 5000 : 0,
            'coverage_percent' => $coveragePercent,
            'session_id' => $sessionId,
            'term_id' => $termId,
            'session_name' => $sessionName,
            'term_name' => $termName,
            'period_label' => $periodLabel,
        ];
    }

    /**
     * Retrieve all active student IDs who are unpaid for the specified session and term (or owe past arrears) across all pages.
     */
    public function unpaidStudentIdsForPeriod(int $schoolId, int $sessionId, int $termId, ?int $limit = null): array
    {
        $activeIds = $this->applyActiveStudentFilter(User::query()->where('school_id', $schoolId))
            ->orderBy('level_id')
            ->orderBy('firstname')
            ->orderBy('surname')
            ->pluck('id');

        if ($activeIds->isEmpty()) {
            return [];
        }

        if ($sessionId && $termId) {
            foreach ($activeIds as $stId) {
                $this->autoWaiveZeroActivityPastEntitlements($schoolId, (int) $stId, $sessionId, $termId);
            }
        }

        $alreadyClearedIds = StudentBillingEntitlement::query()
            ->where('school_id', $schoolId)
            ->where('session_id', $sessionId)
            ->where('term_id', $termId)
            ->whereIn('status', ['paid', 'override'])
            ->pluck('student_id');

        $arrearsStudentIds = StudentBillingEntitlement::query()
            ->where('school_id', $schoolId)
            ->whereIn('student_id', $activeIds)
            ->whereNotIn('status', ['paid', 'override'])
            ->where(function ($q) use ($sessionId, $termId) {
                $q->where('session_id', '<', $sessionId)
                  ->orWhere(function ($sub) use ($sessionId, $termId) {
                      $sub->where('session_id', '=', $sessionId)
                          ->where('term_id', '<', $termId);
                  });
            })
            ->distinct()
            ->pluck('student_id');

        $fullyClearedIds = $alreadyClearedIds->diff($arrearsStudentIds)->toArray();

        $query = $this->applyActiveStudentFilter(User::query()->where('school_id', $schoolId))
            ->whereNotIn('id', $fullyClearedIds)
            ->orderBy('level_id')
            ->orderBy('firstname')
            ->orderBy('surname');

        if ($limit && $limit > 0) {
            $query->limit($limit);
        }

        return $query->pluck('id')->all();
    }

    /**
     * Clear the exact 70% minimum quota shortfall from the school wallet.
     */
    public function clearMinQuotaFromWallet(int $schoolId, int $sessionId, int $termId, ?int $actorId = null): array
    {
        $summary = $this->clearanceSummary($schoolId, $sessionId, $termId);
        $shortfall = (int) ($summary['shortfall_students'] ?? 0);
        if ($shortfall <= 0) {
            return [
                'success' => true,
                'message' => 'Your school has already met or exceeded the 70% minimum population clearance threshold.',
                'wallet_balance' => (float) ($summary['wallet_balance'] ?? 0),
            ];
        }

        $unpaidIds = $this->unpaidStudentIdsForPeriod($schoolId, $sessionId, $termId, $shortfall);
        if (empty($unpaidIds)) {
            throw new \RuntimeException('No unpaid active students found to fulfill quota.');
        }

        return $this->clearSelectedStudentsFromWallet(
            $schoolId,
            $unpaidIds,
            $sessionId,
            $termId,
            false,
            $actorId
        );
    }

    /**
     * Validate clearance policy: flexible individual student selection.
     * For schools with more than 10 owing active students, the minimum clearance selection must not be less than ₦5,000.
     */
    public function validateMinimumCoverageForClearance(
        int $schoolId,
        array $studentIdsToClear,
        int $sessionId,
        ?int $termId = null
    ): array {
        $cleanStudentIds = array_values(array_unique(array_filter(array_map('intval', $studentIdsToClear))));
        $selectedCount = count($cleanStudentIds);

        if ($selectedCount === 0) {
            return [
                'allowed' => false,
                'message' => 'Please select at least one student for clearance.',
            ];
        }

        $feePerStudent = (float) $this->pricePerStudentForSchool($schoolId);
        $totalActiveStudents = $this->activeStudents($schoolId)->count();
        $resolvedTermId = $termId ?: (int) ($this->currentPeriod($schoolId)[1]?->id ?? 0);
        $owingStudentsCount = $resolvedTermId > 0
            ? count($this->unpaidStudentIdsForPeriod($schoolId, $sessionId, $resolvedTermId))
            : $totalActiveStudents;

        // Flexible policy: if more than 10 active students are currently owing, minimum selection fee is ₦5,000
        $minThreshold = 5000;
        $totalEstimatedFee = $selectedCount * $feePerStudent;

        if ($owingStudentsCount > 10 && $totalEstimatedFee < $minThreshold) {
            $minStudentsNeeded = (int) ceil($minThreshold / max(1, $feePerStudent));
            return [
                'allowed' => false,
                'minimum_coverage_percent' => 0,
                'min_payment_threshold' => $minThreshold,
                'selected_count' => $selectedCount,
                'owing_students_count' => $owingStudentsCount,
                'min_students_needed' => $minStudentsNeeded,
                'message' => "Flexible Platform Policy: Because {$owingStudentsCount} active students are currently owing, the minimum clearance selection is ₦" . number_format($minThreshold) . ". You selected {$selectedCount} student(s) totaling ₦" . number_format($totalEstimatedFee) . ". Please select at least {$minStudentsNeeded} student(s) to reach the ₦" . number_format($minThreshold) . " minimum.",
            ];
        }

        return [
            'allowed' => true,
            'minimum_coverage_percent' => 0,
            'total_active_students' => $totalActiveStudents,
            'owing_students_count' => $owingStudentsCount,
            'min_students_required' => 1,
            'selected_count' => $selectedCount,
            'is_already_satisfied' => true,
        ];
    }

    public function clearSelectedStudentsFromWallet(
        int $schoolId,
        array $studentIds,
        int $sessionId,
        ?int $termId = null,
        bool $isFullSession = false,
        ?int $actorId = null
    ): array {
        $studentIds = array_values(array_unique(array_filter(array_map('intval', $studentIds))));
        if (empty($studentIds)) {
            throw new \InvalidArgumentException('No students selected for clearance.');
        }

        $feePerStudent = (float) $this->pricePerStudentForSchool($schoolId);
        $session = AcademicSession::where('school_id', $schoolId)->findOrFail($sessionId);
        $school = SchoolSetting::findOrFail($schoolId);

        $students = $this->applyActiveStudentFilter(
            User::where('school_id', $schoolId)->whereIn('id', $studentIds)
        )->get();

        if ($students->isEmpty()) {
            throw new \RuntimeException('No active students found from the selection.');
        }

        // Validate 70% minimum population coverage
        $coverageCheck = $this->validateMinimumCoverageForClearance($schoolId, $students->pluck('id')->all(), $sessionId, $termId);
        if (!$coverageCheck['allowed']) {
            throw new \RuntimeException($coverageCheck['message']);
        }

        $unpaidSlots = [];
        $currentSlotsCount = 0;
        $arrearsSlotsCount = 0;

        if (!$termId && !$isFullSession) {
            [$currentSession, $currentTerm] = $this->currentPeriod($schoolId);
            $termId = (int) $currentTerm?->id;
        }

        $targetTerms = [];
        if ($isFullSession) {
            $targetTerms = Term::where('school_id', $schoolId)->whereNull('archived_at')->orderBy('id')->get();
            if ($targetTerms->isEmpty()) {
                throw new \RuntimeException('No academic terms found for this session.');
            }
        } else {
            $term = Term::where('school_id', $schoolId)->findOrFail($termId);
            $targetTerms = collect([$term]);
        }

        foreach ($students as $student) {
            // 1. Auto-waive zero-activity past periods
            $this->autoWaiveZeroActivityPastEntitlements($schoolId, (int) $student->id, (int) $sessionId, $termId ? (int) $termId : 0);

            // 2. Ensure target period entitlement(s)
            foreach ($targetTerms as $t) {
                $this->ensureEntitlement($schoolId, (int) $student->id, (int) $sessionId, (int) $t->id);
            }

            // 3. Find only eligible unpaid entitlements for this student:
            // If full session: all terms in this session (and past sessions)
            // If single term: ONLY this term (and strictly past terms/sessions: session < sessionId OR (session == sessionId AND term < termId))
            $studentUnpaidQuery = StudentBillingEntitlement::query()
                ->leftJoin('academic_sessions', 'academic_sessions.id', '=', 'student_billing_entitlements.session_id')
                ->leftJoin('terms', 'terms.id', '=', 'student_billing_entitlements.term_id')
                ->where('student_billing_entitlements.school_id', $schoolId)
                ->where('student_billing_entitlements.student_id', $student->id)
                ->whereNotIn('student_billing_entitlements.status', ['paid', 'override']);

            if ($isFullSession) {
                $studentUnpaidQuery->where(function ($q) use ($sessionId) {
                    $q->where('student_billing_entitlements.session_id', $sessionId)
                      ->orWhere('student_billing_entitlements.session_id', '<', $sessionId);
                });
            } else {
                $studentUnpaidQuery->where(function ($q) use ($sessionId, $termId) {
                    $q->where(function ($sub) use ($sessionId, $termId) {
                        $sub->where('student_billing_entitlements.session_id', $sessionId)
                            ->where('student_billing_entitlements.term_id', $termId);
                    })->orWhere(function ($sub) use ($sessionId, $termId) {
                        $sub->where('student_billing_entitlements.session_id', '<', $sessionId)
                            ->orWhere(function ($sub2) use ($sessionId, $termId) {
                                $sub2->where('student_billing_entitlements.session_id', $sessionId)
                                     ->where('student_billing_entitlements.term_id', '<', $termId);
                            });
                    });
                });
            }

            $studentUnpaid = $studentUnpaidQuery->get([
                'student_billing_entitlements.id',
                'student_billing_entitlements.session_id',
                'student_billing_entitlements.term_id',
                'academic_sessions.name as session_name',
                'terms.name as term_name',
            ]);

            foreach ($studentUnpaid as $ent) {
                $isCurrent = ((int)$ent->session_id === (int)$sessionId && ($termId ? (int)$ent->term_id === (int)$termId : true));
                if ($isCurrent) {
                    $currentSlotsCount++;
                } else {
                    $arrearsSlotsCount++;
                }

                $unpaidSlots[] = [
                    'student' => $student,
                    'entitlement_id' => $ent->id,
                    'session_id' => $ent->session_id,
                    'term_id' => $ent->term_id,
                    'session_name' => $ent->session_name,
                    'term_name' => $ent->term_name,
                    'is_current' => $isCurrent,
                ];
            }
        }

        $slotCount = count($unpaidSlots);
        $wallet = DB::table('wallets')->where('school_id', $schoolId)->first();
        $currentWalletBalance = (float) ($wallet?->balance ?? 0);

        if ($slotCount === 0) {
            return [
                'success' => true,
                'message' => "All selected student(s) are already cleared across the specified and past periods.",
                'cleared_students_count' => 0,
                'cleared_slots' => 0,
                'current_slots' => 0,
                'arrears_slots' => 0,
                'total_fee' => 0,
                'fee_per_student' => $feePerStudent,
                'wallet_balance' => $currentWalletBalance,
                'cleared_student_ids' => [],
            ];
        }

        $totalFee = $slotCount * $feePerStudent;

        if ($currentWalletBalance < $totalFee) {
            $arrearsNote = $arrearsSlotsCount > 0 ? " ({$currentSlotsCount} current, {$arrearsSlotsCount} past arrears)" : "";
            throw new \RuntimeException("Insufficient school wallet balance. Total fee required is ₦" . number_format($totalFee, 2) . " for {$slotCount} term-slot(s){$arrearsNote}, but current balance is ₦" . number_format($currentWalletBalance, 2) . ". Please top up your wallet.");
        }

        $referenceId = 'clear_sel_' . count($students) . 'std_' . Str::random(8);
        $scopeDesc = $arrearsSlotsCount > 0
            ? "{$slotCount} term-slot(s) [{$currentSlotsCount} current, {$arrearsSlotsCount} past arrears]"
            : "{$slotCount} student(s)";
        $description = "SchoolProfit Clearance ({$scopeDesc} @ ₦" . number_format($feePerStudent, 2) . "): {$session->name}";

        // 1. Debit school wallet
        app(WalletService::class)->debitSchoolWalletOrFail(
            $schoolId,
            $totalFee,
            $actorId ?? 0,
            $description,
            $referenceId
        );

        // 2. Mark entitlements paid
        $clearedStudentIds = [];
        foreach ($unpaidSlots as $slot) {
            StudentBillingEntitlement::where('id', $slot['entitlement_id'])->update([
                'status' => 'paid',
                'source' => 'wallet',
                'covered_at' => now(),
                'grace_until' => null,
                'meta' => [
                    'cleared_via' => 'wallet_selective',
                    'fee_amount' => $feePerStudent,
                    'term_id' => $slot['term_id'],
                    'session_id' => $slot['session_id'],
                    'cleared_by' => $actorId,
                    'cleared_at' => now()->toIso8601String(),
                    'reference_id' => $referenceId,
                ],
            ]);
            $clearedStudentIds[] = (int) $slot['student']->id;
        }

        $clearedStudentIds = array_values(array_unique($clearedStudentIds));

        // 3. Sync with active offline invoice if any
        try {
            $invoiceQuery = SchoolProfitTermInvoice::where('school_id', $schoolId)
                ->where('session_id', $sessionId)
                ->whereIn('status', ['issued', 'pending', 'partial']);

            if (!$isFullSession && isset($term)) {
                $invoiceQuery->where(function ($q) use ($term) {
                    $q->where('term_id', $term->id)->orWhereNull('term_id');
                });
            }

            $invoice = $invoiceQuery->latest()->first();

            if ($invoice && (float) $invoice->balance > 0) {
                $creditAmount = min((float) $invoice->balance, $totalFee);
                if ($creditAmount > 0) {
                    SchoolProfitInvoicePayment::create([
                        'school_id' => $schoolId,
                        'invoice_id' => $invoice->id,
                        'user_id' => $actorId,
                        'reference' => $referenceId,
                        'amount' => $creditAmount,
                        'status' => 'successful',
                        'channel' => 'wallet_selective',
                        'paid_at' => now(),
                        'paystack_response' => [
                            'channel' => 'wallet_selective',
                            'reference' => $referenceId,
                            'amount' => $creditAmount,
                            'cleared_students_count' => count($clearedStudentIds),
                            'settled_at' => now()->toIso8601String(),
                        ],
                    ]);

                    $newPaid = min((float) $invoice->amount_due, (float) $invoice->amount_paid + $creditAmount);
                    $newBalance = max(0, (float) $invoice->amount_due - $newPaid);
                    $invoice->update([
                        'amount_paid' => $newPaid,
                        'balance' => $newBalance,
                        'status' => $newBalance <= 0 ? 'paid' : ($newPaid > 0 ? 'partial' : 'issued'),
                    ]);
                }
            }
        } catch (\Throwable $e) {
            \Log::warning("Selective clearance invoice sync note: " . $e->getMessage());
        }

        $updatedWallet = DB::table('wallets')->where('school_id', $schoolId)->first();

        $message = "Successfully cleared " . count($clearedStudentIds) . " student(s) across {$slotCount} term-slot(s)";
        if ($arrearsSlotsCount > 0) {
            $message .= " ({$currentSlotsCount} current, {$arrearsSlotsCount} past arrears)";
        }
        $message .= " (Total: ₦" . number_format($totalFee, 2) . ").";

        $clearedStudentsList = User::where('school_id', $schoolId)
            ->whereIn('id', $clearedStudentIds)
            ->get(['id', 'firstname', 'surname', 'reg_no']);

        return [
            'success' => true,
            'message' => $message,
            'reference' => $referenceId,
            'channel' => 'wallet',
            'paid_at' => now()->toIso8601String(),
            'school_name' => $school->school_name ?? $school->name ?? 'School',
            'cleared_students_count' => count($clearedStudentIds),
            'cleared_slots' => $slotCount,
            'current_slots' => $currentSlotsCount,
            'arrears_slots' => $arrearsSlotsCount,
            'total_fee' => $totalFee,
            'fee_per_student' => $feePerStudent,
            'wallet_balance' => (float) ($updatedWallet?->balance ?? 0),
            'cleared_student_ids' => $clearedStudentIds,
            'cleared_students' => $clearedStudentsList,
            'payment' => [
                'reference' => $referenceId,
                'amount' => $totalFee,
                'status' => 'successful',
                'channel' => 'wallet',
                'paid_at' => now()->toIso8601String(),
                'school_name' => $school->school_name ?? $school->name ?? 'School',
                'cleared_students_count' => count($clearedStudentIds),
                'students' => $clearedStudentsList,
            ],
        ];
    }

    public function studentClearanceRoster(
        int $schoolId,
        ?int $sessionId = null,
        ?int $termId = null,
        ?int $classId = null,
        ?string $search = null,
        string $statusFilter = 'all',
        int $page = 1,
        int $perPage = 50
    ): array {
        [$currentSession, $currentTerm] = $this->currentPeriod($schoolId);
        $sessionId = $sessionId ?: (int) ($currentSession?->id ?? AcademicSession::where('school_id', $schoolId)->latest('id')->value('id') ?? 0);
        $termId = $termId ?: (int) ($currentTerm?->id ?? Term::where('school_id', $schoolId)->latest('id')->value('id') ?? 0);

        $terms = Term::where('school_id', $schoolId)->whereNull('archived_at')->orderBy('id')->get(['id', 'name']);
        $termsCount = $terms->count() ?: 3;

        $classes = StudentClass::where('school_id', $schoolId)
            ->whereNull('archived_at')
            ->orderBy('name')
            ->get(['id', 'name']);

        $query = $this->applyActiveStudentFilter(User::where('school_id', $schoolId));

        if ($classId) {
            $query->where('level_id', $classId);
        }

        if ($search) {
            $searchClean = trim($search);
            $query->where(function ($q) use ($searchClean) {
                $q->where('firstname', 'like', "%{$searchClean}%")
                  ->orWhere('surname', 'like', "%{$searchClean}%")
                  ->orWhere('third_name', 'like', "%{$searchClean}%")
                  ->orWhere('reg_no', 'like', "%{$searchClean}%")
                  ->orWhereRaw("CONCAT(firstname, ' ', surname) LIKE ?", ["%{$searchClean}%"])
                  ->orWhereRaw("CONCAT(surname, ' ', firstname) LIKE ?", ["%{$searchClean}%"]);
            });
        }

        $allMatchingStudents = $query->with('level')
            ->orderBy('surname')
            ->orderBy('firstname')
            ->get(['id', 'firstname', 'surname', 'reg_no', 'level_id']);

        if ($sessionId && $termId && $allMatchingStudents->isNotEmpty()) {
            $matchingIds = $allMatchingStudents->pluck('id')->all();
            $this->ensurePastActivityEntitlements($schoolId, (int) $sessionId, (int) $termId, $matchingIds);

            if (! $this->legacySubscriptionProtection($schoolId)['active']) {
                $existingCurrentIds = StudentBillingEntitlement::where('school_id', $schoolId)
                    ->where('session_id', $sessionId)
                    ->where('term_id', $termId)
                    ->whereIn('student_id', $matchingIds)
                    ->pluck('student_id')
                    ->all();
                foreach (array_diff($matchingIds, $existingCurrentIds) as $missingStId) {
                    $this->ensureEntitlement($schoolId, (int) $missingStId, (int) $sessionId, (int) $termId);
                }
            }

            foreach ($allMatchingStudents as $mStudent) {
                $this->autoWaiveZeroActivityPastEntitlements($schoolId, (int) $mStudent->id, (int) $sessionId, (int) $termId);
            }
        }

        $entitlements = StudentBillingEntitlement::where('school_id', $schoolId)
            ->where('session_id', $sessionId)
            ->get()
            ->groupBy('student_id');

        $pastArrearsEntitlements = StudentBillingEntitlement::where('student_billing_entitlements.school_id', $schoolId)
            ->leftJoin('academic_sessions', 'academic_sessions.id', '=', 'student_billing_entitlements.session_id')
            ->leftJoin('terms', 'terms.id', '=', 'student_billing_entitlements.term_id')
            ->whereNotIn('student_billing_entitlements.status', ['paid', 'override'])
            ->where(function ($q) use ($sessionId, $termId) {
                $q->where('student_billing_entitlements.session_id', '<', $sessionId)
                  ->orWhere(function ($sub) use ($sessionId, $termId) {
                      $sub->where('student_billing_entitlements.session_id', '=', $sessionId)
                          ->where('student_billing_entitlements.term_id', '<', $termId);
                  });
            })
            ->get([
                'student_billing_entitlements.id',
                'student_billing_entitlements.student_id',
                'student_billing_entitlements.session_id',
                'student_billing_entitlements.term_id',
                'student_billing_entitlements.status',
                'academic_sessions.name as session_name',
                'terms.name as term_name',
            ])
            ->groupBy('student_id');

        $feePerStudent = (float) $this->pricePerStudentForSchool($schoolId);
        $currentSessionName = $currentSession?->name ?? 'Current Session';
        $currentTermName = $currentTerm?->name ?? 'Current Term';

        $roster = [];
        $totalClearedCount = 0;
        $totalUnpaidCount = 0;
        $totalArrearsStudentsCount = 0;

        foreach ($allMatchingStudents as $std) {
            $stdEnts = $entitlements->get($std->id, collect());

            $currentTermEnt = $stdEnts->firstWhere('term_id', $termId);
            $isTermPaid = in_array($currentTermEnt?->status, ['paid', 'override'], true);
            $termStatus = $isTermPaid ? 'paid' : ($currentTermEnt?->status ?? 'unpaid');

            $paidTermsCount = 0;
            foreach ($terms as $t) {
                $tEnt = $stdEnts->firstWhere('term_id', $t->id);
                if (in_array($tEnt?->status, ['paid', 'override'], true)) {
                    $paidTermsCount++;
                }
            }
            $isSessionPaid = ($termsCount > 0 && $paidTermsCount >= $termsCount);

            $pastEnts = $pastArrearsEntitlements->get($std->id, collect());
            $arrearsBreakdown = $pastEnts->map(function ($ent) use ($feePerStudent) {
                $sName = $ent->session_name ?: "Session #{$ent->session_id}";
                $tName = $ent->term_name ?: "Term #{$ent->term_id}";
                return [
                    'entitlement_id' => (int) $ent->id,
                    'session_id' => (int) $ent->session_id,
                    'session_name' => $sName,
                    'term_id' => (int) $ent->term_id,
                    'term_name' => $tName,
                    'label' => "{$sName} {$tName}",
                    'amount' => $feePerStudent,
                ];
            })->values()->all();

            $arrearsCount = count($arrearsBreakdown);
            $hasPastArrears = $arrearsCount > 0;
            $hasPendingPayment = !$isTermPaid || $hasPastArrears;
            $isFullyCleared = $isTermPaid && !$hasPastArrears;

            if ($hasPastArrears) {
                $totalArrearsStudentsCount++;
            }

            if ($isFullyCleared) {
                $totalClearedCount++;
            } else {
                $totalUnpaidCount++;
            }

            if ($statusFilter === 'paid' && $hasPendingPayment) {
                continue;
            }
            if ($statusFilter === 'unpaid' && !$hasPendingPayment) {
                continue;
            }

            $className = $std->level?->name ?? 'Unassigned';

            $previousOutstandingBalance = $arrearsCount * $feePerStudent;
            $currentTermFee = $isTermPaid ? 0.0 : $feePerStudent;
            $totalAmountPayable = $currentTermFee + $previousOutstandingBalance;
            $totalUnpaidSlots = ($isTermPaid ? 0 : 1) + $arrearsCount;

            $roster[] = [
                'id' => (int) $std->id,
                'firstname' => $std->firstname,
                'surname' => $std->surname,
                'reg_no' => $std->reg_no,
                'class_id' => (int) $std->level_id,
                'class_name' => $className,
                'status' => $hasPendingPayment ? ($isTermPaid ? 'arrears_due' : $termStatus) : 'paid',
                'is_term_cleared' => $isTermPaid,
                'is_session_cleared' => $isSessionPaid,
                'is_fully_cleared' => $isFullyCleared,
                'has_pending_payment' => $hasPendingPayment,
                'paid_terms_count' => $paidTermsCount,
                'total_terms_count' => $termsCount,
                'arrears_terms_count' => $arrearsCount,
                'has_past_arrears' => $hasPastArrears,
                'total_unpaid_slots' => $totalUnpaidSlots,
                'total_fee_required' => $totalAmountPayable,
                'current_term_fee' => $currentTermFee,
                'current_period_label' => "{$currentSessionName} • {$currentTermName}",
                'previous_outstanding_balance' => $previousOutstandingBalance,
                'arrears_breakdown' => $arrearsBreakdown,
                'total_amount_payable' => $totalAmountPayable,
                'covered_at' => $currentTermEnt?->covered_at?->toIso8601String(),
                'grace_until' => $currentTermEnt?->grace_until?->toIso8601String(),
            ];
        }

        $totalFiltered = count($roster);
        $lastPage = max(1, (int) ceil($totalFiltered / $perPage));
        $offset = ($page - 1) * $perPage;
        $pagedStudents = array_slice($roster, $offset, $perPage);

        $wallet = DB::table('wallets')->where('school_id', $schoolId)->first();

        return [
            'students' => $pagedStudents,
            'classes' => $classes,
            'terms' => $terms,
            'pagination' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $totalFiltered,
                'last_page' => $lastPage,
            ],
            'summary' => [
                'total_matching' => count($allMatchingStudents),
                'cleared_count' => $totalClearedCount,
                'unpaid_count' => $totalUnpaidCount,
                'past_arrears_students_count' => $totalArrearsStudentsCount,
                'fee_per_student' => $feePerStudent,
                'session_fee_per_student' => $feePerStudent * $termsCount,
                'terms_count' => $termsCount,
                'wallet_balance' => (float) ($wallet?->balance ?? 0),
                'session_id' => $sessionId,
                'term_id' => $termId,
            ],
        ];
    }

    public function billingProfile(int $schoolId): array
    {
        $settings = $this->settingsForSchool($schoolId);
        $students = $this->activeStudents($schoolId);
        $activeStudentCount = $students->count();
        $defaultPricePerStudent = (float) $this->pricePerStudentForSchool($schoolId);
        $revenueModel = $settings->payment_mode === 'online'
            ? 'online_transaction_fee'
            : 'offline_term_invoice';

        $totalInvoiceAmount = 0.0;
        $cbtStudentCount = 0;
        $basicStudentCount = 0;

        foreach ($students as $student) {
            $classId = (int) ($student->level_id ?? 0);
            $fee = (float) $this->pricePerStudentForSchool($schoolId, $classId ?: null, (int) $student->id);
            $totalInvoiceAmount += $fee;

            if ($this->isClassCbtDisabled($schoolId, $classId)) {
                $basicStudentCount++;
            } else {
                $cbtStudentCount++;
            }
        }

        return [
            'package' => [
                'id' => null,
                'name' => 'SchoolProfit Free Core',
                'billing_interval' => 'term',
                'duration_in_days' => 0,
                'features' => $this->coreFeatures(),
                'access_model' => 'pay_as_you_go',
            ],
            'subscription' => null,
            'price_per_student' => $defaultPricePerStudent,
            'active_student_count' => $activeStudentCount,
            'billable_student_count' => $activeStudentCount,
            'student_limit' => null,
            'current_invoice_amount' => round($totalInvoiceAmount, 2),
            'next_billing_estimate_amount' => round($totalInvoiceAmount, 2),
            'cbt_student_count' => $cbtStudentCount,
            'basic_student_count' => $basicStudentCount,
            'has_mixed_cbt_classes' => $basicStudentCount > 0 && $cbtStudentCount > 0,
            'revenue_model' => $revenueModel,
            'payment_mode' => $settings->payment_mode,
            'subscription_coverage' => null,
        ];
    }

    protected function coreFeatures(): array
    {
        return [
            ['feature_key' => 'student_management', 'feature_name' => 'Student Management', 'is_enabled' => true],
            ['feature_key' => 'teacher_management', 'feature_name' => 'Teacher Management', 'is_enabled' => true],
            ['feature_key' => 'result_management', 'feature_name' => 'Result Management', 'is_enabled' => true],
            ['feature_key' => 'fee_management', 'feature_name' => 'Fee Management', 'is_enabled' => true],
            ['feature_key' => 'online_payment', 'feature_name' => 'Online Fee Payment', 'is_enabled' => true],
            ['feature_key' => 'attendance_management', 'feature_name' => 'Attendance', 'is_enabled' => true],
            ['feature_key' => 'staff_attendance', 'feature_name' => 'Staff Attendance', 'is_enabled' => true],
            ['feature_key' => 'parent_management', 'feature_name' => 'Parent Portal', 'is_enabled' => true],
            ['feature_key' => 'bursar_management', 'feature_name' => 'Bursar Portal', 'is_enabled' => true],
            ['feature_key' => 'settings_management', 'feature_name' => 'School Settings', 'is_enabled' => true],
        ];
    }

    protected function activeSubscriptionForSchool(int $schoolId): ?Subscription
    {
        $owner = $this->ownerForSchool($schoolId);

        if (! $owner) {
            return null;
        }

        return Subscription::with('plan')
            ->where('user_id', $owner->id)
            ->where('status', 'active')
            ->latest('created_at')
            ->first();
    }

    protected function ownerForSchool(int $schoolId): ?User
    {
        $schoolOwnerId = SchoolSetting::where('id', $schoolId)->value('user_id');

        if ($schoolOwnerId) {
            $owner = User::query()
                ->where('id', $schoolOwnerId)
                ->where('school_id', $schoolId)
                ->first();

            if ($owner) {
                return $owner;
            }
        }

        return User::query()
            ->where('school_id', $schoolId)
            ->whereRaw('LOWER(role) = ?', ['admin'])
            ->orderBy('id')
            ->first();
    }

    public function applyOnlineClearance(
        int $schoolId,
        string $type,
        array $studentIds,
        int $sessionId,
        ?int $termId = null,
        bool $isFullSession = false,
        string $reference = '',
        string $channel = 'paystack',
        ?int $actorId = null,
        ?array $gatewayData = null
    ): array {
        // Idempotency check: if this reference was already successfully processed
        if (!empty($reference)) {
            $existingPayment = SchoolProfitInvoicePayment::where('reference', $reference)
                ->where('status', 'successful')
                ->first();
            if ($existingPayment) {
                $paystackResp = is_array($existingPayment->paystack_response) ? $existingPayment->paystack_response : [];
                $existingCount = (int) ($paystackResp['cleared_students_count'] ?? count($studentIds));
                $studentsList = User::where('school_id', $schoolId)
                    ->whereIn('id', $studentIds)
                    ->get(['id', 'firstname', 'surname', 'reg_no']);

                return [
                    'success' => true,
                    'already_applied' => true,
                    'message' => "Payment reference {$reference} has already been verified and clearance applied.",
                    'cleared_students_count' => $existingCount,
                    'cleared_slots' => $existingCount,
                    'total_fee' => (float) $existingPayment->amount,
                    'fee_per_student' => (float) $this->pricePerStudentForSchool($schoolId),
                    'cleared_student_ids' => $studentIds,
                    'cleared_students' => $studentsList,
                ];
            }
        }

        return DB::transaction(function () use (
            $schoolId, $type, $studentIds, $sessionId, $termId, $isFullSession, $reference, $channel, $actorId, $gatewayData
        ) {
            $feePerStudent = (float) $this->pricePerStudentForSchool($schoolId);
            $session = AcademicSession::where('school_id', $schoolId)->findOrFail($sessionId);
            $terms = Term::where('school_id', $schoolId)->whereNull('archived_at')->orderBy('id')->get();
            $termsCount = $terms->count() ?: 1;

            if ($type === 'selected' || $type === 'single') {
                $studentIds = array_values(array_unique(array_filter(array_map('intval', $studentIds))));
                $students = User::where('school_id', $schoolId)
                    ->whereIn('id', $studentIds)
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
                return [
                    'success' => false,
                    'message' => 'No matching students found for clearance.',
                    'cleared_students_count' => 0,
                    'cleared_slots' => 0,
                ];
            }

            $unpaidSlots = [];
            $targetTerms = [];
            if ($isFullSession || $type === 'session') {
                $targetTerms = $terms;
            } else {
                if (!$termId) {
                    [$currentSession, $currentTerm] = $this->currentPeriod($schoolId);
                    $termId = (int) $currentTerm?->id;
                }
                $targetTerm = $terms->firstWhere('id', $termId) ?? Term::where('school_id', $schoolId)->findOrFail($termId);
                $targetTerms = collect([$targetTerm]);
            }

            foreach ($students as $student) {
                // 1. Auto-waive zero-activity past periods
                $this->autoWaiveZeroActivityPastEntitlements($schoolId, (int) $student->id, (int) $sessionId, $termId ? (int) $termId : 0);

                // 2. Ensure current period entitlement(s)
                foreach ($targetTerms as $t) {
                    $this->ensureEntitlement($schoolId, (int) $student->id, $sessionId, (int) $t->id);
                }

                // 3. Find only eligible unpaid entitlements for this student (past arrears + current)
                $studentUnpaidQuery = StudentBillingEntitlement::where('school_id', $schoolId)
                    ->where('student_id', $student->id)
                    ->whereNotIn('status', ['paid', 'override']);

                if ($isFullSession || $type === 'session') {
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
                    $unpaidSlots[] = [
                        'student' => $student,
                        'entitlement' => $ent,
                        'term_id' => $ent->term_id,
                        'session_id' => $ent->session_id,
                    ];
                }
            }

            $slotCount = count($unpaidSlots);
            $totalFee = $slotCount * $feePerStudent;
            $clearedStudentIds = [];

            foreach ($unpaidSlots as $slot) {
                $ent = $slot['entitlement'];
                $ent->update([
                    'status' => 'paid',
                    'source' => $channel,
                    'covered_at' => now(),
                    'grace_until' => null,
                    'meta' => array_merge($ent->meta ?: [], [
                        'cleared_via' => "{$channel}_{$type}",
                        'fee_amount' => $feePerStudent,
                        'term_id' => $slot['term_id'],
                        'session_id' => $slot['session_id'],
                        'cleared_by' => $actorId,
                        'cleared_at' => now()->toIso8601String(),
                        'reference_id' => $reference,
                        'gateway_data' => $gatewayData,
                    ]),
                ]);
                $clearedStudentIds[] = (int) $slot['student']->id;
            }

            $clearedStudentIds = array_values(array_unique($clearedStudentIds));

            // Sync with active offline invoice if any
            try {
                $invoiceQuery = SchoolProfitTermInvoice::where('school_id', $schoolId)
                    ->where('session_id', $sessionId)
                    ->whereIn('status', ['issued', 'pending', 'partial']);

                if (!$isFullSession && isset($targetTerm)) {
                    $invoiceQuery->where(function ($q) use ($targetTerm) {
                        $q->where('term_id', $targetTerm->id)->orWhereNull('term_id');
                    });
                }

                $invoice = $invoiceQuery->latest()->first();

                if ($invoice && (float) $invoice->balance > 0 && $totalFee > 0) {
                    $creditAmount = min((float) $invoice->balance, $totalFee);
                    if ($creditAmount > 0) {
                        SchoolProfitInvoicePayment::updateOrCreate(
                            ['reference' => $reference],
                            [
                                'school_id' => $schoolId,
                                'invoice_id' => $invoice->id,
                                'user_id' => $actorId,
                                'amount' => $totalFee,
                                'status' => 'successful',
                                'channel' => $channel,
                                'paid_at' => now(),
                                'paystack_response' => [
                                    'channel' => $channel,
                                    'reference' => $reference,
                                    'amount' => $totalFee,
                                    'cleared_students_count' => count($clearedStudentIds),
                                    'settled_at' => now()->toIso8601String(),
                                    'gateway' => $gatewayData,
                                ],
                            ]
                        );

                        $newPaid = min((float) $invoice->amount_due, (float) $invoice->amount_paid + $creditAmount);
                        $newBalance = max(0, (float) $invoice->amount_due - $newPaid);
                        $invoice->update([
                            'amount_paid' => $newPaid,
                            'balance' => $newBalance,
                            'status' => $newBalance <= 0 ? 'paid' : ($newPaid > 0 ? 'partial' : 'issued'),
                        ]);
                    }
                }
            } catch (\Throwable $e) {
                \Log::warning("Online clearance invoice sync note: " . $e->getMessage());
            }

            $this->audit($schoolId, $actorId, "online_clearance_applied_{$channel}", null, null, [
                'type' => $type,
                'cleared_students_count' => count($clearedStudentIds),
                'slot_count' => $slotCount,
                'reference' => $reference,
                'total_fee' => $totalFee,
            ]);

            $clearedStudentsList = User::where('school_id', $schoolId)
                ->whereIn('id', $clearedStudentIds)
                ->get(['id', 'firstname', 'surname', 'reg_no']);

            return [
                'success' => true,
                'message' => "Successfully cleared " . count($clearedStudentIds) . " student(s) (" . $slotCount . " term-slots).",
                'cleared_students_count' => count($clearedStudentIds),
                'cleared_slots' => $slotCount,
                'total_fee' => $totalFee,
                'fee_per_student' => $feePerStudent,
                'cleared_student_ids' => $clearedStudentIds,
                'cleared_students' => $clearedStudentsList,
            ];
        });
    }

    public function auditSchoolActivity(int $schoolId): array
    {
        $school = SchoolSetting::find($schoolId);
        if (! $school) {
            return [
                'school' => null,
                'audit' => [],
                'summary' => [
                    'total_terms' => 0,
                    'dormant_terms_count' => 0,
                    'total_dormant_debt' => 0,
                    'blocked_students_count' => 0,
                ],
            ];
        }

        [$currentSession, $currentTerm] = $this->currentPeriod($schoolId);

        $sessions = AcademicSession::where('school_id', $schoolId)->orderByDesc('id')->get();
        $terms = Term::where('school_id', $schoolId)->orderBy('id')->get();

        $audit = [];
        $totalDormantDebt = 0.0;
        $dormantCount = 0;
        $totalBlocked = 0;

        foreach ($sessions as $session) {
            foreach ($terms as $term) {
                $periodKey = "{$session->id}_{$term->id}";

                // Results count
                $v2BatchIds = ResultBatch::where('school_id', $schoolId)
                    ->where(function ($q) use ($session, $term) {
                        $q->where('session', $session->name)->where('term', $term->name);
                    })
                    ->pluck('id');
                $v2Count = $v2BatchIds->isNotEmpty()
                    ? StudentResultV2::whereIn('batch_id', $v2BatchIds)->count()
                    : 0;

                // CBT activity
                $cbtExamIds = CbtExam::where('school_id', $schoolId)
                    ->where('academic_session_id', $session->id)
                    ->where('term_id', $term->id)
                    ->pluck('id');
                $cbtCount = $cbtExamIds->isNotEmpty()
                    ? CbtAttempt::whereIn('exam_id', $cbtExamIds)->count()
                    : 0;
                $offlineCbt = DB::table('offline_cbt_attempts')
                    ->where('school_id', $schoolId)
                    ->whereIn('exam_id', $cbtExamIds->isNotEmpty() ? $cbtExamIds : [0])
                    ->count();
                $totalCbt = $cbtCount + $offlineCbt;

                // Invoice
                $invoice = SchoolProfitTermInvoice::where('school_id', $schoolId)
                    ->where('session_id', $session->id)
                    ->where('term_id', $term->id)
                    ->first();

                // Entitlements
                $entitlements = StudentBillingEntitlement::where('school_id', $schoolId)
                    ->where('session_id', $session->id)
                    ->where('term_id', $term->id)
                    ->get();
                $entTotal = $entitlements->count();
                $entCleared = $entitlements->whereIn('status', ['paid', 'override'])->count();
                $entBlocked = max(0, $entTotal - $entCleared);

                $isCurrent = (bool) (
                    ($currentSession && $session->id === $currentSession->id && $currentTerm && $term->id === $currentTerm->id)
                    || ($session->is_current && $term->is_current)
                );

                $hasActivity = ($v2Count > 0 || $totalCbt > 0);
                $balance = (float) ($invoice?->balance ?? 0);
                $isDormant = (! $hasActivity) && (! $isCurrent) && ($entTotal > 0 || $balance > 0);
                $isWaivable = (! $isCurrent) && ($isDormant || $balance > 0 || $entBlocked > 0);

                if ($isDormant) {
                    $dormantCount++;
                    $totalDormantDebt += $balance;
                }
                $totalBlocked += $entBlocked;

                $audit[] = [
                    'period_key' => $periodKey,
                    'session_id' => $session->id,
                    'session_name' => $session->name,
                    'term_id' => $term->id,
                    'term_name' => $term->name,
                    'is_current' => $isCurrent,
                    'results_count' => $v2Count,
                    'cbt_attempts' => $totalCbt,
                    'invoice_id' => $invoice?->id,
                    'invoice_no' => $invoice?->invoice_no,
                    'invoice_status' => $invoice?->status,
                    'invoice_amount_due' => (float) ($invoice?->amount_due ?? 0),
                    'invoice_balance' => $balance,
                    'students_count' => $entTotal,
                    'cleared_students' => $entCleared,
                    'blocked_students' => $entBlocked,
                    'has_activity' => $hasActivity,
                    'is_dormant' => $isDormant,
                    'is_waivable' => $isWaivable,
                ];
            }
        }

        return [
            'school' => [
                'id' => $school->id,
                'name' => $school->school_name,
                'current_session' => $currentSession?->name,
                'current_term' => $currentTerm?->name,
            ],
            'audit' => $audit,
            'summary' => [
                'total_terms' => count($audit),
                'dormant_terms_count' => $dormantCount,
                'total_dormant_debt' => round($totalDormantDebt, 2),
                'blocked_students_count' => $totalBlocked,
            ],
        ];
    }

    public function waiveDormantBillings(int $schoolId, array $targetPeriodKeys = [], ?int $actorId = null, string $reason = ''): array
    {
        return DB::transaction(function () use ($schoolId, $targetPeriodKeys, $actorId, $reason) {
            $school = SchoolSetting::findOrFail($schoolId);
            $auditData = $this->auditSchoolActivity($schoolId);
            $termsToWaive = [];

            foreach ($auditData['audit'] as $item) {
                if ($item['is_current']) {
                    continue; // Never waive the active current term automatically
                }
                if (! empty($targetPeriodKeys) && ! in_array($item['period_key'], $targetPeriodKeys, true)) {
                    continue; // Skip if specific period keys provided and this one is not targeted
                }
                // If no specific keys provided, waive all waivable terms
                if (empty($targetPeriodKeys) && ! $item['is_waivable']) {
                    continue;
                }
                $termsToWaive[] = $item;
            }

            $waivedInvoicesCount = 0;
            $waivedDebtAmount = 0.0;
            $clearedEntitlementsCount = 0;
            $waivedPeriodNames = [];

            $customReason = trim($reason) ?: 'Dormant period waived by SuperAdmin (zero platform activity)';

            foreach ($termsToWaive as $item) {
                $sessionId = $item['session_id'];
                $termId = $item['term_id'];
                $periodLabel = "{$item['session_name']} - {$item['term_name']}";
                $waivedPeriodNames[] = $periodLabel;

                // 1. Waive Invoice
                if (! empty($item['invoice_id'])) {
                    $invoice = SchoolProfitTermInvoice::find($item['invoice_id']);
                    if ($invoice && in_array($invoice->status, ['issued', 'partial', 'overdue', 'pending'], true)) {
                        $before = $invoice->toArray();
                        $waivedDebtAmount += (float) $invoice->balance;
                        $invoice->update([
                            'status' => 'waived',
                            'balance' => 0.00,
                            'meta' => array_merge($invoice->meta ?? [], [
                                'waived_at' => now()->toDateTimeString(),
                                'waived_by' => $actorId,
                                'waiver_reason' => $customReason,
                            ]),
                        ]);
                        $waivedInvoicesCount++;
                        $this->audit($schoolId, $actorId, 'invoice_waived_dormant', $invoice, $before, $invoice->fresh()->toArray(), $customReason);
                    }
                }

                // 2. Clear Student Billing Entitlements for this period
                $updated = StudentBillingEntitlement::where('school_id', $schoolId)
                    ->where('session_id', $sessionId)
                    ->where('term_id', $termId)
                    ->whereNotIn('status', ['paid'])
                    ->update([
                        'status' => 'override',
                        'reason' => $customReason,
                        'acted_by' => $actorId,
                        'grace_until' => null,
                        'updated_at' => now(),
                    ]);
                $clearedEntitlementsCount += $updated;

                // 3. Mark SchoolBillingPeriod as waived
                SchoolBillingPeriod::withoutGlobalScopes()
                    ->where('school_id', $schoolId)
                    ->where('session_id', $sessionId)
                    ->where('term_id', $termId)
                    ->update([
                        'status' => 'waived',
                        'reason' => $customReason,
                        'updated_at' => now(),
                    ]);
            }

            // 4. Sync School Billing Period to start clean on the current active session/term
            [$currentSession, $currentTerm] = $this->currentPeriod($schoolId);
            if ($currentSession && $currentTerm) {
                $currentPeriod = $this->billingPeriodFor($schoolId, $currentSession, $currentTerm, $actorId, 'dormant_waiver_reset');
                $policy = $this->policy();
                $settings = $this->settingsForSchool($schoolId);
                $days = $settings->payment_mode === 'online' ? (int) $policy->online_grace_days : (int) $policy->offline_grace_days;
                $currentPeriod->update([
                    'billing_started_at' => now()->startOfDay(),
                    'billing_grace_ends_at' => $days > 0 ? now()->startOfDay()->addDays($days)->endOfDay() : null,
                    'status' => 'active',
                    'reason' => 'Fresh start synchronized after dormant billing waiver',
                    'updated_at' => now(),
                ]);
            }

            $this->audit($schoolId, $actorId, 'dormant_billings_batch_waived', null, null, [
                'waived_periods' => $waivedPeriodNames,
                'waived_invoices_count' => $waivedInvoicesCount,
                'waived_debt_amount' => round($waivedDebtAmount, 2),
                'cleared_entitlements_count' => $clearedEntitlementsCount,
                'reason' => $customReason,
            ], $customReason);

            return [
                'success' => true,
                'message' => "Successfully waived " . count($termsToWaive) . " dormant period(s). Cleared " . $clearedEntitlementsCount . " student record(s) and waived ₦" . number_format($waivedDebtAmount, 2) . " in past invoices. School has been synchronized to start fresh on their active session.",
                'waived_terms_count' => count($termsToWaive),
                'waived_debt_amount' => round($waivedDebtAmount, 2),
                'cleared_entitlements_count' => $clearedEntitlementsCount,
                'fresh_audit' => $this->auditSchoolActivity($schoolId),
            ];
        });
    }

    protected function invoiceNumber(): string
    {
        return 'GQ-' . now()->format('Ymd') . '-' . strtoupper(Str::random(6));
    }

    protected function audit(int $schoolId, ?int $actorId, string $action, $auditable = null, ?array $before = null, ?array $after = null, ?string $reason = null): void
    {
        SchoolBillingAuditLog::create([
            'school_id' => $schoolId,
            'actor_id' => $actorId,
            'action' => $action,
            'auditable_type' => $auditable ? get_class($auditable) : null,
            'auditable_id' => $auditable->id ?? null,
            'before' => $before,
            'after' => $after,
            'reason' => $reason,
        ]);
    }
}
