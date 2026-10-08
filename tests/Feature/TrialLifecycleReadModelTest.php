<?php

use App\Models\Package;
use App\Models\PackageRequest;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TrialLifecycleReadModel;
use Illuminate\Support\Carbon;

function lifecycleTrial(int $secondsRemaining): array
{
    $tenant = Tenant::factory()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $subscription = Subscription::create([
        'tenant_id' => $tenant->id,
        'package_id' => Package::where('slug', 'trial')->sole()->id,
        'kind' => 'trial',
        'status' => 'active',
        'started_at' => now()->subDay(),
        'ends_at' => now()->addSeconds($secondsRemaining),
    ]);

    return [$tenant, $admin, $subscription];
}

test('trial lifecycle computes authoritative remaining days', function (int $seconds, int $days, string $state) {
    Carbon::setTestNow('2026-10-08 10:00:00');
    [$tenant] = lifecycleTrial($seconds);

    $payload = app(TrialLifecycleReadModel::class)->forTenant($tenant);

    expect($payload['subscription_type'])->toBe('trial')
        ->and($payload['lifecycle_state'])->toBe($state)
        ->and($payload['days_remaining'])->toBe($days)
        ->and($payload['package_name'])->toBe('Trial')
        ->and($payload)->not->toHaveKeys(['id', 'tenant_id', 'package_id', 'status']);
})->with([
    '14 days' => [14 * 86400, 14, 'active'],
    '7 days' => [7 * 86400, 7, 'active'],
    '3 days' => [3 * 86400, 3, 'active'],
    '1 day' => [86400, 1, 'active'],
    'less than 24 hours' => [3600, 1, 'active'],
    'one second before' => [1, 1, 'active'],
    'exact expiry' => [0, 0, 'expired'],
    'after expiry' => [-1, 0, 'expired'],
]);

test('lifecycle reports capacity and pending request without internal ids', function () {
    [$tenant, $admin] = lifecycleTrial(14 * 86400);
    User::factory()->count(2)->create(['tenant_id' => $tenant->id]);
    $pro = Package::create(['name' => 'Pro Review', 'slug' => 'pro-review', 'price_monthly' => 100, 'max_users' => 50, 'is_active' => true]);
    PackageRequest::create([
        'tenant_id' => $tenant->id,
        'package_id' => $pro->id,
        'status' => 'pending',
        'requested_by' => $admin->id,
        'note' => 'Butuh kapasitas tambahan',
    ]);

    $payload = app(TrialLifecycleReadModel::class)->forTenant($tenant);

    expect($payload['users_used'])->toBe(3)
        ->and($payload['user_limit'])->toBe(5)
        ->and($payload['pending_request']['package_name'])->toBe('Pro Review')
        ->and($payload['pending_request'])->not->toHaveKeys(['id', 'tenant_id', 'package_id']);
});

test('converted standard subscription supersedes historical trial', function () {
    [$tenant] = lifecycleTrial(-1);
    Subscription::where('tenant_id', $tenant->id)->update(['status' => 'cancelled']);
    $standardPackage = Package::create(['name' => 'Standard Active', 'slug' => 'standard-active', 'price_monthly' => 100, 'max_users' => 25, 'is_active' => true]);
    Subscription::create([
        'tenant_id' => $tenant->id,
        'package_id' => $standardPackage->id,
        'kind' => 'standard',
        'status' => 'active',
        'started_at' => now(),
    ]);

    $payload = app(TrialLifecycleReadModel::class)->forTenant($tenant);

    expect($payload['subscription_type'])->toBe('standard')
        ->and($payload['lifecycle_state'])->toBe('active')
        ->and($payload['package_name'])->toBe('Standard Active')
        ->and($payload['days_remaining'])->toBeNull();
});
