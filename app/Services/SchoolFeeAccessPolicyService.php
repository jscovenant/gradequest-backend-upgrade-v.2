<?php

namespace App\Services;

use App\Models\SchoolSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class SchoolFeeAccessPolicyService
{
    public const DEFAULT_POLICY = [
        'enabled' => false,
        'result_access_enabled' => true,
        'result_min_payment_percent' => 100,
        'result_scope' => 'selected_period',
        'cbt_access_enabled' => false,
        'cbt_min_payment_percent' => 100,
        'cbt_scope' => 'selected_period',
        'installment_enabled' => false,
        'installment_type' => 'two_installments_70_30',
        'min_initial_installment_percent' => 70,
        'message' => 'Result access is currently unavailable because the required school fee payment has not been completed.',
        'cbt_message' => 'Access denied. Complete the required school fee payment before starting this exam.',
        'installment_message' => 'This school requires a minimum initial payment of :percent% (:amount) for the term.',
        'bank_charge_bearer' => 'parent',
        'bank_charge_amount' => 200.0,
        'platform_fee_bearer' => 'school',
        'active_edition_tier' => 'standard_cbt',
        'active_payment_gateway' => 'monnify',
        'full_payment_discount_enabled' => false,
        'full_payment_discount_type' => 'percentage',
        'full_payment_discount_value' => 0.0,
        'full_payment_discount_message' => 'Pay your school fees in full upfront and enjoy a special discount!',
    ];

    public function policyForSchool(int $schoolId): array
    {
        $school = SchoolSetting::find($schoolId);
        $raw = $school?->fee_access_policy;
        $policy = is_array($raw) ? $raw : (json_decode((string) $raw, true) ?: []);

        $globalPolicy = DB::table('gradequest_billing_policies')->orderByDesc('id')->first();
        $basicPrice = (float) ($globalPolicy->basic_tier_price_per_student ?? 300.00);
        $cbtPrice = (float) ($globalPolicy->standard_cbt_tier_price_per_student ?? ($globalPolicy->platform_fee_per_student ?? 500.00));
        $annualMultiplier = (float) ($globalPolicy->annual_full_session_multiplier ?? 3.00);
        $annualDiscount = (float) ($globalPolicy->annual_session_discount_percent ?? 0.00);
        $defaultBankCharge = (float) ($globalPolicy->default_bank_charge_amount ?? 200.00);

        $activeTier = $policy['active_edition_tier'] ?? ($school?->active_edition_tier ?: 'standard_cbt');

        $merged = array_merge(self::DEFAULT_POLICY, $policy);
        $merged['active_edition_tier'] = $activeTier;

        $activePlatformFee = match ($activeTier) {
            'basic_result' => $basicPrice,
            'annual_full_session' => round($cbtPrice * $annualMultiplier * (1 - ($annualDiscount / 100)), 2),
            default => $cbtPrice,
        };

        $merged['basic_tier_price'] = $basicPrice;
        $merged['standard_cbt_tier_price'] = $cbtPrice;
        $merged['annual_full_session_price'] = round($cbtPrice * $annualMultiplier * (1 - ($annualDiscount / 100)), 2);
        $merged['annual_session_multiplier'] = $annualMultiplier;
        $merged['annual_session_discount_percent'] = $annualDiscount;
        $merged['platform_fee_amount'] = $activePlatformFee;
        $merged['bank_charge_amount'] = $defaultBankCharge;
        $merged['default_bank_charge_amount'] = $defaultBankCharge;

        return $merged;
    }

    public function updatePolicy(int $schoolId, array $data): array
    {
        $current = $this->policyForSchool($schoolId);
        $globalPolicy = DB::table('gradequest_billing_policies')->orderByDesc('id')->first();
        $defaultBankCharge = (float) ($globalPolicy->default_bank_charge_amount ?? 200.00);

        $policy = array_merge($current, [
            'enabled' => array_key_exists('enabled', $data)
                ? (bool) $data['enabled']
                : (($current['enabled'] ?? false) || ! empty($data['result_access_enabled']) || ! empty($data['cbt_access_enabled']) || ! empty($data['installment_enabled'])),
            'result_access_enabled' => array_key_exists('result_access_enabled', $data) ? (bool) $data['result_access_enabled'] : ($current['result_access_enabled'] ?? true),
            'result_min_payment_percent' => max(0, min(100, (float) ($data['result_min_payment_percent'] ?? ($current['result_min_payment_percent'] ?? 100)))),
            'result_scope' => in_array(($data['result_scope'] ?? ''), ['selected_period', 'all_outstanding'], true)
                ? $data['result_scope']
                : ($current['result_scope'] ?? 'selected_period'),
            'cbt_access_enabled' => array_key_exists('cbt_access_enabled', $data) ? (bool) $data['cbt_access_enabled'] : ($current['cbt_access_enabled'] ?? false),
            'cbt_min_payment_percent' => max(0, min(100, (float) ($data['cbt_min_payment_percent'] ?? ($current['cbt_min_payment_percent'] ?? 100)))),
            'cbt_scope' => in_array(($data['cbt_scope'] ?? ''), ['selected_period', 'all_outstanding'], true)
                ? $data['cbt_scope']
                : ($current['cbt_scope'] ?? 'selected_period'),
            'installment_enabled' => array_key_exists('installment_enabled', $data) ? (bool) $data['installment_enabled'] : ($current['installment_enabled'] ?? false),
            'installment_type' => in_array(($data['installment_type'] ?? ''), ['two_installments_70_30', 'two_installments_50_50', 'three_installments_40_30_30', 'full_only', 'custom'], true)
                ? $data['installment_type']
                : ($current['installment_type'] ?? 'two_installments_70_30'),
            'min_initial_installment_percent' => max(1, min(100, (float) ($data['min_initial_installment_percent'] ?? ($current['min_initial_installment_percent'] ?? 70)))),
            'message' => trim((string) ($data['message'] ?? ($current['message'] ?? self::DEFAULT_POLICY['message']))) ?: self::DEFAULT_POLICY['message'],
            'cbt_message' => trim((string) ($data['cbt_message'] ?? ($current['cbt_message'] ?? self::DEFAULT_POLICY['cbt_message']))) ?: self::DEFAULT_POLICY['cbt_message'],
            'installment_message' => trim((string) ($data['installment_message'] ?? ($current['installment_message'] ?? self::DEFAULT_POLICY['installment_message']))) ?: self::DEFAULT_POLICY['installment_message'],
            'bank_charge_bearer' => in_array(($data['bank_charge_bearer'] ?? ''), ['parent', 'school'], true) ? $data['bank_charge_bearer'] : ($current['bank_charge_bearer'] ?? 'parent'),
            'bank_charge_amount' => $defaultBankCharge,
            'platform_fee_bearer' => in_array(($data['platform_fee_bearer'] ?? ''), ['parent', 'school'], true) ? $data['platform_fee_bearer'] : ($current['platform_fee_bearer'] ?? 'school'),
            'active_edition_tier' => in_array(($data['active_edition_tier'] ?? ''), ['basic_result', 'standard_cbt', 'annual_full_session'], true) ? $data['active_edition_tier'] : ($current['active_edition_tier'] ?? 'standard_cbt'),
            'active_payment_gateway' => in_array(($data['active_payment_gateway'] ?? ''), ['wema_alat', 'monnify', 'paystack'], true) ? $data['active_payment_gateway'] : ($current['active_payment_gateway'] ?? 'wema_alat'),
            'full_payment_discount_enabled' => array_key_exists('full_payment_discount_enabled', $data) ? (bool) $data['full_payment_discount_enabled'] : ($current['full_payment_discount_enabled'] ?? false),
            'full_payment_discount_type' => in_array(($data['full_payment_discount_type'] ?? ''), ['percentage', 'fixed'], true) ? $data['full_payment_discount_type'] : ($current['full_payment_discount_type'] ?? 'percentage'),
            'full_payment_discount_value' => max(0, (float) ($data['full_payment_discount_value'] ?? ($current['full_payment_discount_value'] ?? 0))),
            'full_payment_discount_message' => trim((string) ($data['full_payment_discount_message'] ?? ($current['full_payment_discount_message'] ?? self::DEFAULT_POLICY['full_payment_discount_message']))) ?: self::DEFAULT_POLICY['full_payment_discount_message'],
        ]);

        $updateColumns = [
            'fee_access_policy' => json_encode($policy),
            'updated_at' => now(),
        ];

        if (! empty($policy['active_edition_tier'])) {
            $updateColumns['active_edition_tier'] = $policy['active_edition_tier'];
        }
        if (! empty($policy['bank_charge_bearer'])) {
            $updateColumns['bank_charge_bearer'] = $policy['bank_charge_bearer'];
        }
        $updateColumns['bank_charge_amount'] = $defaultBankCharge;
        if (! empty($policy['platform_fee_bearer'])) {
            $updateColumns['platform_fee_bearer'] = $policy['platform_fee_bearer'];
        }
        if (! empty($policy['active_payment_gateway'])) {
            $updateColumns['active_payment_gateway'] = $policy['active_payment_gateway'];
        }

        SchoolSetting::where('id', $schoolId)->update($updateColumns);

        return $this->policyForSchool($schoolId);
    }

    public function calculateFullPaymentDiscount(int $schoolId, float $totalTermAmount, float $totalPaid, float $balance): array
    {
        $policy = $this->policyForSchool($schoolId);
        $enabled = (bool) ($policy['full_payment_discount_enabled'] ?? false);
        $type = (string) ($policy['full_payment_discount_type'] ?? 'percentage');
        $value = (float) ($policy['full_payment_discount_value'] ?? 0.0);
        $customMessage = (string) ($policy['full_payment_discount_message'] ?? self::DEFAULT_POLICY['full_payment_discount_message']);

        $discountAmount = 0.0;
        if ($enabled && $value > 0 && $balance > 0) {
            if ($type === 'percentage') {
                $base = $totalTermAmount > 0 ? $totalTermAmount : $balance;
                $discountAmount = round(($value / 100) * $base, 2);
            } else {
                $discountAmount = round($value, 2);
            }
            $discountAmount = min($discountAmount, $balance);
        }

        $discountedPayable = max(0, round($balance - $discountAmount, 2));
        $formattedDiscount = $type === 'percentage' ? "{$value}%" : '₦' . number_format($value, 2);
        $message = str_replace([':discount', ':amount'], [$formattedDiscount, '₦' . number_format($discountAmount, 2)], $customMessage);

        return [
            'enabled' => $enabled && $discountAmount > 0,
            'discount_type' => $type,
            'discount_value' => $value,
            'discount_amount' => $discountAmount,
            'original_balance' => round($balance, 2),
            'discounted_payable_amount' => $discountedPayable,
            'formatted_discount' => $formattedDiscount,
            'message' => $message,
        ];
    }

    public function calculateInstallmentPlan(int $schoolId, float $totalTermAmount, float $totalPaid, float $balance): array
    {
        $policy = $this->policyForSchool($schoolId);
        $enabled = (bool) ($policy['installment_enabled'] ?? false);
        $minPercent = (float) ($policy['min_initial_installment_percent'] ?? 70);
        $type = (string) ($policy['installment_type'] ?? 'two_installments_70_30');

        if ($type === 'two_installments_50_50') {
            $minPercent = 50;
        } elseif ($type === 'three_installments_40_30_30') {
            $minPercent = 40;
        } elseif ($type === 'full_only') {
            $minPercent = 100;
        } elseif ($type === 'two_installments_70_30') {
            $minPercent = 70;
        }

        $effectiveBase = $totalTermAmount > 0 ? $totalTermAmount : ($totalPaid + $balance);
        $minInitialAmount = round(($minPercent / 100) * $effectiveBase, 2);
        $secondStageTarget = $type === 'three_installments_40_30_30'
            ? round(0.70 * $effectiveBase, 2)
            : round($effectiveBase, 2);

        if (! $enabled) {
            $minPayableNow = $balance > 0 ? round(min($balance, 100), 2) : 0.0;
        } elseif ($balance <= 0) {
            $minPayableNow = 0.0;
        } elseif ($type === 'full_only' || $minPercent >= 100) {
            $minPayableNow = round($balance, 2);
        } elseif ($totalPaid + 0.01 < $minInitialAmount) {
            // Stage 1: enforce minimum initial installment threshold
            $minPayableNow = round(min($balance, max(0.0, $minInitialAmount - $totalPaid)), 2);
        } elseif ($type === 'three_installments_40_30_30' && ($totalPaid + 0.01 < $secondStageTarget)) {
            // Stage 2 of 40/30/30: enforce reaching 70% cumulative paid
            $minPayableNow = round(min($balance, max(0.0, $secondStageTarget - $totalPaid)), 2);
        } else {
            // Final stage (2nd of 70/30, 50/50, custom, or 3rd of 40/30/30): require remaining balance
            $minPayableNow = round($balance, 2);
        }

        $fullDiscount = $this->calculateFullPaymentDiscount($schoolId, $effectiveBase, $totalPaid, $balance);

        $presets = [];
        if ($balance > 0) {
            $presets[] = [
                'label' => $fullDiscount['enabled'] ? "Full Payment (Save {$fullDiscount['formatted_discount']})" : 'Full Payment (100%)',
                'percent' => 100,
                'amount' => $fullDiscount['enabled'] ? $fullDiscount['discounted_payable_amount'] : round($balance, 2),
                'original_amount' => round($balance, 2),
                'discount_amount' => $fullDiscount['discount_amount'],
                'discount_applied' => $fullDiscount['enabled'],
            ];

            if ($enabled && $type !== 'full_only' && $minPercent < 100) {
                if ($totalPaid + 0.01 < $minInitialAmount && $balance > ($minPayableNow + 0.01)) {
                    $presets[] = [
                        'label' => "1st Installment ({$minPercent}%)",
                        'percent' => $minPercent,
                        'amount' => $minPayableNow,
                        'original_amount' => $minPayableNow,
                        'discount_amount' => 0,
                        'discount_applied' => false,
                    ];
                } elseif ($type === 'three_installments_40_30_30' && ($totalPaid + 0.01 < $secondStageTarget) && $balance > ($minPayableNow + 0.01)) {
                    $presets[] = [
                        'label' => '2nd Installment (30%)',
                        'percent' => 30,
                        'amount' => $minPayableNow,
                        'original_amount' => $minPayableNow,
                        'discount_amount' => 0,
                        'discount_applied' => false,
                    ];
                } elseif ($totalPaid + 0.01 >= $minInitialAmount) {
                    $remPercent = $type === 'three_installments_40_30_30'
                        ? 30
                        : ($type === 'two_installments_50_50' ? 50 : max(0, 100 - $minPercent));
                    $stepLabel = $type === 'three_installments_40_30_30'
                        ? "3rd Installment ({$remPercent}% Balance)"
                        : "2nd Installment ({$remPercent}% Balance)";
                    $presets[] = [
                        'label' => $stepLabel,
                        'percent' => $remPercent,
                        'amount' => round($balance, 2),
                        'original_amount' => round($balance, 2),
                        'discount_amount' => 0,
                        'discount_applied' => false,
                    ];
                }
            }
        }

        return [
            'enabled' => $enabled,
            'installment_type' => $type,
            'min_initial_percent' => $minPercent,
            'min_initial_amount' => $minInitialAmount,
            'min_payable_now' => $minPayableNow,
            'presets' => $presets,
            'full_payment_discount' => $fullDiscount,
            'message' => str_replace([':percent', ':amount'], [(string) $minPercent, number_format($minPayableNow > 0 ? $minPayableNow : $minInitialAmount, 2)], (string) ($policy['installment_message'] ?? '')),
        ];
    }

    /**
     * Validate an incoming payment amount against the school's active installment policy.
     * Returns null when valid, or a structured 422 payload when rejected.
     */
    public function assertInstallmentPaymentAllowed(
        int $schoolId,
        float $totalTermAmount,
        float $totalPaid,
        float $balance,
        float $incomingAmount,
        bool $allowFullDiscount = true
    ): ?array {
        $plan = $this->calculateInstallmentPlan($schoolId, $totalTermAmount, $totalPaid, $balance);

        if (empty($plan['enabled']) || $balance <= 0) {
            return null;
        }

        $fullDiscount = $plan['full_payment_discount'] ?? [];
        if (
            $allowFullDiscount
            && ! empty($fullDiscount['enabled'])
            && abs($incomingAmount - (float) ($fullDiscount['discounted_payable_amount'] ?? -1)) < 0.01
        ) {
            return null;
        }

        $minRequired = (float) ($plan['min_payable_now'] ?? 0);
        if ($plan['installment_type'] === 'full_only' && $incomingAmount < ($balance - 0.01)) {
            return [
                'message' => 'This school requires Full Payment (100%). Partial or installment payments are not permitted under the active policy.',
                'min_payable_now' => round($balance, 2),
                'installment_plan' => $plan,
            ];
        }

        if ($incomingAmount < ($minRequired - 0.01)) {
            $msg = $plan['message'] ?: ('Minimum installment payment required is ₦' . number_format($minRequired, 2));
            return [
                'message' => $msg,
                'min_payable_now' => $minRequired,
                'installment_plan' => $plan,
            ];
        }

        return null;
    }

    /**
     * Aggregate all student fee records (both paid and unpaid) for a single target term
     * so multi-item partial/full payments calculate accurate installment percentages.
     */
    public function studentTermFeeAggregates(int $schoolId, int $studentId, ?int $sessionId = null, ?int $termId = null): array
    {
        if (! $sessionId || ! $termId) {
            [$currentSession, $currentTerm] = app(SchoolBillingService::class)->currentPeriod($schoolId);
            $hasCurrentOutstanding = $currentSession && $currentTerm && DB::table('student_fees')
                ->where('school_id', $schoolId)
                ->where('student_id', $studentId)
                ->where('session_id', $currentSession->id)
                ->where('term_id', $currentTerm->id)
                ->where('balance', '>', 0)
                ->exists();

            if ($hasCurrentOutstanding) {
                $sessionId = $sessionId ?: (int) $currentSession->id;
                $termId = $termId ?: (int) $currentTerm->id;
            } else {
                $firstUnpaid = DB::table('student_fees')
                    ->where('school_id', $schoolId)
                    ->where('student_id', $studentId)
                    ->where('balance', '>', 0)
                    ->orderBy('session_id')
                    ->orderBy('term_id')
                    ->orderBy('id')
                    ->first(['session_id', 'term_id']);

                if ($firstUnpaid) {
                    $sessionId = $sessionId ?: (int) $firstUnpaid->session_id;
                    $termId = $termId ?: (int) $firstUnpaid->term_id;
                } elseif ($currentSession && $currentTerm) {
                    $sessionId = $sessionId ?: (int) $currentSession->id;
                    $termId = $termId ?: (int) $currentTerm->id;
                }
            }
        }

        $query = DB::table('student_fees')
            ->where('school_id', $schoolId)
            ->where('student_id', $studentId);

        if ($sessionId) {
            $query->where('session_id', $sessionId);
        }
        if ($termId) {
            $query->where('term_id', $termId);
        }

        $fees = $query->get(['total_amount', 'gross_amount', 'discount_amount', 'discount_status', 'amount_paid', 'balance']);
        $netTotal = (float) $fees->sum(function ($f) {
            $gross = (float) ($f->gross_amount ?: $f->total_amount);
            $discount = ($f->discount_status ?? null) === 'approved' ? (float) ($f->discount_amount ?? 0) : 0.0;
            $fallback = (float) ($f->total_amount ?? 0);
            return ($f->discount_status ?? null) === 'approved' ? max(0.0, $gross - $discount) : $fallback;
        });

        return [
            'session_id' => $sessionId,
            'term_id' => $termId,
            'total_amount' => round($netTotal, 2),
            'amount_paid' => round((float) $fees->sum('amount_paid'), 2),
            'balance' => round((float) $fees->sum('balance'), 2),
        ];
    }

    public function resultAccessStatus(int $schoolId, int $studentId, string $session, string $term): array
    {
        $policy = $this->policyForSchool($schoolId);
        $summary = $this->feeSummary($schoolId, $studentId, $session, $term, (string) ($policy['result_scope'] ?? 'selected_period'));

        $requiredPercent = (float) ($policy['result_min_payment_percent'] ?? 100);
        // Student Result & Report Card Gate is governed directly by its own switch (`result_access_enabled`).
        $gatekeeperActive = (bool) ($policy['result_access_enabled'] ?? true);
        $allowed = ! $gatekeeperActive || $this->meetsFeeThreshold($summary, $requiredPercent);

        return [
            'allowed' => $allowed,
            'gatekeeper_active' => $gatekeeperActive,
            'message' => $allowed ? null : (string) $policy['message'],
            'required_percent' => $requiredPercent,
            'policy' => $policy,
            'summary' => $summary,
        ];
    }

    public function assertResultAccess(User $viewer, int $schoolId, int $studentId, string $session, string $term): ?array
    {
        $role = User::normalizeRole((string) $viewer->role);
        if (in_array($role, [
            'super_admin',
            'platform_staff',
            'proprietor',
            'principal',
            'operator',
            'bursar',
            'teacher',
            'class_teacher',
            'subject_teacher',
            'staff',
            'school_admin',
            'admin',
        ], true)) {
            return null;
        }

        $status = $this->resultAccessStatus($schoolId, $studentId, $session, $term);

        return $status['allowed'] ? null : $status;
    }

    public function cbtAccessStatus(int $schoolId, int $studentId, ?int $sessionId, ?int $termId): array
    {
        $policy = $this->policyForSchool($schoolId);
        $scope = (string) ($policy['cbt_scope'] ?? 'selected_period');
        $gatekeeperActive = (bool) ($policy['cbt_access_enabled'] ?? false);

        if ($gatekeeperActive && $scope !== 'all_outstanding' && (! $sessionId || ! $termId)) {
            [$currentSession, $currentTerm] = app(SchoolBillingService::class)->currentPeriod($schoolId);
            $sessionId = $sessionId ?: ($currentSession ? (int) $currentSession->id : null);
            $termId = $termId ?: ($currentTerm ? (int) $currentTerm->id : null);
        }

        $summary = $this->feeSummaryByIds($schoolId, $studentId, $sessionId, $termId, $scope);

        $requiredPercent = (float) ($policy['cbt_min_payment_percent'] ?? 100);
        // CBT Exam Room Gatekeeper is governed directly by its active/inactive switch (`cbt_access_enabled`).
        $allowed = ! $gatekeeperActive || $this->meetsFeeThreshold($summary, $requiredPercent);

        return [
            'allowed' => $allowed,
            'gatekeeper_active' => $gatekeeperActive,
            'message' => $allowed ? null : (string) ($policy['cbt_message'] ?? self::DEFAULT_POLICY['cbt_message']),
            'required_percent' => $requiredPercent,
            'policy' => $policy,
            'summary' => $summary,
        ];
    }

    /**
     * Evaluate whether a student's fee summary satisfies the required settlement threshold.
     */
    private function meetsFeeThreshold(array $summary, float $requiredPercent): bool
    {
        if ((float) ($summary['total_amount'] ?? 0) <= 0 || (float) ($summary['balance'] ?? 0) <= 0.01) {
            return true;
        }

        return $requiredPercent < 100
            && (float) ($summary['payment_percent'] ?? 0) >= $requiredPercent;
    }

    public function assertCbtAccess(int $schoolId, int $studentId, ?int $sessionId, ?int $termId): ?array
    {
        $status = $this->cbtAccessStatus($schoolId, $studentId, $sessionId, $termId);

        return $status['allowed'] ? null : $status;
    }

    public function feeSummary(int $schoolId, int $studentId, string $session, string $term, string $scope = 'selected_period'): array
    {
        $query = DB::table('student_fees as sf')
            ->join('academic_sessions as s', 's.id', '=', 'sf.session_id')
            ->join('terms as t', 't.id', '=', 'sf.term_id')
            ->where('sf.school_id', $schoolId)
            ->where('sf.student_id', $studentId);

        if ($scope !== 'all_outstanding') {
            $normalizedSession = strtolower(trim($session));
            $normalizedTerm = strtolower(trim($term));
            $query->whereRaw('LOWER(TRIM(s.name)) = ?', [$normalizedSession])
                  ->whereRaw('LOWER(TRIM(t.name)) = ?', [$normalizedTerm]);
        }

        $summary = $this->summarizeStudentFeeQuery($query);

        return [
            'scope' => $scope,
            'session' => $session,
            'term' => $term,
            'total_amount' => $summary['total_amount'],
            'amount_paid' => $summary['amount_paid'],
            'balance' => $summary['balance'],
            'payment_percent' => $summary['payment_percent'],
        ];
    }

    public function feeSummaryByIds(int $schoolId, int $studentId, ?int $sessionId, ?int $termId, string $scope = 'selected_period'): array
    {
        $query = DB::table('student_fees as sf')
            ->where('sf.school_id', $schoolId)
            ->where('sf.student_id', $studentId);

        if ($scope !== 'all_outstanding') {
            if ($sessionId) {
                $query->where('sf.session_id', $sessionId);
            }

            if ($termId) {
                $query->where('sf.term_id', $termId);
            }
        }

        $summary = $this->summarizeStudentFeeQuery($query);

        return [
            'scope' => $scope,
            'session_id' => $sessionId,
            'term_id' => $termId,
            'total_amount' => $summary['total_amount'],
            'amount_paid' => $summary['amount_paid'],
            'balance' => $summary['balance'],
            'payment_percent' => $summary['payment_percent'],
        ];
    }

    /**
     * Aggregate net fees, amount paid, balance, and settlement percentage from a student_fees query.
     */
    private function summarizeStudentFeeQuery($query): array
    {
        $fees = $query->get(['sf.total_amount', 'sf.gross_amount', 'sf.discount_amount', 'sf.discount_status', 'sf.amount_paid', 'sf.balance', 'sf.status']);

        $total = round((float) $fees->sum(function ($f) {
            $gross = (float) ($f->gross_amount ?: $f->total_amount);
            $discount = ($f->discount_status ?? null) === 'approved' ? (float) ($f->discount_amount ?? 0) : 0.0;
            $fallback = (float) ($f->total_amount ?? 0);

            return ($f->discount_status ?? null) === 'approved' ? max(0.0, $gross - $discount) : $fallback;
        }), 2);
        $paid = round((float) $fees->sum('amount_paid'), 2);
        $balance = round(max(0, (float) $fees->sum(function ($f) {
            if (strtolower((string) ($f->status ?? '')) === 'paid') {
                return 0.0;
            }
            return (float) ($f->balance ?? 0);
        })), 2);
        $percent = ($total > 0 && $balance > 0.01) ? round(min(100, ($paid / $total) * 100), 2) : 100.0;

        return [
            'total_amount' => $total,
            'amount_paid' => $paid,
            'balance' => $balance,
            'payment_percent' => $percent,
        ];
    }
}
