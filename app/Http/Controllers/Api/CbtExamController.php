<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CbtAttempt;
use App\Models\CbtExam;
use App\Models\CbtExamSection;
use App\Models\CbtQuestion;
use App\Models\CbtQuestionGroup;
use App\Models\LessonNote;
use App\Models\TeacherSubject;
use App\Services\Cbt\CbtQuestionImportService;
use App\Services\Cbt\AiCbtQuestionGeneratorService;
use App\Services\Cbt\CbtSessionRecoveryService;
use App\Services\CbtAccessService;
use App\Services\SubscriptionAiCreditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use App\Exports\ResultTemplateExport;
use Carbon\Carbon;
use Maatwebsite\Excel\Facades\Excel;
use Maatwebsite\Excel\Excel as ExcelFormat;

class CbtExamController extends Controller
{
    public function __construct(
        private readonly CbtAccessService $access,
        private readonly CbtSessionRecoveryService $recovery,
    )
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->access->ensureCanUse($request->user(), 'online');

        $query = CbtExam::query()
            ->with(['subject:id,name,department_id,section_id,class_id', 'class:id,name', 'section:id,name', 'department:id,name', 'term:id,name', 'academicSession:id,name', 'schedules'])
            ->withCount(['sections', 'questionGroups', 'questions', 'attempts'])
            ->latest();

        $userRole = strtolower((string) ($request->user()?->role ?? ''));
        if (in_array($userRole, ['teacher', 'class_teacher', 'subject_teacher'], true)) {
            $assignedSubjectIds = TeacherSubject::query()
                ->where('teacher_id', (int) $request->user()->id)
                ->pluck('subject_id')
                ->filter()
                ->all();

            $enrolledLevelIds = DB::table('teacher_enrollments')
                ->where('user_id', (int) $request->user()->id)
                ->where('enroll', 1)
                ->pluck('level_id')
                ->filter()
                ->all();

            $query->where(function ($q) use ($request, $assignedSubjectIds, $enrolledLevelIds) {
                $q->where('created_by', (int) $request->user()->id);
                if (! empty($assignedSubjectIds)) {
                    $q->orWhereIn('subject_id', $assignedSubjectIds);
                }
                if (! empty($enrolledLevelIds)) {
                    $q->orWhereIn('class_id', $enrolledLevelIds);
                }
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('delivery_mode')) {
            $query->where('delivery_mode', $request->query('delivery_mode'));
        }

        $schoolId = (int) $request->user()->school_id;
        $activeSessionId = DB::table('academic_sessions')
            ->where('school_id', $schoolId)
            ->whereNull('archived_at')
            ->where('is_current', 1)
            ->value('id') ?: DB::table('academic_sessions')
            ->where('school_id', $schoolId)
            ->whereNull('archived_at')
            ->orderByDesc('id')
            ->value('id');

        $activeTermId = DB::table('terms')
            ->where('school_id', $schoolId)
            ->whereNull('archived_at')
            ->where(function ($q) {
                $q->where('status', 'Active')->orWhere('status', 'active');
            })
            ->orderByRaw('COALESCE(sort_order, 999999) ASC')
            ->orderBy('id')
            ->value('id') ?: DB::table('terms')
            ->where('school_id', $schoolId)
            ->whereNull('archived_at')
            ->orderBy('id')
            ->value('id');

        $hasSessionFilter = $request->has('academic_session_id');
        $hasTermFilter = $request->has('term_id');
        $showAllPeriods = $request->query('all_periods') === '1' || $request->query('all_periods') === 'true';

        if ($hasSessionFilter) {
            $sessVal = $request->query('academic_session_id');
            if ($sessVal !== 'all' && !empty($sessVal)) {
                $query->where('academic_session_id', (int) $sessVal);
            }
        } elseif (!$showAllPeriods && $activeSessionId) {
            $query->where('academic_session_id', (int) $activeSessionId);
        }

        if ($hasTermFilter) {
            $termVal = $request->query('term_id');
            if ($termVal !== 'all' && !empty($termVal)) {
                $query->where('term_id', (int) $termVal);
            }
        } elseif (!$showAllPeriods && $activeTermId) {
            $query->where('term_id', (int) $activeTermId);
        }

        if ($request->filled('subject_id')) {
            $query->where('subject_id', (int) $request->query('subject_id'));
        }

        if ($request->filled('class_id')) {
            $query->where('class_id', (int) $request->query('class_id'));
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->query('search'));
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                  ->orWhere('exam_code', 'like', "%{$search}%");
            });
        }

        return response()->json([
            'exams' => $query->paginate((int) $request->query('per_page', 50)),
            'active_session_id' => $activeSessionId ? (int) $activeSessionId : null,
            'active_term_id' => $activeTermId ? (int) $activeTermId : null,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->normalizeExamData($this->validateExam($request));
        $this->ensureExamSetupBelongsToSchool($request, $data);
        $this->ensureTeacherCanAccessSubject($request->user(), $data['subject_id'] ?? null);
        $schedule = $data['_schedule'] ?? null;
        unset($data['_schedule']);
        $this->access->ensureCanUse($request->user(), $this->requiresOffline($data['delivery_mode']) ? 'offline' : 'online');

        $exam = DB::transaction(function () use ($request, $data, $schedule) {
            $exam = CbtExam::create($data + [
                'created_by' => $request->user()->id,
                'school_id' => $request->user()->school_id,
                'exam_code' => $data['exam_code'] ?? 'CBT-' . now()->format('ymd') . '-' . strtoupper(substr(md5(uniqid('', true)), 0, 6)),
            ]);

            $this->syncSchedule($exam, $schedule);

            return $exam;
        });

        return response()->json([
            'message' => 'CBT exam created.',
            'exam' => $exam->fresh(['subject', 'class', 'section', 'department', 'term', 'academicSession', 'schedules']),
        ], 201);
    }

    public function show(Request $request, CbtExam $exam): JsonResponse
    {
        $this->ensureSameSchool($request, $exam);
        $this->ensureTeacherCanAccessExam($request->user(), $exam);
        $this->access->ensureCanUse($request->user(), $this->requiresOffline($exam->delivery_mode) ? 'offline' : 'online');

        return response()->json([
            'exam' => $exam->load([
                'subject:id,name,department_id,section_id,class_id',
                'class:id,name',
                'section:id,name',
                'department:id,name',
                'term:id,name',
                'academicSession:id,name',
                'schedules',
                'sections.questionGroups.questions.options',
                'sections.questions.options',
                'questionGroups.questions.options',
                'questions.options',
                'attempts' => fn ($query) => $query
                    ->with(['student:id,firstname,surname,reg_no,level_id', 'student.level:id,name'])
                    ->with(['answers:id,attempt_id,selected_option_ids,answer_text'])
                    ->withCount(['answers', 'events'])
                    ->latest(),
            ]),
        ]);
    }

    public function update(Request $request, CbtExam $exam): JsonResponse
    {
        $this->ensureSameSchool($request, $exam);
        $this->ensureTeacherCanAccessExam($request->user(), $exam);
        abort_if($exam->attempts()->exists(), 422, 'This CBT exam has already been attempted by students and cannot be modified or rescheduled.');

        $data = $this->normalizeExamData($this->validateExam($request));
        $this->ensureExamSetupBelongsToSchool($request, $data);
        $this->ensureTeacherCanAccessSubject($request->user(), $data['subject_id'] ?? null);
        $schedule = $data['_schedule'] ?? null;
        unset($data['_schedule']);
        if (array_key_exists('settings', $data) && is_array($data['settings'])) {
            $data['settings'] = array_merge(is_array($exam->settings) ? $exam->settings : [], $data['settings']);
        }
        $this->access->ensureCanUse($request->user(), $this->requiresOffline($data['delivery_mode']) ? 'offline' : 'online');

        DB::transaction(function () use ($exam, $data, $schedule) {
            $exam->update($data);
            $this->syncSchedule($exam, $schedule);
        });

        Cache::forget("cbt_exam_blocks_{$exam->id}");
        Cache::forget("cbt_exam_blocks_v2_{$exam->id}");

        return response()->json([
            'message' => 'CBT exam updated.',
            'exam' => $exam->fresh(['subject', 'class', 'section', 'department', 'term', 'academicSession', 'schedules']),
        ]);
    }

    public function destroy(Request $request, CbtExam $exam): JsonResponse
    {
        $this->ensureSameSchool($request, $exam);
        $this->ensureTeacherCanAccessExam($request->user(), $exam);
        abort_if($exam->attempts()->exists(), 422, 'This CBT exam already has student attempts. Archive it instead.');

        Cache::forget("cbt_exam_blocks_{$exam->id}");
        $exam->delete();

        return response()->json(['message' => 'CBT exam deleted.']);
    }

    /**
     * POST /api/cbt/exams/{exam}/reuse
     * Copies an examination and all its sections/questions to a new academic session and term
     * while preserving the original exam and its historical student results untouched.
     */
    public function reuse(Request $request, CbtExam $exam): JsonResponse
    {
        $this->ensureSameSchool($request, $exam);
        $this->ensureTeacherCanAccessExam($request->user(), $exam);
        $this->access->ensureCanUse($request->user(), $this->requiresOffline($exam->delivery_mode) ? 'offline' : 'online');

        $validated = $request->validate([
            'academic_session_id' => ['required', 'exists:academic_sessions,id'],
            'term_id' => ['required', 'exists:terms,id'],
            'title' => ['nullable', 'string', 'max:255'],
            'class_id' => ['nullable', 'exists:student_classes,id'],
            'section_id' => ['nullable', 'exists:sections,id'],
            'department_id' => ['nullable', 'exists:departments,id'],
            'subject_id' => ['nullable', 'exists:subjects,id'],
            'duration_minutes' => ['nullable', 'integer', 'min:1', 'max:600'],
            'pass_mark' => ['nullable', 'numeric', 'min:0'],
            'delivery_mode' => ['nullable', Rule::in(['online', 'offline', 'hybrid'])],
            'general_instructions' => ['nullable', 'string'],
            'schedule' => ['nullable', 'array'],
            'schedule.exam_date' => ['nullable', 'date'],
            'schedule.starts_at' => ['nullable', 'string', 'max:10'],
            'schedule.ends_at' => ['nullable', 'string', 'max:10'],
            'schedule.venue' => ['nullable', 'string', 'max:120'],
        ]);

        $schoolId = (int) $request->user()->school_id;

        abort_unless(
            \App\Models\AcademicSession::where('school_id', $schoolId)->whereKey($validated['academic_session_id'])->exists(),
            422,
            'The selected target academic session is not valid for this school.'
        );
        abort_unless(
            \App\Models\Term::where('school_id', $schoolId)->whereKey($validated['term_id'])->exists(),
            422,
            'The selected target term is not valid for this school.'
        );

        $targetSubjectId = ! empty($validated['subject_id']) ? (int) $validated['subject_id'] : (int) $exam->subject_id;
        $this->ensureTeacherCanAccessSubject($request->user(), $targetSubjectId);

        $targetClassId = array_key_exists('class_id', $validated) ? (! empty($validated['class_id']) ? (int) $validated['class_id'] : null) : $exam->class_id;
        $targetSectionId = array_key_exists('section_id', $validated) ? (! empty($validated['section_id']) ? (int) $validated['section_id'] : null) : $exam->section_id;
        $targetDepartmentId = array_key_exists('department_id', $validated) ? (! empty($validated['department_id']) ? (int) $validated['department_id'] : null) : $exam->department_id;

        $targetSetup = [
            'subject_id' => $targetSubjectId,
            'class_id' => $targetClassId,
            'section_id' => $targetSectionId,
            'department_id' => $targetDepartmentId,
            'term_id' => $validated['term_id'],
            'academic_session_id' => $validated['academic_session_id'],
        ];
        $this->ensureExamSetupBelongsToSchool($request, $targetSetup);

        $newExam = DB::transaction(function () use ($request, $exam, $validated, $schoolId, $targetSubjectId, $targetClassId, $targetSectionId, $targetDepartmentId) {
            $exam->loadMissing([
                'sections.questionGroups.questions.options',
                'sections.questions.options',
                'questionGroups.questions.options',
                'questions.options',
            ]);

            $title = ! empty($validated['title']) ? trim($validated['title']) : ($exam->title . ' (Session Copy)');

            $newExam = CbtExam::create([
                'school_id' => $schoolId,
                'created_by' => $request->user()->id,
                'subject_id' => $targetSubjectId,
                'class_id' => $targetClassId,
                'section_id' => $targetSectionId,
                'department_id' => $targetDepartmentId,
                'term_id' => $validated['term_id'],
                'academic_session_id' => $validated['academic_session_id'],
                'title' => $title,
                'exam_code' => 'CBT-' . now()->format('ymd') . '-' . strtoupper(substr(md5(uniqid('', true)), 0, 6)),
                'delivery_mode' => $validated['delivery_mode'] ?? $exam->delivery_mode,
                'status' => 'draft',
                'duration_minutes' => $validated['duration_minutes'] ?? $exam->duration_minutes,
                'total_marks' => (float) ($exam->total_marks ?? 0),
                'pass_mark' => array_key_exists('pass_mark', $validated) && $validated['pass_mark'] !== null ? $validated['pass_mark'] : ($exam->pass_mark ?? 50),
                'max_attempts' => $exam->max_attempts ?? 1,
                'shuffle_questions' => (bool) $exam->shuffle_questions,
                'shuffle_options' => (bool) $exam->shuffle_options,
                'show_result_after_submit' => (bool) $exam->show_result_after_submit,
                'calculator_enabled' => (bool) $exam->calculator_enabled,
                'access_code_required' => (bool) $exam->access_code_required,
                'access_code' => $exam->access_code,
                'general_instructions' => array_key_exists('general_instructions', $validated) ? $validated['general_instructions'] : $exam->general_instructions,
                'settings' => $exam->settings,
                'starts_at' => null,
                'ends_at' => null,
                'published_at' => null,
            ]);

            $sectionMap = [];
            foreach ($exam->sections as $oldSec) {
                $newSec = $newExam->sections()->create([
                    'title' => $oldSec->title,
                    'instructions' => $oldSec->instructions,
                    'sort_order' => $oldSec->sort_order,
                    'default_marks' => $oldSec->default_marks,
                    'shuffle_questions' => $oldSec->shuffle_questions,
                ]);
                $sectionMap[$oldSec->id] = $newSec->id;
            }

            $groupMap = [];
            foreach ($exam->questionGroups as $oldGrp) {
                $newGrp = $newExam->questionGroups()->create([
                    'section_id' => $oldGrp->section_id ? ($sectionMap[$oldGrp->section_id] ?? null) : null,
                    'group_type' => $oldGrp->group_type,
                    'title' => $oldGrp->title,
                    'instructions' => $oldGrp->instructions,
                    'passage' => $oldGrp->passage,
                    'sort_order' => $oldGrp->sort_order,
                ]);
                $groupMap[$oldGrp->id] = $newGrp->id;
            }

            foreach ($exam->questions as $oldQ) {
                $newSectionId = $oldQ->section_id ? ($sectionMap[$oldQ->section_id] ?? null) : null;
                $newGroupId = $oldQ->question_group_id ? ($groupMap[$oldQ->question_group_id] ?? null) : null;

                $newQ = $newExam->questions()->create([
                    'section_id' => $newSectionId,
                    'question_group_id' => $newGroupId,
                    'question_type' => $oldQ->question_type,
                    'question_text' => $oldQ->question_text,
                    'instructions' => $oldQ->instructions,
                    'explanation' => $oldQ->explanation,
                    'diagram_url' => $oldQ->diagram_url,
                    'marks' => $oldQ->marks,
                    'sort_order' => $oldQ->sort_order,
                    'difficulty' => $oldQ->difficulty,
                    'correct_answer' => $oldQ->correct_answer,
                    'metadata' => array_merge($oldQ->metadata ?? [], [
                        'reused_from_exam_id' => $exam->id,
                        'reused_at' => now()->toIso8601String(),
                    ]),
                ]);

                foreach ($oldQ->options as $oldOpt) {
                    $newQ->options()->create([
                        'label' => $oldOpt->label,
                        'option_text' => $oldOpt->option_text,
                        'is_correct' => $oldOpt->is_correct,
                        'sort_order' => $oldOpt->sort_order,
                    ]);
                }
            }

            $schedule = $validated['schedule'] ?? null;
            if (! empty($schedule['exam_date'])) {
                $this->syncSchedule($newExam, $schedule);
            }

            $newExam->update(['total_marks' => (float) $newExam->questions()->sum('marks')]);

            return $newExam;
        });

        return response()->json([
            'message' => 'Exam successfully copied and prepared for the new academic session.',
            'exam' => $newExam->fresh([
                'subject', 'class', 'section', 'department', 'term', 'academicSession', 'schedules',
            ]),
        ], 201);
    }

    public function publish(Request $request, CbtExam $exam): JsonResponse
    {
        $this->ensureSameSchool($request, $exam);
        $this->ensureTeacherCanAccessExam($request->user(), $exam);
        $this->access->ensureCanUse($request->user(), $this->requiresOffline($exam->delivery_mode) ? 'offline' : 'online');

        abort_if($exam->questions()->count() === 0, 422, 'Add at least one question before publishing this CBT exam.');

        $exam->update([
            'status' => 'published',
            'published_at' => now(),
            'total_marks' => (float) $exam->questions()->sum('marks'),
        ]);

        Cache::forget("cbt_exam_blocks_{$exam->id}");

        return response()->json([
            'message' => 'CBT exam published.',
            'exam' => $exam->fresh(),
        ]);
    }

    public function close(Request $request, CbtExam $exam): JsonResponse
    {
        $this->ensureSameSchool($request, $exam);
        $this->ensureTeacherCanAccessExam($request->user(), $exam);
        $exam->update(['status' => 'closed']);
        Cache::forget("cbt_exam_blocks_{$exam->id}");

        return response()->json([
            'message' => 'CBT exam closed.',
            'exam' => $exam->fresh(),
        ]);
    }

    public function reopen(Request $request, CbtExam $exam): JsonResponse
    {
        $this->ensureSameSchool($request, $exam);
        $this->ensureTeacherCanAccessExam($request->user(), $exam);
        $this->access->ensureCanUse($request->user(), $this->requiresOffline($exam->delivery_mode) ? 'offline' : 'online');

        abort_unless($exam->status === 'published', 422, 'Only published CBT exams can be reopened.');
        abort_if($exam->attempts()->exists(), 422, 'This CBT exam cannot be reopened because students have already accessed it.');

        $exam->update([
            'status' => 'draft',
            'published_at' => null,
        ]);

        Cache::forget("cbt_exam_blocks_{$exam->id}");

        return response()->json([
            'message' => 'CBT exam reopened for editing.',
            'exam' => $exam->fresh(['subject', 'class', 'section', 'department', 'term', 'academicSession', 'schedules']),
        ]);
    }

    public function storeSection(Request $request, CbtExam $exam): JsonResponse
    {
        $this->ensureSameSchool($request, $exam);
        $this->ensureTeacherCanAccessExam($request->user(), $exam);
        abort_if($exam->attempts()->exists(), 422, 'This CBT exam has already been attempted by students and cannot be modified or rescheduled.');

        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'instructions' => ['nullable', 'string'],
            'sort_order' => ['nullable', 'integer', 'min:1'],
            'default_marks' => ['nullable', 'numeric', 'min:0'],
            'shuffle_questions' => ['nullable', 'boolean'],
        ]);
        $data = array_filter($data, fn ($value) => $value !== null);

        $section = $exam->sections()->create($data);
        Cache::forget("cbt_exam_blocks_{$exam->id}");

        return response()->json([
            'message' => 'CBT section added.',
            'section' => $section,
        ], 201);
    }

    public function storeGroup(Request $request, CbtExam $exam): JsonResponse
    {
        $this->ensureSameSchool($request, $exam);
        $this->ensureTeacherCanAccessExam($request->user(), $exam);
        abort_if($exam->attempts()->exists(), 422, 'This CBT exam has already been attempted by students and cannot be modified or rescheduled.');

        $data = $request->validate([
            'section_id' => ['nullable', 'exists:cbt_exam_sections,id'],
            'group_type' => ['required', Rule::in(['instruction', 'comprehension', 'case_study'])],
            'title' => ['nullable', 'string', 'max:255'],
            'instructions' => ['nullable', 'string'],
            'passage' => ['nullable', 'string'],
            'sort_order' => ['nullable', 'integer', 'min:1'],
        ]);
        $data = array_filter($data, fn ($value) => $value !== null);

        if (! empty($data['section_id'])) {
            abort_unless(CbtExamSection::where('exam_id', $exam->id)->where('id', $data['section_id'])->exists(), 422, 'Selected section does not belong to this exam.');
        }

        $group = $exam->questionGroups()->create($data);
        Cache::forget("cbt_exam_blocks_{$exam->id}");

        return response()->json([
            'message' => 'Question instruction group added.',
            'group' => $group,
        ], 201);
    }

    public function storeQuestion(Request $request, CbtExam $exam): JsonResponse
    {
        $this->ensureSameSchool($request, $exam);
        $this->ensureTeacherCanAccessExam($request->user(), $exam);
        abort_if($exam->attempts()->exists(), 422, 'This CBT exam has already been attempted by students and cannot be modified or rescheduled.');

        $data = $this->validateQuestion($request);

        if (! empty($data['section_id'])) {
            abort_unless(CbtExamSection::where('exam_id', $exam->id)->where('id', $data['section_id'])->exists(), 422, 'Selected section does not belong to this exam.');
        }

        if (! empty($data['question_group_id'])) {
            abort_unless(CbtQuestionGroup::where('exam_id', $exam->id)->where('id', $data['question_group_id'])->exists(), 422, 'Selected question group does not belong to this exam.');
        }

        $options = $data['options'] ?? [];
        unset($data['options']);

        if (empty($data['sort_order'])) {
            $maxSort = (int) $exam->questions()->max('sort_order');
            $data['sort_order'] = $maxSort + 1;
        }

        $question = DB::transaction(function () use ($exam, $data, $options) {
            $question = $exam->questions()->create($data);
            $this->syncOptions($question, $options);
            $updates = ['total_marks' => (float) $exam->questions()->sum('marks')];
            if (($data['question_type'] ?? '') === 'theory') {
                $settings = is_array($exam->settings) ? $exam->settings : [];
                $settings['include_theory'] = true;
                $updates['settings'] = $settings;
            }
            $exam->update($updates);

            return $question->fresh('options');
        });

        Cache::forget("cbt_exam_blocks_{$exam->id}");
        Cache::forget("cbt_exam_blocks_v2_{$exam->id}");

        return response()->json([
            'message' => 'CBT question added.',
            'question' => $question,
        ], 201);
    }

    public function importQuestions(Request $request, CbtExam $exam, CbtQuestionImportService $service): JsonResponse
    {
        $this->ensureSameSchool($request, $exam);
        $this->ensureTeacherCanAccessExam($request->user(), $exam);
        $this->access->ensureCanUse($request->user(), $this->requiresOffline($exam->delivery_mode) ? 'offline' : 'online');
        abort_if($exam->attempts()->exists(), 422, 'This CBT exam has already been attempted by students and cannot be modified or rescheduled.');

        $data = $request->validate([
            'file' => ['required', 'file', 'mimes:docx,xlsx,xls,csv', 'max:5120'],
            'preview' => ['nullable', 'boolean'],
        ]);

        try {
            $result = $service->import($exam, $data['file'], $request->boolean('preview'));
        } catch (\Throwable $exception) {
            return response()->json([
                'message' => $exception->getMessage() ?: 'Unable to import questions from this file.',
            ], 422);
        }

        if (($result['summary']['errors_count'] ?? 0) > 0) {
            return response()->json(array_merge($result, [
                'message' => 'Please fix the question file before importing.',
            ]), 422);
        }

        Cache::forget("cbt_exam_blocks_{$exam->id}");

        return response()->json($result, $request->boolean('preview') ? 200 : 201);
    }

    public function importWordQuestions(Request $request, CbtExam $exam, CbtQuestionImportService $service): JsonResponse
    {
        return $this->importQuestions($request, $exam, $service);
    }

    public function generateAiQuestions(Request $request, CbtExam $exam, AiCbtQuestionGeneratorService $service): JsonResponse
    {
        $this->ensureSameSchool($request, $exam);
        $this->ensureTeacherCanAccessExam($request->user(), $exam);
        $this->access->ensureCanUse($request->user(), $this->requiresOffline($exam->delivery_mode) ? 'offline' : 'online');
        $aiAccess = app(\App\Services\SubscriptionGate::class)->inspect($request->user(), 'ai_cbt_question_generator');
        abort_unless((bool) ($aiAccess['allowed'] ?? false), (int) ($aiAccess['status'] ?? 403), $aiAccess['message'] ?? 'This AI feature is not included in your current package.');
        abort_if($exam->attempts()->exists(), 422, 'This CBT exam already has student attempts and questions cannot be generated.');

        $aiCredits = app(SubscriptionAiCreditService::class);
        $creditCost = $aiCredits->costForFeature('ai_cbt_question_generator');
        $aiCredits->assertCreditsAvailable((int) $request->user()->school_id, 'ai_cbt_question_generator', $creditCost, $request->user());

        $rawCount = $request->input('question_count') ?? $request->input('count') ?? 20;
        $cleanCount = is_numeric($rawCount) ? (int) round((float) $rawCount) : 20;
        if ($cleanCount < 1) $cleanCount = 1;
        if ($cleanCount > 80) $cleanCount = 80;
        $request->merge(['question_count' => $cleanCount]);

        $formats = $request->input('formats');
        if (is_string($formats)) {
            $decoded = json_decode($formats, true);
            $formats = is_array($decoded) ? $decoded : array_filter(array_map('trim', explode(',', $formats)));
        }
        if (!is_array($formats) || empty($formats)) {
            $formats = ['single_choice'];
        }
        $request->merge(['formats' => array_values($formats)]);

        $rawMarks = $request->input('marks_per_question', 1);
        $cleanMarks = is_numeric($rawMarks) ? (float) $rawMarks : 1.0;
        if ($cleanMarks <= 0) $cleanMarks = 1.0;
        $request->merge(['marks_per_question' => $cleanMarks]);

        $data = $request->validate([
            'source_file' => ['nullable', 'file', 'mimes:docx,txt', 'max:5120'],
            'source_text' => ['nullable', 'string'],
            'topics' => ['nullable', 'string', 'max:1000'],
            'question_count' => ['required', 'integer', 'min:1', 'max:80'],
            'difficulty' => ['nullable', Rule::in(['easy', 'normal', 'hard', 'mixed'])],
            'marks_per_question' => ['nullable', 'numeric', 'min:0.5', 'max:100'],
            'formats' => ['required', 'array', 'min:1'],
            'formats.*' => ['required', Rule::in(['single_choice', 'multiple_choice', 'true_false', 'fill_blank', 'theory', 'comprehension'])],
        ]);

        $lessonNoteIds = collect($data['lesson_note_ids'] ?? [])
            ->push($data['lesson_note_id'] ?? null)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($lessonNoteIds->isNotEmpty()) {
            $lessonNotes = LessonNote::query()
                ->where('school_id', (int) $request->user()->school_id)
                ->whereNull('archived_at')
                ->whereIn('id', $lessonNoteIds->all())
                ->get();

            abort_unless($lessonNotes->count() === $lessonNoteIds->count(), 422, 'One or more selected lesson notes are unavailable.');

            $noteSourceText = $lessonNotes
                ->map(fn (LessonNote $lessonNote) => $this->lessonNoteToSourceText($lessonNote))
                ->implode("\n\n--- NEXT SELECTED LESSON NOTE ---\n\n");

            $data['source_text'] = trim($noteSourceText . "\n" . ($data['source_text'] ?? ''));
            $selectedTopics = $lessonNotes->pluck('topic')->filter()->unique()->implode(', ');
            $data['topics'] = trim((string) ($data['topics'] ?? '')) ?: $selectedTopics;
            $data['lesson_note_ids'] = $lessonNoteIds->all();
        }

        $ref = 'ai-cbt-question:' . $exam->id . ':' . now()->format('YmdHis') . ':' . bin2hex(random_bytes(4));

        try {
            $result = $aiCredits->executeWithCreditRollback(
                (int) $request->user()->school_id,
                'ai_cbt_question_generator',
                $creditCost,
                $ref,
                $request->user(),
                function ($tx) use ($service, $exam, $data) {
                    return $service->generate($exam->load(['subject', 'class', 'section', 'department']), $data);
                }
            );
        } catch (\Throwable $exception) {
            $this->logAiUsage($request, 'ai_cbt_question_generator', 'failed', [], ['error' => $exception->getMessage(), 'exam_id' => $exam->id]);

            return response()->json([
                'message' => $exception->getMessage() ?: 'Something went wrong while processing this AI request. Please try again later. Any reserved credits have been refunded automatically.',
            ], 422);
        }

        $questionCount = (int) data_get($result, 'draft.summary.questions_detected', 0);
        $summary = $aiCredits->getCreditSummary((int) $request->user()->school_id, $request->user());

        $this->logAiUsage($request, 'ai_cbt_question_generator', 'success', $result['usage'] ?? [], [
            'exam_id' => $exam->id,
            'question_count' => $questionCount,
            'topics' => $data['topics'] ?? null,
            'formats' => $data['formats'] ?? [],
        ], null, $creditCost);

        // Auto-import questions directly into the exam so they are immediately available
        $importedCount = $this->importAiDraft($exam, $result['draft']);
        Cache::forget("cbt_exam_blocks_{$exam->id}");
        Cache::forget("cbt_exam_blocks_v2_{$exam->id}");

        return response()->json([
            'message' => "{$importedCount} AI question(s) successfully generated and added to this examination.",
            'imported_count' => $importedCount,
            'draft' => $result['draft'],
            'data' => $result['draft'],
            'exam' => $exam->fresh(['sections.questionGroups.questions.options', 'sections.questions.options', 'questionGroups.questions.options', 'questions.options']),
            'ai_credits' => [
                'charged' => $creditCost,
                'remaining' => $summary['remaining_credits'],
            ],
        ]);
    }
    private function lessonNoteToSourceText(LessonNote $note): string
    {
        $content = is_array($note->content) ? $note->content : [];
        $parts = [
            'Title: ' . $note->title,
            'Subject: ' . $note->subject,
            'Class: ' . $note->class_name,
            'Topic: ' . $note->topic,
        ];

        foreach (($content['sections'] ?? []) as $section) {
            if (is_array($section)) {
                $parts[] = trim(($section['heading'] ?? 'Section') . "\n" . ($section['body'] ?? ''));
            }
        }

        foreach (['examples', 'board_notes', 'class_activity', 'summary', 'homework'] as $key) {
            $items = collect($content[$key] ?? [])->map(fn ($item) => trim((string) $item))->filter()->values()->all();
            if ($items) {
                $parts[] = ucwords(str_replace('_', ' ', $key)) . ":\n- " . implode("\n- ", $items);
            }
        }

        return trim(implode("\n\n", array_filter($parts)));
    }

    public function importAiQuestions(Request $request, CbtExam $exam): JsonResponse
    {
        $this->ensureSameSchool($request, $exam);
        $this->ensureTeacherCanAccessExam($request->user(), $exam);
        $this->access->ensureCanUse($request->user(), $this->requiresOffline($exam->delivery_mode) ? 'offline' : 'online');
        $aiAccess = app(\App\Services\SubscriptionGate::class)->inspect($request->user(), 'ai_cbt_question_generator');
        abort_unless((bool) ($aiAccess['allowed'] ?? false), (int) ($aiAccess['status'] ?? 403), $aiAccess['message'] ?? 'This AI feature is not included in your current package.');
        abort_if($exam->attempts()->exists(), 422, 'This CBT exam already has student attempts and questions cannot be imported.');

        $data = $request->validate([
            'draft' => ['required', 'array'],
            'draft.sections' => ['required', 'array', 'min:1'],
        ]);

        $imported = $this->importAiDraft($exam, $data['draft']);
        Cache::forget("cbt_exam_blocks_{$exam->id}");

        return response()->json([
            'message' => "{$imported} AI question(s) imported into this exam.",
            'imported_count' => $imported,
            'exam' => $exam->fresh(['sections.questionGroups.questions.options', 'sections.questions.options', 'questionGroups.questions.options', 'questions.options']),
        ], 201);
    }

    public function downloadQuestionTemplate(Request $request, CbtExam $exam, string $format)
    {
        $this->ensureSameSchool($request, $exam);
        $this->ensureTeacherCanAccessExam($request->user(), $exam);
        $this->access->ensureCanUse($request->user(), $this->requiresOffline($exam->delivery_mode) ? 'offline' : 'online');

        $format = strtolower($format);

        if (in_array($format, ['xlsx', 'xls', 'csv'], true)) {
            $headings = [
                'section',
                'type',
                'question',
                'question_image_url',
                'question_table',
                'option_a',
                'option_a_image_url',
                'option_b',
                'option_b_image_url',
                'option_c',
                'option_c_image_url',
                'option_d',
                'option_d_image_url',
                'option_e',
                'option_f',
                'answer',
                'marks',
                'passage',
                'passage_image_url',
                'passage_table',
                'instructions',
                'explanation',
                'difficulty',
            ];

            $rows = [
                [
                    'Objective Questions',
                    'single_choice',
                    'What is a noun?',
                    '',
                    '',
                    'A naming word',
                    '',
                    'An action word',
                    '',
                    'A colour',
                    '',
                    'A place only',
                    '',
                    '',
                    '',
                    'A',
                    1,
                    '',
                    '',
                    '',
                    '',
                    'A noun names a person, place, animal, or thing.',
                    'normal',
                ],
                [
                    'Opposite in Meaning',
                    'single_choice',
                    'Tunde <u>purchased</u> various articles yesterday.',
                    '',
                    '',
                    'sold',
                    '',
                    'destroyed',
                    '',
                    'bought',
                    '',
                    'rented',
                    '',
                    '',
                    '',
                    'A',
                    1,
                    '',
                    '',
                    '',
                    'Choose the word that is opposite in meaning to the underlined word. Wrap underlined words with <u>...</u>.',
                    '',
                    'normal',
                ],
                [
                    'Cloze Passage',
                    'single_choice',
                    'Choose the best word to fill gap (1).',
                    '',
                    '',
                    'incoming',
                    '',
                    'oncoming',
                    '',
                    'off-coming',
                    '',
                    'out-coming',
                    '',
                    '',
                    '',
                    'B',
                    1,
                    'Probably the motorist saw the (1) lorry too (2) to be able to avoid disaster.',
                    '',
                    '',
                    'From the options lettered A-D, choose the best word to fill each of the numbered gaps. Keep the exact same passage text on every gap row so they stay grouped together.',
                    '',
                    'normal',
                ],
                [
                    'Cloze Passage',
                    'single_choice',
                    'Choose the best word to fill gap (2).',
                    '',
                    '',
                    'much',
                    '',
                    'early',
                    '',
                    'soon',
                    '',
                    'late',
                    '',
                    '',
                    '',
                    'D',
                    1,
                    'Probably the motorist saw the (1) lorry too (2) to be able to avoid disaster.',
                    '',
                    '',
                    'From the options lettered A-D, choose the best word to fill each of the numbered gaps.',
                    '',
                    'normal',
                ],
                [
                    'Structure (5 Options)',
                    'single_choice',
                    'Neither John nor Mary felt happy ______ the incident.',
                    '',
                    '',
                    'at',
                    '',
                    'for',
                    '',
                    'in',
                    '',
                    'by',
                    '',
                    'about',
                    '',
                    'E',
                    1,
                    '',
                    '',
                    '',
                    'You can provide up to 6 options (option_a to option_f).',
                    '',
                    'normal',
                ],
                [
                    'Comprehension',
                    'single_choice',
                    'Where did Ada go?',
                    '',
                    '',
                    'School',
                    '',
                    'Market',
                    '',
                    'Church',
                    '',
                    'Farm',
                    '',
                    '',
                    '',
                    'B',
                    1,
                    'Ada went to the market early in the morning to buy books and fresh fruits for her mother.',
                    '',
                    'Item | Quantity | Price
Books | 2 | 500
Fruits | 4 | 200',
                    'Read the passage carefully and answer the questions that follow.',
                    '',
                    'normal',
                ],
                [
                    'True or False',
                    'true_false',
                    'A verb is an action word.',
                    '',
                    '',
                    '',
                    '',
                    '',
                    '',
                    '',
                    '',
                    '',
                    '',
                    '',
                    '',
                    'True',
                    1,
                    '',
                    '',
                    '',
                    '',
                    '',
                    'easy',
                ],
                [
                    'Multiple Choice',
                    'multiple_choice',
                    'Which of these are vowels?',
                    '',
                    '',
                    'A',
                    '',
                    'B',
                    '',
                    'E',
                    '',
                    'G',
                    '',
                    '',
                    '',
                    'A,C',
                    1,
                    '',
                    '',
                    '',
                    '',
                    'Multiple choice answers can be separated with comma.',
                    'normal',
                ],
            ];

            $excelFormat = $format === 'csv' ? ExcelFormat::CSV : ExcelFormat::XLSX;
            $extension = $format === 'csv' ? 'csv' : 'xlsx';

            return Excel::download(
                new ResultTemplateExport($headings, $rows),
                'cbt_question_import_template.' . $extension,
                $excelFormat
            );
        }

        abort_unless($format === 'docx', 404);

        $path = $this->buildQuestionWordTemplate();

        return response()->download($path, 'cbt_question_import_template.docx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ])->deleteFileAfterSend(true);
    }

    public function downloadOfflineInstaller(Request $request)
    {
        @ini_set('memory_limit', '512M');
        @set_time_limit(0);

        $user = $request->user();
        $tokenStr = (string) ($request->query('token') ?: $request->bearerToken());
        if (!$user && !empty($tokenStr)) {
            $pat = \Laravel\Sanctum\PersonalAccessToken::findToken($tokenStr);
            if ($pat && $pat->tokenable) {
                $user = $pat->tokenable;
                $request->setUserResolver(fn () => $user);
                auth()->setUser($user);
            }
        }

        if ($user) {
            $this->access->ensureCanUse($user, 'offline');
            $role = strtolower((string) ($user->role ?? ''));
            abort_unless(
                in_array($role, ['admin', 'owner', 'proprietor', 'super-admin', 'principal', 'headteacher', 'head_teacher', 'teacher', 'staff', 'class_teacher', 'subject_teacher'], true),
                403,
                'Only school administrators can download the offline CBT package or app.'
            );
        } else {
            abort(401, 'Unauthenticated. Please log in as an administrator to download the offline CBT app.');
        }

        $candidates = [
            base_path('offline-installer/dist/GradeQuestOfflineCBTSetup.exe'),
            base_path('offline-installer/dist/SchoolProfitOfflineCBTSetup.exe'),
            base_path('offline-installer/dist/GradiosEduOfflineCBTSetup.exe'),
            public_path('downloads/GradeQuestOfflineCBTSetup.exe'),
            public_path('downloads/SchoolProfitOfflineCBTSetup.exe'),
            public_path('downloads/GradiosEduOfflineCBTSetup.exe'),
            storage_path('app/offline/GradeQuestOfflineCBTSetup.exe'),
            storage_path('app/offline/SchoolProfitOfflineCBTSetup.exe'),
            storage_path('app/offline/GradiosEduOfflineCBTSetup.exe'),
        ];

        $path = collect($candidates)->first(fn ($candidate) => is_file($candidate));

        if (!$path) {
            $distExe = glob(base_path('offline-installer/dist/*.exe'));
            if (!empty($distExe)) {
                $path = $distExe[0];
            }
        }

        if (!$path) {
            $downloadsExe = glob(public_path('downloads/*.exe'));
            if (!empty($downloadsExe)) {
                $path = $downloadsExe[0];
            }
        }

        abort_unless($path && is_file($path), 404, 'Offline CBT installer is not available on the server. Please contact support.');

        $fileSize = (int) @filesize($path);

        $host = strtolower((string) $request->getHost());
        $downloadFilename = str_contains($host, 'gradequest')
            ? 'GradeQuestOfflineCBTSetup.exe'
            : 'SchoolProfitOfflineCBTSetup.exe';

        $headers = [
            'Content-Type' => 'application/vnd.microsoft.portable-executable',
            'Content-Disposition' => 'attachment; filename="' . $downloadFilename . '"',
            'Cache-Control' => 'no-cache, must-revalidate',
            'Pragma' => 'public',
            'Accept-Ranges' => 'bytes',
        ];

        if ($fileSize > 0) {
            $headers['Content-Length'] = (string) $fileSize;
        }

        return response()->download($path, $downloadFilename, $headers);
    }

    public function downloadStudentClient(Request $request)
    {
        @ini_set('memory_limit', '512M');
        @set_time_limit(0);

        $candidates = [
            base_path('offline-installer/dist/GradeQuestStudentClientSetup.exe'),
            public_path('downloads/GradeQuestStudentClientSetup.exe'),
            public_path('downloads/SchoolProfitStudentClientSetup.exe'),
            base_path('offline-installer/dist/SchoolProfitStudentClientSetup.exe'),
        ];

        $path = collect($candidates)->first(fn ($candidate) => is_file($candidate));

        abort_unless($path && is_file($path), 404, 'Student CBT installer is not available on the server. Please contact support.');

        $fileSize = (int) @filesize($path);
        $host = strtolower((string) $request->getHost());
        $downloadFilename = str_contains($host, 'gradequest')
            ? 'GradeQuestStudentClientSetup.exe'
            : 'SchoolProfitStudentClientSetup.exe';

        $headers = [
            'Content-Type' => 'application/vnd.microsoft.portable-executable',
            'Content-Disposition' => 'attachment; filename="' . $downloadFilename . '"',
            'Cache-Control' => 'no-cache, must-revalidate',
            'Pragma' => 'public',
            'Accept-Ranges' => 'bytes',
        ];

        if ($fileSize > 0) {
            $headers['Content-Length'] = (string) $fileSize;
        }

        return response()->download($path, $downloadFilename, $headers);
    }

    public function downloadStudentScript(Request $request)
    {
        $candidates = [
            base_path('offline-installer/scripts/GradeQuest-Student-CBT.bat'),
            public_path('downloads/GradeQuest-Student-CBT.bat'),
        ];

        $path = collect($candidates)->first(fn ($candidate) => is_file($candidate));
        abort_unless($path && is_file($path), 404, 'Student launcher script not found.');

        return response()->download($path, 'GradeQuest-Student-CBT.bat', [
            'Content-Type' => 'application/x-bat',
            'Content-Disposition' => 'attachment; filename="GradeQuest-Student-CBT.bat"',
            'Cache-Control' => 'no-cache, must-revalidate',
        ]);
    }

    public function uploadQuestionImage(Request $request, CbtExam $exam): JsonResponse
    {
        $this->ensureSameSchool($request, $exam);
        $this->ensureTeacherCanAccessExam($request->user(), $exam);
        $this->access->ensureCanUse($request->user(), $this->requiresOffline($exam->delivery_mode) ? 'offline' : 'online');
        abort_if($exam->attempts()->exists(), 422, 'This CBT exam has already been attempted by students and cannot be modified or rescheduled.');

        $directory = public_path('uploads/cbt/questions');
        if (! File::isDirectory($directory)) {
            File::makeDirectory($directory, 0755, true);
        }

        if ($request->filled('image_base64') && ! $request->hasFile('image')) {
            $rawBase64 = (string) $request->input('image_base64');
            if (! preg_match('/^data:image\/(png|jpe?g|webp|gif);base64,(.+)$/i', $rawBase64, $matches)) {
                abort(422, 'Invalid image format. Please upload a PNG, JPG, WEBP, or GIF image.');
            }
            $ext = strtolower($matches[1]) === 'jpeg' ? 'jpg' : strtolower($matches[1]);
            $binary = base64_decode($matches[2], true);
            abort_if($binary === false || strlen($binary) > 4 * 1024 * 1024, 422, 'Image exceeds the 4MB maximum size or is invalid.');
            $name = now()->format('YmdHis') . '_' . Str::random(12) . '.' . $ext;
            File::put($directory . DIRECTORY_SEPARATOR . $name, $binary);

            return response()->json([
                'message' => 'Image uploaded.',
                'url' => url('uploads/cbt/questions/' . $name),
            ], 201);
        }

        $data = $request->validate([
            'image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp,gif', 'max:4096'],
        ]);

        $file = $data['image'];
        $name = now()->format('YmdHis') . '_' . Str::random(12) . '.' . $file->getClientOriginalExtension();
        $file->move($directory, $name);

        return response()->json([
            'message' => 'Image uploaded.',
            'url' => url('uploads/cbt/questions/' . $name),
        ], 201);
    }

    public function updateQuestion(Request $request, CbtQuestion $question): JsonResponse
    {
        $exam = $question->exam;
        $this->ensureSameSchool($request, $exam);
        $this->ensureTeacherCanAccessExam($request->user(), $exam);
        abort_if($exam->attempts()->exists(), 422, 'This CBT exam has already been attempted by students and cannot be modified or rescheduled.');

        $data = $this->validateQuestion($request);
        $options = $data['options'] ?? [];
        unset($data['options']);

        DB::transaction(function () use ($exam, $question, $data, $options) {
            $question->update($data);
            $this->syncOptions($question, $options);
            $exam->update(['total_marks' => (float) $exam->questions()->sum('marks')]);
        });

        Cache::forget("cbt_exam_blocks_{$exam->id}");
        Cache::forget("cbt_exam_blocks_v2_{$exam->id}");

        return response()->json([
            'message' => 'CBT question updated.',
            'question' => $question->fresh('options'),
        ]);
    }

    public function deleteQuestion(Request $request, CbtQuestion $question): JsonResponse
    {
        $exam = $question->exam;
        $this->ensureSameSchool($request, $exam);
        $this->ensureTeacherCanAccessExam($request->user(), $exam);
        abort_if($exam->attempts()->exists(), 422, 'This CBT exam has already been attempted by students and cannot be modified or rescheduled.');
        abort_if($exam->attempts()->exists(), 422, 'This question cannot be deleted because students have already started this exam.');
        abort_if($question->answers()->exists(), 422, 'This question cannot be deleted because it already has student answers.');

        $question->delete();
        $exam->update(['total_marks' => (float) $exam->questions()->sum('marks')]);

        Cache::forget("cbt_exam_blocks_{$exam->id}");
        Cache::forget("cbt_exam_blocks_v2_{$exam->id}");

        return response()->json(['message' => 'CBT question deleted.']);
    }

    public function resetAttempt(Request $request, CbtAttempt $attempt): JsonResponse
    {
        abort_unless((int) $attempt->school_id === (int) $request->user()->school_id, 403);
        if ($attempt->exam) {
            $this->ensureTeacherCanAccessExam($request->user(), $attempt->exam);
        }

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'min:3', 'max:500'],
        ]);

        $updated = $this->applyAttemptRecovery($attempt, $request->user(), [
            'mode' => 'reset_fresh',
            'reason' => $data['reason'] ?? 'Fresh reset authorized by school administrator.',
        ], $request);

        return response()->json([
            'message' => 'Attempt reset. Original attempt is preserved in audit logs and the student may start fresh.',
            'attempt' => $updated->fresh(['student'])->loadCount(['answers', 'events']),
        ]);
    }

    public function reopenAttempt(Request $request, CbtAttempt $attempt): JsonResponse
    {
        abort_unless((int) $attempt->school_id === (int) $request->user()->school_id, 403);
        if ($attempt->exam) {
            $this->ensureTeacherCanAccessExam($request->user(), $attempt->exam);
        }

        $data = $request->validate([
            'mode' => ['nullable', Rule::in(['reopen_continue', 'reset_fresh'])],
            'time_mode' => ['nullable', Rule::in(['remaining', 'add_minutes', 'custom_minutes', 'full_duration'])],
            'extra_minutes' => ['nullable', 'integer', 'min:1', 'max:600'],
            'custom_minutes' => ['nullable', 'integer', 'min:1', 'max:600'],
            'reason' => ['nullable', 'string', 'min:3', 'max:500'],
        ]);

        $mode = $data['mode'] ?? 'reopen_continue';
        $updated = $this->applyAttemptRecovery($attempt, $request->user(), $data, $request);

        return response()->json([
            'message' => $mode === 'reset_fresh'
                ? 'Attempt reset cleanly. Student can start fresh with 0 answers.'
                : 'Exam reopened for candidate with existing answers preserved.',
            'attempt' => $updated->fresh(['student'])->loadCount(['answers', 'events']),
        ]);
    }

    public function bulkReopenAttempts(Request $request, CbtExam $exam): JsonResponse
    {
        $this->ensureSameSchool($request, $exam);
        $this->ensureTeacherCanAccessExam($request->user(), $exam);

        $data = $request->validate([
            'attempt_ids' => ['nullable', 'array'],
            'attempt_ids.*' => ['integer'],
            'mode' => ['nullable', Rule::in(['reopen_continue', 'reset_fresh'])],
            'time_mode' => ['nullable', Rule::in(['remaining', 'add_minutes', 'custom_minutes', 'full_duration'])],
            'extra_minutes' => ['nullable', 'integer', 'min:1', 'max:600'],
            'custom_minutes' => ['nullable', 'integer', 'min:1', 'max:600'],
            'reason' => ['nullable', 'string', 'min:3', 'max:500'],
        ]);

        $query = $exam->attempts()
            ->whereIn('status', ['submitted', 'auto_submitted', 'completed', 'graded']);

        if (! empty($data['attempt_ids'])) {
            $query->whereIn('id', array_map('intval', $data['attempt_ids']));
        }

        $targets = $query->get();
        abort_if($targets->isEmpty(), 422, 'No submitted attempts found to reopen for this exam.');

        $mode = $data['mode'] ?? 'reopen_continue';
        DB::transaction(function () use ($targets, $request, $data) {
            foreach ($targets as $att) {
                $this->applyAttemptRecovery($att, $request->user(), $data, $request);
            }
        });

        return response()->json([
            'message' => $mode === 'reset_fresh'
                ? ('Fresh reset completed for ' . $targets->count() . ' candidate(s).')
                : ('Reopened exam (with saved answers preserved) for ' . $targets->count() . ' candidate(s).'),
            'reopened_count' => $targets->count(),
        ]);
    }

    public function authorizeDeviceTransfer(Request $request, CbtAttempt $attempt): JsonResponse
    {
        abort_unless((int) $attempt->school_id === (int) $request->user()->school_id, 403);
        if ($attempt->exam) {
            $this->ensureTeacherCanAccessExam($request->user(), $attempt->exam);
        }
        abort_unless($attempt->status === 'in_progress', 422, 'Device transfer can only be authorized for in-progress examination sessions.');

        $actorName = $request->user()->name ?? ('User #' . $request->user()->id);
        $this->releaseAttemptLockAndSession($attempt, 'device_transfer_authorized', $actorName, $request);

        return response()->json([
            'message' => 'Device lock released. The student can now log in on another computer immediately.',
        ]);
    }

    public function releaseExamSessions(Request $request, CbtExam $exam): JsonResponse
    {
        $this->ensureSameSchool($request, $exam);
        $this->ensureTeacherCanAccessExam($request->user(), $exam);

        $actorName = $request->user()->name ?? ('User #' . $request->user()->id);
        $inProgress = $exam->attempts()->where('status', 'in_progress')->get();
        $count = 0;

        foreach ($inProgress as $att) {
            $this->releaseAttemptLockAndSession($att, 'bulk_exam_device_release', $actorName, $request);
            $count++;
        }

        return response()->json([
            'message' => "Released active device locks for {$count} in-progress candidate(s).",
            'released_count' => $count,
        ]);
    }

    private function applyAttemptRecovery(CbtAttempt $attempt, $actor, array $options, ?Request $request = null): CbtAttempt
    {
        $mode = $options['mode'] ?? 'reopen_continue';
        $timeMode = $options['time_mode'] ?? 'remaining';
        $reason = trim((string) ($options['reason'] ?? 'Outage / technical interruption recovery.'));
        $actorName = $actor->name ?? ('User #' . $actor->id);

        $attempt->loadMissing('exam');
        $answeredCount = $attempt->answers()
            ->get(['selected_option_ids', 'answer_text'])
            ->filter(fn ($answer) => count($answer->selected_option_ids ?? []) > 0 || trim((string) $answer->answer_text) !== '')
            ->count();

        $metadata = is_array($attempt->metadata) ? $attempt->metadata : [];

        if ($mode === 'reset_fresh') {
            $metadata['reset'] = [
                'reset_by' => $actor->id,
                'reset_at' => now()->toDateTimeString(),
                'reason' => $reason,
            ];
            $metadata['technical_recovery'] = [
                'authorized_at' => now()->toIso8601String(),
                'authorized_by' => $actorName,
                'mode' => 'reset_fresh',
                'reason' => $reason,
                'original_score' => $attempt->score,
                'original_status' => $attempt->status,
                'original_submitted_at' => optional($attempt->submitted_at)->toIso8601String(),
                'answered_count' => $answeredCount,
            ];
            $metadata['fresh_retake_window_until'] = now()->addHours(12)->toIso8601String();
            unset($metadata['session_lock_token'], $metadata['owner_session_token'], $metadata['last_device_activity_at']);

            $attempt->events()->create([
                'exam_id' => $attempt->exam_id,
                'student_id' => $attempt->student_id,
                'school_id' => $attempt->school_id,
                'event_type' => 'attempt_reset',
                'severity' => 'medium',
                'page_url' => null,
                'ip_address' => $request?->ip(),
                'user_agent' => $request?->userAgent(),
                'metadata' => $metadata['technical_recovery'],
                'occurred_at' => now(),
            ]);

            $attempt->update([
                'status' => 'cancelled',
                'submitted_at' => $attempt->submitted_at ?? now(),
                'metadata' => $metadata,
            ]);

            $this->recovery->releaseStudentSessions((int) $attempt->student_id, (int) $attempt->school_id, 'attempt_reset_fresh', $actorName);

            return $attempt;
        }

        abort_unless(
            in_array($attempt->status, ['submitted', 'auto_submitted', 'completed', 'graded', 'in_progress'], true),
            422,
            'Only submitted or in-progress attempts can be reopened.'
        );

        $durationMinutes = (int) ($attempt->exam?->duration_minutes ?? 60);
        $grantedSeconds = $this->recovery->calculateReopenDurationSeconds(
            $durationMinutes,
            $attempt->started_at,
            $attempt->submitted_at,
            $attempt->expires_at,
            $timeMode,
            isset($options['extra_minutes']) ? (int) $options['extra_minutes'] : null,
            isset($options['custom_minutes']) ? (int) $options['custom_minutes'] : null,
            $metadata
        );

        $newExpiresAt = now()->addSeconds($grantedSeconds);
        $history = is_array($metadata['reopened_history'] ?? null) ? $metadata['reopened_history'] : [];
        $history[] = [
            'reopened_at' => now()->toIso8601String(),
            'reopened_by' => $actorName,
            'time_mode' => $timeMode,
            'granted_seconds' => $grantedSeconds,
            'previous_status' => $attempt->status,
            'previous_score' => $attempt->score,
            'answered_count' => $answeredCount,
            'reason' => $reason,
        ];
        $metadata['reopened_history'] = $history;
        $metadata['reopened_until'] = $newExpiresAt->toIso8601String();
        $metadata['device_transfer_authorized'] = true;
        unset($metadata['session_lock_token'], $metadata['owner_session_token'], $metadata['last_device_activity_at']);

        $attempt->events()->create([
            'exam_id' => $attempt->exam_id,
            'student_id' => $attempt->student_id,
            'school_id' => $attempt->school_id,
            'event_type' => 'attempt_reopened_by_admin',
            'severity' => 'medium',
            'page_url' => null,
            'ip_address' => $request?->ip(),
            'user_agent' => $request?->userAgent(),
            'metadata' => end($history),
            'occurred_at' => now(),
        ]);

        $attempt->update([
            'status' => 'in_progress',
            'submitted_at' => null,
            'expires_at' => $newExpiresAt,
            'metadata' => $metadata,
        ]);

        $this->recovery->releaseStudentSessions((int) $attempt->student_id, (int) $attempt->school_id, 'attempt_reopened', $actorName);

        return $attempt;
    }

    private function releaseAttemptLockAndSession(CbtAttempt $attempt, string $reason, string $actorName, ?Request $request = null): void
    {
        $metadata = is_array($attempt->metadata) ? $attempt->metadata : [];
        $metadata['device_transfer_authorized'] = true;
        $metadata['device_transfer_authorized_at'] = now()->toIso8601String();
        unset($metadata['last_device_activity_at'], $metadata['owner_session_token']);

        $attempt->events()->create([
            'exam_id' => $attempt->exam_id,
            'student_id' => $attempt->student_id,
            'school_id' => $attempt->school_id,
            'event_type' => 'device_transfer_authorized_by_admin',
            'severity' => 'medium',
            'page_url' => null,
            'ip_address' => $request?->ip(),
            'user_agent' => $request?->userAgent(),
            'metadata' => [
                'authorized_by' => $actorName,
                'authorized_at' => now()->toIso8601String(),
                'reason' => $reason,
            ],
            'occurred_at' => now(),
        ]);

        $attempt->update(['metadata' => $metadata]);
        $this->recovery->releaseStudentSessions((int) $attempt->student_id, (int) $attempt->school_id, $reason, $actorName);
    }

    public function exportScores(Request $request, CbtExam $exam)
    {
        $this->ensureSameSchool($request, $exam);
        $this->ensureTeacherCanAccessExam($request->user(), $exam);
        $this->access->ensureCanUse($request->user(), $this->requiresOffline($exam->delivery_mode) ? 'offline' : 'online');

        $exam->load(['class:id,name', 'subject:id,name']);

        $headings = [
            'Student Name',
            'Admission Number',
            'Class',
            'Exam',
            'Subject',
            'Attempt No',
            'Status',
            'Score',
            'Total Marks',
            'Percentage',
            'Answers Saved',
            'Security Events',
            'Started At',
            'Submitted At',
            'Reset Eligible',
        ];

        $rows = CbtAttempt::query()
            ->with(['student:id,firstname,surname,reg_no,level_id', 'student.level:id,name', 'answers:id,attempt_id,selected_option_ids,answer_text'])
            ->withCount(['answers', 'events'])
            ->where('exam_id', $exam->id)
            ->orderBy('student_id')
            ->orderBy('attempt_number')
            ->get()
            ->map(function (CbtAttempt $attempt) use ($exam) {
                $score = (float) $attempt->score;
                $totalMarks = (float) $attempt->total_marks;
                $percentage = $totalMarks > 0 ? round(($score / $totalMarks) * 100, 2) : 0;
                $realAnswersCount = $attempt->answers
                    ->filter(fn ($answer) => count($answer->selected_option_ids ?? []) > 0 || trim((string) $answer->answer_text) !== '')
                    ->count();

                return [
                    trim(($attempt->student->surname ?? '') . ' ' . ($attempt->student->firstname ?? '')),
                    $attempt->student->reg_no ?? '',
                    $exam->class?->name ?? $attempt->student?->level?->name ?? 'All classes',
                    $exam->title,
                    $exam->subject?->name ?? '',
                    $attempt->attempt_number,
                    $attempt->status,
                    $score,
                    $totalMarks,
                    $percentage . '%',
                    $realAnswersCount,
                    (int) ($attempt->events_count ?? 0),
                    optional($attempt->started_at)->toDateTimeString(),
                    optional($attempt->submitted_at)->toDateTimeString(),
                    $realAnswersCount === 0 && $attempt->status !== 'cancelled' ? 'Yes' : 'No',
                ];
            })
            ->values()
            ->all();

        $fileName = 'cbt_scores_exam_' . $exam->id . '_' . now()->format('Ymd_His') . '.xlsx';

        return Excel::download(new ResultTemplateExport($headings, $rows), $fileName, ExcelFormat::XLSX);
    }

    private function validateExam(Request $request): array
    {
        $validated = $request->validate([
            'subject_id' => ['nullable', 'exists:subjects,id'],
            'class_id' => ['nullable', 'exists:student_classes,id'],
            'section_id' => ['nullable', 'exists:sections,id'],
            'department_id' => ['nullable', 'exists:departments,id'],
            'term_id' => ['nullable', 'exists:terms,id'],
            'academic_session_id' => ['nullable', 'exists:academic_sessions,id'],
            'title' => ['required', 'string', 'max:255'],
            'exam_code' => ['nullable', 'string', 'max:100'],
            'delivery_mode' => ['required', Rule::in(['online', 'offline', 'hybrid'])],
            'duration_minutes' => ['required', 'integer', 'min:1', 'max:600'],
            'pass_mark' => ['nullable', 'numeric', 'min:0'],
            'max_attempts' => ['nullable', 'integer', 'min:1', 'max:10'],
            'shuffle_questions' => ['nullable', 'boolean'],
            'shuffle_options' => ['nullable', 'boolean'],
            'show_result_after_submit' => ['nullable', 'boolean'],
            'access_code_required' => ['nullable', 'boolean'],
            'access_code' => ['nullable', 'string', 'max:80'],
            'calculator_enabled' => ['nullable', 'boolean'],
            'schedule' => ['nullable', 'array'],
            'schedule.exam_date' => ['nullable', 'date'],
            'schedule.starts_at' => ['nullable', 'string', 'max:10'],
            'schedule.ends_at' => ['nullable', 'string', 'max:10'],
            'schedule.venue' => ['nullable', 'string', 'max:120'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date'],
            'general_instructions' => ['nullable', 'string'],
            'include_theory' => ['nullable', 'boolean'],
            'theory_instructions' => ['nullable', 'string'],
            'settings' => ['nullable', 'array'],
        ]);

        $schoolId = (int) $request->user()->school_id;
        if (empty($validated['academic_session_id'])) {
            $validated['academic_session_id'] = DB::table('academic_sessions')
                ->where('school_id', $schoolId)
                ->whereNull('archived_at')
                ->where('is_current', 1)
                ->value('id') ?: DB::table('academic_sessions')
                ->where('school_id', $schoolId)
                ->whereNull('archived_at')
                ->orderByDesc('id')
                ->value('id');
        }

        if (empty($validated['term_id'])) {
            $validated['term_id'] = DB::table('terms')
                ->where('school_id', $schoolId)
                ->whereNull('archived_at')
                ->where(function ($q) {
                    $q->where('status', 'Active')->orWhere('status', 'active');
                })
                ->orderByRaw('COALESCE(sort_order, 999999) ASC')
                ->orderBy('id')
                ->value('id') ?: DB::table('terms')
                ->where('school_id', $schoolId)
                ->whereNull('archived_at')
                ->orderBy('id')
                ->value('id');
        }

        if (! empty($validated['class_id'])) {
            $billingService = app(\App\Services\SchoolBillingService::class);
            if ($billingService->isClassCbtDisabled($schoolId, (int) $validated['class_id'])) {
                $className = DB::table('student_classes')->where('id', $validated['class_id'])->value('name') ?? 'this class';
                abort(422, "CBT examinations are disabled for {$className} under the school's package configuration. Enable CBT for this class in Class Settings before scheduling an exam.");
            }
        }

        return $validated;
    }

    private function importAiDraft(CbtExam $exam, array $draft): int
    {
        return DB::transaction(function () use ($exam, $draft) {
            $questionCount = (int) $exam->questions()->count();
            $sectionCount = (int) $exam->sections()->count();
            $groupCount = (int) $exam->questionGroups()->count();
            $imported = 0;

            foreach (($draft['sections'] ?? []) as $sectionData) {
                if (! is_array($sectionData)) {
                    continue;
                }

                $sectionTitle = trim((string) ($sectionData['title'] ?? 'AI Generated Questions')) ?: 'AI Generated Questions';
                $section = CbtExamSection::firstOrCreate(['exam_id' => $exam->id, 'title' => $sectionTitle], ['instructions' => $sectionData['instructions'] ?? null, 'sort_order' => ++$sectionCount, 'default_marks' => 1]);

                foreach (($sectionData['questions'] ?? []) as $questionData) {
                    if ($this->createAiQuestion($exam, $questionData, $section->id, null, ++$questionCount)) {
                        $imported++;
                    }
                }

                foreach (($sectionData['groups'] ?? []) as $groupData) {
                    if (! is_array($groupData)) {
                        continue;
                    }

                    $group = CbtQuestionGroup::create([
                        'exam_id' => $exam->id,
                        'section_id' => $section->id,
                        'group_type' => in_array(($groupData['group_type'] ?? 'comprehension'), ['instruction', 'comprehension', 'case_study'], true) ? $groupData['group_type'] : 'comprehension',
                        'title' => $groupData['title'] ?? 'AI Generated Passage',
                        'instructions' => $groupData['instructions'] ?? null,
                        'passage' => $groupData['passage'] ?? null,
                        'sort_order' => ++$groupCount,
                    ]);

                    foreach (($groupData['questions'] ?? []) as $questionData) {
                        if ($this->createAiQuestion($exam, $questionData, $section->id, $group->id, ++$questionCount)) {
                            $imported++;
                        }
                    }
                }
            }

            $exam->update(['total_marks' => (float) $exam->questions()->sum('marks')]);

            return $imported;
        });
    }

    private function createAiQuestion(CbtExam $exam, mixed $questionData, ?int $sectionId, ?int $groupId, int $sortOrder): bool
    {
        if (! is_array($questionData) || trim((string) ($questionData['question_text'] ?? '')) === '') {
            return false;
        }

        $type = $questionData['question_type'] ?? 'single_choice';
        $type = in_array($type, ['single_choice', 'multiple_choice', 'true_false', 'fill_blank', 'theory'], true) ? $type : 'single_choice';
        $answers = is_array($questionData['correct_answer'] ?? null) ? array_values($questionData['correct_answer']) : [];
        $rawMarks = $questionData['marks'] ?? null;
        $marks = $type === 'theory'
            ? (is_numeric($rawMarks) ? max(0, (float) $rawMarks) : 0.0)
            : max(0.5, is_numeric($rawMarks) ? (float) $rawMarks : 1.0);

        $question = $exam->questions()->create([
            'section_id' => $sectionId,
            'question_group_id' => $groupId,
            'question_type' => $type,
            'question_text' => $this->sanitizeCbtHtml((string) $questionData['question_text']),
            'instructions' => ! empty($questionData['instructions']) ? $this->sanitizeCbtHtml((string) $questionData['instructions']) : null,
            'explanation' => ! empty($questionData['explanation']) ? $this->sanitizeCbtHtml((string) $questionData['explanation']) : null,
            'marks' => $marks,
            'sort_order' => $sortOrder,
            'difficulty' => $questionData['difficulty'] ?? 'normal',
            'correct_answer' => $answers,
            'metadata' => ['generated_by' => 'openai', 'source' => 'ai_cbt_question_generator'],
        ]);

        foreach (($questionData['options'] ?? []) as $index => $option) {
            if (! is_array($option) || trim((string) ($option['option_text'] ?? '')) === '') {
                continue;
            }

            $label = strtoupper((string) ($option['label'] ?? chr(65 + $index)));
            $question->options()->create(['label' => $label, 'option_text' => $this->sanitizeCbtHtml((string) $option['option_text']), 'is_correct' => in_array($label, $answers, true), 'sort_order' => $index + 1]);
        }

        return true;
    }

    private function logAiUsage(Request $request, string $featureKey, string $status, array $usage = [], array $metadata = [], ?int $creditUsageId = null, int $creditsCharged = 0): void
    {
        if (! Schema::hasTable('ai_usage_logs')) {
            return;
        }

        $row = [
            'school_id' => $request->user()?->school_id,
            'user_id' => $request->user()?->id,
            'feature_key' => $featureKey,
            'provider' => 'openai',
            'model' => $usage['model'] ?? config('openai.model'),
            'input_tokens' => (int) ($usage['input_tokens'] ?? 0),
            'output_tokens' => (int) ($usage['output_tokens'] ?? 0),
            'total_tokens' => (int) ($usage['total_tokens'] ?? 0),
            'items_generated' => (int) ($metadata['question_count'] ?? 0),
            'status' => $status,
            'metadata' => json_encode($metadata),
            'created_at' => now(),
            'updated_at' => now(),
        ];

        if (Schema::hasColumn('ai_usage_logs', 'subscription_ai_usage_id')) {
            $row['subscription_ai_usage_id'] = $creditUsageId;
        }

        if (Schema::hasColumn('ai_usage_logs', 'credits_charged')) {
            $row['credits_charged'] = $creditsCharged;
        }

        DB::table('ai_usage_logs')->insert($row);
    }
    private function validateQuestion(Request $request): array
    {
        if ($request->has('sub_questions')) {
            $rawSub = $request->input('sub_questions');
            if (is_string($rawSub)) {
                $rawSub = json_decode($rawSub, true);
            }
            if (is_array($rawSub)) {
                $request->merge(['sub_questions' => $rawSub]);
            }
        }

        $isTheory = $request->input('question_type') === 'theory';

        $data = $request->validate([
            'section_id' => ['nullable', 'exists:cbt_exam_sections,id'],
            'question_group_id' => ['nullable', 'exists:cbt_question_groups,id'],
            'question_type' => ['required', Rule::in(['single_choice', 'multiple_choice', 'true_false', 'fill_blank', 'theory'])],
            'question_text' => ['required', 'string'],
            'instructions' => ['nullable', 'string'],
            'explanation' => ['nullable', 'string'],
            'marks' => [$isTheory ? 'nullable' : 'required', 'numeric', 'min:0'],
            'sort_order' => ['nullable', 'integer', 'min:1'],
            'difficulty' => ['nullable', 'string', 'max:50'],
            'correct_answer' => ['nullable', 'array'],
            'diagram_url' => ['nullable', 'string', 'max:2000'],
            'diagram' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp,gif', 'max:5120'],
            'diagram_base64' => ['nullable', 'string'],
            'metadata' => ['nullable', 'array'],
            'sub_questions' => ['nullable', 'array'],
            'sub_questions.*.label' => ['nullable', 'string', 'max:20'],
            'sub_questions.*.question_text' => ['required_with:sub_questions', 'string'],
            'sub_questions.*.marks' => [$isTheory ? 'nullable' : 'required_with:sub_questions', 'numeric', $isTheory ? 'min:0' : 'min:0.01'],
            'sub_questions.*.sort_order' => ['nullable', 'integer', 'min:1'],
            'options' => ['nullable', 'array'],
            'options.*.label' => ['nullable', 'string', 'max:10'],
            'options.*.option_text' => ['required_with:options', 'string'],
            'options.*.is_correct' => ['nullable', 'boolean'],
            'options.*.sort_order' => ['nullable', 'integer', 'min:1'],
        ]);

        if (! isset($data['marks']) || $data['marks'] === null || $data['marks'] === '') {
            $data['marks'] = 0;
        }

        foreach (['question_text', 'instructions', 'explanation'] as $field) {
            if (array_key_exists($field, $data) && is_string($data[$field])) {
                $data[$field] = $this->sanitizeCbtHtml($data[$field]);
            }
        }

                $diagramUrl = null;
        if ($request->hasFile('diagram')) {
            $diagFile = $request->file('diagram');
            $diagDir = public_path('uploads/cbt/questions');
            if (! File::isDirectory($diagDir)) {
                File::makeDirectory($diagDir, 0755, true);
            }
            $diagName = now()->format('YmdHis') . '_' . Str::random(12) . '.' . $diagFile->getClientOriginalExtension();
            $diagFile->move($diagDir, $diagName);
            $diagramUrl = url('uploads/cbt/questions/' . $diagName);
        } elseif ($request->filled('diagram_base64')) {
            $rawBase64 = (string) $request->input('diagram_base64');
            if (preg_match('/^data:image\/(png|jpe?g|webp|gif);base64,(.+)$/i', $rawBase64, $matches)) {
                $ext = strtolower($matches[1]) === 'jpeg' ? 'jpg' : strtolower($matches[1]);
                $binary = base64_decode($matches[2], true);
                if ($binary !== false && strlen($binary) <= 5 * 1024 * 1024) {
                    $diagDir = public_path('uploads/cbt/questions');
                    if (! File::isDirectory($diagDir)) {
                        File::makeDirectory($diagDir, 0755, true);
                    }
                    $diagName = now()->format('YmdHis') . '_' . Str::random(12) . '.' . $ext;
                    File::put($diagDir . DIRECTORY_SEPARATOR . $diagName, $binary);
                    $diagramUrl = url('uploads/cbt/questions/' . $diagName);
                }
            }
        } elseif (array_key_exists('diagram_url', $data) && is_string($data['diagram_url']) && trim($data['diagram_url']) !== '') {
            $diagramUrl = trim($data['diagram_url']);
        }

        $metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
        if ($diagramUrl) {
            $metadata['diagram_url'] = $diagramUrl;
            $data['diagram_url'] = $diagramUrl;
        } else {
            $data['diagram_url'] = null;
        }
        $subQuestions = [];
        if (! empty($data['sub_questions']) && is_array($data['sub_questions'])) {
            $sortIdx = 1;
            $sumMarks = 0.0;
            foreach ($data['sub_questions'] as $sq) {
                if (! is_array($sq) || trim((string) ($sq['question_text'] ?? '')) === '') {
                    continue;
                }
                $cleanText = $this->sanitizeCbtHtml((string) $sq['question_text']);
                $rawSqMarks = $sq['marks'] ?? null;
                $sqMarks = ($rawSqMarks !== null && $rawSqMarks !== '' && is_numeric($rawSqMarks))
                    ? max(0, (float) $rawSqMarks)
                    : ($isTheory ? null : 1.0);
                if ($sqMarks !== null) {
                    $sumMarks += $sqMarks;
                }
                $label = trim((string) ($sq['label'] ?? chr(96 + $sortIdx)));
                $subQuestions[] = [
                    'id' => $sq['id'] ?? ('sub_' . $sortIdx),
                    'label' => $label ?: chr(96 + $sortIdx),
                    'question_text' => $cleanText,
                    'marks' => $sqMarks,
                    'sort_order' => (int) ($sq['sort_order'] ?? $sortIdx),
                ];
                $sortIdx++;
            }
            if (! empty($subQuestions)) {
                // Auto-calculate main question marks when sub-questions specify marks; allow 0 when optional/unmarked
                $data['marks'] = $sumMarks > 0 ? round($sumMarks, 2) : (float) ($data['marks'] ?? 0);
                $metadata['sub_questions'] = $subQuestions;
                $data['sub_questions'] = $subQuestions;
            } else {
                $data['sub_questions'] = [];
                unset($metadata['sub_questions']);
            }
        } else {
            $data['sub_questions'] = [];
            unset($metadata['sub_questions']);
        }
        $data['metadata'] = $metadata;
        unset($data['diagram'], $data['diagram_base64']);

        if (! empty($data['options']) && is_array($data['options'])) {
            $data['options'] = array_map(function (array $option) {
                if (isset($option['option_text']) && is_string($option['option_text'])) {
                    $option['option_text'] = $this->sanitizeCbtHtml($option['option_text']);
                }

                return $option;
            }, $data['options']);
        }

        return $data;
    }

    private function normalizeExamData(array $data): array
    {
        foreach (['pass_mark', 'max_attempts', 'duration_minutes'] as $key) {
            if (array_key_exists($key, $data) && $data[$key] === null) {
                unset($data[$key]);
            }
        }

        foreach (['shuffle_questions', 'shuffle_options', 'show_result_after_submit', 'access_code_required', 'calculator_enabled'] as $key) {
            if (array_key_exists($key, $data) && $data[$key] === null) {
                unset($data[$key]);
            }
        }

        if (array_key_exists('include_theory', $data) || array_key_exists('theory_instructions', $data)) {
            $settings = is_array($data['settings'] ?? null) ? $data['settings'] : [];
            if (array_key_exists('include_theory', $data) && $data['include_theory'] !== null) {
                $settings['include_theory'] = (bool) $data['include_theory'];
            }
            if (array_key_exists('theory_instructions', $data)) {
                $settings['theory_instructions'] = $data['theory_instructions'] !== null
                    ? $this->sanitizeCbtHtml((string) $data['theory_instructions'])
                    : null;
            }
            $data['settings'] = $settings;
        }
        unset($data['include_theory'], $data['theory_instructions']);

        $schedule = $data['schedule'] ?? null;
        unset($data['schedule']);

        if (array_key_exists('access_code_required', $data) && ! $data['access_code_required']) {
            $data['access_code'] = null;
        }

        $data['_schedule'] = $schedule;

        return $data;
    }

    private function syncOptions(CbtQuestion $question, array $options): void
    {
        $question->options()->delete();

        foreach ($options as $index => $option) {
            $question->options()->create([
                'label' => $option['label'] ?? chr(65 + $index),
                'option_text' => $option['option_text'],
                'is_correct' => (bool) ($option['is_correct'] ?? false),
                'sort_order' => (int) ($option['sort_order'] ?? ($index + 1)),
            ]);
        }
    }

    private function sanitizeCbtHtml(string $html): string
    {
        $allowedTags = '<p><br><strong><b><em><i><u><s><ul><ol><li><blockquote><h2><h3><h4><table><thead><tbody><tr><th><td><img>';
        $clean = strip_tags($html, $allowedTags);
        $clean = preg_replace('/\s+on[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $clean) ?? $clean;
        $clean = preg_replace('/(href|src)\s*=\s*([\'"])\s*javascript:[^\'"]*\2/i', '$1="#"', $clean) ?? $clean;

        return trim($clean);
    }

    private function requiresOffline(string $mode): bool
    {
        return in_array($mode, ['offline', 'hybrid'], true);
    }

    private function syncSchedule(CbtExam $exam, ?array $schedule): void
    {
        if (! $schedule || empty($schedule['exam_date'])) {
            if (is_array($schedule) && empty($schedule['exam_date'])) {
                $exam->schedules()->delete();
                $exam->update(['starts_at' => null, 'ends_at' => null]);
            }
            return;
        }

        $rawDate = trim((string) $schedule['exam_date']);
        $examDate = substr($rawDate, 0, 10);
        $startTime = ! empty($schedule['starts_at']) ? substr($schedule['starts_at'], 0, 5) : '08:00';
        $endTime = ! empty($schedule['ends_at']) ? substr($schedule['ends_at'], 0, 5) : null;
        if (! $endTime && ! empty($startTime)) {
            $duration = (int) ($exam->duration_minutes ?: 60);
            $endTime = Carbon::parse($startTime)->addMinutes($duration)->format('H:i');
        }

        $normalizedStart = preg_match('/^\d{2}:\d{2}$/', $startTime) ? "{$startTime}:00" : $startTime;
        $normalizedEnd = $endTime ? (preg_match('/^\d{2}:\d{2}$/', $endTime) ? "{$endTime}:00" : $endTime) : $normalizedStart;

        $exam->schedules()->delete();
        $exam->schedules()->create([
            'school_id' => $exam->school_id,
            'exam_date' => $examDate,
            'starts_at' => $normalizedStart,
            'ends_at' => $normalizedEnd,
            'venue' => $schedule['venue'] ?? null,
        ]);

        try {
            $tz = 'Africa/Lagos';
            $localStart = Carbon::parse("{$examDate} {$startTime}", $tz);
            $localEnd = $endTime ? Carbon::parse("{$examDate} {$endTime}", $tz) : $localStart->copy()->addMinutes((int) ($exam->duration_minutes ?: 60));
            $exam->update(['starts_at' => $localStart->utc(), 'ends_at' => $localEnd->utc()]);
        } catch (\Throwable $e) {
            // ignore parse edge cases
        }
    }

    private function buildQuestionWordTemplate(): string
    {
        if (! class_exists(\ZipArchive::class)) {
            abort(422, 'The PHP Zip extension is required before Word templates can be generated.');
        }

        $paragraphs = [
            'CBT QUESTION IMPORT TEMPLATE',
            'Use this exact structure when preparing CBT questions.',
            'Tips: Underline target words in Word (Ctrl+U) — they are preserved on import. You can also insert tables or images directly under any question, option, or passage, and use options A. through F. (5 or 6 options supported).',
            '',
            'SECTION: Objective Questions',
            'TYPE: single_choice',
            'MARKS: 1',
            '',
            '1. What is a noun?',
            'A. A naming word',
            'B. An action word',
            'C. A colour',
            'D. A place only',
            'ANSWER: A',
            '',
            'SECTION: Opposite in Meaning (Underlined Words)',
            'INSTRUCTION: Choose the word that is opposite in meaning to the underlined word.',
            [
                ['text' => '2. Tunde '],
                ['text' => 'purchased', 'underline' => true],
                ['text' => ' various articles yesterday.'],
            ],
            'A. sold',
            'B. destroyed',
            'C. bought',
            'D. rented',
            'ANSWER: A',
            '',
            'SECTION: Cloze Passage',
            'INSTRUCTION: From the options lettered A-D, choose the best word to fill each numbered gap.',
            'PASSAGE: Probably the motorist saw the (1) lorry too (2) to be able to avoid disaster.',
            'END PASSAGE',
            '',
            '3. Choose the best word to fill gap (1).',
            'A. incoming',
            'B. oncoming',
            'C. off-coming',
            'D. out-coming',
            'ANSWER: B',
            '',
            '4. Choose the best word to fill gap (2).',
            'A. much',
            'B. early',
            'C. soon',
            'D. late',
            'ANSWER: D',
            '',
            'SECTION: Structure (5 Options)',
            '5. Neither John nor Mary felt happy ______ the incident.',
            'A. at',
            'B. for',
            'C. in',
            'D. by',
            'E. about',
            'ANSWER: E',
            '',
            'SECTION: Comprehension',
            'PASSAGE: Ada went to the market early in the morning to buy books and fresh fruits for her mother.',
            'END PASSAGE',
            '',
            '6. Where did Ada go?',
            'A. School',
            'B. Market',
            'C. Church',
            'D. Farm',
            'ANSWER: B',
            '',
            'SECTION: True or False',
            'TYPE: true_false',
            '',
            '7. A verb is an action word.',
            'ANSWER: True',
            '',
            'SECTION: Multiple Choice',
            'TYPE: multiple_choice',
            '',
            '8. Which of these are vowels?',
            'A. A',
            'B. B',
            'C. E',
            'D. G',
            'ANSWER: A,C',
        ];

        $path = storage_path('app/cbt_question_import_template_' . uniqid('', true) . '.docx');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', $this->docxContentTypesXml());
        $zip->addFromString('_rels/.rels', $this->docxRelsXml());
        $zip->addFromString('word/document.xml', $this->docxDocumentXml($paragraphs));
        $zip->addFromString('word/_rels/document.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>');
        $zip->close();

        return $path;
    }

    private function docxDocumentXml(array $paragraphs): string
    {
        $body = collect($paragraphs)->map(function (string|array $entry) {
            $runs = is_array($entry) ? $entry : [['text' => $entry]];
            $runsXml = collect($runs)->map(function (array $segment) {
                $escaped = htmlspecialchars((string) ($segment['text'] ?? ''), ENT_XML1 | ENT_COMPAT, 'UTF-8');
                $rPr = ! empty($segment['underline']) ? '<w:rPr><w:u w:val="single"/></w:rPr>' : '';

                return '<w:r>' . $rPr . '<w:t xml:space="preserve">' . $escaped . '</w:t></w:r>';
            })->implode('');

            return '<w:p>' . $runsXml . '</w:p>';
        })->implode('');

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:body>' . $body . '<w:sectPr><w:pgSz w:w="12240" w:h="15840"/><w:pgMar w:top="1440" w:right="1440" w:bottom="1440" w:left="1440"/></w:sectPr></w:body>'
            . '</w:document>';
    }

    private function docxContentTypesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '</Types>';
    }

    private function docxRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            . '</Relationships>';
    }

    private function ensureSameSchool(Request $request, CbtExam $exam): void
    {
        abort_unless((int) $exam->school_id === (int) $request->user()->school_id, 403);
    }

    private function ensureTeacherCanAccessSubject($user, ?int $subjectId): void
    {
        if (! $user || ! $subjectId) {
            return;
        }

        $userRole = strtolower((string) ($user->role ?? ''));
        if (! in_array($userRole, ['teacher', 'class_teacher', 'subject_teacher'], true)) {
            return;
        }

        $isAssigned = TeacherSubject::query()
            ->where('teacher_id', (int) $user->id)
            ->where('subject_id', (int) $subjectId)
            ->exists();

        if (! $isAssigned) {
            $classIds = DB::table('teacher_enrollments')
                ->where('user_id', (int) $user->id)
                ->where('enroll', 1)
                ->pluck('level_id')
                ->filter()
                ->all();

            if (! empty($classIds)) {
                $isAssigned = DB::table('subjects')
                    ->where('id', (int) $subjectId)
                    ->where(function ($q) use ($classIds) {
                        $q->whereIn('class_id', $classIds);
                        $sectionIds = DB::table('student_classes')->whereIn('id', $classIds)->pluck('section_id')->filter()->all();
                        if (! empty($sectionIds)) {
                            $q->orWhere(function ($sq) use ($sectionIds) {
                                $sq->whereNull('class_id')->whereIn('section_id', $sectionIds);
                            });
                        }
                    })
                    ->exists();
            }
        }

        abort_unless(
            $isAssigned,
            403,
            'You are not assigned to this subject. Teachers can only manage CBT questions and exams for subjects assigned to them.'
        );
    }

    private function ensureTeacherCanAccessExam($user, CbtExam $exam): void
    {
        if (! $user) {
            return;
        }

        $userRole = strtolower((string) ($user->role ?? ''));
        if (! in_array($userRole, ['teacher', 'class_teacher', 'subject_teacher'], true)) {
            return;
        }

        $canAccess = ($exam->created_by && (int) $exam->created_by === (int) $user->id)
            || ($exam->subject_id && TeacherSubject::query()->where('teacher_id', (int) $user->id)->where('subject_id', (int) $exam->subject_id)->exists());

        if (! $canAccess && $exam->class_id) {
            $canAccess = DB::table('teacher_enrollments')
                ->where('user_id', (int) $user->id)
                ->where('enroll', 1)
                ->where('level_id', (int) $exam->class_id)
                ->exists();
        }

        abort_unless(
            $canAccess,
            403,
            'You are not assigned to this subject or class. Teachers can only manage CBT questions and exams for subjects assigned to them.'
        );
    }

    private function ensureExamSetupBelongsToSchool(Request $request, array $data): void
    {
        $schoolId = (int) $request->user()->school_id;
        $checks = [
            'subject_id' => \App\Models\Subject::class,
            'class_id' => \App\Models\StudentClass::class,
            'section_id' => \App\Models\Section::class,
            'department_id' => \App\Models\Department::class,
            'term_id' => \App\Models\Term::class,
            'academic_session_id' => \App\Models\AcademicSession::class,
        ];

        foreach ($checks as $field => $model) {
            if (empty($data[$field])) {
                continue;
            }

            abort_unless(
                $model::query()->where('school_id', $schoolId)->whereKey($data[$field])->exists(),
                422,
                'Selected exam setup item is not available for this school.'
            );
        }

        if (empty($data['subject_id'])) {
            return;
        }

        $subject = \App\Models\Subject::query()
            ->where('school_id', $schoolId)
            ->whereKey($data['subject_id'])
            ->first();

        abort_unless($subject, 422, 'Selected subject is not available for this school.');

        if (! empty($data['department_id']) && ! empty($subject->department_id)) {
            abort_unless((int) $subject->department_id === (int) $data['department_id'], 422, 'Selected subject does not belong to this department.');
        }

        if (! empty($data['section_id']) && ! empty($subject->section_id)) {
            abort_unless((int) $subject->section_id === (int) $data['section_id'], 422, 'Selected subject does not belong to this section.');
        }

        if (! empty($data['class_id']) && ! empty($subject->class_id)) {
            abort_unless((int) $subject->class_id === (int) $data['class_id'], 422, 'Selected subject does not belong to this class.');
        }
    }
}


