<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\OrganizationalUnitMembership;
use App\Models\Tenant;
use App\Models\User;
use App\Services\OrganizationalUnitService;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

function organizationalServiceFixture(): array
{
    $tenant = Tenant::factory()->create();
    $foreignTenant = Tenant::factory()->create();
    $admin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::TenantAdmin, 'is_active' => true]);
    $foreignAdmin = User::factory()->create(['tenant_id' => $foreignTenant->id, 'role' => UserRole::TenantAdmin, 'is_active' => true]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::User, 'is_active' => true]);
    $foreignLearner = User::factory()->create(['tenant_id' => $foreignTenant->id, 'role' => UserRole::User, 'is_active' => true]);

    return compact('tenant', 'foreignTenant', 'admin', 'foreignAdmin', 'learner', 'foreignLearner');
}

test('Tenant Admin manages own Unit lifecycle with stable code and audit events', function () {
    $fixture = organizationalServiceFixture();
    $service = app(OrganizationalUnitService::class);
    $unit = $service->create($fixture['admin'], ['code' => 'finance', 'name' => 'Finance', 'description' => 'Payment operations']);
    $service->update($fixture['admin'], $unit->id, ['name' => 'Finance & Treasury', 'description' => 'Financial operations']);
    $service->setActive($fixture['admin'], $unit->id, false);
    $service->setActive($fixture['admin'], $unit->id, true);

    expect($unit->fresh()->code)->toBe('finance')
        ->and($unit->fresh()->name)->toBe('Finance & Treasury')
        ->and(AuditLog::query()->whereIn('action', [
            'organizational_unit.created', 'organizational_unit.updated', 'organizational_unit.deactivated', 'organizational_unit.reactivated',
        ])->count())->toBe(4);
});

test('learner inactive admin and Platform Admin cannot manage tenant Organization', function (string $kind) {
    $fixture = organizationalServiceFixture();
    $actor = match ($kind) {
        'learner' => $fixture['learner'],
        'inactive' => User::factory()->create(['tenant_id' => $fixture['tenant']->id, 'role' => UserRole::TenantAdmin, 'is_active' => false]),
        default => User::factory()->superAdmin()->create(),
    };

    expect(fn () => app(OrganizationalUnitService::class)->create($actor, ['code' => 'denied', 'name' => 'Denied']))->toThrow(HttpException::class);
})->with(['learner', 'inactive', 'platform']);

test('membership assign move and remove is tenant authoritative and audited', function () {
    $fixture = organizationalServiceFixture();
    $service = app(OrganizationalUnitService::class);
    $finance = $service->create($fixture['admin'], ['code' => 'finance', 'name' => 'Finance']);
    $operations = $service->create($fixture['admin'], ['code' => 'operations', 'name' => 'Operations']);

    $assigned = $service->assign($fixture['admin'], $fixture['learner']->id, $finance->id);
    $moved = $service->assign($fixture['admin'], $fixture['learner']->id, $operations->id);
    expect($assigned->id)->toBe($moved->id)
        ->and(OrganizationalUnitMembership::query()->where('user_id', $fixture['learner']->id)->count())->toBe(1)
        ->and($moved->organizational_unit_id)->toBe($operations->id);

    $service->remove($fixture['admin'], $fixture['learner']->id);
    expect(OrganizationalUnitMembership::query()->where('user_id', $fixture['learner']->id)->exists())->toBeFalse()
        ->and(AuditLog::query()->whereIn('action', [
            'organizational_unit.membership_assigned', 'organizational_unit.membership_changed', 'organizational_unit.membership_removed',
        ])->count())->toBe(3);
});

test('membership rejects foreign users foreign Units and inactive Units', function () {
    $fixture = organizationalServiceFixture();
    $service = app(OrganizationalUnitService::class);
    $unit = $service->create($fixture['admin'], ['code' => 'finance', 'name' => 'Finance']);
    $foreignUnit = $service->create($fixture['foreignAdmin'], ['code' => 'foreign', 'name' => 'Foreign']);

    expect(fn () => $service->assign($fixture['admin'], $fixture['foreignLearner']->id, $unit->id))->toThrow(ValidationException::class)
        ->and(fn () => $service->assign($fixture['admin'], $fixture['learner']->id, $foreignUnit->id))->toThrow(ValidationException::class);

    $service->setActive($fixture['admin'], $unit->id, false);
    expect(fn () => $service->assign($fixture['admin'], $fixture['learner']->id, $unit->id))->toThrow(ValidationException::class);
});

test('Organization queries search and filter own tenant only', function () {
    $fixture = organizationalServiceFixture();
    $service = app(OrganizationalUnitService::class);
    $finance = $service->create($fixture['admin'], ['code' => 'finance', 'name' => 'Finance']);
    $service->create($fixture['foreignAdmin'], ['code' => 'foreign', 'name' => 'Foreign']);
    $service->assign($fixture['admin'], $fixture['learner']->id, $finance->id);

    expect($service->units($fixture['admin'], 'Fin', 'active'))->toHaveCount(1)
        ->and($service->members($fixture['admin'], $fixture['learner']->email, (string) $finance->id))->toHaveCount(1)
        ->and($service->members($fixture['admin'], null, 'unassigned'))->toHaveCount(0);
});
