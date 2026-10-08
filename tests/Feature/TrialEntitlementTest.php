<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\SubscriptionConversionService;
use App\Services\TenantEntitlement;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

function makeTrialTenant(string $status, ?Carbon $startedAt = null, ?Carbon $endsAt = null): array
{
    $tenant = Tenant::factory()->create(['onboarding_completed_at' => now()]);
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $subscription = Subscription::create([
        'tenant_id' => $tenant->id,
        'package_id' => Package::where('slug', 'trial')->value('id'),
        'kind' => 'trial',
        'status' => $status,
        'started_at' => $startedAt,
        'ends_at' => $endsAt,
    ]);

    return [$tenant, $admin, $subscription];
}

test('pending and expired trials have no entitlements while active trial gets only its manifest', function () {
    Carbon::setTestNow('2026-10-08 10:00:00');
    [$pending] = makeTrialTenant('pending_verification');
    [$active] = makeTrialTenant('active', now()->subMinute(), now()->addDays(14));
    [$expired] = makeTrialTenant('active', now()->subDays(15), now()->subSecond());

    expect(app(TenantEntitlement::class)->getEntitledFeatures($pending))->toBe([])
        ->and(app(TenantEntitlement::class)->getEntitledFeatures($active))->toBe([
            'training',
            'case_studies',
            'ttx',
            'ctf',
            'phishing',
            'reports_export',
        ])
        ->and(app(TenantEntitlement::class)->getEntitledFeatures($expired))->toBe([]);
});

test('user capacity fails closed without current subscription and after trial expiry', function () {
    Carbon::setTestNow('2026-10-08 10:00:00');
    $withoutSubscription = Tenant::factory()->create();
    [$expired] = makeTrialTenant('active', now()->subDays(15), now()->subSecond());
    [$active] = makeTrialTenant('active', now()->subMinute(), now()->addDays(14));

    expect(app(TenantEntitlement::class)->canAddUser($withoutSubscription))->toBeFalse()
        ->and(app(TenantEntitlement::class)->canAddUser($expired))->toBeFalse()
        ->and(app(TenantEntitlement::class)->canAddUsers($active, 4))->toBeTrue()
        ->and(app(TenantEntitlement::class)->canAddUsers($active, 5))->toBeFalse();
});

test('expired trial is blocked from direct user and premium activity mutations', function () {
    Carbon::setTestNow('2026-10-08 10:00:00');
    [$tenant, $admin] = makeTrialTenant('active', now()->subDays(15), now()->subSecond());

    $this->actingAs($admin)->post('/tenant/users', [
        'name' => 'Blocked Learner',
        'email' => 'blocked@example.test',
    ])->assertForbidden();

    $this->actingAs($admin)->post('/tenant/ttx/exercises', [
        'title' => 'Blocked Exercise',
    ])->assertForbidden();

    expect(User::where('tenant_id', $tenant->id)->where('email', 'blocked@example.test')->exists())->toBeFalse();
});

test('expired tenant keeps restricted dashboard history billing profile and report reads', function () {
    Carbon::setTestNow('2026-10-08 10:00:00');
    [, $admin] = makeTrialTenant('active', now()->subDays(15), now()->subSecond());

    $this->actingAs($admin)->get(route('tenant.dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('trial_lifecycle.lifecycle_state', 'expired'));
    $this->get(route('tenant.users.index'))->assertOk();
    $this->get(route('tenant.assignments.index'))->assertOk();
    $this->get(route('tenant.reports'))->assertOk();
    $this->get(route('tenant.billing.index'))->assertOk();
    $this->get(route('profile.edit'))->assertOk();
    $this->get(route('tenant.reports.export'))
        ->assertStatus(303)
        ->assertRedirect(route('tenant.dashboard'));
});

test('wrong role cannot access trial registration or tenant mutation routes', function () {
    $learner = User::factory()->create(['role' => UserRole::User]);

    $this->actingAs($learner)->post('/register', [
        'name' => 'Second Trial',
        'email' => 'second-trial@example.test',
        'password' => 'Secure-password-123',
        'password_confirmation' => 'Secure-password-123',
    ])->assertRedirect('/dashboard');

    $this->actingAs($learner)->post('/tenant/users', [
        'name' => 'Wrong Role',
        'email' => 'wrong-role@example.test',
    ])->assertForbidden();
});

test('trial conversion preserves trial history and creates an audited standard subscription', function () {
    Carbon::setTestNow('2026-10-08 10:00:00');
    [$tenant, , $trial] = makeTrialTenant('active', now()->subDay(), now()->addDays(13));
    $originalEnd = $trial->ends_at;
    $platform = User::factory()->superAdmin()->create();
    $standardPackage = Package::create([
        'name' => 'Converted Standard',
        'slug' => 'converted-standard',
        'price_monthly' => 100,
        'max_users' => 50,
        'features' => ['training'],
        'includes_all_modules' => true,
        'is_active' => true,
        'is_free' => false,
    ]);

    $standard = DB::transaction(fn () => app(SubscriptionConversionService::class)
        ->convert($tenant, $standardPackage, $platform));

    expect($trial->fresh()->status)->toBe('cancelled')
        ->and($trial->fresh()->ends_at?->equalTo($originalEnd))->toBeTrue()
        ->and($standard->kind)->toBe('standard')
        ->and($standard->status)->toBe('active')
        ->and(AuditLog::where('tenant_id', $tenant->id)->where('action', 'trial.converted')->count())->toBe(1);
});
