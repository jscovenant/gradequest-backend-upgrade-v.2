<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CbtStudentSession;
use App\Models\OfflineCbtAttempt;
use App\Models\OfflineCbtBundle;
use App\Services\Cbt\CbtSessionRecoveryService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OfflineCbtServerController extends Controller
{
    public function status(): JsonResponse
    {
        $this->ensureEnabled();

        $bundle = $this->activeBundle();
        $schoolId = $bundle?->school_id;
        $bundleId = $bundle?->id;

        $inProgressCount = OfflineCbtAttempt::query()
            ->when($schoolId, fn ($q) => $q->where(function ($sq) use ($schoolId, $bundleId) {
                $sq->where('school_id', $schoolId);
                if ($bundleId) $sq->orWhere('offline_cbt_bundle_id', $bundleId);
            }))
            ->where('status', 'in_progress')
            ->count();

        $submittedCount = OfflineCbtAttempt::query()
            ->when($schoolId, fn ($q) => $q->where(function ($sq) use ($schoolId, $bundleId) {
                $sq->where('school_id', $schoolId);
                if ($bundleId) $sq->orWhere('offline_cbt_bundle_id', $bundleId);
            }))
            ->where('status', 'submitted')
            ->count();

        return response()->json([
            'enabled' => true,
            'server' => $this->serverInfo($requestHost = request()->getHost()),
            'bundle' => $bundle ? $this->bundleSummary($bundle) : null,
            'attempts' => [
                'in_progress' => $inProgressCount,
                'submitted' => $submittedCount,
            ],
        ]);
    }

    public function importBundle(Request $request): JsonResponse
    {
        $this->ensureEnabled();

        $data = $request->validate([
            'bundle' => ['required', 'array'],
        ]);

        $bundle = $data['bundle'];
        abort_unless(is_array($bundle['students'] ?? null), 422, 'This file does not contain a valid student list.');
        abort_unless(is_array($bundle['exams'] ?? null), 422, 'This file does not contain a valid exam list.');
        abort_if($this->bundleIsExpiredPayload($bundle), 422, 'This offline CBT bundle has expired. Download a fresh bundle before starting the exam.');

        $record = DB::transaction(function () use ($bundle) {
            OfflineCbtBundle::query()->update(['is_active' => false]);

            $newBundle = OfflineCbtBundle::create([
                'school_id' => $bundle['school']['id'] ?? null,
                'license_id' => $bundle['license']['id'] ?? null,
                'license_key' => $bundle['license']['license_key'] ?? null,
                'school_name' => $bundle['school']['name'] ?? 'School',
                'bundle_signature' => $bundle['bundle_signature'] ?? null,
                'generated_at' => $bundle['generated_at'] ?? null,
                'imported_at' => now(),
                'is_active' => true,
                'payload' => $bundle,
            ]);

            // Update school and license references without overwriting original originating bundle IDs
            $examIds = collect($bundle['exams'] ?? [])->pluck('id')->filter()->map(fn ($id) => (int) $id)->all();
            if (!empty($examIds)) {
                OfflineCbtAttempt::query()
                    ->whereIn('exam_id', $examIds)
                    ->update([
                        'school_id' => $newBundle->school_id,
                        'license_id' => $newBundle->license_id,
                    ]);
            }

            // Synchronize active session and term from bundle:
            $activeTermId = (int) ($bundle['active_term_id'] ?? ($bundle['school']['current_term_id'] ?? 0));
            $activeSessionId = (int) ($bundle['active_academic_session_id'] ?? ($bundle['school']['academic_session_id'] ?? 0));
            if ($activeTermId > 0 && Schema::hasTable('terms')) {
                DB::table('terms')->where('school_id', $bundle['school']['id'] ?? 0)->update(['status' => 'Inactive']);
                DB::table('terms')->where('id', $activeTermId)->update(['status' => 'Active']);
            }
            if ($activeSessionId > 0 && Schema::hasTable('academic_sessions')) {
                $hasSessionSchoolId = Schema::hasColumn('academic_sessions', 'school_id');
                $q = DB::table('academic_sessions');
                if ($hasSessionSchoolId) {
                    $q->where('school_id', $bundle['school']['id'] ?? 0);
                }
                $q->update(['is_current' => 0]);
                DB::table('academic_sessions')->where('id', $activeSessionId)->update(['is_current' => 1]);
            }

            // Synchronize administrative resets from bundle:
            foreach ($bundle['exams'] ?? [] as $bExam) {
                $bExamId = (int) ($bExam['id'] ?? 0);
                $resetIds = array_map('intval', $bExam['reset_student_ids'] ?? []);
                if ($bExamId > 0 && !empty($resetIds)) {
                    OfflineCbtAttempt::query()
                        ->where('exam_id', $bExamId)
                        ->whereIn('student_id', $resetIds)
                        ->where('status', '!=', 'cancelled')
                        ->get()
                        ->each(function (OfflineCbtAttempt $att) {
                            $meta = is_array($att->metadata) ? $att->metadata : [];
                            $meta['reset'] = [
                                'reset_at' => now()->toIso8601String(),
                                'reset_by' => 'Cloud Portal Sync',
                                'reason' => 'Administrator reset on GradeQuest cloud portal.',
                            ];
                            $att->update([
                                'status' => 'cancelled',
                                'metadata' => $meta,
                            ]);
                        });
                }
            }

            return $newBundle;
        });

        return response()->json([
            'message' => 'Offline CBT bundle imported on this local server.',
            'bundle' => $this->bundleSummary($record),
        ], 201);
    }

    public function lookupStudent(Request $request): JsonResponse
    {
        $this->ensureEnabled();

        $data = $request->validate([
            'student_reg_no' => ['required', 'string', 'max:80'],
        ]);

        $bundle = $this->requireActiveBundle();
        $student = collect($bundle->payload['students'] ?? [])
            ->first(fn ($item) => strtolower((string) ($item['reg_no'] ?? '')) === strtolower(trim($data['student_reg_no'])));

        abort_unless($student, 404, 'Admission number was not found on this local CBT server.');

        $studentStatus = strtolower(trim((string) ($student['student_status'] ?? 'active')));
        abort_unless($studentStatus === '' || $studentStatus === 'active', 403, 'This student account is no longer active (' . $studentStatus . ') and cannot take exams.');

        // 1. Check if offline package has expired (Platform Fee / Licensing Issue)
        if ($this->bundleIsExpiredPayload($bundle->payload) || $bundle->is_expired) {
            return response()->json([
                'school' => [
                    'id' => $bundle->school_id,
                    'name' => $bundle->school_name,
                ],
                'student' => $student,
                'exams' => [],
                'rejection' => [
                    'reason' => 'platform_fee',
                    'title' => 'Offline CBT Package Expired',
                    'message' => 'The offline CBT license package on this local server has expired. The school administrator must download a fresh package from the SchoolProfit portal.',
                ],
            ]);
        }

        // 2. Check individual student platform fee clearance
        if (isset($student['platform_fee_cleared']) && ! $student['platform_fee_cleared']) {
            return response()->json([
                'school' => [
                    'id' => $bundle->school_id,
                    'name' => $bundle->school_name,
                ],
                'student' => $student,
                'exams' => [],
                'rejection' => $student['platform_fee_rejection'] ?? [
                    'reason' => 'platform_fee',
                    'title' => 'Exam Access Restricted: Platform Fee Clearance Required',
                    'message' => 'Your student account has an outstanding SchoolProfit platform fee balance. Please contact the school Bursary or Administration to clear the platform fee before taking CBT exams.',
                ],
            ]);
        }

        // 2b. Check school fee gatekeeper BEFORE reserving a single-device session lock
        $allBundleExams = collect($bundle->payload['exams'] ?? []);
        $studentClassId = (int) ($student['class_id'] ?? 0);

        $activeSessionId = (int) ($bundle->payload['active_academic_session_id']
            ?? ($bundle->payload['school']['academic_session_id']
            ?? ($bundle->payload['academic_session']['id'] ?? 0)));

        $activeTermId = (int) ($bundle->payload['active_term_id']
            ?? ($bundle->payload['school']['current_term_id']
            ?? ($bundle->payload['term']['id'] ?? 0)));

        if ($activeTermId <= 0 && Schema::hasTable('terms')) {
            $activeTermId = (int) (DB::table('terms')
                ->where('school_id', $bundle->school_id)
                ->whereNull('archived_at')
                ->where(function ($q) {
                    $q->where('status', 'Active')->orWhere('status', 'active');
                })
                ->orderByRaw('COALESCE(sort_order, 999999) ASC')
                ->orderBy('id')
                ->value('id') ?: 0);
        }

        if ($activeSessionId <= 0 && Schema::hasTable('academic_sessions')) {
            $hasSessionSchoolId = Schema::hasColumn('academic_sessions', 'school_id');
            $q = DB::table('academic_sessions')->whereNull('archived_at');
            if ($hasSessionSchoolId) {
                $q->where('school_id', $bundle->school_id);
            }
            $activeSessionId = (int) ((clone $q)->where('is_current', 1)->value('id') ?: (clone $q)->orderByDesc('id')->value('id') ?: 0);
        }

        $matchingClassExams = $allBundleExams
            ->filter(function ($exam) use ($student, $studentClassId, $activeSessionId, $activeTermId) {
                if (isset($exam['status']) && strtolower((string) $exam['status']) !== 'published') {
                    return false;
                }

                $examClassId = (int) ($exam['class_id'] ?? ($exam['class']['id'] ?? 0));
                if ($studentClassId <= 0 || $examClassId <= 0 || $examClassId !== $studentClassId) {
                    return false;
                }

                $examSectionId = (int) ($exam['section_id'] ?? ($exam['section']['id'] ?? 0));
                $examClassSectionId = (int) ($exam['class']['section_id'] ?? 0);
                $studentSectionId = (int) ($student['section_id'] ?? 0);
                $isClassLevelSection = $examClassSectionId > 0 && $examClassSectionId === $examSectionId;
                if ($examSectionId > 0 && $studentSectionId > 0 && $examSectionId !== $studentSectionId && ! $isClassLevelSection) {
                    return false;
                }

                $examDeptId = (int) ($exam['department_id'] ?? ($exam['department']['id'] ?? 0));
                $studentDeptId = (int) ($student['department_id'] ?? 0);
                if ($examDeptId > 0 && $examDeptId !== $studentDeptId) {
                    return false;
                }

                if ($activeTermId > 0) {
                    $examTermId = (int) ($exam['term_id'] ?? ($exam['term']['id'] ?? 0));
                    if ($examTermId > 0 && $examTermId !== $activeTermId) {
                        return false;
                    }
                }

                if ($activeSessionId > 0) {
                    $examSessionId = (int) ($exam['academic_session_id'] ?? ($exam['academic_session']['id'] ?? 0));
                    if ($examSessionId > 0 && $examSessionId !== $activeSessionId) {
                        return false;
                    }
                }

                return true;
            });

        $eligibleRawExams = $matchingClassExams
            ->filter(fn ($exam) => in_array((int) ($student['id'] ?? 0), array_map('intval', $exam['eligible_student_ids'] ?? []), true));

        $bundleGatekeeperActive = (bool) ($bundle->payload['fee_policy_snapshot']['cbt_access_enabled']
            ?? ($matchingClassExams->first()['fee_policy_snapshot']['cbt_access_enabled'] ?? false));
        $studentOwingFee = $bundleGatekeeperActive && isset($student['school_fee_cleared']) && ! $student['school_fee_cleared'];

        // Live self-heal: if this student is blocked only by stale fee clearance from bundle pull time,
        // check Cloud briefly (2s timeout, cached if offline) and unlock immediately if Bursar cleared them.
        if (
            $eligibleRawExams->isEmpty()
            && ($studentOwingFee || $matchingClassExams->isNotEmpty())
            && ! (isset($student['school_fee_cleared']) && $student['school_fee_cleared'])
        ) {
            $refreshed = $this->tryRefreshSingleStudentClearance($bundle, $student);
            if ($refreshed !== null) {
                $bundle = $refreshed['bundle'];
                $student = $refreshed['student'];
                $allBundleExams = collect($bundle->payload['exams'] ?? []);
                $matchingClassExams = $allBundleExams->whereIn('id', $matchingClassExams->pluck('id')->all())->values();
                $eligibleRawExams = $matchingClassExams
                    ->filter(fn ($exam) => in_array((int) ($student['id'] ?? 0), array_map('intval', $exam['eligible_student_ids'] ?? []), true));
                $studentOwingFee = $bundleGatekeeperActive && isset($student['school_fee_cleared']) && ! $student['school_fee_cleared'];
            }
        }

        if ($eligibleRawExams->isEmpty() && ($studentOwingFee || ($matchingClassExams->isNotEmpty() && ! ($student['school_fee_cleared'] ?? false)))) {
            $firstMatched = $matchingClassExams->first();
            $customMsg = trim((string) ($firstMatched['fee_policy_snapshot']['cbt_message']
                ?? ($bundle->payload['fee_policy_snapshot']['cbt_message'] ?? '')));

            return response()->json([
                'school' => [
                    'id' => $bundle->school_id,
                    'name' => $bundle->school_name,
                    'active_academic_session_id' => $activeSessionId ?: null,
                    'active_term_id' => $activeTermId ?: null,
                ],
                'student' => $student,
                'exams' => [],
                'rejection' => $student['school_fee_rejection'] ?? [
                    'reason' => 'school_fee',
                    'title' => 'Exam Access Restricted: School Fee Clearance Required',
                    'message' => $customMsg !== ''
                        ? $customMsg
                        : 'Your student account has an outstanding school fee balance. School policy requires fee clearance before taking exams. Please contact the Bursary or School Administration to update your payment clearance.',
                ],
            ]);
        }

        // 3. Enforce single-computer session per student with 90-second dead-PC auto-takeover
        $studentId = (int) $student['id'];
        $clientSessionToken = trim((string) ($request->header('X-Student-Session-Token') ?: $request->input('session_token') ?: ''));
        $deviceFingerprint = (string) ($request->input('device_fingerprint') ?: md5($request->ip() . '|' . ($request->userAgent() ?: 'device')));
        $deviceName = (string) ($request->input('device_name') ?: ($request->userAgent() ? substr($request->userAgent(), 0, 100) : 'Computer'));
        $activeSessionToken = $this->recovery()->acquireStudentSession(
            (int) $bundle->school_id,
            $studentId,
            (string) ($student['reg_no'] ?? ''),
            'offline',
            $clientSessionToken,
            $deviceFingerprint,
            $deviceName,
            $request->ip(),
            $request->userAgent()
        );

        $eligibleExams = $eligibleRawExams
            ->map(fn ($exam) => $this->examSummary($exam, (int) $student['id'], $bundle->id))
            ->sort(function ($a, $b) {
                // 1. Unsubmitted exams appear BEFORE submitted exams
                if ($a['submitted'] !== $b['submitted']) {
                    return $a['submitted'] ? 1 : -1;
                }

                // 2. For unsubmitted exams: Open now comes first, upcoming next, expired last
                if (!$a['submitted']) {
                    $priorityA = $a['is_open'] ? 0 : (!empty($a['is_upcoming']) ? 1 : 2);
                    $priorityB = $b['is_open'] ? 0 : (!empty($b['is_upcoming']) ? 1 : 2);
                    if ($priorityA !== $priorityB) {
                        return $priorityA <=> $priorityB;
                    }
                }

                // 3. Subject / Title ascending
                $subjectA = strtolower($a['subject']['name'] ?? $a['title'] ?? '');
                $subjectB = strtolower($b['subject']['name'] ?? $b['title'] ?? '');
                return strcmp($subjectA, $subjectB);
            })
            ->values()
            ->all();

        $rejection = null;
        if (empty($eligibleExams)) {
            // No exam was configured or published for this class in current active session/term
            $rejection = [
                'reason' => 'no_exam_set',
                'title' => 'No CBT Exam Scheduled for Your Class',
                'message' => 'There is currently no CBT exam scheduled for your class (' . ($student['class'] ?? 'your level') . ') for the current academic term. If an exam is scheduled for today, please alert your invigilator.',
            ];
        }

        return response()->json([
            'school' => [
                'id' => $bundle->school_id,
                'name' => $bundle->school_name,
                'active_academic_session_id' => $activeSessionId ?: null,
                'active_term_id' => $activeTermId ?: null,
            ],
            'student' => $student,
            'exams' => $eligibleExams,
            'rejection' => $rejection,
            'student_session_token' => $activeSessionToken,
        ])->header('X-Student-Session-Token', (string) $activeSessionToken);
    }

    public function startExam(Request $request, int $examId): JsonResponse
    {
        $this->ensureEnabled();

        $data = $request->validate([
            'student_id' => ['required', 'integer'],
        ]);

        $bundle = $this->requireActiveBundle();
        $student = $this->studentFromBundle($bundle, (int) $data['student_id']);
        $exam = $this->examFromBundle($bundle, $examId);

        if (isset($exam['status']) && strtolower((string) $exam['status']) !== 'published') {
            return response()->json([
                'status' => 'error',
                'rejection' => [
                    'reason' => 'not_published',
                    'title' => 'Access Denied: Examination Not Published',
                    'message' => 'This examination has not been published for students.',
                ],
                'message' => 'This examination has not been published for students.',
            ], 403);
        }

        // Strict security & class isolation: Verify student's class matches exam's class
        $studentClassId = (int) ($student['class_id'] ?? 0);
        $examClassId = (int) ($exam['class_id'] ?? ($exam['class']['id'] ?? 0));
        if ($studentClassId <= 0 || $examClassId <= 0 || $examClassId !== $studentClassId) {
            return response()->json([
                'status' => 'error',
                'rejection' => [
                    'reason' => 'class_mismatch',
                    'title' => 'Access Denied: Class Mismatch',
                    'message' => 'This examination is assigned to a different class, not your class.',
                ],
                'message' => 'This examination is assigned to a different class, not your class.',
            ], 403);
        }

        // Strict security: Verify individual student platform fee clearance
        if (isset($student['platform_fee_cleared']) && ! $student['platform_fee_cleared']) {
            return response()->json([
                'status' => 'error',
                'rejection' => $student['platform_fee_rejection'] ?? [
                    'reason' => 'platform_fee',
                    'title' => 'Access Denied: Platform Fee Clearance Required',
                    'message' => 'SchoolProfit platform fee for this academic period has not been settled. Please contact school administration to clear the platform fee before taking CBT exams.',
                ],
                'message' => 'SchoolProfit platform fee is unpaid. Contact school administration to clear the platform fee before taking CBT exams.',
            ], 402);
        }

        $examGatekeeperActive = (bool) ($exam['fee_policy_snapshot']['cbt_access_enabled']
            ?? ($bundle->payload['fee_policy_snapshot']['cbt_access_enabled'] ?? false));
        $notEligible = ! in_array((int) $student['id'], array_map('intval', $exam['eligible_student_ids'] ?? []), true);
        $blockedByStudentSnapshot = $examGatekeeperActive
            && isset($student['school_fee_cleared'])
            && ! $student['school_fee_cleared']
            && empty($exam['fee_policy_snapshot']);

        if ($notEligible || $blockedByStudentSnapshot) {
            $refreshed = $this->tryRefreshSingleStudentClearance($bundle, $student);
            if ($refreshed !== null) {
                $bundle = $refreshed['bundle'];
                $student = $refreshed['student'];
                $exam = $this->examFromBundle($bundle, $examId);
                $notEligible = ! in_array((int) $student['id'], array_map('intval', $exam['eligible_student_ids'] ?? []), true);
                $blockedByStudentSnapshot = $examGatekeeperActive
                    && isset($student['school_fee_cleared'])
                    && ! $student['school_fee_cleared']
                    && empty($exam['fee_policy_snapshot']);
            }
        }

        if ($notEligible || $blockedByStudentSnapshot) {
            $isPlatformUnpaid = isset($student['platform_fee_cleared']) && ! $student['platform_fee_cleared'];
            $customMsg = trim((string) ($exam['fee_policy_snapshot']['cbt_message']
                ?? ($bundle->payload['fee_policy_snapshot']['cbt_message'] ?? '')));
            return response()->json([
                'status' => 'error',
                'rejection' => [
                    'reason' => $isPlatformUnpaid ? 'platform_fee' : 'school_fee',
                    'title' => $isPlatformUnpaid ? 'Access Denied: Platform Fee Clearance Required' : 'Access Restricted: School Fee Clearance Required',
                    'message' => $isPlatformUnpaid
                        ? 'SchoolProfit platform fee for this academic period has not been settled. Please contact school administration to clear the platform fee before taking CBT exams.'
                        : ($customMsg !== '' ? $customMsg : 'School fee clearance is required before starting this exam. Please contact the school Bursary or Administration.'),
                ],
                'message' => $isPlatformUnpaid
                    ? 'SchoolProfit platform fee is unpaid. Contact school administration to clear the platform fee before taking CBT exams.'
                    : ($customMsg !== '' ? $customMsg : 'This student is not cleared by fee policy to write this exam.'),
            ], $isPlatformUnpaid ? 402 : 403);
        }

        // Preload any local in-progress attempt before schedule/cloud checks so reopened exams stay enterable
        $attempt = OfflineCbtAttempt::query()
            ->where('exam_id', $examId)
            ->where('student_id', (int) $student['id'])
            ->where('status', 'in_progress')
            ->latest('id')
            ->first();
        $hasRecoveryWindow = $this->hasActiveOfflineRecoveryWindow($examId, (int) $student['id'], $attempt);

        if (! $hasRecoveryWindow && ! $this->examIsOpen($exam)) {
            return response()->json([
                'status' => 'error',
                'rejection' => [
                    'reason' => 'no_exam_set',
                    'title' => 'Exam Window Closed',
                    'message' => 'This CBT exam is not open at the scheduled time.',
                ],
                'message' => 'This exam is not open at the scheduled time.',
            ], 422);
        }

        // Check if candidate attempt was reset in cloud
        $cloudResetStudentIds = array_map('intval', $exam['reset_student_ids'] ?? []);
        if (in_array((int) $student['id'], $cloudResetStudentIds, true)) {
            OfflineCbtAttempt::query()
                ->where('exam_id', $examId)
                ->where('student_id', (int) $student['id'])
                ->where('status', 'submitted')
                ->get()
                ->each(function (OfflineCbtAttempt $att) {
                    $meta = is_array($att->metadata) ? $att->metadata : [];
                    $meta['reset'] = [
                        'reset_at' => now()->toIso8601String(),
                        'reset_by' => 'Cloud Portal Sync',
                        'reason' => 'Synchronized attempt reset from SchoolProfit Cloud.',
                    ];
                    $att->update(['status' => 'cancelled', 'metadata' => $meta]);
                });
        }

        // 1. Strict check: Student already completed/submitted in cloud snapshot (unless reopened locally)
        $cloudSubmittedStudentIds = array_map('intval', $exam['submitted_student_ids'] ?? []);
        if (! $hasRecoveryWindow && in_array((int) $student['id'], $cloudSubmittedStudentIds, true)) {
            return response()->json([
                'status' => 'error',
                'rejection' => [
                    'reason' => 'already_submitted',
                    'title' => 'Examination Already Completed',
                    'message' => 'You have already completed and submitted this examination. Re-entry is not permitted.',
                ],
                'message' => 'This student has already completed and submitted this examination.',
            ], 422);
        }

        // 2. Strict check: Student already submitted locally on this server (under ANY bundle)
        $existingSubmitted = OfflineCbtAttempt::query()
            ->where('exam_id', $examId)
            ->where('student_id', (int) $student['id'])
            ->where('status', 'submitted')
            ->exists();

        if ($existingSubmitted) {
            return response()->json([
                'status' => 'error',
                'rejection' => [
                    'reason' => 'already_submitted',
                    'title' => 'Examination Already Completed',
                    'message' => 'You have already completed and submitted this examination on this local server. Re-entry is not permitted.',
                ],
                'message' => 'This student has already submitted this offline exam.',
            ], 422);
        }

        $durationMinutes = (int) ($exam['duration_minutes'] ?? 60);
        if ($durationMinutes <= 0) {
            $durationMinutes = 60;
        }

        $incomingLockToken = $request->input('session_lock_token') ?: $request->header('X-CBT-Session-Lock');
        $incomingSessionToken = trim((string) ($request->header('X-Student-Session-Token') ?: $request->input('session_token') ?: ''));

        if ($attempt) {
            $meta = is_array($attempt->metadata) ? $attempt->metadata : [];
            $expiresAt = null;
            if (! empty($meta['custom_expires_at'])) {
                try {
                    $expiresAt = Carbon::parse($meta['custom_expires_at']);
                } catch (\Throwable $e) {
                    $expiresAt = null;
                }
            }
            if (! $expiresAt && $attempt->started_at) {
                $expiresAt = $attempt->started_at->copy()->addMinutes($durationMinutes);
            }

            $isTimedOut = $expiresAt ? $expiresAt->copy()->addSeconds(120)->isPast() : false;

            if ($isTimedOut) {
                $answeredCount = collect($attempt->answers ?? [])
                    ->filter(fn ($a) => !empty($a['selected_option_ids']) || trim((string)($a['answer_text'] ?? '')) !== '')
                    ->count();

                if ($answeredCount === 0) {
                    // Stale abandoned attempt without answers: cancel and start fresh so candidate is not trapped with 0 seconds
                    $meta['reset'] = [
                        'reset_at' => now()->toIso8601String(),
                        'reset_by' => 'Auto-recovery (abandoned session expired with 0 answers)',
                        'reason' => 'Candidate resumed expired session with no recorded answers. Attempt reset automatically.',
                    ];
                    $attempt->update(['status' => 'cancelled', 'metadata' => $meta]);
                    $attempt = null;
                } else {
                    // Exam had answers and time expired: finalize submission
                    $attempt->update([
                        'status' => 'submitted',
                        'submitted_at' => $expiresAt ?? now(),
                    ]);

                    return response()->json([
                        'status' => 'error',
                        'rejection' => [
                            'reason' => 'already_submitted',
                            'title' => 'Examination Time Expired',
                            'message' => 'Your examination time has expired and your previous attempt has been submitted.',
                        ],
                        'message' => 'This examination has already been completed and submitted.',
                    ], 422);
                }
            } else {
                if ($attempt->offline_cbt_bundle_id !== $bundle->id) {
                    $attempt->update(['offline_cbt_bundle_id' => $bundle->id]);
                }

                // Check multiple-device session lock with 90s auto-takeover when old computer goes dark
                $activeLockToken = $meta['session_lock_token'] ?? null;
                $deviceTransferAuthorized = !empty($meta['device_transfer_authorized']);
                $inactiveTakeover = $this->recovery()->isDeviceInactiveForTakeover(
                    $meta,
                    $attempt->updated_at ?? $attempt->started_at
                );

                if ($activeLockToken) {
                    $tokenMatches = $incomingLockToken && hash_equals((string) $activeLockToken, (string) $incomingLockToken);
                    if (! $tokenMatches) {
                        if ($deviceTransferAuthorized || $inactiveTakeover) {
                            $newLockToken = bin2hex(random_bytes(24));
                            $reasonTag = $deviceTransferAuthorized ? 'admin_authorized' : 'auto_inactivity_90s';
                            $meta['session_lock_token'] = $newLockToken;
                            $meta['device_transfer_authorized'] = false;
                            $meta['device_transfer_completed_at'] = now()->toIso8601String();
                            $meta['device_transfer_reason'] = $reasonTag;
                            $meta['last_device_activity_at'] = now()->toIso8601String();
                            $meta['owner_session_token'] = $incomingSessionToken ?: ($meta['owner_session_token'] ?? null);
                            $meta['events'] = $meta['events'] ?? [];
                            $meta['events'][] = [
                                'event_type' => $deviceTransferAuthorized ? 'device_transfer_completed' : 'auto_device_transfer_after_inactivity',
                                'severity' => 'medium',
                                'metadata' => [
                                    'new_device' => $request->userAgent(),
                                    'new_ip' => $request->ip(),
                                    'reason' => $reasonTag,
                                ],
                                'occurred_at' => now()->toIso8601String(),
                            ];
                            $attempt->update([
                                'device_name' => $request->userAgent(),
                                'ip_address' => $request->ip(),
                                'metadata' => $meta,
                            ]);
                        } else {
                            // Reject multiple-device access while old PC is still actively beating
                            $meta['events'] = $meta['events'] ?? [];
                            $meta['events'][] = [
                                'event_type' => 'duplicate_device_rejected',
                                'severity' => 'high',
                                'metadata' => [
                                    'rejected_device' => $request->userAgent(),
                                    'rejected_ip' => $request->ip(),
                                    'attempted_at' => now()->toIso8601String(),
                                ],
                                'occurred_at' => now()->toIso8601String(),
                            ];
                            $attempt->update(['metadata' => $meta]);

                            return response()->json([
                                'status' => 'error',
                                'rejection' => [
                                    'reason' => 'multiple_device_access',
                                    'title' => 'Active Session on Another Device',
                                    'message' => 'This account already has an active examination session on another computer. Wait 90 seconds if that computer lost power, or ask an invigilator to unlock it.',
                                ],
                                'message' => 'This account already has an active examination session on another computer. Wait 90 seconds if that computer switched off, or ask your invigilator to release the device.',
                            ], 403);
                        }
                    } else {
                        // Same device reconnect / reload
                        $meta['last_reconnect_at'] = now()->toIso8601String();
                        $meta['last_device_activity_at'] = now()->toIso8601String();
                        if ($incomingSessionToken !== '') {
                            $meta['owner_session_token'] = $incomingSessionToken;
                        }
                        $attempt->update(['metadata' => $meta]);
                    }
                } else {
                    $newLockToken = bin2hex(random_bytes(24));
                    $meta['session_lock_token'] = $newLockToken;
                    $meta['last_device_activity_at'] = now()->toIso8601String();
                    if ($incomingSessionToken !== '') {
                        $meta['owner_session_token'] = $incomingSessionToken;
                    }
                    $attempt->update([
                        'device_name' => $request->userAgent(),
                        'ip_address' => $request->ip(),
                        'metadata' => $meta,
                    ]);
                }
            }
        }

        if (! $attempt) {
            $lockToken = bin2hex(random_bytes(24));
            $attempt = OfflineCbtAttempt::create([
                'offline_cbt_bundle_id' => $bundle->id,
                'offline_attempt_uuid' => (string) Str::uuid(),
                'school_id' => $bundle->school_id,
                'license_id' => $bundle->license_id,
                'exam_id' => $examId,
                'student_id' => (int) $student['id'],
                'student_reg_no' => $student['reg_no'] ?? null,
                'status' => 'in_progress',
                'started_at' => now(),
                'device_name' => $request->userAgent(),
                'ip_address' => $request->ip(),
                'events_count' => 0,
                'answers' => [],
                'metadata' => [
                    'session_lock_token' => $lockToken,
                    'last_device_activity_at' => now()->toIso8601String(),
                    'owner_session_token' => $incomingSessionToken !== '' ? $incomingSessionToken : null,
                    'device_fingerprint' => hash('sha256', ($request->ip() ?? '') . '|' . ($request->userAgent() ?? '')),
                    'created_device' => $request->userAgent(),
                    'created_ip' => $request->ip(),
                ],
            ]);
        }

        return response()->json([
            'message' => 'Offline CBT exam started.',
            'attempt' => $this->attemptPayload($attempt),
            'student' => $student,
            'exam' => $this->examPaperPayload($exam),
        ], 201);
    }

    public function saveAnswer(Request $request, string $uuid): JsonResponse
    {
        $this->ensureEnabled();

        $attempt = $this->attemptByUuid($uuid);
        abort_unless($attempt->status === 'in_progress', 422, 'This offline attempt is no longer active.');

        if ($lockResp = $this->enforceOfflineDeviceLock($request, $attempt)) {
            return $lockResp;
        }

        $data = $request->validate([
            'question_id' => ['required', 'integer'],
            'selected_option_ids' => ['nullable', 'array'],
            'selected_option_ids.*' => ['integer'],
            'answer_text' => ['nullable', 'string'],
        ]);

        $bundle = $this->requireActiveBundle();
        $exam = $this->examFromBundle($bundle, (int) $attempt->exam_id);
        $questionRow = collect($exam['questions'] ?? [])->first(fn ($q) => (int) ($q['id'] ?? 0) === (int) $data['question_id']);
        abort_unless($questionRow, 422, 'Selected question does not belong to this exam.');
        abort_if(
            ($questionRow['question_type'] ?? '') === 'theory',
            422,
            'Theory questions are for reading only and must be answered on your paper answer sheet using a pen.'
        );

        $answers = collect($attempt->answers ?? [])
            ->reject(fn ($answer) => (int) ($answer['question_id'] ?? 0) === (int) $data['question_id'])
            ->push([
                'question_id' => (int) $data['question_id'],
                'selected_option_ids' => array_values(array_map('intval', $data['selected_option_ids'] ?? [])),
                'answer_text' => $data['answer_text'] ?? null,
            ])
            ->values()
            ->all();

        $attempt->update(['answers' => $answers]);

        return response()->json([
            'message' => 'Answer saved on local CBT server.',
            'attempt' => $this->attemptPayload($attempt->fresh()),
        ]);
    }

    public function logEvent(Request $request, string $uuid): JsonResponse
    {
        $this->ensureEnabled();

        $attempt = $this->attemptByUuid($uuid);
        abort_unless($attempt->status === 'in_progress', 422, 'This offline attempt is no longer active.');

        $data = $request->validate([
            'event_type' => ['required', 'string', 'max:60'],
            'severity' => ['nullable', 'string', 'max:20'],
            'metadata' => ['nullable', 'array'],
        ]);

        $metadata = $attempt->metadata ?: [];
        $metadata['events'] = $metadata['events'] ?? [];
        $metadata['events'][] = [
            'event_type' => $data['event_type'],
            'severity' => $data['severity'] ?? 'medium',
            'metadata' => $data['metadata'] ?? [],
            'occurred_at' => now()->toIso8601String(),
        ];

        $attempt->update([
            'events_count' => (int) $attempt->events_count + 1,
            'metadata' => $metadata,
        ]);

        return response()->json(['message' => 'Offline CBT event recorded.']);
    }

    public function completeObjective(Request $request, string $uuid): JsonResponse
    {
        $this->ensureEnabled();

        $attempt = $this->attemptByUuid($uuid);
        abort_unless($attempt->status === 'in_progress', 422, 'This offline attempt is no longer active.');

        if ($lockResp = $this->enforceOfflineDeviceLock($request, $attempt)) {
            return $lockResp;
        }

        $metadata = is_array($attempt->metadata) ? $attempt->metadata : [];
        $metadata['section_a_completed'] = true;
        $metadata['section_a_completed_at'] = now()->toIso8601String();
        $metadata['events'] = $metadata['events'] ?? [];
        $metadata['events'][] = [
            'event_type' => 'section_a_completed',
            'severity' => 'low',
            'metadata' => [],
            'occurred_at' => now()->toIso8601String(),
        ];

        $attempt->update([
            'metadata' => $metadata,
        ]);

        return response()->json([
            'message' => 'Section A (Objective Questions) completed on local CBT server.',
            'attempt' => $this->attemptPayload($attempt->fresh()),
        ]);
    }

    public function submitAttempt(Request $request, string $uuid): JsonResponse
    {
        $this->ensureEnabled();

        $attempt = $this->attemptByUuid($uuid);
        abort_unless($attempt->status === 'in_progress', 422, 'This offline attempt has already been submitted.');

        if ($lockResp = $this->enforceOfflineDeviceLock($request, $attempt, false)) {
            return $lockResp;
        }

        // Accept final answers snapshot from client on submit so no answer is lost after transient Wi-Fi drops
        $incomingAnswers = $request->input('answers');
        if (is_array($incomingAnswers) && $incomingAnswers !== []) {
            $merged = [];
            foreach (($attempt->answers ?? []) as $existingAns) {
                $qId = (int) ($existingAns['question_id'] ?? 0);
                if ($qId > 0) {
                    $merged[$qId] = $existingAns;
                }
            }
            foreach ($incomingAnswers as $clientAns) {
                if (! is_array($clientAns)) {
                    continue;
                }
                $qId = (int) ($clientAns['question_id'] ?? 0);
                if ($qId <= 0) {
                    continue;
                }
                $selectedOptionIds = array_values(array_map('intval', is_array($clientAns['selected_option_ids'] ?? null) ? $clientAns['selected_option_ids'] : []));
                $answerText = isset($clientAns['answer_text']) ? (string) $clientAns['answer_text'] : null;
                if ($selectedOptionIds !== [] || trim((string) $answerText) !== '') {
                    $merged[$qId] = [
                        'question_id' => $qId,
                        'selected_option_ids' => $selectedOptionIds,
                        'answer_text' => $answerText,
                    ];
                }
            }
            $attempt->answers = array_values($merged);
            $attempt->save();
        }

        $bundle = $this->activeBundle();
        $exam = $bundle ? collect($bundle->payload['exams'] ?? [])->firstWhere('id', (int) $attempt->exam_id) : null;
        $student = $bundle ? collect($bundle->payload['students'] ?? [])->first(fn ($item) => (int) ($item['id'] ?? 0) === (int) $attempt->student_id) : null;
        $scoreData = $exam
            ? $this->computeOfflineAttemptScore($attempt, $exam)
            : ['score' => 0.0, 'total_marks' => 0.0, 'objective_questions_count' => 0, 'correct_count' => 0, 'has_theory' => false];

        $metadata = is_array($attempt->metadata) ? $attempt->metadata : [];
        $metadata['score'] = $scoreData['score'];
        $metadata['total_marks'] = $scoreData['total_marks'] > 0 ? $scoreData['total_marks'] : (float) ($metadata['total_marks'] ?? 0);
        $metadata['objective_score'] = $scoreData['score'];
        $metadata['objective_total_marks'] = $metadata['total_marks'];
        $metadata['objective_questions_count'] = $scoreData['objective_questions_count'];
        $metadata['correct_count'] = $scoreData['correct_count'];
        $metadata['has_theory'] = $scoreData['has_theory'];

        $updateData = [
            'status' => 'submitted',
            'submitted_at' => now(),
            'metadata' => $metadata,
        ];

        if (Schema::hasColumn('offline_cbt_attempts', 'score')) {
            $updateData['score'] = $scoreData['score'];
        }
        if (Schema::hasColumn('offline_cbt_attempts', 'total_marks')) {
            $updateData['total_marks'] = $scoreData['total_marks'] > 0 ? $scoreData['total_marks'] : 0.0;
        }

        $attempt->update($updateData);
        $freshAttempt = $attempt->fresh();

        return response()->json([
            'message' => 'Offline CBT exam submitted.',
            'attempt' => $this->attemptPayload($freshAttempt),
            'objective_result' => $this->buildOfflineObjectiveResultPayload($freshAttempt, $exam ?? [], $student, true),
        ]);
    }

    private function computeOfflineAttemptScore(OfflineCbtAttempt $attempt, array $exam): array
    {
        $questions = $exam['questions'] ?? [];
        $answersByQuestionId = [];
        foreach (($attempt->answers ?: []) as $ans) {
            if (is_array($ans) && isset($ans['question_id'])) {
                $answersByQuestionId[(int) $ans['question_id']] = $ans;
            }
        }

        $totalMarks = 0.0;
        $totalScore = 0.0;
        $objectiveQuestionsCount = 0;
        $correctCount = 0;
        $hasTheory = false;

        foreach ($questions as $q) {
            $qId = (int) ($q['id'] ?? 0);
            if (($q['question_type'] ?? '') === 'theory') {
                $hasTheory = true;
                continue;
            }
            $objectiveQuestionsCount++;
            $marks = (float) ($q['marks'] ?? 1.0);
            $totalMarks += $marks;

            $ans = $answersByQuestionId[$qId] ?? null;
            if (! $ans) {
                continue;
            }

            if (($q['question_type'] ?? '') === 'fill_blank') {
                $accepted = [];
                foreach (($q['correct_answer'] ?? []) as $text) {
                    $normalized = mb_strtolower(trim((string) $text));
                    if ($normalized !== '') {
                        $accepted[] = $normalized;
                    }
                }
                $given = mb_strtolower(trim((string) ($ans['answer_text'] ?? '')));
                if ($accepted !== [] && $given !== '' && in_array($given, $accepted, true)) {
                    $totalScore += $marks;
                    $correctCount++;
                }
                continue;
            }

            $correctIds = [];
            foreach (($q['options'] ?? []) as $opt) {
                if (! empty($opt['is_correct']) && isset($opt['id'])) {
                    $correctIds[] = (int) $opt['id'];
                }
            }
            sort($correctIds);

            $selectedIds = [];
            foreach (($ans['selected_option_ids'] ?? []) as $id) {
                $selectedIds[] = (int) $id;
            }
            sort($selectedIds);

            if ($correctIds !== [] && $correctIds === $selectedIds) {
                $totalScore += $marks;
                $correctCount++;
            }
        }

        return [
            'score' => round($totalScore, 2),
            'total_marks' => round($totalMarks, 2),
            'objective_questions_count' => $objectiveQuestionsCount,
            'correct_count' => $correctCount,
            'has_theory' => $hasTheory && ((bool) ($exam['include_theory'] ?? true)),
        ];
    }

    /**
     * Build normalized objective score payload for offline student portal & CBT server runner.
     *
     * @return array<string, mixed>
     */
    private function buildOfflineObjectiveResultPayload(OfflineCbtAttempt $attempt, array $exam, ?array $student = null, bool $forceRecalculate = false): array
    {
        $meta = is_array($attempt->metadata) ? $attempt->metadata : [];
        $hasCachedSummary = ! $forceRecalculate
            && $attempt->score !== null
            && isset($meta['objective_questions_count']);

        $scoreData = ($hasCachedSummary || empty($exam))
            ? [
                'score' => (float) ($attempt->score ?? ($meta['objective_score'] ?? 0.0)),
                'total_marks' => (float) ($attempt->total_marks ?? ($meta['objective_total_marks'] ?? 0.0)),
                'objective_questions_count' => (int) ($meta['objective_questions_count'] ?? 0),
                'correct_count' => (int) ($meta['correct_count'] ?? 0),
                'has_theory' => (bool) ($meta['has_theory'] ?? false),
            ]
            : $this->computeOfflineAttemptScore($attempt, $exam);

        $objectiveScore = $attempt->score !== null
            ? (float) $attempt->score
            : (isset($meta['objective_score']) ? (float) $meta['objective_score'] : (float) ($meta['score'] ?? $scoreData['score']));
        $objectiveTotalMarks = $attempt->total_marks !== null && (float) $attempt->total_marks > 0
            ? (float) $attempt->total_marks
            : (isset($meta['objective_total_marks']) && (float) $meta['objective_total_marks'] > 0
                ? (float) $meta['objective_total_marks']
                : ((float) ($meta['total_marks'] ?? 0) > 0 ? (float) $meta['total_marks'] : (float) $scoreData['total_marks']));

        $percentage = $objectiveTotalMarks > 0
            ? round(($objectiveScore / $objectiveTotalMarks) * 100, 1)
            : 0.0;

        $candidateName = trim((string) ($student['name'] ?? trim(($student['firstname'] ?? '') . ' ' . ($student['surname'] ?? ''))));
        if ($candidateName === '') {
            $candidateName = $attempt->student_reg_no ?: null;
        }

        $subjectName = is_array($exam['subject'] ?? null)
            ? ($exam['subject']['name'] ?? null)
            : ($exam['subject'] ?? null);
        $className = is_array($exam['class'] ?? null)
            ? ($exam['class']['name'] ?? null)
            : ($student['class'] ?? ($exam['class'] ?? null));

        return [
            'attempt_id' => $attempt->id,
            'offline_attempt_uuid' => $attempt->offline_attempt_uuid,
            'exam_id' => (int) $attempt->exam_id,
            'exam_title' => $exam['title'] ?? ('Exam #' . $attempt->exam_id),
            'subject_name' => $subjectName,
            'class_name' => $className,
            'student_name' => $candidateName,
            'student_reg_no' => $attempt->student_reg_no ?: ($student['reg_no'] ?? null),
            'objective_score' => round($objectiveScore, 2),
            'objective_total_marks' => round($objectiveTotalMarks, 2),
            'percentage' => $percentage,
            'objective_questions_count' => (int) ($meta['objective_questions_count'] ?? $scoreData['objective_questions_count']),
            'correct_count' => (int) ($meta['correct_count'] ?? $scoreData['correct_count']),
            'has_theory' => (bool) ($meta['has_theory'] ?? $scoreData['has_theory']),
            'status' => $attempt->status,
            'submitted_at' => optional($attempt->submitted_at)->toIso8601String(),
        ];
    }

    public function exportResults(): StreamedResponse
    {
        $this->ensureEnabled();

        $bundle = $this->requireActiveBundle();
        $examIds = collect($bundle->payload['exams'] ?? [])->pluck('id')->filter()->map(fn ($id) => (int) $id)->all();

        $attempts = OfflineCbtAttempt::query()
            ->where(function ($q) use ($bundle, $examIds) {
                $q->where('offline_cbt_bundle_id', $bundle->id);
                if (!empty($examIds)) {
                    $q->orWhereIn('exam_id', $examIds);
                }
            })
            ->where('status', 'submitted')
            ->orderBy('submitted_at')
            ->get()
            ->unique('offline_attempt_uuid')
            ->map(fn (OfflineCbtAttempt $attempt) => $this->formatAttemptForSync($attempt, $bundle))
            ->values()
            ->all();

        $payload = [
            'sync_reference' => 'offline-sync-' . ($bundle->school_id ?: 'school') . '-' . now()->format('YmdHis') . '-' . Str::upper(Str::random(5)),
            'generated_at' => now()->toIso8601String(),
            'school_id' => $bundle->school_id,
            'license_id' => $bundle->license_id,
            'attempts' => $attempts,
        ];

        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $fileName = 'gradequest_offline_cbt_results_' . now()->format('Ymd_His') . '.json';

        return response()->streamDownload(function () use ($json) {
            echo $json;
        }, $fileName, ['Content-Type' => 'application/json']);
    }

    /**
     * Direct Cloud Pull: Pulls exam bundle directly from GradeQuest Cloud without file download
     */
    public function cloudPullBundle(Request $request): JsonResponse
    {
        $this->ensureEnabled();

        $data = $request->validate([
            'cloud_url' => ['nullable', 'string'],
            'license_key' => ['required', 'string'],
            'admin_email' => ['nullable', 'email'],
            'admin_password' => ['nullable', 'string'],
        ]);

        $cloudUrl = rtrim(($data['cloud_url'] ?? null) ?: (config('app.url') && !in_array(parse_url(config('app.url'), PHP_URL_HOST), ['localhost', '127.0.0.1']) ? config('app.url') : 'https://schoolprofit.ng'), '/');
        $endpoint = $cloudUrl . '/api/cbt/offline/direct-sync/bundle';

        try {
            $response = Http::withoutVerifying()
                ->acceptJson()
                ->timeout(60)
                ->post($endpoint, [
                    'license_key' => trim($data['license_key']),
                    'admin_email' => $data['admin_email'] ?? null,
                    'admin_password' => $data['admin_password'] ?? null,
                ]);

            if ($response->failed()) {
                $err = $response->json('message') ?: ('Cloud server responded with status ' . $response->status());
                return response()->json(['message' => $err], 422);
            }

            $bundle = $response->json('bundle');
            abort_unless(is_array($bundle), 422, 'Cloud server did not return a valid exam package.');
            abort_unless(is_array($bundle['students'] ?? null), 422, 'Cloud bundle contains no student data.');
            abort_unless(is_array($bundle['exams'] ?? null), 422, 'Cloud bundle contains no exam data.');

            $bundle['cloud_sync_url'] = $cloudUrl;

            $record = DB::transaction(function () use ($bundle) {
                OfflineCbtBundle::query()->update(['is_active' => false]);

                $newBundle = OfflineCbtBundle::create([
                    'school_id' => $bundle['school']['id'] ?? null,
                    'license_id' => $bundle['license']['id'] ?? null,
                    'license_key' => $bundle['license']['license_key'] ?? null,
                    'school_name' => $bundle['school']['name'] ?? 'School',
                    'bundle_signature' => $bundle['bundle_signature'] ?? null,
                    'generated_at' => $bundle['generated_at'] ?? null,
                    'imported_at' => now(),
                    'is_active' => true,
                    'payload' => $bundle,
                ]);

                // Re-link previous local attempts so they attach to the new active bundle and are never lost or orphaned
                $examIds = collect($bundle['exams'] ?? [])->pluck('id')->filter()->map(fn ($id) => (int) $id)->all();
                if (!empty($examIds)) {
                    OfflineCbtAttempt::query()
                        ->whereIn('exam_id', $examIds)
                        ->update([
                            'offline_cbt_bundle_id' => $newBundle->id,
                            'school_id' => $newBundle->school_id,
                            'license_id' => $newBundle->license_id,
                        ]);
                }

                // Synchronize active session and term from bundle:
            $activeTermId = (int) ($bundle['active_term_id'] ?? ($bundle['school']['current_term_id'] ?? 0));
            $activeSessionId = (int) ($bundle['active_academic_session_id'] ?? ($bundle['school']['academic_session_id'] ?? 0));
            if ($activeTermId > 0 && Schema::hasTable('terms')) {
                DB::table('terms')->where('school_id', $bundle['school']['id'] ?? 0)->update(['status' => 'Inactive']);
                DB::table('terms')->where('id', $activeTermId)->update(['status' => 'Active']);
            }
            if ($activeSessionId > 0 && Schema::hasTable('academic_sessions')) {
                $hasSessionSchoolId = Schema::hasColumn('academic_sessions', 'school_id');
                $q = DB::table('academic_sessions');
                if ($hasSessionSchoolId) {
                    $q->where('school_id', $bundle['school']['id'] ?? 0);
                }
                $q->update(['is_current' => 0]);
                DB::table('academic_sessions')->where('id', $activeSessionId)->update(['is_current' => 1]);
            }

            // Synchronize administrative resets from bundle:
                foreach ($bundle['exams'] ?? [] as $bExam) {
                    $bExamId = (int) ($bExam['id'] ?? 0);
                    $resetIds = array_map('intval', $bExam['reset_student_ids'] ?? []);
                    if ($bExamId > 0 && !empty($resetIds)) {
                        OfflineCbtAttempt::query()
                            ->where('exam_id', $bExamId)
                            ->whereIn('student_id', $resetIds)
                            ->where('status', '!=', 'cancelled')
                            ->get()
                            ->each(function (OfflineCbtAttempt $att) {
                                $meta = is_array($att->metadata) ? $att->metadata : [];
                                $meta['reset'] = [
                                    'reset_at' => now()->toIso8601String(),
                                    'reset_by' => 'Cloud Portal Sync',
                                    'reason' => 'Administrator reset on GradeQuest cloud portal.',
                                ];
                                $att->update([
                                    'status' => 'cancelled',
                                    'metadata' => $meta,
                                ]);
                            });
                    }
                }

                return $newBundle;
            });

            $summary = $this->bundleSummary($record);
            return response()->json([
                'message' => 'Exam package successfully pulled directly from Cloud! ' . ($summary['exams_count'] ?? 0) . ' exam(s) and ' . ($summary['students_count'] ?? 0) . ' student(s) installed.',
                'bundle' => $summary,
            ]);
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Could not connect to Cloud server: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Direct Cloud Push: Pushes completed exam results back to GradeQuest Cloud without file export
     */
    public function cloudPushResults(Request $request): JsonResponse
    {
        $this->ensureEnabled();

        $bundle = $this->requireActiveBundle();
        $licenseKey = $request->input('license_key') ?: ($bundle->license_key ?? ($bundle->payload['license']['license_key'] ?? null));
        abort_unless($licenseKey, 422, 'License key not found. Please provide your license key.');

        $data = $request->validate([
            'cloud_url' => ['nullable', 'string'],
            'admin_email' => ['nullable', 'email'],
            'admin_password' => ['nullable', 'string'],
            'force_all' => ['nullable', 'boolean'],
        ]);

        $cloudUrl = rtrim(($data['cloud_url'] ?? null) ?: (config('app.url') && !in_array(parse_url(config('app.url'), PHP_URL_HOST), ['localhost', '127.0.0.1']) ? config('app.url') : 'https://gradequestschool.com.ng'), '/');
        $endpoint = $cloudUrl . '/api/cbt/offline/direct-sync/results';

        $examIds = collect($bundle->payload['exams'] ?? [])->pluck('id')->filter()->map(fn ($id) => (int) $id)->all();

        $attemptsQuery = OfflineCbtAttempt::query()
            ->where('status', 'submitted')
            ->where(function ($q) use ($bundle, $examIds) {
                $q->where('offline_cbt_bundle_id', $bundle->id);
                if (!empty($examIds)) {
                    $q->orWhereIn('exam_id', $examIds);
                }
            });

        // Only select un-synced attempts unless forced
        if (! $request->boolean('force_all')) {
            if (Schema::hasColumn('offline_cbt_attempts', 'is_synced')) {
                $attemptsQuery->where(function ($q) {
                    $q->whereNull('is_synced')->orWhere('is_synced', false);
                });
            }
        }

        $attempts = $attemptsQuery
            ->orderBy('submitted_at')
            ->get()
            ->unique('offline_attempt_uuid')
            ->values();

        if ($attempts->isEmpty()) {
            return response()->json(['message' => 'No un-synchronized submitted student attempts found to push.'], 422);
        }

        $payloadAttempts = $attempts->map(fn (OfflineCbtAttempt $attempt) => $this->formatAttemptForSync($attempt, $bundle))->values()->all();

        $syncReference = 'offline-cloud-push-' . ($bundle->school_id ?: 'school') . '-' . now()->format('YmdHis') . '-' . Str::upper(Str::random(5));

        try {
            $response = Http::withoutVerifying()
                ->acceptJson()
                ->timeout(120)
                ->post($endpoint, [
                    'license_key' => trim($licenseKey),
                    'sync_reference' => $syncReference,
                    'attempts' => $payloadAttempts,
                    'admin_email' => $data['admin_email'] ?? null,
                    'admin_password' => $data['admin_password'] ?? null,
                ]);

            if ($response->failed()) {
                $err = $response->json('message') ?: ('Cloud sync failed with status ' . $response->status());
                $inconsistencies = $response->json('inconsistencies') ?? [];
                return response()->json([
                    'message' => $err,
                    'inconsistencies' => $inconsistencies,
                ], 422);
            }

            $syncedUuids = $response->json('synced_uuids') ?? [];
            if (empty($syncedUuids)) {
                $syncedUuids = $attempts->pluck('offline_attempt_uuid')->all();
            }

            if (Schema::hasColumn('offline_cbt_attempts', 'is_synced')) {
                OfflineCbtAttempt::whereIn('offline_attempt_uuid', $syncedUuids)->update([
                    'is_synced' => true,
                    'synced_at' => now(),
                ]);
            }

            $inconsistencies = $response->json('inconsistencies') ?? [];
            if (!empty($inconsistencies)) {
                foreach ($inconsistencies as $inc) {
                    if (!empty($inc['attempt_uuid'])) {
                        $att = OfflineCbtAttempt::where('offline_attempt_uuid', $inc['attempt_uuid'])->first();
                        if ($att) {
                            $meta = is_array($att->metadata) ? $att->metadata : [];
                            $meta['last_sync_inconsistency'] = $inc;
                            $att->update(['metadata' => $meta]);
                        }
                    }
                }
            }

            $summary = $response->json('summary') ?? [];
            $msg = 'Successfully pushed ' . count($syncedUuids) . ' student result(s) directly to GradeQuest Cloud! Scores recorded in report cards.';
            if (!empty($inconsistencies)) {
                $msg .= ' (' . count($inconsistencies) . ' attempt(s) flagged with question inconsistencies).';
            }

            return response()->json([
                'message' => $msg,
                'summary' => $summary,
                'synced_uuids' => $syncedUuids,
                'inconsistencies' => $inconsistencies,
            ]);
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Could not connect to Cloud server: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Format and map an attempt's answers to the active bundle/cloud question structure
     */
    private function formatAttemptForSync(OfflineCbtAttempt $attempt, OfflineCbtBundle $activeBundle): array
    {
        $activeExam = collect($activeBundle->payload['exams'] ?? [])->firstWhere('id', (int) $attempt->exam_id);
        $attemptBundle = $attempt->bundle ?: $activeBundle;
        $attemptExam = collect($attemptBundle->payload['exams'] ?? [])->firstWhere('id', (int) $attempt->exam_id) ?: $activeExam;

        $mappedAnswers = [];
        foreach ($attempt->answers ?: [] as $ans) {
            $rawQId = (int) ($ans['question_id'] ?? 0);
            $originQ = $attemptExam ? collect($attemptExam['questions'] ?? [])->firstWhere('id', $rawQId) : null;

            $targetQ = null;
            if ($activeExam) {
                // 1. Direct ID match in active bundle
                $targetQ = collect($activeExam['questions'] ?? [])->firstWhere('id', $rawQId);

                // 2. Question text match (preserves answer mapping if questions were regenerated in cloud after package generation)
                if (! $targetQ && $originQ && ! empty($originQ['question_text'])) {
                    $cleanText = trim(mb_strtolower((string) $originQ['question_text']));
                    $targetQ = collect($activeExam['questions'] ?? [])->first(fn ($q) => trim(mb_strtolower($q['question_text'] ?? '')) === $cleanText);
                }

                // 3. Sort order match if question count and types correspond
                if (! $targetQ && $originQ && (count($activeExam['questions'] ?? []) === count($attemptExam['questions'] ?? []))) {
                    $candidate = collect($activeExam['questions'] ?? [])->firstWhere('sort_order', $originQ['sort_order'] ?? null);
                    if ($candidate && ($candidate['question_type'] ?? '') === ($originQ['question_type'] ?? '')) {
                        $targetQ = $candidate;
                    }
                }
            }

            $effectiveQ = $targetQ ?: $originQ;
            $mappedQId = $targetQ ? (int) $targetQ['id'] : $rawQId;

            // Safe option re-mapping if question was remapped
            $mappedOptionIds = $ans['selected_option_ids'] ?? [];
            if ($targetQ && $originQ && (int) $targetQ['id'] !== (int) $originQ['id']) {
                $mappedOptionIds = [];
                foreach ($ans['selected_option_ids'] ?? [] as $origOptId) {
                    $origOpt = collect($originQ['options'] ?? [])->firstWhere('id', (int) $origOptId);
                    if ($origOpt) {
                        $matchedOpt = collect($targetQ['options'] ?? [])->first(fn ($o) =>
                            (!empty($origOpt['label']) && $o['label'] === $origOpt['label']) ||
                            (!empty($origOpt['sort_order']) && $o['sort_order'] === $origOpt['sort_order']) ||
                            (trim($o['option_text'] ?? '') === trim($origOpt['option_text'] ?? ''))
                        );
                        if ($matchedOpt) {
                            $mappedOptionIds[] = (int) $matchedOpt['id'];
                        }
                    }
                }
            }

            $mappedAnswers[] = [
                'question_id' => $mappedQId,
                'cloud_question_id' => $mappedQId,
                'original_question_id' => $rawQId,
                'sort_order' => (int) ($effectiveQ['sort_order'] ?? 1),
                'question_type' => $effectiveQ['question_type'] ?? 'single_choice',
                'question_text' => $effectiveQ['question_text'] ?? null,
                'selected_option_ids' => $mappedOptionIds,
                'answer_text' => $ans['answer_text'] ?? null,
            ];
        }

        return [
            'offline_attempt_uuid' => $attempt->offline_attempt_uuid,
            'exam_id' => (int) $attempt->exam_id,
            'student_id' => (int) $attempt->student_id,
            'started_at' => optional($attempt->started_at)->toIso8601String(),
            'submitted_at' => optional($attempt->submitted_at)->toIso8601String(),
            'device_name' => $attempt->device_name,
            'ip_address' => $attempt->ip_address,
            'events_count' => (int) $attempt->events_count,
            'answers' => $mappedAnswers,
        ];
    }

    private function ensureEnabled(): void
    {
        abort_unless(app()->environment('local') || (bool) env('OFFLINE_CBT_SERVER_ENABLED', false), 403, 'Offline CBT server is not enabled on this installation.');
    }

    private function activeBundle(): ?OfflineCbtBundle
    {
        return OfflineCbtBundle::query()->where('is_active', true)->latest()->first();
    }

    private function requireActiveBundle(): OfflineCbtBundle
    {
        $bundle = $this->activeBundle();
        abort_unless($bundle, 404, 'No offline CBT bundle has been imported on this local server.');
        abort_if($this->bundleIsExpired($bundle), 422, 'This offline CBT bundle has expired. Import a fresh bundle before students continue.');

        return $bundle;
    }

    private function bundleSummary(OfflineCbtBundle $bundle): array
    {
        return [
            'id' => $bundle->id,
            'school_id' => $bundle->school_id,
            'school_name' => $bundle->school_name,
            'license_id' => $bundle->license_id,
            'license_key' => $bundle->license_key,
            'generated_at' => optional($bundle->generated_at)->toIso8601String(),
            'expires_at' => $this->bundleExpiresAt($bundle)?->toIso8601String(),
            'imported_at' => optional($bundle->imported_at)->toIso8601String(),
            'is_expired' => $this->bundleIsExpired($bundle),
            'fee_policy_snapshot' => $bundle->payload['fee_policy_snapshot'] ?? null,
            'exams_count' => count($bundle->payload['exams'] ?? []),
            'students_count' => count($bundle->payload['students'] ?? []),
            'eligible_students_count' => collect($bundle->payload['exams'] ?? [])
                ->flatMap(fn ($exam) => $exam['eligible_student_ids'] ?? [])
                ->unique()
                ->count(),
            'blocked_students_count' => collect($bundle->payload['exams'] ?? [])
                ->sum(fn ($exam) => (int) ($exam['fee_policy_snapshot']['blocked_students'] ?? 0)),
        ];
    }

    public function detectNetworkInterfaces(): array
    {
        return Cache::remember('offline_cbt_network_interfaces', 20, function () {
            $ips = collect();

            if (PHP_OS_FAMILY === 'Windows') {
                $output = [];
                @exec('ipconfig 2>&1', $output);
                foreach ($output as $line) {
                    if (preg_match('/IPv4 Address[ .:]+([0-9]+\.[0-9]+\.[0-9]+\.[0-9]+)/i', $line, $matches)) {
                        $ips->push(trim($matches[1]));
                    }
                }
            } else {
                $output = [];
                @exec("hostname -I 2>/dev/null", $output);
                if (!empty($output[0])) {
                    foreach (explode(' ', trim($output[0])) as $candidate) {
                        $ips->push(trim($candidate));
                    }
                }
            }

            if ($ips->isEmpty()) {
                $ips = collect(gethostbynamel(gethostname()) ?: []);
            }

            return $ips
                ->merge([$_SERVER['SERVER_ADDR'] ?? null])
                ->filter()
                ->map(fn ($ip) => trim((string) $ip))
                ->filter(fn ($ip) => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4))
                ->reject(fn ($ip) => str_starts_with($ip, '127.') || str_starts_with($ip, '169.254.'))
                ->unique()
                ->values()
                ->all();
        });
    }

    public function detectInternetConnectivity(): array
    {
        return Cache::remember('offline_cbt_internet_probe', 45, function () {
            $hasInternet = false;
            $latencyMs = null;
            $checkedEndpoint = null;
            $start = microtime(true);

            $probes = [
                ['host' => '1.1.1.1', 'port' => 53],
                ['host' => '8.8.8.8', 'port' => 53],
            ];

            foreach ($probes as $probe) {
                $socket = @fsockopen($probe['host'], $probe['port'], $errno, $errstr, 0.25);
                if ($socket) {
                    $hasInternet = true;
                    $latencyMs = (int) round((microtime(true) - $start) * 1000);
                    $checkedEndpoint = "{$probe['host']}:{$probe['port']}";
                    @fclose($socket);
                    break;
                }
            }

            return [
                'has_internet' => $hasInternet,
                'dns_working' => $hasInternet,
                'latency_ms' => $latencyMs,
                'checked_endpoint' => $checkedEndpoint,
                'mode' => $hasInternet ? 'online' : 'offline_mode',
                'explanation' => $hasInternet
                    ? 'External internet connectivity is active. Cloud sync is available.'
                    : 'Computer is operating in Offline CBT Mode. External internet is unavailable, but local examinations, timers, and candidate access are fully functional.',
            ];
        });
    }

    public function networkCheck(): JsonResponse
    {
        $this->ensureEnabled();
        $ips = $this->detectNetworkInterfaces();
        $internet = $this->detectInternetConnectivity();

        return response()->json([
            'status' => 'ok',
            'local_network' => [
                'available' => !empty($ips),
                'ips' => $ips,
                'student_urls' => array_map(fn ($ip) => "http://{$ip}:8088/cbt/student", $ips),
            ],
            'internet' => $internet,
        ]);
    }

    private function serverInfo(string $requestHost): array
    {
        $ips = $this->detectNetworkInterfaces();
        $internet = $this->detectInternetConnectivity();

        $links = collect($ips)
            ->map(fn ($ip) => "http://{$ip}:8088/cbt/student")
            ->values()
            ->all();

        return [
            'host' => $requestHost,
            'port' => 8088,
            'local_url' => 'http://localhost:8088/cbt/offline-runner',
            'network_ips' => $ips,
            'student_urls' => $links,
            'network_status' => [
                'has_local_network' => !empty($ips),
                'local_ips_count' => count($ips),
                'has_internet' => $internet['has_internet'],
                'dns_working' => $internet['dns_working'],
                'mode' => $internet['mode'],
                'explanation' => $internet['explanation'],
            ],
        ];
    }

    private function bundleIsExpiredPayload(array $payload): bool
    {
        $expiresAt = $payload['expires_at'] ?? null;

        return $expiresAt && Carbon::parse($expiresAt)->isPast();
    }

    private function bundleExpiresAt(OfflineCbtBundle $bundle): ?Carbon
    {
        $expiresAt = $bundle->payload['expires_at'] ?? null;

        return $expiresAt ? Carbon::parse($expiresAt) : null;
    }

    private function bundleIsExpired(OfflineCbtBundle $bundle): bool
    {
        $expiresAt = $this->bundleExpiresAt($bundle);

        return $expiresAt ? $expiresAt->isPast() : false;
    }

    private function examSummary(array $exam, int $studentId, int $bundleId): array
    {
        $examId = (int) ($exam['id'] ?? 0);
        $cloudResetStudentIds = array_map('intval', $exam['reset_student_ids'] ?? []);

        // If candidate was reset in cloud, cancel any local submitted attempt so retake is unblocked
        if (in_array($studentId, $cloudResetStudentIds, true)) {
            OfflineCbtAttempt::query()
                ->where('exam_id', $examId)
                ->where('student_id', $studentId)
                ->where('status', 'submitted')
                ->get()
                ->each(function (OfflineCbtAttempt $att) {
                    $meta = is_array($att->metadata) ? $att->metadata : [];
                    $meta['reset'] = [
                        'reset_at' => now()->toIso8601String(),
                        'reset_by' => 'Cloud Portal Sync',
                        'reason' => 'Synchronized attempt reset from SchoolProfit Cloud.',
                    ];
                    $att->update(['status' => 'cancelled', 'metadata' => $meta]);
                });
        }

        $localInProgressAttempt = OfflineCbtAttempt::query()
            ->where('exam_id', $examId)
            ->where('student_id', $studentId)
            ->where('status', 'in_progress')
            ->orderByDesc('id')
            ->first();
        $hasRecoveryWindow = $this->hasActiveOfflineRecoveryWindow($examId, $studentId, $localInProgressAttempt);

        $cloudSubmittedStudentIds = array_map('intval', $exam['submitted_student_ids'] ?? []);
        $submittedInCloud = ! $hasRecoveryWindow && in_array($studentId, $cloudSubmittedStudentIds, true);
        $localSubmittedAttempt = OfflineCbtAttempt::query()
            ->where('exam_id', $examId)
            ->where('student_id', $studentId)
            ->whereIn('status', ['submitted', 'auto_submitted'])
            ->orderByDesc('id')
            ->first();
        $submittedLocally = (bool) $localSubmittedAttempt;
        $submitted = $submittedInCloud || $submittedLocally;
        $objectiveResult = null;
        if ($localSubmittedAttempt) {
            $bundle = $this->activeBundle();
            $studentObj = $bundle
                ? collect($bundle->payload['students'] ?? [])->first(fn ($item) => (int) ($item['id'] ?? 0) === $studentId)
                : null;
            $objectiveResult = $this->buildOfflineObjectiveResultPayload($localSubmittedAttempt, $exam, $studentObj);
        }

        $isOpen = $hasRecoveryWindow ? true : $this->examIsOpen($exam);
        $isExpired = $hasRecoveryWindow ? false : $this->examIsExpired($exam);

        return [
            'id' => (int) ($exam['id'] ?? 0),
            'title' => $exam['title'] ?? 'Offline CBT Exam',
            'exam_code' => $exam['exam_code'] ?? null,
            'duration_minutes' => (int) ($exam['duration_minutes'] ?? 60),
            'calculator_enabled' => (bool) ($exam['calculator_enabled'] ?? false),
            'questions_count' => count($exam['questions'] ?? []),
            'subject' => $exam['subject'] ?? null,
            'class' => $exam['class'] ?? null,
            'term' => is_array($exam['term'] ?? null) ? ($exam['term']['name'] ?? null) : ($exam['term'] ?? null),
            'academic_session' => is_array($exam['academic_session'] ?? null) ? ($exam['academic_session']['name'] ?? null) : ($exam['academic_session'] ?? null),
            'schedules' => $exam['schedules'] ?? [],
            'is_open' => $isOpen,
            'is_upcoming' => $hasRecoveryWindow ? false : $this->examIsUpcoming($exam),
            'is_expired' => $isExpired,
            'schedule_summary' => $this->scheduleSummary($exam),
            'submitted' => $submitted,
            'objective_result' => $objectiveResult,
        ];
    }

    private function examPaperPayload(array $exam): array
    {
        $allQuestions = collect($exam['questions'] ?? [])
            ->sortBy(fn ($question) => sprintf('%08d_%08d', (int) ($question['sort_order'] ?? 0), (int) ($question['id'] ?? 0)))
            ->values();

        $objectiveQuestions = $allQuestions
            ->filter(fn ($q) => ($q['question_type'] ?? 'single_choice') !== 'theory')
            ->map(function ($q) {
                unset($q['correct_answer'], $q['explanation']);
                $q['options'] = collect($q['options'] ?? [])
                    ->map(function ($opt) {
                        unset($opt['is_correct']);
                        return $opt;
                    })
                    ->values()
                    ->all();
                return $q;
            })
            ->values()
            ->all();

        if ($exam['shuffle_questions'] ?? false) {
            $objectiveQuestions = collect($objectiveQuestions)->shuffle()->values()->all();
        }

        // Theory questions are NEVER shuffled under any condition. Sequence is strictly preserved.
        $theoryQuestions = $allQuestions
            ->filter(fn ($q) => ($q['question_type'] ?? '') === 'theory')
            ->sortBy(fn ($q) => sprintf('%08d_%08d', (int) ($q['sort_order'] ?? 0), (int) ($q['id'] ?? 0)))
            ->values()
            ->map(fn ($q, int $idx) => [
                'id' => (int) ($q['id'] ?? 0),
                'number' => $idx + 1,
                'question_type' => 'theory',
                'question_text' => $q['question_text'] ?? '',
                'instructions' => $q['instructions'] ?? null,
                'marks' => (float) ($q['marks'] ?? 0),
                'diagram_url' => $q['diagram_url'] ?? null,
                'sort_order' => (int) ($q['sort_order'] ?? 0),
                'sub_questions' => $q['sub_questions'] ?? ($q['metadata']['sub_questions'] ?? []),
            ])
            ->all();

        $includeTheory = (bool) (($exam['include_theory'] ?? true) && count($theoryQuestions) > 0);

        return [
            'id' => (int) ($exam['id'] ?? 0),
            'title' => $exam['title'] ?? 'Offline CBT Exam',
            'exam_code' => $exam['exam_code'] ?? null,
            'duration_minutes' => (int) ($exam['duration_minutes'] ?? 60),
            'shuffle_options' => (bool) ($exam['shuffle_options'] ?? false),
            'calculator_enabled' => (bool) ($exam['calculator_enabled'] ?? false),
            'general_instructions' => $exam['general_instructions'] ?? null,
            'include_theory' => $includeTheory,
            'theory_instructions' => $exam['theory_instructions'] ?? null,
            'theory_section' => [
                'enabled' => $includeTheory,
                'instructions' => $exam['theory_instructions'] ?? null,
                'total_marks' => (float) collect($theoryQuestions)->sum('marks'),
                'questions' => $includeTheory ? $theoryQuestions : [],
            ],
            'subject' => $exam['subject'] ?? null,
            'class' => $exam['class'] ?? null,
            'question_groups' => $exam['question_groups'] ?? [],
            'questions' => $objectiveQuestions,
        ];
    }

    private function studentFromBundle(OfflineCbtBundle $bundle, int $studentId): array
    {
        $student = collect($bundle->payload['students'] ?? [])
            ->first(fn ($item) => (int) ($item['id'] ?? 0) === $studentId);
        abort_unless($student, 404, 'Student was not found on this local CBT server.');

        return $student;
    }

    private function examFromBundle(OfflineCbtBundle $bundle, int $examId): array
    {
        $exam = collect($bundle->payload['exams'] ?? [])
            ->first(fn ($item) => (int) ($item['id'] ?? 0) === $examId);
        abort_unless($exam, 404, 'Exam was not found on this local CBT server.');

        return $exam;
    }

    private function attemptByUuid(string $uuid): OfflineCbtAttempt
    {
        return OfflineCbtAttempt::query()->where('offline_attempt_uuid', $uuid)->firstOrFail();
    }

    private function attemptPayload(OfflineCbtAttempt $attempt): array
    {
        $durationMinutes = 60;
        $bundle = $this->activeBundle();
        if ($bundle) {
            $exam = collect($bundle->payload['exams'] ?? [])->first(fn ($item) => (int) ($item['id'] ?? 0) === (int) $attempt->exam_id);
            if ($exam && !empty($exam['duration_minutes'])) {
                $durationMinutes = (int) $exam['duration_minutes'];
            }
        }

        $meta = is_array($attempt->metadata) ? $attempt->metadata : [];
        $remainingSeconds = $durationMinutes * 60;
        if (! empty($meta['custom_expires_at'])) {
            try {
                $remainingSeconds = max(0, (int) now()->diffInSeconds(Carbon::parse($meta['custom_expires_at']), false));
            } catch (\Throwable $e) {
                $remainingSeconds = $durationMinutes * 60;
            }
        } elseif ($attempt->started_at) {
            $elapsed = (int) $attempt->started_at->diffInSeconds(now());
            $remainingSeconds = max(0, ($durationMinutes * 60) - $elapsed);
        }

        return [
            'id' => $attempt->id,
            'offline_attempt_uuid' => $attempt->offline_attempt_uuid,
            'session_lock_token' => $meta['session_lock_token'] ?? null,
            'status' => $attempt->status,
            'answers' => $attempt->answers ?: [],
            'started_at' => optional($attempt->started_at)->toIso8601String(),
            'submitted_at' => optional($attempt->submitted_at)->toIso8601String(),
            'expires_at' => $meta['custom_expires_at'] ?? ($attempt->started_at ? $attempt->started_at->copy()->addMinutes($durationMinutes)->toIso8601String() : null),
            'duration_minutes' => $durationMinutes,
            'remaining_seconds' => $remainingSeconds,
            'server_time' => now()->toIso8601String(),
        ];
    }

    public function listAttempts(Request $request): JsonResponse
    {
        $this->ensureEnabled();

        $bundle = $this->activeBundle();
        $limit = min(10000, max(10, (int) $request->input('limit', 5000)));
        $examIdFilter = (int) $request->input('exam_id', 0);
        $includeDetails = $request->boolean('include_details', false);

        $examsById = [];
        $studentsById = [];
        if ($bundle && is_array($bundle->payload)) {
            foreach ($bundle->payload['exams'] ?? [] as $item) {
                if (isset($item['id'])) {
                    $examsById[(int) $item['id']] = $item;
                }
            }
            foreach ($bundle->payload['students'] ?? [] as $item) {
                if (isset($item['id'])) {
                    $studentsById[(int) $item['id']] = $item;
                }
            }
        }

        // Build full attempted-pair index across ALL stored attempts for this school
        // so rows past any display limit are never misclassified as "Not Started".
        $attemptedPairs = [];
        OfflineCbtAttempt::query()
            ->when($bundle?->school_id, fn ($q) => $q->where('school_id', $bundle->school_id))
            ->when($examIdFilter > 0, fn ($q) => $q->where('exam_id', $examIdFilter))
            ->select(['exam_id', 'student_id'])
            ->distinct()
            ->get()
            ->each(function ($pair) use (&$attemptedPairs) {
                $attemptedPairs[$pair->exam_id . '_' . $pair->student_id] = true;
            });

        $dbAttempts = OfflineCbtAttempt::query()
            ->when($bundle?->school_id, fn ($q) => $q->where('school_id', $bundle->school_id))
            ->when($examIdFilter > 0, fn ($q) => $q->where('exam_id', $examIdFilter))
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        $now = now();

        $mappedAttempts = $dbAttempts->map(function (OfflineCbtAttempt $attempt) use ($examsById, $studentsById, &$attemptedPairs, $includeDetails, $now) {
            $attemptedPairs[$attempt->exam_id . '_' . $attempt->student_id] = true;

            $exam = $examsById[(int) $attempt->exam_id] ?? null;
            $student = $studentsById[(int) $attempt->student_id] ?? null;

            $answeredCount = 0;
            foreach (($attempt->answers ?? []) as $a) {
                if (!empty($a['selected_option_ids']) || trim((string)($a['answer_text'] ?? '')) !== '') {
                    $answeredCount++;
                }
            }

            $meta = is_array($attempt->metadata) ? $attempt->metadata : [];
            $events = is_array($meta['events'] ?? null) ? $meta['events'] : [];
            $hasCrashErrors = false;
            foreach ($events as $e) {
                $sev = $e['severity'] ?? '';
                $evtType = strtolower((string) ($e['event_type'] ?? ''));
                if (in_array($sev, ['high', 'critical'], true) || str_contains($evtType, 'error') || str_contains($evtType, 'crash')) {
                    $hasCrashErrors = true;
                    break;
                }
            }

            // Technical fault suspected: accidental premature submission with 0 answers or crash events logged
            $technicalFaultSuspected = ($attempt->status === 'submitted' && $answeredCount === 0) || ($attempt->status === 'submitted' && $hasCrashErrors);

            $candidateName = trim(($student['name'] ?? '') ?: trim(($student['firstname'] ?? '') . ' ' . ($student['surname'] ?? '')));
            if ($candidateName === '') {
                $candidateName = $attempt->student_reg_no ? "Candidate ({$attempt->student_reg_no})" : "Candidate #{$attempt->student_id}";
            }

            $subjectName = is_array($exam['subject'] ?? null)
                ? ($exam['subject']['name'] ?? ($exam['title'] ?? 'N/A'))
                : ($exam['subject'] ?? ($exam['title'] ?? 'N/A'));

            $statusKey = $attempt->status;
            $statusLabel = 'In Progress';
            if ($statusKey === 'submitted') {
                $statusLabel = 'Submitted';
            } elseif ($statusKey === 'cancelled') {
                $statusKey = 'exceptionally_reset';
                $statusLabel = 'Exceptionally Reset';
            } elseif ($statusKey === 'in_progress') {
                $statusLabel = 'In Progress';
            }

            $showScore = in_array($statusKey, ['submitted', 'auto_submitted', 'exceptionally_reset'], true);
            $scoreVal = null;
            $totalMarksVal = null;
            $objectiveQuestionsCount = null;
            $correctCount = null;
            $percentage = null;
            $hasTheory = !empty($exam['include_theory']);

            if ($showScore) {
                $objResult = $this->buildOfflineObjectiveResultPayload($attempt, $exam ?? [], $student);
                $scoreVal = $objResult['objective_score'];
                $totalMarksVal = $objResult['objective_total_marks'] > 0 ? $objResult['objective_total_marks'] : null;
                $objectiveQuestionsCount = $objResult['objective_questions_count'];
                $correctCount = $objResult['correct_count'];
                $percentage = $totalMarksVal ? $objResult['percentage'] : null;
                $hasTheory = $objResult['has_theory'];
            }

            $started = $attempt->started_at;
            $ended = $attempt->submitted_at ?? $now;
            $durationSec = $started ? (int) $started->diffInSeconds($ended) : 0;

            return [
                'id' => $attempt->id,
                'offline_attempt_uuid' => $attempt->offline_attempt_uuid,
                'exam_id' => $attempt->exam_id,
                'exam_title' => $exam['title'] ?? ('Exam #' . $attempt->exam_id),
                'subject' => $subjectName,
                'student_id' => $attempt->student_id,
                'student_name' => $candidateName,
                'student_reg_no' => $attempt->student_reg_no ?: ($student['reg_no'] ?? null),
                'class_name' => $student['class'] ?? ($exam['class']['name'] ?? ($exam['class'] ?? null)),
                'status' => $statusKey,
                'raw_status' => $attempt->status,
                'status_label' => $statusLabel,
                'score' => $scoreVal,
                'total_marks' => $totalMarksVal,
                'objective_score' => $scoreVal,
                'objective_total_marks' => $totalMarksVal,
                'objective_questions_count' => $objectiveQuestionsCount,
                'correct_count' => $correctCount,
                'percentage' => $percentage,
                'has_theory' => $hasTheory,
                'started_at' => optional($attempt->started_at)->toIso8601String(),
                'submitted_at' => optional($attempt->submitted_at)->toIso8601String(),
                'duration_seconds' => $durationSec,
                'duration_formatted' => sprintf('%02d:%02d', floor($durationSec / 60), $durationSec % 60),
                'answered_count' => $answeredCount,
                'total_questions' => count($exam['questions'] ?? []),
                'device_name' => $attempt->device_name,
                'ip_address' => $attempt->ip_address,
                'technical_fault_suspected' => $technicalFaultSuspected,
                'device_transfer_authorized' => !empty($meta['device_transfer_authorized']),
                'metadata' => $includeDetails ? $meta : null,
                'events' => $includeDetails ? $events : [],
                'technical_recovery' => $meta['technical_recovery'] ?? null,
            ];
        });

        // Unstarted (and Cloud-synced) candidates from active bundle using O(1) lookup maps
        $unstartedCandidates = [];
        foreach ($examsById as $eId => $bExam) {
            if ($examIdFilter > 0 && (int) $eId !== $examIdFilter) {
                continue;
            }
            $subjName = is_array($bExam['subject'] ?? null)
                ? ($bExam['subject']['name'] ?? ($bExam['title'] ?? 'N/A'))
                : ($bExam['subject'] ?? ($bExam['title'] ?? 'N/A'));
            $classNameFallback = is_array($bExam['class'] ?? null)
                ? ($bExam['class']['name'] ?? null)
                : ($bExam['class'] ?? null);
            $qCount = count($bExam['questions'] ?? []);
            $examTitle = $bExam['title'] ?? 'Exam';
            $cloudSubmittedSet = array_flip(array_map('intval', $bExam['submitted_student_ids'] ?? []));
            $cloudResetSet = array_flip(array_map('intval', $bExam['reset_student_ids'] ?? []));

            foreach ($bExam['eligible_student_ids'] ?? [] as $sId) {
                $sId = (int) $sId;
                if (!isset($attemptedPairs[$eId . '_' . $sId])) {
                    $studentObj = $studentsById[$sId] ?? null;
                    $candName = trim(($studentObj['name'] ?? '') ?: trim(($studentObj['firstname'] ?? '') . ' ' . ($studentObj['surname'] ?? '')));
                    if ($candName === '') {
                        $candName = !empty($studentObj['reg_no']) ? "Candidate ({$studentObj['reg_no']})" : "Candidate #{$sId}";
                    }
                    $isSubmittedInCloud = isset($cloudSubmittedSet[$sId]) && !isset($cloudResetSet[$sId]);
                    $unstartedCandidates[] = [
                        'id' => null,
                        'offline_attempt_uuid' => ($isSubmittedInCloud ? 'cloud_submitted_' : 'unstarted_') . $eId . '_' . $sId,
                        'exam_id' => $eId,
                        'exam_title' => $examTitle,
                        'subject' => $subjName,
                        'student_id' => $sId,
                        'student_name' => $candName,
                        'student_reg_no' => $studentObj['reg_no'] ?? null,
                        'class_name' => $studentObj['class'] ?? $classNameFallback,
                        'status' => $isSubmittedInCloud ? 'submitted' : 'not_started',
                        'raw_status' => $isSubmittedInCloud ? 'submitted' : 'not_started',
                        'status_label' => $isSubmittedInCloud ? 'Submitted (Cloud)' : 'Not Started',
                        'score' => null,
                        'total_marks' => null,
                        'objective_score' => null,
                        'objective_total_marks' => null,
                        'started_at' => null,
                        'submitted_at' => null,
                        'duration_seconds' => 0,
                        'duration_formatted' => '—',
                        'answered_count' => 0,
                        'total_questions' => $qCount,
                        'device_name' => null,
                        'ip_address' => null,
                        'technical_fault_suspected' => false,
                        'device_transfer_authorized' => false,
                        'metadata' => null,
                        'events' => [],
                        'technical_recovery' => null,
                    ];
                }
            }
        }

        $allRows = $mappedAttempts->concat($unstartedCandidates)->values();

        return response()->json([
            'attempts' => $allRows,
        ]);
    }

    /**
     * Inspect attempt state and evidence for technical fault review
     */
    public function inspectFault(string $uuid): JsonResponse
    {
        $this->ensureEnabled();
        $attempt = $this->attemptByUuid($uuid);
        $bundle = $this->activeBundle();
        $exam = $bundle ? collect($bundle->payload['exams'] ?? [])->firstWhere('id', (int) $attempt->exam_id) : null;
        $student = $bundle ? collect($bundle->payload['students'] ?? [])->firstWhere('id', (int) $attempt->student_id) : null;

        $answeredCount = collect($attempt->answers ?? [])
            ->filter(fn ($a) => !empty($a['selected_option_ids']) || trim((string)($a['answer_text'] ?? '')) !== '')
            ->count();

        $started = $attempt->started_at;
        $ended = $attempt->submitted_at ?? now();
        $durationSeconds = $started ? (int) $started->diffInSeconds($ended) : 0;

        $meta = is_array($attempt->metadata) ? $attempt->metadata : [];
        $events = $meta['events'] ?? [];

        $errorEvents = collect($events)->filter(fn ($e) =>
            str_contains(strtolower($e['event_type'] ?? ''), 'crash') ||
            str_contains(strtolower($e['event_type'] ?? ''), 'system_error') ||
            str_contains(strtolower($e['event_type'] ?? ''), 'runtime_error') ||
            str_contains(strtolower($e['event_type'] ?? ''), 'hardware_fault')
        )->values()->all();

        $candidateName = trim($student['name'] ?? trim(($student['firstname'] ?? '') . ' ' . ($student['surname'] ?? '')));
        if ($candidateName === '') {
            $candidateName = $attempt->student_reg_no ? "Candidate ({$attempt->student_reg_no})" : "Candidate #{$attempt->student_id}";
        }

        $isZeroAnswers = ($answeredCount === 0);
        $isShortDuration = ($durationSeconds < 180);
        $hasErrors = !empty($errorEvents);

        $verified = false;
        $verdictMessage = '';

        if ($isZeroAnswers) {
            $verified = true;
            $verdictMessage = 'Verified Technical Fault: Candidate recorded 0 answered questions before the examination session terminated. Verified accidental submission/dropout.';
        } elseif ($hasErrors && $isShortDuration) {
            $verified = true;
            $verdictMessage = 'Verified Technical Fault: System error logged and session terminated abnormally early (' . round($durationSeconds / 60, 1) . ' mins).';
        } else {
            $verified = false;
            $verdictMessage = "Technical Fault NOT Verified: Attempt indicates normal examination participation with {$answeredCount} answered question(s) (Duration: " . round($durationSeconds / 60, 1) . " mins). Under the strict one-attempt policy, examination resets are strictly prohibited.";
        }

        $scoreVal = $attempt->score !== null ? (float) $attempt->score : ($meta['score'] ?? null);
        $totalMarksVal = $attempt->total_marks !== null ? (float) $attempt->total_marks : ($meta['total_marks'] ?? null);

        return response()->json([
            'attempt_uuid' => $attempt->offline_attempt_uuid,
            'student_id' => $attempt->student_id,
            'student_name' => $candidateName,
            'student_reg_no' => $attempt->student_reg_no ?: ($student['reg_no'] ?? null),
            'exam_id' => $attempt->exam_id,
            'exam_title' => $exam['title'] ?? ('Exam #' . $attempt->exam_id),
            'subject' => $exam['subject']['name'] ?? ($exam['subject'] ?? ($exam['title'] ?? 'N/A')),
            'status' => $attempt->status,
            'score' => $scoreVal,
            'total_marks' => $totalMarksVal,
            'answered_count' => $answeredCount,
            'total_questions' => count($exam['questions'] ?? []),
            'duration_seconds' => $durationSeconds,
            'duration_formatted' => sprintf('%02d:%02d', floor($durationSeconds / 60), $durationSeconds % 60),
            'device_name' => $attempt->device_name,
            'ip_address' => $attempt->ip_address,
            'events' => $events,
            'error_events' => $errorEvents,
            'verified' => $verified,
            'verdict_message' => $verdictMessage,
        ]);
    }

    private function recovery(): CbtSessionRecoveryService
    {
        return app(CbtSessionRecoveryService::class);
    }

    private function enforceOfflineDeviceLock(Request $request, OfflineCbtAttempt $attempt, bool $refreshActivity = true): ?JsonResponse
    {
        $incomingLockToken = $request->input('session_lock_token') ?: $request->header('X-CBT-Session-Lock');
        $meta = is_array($attempt->metadata) ? $attempt->metadata : [];
        $activeLockToken = $meta['session_lock_token'] ?? null;

        if ($activeLockToken && (! $incomingLockToken || ! hash_equals((string) $activeLockToken, (string) $incomingLockToken))) {
            return response()->json([
                'status' => 'error',
                'rejection' => [
                    'reason' => 'multiple_device_access',
                    'title' => 'Active Session on Another Device',
                    'message' => 'This examination session is active on another computer or was transferred after inactivity.',
                ],
                'message' => 'This account already has an active examination session on another device.',
            ], 403);
        }

        if ($refreshActivity) {
            $meta['last_device_activity_at'] = now()->toIso8601String();
            $attempt->update(['metadata' => $meta]);
        }

        return null;
    }

    private function hasActiveOfflineRecoveryWindow(int $examId, int $studentId, ?OfflineCbtAttempt $inProgressAttempt = null): bool
    {
        if ($inProgressAttempt) {
            $meta = is_array($inProgressAttempt->metadata) ? $inProgressAttempt->metadata : [];
            if (! empty($meta['reopened_history'])) {
                if (empty($meta['custom_expires_at'])) {
                    return true;
                }
                try {
                    if (Carbon::parse($meta['custom_expires_at'])->isFuture()) {
                        return true;
                    }
                } catch (\Throwable $e) {
                    return true;
                }
            }
        }

        $latestCancelled = OfflineCbtAttempt::query()
            ->where('exam_id', $examId)
            ->where('student_id', $studentId)
            ->where('status', 'cancelled')
            ->orderByDesc('id')
            ->first(['metadata']);

        $freshUntil = $latestCancelled?->metadata['fresh_retake_window_until'] ?? null;
        if (! empty($freshUntil)) {
            try {
                return Carbon::parse($freshUntil)->isFuture();
            } catch (\Throwable $e) {
                return false;
            }
        }

        return false;
    }

    private function applyOfflineRecovery(OfflineCbtAttempt $attempt, array $options): OfflineCbtAttempt
    {
        $mode = $options['mode'] ?? 'reopen_continue';
        $timeMode = $options['time_mode'] ?? 'remaining';
        $adminName = trim((string) ($options['admin_name'] ?? 'Offline CBT Administrator')) ?: 'Offline CBT Administrator';
        $reason = trim((string) ($options['reason'] ?? 'Outage / technical interruption recovery.')) ?: 'Outage / technical interruption recovery.';

        $answeredCount = collect($attempt->answers ?? [])
            ->filter(fn ($a) => ! empty($a['selected_option_ids']) || trim((string) ($a['answer_text'] ?? '')) !== '')
            ->count();

        $meta = is_array($attempt->metadata) ? $attempt->metadata : [];
        $meta['events'] = $meta['events'] ?? [];

        if ($mode === 'reset_fresh') {
            $meta['technical_recovery'] = [
                'authorized_at' => now()->toIso8601String(),
                'authorized_by' => $adminName,
                'mode' => 'reset_fresh',
                'reason' => $reason,
                'original_score' => $attempt->score ?? ($meta['score'] ?? null),
                'original_status' => $attempt->status,
                'original_submitted_at' => optional($attempt->submitted_at)->toIso8601String(),
                'answered_count' => $answeredCount,
            ];
            $meta['fresh_retake_window_until'] = now()->addHours(12)->toIso8601String();
            $meta['events'][] = [
                'event_type' => 'fresh_reset_authorized_by_admin',
                'severity' => 'high',
                'metadata' => ['authorized_by' => $adminName, 'reason' => $reason, 'answered_count' => $answeredCount],
                'occurred_at' => now()->toIso8601String(),
            ];
            unset($meta['session_lock_token'], $meta['owner_session_token'], $meta['last_device_activity_at']);

            $attempt->update([
                'status' => 'cancelled',
                'metadata' => $meta,
            ]);

            $this->recovery()->releaseStudentSessions((int) $attempt->student_id, (int) $attempt->school_id, 'offline_attempt_reset_fresh', $adminName);

            return $attempt->fresh();
        }

        abort_unless(
            in_array($attempt->status, ['submitted', 'auto_submitted', 'in_progress'], true),
            422,
            'Only submitted or in-progress attempts can be reopened.'
        );

        $durationMinutes = 60;
        $bundle = $this->activeBundle();
        if ($bundle) {
            $exam = collect($bundle->payload['exams'] ?? [])->first(fn ($item) => (int) ($item['id'] ?? 0) === (int) $attempt->exam_id);
            if ($exam && ! empty($exam['duration_minutes'])) {
                $durationMinutes = (int) $exam['duration_minutes'];
            }
        }

        $grantedSeconds = $this->recovery()->calculateReopenDurationSeconds(
            $durationMinutes,
            $attempt->started_at,
            $attempt->submitted_at,
            null,
            $timeMode,
            isset($options['extra_minutes']) ? (int) $options['extra_minutes'] : null,
            isset($options['custom_minutes']) ? (int) $options['custom_minutes'] : null,
            $meta
        );

        $newExpiresAt = now()->addSeconds($grantedSeconds);
        $history = is_array($meta['reopened_history'] ?? null) ? $meta['reopened_history'] : [];
        $history[] = [
            'reopened_at' => now()->toIso8601String(),
            'reopened_by' => $adminName,
            'time_mode' => $timeMode,
            'granted_seconds' => $grantedSeconds,
            'previous_status' => $attempt->status,
            'previous_score' => $attempt->score ?? ($meta['score'] ?? null),
            'answered_count' => $answeredCount,
            'reason' => $reason,
        ];
        $meta['reopened_history'] = $history;
        $meta['custom_expires_at'] = $newExpiresAt->toIso8601String();
        $meta['device_transfer_authorized'] = true;
        $meta['events'][] = [
            'event_type' => 'attempt_reopened_by_admin',
            'severity' => 'medium',
            'metadata' => end($history),
            'occurred_at' => now()->toIso8601String(),
        ];
        unset($meta['session_lock_token'], $meta['owner_session_token'], $meta['last_device_activity_at']);

        $updateData = [
            'status' => 'in_progress',
            'submitted_at' => null,
            'metadata' => $meta,
        ];
        if (Schema::hasColumn('offline_cbt_attempts', 'is_synced')) {
            $updateData['is_synced'] = false;
        }
        if (Schema::hasColumn('offline_cbt_attempts', 'synced_at')) {
            $updateData['synced_at'] = null;
        }

        $attempt->update($updateData);
        $this->recovery()->releaseStudentSessions((int) $attempt->student_id, (int) $attempt->school_id, 'offline_attempt_reopened', $adminName);

        return $attempt->fresh();
    }

    /**
     * Reopen a submitted offline exam (keep answers) or perform an admin-approved fresh reset.
     */
    public function reopenAttempt(Request $request, string $uuid): JsonResponse
    {
        $this->ensureEnabled();
        $attempt = $this->attemptByUuid($uuid);

        $data = $request->validate([
            'mode' => ['nullable', Rule::in(['reopen_continue', 'reset_fresh'])],
            'time_mode' => ['nullable', Rule::in(['remaining', 'add_minutes', 'custom_minutes', 'full_duration'])],
            'extra_minutes' => ['nullable', 'integer', 'min:1', 'max:600'],
            'custom_minutes' => ['nullable', 'integer', 'min:1', 'max:600'],
            'reason' => ['nullable', 'string', 'min:3', 'max:500'],
            'admin_name' => ['nullable', 'string', 'max:120'],
        ]);

        $mode = $data['mode'] ?? 'reopen_continue';
        $updated = $this->applyOfflineRecovery($attempt, $data);

        return response()->json([
            'message' => $mode === 'reset_fresh'
                ? 'Fresh reset completed. Original attempt is preserved in audit logs and the student may start from 0.'
                : 'Exam reopened for candidate with existing answers preserved.',
            'attempt' => $this->attemptPayload($updated),
        ]);
    }

    /**
     * Bulk reopen or reset submitted offline attempts after a power/network outage.
     */
    public function bulkReopenAttempts(Request $request): JsonResponse
    {
        $this->ensureEnabled();
        $bundle = $this->activeBundle();

        $data = $request->validate([
            'exam_id' => ['nullable', 'integer'],
            'attempt_uuids' => ['nullable', 'array'],
            'attempt_uuids.*' => ['string'],
            'mode' => ['nullable', Rule::in(['reopen_continue', 'reset_fresh'])],
            'time_mode' => ['nullable', Rule::in(['remaining', 'add_minutes', 'custom_minutes', 'full_duration'])],
            'extra_minutes' => ['nullable', 'integer', 'min:1', 'max:600'],
            'custom_minutes' => ['nullable', 'integer', 'min:1', 'max:600'],
            'reason' => ['nullable', 'string', 'min:3', 'max:500'],
            'admin_name' => ['nullable', 'string', 'max:120'],
        ]);

        $query = OfflineCbtAttempt::query()
            ->when($bundle?->school_id, fn ($q) => $q->where('school_id', $bundle->school_id))
            ->whereIn('status', ['submitted', 'auto_submitted']);

        if (! empty($data['exam_id'])) {
            $query->where('exam_id', (int) $data['exam_id']);
        }
        if (! empty($data['attempt_uuids'])) {
            $query->whereIn('offline_attempt_uuid', $data['attempt_uuids']);
        }

        $targets = $query->get();
        abort_if($targets->isEmpty(), 422, 'No submitted attempts matched to reopen.');

        DB::transaction(function () use ($targets, $data) {
            foreach ($targets as $att) {
                $this->applyOfflineRecovery($att, $data);
            }
        });

        $mode = $data['mode'] ?? 'reopen_continue';

        return response()->json([
            'message' => $mode === 'reset_fresh'
                ? ('Fresh reset completed for ' . $targets->count() . ' candidate(s).')
                : ('Reopened exam (with saved answers preserved) for ' . $targets->count() . ' candidate(s).'),
            'reopened_count' => $targets->count(),
        ]);
    }

    /**
     * Authorize exceptional technical-fault recovery
     */
    public function authorizeTechnicalRecovery(Request $request, string $uuid): JsonResponse
    {
        $this->ensureEnabled();
        $attempt = $this->attemptByUuid($uuid);

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'admin_name' => ['nullable', 'string', 'max:120'],
        ]);

        $updated = $this->applyOfflineRecovery($attempt, [
            'mode' => 'reset_fresh',
            'reason' => $data['reason'],
            'admin_name' => $data['admin_name'] ?? 'Offline CBT Administrator',
        ]);

        return response()->json([
            'message' => 'Fresh reset authorized. Original attempt preserved in audit logs. The candidate may now retake the examination.',
            'attempt' => $this->attemptPayload($updated),
        ]);
    }

    /**
     * Authorize device transfer for an in-progress attempt and release any active login session lock.
     */
    public function authorizeDeviceTransfer(Request $request, string $uuid): JsonResponse
    {
        $this->ensureEnabled();
        $attempt = $this->attemptByUuid($uuid);
        abort_unless($attempt->status === 'in_progress', 422, 'Device transfer can only be authorized for in-progress examination sessions.');

        $adminName = trim((string) $request->input('admin_name', 'Offline CBT Administrator')) ?: 'Offline CBT Administrator';
        $meta = is_array($attempt->metadata) ? $attempt->metadata : [];
        $meta['device_transfer_authorized'] = true;
        $meta['device_transfer_authorized_at'] = now()->toIso8601String();
        unset($meta['last_device_activity_at'], $meta['owner_session_token']);
        $meta['events'] = $meta['events'] ?? [];
        $meta['events'][] = [
            'event_type' => 'device_transfer_authorized_by_admin',
            'severity' => 'medium',
            'metadata' => [
                'authorized_at' => now()->toIso8601String(),
                'authorized_by' => $adminName,
            ],
            'occurred_at' => now()->toIso8601String(),
        ];

        $attempt->update(['metadata' => $meta]);
        $this->recovery()->releaseStudentSessions((int) $attempt->student_id, (int) $attempt->school_id, 'device_transfer_authorized', $adminName);

        return response()->json([
            'message' => 'Device lock released. The candidate can now log in on a new computer immediately.',
        ]);
    }

    public function resetAttempt(Request $request, string $uuid): JsonResponse
    {
        return $this->authorizeTechnicalRecovery($request, $uuid);
    }

    public function resetStudentExam(Request $request, int $examId, int $studentId): JsonResponse
    {
        $this->ensureEnabled();

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'admin_name' => ['nullable', 'string', 'max:120'],
        ]);

        $attempts = OfflineCbtAttempt::query()
            ->where('exam_id', $examId)
            ->where('student_id', $studentId)
            ->where('status', '!=', 'cancelled')
            ->get();

        foreach ($attempts as $attempt) {
            $this->applyOfflineRecovery($attempt, [
                'mode' => 'reset_fresh',
                'reason' => $data['reason'],
                'admin_name' => $data['admin_name'] ?? 'Offline CBT Administrator',
            ]);
        }

        return response()->json([
            'message' => 'Candidate exam attempt reset cleanly.',
            'count' => $attempts->count(),
        ]);
    }

    private function examIsOpen(array $exam): bool
    {
        $schedules = $exam['schedules'] ?? [];
        if (! is_array($schedules) || $schedules === []) {
            return true;
        }

        $tz = 'Africa/Lagos';
        $nowLocal = now($tz);

        return collect($schedules)->contains(function ($schedule) use ($nowLocal, $tz) {
            $rawDate = trim((string) ($schedule['exam_date'] ?? ''));
            if ($rawDate === '') {
                return false;
            }
            $examDate = substr($rawDate, 0, 10);
            $startsAt = $this->normalizeTime($schedule['starts_at'] ?? null, '00:00:00');
            $endsAt = $this->normalizeTime($schedule['ends_at'] ?? null, '23:59:59');

            try {
                $startDt = Carbon::parse("{$examDate} {$startsAt}", $tz);
                $endDt = Carbon::parse("{$examDate} {$endsAt}", $tz);

                return $nowLocal->greaterThanOrEqualTo($startDt) && $nowLocal->lessThanOrEqualTo($endDt);
            } catch (\Throwable $e) {
                return false;
            }
        });
    }

    private function normalizeTime(?string $value, string $fallback): string
    {
        $value = trim((string) ($value ?: $fallback));

        if (preg_match('/^\d{2}:\d{2}$/', $value) === 1) {
            return $value . ':00';
        }

        if (preg_match('/^\d{2}:\d{2}:\d{2}$/', $value) === 1) {
            return $value;
        }

        return $fallback;
    }

    private function examIsUpcoming(array $exam): bool
    {
        $schedules = $exam['schedules'] ?? [];
        if (! is_array($schedules) || $schedules === []) {
            return false;
        }

        if ($this->examIsOpen($exam)) {
            return false;
        }

        $tz = 'Africa/Lagos';
        $nowLocal = now($tz);

        return collect($schedules)->contains(function ($schedule) use ($nowLocal, $tz) {
            $rawDate = trim((string) ($schedule['exam_date'] ?? ''));
            if ($rawDate === '') {
                return false;
            }
            $examDate = substr($rawDate, 0, 10);
            $startsAt = $this->normalizeTime($schedule['starts_at'] ?? null, '00:00:00');

            try {
                $startDt = Carbon::parse("{$examDate} {$startsAt}", $tz);

                return $nowLocal->lessThan($startDt);
            } catch (\Throwable $e) {
                return false;
            }
        });
    }

    private function examIsExpired(array $exam): bool
    {
        $schedules = $exam['schedules'] ?? [];
        if (! is_array($schedules) || $schedules === []) {
            return false;
        }

        return ! $this->examIsOpen($exam) && ! $this->examIsUpcoming($exam);
    }

    private function scheduleSummary(array $exam): ?array
    {
        $schedules = $exam['schedules'] ?? [];
        if (! is_array($schedules) || $schedules === []) {
            return null;
        }

        $first = collect($schedules)->first();
        if (!$first) {
            return null;
        }

        $rawDate = trim((string) ($first['exam_date'] ?? ''));
        $examDate = substr($rawDate, 0, 10);

        return [
            'exam_date' => $examDate ?: null,
            'starts_at' => $first['starts_at'] ?? null,
            'ends_at' => $first['ends_at'] ?? null,
            'venue' => $first['venue'] ?? null,
            'timezone' => 'Africa/Lagos',
        ];
    }

    public function heartbeatStudent(Request $request): JsonResponse
    {
        $this->ensureEnabled();

        $data = $request->validate([
            'student_reg_no' => ['required', 'string'],
            'session_token' => ['nullable', 'string'],
        ]);

        $token = trim((string) ($request->header('X-Student-Session-Token') ?: ($data['session_token'] ?? null) ?: ''));
        if (empty($token) || !Schema::hasTable('cbt_student_sessions')) {
            return response()->json(['status' => 'ok']);
        }

        $session = CbtStudentSession::where('student_reg_no', trim($data['student_reg_no']))
            ->where('session_token', $token)
            ->where('is_active', true)
            ->first();

        if (!$session) {
            return response()->json([
                'status' => 'expired',
                'message' => 'Your student session has expired or was released. Please log in again.',
            ], 401);
        }

        $session->update([
            'last_activity_at' => now(),
            'ip_address' => $request->ip(),
        ]);

        OfflineCbtAttempt::where('student_id', $session->student_id)
            ->where('status', 'in_progress')
            ->get()
            ->each(function (OfflineCbtAttempt $att) use ($token) {
                $meta = is_array($att->metadata) ? $att->metadata : [];
                $ownerToken = (string) ($meta['owner_session_token'] ?? '');
                if ($ownerToken === '' || hash_equals($ownerToken, $token)) {
                    $meta['owner_session_token'] = $token;
                    $meta['last_device_activity_at'] = now()->toIso8601String();
                    $att->update(['metadata' => $meta]);
                }
            });

        return response()->json(['status' => 'ok', 'last_activity_at' => now()->toIso8601String()]);
    }

    public function logoutStudent(Request $request): JsonResponse
    {
        $this->ensureEnabled();

        $data = $request->validate([
            'student_reg_no' => ['required', 'string'],
            'session_token' => ['nullable', 'string'],
        ]);

        $token = trim((string) ($request->header('X-Student-Session-Token') ?: ($data['session_token'] ?? null) ?: ''));
        if (Schema::hasTable('cbt_student_sessions')) {
            $query = CbtStudentSession::where('student_reg_no', trim($data['student_reg_no']))
                ->where('is_active', true);
            if ($token !== '') {
                $query->where('session_token', $token);
            }
            $query->update([
                'is_active' => false,
                'released_at' => now(),
                'release_reason' => 'logged_out',
            ]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Logged out successfully. This computer has released the session.',
        ]);
    }

    public function releaseStudentSession(Request $request, int $studentId): JsonResponse
    {
        $this->ensureEnabled();

        $reason = $request->input('reason', 'admin_override');
        $adminIdentifier = $request->input('released_by', 'admin_console');

        $this->recovery()->releaseStudentSessions($studentId, null, $reason, $adminIdentifier);

        OfflineCbtAttempt::where('student_id', $studentId)
            ->where('status', 'in_progress')
            ->get()
            ->each(function (OfflineCbtAttempt $att) {
                $meta = is_array($att->metadata) ? $att->metadata : [];
                $meta['device_transfer_authorized'] = true;
                $meta['device_transfer_authorized_at'] = now()->toIso8601String();
                unset($meta['last_device_activity_at'], $meta['owner_session_token']);
                $att->update(['metadata' => $meta]);
            });

        return response()->json([
            'status' => 'success',
            'message' => 'Student session and exam device lock released successfully. The student may now log in on another computer.',
        ]);
    }

    public function releaseAllSessions(Request $request): JsonResponse
    {
        $this->ensureEnabled();
        $bundle = $this->activeBundle();
        $adminIdentifier = $request->input('released_by', 'admin_console');
        $releasedSessions = 0;

        if (Schema::hasTable('cbt_student_sessions')) {
            $releasedSessions = CbtStudentSession::where('is_active', true)
                ->when($bundle?->school_id, fn ($q) => $q->where('school_id', $bundle->school_id))
                ->update([
                    'is_active' => false,
                    'released_at' => now(),
                    'release_reason' => 'bulk_admin_release',
                    'released_by' => $adminIdentifier,
                ]);
        }

        $unlockedAttempts = 0;
        OfflineCbtAttempt::query()
            ->when($bundle?->school_id, fn ($q) => $q->where('school_id', $bundle->school_id))
            ->where('status', 'in_progress')
            ->get()
            ->each(function (OfflineCbtAttempt $att) use (&$unlockedAttempts) {
                $meta = is_array($att->metadata) ? $att->metadata : [];
                $meta['device_transfer_authorized'] = true;
                $meta['device_transfer_authorized_at'] = now()->toIso8601String();
                unset($meta['last_device_activity_at'], $meta['owner_session_token']);
                $att->update(['metadata' => $meta]);
                $unlockedAttempts++;
            });

        return response()->json([
            'status' => 'success',
            'released_sessions' => $releasedSessions,
            'unlocked_attempts' => $unlockedAttempts,
            'message' => "Released {$releasedSessions} login session(s) and unlocked {$unlockedAttempts} in-progress exam(s).",
        ]);
    }

    public function listActiveSessions(Request $request): JsonResponse
    {
        $this->ensureEnabled();

        if (!Schema::hasTable('cbt_student_sessions')) {
            return response()->json(['sessions' => []]);
        }

        $sessions = CbtStudentSession::where('is_active', true)
            ->orderByDesc('last_activity_at')
            ->limit(100)
            ->get();

        return response()->json(['sessions' => $sessions]);
    }

    public function refreshClearances(Request $request): JsonResponse
    {
        $this->ensureEnabled();

        $data = $request->validate([
            'cloud_url' => ['nullable', 'string'],
        ]);

        $bundle = $this->requireActiveBundle();
        $licenseKey = trim((string) ($bundle->license_key ?? ($bundle->payload['license']['license_key'] ?? '')));
        abort_unless($licenseKey !== '', 422, 'Active bundle is missing its license key.');

        $cloudUrl = rtrim(($data['cloud_url'] ?? null) ?: ($bundle->payload['cloud_sync_url'] ?? 'https://schoolprofit.ng'), '/');
        $response = Http::withoutVerifying()
            ->acceptJson()
            ->connectTimeout(4)
            ->timeout(15)
            ->post($cloudUrl . '/api/cbt/offline/direct-sync/clearances', [
                'license_key' => $licenseKey,
            ]);

        if ($response->failed()) {
            return response()->json([
                'message' => $response->json('message') ?: 'Failed to refresh student clearances from Cloud.',
            ], 422);
        }

        $freshStudents = collect($response->json('students') ?? [])->keyBy(fn ($s) => (int) ($s['id'] ?? 0));
        $freshExams = collect($response->json('exams') ?? [])->keyBy(fn ($e) => (int) ($e['id'] ?? 0));

        $payload = is_array($bundle->payload) ? $bundle->payload : [];
        $payload['students'] = collect($payload['students'] ?? [])
            ->filter(function ($st) use ($freshStudents) {
                $f = $freshStudents->get((int) ($st['id'] ?? 0));
                if ($f && isset($f['student_status']) && strtolower((string) $f['student_status']) !== 'active') {
                    return false;
                }
                return ! isset($st['student_status']) || strtolower((string) $st['student_status']) === 'active';
            })
            ->map(function ($st) use ($freshStudents) {
                $f = $freshStudents->get((int) ($st['id'] ?? 0));
                return $f ? array_merge($st, $f) : $st;
            })
            ->values()
            ->all();

        $payload['exams'] = collect($payload['exams'] ?? [])->map(function ($ex) use ($freshExams) {
            $f = $freshExams->get((int) ($ex['id'] ?? 0));
            if ($f && isset($f['eligible_student_ids'])) {
                $ex['eligible_student_ids'] = $f['eligible_student_ids'];
            }
            return $ex;
        })->values()->all();

        $bundle->update(['payload' => $payload]);

        return response()->json([
            'message' => 'Student fee clearances refreshed from Cloud successfully.',
            'checked_at' => $response->json('checked_at'),
            'students_count' => count($payload['students']),
        ]);
    }

    private function tryRefreshSingleStudentClearance(OfflineCbtBundle $bundle, array $student): ?array
    {
        $licenseKey = trim((string) ($bundle->license_key ?? ($bundle->payload['license']['license_key'] ?? '')));
        if ($licenseKey === '' || empty($student['reg_no']) || Cache::get('offline_cloud_clearance_down')) {
            return null;
        }

        $cloudUrl = rtrim((string) ($bundle->payload['cloud_sync_url'] ?? 'https://schoolprofit.ng'), '/');

        try {
            $response = Http::withoutVerifying()
                ->acceptJson()
                ->connectTimeout(1)
                ->timeout(2)
                ->post($cloudUrl . '/api/cbt/offline/direct-sync/clearances', [
                    'license_key' => $licenseKey,
                    'student_reg_no' => $student['reg_no'],
                ]);

            if ($response->failed()) {
                return null;
            }

            $fresh = $response->json('student');
            if (! is_array($fresh)) {
                return null;
            }

            $fresh['platform_fee_cleared'] = (bool) ($fresh['platform_fee_cleared'] ?? false);
            $fresh['school_fee_cleared'] = (bool) ($fresh['school_fee_cleared'] ?? false);
            if (! $fresh['school_fee_cleared'] || ! $fresh['platform_fee_cleared']) {
                return null;
            }

            $studentId = (int) ($student['id'] ?? 0);
            $updatedStudent = array_merge($student, $fresh);
            $studentClassId = (int) ($updatedStudent['class_id'] ?? 0);
            $studentSectionId = (int) ($updatedStudent['section_id'] ?? 0);
            $studentDeptId = (int) ($updatedStudent['department_id'] ?? 0);

            $payload = is_array($bundle->payload) ? $bundle->payload : [];
            $payload['students'] = collect($payload['students'] ?? [])->map(
                fn ($row) => (int) ($row['id'] ?? 0) === $studentId ? $updatedStudent : $row
            )->values()->all();

            $payload['exams'] = collect($payload['exams'] ?? [])->map(function ($ex) use ($studentId, $studentClassId, $studentSectionId, $studentDeptId) {
                $examClassId = (int) ($ex['class_id'] ?? ($ex['class']['id'] ?? 0));
                $examSectionId = (int) ($ex['section_id'] ?? ($ex['section']['id'] ?? 0));
                $examClassSectionId = (int) ($ex['class']['section_id'] ?? 0);
                $examDeptId = (int) ($ex['department_id'] ?? ($ex['department']['id'] ?? 0));

                $classMatch = $studentClassId > 0 && $examClassId === $studentClassId;
                $secMatch = $examSectionId <= 0 || $examSectionId === $studentSectionId || ($examClassSectionId > 0 && $examClassSectionId === $examSectionId);
                $deptMatch = $examDeptId <= 0 || $examDeptId === $studentDeptId;

                if ($classMatch && $secMatch && $deptMatch) {
                    $ids = array_map('intval', $ex['eligible_student_ids'] ?? []);
                    if (! in_array($studentId, $ids, true)) {
                        $ids[] = $studentId;
                    }
                    $ex['eligible_student_ids'] = array_values(array_unique($ids));
                }

                return $ex;
            })->values()->all();

            $bundle->update(['payload' => $payload]);

            return [
                'bundle' => $bundle->fresh(),
                'student' => $updatedStudent,
            ];
        } catch (\Throwable $e) {
            Cache::put('offline_cloud_clearance_down', true, now()->addSeconds(30));
            return null;
        }
    }
}
