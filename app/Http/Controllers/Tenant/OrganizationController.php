<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\OrganizationalUnitService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class OrganizationController extends Controller
{
    public function __construct(private readonly OrganizationalUnitService $organization) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'tab' => ['nullable', 'in:units,members'],
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'in:active,inactive'],
            'unit' => ['nullable', 'string', 'max:30'],
        ]);
        $actor = $request->user();
        $tab = $filters['tab'] ?? 'units';
        $units = $this->organization->units($actor, $tab === 'units' ? ($filters['search'] ?? null) : null, $filters['status'] ?? null);
        $members = $this->organization->members($actor, $tab === 'members' ? ($filters['search'] ?? null) : null, $filters['unit'] ?? null);
        $allMembers = $this->organization->members($actor);

        return Inertia::render('Tenant/Organization/Index', [
            'units' => $units,
            'members' => $members,
            'activeUnits' => array_values(array_filter($this->organization->units($actor, null, 'active'), fn (array $unit): bool => $unit['is_active'])),
            'filters' => [
                'tab' => $tab,
                'search' => $filters['search'] ?? '',
                'status' => $filters['status'] ?? '',
                'unit' => $filters['unit'] ?? '',
            ],
            'counts' => [
                'units' => count($this->organization->units($actor)),
                'members' => count($allMembers),
                'unassigned' => count(array_filter($allMembers, fn (array $member): bool => $member['organizational_unit'] === null)),
            ],
        ]);
    }

    public function storeUnit(Request $request): RedirectResponse
    {
        $this->organization->create($request->user(), $request->validate($this->unitCreateRules()));

        return back()->with('success', 'Unit organisasi berhasil ditambahkan.');
    }

    public function updateUnit(Request $request, int $unit): RedirectResponse
    {
        $this->organization->update($request->user(), $unit, $request->validate($this->unitUpdateRules()));

        return back()->with('success', 'Unit organisasi berhasil diperbarui.');
    }

    public function setUnitStatus(Request $request, int $unit): RedirectResponse
    {
        $validated = $request->validate(['is_active' => ['required', 'boolean']]);
        $this->organization->setActive($request->user(), $unit, (bool) $validated['is_active']);

        return back()->with('success', $validated['is_active'] ? 'Unit organisasi diaktifkan kembali.' : 'Unit organisasi dinonaktifkan. Keanggotaan yang ada tetap dipertahankan.');
    }

    public function assignMembership(Request $request, User $user): RedirectResponse
    {
        $validated = $request->validate(['organizational_unit_id' => ['required', 'integer', 'min:1']]);
        $this->organization->assign($request->user(), $user->id, (int) $validated['organizational_unit_id']);

        return back()->with('success', 'Keanggotaan Unit berhasil diperbarui.');
    }

    public function removeMembership(Request $request, User $user): RedirectResponse
    {
        $this->organization->remove($request->user(), $user->id);

        return back()->with('success', 'Keanggotaan Unit dihapus. Learner kini berstatus Unassigned.');
    }

    private function unitCreateRules(): array
    {
        return ['code' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'], ...$this->unitUpdateRules()];
    }

    private function unitUpdateRules(): array
    {
        return ['name' => ['required', 'string', 'max:255'], 'description' => ['nullable', 'string']];
    }
}
