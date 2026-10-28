<?php

use App\Enums\LearningPathStatus;
use App\Enums\UserRole;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\LearningPath;
use App\Models\Tenant;
use App\Models\User;
use App\Services\LearningPathService;
use Inertia\Testing\AssertableInertia as Assert;

function learningPathHttpCourse(User $actor): Course
{
    $course = Course::query()->forceCreate(['code' => 'lp-http-'.uniqid(), 'created_by' => $actor->id, 'next_version_number' => 2]);
    $version = CourseVersion::query()->forceCreate(['course_id' => $course->id, 'version_number' => 1, 'state' => 'published', 'title' => 'Course HTTP', 'created_by' => $actor->id, 'published_by' => $actor->id, 'published_at' => now()]);
    $course->forceFill(['current_published_version_id' => $version->id])->save();

    return $course->fresh();
}

test('Platform Admin completes Learning Path authoring HTTP journey', function () {
    $platform = User::factory()->superAdmin()->create();
    $course = learningPathHttpCourse($platform);

    $this->actingAs($platform)->get(route('platform.learning-paths.index'))
        ->assertOk()->assertInertia(fn (Assert $page) => $page->component('Platform/LearningPaths/Index')->has('paths', 0));
    $this->post(route('platform.learning-paths.store'), ['code' => 'http-path', 'name' => 'HTTP Path', 'description' => 'Katalog uji.'])
        ->assertRedirect();
    $path = LearningPath::query()->where('code', 'http-path')->sole();
    $this->get(route('platform.learning-paths.edit', $path))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Platform/LearningPaths/Edit')->where('path.status', 'draft')->has('course_options'));
    $this->patch(route('platform.learning-paths.update', $path), ['name' => 'HTTP Path Baru', 'description' => null])->assertRedirect();
    $this->put(route('platform.learning-paths.courses.sync', $path), ['courses' => [['course_id' => $course->id, 'is_required' => true]]])->assertRedirect();
    $this->post(route('platform.learning-paths.activate', $path))->assertRedirect();
    expect($path->fresh()->status)->toBe(LearningPathStatus::Active);
    $this->post(route('platform.learning-paths.deactivate', $path))->assertRedirect();
    expect($path->fresh()->status)->toBe(LearningPathStatus::Inactive);
});

test('Tenant Admin reads active-only safe catalogue and has no mutation route access', function () {
    $platform = User::factory()->superAdmin()->create();
    $course = learningPathHttpCourse($platform);
    $service = app(LearningPathService::class);
    $active = $service->create($platform, ['code' => 'tenant-active', 'name' => 'Aktif untuk Tenant']);
    $service->syncCourses($platform, $active, [['course_id' => $course->id, 'is_required' => true]]);
    $service->activate($platform, $active);
    $service->create($platform, ['code' => 'tenant-draft', 'name' => 'Rahasia Draft']);
    $tenant = Tenant::factory()->create();
    $admin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::TenantAdmin]);

    $this->actingAs($admin)->get(route('tenant.learning-paths.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Tenant/LearningPaths/Index')->has('paths', 1)
            ->where('paths.0.code', 'tenant-active')->missing('paths.0.created_by')->missing('paths.0.updated_by'));
    $this->post(route('platform.learning-paths.store'), ['code' => 'tenant-denied', 'name' => 'Denied'])->assertForbidden();
    $this->patch(route('platform.learning-paths.update', $active), ['name' => 'Denied', 'description' => null])->assertForbidden();
});

test('Learner wrong role and inactive Tenant Admin cannot browse the catalogue', function (string $kind) {
    $tenant = Tenant::factory()->create();
    $actor = $kind === 'learner'
        ? User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::User])
        : User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::TenantAdmin, 'is_active' => false]);

    $this->actingAs($actor)->get(route('tenant.learning-paths.index'))->assertForbidden();
})->with(['learner', 'inactive']);
