<?php

namespace Tests\Feature;

use App\Models\AcademicSession;
use App\Models\Department;
use App\Models\ResultBatch;
use App\Models\SchoolSetting;
use App\Models\Section;
use App\Models\StudentClass;
use App\Models\StudentResultV2;
use App\Models\Subject;
use App\Models\TeacherEnrollment;
use App\Models\Term;
use App\Models\User;
use App\Services\Results\ResultSubmissionMonitorService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ResultProgressAndMonitorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createMinimalSchema();
    }

    public function test_cbt_only_rows_do_not_count_as_completed_while_teacher_entries_do(): void
    {
        [$school, $admin, $teacher, $section, $class, $session, $term, $department, $subjects] = $this->seedAcademicFixture();

        $cbtOnlyStudent = $this->createSchoolUser($school, 'Student', [
            'level_id' => $class->id,
            'section_id' => $section->id,
            'department_id' => $department->id,
            'student_status' => 'active',
        ]);
        $teacherEnteredStudent = $this->createSchoolUser($school, 'Student', [
            'level_id' => $class->id,
            'section_id' => $section->id,
            'department_id' => $department->id,
            'student_status' => 'active',
        ]);

        $batch = ResultBatch::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'term' => $term->name,
            'session' => $session->name,
            'status' => 'draft',
            'created_by' => $teacher->id,
        ]);

        // CBT auto-sync only: cbt_obj + exam/total mirrored, ca_raw/ca_total/theory NULL
        $cbtSrId = DB::table('student_results_v2')->insertGetId([
            'batch_id' => $batch->id,
            'user_id' => $cbtOnlyStudent->id,
            'rollno' => $cbtOnlyStudent->reg_no,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('subject_results_v2')->insert([
            'student_result_id' => $cbtSrId,
            'subject_id' => $subjects[0]->id,
            'cbt_obj' => 18,
            'exam' => 18,
            'total' => 18,
            'grade' => 'F',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Teacher-entered row: CA + Theory alongside CBT objective score
        $teacherSrId = DB::table('student_results_v2')->insertGetId([
            'batch_id' => $batch->id,
            'user_id' => $teacherEnteredStudent->id,
            'rollno' => $teacherEnteredStudent->reg_no,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('subject_results_v2')->insert([
            'student_result_id' => $teacherSrId,
            'subject_id' => $subjects[0]->id,
            'ca_raw' => json_encode(['ca1' => 15, 'ca2' => 14]),
            'ca_total' => 29,
            'cbt_obj' => 20,
            'theory' => 25,
            'exam' => 45,
            'total' => 74,
            'grade' => 'B2',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($admin);

        // 1. AdminMonitoringController::overview
        $overview = $this->getJson('/api/admin/teacher-compliance/overview?session=' . urlencode($session->name) . '&term=' . urlencode($term->name))
            ->assertOk()
            ->json();
        $classRow = collect($overview['classes'])->firstWhere('class_id', $class->id);
        $this->assertSame(2, $classRow['total_students']);
        $this->assertSame(1, $classRow['entered_students']);
        $this->assertEquals(50.0, $classRow['completion_percentage']);

        // 2. AdminMonitoringController::batchPreview
        $preview = $this->getJson("/api/admin/teacher-compliance/batch/{$batch->id}/preview")
            ->assertOk()
            ->json();
        $this->assertSame(2, $preview['summary']['total_students']);
        $this->assertSame(1, $preview['summary']['completed_students']);
        $cbtPreviewRow = collect($preview['students'])->firstWhere('student_id', $cbtOnlyStudent->id);
        $teacherPreviewRow = collect($preview['students'])->firstWhere('student_id', $teacherEnteredStudent->id);
        $this->assertFalse($cbtPreviewRow['has_result']);
        $this->assertTrue($teacherPreviewRow['has_result']);

        // 3. AdminResultDeadlineController::index
        $deadlines = $this->getJson('/api/admin/result-batches?session=' . urlencode($session->name) . '&term=' . urlencode($term->name))
            ->assertOk()
            ->json('data');
        $dlBatch = collect($deadlines)->firstWhere('id', $batch->id);
        $this->assertSame(2, $dlBatch['review']['total_students']);
        $this->assertSame(1, $dlBatch['review']['completed_students']);

        // 4. ResultBatchController::students & reviewSummary
        $studentsList = $this->getJson("/api/result-batches/{$batch->id}/students")
            ->assertOk()
            ->json('data');
        $cbtItem = collect($studentsList)->firstWhere('id', $cbtOnlyStudent->id);
        $teacherItem = collect($studentsList)->firstWhere('id', $teacherEnteredStudent->id);
        $this->assertSame('pending', $cbtItem['status']);
        $this->assertSame('completed', $teacherItem['status']);

        $review = $this->getJson("/api/result-batches/{$batch->id}/review-summary")
            ->assertOk()
            ->json('review');
        $this->assertSame(2, $review['total_students']);
        $this->assertSame(1, $review['completed_students']);
        $this->assertSame(1, $review['missing_students_count']);
        $this->assertSame([$cbtOnlyStudent->id], array_column($review['missing_students'], 'id'));

        // 5. TeacherDashboardController::actionCenter
        Sanctum::actingAs($teacher);
        $actionCenter = $this->getJson('/api/teacher/action-center')
            ->assertOk()
            ->json();
        $pendingBatch = collect($actionCenter['results']['pending_batches'])->firstWhere('id', $batch->id);
        $this->assertSame(1, $pendingBatch['entered_count']);
        $this->assertSame(2, $pendingBatch['expected_count']);
    }

    public function test_submission_monitor_scopes_subjects_by_student_and_skips_not_offering_and_cbt_only(): void
    {
        [$school, , $teacher, $section, $class, $session, $term, $department, $subjects] = $this->seedAcademicFixture();

        // Extra other-section subject in the same department that should NOT be counted for this class
        $otherSection = Section::create(['name' => 'Other Section', 'school_id' => $school->id]);
        Subject::create([
            'name' => 'Further Mathematics',
            'school_id' => $school->id,
            'section_id' => $otherSection->id,
            'department_id' => $department->id,
        ]);

        // Duplicate same-name subject in same school/section
        Subject::create([
            'name' => 'Mathematics',
            'school_id' => $school->id,
            'section_id' => $section->id,
            'department_id' => $department->id,
        ]);

        // Student A offers 2 of 3 subjects (marks subject #3 as Not Offering via student_subject_overrides)
        $studentA = $this->createSchoolUser($school, 'Student', [
            'level_id' => $class->id,
            'section_id' => $section->id,
            'department_id' => $department->id,
            'student_status' => 'active',
        ]);

        DB::table('student_subject_overrides')->insert([
            'school_id' => $school->id,
            'student_id' => $studentA->id,
            'subject_id' => $subjects[2]->id,
            'academic_session_id' => $session->id,
            'term_id' => $term->id,
            'action' => 'exclude',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Student B has 2 teacher-entered subjects + 1 CBT-only subject (not complete!)
        $studentB = $this->createSchoolUser($school, 'Student', [
            'level_id' => $class->id,
            'section_id' => $section->id,
            'department_id' => $department->id,
            'student_status' => 'active',
        ]);

        $batch = ResultBatch::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'term' => $term->name,
            'session' => $session->name,
            'status' => 'draft',
            'created_by' => $teacher->id,
        ]);

        $srA = DB::table('student_results_v2')->insertGetId([
            'batch_id' => $batch->id,
            'user_id' => $studentA->id,
            'rollno' => $studentA->reg_no,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        foreach ([$subjects[0], $subjects[1]] as $subj) {
            DB::table('subject_results_v2')->insert([
                'student_result_id' => $srA,
                'subject_id' => $subj->id,
                'ca_raw' => json_encode(['ca1' => 15]),
                'ca_total' => 15,
                'exam' => 50,
                'total' => 65,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $srB = DB::table('student_results_v2')->insertGetId([
            'batch_id' => $batch->id,
            'user_id' => $studentB->id,
            'rollno' => $studentB->reg_no,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        foreach ([$subjects[0], $subjects[1]] as $subj) {
            DB::table('subject_results_v2')->insert([
                'student_result_id' => $srB,
                'subject_id' => $subj->id,
                'ca_raw' => json_encode(['ca1' => 15]),
                'ca_total' => 15,
                'exam' => 50,
                'total' => 65,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        // Subject #3 for studentB is CBT-only placeholder
        DB::table('subject_results_v2')->insert([
            'student_result_id' => $srB,
            'subject_id' => $subjects[2]->id,
            'cbt_obj' => 22,
            'exam' => 22,
            'total' => 22,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $monitor = app(ResultSubmissionMonitorService::class)->refreshBatch($batch->id);

        $this->assertSame(2, $monitor->expected_students_count);
        $this->assertSame(1, $monitor->completed_students_count);
        $this->assertSame(1, $monitor->pending_students_count);
        $this->assertSame('partial', $monitor->status);

        $breakdown = collect($monitor->meta_json['student_breakdown'] ?? []);
        $rowA = $breakdown->firstWhere('student_id', $studentA->id);
        $rowB = $breakdown->firstWhere('student_id', $studentB->id);

        $this->assertSame(2, $rowA['expected_subjects']);
        $this->assertSame(2, $rowA['filled_subjects']);
        $this->assertTrue($rowA['complete']);

        $this->assertSame(3, $rowB['expected_subjects']);
        $this->assertSame(2, $rowB['filled_subjects']);
        $this->assertFalse($rowB['complete']);
    }

    private function seedAcademicFixture(): array
    {
        $uuid = (string) Str::uuid();
        $school = SchoolSetting::create([
            'school_name' => 'Monitor School ' . $uuid,
            'address' => 'Test Address',
            'phone' => '08000000000',
        ]);

        $admin = $this->createSchoolUser($school, 'Admin');
        $school->forceFill(['user_id' => $admin->id])->save();

        DB::table('school_billing_temporary_accesses')->insert([
            'school_id' => $school->id,
            'scope' => 'all',
            'status' => 'active',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $section = Section::create(['name' => 'Senior Secondary', 'school_id' => $school->id]);
        $department = Department::create(['name' => 'Science', 'school_id' => $school->id]);
        $class = StudentClass::create([
            'name' => 'SS1',
            'school_id' => $school->id,
            'section_id' => $section->id,
        ]);

        $session = AcademicSession::create([
            'school_id' => $school->id,
            'name' => '2026/2027',
            'status' => 'Active',
            'is_current' => 1,
        ]);

        $term = Term::create([
            'school_id' => $school->id,
            'name' => 'First Term',
            'status' => 'Active',
        ]);

        $teacher = $this->createSchoolUser($school, 'class_teacher');
        TeacherEnrollment::create([
            'school_id' => $school->id,
            'user_id' => $teacher->id,
            'level_id' => $class->id,
            'enroll' => 1,
        ]);

        $subjects = [
            Subject::create(['name' => 'Mathematics', 'school_id' => $school->id, 'section_id' => $section->id, 'department_id' => $department->id]),
            Subject::create(['name' => 'English Language', 'school_id' => $school->id, 'section_id' => $section->id, 'department_id' => $department->id]),
            Subject::create(['name' => 'Economics', 'school_id' => $school->id, 'section_id' => $section->id, 'department_id' => $department->id]),
        ];

        return [$school, $admin, $teacher, $section, $class, $session, $term, $department, $subjects];
    }

    private function createSchoolUser(SchoolSetting $school, string $role, array $overrides = []): User
    {
        $uuid = (string) Str::uuid();
        $userData = array_merge([
            'firstname' => $role,
            'surname' => 'User',
            'email' => strtolower($role) . '_' . $uuid . '@example.test',
            'password' => Hash::make('password'),
            'phone' => '08000000001',
            'role' => $role,
            'status' => 1,
            'school_id' => $school->id,
            'reg_no' => strtoupper(substr($role, 0, 1)) . random_int(100000, 999999),
        ], $overrides);

        return User::create($userData);
    }

    private function createMinimalSchema(): void
    {
        Schema::create('school_settings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('school_name')->nullable();
            $t->string('address')->nullable();
            $t->string('phone')->nullable();
            $t->string('active_edition_tier')->nullable();
            $t->string('fee_access_policy')->nullable();
            $t->timestamps();
        });

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('firstname')->nullable();
            $t->string('surname')->nullable();
            $t->string('email')->nullable();
            $t->string('password')->nullable();
            $t->string('phone')->nullable();
            $t->string('phone_normalized')->nullable();
            $t->string('photo')->nullable();
            $t->string('role')->nullable();
            $t->integer('status')->default(1);
            $t->string('student_status')->default('active');
            $t->string('teacher_status')->nullable();
            $t->unsignedBigInteger('school_id')->nullable();
            $t->unsignedBigInteger('level_id')->nullable();
            $t->unsignedBigInteger('section_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('reg_no')->nullable();
            $t->timestamps();
        });

        Schema::create('sections', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('school_id');
            $t->string('name');
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
        });

        Schema::create('departments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('school_id');
            $t->string('name');
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
        });

        Schema::create('student_classes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('school_id');
            $t->string('name');
            $t->unsignedBigInteger('section_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
        });

        Schema::create('academic_sessions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('school_id');
            $t->string('name');
            $t->string('status')->nullable();
            $t->boolean('is_current')->default(0);
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
        });

        Schema::create('terms', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('school_id');
            $t->string('name');
            $t->string('status')->nullable();
            $t->integer('sort_order')->default(0);
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
        });

        Schema::create('subjects', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('school_id');
            $t->string('name');
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->unsignedBigInteger('section_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('class_id')->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
        });

        Schema::create('subject_offerings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('school_id');
            $t->unsignedBigInteger('subject_id');
            $t->unsignedBigInteger('level_id')->nullable();
            $t->unsignedBigInteger('section_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('academic_session_id')->nullable();
            $t->unsignedBigInteger('term_id')->nullable();
            $t->timestamps();
        });

        Schema::create('student_subject_overrides', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('school_id');
            $t->unsignedBigInteger('student_id');
            $t->unsignedBigInteger('subject_id');
            $t->unsignedBigInteger('academic_session_id')->nullable();
            $t->unsignedBigInteger('term_id')->nullable();
            $t->string('action');
            $t->timestamps();
        });

        Schema::create('teacher_enrollments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('school_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('level_id')->nullable();
            $t->integer('enroll')->default(1);
            $t->timestamps();
        });

        Schema::create('teacher_subjects', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('school_id')->nullable();
            $t->unsignedBigInteger('teacher_id');
            $t->unsignedBigInteger('subject_id');
            $t->unsignedBigInteger('class_id')->nullable();
            $t->timestamps();
        });

        Schema::create('result_batches', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('school_id');
            $t->unsignedBigInteger('class_id');
            $t->string('term');
            $t->string('session');
            $t->string('status')->default('draft');
            $t->date('submission_deadline')->nullable();
            $t->text('review_note')->nullable();
            $t->timestamp('computed_at')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->unsignedBigInteger('published_by')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });

        Schema::create('student_results_v2', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('batch_id');
            $t->unsignedBigInteger('user_id');
            $t->string('rollno')->nullable();
            $t->string('department')->nullable();
            $t->unsignedBigInteger('section_id')->nullable();
            $t->string('position')->nullable();
            $t->string('total_score')->nullable();
            $t->string('total_average')->nullable();
            $t->string('total_grade')->nullable();
            $t->text('meta_json')->nullable();
            $t->timestamp('computed_at')->nullable();
            $t->timestamps();
        });

        Schema::create('subject_results_v2', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('student_result_id');
            $t->unsignedBigInteger('subject_id');
            $t->text('ca_raw')->nullable();
            $t->decimal('ca_total', 8, 2)->nullable();
            $t->decimal('cbt_obj', 8, 2)->nullable();
            $t->decimal('theory', 8, 2)->nullable();
            $t->string('exam')->nullable();
            $t->string('total')->nullable();
            $t->string('grade')->nullable();
            $t->timestamps();
        });

        Schema::create('averages', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('school_id');
            $t->unsignedBigInteger('class_id');
            $t->unsignedBigInteger('user_id');
            $t->string('term')->nullable();
            $t->string('session')->nullable();
            $t->string('total_average')->nullable();
            $t->string('position')->nullable();
            $t->timestamps();
        });

        Schema::create('academic_alerts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('school_id');
            $t->unsignedBigInteger('batch_id')->nullable();
            $t->unsignedBigInteger('class_id')->nullable();
            $t->string('severity')->default('medium');
            $t->string('status')->default('open');
            $t->string('title')->nullable();
            $t->text('message')->nullable();
            $t->timestamps();
        });

        Schema::create('result_submission_monitors', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('school_id');
            $t->unsignedBigInteger('batch_id')->unique();
            $t->unsignedBigInteger('class_id');
            $t->unsignedBigInteger('teacher_id')->nullable();
            $t->string('term')->nullable();
            $t->string('session')->nullable();
            $t->integer('expected_students_count')->default(0);
            $t->integer('completed_students_count')->default(0);
            $t->integer('pending_students_count')->default(0);
            $t->integer('expected_subject_rows_count')->default(0);
            $t->integer('completed_subject_rows_count')->default(0);
            $t->date('submission_deadline')->nullable();
            $t->string('status')->default('pending');
            $t->timestamp('last_scanned_at')->nullable();
            $t->text('meta_json')->nullable();
            $t->timestamps();
        });

        Schema::create('student_billing_entitlements', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('school_id');
            $t->unsignedBigInteger('student_id');
            $t->unsignedBigInteger('session_id')->nullable();
            $t->unsignedBigInteger('term_id')->nullable();
            $t->string('status')->default('paid');
            $t->timestamps();
        });

        Schema::create('billing_policies', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('school_id')->nullable();
            $t->boolean('block_results_when_unpaid')->default(false);
            $t->timestamps();
        });

        Schema::create('school_billing_temporary_accesses', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('school_id');
            $t->string('scope')->default('all');
            $t->string('status')->default('active');
            $t->timestamp('starts_at')->nullable();
            $t->timestamp('ends_at')->nullable();
            $t->timestamps();
        });

        Schema::create('cbt_exams', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('school_id');
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->unsignedBigInteger('class_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('teacher_id')->nullable();
            $t->timestamps();
        });

        Schema::create('cbt_questions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('exam_id');
            $t->timestamps();
        });

        Schema::create('teacher_attendances', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('school_id')->nullable();
            $t->unsignedBigInteger('student_id')->nullable();
            $t->unsignedBigInteger('class_id')->nullable();
            $t->date('date')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });

        Schema::create('attendances', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('school_id')->nullable();
            $t->unsignedBigInteger('student_id')->nullable();
            $t->unsignedBigInteger('class_id')->nullable();
            $t->date('date')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });
    }
}
