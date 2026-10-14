<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\StoreTtxPlaybookRequest;
use App\Http\Requests\Tenant\UpdateTtxPlaybookRequest;
use App\Models\TtxPlaybook;
use App\Models\TtxRunbook;
use App\Services\ExpiredTrialAccess;
use App\Services\TenantEntitlement;
use App\Services\TtxPlaybookService;
use App\Support\Audit\Audit;
use Illuminate\Http\Request;
use Inertia\Inertia;

class TtxController extends Controller
{
    public function index(Request $request)
    {
        if ($redirect = app(ExpiredTrialAccess::class)->redirectBlockedGet($request)) {
            return $redirect;
        }
        $tenant = $request->user()->tenant;
        $entitlement = app(TenantEntitlement::class);
        if (! $tenant || ! $entitlement->hasFeature($tenant, 'ttx')) {
            return Inertia::render('Shared/FeatureLocked', [
                'title' => 'Fitur TTX Terkunci',
                'message' => 'Organisasi Anda belum mengaktifkan fitur Tabletop Exercise.',
                'cta' => 'Ajukan Upgrade',
            ])->toResponse($request)->setStatusCode(403);
        }

        $tenantId = $request->user()->tenant_id;

        $playbooks = TtxPlaybook::where('tenant_id', $tenantId)->orderBy('title')->get();
        $runbooks = TtxRunbook::where('tenant_id', $tenantId)->orderBy('title')->get();

        return Inertia::render('Tenant/Ttx/Index', [
            'playbooks' => $playbooks,
            'runbooks' => $runbooks,
        ]);
    }

    public function showPlaybook(Request $request, TtxPlaybook $playbook)
    {
        abort_unless($playbook->tenant_id === $request->user()->tenant_id, 403);
        if ($redirect = app(ExpiredTrialAccess::class)->redirectBlockedGet($request)) {
            return $redirect;
        }
        $tenant = $request->user()->tenant;
        $entitlement = app(TenantEntitlement::class);
        if (! $tenant || ! $entitlement->hasFeature($tenant, 'ttx')) {
            abort(403, 'Organisasi Anda belum mengaktifkan fitur TTX.');
        }

        if ($playbook->tenant_id !== $request->user()->tenant_id) {
            abort(403);
        }

        return Inertia::render('Tenant/Ttx/PlaybookShow', [
            'playbook' => $playbook,
        ]);
    }

    public function showRunbook(Request $request, TtxRunbook $runbook)
    {
        abort_unless($runbook->tenant_id === $request->user()->tenant_id, 403);
        if ($redirect = app(ExpiredTrialAccess::class)->redirectBlockedGet($request)) {
            return $redirect;
        }
        $tenant = $request->user()->tenant;
        $entitlement = app(TenantEntitlement::class);
        if (! $tenant || ! $entitlement->hasFeature($tenant, 'ttx')) {
            abort(403, 'Organisasi Anda belum mengaktifkan fitur TTX.');
        }

        if ($runbook->tenant_id !== $request->user()->tenant_id) {
            abort(403);
        }

        return Inertia::render('Tenant/Ttx/RunbookShow', [
            'runbook' => $runbook,
        ]);
    }

    public function storePlaybook(StoreTtxPlaybookRequest $request, TtxPlaybookService $service)
    {
        $validated = $request->validated();
        $service->create($request->user(), $validated, $validated['request_id']);

        return redirect()->route('tenant.ttx.index')->with('success', 'Playbook tersimpan.');
    }

    public function updatePlaybook(UpdateTtxPlaybookRequest $request, TtxPlaybook $playbook, TtxPlaybookService $service)
    {
        $changed = $service->update($request->user(), $playbook, $request->validated());

        return redirect()->route('tenant.ttx.playbooks.show', $playbook)
            ->with('success', $changed ? 'Playbook diperbarui.' : 'Tidak ada perubahan pada Playbook.');
    }

    public function deactivatePlaybook(Request $request, TtxPlaybook $playbook, TtxPlaybookService $service)
    {
        $changed = $service->setActive($request->user(), $playbook, false);

        return redirect()->route('tenant.ttx.playbooks.show', $playbook)
            ->with('success', $changed ? 'Playbook dinonaktifkan untuk Session baru.' : 'Playbook sudah nonaktif.');
    }

    public function reactivatePlaybook(Request $request, TtxPlaybook $playbook, TtxPlaybookService $service)
    {
        $changed = $service->setActive($request->user(), $playbook, true);

        return redirect()->route('tenant.ttx.playbooks.show', $playbook)
            ->with('success', $changed ? 'Playbook aktif kembali dan tersedia untuk Session baru.' : 'Playbook sudah aktif.');
    }

    public function storeRunbook(Request $request)
    {
        $tenant = $request->user()->tenant;
        $entitlement = app(TenantEntitlement::class);
        if (! $tenant || ! $entitlement->hasFeature($tenant, 'ttx')) {
            abort(403, 'Organisasi Anda belum mengaktifkan fitur TTX.');
        }

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'steps' => ['nullable', 'string'],
        ]);

        // Setiap baris = satu langkah
        $steps = collect(explode("\n", $validated['steps'] ?? ''))
            ->map(fn ($s) => trim($s))
            ->filter(fn ($s) => $s !== '')
            ->values()
            ->all();

        $runbook = TtxRunbook::create([
            'tenant_id' => $request->user()->tenant_id,
            'title' => $validated['title'],
            'description' => $validated['description'] ?? null,
            'steps' => $steps,
            'is_active' => true,
        ]);

        Audit::log('ttx.runbook_created', $runbook, ['title' => $runbook->title]);

        return redirect()->route('tenant.ttx.index')->with('success', 'Runbook tersimpan.');
    }
}
