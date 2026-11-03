<?php

use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseVersion;
use App\Models\Tenant;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('platform dashboard exposes real platform stats', function () {
    $super = User::factory()->superAdmin()->create();
    Tenant::factory()->create(['name' => 'Acme Corp']);
    Tenant::factory()->create(['name' => 'Beta Corp']);

    $this->actingAs($super)
        ->get(route('platform.dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('Platform/Dashboard')
            ->where('summary.total_tenants', 2)
            ->has('summary.total_users')
            ->has('summary.course_learning')
            ->has('summary.legacy_history')
            ->missing('summary.avg_platform_awareness_score')
            ->has('tenant_operational_indicators')
            ->has('plan_distribution')
            ->has('phishing_adoption.tenants_with_phishing_feature')
        );
});

test('tenant dashboard only sees its own tenant users', function () {
    $tenantA = Tenant::factory()->create();
    $tenantB = Tenant::factory()->create();

    User::factory()->count(2)->create(['tenant_id' => $tenantA->id]);
    User::factory()->count(3)->create(['tenant_id' => $tenantB->id]);

    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenantA->id]);
    $course = Course::forceCreate(['code' => 'dashboard-state-course', 'created_by' => $admin->id]);
    $version = CourseVersion::forceCreate(['course_id' => $course->id, 'version_number' => 1, 'state' => 'published', 'title' => 'Dashboard State', 'learning_objectives' => [], 'created_by' => $admin->id, 'published_by' => $admin->id, 'published_at' => now()]);
    $learners = User::where('tenant_id', $tenantA->id)->where('role', 'user')->take(2)->get();
    CourseAssignment::forceCreate(['tenant_id' => $tenantA->id, 'learner_id' => $learners[0]->id, 'course_id' => $course->id, 'course_version_id' => $version->id, 'assigned_by' => $admin->id, 'status' => 'in_progress', 'assigned_at' => now(), 'started_at' => now()]);
    CourseAssignment::forceCreate(['tenant_id' => $tenantA->id, 'learner_id' => $learners[1]->id, 'course_id' => $course->id, 'course_version_id' => $version->id, 'assigned_by' => $admin->id, 'status' => 'completed', 'assigned_at' => now()->subDay(), 'started_at' => now()->subDay(), 'completed_at' => now()]);

    $this->actingAs($admin)
        ->get(route('tenant.dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('Tenant/Dashboard')
            // admin + 2 user tenant A = 3. Jika bocor dari tenant B, angka ini salah.
            ->where('stats.total_users', 3)
            ->where('courseStats.in_progress', 1)
            ->where('courseStats.completed', 1)
            ->where('courseStats.completion_rate', 50)
        );
});
