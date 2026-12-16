<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CbtAnswer;
use App\Models\CbtAttempt;
use App\Models\CbtAttemptEvent;
use App\Models\CbtExam;
use App\Models\CbtQuestion;
use App\Services\Cbt\CbtSessionRecoveryService;
use App\Services\CbtAccessService;
use App\Services\SchoolBillingService;
use App\Services\SchoolFeeAccessPolicyService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CbtStudentExamController extends Controller
{
    public function __construct(
        private readonly CbtAccessService $access,
        private readonly SchoolFeeAccessPolicyService $feeAccessPolicy,
        private readonly SchoolBillingService $billingService,
        private readonly CbtSessionRecoveryService $recovery,
    )
    {
    }

    public function available(Request $request): JsonResponse
    {
        $this->access->ensureCanUse($request->user(), 'online');

        $student = $request->user();

        // Strict security & class isolation: Student must have an active class assigned
        if (! $student->level_id) {
            return response()->json([
                'exams' => [],
                'disabled_notice' => 'You are not assigned to an active class. Please contact your school administrator.',
            ]);
        }

        // If CBT is disabled for this student's class, return empty list
        if ($this->billingService->isClassCbtDisabled((int) $student->school_id, (int) $student->level_id)) {
            return response()->json([
                'exams' => [],
                'disabled_notice' => 'CBT examinations are disabled for your class under the school package configuration.',
            ]);
        }

        // Verify individual student platform fee clearance
        $billingClearance = $this->billingService->studentAcademicClearanceStatus((int) $student->school_id, (int) $student->id);
        if (! ($billingClearance['allowed'] ?? false)) {
            return response()->json([
                'exams' => [],
                'disabled_notice' => ($billingClearance['explanatory_note'] ?? 'SchoolProfit platform fee is unpaid.') . ' Please contact school administration to clear the platform fee before taking CBT exams.',
                'billing_clearance' => $billingClearance,
            ]);
        }

        $tz = 'Africa/Lagos';
        $now = now($tz);
        $today = $now->toDateString();
        $currentTime = $now->format('H:i:s');
        $studentSectionIds = array_values(array_unique(array_filter([
            (int) ($student->section_id ?? 0),
            (int) ($student->level?->section_id ?? 0),
        ])));

        $exams = CbtExam::query()
            ->with(['subject:id,name', 'class:id,name,section_id', 'term:id,name', 'academicSession:id,name', 'schedules'])
            ->withCount('questions')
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
            ->latest('published_at')
            ->get();

        $submittedAttemptsByExam = CbtAttempt::query()
            ->with(['exam.subject', 'exam.class', 'exam.questions', 'student', 'answers.question'])
            ->where('student_id', $student->id)
            ->whereIn('exam_id', $exams->pluck('id')->all() ?: [0])
            ->whereIn('status', ['submitted', 'auto_submitted', 'completed', 'graded'])
            ->orderByDesc('id')
            ->get()
            ->unique('exam_id')
            ->keyBy('exam_id');

        $mappedExams = $exams->map(function (CbtExam $exam) use ($student, $tz, $now, $submittedAttemptsByExam) {
            $schedule = $exam->schedules->first();
            $isOpen = true;
            $isUpcoming = false;
            $isExpired = false;

            if ($schedule) {
                $rawDate = is_string($schedule->exam_date) ? $schedule->exam_date : optional($schedule->exam_date)->toDateString();
                $examDate = substr(trim((string) $rawDate), 0, 10);
                $startsAt = $schedule->starts_at ?: '00:00:00';
                $endsAt = $schedule->ends_at ?: '23:59:59';

                try {
                    $startDt = Carbon::parse("{$examDate} {$startsAt}", $tz);
                    $endDt = Carbon::parse("{$examDate} {$endsAt}", $tz);

                    if ($now->greaterThanOrEqualTo($startDt) && $now->lessThanOrEqualTo($endDt)) {
                        $isOpen = true;
                    } elseif ($now->lessThan($startDt)) {
                        $isOpen = false;
                        $isUpcoming = true;
                    } else {
                        $isOpen = false;
                        $isExpired = true;
                    }
                } catch (\Throwable $e) {
                    $isOpen = true;
                }
            } elseif ($exam->starts_at && $exam->starts_at->isFuture()) {
                $isOpen = false;
                $isUpcoming = true;
            } elseif ($exam->ends_at && $exam->ends_at->isPast()) {
                $isOpen = false;
                $isExpired = true;
            }

            $submittedAttempt = $submittedAttemptsByExam->get($exam->id);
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

            $feeAccess = $this->feeAccessPolicy->cbtAccessStatus(
                (int) $exam->school_id,
                (int) $student->id,
                $exam->academic_session_id ? (int) $exam->academic_session_id : null,
                $exam->term_id ? (int) $exam->term_id : null,
            );

            $billingClearance = $this->billingService->studentAcademicClearanceStatus(
                (int) $exam->school_id,
                (int) $student->id
            );

            $platformCleared = (bool) ($billingClearance['allowed'] ?? false);
            $allowed = (bool) $feeAccess['allowed'] && $platformCleared;
            $message = ! $platformCleared
                ? ($billingClearance['explanatory_note'] ?? 'SchoolProfit platform fee is unpaid. Contact school administration to clear the platform fee.')
                : $feeAccess['message'];

            return $exam->toArray() + [
                'is_open' => $isOpen,
                'is_upcoming' => $isUpcoming,
                'is_expired' => $isExpired,
                'submitted' => $submitted,
                'objective_result' => $submittedAttempt ? $this->access->buildObjectiveResultPayload($submittedAttempt) : null,
                'schedule' => $schedule ? [
                    'exam_date' => substr(is_string($schedule->exam_date) ? $schedule->exam_date : optional($schedule->exam_date)->toDateString(), 0, 10),
                    'starts_at' => $schedule->starts_at,
                    'ends_at' => $schedule->ends_at,
                    'venue' => $schedule->venue,
                    'timezone' => 'Africa/Lagos',
                ] : null,
                'fee_access' => [
                    'allowed' => $allowed,
                    'message' => $message,
                    'required_percent' => $feeAccess['required_percent'],
                    'summary' => $feeAccess['summary'],
                    'platform_fee_cleared' => $platformCleared,
                ],
            ];
        })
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
            'exams' => $mappedExams,
        ]);
    }

    public function start(Request $request, CbtExam $exam): JsonResponse
    {
        $this->ensureStudentCanAccess($request, $exam);

        $student = $request->user();
        $activeAttempt = CbtAttempt::where('exam_id', $exam->id)
            ->where('student_id', $student->id)
            ->where('status', 'in_progress')
            ->latest('id')
            ->first();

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
                        $activeAttempt->update([
                            'device_name' => $request->userAgent(),
                            'ip_address' => $request->ip(),
                            'metadata' => $meta,
                        ]);

                        return response()->json([
                            'message' => 'CBT exam resumed on new computer.',
                            'attempt' => $this->attemptWithAnswersPayload($activeAttempt->fresh()),
                            'exam' => $this->studentExamPayload($exam),
                            'student' => $this->studentPayload($student),
                        ]);
                    }

                    return response()->json([
                        'status' => 'error',
                        'rejection' => [
                            'reason' => 'multiple_device_access',
                            'title' => 'Multiple Device Access Prohibited',
                            'message' => 'This account already has an active examination session on another computer. Wait 90 seconds if that computer switched off, or ask your invigilator to unlock it.',
                        ],
                        'message' => 'This account already has an active examination session on another device. Wait 90 seconds if that computer lost power, or ask an invigilator to unlock your session.',
                    ], 403);
                }

                $meta['last_device_activity_at'] = now()->toIso8601String();
                $activeAttempt->update(['metadata' => $meta]);

                return response()->json([
                    'message' => 'CBT exam resumed.',
                    'attempt' => $this->attemptWithAnswersPayload($activeAttempt->fresh()),
                    'exam' => $this->studentExamPayload($exam),
                    'student' => $this->studentPayload($student),
                ]);
            }

            $newLockToken = Str::random(40);
            $meta['session_lock_token'] = $newLockToken;
            $meta['last_device_activity_at'] = now()->toIso8601String();
            $activeAttempt->update([
                'device_name' => $request->userAgent(),
                'ip_address' => $request->ip(),
                'metadata' => $meta,
            ]);

            return response()->json([
                'message' => 'CBT exam resumed.',
                'attempt' => $this->attemptWithAnswersPayload($activeAttempt->fresh()),
                'exam' => $this->studentExamPayload($exam),
                'student' => $this->studentPayload($student),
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
            'status' => 'in_progress',
            'started_at' => now(),
            'expires_at' => now()->addMinutes((int) $exam->duration_minutes),
            'total_marks' => $objectiveTotalMarks > 0 ? $objectiveTotalMarks : (float) $exam->questions()->sum('marks'),
            'device_name' => $request->userAgent(),
            'ip_address' => $request->ip(),
            'metadata' => [
                'session_lock_token' => $lockToken,
                'last_device_activity_at' => now()->toIso8601String(),
                'created_device' => $request->userAgent(),
                'created_ip' => $request->ip(),
            ],
        ]);

        return response()->json([
            'message' => 'CBT exam started.',
            'attempt' => $this->attemptWithAnswersPayload($attempt),
            'exam' => $this->studentExamPayload($exam),
            'student' => $this->studentPayload($student),
        ], 201);
    }

    public function saveAnswer(Request $request, CbtAttempt $attempt): JsonResponse
    {
        $this->ensureOwnAttempt($request, $attempt);
        abort_unless($attempt->status === 'in_progress', 422, 'This CBT attempt is no longer active.');
        abort_if($attempt->expires_at && $attempt->expires_at->isPast(), 422, 'This CBT attempt has expired. Please submit.');

        if ($lockResp = $this->enforceAttemptDeviceLock($request, $attempt)) {
            return $lockResp;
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
            return response()->json([
                'message' => 'Existing answer kept.',
                'answer' => $existingAnswer,
            ]);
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

        return response()->json([
            'message' => 'Answer saved.',
            'answer' => $answer,
        ]);
    }

    public function completeObjective(Request $request, CbtAttempt $attempt): JsonResponse
    {
        $this->ensureOwnAttempt($request, $attempt);
        abort_unless($attempt->status === 'in_progress', 422, 'This CBT attempt is no longer active.');

        if ($lockResp = $this->enforceAttemptDeviceLock($request, $attempt)) {
            return $lockResp;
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
            'attempt' => $attempt,
            'objective_score' => (float) $attempt->score,
            'objective_total_marks' => (float) $attempt->total_marks,
        ]);
    }

    public function submit(Request $request, CbtAttempt $attempt): JsonResponse
    {
        $this->ensureOwnAttempt($request, $attempt);
        abort_unless($attempt->status === 'in_progress', 422, 'This CBT attempt has already been submitted.');

        if ($lockResp = $this->enforceAttemptDeviceLock($request, $attempt)) {
            return $lockResp;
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
            'attempt' => $attempt,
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

    public function heartbeat(Request $request, CbtAttempt $attempt): JsonResponse
    {
        $this->ensureOwnAttempt($request, $attempt);
        if ($attempt->status !== 'in_progress') {
            return response()->json(['status' => 'ended', 'attempt_status' => $attempt->status], 409);
        }

        if ($lockResp = $this->enforceAttemptDeviceLock($request, $attempt)) {
            return $lockResp;
        }

        return response()->json(['status' => 'ok', 'last_device_activity_at' => now()->toIso8601String()]);
    }

    private function attemptWithAnswersPayload(CbtAttempt $attempt): array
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

        return array_merge($attempt->toArray(), [
            'session_lock_token' => $meta['session_lock_token'] ?? null,
            'saved_answers' => $savedAnswers,
        ]);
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

    private function hasActiveRecoveryWindow(CbtExam $exam, \App\Models\User $student, ?CbtAttempt $activeAttempt = null): bool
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

    public function logEvent(Request $request, CbtAttempt $attempt): JsonResponse
    {
        $this->ensureOwnAttempt($request, $attempt);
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

    private function ensureStudentCanAccess(Request $request, CbtExam $exam): void
    {
        $this->access->ensureCanUse($request->user(), 'online');
        $student = $request->user();

        abort_unless((int) $exam->school_id === (int) $student->school_id, 403);
        abort_unless($student->isStudent() || strcasecmp((string) $student->role, 'student') === 0, 403, 'Only students can take CBT exams.');
        abort_unless($exam->status === 'published', 422, 'This CBT exam is not available.');

        // Enforce class-level CBT restriction
        if ($student->level_id && $this->billingService->isClassCbtDisabled((int) $exam->school_id, (int) $student->level_id)) {
            $className = $student->level?->name ?? 'your class';
            abort(403, "CBT examinations are disabled for {$className} under the school package configuration.");
        }

        if ($exam->class_id && $this->billingService->isClassCbtDisabled((int) $exam->school_id, (int) $exam->class_id)) {
            abort(403, 'CBT examinations are disabled for this exam class.');
        }

        $activeAttempt = CbtAttempt::where('exam_id', $exam->id)
            ->where('student_id', $student->id)
            ->where('status', 'in_progress')
            ->latest('id')
            ->first();
        $hasRecoveryWindow = $this->hasActiveRecoveryWindow($exam, $student, $activeAttempt);

        $tz = 'Africa/Lagos';
        $nowLocal = now($tz);
        $schedule = $exam->schedules->first();
        if (! $hasRecoveryWindow) {
            if ($schedule) {
                $rawDate = is_string($schedule->exam_date) ? $schedule->exam_date : optional($schedule->exam_date)->toDateString();
                $examDate = substr(trim((string) $rawDate), 0, 10);
                $startsAt = $schedule->starts_at ?: '00:00:00';
                $endsAt = $schedule->ends_at ?: '23:59:59';

                try {
                    $startDt = Carbon::parse("{$examDate} {$startsAt}", $tz);
                    $endDt = Carbon::parse("{$examDate} {$endsAt}", $tz);

                    abort_if($nowLocal->lessThan($startDt), 422, 'This CBT exam has not started yet.');
                    abort_if($nowLocal->greaterThan($endDt), 422, 'This CBT exam has ended.');
                } catch (\Throwable $e) {
                    // fall through
                }
            } elseif ($exam->starts_at && $exam->starts_at->isFuture()) {
                abort(422, 'This CBT exam has not started.');
            } elseif ($exam->ends_at && $exam->ends_at->isPast()) {
                abort(422, 'This CBT exam has ended.');
            }
        }

        $feeBlock = $this->feeAccessPolicy->assertCbtAccess(
            (int) $exam->school_id,
            (int) $student->id,
            $exam->academic_session_id ? (int) $exam->academic_session_id : null,
            $exam->term_id ? (int) $exam->term_id : null,
        );

        abort_if($feeBlock, 403, $feeBlock['message'] ?? 'Access denied. Complete the required school fee payment before starting this exam.');

        $billingClearance = $this->billingService->studentAcademicClearanceStatus(
            (int) $exam->school_id,
            (int) $student->id
        );
        abort_if(! ($billingClearance['allowed'] ?? false), 402, 'Access denied. ' . ($billingClearance['explanatory_note'] ?? 'SchoolProfit platform fee is unpaid.') . ' Please contact school administration to clear the platform fee before taking CBT exams.');

        // Strict security & class isolation: Verify student belongs to exam's assigned class
        abort_unless($student->level_id && (int) $exam->class_id === (int) $student->level_id, 403, 'This CBT exam is not assigned to your class.');

        if ($exam->section_id) {
            $studentSectionIds = array_values(array_unique(array_filter([
                (int) ($student->section_id ?? 0),
                (int) ($student->level?->section_id ?? 0),
            ])));
            abort_unless(in_array((int) $exam->section_id, $studentSectionIds, true), 403, 'This CBT exam is not assigned to your section.');
        }

        if ($exam->department_id) {
            abort_unless((int) $exam->department_id === (int) $student->department_id, 403, 'This CBT exam is not assigned to your department.');
        }
    }

    private function ensureOwnAttempt(Request $request, CbtAttempt $attempt): void
    {
        abort_unless((int) $attempt->student_id === (int) $request->user()->id, 403);
        abort_unless((int) $attempt->school_id === (int) $request->user()->school_id, 403);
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

    private function studentPayload($student): array
    {
        $student->loadMissing(['level:id,name', 'section:id,name', 'department:id,name']);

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
            unset($block['raw_blocks']);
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
}
