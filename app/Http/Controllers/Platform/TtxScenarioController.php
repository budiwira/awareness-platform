<?php

namespace App\Http\Controllers\Platform;

use App\Domain\Tabletop\ExerciseCapabilityCatalog;
use App\Http\Controllers\Controller;
use App\Models\TtxScenarioRevisionInject;
use App\Models\TtxScenarioTemplate;
use App\Services\TtxScenarioCatalogService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class TtxScenarioController extends Controller
{
    public function index(): Response
    {
        Gate::authorize('viewAny', TtxScenarioTemplate::class);

        return Inertia::render('Platform/Ttx/Scenarios/Index', [
            'scenarios' => TtxScenarioTemplate::query()
                ->with(['currentPublishedRevision:id,scenario_template_id,revision_number,title,capability_codes',
                    'currentDraftRevision:id,scenario_template_id,revision_number,title,capability_codes'])
                ->orderByDesc('updated_at')
                ->get(['id', 'title', 'status', 'current_published_revision_id', 'current_draft_revision_id', 'updated_at'])
                ->map(function (TtxScenarioTemplate $template): array {
                    $title = $template->title;
                    $capabilityCodes = [];
                    if ($template->current_draft_revision_id !== null) {
                        $title = $template->currentDraftRevision->title;
                        $capabilityCodes = $template->currentDraftRevision->capability_codes ?? [];
                    } elseif ($template->current_published_revision_id !== null) {
                        $title = $template->currentPublishedRevision->title;
                        $capabilityCodes = $template->currentPublishedRevision->capability_codes ?? [];
                    }

                    return [
                        'id' => $template->id,
                        'title' => $title,
                        'status' => $template->status,
                        'capability_codes' => $capabilityCodes,
                        'published_revision_number' => $template->currentPublishedRevision?->revision_number,
                        'draft_revision_number' => $template->currentDraftRevision?->revision_number,
                        'updated_at' => $template->updated_at,
                    ];
                }),
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('create', TtxScenarioTemplate::class);

        return $this->editor(null);
    }

    public function store(Request $request, TtxScenarioCatalogService $catalog): RedirectResponse
    {
        Gate::authorize('create', TtxScenarioTemplate::class);
        $template = $catalog->createScenario($request->user(), $this->scenarioData($request));

        return redirect()->route('platform.ttx.scenarios.edit', $template)->with('success', 'Skenario dibuat sebagai Draft Revision 1.');
    }

    public function edit(TtxScenarioTemplate $template): Response
    {
        Gate::authorize('update', $template);

        return $this->editor($template);
    }

    public function update(Request $request, TtxScenarioTemplate $template, TtxScenarioCatalogService $catalog): RedirectResponse
    {
        Gate::authorize('update', $template);
        $catalog->updateDraft($request->user(), $template, $this->scenarioData($request));

        return back()->with('success', 'Draft diperbarui.');
    }

    public function createDraft(Request $request, TtxScenarioTemplate $template, TtxScenarioCatalogService $catalog): RedirectResponse
    {
        Gate::authorize('update', $template);
        $draft = $catalog->createDraft($request->user(), $template);

        return back()->with('success', "Draft Revision {$draft->revision_number} siap diedit.");
    }

    public function discardDraft(Request $request, TtxScenarioTemplate $template, TtxScenarioCatalogService $catalog): RedirectResponse
    {
        Gate::authorize('update', $template);
        $data = $request->validate(['revision_id' => ['required', 'integer', 'min:1']]);
        $catalog->discardDraft($request->user(), $template, (int) $data['revision_id']);

        return back()->with('success', 'Draft dibuang. Nomor revision tidak akan digunakan kembali.');
    }

    public function publish(Request $request, TtxScenarioTemplate $template, TtxScenarioCatalogService $catalog): RedirectResponse
    {
        Gate::authorize('update', $template);
        $data = $request->validate(['revision_id' => ['required', 'integer', 'min:1']]);
        $revision = $catalog->publish($request->user(), $template, (int) $data['revision_id']);

        return back()->with('success', "Revision {$revision->revision_number} diterbitkan. Skenario tersedia di Katalog Skenario Tenant Admin untuk membuat Exercise organisasi.");
    }

    public function archive(Request $request, TtxScenarioTemplate $template, TtxScenarioCatalogService $catalog): RedirectResponse
    {
        Gate::authorize('update', $template);
        $catalog->archive($request->user(), $template);

        return redirect()->route('platform.ttx.scenarios.index')->with('success', 'Skenario diarsipkan.');
    }

    public function storeInject(Request $request, TtxScenarioTemplate $template, TtxScenarioCatalogService $catalog): RedirectResponse
    {
        Gate::authorize('update', $template);
        $catalog->addInject($request->user(), $template, $this->injectData($request));

        return back()->with('success', 'Inject ditambahkan ke draft.');
    }

    public function updateInject(Request $request, TtxScenarioTemplate $template, TtxScenarioRevisionInject $inject, TtxScenarioCatalogService $catalog): RedirectResponse
    {
        Gate::authorize('update', $template);
        $catalog->updateInject($request->user(), $template, $inject, $this->injectData($request));

        return back()->with('success', 'Inject draft diperbarui.');
    }

    public function archiveInject(Request $request, TtxScenarioTemplate $template, TtxScenarioRevisionInject $inject, TtxScenarioCatalogService $catalog): RedirectResponse
    {
        Gate::authorize('update', $template);
        $catalog->archiveInject($request->user(), $template, $inject);

        return back()->with('success', 'Inject draft diarsipkan.');
    }

    public function reorderInjects(Request $request, TtxScenarioTemplate $template, TtxScenarioCatalogService $catalog): RedirectResponse
    {
        Gate::authorize('update', $template);
        $data = $request->validate([
            'inject_ids' => ['required', 'array'],
            'inject_ids.*' => ['required', 'integer', 'min:1'],
        ]);
        $catalog->reorder($request->user(), $template, $data['inject_ids']);

        return back()->with('success', 'Urutan inject draft diperbarui.');
    }

    private function editor(?TtxScenarioTemplate $template): Response
    {
        if ($template) {
            $template->load([
                'currentPublishedRevision.injects',
                'currentDraftRevision.injects',
                'revisions:id,scenario_template_id,revision_number,status,published_at,created_at',
            ]);
        }
        $draft = $template && $template->current_draft_revision_id !== null
            ? $template->currentDraftRevision
            : null;
        $published = $template && $template->current_published_revision_id !== null
            ? $template->currentPublishedRevision
            : null;
        $editing = $draft ?? $published;
        $title = $template?->title;
        if ($draft !== null) {
            $title = $draft->title;
        } elseif ($published !== null) {
            $title = $published->title;
        }
        $readiness = [];
        if ($draft) {
            try {
                app(TtxScenarioCatalogService::class)->assertPublishable($draft);
            } catch (ValidationException $exception) {
                $readiness = collect($exception->errors())->flatten()->values()->all();
            }
        }

        return Inertia::render('Platform/Ttx/Scenarios/Editor', [
            'scenario' => $template ? [
                'id' => $template->id,
                'status' => $template->status,
                'title' => $title,
                'current_revision' => $editing,
                'published_revision' => $published,
                'draft_revision' => $draft,
                'revisions' => $template->revisions,
                'readiness_issues' => $readiness,
            ] : null,
            'capabilities' => ExerciseCapabilityCatalog::catalog(),
        ]);
    }

    /** @return array<string, mixed> */
    private function scenarioData(Request $request): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'scenario' => ['nullable', 'string', 'max:10000'],
            'objectives' => ['nullable', 'string', 'max:5000'],
            'scope' => ['nullable', 'string', 'max:100'],
            'capability_codes' => ['nullable', 'array'],
            'capability_codes.*' => ['string', Rule::in(ExerciseCapabilityCatalog::codes())],
            'revision_number' => ['prohibited'],
        ]);
        $data['capability_codes'] = ExerciseCapabilityCatalog::normalize($data['capability_codes'] ?? []);

        return $data;
    }

    /** @return array<string, mixed> */
    private function injectData(Request $request): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:10000'],
            'capability_codes' => ['nullable', 'array'],
            'capability_codes.*' => ['string', Rule::in(ExerciseCapabilityCatalog::codes())],
        ]);
        $data['capability_codes'] = ExerciseCapabilityCatalog::normalize($data['capability_codes'] ?? []);

        return $data;
    }
}
