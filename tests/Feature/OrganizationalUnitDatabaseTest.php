<?php

use App\Enums\UserRole;
use App\Models\OrganizationalUnit;
use App\Models\OrganizationalUnitMembership;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function organizationalDatabaseFixture(): array
{
    $tenant = Tenant::factory()->create();
    $foreignTenant = Tenant::factory()->create();
    $admin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::TenantAdmin]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::User]);
    $foreignLearner = User::factory()->create(['tenant_id' => $foreignTenant->id, 'role' => UserRole::User]);
    $unit = OrganizationalUnit::create(['tenant_id' => $tenant->id, 'code' => 'finance', 'name' => 'Finance', 'is_active' => true]);
    $foreignUnit = OrganizationalUnit::create(['tenant_id' => $foreignTenant->id, 'code' => 'finance', 'name' => 'Finance', 'is_active' => true]);

    return compact('tenant', 'foreignTenant', 'admin', 'learner', 'foreignLearner', 'unit', 'foreignUnit');
}

test('organizational Unit identity is tenant scoped normalized and immutable', function () {
    $fixture = organizationalDatabaseFixture();

    expect($fixture['unit']->code)->toBe('finance')
        ->and($fixture['foreignUnit']->code)->toBe('finance')
        ->and(fn () => OrganizationalUnit::create(['tenant_id' => $fixture['tenant']->id, 'code' => 'finance', 'name' => 'Duplicate']))->toThrow(QueryException::class)
        ->and(fn () => OrganizationalUnit::create(['tenant_id' => $fixture['tenant']->id, 'code' => 'Not Normalized', 'name' => 'Invalid']))->toThrow(QueryException::class)
        ->and(fn () => $fixture['unit']->update(['code' => 'treasury']))->toThrow(QueryException::class);
});

test('membership enforces one Unit and exact tenant ancestry', function () {
    $fixture = organizationalDatabaseFixture();
    OrganizationalUnitMembership::create([
        'tenant_id' => $fixture['tenant']->id,
        'organizational_unit_id' => $fixture['unit']->id,
        'user_id' => $fixture['learner']->id,
    ]);
    $otherUnit = OrganizationalUnit::create(['tenant_id' => $fixture['tenant']->id, 'code' => 'operations', 'name' => 'Operations']);

    expect(fn () => OrganizationalUnitMembership::create(['tenant_id' => $fixture['tenant']->id, 'organizational_unit_id' => $otherUnit->id, 'user_id' => $fixture['learner']->id]))->toThrow(QueryException::class)
        ->and(fn () => OrganizationalUnitMembership::create(['tenant_id' => $fixture['tenant']->id, 'organizational_unit_id' => $fixture['foreignUnit']->id, 'user_id' => $fixture['admin']->id]))->toThrow(QueryException::class)
        ->and(fn () => OrganizationalUnitMembership::create(['tenant_id' => $fixture['tenant']->id, 'organizational_unit_id' => $otherUnit->id, 'user_id' => $fixture['foreignLearner']->id]))->toThrow(QueryException::class);
});

test('inactive Unit preserves membership and rejects new assignment at database boundary', function () {
    $fixture = organizationalDatabaseFixture();
    $membership = OrganizationalUnitMembership::create(['tenant_id' => $fixture['tenant']->id, 'organizational_unit_id' => $fixture['unit']->id, 'user_id' => $fixture['learner']->id]);
    $fixture['unit']->update(['is_active' => false]);
    expect($membership->fresh())->not->toBeNull();

    $fixture['unit']->update(['is_active' => true]);
    $reactivatedUser = User::factory()->create(['tenant_id' => $fixture['tenant']->id, 'role' => UserRole::User]);
    expect(fn () => OrganizationalUnitMembership::create(['tenant_id' => $fixture['tenant']->id, 'organizational_unit_id' => $fixture['unit']->id, 'user_id' => $reactivatedUser->id]))->not->toThrow(QueryException::class);

    $fixture['unit']->update(['is_active' => false]);
    $blockedUser = User::factory()->create(['tenant_id' => $fixture['tenant']->id, 'role' => UserRole::User]);
    expect(fn () => OrganizationalUnitMembership::create(['tenant_id' => $fixture['tenant']->id, 'organizational_unit_id' => $fixture['unit']->id, 'user_id' => $blockedUser->id]))->toThrow(QueryException::class);
});

test('organizational tables enable RLS with narrow awareness app grants', function () {
    $tables = ['organizational_units', 'organizational_unit_memberships'];
    foreach ($tables as $table) {
        $state = DB::connection('pgsql_owner')->selectOne('SELECT relrowsecurity FROM pg_class WHERE oid = ?::regclass', [$table]);
        expect((bool) $state->relrowsecurity)->toBeTrue();
    }

    $unitDelete = DB::connection('pgsql_owner')->selectOne("SELECT has_table_privilege('awareness_app', 'organizational_units', 'DELETE') AS allowed");
    $membershipDelete = DB::connection('pgsql_owner')->selectOne("SELECT has_table_privilege('awareness_app', 'organizational_unit_memberships', 'DELETE') AS allowed");
    expect((bool) $unitDelete->allowed)->toBeFalse()
        ->and((bool) $membershipDelete->allowed)->toBeTrue();
});
