<?php

use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseVersion;
use App\Models\ModuleAssignment;
use App\Models\Tenant;
use App\Models\TrainingModule;
use App\Models\User;

test('platform reports renders source-separated Course and legacy rows', function () {
    $super = User::factory()->superAdmin()->create();
    $acme = Tenant::factory()->create(['name' => 'Acme Corp']);
    $beta = Tenant::factory()->create(['name' => 'Beta Corp']);
    $acmeUsers = User::factory()->count(2)->create(['tenant_id' => $acme->id]);
    $betaUser = User::factory()->create(['tenant_id' => $beta->id]);
    $acmeAdmin = User::factory()->tenantAdmin()->create(['tenant_id' => $acme->id]);
    User::factory()->tenantAdmin()->create(['tenant_id' => $beta->id]);
    $course = Course::forceCreate(['code' => 'platform-report-course', 'created_by' => $super->id]);
    $version = CourseVersion::forceCreate([
        'course_id' => $course->id,
        'version_number' => 1,
        'state' => 'published',
        'title' => 'Course Platform Report',
        'learning_objectives' => [],
        'created_by' => $super->id,
        'published_by' => $super->id,
        'published_at' => now(),
    ]);
    CourseAssignment::forceCreate([
        'tenant_id' => $acme->id,
        'learner_id' => $acmeUsers[0]->id,
        'course_id' => $course->id,
        'course_version_id' => $version->id,
        'assigned_by' => $acmeAdmin->id,
        'status' => 'assigned',
        'assigned_at' => now(),
    ]);
    $module = TrainingModule::create(['title' => 'Report Module', 'content' => 'x', 'duration_minutes' => 10]);
    ModuleAssignment::create([
        'tenant_id' => $acme->id, 'user_id' => $acmeUsers[0]->id,
        'training_module_id' => $module->id, 'status' => 'completed', 'score' => 80,
    ]);
    ModuleAssignment::create([
        'tenant_id' => $acme->id, 'user_id' => $acmeUsers[1]->id,
        'training_module_id' => $module->id, 'status' => 'assigned',
    ]);
    ModuleAssignment::create([
        'tenant_id' => $beta->id, 'user_id' => $betaUser->id,
        'training_module_id' => $module->id, 'status' => 'completed', 'score' => 40,
    ]);

    $this->actingAs($super)
        ->get(route('platform.reports'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Platform/Reports/Index')
            ->has('rows', 2)
            ->where('rows.0.name', 'Acme Corp')
            ->where('rows.0.users', 3)
            ->where('rows.0.course_data_available', true)
            ->where('rows.0.course.total_assignments', 1)
            ->where('rows.0.legacy.total_assignments', 2)
            ->where('rows.0.legacy.completion_rate', 50)
            ->where('rows.0.legacy.average_historical_score', 80)
            ->where('learning_sources.course.assignments', 1)
            ->where('learning_sources.legacy.average_historical_score', 60)
            ->missing('platform_avg')
        );
});

test('platform dashboard renders operational dashboard', function () {
    $super = User::factory()->superAdmin()->create();

    $this->actingAs($super)->get(route('platform.dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Platform/Dashboard')
            ->has('summary')
            ->has('tenant_operational_indicators')
            ->has('plan_distribution')
            ->has('phishing_adoption')
        );
});

test('platform report labels Course data unavailable when no active tenant admin can provide RLS context', function () {
    $super = User::factory()->superAdmin()->create();
    $tenant = Tenant::factory()->create(['name' => 'Tanpa Admin']);
    User::factory()->create(['tenant_id' => $tenant->id]);

    $this->actingAs($super)->get(route('platform.reports'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('rows.0.name', 'Tanpa Admin')
            ->where('rows.0.course_data_available', false)
            ->where('rows.0.course.total_assignments', 0));

    expect(file_get_contents(resource_path('js/Pages/Platform/Reports/Index.vue')))
        ->toContain('Data Course tidak tersedia — tenant belum memiliki admin aktif.');
});

test('tenant admin cannot access platform report', function () {
    $admin = User::factory()->tenantAdmin()->create();

    $this->actingAs($admin)->get(route('platform.reports'))->assertForbidden();
    $this->actingAs($admin)->get(route('platform.dashboard'))->assertForbidden();
});

test('platform dashboard and reports route names remain stable', function () {
    expect(route('platform.dashboard', [], false))->toBe('/platform/dashboard')
        ->and(route('platform.reports', [], false))->toBe('/platform/reports');
});
