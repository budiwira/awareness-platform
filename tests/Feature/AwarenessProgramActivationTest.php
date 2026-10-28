<?php

use App\Enums\AwarenessProgramCompletionPolicy;
use App\Enums\CourseAssignmentStatus;
use App\Enums\UserRole;
use App\Models\AwarenessProgramAssignmentResolution;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseVersion;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AwarenessProgramService;
use App\Services\CourseAssignmentService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

function activationFixture(int $learners = 1): array
{
    $tenant = Tenant::factory()->create();
    $platform = User::factory()->superAdmin()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $users = collect(range(1, $learners))->map(fn () => User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::User]));
    $package = Package::create(['name' => 'Activation Package', 'slug' => 'activation-'.uniqid(), 'price_monthly' => 100, 'max_users' => 100, 'features' => ['training'], 'includes_all_modules' => false, 'is_active' => true, 'is_free' => false]);
    $subscription = Subscription::create(['tenant_id' => $tenant->id, 'package_id' => $package->id, 'kind' => 'standard', 'status' => 'active', 'started_at' => now()->subMinute(), 'ends_at' => now()->addDay()]);
    $course = Course::forceCreate(['code' => 'activation-'.uniqid(), 'created_by' => $platform->id]);
    $version = CourseVersion::forceCreate(['course_id' => $course->id, 'version_number' => 1, 'state' => 'published', 'title' => 'Activation Course', 'learning_objectives' => [], 'created_by' => $platform->id, 'published_by' => $platform->id, 'published_at' => now()]);
    $course->forceFill(['current_published_version_id' => $version->id])->save();
    $package->courses()->attach($course->id, ['created_by' => $platform->id, 'created_at' => now()]);

    return compact('tenant', 'platform', 'admin', 'users', 'package', 'subscription', 'course', 'version');
}

function scheduledActivationProgram(
    array $fixture,
    int $seconds = 2,
    AwarenessProgramCompletionPolicy $completionPolicy = AwarenessProgramCompletionPolicy::AcceptExistingCompletion,
) {
    $serverNow = CarbonImmutable::parse(DB::scalar('SELECT CURRENT_TIMESTAMP'));
    $program = app(AwarenessProgramService::class)->create($fixture['admin'], [
        'name' => 'Activation Matrix', 'target_type' => 'all_learners', 'organizational_unit_ids' => [],
        'completion_policy' => $completionPolicy->value,
        'start_at' => $serverNow->addSeconds($seconds), 'due_at' => $serverNow->addDay(),
    ], [$fixture['course']->id]);

    return app(AwarenessProgramService::class)->schedule($fixture['admin'], $program);
}

function advanceAssignment(CourseAssignment $assignment, CourseAssignmentStatus $status): void
{
    if ($status !== CourseAssignmentStatus::Assigned) {
        $assignment->forceFill(['status' => CourseAssignmentStatus::InProgress, 'started_at' => now()])->save();
    }
    if ($status === CourseAssignmentStatus::NeedsAttention) {
        $assignment->forceFill(['status' => CourseAssignmentStatus::NeedsAttention])->save();
    }
    if ($status === CourseAssignmentStatus::Completed) {
        $assignment->forceFill(['status' => CourseAssignmentStatus::Completed, 'completed_at' => now()])->save();
    }
}

test('activation applies the complete collision matrix and is idempotent', function () {
    $fixture = activationFixture(10);
    $program = scheduledActivationProgram($fixture, 3);
    $assignmentService = app(CourseAssignmentService::class);

    foreach ([1 => CourseAssignmentStatus::Assigned, 2 => CourseAssignmentStatus::InProgress, 3 => CourseAssignmentStatus::NeedsAttention, 4 => CourseAssignmentStatus::Completed] as $index => $status) {
        advanceAssignment($assignmentService->create($fixture['admin'], $fixture['users'][$index]->id, $fixture['course']->id), $status);
    }
    $cancelled = $assignmentService->create($fixture['admin'], $fixture['users'][8]->id, $fixture['course']->id);
    $assignmentService->cancel($fixture['admin'], $cancelled, 'Riwayat dibatalkan sebelum aktivasi.');

    $v2 = CourseVersion::forceCreate(['course_id' => $fixture['course']->id, 'version_number' => 2, 'state' => 'published', 'title' => 'Activation Course V2', 'learning_objectives' => [], 'created_by' => $fixture['platform']->id, 'published_by' => $fixture['platform']->id, 'published_at' => now()]);
    $fixture['course']->forceFill(['current_published_version_id' => $v2->id])->save();
    foreach ([5 => CourseAssignmentStatus::Assigned, 6 => CourseAssignmentStatus::InProgress, 7 => CourseAssignmentStatus::Completed] as $index => $status) {
        advanceAssignment($assignmentService->create($fixture['admin'], $fixture['users'][$index]->id, $fixture['course']->id), $status);
    }
    $fixture['users'][9]->update(['is_active' => false]);
    usleep(3_100_000);

    $active = app(AwarenessProgramService::class)->reconcile($fixture['admin'], $program->refresh());
    $resolutions = AwarenessProgramAssignmentResolution::where('awareness_program_id', $program->id)->get();
    expect($active->status->value)->toBe('active')
        ->and($resolutions)->toHaveCount(10)
        ->and($resolutions->where('outcome', 'created'))->toHaveCount(3)
        ->and($resolutions->where('outcome', 'reused'))->toHaveCount(4)
        ->and($resolutions->where('blocked_reason', 'version_conflict'))->toHaveCount(2)
        ->and($resolutions->where('blocked_reason', 'learner_inactive'))->toHaveCount(1);

    app(AwarenessProgramService::class)->reconcile($fixture['admin'], $active);
    expect(AwarenessProgramAssignmentResolution::where('awareness_program_id', $program->id)->count())->toBe(10);
});

test('require fresh completion ignores history while reusing only exact open work', function () {
    $fixture = activationFixture(10);
    $program = scheduledActivationProgram($fixture, 3, AwarenessProgramCompletionPolicy::RequireFreshCompletion);
    $assignments = app(CourseAssignmentService::class);

    $openExact = $assignments->create($fixture['admin'], $fixture['users'][1]->id, $fixture['course']->id);
    foreach ([3, 5, 7, 8] as $index) {
        advanceAssignment($assignments->create($fixture['admin'], $fixture['users'][$index]->id, $fixture['course']->id), CourseAssignmentStatus::Completed);
    }
    advanceAssignment($assignments->create($fixture['admin'], $fixture['users'][5]->id, $fixture['course']->id), CourseAssignmentStatus::Completed);
    $cancelled = $assignments->create($fixture['admin'], $fixture['users'][6]->id, $fixture['course']->id);
    $assignments->cancel($fixture['admin'], $cancelled, 'Siklus sebelumnya dibatalkan.');
    $openExactAfterCompletion = $assignments->create($fixture['admin'], $fixture['users'][7]->id, $fixture['course']->id);

    $versionTwo = CourseVersion::forceCreate([
        'course_id' => $fixture['course']->id, 'version_number' => 2, 'state' => 'published',
        'title' => 'Activation Course V2', 'learning_objectives' => [], 'created_by' => $fixture['platform']->id,
        'published_by' => $fixture['platform']->id, 'published_at' => now(),
    ]);
    $fixture['course']->forceFill(['current_published_version_id' => $versionTwo->id])->save();
    $openDifferent = $assignments->create($fixture['admin'], $fixture['users'][2]->id, $fixture['course']->id);
    advanceAssignment($assignments->create($fixture['admin'], $fixture['users'][4]->id, $fixture['course']->id), CourseAssignmentStatus::Completed);
    $openDifferentAfterCompletion = $assignments->create($fixture['admin'], $fixture['users'][8]->id, $fixture['course']->id);

    usleep(3_100_000);
    app(AwarenessProgramService::class)->reconcile($fixture['admin'], $program->refresh());
    $resolutions = AwarenessProgramAssignmentResolution::where('awareness_program_id', $program->id)->get()->keyBy('learner_id');

    expect($resolutions)->toHaveCount(10)
        ->and($resolutions[$fixture['users'][1]->id]->course_assignment_id)->toBe($openExact->id)
        ->and($resolutions[$fixture['users'][7]->id]->course_assignment_id)->toBe($openExactAfterCompletion->id)
        ->and($resolutions[$fixture['users'][2]->id]->blocked_reason)->toBe('version_conflict')
        ->and($resolutions[$fixture['users'][8]->id]->blocked_reason)->toBe('version_conflict')
        ->and($resolutions[$fixture['users'][2]->id]->course_assignment_id)->toBeNull()
        ->and($resolutions[$fixture['users'][8]->id]->course_assignment_id)->toBeNull()
        ->and($openDifferent->fresh()->status)->toBe(CourseAssignmentStatus::Assigned)
        ->and($openDifferentAfterCompletion->fresh()->status)->toBe(CourseAssignmentStatus::Assigned)
        ->and($resolutions->where('outcome', 'created'))->toHaveCount(6)
        ->and($resolutions->where('outcome', 'reused'))->toHaveCount(2)
        ->and($resolutions->where('outcome', 'blocked'))->toHaveCount(2);
});

test('accept existing deterministically prefers the latest exact completion before open work', function () {
    $fixture = activationFixture(4);
    $program = scheduledActivationProgram($fixture, 3);
    $assignments = app(CourseAssignmentService::class);

    $olderExact = $assignments->create($fixture['admin'], $fixture['users'][0]->id, $fixture['course']->id);
    advanceAssignment($olderExact, CourseAssignmentStatus::Completed);
    $olderExact->forceFill(['completed_at' => now()->subMinute()])->save();
    $latestExact = $assignments->create($fixture['admin'], $fixture['users'][0]->id, $fixture['course']->id);
    advanceAssignment($latestExact, CourseAssignmentStatus::Completed);

    foreach ([1, 2] as $index) {
        advanceAssignment($assignments->create($fixture['admin'], $fixture['users'][$index]->id, $fixture['course']->id), CourseAssignmentStatus::Completed);
    }

    $versionTwo = CourseVersion::forceCreate([
        'course_id' => $fixture['course']->id, 'version_number' => 2, 'state' => 'published',
        'title' => 'Activation Course V2', 'learning_objectives' => [], 'created_by' => $fixture['platform']->id,
        'published_by' => $fixture['platform']->id, 'published_at' => now(),
    ]);
    $fixture['course']->forceFill(['current_published_version_id' => $versionTwo->id])->save();
    $openDifferent = $assignments->create($fixture['admin'], $fixture['users'][1]->id, $fixture['course']->id);
    $openDifferentWithoutExact = $assignments->create($fixture['admin'], $fixture['users'][3]->id, $fixture['course']->id);

    $fixture['course']->forceFill(['current_published_version_id' => $fixture['version']->id])->save();
    $openExact = $assignments->create($fixture['admin'], $fixture['users'][2]->id, $fixture['course']->id);
    usleep(3_100_000);

    app(AwarenessProgramService::class)->reconcile($fixture['admin'], $program->refresh());
    $resolutions = AwarenessProgramAssignmentResolution::where('awareness_program_id', $program->id)->get()->keyBy('learner_id');

    expect($resolutions[$fixture['users'][0]->id]->course_assignment_id)->toBe($latestExact->id)
        ->and($resolutions[$fixture['users'][1]->id]->course_assignment_id)->not->toBe($openDifferent->id)
        ->and($resolutions[$fixture['users'][1]->id]->course_assignment_id)->not->toBeNull()
        ->and($resolutions[$fixture['users'][2]->id]->course_assignment_id)->not->toBe($openExact->id)
        ->and($resolutions[$fixture['users'][3]->id]->blocked_reason)->toBe('version_conflict')
        ->and($openDifferentWithoutExact->fresh()->status)->toBe(CourseAssignmentStatus::Assigned);
});

test('multiple Programs may retain immutable provenance to one exact assignment', function () {
    $fixture = activationFixture();
    $first = scheduledActivationProgram($fixture, 2);
    $second = scheduledActivationProgram($fixture, 2);
    usleep(2_100_000);

    app(AwarenessProgramService::class)->reconcile($fixture['admin'], $first->refresh());
    app(AwarenessProgramService::class)->reconcile($fixture['admin'], $second->refresh());

    $firstResolution = AwarenessProgramAssignmentResolution::where('awareness_program_id', $first->id)->sole();
    $secondResolution = AwarenessProgramAssignmentResolution::where('awareness_program_id', $second->id)->sole();
    expect($firstResolution->outcome->value)->toBe('created')
        ->and($secondResolution->outcome->value)->toBe('reused')
        ->and($secondResolution->course_assignment_id)->toBe($firstResolution->course_assignment_id)
        ->and(CourseAssignment::where('tenant_id', $fixture['tenant']->id)->count())->toBe(1);
});

test('tenant-wide entitlement loss rolls back activation and keeps Program Scheduled', function () {
    $fixture = activationFixture();
    $program = scheduledActivationProgram($fixture, 3);
    $fixture['package']->courses()->detach($fixture['course']->id);
    usleep(3_100_000);

    expect(fn () => app(AwarenessProgramService::class)->reconcile($fixture['admin'], $program->refresh()))->toThrow(ValidationException::class);
    expect($program->fresh()->status->value)->toBe('scheduled')
        ->and($program->assignmentResolutions()->count())->toBe(0)
        ->and(CourseAssignment::where('tenant_id', $fixture['tenant']->id)->count())->toBe(0);
});

test('program resolution provenance rejects mismatched assignment dimensions', function () {
    $fixture = activationFixture(2);
    $program = scheduledActivationProgram($fixture, 30);
    $foreign = activationFixture();
    $assignment = app(CourseAssignmentService::class)->create($fixture['admin'], $fixture['users'][0]->id, $fixture['course']->id);
    $foreignAssignment = app(CourseAssignmentService::class)->create($foreign['admin'], $foreign['users'][0]->id, $foreign['course']->id);
    $foreignProgram = scheduledActivationProgram($foreign, 30);
    $participant = $program->participants()->firstOrFail();
    $programCourse = $program->programCourses()->firstOrFail();
    $foreignParticipant = $foreignProgram->participants()->firstOrFail();
    $foreignProgramCourse = $foreignProgram->programCourses()->firstOrFail();
    $versionTwo = CourseVersion::forceCreate([
        'course_id' => $fixture['course']->id, 'version_number' => 2, 'state' => 'published', 'title' => 'Activation Course V2',
        'learning_objectives' => [], 'created_by' => $fixture['platform']->id, 'published_by' => $fixture['platform']->id, 'published_at' => now(),
    ]);

    $base = [
        'tenant_id' => $program->tenant_id, 'awareness_program_id' => $program->id,
        'awareness_program_participant_id' => $participant->id, 'awareness_program_course_id' => $programCourse->id,
        'learner_id' => $participant->learner_id, 'course_id' => $programCourse->course_id, 'course_version_id' => $programCourse->course_version_id,
        'course_assignment_id' => $assignment->id, 'outcome' => 'reused', 'resolved_at' => now(),
    ];

    foreach ([
        'foreign participant' => [...$base, 'awareness_program_participant_id' => $foreignParticipant->id],
        'foreign ProgramCourse' => [...$base, 'awareness_program_course_id' => $foreignProgramCourse->id],
        'foreign CourseAssignment link' => [...$base, 'course_assignment_id' => $foreignAssignment->id],
        'mismatched learner' => [...$base, 'learner_id' => $fixture['users'][1]->id],
        'mismatched Course' => [...$base, 'course_id' => $foreign['course']->id],
        'mismatched CourseVersion' => [...$base, 'course_version_id' => $versionTwo->id],
    ] as $attributes) {
        expect(fn () => AwarenessProgramAssignmentResolution::forceCreate($attributes))->toThrow(QueryException::class);
    }
});
