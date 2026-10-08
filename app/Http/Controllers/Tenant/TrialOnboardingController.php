<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\CompleteTrialOnboardingRequest;
use App\Models\Tenant;
use App\Support\Audit\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class TrialOnboardingController extends Controller
{
    public function show(Request $request): Response|RedirectResponse
    {
        $tenant = $this->trialTenant($request);

        if ($tenant->onboarding_completed_at !== null) {
            return redirect()->route('tenant.dashboard');
        }

        return Inertia::render('Tenant/TrialOnboarding', [
            'organizationName' => $tenant->name === 'SecurAware Workspace' ? '' : $tenant->name,
        ]);
    }

    public function store(CompleteTrialOnboardingRequest $request): RedirectResponse
    {
        $tenant = $this->trialTenant($request);
        $name = $request->validated('organization_name');

        DB::transaction(function () use ($tenant, $name, $request): void {
            $locked = Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();

            if ($locked->onboarding_completed_at !== null) {
                return;
            }

            $locked->forceFill([
                'name' => $name,
                'onboarding_completed_at' => now(),
            ])->save();

            Audit::logForTenant($locked->id, 'trial.onboarding_completed', $locked, [
                'changed_fields' => ['name', 'onboarding_completed_at'],
            ], $request->user());
        });

        return redirect()->route('tenant.dashboard')->with('success', 'Organisasi Anda siap menggunakan SecurAware.');
    }

    private function trialTenant(Request $request): Tenant
    {
        abort_unless($request->user()?->isTenantAdmin() && $request->user()->tenant_id !== null, 403);

        $tenant = Tenant::query()->find($request->user()->tenant_id);
        abort_unless($tenant?->subscriptions()->where('kind', 'trial')->exists(), 403);

        return $tenant;
    }
}
