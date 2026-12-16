<?php

namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

use App\Models\StudentClass;
use App\Models\Term;
use App\Models\AcademicSession; // or Session (adjust if needed)
use App\Models\Department;
use App\Models\Section;
use App\Models\TeacherEnrollment;
use App\Models\TeacherSubject;
use Illuminate\Support\Facades\Schema;

class FilterSetupController extends Controller
{
    /**
     * Get student classes for logged-in school
     */
    public function studentClasses(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['classes' => []], 401);
        }

        $schoolId = $user->school_id;

        $query = StudentClass::where('school_id', $schoolId)
            ->whereNull('archived_at')
            ->orderBy('name');

        // ✅ If Teacher: strictly only classes assigned to this teacher
        $roleNorm = strtolower((string) ($user->role ?? ''));
        $enrolledLevelIds = [];
        $isTeacherRole = in_array($roleNorm, ['teacher', 'class_teacher', 'subject_teacher'], true);

        if ($isTeacherRole) {
            $enrolledLevelIds = TeacherEnrollment::where(function ($q) use ($schoolId) {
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
                ->pluck('level_id')
                ->filter()
                ->unique()
                ->values()
                ->toArray();

            $isSubjectOnly = ($roleNorm === 'subject_teacher');
            if ($isSubjectOnly) {
                if (!empty($enrolledLevelIds)) {
                    $query->whereIn('id', $enrolledLevelIds);
                } else {
                    $query->whereRaw('1 = 0'); // Subject teachers have 0 class teacher classes for result entry
                }
            } else {
                $query->whereIn('id', $enrolledLevelIds ?: [0]);
            }
        }

        $classes = $query->with('section:id,name')->get(['id', 'name', 'section_id']);

        $isClassTeacher = !$isTeacherRole || (!empty($enrolledLevelIds) && $roleNorm !== 'subject_teacher');
        $hasSubjectAssignments = TeacherSubject::where('teacher_id', (int) $user->id)->exists();

        return response()->json([
            'classes' => $classes,
            'user_role' => $user->role,
            'is_class_teacher' => $isClassTeacher,
            'has_subject_assignments' => $hasSubjectAssignments,
        ]);
    }

    /**
     * Get terms (can be school specific or global)
     */
    public function terms(Request $request)
    {
        $schoolId = $request->user()->school_id;

        $terms = Term::where('school_id', $schoolId)
            ->whereNull('archived_at')
            ->orderByRaw("CASE WHEN LOWER(COALESCE(status, '')) = 'active' THEN 0 ELSE 1 END")
            ->orderBy('id')
            ->get(['id', 'name', 'status']);

        return response()->json($terms);
    }

    /**
     * Get academic sessions
     */
    public function academicSessions(Request $request)
    {
        $schoolId = $request->user()->school_id;

        $sessions = AcademicSession::where('school_id', $schoolId)
            ->whereNull('archived_at')
            ->orderByDesc('is_current')
            ->orderByDesc('id')
            ->get(['id', 'name', 'is_current']);

        return response()->json($sessions);
    }

    /**
     * Optional: departments
     */
    public function departments(Request $request)
    {
        $schoolId = $request->user()->school_id;

        $departments = Department::where('school_id', $schoolId)
            ->whereNull('archived_at')
            ->orderBy('name')
            ->get(['id', 'name']);

        return response()->json($departments);
    }

    /**
     * Optional: sections
     */
    public function sections(Request $request)
    {
        $schoolId = $request->user()->school_id;

        $sections = Section::where('school_id', $schoolId)
            ->whereNull('archived_at')
            ->orderBy('name')
            ->get(['id', 'name']);

        return response()->json($sections);
    }
}
