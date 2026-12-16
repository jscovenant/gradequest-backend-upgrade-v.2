<?php

namespace App\Services\Results;

use App\Models\AcademicSession;
use App\Models\ResultBatch;
use App\Models\ResultSubmissionMonitor;
use App\Models\StudentResultV2;
use App\Models\TeacherEnrollment;
use App\Models\Term;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ResultSubmissionMonitorService
{
    public function __construct(
        private SubjectService $subjectService
    ) {}

    public function refreshBatch(int $batchId): ResultSubmissionMonitor
    {
        $batch = ResultBatch::findOrFail($batchId);

        $teacherId = TeacherEnrollment::query()
            ->where('school_id', $batch->school_id)
            ->where('level_id', $batch->class_id)
            ->where('enroll', 1)
            ->value('user_id');

        $academicSessionId = $batch->session
            ? AcademicSession::where('school_id', $batch->school_id)
                ->where('name', $batch->session)
                ->value('id')
            : null;

        $termId = $batch->term
            ? Term::where('school_id', $batch->school_id)
                ->where('name', $batch->term)
                ->value('id')
            : null;

        $students = User::query()
            ->with(['level.section', 'department'])
            ->where('school_id', $batch->school_id)
            ->whereRaw('LOWER(role) = ?', ['student'])
            ->where('level_id', $batch->class_id)
            ->activeStudent()
            ->get();

        $expectedStudents = $students->count();
        $completedStudents = 0;
        $expectedSubjectRows = 0;
        $completedSubjectRows = 0;

        $studentBreakdown = [];

        foreach ($students as $student) {
            $expectedSubjects = $this->getExpectedSubjects(
                $student,
                $academicSessionId ? (int) $academicSessionId : null,
                $termId ? (int) $termId : null
            );
            $expectedSubjectIds = $expectedSubjects
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();

            $studentResult = DB::table('student_results_v2')
                ->where('batch_id', $batch->id)
                ->where('user_id', $student->id)
                ->first();

            if (!$studentResult) {
                $expectedCount = count($expectedSubjectIds);
                $expectedSubjectRows += $expectedCount;

                $studentBreakdown[] = [
                    'student_id' => $student->id,
                    'student_name' => trim(($student->firstname ?? '') . ' ' . ($student->surname ?? '')),
                    'expected_subjects' => $expectedCount,
                    'filled_subjects' => 0,
                    'complete' => false,
                    'reason' => 'student_result_missing',
                ];
                continue;
            }

            $subjectRows = DB::table('subject_results_v2')
                ->where('student_result_id', $studentResult->id)
                ->get();

            $explicitNotOfferingIds = $subjectRows
                ->filter(fn ($row) => !empty($row->not_offering))
                ->pluck('subject_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $effectiveExpectedIds = array_values(array_diff($expectedSubjectIds, $explicitNotOfferingIds));
            $expectedCount = count($effectiveExpectedIds);
            $expectedSubjectRows += $expectedCount;

            $filledRows = empty($effectiveExpectedIds)
                ? collect()
                : $subjectRows->filter(function ($row) use ($effectiveExpectedIds) {
                    if (!empty($row->not_offering)) {
                        return false;
                    }
                    if (!in_array((int) $row->subject_id, $effectiveExpectedIds, true)) {
                        return false;
                    }

                    return $this->rowHasMeaningfulScore($row);
                });

            $filledCount = $filledRows->count();
            $completedSubjectRows += $filledCount;

            $isComplete = $expectedCount > 0 && $filledCount >= $expectedCount;

            if ($isComplete) {
                $completedStudents++;
            }

            $studentBreakdown[] = [
                'student_id' => $student->id,
                'student_name' => trim(($student->firstname ?? '') . ' ' . ($student->surname ?? '')),
                'expected_subjects' => $expectedCount,
                'filled_subjects' => $filledCount,
                'complete' => $isComplete,
                'reason' => $isComplete ? null : 'subject_rows_incomplete',
            ];
        }

        $pendingStudents = max(0, $expectedStudents - $completedStudents);

        $status = 'pending';
        if ($expectedStudents > 0 && $completedStudents === $expectedStudents) {
            $status = 'complete';
        } elseif ($completedStudents > 0) {
            $status = 'partial';
        }

        if ($batch->submission_deadline && now()->toDateString() > $batch->submission_deadline && $status !== 'complete') {
            $status = 'overdue';
        }

        return ResultSubmissionMonitor::updateOrCreate(
            ['batch_id' => $batch->id],
            [
                'school_id' => $batch->school_id,
                'class_id' => $batch->class_id,
                'teacher_id' => $teacherId,
                'term' => $batch->term,
                'session' => $batch->session,
                'expected_students_count' => $expectedStudents,
                'completed_students_count' => $completedStudents,
                'pending_students_count' => $pendingStudents,
                'expected_subject_rows_count' => $expectedSubjectRows,
                'completed_subject_rows_count' => $completedSubjectRows,
                'submission_deadline' => $batch->submission_deadline,
                'status' => $status,
                'last_scanned_at' => now(),
                'meta_json' => [
                    'batch_status' => $batch->status,
                    'student_breakdown' => $studentBreakdown,
                ],
            ]
        );
    }

    private function getExpectedSubjects(User $student, ?int $academicSessionId, ?int $termId): Collection
    {
        $subjects = $this->subjectService->subjectsForStudent($student, $academicSessionId, $termId);

        return $subjects instanceof Collection ? $subjects : collect($subjects);
    }

    private function rowHasMeaningfulScore(object $row): bool
    {
        return StudentResultV2::hasTeacherEnteredSubjectScore($row);
    }
}