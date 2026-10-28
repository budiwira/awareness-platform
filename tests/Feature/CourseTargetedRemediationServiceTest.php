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
use App\Models\QuizPlacement;
use App\Models\QuizQuestion;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CourseAssignmentService;
use App\Services\CourseQuizRuntimeService;
use App\Services\CourseTargetedRemediationService;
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
            'purpose' => 'posttest', 'base_attempt_limit' => 1,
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
            'purpose' => 'posttest', 'base_attempt_limit' => 2,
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
