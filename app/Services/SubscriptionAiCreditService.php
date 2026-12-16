<?php

namespace App\Services;

use App\Models\AiCreditTransaction;
use App\Models\SchoolProfitBillingPolicy;
use App\Models\SchoolStaffAiCreditAllocation;
use App\Models\Subscription;
use App\Models\SubscriptionAiUsage;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class SubscriptionAiCreditService
{
    public function getActiveSchoolSubscription(int $schoolId): ?Subscription
    {
        $admin = User::query()
            ->where('school_id', $schoolId)
            ->whereIn('role', ['Admin', 'admin', 'proprietor', 'Proprietor', 'owner', 'Owner'])
            ->first();

        if (! $admin) {
            return null;
        }

        return Subscription::query()
            ->with('plan')
            ->where('user_id', $admin->id)
            ->where('status', 'active')
            ->where(function ($query) {
                $query->whereNull('ends_at')->orWhere('ends_at', '>=', now());
            })
            ->latest('id')
            ->first();
    }

    public function getOrCreateCurrentCycleUsage(int $schoolId): SubscriptionAiUsage
    {
        $subscription = $this->getActiveSchoolSubscription($schoolId);

        if ($subscription) {
            [$cycleStart, $cycleEnd] = $this->resolveCycleDates($subscription);
            return DB::transaction(function () use ($subscription, $schoolId, $cycleStart, $cycleEnd) {
                return $this->getOrCreateUsageForSubscription($subscription, $schoolId, $cycleStart, $cycleEnd);
            });
        }

        // Free Core Pay-As-You-Go: school-level AI usage record
        return DB::transaction(function () use ($schoolId) {
            $usage = SubscriptionAiUsage::query()
                ->where('school_id', $schoolId)
                ->latest('id')
                ->first();

            if ($usage) {
                return $usage;
            }

            $admin = User::query()
                ->where('school_id', $schoolId)
                ->whereIn('role', ['Admin', 'admin', 'proprietor', 'Proprietor', 'owner', 'Owner'])
                ->first();

            return SubscriptionAiUsage::query()->create([
                'subscription_id' => null,
                'school_id' => $schoolId,
                'user_id' => $admin?->id ?: 0,
                'cycle_start' => now()->startOfYear()->toDateString(),
                'cycle_end' => now()->addYear()->endOfYear()->toDateString(),
                'allocated_credits' => 0, // No complimentary credits; top-up or subscription required
                'used_credits' => 0,
            ]);
        });
    }

    public function allocateForSubscription(Subscription $subscription, ?string $reference = null): ?SubscriptionAiUsage
    {
        $schoolId = (int) optional($subscription->user)->school_id;
        if ($schoolId <= 0) {
            $schoolId = (int) User::query()->whereKey($subscription->user_id)->value('school_id');
        }

        if ($schoolId <= 0) {
            return null;
        }

        [$cycleStart, $cycleEnd] = $this->resolveCycleDates($subscription);

        return DB::transaction(function () use ($subscription, $schoolId, $cycleStart, $cycleEnd, $reference) {
            $usage = $this->getOrCreateUsageForSubscription($subscription, $schoolId, $cycleStart, $cycleEnd);

            if ($reference && ! AiCreditTransaction::query()->where('reference', $reference)->exists()) {
                AiCreditTransaction::query()->create([
                    'school_id' => $schoolId,
                    'subscription_ai_usage_id' => $usage->id,
                    'feature_key' => 'subscription_allocation',
                    'type' => 'allocation',
                    'status' => 'completed',
                    'source' => 'school_pool',
                    'credits' => (int) $usage->allocated_credits,
                    'reference' => $reference,
                    'metadata' => [
                        'subscription_id' => $subscription->id,
                        'subscription_plan_id' => $subscription->subscription_plan_id,
                    ],
                ]);
            }

            return $usage->fresh();
        });
    }

    public function costForFeature(string $featureKey): int
    {
        $policy = $this->policy();

        return match ($featureKey) {
            'ai_cbt_question_generator' => max(1, (int) $policy->ai_cbt_question_credit_cost),
            'ai_result_comment_generator' => max(1, (int) $policy->ai_result_comment_credit_cost),
            'ai_lesson_plan_generator' => max(1, (int) $policy->ai_lesson_plan_credit_cost),
            'ai_scheme_work_generator' => max(1, (int) ($policy->ai_scheme_work_credit_cost ?? 4)),
            'ai_lesson_note_generator' => max(1, (int) ($policy->ai_lesson_note_credit_cost ?? 5)),
            'ai_fee_collection_assistant' => max(1, (int) ($policy->ai_fee_collection_credit_cost ?? 2)),
            'whatsapp_verification_test', 'whatsapp_test_dispatch' => 1,
            default => 1,
        };
    }

    public function isAdminOrOwnerRole(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        $norm = strtolower(str_replace([' ', '-'], '_', trim((string) ($user->role ?? ''))));

        return in_array($norm, [
            'admin', 'owner', 'proprietor', 'principal', 'headteacher',
            'head_teacher', 'headmaster', 'headmistress', 'super_admin',
            'superadmin', 'school_owner', 'school_admin', 'operator', 'school_operator'
        ], true);
    }

    public function assertCreditsAvailable(int $schoolId, string $featureKey, ?int $cost = null, ?User $user = null): SubscriptionAiUsage
    {
        $usage = $this->getOrCreateCurrentCycleUsage($schoolId);
        $cost = $cost ?? $this->costForFeature($featureKey);

        if ($user && ! $this->isAdminOrOwnerRole($user)) {
            $allocation = SchoolStaffAiCreditAllocation::query()
                ->where('school_id', $schoolId)
                ->where('user_id', $user->id)
                ->first();

            $schoolAllocRemaining = $allocation ? $allocation->schoolAllocatedRemaining() : 0;
            $personalRemaining = $allocation ? $allocation->personalRemaining() : 0;
            $totalRemaining = $allocation ? $allocation->totalRemaining() : 0;

            if ($allocation && $allocation->is_unlimited) {
                // Unlimited staff draws from school balance
                if ($usage->remainingCredits() < $cost) {
                    throw ValidationException::withMessages([
                        'ai_credit' => "School AI credit balance is insufficient ({$usage->remainingCredits()} credits remaining, {$cost} required). Please contact your administrator.",
                    ]);
                }
                return $usage;
            }

            if ($totalRemaining < $cost) {
                throw ValidationException::withMessages([
                    'ai_credit' => "Insufficient AI credits. You have {$schoolAllocRemaining} school-allocated and {$personalRemaining} personal credits remaining ({$cost} credits required). Please purchase personal credits or contact your administrator.",
                ]);
            }

            return $usage;
        }

        // For School Owner / Admin
        if ($usage->remainingCredits() < $cost) {
            throw ValidationException::withMessages([
                'ai_credit' => "Insufficient school AI credits ({$usage->remainingCredits()} remaining, {$cost} required). Please top up AI credits in Settings -> AI Credits to continue generating.",
            ]);
        }

        return $usage;
    }

    /**
     * Reserve or deduct AI credits before starting an AI operation.
     * Records transaction with status 'pending' and exact source breakdown.
     */
    public function reserveOrDeductCredits(int $schoolId, string $featureKey, ?int $cost = null, ?string $reference = null, array $metadata = [], ?User $user = null): AiCreditTransaction
    {
        $cost = $cost ?? $this->costForFeature($featureKey);
        $reference = $reference ?: 'ai-op:' . bin2hex(random_bytes(16));

        // Idempotency: check if reference already exists
        $existing = AiCreditTransaction::query()->where('reference', $reference)->first();
        if ($existing) {
            return $existing;
        }

        return DB::transaction(function () use ($schoolId, $featureKey, $cost, $reference, $metadata, $user) {
            $usage = $this->getOrCreateCurrentCycleUsage($schoolId);
            $usage = SubscriptionAiUsage::query()->lockForUpdate()->findOrFail($usage->id);

            $source = 'school_pool';
            $schoolAllocDeducted = 0;
            $personalDeducted = 0;
            $schoolPoolDeducted = 0;

            if ($user && ! $this->isAdminOrOwnerRole($user)) {
                $allocation = SchoolStaffAiCreditAllocation::query()
                    ->where('school_id', $schoolId)
                    ->where('user_id', $user->id)
                    ->lockForUpdate()
                    ->first();

                if ($allocation && $allocation->is_unlimited) {
                    if ($usage->remainingCredits() < $cost) {
                        throw ValidationException::withMessages([
                            'ai_credit' => 'School AI credit balance is exhausted. Please contact your school administrator.',
                        ]);
                    }
                    $usage->increment('used_credits', $cost);
                    $source = 'school_pool';
                    $schoolPoolDeducted = $cost;
                } else {
                    $schoolAllocRemaining = $allocation ? $allocation->schoolAllocatedRemaining() : 0;
                    $personalRemaining = $allocation ? $allocation->personalRemaining() : 0;
                    $totalRemaining = $schoolAllocRemaining + $personalRemaining;

                    if ($totalRemaining < $cost) {
                        throw ValidationException::withMessages([
                            'ai_credit' => "Insufficient AI credits. You have {$schoolAllocRemaining} school-allocated and {$personalRemaining} personal credits remaining ({$cost} required).",
                        ]);
                    }

                    // Priority 1: Deduct from school allocated credits first
                    if ($schoolAllocRemaining >= $cost) {
                        $allocation->increment('used_credits', $cost);
                        $usage->increment('used_credits', $cost);
                        $source = 'school_allocated';
                        $schoolAllocDeducted = $cost;
                    } elseif ($schoolAllocRemaining > 0) {
                        // Priority 2: Split between school allocated and personal credits
                        $fromAlloc = $schoolAllocRemaining;
                        $fromPersonal = $cost - $fromAlloc;
                        $allocation->increment('used_credits', $fromAlloc);
                        $usage->increment('used_credits', $fromAlloc);
                        $allocation->increment('personal_used_credits', $fromPersonal);
                        $source = 'split';
                        $schoolAllocDeducted = $fromAlloc;
                        $personalDeducted = $fromPersonal;
                    } else {
                        // Priority 3: Deduct entirely from personal credits
                        $allocation->increment('personal_used_credits', $cost);
                        $source = 'personal';
                        $personalDeducted = $cost;
                    }
                }
            } else {
                // Admin / School Owner
                if ($usage->remainingCredits() < $cost) {
                    throw ValidationException::withMessages([
                        'ai_credit' => 'Insufficient school AI credits. Please top up your school AI credits to continue.',
                    ]);
                }
                $usage->increment('used_credits', $cost);
                $source = 'school_pool';
                $schoolPoolDeducted = $cost;
            }

            return AiCreditTransaction::query()->create([
                'school_id' => $schoolId,
                'subscription_ai_usage_id' => $usage->id,
                'user_id' => $user?->id,
                'feature_key' => $featureKey,
                'type' => 'consumption',
                'status' => 'pending',
                'source' => $source,
                'credits' => -$cost,
                'reference' => $reference,
                'metadata' => array_merge($metadata, [
                    'cost' => $cost,
                    'user_id' => $user?->id,
                    'user_role' => $user?->role,
                    'school_allocated_deducted' => $schoolAllocDeducted,
                    'personal_deducted' => $personalDeducted,
                    'school_pool_deducted' => $schoolPoolDeducted,
                    'reserved_at' => now()->toIso8601String(),
                ]),
            ]);
        });
    }

    /**
     * Confirm credit deduction after an AI operation successfully completes.
     */
    public function confirmCreditDeduction(string $reference, array $additionalMetadata = []): ?AiCreditTransaction
    {
        return DB::transaction(function () use ($reference, $additionalMetadata) {
            $tx = AiCreditTransaction::query()->where('reference', $reference)->lockForUpdate()->first();
            if (! $tx) {
                return null;
            }

            if ($tx->status === 'completed') {
                return $tx;
            }

            if ($tx->status === 'failed' || $tx->status === 'refunded') {
                return $tx;
            }

            $tx->update([
                'status' => 'completed',
                'metadata' => array_merge($tx->metadata ?? [], $additionalMetadata, [
                    'completed_at' => now()->toIso8601String(),
                ]),
            ]);

            return $tx->fresh();
        });
    }

    /**
     * Restore deducted credits when an AI operation fails.
     * Guarantees atomic, idempotent refund to the exact source.
     */
    public function refundCredits(string $reference, string $reason = 'AI operation failed', array $refundMetadata = []): ?AiCreditTransaction
    {
        return DB::transaction(function () use ($reference, $reason, $refundMetadata) {
            $tx = AiCreditTransaction::query()->where('reference', $reference)->lockForUpdate()->first();
            if (! $tx) {
                return null;
            }

            // Prevent duplicate refunds
            if ($tx->status === 'refunded' || $tx->status === 'failed') {
                return null;
            }

            $refundRef = 'refund:' . $tx->reference;
            if (AiCreditTransaction::query()->where('reference', $refundRef)->exists()) {
                $tx->update(['status' => 'refunded']);
                return null;
            }

            $meta = $tx->metadata ?? [];
            $allocDeducted = (int) ($meta['school_allocated_deducted'] ?? 0);
            $personalDeducted = (int) ($meta['personal_deducted'] ?? 0);
            $schoolPoolDeducted = (int) ($meta['school_pool_deducted'] ?? 0);

            // Fallback for legacy records without breakdown
            if ($allocDeducted === 0 && $personalDeducted === 0 && $schoolPoolDeducted === 0) {
                if ($tx->source === 'personal') {
                    $personalDeducted = abs((int) $tx->credits);
                } elseif ($tx->source === 'school_allocated') {
                    $allocDeducted = abs((int) $tx->credits);
                } else {
                    $schoolPoolDeducted = abs((int) $tx->credits);
                }
            }

            // Restore user staff allocation balances
            if ($tx->user_id) {
                $allocation = SchoolStaffAiCreditAllocation::query()
                    ->where('school_id', $tx->school_id)
                    ->where('user_id', $tx->user_id)
                    ->lockForUpdate()
                    ->first();

                if ($allocation) {
                    if ($allocDeducted > 0) {
                        $allocation->decrement('used_credits', min((int) $allocation->used_credits, $allocDeducted));
                    }
                    if ($personalDeducted > 0) {
                        $allocation->decrement('personal_used_credits', min((int) $allocation->personal_used_credits, $personalDeducted));
                    }
                }
            }

            // Restore school pool usage if deducted
            $totalSchoolPoolRefund = $allocDeducted + $schoolPoolDeducted;
            if ($totalSchoolPoolRefund > 0) {
                $usage = SubscriptionAiUsage::query()->lockForUpdate()->find($tx->subscription_ai_usage_id);
                if ($usage) {
                    $usage->decrement('used_credits', min((int) $usage->used_credits, $totalSchoolPoolRefund));
                }
            }

            $tx->update([
                'status' => 'failed',
                'refund_reference' => $refundRef,
                'failure_reason' => $reason,
                'metadata' => array_merge($meta, [
                    'failed_at' => now()->toIso8601String(),
                    'failure_reason' => $reason,
                ]),
            ]);

            return AiCreditTransaction::query()->create([
                'school_id' => $tx->school_id,
                'subscription_ai_usage_id' => $tx->subscription_ai_usage_id,
                'user_id' => $tx->user_id,
                'feature_key' => $tx->feature_key,
                'type' => 'refund',
                'status' => 'completed',
                'source' => $tx->source,
                'credits' => abs((int) $tx->credits), // Positive refund credit
                'reference' => $refundRef,
                'metadata' => array_merge($refundMetadata, [
                    'original_reference' => $tx->reference,
                    'reason' => $reason,
                    'school_allocated_refunded' => $allocDeducted,
                    'personal_refunded' => $personalDeducted,
                    'school_pool_refunded' => $schoolPoolDeducted,
                    'refunded_at' => now()->toIso8601String(),
                ]),
            ]);
        });
    }

    /**
     * Executes any AI operation with automatic credit rollback on failure.
     * Guarantees credits are restored if the provider errors, times out, or persistence fails.
     */
    public function executeWithCreditRollback(int $schoolId, string $featureKey, ?int $cost, string $reference, ?User $user, callable $operation): mixed
    {
        $cost = $cost ?? $this->costForFeature($featureKey);
        $tx = $this->reserveOrDeductCredits($schoolId, $featureKey, $cost, $reference, [], $user);

        try {
            $result = $operation($tx);
            $this->confirmCreditDeduction($reference);
            return $result;
        } catch (Throwable $e) {
            $this->refundCredits($reference, $e->getMessage(), [
                'exception' => get_class($e),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            throw $e;
        }
    }

    /**
     * Legacy backward-compatible consumeCredits method.
     */
    public function consumeCredits(int $schoolId, string $featureKey, ?int $cost = null, ?string $reference = null, array $metadata = [], ?User $user = null): SubscriptionAiUsage
    {
        $tx = $this->reserveOrDeductCredits($schoolId, $featureKey, $cost, $reference, $metadata, $user);
        $this->confirmCreditDeduction($tx->reference);

        return $this->getOrCreateCurrentCycleUsage($schoolId);
    }

    public function getStaffAllocations(int $schoolId): array
    {
        $staffMembers = User::query()
            ->where('school_id', $schoolId)
            ->whereRaw('LOWER(role) != ?', ['student'])
            ->get();

        $allocations = SchoolStaffAiCreditAllocation::query()
            ->where('school_id', $schoolId)
            ->get()
            ->keyBy('user_id');

        $result = [];
        $totalAllocatedToStaff = 0;
        $totalUsedByStaff = 0;
        $totalPersonalCredits = 0;

        foreach ($staffMembers as $staff) {
            $alloc = $allocations->get($staff->id);
            $allocated = (int) ($alloc->allocated_credits ?? 0);
            $used = (int) ($alloc->used_credits ?? 0);
            $personal = (int) ($alloc->personal_credits ?? 0);
            $personalUsed = (int) ($alloc->personal_used_credits ?? 0);
            $isUnlimited = (bool) ($alloc->is_unlimited ?? false);

            $schoolAllocRemaining = $isUnlimited ? 999999 : max(0, $allocated - $used);
            $personalRemaining = max(0, $personal - $personalUsed);
            $totalRemaining = $isUnlimited ? 999999 : ($schoolAllocRemaining + $personalRemaining);

            $totalAllocatedToStaff += $allocated;
            $totalUsedByStaff += $used;
            $totalPersonalCredits += $personal;

            $result[] = [
                'user_id' => $staff->id,
                'name' => $staff->name ?: ($staff->firstname . ' ' . $staff->surname),
                'email' => $staff->email,
                'role' => $staff->role,
                'username' => $staff->username,
                'has_allocation' => $alloc !== null,
                'allocated_credits' => $allocated,
                'used_credits' => $used,
                'school_allocated_remaining' => $schoolAllocRemaining,
                'personal_credits' => $personal,
                'personal_used_credits' => $personalUsed,
                'personal_remaining' => $personalRemaining,
                'remaining_credits' => $totalRemaining,
                'is_unlimited' => $isUnlimited,
                'notes' => $alloc?->notes,
                'last_updated_at' => optional($alloc?->updated_at)->toDateTimeString(),
            ];
        }

        usort($result, fn ($a, $b) => strcasecmp((string) $a['name'], (string) $b['name']));

        $usage = $this->getOrCreateCurrentCycleUsage($schoolId);
        $schoolPoolRemaining = $usage->remainingCredits();
        $availableToAllocate = max(0, $schoolPoolRemaining - $totalAllocatedToStaff);

        return [
            'staff' => $result,
            'summary' => [
                'total_staff_count' => count($result),
                'allocated_staff_count' => $allocations->count(),
                'total_credits_allocated' => $totalAllocatedToStaff,
                'total_credits_used_by_staff' => $totalUsedByStaff,
                'total_personal_credits' => $totalPersonalCredits,
                'school_total_credits' => (int) $usage->allocated_credits,
                'school_used_credits' => (int) $usage->used_credits,
                'school_remaining_credits' => $schoolPoolRemaining,
                'available_to_allocate' => $availableToAllocate,
            ],
        ];
    }

    public function allocateStaffCredits(int $schoolId, int $userId, int $credits, int $allocatedBy, bool $isUnlimited = false, ?string $notes = null): SchoolStaffAiCreditAllocation
    {
        return DB::transaction(function () use ($schoolId, $userId, $credits, $allocatedBy, $isUnlimited, $notes) {
            $user = User::query()->where('school_id', $schoolId)->findOrFail($userId);
            abort_if(strtolower((string) $user->role) === 'student', 422, 'Cannot allocate AI credits to students.');

            $usage = $this->getOrCreateCurrentCycleUsage($schoolId);
            $usage = SubscriptionAiUsage::query()->lockForUpdate()->findOrFail($usage->id);

            // Calculate other staff allocations to prevent over-allocation
            $otherAllocations = (int) SchoolStaffAiCreditAllocation::query()
                ->where('school_id', $schoolId)
                ->where('user_id', '!=', $userId)
                ->sum('allocated_credits');

            $schoolPoolRemaining = $usage->remainingCredits();
            $maxAllowed = max(0, $schoolPoolRemaining - $otherAllocations);

            if (! $isUnlimited && $credits > $maxAllowed) {
                throw ValidationException::withMessages([
                    'credits' => "Cannot allocate {$credits} credits. Exceeds school's available unallocated balance of {$maxAllowed} credits.",
                ]);
            }

            $allocation = SchoolStaffAiCreditAllocation::query()
                ->firstOrNew([
                    'school_id' => $schoolId,
                    'user_id' => $user->id,
                ]);

            $allocation->allocated_credits = max(0, $credits);
            $allocation->is_unlimited = $isUnlimited;
            $allocation->allocated_by = $allocatedBy;
            $allocation->notes = $notes;
            $allocation->save();

            // Record allocation audit transaction
            AiCreditTransaction::query()->create([
                'school_id' => $schoolId,
                'subscription_ai_usage_id' => $usage->id,
                'user_id' => $userId,
                'feature_key' => 'staff_credit_allocation',
                'type' => 'allocation',
                'status' => 'completed',
                'source' => 'school_pool',
                'credits' => $credits,
                'reference' => 'ai-alloc:' . $userId . ':' . now()->format('YmdHis') . ':' . bin2hex(random_bytes(4)),
                'metadata' => [
                    'allocated_to_user_id' => $userId,
                    'allocated_by_user_id' => $allocatedBy,
                    'is_unlimited' => $isUnlimited,
                    'notes' => $notes,
                ],
            ]);

            return $allocation->fresh(['user']);
        });
    }

    public function bulkAllocateStaffCredits(int $schoolId, array $userIds, int $credits, int $allocatedBy, bool $isUnlimited = false): int
    {
        return DB::transaction(function () use ($schoolId, $userIds, $credits, $allocatedBy, $isUnlimited) {
            $count = 0;
            $users = User::query()
                ->where('school_id', $schoolId)
                ->whereRaw('LOWER(role) != ?', ['student'])
                ->whereIn('id', $userIds)
                ->get();

            $totalRequested = count($users) * $credits;
            $usage = $this->getOrCreateCurrentCycleUsage($schoolId);
            $usage = SubscriptionAiUsage::query()->lockForUpdate()->findOrFail($usage->id);

            $otherAllocations = (int) SchoolStaffAiCreditAllocation::query()
                ->where('school_id', $schoolId)
                ->whereNotIn('user_id', $users->pluck('id')->all())
                ->sum('allocated_credits');

            $schoolPoolRemaining = $usage->remainingCredits();
            $maxAllowed = max(0, $schoolPoolRemaining - $otherAllocations);

            if (! $isUnlimited && $totalRequested > $maxAllowed) {
                throw ValidationException::withMessages([
                    'credits' => "Cannot allocate {$totalRequested} credits total ({$credits} x " . count($users) . " staff). Exceeds school's available unallocated balance of {$maxAllowed} credits.",
                ]);
            }

            foreach ($users as $user) {
                $this->allocateStaffCredits($schoolId, $user->id, $credits, $allocatedBy, $isUnlimited);
                $count++;
            }

            return $count;
        });
    }

    public function revokeStaffAllocation(int $schoolId, int $userId): bool
    {
        return (bool) SchoolStaffAiCreditAllocation::query()
            ->where('school_id', $schoolId)
            ->where('user_id', $userId)
            ->delete();
    }

    public function addPurchasedCredits(int $schoolId, int $quantity, ?string $reference = null): SubscriptionAiUsage
    {
        return DB::transaction(function () use ($schoolId, $quantity, $reference) {
            if ($reference && AiCreditTransaction::query()->where('reference', $reference)->exists()) {
                return $this->getOrCreateCurrentCycleUsage($schoolId);
            }

            $usage = $this->getOrCreateCurrentCycleUsage($schoolId);
            $usage = SubscriptionAiUsage::query()->lockForUpdate()->findOrFail($usage->id);
            $usage->increment('allocated_credits', $quantity);

            AiCreditTransaction::query()->create([
                'school_id' => $schoolId,
                'subscription_ai_usage_id' => $usage->id,
                'feature_key' => 'ai_credit_purchase',
                'type' => 'purchase',
                'status' => 'completed',
                'source' => 'school_pool',
                'credits' => $quantity,
                'reference' => $reference ?: 'ai-purchase:' . bin2hex(random_bytes(16)),
                'metadata' => ['quantity' => $quantity],
            ]);

            return $usage->fresh();
        });
    }

    /**
     * Add personally purchased credits directly to an individual non-student staff member.
     */
    public function addPersonalPurchasedCredits(int $schoolId, int $userId, int $quantity, ?string $reference = null): SchoolStaffAiCreditAllocation
    {
        return DB::transaction(function () use ($schoolId, $userId, $quantity, $reference) {
            $user = User::query()->where('school_id', $schoolId)->findOrFail($userId);
            abort_if(strtolower((string) $user->role) === 'student', 422, 'Students cannot purchase AI credits.');

            $allocation = SchoolStaffAiCreditAllocation::query()
                ->firstOrNew([
                    'school_id' => $schoolId,
                    'user_id' => $userId,
                ]);

            $allocation->personal_credits = (int) ($allocation->personal_credits ?? 0) + $quantity;
            $allocation->save();

            $usage = $this->getOrCreateCurrentCycleUsage($schoolId);

            AiCreditTransaction::query()->create([
                'school_id' => $schoolId,
                'subscription_ai_usage_id' => $usage->id,
                'user_id' => $userId,
                'feature_key' => 'personal_ai_credit_purchase',
                'type' => 'personal_purchase',
                'status' => 'completed',
                'source' => 'personal',
                'credits' => $quantity,
                'reference' => $reference ?: 'ai-personal-purchase:' . $userId . ':' . bin2hex(random_bytes(12)),
                'metadata' => [
                    'quantity' => $quantity,
                    'user_id' => $userId,
                    'user_role' => $user->role,
                ],
            ]);

            return $allocation->fresh();
        });
    }

    public function getCreditSummary(int $schoolId, ?User $user = null): array
    {
        $usage = $this->getOrCreateCurrentCycleUsage($schoolId);
        $policy = $this->policy();
        $isAdmin = $this->isAdminOrOwnerRole($user);

        $userAllocation = null;
        $effectiveRemaining = $usage->remainingCredits();

        if ($user && ! $isAdmin) {
            $alloc = SchoolStaffAiCreditAllocation::query()
                ->where('school_id', $schoolId)
                ->where('user_id', $user->id)
                ->first();

            $schoolAllocRemaining = $alloc ? $alloc->schoolAllocatedRemaining() : 0;
            $personalRemaining = $alloc ? $alloc->personalRemaining() : 0;
            $totalUserRemaining = $alloc ? $alloc->totalRemaining() : 0;

            $userAllocation = [
                'has_allocation' => $alloc !== null,
                'school_allocated_credits' => (int) ($alloc->allocated_credits ?? 0),
                'school_allocated_used' => (int) ($alloc->used_credits ?? 0),
                'school_allocated_remaining' => $schoolAllocRemaining,
                'personal_credits' => (int) ($alloc->personal_credits ?? 0),
                'personal_used_credits' => (int) ($alloc->personal_used_credits ?? 0),
                'personal_remaining' => $personalRemaining,
                'total_remaining_credits' => $totalUserRemaining,
                'is_unlimited' => (bool) ($alloc->is_unlimited ?? false),
            ];

            // For non-admin, their effective remaining is their allocation + personal
            $effectiveRemaining = $totalUserRemaining;
        }

        $totalAllocatedToStaff = (int) SchoolStaffAiCreditAllocation::query()
            ->where('school_id', $schoolId)
            ->sum('allocated_credits');
        $availableToAllocate = max(0, $usage->remainingCredits() - $totalAllocatedToStaff);

        return [
            'allocated_credits' => (int) $usage->allocated_credits,
            'used_credits' => (int) $usage->used_credits,
            'remaining_credits' => $effectiveRemaining,
            'school_remaining_credits' => $usage->remainingCredits(),
            'total_allocated_to_staff' => $totalAllocatedToStaff,
            'available_to_allocate' => $availableToAllocate,
            'user_allocation' => $userAllocation,
            'is_admin' => $isAdmin,
            'is_plus_active' => true,
            'is_plus_package' => true,
            'cycle_start' => optional($usage->cycle_start)->toDateString() ?: now()->startOfYear()->toDateString(),
            'cycle_end' => optional($usage->cycle_end)->toDateString() ?: now()->addYear()->toDateString(),
            'wallet_valid_from' => optional($usage->cycle_start)->toDateString() ?: now()->startOfYear()->toDateString(),
            'access_valid_until' => optional($usage->cycle_end)->toDateString() ?: now()->addYear()->toDateString(),
            'credits_given_with_current_plan' => (int) $usage->allocated_credits,
            'current_package' => 'SchoolProfit Free Core (Pay-As-You-Go)',
            'subscription_id' => (int) ($usage->subscription_id ?? 0),
            'ai_result_comment_credit_cost' => (int) $policy->ai_result_comment_credit_cost,
            'ai_cbt_question_credit_cost' => (int) $policy->ai_cbt_question_credit_cost,
            'ai_lesson_plan_credit_cost' => (int) $policy->ai_lesson_plan_credit_cost,
            'ai_scheme_work_credit_cost' => (int) ($policy->ai_scheme_work_credit_cost ?? 4),
            'ai_lesson_note_credit_cost' => (int) ($policy->ai_lesson_note_credit_cost ?? 5),
            'ai_fee_collection_credit_cost' => (int) ($policy->ai_fee_collection_credit_cost ?? 2),
            'ai_credit_unit_price' => (float) $policy->ai_credit_unit_price,
        ];
    }

    private function getOrCreateUsageForSubscription(Subscription $subscription, int $schoolId, Carbon $cycleStart, Carbon $cycleEnd): SubscriptionAiUsage
    {
        $start = $cycleStart->toDateString();
        $end = $cycleEnd->toDateString();

        $usage = SubscriptionAiUsage::query()
            ->where('subscription_id', $subscription->id)
            ->whereDate('cycle_start', $start)
            ->whereDate('cycle_end', $end)
            ->first();

        if ($usage) {
            return $usage;
        }

        $existingUsage = SubscriptionAiUsage::query()
            ->where('subscription_id', $subscription->id)
            ->latest('id')
            ->first();

        if ($existingUsage) {
            $existingUsage->update([
                'school_id' => $schoolId,
                'user_id' => $subscription->user_id,
                'cycle_start' => $start,
                'cycle_end' => $end,
            ]);

            return $existingUsage->fresh();
        }

        return SubscriptionAiUsage::query()->create([
            'subscription_id' => $subscription->id,
            'school_id' => $schoolId,
            'user_id' => $subscription->user_id,
            'cycle_start' => $start,
            'cycle_end' => $end,
            'allocated_credits' => $this->allocatedCreditsForPlan($subscription->plan),
            'used_credits' => 0,
        ]);
    }

    public function allocatedCreditsForPlan(?\App\Models\SubscriptionPlan $plan): int
    {
        $planName = strtolower(trim((string) ($plan?->name ?? '')));
        if (str_contains($planName, 'prime')) {
            return 1000;
        }
        if (str_contains($planName, 'growth')) {
            return 300;
        }
        return (int) ($this->policy()->legacy_plus_ai_credits ?: 100);
    }

    private function policy(): SchoolProfitBillingPolicy
    {
        return SchoolProfitBillingPolicy::query()->firstOrCreate([], [
            'online_grace_days' => 14,
            'online_minimum_coverage_percent' => 70,
            'online_whole_school_block_enabled' => false,
            'online_student_level_block_enabled' => true,
            'offline_grace_days' => 7,
            'offline_school_block_enabled' => false,
            'platform_fee_per_student' => 1000,
            'whatsapp_credit_unit_price' => 10,
            'legacy_plus_ai_credits' => 100,
            'ai_result_comment_credit_cost' => 1,
            'ai_cbt_question_credit_cost' => 5,
            'ai_lesson_plan_credit_cost' => 3,
            'ai_scheme_work_credit_cost' => 4,
            'ai_lesson_note_credit_cost' => 5,
            'ai_credit_unit_price' => 25,
            'legacy_subscription_honor_enabled' => true,
            'per_student_billing_starts_at' => now(),
            'temporary_access_min_days' => 3,
            'temporary_access_max_days' => 7,
        ]);
    }

    private function resolveCycleDates(Subscription $subscription): array
    {
        $startsAt = $subscription->starts_at ? Carbon::parse($subscription->starts_at) : now();
        $endsAt = $subscription->ends_at
            ? Carbon::parse($subscription->ends_at)
            : $startsAt->copy()->addDays(max(1, (int) ($subscription->plan->duration_in_days ?? 30)));

        return [$startsAt->startOfDay(), $endsAt->endOfDay()];
    }
}
