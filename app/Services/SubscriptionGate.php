<?php

namespace App\Services;

use App\Models\FeatureUsage;
use App\Models\SchoolBankAccount;
use App\Models\SchoolBillingSetting;
use App\Models\SchoolBillingTemporaryAccess;
use App\Models\Subscription;
use App\Models\SubscriptionPlanFeature;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SubscriptionGate
{
    private const CORE_FEATURES = [
        'student_management',
        'teacher_management',
        'result_management',
        'fee_management',
        'online_payment',
        'attendance_management',
        'staff_attendance',
        'parent_management',
        'bursar_management',
        'settings_management',
    ];

    public function inspect(User $user, string $featureKey, ?string $limitKey = null, int $amount = 1): array
    {
        if ($this->isPlatformUser($user)) {
            return $this->allow(null, null, null, null);
        }

        $owner = $this->resolveSchoolOwner($user);

        if (! $owner) {
            return $this->deny('school_owner_missing', 'School subscription owner was not found.', 403);
        }

        $activeTemp = SchoolBillingTemporaryAccess::withoutGlobalScopes()
            ->where('school_id', $owner->school_id)
            ->where('status', 'active')
            ->where(function ($query) {
                $query->whereNull('starts_at')->orWhere('starts_at', '<=', now());
            })
            ->where('ends_at', '>', now())
            ->latest('ends_at')
            ->first();

        if ($activeTemp) {
            $scope = $activeTemp->scope;
            $isAllowedByScope = ($scope === 'all')
                || ($scope === 'school_crud' && in_array($featureKey, [
                    'student_management', 'teacher_management', 'parent_management', 'bursar_management',
                    'settings_management', 'fee_management', 'online_payment', 'attendance_management', 'staff_attendance'
                ], true))
                || ($scope === 'student_academic' && in_array($featureKey, [
                    'result_management', 'attendance_management', 'cbt_online', 'cbt_offline',
                    'ai_cbt_question_generator', 'ai_result_comment_generator', 'ai_lesson_plan_generator'
                ], true));

            if ($isAllowedByScope) {
                return $this->allow($owner, null, [
                    'feature_key' => $this->normalizeFeatureKey($featureKey),
                    'feature_name' => 'Temporary Access (' . ucfirst(str_replace('_', ' ', $scope)) . ')',
                    'is_enabled' => true,
                    'access_model' => 'temporary_access_grant',
                ], null);
            }
        }

        if ($this->isCoreFeature($featureKey)) {
            return $this->allow($owner, null, [
                'feature_key' => $this->normalizeFeatureKey($featureKey),
                'feature_name' => 'SchoolProfit Core (Free)',
                'is_enabled' => true,
                'access_model' => 'free_core',
            ], null);
        }

        // CBT Examination Features check Edition Tier
        if (in_array($featureKey, ['cbt_online', 'cbt_offline', 'cbt', 'cbt_exam_management'], true)) {
            $schoolSetting = \App\Models\SchoolSetting::find($owner->school_id);
            $tier = $schoolSetting?->active_edition_tier ?: 'standard_cbt';
            if ($tier === 'basic_result') {
                return $this->deny(
                    'cbt_tier_upgrade_required',
                    'CBT Examination is not included in the Basic Result Edition. Please upgrade to the Full CBT & AI Edition or Annual Full Session Tier to conduct CBT exams.',
                    403,
                    ['active_tier' => 'basic_result', 'upgrade_tier' => 'standard_cbt']
                );
            }

            return $this->allow($owner, null, [
                'feature_key' => $this->normalizeFeatureKey($featureKey),
                'feature_name' => 'CBT Examination Engine',
                'is_enabled' => true,
                'access_model' => 'edition_tier',
            ], null);
        }

        // WhatsApp Messaging Add-on
        if (in_array($featureKey, ['whatsapp_notifications', 'whatsapp_messaging'], true)) {
            return $this->allow($owner, null, [
                'feature_key' => $this->normalizeFeatureKey($featureKey),
                'feature_name' => 'WhatsApp Notifications',
                'is_enabled' => true,
                'access_model' => 'addon_credit_bundle',
            ], null);
        }

        // AI Tools Add-on
        if (in_array($featureKey, [
            'ai_cbt_question_generator',
            'ai_result_comment_generator',
            'ai_lesson_plan_generator',
            'ai_scheme_work_generator',
            'ai_lesson_note_generator',
            'ai_fee_collection_assistant'
        ], true)) {
            return $this->allow($owner, null, [
                'feature_key' => $this->normalizeFeatureKey($featureKey),
                'feature_name' => 'AI Generation Tools',
                'is_enabled' => true,
                'access_model' => 'addon_ai_credits',
            ], null);
        }

        // All other standard school management features are 100% Free
        return $this->allow($owner, null, [
            'feature_key' => $this->normalizeFeatureKey($featureKey),
            'feature_name' => 'SchoolProfit Feature',
            'is_enabled' => true,
            'access_model' => 'free_core',
        ], null);

        $feature = $this->featureConfig($subscription, $featureKey);

        if ($feature === null && $this->hasConfiguredFeatures($subscription)) {
            return $this->deny('feature_missing', 'This feature is not included in your current plan.', 403, [
                'feature_key' => $featureKey,
            ]);
        }

        if ($feature !== null && array_key_exists('is_enabled', $feature) && ! (bool) $feature['is_enabled']) {
            return $this->deny('feature_disabled', 'This feature is disabled in your current plan.', 403, [
                'feature_key' => $featureKey,
            ]);
        }

        $limitCheck = $this->inspectLimit($owner, $subscription, $featureKey, $feature, $limitKey, $amount);

        if (! $limitCheck['allowed']) {
            return $limitCheck;
        }

        return $this->allow($owner, $subscription, $feature, $limitCheck['usage'] ?? null);
    }

    public function recordUsage(User $user, string $featureKey, int $amount = 1): void
    {
        if ($this->isPlatformUser($user)) {
            return;
        }

        $owner = $this->resolveSchoolOwner($user);
        $subscription = $owner ? $this->activeSubscriptionFor($owner) : null;

        if (! $owner || ! $subscription) {
            return;
        }

        if (! Schema::hasTable('feature_usages')) {
            return;
        }

        FeatureUsage::query()->updateOrCreate(
            [
                'user_id' => $owner->id,
                'subscription_id' => $subscription->id,
                'feature_key' => $featureKey,
            ],
            []
        )->increment('used_count', $amount);
    }

    private function resolveSchoolOwner(User $user): ?User
    {
        if ($this->isSchoolAdmin($user)) {
            return $user;
        }

        if (! $user->school_id) {
            return null;
        }

        return User::query()
            ->forSchool((int) $user->school_id)
            ->withRole('admin')
            ->orderBy('id')
            ->first();
    }

    private function activeSubscriptionFor(User $owner): ?Subscription
    {
        return Subscription::with('plan')
            ->where('user_id', $owner->id)
            ->where('status', 'active')
            ->latest('created_at')
            ->first();
    }

    private function featureConfig(Subscription $subscription, string $featureKey): ?array
    {
        $candidateKeys = $this->candidateFeatureKeys($featureKey);
        $normalizedFeatureKey = $this->normalizeFeatureKey($featureKey);

        if ($normalizedFeatureKey === 'whatsapp_notifications' && (bool) ($subscription->plan?->whatsapp_enabled ?? false)) {
            return [
                'feature_key' => 'whatsapp_notifications',
                'feature_name' => 'WhatsApp Notifications',
                'is_enabled' => true,
                'limit_type' => 'usage',
                'limit_count' => (int) ($subscription->plan?->whatsapp_monthly_credits ?? 0),
            ];
        }

        $relationFeature = Schema::hasTable('subscription_plan_features')
            ? SubscriptionPlanFeature::query()
                ->where('subscription_plan_id', $subscription->subscription_plan_id)
                ->whereIn('feature_key', $candidateKeys)
                ->first()
            : null;

        if ($relationFeature) {
            return [
                'feature_key' => $relationFeature->feature_key,
                'feature_name' => $relationFeature->feature_name,
                'is_enabled' => (bool) $relationFeature->is_enabled,
                'limit_type' => $relationFeature->limit_type,
                'limit_count' => (int) $relationFeature->limit_count,
            ];
        }

        return $this->jsonFeatures($subscription)
            ->first(fn ($feature) => in_array($this->normalizeFeatureKey($feature['feature_key'] ?? ''), $candidateKeys, true));
    }

    private function hasConfiguredFeatures(Subscription $subscription): bool
    {
        return (Schema::hasTable('subscription_plan_features')
                && SubscriptionPlanFeature::query()
                    ->where('subscription_plan_id', $subscription->subscription_plan_id)
                    ->exists())
            || $this->jsonFeatures($subscription)->isNotEmpty();
    }

    private function jsonFeatures(Subscription $subscription): Collection
    {
        $features = $subscription->plan?->getAttribute('features') ?? [];

        $features = $this->decodeFeatures($features);

        return collect($features)
            ->filter(fn ($feature) => is_array($feature))
            ->map(function (array $feature) {
                if (isset($feature['feature_key'])) {
                    $feature['feature_key'] = $this->normalizeFeatureKey($feature['feature_key']);
                }

                if (array_key_exists('is_enabled', $feature)) {
                    $feature['is_enabled'] = (bool) $feature['is_enabled'];
                }

                return $feature;
            })
            ->values();
    }

    private function decodeFeatures(mixed $features): array
    {
        for ($attempt = 0; $attempt < 3 && is_string($features); $attempt++) {
            $decoded = json_decode($features, true);

            if (json_last_error() !== JSON_ERROR_NONE) {
                return [];
            }

            $features = $decoded;
        }

        return is_array($features) ? $features : [];
    }

    private function candidateFeatureKeys(string $featureKey): array
    {
        $normalized = $this->normalizeFeatureKey($featureKey);

        $aliases = [
            'student_management' => ['student_management', 'support_student_management', 'students', 'add_student'],
            'teacher_management' => ['teacher_management', 'support_teacher_management', 'teachers', 'add_teacher'],
            'result_management' => ['result_management', 'support_result_management', 'results_upload', 'result_upload', 'support_results_upload', 'support_result_upload'],
            'fee_management' => ['fee_management', 'support_fee_management', 'school_fees', 'support_school_fees'],
            'finance_management' => ['finance_management', 'support_finance_management', 'finance', 'support_finance'],
            'attendance_management' => ['attendance_management', 'support_attendance_management', 'staff_attendance', 'support_staff_attendance'],
            'staff_attendance' => ['staff_attendance', 'support_staff_attendance', 'attendance_management', 'support_attendance_management'],
            'settings_management' => ['settings_management', 'support_settings_management', 'school_settings', 'support_school_settings'],
            'online_payment' => ['online_payment', 'support_online_payment', 'fee_management', 'support_fee_management'],
            'parent_management' => ['parent_management', 'support_parent_management'],
            'bursar_management' => ['bursar_management', 'support_bursar_management'],
            'hostel_management' => ['hostel_management', 'support_hostel_management'],
            'transport_management' => ['transport_management', 'support_transport_management'],
            'whatsapp_notifications' => ['whatsapp_notifications', 'support_whatsapp_notifications', 'whatsapp', 'whatsapp_messages'],
            'cbt_online' => ['cbt_online', 'cbt', 'computer_based_test', 'online_cbt', 'support_cbt_online'],
            'cbt_offline' => ['cbt_offline', 'offline_cbt', 'lan_cbt', 'support_cbt_offline'],
            'ai_cbt_question_generator' => ['ai_cbt_question_generator', 'support_ai_cbt_question_generator', 'ai_question_generator', 'cbt_ai'],
            'ai_result_comment_generator' => ['ai_result_comment_generator', 'support_ai_result_comment_generator', 'ai_result_comments', 'result_comment_ai'],
            'ai_lesson_plan_generator' => ['ai_lesson_plan_generator', 'support_ai_lesson_plan_generator', 'lesson_plan_ai', 'ai_lesson_planner'],
            'ai_scheme_work_generator' => ['ai_scheme_work_generator', 'support_ai_scheme_work_generator', 'scheme_work_ai', 'gradequest_plus'],
            'ai_lesson_note_generator' => ['ai_lesson_note_generator', 'support_ai_lesson_note_generator', 'lesson_note_ai', 'gradequest_plus'],
            'ai_fee_collection_assistant' => ['ai_fee_collection_assistant', 'support_ai_fee_collection_assistant', 'ai_fee_assistant', 'fee_collection_ai'],
            'report_card_designer' => ['report_card_designer', 'support_report_card_designer', 'custom_report_designer', 'result_template_designer'],
        ];

        return array_values(array_unique(array_map(
            fn ($key) => $this->normalizeFeatureKey($key),
            $aliases[$normalized] ?? [$normalized, 'support_' . $normalized]
        )));
    }

    private function normalizeFeatureKey(string $featureKey): string
    {
        $key = strtolower(trim($featureKey));
        $key = preg_replace('/[^a-z0-9]+/', '_', $key) ?: '';

        return trim($key, '_');
    }

    private function requiresSchoolProfitPlus(string $featureKey): bool
    {
        return in_array($this->normalizeFeatureKey($featureKey), [
            'cbt_online',
            'cbt_offline',
            'hostel_management',
            'transport_management',
            'whatsapp_notifications',
            'ai_cbt_question_generator',
            'ai_result_comment_generator',
            'ai_lesson_plan_generator',
            'ai_scheme_work_generator',
            'ai_lesson_note_generator',
            'ai_fee_collection_assistant',
        ], true);
    }

    private function isSchoolProfitPlusPlan(string $planName): bool
    {
        $normalized = $this->normalizeFeatureKey($planName);

        if (
            str_contains($normalized, 'plus') ||
            str_contains($normalized, 'prime') ||
            str_contains($normalized, 'growth') ||
            str_contains($normalized, 'starter') ||
            str_contains($normalized, 'enterprise')
        ) {
            return true;
        }

        return in_array($normalized, [
            'gradequest_plus',
            'gradequestplus',
            'legacy_plus',
            'gradequest_plus_starter',
            'gradequest_plus_growth',
            'gradequest_plus_prime',
            'gradequest_enterprise',
            'enterprise',
        ], true);
    }

    private function isCoreFeature(string $featureKey): bool
    {
        $candidateKeys = $this->candidateFeatureKeys($featureKey);

        return collect(self::CORE_FEATURES)
            ->map(fn ($key) => $this->normalizeFeatureKey($key))
            ->intersect($candidateKeys)
            ->isNotEmpty();
    }

    private function schoolHasOnlineCoreAccess(int $schoolId): bool
    {
        if ($schoolId <= 0) {
            return false;
        }

        $settings = SchoolBillingSetting::query()
            ->where('school_id', $schoolId)
            ->first();

        // Check if school has an active connected bank account with online enabled
        $hasActiveBankAccount = SchoolBankAccount::query()
            ->where('school_id', $schoolId)
            ->where('is_active', true)
            ->where('online_payment_enabled', true)
            ->exists();

        if ($hasActiveBankAccount) {
            // Auto-sync SchoolBillingSetting to online mode if not already configured
            if (! $settings || $settings->payment_mode !== 'online') {
                SchoolBillingSetting::updateOrCreate(
                    ['school_id' => $schoolId],
                    ['payment_mode' => 'online']
                );
            }

            return true;
        }

        if (! $settings || $settings->payment_mode !== 'online') {
            return false;
        }

        return $hasActiveBankAccount;
    }

    private function inspectLimit(
        User $owner,
        Subscription $subscription,
        string $featureKey,
        ?array $feature,
        ?string $limitKey,
        int $amount
    ): array {
        $limitKey = $limitKey ?: $this->defaultLimitKey($featureKey);

        return match ($limitKey) {
            'students' => $this->inspectStudentLimit($owner, $subscription, $amount),
            'teachers' => $this->inspectTeacherLimit($owner, $subscription, $amount),
            'usage' => $this->inspectFeatureUsage($owner, $subscription, $featureKey, $feature, $amount),
            default => ['allowed' => true],
        };
    }

    private function inspectStudentLimit(User $owner, Subscription $subscription, int $amount): array
    {
        $limit = $this->studentLimitFor($subscription);

        if (! $limit || (int) $limit <= 0) {
            return ['allowed' => true];
        }

        $used = User::query()
            ->forSchool((int) $owner->school_id)
            ->withRole('student')
            ->where('status', 1)
            ->count();

        if (($used + $amount) > (int) $limit) {
            return $this->deny('student_limit_exceeded', "Student limit reached ({$used}/{$limit}). Upgrade your plan to add more students.", 429, [
                'limit_key' => 'students',
                'limit' => (int) $limit,
                'used' => $used,
                'requested' => $amount,
            ]);
        }

        return [
            'allowed' => true,
            'usage' => ['limit_key' => 'students', 'limit' => (int) $limit, 'used' => $used],
        ];
    }

    private function studentLimitFor(Subscription $subscription): ?int
    {
        $planLimit = $subscription->plan?->max_students;

        if ($planLimit === null || (int) $planLimit <= 0) {
            return null;
        }

        return (int) $planLimit;
    }

    private function inspectTeacherLimit(User $owner, Subscription $subscription, int $amount): array
    {
        $limit = $subscription->plan?->max_teachers;

        if (! $limit || (int) $limit <= 0) {
            return ['allowed' => true];
        }

        $used = User::query()
            ->forSchool((int) $owner->school_id)
            ->withRole('teacher')
            ->where('status', 1)
            ->count();

        if (($used + $amount) > (int) $limit) {
            return $this->deny('teacher_limit_exceeded', "Teacher limit reached ({$used}/{$limit}). Upgrade your plan to add more teachers.", 429, [
                'limit_key' => 'teachers',
                'limit' => (int) $limit,
                'used' => $used,
                'requested' => $amount,
            ]);
        }

        return [
            'allowed' => true,
            'usage' => ['limit_key' => 'teachers', 'limit' => (int) $limit, 'used' => $used],
        ];
    }

    private function inspectFeatureUsage(User $owner, Subscription $subscription, string $featureKey, ?array $feature, int $amount): array
    {
        $limit = (int) ($feature['limit_count'] ?? 0);

        if ($limit <= 0) {
            return ['allowed' => true];
        }

        if (! Schema::hasTable('feature_usages')) {
            return [
                'allowed' => true,
                'usage' => ['limit_key' => 'usage', 'limit' => $limit, 'used' => 0],
            ];
        }

        $usage = FeatureUsage::query()
            ->where('user_id', $owner->id)
            ->where('subscription_id', $subscription->id)
            ->where('feature_key', $featureKey)
            ->first();

        $used = (int) ($usage?->used_count ?? 0);

        if (($used + $amount) > $limit) {
            return $this->deny('feature_usage_limit_exceeded', "Feature usage limit reached ({$used}/{$limit}). Upgrade your plan to continue.", 429, [
                'feature_key' => $featureKey,
                'limit_key' => 'usage',
                'limit' => $limit,
                'used' => $used,
                'requested' => $amount,
            ]);
        }

        return [
            'allowed' => true,
            'usage' => ['limit_key' => 'usage', 'limit' => $limit, 'used' => $used],
        ];
    }

    private function defaultLimitKey(string $featureKey): ?string
    {
        return match ($featureKey) {
            'student_management', 'students', 'add_student' => 'students',
            'teacher_management', 'teachers', 'add_teacher' => 'teachers',
            default => null,
        };
    }

    private function isSchoolAdmin(User $user): bool
    {
        $role = strtolower(str_replace([' ', '-'], '_', trim((string) $user->role)));
        $norm = User::normalizeRole($user->role);

        return in_array($role, ['admin', 'owner', 'proprietor', 'school_owner', 'school_admin', 'principal', 'operator', 'school_operator', 'super_admin', 'superadmin'], true)
            || in_array($norm, ['proprietor', 'principal', 'operator', 'super_admin'], true);
    }

    private function isPlatformUser(User $user): bool
    {
        $role = strtolower(str_replace(['-', '_', ' '], '', (string) $user->role));

        return in_array($role, [
            'superadmin',
            'platformadmin',
            'supportadmin',
            'salesadmin',
            'financeadmin',
        ], true);
    }

    private function allow(?User $owner, ?Subscription $subscription, ?array $feature, ?array $usage): array
    {
        return [
            'allowed' => true,
            'owner_id' => $owner?->id,
            'subscription_id' => $subscription?->id,
            'plan_name' => $subscription?->plan?->name,
            'feature' => $feature,
            'usage' => $usage,
        ];
    }

    private function deny(string $reason, string $message, int $status, array $extra = []): array
    {
        return array_merge([
            'allowed' => false,
            'reason' => $reason,
            'message' => $message,
            'status' => $status,
        ], $extra);
    }
}


