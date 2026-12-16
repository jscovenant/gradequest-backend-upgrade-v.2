<?php
// app/Http/Controllers/V2/BroadsheetV2Controller.php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\BroadsheetV2Service;
use App\Services\SchoolBillingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BroadsheetV2Controller extends Controller
{
    public function __construct(private readonly SchoolBillingService $billingService)
    {
    }

    public function index(Request $request, int $batch, BroadsheetV2Service $svc): JsonResponse
    {
        $validated = $request->validate([
            'include_previous' => 'nullable|boolean',
            'rank_by' => 'nullable|in:average,total',

            // ✅ new filters
            'subject_id' => 'nullable|integer',
            'min_score'  => 'nullable|numeric|min:0',
            'max_score'  => 'nullable|numeric|min:0',
            'order'      => 'nullable|in:asc,desc',
        ]);

        $includePrevious = (bool)($validated['include_previous'] ?? false);
        $rankBy = $validated['rank_by'] ?? 'average';

        // ✅ build full broadsheet first (your existing logic)
        $data = $svc->build($batch, $includePrevious, $rankBy);

        $gated = $this->applyBillingGate($request, $data);
        if ($gated instanceof JsonResponse) {
            return $gated;
        }
        $data = $gated;

        // ✅ if no subject filter, return normal broadsheet
        $subjectId = $validated['subject_id'] ?? null;
        if (!$subjectId) {
            return response()->json($data);
        }

        $min = $validated['min_score'] ?? null;
        $max = $validated['max_score'] ?? null;
        $order = $validated['order'] ?? 'desc';

        $sid = (string)$subjectId;

        // ✅ filter rows by subject score
        $filteredRows = collect($data['rows'] ?? [])
            ->filter(function ($row) use ($sid, $includePrevious, $min, $max) {
                $cell = $row['subjects'][$sid] ?? null;
                if (!$cell) return false;

                $score = $includePrevious ? ($cell['effective_total'] ?? null) : ($cell['total'] ?? null);
                if ($score === null) return false;

                if ($min !== null && $score < $min) return false;
                if ($max !== null && $score > $max) return false;

                return true;
            })
            ->sortBy(function ($row) use ($sid, $includePrevious) {
                $cell = $row['subjects'][$sid] ?? null;
                return $includePrevious ? ($cell['effective_total'] ?? 0) : ($cell['total'] ?? 0);
            }, SORT_REGULAR, $order === 'desc')
            ->values()
            ->all();

        // ✅ return same structure, but rows filtered + sorted
        $data['rows'] = $filteredRows;

        // ✅ add filter meta so frontend can show “Filtered by …”
        $data['meta']['filtered_by_subject_id'] = $subjectId;
        $data['meta']['min_score'] = $min;
        $data['meta']['max_score'] = $max;
        $data['meta']['order'] = $order;

        return response()->json($data);
    }

    public function compute(Request $request, int $batch, BroadsheetV2Service $svc): JsonResponse
    {
        $validated = $request->validate([
            'include_previous' => 'nullable|boolean',
            'rank_by' => 'nullable|in:average,total',
        ]);

        $includePrevious = (bool)($validated['include_previous'] ?? false);
        $rankBy = $validated['rank_by'] ?? 'average';

        $data = $svc->computeAndPersist($batch, $includePrevious, $rankBy);

        $gated = $this->applyBillingGate($request, $data);
        if ($gated instanceof JsonResponse) {
            return $gated;
        }

        return response()->json($gated);
    }

    public function student(Request $request, int $batch, int $student, BroadsheetV2Service $svc): JsonResponse
    {
        $includePrevious = (bool)$request->query('include_previous', false);
        $batchRow = \Illuminate\Support\Facades\DB::table('result_batches')->where('id', $batch)->first();
        $viewer = $request->user();
        $isPlatformSupport = $viewer && in_array(User::normalizeRole((string) $viewer->role), ['super_admin', 'platform_staff'], true);

        if ($batchRow && ! $isPlatformSupport) {
            $clearance = $this->billingService->studentAcademicClearanceStatus((int) $batchRow->school_id, $student);
            if (! ($clearance['allowed'] ?? false)) {
                return response()->json([
                    'status' => 'platform_fee_required',
                    'message' => $clearance['explanatory_note'] ?? 'Platform fee clearance is required before viewing this student broadsheet row.',
                    'billing_clearance' => $clearance,
                ], 402);
            }
        }

        $row = $svc->buildStudent($batch, $student, $includePrevious);

        return response()->json($row);
    }

    public function export(Request $request, int $batch, BroadsheetV2Service $svc)
    {
        $format = (string)$request->query('format', 'csv'); // csv|xlsx (csv implemented)
        $includePrevious = (bool)$request->query('include_previous', false);
        $rankBy = (string)$request->query('rank_by', 'average');

        $data = $svc->build($batch, $includePrevious, $rankBy);

        $gated = $this->applyBillingGate($request, $data);
        if ($gated instanceof JsonResponse) {
            return $gated;
        }

        return $svc->export($gated, $format);
    }

    /**
     * Enforce platform-fee clearance on compiled broadsheet views & exports.
     * Blocks the broadsheet outright if zero students are cleared, and masks unpaid students when partially cleared.
     */
    private function applyBillingGate(Request $request, array $data): array|JsonResponse
    {
        $viewer = $request->user();
        if ($viewer && in_array(User::normalizeRole((string) $viewer->role), ['super_admin', 'platform_staff'], true)) {
            return $data;
        }

        $batchMeta = $data['batch'] ?? [];
        $schoolId = (int) ($batchMeta['school_id'] ?? $viewer?->school_id ?? 0);
        $batchId = (int) ($batchMeta['id'] ?? 0);
        $classId = (int) ($batchMeta['class_id'] ?? 0);

        if ($schoolId <= 0 || $batchId <= 0 || $classId <= 0) {
            return $data;
        }

        $clearance = $this->billingService->batchAcademicClearanceSummary(
            $schoolId,
            $batchId,
            $classId,
            (string) ($batchMeta['session'] ?? ''),
            (string) ($batchMeta['term'] ?? '')
        );

        if ((int) ($clearance['cleared_count'] ?? 0) === 0) {
            return response()->json([
                'status' => 'platform_fee_required',
                'message' => 'Official broadsheet is locked. Platform fee has not been paid for any student in this class. Settle the platform fee in Billing to unlock broadsheet previews, rankings, and exports.',
                'billing_clearance' => $clearance,
            ], 402);
        }

        $perStudent = $clearance['per_student'] ?? [];
        if ((int) ($clearance['blocked_count'] ?? 0) > 0) {
            $data['rows'] = array_map(function ($row) use ($perStudent) {
                $uid = (int) ($row['user_id'] ?? 0);
                if (!empty($perStudent[$uid])) {
                    $row['locked'] = false;
                    return $row;
                }

                $maskedSubjects = [];
                foreach (($row['subjects'] ?? []) as $sid => $cell) {
                    $maskedSubjects[$sid] = [
                        'ca' => null,
                        'ca_total' => null,
                        'exam' => null,
                        'total' => null,
                        'effective_total' => null,
                        'grade' => 'LOCKED',
                        'remark' => 'Platform Fee Unpaid',
                        'comment' => null,
                        'signature' => null,
                        'carry_over_enabled' => false,
                        'carry_over_json' => null,
                        'cumulative_total' => null,
                        'cumulative_average' => null,
                        'position' => null,
                    ];
                }

                $row['overall'] = [
                    'average' => null,
                    'grade' => 'LOCKED',
                    'position' => null,
                ];
                $row['subjects'] = $maskedSubjects;
                $row['locked'] = true;
                $row['lock_message'] = 'Platform fee unpaid';
                return $row;
            }, $data['rows'] ?? []);
        }

        $data['meta'] = array_merge($data['meta'] ?? [], [
            'billing_clearance' => [
                'total_students' => $clearance['total_students'] ?? 0,
                'cleared_count' => $clearance['cleared_count'] ?? 0,
                'blocked_count' => $clearance['blocked_count'] ?? 0,
                'message' => $clearance['message'] ?? '',
            ],
        ]);

        return $data;
    }
}