<?php

use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

test('trial package manifest and subscription lifecycle constraints are canonical', function () {
    $trial = Package::where('slug', 'trial')->sole();

    expect($trial->name)->toBe('Trial')
        ->and($trial->max_users)->toBe(5)
        ->and($trial->is_free)->toBeFalse()
        ->and($trial->is_active)->toBeTrue()
        ->and($trial->includes_all_modules)->toBeTrue()
        ->and($trial->features)->toBe([
            'training',
            'case_studies',
            'ttx',
            'ctf',
            'phishing',
            'reports_export',
        ]);

    $tenant = Tenant::factory()->create();

    Subscription::create([
        'tenant_id' => $tenant->id,
        'package_id' => $trial->id,
        'kind' => 'trial',
        'status' => 'pending_verification',
        'started_at' => null,
        'ends_at' => null,
    ]);

    expect(fn () => Subscription::create([
        'tenant_id' => $tenant->id,
        'package_id' => $trial->id,
        'kind' => 'trial',
        'status' => 'pending_verification',
        'started_at' => null,
        'ends_at' => null,
    ]))->toThrow(QueryException::class);

});

test('active trial requires a valid bounded lifecycle', function () {
    $trial = Package::where('slug', 'trial')->sole();
    $otherTenant = Tenant::factory()->create();

    expect(fn () => Subscription::create([
        'tenant_id' => $otherTenant->id,
        'package_id' => $trial->id,
        'kind' => 'trial',
        'status' => 'active',
        'started_at' => null,
        'ends_at' => null,
    ]))->toThrow(QueryException::class);
});

test('package course rls includes current subscription lifecycle bounds', function () {
    $owner = DB::connection('pgsql_owner');
    $policy = $owner->table('pg_policies')
        ->where('schemaname', 'public')
        ->where('tablename', 'package_course')
        ->where('policyname', 'package_course_select_policy')
        ->value('qual');

    expect($policy)->toContain("subscription.status)::text = 'active'::text")
        ->and($policy)->toContain('subscription.started_at <= CURRENT_TIMESTAMP')
        ->and($policy)->toContain('subscription.ends_at IS NULL')
        ->and($policy)->toContain('subscription.ends_at > CURRENT_TIMESTAMP');
});

test('tenant onboarding state and one pending request invariant exist', function () {
    expect(Schema::hasColumn('tenants', 'onboarding_completed_at'))->toBeTrue();

    $definition = DB::connection('pgsql_owner')->table('pg_indexes')
        ->where('schemaname', 'public')
        ->where('tablename', 'package_requests')
        ->where('indexname', 'package_requests_one_pending_per_tenant')
        ->value('indexdef');

    expect($definition)->toContain('UNIQUE')
        ->and($definition)->toContain("WHERE ((status)::text = 'pending'::text)");
});
