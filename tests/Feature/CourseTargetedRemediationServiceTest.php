<?php

use App\Enums\CourseAssignmentStatus;
use App\Enums\CourseTargetedRemediationStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseModule;
use App\Models\CourseTargetedRemediation;
use App\Models\CourseVersion;
use App\Models\LearningItem;
use App\Models\Package;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\QuizPlacement;
use App\Models\QuizQuestion;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CourseAssignmentService;
use App\Services\CourseQuizAttemptGrantService;
use App\Services\CourseQuizRuntimeService;
use App\Services\CourseTargetedRemediationService;
use App\Services\LearnerEvidenceReadModel;
use App\Services\Reporting\Course\CourseReportRange;
use App\Services\Reporting\Course\NeedsAttentionReportReadModel;
use App\Services\Reporting\Course\RemediationPerformanceReadModel;
use App\Services\Reporting\Course\SecureCsvExporter;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

function targetedRemediationFixture(): array
{
    $tenant = Tenant::factory()->create();
    $platform = User::factory()->superAdmin()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::User]);
    $package = Package::create([
        'name' => 'Remediation Package', 'slug' => 'remediation-'.uniqid(), 'price_monthly' => 100,
        'max_users' => 100, 'features' => ['training'], 'includes_all_modules' => false,
        'is_active' => true, 'is_free' => false,
    ]);
    Subscription::create([
        'tenant_id' => $tenant->id, 'package_id' => $package->id, 'kind' => 'standard',
        'status' => 'active', 'started_at' => now()->subMinute(), 'ends_at' => now()->addDay(),
    ]);

    $sourceCourse = Course::forceCreate(['code' => 'source-remediation-'.uniqid(), 'created_by' => $platform->id]);
    $sourceVersion = CourseVersion::forceCreate([
        'course_id' => $sourceCourse->id, 'version_number' => 1, 'state' => 'draft',
        'title' => 'Course Sumber', 'learning_objectives' => [], 'created_by' => $platform->id,
    ]);
    $module = CourseModule::forceCreate(['course_version_id' => $sourceVersion->id, 'title' => 'Evaluasi', 'position' => 1]);
    [$item, $quiz, $secondaryItem, $secondaryQuiz] = DB::transaction(function () use ($module, $sourceVersion): array {
        $item = LearningItem::forceCreate([
            'course_module_id' => $module->id, 'type' => 'quiz', 'title' => 'Quiz Wajib',
            'position' => 1, 'is_required' => true,
        ]);
        $quiz = Quiz::forceCreate([
            'training_module_id' => null, 'course_version_id' => $sourceVersion->id, 'purpose' => null, 'title' => 'Quiz Wajib',
            'passing_score' => 100, 'duration_minutes' => 10, 'is_active' => true,
        ]);
        QuizPlacement::forceCreate([
            'learning_item_id' => $item->id, 'quiz_id' => $quiz->id,
            'purpose' => 'knowledge_check', 'base_attempt_limit' => 1,
        ]);
        QuizQuestion::forceCreate([
            'quiz_id' => $quiz->id, 'position' => 1, 'question' => 'Pilih tindakan aman.',
            'options' => ['Verifikasi', 'Klik langsung'], 'correct_index' => 0,
            'explanation' => 'Verifikasi lebih aman.',
        ]);
        $secondaryItem = LearningItem::forceCreate([
            'course_module_id' => $module->id, 'type' => 'quiz', 'title' => 'Quiz Wajib Lanjutan',
            'position' => 2, 'is_required' => true,
        ]);
        $secondaryQuiz = Quiz::forceCreate([
            'training_module_id' => null, 'course_version_id' => $sourceVersion->id, 'purpose' => null, 'title' => 'Quiz Wajib Lanjutan',
            'passing_score' => 100, 'duration_minutes' => 10, 'is_active' => true,
        ]);
        QuizPlacement::forceCreate([
            'learning_item_id' => $secondaryItem->id, 'quiz_id' => $secondaryQuiz->id,
            'purpose' => 'knowledge_check', 'base_attempt_limit' => 2,
        ]);
        QuizQuestion::forceCreate([
            'quiz_id' => $secondaryQuiz->id, 'position' => 1, 'question' => 'Pilih tindakan lanjutan.',
            'options' => ['Laporkan', 'Abaikan'], 'correct_index' => 0,
            'explanation' => 'Pelaporan mempercepat respons.',
        ]);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');

        return [$item, $quiz, $secondaryItem, $secondaryQuiz];
    });
    $sourceVersion->forceFill(['state' => 'published', 'published_by' => $platform->id, 'published_at' => now()])->save();
    $sourceCourse->forceFill(['current_published_version_id' => $sourceVersion->id])->save();

    $targetCourse = Course::forceCreate(['code' => 'target-remediation-'.uniqid(), 'created_by' => $platform->id]);
    $targetVersion = CourseVersion::forceCreate([
        'course_id' => $targetCourse->id, 'version_number' => 1, 'state' => 'published',
        'title' => 'Course Target', 'learning_objectives' => [], 'created_by' => $platform->id,
        'published_by' => $platform->id, 'published_at' => now(),
    ]);
    $targetCourse->forceFill(['current_published_version_id' => $targetVersion->id])->save();
    $package->courses()->attach([
        $sourceCourse->id => ['created_by' => $platform->id, 'created_at' => now()],
        $targetCourse->id => ['created_by' => $platform->id, 'created_at' => now()],
    ]);

    $sourceAssignment = app(CourseAssignmentService::class)->create($admin, $learner->id, $sourceCourse->id);
    $payload = app(CourseQuizRuntimeService::class)->start($learner, $sourceAssignment, $item->id);
    $question = $payload['questions'][0];
    $wrongIndex = array_search('Klik langsung', $question['options'], true);
    app(CourseQuizRuntimeService::class)->submit(
        $learner, $sourceAssignment, $item->id,
        $sourceAssignment->quizAttempts()->firstOrFail(),
        [$question['id'] => $wrongIndex],
    );

    return compact(
        'tenant', 'platform', 'admin', 'learner', 'package', 'sourceCourse', 'sourceVersion',
        'item', 'quiz', 'secondaryItem', 'secondaryQuiz', 'targetCourse', 'targetVersion', 'sourceAssignment',
    );
}

test('learner history presents targeted assignments as safe Additional Learning evidence', function () {
    $fixture = targetedRemediationFixture();
    app(CourseTargetedRemediationService::class)->assign(
        $fixture['admin'],
        $fixture['sourceAssignment'],
        $fixture['item']->id,
        $fixture['targetCourse']->id,
        'Diagnosis internal yang tidak boleh terlihat learner.',
    );

    $history = app(LearnerEvidenceReadModel::class)->history($fixture['learner'])['history'];
    $additional = collect($history['data'])->firstWhere('course_title', 'Course Target');
    $source = collect($history['data'])->firstWhere('course_title', 'Course Sumber');

    expect($additional)->toMatchArray([
        'kind_label' => 'Additional Learning',
        'status_label' => 'Ditugaskan',
        'certificate_url' => null,
    ])->and($source)->toMatchArray([
        'kind_label' => 'Course',
        'status_label' => 'Perlu perhatian',
    ])->and(json_encode($history, JSON_THROW_ON_ERROR))
        ->not->toContain('Diagnosis internal')
        ->not->toContain('remediation');

    collect($history['data'])->each(fn (array $row) => expect($row)->not->toHaveKeys([
        'reason',
        'source_quiz_attempt_id',
        'source_course_assignment_id',
        'target_course_assignment_id',
    ]));
});

test('remediation reporting uses issued cohorts lifecycle cutoff exact pins and hides reasons', function () {
    $fixture = targetedRemediationFixture();
    $service = app(CourseTargetedRemediationService::class);
    $cancelled = $service->assign(
        $fixture['admin'],
        $fixture['sourceAssignment'],
        $fixture['item']->id,
        $fixture['targetCourse']->id,
        'Alasan internal pertama yang tidak boleh dilaporkan.',
    );
    $service->cancel($fixture['admin'], $cancelled, 'Diganti dengan assignment baru.');
    $active = $service->assign(
        $fixture['admin'],
        $fixture['sourceAssignment']->fresh(),
        $fixture['item']->id,
        $fixture['targetCourse']->id,
        'Alasan internal kedua yang tidak boleh dilaporkan.',
    );

    $serverNow = CarbonImmutable::parse(DB::connection()->scalar('SELECT CURRENT_TIMESTAMP'));
    $range = new CourseReportRange(
        $serverNow->subDay(),
        $serverNow->addDay(),
        $serverNow->addDays(2),
        $serverNow->addDays(2),
    );
    $before = app(RemediationPerformanceReadModel::class)->forTenant($fixture['tenant']->id, $range);

    expect($before['summary'])->toBe([
        'issued' => 2,
        'active' => 1,
        'completed' => 0,
        'cancelled' => 1,
        'completion' => ['numerator' => 0, 'denominator' => 1, 'percentage' => 0.0],
    ])->and($before['source_distribution'][0])->toMatchArray([
        'course_id' => $fixture['sourceCourse']->id,
        'course_version_id' => $fixture['sourceVersion']->id,
        'count' => 2,
    ])->and($before['target_distribution'][0])->toMatchArray([
        'course_id' => $fixture['targetCourse']->id,
        'course_version_id' => $fixture['targetVersion']->id,
        'count' => 2,
    ])->and($before['detail']['data'][0])->not->toHaveKeys(['reason', 'cancellation_reason'])
        ->and($before['detail']['data'][0]['target']['assignment_status'])->toBe('assigned');

    DB::connection()->table('course_assignments')->where('id', $active->target_course_assignment_id)->update([
        'status' => 'in_progress',
        'started_at' => $serverNow,
        'updated_at' => $serverNow,
    ]);
    DB::connection()->table('course_assignments')->where('id', $active->target_course_assignment_id)->update([
        'status' => 'completed',
        'completed_at' => $serverNow->addMinute(),
        'updated_at' => $serverNow->addMinute(),
    ]);
    $service->reconcileLinkedCourseAssignment($active->target_course_assignment_id, $fixture['admin']);
    $after = app(RemediationPerformanceReadModel::class)->forTenant($fixture['tenant']->id, $range, 'completed');

    expect($after['summary']['active'])->toBe(0)
        ->and($after['summary']['completed'])->toBe(1)
        ->and($after['summary']['cancelled'])->toBe(1)
        ->and($after['summary']['completion'])->toBe(['numerator' => 1, 'denominator' => 1, 'percentage' => 100.0])
        ->and($after['detail']['data'])->toHaveCount(1)
        ->and($after['detail']['data'][0]['status'])->toBe('completed')
        ->and($after['definitions']['admin_reason_exposed'])->toBeFalse();
});

test('Needs Attention reporting uses the matching audit event current state grants and remediation provenance', function () {
    $fixture = targetedRemediationFixture();
    $unitId = DB::table('organizational_units')->insertGetId([
        'tenant_id' => $fixture['tenant']->id,
        'code' => 'security-operations',
        'name' => 'Operasi Keamanan',
        'is_active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('organizational_unit_memberships')->insert([
        'tenant_id' => $fixture['tenant']->id,
        'organizational_unit_id' => $unitId,
        'user_id' => $fixture['learner']->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    app(CourseQuizAttemptGrantService::class)->grant(
        $fixture['admin'],
        $fixture['sourceAssignment']->fresh(),
        $fixture['item']->id,
        'Tambahan percobaan untuk bukti F3.',
    );
    $payload = app(CourseQuizRuntimeService::class)->start(
        $fixture['learner'],
        $fixture['sourceAssignment']->fresh(),
        $fixture['item']->id,
    );
    $question = $payload['questions'][0];
    $wrongIndex = array_search('Klik langsung', $question['options'], true);
    app(CourseQuizRuntimeService::class)->submit(
        $fixture['learner'],
        $fixture['sourceAssignment']->fresh(),
        $fixture['item']->id,
        QuizAttempt::query()->where('course_assignment_id', $fixture['sourceAssignment']->id)->latest('id')->firstOrFail(),
        [$question['id'] => $wrongIndex],
    );
    app(CourseTargetedRemediationService::class)->assign(
        $fixture['admin'],
        $fixture['sourceAssignment']->fresh(),
        $fixture['item']->id,
        $fixture['targetCourse']->id,
        'Reason internal yang tidak boleh masuk report.',
    );
    $event = AuditLog::query()
        ->where('action', 'course.quiz_needs_attention')
        ->where('subject_id', (string) $fixture['sourceAssignment']->id)
        ->latest('id')
        ->firstOrFail();

    $report = app(NeedsAttentionReportReadModel::class)->forTenant(
        $fixture['tenant']->id,
        $fixture['sourceCourse']->id,
        $unitId,
        'active',
    );
    $row = $report['queue']['data'][0];

    expect($report['queue']['total'])->toBe(1)
        ->and($report['filter_options'])->toMatchArray([
            'courses' => [['id' => $fixture['sourceCourse']->id, 'title' => 'Course Sumber']],
            'units' => [['id' => $unitId, 'name' => 'Operasi Keamanan']],
        ])
        ->and($row)->toMatchArray([
            'learner' => $fixture['learner']->name,
            'course' => 'Course Sumber',
            'version_number' => 1,
            'quiz' => 'Quiz Wajib',
            'attempts' => ['used' => 2, 'limit' => 2],
            'extra_attempt' => ['granted' => true, 'label' => 'Tambahan percobaan diberikan'],
            'remediation' => ['state' => 'active', 'label' => 'Aktif'],
            'current_unit' => 'Operasi Keamanan',
        ])->and(CarbonImmutable::parse($row['needs_attention_at'])->equalTo($event->created_at))->toBeTrue()
        ->and($row)->not->toHaveKeys(['answers', 'correct_answers', 'reason', 'resolution_code'])
        ->and($report['definitions']['date_range_applied'])->toBeFalse()
        ->and($report['definitions']['raw_answers_exposed'])->toBeFalse();

    $exporter = app(SecureCsvExporter::class);
    expect($exporter->neutralizeCell('=1+1'))->toBe("'=1+1")
        ->and($exporter->neutralizeCell('+SUM(A1:A2)'))->toBe("'+SUM(A1:A2)")
        ->and($exporter->neutralizeCell('-10+20'))->toBe("'-10+20")
        ->and($exporter->neutralizeCell('@cmd'))->toBe("'@cmd")
        ->and($exporter->neutralizeCell('  =1+1'))->toBe("'  =1+1")
        ->and($exporter->neutralizeCell("\t=1+1"))->toBe("'\t=1+1")
        ->and($exporter->neutralizeCell("\n+SUM(A1:A2)"))->toBe("'\n+SUM(A1:A2)");

    $filters = [
        'from' => null, 'to' => null, 'course' => $fixture['sourceCourse']->id,
        'status' => null, 'view' => 'needs_attention', 'program' => null,
        'program_status' => null, 'organization_mode' => 'historical', 'unit' => $unitId,
        'topic' => null, 'path' => null, 'remediation_status' => null,
        'attention_remediation_state' => 'active',
    ];
    $bounded = new SecureCsvExporter(app(NeedsAttentionReportReadModel::class), 0);
    expect(fn () => $bounded->export($fixture['tenant']->id, 'needs_attention', $filters))
        ->toThrow(ValidationException::class, 'Persempit filter');

    $fixture['package']->forceFill(['features' => ['training', 'reports_export']])->save();
    $fixture['learner']->forceFill(['name' => '  =1+1'])->save();
    $export = $exporter->export($fixture['tenant']->id, 'needs_attention', $filters);

    expect($export['filename'])->toMatch('/course-needs-attention-\d{4}-\d{2}-\d{2}\.csv/')
        ->and(str_starts_with($export['content'], "\xEF\xBB\xBF"))->toBeTrue()
        ->and($export['content'])->toContain("'  =1+1")
        ->and($export['content'])->toContain('Tambahan percobaan diberikan')
        ->and($export['content'])->not->toContain('Reason internal')
        ->and($export['row_count'])->toBe(1)
        ->and($export['normalized_filters'])->toBe([
            'course' => $fixture['sourceCourse']->id,
            'unit' => $unitId,
            'remediation_state' => 'active',
        ]);

    app(CourseQuizAttemptGrantService::class)->grant(
        $fixture['admin'],
        $fixture['sourceAssignment']->fresh(),
        $fixture['item']->id,
        'Memulihkan current state setelah event historis.',
    );
    $recovered = app(NeedsAttentionReportReadModel::class)->forTenant($fixture['tenant']->id);

    expect($recovered['queue']['total'])->toBe(0);
});

function addExhaustedRemediationSource(array $fixture, string $suffix): array
{
    $course = Course::forceCreate(['code' => 'source-'.strtolower($suffix).'-'.uniqid(), 'created_by' => $fixture['platform']->id]);
    $version = CourseVersion::forceCreate(['course_id' => $course->id, 'version_number' => 1, 'state' => 'draft', 'title' => 'Course Sumber '.$suffix, 'learning_objectives' => [], 'created_by' => $fixture['platform']->id]);
    $module = CourseModule::forceCreate(['course_version_id' => $version->id, 'title' => 'Evaluasi '.$suffix, 'position' => 1]);
    [$item] = DB::transaction(function () use ($module, $version, $suffix): array {
        $item = LearningItem::forceCreate(['course_module_id' => $module->id, 'type' => 'quiz', 'title' => 'Quiz Wajib '.$suffix, 'position' => 1, 'is_required' => true]);
        $quiz = Quiz::forceCreate(['training_module_id' => null, 'course_version_id' => $version->id, 'purpose' => null, 'title' => 'Quiz Wajib '.$suffix, 'passing_score' => 100, 'duration_minutes' => 10, 'is_active' => true]);
        QuizPlacement::forceCreate(['learning_item_id' => $item->id, 'quiz_id' => $quiz->id, 'purpose' => 'knowledge_check', 'base_attempt_limit' => 1]);
        QuizQuestion::forceCreate(['quiz_id' => $quiz->id, 'position' => 1, 'question' => 'Pilih tindakan aman.', 'options' => ['Verifikasi', 'Klik langsung'], 'correct_index' => 0, 'explanation' => 'Verifikasi lebih aman.']);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');

        return [$item];
    });
    $version->forceFill(['state' => 'published', 'published_by' => $fixture['platform']->id, 'published_at' => now()])->save();
    $course->forceFill(['current_published_version_id' => $version->id])->save();
    $fixture['package']->courses()->attach($course->id, ['created_by' => $fixture['platform']->id, 'created_at' => now()]);
    $assignment = app(CourseAssignmentService::class)->create($fixture['admin'], $fixture['learner']->id, $course->id);
    $payload = app(CourseQuizRuntimeService::class)->start($fixture['learner'], $assignment, $item->id);
    $question = $payload['questions'][0];
    app(CourseQuizRuntimeService::class)->submit($fixture['learner'], $assignment, $item->id, $assignment->quizAttempts()->firstOrFail(), [$question['id'] => array_search('Klik langsung', $question['options'], true)]);

    return compact('course', 'version', 'item', 'assignment');
}

test('Tenant Admin creates one deterministic targeted remediation with a fresh canonical target assignment', function () {
    $fixture = targetedRemediationFixture();
    $service = app(CourseTargetedRemediationService::class);
    $review = $service->review($fixture['admin'], $fixture['sourceAssignment'], $fixture['item']->id, $fixture['targetCourse']->id);
    $remediation = $service->assign($fixture['admin'], $fixture['sourceAssignment'], $fixture['item']->id, $fixture['targetCourse']->id, 'Penguatan aman setelah Quiz wajib habis.');

    expect($review['completion_policy'])->toBe('require_fresh_completion')
        ->and($review['target']['resolution'])->toBe('create')
        ->and($remediation->status)->toBe(CourseTargetedRemediationStatus::Active)
        ->and($remediation->source_quiz_attempt_id)->toBe($fixture['sourceAssignment']->quizAttempts()->value('id'))
        ->and($remediation->target_course_version_id)->toBe($fixture['targetVersion']->id)
        ->and($remediation->targetAssignment->status)->toBe(CourseAssignmentStatus::Assigned)
        ->and(AuditLog::where('action', 'course.targeted_remediation.created')->count())->toBe(1);
});

test('remediation source requires the selected required Quiz budget itself to be exhausted', function () {
    $fixture = targetedRemediationFixture();
    QuizAttempt::forceCreate([
        'quiz_id' => $fixture['secondaryQuiz']->id,
        'user_id' => $fixture['learner']->id,
        'tenant_id' => $fixture['tenant']->id,
        'course_assignment_id' => $fixture['sourceAssignment']->id,
        'learning_item_id' => $fixture['secondaryItem']->id,
        'attempt_number' => 1,
        'status' => 'submitted',
        'started_at' => now(),
        'submitted_at' => now()->addSecond(),
        'score' => 0,
        'passed' => false,
        'answers' => [],
        'question_order' => [],
        'option_orders' => [],
    ]);

    expect(fn () => app(CourseTargetedRemediationService::class)->assign(
        $fixture['admin'],
        $fixture['sourceAssignment']->fresh(),
        $fixture['secondaryItem']->id,
        $fixture['targetCourse']->id,
        'Tidak boleh memakai Quiz yang belum habis.',
    ))->toThrow(ValidationException::class);

});

test('creation is idempotent and completed history blocks duplicate non-cancelled remediation', function () {
    $fixture = targetedRemediationFixture();
    $service = app(CourseTargetedRemediationService::class);
    $first = $service->assign($fixture['admin'], $fixture['sourceAssignment'], $fixture['item']->id, $fixture['targetCourse']->id, 'Penguatan pertama.');
    $again = $service->assign($fixture['admin'], $fixture['sourceAssignment']->fresh(), $fixture['item']->id, $fixture['targetCourse']->id, 'Permintaan ulang.');
    $first->targetAssignment->forceFill(['status' => CourseAssignmentStatus::InProgress, 'started_at' => now()])->save();
    $first->targetAssignment->forceFill(['status' => CourseAssignmentStatus::Completed, 'completed_at' => now()])->save();
    $service->reconcileLinkedCourseAssignment($first->target_course_assignment_id, $fixture['admin']);
    $afterCompletion = $service->assign($fixture['admin'], $fixture['sourceAssignment']->fresh(), $fixture['item']->id, $fixture['targetCourse']->id, 'Permintaan setelah selesai.');

    expect($again->id)->toBe($first->id)
        ->and($afterCompletion->id)->toBe($first->id)
        ->and($afterCompletion->status)->toBe(CourseTargetedRemediationStatus::Completed)
        ->and(CourseTargetedRemediation::count())->toBe(1)
        ->and(AuditLog::where('action', 'course.targeted_remediation.created')->count())->toBe(1)
        ->and(AuditLog::where('action', 'course.targeted_remediation.completed')->count())->toBe(1);
});

test('cancellation preserves assignments and allows replacement while source evidence remains valid', function () {
    $fixture = targetedRemediationFixture();
    $service = app(CourseTargetedRemediationService::class);
    $first = $service->assign($fixture['admin'], $fixture['sourceAssignment'], $fixture['item']->id, $fixture['targetCourse']->id, 'Penguatan pertama.');
    $targetId = $first->target_course_assignment_id;
    $cancelled = $service->cancel($fixture['admin'], $first, 'Strategi pembelajaran diganti.');
    $replacement = $service->assign($fixture['admin'], $fixture['sourceAssignment']->fresh(), $fixture['item']->id, $fixture['targetCourse']->id, 'Penguatan pengganti.');

    expect($cancelled->status)->toBe(CourseTargetedRemediationStatus::Cancelled)
        ->and($cancelled->target_course_assignment_id)->toBe($targetId)
        ->and(CourseAssignment::findOrFail($targetId)->status)->toBe(CourseAssignmentStatus::Assigned)
        ->and($replacement->id)->not->toBe($first->id)
        ->and($replacement->target_course_assignment_id)->toBe($targetId);
});

test('wrong role foreign tenant invalid source and multi-hop source are rejected', function () {
    $fixture = targetedRemediationFixture();
    $service = app(CourseTargetedRemediationService::class);
    expect(fn () => $service->assign($fixture['learner'], $fixture['sourceAssignment'], $fixture['item']->id, $fixture['targetCourse']->id, 'Tidak boleh.'))->toThrow(HttpException::class);

    $foreign = targetedRemediationFixture();
    expect(fn () => $service->assign($fixture['admin'], $foreign['sourceAssignment'], $foreign['item']->id, $foreign['targetCourse']->id, 'Lintas tenant.'))->toThrow(ModelNotFoundException::class);

    $remediation = $service->assign($fixture['admin'], $fixture['sourceAssignment'], $fixture['item']->id, $fixture['targetCourse']->id, 'Penguatan.');
    $remediation->targetAssignment->forceFill(['status' => CourseAssignmentStatus::InProgress, 'started_at' => now()])->save();
    $remediation->targetAssignment->forceFill(['status' => CourseAssignmentStatus::NeedsAttention])->save();
    expect(fn () => $service->review($fixture['admin'], $remediation->targetAssignment->fresh(), $fixture['item']->id, $fixture['sourceCourse']->id))->toThrow(ValidationException::class);
});

test('database protects immutable provenance terminal lifecycle and deletion', function () {
    $fixture = targetedRemediationFixture();
    $service = app(CourseTargetedRemediationService::class);
    $remediation = $service->assign($fixture['admin'], $fixture['sourceAssignment'], $fixture['item']->id, $fixture['targetCourse']->id, 'Penguatan.');

    expect(fn () => DB::transaction(fn () => $remediation->newQuery()->whereKey($remediation->id)->update(['reason' => 'Diubah.'])))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => $remediation->newQuery()->whereKey($remediation->id)->update(['status' => 'completed', 'completed_at' => now()])))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => $remediation->newQuery()->whereKey($remediation->id)->delete()))->toThrow(QueryException::class);
});

test('target collision matrix preserves canonical require-fresh completion semantics', function (string $scenario, string $expected) {
    $fixture = targetedRemediationFixture();
    $target = $fixture['targetCourse'];
    $version = $fixture['targetVersion'];
    $existing = null;

    if ($scenario === 'open exact') {
        $existing = app(CourseAssignmentService::class)->create($fixture['admin'], $fixture['learner']->id, $target->id);
    } elseif ($scenario === 'open different') {
        $different = CourseVersion::forceCreate(['course_id' => $target->id, 'version_number' => 2, 'state' => 'published', 'title' => 'Versi berbeda', 'learning_objectives' => [], 'created_by' => $fixture['platform']->id, 'published_by' => $fixture['platform']->id, 'published_at' => now()]);
        $existing = CourseAssignment::forceCreate(['tenant_id' => $fixture['tenant']->id, 'learner_id' => $fixture['learner']->id, 'course_id' => $target->id, 'course_version_id' => $different->id, 'assigned_by' => $fixture['admin']->id, 'status' => 'assigned', 'assigned_at' => now()]);
    } elseif (in_array($scenario, ['completed exact', 'multiple completed'], true)) {
        $existing = CourseAssignment::forceCreate(['tenant_id' => $fixture['tenant']->id, 'learner_id' => $fixture['learner']->id, 'course_id' => $target->id, 'course_version_id' => $version->id, 'assigned_by' => $fixture['admin']->id, 'status' => 'completed', 'assigned_at' => now()->subDays(2), 'started_at' => now()->subDays(2), 'completed_at' => now()->subDay()]);
        if ($scenario === 'multiple completed') {
            CourseAssignment::forceCreate(['tenant_id' => $fixture['tenant']->id, 'learner_id' => $fixture['learner']->id, 'course_id' => $target->id, 'course_version_id' => $version->id, 'assigned_by' => $fixture['admin']->id, 'status' => 'completed', 'assigned_at' => now()->subDays(3), 'started_at' => now()->subDays(3), 'completed_at' => now()->subDays(2)]);
        }
    } elseif ($scenario === 'completed older') {
        $older = CourseVersion::forceCreate(['course_id' => $target->id, 'version_number' => 2, 'state' => 'published', 'title' => 'Riwayat versi lain', 'learning_objectives' => [], 'created_by' => $fixture['platform']->id, 'published_by' => $fixture['platform']->id, 'published_at' => now()->subDay()]);
        $existing = CourseAssignment::forceCreate(['tenant_id' => $fixture['tenant']->id, 'learner_id' => $fixture['learner']->id, 'course_id' => $target->id, 'course_version_id' => $older->id, 'assigned_by' => $fixture['admin']->id, 'status' => 'completed', 'assigned_at' => now()->subDays(2), 'started_at' => now()->subDays(2), 'completed_at' => now()->subDay()]);
    } elseif ($scenario === 'cancelled only') {
        $existing = CourseAssignment::forceCreate(['tenant_id' => $fixture['tenant']->id, 'learner_id' => $fixture['learner']->id, 'course_id' => $target->id, 'course_version_id' => $version->id, 'assigned_by' => $fixture['admin']->id, 'status' => 'cancelled', 'assigned_at' => now()->subDay(), 'cancelled_at' => now(), 'cancelled_by' => $fixture['admin']->id, 'cancellation_reason' => 'Riwayat dibatalkan.']);
    }

    $before = CourseAssignment::count();
    if ($expected === 'blocked') {
        expect(fn () => app(CourseTargetedRemediationService::class)->assign($fixture['admin'], $fixture['sourceAssignment'], $fixture['item']->id, $target->id, 'Penguatan.'))->toThrow(ValidationException::class)
            ->and(CourseTargetedRemediation::count())->toBe(0);

        return;
    }
    $remediation = app(CourseTargetedRemediationService::class)->assign($fixture['admin'], $fixture['sourceAssignment'], $fixture['item']->id, $target->id, 'Penguatan.');
    expect(CourseAssignment::count() - $before)->toBe($expected === 'created' ? 1 : 0)
        ->and($remediation->target_course_version_id)->toBe($version->id)
        ->and($remediation->target_course_assignment_id)->toBe($expected === 'reused' ? $existing->id : CourseAssignment::latest('id')->value('id'));
})->with([
    'no target assignment' => ['none', 'created'],
    'open exact' => ['open exact', 'reused'],
    'open different version' => ['open different', 'blocked'],
    'completed exact' => ['completed exact', 'created'],
    'completed older version' => ['completed older', 'created'],
    'multiple completed history' => ['multiple completed', 'created'],
    'cancelled-only history' => ['cancelled only', 'created'],
]);

test('one shared target assignment completes every linked active remediation exactly once', function () {
    $fixture = targetedRemediationFixture();
    $secondSource = addExhaustedRemediationSource($fixture, 'Kedua');
    $service = app(CourseTargetedRemediationService::class);
    $first = $service->assign($fixture['admin'], $fixture['sourceAssignment'], $fixture['item']->id, $fixture['targetCourse']->id, 'Penguatan pertama.');
    $second = $service->assign($fixture['admin'], $secondSource['assignment'], $secondSource['item']->id, $fixture['targetCourse']->id, 'Penguatan kedua.');
    expect($second->target_course_assignment_id)->toBe($first->target_course_assignment_id);

    $target = $first->targetAssignment;
    $target->forceFill(['status' => CourseAssignmentStatus::InProgress, 'started_at' => now()])->save();
    $target->forceFill(['status' => CourseAssignmentStatus::Completed, 'completed_at' => now()])->save();
    $service->reconcileLinkedCourseAssignment($target->id, $fixture['admin']);
    $service->reconcileLinkedCourseAssignment($target->id, $fixture['admin']);

    expect(CourseTargetedRemediation::where('target_course_assignment_id', $target->id)->where('status', 'completed')->count())->toBe(2)
        ->and(AuditLog::where('action', 'course.targeted_remediation.completed')->count())->toBe(2)
        ->and($fixture['sourceAssignment']->fresh()->status)->toBe(CourseAssignmentStatus::NeedsAttention)
        ->and($secondSource['assignment']->fresh()->status)->toBe(CourseAssignmentStatus::NeedsAttention);
});

test('cancelled target leaves remediation active and blocked until explicit remediation cancellation and replacement', function () {
    $fixture = targetedRemediationFixture();
    $service = app(CourseTargetedRemediationService::class);
    $remediation = $service->assign($fixture['admin'], $fixture['sourceAssignment'], $fixture['item']->id, $fixture['targetCourse']->id, 'Penguatan.');
    $target = $remediation->targetAssignment;
    $target->forceFill(['status' => CourseAssignmentStatus::InProgress, 'started_at' => now()])->save();
    app(CourseAssignmentService::class)->cancel($fixture['admin'], $target->fresh(), 'Target dihentikan.');
    $service->reconcileLinkedCourseAssignment($target->id, $fixture['learner']);

    expect($remediation->fresh()->status)->toBe(CourseTargetedRemediationStatus::Active);
    $same = $service->assign($fixture['admin'], $fixture['sourceAssignment']->fresh(), $fixture['item']->id, $fixture['targetCourse']->id, 'Idempotent.');
    expect($same->id)->toBe($remediation->id);

    $service->cancel($fixture['admin'], $remediation->fresh(), 'Buat penugasan target baru.');
    $replacement = $service->assign($fixture['admin'], $fixture['sourceAssignment']->fresh(), $fixture['item']->id, $fixture['targetCourse']->id, 'Penguatan pengganti.');
    expect($replacement->id)->not->toBe($remediation->id)
        ->and($replacement->target_course_assignment_id)->not->toBe($target->id)
        ->and($target->fresh()->status)->toBe(CourseAssignmentStatus::Cancelled);
});
