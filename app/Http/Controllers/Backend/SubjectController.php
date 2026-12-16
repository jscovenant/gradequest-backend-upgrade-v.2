<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\Section;
use App\Models\Subject;
use App\Models\TeacherSubject;
use App\Services\AcademicSetupArchiveService;
use App\Services\Results\SubjectService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

class SubjectController extends Controller
{
    /**
     * Get all school subjects with optional filtering (Universal Subject Bank).
     */
    public function index(Request $request): JsonResponse
    {
        $schoolId = (int) Auth::user()->school_id;
        $showArchived = $request->boolean('archived');
        $sectionId = $request->query('section_id');
        $departmentId = $request->query('department_id');
        $search = trim((string) ($request->query('search') ?? $request->query('q') ?? ''));

        $query = Subject::query()
            ->where('school_id', $schoolId)
            ->with(['section:id,name', 'department:id,name'])
            ->when($showArchived, fn ($q) => $q->whereNotNull('archived_at'), fn ($q) => $q->whereNull('archived_at'))
            ->when(! empty($sectionId), fn ($q) => $q->where('section_id', (int) $sectionId))
            ->when(! empty($departmentId), function ($q) use ($departmentId) {
                if ($this->isGeneralDepartment($departmentId)) {
                    $q->whereNull('department_id');
                } else {
                    $q->where('department_id', (int) $departmentId);
                }
            })
            ->when(! empty($search), function ($q) use ($search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('name', 'LIKE', "%{$search}%")
                        ->orWhere('subject_id', 'LIKE', "%{$search}%");
                });
            })
            ->select('id', 'name', 'subject_id', 'department_id', 'section_id', 'class_id', 'archived_at', 'created_at')
            ->orderBy('name');

        $user = Auth::user();
        $userRole = strtolower((string) ($user->role ?? ''));
        $isTeacher = in_array($userRole, ['teacher', 'class_teacher', 'subject_teacher'], true);
        if ($isTeacher && ($request->boolean('for_cbt') || $request->boolean('assigned_only'))) {
            $assignedIds = TeacherSubject::query()
                ->where('teacher_id', (int) $user->id)
                ->pluck('subject_id')
                ->filter()
                ->all();
            $query->whereIn('id', ! empty($assignedIds) ? $assignedIds : [0]);
        }

        $subjects = $query->get();

        return response()->json($subjects);
    }

    /**
     * Legacy & department-filtered subject resolver.
     */
    public function getAllSubjects(Request $request, $departmentId): JsonResponse
    {
        $schoolId = (int) Auth::user()->school_id;

        // If 'all' or no department filter, return all school subjects
        if (in_array(strtolower(trim((string) $departmentId)), ['all', 'any', 'none', '*'], true)) {
            return $this->index($request);
        }

        $department = $this->resolveDepartment($departmentId, $schoolId);

        if (! $this->isGeneralDepartment($departmentId) && ! $department) {
            return response()->json(['message' => 'Department not found'], 404);
        }

        $subjects = Subject::query()
            ->where('school_id', $schoolId)
            ->with(['section:id,name', 'department:id,name'])
            ->when($request->boolean('archived'), fn ($query) => $query->whereNotNull('archived_at'))
            ->when(! $request->boolean('archived') && ! $request->boolean('include_archived'), fn ($query) => $query->whereNull('archived_at'))
            ->when($this->isGeneralDepartment($departmentId), function ($query) {
                $query->whereNull('department_id');
            }, function ($query) use ($department, $request) {
                $includeGeneral = ! $request->has('include_general') || $request->boolean('include_general');

                $query->where(function ($inner) use ($department, $includeGeneral) {
                    $inner->where('department_id', $department->id);

                    if ($includeGeneral) {
                        $inner->orWhereNull('department_id');
                    }
                });
            })
            ->select('id', 'name', 'subject_id', 'department_id', 'section_id', 'class_id', 'archived_at', 'created_at')
            ->orderBy('name')
            ->get();

        $subjects = app(SubjectService::class)->preferGeneralSubjects($subjects);

        return response()->json($subjects->values());
    }

    public function getSections(): JsonResponse
    {
        $schoolId = (int) Auth::user()->school_id;

        $sections = Section::query()
            ->where('school_id', $schoolId)
            ->whereNull('archived_at')
            ->orderBy('id')
            ->get();

        return response()->json($sections);
    }

    public function assignSection(Request $request): JsonResponse
    {
        $request->validate([
            'section_id' => 'required|exists:sections,id',
            'subject_ids' => 'required|array',
            'subject_ids.*' => 'exists:subjects,id',
        ]);

        $schoolId = (int) Auth::user()->school_id;
        $section = Section::where('school_id', $schoolId)
            ->whereNull('archived_at')
            ->find($request->section_id);

        if (! $section) {
            return response()->json(['message' => 'Selected section is archived or unavailable.'], 422);
        }

        Subject::whereIn('id', $request->subject_ids)
            ->where('school_id', $schoolId)
            ->whereNull('archived_at')
            ->update(['section_id' => $request->section_id]);

        return response()->json(['message' => 'Subjects successfully assigned to section']);
    }

    private function findDuplicateSubjectInSection(int $schoolId, string $name, ?int $sectionId, ?int $ignoreId = null): ?Subject
    {
        return Subject::query()
            ->where('school_id', $schoolId)
            ->whereRaw('LOWER(TRIM(name)) = ?', [strtolower(trim($name))])
            ->whereNull('archived_at')
            ->when($sectionId, fn ($q) => $q->where('section_id', $sectionId), fn ($q) => $q->whereNull('section_id'))
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->first();
    }

    /**
     * Create a new Subject (Unique per academic section in the school).
     */
    public function storeSubject(Request $request, $departmentId = null): JsonResponse
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'section_id' => 'nullable|integer|exists:sections,id',
            'department_id' => 'nullable',
            'is_general' => 'nullable|boolean',
        ]);

        $schoolId = (int) Auth::user()->school_id;
        $name = trim((string) $request->name);
        $sectionId = $request->filled('section_id') ? (int) $request->section_id : null;

        // Resolve department if specified
        $deptIdInput = $request->input('department_id', $departmentId);
        $isGeneral = $request->boolean('is_general') || $this->isGeneralDepartment($deptIdInput);
        $resolvedDepartmentId = null;

        if (! $isGeneral && ! empty($deptIdInput)) {
            $department = $this->resolveDepartment($deptIdInput, $schoolId);
            if ($department) {
                $resolvedDepartmentId = (int) $department->id;
            }
        }

        // Section-scoped duplicate check (same subject name may exist in different sections, e.g. Primary vs Junior vs Senior)
        $existingSubject = $this->findDuplicateSubjectInSection($schoolId, $name, $sectionId);

        if ($existingSubject) {
            return response()->json([
                'message' => "A subject named '{$existingSubject->name}' already exists in this academic section. You can allocate it from Subject Allocation without creating duplicates.",
                'subject' => $existingSubject,
            ], 422);
        }

        // 4. Generate clean subject code (e.g. MTH001, ENG002, SUB003)
        $cleanWord = preg_replace('/[^A-Za-z]/', '', $name);
        $prefix = strlen($cleanWord) >= 3 ? strtoupper(substr($cleanWord, 0, 3)) : 'SUB';
        $totalSchoolSubjects = Subject::where('school_id', $schoolId)->whereNull('archived_at')->count();
        $subjectCode = $prefix . str_pad($totalSchoolSubjects + 1, 3, '0', STR_PAD_LEFT);

        $subject = Subject::create([
            'name' => $name,
            'subject_id' => $subjectCode,
            'department_id' => $resolvedDepartmentId,
            'section_id' => $sectionId,
            'school_id' => $schoolId,
        ]);

        $subject->load(['section:id,name', 'department:id,name']);

        return response()->json([
            'message' => "Subject '{$subject->name}' added successfully. You can now assign it to classes.",
            'subject' => $subject,
            'subject_code' => $subjectCode,
        ], 201);
    }

    public function edit($id): JsonResponse
    {
        $subject = Subject::where('school_id', Auth::user()->school_id)
            ->with(['section:id,name', 'department:id,name'])
            ->whereNull('archived_at')
            ->findOrFail($id);

        return response()->json($subject);
    }

    public function update(Request $request, $id): JsonResponse
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'section_id' => 'nullable|integer|exists:sections,id',
            'department_id' => 'nullable',
            'is_general' => 'nullable|boolean',
        ]);

        $schoolId = (int) Auth::user()->school_id;
        $subject = Subject::where('school_id', $schoolId)
            ->whereNull('archived_at')
            ->findOrFail($id);

        $name = trim((string) $request->name);
        $targetSectionId = $request->has('section_id')
            ? ($request->filled('section_id') ? (int) $request->section_id : null)
            : ($subject->section_id ? (int) $subject->section_id : null);

        // Check uniqueness within target academic section on other active subjects in the school
        $duplicate = $this->findDuplicateSubjectInSection($schoolId, $name, $targetSectionId, (int) $id);

        if ($duplicate) {
            return response()->json([
                'message' => "Another subject named '{$name}' already exists in this academic section.",
            ], 422);
        }

        $deptIdInput = $request->input('department_id');
        $isGeneral = $request->boolean('is_general') || $this->isGeneralDepartment($deptIdInput);
        $resolvedDepartmentId = null;

        if (! $isGeneral && ! empty($deptIdInput)) {
            $department = $this->resolveDepartment($deptIdInput, $schoolId);
            if ($department) {
                $resolvedDepartmentId = (int) $department->id;
            }
        }

        $subject->name = $name;
        $subject->department_id = $resolvedDepartmentId;
        if ($request->has('section_id')) {
            $subject->section_id = $request->filled('section_id') ? (int) $request->section_id : null;
        }
        $subject->save();

        $subject->load(['section:id,name', 'department:id,name']);

        return response()->json([
            'message' => 'Subject updated successfully',
            'subject' => $subject,
        ]);
    }

    public function destroy($id): JsonResponse
    {
        $subject = Subject::where('school_id', Auth::user()->school_id)->find($id);

        if (! $subject) {
            return response()->json(['message' => 'Subject not found'], 404);
        }

        $usedInResults = app(AcademicSetupArchiveService::class)->subjectHasResultRecords($subject);

        $subject->forceFill(['archived_at' => now()])->save();

        return response()->json([
            'message' => $usedInResults
                ? 'This subject is used in past results. It has been archived and will no longer appear for new subject allocation.'
                : 'Subject archived successfully.',
            'archived' => true,
            'used_in_results' => $usedInResults,
        ]);
    }

    public function restore($id): JsonResponse
    {
        $schoolId = (int) Auth::user()->school_id;

        $subject = Subject::where('school_id', $schoolId)
            ->whereNotNull('archived_at')
            ->find($id);

        if (! $subject) {
            return response()->json(['message' => 'Archived subject not found'], 404);
        }

        $exists = (bool) $this->findDuplicateSubjectInSection(
            $schoolId,
            (string) $subject->name,
            $subject->section_id ? (int) $subject->section_id : null,
            (int) $subject->id
        );

        if ($exists) {
            return response()->json(['message' => 'An active subject with this name already exists in this section. Rename or merge it before restoring.'], 422);
        }

        $subject->forceFill(['archived_at' => null])->save();

        return response()->json([
            'message' => 'Subject restored successfully.',
            'archived' => false,
        ]);
    }

    public function bulkArchive(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'subject_ids' => ['required', 'array', 'min:1'],
            'subject_ids.*' => ['integer'],
        ]);

        $schoolId = (int) Auth::user()->school_id;
        $subjectIds = array_values(array_unique(array_filter($validated['subject_ids'])));

        $count = Subject::where('school_id', $schoolId)
            ->whereIn('id', $subjectIds)
            ->whereNull('archived_at')
            ->update(['archived_at' => now()]);

        return response()->json([
            'message' => "Successfully archived {$count} subject(s).",
            'affected_count' => $count,
        ]);
    }

    public function bulkRestore(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'subject_ids' => ['required', 'array', 'min:1'],
            'subject_ids.*' => ['integer'],
        ]);

        $schoolId = (int) Auth::user()->school_id;
        $subjectIds = array_values(array_unique(array_filter($validated['subject_ids'])));

        $archivedSubjects = Subject::where('school_id', $schoolId)
            ->whereIn('id', $subjectIds)
            ->whereNotNull('archived_at')
            ->get();

        $activeNames = Subject::where('school_id', $schoolId)
            ->whereNull('archived_at')
            ->pluck('name')
            ->map(fn ($n) => strtolower(trim($n)))
            ->toArray();

        $restoredCount = 0;
        $skippedConflicts = [];

        foreach ($archivedSubjects as $sub) {
            $normalizedName = strtolower(trim($sub->name));
            if (in_array($normalizedName, $activeNames)) {
                $skippedConflicts[] = $sub->name;
                continue;
            }
            $sub->forceFill(['archived_at' => null])->save();
            $activeNames[] = $normalizedName;
            $restoredCount++;
        }

        $msg = "Successfully restored {$restoredCount} subject(s).";
        if (!empty($skippedConflicts)) {
            $msg .= " Skipped " . count($skippedConflicts) . " subject(s) because active subjects with the same name already exist (" . implode(', ', array_slice($skippedConflicts, 0, 3)) . (count($skippedConflicts) > 3 ? '...' : '') . ").";
        }

        return response()->json([
            'message' => $msg,
            'restored_count' => $restoredCount,
            'skipped_conflicts' => $skippedConflicts,
        ]);
    }

    /**
     * Bulk seed standard Nigerian/WAEC curriculum subjects into the school.
     */
    public function seedCurriculum(Request $request): JsonResponse
    {
        $schoolId = (int) Auth::user()->school_id;
        $category = $request->input('category'); // 'primary', 'junior', 'senior_core', 'senior_science', 'senior_arts', 'senior_commercial', 'senior_vocational', 'all'
        $requestedSubjects = $request->input('subjects'); // array of { name, code?, section_id?, department_id? }

        $definitions = $this->getCurriculumDefinitions();

        $subjectsToProcess = [];

        $categoryKey = $category === 'senior_core' ? 'senior_compulsory' : $category;

        if (is_array($requestedSubjects) && count($requestedSubjects) > 0) {
            $subjectsToProcess = $requestedSubjects;
        } elseif (!empty($categoryKey) && isset($definitions[$categoryKey])) {
            $subjectsToProcess = $definitions[$categoryKey];
        } elseif ($category === 'all') {
            foreach ($definitions as $catList) {
                foreach ($catList as $item) {
                    $subjectsToProcess[] = $item;
                }
            }
        } else {
            return response()->json([
                'message' => 'Invalid category or subjects list specified.',
                'available_categories' => array_keys($definitions),
            ], 422);
        }

        // Resolve Sections of the school
        $sections = Section::where('school_id', $schoolId)->whereNull('archived_at')->get();
        $primarySec = $sections->first(fn ($s) => preg_match('/primary|nursery|basic|grade|kinder/i', $s->name));
        $juniorSec = $sections->first(fn ($s) => preg_match('/junior|jss/i', $s->name));
        $seniorSec = $sections->first(fn ($s) => preg_match('/senior|sss/i', $s->name));

        // Resolve Departments of the school
        $departments = Department::where('school_id', $schoolId)->whereNull('archived_at')->get();
        $scienceDept = $departments->first(fn ($d) => preg_match('/science/i', $d->name));
        $artsDept = $departments->first(fn ($d) => preg_match('/art|humanit/i', $d->name));
        $commercialDept = $departments->first(fn ($d) => preg_match('/commercial|business/i', $d->name));
        $vocationalDept = $departments->first(fn ($d) => preg_match('/vocat|tech/i', $d->name));

        $createdCount = 0;
        $existingCount = 0;
        $processed = [];

        foreach ($subjectsToProcess as $item) {
            $name = trim((string) ($item['name'] ?? ''));
            if (empty($name)) {
                continue;
            }

            // Determine Section ID first so duplicate check is section-scoped
            $secId = null;
            if (isset($item['section_id']) && ! empty($item['section_id'])) {
                $secId = (int) $item['section_id'];
            } else {
                $sectionTag = $item['section_tag'] ?? '';
                if ($sectionTag === 'primary' && $primarySec) $secId = (int) $primarySec->id;
                elseif ($sectionTag === 'junior' && $juniorSec) $secId = (int) $juniorSec->id;
                elseif ($sectionTag === 'senior' && $seniorSec) $secId = (int) $seniorSec->id;
            }

            // Determine Department ID
            $deptId = null;
            if (isset($item['department_id']) && ! empty($item['department_id'])) {
                $deptId = (int) $item['department_id'];
            } else {
                $deptTag = $item['dept_tag'] ?? '';
                if ($deptTag === 'science' && $scienceDept) $deptId = (int) $scienceDept->id;
                elseif ($deptTag === 'arts' && $artsDept) $deptId = (int) $artsDept->id;
                elseif ($deptTag === 'commercial' && $commercialDept) $deptId = (int) $commercialDept->id;
                elseif ($deptTag === 'vocational' && $vocationalDept) $deptId = (int) $vocationalDept->id;
            }

            $existing = $this->findDuplicateSubjectInSection($schoolId, $name, $secId);

            if ($existing) {
                $existingCount++;
                $processed[] = $existing;
                continue;
            }

            // Determine code
            $code = $item['code'] ?? null;
            if (empty($code)) {
                $cleanWord = preg_replace('/[^A-Za-z]/', '', $name);
                $prefix = strlen($cleanWord) >= 3 ? strtoupper(substr($cleanWord, 0, 3)) : 'SUB';
                $total = Subject::where('school_id', $schoolId)->whereNull('archived_at')->count();
                $code = $prefix . str_pad($total + 1, 3, '0', STR_PAD_LEFT);
            }

            $created = Subject::create([
                'name' => $name,
                'subject_id' => $code,
                'school_id' => $schoolId,
                'section_id' => $secId,
                'department_id' => $deptId,
            ]);

            $createdCount++;
            $processed[] = $created;
        }

        return response()->json([
            'message' => "Curriculum processed: {$createdCount} subjects added, {$existingCount} already existed.",
            'created_count' => $createdCount,
            'existing_count' => $existingCount,
            'total_processed' => count($processed),
        ]);
    }

    public function getCurriculumTemplates(): JsonResponse
    {
        return response()->json($this->getCurriculumDefinitions());
    }

    private function getCurriculumDefinitions(): array
    {
        return [
            'primary' => [
                ['name' => 'Mathematics', 'code' => 'MTH', 'section_tag' => 'primary'],
                ['name' => 'English Studies', 'code' => 'ENG', 'section_tag' => 'primary'],
                ['name' => 'Basic Science & Technology', 'code' => 'BST', 'section_tag' => 'primary'],
                ['name' => 'Social Studies', 'code' => 'SOS', 'section_tag' => 'primary'],
                ['name' => 'Civic Education', 'code' => 'CIV', 'section_tag' => 'primary'],
                ['name' => 'Quantitative Reasoning', 'code' => 'QTR', 'section_tag' => 'primary'],
                ['name' => 'Verbal Reasoning', 'code' => 'VRB', 'section_tag' => 'primary'],
                ['name' => 'Christian Religious Studies (CRS)', 'code' => 'CRS', 'section_tag' => 'primary'],
                ['name' => 'Islamic Religious Studies (IRS)', 'code' => 'IRS', 'section_tag' => 'primary'],
                ['name' => 'Cultural & Creative Arts (CCA)', 'code' => 'CCA', 'section_tag' => 'primary'],
                ['name' => 'Physical & Health Education (PHE)', 'code' => 'PHE', 'section_tag' => 'primary'],
                ['name' => 'Agricultural Science', 'code' => 'AGR', 'section_tag' => 'primary'],
                ['name' => 'Home Economics', 'code' => 'HEC', 'section_tag' => 'primary'],
                ['name' => 'Computer Studies / ICT', 'code' => 'ICT', 'section_tag' => 'primary'],
                ['name' => 'Handwriting & Phonics', 'code' => 'HWT', 'section_tag' => 'primary'],
                ['name' => 'French Language', 'code' => 'FRN', 'section_tag' => 'primary'],
            ],
            'junior' => [
                ['name' => 'English Studies', 'code' => 'ENG', 'section_tag' => 'junior'],
                ['name' => 'General Mathematics', 'code' => 'MTH', 'section_tag' => 'junior'],
                ['name' => 'Basic Science', 'code' => 'BSC', 'section_tag' => 'junior'],
                ['name' => 'Basic Technology', 'code' => 'BTE', 'section_tag' => 'junior'],
                ['name' => 'Business Studies', 'code' => 'BST', 'section_tag' => 'junior'],
                ['name' => 'Social Studies', 'code' => 'SOS', 'section_tag' => 'junior'],
                ['name' => 'Civic Education', 'code' => 'CIV', 'section_tag' => 'junior'],
                ['name' => 'Agricultural Science', 'code' => 'AGR', 'section_tag' => 'junior'],
                ['name' => 'Home Economics', 'code' => 'HEC', 'section_tag' => 'junior'],
                ['name' => 'Computer Studies / ICT', 'code' => 'ICT', 'section_tag' => 'junior'],
                ['name' => 'Physical & Health Education (PHE)', 'code' => 'PHE', 'section_tag' => 'junior'],
                ['name' => 'Cultural & Creative Arts (CCA)', 'code' => 'CCA', 'section_tag' => 'junior'],
                ['name' => 'Christian Religious Studies (CRS)', 'code' => 'CRS', 'section_tag' => 'junior'],
                ['name' => 'Islamic Religious Studies (IRS)', 'code' => 'IRS', 'section_tag' => 'junior'],
                ['name' => 'French Language', 'code' => 'FRN', 'section_tag' => 'junior'],
                ['name' => 'Nigerian Language', 'code' => 'NLN', 'section_tag' => 'junior'],
            ],
            'senior_compulsory' => [
                ['name' => 'English Language', 'code' => 'ENG', 'section_tag' => 'senior', 'dept_tag' => 'general'],
                ['name' => 'General Mathematics', 'code' => 'MTH', 'section_tag' => 'senior', 'dept_tag' => 'general'],
                ['name' => 'Civic Education', 'code' => 'CIV', 'section_tag' => 'senior', 'dept_tag' => 'general'],
                ['name' => 'Economics', 'code' => 'ECO', 'section_tag' => 'senior', 'dept_tag' => 'general'],
                ['name' => 'Data Processing', 'code' => 'DTP', 'section_tag' => 'senior', 'dept_tag' => 'general'],
                ['name' => 'Trade & Entrepreneurship', 'code' => 'TRD', 'section_tag' => 'senior', 'dept_tag' => 'general'],
            ],
            'senior_science' => [
                ['name' => 'Physics', 'code' => 'PHY', 'section_tag' => 'senior', 'dept_tag' => 'science'],
                ['name' => 'Chemistry', 'code' => 'CHM', 'section_tag' => 'senior', 'dept_tag' => 'science'],
                ['name' => 'Biology', 'code' => 'BIO', 'section_tag' => 'senior', 'dept_tag' => 'science'],
                ['name' => 'Further Mathematics', 'code' => 'FMT', 'section_tag' => 'senior', 'dept_tag' => 'science'],
                ['name' => 'Agricultural Science', 'code' => 'AGR', 'section_tag' => 'senior', 'dept_tag' => 'science'],
                ['name' => 'Technical Drawing', 'code' => 'TDR', 'section_tag' => 'senior', 'dept_tag' => 'science'],
                ['name' => 'Geography', 'code' => 'GEO', 'section_tag' => 'senior', 'dept_tag' => 'science'],
            ],
            'senior_arts' => [
                ['name' => 'Literature in English', 'code' => 'LIT', 'section_tag' => 'senior', 'dept_tag' => 'arts'],
                ['name' => 'Government', 'code' => 'GOV', 'section_tag' => 'senior', 'dept_tag' => 'arts'],
                ['name' => 'Christian Religious Studies (CRS)', 'code' => 'CRS', 'section_tag' => 'senior', 'dept_tag' => 'arts'],
                ['name' => 'Islamic Religious Studies (IRS)', 'code' => 'IRS', 'section_tag' => 'senior', 'dept_tag' => 'arts'],
                ['name' => 'History', 'code' => 'HIS', 'section_tag' => 'senior', 'dept_tag' => 'arts'],
                ['name' => 'Visual Arts', 'code' => 'ART', 'section_tag' => 'senior', 'dept_tag' => 'arts'],
                ['name' => 'Music', 'code' => 'MUS', 'section_tag' => 'senior', 'dept_tag' => 'arts'],
                ['name' => 'French Language', 'code' => 'FRN', 'section_tag' => 'senior', 'dept_tag' => 'arts'],
                ['name' => 'Nigerian Language', 'code' => 'NLN', 'section_tag' => 'senior', 'dept_tag' => 'arts'],
            ],
            'senior_commercial' => [
                ['name' => 'Financial Accounting', 'code' => 'ACC', 'section_tag' => 'senior', 'dept_tag' => 'commercial'],
                ['name' => 'Commerce', 'code' => 'COM', 'section_tag' => 'senior', 'dept_tag' => 'commercial'],
                ['name' => 'Book Keeping', 'code' => 'BKK', 'section_tag' => 'senior', 'dept_tag' => 'commercial'],
                ['name' => 'Store Management', 'code' => 'STM', 'section_tag' => 'senior', 'dept_tag' => 'commercial'],
                ['name' => 'Office Practice', 'code' => 'OFP', 'section_tag' => 'senior', 'dept_tag' => 'commercial'],
                ['name' => 'Insurance', 'code' => 'INS', 'section_tag' => 'senior', 'dept_tag' => 'commercial'],
            ],
            'senior_vocational' => [
                ['name' => 'Food & Nutrition', 'code' => 'FDN', 'section_tag' => 'senior', 'dept_tag' => 'vocational'],
                ['name' => 'Clothing & Textiles', 'code' => 'CLT', 'section_tag' => 'senior', 'dept_tag' => 'vocational'],
                ['name' => 'Auto Mechanics', 'code' => 'MEC', 'section_tag' => 'senior', 'dept_tag' => 'vocational'],
                ['name' => 'Building Construction', 'code' => 'BLD', 'section_tag' => 'senior', 'dept_tag' => 'vocational'],
                ['name' => 'Electrical Installation', 'code' => 'ELE', 'section_tag' => 'senior', 'dept_tag' => 'vocational'],
                ['name' => 'Woodwork', 'code' => 'WDW', 'section_tag' => 'senior', 'dept_tag' => 'vocational'],
            ],
        ];
    }

    private function isGeneralDepartment($departmentId): bool
    {
        if (is_null($departmentId) || $departmentId === '') {
            return true;
        }
        $value = strtolower(trim((string) $departmentId));

        return in_array($value, ['0', 'general', 'common', 'all', 'none'], true);
    }

    private function resolveDepartment($departmentId, int $schoolId): ?Department
    {
        if ($this->isGeneralDepartment($departmentId)) {
            return null;
        }

        return Department::query()
            ->where('school_id', $schoolId)
            ->whereNull('archived_at')
            ->find($departmentId);
    }
}
