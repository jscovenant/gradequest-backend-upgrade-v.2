<?php

namespace App\Http\Controllers\Backend;

use App\Events\AttendanceMarked;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\User;
use App\Models\Attendance;
use App\Models\StudentClass;
use App\Models\TeacherEnrollment;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Services\AcademicWeekService;
use Carbon\CarbonImmutable;

class AttendanceController extends Controller
{
    public function __construct(private AcademicWeekService $academicWeeks)
    {
    }
    /**
     * Check if role has administrative privileges
     */
    private function isAdminRole(?string $role): bool
    {
        $norm = strtolower(str_replace(['-', '_', ' '], '', (string) $role));
        return in_array($norm, [
            'admin',
            'superadmin',
            'proprietor',
            'principal',
            'operator',
            'schooloperator',
            'director',
            'bursar',
        ], true);
    }

    /**
     * Check if role is teacher
     */
    private function isTeacherRole(?string $role): bool
    {
        $norm = strtolower(str_replace(['-', '_', ' '], '', (string) $role));
        return in_array($norm, [
            'teacher',
            'classteacher',
            'subjectteacher',
        ], true);
    }

    /**
     * Return classes the logged-in user can take attendance for.
     * - admin, proprietor, principal, operator: all unarchived classes in school
     * - teacher: assigned class(es) from TeacherEnrollment or teacher_subjects, with fallback to all classes
     */
    public function classes()
    {
        $auth = Auth::user();
        $schoolId = $auth->school_id;
        $role = $auth->role;

        $isAdmin = $this->isAdminRole($role);
        $isTeacher = $this->isTeacherRole($role);

        if (!$isAdmin && !$isTeacher) {
            return response()->json([
                'role' => 'other',
                'default_class_id' => null,
                'classes' => [],
            ]);
        }

        if ($isAdmin) {
            $classes = StudentClass::where('school_id', $schoolId)
                ->whereNull('archived_at')
                ->orderBy('name')
                ->get(['id', 'name']);

            return response()->json([
                'role' => 'admin',
                'default_class_id' => $classes->first()?->id ?? null,
                'classes' => $classes,
                'academic_calendar' => $this->academicWeeks->contextForSchool((int) $schoolId),
            ]);
        }

        $roleNorm = strtolower((string) ($auth->role ?? ''));
        if ($roleNorm === 'subject_teacher') {
            return response()->json([
                'role' => 'subject_teacher',
                'default_class_id' => null,
                'classes' => [],
                'is_class_teacher' => false,
                'message' => 'Attendance roll-call is managed exclusively by assigned Class Teachers (Form Masters).',
                'academic_calendar' => $this->academicWeeks->contextForSchool((int) $schoolId),
            ]);
        }

        // For Teacher: check active enrollments in TeacherEnrollment (Class Teachers only)
        $enrolledLevelIds = TeacherEnrollment::where(function ($q) use ($auth) {
                $q->where('user_id', $auth->id);
                if (\Illuminate\Support\Facades\Schema::hasColumn('teacher_enrollments', 'teacher_id')) {
                    $q->orWhere('teacher_id', $auth->id);
                }
            })
            ->where(function ($q) use ($schoolId) {
                $q->whereIn('school_id', [(int) $schoolId, 0])->orWhereNull('school_id');
            })
            ->where(function ($q) {
                $q->whereIn('enroll', ['1', 1, true])->orWhereNull('enroll');
            })
            ->pluck('level_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $classes = StudentClass::where('school_id', $schoolId)
            ->whereNull('archived_at')
            ->whereIn('id', $enrolledLevelIds)
            ->orderBy('name')
            ->get(['id', 'name']);

        $defaultClassId = $classes->first()?->id ?? null;

        return response()->json([
            'role' => $auth->role,
            'default_class_id' => $defaultClassId,
            'classes' => $classes,
            'is_class_teacher' => $classes->isNotEmpty(),
            'academic_calendar' => $this->academicWeeks->contextForSchool((int) $schoolId),
        ]);
    }

    /**
     * Fetch students by class + their attendance for a given date
     * - teacher can only query their assigned class (if assigned)
     * - admin/proprietor/principal can query any unarchived class in school
     */
    /**
     * Authorize class attendance access for admins or enrolled Class Teachers.
     */
    private function authorizeClassAttendanceAccess(User $auth, int $schoolId, int $classId, string $action = 'view'): void
    {
        $isAdmin = $this->isAdminRole($auth->role);
        $isTeacher = $this->isTeacherRole($auth->role);

        abort_unless($isAdmin || $isTeacher, 403, "Unauthorized to {$action} attendance.");

        $classExistsInSchool = StudentClass::where('school_id', $schoolId)
            ->whereNull('archived_at')
            ->where('id', $classId)
            ->exists();

        abort_unless($classExistsInSchool, 404, 'Class not found for your school.');

        if ($isTeacher && ! $isAdmin) {
            $roleNorm = strtolower((string) ($auth->role ?? ''));
            abort_if(
                $roleNorm === 'subject_teacher',
                403,
                'Attendance roll-call is reserved for the assigned Class Teacher.'
            );

            $enrolledLevelIds = TeacherEnrollment::where(function ($q) use ($auth) {
                    $q->where('user_id', $auth->id);
                    if (\Illuminate\Support\Facades\Schema::hasColumn('teacher_enrollments', 'teacher_id')) {
                        $q->orWhere('teacher_id', $auth->id);
                    }
                })
                ->where(function ($q) use ($schoolId) {
                    $q->whereIn('school_id', [(int) $schoolId, 0])->orWhereNull('school_id');
                })
                ->where(function ($q) {
                    $q->whereIn('enroll', ['1', 1, true])->orWhereNull('enroll');
                })
                ->pluck('level_id')
                ->filter()
                ->unique()
                ->values()
                ->all();

            abort_unless(
                in_array($classId, array_map('intval', $enrolledLevelIds), true),
                403,
                'You are not assigned as the Class Teacher for this class.'
            );
        }
    }

    private function activeClassStudentsQuery(int $schoolId, int $classId)
    {
        return User::withRole('student')
            ->where('school_id', $schoolId)
            ->where('level_id', $classId)
            ->where('status', 1)
            ->where(function ($q) {
                $q->whereNull('student_status')->orWhere('student_status', 'active');
            })
            ->select(['id', 'firstname', 'surname', 'reg_no', 'photo', 'level_id', 'school_id'])
            ->orderBy('surname')
            ->orderBy('firstname');
    }

    public function index(Request $request)
    {
        $auth = Auth::user();
        $schoolId = (int) $auth->school_id;

        $request->validate([
            'class_id' => 'required|integer|exists:student_classes,id',
            'date'     => 'nullable|date',
            'week_number' => 'required|integer|min:1',
        ]);

        $classId = (int) $request->query('class_id');
        $date    = $request->query('date') ?? now('Africa/Lagos')->toDateString();
        $this->validateAcademicWeek($schoolId, $date, (int) $request->query('week_number'));
        $this->authorizeClassAttendanceAccess($auth, $schoolId, $classId, 'view');

        $students = $this->activeClassStudentsQuery($schoolId, $classId)
            ->with([
                'attendances' => function ($q) use ($date, $classId) {
                    $q->whereDate('date', $date)->where('class_id', $classId);
                },
            ])
            ->get();

        return response()->json($students->map(fn (User $student) => [
            'id' => $student->id,
            'firstname' => $student->firstname,
            'surname' => $student->surname,
            'reg_no' => $student->reg_no,
            'photo' => $student->photo,
            'attendances' => $student->attendances->map(fn (Attendance $attendance) => [
                'status' => $attendance->status,
                'remarks' => $attendance->remarks,
            ])->values(),
        ])->values());
    }

    /**
     * Weekly (Monday–Friday) attendance register & per-day summary for a class and academic week.
     */
    public function weekly(Request $request)
    {
        $auth = Auth::user();
        $schoolId = (int) $auth->school_id;

        $validated = $request->validate([
            'class_id' => 'required|integer|exists:student_classes,id',
            'week_number' => 'required|integer|min:1',
        ]);

        $classId = (int) $validated['class_id'];
        $weekNumber = (int) $validated['week_number'];

        $this->authorizeClassAttendanceAccess($auth, $schoolId, $classId, 'view');

        $context = $this->academicWeeks->contextForSchool($schoolId);
        abort_unless($context['configured'], 422, 'Set the academic session start and end dates before viewing attendance.');

        $week = collect($context['weeks'] ?? [])->firstWhere('number', $weekNumber);
        abort_unless($week !== null, 422, 'The selected academic week does not exist for this session.');

        $schoolDays = collect($week['school_days'] ?? []);
        $dayDates = $schoolDays->pluck('date')->values()->all();

        $students = $this->activeClassStudentsQuery($schoolId, $classId)->get();
        $studentIds = $students->pluck('id')->all();

        $recordsByStudentAndDate = [];
        if ($studentIds !== [] && $dayDates !== []) {
            $records = Attendance::query()
                ->where('class_id', $classId)
                ->whereIn('student_id', $studentIds)
                ->whereIn(DB::raw('DATE(date)'), $dayDates)
                ->get(['student_id', 'date', 'status', 'remarks']);

            foreach ($records as $rec) {
                $dateKey = substr((string) $rec->date, 0, 10);
                $recordsByStudentAndDate[(int) $rec->student_id][$dateKey] = [
                    'status' => $rec->status,
                    'remarks' => $rec->remarks,
                ];
            }
        }

        $totalStudents = $students->count();
        $enrichedDays = $schoolDays->map(function (array $day) use ($students, $recordsByStudentAndDate, $totalStudents) {
            $d = $day['date'];
            $counts = ['present' => 0, 'absent' => 0, 'late' => 0, 'excused' => 0];
            $markedCount = 0;

            foreach ($students as $stu) {
                $entry = $recordsByStudentAndDate[(int) $stu->id][$d] ?? null;
                if ($entry && isset($counts[$entry['status']])) {
                    $counts[$entry['status']]++;
                    $markedCount++;
                }
            }

            return $day + [
                'total_students' => $totalStudents,
                'marked_count' => $markedCount,
                'is_marked' => $markedCount > 0,
                'counts' => $counts,
            ];
        })->values();

        $studentRows = $students->map(function (User $stu) use ($schoolDays, $recordsByStudentAndDate) {
            $daysMap = [];
            $summary = ['present' => 0, 'absent' => 0, 'late' => 0, 'excused' => 0, 'unmarked' => 0];

            foreach ($schoolDays as $day) {
                $d = $day['date'];
                $entry = $recordsByStudentAndDate[(int) $stu->id][$d] ?? null;
                if ($entry) {
                    $daysMap[$d] = $entry;
                    if (isset($summary[$entry['status']])) {
                        $summary[$entry['status']]++;
                    }
                } else {
                    $daysMap[$d] = null;
                    $summary['unmarked']++;
                }
            }

            return [
                'id' => $stu->id,
                'firstname' => $stu->firstname,
                'surname' => $stu->surname,
                'reg_no' => $stu->reg_no,
                'photo' => $stu->photo,
                'days' => $daysMap,
                'summary' => $summary,
            ];
        })->values();

        return response()->json([
            'week' => $week,
            'school_days' => $enrichedDays,
            'students' => $studentRows,
        ]);
    }

    /**
     * Save/update attendance
     * - teacher: can only save for assigned class, and only for students in that class/school
     * - admin/proprietor/principal: can save for any class in school
     */
    public function store(Request $request)
    {
        $auth = Auth::user();
        $schoolId = (int) $auth->school_id;

        $validated = $request->validate([
            'class_id' => 'required|integer|exists:student_classes,id',
            'date' => 'required|date',
            'week_number' => 'required|integer|min:1',
            'students' => 'required|array',
            'students.*.student_id' => 'required|integer|exists:users,id',
            'students.*.status' => 'required|in:present,absent,late,excused',
            'students.*.remarks' => 'nullable|string',
        ]);

        abort_if(
            CarbonImmutable::parse($validated['date'])->isWeekend(),
            422,
            'Attendance can only be marked for school days (Monday to Friday).'
        );

        $classId = (int) $validated['class_id'];
        $this->validateAcademicWeek($schoolId, $validated['date'], (int) $validated['week_number']);
        $this->authorizeClassAttendanceAccess($auth, $schoolId, $classId, 'mark');

        // Build a whitelist of valid active student IDs in this school+class
        $validStudentIds = User::withRole('student')
            ->where('school_id', $schoolId)
            ->where('level_id', $classId)
            ->pluck('id')
            ->map(fn($v) => (int)$v)
            ->toArray();

        $validSet = array_flip($validStudentIds);

        foreach ($validated['students'] as $student) {
            if (! isset($validSet[(int) $student['student_id']])) {
                return response()->json([
                    'message' => 'Invalid student for this class.',
                    'student_id' => (int) $student['student_id'],
                ], 422);
            }
        }

        DB::transaction(function () use ($validated, $classId, $schoolId): void {
            foreach ($validated['students'] as $stu) {
                $sid = (int) $stu['student_id'];
                Attendance::updateOrCreate(
                    [
                        'student_id' => $sid,
                        'date' => $validated['date'],
                    ],
                    [
                        'class_id' => $classId,
                        'school_id' => $schoolId,
                        'status' => $stu['status'],
                        'remarks' => $stu['remarks'] ?? null,
                    ]
                );
            }

            DB::afterCommit(fn () => AttendanceMarked::dispatch(
                (int) $schoolId,
                $classId,
                $validated['date'],
                collect($validated['students'])->mapWithKeys(
                    fn (array $student) => [(int) $student['student_id'] => $student['status']]
                )->all(),
            ));
        });

        return response()->json([
            'message' => 'Attendance saved successfully',
            'saved_date' => $validated['date'],
            'day_name' => CarbonImmutable::parse($validated['date'])->format('l'),
        ], 200);
    }

    private function validateAcademicWeek(int $schoolId, string $date, int $weekNumber): void
    {
        $context = $this->academicWeeks->contextForSchool($schoolId, $date);
        abort_unless($context['configured'], 422, 'Set the academic session start and end dates before marking attendance.');
        
        if (!isset($context['current_week']['number'])) {
            $matchingWeek = collect($context['weeks'])->firstWhere('number', $weekNumber);
            abort_unless($matchingWeek !== null, 422, 'The selected academic week does not exist for this session.');
            return;
        }

        abort_unless(($context['current_week']['number'] ?? null) === $weekNumber, 422, 'The selected date does not belong to the specified academic week.');
    }

    public function report(Request $request)
    {
        $validated = $request->validate([
            'class_id'  => 'required|integer|exists:student_classes,id',
            'start_date' => 'required|date',
            'end_date'   => 'required|date|after_or_equal:start_date',
        ]);

        $schoolId = Auth::user()->school_id;
        $classId = (int) $validated['class_id'];

        // restrict to school and unarchived
        $classExistsInSchool = StudentClass::where('school_id', $schoolId)
            ->whereNull('archived_at')
            ->where('id', $classId)
            ->exists();

        if (!$classExistsInSchool) {
            return response()->json(['message' => 'Class not found for your school.'], 404);
        }

        $students = User::withRole('student')
            ->where('school_id', $schoolId)
            ->where('level_id', $classId)
            ->where('status', 1)
            ->where(function ($q) {
                $q->whereNull('student_status')->orWhere('student_status', 'active');
            })
            ->with(['attendances' => function ($q) use ($validated, $classId) {
                $q->where('class_id', $classId)
                  ->whereBetween('date', [$validated['start_date'], $validated['end_date']]);
            }])
            ->orderBy('surname')
            ->orderBy('firstname')
            ->get();

        $report = $students->map(function ($stu) {
            $present = $stu->attendances->where('status', 'present')->count();
            $absent = $stu->attendances->where('status', 'absent')->count();
            $late = $stu->attendances->where('status', 'late')->count();
            $excused = $stu->attendances->where('status', 'excused')->count();

            return [
                'id'                 => $stu->id,
                'name'               => $stu->surname . ' ' . $stu->firstname,
                'present'            => $present,
                'absent'             => $absent,
                'late'               => $late,
                'excused'            => $excused,
                'totalTimesPresent'  => $present + $late,
                'totalTimesAbsent'   => $absent + $excused,
                'total'              => $stu->attendances->count(),
                'daily_records'      => $stu->attendances->sortBy('date')->values()->map(fn (Attendance $att) => [
                    'date' => substr((string) $att->date, 0, 10),
                    'day' => CarbonImmutable::parse($att->date)->format('l'),
                    'status' => $att->status,
                    'remarks' => $att->remarks,
                ])->all(),
            ];
        });

        return response()->json($report);
    }
}
