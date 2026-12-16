<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CbtAnswer;
use App\Models\CbtAttempt;
use App\Models\CbtExam;
use App\Models\CbtOfflineLicense;
use App\Models\CbtQuestion;
use App\Models\CbtSyncLog;
use App\Models\ResultBatch;
use App\Models\SchoolSetting;
use App\Models\User;
use App\Services\CbtAccessService;
use App\Services\SchoolFeeAccessPolicyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CbtOfflineLicenseController extends Controller
{
    public function __construct(
        private readonly CbtAccessService $access,
        private readonly SchoolFeeAccessPolicyService $feeAccessPolicy,
    )
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->ensureAdminOnly($request->user());
        $this->access->ensureCanUse($request->user(), 'offline');

        return response()->json([
            'licenses' => CbtOfflineLicense::query()
                ->where('school_id', $request->user()->school_id)
                ->latest()
                ->paginate((int) $request->query('per_page', 20)),
        ]);
    }

    public function generate(Request $request): JsonResponse
    {
        $this->ensureAdminOnly($request->user());
        $this->access->ensureCanUse($request->user(), 'offline');

        $data = $request->validate([
            'max_students' => ['nullable', 'integer', 'min:0'],
            'max_exams' => ['nullable', 'integer', 'min:0'],
            'days' => ['required', 'integer', 'min:1', 'max:365'],
        ]);

        $school = SchoolSetting::findOrFail($request->user()->school_id);
        $payload = [
            'school_id' => $school->id,
            'school_name' => $school->school_name,
            'allowed_features' => ['cbt_offline'],
            'max_students' => (int) ($data['max_students'] ?? 0),
            'max_exams' => (int) ($data['max_exams'] ?? 0),
            'starts_at' => now()->toIso8601String(),
            'expires_at' => now()->addDays((int) $data['days'])->endOfDay()->toIso8601String(),
            'issued_at' => now()->toIso8601String(),
        ];

        $licenseKey = 'GQ-CBT-' . strtoupper(Str::random(24));
        $signature = hash_hmac('sha256', json_encode($payload), (string) config('app.key'));

        $license = CbtOfflineLicense::create([
            'school_id' => $school->id,
            'issued_by' => $request->user()->id,
            'license_key' => $licenseKey,
            'allowed_features' => $payload['allowed_features'],
            'max_students' => $payload['max_students'],
            'max_exams' => $payload['max_exams'],
            'starts_at' => now(),
            'expires_at' => now()->addDays((int) $data['days'])->endOfDay(),
            'status' => 'active',
            'signature' => $signature,
            'payload' => $payload,
        ]);

        return response()->json([
            'message' => 'Offline CBT license generated.',
            'license' => $license,
            'download_payload' => [
                'license_key' => $licenseKey,
                'payload' => $payload,
                'signature' => $signature,
            ],
        ], 201);
    }

    public function revoke(Request $request, CbtOfflineLicense $license): JsonResponse
    {
        $this->ensureAdminOnly($request->user());
        abort_unless((int) $license->school_id === (int) $request->user()->school_id, 403);
        $this->access->ensureCanUse($request->user(), 'offline');

        $license->update(['status' => 'revoked']);

        return response()->json([
            'message' => 'Offline CBT license revoked.',
            'license' => $license->fresh(),
        ]);
    }

    public function exportBundle(Request $request, CbtOfflineLicense $license): StreamedResponse
    {
        $this->ensureAdminOnly($request->user());
        abort_unless((int) $license->school_id === (int) $request->user()->school_id, 403);
        $this->access->ensureCanUse($request->user(), 'offline');
        $this->ensureLicenseIsUsable($license);

        $data = $request->validate([
            'exam_ids' => ['nullable', 'array'],
            'exam_ids.*' => ['integer', 'exists:cbt_exams,id'],
        ]);

        $bundle = $this->buildOfflineBundle($license, $data['exam_ids'] ?? []);
        $json = json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $fileName = 'gradequest_offline_cbt_bundle_' . $license->id . '_' . now()->format('Ymd_His') . '.json';

        CbtSyncLog::create([
            'school_id' => $license->school_id,
            'offline_license_id' => $license->id,
            'sync_reference' => 'offline-export-' . Str::uuid(),
            'direction' => 'to_offline_server',
            'status' => 'successful',
            'records_count' => count($bundle['exams']),
            'summary' => [
                'exam_ids' => collect($bundle['exams'])->pluck('id')->all(),
                'students_count' => count($bundle['students']),
            ],
        ]);

        return response()->streamDownload(function () use ($json) {
            echo $json;
        }, $fileName, ['Content-Type' => 'application/json']);
    }

    public function syncResults(Request $request, CbtOfflineLicense $license): JsonResponse
    {
        $this->ensureAdminOnly($request->user());
        abort_unless((int) $license->school_id === (int) $request->user()->school_id, 403);
        $this->access->ensureCanUse($request->user(), 'offline');
        $this->ensureLicenseIsUsable($license);

        $data = $request->validate([
            'sync_reference' => ['nullable', 'string', 'max:100'],
            'attempts' => ['required', 'array', 'min:1'],
            'attempts.*.offline_attempt_uuid' => ['required', 'string', 'max:80'],
            'attempts.*.exam_id' => ['required', 'integer', 'exists:cbt_exams,id'],
            'attempts.*.student_id' => ['required', 'integer', 'exists:users,id'],
            'attempts.*.started_at' => ['nullable', 'date'],
            'attempts.*.submitted_at' => ['nullable', 'date'],
            'attempts.*.device_name' => ['nullable', 'string', 'max:255'],
            'attempts.*.ip_address' => ['nullable', 'string', 'max:80'],
            'attempts.*.events_count' => ['nullable', 'integer', 'min:0'],
            'attempts.*.answers' => ['nullable', 'array'],
            'attempts.*.answers.*.question_id' => ['required_with:attempts.*.answers', 'integer'],
            'attempts.*.answers.*.selected_option_ids' => ['nullable', 'array'],
            'attempts.*.answers.*.selected_option_ids.*' => ['integer'],
            'attempts.*.answers.*.answer_text' => ['nullable', 'string'],
        ]);

        $syncReference = $data['sync_reference'] ?? 'offline-import-' . Str::uuid();
        $isDuplicateSync = CbtSyncLog::where('sync_reference', $syncReference)->exists();

        $inconsistencies = [];
        $summary = DB::transaction(function () use ($license, $data, &$inconsistencies) {
            $created = 0;
            $updated = 0;
            $skipped = 0;

            foreach ($data['attempts'] as $row) {
                $exam = CbtExam::where('school_id', $license->school_id)
                    ->whereIn('delivery_mode', ['offline', 'hybrid'])
                    ->find((int) $row['exam_id']);

                if (!$exam) {
                    $inconsistencies[] = [
                        'attempt_uuid' => $row['offline_attempt_uuid'],
                        'exam_id' => (int) $row['exam_id'],
                        'student_id' => (int) $row['student_id'],
                        'details' => "Examination ID {$row['exam_id']} does not exist in Cloud or is not configured for offline/hybrid mode.",
                    ];
                    $skipped++;
                    continue;
                }

                $student = User::where('school_id', $license->school_id)
                    ->whereRaw('LOWER(role) = ?', ['student'])
                    ->find((int) $row['student_id']);

                if (! $student || ! $this->studentMatchesExam($student, $exam)) {
                    $inconsistencies[] = [
                        'attempt_uuid' => $row['offline_attempt_uuid'],
                        'exam_id' => $exam->id,
                        'exam_title' => $exam->title,
                        'student_id' => (int) $row['student_id'],
                        'student_reg_no' => $student?->reg_no,
                        'details' => "Student was not found in this school or does not match the examination class.",
                    ];
                    $skipped++;
                    continue;
                }

                $attempt = CbtAttempt::firstOrNew([
                    'school_id' => $license->school_id,
                    'offline_attempt_uuid' => $row['offline_attempt_uuid'],
                ]);

                $isNew = ! $attempt->exists;
                $attemptNumber = $attempt->attempt_number ?: (((int) CbtAttempt::where('exam_id', $exam->id)
                    ->where('student_id', $student->id)
                    ->max('attempt_number')) + 1);

                $objectiveTotalMarks = (float) $exam->questions()->where('question_type', '!=', 'theory')->sum('marks');
                $attempt->fill([
                    'exam_id' => $exam->id,
                    'student_id' => $student->id,
                    'school_id' => $license->school_id,
                    'offline_license_id' => $license->id,
                    'delivery_mode' => 'offline',
                    'attempt_number' => $attemptNumber,
                    'status' => 'submitted',
                    'started_at' => $row['started_at'] ?? now(),
                    'submitted_at' => $row['submitted_at'] ?? now(),
                    'synced_at' => now(),
                    'device_name' => $row['device_name'] ?? null,
                    'ip_address' => $row['ip_address'] ?? null,
                    'total_marks' => $objectiveTotalMarks > 0 ? $objectiveTotalMarks : (float) $exam->questions()->sum('marks'),
                    'metadata' => array_merge($attempt->metadata ?: [], [
                        'source' => 'offline_sync',
                        'events_count' => (int) ($row['events_count'] ?? 0),
                    ]),
                ]);
                $attempt->save();

                $this->syncAttemptAnswers($attempt, $row['answers'] ?? [], $inconsistencies);

                $objectiveScore = (float) $attempt->answers()
                    ->whereHas('question', fn ($q) => $q->where('question_type', '!=', 'theory'))
                    ->sum('score');

                $attempt->update([
                    'score' => $objectiveScore,
                    'total_marks' => $objectiveTotalMarks > 0 ? $objectiveTotalMarks : (float) $exam->questions()->sum('marks'),
                ]);

                // ✅ Auto-save OBJ score into student report card (subject_results_v2)
                $this->saveToStudentReportCard($exam, $student, $objectiveScore);

                $isNew ? $created++ : $updated++;
            }

            return compact('created', 'updated', 'skipped');
        });

        CbtSyncLog::updateOrCreate(
            ['sync_reference' => $syncReference],
            [
                'school_id' => $license->school_id,
                'offline_license_id' => $license->id,
                'direction' => 'from_offline_server',
                'status' => 'successful',
                'records_count' => (int) ($summary['created'] + $summary['updated']),
                'summary' => $summary,
            ]
        );

        $license->update(['last_synced_at' => now()]);

        return response()->json([
            'message' => 'Offline CBT results synced successfully.',
            'summary' => $summary,
            'inconsistencies' => $inconsistencies,
        ]);
    }

    private function ensureLicenseIsUsable(CbtOfflineLicense $license): void
    {
        abort_unless($license->status === 'active', 422, 'This offline CBT license is not active.');
        abort_if($license->expires_at && $license->expires_at->isPast(), 422, 'This offline CBT license has expired.');
    }

    private function buildOfflineBundle(CbtOfflineLicense $license, array $examIds): array
    {
        @ini_set('memory_limit', '512M');

        $school = SchoolSetting::findOrFail($license->school_id);
        app(\App\Support\CurrentSchool::class)->set($school);
        $schoolId = (int) $license->school_id;
        $generatedAt = now();
        $validHours = max(1, (int) env('OFFLINE_CBT_BUNDLE_VALID_HOURS', 24));
        $expiresAt = $generatedAt->copy()->addHours($validHours);

        $hasSessionSchoolId = Schema::hasColumn('academic_sessions', 'school_id');
        $activeSessionQuery = DB::table('academic_sessions')->whereNull('archived_at');
        if ($hasSessionSchoolId) {
            $activeSessionQuery->where('school_id', $schoolId);
        }
        $activeSession = (clone $activeSessionQuery)->where('is_current', 1)->first()
            ?: (clone $activeSessionQuery)->orderByDesc('id')->first();

        $activeTerm = DB::table('terms')
            ->where('school_id', $schoolId)
            ->whereNull('archived_at')
            ->where(function ($q) {
                $q->where('status', 'Active')->orWhere('status', 'active');
            })
            ->orderByRaw('COALESCE(sort_order, 999999) ASC')
            ->orderBy('id')
            ->first() ?: DB::table('terms')
            ->where('school_id', $schoolId)
            ->whereNull('archived_at')
            ->orderBy('id')
            ->first();

        // Only explicitly published offline/hybrid exams may enter the offline bundle.
        $exams = CbtExam::withoutGlobalScope('school')
            ->with([
                'subject:id,name',
                'class:id,name,section_id',
                'section:id,name',
                'department:id,name',
                'term:id,name',
                'academicSession:id,name',
                'questionGroups.questions.options',
                'questions.options',
                'schedules',
            ])
            ->where('school_id', $license->school_id)
            ->where('status', 'published')
            ->whereIn('delivery_mode', ['offline', 'hybrid'])
            ->when($examIds !== [], fn ($query) => $query->whereIn('id', $examIds))
            ->latest('published_at')
            ->limit($license->max_exams > 0 ? (int) $license->max_exams : 100)
            ->get();

        $billingService = app(\App\Services\SchoolBillingService::class);
        $exams = $exams->filter(function (CbtExam $exam) use ($billingService, $license) {
            if ($exam->class_id && $billingService->isClassCbtDisabled((int) $license->school_id, (int) $exam->class_id)) {
                return false;
            }
            return true;
        })->values();

        if ($exams->isEmpty()) {
            if ($examIds !== []) {
                $selected = CbtExam::query()
                    ->where('school_id', $license->school_id)
                    ->whereIn('id', $examIds)
                    ->get(['id', 'title', 'status', 'delivery_mode']);

                $reason = $selected->map(fn (CbtExam $exam) => sprintf(
                    '%s is %s and set to %s mode',
                    $exam->title,
                    $exam->status,
                    $exam->delivery_mode
                ))->implode('; ');

                abort(422, $reason !== ''
                    ? 'No selected exam can be exported. ' . $reason . '. Publish the exam and set mode to Offline/LAN or Hybrid.'
                    : 'No selected exam can be exported. Publish the exam and set mode to Offline/LAN or Hybrid.');
            }

            abort(422, 'No published Offline/LAN or Hybrid CBT exam is available for this package.');
        }

        $schoolPolicy = $this->feeAccessPolicy->policyForSchool($schoolId);
        $activeSessionIdForPolicy = $activeSession ? (int) $activeSession->id : null;
        $activeTermIdForPolicy = $activeTerm ? (int) $activeTerm->id : null;

        $studentsQuery = User::withoutGlobalScope('school')
            ->with(['level:id,name,section_id', 'level.section:id,name', 'section:id,name', 'department:id,name'])
            ->where('school_id', $license->school_id);
        $this->applyActiveStudentFilter($studentsQuery);

        $students = $studentsQuery
            ->limit($license->max_students > 0 ? (int) $license->max_students : 10000)
            ->get()
            ->filter(fn (User $student) => ! ($student->level_id && $billingService->isClassCbtDisabled((int) $license->school_id, (int) $student->level_id)))
            ->map(function (User $student) use ($billingService, $schoolId, $activeSessionIdForPolicy, $activeTermIdForPolicy) {
                $photoData = $this->compactStudentPhotoDataUri($student->photo);
                $clearance = $this->studentClearanceFlags($student, $billingService, $schoolId, $activeSessionIdForPolicy, $activeTermIdForPolicy);

                $effectiveSectionId = (int) ($student->level?->section_id ?: ($student->section_id ?? 0)) ?: null;
                $effectiveSectionName = $student->level?->section?->name ?: $student->section?->name;

                return [
                    'id' => $student->id,
                    'name' => trim(($student->surname ?? '') . ' ' . ($student->firstname ?? '')),
                    'reg_no' => $student->reg_no,
                    'student_status' => strtolower(trim((string) ($student->student_status ?: 'active'))) ?: 'active',
                    'class_id' => $student->level_id,
                    'class' => $student->level?->name,
                    'section_id' => $effectiveSectionId,
                    'section' => $effectiveSectionName,
                    'department_id' => $student->department_id,
                    'department' => $student->department?->name,
                    'photo' => $student->photo,
                    'image' => $photoData,
                ] + $clearance;
            })
            ->values();

        $cbtGatekeeperActive = (bool) ($schoolPolicy['cbt_access_enabled'] ?? false);
        $cbtMinPercent = (float) ($schoolPolicy['cbt_min_payment_percent'] ?? 100);

        $payload = [
            'version' => 1,
            'generated_at' => $generatedAt->toIso8601String(),
            'expires_at' => $expiresAt->toIso8601String(),
            'fee_policy_snapshot' => [
                'included' => true,
                'generated_at' => $generatedAt->toIso8601String(),
                'valid_hours' => $validHours,
                'cbt_access_enabled' => $cbtGatekeeperActive,
                'cbt_min_payment_percent' => $cbtMinPercent,
                'cbt_scope' => (string) ($schoolPolicy['cbt_scope'] ?? 'selected_period'),
                'cbt_message' => (string) ($schoolPolicy['cbt_message'] ?? ''),
                'message' => $cbtGatekeeperActive
                    ? "CBT Exam Room Gatekeeper is active. Students below {$cbtMinPercent}% fee settlement are restricted."
                    : 'CBT Exam Room Gatekeeper is inactive. School fee clearance is not restricting CBT exams.',
            ],
            'active_academic_session_id' => $activeSession ? (int) $activeSession->id : null,
            'active_academic_session_name' => $activeSession?->name,
            'active_term_id' => $activeTerm ? (int) $activeTerm->id : null,
            'active_term_name' => $activeTerm?->name,
            'academic_session' => $activeSession ? [
                'id' => (int) $activeSession->id,
                'name' => $activeSession->name,
                'is_current' => (bool) ($activeSession->is_current ?? true),
            ] : null,
            'term' => $activeTerm ? [
                'id' => (int) $activeTerm->id,
                'name' => $activeTerm->name,
                'status' => $activeTerm->status,
            ] : null,
            'school' => [
                'id' => $school->id,
                'name' => $school->school_name,
                'academic_session_id' => $activeSession ? (int) $activeSession->id : null,
                'academic_session_name' => $activeSession?->name,
                'current_term_id' => $activeTerm ? (int) $activeTerm->id : null,
                'current_term_name' => $activeTerm?->name,
                'active_term_status' => $activeTerm?->status,
            ],
            'license' => [
                'id' => $license->id,
                'license_key' => $license->license_key,
                'starts_at' => optional($license->starts_at)->toIso8601String(),
                'expires_at' => optional($license->expires_at)->toIso8601String(),
                'signature' => $license->signature,
            ],
            'students' => $students->all(),
            'exams' => $exams->map(fn (CbtExam $exam) => $this->examBundlePayload($exam))->values()->all(),
        ];

        return $payload + [
            'bundle_signature' => hash_hmac('sha256', json_encode($payload), (string) config('app.key')),
        ];
    }

    /**
     * Produce a lightweight passport data URI (<= ~5 KB) for offline CBT exam rooms so large
     * raw camera photos across hundreds of students do not exhaust PHP memory during bundle sync.
     */
    private function compactStudentPhotoDataUri(?string $photo): ?string
    {
        if (empty($photo)) {
            return null;
        }

        $photoPath = public_path('uploads/users/' . $photo);
        if (! is_file($photoPath) || ! is_readable($photoPath)) {
            return asset('uploads/users/' . $photo);
        }

        $size = @filesize($photoPath) ?: 0;
        if ($size > 0 && $size <= 32768) {
            $mime = mime_content_type($photoPath) ?: 'image/jpeg';
            $raw = @file_get_contents($photoPath);
            return $raw !== false ? "data:{$mime};base64," . base64_encode($raw) : asset('uploads/users/' . $photo);
        }

        if (function_exists('imagecreatefromstring') && function_exists('imagejpeg')) {
            $raw = @file_get_contents($photoPath);
            if ($raw !== false) {
                $src = @imagecreatefromstring($raw);
                unset($raw);
                if ($src !== false) {
                    $w = imagesx($src);
                    $h = imagesy($src);
                    if ($w > 0 && $h > 0) {
                        $maxDim = 140;
                        $scale = min(1.0, $maxDim / max($w, $h));
                        $nw = max(1, (int) round($w * $scale));
                        $nh = max(1, (int) round($h * $scale));
                        $dst = imagecreatetruecolor($nw, $nh);
                        if ($dst !== false) {
                            $white = imagecolorallocate($dst, 255, 255, 255);
                            imagefill($dst, 0, 0, $white);
                            imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
                            ob_start();
                            imagejpeg($dst, null, 70);
                            $thumb = ob_get_clean();
                            imagedestroy($dst);
                            imagedestroy($src);
                            if (is_string($thumb) && $thumb !== '') {
                                return 'data:image/jpeg;base64,' . base64_encode($thumb);
                            }
                        }
                    }
                    imagedestroy($src);
                }
            }
        }

        return asset('uploads/users/' . $photo);
    }

    private function examBundlePayload(CbtExam $exam): array
    {
        $matchedStudentIds = $this->matchedStudentIdsForExam($exam);
        $eligibleStudentIds = $this->eligibleStudentIdsForExam($exam, $matchedStudentIds);

        // Track students who have already submitted this exam in the cloud
        $submittedStudentIds = CbtAttempt::withoutGlobalScope('school')
            ->where('exam_id', $exam->id)
            ->where('school_id', $exam->school_id)
            ->whereIn('status', ['submitted', 'completed', 'graded'])
            ->pluck('student_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        // Track students whose attempts have been reset or cancelled by administrator
        $resetStudentIds = CbtAttempt::withoutGlobalScope('school')
            ->where('exam_id', $exam->id)
            ->where('school_id', $exam->school_id)
            ->where('status', 'cancelled')
            ->pluck('student_id')
            ->map(fn ($id) => (int) $id)
            ->reject(fn ($id) => in_array($id, $submittedStudentIds, true))
            ->unique()
            ->values()
            ->all();

        $schoolPolicy = $this->feeAccessPolicy->policyForSchool((int) $exam->school_id);

        return [
            'id' => $exam->id,
            'title' => $exam->title,
            'exam_code' => $exam->exam_code,
            'status' => (string) ($exam->status ?: 'published'),
            'duration_minutes' => (int) $exam->duration_minutes,
            'max_attempts' => (int) $exam->max_attempts,
            'shuffle_questions' => (bool) $exam->shuffle_questions,
            'shuffle_options' => (bool) $exam->shuffle_options,
            'show_result_after_submit' => (bool) $exam->show_result_after_submit,
            'calculator_enabled' => (bool) $exam->calculator_enabled,
            'general_instructions' => $exam->general_instructions,
            'include_theory' => (bool) $exam->include_theory,
            'theory_instructions' => $exam->theory_instructions,
            'subject' => $exam->subject,
            'class_id' => $exam->class_id,
            'class' => $exam->class,
            'section_id' => $exam->section_id,
            'section' => $exam->section,
            'department_id' => $exam->department_id,
            'department' => $exam->department,
            'term_id' => $exam->term_id,
            'term' => $exam->term,
            'academic_session_id' => $exam->academic_session_id,
            'academic_session' => $exam->academicSession,
            'schedules' => $exam->schedules->map(fn ($s) => [
                'id' => $s->id,
                'exam_id' => $s->exam_id,
                'school_id' => $s->school_id,
                'exam_date' => substr(is_string($s->exam_date) ? $s->exam_date : optional($s->exam_date)->format('Y-m-d'), 0, 10),
                'starts_at' => (string) ($s->starts_at ?: '00:00:00'),
                'ends_at' => (string) ($s->ends_at ?: '23:59:59'),
                'venue' => $s->venue,
                'timezone' => 'Africa/Lagos',
            ])->values(),
            'eligible_student_ids' => $eligibleStudentIds,
            'submitted_student_ids' => $submittedStudentIds,
            'reset_student_ids' => $resetStudentIds,
            'fee_policy_snapshot' => [
                'matched_students' => count($matchedStudentIds),
                'eligible_students' => count($eligibleStudentIds),
                'blocked_students' => max(0, count($matchedStudentIds) - count($eligibleStudentIds)),
                'policy_enabled' => (bool) ($schoolPolicy['cbt_access_enabled'] ?? false),
                'cbt_access_enabled' => (bool) ($schoolPolicy['cbt_access_enabled'] ?? false),
                'cbt_min_payment_percent' => (float) ($schoolPolicy['cbt_min_payment_percent'] ?? 100),
                'cbt_message' => (string) ($schoolPolicy['cbt_message'] ?? ''),
            ],
            'question_groups' => $exam->questionGroups
                ->sortBy([['sort_order', 'asc'], ['id', 'asc']])
                ->values()
                ->map(fn ($group) => [
                    'id' => $group->id,
                    'exam_id' => $group->exam_id,
                    'section_id' => $group->section_id,
                    'group_type' => $group->group_type,
                    'title' => $group->title,
                    'instructions' => $group->instructions,
                    'passage' => $group->passage,
                    'sort_order' => (int) $group->sort_order,
                ])->values(),
            'questions' => $exam->questions
                ->sortBy([['sort_order', 'asc'], ['id', 'asc']])
                ->values()
                ->map(fn ($question) => [
                    'id' => (int) $question->id,
                    'cloud_question_id' => (int) $question->id,
                    'exam_id' => (int) $question->exam_id,
                    'section_id' => $question->section_id,
                    'question_group_id' => $question->question_group_id,
                    'question_type' => $question->question_type,
                    'question_text' => $question->question_text,
                    'instructions' => $question->instructions,
                    'marks' => (float) $question->marks,
                    'diagram_url' => $question->diagram_url,
                    'sub_questions' => $question->sub_questions,
                    'metadata' => $question->metadata,
                    'correct_answer' => $question->correct_answer,
                    'sort_order' => (int) $question->sort_order,
                    'options' => $question->options
                        ->sortBy([['sort_order', 'asc'], ['id', 'asc']])
                        ->values()
                        ->map(fn ($option) => [
                            'id' => (int) $option->id,
                            'cloud_option_id' => (int) $option->id,
                            'label' => $option->label,
                            'option_text' => $option->option_text,
                            'is_correct' => (bool) $option->is_correct,
                            'sort_order' => (int) $option->sort_order,
                        ])->values(),
                ])->values(),
        ];
    }

    private function applyActiveStudentFilter($query)
    {
        return $query
            ->whereRaw('LOWER(role) = ?', ['student'])
            ->where('status', 1)
            ->where(function ($q) {
                $q->whereNull('student_status')
                    ->orWhereRaw("LOWER(TRIM(student_status)) = ?", ['active']);
            });
    }

    private function matchedStudentIdsForExam(CbtExam $exam): array
    {
        $billingService = app(\App\Services\SchoolBillingService::class);
        if ($exam->class_id && $billingService->isClassCbtDisabled((int) $exam->school_id, (int) $exam->class_id)) {
            return [];
        }

        // Strict security & class isolation: Every CBT exam MUST be assigned to a specific class
        if (empty($exam->class_id)) {
            return [];
        }

        $exam->loadMissing('class:id,section_id');
        $examSectionId = (int) ($exam->section_id ?? 0);
        $classSectionId = (int) ($exam->class?->section_id ?? 0);
        $enforceUserSectionFilter = $examSectionId > 0 && $examSectionId !== $classSectionId;

        $query = User::withoutGlobalScope('school')
            ->where('school_id', $exam->school_id)
            ->where('level_id', (int) $exam->class_id);
        $this->applyActiveStudentFilter($query);

        return $query
            ->when($enforceUserSectionFilter, fn ($q) => $q->where('section_id', $examSectionId))
            ->when($exam->department_id, fn ($q) => $q->where('department_id', $exam->department_id))
            ->get(['id', 'level_id'])
            ->filter(fn (User $student) => ! ($student->level_id && $billingService->isClassCbtDisabled((int) $exam->school_id, (int) $student->level_id)))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    private function eligibleStudentIdsForExam(CbtExam $exam, ?array $matchedStudentIds = null): array
    {
        $matchedStudentIds ??= $this->matchedStudentIdsForExam($exam);
        if ($matchedStudentIds === []) {
            return [];
        }

        $billingService = app(\App\Services\SchoolBillingService::class);

        $query = User::withoutGlobalScope('school')
            ->where('school_id', $exam->school_id)
            ->whereIn('id', $matchedStudentIds);
        $this->applyActiveStudentFilter($query);

        return $query
            ->get(['id', 'school_id', 'level_id'])
            ->filter(fn (User $student) => ! ($student->level_id && $billingService->isClassCbtDisabled((int) $exam->school_id, (int) $student->level_id)))
            ->filter(fn (User $student) => ! $this->feeAccessPolicy->assertCbtAccess(
                (int) $exam->school_id,
                (int) $student->id,
                $exam->academic_session_id ? (int) $exam->academic_session_id : null,
                $exam->term_id ? (int) $exam->term_id : null,
            ))
            ->filter(function (User $student) use ($billingService, $exam) {
                $clearance = $billingService->studentAcademicClearanceStatus((int) $exam->school_id, (int) $student->id);
                return (bool) ($clearance['allowed'] ?? false);
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    private function syncAttemptAnswers(CbtAttempt $attempt, array $answers, array &$inconsistencies = []): array
    {
        $exam = $attempt->exam ?: CbtExam::find($attempt->exam_id);
        $examQuestions = CbtQuestion::with('options')
            ->where('exam_id', $attempt->exam_id)
            ->get();
        $examQuestionsById = $examQuestions->keyBy('id');
        $examQuestionsBySort = $examQuestions->keyBy('sort_order');

        $validCount = 0;
        $unresolvedCount = 0;

        foreach ($answers as $row) {
            $rawQId = (int) ($row['question_id'] ?? 0);
            $question = null;

            // 1. Direct cloud question ID match for this exam
            if ($rawQId > 0 && $examQuestionsById->has($rawQId)) {
                $question = $examQuestionsById->get($rawQId);
            }

            // 2. Secondary resolution: if payload carries cloud_question_id
            if (! $question && ! empty($row['cloud_question_id']) && $examQuestionsById->has((int) $row['cloud_question_id'])) {
                $question = $examQuestionsById->get((int) $row['cloud_question_id']);
            }

            // 3. Question text match (preserves answer mapping if questions were regenerated in cloud after package export)
            if (! $question && ! empty($row['question_text'])) {
                $cleanTarget = trim(mb_strtolower((string) $row['question_text']));
                $question = $examQuestions->first(fn ($q) => trim(mb_strtolower($q->question_text)) === $cleanTarget);
            }

            // 4. Sort order and type matching (if total question counts and types correspond)
            if (! $question && ! empty($row['sort_order']) && $examQuestionsBySort->has((int) $row['sort_order'])) {
                $candidate = $examQuestionsBySort->get((int) $row['sort_order']);
                $qType = $row['question_type'] ?? null;
                if (! $qType || $candidate->question_type === $qType) {
                    $question = $candidate;
                }
            }

            // If question genuinely cannot be resolved for this exam in the cloud:
            if (! $question) {
                $existsGlobally = $rawQId > 0 && CbtQuestion::where('id', $rawQId)->exists();
                $otherExamId = $existsGlobally ? CbtQuestion::where('id', $rawQId)->value('exam_id') : null;

                $inconsistencies[] = [
                    'attempt_uuid' => $attempt->offline_attempt_uuid,
                    'student_id' => $attempt->student_id,
                    'student_reg_no' => $attempt->student?->reg_no,
                    'student_name' => $attempt->student?->name,
                    'exam_id' => $attempt->exam_id,
                    'exam_title' => $exam?->title,
                    'invalid_question_id' => $rawQId,
                    'exists_in_cloud' => $existsGlobally,
                    'belongs_to_exam' => false,
                    'belongs_to_other_exam_id' => $otherExamId,
                    'details' => $existsGlobally
                        ? "Question ID {$rawQId} exists in Cloud but belongs to Exam ID {$otherExamId}, not Exam '{$exam?->title}' (ID: {$attempt->exam_id})."
                        : "Question ID {$rawQId} was not found in Cloud database for Exam '{$exam?->title}' (ID: {$attempt->exam_id}).",
                ];

                // Preserve unresolved answer in attempt metadata so answers are never silently discarded
                $meta = is_array($attempt->metadata) ? $attempt->metadata : [];
                $meta['unresolved_answers'] = $meta['unresolved_answers'] ?? [];
                $meta['unresolved_answers'][] = $row;
                $attempt->update(['metadata' => $meta]);

                $unresolvedCount++;
                continue;
            }

            // Safe Option Resolution
            $validOptionIds = $question->options->pluck('id')->map(fn ($id) => (int) $id)->all();
            $rawOptionIds = collect($row['selected_option_ids'] ?? [])->map(fn ($id) => (int) $id)->values()->all();
            $selectedOptionIds = [];

            foreach ($rawOptionIds as $rawOptId) {
                if (in_array($rawOptId, $validOptionIds, true)) {
                    $selectedOptionIds[] = $rawOptId;
                } else {
                    // Try to map option by sort order or label if option was re-seeded
                    $candidateOpt = $question->options->firstWhere('sort_order', $rawOptId);
                    if ($candidateOpt) {
                        $selectedOptionIds[] = (int) $candidateOpt->id;
                    }
                }
            }

            $answerText = $row['answer_text'] ?? null;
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

            $validCount++;
        }

        return ['valid' => $validCount, 'unresolved' => $unresolvedCount];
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

    private function studentMatchesExam(User $student, CbtExam $exam): bool
    {
        if ($exam->class_id && (int) $exam->class_id !== (int) $student->level_id) {
            return false;
        }

        if ($exam->section_id && (int) $exam->section_id !== (int) $student->section_id) {
            return false;
        }

        if ($exam->department_id && (int) $exam->department_id !== (int) $student->department_id) {
            return false;
        }

        $feeBlock = $this->feeAccessPolicy->assertCbtAccess(
            (int) $exam->school_id,
            (int) $student->id,
            $exam->academic_session_id ? (int) $exam->academic_session_id : null,
            $exam->term_id ? (int) $exam->term_id : null,
        );

        return ! $feeBlock;
    }

    private function ensureAdminOnly(?User $user): void
    {
        abort_unless($user, 401, 'Unauthenticated.');
        $role = strtolower((string) ($user->role ?? ''));
        abort_unless(
            in_array($role, ['admin', 'owner', 'proprietor', 'super-admin', 'principal', 'headteacher', 'head_teacher', 'teacher', 'staff', 'class_teacher', 'subject_teacher'], true),
            403,
            'Only school administrators can access or download offline CBT packages.'
        );
    }

    /**
     * Direct Cloud Export Bundle (Called directly by offline runner without file download)
     */
    public function directExportBundle(Request $request): JsonResponse
    {
        $data = $request->validate([
            'license_key' => ['required', 'string'],
            'admin_email' => ['nullable', 'email'],
            'admin_password' => ['nullable', 'string'],
        ]);

        $license = CbtOfflineLicense::where('license_key', trim($data['license_key']))->first();
        abort_unless($license, 404, 'Invalid offline CBT license key.');
        $this->ensureLicenseIsUsable($license);

        app(\App\Support\CurrentSchool::class)->set(SchoolSetting::findOrFail($license->school_id));

        if (!empty($data['admin_email']) && !empty($data['admin_password'])) {
            $adminUser = User::where('email', $data['admin_email'])
                ->where('school_id', $license->school_id)
                ->first();
            abort_unless($adminUser && Hash::check($data['admin_password'], $adminUser->password), 401, 'Invalid admin credentials for this school.');
        }

        $bundle = $this->buildOfflineBundle($license, []);

        return response()->json([
            'message' => 'Exam bundle exported successfully.',
            'bundle' => $bundle,
        ]);
    }

    /**
     * Lightweight Cloud Fee-Clearance Check / Refresh for live offline CBT halls.
     * Supports refreshing all active students & exam eligible_student_ids, or checking a single student_reg_no.
     */
    public function directClearances(Request $request): JsonResponse
    {
        $data = $request->validate([
            'license_key' => ['required', 'string'],
            'student_reg_no' => ['nullable', 'string', 'max:80'],
        ]);

        $license = CbtOfflineLicense::where('license_key', trim($data['license_key']))->first();
        abort_unless($license, 404, 'Invalid offline CBT license key.');
        $this->ensureLicenseIsUsable($license);

        app(\App\Support\CurrentSchool::class)->set(SchoolSetting::findOrFail($license->school_id));

        $school = SchoolSetting::findOrFail($license->school_id);
        app(\App\Support\CurrentSchool::class)->set($school);
        $schoolId = (int) $license->school_id;
        [$activeSession, $activeTerm] = app(\App\Services\SchoolBillingService::class)->currentPeriod($schoolId);
        $sessionId = $activeSession ? (int) $activeSession->id : null;
        $termId = $activeTerm ? (int) $activeTerm->id : null;
        $billingService = app(\App\Services\SchoolBillingService::class);
        $singleRegNo = trim((string) ($data['student_reg_no'] ?? ''));

        $studentsQuery = User::withoutGlobalScope('school')
            ->with(['level:id,name,section_id', 'level.section:id,name', 'section:id,name', 'department:id,name'])
            ->where('school_id', $schoolId);
        $this->applyActiveStudentFilter($studentsQuery);

        if ($singleRegNo !== '') {
            $studentsQuery->whereRaw('LOWER(reg_no) = ?', [strtolower($singleRegNo)]);
        }

        $students = $studentsQuery->get()->map(function (User $student) use ($billingService, $schoolId, $sessionId, $termId) {
            $clearance = $this->studentClearanceFlags($student, $billingService, $schoolId, $sessionId, $termId);
            $effectiveSectionId = (int) ($student->level?->section_id ?: ($student->section_id ?? 0)) ?: null;

            return [
                'id' => (int) $student->id,
                'reg_no' => $student->reg_no,
                'student_status' => strtolower(trim((string) ($student->student_status ?: 'active'))) ?: 'active',
                'class_id' => $student->level_id,
                'section_id' => $effectiveSectionId,
                'department_id' => $student->department_id,
            ] + $clearance;
        })->values();

        if ($singleRegNo !== '') {
            return response()->json([
                'school_id' => $schoolId,
                'checked_at' => now()->toIso8601String(),
                'student' => $students->first(),
            ]);
        }

        $exams = CbtExam::withoutGlobalScope('school')
            ->with('class:id,section_id')
            ->where('school_id', $schoolId)
            ->where('status', 'published')
            ->whereIn('delivery_mode', ['offline', 'hybrid'])
            ->get()
            ->map(fn (CbtExam $exam) => [
                'id' => (int) $exam->id,
                'eligible_student_ids' => $this->eligibleStudentIdsForExam($exam),
            ])
            ->values();

        return response()->json([
            'school_id' => $schoolId,
            'checked_at' => now()->toIso8601String(),
            'students' => $students,
            'exams' => $exams,
        ]);
    }

    private function studentClearanceFlags(
        User $student,
        \App\Services\SchoolBillingService $billingService,
        int $schoolId,
        ?int $sessionId,
        ?int $termId
    ): array {
        $billingClearance = $billingService->studentAcademicClearanceStatus($schoolId, (int) $student->id);
        $isPlatformCleared = (bool) ($billingClearance['allowed'] ?? false);

        $schoolFeeStatus = $this->feeAccessPolicy->cbtAccessStatus(
            $schoolId,
            (int) $student->id,
            $sessionId,
            $termId
        );
        $isSchoolFeeCleared = (bool) ($schoolFeeStatus['allowed'] ?? true);

        return [
            'platform_fee_cleared' => $isPlatformCleared,
            'platform_fee_rejection' => ! $isPlatformCleared ? [
                'reason' => 'platform_fee',
                'title' => 'Exam Access Restricted: Platform Fee Clearance Required',
                'message' => ($billingClearance['explanatory_note'] ?? 'SchoolProfit platform fee for this academic period has not been settled.') . ' Please contact school administration or the Bursary to clear the platform fee before taking CBT exams.',
                'billing_clearance' => $billingClearance,
            ] : null,
            'school_fee_cleared' => $isSchoolFeeCleared,
            'school_fee_rejection' => ! $isSchoolFeeCleared ? [
                'reason' => 'school_fee',
                'title' => 'Exam Access Restricted: School Fee Clearance Required',
                'message' => (string) ($schoolFeeStatus['message'] ?: 'Your student account has an outstanding school fee balance. Complete the required school fee payment before starting this exam.'),
                'fee_access' => [
                    'allowed' => false,
                    'required_percent' => $schoolFeeStatus['required_percent'],
                    'summary' => $schoolFeeStatus['summary'],
                ],
            ] : null,
        ];
    }

    /**
     * Direct Cloud Results Sync (Called directly by offline runner without file export)
     */
    public function directSyncResults(Request $request): JsonResponse
    {
        $data = $request->validate([
            'license_key' => ['required', 'string'],
            'sync_reference' => ['nullable', 'string', 'max:100'],
            'attempts' => ['required', 'array', 'min:1'],
            'attempts.*.offline_attempt_uuid' => ['required', 'string', 'max:80'],
            'attempts.*.exam_id' => ['required', 'integer', 'exists:cbt_exams,id'],
            'attempts.*.student_id' => ['required', 'integer', 'exists:users,id'],
            'attempts.*.started_at' => ['nullable', 'date'],
            'attempts.*.submitted_at' => ['nullable', 'date'],
            'attempts.*.device_name' => ['nullable', 'string', 'max:255'],
            'attempts.*.ip_address' => ['nullable', 'string', 'max:80'],
            'attempts.*.events_count' => ['nullable', 'integer', 'min:0'],
            'attempts.*.answers' => ['nullable', 'array'],
            'attempts.*.answers.*.question_id' => ['required_with:attempts.*.answers', 'integer'],
            'attempts.*.answers.*.selected_option_ids' => ['nullable', 'array'],
            'attempts.*.answers.*.selected_option_ids.*' => ['integer'],
            'attempts.*.answers.*.answer_text' => ['nullable', 'string'],
            'admin_email' => ['nullable', 'email'],
            'admin_password' => ['nullable', 'string'],
        ]);

        $license = CbtOfflineLicense::where('license_key', trim($data['license_key']))->first();
        abort_unless($license, 404, 'Invalid offline CBT license key.');
        $this->ensureLicenseIsUsable($license);

        app(\App\Support\CurrentSchool::class)->set(SchoolSetting::findOrFail($license->school_id));

        if (!empty($data['admin_email']) && !empty($data['admin_password'])) {
            $adminUser = User::where('email', $data['admin_email'])
                ->where('school_id', $license->school_id)
                ->first();
            abort_unless($adminUser && Hash::check($data['admin_password'], $adminUser->password), 401, 'Invalid admin credentials for this school.');
        }

        $syncReference = $data['sync_reference'] ?? 'offline-direct-sync-' . Str::uuid();
        if (CbtSyncLog::where('sync_reference', $syncReference)->exists()) {
            return response()->json([
                'message' => 'This offline sync has already been processed.',
                'summary' => ['created' => 0, 'updated' => 0, 'skipped' => count($data['attempts'])],
                'synced_uuids' => collect($data['attempts'])->pluck('offline_attempt_uuid')->values()->all(),
            ]);
        }

        $inconsistencies = [];
        $syncedUuids = [];

        $summary = DB::transaction(function () use ($license, $data, &$inconsistencies, &$syncedUuids) {
            $created = 0;
            $updated = 0;
            $skipped = 0;

            foreach ($data['attempts'] as $row) {
                $exam = CbtExam::where('school_id', $license->school_id)
                    ->whereIn('delivery_mode', ['offline', 'hybrid'])
                    ->find((int) $row['exam_id']);

                if (!$exam) {
                    $inconsistencies[] = [
                        'attempt_uuid' => $row['offline_attempt_uuid'],
                        'exam_id' => (int) $row['exam_id'],
                        'student_id' => (int) $row['student_id'],
                        'details' => "Examination ID {$row['exam_id']} does not exist in Cloud or is not configured for offline/hybrid mode.",
                    ];
                    $skipped++;
                    continue;
                }

                $student = User::where('school_id', $license->school_id)
                    ->whereRaw('LOWER(role) = ?', ['student'])
                    ->find((int) $row['student_id']);

                if (!$student || !$this->studentMatchesExam($student, $exam)) {
                    $inconsistencies[] = [
                        'attempt_uuid' => $row['offline_attempt_uuid'],
                        'exam_id' => $exam->id,
                        'exam_title' => $exam->title,
                        'student_id' => (int) $row['student_id'],
                        'student_reg_no' => $student?->reg_no,
                        'details' => "Student was not found in this school or does not match the examination class.",
                    ];
                    $skipped++;
                    continue;
                }

                $attempt = CbtAttempt::firstOrNew([
                    'school_id' => $license->school_id,
                    'offline_attempt_uuid' => $row['offline_attempt_uuid'],
                ]);

                $isNew = !$attempt->exists;
                $attemptNumber = $attempt->attempt_number ?: (((int) CbtAttempt::where('exam_id', $exam->id)
                    ->where('student_id', $student->id)
                    ->max('attempt_number')) + 1);

                $objectiveTotalMarks = (float) $exam->questions()->where('question_type', '!=', 'theory')->sum('marks');
                $attempt->fill([
                    'exam_id' => $exam->id,
                    'student_id' => $student->id,
                    'school_id' => $license->school_id,
                    'offline_license_id' => $license->id,
                    'delivery_mode' => 'offline',
                    'attempt_number' => $attemptNumber,
                    'status' => 'submitted',
                    'started_at' => $row['started_at'] ?? now(),
                    'submitted_at' => $row['submitted_at'] ?? now(),
                    'synced_at' => now(),
                    'device_name' => $row['device_name'] ?? null,
                    'ip_address' => $row['ip_address'] ?? null,
                    'total_marks' => $objectiveTotalMarks > 0 ? $objectiveTotalMarks : (float) $exam->questions()->sum('marks'),
                    'metadata' => array_merge($attempt->metadata ?: [], [
                        'source' => 'offline_direct_sync',
                        'events_count' => (int) ($row['events_count'] ?? 0),
                    ]),
                ]);
                $attempt->save();

                $syncRes = $this->syncAttemptAnswers($attempt, $row['answers'] ?? [], $inconsistencies);

                $objectiveScore = (float) $attempt->answers()
                    ->whereHas('question', fn ($q) => $q->where('question_type', '!=', 'theory'))
                    ->sum('score');

                $attempt->update([
                    'score' => $objectiveScore,
                    'total_marks' => $objectiveTotalMarks > 0 ? $objectiveTotalMarks : (float) $exam->questions()->sum('marks'),
                ]);

                // ✅ Auto-save into student report card table (subject_results_v2)
                $this->saveToStudentReportCard($exam, $student, $objectiveScore);

                $syncedUuids[] = $attempt->offline_attempt_uuid;
                $isNew ? $created++ : $updated++;
            }

            return compact('created', 'updated', 'skipped');
        });

        CbtSyncLog::updateOrCreate(
            ['sync_reference' => $syncReference],
            [
                'school_id' => $license->school_id,
                'offline_license_id' => $license->id,
                'direction' => 'from_offline_server',
                'status' => 'successful',
                'records_count' => (int) ($summary['created'] + $summary['updated']),
                'summary' => $summary,
            ]
        );

        $license->update(['last_synced_at' => now()]);

        return response()->json([
            'message' => 'Offline CBT results synced directly to Cloud and recorded in report cards successfully.',
            'summary' => $summary,
            'synced_uuids' => $syncedUuids,
            'inconsistencies' => $inconsistencies,
        ]);
    }

    /**
     * Auto-save CBT OBJ score into student report card (subject_results_v2)
     */
    private function saveToStudentReportCard(CbtExam $exam, User $student, float $objectiveScore): void
    {
        $this->access->saveObjectiveScoreToReportCard($exam, $student, $objectiveScore);
    }

    private function legacySaveToStudentReportCard(CbtExam $exam, User $student, float $objectiveScore): void
    {
        try {
            $exam->loadMissing(['term', 'academicSession']);
            $classId = (int) ($exam->class_id ?: $student->level_id);
            $subjectId = (int) $exam->subject_id;
            if (!$subjectId || !$classId) {
                return;
            }

            $termName = $exam->term?->name;
            $sessionName = $exam->academicSession?->name;

            if (!$termName) {
                $termName = DB::table('terms')
                    ->where('school_id', $exam->school_id)
                    ->whereNull('archived_at')
                    ->where(function($q) {
                        $q->where('status', 'Active')->orWhere('status', 'active');
                    })
                    ->orderByRaw('COALESCE(sort_order, 999999) ASC')
                    ->orderBy('id')
                    ->value('name') ?: (
                        DB::table('terms')
                            ->where('school_id', $exam->school_id)
                            ->whereNull('archived_at')
                            ->orderBy('id')
                            ->value('name') ?: 'First Term'
                    );
            }

            if (!$sessionName) {
                $sessionName = DB::table('academic_sessions')
                    ->where('school_id', $exam->school_id)
                    ->whereNull('archived_at')
                    ->where('is_current', 1)
                    ->value('name') ?: (
                        DB::table('academic_sessions')
                            ->where('school_id', $exam->school_id)
                            ->whereNull('archived_at')
                            ->where(function($q) {
                                $q->where('status', 'Active')->orWhere('status', 'active');
                            })
                            ->orderByDesc('id')
                            ->value('name') ?: '2026/2027'
                    );
            }

            // Find or create result batch
            $batch = ResultBatch::where('school_id', $exam->school_id)
                ->where('class_id', $classId)
                ->where('term', $termName)
                ->where('session', $sessionName)
                ->first();

            if (!$batch) {
                $batch = ResultBatch::create([
                    'school_id' => $exam->school_id,
                    'class_id' => $classId,
                    'term' => $termName,
                    'session' => $sessionName,
                    'status' => 'draft',
                ]);
            }

            // Find or create student result header
            $studentResult = DB::table('student_results_v2')
                ->where('batch_id', $batch->id)
                ->where('user_id', $student->id)
                ->first();

            if (!$studentResult) {
                $studentResultId = DB::table('student_results_v2')->insertGetId([
                    'batch_id' => $batch->id,
                    'user_id' => $student->id,
                    'rollno' => $student->reg_no,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } else {
                $studentResultId = $studentResult->id;
            }

            // Find or create subject result row
            $existing = DB::table('subject_results_v2')
                ->where('student_result_id', $studentResultId)
                ->where('subject_id', $subjectId)
                ->first();

            $savedTheory = ($existing && property_exists($existing, 'theory') && $existing->theory !== null)
                ? (float) $existing->theory
                : null;

            $examScore = round($objectiveScore + (float) ($savedTheory ?? 0), 2);
            $caTotal = ($existing && property_exists($existing, 'ca_total') && $existing->ca_total !== null)
                ? (float) $existing->ca_total
                : 0.0;

            $hasCa = ($existing && $existing->ca_total !== null);
            $total = ($hasCa || $examScore !== null) ? round($caTotal + $examScore, 2) : null;

            // Grading scale resolution
            $sectionId = $student->section_id ?: ($student->level?->section_id ?? null);
            $gradingScale = $this->access->resolveGradingScale((int) $exam->school_id, $sectionId ? (int) $sectionId : null);
            $gradeRemark = $this->access->gradeForScore($total, $gradingScale);

            $payload = [
                'cbt_obj' => $objectiveScore,
                'exam' => $examScore,
                'total' => $total,
                'grade' => $gradeRemark['grade'] ?? null,
                'remark' => $gradeRemark['remark'] ?? null,
                'updated_at' => now(),
            ];

            if (!$existing) {
                $payload['student_result_id'] = $studentResultId;
                $payload['subject_id'] = $subjectId;
                $payload['created_at'] = now();
                DB::table('subject_results_v2')->insert($payload);
            } else {
                DB::table('subject_results_v2')->where('id', $existing->id)->update($payload);
            }
        } catch (\Throwable $e) {
            Log::warning("Failed to auto-save CBT OBJ to student report card: " . $e->getMessage());
        }
    }
}
