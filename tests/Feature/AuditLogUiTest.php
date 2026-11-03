<?php

use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

test('tenant admin sees only safe audit rows from its tenant', function () {
    $tenant = Tenant::factory()->create();
    $foreignTenant = Tenant::factory()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id, 'name' => 'Admin Audit']);
    DB::statement("SELECT set_config('app.role', 'super_admin', false)");
    AuditLog::create(['tenant_id' => $tenant->id, 'actor_user_id' => $admin->id, 'action' => 'course.assignment_created', 'subject_type' => 'App\\Models\\CourseAssignment', 'subject_id' => '99', 'properties' => ['secret' => 'hidden'], 'ip_address' => '127.0.0.1', 'created_at' => now()]);
    AuditLog::create(['tenant_id' => $foreignTenant->id, 'action' => 'foreign.event', 'created_at' => now()]);

    $this->actingAs($admin)->get(route('tenant.audit-logs.index', ['tenant_id' => $foreignTenant->id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('AuditLogs/Index')
            ->has('logs.data', 1)
            ->where('logs.data.0.action', 'course.assignment_created')
            ->where('logs.data.0.actor_name', 'Admin Audit')
            ->where('logs.data.0.subject_type', 'CourseAssignment')
            ->missing('logs.data.0.properties')
            ->missing('logs.data.0.ip_address')
            ->missing('logs.data.0.user_agent')
            ->missing('logs.data.0.tenant_id')
            ->missing('logs.data.0.subject_id'));
});

test('audit log pagination remains read only and bounded', function () {
    $tenant = Tenant::factory()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    DB::statement("SELECT set_config('app.role', 'super_admin', false)");
    foreach (range(1, 26) as $number) {
        AuditLog::create(['tenant_id' => $tenant->id, 'action' => "page.event.{$number}", 'created_at' => now()->addSeconds($number)]);
    }

    $this->actingAs($admin)->get(route('tenant.audit-logs.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('logs.data', 25)
            ->where('logs.current_page', 1)
            ->where('logs.last_page', 2));
});

test('platform admin sees cross-tenant and platform audit rows', function () {
    $super = User::factory()->superAdmin()->create();
    $tenant = Tenant::factory()->create();
    DB::statement("SELECT set_config('app.role', 'super_admin', false)");
    AuditLog::create(['tenant_id' => $tenant->id, 'action' => 'tenant.event', 'created_at' => now()]);
    AuditLog::create(['tenant_id' => null, 'action' => 'platform.event', 'created_at' => now()]);

    $this->actingAs($super)->get(route('platform.audit-logs.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('AuditLogs/Index')
            ->where('scopeLabel', 'Platform')
            ->has('logs.data', 2));
});

test('learner cannot access either audit log surface', function () {
    $learner = User::factory()->create();
    $tenantAdmin = User::factory()->tenantAdmin()->create();

    $this->actingAs($learner)->get('/tenant/audit-logs')->assertForbidden();
    $this->actingAs($learner)->get('/platform/audit-logs')->assertForbidden();
    $this->actingAs($tenantAdmin)->get('/platform/audit-logs')->assertForbidden();
});
