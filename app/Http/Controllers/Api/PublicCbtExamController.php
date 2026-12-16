<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CbtAnswer;
use App\Models\CbtAttempt;
use App\Models\CbtAttemptEvent;
use App\Models\CbtExam;
use App\Models\CbtQuestion;
use App\Models\CbtStudentSession;
use App\Models\User;
use App\Services\Cbt\CbtSessionRecoveryService;
use App\Services\CbtAccessService;
use App\Services\SchoolBillingService;
use App\Services\SchoolFeeAccessPolicyService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class PublicCbtExamController extends Controller
{
    public function __construct(
        private readonly CbtAccessService $access,
        private readonly SchoolFeeAccessPolicyService $feeAccessPolicy,
        private readonly SchoolBillingService $billingService,
        private readonly CbtSessionRecoveryService $recovery,
    )
    {
    }

    public function lookup(Request $request): JsonResponse
    {
        $data = $request->validate([
            'school_code' => ['required', 'string', 'max:80'],
            'student_reg_no' => ['required', 'string', 'max:80'],
        ]);

        [$admin, $student] = $this->resolveStudentContext($data['school_code'], $data['student_reg_no']);

        $studentId = (int) $student->id;
        $clientSessionToken = trim((string) ($request->header('X-Student-Session-Token') ?: $request->input('session_token') ?: ''));
        $deviceFingerprint = (string) ($request->input('device_fingerprint') ?: md5($request->ip() . '|' . ($request->userAgent() ?: 'device')));
        $deviceName = (string) ($request->input('device_name') ?: ($request->userAgent() ? substr($request->userAgent(), 0, 100) : 'Computer'));
        $activeSessionToken = $this->recovery->acquireStudentSession(
            (int) $admin->school_id,
            $studentId,
            (string) ($student->reg_no ?? ''),
            'online',
            $clientSessionToken,
            $deviceFingerprint,
            $deviceName,
            $request->ip(),
            $request->userAgent()
        );

        // Check platform fee / CBT edition
        $schoolId = (int) ($admin->school_id ?? 0);
        if ($schoolId > 0) {
            $policy = app(SchoolFeeAccessPolicyService::class)->policyForSchool($schoolId);
            $tier = $policy['active_edition_tier'] ?? 'standard_cbt';
            if ($tier === 'basic_result') {
                return response()->json([
                    'status' => 'error',
                    'school' => $this->schoolPayload($admin),
                    'student' => $this->studentPayload($student),
                    'exams' => [],
                    'rejection' => [
                        'reason' => 'platform_fee',
                        'title' => 'CBT Access Locked: Platform Upgrade Required',
                        'message' => 'CBT Examination is not included in the Basic Result Edition. Please contact school administration to upgrade to the Full CBT Edition.',
                    ],
                ], 403);
            }

            // Verify individual student platform fee clearance
            $billingClearance = $this->billingService->studentAcademicClearanceStatus($schoolId, (int) $student->id);
            if (! ($billingClearance['allowed'] ?? false)) {
                return response()->json([
                    'status' => 'error',
                    'school' => $this->schoolPayload($admin),
                    'student' => $this->studentPayload($student),
                    'exams' => [],
                    'rejection' => [
                        'reason' => 'platform_fee',
                        'title' => 'Exam Access Restricted: Platform Fee Clearance Required',
                        'message' => ($billingClearance['explanatory_note'] ?? 'SchoolProfit platform fee for this academic period has not been settled.') . ' Please contact the school administration or Bursary to settle the platform fee before taking CBT exams.',
                        'billing_clearance' => $billingClearance,
                    ],
                ]);
            }
        }

        $exams = $this->availableExamQuery($student)
            ->with(['subject:id,name', 'class:id,name', 'term:id,name', 'academicSession:id,name', 'schedules'])
            ->withCount('questions')
            ->get();

        $rejection = null;
        if ($exams->isEmpty()) {
            // Check if there are any published exams for the student's class
            $anyExamsForClass = CbtExam::query()
                ->where('school_id', $schoolId)
                ->where('status', 'published')
                ->where(function ($query) use ($student) {
                    $query->whereNull('class_id')->orWhere('class_id', $student->level_id);
                })
                ->exists();

            // Check if fee policy restricted the student
            $feeBlock = $this->feeAccessPolicy->cbtAccessStatus(
                $schoolId,
                (int) $student->id,
                null,
                null
            );

            if ($anyExamsForClass && !$feeBlock['allowed']) {
                $rejection = [
                    'reason' => 'school_fee',
                    'title' => 'Access Restricted: School Fee Clearance Required',
                    'message' => $feeBlock['message'] ?: 'School fee clearance is required before you can access this exam. Please contact the Bursary or Administration.',
                    'fee_access' => $feeBlock,
                ];
            } else {
                $rejection = [
                    'reason' => 'no_exam_set',
                    'title' => 'No CBT Exam Scheduled for Your Class',
                    'message' => 'There are currently no active CBT exams scheduled for your class (' . ($student->level?->name ?? 'your level') . '). If an exam is scheduled for today, please alert your invigilator.',
                ];
            }
        }

        $mappedExams = $exams->map(fn (CbtExam $exam) => $this->examSummaryPayload($exam, $student))
            ->sort(function ($a, $b) {
                if ($a['submitted'] !== $b['submitted']) {
                    return $a['submitted'] ? 1 : -1;
                }
                if (!$a['submitted']) {
                    $priorityA = $a['is_open'] ? 0 : (!empty($a['is_upcoming']) ? 1 : 2);
                    $priorityB = $b['is_open'] ? 0 : (!empty($b['is_upcoming']) ? 1 : 2);
                    if ($priorityA !== $priorityB) {
                        return $priorityA <=> $priorityB;
                    }
                }
                return strcmp(strtolower($a['title'] ?? ''), strtolower($b['title'] ?? ''));
            })
            ->values();

        return response()->json([
            'school' => $this->schoolPayload($admin),
            'student' => $this->studentPayload($student),
            'exams' => $mappedExams,
            'rejection' => $rejection,
            'student_session_token' => $activeSessionToken,
        ])->header('X-Student-Session-Token', (string) $activeSessionToken);
    }

    public function start(Request $request): JsonResponse
    {
        $data = $request->validate([
            'school_code' => ['required', 'string', 'max:80'],
            'student_reg_no' => ['required', 'string', 'max:80'],
            'exam_id' => ['required', 'integer', 'exists:cbt_exams,id'],
            'access_code' => ['nullable', 'string', 'max:80'],
        ]);

        [$admin, $student] = $this->resolveStudentContext($data['school_code'], $data['student_reg_no']);

        $studentId = (int) $student->id;
        $clientSessionToken = trim((string) ($request->header('X-Student-Session-Token') ?: $request->input('session_token') ?: ''));
        $deviceFingerprint = (string) ($request->input('device_fingerprint') ?: md5($request->ip() . '|' . ($request->userAgent() ?: 'device')));
        $deviceName = (string) ($request->input('device_name') ?: ($request->userAgent() ? substr($request->userAgent(), 0, 100) : 'Computer'));
        $activeSessionToken = $this->recovery->acquireStudentSession(
            (int) $admin->school_id,
            $studentId,
            (string) ($student->reg_no ?? ''),
            'online',
            $clientSessionToken,
            $deviceFingerprint,
            $deviceName,
            $request->ip(),
            $request->userAgent()
        );
        $this->access->ensureCanUse($admin, 'online');

        $exam = $this->availableExamQuery($student)
            ->where('id', (int) $data['exam_id'])
            ->firstOrFail();

        // Strict security & class isolation: Ensure exam belongs to school and student's class
        abort_unless((int) $exam->school_id === (int) $student->school_id, 403, 'Examination does not belong to your school.');
        abort_unless($student->level_id && (int) $exam->class_id === (int) $student->level_id, 403, 'This CBT examination is not assigned to your class.');

        // Enforce attempt uniqueness: Prevent retaking already completed exams
        $alreadySubmitted = CbtAttempt::where('exam_id', $exam->id)
            ->where('student_id', $student->id)
            ->whereIn('status', ['submitted', 'auto_submitted', 'completed', 'graded'])
            ->exists();
        abort_if($alreadySubmitted, 422, 'You have already completed and submitted this examination.');

        $activeAttempt = CbtAttempt::where('exam_id', $exam->id)
            ->where('student_id', $student->id)
            ->where('status', 'in_progress')
            ->latest('id')
            ->first();

        $hasReopenOverride = $this->hasActiveRecoveryWindow($exam, $student, $activeAttempt);

        // Verify schedule opening window unless an admin reopened or granted fresh recovery access
        if (! $hasReopenOverride) {
            $scheduleStatus = $this->resolveExamScheduleStatus($exam);
            abort_if($scheduleStatus['is_upcoming'], 422, 'This CBT examination has not started yet.');
            abort_if($scheduleStatus['is_expired'], 422, 'This CBT examination has ended.');
            abort_unless($scheduleStatus['is_open'], 422, 'This CBT examination is not open at the scheduled time.');
        }

        $feeBlock = $this->feeAccessPolicy->assertCbtAccess(
            (int) $exam->school_id,
            (int) $student->id,
            $exam->academic_session_id ? (int) $exam->academic_session_id : null,
            $exam->term_id ? (int) $exam->term_id : null,
        );

        if ($feeBlock) {
            return response()->json([
                'status' => 'error',
                'rejection' => [
                    'reason' => 'school_fee',
                    'title' => 'Access Denied: School Fee Clearance Required',
                    'message' => $feeBlock['message'] ?? 'Complete the required school fee payment before starting this exam.',
                    'fee_access' => $feeBlock,
                ],
                'message' => $feeBlock['message'] ?? 'Access denied. Complete the required school fee payment before starting this exam.',
            ], 403);
        }

        $billingClearance = $this->billingService->studentAcademicClearanceStatus(
            (int) $exam->school_id,
            (int) $student->id
        );

        if (! ($billingClearance['allowed'] ?? false)) {
            return response()->json([
                'status' => 'error',
                'rejection' => [
                    'reason' => 'platform_fee',
                    'title' => 'Access Denied: SchoolProfit Platform Fee Clearance Required',
                    'message' => ($billingClearance['explanatory_note'] ?? 'SchoolProfit platform fee for this academic period is unpaid.') . ' Please contact school administration to clear the platform fee before taking CBT exams.',
                    'billing_clearance' => $billingClearance,
                ],
                'message' => 'Access denied. ' . ($billingClearance['explanatory_note'] ?? 'SchoolProfit platform fee is unpaid.') . ' Please contact school administration to clear the platform fee before taking CBT exams.',
            ], 402);
        }

        if ($exam->access_code_required) {
            abort_unless(
                hash_equals((string) $exam->access_code, (string) ($data['access_code'] ?? '')),
                422,
                'Enter the correct CBT access code to start this exam.'
            );
        }

        $incomingLockToken = $request->input('session_lock_token') ?: $request->header('X-CBT-Session-Lock');

        if ($activeAttempt) {
            $meta = is_array($activeAttempt->metadata) ? $activeAttempt->metadata : [];
            $activeLockToken = $meta['session_lock_token'] ?? null;
            $deviceTransferAuthorized = !empty($meta['device_transfer_authorized']);
            $inactiveTakeover = $this->recovery->isDeviceInactiveForTakeover(
                $meta,
                $activeAttempt->updated_at ?? $activeAttempt->started_at
            );

            if ($activeLockToken) {
                $tokenMatches = $incomingLockToken && hash_equals((string) $activeLockToken, (string) $incomingLockToken);
                if (! $tokenMatches) {
                    if ($deviceTransferAuthorized || $inactiveTakeover) {
                        $newLockToken = Str::random(40);
                        $meta['session_lock_token'] = $newLockToken;
                        $meta['device_transfer_authorized'] = false;
                        $meta['device_transfer_completed_at'] = now()->toIso8601String();
                        $meta['device_transfer_reason'] = $deviceTransferAuthorized ? 'admin_authorized' : 'auto_inactivity_90s';
                        $meta['last_device_activity_at'] = now()->toIso8601String();
                        $meta['owner_session_token'] = $activeSessionToken;
                        $activeAttempt->update([
                            'device_name' => $request->userAgent(),
                            'ip_address' => $request->ip(),
                            'metadata' => $meta,
                        ]);

                        CbtAttemptEvent::create([
                            'attempt_id' => $activeAttempt->id,
                            'exam_id' => $activeAttempt->exam_id,
                            'student_id' => $activeAttempt->student_id,
                            'school_id' => $activeAttempt->school_id,
                            'event_type' => $deviceTransferAuthorized ? 'device_transfer_completed' : 'auto_device_transfer_after_inactivity',
                            'severity' => 'medium',
                            'page_url' => null,
                            'ip_address' => $request->ip(),
                            'user_agent' => $request->userAgent(),
                            'metadata' => ['new_device' => $request->userAgent(), 'reason' => $meta['device_transfer_reason']],
                            'occurred_at' => now(),
                        ]);

                        return response()->json([
                            'message' => 'CBT exam resumed on new computer.',
                            'attempt' => $this->attemptPayload($activeAttempt->fresh()),
                            'exam' => $this->studentExamPayload($exam),
                            'student_session_token' => $activeSessionToken,
                        ]);
                    }

                    return response()->json([
                        'status' => 'error',
                        'rejection' => [
                            'reason' => 'multiple_device_access',
                            'title' => 'Multiple Device Access Prohibited',
                            'message' => 'This account already has an active examination session on another computer. Wait 90 seconds if that computer lost power, or ask an invigilator to release the session.',
                        ],
                        'message' => 'This account already has an active examination session on another computer. Wait 90 seconds if that computer switched off, or ask your invigilator to unlock it.',
                    ], 403);
                }

                $meta['last_device_activity_at'] = now()->toIso8601String();
                $meta['owner_session_token'] = $activeSessionToken ?: ($meta['owner_session_token'] ?? null);
                $activeAttempt->update(['metadata' => $meta]);

                return response()->json([
                    'message' => 'CBT exam resumed.',
                    'attempt' => $this->attemptPayload($activeAttempt->fresh()),
                    'exam' => $this->studentExamPayload($exam),
                    'student_session_token' => $activeSessionToken,
                ]);
            }

            // Reopened attempt with cleared lock token: bind cleanly to this computer
            $newLockToken = Str::random(40);
            $meta['session_lock_token'] = $newLockToken;
            $meta['last_device_activity_at'] = now()->toIso8601String();
            $meta['owner_session_token'] = $activeSessionToken;
            $activeAttempt->update([
                'device_name' => $request->userAgent(),
                'ip_address' => $request->ip(),
                'metadata' => $meta,
            ]);

            return response()->json([
                'message' => 'CBT exam resumed.',
                'attempt' => $this->attemptPayload($activeAttempt->fresh()),
                'exam' => $this->studentExamPayload($exam),
                'student_session_token' => $activeSessionToken,
            ]);
        }

        $attemptCount = CbtAttempt::where('exam_id', $exam->id)
            ->where('student_id', $student->id)
            ->where('status', '!=', 'cancelled')
            ->count();
        abort_if($attemptCount >= (int) $exam->max_attempts, 422, 'You have already used the allowed attempt for this CBT exam.');
        $attemptNumber = ((int) CbtAttempt::where('exam_id', $exam->id)
            ->where('student_id', $student->id)
            ->max('attempt_number')) + 1;

        $lockToken = Str::random(40);
        $objectiveTotalMarks = (float) $exam->questions()->where('question_type', '!=', 'theory')->sum('marks');
        $attempt = CbtAttempt::create([
            'exam_id' => $exam->id,
            'student_id' => $student->id,
            'school_id' => $exam->school_id,
            'delivery_mode' => 'online',
            'attempt_number' => $attemptNumber,
            'public_access_token' => Str::random(64),
            'status' => 'in_progress',
            'started_at' => now(),
            'expires_at' => now()->addMinutes((int) $exam->duration_minutes),
            'total_marks' => $objectiveTotalMarks > 0 ? $objectiveTotalMarks : (float) $exam->questions()->sum('marks'),
            'device_name' => $request->userAgent(),
            'ip_address' => $request->ip(),
            'metadata' => [
                'session_lock_token' => $lockToken,
                'last_device_activity_at' => now()->toIso8601String(),
                'owner_session_token' => $activeSessionToken,
                'created_device' => $request->userAgent(),
                'created_ip' => $request->ip(),
            ],
        ]);

        return response()->json([
            'message' => 'CBT exam started.',
            'attempt' => $this->attemptPayload($attempt),
            'exam' => $this->studentExamPayload($exam),
            'student_session_token' => $activeSessionToken,
        ], 201);
    }

    public function saveAnswer(Request $request, string $token): JsonResponse
    {
        $attempt = $this->attemptFromToken($token);
        abort_unless($attempt->status === 'in_progress', 422, 'This CBT attempt is no longer active.');
        abort_if($attempt->expires_at && $attempt->expires_at->isPast(), 422, 'This CBT attempt has expired. Please submit.');

        $lockResponse = $this->enforceAttemptDeviceLock($request, $attempt);
        if ($lockResponse) {
            return $lockResponse;
        }

        $data = $request->validate([
            'question_id' => ['required', 'exists:cbt_questions,id'],
            'selected_option_ids' => ['nullable', 'array'],
            'selected_option_ids.*' => ['integer', 'exists:cbt_question_options,id'],
            'answer_text' => ['nullable', 'string'],
        ]);

        $question = CbtQuestion::with('options')->where('exam_id', $attempt->exam_id)->findOrFail($data['question_id']);
        abort_if(
            $question->question_type === 'theory',
            422,
            'Theory questions are for reading only and must be answered on your paper answer sheet using a pen.'
        );
        $selectedOptionIds = $data['selected_option_ids'] ?? [];
        $answerText = $data['answer_text'] ?? null;
        $hasAnswerContent = count($selectedOptionIds) > 0 || trim((string) $answerText) !== '';
        $existingAnswer = CbtAnswer::where('attempt_id', $attempt->id)
            ->where('question_id', $question->id)
            ->first();

        if (! $hasAnswerContent && $existingAnswer) {
            return response()->json(['message' => 'Existing answer kept.', 'answer' => $existingAnswer]);
        }

        if (! $hasAnswerContent) {
            return response()->json(['message' => 'Blank answer ignored.']);
        }

        $score = $this->scoreQuestion($question, $selectedOptionIds, $answerText);

        $answer = CbtAnswer::updateOrCreate(
            [
                'attempt_id' => $attempt->id,
                'question_id' => $question->id,
            ],
            [
                'selected_option_ids' => $selectedOptionIds,
                'answer_text' => $answerText,
                'is_correct' => $score['is_correct'],
                'score' => $score['score'],
                'answered_at' => now(),
            ]
        );

        return response()->json(['message' => 'Answer saved.', 'answer' => $answer]);
    }

    public function completeObjective(Request $request, string $token): JsonResponse
    {
        $attempt = $this->attemptFromToken($token);
        abort_unless($attempt->status === 'in_progress', 422, 'This CBT attempt is no longer active.');

        $lockResponse = $this->enforceAttemptDeviceLock($request, $attempt);
        if ($lockResponse) {
            return $lockResponse;
        }

        $answersBundle = $request->input('answers_bundle');

        $attempt = DB::transaction(function () use ($request, $attempt, $answersBundle) {
            $this->persistObjectiveAnswersBundle($attempt, is_array($answersBundle) ? $answersBundle : []);

            $objectiveScore = (float) $attempt->answers()
                ->whereHas('question', fn ($q) => $q->where('question_type', '!=', 'theory'))
                ->sum('score');
            $objectiveTotalMarks = (float) $attempt->exam->questions()
                ->where('question_type', '!=', 'theory')
                ->sum('marks');

            $metadata = is_array($attempt->metadata) ? $attempt->metadata : [];
            $metadata['section_a_completed'] = true;
            $metadata['section_a_completed_at'] = now()->toDateTimeString();
            $metadata['objective_score'] = round($objectiveScore, 2);
            $metadata['objective_total_marks'] = round($objectiveTotalMarks, 2);

            $attempt->update([
                'score' => round($objectiveScore, 2),
                'total_marks' => $objectiveTotalMarks > 0 ? round($objectiveTotalMarks, 2) : (float) $attempt->exam->questions()->sum('marks'),
                'metadata' => $metadata,
            ]);

            CbtAttemptEvent::create([
                'attempt_id' => $attempt->id,
                'exam_id' => $attempt->exam_id,
                'student_id' => $attempt->student_id,
                'school_id' => $attempt->school_id,
                'event_type' => 'section_a_completed',
                'severity' => 'low',
                'page_url' => null,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'metadata' => [
                    'objective_score' => round($objectiveScore, 2),
                    'objective_total_marks' => round($objectiveTotalMarks, 2),
                ],
                'occurred_at' => now(),
            ]);

            return $attempt->fresh(['exam', 'answers.question', 'student']);
        });

        if ($attempt->student && $attempt->exam) {
            $this->access->saveObjectiveScoreToReportCard($attempt->exam, $attempt->student, (float) $attempt->score);
        }

        return response()->json([
            'message' => 'Section A (Objective Questions) completed and scored.',
            'attempt' => array_merge($this->attemptPayload($attempt), [
                'score' => (float) $attempt->score,
                'total_marks' => (float) $attempt->total_marks,
                'metadata' => $attempt->metadata,
            ]),
            'objective_score' => (float) $attempt->score,
            'objective_total_marks' => (float) $attempt->total_marks,
        ]);
    }

    public function submit(Request $request, string $token): JsonResponse
    {
        $attempt = $this->attemptFromToken($token);
        abort_unless($attempt->status === 'in_progress', 422, 'This CBT attempt has already been submitted.');

        $lockResponse = $this->enforceAttemptDeviceLock($request, $attempt);
        if ($lockResponse) {
            return $lockResponse;
        }

        $answersBundle = $request->input('answers_bundle');

        $attempt = DB::transaction(function () use ($attempt, $answersBundle) {
            $this->persistObjectiveAnswersBundle($attempt, is_array($answersBundle) ? $answersBundle : []);

            $objectiveScore = (float) $attempt->answers()
                ->whereHas('question', fn ($q) => $q->where('question_type', '!=', 'theory'))
                ->sum('score');
            $metadata = is_array($attempt->metadata) ? $attempt->metadata : [];
            if ($objectiveScore <= 0 && isset($metadata['objective_score']) && (float) $metadata['objective_score'] > 0) {
                $objectiveScore = (float) $metadata['objective_score'];
            }

            $objectiveTotalMarks = (float) $attempt->exam->questions()
                ->where('question_type', '!=', 'theory')
                ->sum('marks');

            $metadata['objective_score'] = round($objectiveScore, 2);
            $metadata['objective_total_marks'] = round($objectiveTotalMarks, 2);

            $attempt->update([
                'status' => $attempt->expires_at && $attempt->expires_at->isPast() ? 'auto_submitted' : 'submitted',
                'submitted_at' => now(),
                'score' => round($objectiveScore, 2),
                'total_marks' => $objectiveTotalMarks > 0 ? round($objectiveTotalMarks, 2) : (float) $attempt->exam->questions()->sum('marks'),
                'metadata' => $metadata,
            ]);

            return $attempt->fresh(['exam', 'answers.question', 'student']);
        });

        if ($attempt->student && $attempt->exam) {
            $this->access->saveObjectiveScoreToReportCard($attempt->exam, $attempt->student, (float) $attempt->score);
        }

        return response()->json([
            'message' => 'CBT exam submitted.',
            'attempt' => array_merge($this->attemptPayload($attempt), [
                'score' => (float) $attempt->score,
                'total_marks' => (float) $attempt->total_marks,
            ]),
            'objective_result' => $this->access->buildObjectiveResultPayload($attempt),
            'show_result' => (bool) $attempt->exam->show_result_after_submit,
        ]);
    }

    private function persistObjectiveAnswersBundle(CbtAttempt $attempt, array $answersBundle): void
    {
        if (empty($answersBundle)) {
            return;
        }

        $examQuestions = CbtQuestion::with('options')
            ->where('exam_id', $attempt->exam_id)
            ->get()
            ->keyBy('id');

        foreach ($answersBundle as $item) {
            $questionId = (int) ($item['question_id'] ?? 0);
            $question = $examQuestions->get($questionId);
            if (! $question || $question->question_type === 'theory') {
                continue;
            }

            $selectedOptionIds = is_array($item['selected_option_ids'] ?? null) ? $item['selected_option_ids'] : [];
            $answerText = $item['answer_text'] ?? null;
            $hasAnswerContent = count($selectedOptionIds) > 0 || trim((string) $answerText) !== '';

            if (! $hasAnswerContent) {
                continue;
            }

            $score = $this->scoreQuestion($question, $selectedOptionIds, $answerText);

            CbtAnswer::updateOrCreate(
                [
                    'attempt_id' => $attempt->id,
                    'question_id' => $question->id,
                ],
                [
                    'selected_option_ids' => $selectedOptionIds,
                    'answer_text' => $answerText,
                    'is_correct' => $score['is_correct'],
                    'score' => $score['score'],
                    'answered_at' => now(),
                ]
            );
        }
    }

    public function logEvent(Request $request, string $token): JsonResponse
    {
        $attempt = $this->attemptFromToken($token);
        abort_unless($attempt->status === 'in_progress', 422, 'This CBT attempt is no longer active.');

        $data = $request->validate([
            'event_type' => ['required', 'string', 'max:60'],
            'severity' => ['nullable', 'string', 'in:low,medium,high'],
            'page_url' => ['nullable', 'string', 'max:255'],
            'metadata' => ['nullable', 'array'],
        ]);

        CbtAttemptEvent::create([
            'attempt_id' => $attempt->id,
            'exam_id' => $attempt->exam_id,
            'student_id' => $attempt->student_id,
            'school_id' => $attempt->school_id,
            'event_type' => $data['event_type'],
            'severity' => $data['severity'] ?? 'medium',
            'page_url' => $data['page_url'] ?? null,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'metadata' => $data['metadata'] ?? null,
            'occurred_at' => now(),
        ]);

        return response()->json(['message' => 'CBT security event recorded.']);
    }

    private function resolveStudentContext(string $schoolCode, string $studentRegNo): array
    {
        $code = trim($schoolCode);
        $admin = User::with('school')
            ->whereIn(DB::raw('LOWER(role)'), ['admin', 'owner', 'proprietor', 'super-admin'])
            ->where(function ($q) use ($code) {
                $q->where('reg_no', $code)
                  ->orWhere('email', $code);
            })
            ->whereNotNull('school_id')
            ->first();

        abort_unless($admin, 404, 'School code not found.');

        $student = User::with(['level:id,name,section_id', 'level.section:id,name', 'section:id,name', 'department:id,name'])
            ->where('school_id', $admin->school_id)
            ->whereRaw('LOWER(role) = ?', ['student'])
            ->where('reg_no', trim($studentRegNo))
            ->first();

        abort_unless($student, 404, 'Student admission number was not found for this school.');

        $studentStatus = strtolower(trim((string) ($student->student_status ?? 'active')));
        abort_unless((int) ($student->status ?? 1) === 1 && ($studentStatus === '' || $studentStatus === 'active'), 403, 'This student account is no longer active (' . ($studentStatus ?: 'inactive') . ') and cannot take exams.');

        return [$admin, $student];
    }

    private function availableExamQuery(User $student)
    {
        if (! $student->level_id) {
            return CbtExam::query()->whereRaw('1 = 0');
        }

        $hasSessionSchoolId = Schema::hasColumn('academic_sessions', 'school_id');
        $activeSessionQuery = DB::table('academic_sessions')->whereNull('archived_at');
        if ($hasSessionSchoolId) {
            $activeSessionQuery->where('school_id', $student->school_id);
        }
        $activeSessionId = (clone $activeSessionQuery)->where('is_current', 1)->value('id')
            ?: (clone $activeSessionQuery)->orderByDesc('id')->value('id');

        $activeTermId = DB::table('terms')
            ->where('school_id', $student->school_id)
            ->whereNull('archived_at')
            ->where(function ($q) {
                $q->where('status', 'Active')->orWhere('status', 'active');
            })
            ->orderByRaw('COALESCE(sort_order, 999999) ASC')
            ->orderBy('id')
            ->value('id') ?: DB::table('terms')
            ->where('school_id', $student->school_id)
            ->whereNull('archived_at')
            ->orderBy('id')
            ->value('id');

        $studentSectionIds = array_values(array_unique(array_filter([
            (int) ($student->section_id ?? 0),
            (int) ($student->level?->section_id ?? 0),
        ])));

        return CbtExam::query()
            ->where('school_id', $student->school_id)
            ->where('status', 'published')
            ->whereIn('delivery_mode', ['online', 'hybrid'])
            ->where('class_id', (int) $student->level_id)
            ->where(function ($query) use ($studentSectionIds) {
                $query->whereNull('section_id');
                if ($studentSectionIds !== []) {
                    $query->orWhereIn('section_id', $studentSectionIds);
                }
            })
            ->where(function ($query) use ($student) {
                $query->whereNull('department_id')->orWhere('department_id', $student->department_id);
            })
            ->when($activeTermId, fn ($q) => $q->where('term_id', (int) $activeTermId))
            ->when($activeSessionId, fn ($q) => $q->where('academic_session_id', (int) $activeSessionId))
            ->latest('published_at');
    }

    private function attemptFromToken(string $token): CbtAttempt
    {
        return CbtAttempt::with('exam')
            ->where('public_access_token', $token)
            ->firstOrFail();
    }

    private function resolveExamScheduleStatus(CbtExam $exam): array
    {
        $tz = 'Africa/Lagos';
        $nowLocal = now($tz);
        $schedule = $exam->schedules->first();

        if ($schedule) {
            $rawDate = is_string($schedule->exam_date) ? $schedule->exam_date : optional($schedule->exam_date)->toDateString();
            $examDate = substr(trim((string) $rawDate), 0, 10);
            $startsAt = $schedule->starts_at ?: '00:00:00';
            $endsAt = $schedule->ends_at ?: '23:59:59';

            try {
                $startDt = Carbon::parse("{$examDate} {$startsAt}", $tz);
                $endDt = Carbon::parse("{$examDate} {$endsAt}", $tz);

                if ($nowLocal->greaterThanOrEqualTo($startDt) && $nowLocal->lessThanOrEqualTo($endDt)) {
                    return ['is_open' => true, 'is_upcoming' => false, 'is_expired' => false, 'schedule' => $schedule];
                }

                if ($nowLocal->lessThan($startDt)) {
                    return ['is_open' => false, 'is_upcoming' => true, 'is_expired' => false, 'schedule' => $schedule];
                }

                return ['is_open' => false, 'is_upcoming' => false, 'is_expired' => true, 'schedule' => $schedule];
            } catch (\Throwable $e) {
                // fall through
            }
        }

        if ($exam->starts_at && $exam->starts_at->isFuture()) {
            return ['is_open' => false, 'is_upcoming' => true, 'is_expired' => false, 'schedule' => null];
        }

        if ($exam->ends_at && $exam->ends_at->isPast()) {
            return ['is_open' => false, 'is_upcoming' => false, 'is_expired' => true, 'schedule' => null];
        }

        return ['is_open' => true, 'is_upcoming' => false, 'is_expired' => false, 'schedule' => null];
    }

    private function examSummaryPayload(CbtExam $exam, ?User $student = null): array
    {
        $scheduleStatus = $this->resolveExamScheduleStatus($exam);
        $schedule = $scheduleStatus['schedule'] ?? $exam->schedules->first();
        $isOpen = (bool) $scheduleStatus['is_open'];
        $isUpcoming = (bool) $scheduleStatus['is_upcoming'];
        $isExpired = (bool) $scheduleStatus['is_expired'];

        $submittedAttempt = null;
        $submitted = false;
        if ($student) {
            $submittedAttempt = CbtAttempt::query()
                ->with(['exam.subject', 'exam.class', 'exam.questions', 'student', 'answers.question'])
                ->where('exam_id', $exam->id)
                ->where('student_id', $student->id)
                ->whereIn('status', ['submitted', 'auto_submitted', 'completed', 'graded'])
                ->orderByDesc('id')
                ->first();
            $submitted = (bool) $submittedAttempt;

            if (! $submitted && ($isExpired || ! $isOpen)) {
                $activeAttempt = CbtAttempt::query()
                    ->where('exam_id', $exam->id)
                    ->where('student_id', $student->id)
                    ->where('status', 'in_progress')
                    ->latest('id')
                    ->first();
                if ($this->hasActiveRecoveryWindow($exam, $student, $activeAttempt)) {
                    $isOpen = true;
                    $isExpired = false;
                }
            }
        }

        $feeAccess = $student
            ? $this->feeAccessPolicy->cbtAccessStatus(
                (int) $exam->school_id,
                (int) $student->id,
                $exam->academic_session_id ? (int) $exam->academic_session_id : null,
                $exam->term_id ? (int) $exam->term_id : null,
            )
            : null;

        $billingClearance = $student
            ? $this->billingService->studentAcademicClearanceStatus((int) $exam->school_id, (int) $student->id)
            : null;

        return [
            'id' => $exam->id,
            'title' => $exam->title,
            'exam_code' => $exam->exam_code,
            'duration_minutes' => (int) $exam->duration_minutes,
            'access_code_required' => (bool) $exam->access_code_required,
            'calculator_enabled' => (bool) $exam->calculator_enabled,
            'questions_count' => (int) ($exam->questions_count ?? 0),
            'subject' => $exam->subject,
            'class' => $exam->class,
            'term' => $exam->term,
            'academic_session' => $exam->academicSession,
            'is_open' => $isOpen,
            'is_upcoming' => $isUpcoming,
            'is_expired' => $isExpired,
            'submitted' => $submitted,
            'objective_result' => $submittedAttempt ? $this->access->buildObjectiveResultPayload($submittedAttempt) : null,
            'fee_access' => $feeAccess ? [
                'allowed' => (bool) $feeAccess['allowed'] && ((bool) ($billingClearance['allowed'] ?? true)),
                'message' => ! ((bool) ($billingClearance['allowed'] ?? true))
                    ? ($billingClearance['explanatory_note'] ?? 'SchoolProfit platform fee unpaid. Contact school administration to clear the platform fee.')
                    : $feeAccess['message'],
                'required_percent' => $feeAccess['required_percent'],
                'summary' => $feeAccess['summary'],
                'platform_fee_cleared' => (bool) ($billingClearance['allowed'] ?? true),
            ] : null,
            'schedule' => $schedule ? [
                'exam_date' => substr(is_string($schedule->exam_date) ? $schedule->exam_date : optional($schedule->exam_date)->toDateString(), 0, 10),
                'starts_at' => $schedule->starts_at,
                'ends_at' => $schedule->ends_at,
                'venue' => $schedule->venue,
                'timezone' => 'Africa/Lagos',
            ] : null,
        ];
    }

    private function attemptPayload(CbtAttempt $attempt): array
    {
        $meta = is_array($attempt->metadata) ? $attempt->metadata : [];
        $savedAnswers = CbtAnswer::where('attempt_id', $attempt->id)
            ->get(['question_id', 'selected_option_ids', 'answer_text'])
            ->map(fn (CbtAnswer $ans) => [
                'question_id' => (int) $ans->question_id,
                'selected_option_ids' => array_map('intval', $ans->selected_option_ids ?? []),
                'answer_text' => $ans->answer_text,
            ])
            ->values()
            ->all();

        return [
            'id' => $attempt->id,
            'token' => $attempt->public_access_token,
            'session_lock_token' => $meta['session_lock_token'] ?? null,
            'status' => $attempt->status,
            'answers' => $savedAnswers,
            'started_at' => optional($attempt->started_at)->toIso8601String(),
            'expires_at' => optional($attempt->expires_at)->toIso8601String(),
        ];
    }

    private function hasActiveRecoveryWindow(CbtExam $exam, User $student, ?CbtAttempt $activeAttempt = null): bool
    {
        if ($activeAttempt) {
            $meta = is_array($activeAttempt->metadata) ? $activeAttempt->metadata : [];
            if (! empty($meta['reopened_history']) && (! $activeAttempt->expires_at || $activeAttempt->expires_at->isFuture())) {
                return true;
            }
        }

        $latestCancelled = CbtAttempt::query()
            ->where('exam_id', $exam->id)
            ->where('student_id', $student->id)
            ->where('status', 'cancelled')
            ->latest('id')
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

    private function enforceAttemptDeviceLock(Request $request, CbtAttempt $attempt, bool $refreshActivity = true): ?JsonResponse
    {
        $incomingLockToken = $request->input('session_lock_token') ?: $request->header('X-CBT-Session-Lock');
        $meta = is_array($attempt->metadata) ? $attempt->metadata : [];
        $activeLockToken = $meta['session_lock_token'] ?? null;

        if ($activeLockToken && (! $incomingLockToken || ! hash_equals((string) $activeLockToken, (string) $incomingLockToken))) {
            return response()->json([
                'status' => 'error',
                'rejection' => [
                    'reason' => 'multiple_device_access',
                    'title' => 'Active Session Replaced or Locked',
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

    private function schoolPayload(User $admin): array
    {
        return [
            'id' => $admin->school_id,
            'name' => $admin->school?->school_name ?? $admin->school?->name ?? 'School',
            'code' => $admin->reg_no,
        ];
    }

    private function studentPayload(User $student): array
    {
        $photoUrl = !empty($student->photo) ? asset('uploads/users/' . $student->photo) : null;

        return [
            'id' => $student->id,
            'name' => trim(($student->surname ?? '') . ' ' . ($student->firstname ?? '')),
            'reg_no' => $student->reg_no,
            'class' => $student->level?->name,
            'section' => $student->section?->name,
            'department' => $student->department?->name,
            'photo' => $student->photo,
            'image' => $photoUrl,
            'profile_picture' => $photoUrl,
        ];
    }

    private function studentExamPayload(CbtExam $exam): array
    {
        $cachedStructure = Cache::remember("cbt_exam_blocks_v2_{$exam->id}", now()->addHours(6), function () use ($exam) {
            $exam->load([
                'subject:id,name',
                'class:id,name',
                'term:id,name',
                'academicSession:id,name',
                'questionGroups.questions.options',
                'questions.options',
            ]);

            $theorySection = $this->rawTheorySection($exam);
            $objectiveTotalMarks = (float) $exam->questions
                ->where('question_type', '!=', 'theory')
                ->sum('marks');

            return [
                'id' => $exam->id,
                'title' => $exam->title,
                'exam_code' => $exam->exam_code,
                'duration_minutes' => (int) $exam->duration_minutes,
                'general_instructions' => $exam->general_instructions,
                'calculator_enabled' => (bool) $exam->calculator_enabled,
                'include_theory' => (bool) ($theorySection['enabled'] ?? false),
                'theory_instructions' => $theorySection['instructions'] ?? null,
                'theory_section' => $theorySection,
                'subject' => $exam->subject,
                'class' => $exam->class,
                'term' => $exam->term,
                'academic_session' => $exam->academicSession,
                'raw_blocks' => $this->rawQuestionBlocks($exam),
                'objective_total_marks' => $objectiveTotalMarks,
                'theory_total_marks' => (float) ($theorySection['total_marks'] ?? 0),
                'total_marks' => $objectiveTotalMarks > 0 ? $objectiveTotalMarks : (float) $exam->questions->sum('marks'),
            ];
        });

        $blocks = $this->buildStudentBlocks(
            $cachedStructure['raw_blocks'] ?? [],
            (bool) $exam->shuffle_questions,
            (bool) $exam->shuffle_options
        );

        $theorySection = $cachedStructure['theory_section'] ?? [
            'enabled' => false,
            'instructions' => null,
            'total_marks' => 0,
            'questions' => [],
        ];

        return [
            'id' => $cachedStructure['id'],
            'title' => $cachedStructure['title'],
            'exam_code' => $cachedStructure['exam_code'],
            'duration_minutes' => $cachedStructure['duration_minutes'],
            'general_instructions' => $cachedStructure['general_instructions'],
            'calculator_enabled' => $cachedStructure['calculator_enabled'],
            'include_theory' => (bool) ($theorySection['enabled'] ?? false),
            'theory_instructions' => $theorySection['instructions'] ?? null,
            'theory_section' => $theorySection,
            'subject' => $cachedStructure['subject'],
            'class' => $cachedStructure['class'],
            'term' => $cachedStructure['term'],
            'academic_session' => $cachedStructure['academic_session'],
            'question_blocks' => $blocks,
            'total_questions' => collect($blocks)->sum(fn ($block) => count($block['questions'] ?? [])),
            'objective_total_marks' => (float) ($cachedStructure['objective_total_marks'] ?? $cachedStructure['total_marks']),
            'theory_total_marks' => (float) ($cachedStructure['theory_total_marks'] ?? 0),
            'total_marks' => $cachedStructure['total_marks'],
        ];
    }

    private function rawTheorySection(CbtExam $exam): array
    {
        // Theory questions are NEVER shuffled under any condition. Sequence is strictly preserved.
        $theoryQuestions = $exam->questions
            ->where('question_type', 'theory')
            ->sortBy(fn ($q) => sprintf('%08d_%08d', (int) ($q->sort_order ?? 0), (int) ($q->id ?? 0)))
            ->values()
            ->map(fn (CbtQuestion $question, int $idx) => [
                'id' => $question->id,
                'number' => $idx + 1,
                'question_type' => 'theory',
                'question_text' => $question->question_text,
                'instructions' => $question->instructions,
                'marks' => (float) $question->marks,
                'diagram_url' => $question->diagram_url,
                'sort_order' => (int) $question->sort_order,
                'sub_questions' => $question->sub_questions,
            ])
            ->all();

        $enabled = (bool) ($exam->include_theory && count($theoryQuestions) > 0);

        return [
            'enabled' => $enabled,
            'instructions' => $exam->theory_instructions,
            'total_marks' => (float) collect($theoryQuestions)->sum('marks'),
            'questions' => $enabled ? $theoryQuestions : [],
        ];
    }

    private function rawQuestionBlocks(CbtExam $exam): array
    {
        $groupedQuestionIds = $exam->questionGroups
            ->flatMap(fn ($group) => $group->questions->pluck('id'))
            ->map(fn ($id) => (int) $id)
            ->all();

        $blocks = collect();

        $exam->questions
            ->whereNotIn('id', $groupedQuestionIds)
            ->where('question_type', '!=', 'theory')
            ->each(function (CbtQuestion $question) use ($blocks) {
                $blocks->push([
                    'type' => 'question',
                    'sort_order' => (int) $question->sort_order,
                    'questions' => [
                        [
                            'id' => $question->id,
                            'question_type' => $question->question_type,
                            'question_text' => $question->question_text,
                            'instructions' => $question->instructions,
                            'marks' => (float) $question->marks,
                            'diagram_url' => $question->diagram_url,
                            'raw_options' => $question->options->map(fn ($opt) => [
                                'id' => $opt->id,
                                'label' => $opt->label,
                                'option_text' => $opt->option_text,
                            ])->values()->all(),
                        ],
                    ],
                ]);
            });

        $exam->questionGroups->each(function ($group) use ($blocks) {
            $questions = $group->questions
                ->where('question_type', '!=', 'theory')
                ->sortBy('sort_order')
                ->map(fn (CbtQuestion $question) => [
                    'id' => $question->id,
                    'question_type' => $question->question_type,
                    'question_text' => $question->question_text,
                    'instructions' => $question->instructions,
                    'marks' => (float) $question->marks,
                    'diagram_url' => $question->diagram_url,
                    'raw_options' => $question->options->map(fn ($opt) => [
                        'id' => $opt->id,
                        'label' => $opt->label,
                        'option_text' => $opt->option_text,
                    ])->values()->all(),
                ])
                ->values()
                ->all();

            if ($questions === []) {
                return;
            }

            $blocks->push([
                'type' => 'group',
                'group_id' => $group->id,
                'group_type' => $group->group_type,
                'title' => $group->title,
                'instructions' => $group->instructions,
                'passage' => $group->passage,
                'sort_order' => (int) $group->sort_order,
                'questions' => $questions,
            ]);
        });

        return $blocks->sortBy('sort_order')->values()->all();
    }

    private function buildStudentBlocks(array $rawBlocks, bool $shuffleQuestions, bool $shuffleOptions): array
    {
        $blocks = collect($rawBlocks)->map(function ($block) use ($shuffleOptions) {
            $questions = collect($block['questions'] ?? [])->map(function ($q) use ($shuffleOptions) {
                $options = collect($q['raw_options'] ?? []);
                if ($shuffleOptions) {
                    $options = $options->shuffle();
                }

                $mappedOptions = $options->values()->map(fn ($opt, int $idx) => [
                    'id' => $opt['id'],
                    'label' => chr(65 + $idx),
                    'option_text' => $opt['option_text'],
                ])->all();

                return [
                    'id' => $q['id'],
                    'question_type' => $q['question_type'],
                    'question_text' => $q['question_text'],
                    'instructions' => $q['instructions'],
                    'marks' => (float) $q['marks'],
                    'diagram_url' => $q['diagram_url'] ?? null,
                    'options' => $mappedOptions,
                ];
            })->all();

            $block['questions'] = $questions;
            return $block;
        });

        if ($shuffleQuestions) {
            $blocks = $blocks->shuffle();
        }

        return $blocks->values()->all();
    }

    private function scoreQuestion(CbtQuestion $question, array $selectedOptionIds, ?string $answerText): array
    {
        if ($question->question_type === 'theory') {
            return ['is_correct' => null, 'score' => 0];
        }

        if ($question->question_type === 'fill_blank') {
            $accepted = collect($question->correct_answer ?? [])
                ->map(fn ($ans) => mb_strtolower(trim((string) $ans)))
                ->filter()
                ->values()
                ->all();
            if ($accepted === []) {
                return ['is_correct' => null, 'score' => 0];
            }
            $given = mb_strtolower(trim((string) $answerText));
            $isCorrect = $given !== '' && in_array($given, $accepted, true);

            return [
                'is_correct' => $isCorrect,
                'score' => $isCorrect ? (float) $question->marks : 0,
            ];
        }

        $correctIds = $question->options->where('is_correct', true)->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $selectedIds = collect($selectedOptionIds)->map(fn ($id) => (int) $id)->sort()->values()->all();
        $isCorrect = $correctIds !== [] && $correctIds === $selectedIds;

        return [
            'is_correct' => $isCorrect,
            'score' => $isCorrect ? (float) $question->marks : 0,
        ];
    }

    public function heartbeat(Request $request): JsonResponse
    {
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

        // Refresh device activity on any active exam attempt owned by this login session
        CbtAttempt::where('student_id', $session->student_id)
            ->where('status', 'in_progress')
            ->get()
            ->each(function (CbtAttempt $att) use ($token) {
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

    public function logout(Request $request): JsonResponse
    {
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
        $reason = $request->input('reason', 'admin_override');
        $adminIdentifier = $request->input('released_by', 'admin_console');

        if (Schema::hasTable('cbt_student_sessions')) {
            CbtStudentSession::where('student_id', $studentId)
                ->where('is_active', true)
                ->update([
                    'is_active' => false,
                    'released_at' => now(),
                    'release_reason' => $reason,
                    'released_by' => $adminIdentifier,
                ]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Student session released successfully. The student may now log in on another computer.',
        ]);
    }
}
