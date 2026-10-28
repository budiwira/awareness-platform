<?php

use App\Enums\AwarenessProgramCompletionPolicy;
use App\Enums\CourseAssignmentStatus;
use App\Enums\UserRole;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\LearningPathAssignment;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\LearningPathAssignmentService;
use App\Services\LearningPathService;
use Inertia\Testing\AssertableInertia as Assert;

function pathAssignmentHttpFixture(): array
{
    $tenant = Tenant::factory()->create();
    $platform = User::factory()->superAdmin()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::User]);
    $package = Package::create(['name' => 'HTTP Path', 'slug' => 'http-path-'.uniqid(), 'price_monthly' => 1, 'max_users' => 10, 'features' => ['training'], 'includes_all_modules' => false, 'is_active' => true, 'is_free' => false]);
    Subscription::create(['tenant_id' => $tenant->id, 'package_id' => $package->id, 'kind' => 'standard', 'status' => 'active', 'started_at' => now()->subMinute(), 'ends_at' => now()->addDay()]);
    $course = Course::forceCreate(['code' => 'path-http-'.uniqid(), 'created_by' => $platform->id]);
    $version = CourseVersion::forceCreate(['course_id' => $course->id, 'version_number' => 1, 'state' => 'published', 'title' => 'Course Path HTTP', 'learning_objectives' => [], 'created_by' => $platform->id, 'published_by' => $platform->id, 'published_at' => now()]);
    $course->forceFill(['current_published_version_id' => $version->id])->save();
    $package->courses()->attach($course->id, ['created_by' => $platform->id, 'created_at' => now()]);
    $path = app(LearningPathService::class)->create($platform, ['code' => 'path-http-'.uniqid(), 'name' => 'Path HTTP']);
    app(LearningPathService::class)->syncCourses($platform, $path, [['course_id' => $course->id, 'is_required' => true]]);
    $path = app(LearningPathService::class)->activate($platform, $path);

    return compact('tenant', 'platform', 'admin', 'learner', 'course', 'version', 'path');
}

test('Tenant Admin reviews assigns inspects and cancels an own-tenant Path', function () {
    $fixture = pathAssignmentHttpFixture();
    $this->actingAs($fixture['admin']);
    $this->get(route('tenant.learning-path-assignments.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('Tenant/LearningPathAssignments/Index')->has('options.paths', 1));
    $payload = ['learner_id' => $fixture['learner']->id, 'learning_path_id' => $fixture['path']->id, 'completion_policy' => AwarenessProgramCompletionPolicy::AcceptExistingCompletion->value];
    $this->postJson(route('tenant.learning-path-assignments.review'), $payload)->assertOk()->assertJsonPath('courses.0.expectation', 'create')->assertJsonPath('courses.0.version', 1);
    $this->post(route('tenant.learning-path-assignments.store'), $payload)->assertRedirect();
    $assignment = LearningPathAssignment::query()->where('learner_id', $fixture['learner']->id)->sole();
    $this->get(route('tenant.learning-path-assignments.show', $assignment))->assertOk()->assertInertia(fn (Assert $page) => $page->component('Tenant/LearningPathAssignments/Show')->where('assignment.name', 'Path HTTP')->has('assignment.courses', 1));
    $this->post(route('tenant.learning-path-assignments.cancel', $assignment), ['cancellation_reason' => 'Perubahan kebutuhan.'])->assertRedirect();
    expect($assignment->fresh()->status->value)->toBe('cancelled');
});

test('learner sees Path inside My Learning and completion reconciles on read', function () {
    $fixture = pathAssignmentHttpFixture();
    $assignment = app(LearningPathAssignmentService::class)->assign($fixture['admin'], $fixture['learner']->id, $fixture['path']->id, AwarenessProgramCompletionPolicy::AcceptExistingCompletion);
    $this->actingAs($fixture['learner'])->get(route('user.courses.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('User/Courses/Index')
        ->has('active_paths', 1)
        ->where('active_paths.0.name', 'Path HTTP')
        ->where('active_paths.0.course_count', 1)
        ->where('active_paths.0.optional_count', 0)
        ->where('active_paths.0.steps.0.is_required', true)
        ->where('active_paths.0.detail_url', route('user.learning-paths.show', $assignment)));
    $this->get(route('user.learning-paths.show', $assignment))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('User/LearningPaths/Show')
        ->where('path.progress.required_total', 1)
        ->where('path.courses.0.title', 'Course Path HTTP')
        ->where('path.courses.0.action_url', route('user.courses.show', $assignment->courseSnapshots()->firstOrFail()->course_assignment_id))
        ->where('path.continue_url', route('user.learning-paths.continue', $assignment))
        ->where('error', null));
    $child = $assignment->courseSnapshots()->firstOrFail()->courseAssignment;
    $child->forceFill(['status' => CourseAssignmentStatus::InProgress, 'started_at' => now()])->save();
    $child->forceFill(['status' => CourseAssignmentStatus::Completed, 'completed_at' => now()])->save();
    $this->get(route('user.courses.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->has('active_paths', 0)->has('completed_paths', 1)->where('completed_paths.0.name', 'Path HTTP'));
});

test('foreign Tenant Admin Learner and Platform Admin cannot cross assignment boundaries', function () {
    $fixture = pathAssignmentHttpFixture();
    $assignment = app(LearningPathAssignmentService::class)->assign($fixture['admin'], $fixture['learner']->id, $fixture['path']->id, AwarenessProgramCompletionPolicy::AcceptExistingCompletion);
    $foreignTenant = Tenant::factory()->create();
    $foreignAdmin = User::factory()->tenantAdmin()->create(['tenant_id' => $foreignTenant->id]);
    $foreignLearner = User::factory()->create(['tenant_id' => $foreignTenant->id, 'role' => UserRole::User]);
    $this->actingAs($foreignAdmin)->get(route('tenant.learning-path-assignments.show', $assignment))->assertNotFound();
    $this->post(route('tenant.learning-path-assignments.store'), ['learner_id' => $fixture['learner']->id, 'learning_path_id' => $fixture['path']->id, 'completion_policy' => 'accept_existing_completion'])->assertSessionHasErrors('learner_id');
    $this->actingAs($foreignLearner)->get(route('user.learning-paths.show', $assignment))->assertNotFound();
    $this->actingAs($fixture['platform'])->get(route('tenant.learning-path-assignments.index'))->assertForbidden();
});

test('learner Path UI keeps journey semantics and server-projected destinations', function () {
    $show = file_get_contents(resource_path('js/Pages/User/LearningPaths/Show.vue'));
    $card = file_get_contents(resource_path('js/Components/PathCard.vue'));
    $learning = file_get_contents(resource_path('js/Pages/User/Courses/Index.vue'));

    expect($show)->toContain('Course Wajib', 'Course Opsional', 'path.continue_url', 'course.action_url', 'skeleton', 'v-else-if="error"', 'prefers-reduced-motion')
        ->and($card)->toContain('path.steps', 'ProgressBar', ':hover', ':focus-within', ':active', 'prefers-reduced-motion')
        ->and($learning)->toContain('PathCard')
        ->and($show)->not->toContain("route('user.courses.show'", "route('user.learning-paths.continue'");
});
