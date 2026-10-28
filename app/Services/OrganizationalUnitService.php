<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\OrganizationalUnit;
use App\Models\OrganizationalUnitMembership;
use App\Models\User;
use App\Support\Audit\Audit;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OrganizationalUnitService
{
    /** @return list<array<string, mixed>> */
    public function units(User $actor, ?string $search = null, ?string $status = null): array
    {
        $tenantId = $this->tenantId($actor);
        $query = OrganizationalUnit::query()->where('tenant_id', $tenantId)->withCount('memberships');
        if ($search !== null && trim($search) !== '') {
            $term = trim($search);
            $query->where(fn ($builder) => $builder->where('name', 'ilike', '%'.$term.'%')->orWhere('code', 'ilike', '%'.$term.'%'));
        }
        if ($status === 'active') {
            $query->where('is_active', true);
        } elseif ($status === 'inactive') {
            $query->where('is_active', false);
        }

        return $query->orderByDesc('is_active')->orderBy('name')->get()->map(fn (OrganizationalUnit $unit): array => $this->unitProjection($unit))->all();
    }

    /** @return list<array<string, mixed>> */
    public function members(User $actor, ?string $search = null, ?string $unit = null): array
    {
        $tenantId = $this->tenantId($actor);
        $query = User::query()
            ->where('tenant_id', $tenantId)
            ->where('role', UserRole::User)
            ->with('organizationalUnitMembership.organizationalUnit');
        if ($search !== null && trim($search) !== '') {
            $term = trim($search);
            $query->where(fn ($builder) => $builder->where('name', 'ilike', '%'.$term.'%')->orWhere('email', 'ilike', '%'.$term.'%'));
        }
        if ($unit === 'unassigned') {
            $query->whereDoesntHave('organizationalUnitMembership');
        } elseif ($unit !== null && ctype_digit($unit)) {
            $unitId = (int) $unit;
            $query->whereHas('organizationalUnitMembership', fn ($membership) => $membership->where('organizational_unit_id', $unitId));
        }

        return $query->orderBy('name')->get(['id', 'tenant_id', 'name', 'email', 'is_active'])->map(function (User $user): array {
            $membership = $user->organizationalUnitMembership;
            $unit = $membership?->organizationalUnit;

            return [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'is_active' => (bool) $user->is_active,
                'membership_id' => $membership?->id,
                'organizational_unit' => $unit ? $this->unitProjection($unit) : null,
            ];
        })->all();
    }

    /** @param array{code: string, name: string, description?: ?string} $attributes */
    public function create(User $actor, array $attributes): OrganizationalUnit
    {
        $tenantId = $this->tenantId($actor);
        $validated = Validator::make($attributes, [
            'code' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('organizational_units', 'code')->where('tenant_id', $tenantId)],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
        ], ['code.unique' => 'Kode Unit sudah digunakan di organisasi ini.'])->validate();

        try {
            $unit = OrganizationalUnit::query()->create([...$validated, 'tenant_id' => $tenantId, 'is_active' => true]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => 'Kode Unit sudah digunakan di organisasi ini.']);
        }
        Audit::logAs($actor, 'organizational_unit.created', $unit, ['code' => $unit->code, 'name' => $unit->name]);

        return $unit;
    }

    /** @param array{name: string, description?: ?string} $attributes */
    public function update(User $actor, int $unitId, array $attributes): OrganizationalUnit
    {
        $tenantId = $this->tenantId($actor);
        $validated = Validator::make($attributes, [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
        ])->validate();

        return DB::transaction(function () use ($actor, $tenantId, $unitId, $validated): OrganizationalUnit {
            $unit = OrganizationalUnit::query()->where('tenant_id', $tenantId)->whereKey($unitId)->lockForUpdate()->firstOrFail();
            $before = $unit->only(['name', 'description']);
            $unit->update($validated);
            Audit::logAs($actor, 'organizational_unit.updated', $unit, ['before' => $before, 'after' => $unit->only(['name', 'description'])]);

            return $unit->fresh();
        }, 3);
    }

    public function setActive(User $actor, int $unitId, bool $active): OrganizationalUnit
    {
        $tenantId = $this->tenantId($actor);

        return DB::transaction(function () use ($actor, $tenantId, $unitId, $active): OrganizationalUnit {
            $unit = OrganizationalUnit::query()->where('tenant_id', $tenantId)->whereKey($unitId)->lockForUpdate()->firstOrFail();
            if ((bool) $unit->is_active === $active) {
                return $unit;
            }
            $unit->update(['is_active' => $active]);
            Audit::logAs($actor, $active ? 'organizational_unit.reactivated' : 'organizational_unit.deactivated', $unit, [
                'member_count' => $unit->memberships()->count(),
            ]);

            return $unit->fresh();
        }, 3);
    }

    public function assign(User $actor, int $userId, int $unitId): OrganizationalUnitMembership
    {
        $tenantId = $this->tenantId($actor);

        return DB::transaction(function () use ($actor, $tenantId, $userId, $unitId): OrganizationalUnitMembership {
            $user = User::query()->where('tenant_id', $tenantId)->whereKey($userId)->where('role', UserRole::User)->where('is_active', true)->whereNull('deleted_at')->lockForUpdate()->first();
            if (! $user) {
                throw ValidationException::withMessages(['user_id' => 'User tidak tersedia atau berasal dari tenant lain.']);
            }
            $unit = OrganizationalUnit::query()->where('tenant_id', $tenantId)->whereKey($unitId)->lockForUpdate()->first();
            if (! $unit) {
                throw ValidationException::withMessages(['organizational_unit_id' => 'Unit organisasi tidak tersedia atau berasal dari tenant lain.']);
            }
            if (! $unit->is_active) {
                throw ValidationException::withMessages(['organizational_unit_id' => 'Unit organisasi ini tidak aktif.']);
            }

            $membership = OrganizationalUnitMembership::query()->where('tenant_id', $tenantId)->where('user_id', $user->id)->lockForUpdate()->first();
            if ($membership && $membership->organizational_unit_id === $unit->id) {
                return $membership;
            }
            $previousUnitId = $membership?->organizational_unit_id;
            if ($membership) {
                $membership->update(['organizational_unit_id' => $unit->id]);
                $action = 'organizational_unit.membership_changed';
            } else {
                $membership = OrganizationalUnitMembership::query()->create([
                    'tenant_id' => $tenantId,
                    'organizational_unit_id' => $unit->id,
                    'user_id' => $user->id,
                ]);
                $action = 'organizational_unit.membership_assigned';
            }
            Audit::logAs($actor, $action, $membership, [
                'user_id' => $user->id,
                'from_organizational_unit_id' => $previousUnitId,
                'to_organizational_unit_id' => $unit->id,
            ]);

            return $membership->fresh();
        }, 3);
    }

    public function remove(User $actor, int $userId): void
    {
        $tenantId = $this->tenantId($actor);
        DB::transaction(function () use ($actor, $tenantId, $userId): void {
            $user = User::query()->where('tenant_id', $tenantId)->whereKey($userId)->where('role', UserRole::User)->lockForUpdate()->first();
            if (! $user) {
                throw ValidationException::withMessages(['user_id' => 'User tidak tersedia atau berasal dari tenant lain.']);
            }
            $membership = OrganizationalUnitMembership::query()->where('tenant_id', $tenantId)->where('user_id', $user->id)->lockForUpdate()->first();
            if (! $membership) {
                return;
            }
            $unitId = $membership->organizational_unit_id;
            Audit::logAs($actor, 'organizational_unit.membership_removed', $membership, ['user_id' => $user->id, 'from_organizational_unit_id' => $unitId]);
            $membership->delete();
        }, 3);
    }

    private function tenantId(User $actor): string
    {
        abort_unless($actor->is_active && ! $actor->trashed() && $actor->role === UserRole::TenantAdmin && $actor->tenant_id !== null, 403);

        return $actor->tenant_id;
    }

    /** @return array<string, mixed> */
    private function unitProjection(OrganizationalUnit $unit): array
    {
        return [
            'id' => $unit->id,
            'code' => $unit->code,
            'name' => $unit->name,
            'description' => $unit->description,
            'is_active' => (bool) $unit->is_active,
            'member_count' => (int) ($unit->memberships_count ?? 0),
        ];
    }
}
