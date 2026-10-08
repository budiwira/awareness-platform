<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;

function onboardingTrialFixture(): array
{
    $tenant = Tenant::factory()->create([
        'name' => 'SecurAware Workspace',
        'onboarding_completed_at' => null,
    ]);
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    Subscription::create([
        'tenant_id' => $tenant->id,
        'package_id' => Package::where('slug', 'trial')->sole()->id,
        'kind' => 'trial',
        'status' => 'active',
        'started_at' => now(),
        'ends_at' => now()->addDays(14),
    ]);

    return [$tenant, $admin];
}

test('new trial admin must complete onboarding before dashboard', function () {
    [, $admin] = onboardingTrialFixture();

    $this->actingAs($admin)->get(route('tenant.dashboard'))
        ->assertRedirect(route('trial.onboarding.show'));
    $this->get(route('trial.onboarding.show'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('Tenant/TrialOnboarding'));
});

test('platform learner standard and completed tenants are not captured', function (string $actor) {
    if ($actor === 'platform') {
        $user = User::factory()->superAdmin()->create();
        $route = 'platform.dashboard';
    } elseif ($actor === 'learner') {
        [$tenant] = onboardingTrialFixture();
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::User]);
        $route = 'user.dashboard';
    } elseif ($actor === 'standard') {
        $tenant = Tenant::factory()->create(['onboarding_completed_at' => null]);
        $user = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
        $route = 'tenant.dashboard';
    } else {
        [$tenant, $user] = onboardingTrialFixture();
        $tenant->forceFill(['onboarding_completed_at' => now()])->save();
        $route = 'tenant.dashboard';
    }

    $this->actingAs($user)->get(route($route))->assertOk();
})->with(['platform', 'learner', 'standard', 'completed']);

test('trial admin completes onboarding atomically and audit is emitted once', function () {
    [$tenant, $admin] = onboardingTrialFixture();

    $payload = ['organization_name' => '  PT Nusantara Aman  '];
    $this->actingAs($admin)->post(route('trial.onboarding.store'), $payload)
        ->assertRedirect(route('tenant.dashboard'));

    expect($tenant->fresh()->name)->toBe('PT Nusantara Aman')
        ->and($tenant->fresh()->onboarding_completed_at)->not->toBeNull()
        ->and(AuditLog::where('tenant_id', $tenant->id)->where('action', 'trial.onboarding_completed')->count())->toBe(1);

    $this->post(route('trial.onboarding.store'), ['organization_name' => 'Nama Lain'])
        ->assertRedirect(route('tenant.dashboard'));

    expect($tenant->fresh()->name)->toBe('PT Nusantara Aman')
        ->and(AuditLog::where('tenant_id', $tenant->id)->where('action', 'trial.onboarding_completed')->count())->toBe(1);

    $this->get(route('trial.onboarding.show'))->assertRedirect(route('tenant.dashboard'));
});

test('onboarding validates plain organization name', function (array $payload, string $field = 'organization_name') {
    [, $admin] = onboardingTrialFixture();

    $this->actingAs($admin)->from(route('trial.onboarding.show'))
        ->post(route('trial.onboarding.store'), $payload)
        ->assertRedirect(route('trial.onboarding.show'))
        ->assertSessionHasErrors($field);
})->with([
    'blank' => [['organization_name' => '   ']],
    'too long' => [['organization_name' => str_repeat('a', 121)]],
    'html' => [['organization_name' => '<strong>Acme</strong>']],
    'tenant tampering' => [['organization_name' => 'Acme', 'tenant_id' => (string) str()->uuid()], 'tenant_id'],
    'slug tampering' => [['organization_name' => 'Acme', 'slug' => 'spoof'], 'slug'],
    'role tampering' => [['organization_name' => 'Acme', 'role' => 'super_admin'], 'role'],
    'package tampering' => [['organization_name' => 'Acme', 'package_id' => 999], 'package_id'],
    'subscription tampering' => [['organization_name' => 'Acme', 'subscription_id' => 999], 'subscription_id'],
    'status tampering' => [['organization_name' => 'Acme', 'status' => 'disabled'], 'status'],
]);

test('wrong role cannot complete another tenant onboarding', function () {
    [$tenant] = onboardingTrialFixture();
    $otherTenant = Tenant::factory()->create();
    $learner = User::factory()->create(['tenant_id' => $otherTenant->id]);

    $this->actingAs($learner)->post(route('trial.onboarding.store'), [
        'organization_name' => 'Hijacked',
        'tenant_id' => $tenant->id,
    ])->assertForbidden();

    expect($tenant->fresh()->name)->toBe('SecurAware Workspace');
});
