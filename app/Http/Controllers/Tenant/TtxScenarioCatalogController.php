<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Tabletop\ExerciseCapabilityCatalog;
use App\Http\Controllers\Controller;
use App\Models\TtxScenarioTemplate;
use App\Services\ExpiredTrialAccess;
use App\Services\TenantEntitlement;
use App\Services\TtxScenarioCatalogService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class TtxScenarioCatalogController extends Controller
{
    public function index(Request $request): Response|RedirectResponse
    {
        $this->authorizeTenant($request);
        if ($redirect = app(ExpiredTrialAccess::class)->redirectBlockedGet($request)) {
            return $redirect;
        }

        return Inertia::render('Tenant/Ttx/Scenarios/Index', [
            'scenarios' => TtxScenarioTemplate::query()
                ->where('status', 'published')
                ->whereNotNull('current_published_revision_id')
                ->with(['currentPublishedRevision.injects' => fn ($query) => $query->where('status', 'active')])
                ->orderBy('title')
                ->get(['id', 'title', 'status', 'current_published_revision_id'])
                ->map(fn (TtxScenarioTemplate $template): array => [
                    'id' => $template->id,
                    'title' => $template->currentPublishedRevision->title,
                    'scenario' => $template->currentPublishedRevision->scenario,
                    'capability_codes' => $template->currentPublishedRevision->capability_codes,
                    'active_inject_count' => $template->currentPublishedRevision->injects->count(),
                ]),
            'capabilities' => ExerciseCapabilityCatalog::catalog(),
        ]);
    }

    public function instantiate(Request $request, TtxScenarioTemplate $template, TtxScenarioCatalogService $catalog): RedirectResponse
    {
        $this->authorizeTenant($request);
        abort_unless($template->status === 'published', 404);
        $exercise = $catalog->instantiate($request->user(), $template);

        return redirect()->route('tenant.ttx.exercises.show', $exercise)->with('success', 'Exercise organisasi berhasil dibuat dan kini tersedia untuk Session. Pastikan Playbook aktif tersedia sebelum membuat Session.');
    }

    private function authorizeTenant(Request $request): void
    {
        $user = $request->user();
        abort_unless($user->is_active && $user->isTenantAdmin() && $user->tenant_id !== null
            && $user->tenant && app(TenantEntitlement::class)->hasFeature($user->tenant, 'ttx'), 403);
    }
}
