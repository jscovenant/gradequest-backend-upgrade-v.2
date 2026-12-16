<?php

namespace App\Http\Controllers\Api;

use App\Events\ResultPublished;
use App\Http\Controllers\Controller;
use App\Http\Requests\Result\ResolveBatchRequest;
use App\Http\Requests\Result\UpsertStudentResultRequest;
use App\Models\ResultBatch;
use App\Models\ResultTemplateSetting;
use App\Repositories\ResultRepository;
use App\Services\Results\ResultComputeService;
use App\Services\Results\ResultExcelImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

use App\Models\StudentRecord;
use App\Models\StudentResultV2;
use App\Models\Subject;
use App\Models\Term;
use App\Models\User;
use App\Services\Results\SubjectService;
use App\Services\SchoolBillingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use App\Models\TeacherEnrollment;

/**
 * ResultBatchController
 *
 * This controller manages:
 *  - Creating or resolving result batches
 *  - Listing students inside a batch
 *  - Returning result form data (student + subjects + existing result)
 *  - Triggering batch computation (positions, averages, etc.)
 */
class ResultBatchController extends Controller
{
  /**
   * Inject core services:
   *
   * ResultRepository      Ã¢â€ â€™ Handles DB read/write abstraction for results
   * ResultComputeService  Ã¢â€ â€™ Contains batch computation logic (positions, ranking, etc.)
   * SubjectService        Ã¢â€ â€™ Returns subjects based on department (your business rule)
   */
  public function __construct(
    private ResultRepository $repo,
    private ResultComputeService $computeService,
    private SubjectService $subjectService,
    private SchoolBillingService $schoolBillingService
  ) {}

  /**
   * Resolve (or create if not exists) a result batch.
   *
   * A "batch" uniquely represents:
   *  - school_id
   *  - class_id
   *  - term
   *  - session
   *
   * This ensures all students in the same class/term/session
   * are grouped under one batch.
   */



public function resolve(ResolveBatchRequest $request): JsonResponse
{
       $user = $request->user();
    $schoolId = (int) $user->school_id;
    $classId = (int) $request->class_id;

    if (!$schoolId) {
        return response()->json(['message' => 'School not found for this user. Please contact admin.'], 422);
    }

    // ✅ Teacher can only resolve batch for assigned class(es)
    $roleNorm = strtolower((string) ($user->role ?? ''));
    if (in_array($roleNorm, ['teacher', 'class_teacher', 'subject_teacher'], true)) {
        $allowed = TeacherEnrollment::where(function ($q) use ($schoolId) {
                $q->whereIn('school_id', [(int) $schoolId, 0])->orWhereNull('school_id');
            })
            ->where(function ($q) use ($user) {
                $q->where('user_id', $user->id);
                if (Schema::hasColumn('teacher_enrollments', 'teacher_id')) {
                    $q->orWhere('teacher_id', $user->id);
                }
            })
            ->where(function ($q) {
                $q->whereIn('enroll', ['1', 1, true])->orWhereNull('enroll');
            })
            ->where('level_id', $classId)
            ->exists();

        if (!$allowed) {
            return response()->json([
                'message' => 'You are only allowed to enter or upload results for your assigned class(es).'
            ], 403);
        }
    }

    // Principal can only resolve batch for assigned section(s)
    if ($user->isPrincipal()) {
        $assignedSectionIds = $user->getPrincipalAssignedSectionIds();
        if (!empty($assignedSectionIds)) {
            $cls = \App\Models\StudentClass::where('id', $classId)->where('school_id', $schoolId)->first();
            if (!$cls || !in_array((int)$cls->section_id, $assignedSectionIds)) {
                return response()->json([
                    'message' => 'You are not assigned to record or manage results for this section.'
                ], 403);
            }
        }
    }

    $selectedTermName = trim((string) $request->term);

    $termExists = Term::query()
        ->where('school_id', $schoolId)
        ->whereNull('archived_at')
        ->whereRaw('LOWER(name) = ?', [strtolower($selectedTermName)])
        ->exists();

    if (!$termExists) {
        return response()->json([
            'message' => 'The selected term was not found for this school.'
        ], 422);
    }

    $batch = $this->repo->resolveBatch(
        $schoolId,
        (int) $request->class_id,
        $selectedTermName,
        (string) $request->session,
        (int) $user->id
    );

    return response()->json([
        'batch' => $batch,
        'selected_term' => $selectedTermName,
    ]);
}



  /**
   * Show a specific batch by ID.
   */
  public function show(int $batch): JsonResponse
  {
    $data = DB::table('result_batches')->where('id', $batch)->first();

    if (!$data) {
      return response()->json(['message' => 'Batch not found'], 404);
    }

    $user = \Illuminate\Support\Facades\Auth::user();
    if ($user && $user->isPrincipal()) {
      $assigned = $user->getPrincipalAssignedSectionIds();
      if (!empty($assigned)) {
        $cls = \App\Models\StudentClass::where('id', $data->class_id)->where('school_id', $user->school_id)->first();
        if (!$cls || !in_array((int)$cls->section_id, $assigned)) {
          return response()->json(['message' => 'You are not assigned to view results for this section.'], 403);
        }
      }
    }

    return response()->json(['batch' => $data]);
  }

  /**
   * Trigger computation for a batch.
   *
   * This usually:
   *  - Calculates averages
   *  - Assigns positions
   *  - Updates ranking fields
   */
  public function compute(int $batch): JsonResponse
  {
    $user = \Illuminate\Support\Facades\Auth::user();
    if ($user && $user->isPrincipal()) {
      $batchModel = ResultBatch::find($batch);
      if ($batchModel) {
        $assigned = $user->getPrincipalAssignedSectionIds();
        if (!empty($assigned)) {
          $cls = \App\Models\StudentClass::where('id', $batchModel->class_id)->where('school_id', $user->school_id)->first();
          if (!$cls || !in_array((int)$cls->section_id, $assigned)) {
            return response()->json(['message' => 'You are not assigned to compute results for this section.'], 403);
          }
        }
      }
    }

    $summary = $this->computeService->computeBatch($batch);

    return response()->json([
        'message' => 'Batch computed successfully',
        'computed' => $summary,
    ]);
  }

  public function resultImportTemplate(Request $request, ResultBatch $batch, ResultExcelImportService $importService)
  {
    $this->ensureCanEnterBatchResults($request, $batch);

    return $importService->template(
      $batch,
      (string) $request->query('format', 'xls'),
      (string) $request->query('assessment_format', 'ca_exam'),
      $request->query('department_id') ? (int) $request->query('department_id') : null
    );
  }

  public function previewResultImport(Request $request, ResultBatch $batch, ResultExcelImportService $importService): JsonResponse
  {
    $this->ensureCanEnterBatchResults($request, $batch);

    $request->validate([
      'file' => ['required', 'file', 'max:5120'],
      'department_id' => ['nullable', 'integer'],
    ]);

    return response()->json($importService->preview(
      $batch,
      $request->file('file'),
      $request->input('department_id') ? (int) $request->input('department_id') : null
    ));
  }

  public function importResults(Request $request, ResultBatch $batch, ResultExcelImportService $importService): JsonResponse
  {
    $this->ensureCanEnterBatchResults($request, $batch);

    $request->validate([
      'file' => ['required', 'file', 'max:5120'],
      'department_id' => ['nullable', 'integer'],
    ]);

    return response()->json($importService->import(
      $batch,
      $request->file('file'),
      $request->input('department_id') ? (int) $request->input('department_id') : null
    ));
  }

  public function reviewSummary(Request $request, ResultBatch $batch): JsonResponse
  {
    $this->ensureSameSchool($request, $batch);

    return response()->json([
      'batch' => $batch->fresh(),
      'review' => $this->batchReviewSummary($batch),
    ]);
  }

  public function approve(Request $request, ResultBatch $batch): JsonResponse
  {
    $this->ensureCanManageResultPublication($request, $batch);

    $summary = $this->batchReviewSummary($batch);
    if ($summary['completed_students'] === 0) {
      return response()->json([
        'message' => 'No student results have been saved in this batch yet. Teachers must enter and save student results before approval.',
        'review' => $summary,
      ], 422);
    }

    if ($summary['open_high_alerts'] > 0) {
      return response()->json([
        'message' => 'Some result alerts still need review before approval.',
        'review' => $summary,
      ], 422);
    }

    // Auto-compute batch rankings and positions seamlessly before approval
    try {
      $this->computeService->computeBatch($batch);
    } catch (\Throwable $e) {
      \Illuminate\Support\Facades\Log::warning('Auto compute on approval notice: ' . $e->getMessage());
    }

    $batch->forceFill([
      'status' => 'approved',
      'approved_at' => now(),
      'approved_by' => $request->user()->id,
      'review_note' => $request->input('note'),
      'updated_at' => now(),
    ])->save();

    return response()->json([
      'message' => 'Results approved. They are not yet visible to parents and students until published.',
      'batch' => $batch->fresh(),
      'review' => $summary,
    ]);
  }

  public function publish(Request $request, ResultBatch $batch): JsonResponse
  {
    $this->ensureCanManageResultPublication($request, $batch);

    $summary = $this->batchReviewSummary($batch);
    if (! $summary['is_complete']) {
      return response()->json([
        'message' => 'Some students do not have saved results yet. Complete all student results before publishing.',
        'review' => $summary,
      ], 422);
    }

    if (! in_array($batch->status, ['approved', 'published'], true)) {
      return response()->json([
        'message' => 'Approve the results before publishing them.',
        'review' => $summary,
      ], 422);
    }

    if ($summary['open_high_alerts'] > 0) {
      return response()->json([
        'message' => 'Some result alerts still need review before publishing.',
        'review' => $summary,
      ], 422);
    }

    $billingClearance = $summary['billing_clearance'] ?? [];
    if ((int) ($billingClearance['cleared_count'] ?? 0) === 0) {
      return response()->json([
        'status' => 'platform_fee_required',
        'message' => $billingClearance['message'] ?? 'Publishing blocked: SchoolProfit platform fee has not been paid for any student in this batch.',
        'billing_clearance' => $billingClearance,
        'review' => $summary,
      ], 402);
    }

    $batch->forceFill([
      'status' => 'published',
      'published_at' => now(),
      'published_by' => $request->user()->id,
      'review_note' => $request->input('note', $batch->review_note),
      'updated_at' => now(),
    ])->save();

    DB::afterCommit(fn () => ResultPublished::dispatch((int) $batch->id, (int) $batch->school_id));

    $clearedCount = (int) ($billingClearance['cleared_count'] ?? 0);
    $blockedCount = (int) ($billingClearance['blocked_count'] ?? 0);
    $pubMessage = $blockedCount > 0
      ? "Results published. {$clearedCount} cleared student(s) unlocked; {$blockedCount} unpaid student(s) remain locked until their platform fee is settled."
      : 'Results published. Parents and students can now view them.';

    return response()->json([
      'message' => $pubMessage,
      'batch' => $batch->fresh(),
      'review' => $this->batchReviewSummary($batch->fresh()),
      'billing_clearance' => $billingClearance,
    ]);
  }

  public function refreshClearance(Request $request, ResultBatch $batch): JsonResponse
  {
    $this->ensureSameSchool($request, $batch);

    $summary = $this->batchReviewSummary($batch->fresh());

    return response()->json([
      'message' => $summary['billing_clearance']['message'] ?? 'Platform fee clearance refreshed.',
      'batch' => $batch->fresh(),
      'review' => $summary,
      'billing_clearance' => $summary['billing_clearance'] ?? null,
    ]);
  }

  public function reopen(Request $request, ResultBatch $batch): JsonResponse
  {
    $this->ensureCanManageResultPublication($request, $batch);

    $batch->forceFill([
      'status' => 'computed',
      'approved_at' => null,
      'approved_by' => null,
      'published_at' => null,
      'published_by' => null,
      'review_note' => $request->input('note'),
      'updated_at' => now(),
    ])->save();

    return response()->json([
      'message' => 'Results reopened for correction. Parents and students cannot view this batch until it is published again.',
      'batch' => $batch->fresh(),
      'review' => $this->batchReviewSummary($batch->fresh()),
    ]);
  }

  /**
   * Return all students in a given batch.
   *
   * Route model binding is used:
   *   ResultBatch $batch
   */


public function students(Request $request, ResultBatch $batch): JsonResponse
{
  $userSchoolId = (int) ($request->user()?->school_id ?? 0);

  if ($userSchoolId && (int) $batch->school_id !== $userSchoolId) {
    return response()->json(['message' => 'Unauthorized batch access'], 403);
  }

  $billingClearance = $this->schoolBillingService->batchAcademicClearanceSummary(
    (int) $batch->school_id,
    (int) $batch->id,
    (int) $batch->class_id,
    (string) $batch->session,
    (string) $batch->term
  );
  $perStudentClearance = $billingClearance['per_student'] ?? [];

  $studentsQuery = User::query()
    ->where('users.school_id', $batch->school_id)
    ->whereRaw('LOWER(users.role) = ?', ['student'])
    ->where('users.level_id', $batch->class_id)
    ->leftJoin('student_results_v2 as sr', function ($join) use ($batch) {
      $join->on('sr.user_id', '=', 'users.id')
           ->where('sr.batch_id', '=', $batch->id);
    });
  User::applyActiveStudentFilter($studentsQuery, 'users');

  $teacherEnteredSql = StudentResultV2::teacherEnteredWhereSql('sr');

  $students = $studentsQuery
    ->orderBy('users.reg_no')
    ->select([
      'users.id',
      'users.reg_no',
      'users.firstname',
      'users.surname',
      'users.photo',
      'sr.id as student_result_id',
      'sr.updated_at as saved_at',
      DB::raw("CASE WHEN sr.id IS NOT NULL AND ({$teacherEnteredSql}) THEN 1 ELSE 0 END as is_teacher_completed"),
    ])
    ->get()
    ->map(function ($s) use ($perStudentClearance) {
      $completed = !empty($s->student_result_id) && !empty($s->is_teacher_completed);
      $id = (int) $s->id;

      return [
        'id' => $id,
        'reg_no' => $s->reg_no ?? '',
        'firstname' => $s->firstname ?? '',
        'surname' => $s->surname ?? '',
        'photo' => $s->photo_url ?? null,
        'status' => $completed ? 'completed' : 'pending',
        'saved_at' => $completed ? $s->saved_at : null,
        'platform_fee_cleared' => (bool) ($perStudentClearance[$id] ?? false),
      ];
    })
    ->values();

  return response()->json(['data' => $students, 'billing_clearance' => $billingClearance]);
}

private function ensureSameSchool(Request $request, ResultBatch $batch): void
{
  $user = $request->user();

  abort_if(! $user || (int) $batch->school_id !== (int) $user->school_id, 403, 'You are not allowed to access this result batch.');

  if ($user->isPrincipal()) {
    $assignedSectionIds = $user->getPrincipalAssignedSectionIds();
    if (!empty($assignedSectionIds)) {
      $cls = \App\Models\StudentClass::where('id', $batch->class_id)->where('school_id', $user->school_id)->first();
      if (!$cls || !in_array((int)$cls->section_id, $assignedSectionIds)) {
        abort(403, 'You are not assigned to record or manage results for this section.');
      }
    }
  }
}

private function ensureCanEnterBatchResults(Request $request, ResultBatch $batch): void
{
  $this->ensureSameSchool($request, $batch);

  $user = $request->user();
  $role = strtolower((string) ($user->role ?? ''));

  if (in_array($role, ['admin', 'principal', 'super admin', 'super-admin', 'superadmin', 'proprietor', 'owner'], true)) {
    return;
  }

  // Pure subject teachers are strictly prohibited from entering/editing term results
  if ($role === 'subject_teacher') {
    abort(403, 'Subject teachers are not authorized to enter term results. Term result entry is handled exclusively by the assigned Class Teacher.');
  }

  abort_if(! in_array($role, ['teacher', 'class_teacher'], true), 403, 'Only authorized class teachers and administrators can enter results.');

  $assigned = TeacherEnrollment::query()
    ->where(function ($q) use ($batch) {
        $q->whereIn('school_id', [(int) $batch->school_id, 0])->orWhereNull('school_id');
    })
    ->where(function ($q) use ($user) {
        $q->where('user_id', (int) $user->id);
        if (Schema::hasColumn('teacher_enrollments', 'teacher_id')) {
            $q->orWhere('teacher_id', (int) $user->id);
        }
    })
    ->where(function ($q) {
        $q->whereIn('enroll', ['1', 1, true])->orWhereNull('enroll');
    })
    ->where('level_id', (int) $batch->class_id)
    ->exists();

  abort_if(! $assigned, 403, 'You can only enter results for students in your assigned class as an enrolled Class Teacher.');
}

private function ensureCanManageResultPublication(Request $request, ResultBatch $batch): void
{
  $this->ensureSameSchool($request, $batch);

  $role = strtolower(str_replace([' ', '-'], '_', trim((string) $request->user()->role)));
  abort_if(! in_array($role, ['admin', 'owner', 'proprietor', 'school_owner', 'school_admin', 'principal', 'head_teacher', 'headmaster', 'headmistress', 'super_admin', 'platform_staff'], true), 403, 'Only the administrator, proprietor or principal can approve and publish results.');
}

private function batchReviewSummary(ResultBatch $batch): array
{
  $totalStudentsQuery = User::query()
    ->where('users.school_id', $batch->school_id)
    ->whereRaw('LOWER(users.role) = ?', ['student'])
    ->where('users.level_id', $batch->class_id);
  User::applyActiveStudentFilter($totalStudentsQuery, 'users');
  $totalStudents = $totalStudentsQuery
    ->distinct('users.id')
    ->count('users.id');

  $completedStudentsQuery = DB::table('student_results_v2 as sr')
    ->join('users as u', 'u.id', '=', 'sr.user_id')
    ->where('sr.batch_id', $batch->id)
    ->where('u.school_id', $batch->school_id)
    ->whereRaw('LOWER(u.role) = ?', ['student'])
    ->where('u.level_id', $batch->class_id);
  User::applyActiveStudentFilter($completedStudentsQuery, 'u');
  StudentResultV2::applyTeacherEnteredFilter($completedStudentsQuery, 'sr');
  $completedStudents = $completedStudentsQuery
    ->distinct('sr.user_id')
    ->count('sr.user_id');

  $missingStudentsQuery = User::query()
    ->where('users.school_id', $batch->school_id)
    ->whereRaw('LOWER(users.role) = ?', ['student'])
    ->where('users.level_id', $batch->class_id)
    ->activeStudent()
    ->leftJoin('student_results_v2 as sr', function ($join) use ($batch) {
      $join->on('sr.user_id', '=', 'users.id')
           ->where('sr.batch_id', '=', $batch->id);
    });
  StudentResultV2::applyPendingOrCbtOnlyFilter($missingStudentsQuery, 'sr');
  $missingStudents = $missingStudentsQuery
    ->orderBy('users.surname')
    ->orderBy('users.firstname')
    ->limit(20)
    ->get(['users.id', 'users.firstname', 'users.surname', 'users.reg_no']);

  $openAlerts = DB::table('academic_alerts')
    ->where('batch_id', $batch->id)
    ->where('status', 'open')
    ->count();

  $openHighAlerts = DB::table('academic_alerts')
    ->where('batch_id', $batch->id)
    ->where('status', 'open')
    ->whereIn('severity', ['high', 'critical'])
    ->count();

  $missingCount = max(0, $totalStudents - $completedStudents);
  $billingClearance = $this->schoolBillingService->batchAcademicClearanceSummary(
    (int) $batch->school_id,
    (int) $batch->id,
    (int) $batch->class_id,
    (string) $batch->session,
    (string) $batch->term
  );
  $hasPaidStudents = (int) ($billingClearance['cleared_count'] ?? 0) > 0;

  $simpleStatus = match ($batch->status) {
    'draft' => 'Teachers are still entering results.',
    'computed' => 'Results are ready for admin review.',
    'approved' => ! $hasPaidStudents
      ? 'Approved, but publishing is locked until at least the cleared students have settled their SchoolProfit platform fee.'
      : 'Results have been approved and are waiting to be published.',
    'published' => $missingCount > 0
      ? "{$missingCount} student(s) in this class still do not have a result in this published batch."
      : 'Results have been published. Only students with settled platform fees are unlocked.',
    default => 'Result status is unknown.',
  };

  return [
    'status' => $batch->status,
    'total_students' => $totalStudents,
    'completed_students' => $completedStudents,
    'missing_students_count' => $missingCount,
    'missing_students' => $missingStudents,
    'open_alerts' => $openAlerts,
    'open_high_alerts' => $openHighAlerts,
    'is_complete' => $completedStudents > 0,
    'can_approve' => $completedStudents > 0 && $openHighAlerts === 0,
    'can_publish' => in_array($batch->status, ['approved', 'published'], true) && $completedStudents > 0 && $openHighAlerts === 0 && $hasPaidStudents,
    'simple_status' => $simpleStatus,
    'billing_clearance' => $billingClearance,
  ];
}

   /**
     * Best UX: return students + completed/pending status in one call.
     * Pending = student has NO student_results_v2 row for this batch.
     */
 

public function resultForm(int $batchId, int $studentId)
{
    $authUser = request()->user();
    $schoolId = (int) $authUser->school_id;

    if (!$schoolId) {
        return response()->json(['message' => 'School not found for this user.'], 422);
    }

    // Batch MUST belong to this school (align with resolve)
    $batch = ResultBatch::where('school_id', $schoolId)->findOrFail($batchId);

    // Student MUST belong to this school
    $student = User::with(['level', 'department'])
        ->where('school_id', $schoolId)
        ->findOrFail($studentId);

    $this->ensureCanEnterBatchResults(request(), $batch);
    if ((int) $student->level_id !== (int) $batch->class_id) {
        return response()->json([
            'message' => 'This student does not belong to the selected result batch class.',
        ], 403);
    }

    if (! $student->isActiveStudentAccount()) {
        $hasExistingBatchResult = DB::table('student_results_v2')
            ->where('batch_id', $batch->id)
            ->where('user_id', $student->id)
            ->exists();
        if (! $hasExistingBatchResult) {
            return response()->json([
                'message' => 'This student account is inactive/withdrawn/graduated and cannot be entered in new results.',
            ], 403);
        }
    }

    $activeTermName = Term::query()
        ->where('school_id', $schoolId)
        ->whereNull('archived_at')
        ->where('status', 'Active')
        ->orderBy('sort_order', 'asc')
        ->orderBy('id', 'asc')
        ->value('name');

    $billingStatus = $this->schoolBillingService->resultEntryStatus(
        $schoolId,
        $student->id,
        (string) $batch->session,
        (string) $batch->term
    );

    // Subjects offered by this exact student for the batch period.
    $sessionId = DB::table('academic_sessions')
        ->where('school_id', $schoolId)
        ->where('name', (string) $batch->session)
        ->value('id');

    $termId = DB::table('terms')
        ->where('school_id', $schoolId)
        ->where('name', (string) $batch->term)
        ->value('id');

    $subjects = $this->subjectService->subjectsForStudent(
        $student,
        $sessionId ? (int) $sessionId : null,
        $termId ? (int) $termId : null
    );
    $excludedSubjects = $this->subjectService->excludedSubjectsForStudent(
        $student,
        $sessionId ? (int) $sessionId : null,
        $termId ? (int) $termId : null
    );

    $cbtAccess = app(\App\Services\CbtAccessService::class);
    $fullCbtPackage = $cbtAccess->hasFullCbtPackage($schoolId);
    $activeEditionTier = $cbtAccess->activeEditionTier($schoolId);
    $cbtObjectiveScores = $fullCbtPackage
        ? $cbtAccess->studentObjectiveScoresForBatch(
            $schoolId,
            $student,
            (int) $batch->class_id,
            (string) $batch->term,
            (string) $batch->session,
            $subjects
        )
        : [];
    $sectionId = $student->section_id ?: ($student->level?->section_id ?? null);
    $gradingScale = $cbtAccess->resolveGradingScale($schoolId, $sectionId ? (int) $sectionId : null);

    // Existing results
    $existing = $this->repo->getV2StudentResult($batch->id, $student->id);
    $existingPayload = null;

    if ($existing) {
        $rows = $this->repo->getV2StudentResultRows($existing->id);

        $normalizedRows = $rows->map(function ($r) use ($fullCbtPackage, $cbtObjectiveScores) {
            $sid = (int) $r->subject_id;
            $cbtEntry = $fullCbtPackage ? ($cbtObjectiveScores[$sid] ?? null) : null;
            $autoCbtObj = ($cbtEntry && ! empty($cbtEntry['has_attempt']) && $cbtEntry['score'] !== null)
                ? round((float) $cbtEntry['score'], 2)
                : null;

            $savedCbtObj = property_exists($r, 'cbt_obj') && $r->cbt_obj !== null ? round((float) $r->cbt_obj, 2) : null;
            $savedTheory = property_exists($r, 'theory') && $r->theory !== null ? round((float) $r->theory, 2) : null;
            $isAbsent = ($r->grade === 'ABS' || strtolower((string)$r->remark) === 'absent');

            $cbtObj = null;
            $theory = null;
            if ($fullCbtPackage) {
                // Priority: saved cbt_obj (manual entry or previous save) or auto CBT score
                $cbtObj = $savedCbtObj !== null ? $savedCbtObj : $autoCbtObj;
                if ($savedTheory !== null) {
                    $theory = $savedTheory;
                } elseif (! is_null($r->exam) && $cbtObj !== null && (float) $r->exam >= $cbtObj) {
                    $theory = round((float) $r->exam - $cbtObj, 2);
                } elseif (! is_null($r->exam) && $cbtObj === null) {
                    $theory = round((float) $r->exam, 2);
                }
            }

            $examScore = is_null($r->exam) ? null : round((float) $r->exam, 2);
            if ($fullCbtPackage && !$isAbsent && ($cbtObj !== null || $theory !== null)) {
                $examScore = round((float) ($cbtObj ?? 0) + (float) ($theory ?? 0), 2);
            }

            return [
                'subject_id' => $sid,
                'ca' => $r->ca_raw ? json_decode($r->ca_raw, true) : [],
                'ca_total' => isset($r->ca_total) ? (float) $r->ca_total : null,
                'cbt_obj' => $cbtObj,
                'theory' => $theory,
                'exam' => $isAbsent ? 'ABS' : $examScore,
                'total' => is_null($r->total) ? null : round((float) $r->total, 2),
                'grade' => $r->grade,
                'remark' => $r->remark,
                'is_absent' => $isAbsent,
                'subject_position' => $r->subject_position ?? null,
                'carry_over' => $r->carry_over_json ? json_decode($r->carry_over_json, true) : null,
            ];
        });

        $existingPayload = [
            'summary' => [
                'position' => $existing->position,
                'class_teacher' => $existing->class_teacher,
                'class_size' => $existing->class_size,
                'total_grade' => $existing->total_grade,
                'total_average' => $existing->total_average,
                'principal_comment' => $existing->principal_comment,
                'class_teacher_comment' => $existing->class_teacher_comment,
                'general_remark' => $existing->general_remark,
                'meta' => $existing->meta_json ? json_decode($existing->meta_json, true) : [],
            ],
            'results' => $normalizedRows,
        ];
    }

    // Terms ordering (all your sort_order are 0, so ID order matters)
    $terms = Term::query()
        ->where('school_id', $schoolId)
        ->whereNull('archived_at')
        ->orderBy('sort_order', 'asc')
        ->orderBy('id', 'asc')
        ->get(['name', 'sort_order']);

    $termNames = $terms->pluck('name')->values();

    $currentTerm = (string) $batch->term;
    $currentIndex = $termNames->search(fn ($t) => strcasecmp((string) $t, $currentTerm) === 0);

    $previousTerms = [];
    if ($currentIndex !== false) {
        $previousTerms = $termNames->slice(0, $currentIndex)->values()->all();
    }
    if (empty($previousTerms)) {
        if (strcasecmp($currentTerm, 'Third Term') === 0 || str_contains(strtolower($currentTerm), 'third')) {
            $previousTerms = ['First Term', 'Second Term'];
        } elseif (strcasecmp($currentTerm, 'Second Term') === 0 || str_contains(strtolower($currentTerm), 'second')) {
            $previousTerms = ['First Term'];
        }
    }

    // Map student's current subjects by normalized name for robust matching
    $currentSubjectNameToId = [];
    foreach ($subjects as $s) {
        $currentSubjectNameToId[strtolower(trim((string) $s->name))] = (int) $s->id;
    }

    $carryOverPreview = [];
    foreach ($previousTerms as $tName) {
        $tLower = strtolower(trim((string) $tName));

        // 1. Search Result Batches (V2)
        $rows = DB::table('result_batches as rb')
            ->join('student_results_v2 as sr', 'sr.batch_id', '=', 'rb.id')
            ->join('subject_results_v2 as subr', 'subr.student_result_id', '=', 'sr.id')
            ->where('rb.school_id', $schoolId)
            ->where('rb.session', $batch->session)
            ->whereRaw('LOWER(rb.term) = ?', [$tLower])
            ->where('sr.user_id', $student->id)
            ->select(['subr.subject_id', 'subr.total'])
            ->get();

        foreach ($rows as $r) {
            $sid = (int) $r->subject_id;
            $total = is_null($r->total) ? null : (float) $r->total;
            if ($total !== null) {
                $carryOverPreview[$sid] ??= [];
                $carryOverPreview[$sid][$tName] = $total;
            }
        }

        // 2. Fallback to Legacy Tables (first_term_results, second_term_results)
        if (str_contains($tLower, 'first')) {
            $legacyFirst = DB::table('first_term_results as f')
                ->leftJoin('subjects as sub', 'sub.id', '=', 'f.subject_id')
                ->where('f.user_id', $student->id)
                ->where('f.school_id', $schoolId)
                ->select(['f.subject_id', 'sub.name as subject_name', 'f.total'])
                ->get();

            foreach ($legacyFirst as $lr) {
                $tot = is_null($lr->total) ? null : (float) $lr->total;
                if ($tot === null) continue;

                $normName = strtolower(trim((string) $lr->subject_name));
                $targetSid = $currentSubjectNameToId[$normName] ?? (int) $lr->subject_id;

                if (!isset($carryOverPreview[$targetSid][$tName])) {
                    $carryOverPreview[$targetSid] ??= [];
                    $carryOverPreview[$targetSid][$tName] = $tot;
                }
            }
        } elseif (str_contains($tLower, 'second')) {
            $legacySecond = DB::table('second_term_results as s')
                ->leftJoin('subjects as sub', 'sub.id', '=', 's.subject_id')
                ->where('s.user_id', $student->id)
                ->where('s.school_id', $schoolId)
                ->select(['s.subject_id', 'sub.name as subject_name', 's.total'])
                ->get();

            foreach ($legacySecond as $lr) {
                $tot = is_null($lr->total) ? null : (float) $lr->total;
                if ($tot === null) continue;

                $normName = strtolower(trim((string) $lr->subject_name));
                $targetSid = $currentSubjectNameToId[$normName] ?? (int) $lr->subject_id;

                if (!isset($carryOverPreview[$targetSid][$tName])) {
                    $carryOverPreview[$targetSid] ??= [];
                    $carryOverPreview[$targetSid][$tName] = $tot;
                }
            }
        }
    }

    // Dynamic attendance calculation
    $batchTermModel = Term::query()
        ->where('school_id', $schoolId)
        ->where('name', (string) $batch->term)
        ->first();

    $attQuery = DB::table('attendances')
        ->where('school_id', $schoolId)
        ->where('student_id', $student->id);

    if ($batchTermModel && !empty($batchTermModel->start_date) && !empty($batchTermModel->end_date)) {
        $attQuery->whereBetween('date', [$batchTermModel->start_date, $batchTermModel->end_date]);
    }

    $attRows = $attQuery->get(['status']);
    $presentCount = $attRows->whereIn('status', ['present', 'late'])->count();
    $absentCount = $attRows->whereIn('status', ['absent', 'excused'])->count();
    $totalAttDays = $attRows->count();

    $attendanceData = [
        'present' => $presentCount,
        'absent' => $absentCount,
        'total_open' => $totalAttDays,
        'available' => $totalAttDays > 0,
    ];

    if ($existingPayload && $attendanceData['available']) {
        if (empty($existingPayload['summary']['meta']['no_present']) && !isset($existingPayload['summary']['meta']['no_present'])) {
            $existingPayload['summary']['meta']['no_present'] = (string) $presentCount;
        }
        if (empty($existingPayload['summary']['meta']['no_absent']) && !isset($existingPayload['summary']['meta']['no_absent'])) {
            $existingPayload['summary']['meta']['no_absent'] = (string) $absentCount;
        }
        if (empty($existingPayload['summary']['meta']['school_open']) && !isset($existingPayload['summary']['meta']['school_open'])) {
            $existingPayload['summary']['meta']['school_open'] = (string) $totalAttDays;
        }
    }

    return response()->json([
        'batch' => $batch,
        'student' => $student,
        'subjects' => $subjects,
        'excluded_subjects' => $excludedSubjects,
        'term' => $batch->term,
        'session' => $batch->session,
        'existing' => $existingPayload,
        'attendance' => $attendanceData,
        'terms' => $termNames,
        'previous_terms' => $previousTerms,
        'carry_over_preview' => $carryOverPreview,
        'report_column_policy' => $this->resultColumnPolicy($schoolId, (int) $batch->class_id, (string) $batch->term),
        'billing' => $billingStatus,
        'full_cbt_package' => $fullCbtPackage,
        'active_edition_tier' => $activeEditionTier,
        'cbt_objective_scores' => (object) $cbtObjectiveScores,
        'grading_scale' => $gradingScale,
        'warnings' => [],
    ]);
}






private function resultColumnPolicy(int $schoolId, int $classId, string $term): array
{
    $class = \App\Models\StudentClass::find($classId);
    $sectionId = $class?->section_id;
    $setting = ResultTemplateSetting::firstOrCreate(
        ['school_id' => $schoolId],
        ResultTemplateSetting::defaults($schoolId)
    )->normalized();

    $columns = ResultTemplateSetting::DEFAULT_REPORT_COLUMN_OPTIONS;
    $rules = $setting['display_options']['report_column_rules'] ?? [];
    $matched = collect($rules)
        ->filter(function ($rule) use ($sectionId, $term) {
            if (! is_array($rule)) {
                return false;
            }

            $ruleSection = $rule['section_id'] ?? 'all';
            $sectionMatches = $ruleSection === 'all' || (string) $ruleSection === (string) $sectionId;
            $ruleTerm = strtolower(trim((string) ($rule['term'] ?? 'all')));
            $termMatches = $ruleTerm === 'all' || $ruleTerm === strtolower(trim($term));

            return $sectionMatches && $termMatches;
        })
        ->sortBy(function ($rule) {
            $sectionScore = (($rule['section_id'] ?? 'all') === 'all') ? 0 : 2;
            $termScore = strtolower(trim((string) ($rule['term'] ?? 'all'))) === 'all' ? 0 : 1;

            return $sectionScore + $termScore;
        });

    foreach ($matched as $rule) {
        $columns = array_merge($columns, is_array($rule['columns'] ?? null) ? $rule['columns'] : []);
    }

    $isCumulativeTerm = str_contains(strtolower($term), 'third') || str_contains(strtolower($term), 'second');

    return [
        'section_id' => $sectionId,
        'section_name' => $class?->section?->name,
        'term' => $term,
        'columns' => $columns,
        'carry_over_allowed' => (bool) (
            $isCumulativeTerm
            || ($columns['show_first_term'] ?? false)
            || ($columns['show_second_term'] ?? false)
            || ($columns['show_cumulative_total'] ?? false)
            || ($columns['show_cumulative_average'] ?? false)
        ),
    ];
}




}


