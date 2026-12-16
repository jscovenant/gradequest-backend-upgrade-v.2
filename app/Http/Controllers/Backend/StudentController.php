<?php

namespace App\Http\Controllers\Backend;


use App\Models\User;

use App\Models\Average;
use App\Models\Section;

use App\Models\Subject;
use App\Models\Department;

use Illuminate\Http\Request;
use App\Models\SchoolSetting;

use App\Models\AcademicSession;
use App\Models\AffectiveDomain;


use App\Models\PsychomotorDomain;
use App\Models\TeacherEnrollment;

use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use App\Models\StudentClass;
use App\Models\StudentResultV2;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

use App\Models\UserHasAffectiveDomain;
use App\Models\UserHasPsychomotorDomain;
use App\Services\SchoolBillingService;
use App\Services\Students\StudentExcelImportService;
use App\Services\Results\SubjectService;


use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use App\Exceptions\SubscriptionLimitExceededException;


class StudentController extends Controller
{
    
   public function search(Request $request)
{
    $schoolId = Auth::user()->school_id;
    $query = $request->query('query');

    if (!$query) {
        return response()->json([]);
    }

    // Prefix search for faster lookup using indexes
    $students = User::where('school_id', $schoolId)
        ->where(function ($q) use ($query) {
            $q->where('firstname', 'like', "{$query}%")
              ->orWhere('surname', 'like', "{$query}%")
              ->orWhere('reg_no', 'like', "{$query}%");
        })
        ->select('id', 'firstname', 'surname', 'reg_no')
        ->limit(10)
        ->get();

    return response()->json($students);
}




// Fetch subjects offered by student's department, including general subjects.
    public function mySubjects()
    {
        $student = Auth::user();

        if (! $student) {
            return response()->json([
                'message' => 'Student not found.',
                'subjects' => [],
            ], 404);
        }

        $currentSessionId = DB::table('academic_sessions')
            ->where('school_id', (int) $student->school_id)
            ->where('is_current', 1)
            ->orderByDesc('id')
            ->value('id');

        $currentTermId = DB::table('terms')
            ->where('school_id', (int) $student->school_id)
            ->where('status', 'Active')
            ->orderByRaw('COALESCE(sort_order, 999999) ASC')
            ->orderBy('id')
            ->value('id');

        $subjects = app(SubjectService::class)->subjectsForStudent(
            $student,
            $currentSessionId ? (int) $currentSessionId : null,
            $currentTermId ? (int) $currentTermId : null
        );

        if ($subjects->isEmpty()) {
            return response()->json([
                'message' => 'No subjects found for your department yet.',
                'subjects' => [],
            ]);
        }

        return response()->json([
            'message' => 'Subjects retrieved successfully.',
            'department' => $student->department->name ?? 'General',
            'subjects' => $subjects,
        ]);
    }






    public function AllStudents(Request $request)
{
    $user = Auth::user();
    $school_setting = SchoolSetting::first();
    $perPage = $request->get('perPage', 8);
    $page = $request->get('page', 1);
    $search = $request->input('search');
    $levelFilter = $request->input('level');
    $studentStatus = $request->input('student_status', 'active');

    // ========================
    // BASE STUDENT QUERY
    // ========================
    $studentsQuery = User::with(['level.section', 'department'])
        ->withRole('student')
        ->where('school_id', $user->school_id);

    if ($studentStatus === 'inactive') {
        $studentsQuery->where('status', 0);
    } elseif ($studentStatus !== 'all') {
        $studentsQuery->where('student_status', $studentStatus);
    }

    // Filter students needing senior department attention
    if ($request->boolean('needs_department')) {
        $studentsQuery->whereHas('level', function ($q) {
            $q->where(function ($sub) {
                $sub->where('name', 'LIKE', 'SS%')
                    ->orWhere('name', 'LIKE', 'SSS%')
                    ->orWhere('name', 'LIKE', 'Senior%')
                    ->orWhereHas('section', function ($sq) {
                        $sq->where('name', 'LIKE', '%Senior%');
                    });
            });
        })->where(function ($q) {
            $q->whereNull('department_id')
              ->orWhereHas('department', function ($dq) {
                  $dq->where('name', 'LIKE', '%junior%')
                     ->orWhere('name', 'LIKE', '%basic%')
                     ->orWhere('name', 'LIKE', '%primary%');
              });
        });
    }

    $levelsQuery = StudentClass::where('school_id', $user->school_id)
        ->whereNull('archived_at');

    // ========================
    // PRINCIPAL VIEW SCOPING
    // ========================
    if ($user->isPrincipal()) {
        $assignedSectionIds = $user->getPrincipalAssignedSectionIds();
        if (!empty($assignedSectionIds)) {
            $studentsQuery->where(function ($q) use ($assignedSectionIds) {
                $q->whereIn('section_id', $assignedSectionIds)
                  ->orWhereHas('level', function ($lq) use ($assignedSectionIds) {
                      $lq->whereIn('section_id', $assignedSectionIds);
                  });
            });
            $levelsQuery->whereIn('section_id', $assignedSectionIds);
        }
    }

    // ========================
    // TEACHER VIEW
    // ========================
    if ($user->role == 'Teacher') {
        $enrolledLevels = TeacherEnrollment::where('user_id', $user->id)
            ->where('enroll', '1')
            ->where('school_id', $user->school_id)
            ->pluck('level_id');

        $studentsQuery->whereHas('level', function ($q) use ($enrolledLevels) {
            $q->whereIn('id', $enrolledLevels);
        });

        $levelsQuery->whereIn('id', $enrolledLevels);
    }

    // ========================
    // PARENT VIEW
    // ========================
    elseif ($user->role == 'Parent') {
        // Join with pivot table for children
        $studentsQuery->whereHas('parents', function ($q) use ($user) {
            $q->where('parent_id', $user->id);
        });
    }

    // ========================
    // SEARCH FILTER
    // ========================
    if ($search) {
        $studentsQuery->where(function ($q) use ($search) {
            $q->where('firstname', 'LIKE', "%$search%")
              ->orWhere('surname', 'LIKE', "%$search%")
              ->orWhere('reg_no', 'LIKE', "%$search%");
        });
    }

    // ========================
    // CLASS FILTER
    // ========================
    $classIdFilter = $request->input('class_id') ?? $request->input('level_id');
    if ($classIdFilter) {
        $studentsQuery->where('level_id', (int) $classIdFilter);
    } elseif ($levelFilter && $levelFilter !== 'all') {
        $studentsQuery->whereHas('level', function ($q) use ($levelFilter) {
            $q->where('name', $levelFilter);
        });
    }

    // ========================
    // PAGINATION
    // ========================
    $students = $studentsQuery->latest()->paginate($perPage, ['*'], 'page', $page);

    $deptAttentionService = app(\App\Services\Students\DepartmentAttentionService::class);
    $students->getCollection()->transform(function ($student) use ($deptAttentionService) {
        $check = $deptAttentionService->checkStudent($student);
        $student->needs_department_update = ! empty($check);
        $student->department_issue = $check['issue'] ?? null;
        $student->department_issue_label = $check['issue_label'] ?? null;
        $student->department_issue_message = $check['message'] ?? null;
        return $student;
    });

    $isTeacherRole = in_array(strtolower(str_replace(['-', '_', ' '], '', (string) $user->role)), ['teacher', 'classteacher', 'subjectteacher'], true);
    $attentionSummary = $deptAttentionService->getStudentsNeedingAttention((int) $user->school_id, $isTeacherRole ? (int) $user->id : null);

    $levels = $levelsQuery->with('section:id,name')
        ->withCount(['students' => function ($q) use ($user, $studentStatus) {
            $q->where('school_id', $user->school_id)
              ->where('role', 'Student');
            if ($studentStatus === 'inactive') {
                $q->where('status', 0);
            } elseif ($studentStatus !== 'all') {
                $q->where('student_status', $studentStatus);
            }
        }])
        ->orderBy('name', 'asc')
        ->get();

    $statusCounts = User::withRole('student')
        ->where('school_id', $user->school_id)
        ->selectRaw('COALESCE(student_status, "active") as student_status, COUNT(*) as total')
        ->groupBy('student_status')
        ->pluck('total', 'student_status');

    return response()->json([
        'students' => $students,
        'school_setting' => $school_setting,
        'levels' => $levels,
        'department_attention_count' => (int) $attentionSummary['total_count'],
        'senior_departments' => $attentionSummary['senior_departments'],
        'department_importance_notice' => $attentionSummary['importance_notice'],
        'status_counts' => [
            'active' => (int) ($statusCounts['active'] ?? 0),
            'alumni' => (int) ($statusCounts['alumni'] ?? 0),
            'graduate' => (int) ($statusCounts['graduate'] ?? 0),
            'withdrawn' => (int) ($statusCounts['withdrawn'] ?? 0),
            'inactive' => User::withRole('student')
                ->where('school_id', $user->school_id)
                ->where('status', 0)
                ->count(),
        ],
        'user_role' => $user->role
    ]);
}

    /**
     * Export all students (Excel/CSV and PDF data) sorted alphabetically: Surname, Firstname, Othername
     */
    public function exportAllStudents(Request $request): JsonResponse
    {
        $user = Auth::user();
        $schoolId = (int) $user->school_id;
        $schoolSetting = SchoolSetting::find($schoolId) ?: SchoolSetting::first();

        $classIdFilter = $request->query('class_id') ?: $request->query('level_id');
        $studentStatus = $request->query('student_status', 'all');
        $search = $request->query('search');

        $query = User::where('school_id', $schoolId)
            ->whereRaw('LOWER(role) = ?', ['student'])
            ->with(['level:id,name', 'section:id,name', 'department:id,name']);

        // Principal scoping
        if ($user->isPrincipal()) {
            $assignedSectionIds = $user->getPrincipalAssignedSectionIds();
            if (!empty($assignedSectionIds)) {
                $query->where(function ($q) use ($assignedSectionIds) {
                    $q->whereIn('section_id', $assignedSectionIds)
                      ->orWhereHas('level', function ($lq) use ($assignedSectionIds) {
                          $lq->whereIn('section_id', $assignedSectionIds);
                      });
                });
            }
        }

        // Teacher scoping
        if ($user->role === 'Teacher') {
            $enrolledLevels = TeacherEnrollment::where('user_id', $user->id)
                ->where('enroll', '1')
                ->where('school_id', $schoolId)
                ->pluck('level_id');

            $query->whereIn('level_id', $enrolledLevels);
        }

        if ($studentStatus === 'inactive') {
            $query->where('status', 0);
        } elseif ($studentStatus && $studentStatus !== 'all') {
            $query->where('student_status', $studentStatus);
        }

        if ($classIdFilter && $classIdFilter !== 'all') {
            $query->where('level_id', (int) $classIdFilter);
        }

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('firstname', 'LIKE', "%{$search}%")
                  ->orWhere('surname', 'LIKE', "%{$search}%")
                  ->orWhere('third_name', 'LIKE', "%{$search}%")
                  ->orWhere('reg_no', 'LIKE', "%{$search}%");
            });
        }

        // Standard Nigerian school register sorting: Surname ASC, Firstname ASC, Third_name ASC
        $students = $query->orderBy('surname', 'asc')
            ->orderBy('firstname', 'asc')
            ->orderBy('third_name', 'asc')
            ->get();

        $formatted = $students->map(function ($s, $index) {
            $surname = trim(ucfirst(strtolower($s->surname ?? '')));
            $firstname = trim(ucfirst(strtolower($s->firstname ?? '')));
            $othername = trim(ucfirst(strtolower($s->third_name ?? $s->othername ?? '')));

            $fullName = $surname;
            if ($firstname) {
                $fullName .= ', ' . $firstname;
            }
            if ($othername) {
                $fullName .= ', ' . $othername;
            }

            return [
                'sn' => $index + 1,
                'id' => $s->id,
                'reg_no' => $s->reg_no ?: 'N/A',
                'surname' => $surname,
                'firstname' => $firstname,
                'third_name' => $othername,
                'full_name' => $fullName,
                'gender' => $s->sex ?: $s->gender ?: 'N/A',
                'class_name' => $s->level?->name ?: 'Unassigned',
                'section_name' => $s->section?->name ?: 'N/A',
                'department_name' => $s->department?->name ?: 'N/A',
                'student_status' => $s->student_status ?: ($s->status == 1 ? 'active' : 'inactive'),
                'email' => $s->email ?: 'N/A',
                'phone' => $s->phone ?: 'N/A',
                'address' => $s->address ?: 'N/A',
                'created_at' => $s->created_at ? $s->created_at->format('Y-m-d') : 'N/A',
            ];
        });

        return response()->json([
            'status' => 'success',
            'school_name' => $schoolSetting->school_name ?? $schoolSetting->name ?? 'SchoolProfit School',
            'school_logo' => $schoolSetting->logo ? asset($schoolSetting->logo) : null,
            'school_address' => $schoolSetting->address ?? '',
            'school_phone' => $schoolSetting->phone_number ?? '',
            'total' => $formatted->count(),
            'students' => $formatted,
        ]);
    }

   public function ViewStudent($id)
{
    $auth = Auth::user();

    $user = User::with(['level', 'department', 'section'])->find($id);

    if (!$user || $user->school_id !== $auth->school_id) {
        return response()->json(['message' => 'Student not found.'], 404);
    }

    if ($auth->isPrincipal()) {
        $assignedSectionIds = $auth->getPrincipalAssignedSectionIds();
        if (!empty($assignedSectionIds)) {
            $studentSectionId = (int) ($user->section_id ?: $user->level?->section_id);
            if ($studentSectionId && !in_array($studentSectionId, $assignedSectionIds)) {
                return response()->json(['message' => 'You are not authorized to view students in this section.'], 403);
            }
        }
    }

    $affectiveDomains = AffectiveDomain::all();
    $psychomotorDomains = PsychomotorDomain::all();

    $userHasAffectiveRatings = UserHasAffectiveDomain::where('user_id', $user->id)
        ->where('school_id', $auth->school_id)
        ->get()
        ->keyBy('affective_id');

    $userPsychomotorRatings = UserHasPsychomotorDomain::where('user_id', $user->id)
        ->where('school_id', $auth->school_id)
        ->get()
        ->keyBy('psychomotor_id');

    $sessions = AcademicSession::where('school_id', $auth->school_id)->get();

    $levelsQuery = StudentClass::where('school_id', $auth->school_id)->whereNull('archived_at');
    $sectionsQuery = Section::where('school_id', $auth->school_id)->whereNull('archived_at');

    if ($auth->isPrincipal()) {
        $assignedSectionIds = $auth->getPrincipalAssignedSectionIds();
        if (!empty($assignedSectionIds)) {
            $levelsQuery->whereIn('section_id', $assignedSectionIds);
            $sectionsQuery->whereIn('id', $assignedSectionIds);
        }
    }

    $levels = $levelsQuery->get();
    $departments = Department::where('school_id', $auth->school_id)->whereNull('archived_at')->get();
    $sections = $sectionsQuery->get();

    return response()->json([
        'student' => $user,
        'sessions' => $sessions,
        'affectiveDomains' => $affectiveDomains,
        'psychomotorDomains' => $psychomotorDomains,
        'affectiveRatings' => $userHasAffectiveRatings,
        'psychomotorRatings' => $userPsychomotorRatings,
        'levels' => $levels,
        'departments' => $departments,
        'sections' => $sections,
    ]);
}

public function Section(): JsonResponse
{
    $auth = Auth::user();

    $query = Section::select('id', 'name')
        ->where('school_id', $auth->school_id)
        ->whereNull('archived_at');

    if ($auth->isPrincipal()) {
        $assigned = $auth->getPrincipalAssignedSectionIds();
        if (!empty($assigned)) {
            $query->whereIn('id', $assigned);
        }
    } elseif ($auth->isBursar()) {
        $assigned = $auth->getBursarAssignedSectionIds();
        if (!empty($assigned)) {
            $query->whereIn('id', $assigned);
        }
    }

    $sections = $query->get();

    return response()->json($sections);
}

  public function Level(): JsonResponse
    {
        $auth = Auth::user();
        $query = StudentClass::select('id', 'name')->where('school_id', $auth->school_id)->whereNull('archived_at');

        if ($auth->isPrincipal()) {
            $assigned = $auth->getPrincipalAssignedSectionIds();
            if (!empty($assigned)) {
                $query->whereIn('section_id', $assigned);
            }
        } elseif ($auth->isBursar()) {
            $assigned = $auth->getBursarAssignedSectionIds();
            if (!empty($assigned)) {
                $query->whereIn('section_id', $assigned);
            }
        }

        $levels = $query->get();
        return response()->json($levels);
    }
    
 

    public function Department(): JsonResponse
    {
        $auth = Auth::user();
        $departments = Department::select('id', 'name')
        ->where('school_id', $auth->school_id)
        ->whereNull('archived_at')
        ->get();
        return response()->json($departments);
    }

  
    
public function storeAllStudent(Request $request)
{
    $auth = Auth::user();

    
    $schoolSetting = SchoolSetting::where('id', $auth->school_id)->firstOrFail();

   

    
if (strtolower((string) $request->input('role')) === 'student') {
    try {
        $auth->assertCanAddStudents();
    } catch (SubscriptionLimitExceededException $e) {
        return response()->json([
            'message' => $e->getMessage(),
        ], 403);
    }
}

    $request->validate([
        'firstname'      => 'required|string',
        'surname'        => 'required|string',
        'third_name'     => 'required|string',
        'photo'          => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',
        'role'           => 'required|string|max:255',
        'gender'         => 'required|in:Male,Female',
        'blood_group'   => 'nullable|in:A+,A-,B+,B-,O+,O-',
        'religion'      => 'nullable|string|max:255',
        'nationality'   => 'nullable|string|max:255',
        'level_id'       => 'required|integer',
        'section_id'     => 'nullable|integer',
        'department_id'  => 'nullable|integer',
        'reg_no'         => [
            Rule::requiredIf($schoolSetting->auto_admission == 0),
            'nullable',
            'string',
            'max:255',
            Rule::unique('users', 'reg_no'),
        ],
    ]);

    if ($auth->isPrincipal()) {
        $assignedSectionIds = $auth->getPrincipalAssignedSectionIds();
        if (!empty($assignedSectionIds)) {
            $cls = StudentClass::where('id', $request->level_id)->where('school_id', $auth->school_id)->first();
            if (!$cls || !in_array((int)$cls->section_id, $assignedSectionIds)) {
                return response()->json([
                    'message' => 'You can only enroll students into classes belonging to your assigned section(s).',
                ], 403);
            }
        }
    }

    // Step 3: Generate or accept admission number
    if ($schoolSetting->auto_admission == 1) {
        do {
            $regNo = random_int(100000, 999999);
            $finalRegNo = "{$schoolSetting->prefix}{$regNo}" . ($schoolSetting->surfix ? "{$schoolSetting->surfix}" : "");
        } while (User::where('reg_no', $finalRegNo)->exists());
    } else {
        $finalRegNo = strtoupper(trim($request->reg_no));

        if (User::where('reg_no', $finalRegNo)->exists()) {
            return response()->json([
                'message' => "Admission number '{$finalRegNo}' already exists.",
            ], 409);
        }
    }

    // âœ… Step 4: Prevent duplicate student names in same school
    $existingUser = User::where([
            'firstname'  => $request->firstname,
            'surname'    => $request->surname,
            'third_name' => $request->third_name,
            'school_id'  => $auth->school_id,
        ])->first();

    if ($existingUser) {
        return response()->json([
            'message' => 'A student with the same full name already exists.',
        ], 409);
    }

    // âœ… Step 5: Create student
    $randomPassword = Str::random(8);
    $class = StudentClass::where('school_id', $auth->school_id)->find($request->level_id);

    $user = new User();
    $user->firstname         = $request->firstname;
    $user->surname           = $request->surname;
    $user->third_name        = $request->third_name;
    $user->username          = $finalRegNo;
    $user->reg_no            = $finalRegNo;
    $user->dob               = $request->dob;
    $user->address           = $request->address;
    $user->level_id          = $request->level_id;
    $user->section_id        = $class?->section_id ? (int) $class->section_id : ($request->filled('section_id') ? (int) $request->section_id : null);
    $user->department_id     = $request->filled('department_id') ? (int) $request->department_id : null;
    $user->blood_group       = $request->blood_group;
    $user->religion          = $request->religion;
    $user->nationality       = $request->nationality;
    $user->password          = Hash::make($randomPassword);
    $user->default_password  = $randomPassword;
    $user->sex               = $request->gender;
    $user->role              = $request->role;
    $user->school_id         = $auth->school_id;
    $user->phone             = $request->phone;
    $user->status            = 1;
    $user->student_status    = 'active';

    // âœ… Step 6: Upload photo (if provided)
    if ($request->hasFile('photo') && $request->file('photo')->isValid()) {
        $file     = $request->file('photo');
        $fileName = now()->format('ymdHi') . '_' . $file->getClientOriginalName();
        $file->move(public_path('uploads/users'), $fileName);
        $user->photo = $fileName;
    }

    $user->save();
    $user->assignRole($request->role);

    // Save Affective ratings if provided
    if ($request->filled('affective') || $request->has('affective')) {
        $affectiveList = is_array($request->affective) ? $request->affective : json_decode((string) $request->affective, true);
        if (is_array($affectiveList)) {
            foreach ($affectiveList as $item) {
                if (!empty($item['id']) && isset($item['rate'])) {
                    UserHasAffectiveDomain::updateOrCreate(
                        [
                            'user_id' => $user->id,
                            'school_id' => $auth->school_id,
                            'affective_id' => (int) $item['id'],
                        ],
                        ['rate' => (int) $item['rate']]
                    );
                }
            }
        }
    }

    // Save Psychomotor ratings if provided
    if ($request->filled('psychomotor') || $request->has('psychomotor')) {
        $psychomotorList = is_array($request->psychomotor) ? $request->psychomotor : json_decode((string) $request->psychomotor, true);
        if (is_array($psychomotorList)) {
            foreach ($psychomotorList as $item) {
                if (!empty($item['id']) && isset($item['rate'])) {
                    UserHasPsychomotorDomain::updateOrCreate(
                        [
                            'user_id' => $user->id,
                            'school_id' => $auth->school_id,
                            'psychomotor_id' => (int) $item['id'],
                        ],
                        ['rate' => (int) $item['rate']]
                    );
                }
            }
        }
    }

    return response()->json([
        'message' => 'Student registered successfully',
        'reg_no'  => $user->reg_no,
    ], 201);
}






    public function EditStudents($id)
    {
        $auth = Auth::user();

        $student = User::with(['department', 'level'])
            ->forSchool($auth->school_id)
            ->withRole('student')
            ->findOrFail($id);

        if ($auth->isPrincipal()) {
            $assignedSectionIds = $auth->getPrincipalAssignedSectionIds();
            if (!empty($assignedSectionIds)) {
                $studentSectionId = (int) ($student->section_id ?: $student->level?->section_id);
                if ($studentSectionId && !in_array($studentSectionId, $assignedSectionIds)) {
                    return response()->json(['message' => 'You are not authorized to view students in this section.'], 403);
                }
            }
        }
    
        $affectiveDomains = AffectiveDomain::all();
        $psychomotorDomains = PsychomotorDomain::all();

        $affectiveRatings = UserHasAffectiveDomain::where('user_id', $student->id)
            ->where('school_id', $auth->school_id)
            ->pluck('rate', 'affective_id');

        $psychomotorRatings = UserHasPsychomotorDomain::where('user_id', $student->id)
            ->where('school_id', $auth->school_id)
            ->pluck('rate', 'psychomotor_id');

        return response()->json([
            'id' => $student->id,
            'firstname' => $student->firstname,
            'surname' => $student->surname,
            'third_name' => $student->third_name,
            'sex' => $student->sex,
            'dob' => $student->dob,
            'address' => $student->address,
            'phone' => $student->phone,
            'email' => $student->email,
            'level_id' => $student->level_id,
            'section_id' => $student->section_id,
            'department_id' => $student->department_id,
            'photo' => $student->photo,
            'username' => $student->username,
            'reg_no' => $student->reg_no,
            'affective_domains' => $affectiveDomains,
            'psychomotor_domains' => $psychomotorDomains,
            'affective_ratings' => $affectiveRatings,
            'psychomotor_ratings' => $psychomotorRatings,
        ]);
    }
    


    public function UpdateStudent(Request $request, $id)
    {
        $request->validate([
            'firstname' => 'required|string',
            'surname' => 'required|string',
            'third_name' => 'nullable|string',
            'photo' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',
            'sex' => 'required|in:Male,Female',
            'level_id' => 'required|integer',
            'blood_group' => 'nullable|string',
            'religion' => 'nullable|string',
            'nationality' => 'nullable|string',
            'section_id' => 'nullable|integer',
            'department_id' => 'nullable|integer',
            'email' => 'nullable|email',
            'reg_no' => 'nullable|string', 
        ]);
    
        $auth = Auth::user();

        $student = User::forSchool($auth->school_id)
            ->with(['level'])
            ->withRole('student')
            ->findOrFail($id);

        if ($auth->isPrincipal()) {
            $assignedSectionIds = $auth->getPrincipalAssignedSectionIds();
            if (!empty($assignedSectionIds)) {
                $studentSectionId = (int) ($student->section_id ?: $student->level?->section_id);
                if ($studentSectionId && !in_array($studentSectionId, $assignedSectionIds)) {
                    return response()->json(['message' => 'You are not authorized to edit students in this section.'], 403);
                }
                $targetClass = StudentClass::where('school_id', $auth->school_id)->find($request->level_id);
                if ($targetClass && !in_array((int)$targetClass->section_id, $assignedSectionIds)) {
                    return response()->json(['message' => 'You cannot move this student to a class outside your assigned section(s).'], 403);
                }
            }
        }
    
        $student->firstname = $request->firstname;
        $student->surname = $request->surname;
        $student->third_name = $request->third_name;
        $student->username = $request->username ?? $student->username;
        $student->dob = $request->dob;
        $student->address = $request->address;
        $student->email = $request->email;
        $student->sex = $request->sex;
        $student->blood_group       = $request->blood_group;
        $student->religion          = $request->religion;
        $student->nationality       = $request->nationality;
        
        $class = StudentClass::where('school_id', $auth->school_id)->find($request->level_id);
        $student->level_id = $request->level_id;
        $student->section_id = $class?->section_id ? (int) $class->section_id : ($request->filled('section_id') ? (int) $request->section_id : $student->section_id);
        $student->department_id = $request->filled('department_id') ? (int) $request->department_id : null; 
        $student->phone = $request->phone;
        $student->status = "1";
        $student->student_status = $request->student_status ?? $student->student_status ?? 'active';
    
        // âœ… Only update admission number if it was filled
        if ($request->filled('admission_no')) {
            $student->reg_no = $request->admission_no;
        }
    
        if ($request->filled('password')) {
            $student->password = Hash::make($request->password);
            $student->default_password = $request->password;
        }
    
        if ($request->hasFile('photo') && $request->file('photo')->isValid()) {
            if ($student->photo && file_exists(public_path('uploads/users/' . $student->photo))) {
                @unlink(public_path('uploads/users/' . $student->photo));
            }
    
            $file = $request->file('photo');
            $fileName = date('ymdHi') . '_' . $file->getClientOriginalName();
            $file->move(public_path('uploads/users/'), $fileName);
            $student->photo = $fileName;
        }
    
        $student->save();

        // Save Affective ratings if provided
        if ($request->filled('affective') || $request->has('affective')) {
            $affectiveList = is_array($request->affective) ? $request->affective : json_decode((string) $request->affective, true);
            if (is_array($affectiveList)) {
                foreach ($affectiveList as $item) {
                    if (!empty($item['id']) && isset($item['rate'])) {
                        UserHasAffectiveDomain::updateOrCreate(
                            [
                                'user_id' => $student->id,
                                'school_id' => $auth->school_id,
                                'affective_id' => (int) $item['id'],
                            ],
                            ['rate' => (int) $item['rate']]
                        );
                    }
                }
            }
        }

        // Save Psychomotor ratings if provided
        if ($request->filled('psychomotor') || $request->has('psychomotor')) {
            $psychomotorList = is_array($request->psychomotor) ? $request->psychomotor : json_decode((string) $request->psychomotor, true);
            if (is_array($psychomotorList)) {
                foreach ($psychomotorList as $item) {
                    if (!empty($item['id']) && isset($item['rate'])) {
                        UserHasPsychomotorDomain::updateOrCreate(
                            [
                                'user_id' => $student->id,
                                'school_id' => $auth->school_id,
                                'psychomotor_id' => (int) $item['id'],
                            ],
                            ['rate' => (int) $item['rate']]
                        );
                    }
                }
            }
        }
    
        return response()->json([
            'message' => 'Student record updated successfully',
            'data' => $student,
        ], 200);
    }
    


    public function getStudentPerformance($id)
    {
        $auth = Auth::user();

        $student = User::forSchool($auth->school_id)
            ->withRole('student')
            ->find($id);

        if (! $student) {
            return response()->json(['message' => 'Student not found.'], 404);
        }

        $latestSession = Average::where('user_id', $id)
            ->orderBy('session', 'desc')
            ->value('session');

        if (!$latestSession) {
            $latestSession = AcademicSession::where('school_id', $auth->school_id)
                ->where('is_current', 1)
                ->value('name') ?? AcademicSession::where('school_id', $auth->school_id)->orderByDesc('id')->value('name');
        }

        $averagesData = collect();

        if ($latestSession) {
            $avgRecords = Average::where('user_id', $id)
                ->where('session', $latestSession)
                ->orderByRaw("FIELD(term, 'First Term', 'Second Term', 'Third Term')")
                ->get();

            if ($avgRecords->isNotEmpty()) {
                $averagesData = $avgRecords->map(function ($avg) {
                    return [
                        'term' => $avg->term,
                        'total_average' => round((float) $avg->total_average, 1),
                        'position' => $avg->position ?? null,
                    ];
                });
            }
        }

        // Fallback to StudentResultV2 if Average table hasn't been aggregated
        if ($averagesData->isEmpty()) {
            $terms = DB::table('terms')
                ->where('school_id', $auth->school_id)
                ->orderBy('id')
                ->get(['id', 'name']);

            $results = StudentResultV2::where('user_id', $id)->get();
            if ($results->isNotEmpty()) {
                $grouped = $results->groupBy('term_id');
                foreach ($terms as $term) {
                    if (isset($grouped[$term->id])) {
                        $termScores = $grouped[$term->id];
                        $avg = $termScores->avg('total');
                        if ($avg !== null) {
                            $averagesData->push([
                                'term' => $term->name,
                                'total_average' => round((float) $avg, 1),
                                'subjects_count' => $termScores->count(),
                            ]);
                        }
                    }
                }
            }
        }

        $scoresList = $averagesData->pluck('total_average')->filter(fn($v) => is_numeric($v))->values();
        $cumulativeAvg = $scoresList->isNotEmpty() ? round($scoresList->avg(), 1) : 0;
        $highestAvg = $scoresList->isNotEmpty() ? $scoresList->max() : 0;
        $lowestAvg = $scoresList->isNotEmpty() ? $scoresList->min() : 0;

        return response()->json([
            'session' => $latestSession,
            'averages' => $averagesData->values(),
            'cumulative_average' => $cumulativeAvg,
            'highest_average' => $highestAvg,
            'lowest_average' => $lowestAvg,
            'terms_count' => $averagesData->count(),
        ]);
    }
    
    






  public function DeleteStudent($id)
{
    try {
        $admin = auth::user();

        $user = User::where('id', $id)
                    ->where('school_id', $admin->school_id) // scoped to same school
                    ->first();

        if (!$user) {
            return response()->json([
                'message' => 'Student not found.',
                'status'  => 'error',
            ], 404);
        }

        // Only students can be withdrawn through this endpoint
        if (strtolower(trim((string) $user->role)) !== 'student') {
            return response()->json([
                'message' => 'Only student accounts can be withdrawn.',
                'status'  => 'error',
            ], 403);
        }

        DB::transaction(function () use ($user, $admin) {
            $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $locked->update([
                'status' => 0,
                'student_status' => 'withdrawn',
                'student_status_changed_at' => now(),
                'student_status_changed_by' => $admin->id,
            ]);

            $locked->tokens()->delete();
        });

        return response()->json([
            'message' => 'Student withdrawn successfully. Their account is inactive and historical records were preserved.',
            'status'  => 'success',
        ], 200);

    } catch (\Exception $e) {
        return response()->json([
            'message' => 'An error occurred: ' . $e->getMessage(),
            'status'  => 'error',
        ], 500);
    }
}

public function destroyStudent(Request $request, $id)
{
    $validated = $request->validate([
        'confirmation' => ['required', Rule::in(['DELETE'])],
    ]);

    $admin = Auth::user();
    $student = User::forSchool($admin->school_id)->withRole('student')->findOrFail($id);

    $dependencies = [
        'student_results_v2' => 'user_id',
        'averages' => 'user_id',
        'attendances' => 'student_id',
        'student_fees' => 'student_id',
        'parent_students' => 'student_id',
        'cbt_attempts' => 'student_id',
        'user_has_affective_domains' => 'user_id',
        'user_has_psychomotor_domains' => 'user_id',
    ];

    $history = collect($dependencies)
        ->filter(fn (string $column, string $table) => Schema::hasTable($table)
            && Schema::hasColumn($table, $column)
            && DB::table($table)->where($column, $student->id)->exists())
        ->keys()
        ->values();

    if ($history->isNotEmpty()) {
        return response()->json([
            'message' => 'This student has historical records and cannot be deleted. Withdraw the student instead.',
            'blocking_records' => $history,
        ], 409);
    }

    DB::transaction(function () use ($student): void {
        $locked = User::whereKey($student->id)->lockForUpdate()->firstOrFail();
        $locked->tokens()->delete();
        $locked->delete();
    });

    return response()->json([
        'message' => 'Erroneous student account deleted permanently.',
        'status' => 'success',
    ]);
}

public function studentImportTemplate(Request $request, StudentExcelImportService $service)
{
    $format = strtolower((string) $request->query('format', 'xlsx'));

    return $service->template((int) Auth::user()->school_id, in_array($format, ['xlsx', 'xls', 'csv'], true) ? $format : 'xlsx');
}

public function previewStudentImport(Request $request, StudentExcelImportService $service)
{
    $request->validate([
        'file' => 'required|file|max:10240',
    ]);

    try {
        return response()->json($service->preview(Auth::user(), $request->file('file')));
    } catch (\InvalidArgumentException $e) {
        return response()->json(['message' => $e->getMessage()], 422);
    }
}

public function importStudents(Request $request, StudentExcelImportService $service)
{
    $request->validate([
        'file' => 'required|file|max:10240',
    ]);

    try {
        $result = $service->import(Auth::user(), $request->file('file'));

        return response()->json($result, ($result['imported'] ?? 0) > 0 ? 201 : 422);
    } catch (SubscriptionLimitExceededException $e) {
        return response()->json(['message' => $e->getMessage()], 403);
    } catch (\InvalidArgumentException $e) {
        return response()->json(['message' => $e->getMessage()], 422);
    }
}

public function updateStudentLifecycleStatus(Request $request, $id)
{
    $validated = $request->validate([
        'student_status' => ['required', Rule::in(['active', 'alumni', 'graduate'])],
    ]);

    $auth = Auth::user();
    $student = User::forSchool($auth->school_id)
        ->withRole('student')
        ->findOrFail($id);

    if ($validated['student_status'] === 'active') {
        try {
            $auth->assertCanAddStudents();
        } catch (SubscriptionLimitExceededException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    $student->forceFill([
        'student_status' => $validated['student_status'],
        'status' => $validated['student_status'] === 'active' ? 1 : 0,
        'student_status_changed_at' => now(),
        'student_status_changed_by' => $auth->id,
    ])->save();

    return response()->json([
        'message' => match ($validated['student_status']) {
            'alumni' => 'Student marked as alumni successfully.',
            'graduate' => 'Student marked as graduate successfully.',
            default => 'Student restored to active students successfully.',
        },
        'student' => $student->fresh(['level', 'department', 'section']),
    ]);
}

public function bulkUpdateStudentLifecycleStatus(Request $request)
{
    $validated = $request->validate([
        'student_ids' => ['required', 'array', 'min:1'],
        'student_ids.*' => ['integer'],
        'student_status' => ['required', Rule::in(['active', 'alumni', 'graduate'])],
    ]);

    $auth = Auth::user();
    $targetStatus = $validated['student_status'];
    $studentIds = array_values(array_unique(array_filter($validated['student_ids'])));

    if ($targetStatus === 'active') {
        try {
            $auth->assertCanAddStudents(count($studentIds));
        } catch (SubscriptionLimitExceededException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    $affected = User::forSchool($auth->school_id)
        ->withRole('student')
        ->whereIn('id', $studentIds)
        ->update([
            'student_status' => $targetStatus,
            'status' => $targetStatus === 'active' ? 1 : 0,
            'student_status_changed_at' => now(),
            'student_status_changed_by' => $auth->id,
        ]);

    return response()->json([
        'message' => match ($targetStatus) {
            'alumni' => "Successfully marked {$affected} student(s) as Alumni.",
            'graduate' => "Successfully marked {$affected} student(s) as Graduate.",
            default => "Successfully restored {$affected} student(s) to Active.",
        },
        'affected_count' => $affected,
        'student_status' => $targetStatus,
    ]);
}



    public function getClasses()
    {
        $user = Auth::user();
        $schoolId = $user->school_id;

        $classStudentCountQuery = function ($q) use ($schoolId) {
            $q->where('school_id', $schoolId)
                ->withRole('student')
                ->where('status', 1)
                ->where(function ($sub) {
                    $sub->whereNull('student_status')->orWhere('student_status', 'active');
                });
        };

        $allClasses = StudentClass::where('school_id', $schoolId)
            ->whereNull('archived_at')
            ->select('id', 'name')
            ->withCount(['students as students_count' => $classStudentCountQuery])
            ->orderBy('name')
            ->get();

        $normRole = strtolower(str_replace(['-', '_', ' '], '', (string) $user->role));
        $isTeacherRole = in_array($normRole, ['teacher', 'classteacher', 'subjectteacher'], true);

        // Principal scoping: only assigned sections as from_classes
        if ($user->isPrincipal()) {
            $assignedSectionIds = $user->getPrincipalAssignedSectionIds();
            if (!empty($assignedSectionIds)) {
                $fromClasses = StudentClass::where('school_id', $schoolId)
                    ->whereNull('archived_at')
                    ->whereIn('section_id', $assignedSectionIds)
                    ->select('id', 'name')
                    ->withCount(['students as students_count' => $classStudentCountQuery])
                    ->orderBy('name')
                    ->get();

                return response()->json([
                    'user_role' => $user->role,
                    'from_classes' => $fromClasses,
                    'all_classes' => $allClasses,
                ]);
            }
        }

        // Teacher: only assigned classes as FROM
        if ($isTeacherRole) {
            $enrolledLevelIds = TeacherEnrollment::where('user_id', $user->id)
                ->where('school_id', $schoolId)
                ->where('enroll', '1')
                ->pluck('level_id');

            $fromClasses = StudentClass::where('school_id', $schoolId)
                ->whereNull('archived_at')
                ->whereIn('id', $enrolledLevelIds)
                ->select('id', 'name')
                ->withCount(['students as students_count' => $classStudentCountQuery])
                ->orderBy('name')
                ->get();

            return response()->json([
                'user_role' => $user->role,
                'from_classes' => $fromClasses,
                'all_classes' => $allClasses, // Teacher can promote TO any class
            ]);
        }

        // Administrators, School Operators, Principals, and Proprietors can promote from any class
        return response()->json([
            'user_role' => $user->role,
            'from_classes' => $allClasses,
            'all_classes' => $allClasses,
        ]);
    }



    public function getStudentsByClass(Request $request)
    {
        $user = Auth::user();
        $schoolId = $user->school_id;

        $request->validate([
            'class_id' => 'required|integer',
        ]);

        $classId = (int) $request->class_id;

        // Strict school validation: verify class exists in this school and is not archived
        $classExists = StudentClass::where('id', $classId)
            ->where('school_id', $schoolId)
            ->whereNull('archived_at')
            ->exists();

        if (!$classExists) {
            return response()->json([
                'message' => 'The selected class was not found, is archived, or does not belong to your school.',
            ], 404);
        }

        // Principal scoping
        if ($user->isPrincipal()) {
            $assignedSectionIds = $user->getPrincipalAssignedSectionIds();
            if (!empty($assignedSectionIds)) {
                $cls = StudentClass::where('id', $classId)->where('school_id', $schoolId)->first();
                if (!$cls || !in_array((int)$cls->section_id, $assignedSectionIds)) {
                    return response()->json([
                        'message' => 'You are not assigned to manage students in this section.',
                    ], 403);
                }
            }
        }

        $normRole = strtolower(str_replace(['-', '_', ' '], '', (string) $user->role));
        $isTeacherRole = in_array($normRole, ['teacher', 'classteacher', 'subjectteacher'], true);

        // TEACHER restriction: class_id must be among enrolled classes
        if ($isTeacherRole) {
            $allowed = TeacherEnrollment::where('user_id', $user->id)
                ->where('school_id', $schoolId)
                ->where('enroll', '1')
                ->where('level_id', $classId)
                ->exists();

            if (!$allowed) {
                return response()->json([
                    'message' => 'You are not allowed to load students from this class.',
                ], 403);
            }
        }

        // Only return ACTIVE students in this school and class
        $students = User::where('school_id', $schoolId)
            ->withRole('student')
            ->where('level_id', $classId)
            ->where('status', 1)
            ->where(function ($q) {
                $q->whereNull('student_status')->orWhere('student_status', 'active');
            })
            ->with('level')
            ->orderBy('surname')
            ->orderBy('firstname')
            ->get()
            ->map(function ($s) {
                return [
                    'id' => $s->id,
                    'reg_no' => $s->reg_no,
                    'firstname' => $s->firstname,
                    'surname' => $s->surname,
                    'class_name' => $s->level->name ?? '',
                ];
            });

        return response()->json($students);
    }



    public function promoteStudents(Request $request)
    {
        $user = Auth::user();
        $schoolId = (int) $user->school_id;

        $request->validate([
            'from_class' => 'nullable|integer',
            'to_class' => 'required|integer',
            'promote_all' => 'nullable|boolean',
            'student_ids' => 'nullable|array',
            'student_ids.*' => 'integer|exists:users,id',
        ]);

        $fromClass = $request->filled('from_class') ? (int) $request->from_class : null;
        $toClass   = (int) $request->to_class;
        $studentIds = (array) ($request->student_ids ?? []);
        $promoteAll = $request->boolean('promote_all');

        // Verify that to_class belongs to this school and is not archived
        $toClassModel = StudentClass::where('school_id', $schoolId)
            ->whereNull('archived_at')
            ->find($toClass);

        abort_unless($toClassModel, 422, 'The selected destination class is invalid, archived, or does not belong to your school.');

        if ($fromClass) {
            abort_if($fromClass === $toClass, 422, 'Destination class must be different from current class.');
            $fromClassModel = StudentClass::where('school_id', $schoolId)
                ->whereNull('archived_at')
                ->find($fromClass);
            abort_unless($fromClassModel, 422, 'The selected source class is invalid, archived, or does not belong to your school.');
        }

        // Principal scoping
        if ($user->isPrincipal() && $fromClass) {
            $assignedSectionIds = $user->getPrincipalAssignedSectionIds();
            if (!empty($assignedSectionIds)) {
                $fromCls = StudentClass::where('id', $fromClass)->where('school_id', $schoolId)->first();
                if (!$fromCls || !in_array((int)$fromCls->section_id, $assignedSectionIds)) {
                    abort(403, 'You can only promote students from classes in your assigned section(s).');
                }
            }
        }

        $normRole = strtolower(str_replace(['-', '_', ' '], '', (string) $user->role));
        $isTeacherRole = in_array($normRole, ['teacher', 'classteacher', 'subjectteacher'], true);

        // TEACHER restriction: must be assigned to from_class
        if ($isTeacherRole && $fromClass) {
            $allowed = TeacherEnrollment::where('user_id', $user->id)
                ->where('school_id', $schoolId)
                ->where('enroll', '1')
                ->where('level_id', $fromClass)
                ->exists();

            if (!$allowed) {
                return response()->json([
                    'message' => 'You are not allowed to promote students from this class.',
                ], 403);
            }
        }

        // If promote_all or student_ids empty but from_class given:
        if ($promoteAll || (empty($studentIds) && $fromClass)) {
            abort_unless($fromClass > 0, 422, 'Source class is required to promote all students.');
            $studentIds = User::where('school_id', $schoolId)
                ->withRole('student')
                ->where('level_id', $fromClass)
                ->where('status', 1)
                ->where(function ($q) {
                    $q->whereNull('student_status')->orWhere('student_status', 'active');
                })
                ->pluck('id')
                ->all();

            abort_if(empty($studentIds), 422, 'No active students found in the selected class to promote.');
        }

        abort_if(empty($studentIds), 422, 'Please select at least one student to promote.');

        // Safety: ensure students belong to this school, are active
        $studentsQuery = User::where('school_id', $schoolId)
            ->withRole('student')
            ->where('status', 1)
            ->where(function ($q) {
                $q->whereNull('student_status')->orWhere('student_status', 'active');
            })
            ->whereIn('id', $studentIds);

        if ($fromClass) {
            $studentsQuery->where('level_id', $fromClass);
        }

        $validStudents = $studentsQuery->get(['id', 'firstname', 'surname', 'reg_no', 'level_id']);

        if ($validStudents->count() !== count($studentIds)) {
            return response()->json([
                'message' => 'Some selected students are inactive, not in the specified class, or do not belong to your school.',
            ], 422);
        }

        $billing = app(SchoolBillingService::class);
        $blockedStudents = $validStudents
            ->map(function (User $student) use ($billing, $schoolId) {
                $status = $billing->studentAcademicClearanceStatus((int) $schoolId, (int) $student->id);

                if ($status['allowed']) {
                    return null;
                }

                return [
                    'id' => $student->id,
                    'name' => trim($student->firstname . ' ' . $student->surname),
                    'reg_no' => $student->reg_no,
                    'blocked_terms_count' => $status['blocked_terms_count'],
                    'blocked_terms' => $status['blocked_terms'],
                ];
            })
            ->filter()
            ->values();

        $promotedCount = count($studentIds);
        $toClassName = $toClassModel->name;

        // Promote all selected students to the new class
        $updateData = ['level_id' => $toClass];
        if ($toClassModel->section_id) {
            $updateData['section_id'] = (int) $toClassModel->section_id;
        }

        User::where('school_id', $schoolId)
            ->withRole('student')
            ->whereIn('id', $studentIds)
            ->update($updateData);

        // If class belongs to a section, clean up invalid cross-section departments for promoted students
        if ($toClassModel->section_id) {
            $toSectionId = (int) $toClassModel->section_id;

            $validDeptIds = \App\Models\Subject::where('school_id', $schoolId)
                ->whereNull('archived_at')
                ->where(function ($q) use ($toSectionId) {
                    $q->whereNull('section_id')->orWhere('section_id', $toSectionId);
                })
                ->whereNotNull('department_id')
                ->pluck('department_id')
                ->unique()
                ->values();

            // Clear department_id for promoted students whose current department does not belong to the new section
            User::where('school_id', $schoolId)
                ->withRole('student')
                ->whereIn('id', $studentIds)
                ->whereNotNull('department_id')
                ->whereNotIn('department_id', $validDeptIds)
                ->update(['department_id' => null]);
        }

        if ($blockedStudents->isNotEmpty()) {
            $unpaidCount = $blockedStudents->count();

            return response()->json([
                'message' => "{$promotedCount} student(s) promoted to {$toClassName} successfully. Note: {$unpaidCount} student(s) have unpaid SchoolProfit platform fees; their official report cards and CBT exams remain locked until platform fees are cleared.",
                'promoted_count' => $promotedCount,
                'unpaid_count' => $unpaidCount,
                'unpaid_students' => $blockedStudents,
                'to_class_name' => $toClassName,
                'has_unpaid_fees' => true,
            ]);
        }

        return response()->json([
            'message' => "{$promotedCount} student(s) promoted to {$toClassName} successfully.",
            'promoted_count' => $promotedCount,
            'to_class_name' => $toClassName,
            'has_unpaid_fees' => false,
        ]);
    }


//method for affective and psychomotor domain

    public function saveRatings(Request $request)
    {
        $auth = Auth::user();

        $request->validate([
            'user_id' => 'required|integer',
            'school_id' => 'required|integer|in:' . $auth->school_id,
            'affective' => 'nullable|array',
            'affective.*.id' => 'required|integer',
            'affective.*.rate' => 'required|integer|min:1|max:5',
            'psychomotor' => 'nullable|array',
            'psychomotor.*.id' => 'required|integer',
            'psychomotor.*.rate' => 'required|integer|min:1|max:5',
        ]);

        $studentExists = User::forSchool($auth->school_id)
            ->withRole('student')
            ->where('id', $request->user_id)
            ->exists();

        if (! $studentExists) {
            return response()->json(['message' => 'Student not found.'], 404);
        }

        // Save Affective ratings
        if (!empty($request->affective)) {
            foreach ($request->affective as $item) {
                UserHasAffectiveDomain::updateOrCreate(
                    [
                        'user_id' => $request->user_id,
                        'school_id' => $request->school_id,
                        'affective_id' => $item['id'],
                    ],
                    ['rate' => $item['rate']]
                );
            }
        }

        // Save Psychomotor ratings
        if (!empty($request->psychomotor)) {
            foreach ($request->psychomotor as $item) {
                UserHasPsychomotorDomain::updateOrCreate(
                    [
                        'user_id' => $request->user_id,
                        'school_id' => $request->school_id,
                        'psychomotor_id' => $item['id'],
                    ],
                    ['rate' => $item['rate']]
                );
            }
        }

        return response()->json(['message' => 'Ratings saved successfully'], 200);
    }

  
    /**
     * Decrypt and return the student's default password
     */
    public function decryptPassword(Request $request)
    {
        $request->validate([
            'user_id' => 'required|integer|exists:users,id',
        ]);

        $auth = Auth::user();

        $student = User::forSchool($auth->school_id)
            ->withRole('student')
            ->findOrFail($request->user_id);

        $decryptedPassword = null;
        try {
            $decryptedPassword = $student->default_password;
        } catch (\Throwable $e) {
            Log::warning('Password decryption failed for student ' . $student->id . ': ' . $e->getMessage());
        }

        if ($decryptedPassword) {
            return response()->json([
                'success' => true,
                'message' => 'Password decrypted successfully',
                'decrypted_password' => $decryptedPassword,
            ], 200);
        }

        return response()->json([
            'success' => false,
            'message' => 'The default password cannot be decrypted because it was encrypted with an older security key or has been updated. You can set a new password in Edit mode.',
            'can_reset' => true,
        ], 200);
    }

    /**
     * Get list of senior students needing department assignment or update
     */
    public function getDepartmentAttention(Request $request): JsonResponse
    {
        $user = Auth::user();
        $schoolId = (int) $user->school_id;
        $normRole = strtolower(str_replace(['-', '_', ' '], '', (string) $user->role));
        $isTeacher = in_array($normRole, ['teacher', 'classteacher', 'subjectteacher'], true);

        $service = app(\App\Services\Students\DepartmentAttentionService::class);
        $data = $service->getStudentsNeedingAttention($schoolId, $isTeacher ? (int) $user->id : null);

        return response()->json($data);
    }

    /**
     * Fast 1-click assignment/update of student's department stream
     */
    public function assignDepartment(Request $request, $studentId): JsonResponse
    {
        $user = Auth::user();
        $schoolId = (int) $user->school_id;

        $request->validate([
            'department_id' => 'required|integer',
        ]);

        $dept = \App\Models\Department::where('school_id', $schoolId)->findOrFail($request->department_id);

        $student = User::where('school_id', $schoolId)
            ->withRole('student')
            ->with('level')
            ->findOrFail($studentId);

        $student->department_id = (int) $dept->id;

        // Keep section_id aligned with class section
        if ($student->level && $student->level->section_id) {
            $student->section_id = (int) $student->level->section_id;
        }

        $student->save();

        return response()->json([
            'success' => true,
            'message' => "{$student->firstname} {$student->surname} assigned to {$dept->name} department successfully.",
            'student' => $student->fresh(['level.section', 'department']),
        ]);
    }

    /**
     * Bulk assignment/update of multiple students to a senior department stream
     */
    public function bulkAssignDepartment(Request $request): JsonResponse
    {
        $user = Auth::user();
        $schoolId = (int) $user->school_id;

        $request->validate([
            'student_ids'   => 'required|array|min:1',
            'student_ids.*' => 'integer',
            'department_id' => 'required|integer',
        ]);

        $dept = \App\Models\Department::where('school_id', $schoolId)->findOrFail($request->department_id);

        $students = User::where('school_id', $schoolId)
            ->withRole('student')
            ->with('level')
            ->whereIn('id', $request->student_ids)
            ->get();

        $count = 0;
        foreach ($students as $student) {
            $student->department_id = (int) $dept->id;
            if ($student->level && $student->level->section_id) {
                $student->section_id = (int) $student->level->section_id;
            }
            $student->save();
            $count++;
        }

        return response()->json([
            'success'        => true,
            'message'        => "{$count} student(s) successfully assigned to {$dept->name} department.",
            'assigned_count' => $count,
        ]);
    }

    public function getDomains(): JsonResponse
    {
        return response()->json([
            'affective_domains' => AffectiveDomain::all(),
            'psychomotor_domains' => PsychomotorDomain::all(),
        ]);
    }

}
