<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\SubscriptionAiCreditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminAiCreditController extends Controller
{
    private function isAuthorizedStaff(?\App\Models\User $user): bool
    {
        if (! $user) {
            return false;
        }

        $rawRole = strtolower(str_replace([' ', '-'], '_', trim((string) ($user->role ?? ''))));
        $normRole = \App\Models\User::normalizeRole($user->role);

        $allowedRoles = [
            'admin', 'owner', 'proprietor', 'school_owner', 'school_admin',
            'principal', 'headteacher', 'head_teacher', 'headmaster', 'headmistress',
            'operator', 'school_operator', 'registrar', 'secretary', 'admin_officer',
            'teacher', 'class_teacher', 'subject_teacher', 'staff',
            'bursar', 'accountant',
            'super_admin', 'superadmin', 'platform_staff'
        ];

        return in_array($rawRole, $allowedRoles, true)
            || in_array($normRole, ['proprietor', 'principal', 'operator', 'teacher', 'class_teacher', 'subject_teacher', 'bursar', 'super_admin'], true);
    }

    private function isAdministratorRole(?\App\Models\User $user): bool
    {
        if (! $user) {
            return false;
        }

        $rawRole = strtolower(str_replace([' ', '-'], '_', trim((string) ($user->role ?? ''))));
        $normRole = \App\Models\User::normalizeRole($user->role);

        // Operator and bursar cannot manage AI credit allocations or view ledger
        $adminRoles = [
            'admin', 'owner', 'proprietor', 'school_owner', 'school_admin',
            'principal', 'headteacher', 'head_teacher', 'headmaster', 'headmistress',
            'super_admin', 'superadmin', 'platform_staff'
        ];

        return in_array($rawRole, $adminRoles, true)
            || in_array($normRole, ['proprietor', 'principal', 'super_admin'], true);
    }

    public function summary(Request $request, SubscriptionAiCreditService $service): JsonResponse
    {
        $auth = $request->user();

        if (! $this->isAuthorizedStaff($auth)) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        $schoolId = (int) ($auth->school_id ?? 0);
        $summary = $service->getCreditSummary($schoolId, $auth);

        return response()->json(['data' => $summary]);
    }

    public function staffAllocations(Request $request, SubscriptionAiCreditService $service): JsonResponse
    {
        $auth = $request->user();

        if (! $this->isAdministratorRole($auth)) {
            return response()->json(['message' => 'Unauthorized. Only school administrators can manage AI credit allocations.'], 403);
        }

        $schoolId = (int) ($auth->school_id ?? 0);
        $data = $service->getStaffAllocations($schoolId);

        return response()->json(['data' => $data]);
    }

    public function allocateStaff(Request $request, SubscriptionAiCreditService $service): JsonResponse
    {
        $auth = $request->user();

        if (! $this->isAdministratorRole($auth)) {
            return response()->json(['message' => 'Unauthorized. Only school administrators can allocate AI credits.'], 403);
        }

        $validated = $request->validate([
            'user_id' => 'required|integer',
            'allocated_credits' => 'required|integer|min:0|max:1000000',
            'is_unlimited' => 'nullable|boolean',
            'notes' => 'nullable|string|max:500',
        ]);

        $schoolId = (int) ($auth->school_id ?? 0);
        $allocation = $service->allocateStaffCredits(
            $schoolId,
            (int) $validated['user_id'],
            (int) $validated['allocated_credits'],
            (int) $auth->id,
            (bool) ($validated['is_unlimited'] ?? false),
            $validated['notes'] ?? null
        );

        return response()->json([
            'message' => 'AI credit allocation updated successfully.',
            'data' => $allocation,
        ]);
    }

    public function bulkAllocateStaff(Request $request, SubscriptionAiCreditService $service): JsonResponse
    {
        $auth = $request->user();

        if (! $this->isAdministratorRole($auth)) {
            return response()->json(['message' => 'Unauthorized. Only school administrators can allocate AI credits.'], 403);
        }

        $validated = $request->validate([
            'user_ids' => 'required|array|min:1',
            'user_ids.*' => 'integer',
            'allocated_credits' => 'required|integer|min:0|max:1000000',
            'is_unlimited' => 'nullable|boolean',
        ]);

        $schoolId = (int) ($auth->school_id ?? 0);
        $count = $service->bulkAllocateStaffCredits(
            $schoolId,
            $validated['user_ids'],
            (int) $validated['allocated_credits'],
            (int) $auth->id,
            (bool) ($validated['is_unlimited'] ?? false)
        );

        return response()->json([
            'message' => "Successfully allocated AI credits to {$count} staff member(s).",
            'count' => $count,
        ]);
    }

    public function revokeStaff(Request $request, int $userId, SubscriptionAiCreditService $service): JsonResponse
    {
        $auth = $request->user();

        if (! $this->isAdministratorRole($auth)) {
            return response()->json(['message' => 'Unauthorized. Only school administrators can revoke AI credit allocations.'], 403);
        }

        $schoolId = (int) ($auth->school_id ?? 0);
        $service->revokeStaffAllocation($schoolId, $userId);

        return response()->json([
            'message' => 'Staff AI credit allocation removed successfully.',
        ]);
    }

    public function transactions(Request $request): JsonResponse
    {
        $auth = $request->user();

        if (! $this->isAdministratorRole($auth)) {
            return response()->json(['message' => 'Unauthorized. Only school proprietors can view AI credit transaction records.'], 403);
        }

        $schoolId = (int) ($auth->school_id ?? 0);
        $transactions = \App\Models\AiCreditTransaction::query()
            ->where('school_id', $schoolId)
            ->latest('id')
            ->limit(50)
            ->get();

        return response()->json([
            'data' => $transactions,
        ]);
    }
}
