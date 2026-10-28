<?php

use App\Enums\AwarenessProgramCompletionPolicy;
use App\Enums\CourseAssignmentStatus;
use App\Enums\UserRole;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AwarenessProgramService;
use App\Services\CourseAssignmentService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

function learnerProgramFixture(): array
{
    $tenant = Tenant::factory()->create();
    $platform = User::factory()->superAdmin()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learners = collect(range(1, 2))->map(fn () => User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::User]));
    $package = Package::create([
        'name' => 'Learner Program', 'slug' => 'learner-program-'.uniqid(), 'price_monthly' => 100,
        'max_users' => 100, 'features' => ['training'], 'includes_all_modules' => false,
        'is_active' => true, 'is_free' => false,
    ]);
    Subscription::create([
        'tenant_id' => $tenant->id, 'package_id' => $package->id, 'kind' => 'standard',
        'status' => 'active', 'started_at' => now()->subMinute(), 'ends_at' => now()->addDay(),
    ]);

    $courses = collect(['Password Security', 'Phishing Awareness'])->map(function (string $title) use ($platform, $package): array {
        $course = Course::forceCreate(['code' => 'learner-program-'.uniqid(), 'created_by' => $platform->id]);
        $version = CourseVersion::forceCreate([
            'course_id' => $course->id, 'version_number' => 1, 'state' => 'published',
            'title' => $title, 'learning_objectives' => [], 'created_by' => $platform->id,
            'published_by' => $platform->id, 'published_at' => now(),
        ]);
        $course->forceFill(['current_published_version_id' => $version->id])->save();
        $package->courses()->attach($course->id, ['created_by' => $platform->id, 'created_at' => now()]);

        return compact('course', 'version');
    });

    return compact('tenant', 'platform', 'admin', 'learners', 'package', 'courses');
}

function scheduleLearnerProgram(array $fixture, CarbonImmutable $start, string $name = 'Program Awareness 2027')
{
    $service = app(AwarenessProgramService::class);
    $program = $service->create($fixture['admin'], [
        'name' => $name,
        'description' => 'Siklus pembelajaran keamanan tahunan.',
        'target_type' => 'all_learners',
        'organizational_unit_ids' => [],
        'completion_policy' => AwarenessProgramCompletionPolicy::RequireFreshCompletion->value,
        'start_at' => $start,
        'due_at' => $start->addWeek(),
    ], $fixture['courses']->pluck('course.id')->all());

    return $service->schedule($fixture['admin'], $program);
}

test('learner sees upcoming and active Programs through a narrow safe projection', function () {
    $fixture = learnerProgramFixture();
    $serverNow = CarbonImmutable::parse(DB::scalar('SELECT CURRENT_TIMESTAMP'));
    $activeProgram = scheduleLearnerProgram($fixture, $serverNow->addSeconds(3));

    $secondCourse = $fixture['courses'][1]['course'];
    $versionTwo = CourseVersion::forceCreate([
        'course_id' => $secondCourse->id, 'version_number' => 2, 'state' => 'published',
        'title' => 'Phishing Awareness Baru', 'learning_objectives' => [], 'created_by' => $fixture['platform']->id,
        'published_by' => $fixture['platform']->id, 'published_at' => now(),
    ]);
    $secondCourse->forceFill(['current_published_version_id' => $versionTwo->id])->save();
    app(CourseAssignmentService::class)->create($fixture['admin'], $fixture['learners'][0]->id, $secondCourse->id);
    usleep(3_100_000);
    app(AwarenessProgramService::class)->reconcile($fixture['admin'], $activeProgram->refresh());

    $upcoming = scheduleLearnerProgram($fixture, $serverNow->addDay(), 'Program Awareness Berikutnya');

    $this->actingAs($fixture['learners'][0])->get(route('user.programs.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('User/AwarenessPrograms/Index')
            ->has('programs', 2)
            ->where('programs.0.status', 'scheduled')
            ->where('programs.0.completed_course_count', 0)
            ->where('programs.0.progress_percentage', 0)
            ->where('programs.0.learning_complete', false)
            ->where('programs.0.detail_url', route('user.programs.show', $upcoming)));

    $this->actingAs($fixture['learners'][0])->get(route('user.programs.show', $upcoming))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('User/AwarenessPrograms/Show')
            ->where('program.status', 'scheduled')
            ->where('program.courses.0.state', 'upcoming')
            ->where('program.courses.0.action_url', null));

    $this->actingAs($fixture['learners'][0])->get(route('user.programs.show', $activeProgram))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('program.status', 'active')
            ->where('program.completed_course_count', 0)
            ->where('program.progress_percentage', 0)
            ->where('program.courses.0.state', 'current')
            ->where('program.courses.0.action_label', 'Lanjutkan Course')
            ->where('program.courses.1.state', 'blocked')
            ->where('program.courses.1.state_label', 'Tidak tersedia saat ini')
            ->where('program.courses.1.action_url', null)
            ->missing('program.courses.1.blocked_reason')
            ->missing('program.courses.1.assignment_id')
            ->missing('program.courses.1.course_version_id'));

    $firstResolution = $activeProgram->assignmentResolutions()
        ->where('learner_id', $fixture['learners'][0]->id)
        ->whereNotNull('course_assignment_id')
        ->orderBy('awareness_program_course_id')
        ->firstOrFail();
    $firstResolution->assignment->forceFill([
        'status' => CourseAssignmentStatus::InProgress,
        'started_at' => now(),
    ])->save();
    $firstResolution->assignment->forceFill([
        'status' => CourseAssignmentStatus::Completed,
        'completed_at' => now(),
    ])->save();
    $this->actingAs($fixture['learners'][0])->get(route('user.programs.show', $activeProgram))
        ->assertInertia(fn (Assert $page) => $page
            ->where('program.completed_course_count', 1)
            ->where('program.progress_percentage', 50)
            ->where('program.learning_complete', false)
            ->where('program.courses.0.state', 'completed'));
});

test('administrative Program completion preserves learner late-completion access', function () {
    $fixture = learnerProgramFixture();
    $serverNow = CarbonImmutable::parse(DB::scalar('SELECT CURRENT_TIMESTAMP'));
    $program = scheduleLearnerProgram($fixture, $serverNow->addSeconds(3));
    usleep(3_100_000);
    $service = app(AwarenessProgramService::class);
    $active = $service->reconcile($fixture['admin'], $program->refresh());
    $completed = $service->complete($fixture['admin'], $active);

    $this->actingAs($fixture['learners'][0])->get(route('user.programs.show', $completed))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('program.status', 'completed')
            ->where('program.courses.0.state', 'current')
            ->where('program.courses.0.action_url', route('user.courses.continue', $completed->assignmentResolutions()->where('learner_id', $fixture['learners'][0]->id)->orderBy('id')->firstOrFail()->course_assignment_id)));
});

test('learner Program routes deny wrong roles nonparticipants and foreign tenants', function () {
    $fixture = learnerProgramFixture();
    $serverNow = CarbonImmutable::parse(DB::scalar('SELECT CURRENT_TIMESTAMP'));
    $program = scheduleLearnerProgram($fixture, $serverNow->addDay());
    $nonparticipant = User::factory()->create(['tenant_id' => $fixture['tenant']->id, 'role' => UserRole::User]);
    $foreign = User::factory()->create(['role' => UserRole::User]);

    $this->actingAs($fixture['admin'])->get(route('user.programs.index'))->assertForbidden();
    $this->actingAs($nonparticipant)->get(route('user.programs.show', $program))->assertNotFound();
    $this->actingAs($foreign)->get(route('user.programs.show', $program))->assertNotFound();
});

test('learner Program UI provides loading empty error progress and safe blocked states', function () {
    $index = file_get_contents(resource_path('js/Pages/User/AwarenessPrograms/Index.vue'));
    $show = file_get_contents(resource_path('js/Pages/User/AwarenessPrograms/Show.vue'));
    $learning = file_get_contents(resource_path('js/Pages/User/Courses/Index.vue'));
    $readModel = file_get_contents(app_path('Services/AwarenessProgramLearnerReadModel.php'));
    $programCard = file_get_contents(resource_path('js/Components/ProgramCard.vue'));

    expect($index)->toContain('skeleton', 'EmptyState', 'v-else-if="error"', 'font-display', 'ProgramCard')
        ->and($show)->toContain('skeleton', 'v-else-if="error"', 'Melewati jatuh tempo', 'focus', 'ProgressBar')
        ->and($programCard)->toContain('prefers-reduced-motion', ':hover', ':focus-within', ':active')
        ->and($readModel)->toContain('progress_percentage', 'Tidak tersedia saat ini', 'continue_action')
        ->and($learning)->toContain('current_learning', 'completed_history', 'Pembelajaran Saya', 'PathCard')
        ->and($index.$show)->not->toContain('version_conflict', 'learner_inactive', 'assignment_id', 'course_version_id');
});
