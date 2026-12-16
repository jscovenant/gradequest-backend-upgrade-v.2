<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AcademicAlert;
use App\Models\AcademicSession;
use App\Models\Average;
use App\Models\CbtExam;
use App\Models\ResultBatch;
use App\Models\ResultSubmissionMonitor;
use App\Models\SchoolSetting;
use App\Models\StudentClass;
use App\Models\StudentResultV2;
use App\Models\Subject;
use App\Models\TeacherEnrollment;
use App\Models\TeacherSubject;
use App\Models\Term;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AdminMonitoringController extends Controller
{
    /**
     * Unified Teacher Compliance & Whole School Result Progress Overview
     */
    public function overview(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $schoolId = (int) ($user->school_id ?? 0);
        if (!$schoolId) {
            return response()->json(['message' => 'School not found for this user.'], 422);
        }

        $role = strtolower(str_replace([' ', '-'], '_', trim((string) ($user->role ?? ''))));
        $allowedRoles = [
            'admin', 'owner', 'proprietor', 'school_owner', 'school_admin',
            'principal', 'head_teacher', 'headmaster', 'headmistress',
            'operator', 'registrar', 'secretary', 'admin_officer',
            'super_admin', 'platform_staff'
        ];

        if (!in_array($role, $allowedRoles, true)) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        // Resolve current session and term
        $currentSession = AcademicSession::where('school_id', $schoolId)
            ->where(function ($q) {
                $q->where('is_current', 1)->orWhere('status', 'Active');
            })
            ->first();

        $activeTerm = Term::where('school_id', $schoolId)
            ->where(function ($q) {
                $q->where('status', 'active')->orWhere('status', 'Active');
            })
            ->first();

        $sessionName = $request->input('session') ?: ($currentSession?->name ?: '2025/2026');
        $termName = $request->input('term') ?: ($activeTerm?->name ?: 'First Term');

        // Check CBT Package subscription entitlement
        $schoolSetting = SchoolSetting::find($schoolId);
        $activeTier = strtolower((string) ($schoolSetting?->active_edition_tier ?: 'standard_cbt'));
        $cbtPackageEnabled = ($activeTier !== 'basic_result');

        // Fetch all active teachers for this school
        $teachers = User::withRole('teacher')
            ->where('school_id', $schoolId)
            ->select('id', 'firstname', 'surname', 'email', 'phone', 'phone_normalized')
            ->orderBy('firstname')
            ->get();

        // Pre-fetch all classes in school
        $classes = StudentClass::where('school_id', $schoolId)
            ->whereNull('archived_at')
            ->select('id', 'name', 'section_id')
            ->get()
            ->keyBy('id');

        // Pre-count active students per class
        $studentsPerClass = User::where('school_id', $schoolId)
            ->whereRaw('LOWER(role) = ?', ['student'])
            ->activeStudent()
            ->select('level_id', DB::raw('count(*) as count'))
            ->groupBy('level_id')
            ->pluck('count', 'level_id');

        // Pre-fetch all teacher subject assignments
        $teacherSubjects = TeacherSubject::where('school_id', $schoolId)
            ->with(['subject:id,name,section_id,department_id', 'studentClass:id,name'])
            ->get()
            ->groupBy('teacher_id');

        // Pre-fetch all teacher class enrollments (class teachers)
        $teacherEnrollments = TeacherEnrollment::where('school_id', $schoolId)
            ->where('enroll', '1')
            ->with('level:id,name')
            ->get()
            ->groupBy('user_id');

        // Pre-fetch all result batches for this school and period
        $batches = ResultBatch::where('school_id', $schoolId)
            ->where('session', $sessionName)
            ->where('term', $termName)
            ->get();

        $batchByClass = $batches->keyBy('class_id');

        // Pre-fetch open academic alerts per class
        $alerts = AcademicAlert::where('school_id', $schoolId)
            ->where('status', 'open')
            ->select('id', 'class_id', 'subject_id', 'severity', 'title')
            ->get();

        $alertsByClass = $alerts->groupBy('class_id');

        // Pre-fetch CBT exams if package enabled
        $cbtExams = collect([]);
        $cbtTargets = [];
        if ($cbtPackageEnabled) {
            $cbtExams = CbtExam::where('school_id', $schoolId)
                ->with(['subject:id,name', 'class:id,name'])
                ->withCount('questions')
                ->get();
            $cbtTargets = (array) (($schoolSetting?->settings ?? [])['cbt_subject_targets'] ?? []);
        }

        $cbtExamsByTeacher = $cbtExams->groupBy('created_by');
        $cbtExamsBySubject = $cbtExams->groupBy('subject_id');

        // Count of active student results per batch with teacher-entered/computed scores (ignore CBT-only placeholders)
        $batchResultsQuery = DB::table('student_results_v2 as sr')
            ->join('users as u', 'u.id', '=', 'sr.user_id')
            ->whereIn('sr.batch_id', $batches->pluck('id')->all() ?: [0]);
        User::applyActiveStudentFilter($batchResultsQuery, 'u');
        StudentResultV2::applyTeacherEnteredFilter($batchResultsQuery, 'sr');
        $batchResultsCount = $batchResultsQuery
            ->select('sr.batch_id', DB::raw('count(distinct sr.user_id) as total'))
            ->groupBy('sr.batch_id')
            ->pluck('total', 'sr.batch_id');

        // Fallback: check averages table (active students only)
        $averagesQuery = DB::table('averages as a')
            ->join('users as u', 'u.id', '=', 'a.user_id')
            ->where('a.school_id', $schoolId)
            ->where('a.session', $sessionName)
            ->where('a.term', $termName);
        User::applyActiveStudentFilter($averagesQuery, 'u');
        $averagesByClass = $averagesQuery
            ->select('a.class_id', DB::raw('count(distinct a.user_id) as total'))
            ->groupBy('a.class_id')
            ->pluck('total', 'a.class_id');

        // Compile teacher compliance list
        $teacherComplianceList = [];
        $schoolTotalRequired = 0;
        $schoolTotalEntered = 0;
        $completedTeachersCount = 0;
        $inProgressTeachersCount = 0;
        $notStartedTeachersCount = 0;
        $overdueTeachersCount = 0;
        $validationErrorTeachersCount = 0;

        foreach ($teachers as $teacher) {
            $tAssignments = $teacherSubjects->get($teacher->id, collect([]));
            $tEnrollments = $teacherEnrollments->get($teacher->id, collect([]));

            // Extract assigned classes
            $assignedClassIds = collect([]);
            $assignmentsSummary = [];

            foreach ($tAssignments as $asgn) {
                $cId = $asgn->class_id ?: ($asgn->subject?->class_id ?? null);
                if ($cId) {
                    $assignedClassIds->push((int) $cId);
                }
                $assignmentsSummary[] = [
                    'subject_id' => $asgn->subject_id,
                    'subject_name' => $asgn->subject?->name ?: 'Subject #' . $asgn->subject_id,
                    'class_id' => $cId,
                    'class_name' => $asgn->studentClass?->name ?: ($classes[$cId]->name ?? 'All Arms'),
                ];
            }

            foreach ($tEnrollments as $enr) {
                if ($enr->level_id) {
                    $assignedClassIds->push((int) $enr->level_id);
                }
            }

            $assignedClassIds = $assignedClassIds->filter()->unique()->values();

            // Calculate required student records for this teacher
            $teacherRequired = 0;
            $teacherEntered = 0;
            $earliestDeadline = null;
            $isOverdue = false;

            foreach ($assignedClassIds as $cId) {
                $classStudentCount = (int) ($studentsPerClass[$cId] ?? 0);
                $teacherRequired += $classStudentCount;

                $batch = $batchByClass->get($cId);
                $bEntered = 0;
                if ($batch) {
                    $bEntered = (int) ($batchResultsCount[$batch->id] ?? 0);
                    if ($bEntered === 0) {
                        $bEntered = (int) ($averagesByClass[$cId] ?? 0);
                    }
                    if ($batch->submission_deadline) {
                        $dDate = Carbon::parse($batch->submission_deadline);
                        if ($earliestDeadline === null || $dDate->lt($earliestDeadline)) {
                            $earliestDeadline = $dDate;
                        }
                    }
                } else {
                    $bEntered = (int) ($averagesByClass[$cId] ?? 0);
                }
                $teacherEntered += min($classStudentCount, $bEntered);
            }

            // Calculate percentage
            $completionPct = $teacherRequired > 0
                ? round(($teacherEntered / $teacherRequired) * 100, 1)
                : ($teacherEntered > 0 ? 100 : 0);
            $completionPct = min(100, max(0, $completionPct));

            // Determine if overdue
            if ($earliestDeadline && $earliestDeadline->isPast() && $completionPct < 100) {
                $isOverdue = true;
            }

            // Validation errors / alerts
            $teacherAlertsCount = 0;
            foreach ($assignedClassIds as $cId) {
                $teacherAlertsCount += ($alertsByClass->get($cId, collect([])))->count();
            }

            // Determine status
            $status = 'not_started';
            if ($completionPct >= 100) {
                $status = 'completed';
                $completedTeachersCount++;
            } elseif ($isOverdue) {
                $status = 'overdue';
                $overdueTeachersCount++;
            } elseif ($completionPct > 0) {
                $status = 'in_progress';
                $inProgressTeachersCount++;
            } else {
                $status = 'not_started';
                $notStartedTeachersCount++;
            }

            if ($teacherAlertsCount > 0) {
                $validationErrorTeachersCount++;
            }

            // CBT metrics for this teacher
            $cbtData = null;
            if ($cbtPackageEnabled) {
                $cbtQuestionsEntered = 0;
                $cbtQuestionsRequired = 0;
                $cbtOverdue = false;
                $cbtEarliestDeadline = null;
                $teacherCbtSubjects = [];
                $handledSubjectIds = [];

                foreach ($tAssignments as $asgn) {
                    $sId = (int) $asgn->subject_id;
                    if (!$sId || in_array($sId, $handledSubjectIds, true)) {
                        continue;
                    }
                    $handledSubjectIds[] = $sId;

                    $cId = $asgn->class_id ?: ($asgn->subject?->class_id ?? null);
                    $cName = $cId && isset($classes[$cId]) ? $classes[$cId]->name : 'All Classes';

                    $matchingExam = ($cbtExamsBySubject->get($sId, collect([])))
                        ->first(function ($ex) use ($teacher, $cId) {
                            return (int) $ex->created_by === (int) $teacher->id || ($cId && (int) $ex->class_id === (int) $cId);
                        }) ?: ($cbtExamsBySubject->get($sId, collect([])))->first();

                    $qCount = (int) ($matchingExam->questions_count ?? 0);
                    $targetCfg = $cbtTargets[(string) $sId] ?? [];
                    $expected = (int) (
                        $matchingExam?->settings['expected_questions_count']
                        ?? $matchingExam?->settings['target_questions']
                        ?? $targetCfg['expected_questions_count']
                        ?? 40
                    );
                    $expected = max(1, $expected);
                    $outstanding = max(0, $expected - $qCount);

                    $deadlineStr = $matchingExam?->settings['question_entry_deadline']
                        ?? $targetCfg['deadline']
                        ?? ($matchingExam?->ends_at ? Carbon::parse($matchingExam->ends_at)->toDateString() : null);

                    $isSubjOverdue = false;
                    if ($deadlineStr) {
                        $dObj = Carbon::parse($deadlineStr)->endOfDay();
                        if ($cbtEarliestDeadline === null || $dObj->lt($cbtEarliestDeadline)) {
                            $cbtEarliestDeadline = $dObj;
                        }
                        if ($dObj->isPast() && $qCount < $expected) {
                            $isSubjOverdue = true;
                            $cbtOverdue = true;
                        }
                    }

                    $sPct = min(100, round(($qCount / $expected) * 100, 1));
                    $sStatus = $sPct >= 100 ? 'completed' : ($isSubjOverdue ? 'overdue' : ($qCount > 0 ? 'in_progress' : 'not_started'));

                    $cbtQuestionsEntered += $qCount;
                    $cbtQuestionsRequired += $expected;

                    $teacherCbtSubjects[] = [
                        'subject_id' => $sId,
                        'subject_name' => $asgn->subject?->name ?: 'Subject ' . $sId,
                        'class_id' => $cId,
                        'class_name' => $cName,
                        'exam_id' => $matchingExam?->id,
                        'expected_questions' => $expected,
                        'entered_questions' => $qCount,
                        'outstanding_questions' => $outstanding,
                        'completion_percentage' => $sPct,
                        'deadline' => $deadlineStr,
                        'is_overdue' => $isSubjOverdue,
                        'status' => $sStatus,
                    ];
                }

                // Also include any exams created directly by teacher that weren't in subject assignments
                $extraExams = ($cbtExamsByTeacher->get($teacher->id, collect([])))
                    ->reject(fn ($ex) => in_array((int) $ex->subject_id, $handledSubjectIds, true));

                foreach ($extraExams as $ex) {
                    $sId = (int) $ex->subject_id;
                    $qCount = (int) ($ex->questions_count ?? 0);
                    $targetCfg = $cbtTargets[(string) $sId] ?? [];
                    $expected = (int) (
                        $ex->settings['expected_questions_count']
                        ?? $ex->settings['target_questions']
                        ?? $targetCfg['expected_questions_count']
                        ?? 40
                    );
                    $expected = max(1, $expected);
                    $outstanding = max(0, $expected - $qCount);

                    $deadlineStr = $ex->settings['question_entry_deadline']
                        ?? $targetCfg['deadline']
                        ?? ($ex->ends_at ? Carbon::parse($ex->ends_at)->toDateString() : null);

                    $isSubjOverdue = false;
                    if ($deadlineStr) {
                        $dObj = Carbon::parse($deadlineStr)->endOfDay();
                        if ($cbtEarliestDeadline === null || $dObj->lt($cbtEarliestDeadline)) {
                            $cbtEarliestDeadline = $dObj;
                        }
                        if ($dObj->isPast() && $qCount < $expected) {
                            $isSubjOverdue = true;
                            $cbtOverdue = true;
                        }
                    }

                    $sPct = min(100, round(($qCount / $expected) * 100, 1));
                    $sStatus = $sPct >= 100 ? 'completed' : ($isSubjOverdue ? 'overdue' : ($qCount > 0 ? 'in_progress' : 'not_started'));

                    $cbtQuestionsEntered += $qCount;
                    $cbtQuestionsRequired += $expected;

                    $teacherCbtSubjects[] = [
                        'subject_id' => $sId,
                        'subject_name' => $ex->subject?->name ?: 'Subject ' . $sId,
                        'class_id' => $ex->class_id,
                        'class_name' => $ex->class?->name ?: 'Class ' . $ex->class_id,
                        'exam_id' => $ex->id,
                        'expected_questions' => $expected,
                        'entered_questions' => $qCount,
                        'outstanding_questions' => $outstanding,
                        'completion_percentage' => $sPct,
                        'deadline' => $deadlineStr,
                        'is_overdue' => $isSubjOverdue,
                        'status' => $sStatus,
                    ];
                }

                $cbtPct = $cbtQuestionsRequired > 0
                    ? round(($cbtQuestionsEntered / $cbtQuestionsRequired) * 100, 1)
                    : ($cbtQuestionsEntered > 0 ? 100 : 0);
                $cbtPct = min(100, max(0, $cbtPct));

                $cbtStatus = 'not_started';
                if ($cbtPct >= 100 && !empty($teacherCbtSubjects)) {
                    $cbtStatus = 'completed';
                } elseif ($cbtOverdue) {
                    $cbtStatus = 'overdue';
                } elseif ($cbtPct > 0) {
                    $cbtStatus = 'in_progress';
                }

                $cbtData = [
                    'subjects_count' => count($teacherCbtSubjects),
                    'questions_entered' => $cbtQuestionsEntered,
                    'questions_required' => $cbtQuestionsRequired,
                    'questions_outstanding' => max(0, $cbtQuestionsRequired - $cbtQuestionsEntered),
                    'completion_percentage' => $cbtPct,
                    'status' => $cbtStatus,
                    'deadline' => $cbtEarliestDeadline ? $cbtEarliestDeadline->toDateString() : null,
                    'is_overdue' => $cbtOverdue,
                    'subjects' => $teacherCbtSubjects,
                ];
            }

            $schoolTotalRequired += $teacherRequired;
            $schoolTotalEntered += $teacherEntered;

            $teacherComplianceList[] = [
                'teacher_id' => $teacher->id,
                'teacher_name' => trim(($teacher->firstname ?? '') . ' ' . ($teacher->surname ?? '')) ?: 'Teacher #' . $teacher->id,
                'email' => $teacher->email,
                'phone' => $teacher->phone ?: $teacher->phone_normalized,
                'assignments' => $assignmentsSummary,
                'assigned_class_ids' => $assignedClassIds->all(),
                'results' => [
                    'required_records' => $teacherRequired,
                    'entered_records' => $teacherEntered,
                    'completion_percentage' => $completionPct,
                    'status' => $status,
                    'deadline' => $earliestDeadline ? $earliestDeadline->toDateString() : null,
                    'is_overdue' => $isOverdue,
                    'has_validation_errors' => $teacherAlertsCount > 0,
                    'validation_error_count' => $teacherAlertsCount,
                ],
                'cbt' => $cbtData,
            ];
        }

        // Whole school calculations
        $schoolCompletionPct = $schoolTotalRequired > 0
            ? round(($schoolTotalEntered / $schoolTotalRequired) * 100, 1)
            : ($schoolTotalEntered > 0 ? 100 : 0);
        $schoolCompletionPct = min(100, max(0, $schoolCompletionPct));
        $schoolOutstanding = max(0, $schoolTotalRequired - $schoolTotalEntered);

        // Class-level batches list for review, approval, publishing
        $classList = [];
        foreach ($classes as $cls) {
            $stCount = (int) ($studentsPerClass[$cls->id] ?? 0);
            $batch = $batchByClass->get($cls->id);

            $bEntered = 0;
            $bStatus = 'draft';
            $bDeadline = null;
            $bId = null;
            $bIsOverdue = false;
            $bReviewNote = null;

            if ($batch) {
                $bId = $batch->id;
                $bStatus = $batch->status ?: 'draft';
                $bEntered = (int) ($batchResultsCount[$batch->id] ?? 0);
                if ($bEntered === 0) {
                    $bEntered = (int) ($averagesByClass[$cls->id] ?? 0);
                }
                $bReviewNote = $batch->review_note;
                if ($batch->submission_deadline) {
                    $bDeadline = Carbon::parse($batch->submission_deadline)->toDateString();
                    $bIsOverdue = Carbon::parse($batch->submission_deadline)->isPast() && ($bEntered < $stCount || !in_array($bStatus, ['approved', 'published'], true));
                }
            } else {
                $bEntered = (int) ($averagesByClass[$cls->id] ?? 0);
                if ($bEntered > 0) {
                    $bStatus = 'computed';
                }
            }

            $bPct = $stCount > 0 ? round(($bEntered / $stCount) * 100, 1) : ($bEntered > 0 ? 100 : 0);
            $bPct = min(100, max(0, $bPct));

            $classList[] = [
                'class_id' => $cls->id,
                'class_name' => $cls->name,
                'batch_id' => $bId,
                'batch_status' => $bStatus,
                'total_students' => $stCount,
                'entered_students' => $bEntered,
                'completion_percentage' => $bPct,
                'submission_deadline' => $bDeadline,
                'is_overdue' => $bIsOverdue,
                'review_note' => $bReviewNote,
                'alerts_count' => ($alertsByClass->get($cls->id, collect([])))->count(),
            ];
        }

        // Whole-school CBT
        $schoolCbtStats = null;
        if ($cbtPackageEnabled) {
            $totalCbtEntered = 0;
            $totalCbtRequired = 0;
            $overdueCbtCount = 0;
            $completedCbtTeachers = 0;
            $inProgressCbtTeachers = 0;
            $overdueCbtTeachers = 0;
            $notStartedCbtTeachers = 0;

            foreach ($teacherComplianceList as $tc) {
                if (!empty($tc['cbt'])) {
                    $c = $tc['cbt'];
                    $totalCbtEntered += (int) $c['questions_entered'];
                    $totalCbtRequired += (int) $c['questions_required'];
                    if (!empty($c['is_overdue'])) {
                        $overdueCbtTeachers++;
                    }
                    if ($c['status'] === 'completed') {
                        $completedCbtTeachers++;
                    } elseif ($c['status'] === 'in_progress') {
                        $inProgressCbtTeachers++;
                    } elseif ($c['status'] === 'overdue') {
                        // counted above
                    } else {
                        $notStartedCbtTeachers++;
                    }
                    if (!empty($c['subjects'])) {
                        foreach ($c['subjects'] as $sub) {
                            if (!empty($sub['is_overdue'])) {
                                $overdueCbtCount++;
                            }
                        }
                    }
                }
            }

            $overallCbtPct = $totalCbtRequired > 0 ? min(100, round(($totalCbtEntered / $totalCbtRequired) * 100, 1)) : 0;
            $schoolCbtStats = [
                'total_exams' => $cbtExams->count(),
                'total_questions_entered' => $totalCbtEntered,
                'total_questions_required' => $totalCbtRequired,
                'total_questions_outstanding' => max(0, $totalCbtRequired - $totalCbtEntered),
                'completion_percentage' => $overallCbtPct,
                'overdue_count' => $overdueCbtCount,
                'completed_teachers_count' => $completedCbtTeachers,
                'in_progress_teachers_count' => $inProgressCbtTeachers,
                'overdue_teachers_count' => $overdueCbtTeachers,
                'not_started_teachers_count' => $notStartedCbtTeachers,
            ];
        }

        return response()->json([
            'academic_period' => [
                'session' => $sessionName,
                'term' => $termName,
            ],
            'cbt_package_enabled' => $cbtPackageEnabled,
            'whole_school' => [
                'total_required_result_records' => $schoolTotalRequired,
                'total_valid_result_records' => $schoolTotalEntered,
                'result_completion_percentage' => $schoolCompletionPct,
                'total_outstanding_result_records' => $schoolOutstanding,
                'teachers_count' => $teachers->count(),
                'completed_teachers_count' => $completedTeachersCount,
                'in_progress_teachers_count' => $inProgressTeachersCount,
                'not_started_teachers_count' => $notStartedTeachersCount,
                'overdue_teachers_count' => $overdueTeachersCount,
                'validation_error_teachers_count' => $validationErrorTeachersCount,
                'cbt' => $schoolCbtStats,
            ],
            'teachers' => $teacherComplianceList,
            'classes' => $classList,
        ]);
    }

    /**
     * Set, update, or remove optional deadlines for result batches or CBT exams
     */
    public function setDeadline(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $schoolId = (int) ($user->school_id ?? 0);
        $role = strtolower(str_replace([' ', '-'], '_', trim((string) ($user->role ?? ''))));
        $adminRoles = ['admin', 'owner', 'proprietor', 'school_owner', 'school_admin', 'principal', 'head_teacher', 'super_admin', 'platform_staff'];

        if (!in_array($role, $adminRoles, true)) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        $data = $request->validate([
            'type' => ['required', 'string', 'in:result_batch,cbt_exam,class'],
            'target_id' => ['required', 'integer'],
            'deadline' => ['nullable', 'date'],
        ]);

        $deadline = !empty($data['deadline']) ? Carbon::parse($data['deadline'])->endOfDay() : null;

        if ($data['type'] === 'result_batch') {
            $batch = ResultBatch::where('id', $data['target_id'])
                ->where('school_id', $schoolId)
                ->firstOrFail();

            $batch->update(['submission_deadline' => $deadline]);

            ResultSubmissionMonitor::updateOrCreate(
                [
                    'school_id' => $schoolId,
                    'batch_id' => $batch->id,
                    'class_id' => $batch->class_id,
                ],
                [
                    'teacher_id' => $batch->created_by,
                    'term' => $batch->term,
                    'session' => $batch->session,
                    'submission_deadline' => $deadline,
                    'status' => $deadline && $deadline->isPast() ? 'overdue' : 'pending',
                ]
            );

            return response()->json([
                'success' => true,
                'message' => $deadline ? 'Result submission deadline set to ' . $deadline->toDateString() : 'Deadline removed.',
                'target_id' => $batch->id,
                'deadline' => $deadline?->toDateString(),
            ]);
        }

        if ($data['type'] === 'class') {
            $classId = $data['target_id'];
            $batches = ResultBatch::where('school_id', $schoolId)
                ->where('class_id', $classId)
                ->get();

            if ($batches->isEmpty()) {
                $curSession = AcademicSession::where('school_id', $schoolId)->where('is_current', 1)->value('name') ?: '2025/2026';
                $curTerm = Term::where('school_id', $schoolId)->where('status', 'active')->value('name') ?: 'First Term';
                ResultBatch::create([
                    'school_id' => $schoolId,
                    'class_id' => $classId,
                    'session' => $curSession,
                    'term' => $curTerm,
                    'status' => 'draft',
                    'submission_deadline' => $deadline,
                ]);
            } else {
                foreach ($batches as $b) {
                    $b->update(['submission_deadline' => $deadline]);
                }
            }

            return response()->json([
                'success' => true,
                'message' => $deadline ? 'Class deadline set to ' . $deadline->toDateString() : 'Class deadline removed.',
                'class_id' => $classId,
                'deadline' => $deadline?->toDateString(),
            ]);
        }

        if ($data['type'] === 'cbt_exam') {
            $exam = CbtExam::where('id', $data['target_id'])
                ->where('school_id', $schoolId)
                ->firstOrFail();

            $exam->update([
                'ends_at' => $deadline,
                'settings' => array_merge((array) $exam->settings, [
                    'question_entry_deadline' => $deadline?->toDateString(),
                ]),
            ]);

            return response()->json([
                'success' => true,
                'message' => $deadline ? 'CBT question deadline set to ' . $deadline->toDateString() : 'CBT deadline removed.',
                'exam_id' => $exam->id,
                'deadline' => $deadline?->toDateString(),
            ]);
        }

        return response()->json(['message' => 'Invalid target type.'], 422);
    }

    /**
     * Configure CBT Question-Entry Deadline and Expected Question Count per subject
     */
    public function setCbtTarget(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $schoolId = (int) ($user->school_id ?? 0);
        $role = strtolower(str_replace([' ', '-'], '_', trim((string) ($user->role ?? ''))));
        $adminRoles = ['admin', 'owner', 'proprietor', 'school_owner', 'school_admin', 'principal', 'head_teacher', 'super_admin', 'platform_staff'];

        if (!in_array($role, $adminRoles, true)) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        $data = $request->validate([
            'subject_id' => ['required', 'integer'],
            'class_id' => ['nullable', 'integer'],
            'exam_id' => ['nullable', 'integer'],
            'expected_questions_count' => ['required', 'integer', 'min:1', 'max:500'],
            'deadline' => ['nullable', 'date'],
        ]);

        $expectedCount = (int) $data['expected_questions_count'];
        $deadline = !empty($data['deadline']) ? Carbon::parse($data['deadline'])->endOfDay() : null;

        // Persist in SchoolSetting so all exams for this subject inherit the target
        $schoolSetting = SchoolSetting::find($schoolId);
        if ($schoolSetting) {
            $currentSettings = (array) ($schoolSetting->settings ?? []);
            $cbtTargets = (array) ($currentSettings['cbt_subject_targets'] ?? []);
            $cbtTargets[(string) $data['subject_id']] = [
                'expected_questions_count' => $expectedCount,
                'deadline' => $deadline?->toDateString(),
            ];
            $currentSettings['cbt_subject_targets'] = $cbtTargets;
            $schoolSetting->settings = $currentSettings;
            $schoolSetting->save();
        }

        // Update matching CbtExam records
        $examQuery = CbtExam::where('school_id', $schoolId)->where('subject_id', $data['subject_id']);
        if (!empty($data['exam_id'])) {
            $examQuery->where('id', $data['exam_id']);
        } elseif (!empty($data['class_id'])) {
            $examQuery->where('class_id', $data['class_id']);
        }

        $exams = $examQuery->get();
        foreach ($exams as $exam) {
            $examSettings = (array) ($exam->settings ?? []);
            $examSettings['target_questions'] = $expectedCount;
            $examSettings['expected_questions_count'] = $expectedCount;
            if ($deadline) {
                $examSettings['question_entry_deadline'] = $deadline->toDateString();
            } else {
                unset($examSettings['question_entry_deadline']);
            }

            $updateData = ['settings' => $examSettings];
            if ($deadline) {
                $updateData['ends_at'] = $deadline;
            } else {
                $updateData['ends_at'] = null;
            }
            $exam->update($updateData);
        }

        return response()->json([
            'success' => true,
            'message' => 'CBT requirements updated: Expected ' . $expectedCount . ' questions' . ($deadline ? ', Due: ' . $deadline->toDateString() : ', No deadline set'),
            'subject_id' => $data['subject_id'],
            'expected_questions_count' => $expectedCount,
            'deadline' => $deadline?->toDateString(),
        ]);
    }

    /**
     * Preview student results and scores inside a batch for Principal review
     */
    public function batchPreview(Request $request, int $batchId): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $schoolId = (int) ($user->school_id ?? 0);
        $batch = ResultBatch::where('id', $batchId)
            ->where('school_id', $schoolId)
            ->first();

        if (!$batch) {
            return response()->json(['message' => 'Result batch not found.'], 404);
        }

        $className = StudentClass::where('id', $batch->class_id)->value('name') ?: 'Class ' . $batch->class_id;

        $resultUserIds = DB::table('student_results_v2')
            ->where('batch_id', $batch->id)
            ->pluck('user_id')
            ->filter()
            ->all();

        // Fetch active students in this class or with recorded results in batch
        $students = User::where('school_id', $schoolId)
            ->where(function ($q) use ($batch, $resultUserIds) {
                $q->where('level_id', $batch->class_id);
                if (!empty($resultUserIds)) {
                    $q->orWhereIn('id', $resultUserIds);
                }
            })
            ->whereRaw('LOWER(role) = ?', ['student'])
            ->activeStudent()
            ->select('id', 'firstname', 'surname', 'reg_no')
            ->get();

        $teacherEnteredSql = StudentResultV2::teacherEnteredWhereSql('sr');

        // Fetch scores from student_results_v2
        $results = DB::table('student_results_v2 as sr')
            ->where('sr.batch_id', $batch->id)
            ->select('sr.*', DB::raw("({$teacherEnteredSql}) as is_teacher_completed"))
            ->get()
            ->keyBy('user_id');

        // Fetch subject breakdown
        $studentResultIds = $results->pluck('id')->filter()->all();
        $subjectRows = DB::table('subject_results_v2 as sr')
            ->join('subjects as s', 'sr.subject_id', '=', 's.id')
            ->whereIn('sr.student_result_id', $studentResultIds ?: [0])
            ->select('sr.student_result_id', 's.name as subject_name', 'sr.total', 'sr.grade')
            ->get()
            ->groupBy('student_result_id');

        // Fallback: legacy averages
        $legacyAverages = DB::table('averages')
            ->where('school_id', $schoolId)
            ->where('class_id', $batch->class_id)
            ->where('session', $batch->session)
            ->where('term', $batch->term)
            ->get()
            ->keyBy('user_id');

        // Fallback: legacy subject results
        $legacySubjectRows = collect();
        if ($legacyAverages->isNotEmpty()) {
            $termLower = strtolower((string) ($batch->term ?? ''));
            $legacyTable = match (true) {
                str_contains($termLower, 'first') => 'first_term_results',
                str_contains($termLower, 'second') => 'second_term_results',
                default => 'third_term_results',
            };

            if (Schema::hasTable($legacyTable)) {
                $avgIds = $legacyAverages->pluck('id')->filter()->all();
                if (!empty($avgIds)) {
                    $legacySubjectRows = DB::table($legacyTable . ' as tr')
                        ->leftJoin('subjects as s', 'tr.subject_id', '=', 's.id')
                        ->whereIn('tr.average_id', $avgIds)
                        ->select(
                            'tr.average_id',
                            DB::raw('COALESCE(s.name, "Subject") as subject_name'),
                            'tr.total',
                            'tr.grade'
                        )
                        ->get()
                        ->groupBy('average_id');
                }
            }
        }

        $isPlatformSupport = in_array(User::normalizeRole((string) $user->role), ['super_admin', 'platform_staff'], true);
        $billingClearance = $isPlatformSupport
            ? ['per_student' => []]
            : app(\App\Services\SchoolBillingService::class)->batchAcademicClearanceSummary(
                $schoolId,
                (int) $batch->id,
                (int) $batch->class_id,
                (string) $batch->session,
                (string) $batch->term
            );
        $perStudentClearance = $billingClearance['per_student'] ?? [];

        $studentList = $students->map(function ($st) use ($results, $subjectRows, $legacyAverages, $legacySubjectRows, $isPlatformSupport, $perStudentClearance) {
            $r = $results->get($st->id);
            $leg = $legacyAverages->get($st->id);
            $hasResult = ($r !== null && !empty($r->is_teacher_completed)) || $leg !== null;
            $platformCleared = $isPlatformSupport || (bool) ($perStudentClearance[(int) $st->id] ?? false);

            if ($hasResult && ! $platformCleared) {
                return [
                    'student_id' => $st->id,
                    'name' => trim(($st->firstname ?? '') . ' ' . ($st->surname ?? '')) ?: 'Student #' . $st->id,
                    'admission_no' => $st->reg_no ?: 'N/A',
                    'has_result' => true,
                    'platform_fee_cleared' => false,
                    'locked' => true,
                    'lock_reason' => 'SchoolProfit platform fee unpaid',
                    'total_score' => null,
                    'average_score' => '--',
                    'position' => null,
                    'subjects' => [],
                ];
            }

            $subs = [];
            if ($r && isset($subjectRows[$r->id])) {
                $subs = $subjectRows[$r->id]->map(fn ($row) => [
                    'name' => $row->subject_name,
                    'total' => $row->total ?? 0,
                    'grade' => $row->grade ?? '',
                ])->all();
            } elseif ($leg && isset($legacySubjectRows[$leg->id])) {
                $subs = $legacySubjectRows[$leg->id]->map(fn ($row) => [
                    'name' => $row->subject_name,
                    'total' => $row->total ?? 0,
                    'grade' => $row->grade ?? '',
                ])->all();
            }

            $total = $r
                ? ($r->total_score ?? $r->total ?? (!empty($subs) ? array_sum(array_column($subs, 'total')) : 0))
                : ($leg
                    ? ($leg->total_score ?? $leg->total ?? (!empty($subs) ? array_sum(array_column($subs, 'total')) : ($leg->total_average ?? 0)))
                    : 0);

            $avg = $r
                ? ($r->average_score ?? $r->total_average ?? 0)
                : ($leg
                    ? ($leg->total_average ?? $leg->average ?? 0)
                    : 0);

            $pos = $r
                ? ($r->position ?? null)
                : ($leg
                    ? ($leg->position ?? null)
                    : null);

            return [
                'student_id' => $st->id,
                'name' => trim(($st->firstname ?? '') . ' ' . ($st->surname ?? '')) ?: 'Student #' . $st->id,
                'admission_no' => $st->reg_no ?: 'N/A',
                'has_result' => $hasResult,
                'platform_fee_cleared' => $platformCleared,
                'locked' => false,
                'total_score' => $total,
                'average_score' => $avg,
                'position' => $pos,
                'subjects' => $subs,
            ];
        });

        // Validation alerts for this class
        $classAlerts = AcademicAlert::where('school_id', $schoolId)
            ->where('class_id', $batch->class_id)
            ->where('status', 'open')
            ->get(['id', 'severity', 'title', 'message']);

        return response()->json([
            'batch' => [
                'id' => $batch->id,
                'class_id' => $batch->class_id,
                'class_name' => $className,
                'session' => $batch->session,
                'term' => $batch->term,
                'status' => $batch->status ?: 'draft',
                'submission_deadline' => $batch->submission_deadline ? Carbon::parse($batch->submission_deadline)->toDateString() : null,
                'review_note' => $batch->review_note,
                'approved_at' => $batch->approved_at,
                'published_at' => $batch->published_at,
            ],
            'students' => $studentList,
            'summary' => [
                'total_students' => $students->count(),
                'completed_students' => $studentList->where('has_result', true)->count(),
                'open_alerts_count' => $classAlerts->count(),
            ],
            'alerts' => $classAlerts,
        ]);
    }
}
