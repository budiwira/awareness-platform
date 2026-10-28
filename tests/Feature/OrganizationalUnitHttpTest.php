<?php

use App\Enums\UserRole;
use App\Models\OrganizationalUnit;
use App\Models\OrganizationalUnitMembership;
use App\Models\Tenant;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('Tenant Admin manages Units and memberships through one Organization surface', function () {
    $tenant = Tenant::factory()->create();
    $admin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::TenantAdmin, 'is_active' => true]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::User, 'is_active' => true]);

    $this->actingAs($admin)->get(route('tenant.organization.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Tenant/Organization/Index')
        ->where('counts.members', 1)
        ->where('counts.unassigned', 1)
    );
    $this->actingAs($admin)->post(route('tenant.organization.units.store'), ['code' => 'finance', 'name' => 'Finance', 'description' => 'Financial operations'])->assertRedirect();
    $unit = OrganizationalUnit::query()->where('tenant_id', $tenant->id)->where('code', 'finance')->firstOrFail();
    $this->actingAs($admin)->patch(route('tenant.organization.units.update', $unit->id), ['name' => 'Finance & Treasury', 'description' => 'Updated'])->assertRedirect();
    $this->actingAs($admin)->put(route('tenant.organization.members.update', $learner), ['organizational_unit_id' => $unit->id])->assertRedirect();
    expect(OrganizationalUnitMembership::query()->where('user_id', $learner->id)->value('organizational_unit_id'))->toBe($unit->id);
    $this->actingAs($admin)->delete(route('tenant.organization.members.destroy', $learner))->assertRedirect();
    expect(OrganizationalUnitMembership::query()->where('user_id', $learner->id)->exists())->toBeFalse();
});

test('Organization HTTP rejects foreign ancestry and inactive Unit assignment', function () {
    $tenant = Tenant::factory()->create();
    $foreign = Tenant::factory()->create();
    $admin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::TenantAdmin]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::User]);
    $foreignLearner = User::factory()->create(['tenant_id' => $foreign->id, 'role' => UserRole::User]);
    $unit = OrganizationalUnit::create(['tenant_id' => $tenant->id, 'code' => 'finance', 'name' => 'Finance', 'is_active' => false]);
    $foreignUnit = OrganizationalUnit::create(['tenant_id' => $foreign->id, 'code' => 'foreign', 'name' => 'Foreign']);

    $this->actingAs($admin)->put(route('tenant.organization.members.update', $learner), ['organizational_unit_id' => $unit->id])->assertSessionHasErrors('organizational_unit_id');
    $this->actingAs($admin)->put(route('tenant.organization.members.update', $learner), ['organizational_unit_id' => $foreignUnit->id])->assertSessionHasErrors('organizational_unit_id');
    $this->actingAs($admin)->put(route('tenant.organization.members.update', $foreignLearner), ['organizational_unit_id' => $unit->id])->assertSessionHasErrors('user_id');
});

test('Learner Platform Admin and inactive Tenant Admin cannot access Organization routes', function (string $kind) {
    $tenant = Tenant::factory()->create();
    $actor = match ($kind) {
        'learner' => User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::User, 'is_active' => true]),
        'inactive' => User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::TenantAdmin, 'is_active' => false]),
        default => User::factory()->superAdmin()->create(),
    };

    $this->actingAs($actor)->get(route('tenant.organization.index'))->assertForbidden();
})->with(['learner', 'inactive', 'platform']);
