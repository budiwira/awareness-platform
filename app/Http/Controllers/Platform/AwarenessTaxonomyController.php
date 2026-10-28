<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\AwarenessAudience;
use App\Models\AwarenessTopic;
use App\Services\AwarenessTaxonomyService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AwarenessTaxonomyController extends Controller
{
    public function __construct(private readonly AwarenessTaxonomyService $taxonomy) {}

    public function index(Request $request): Response
    {
        $validated = $request->validate(['search' => ['nullable', 'string', 'max:255'], 'status' => ['nullable', 'in:active,inactive']]);

        return Inertia::render('Platform/CourseTaxonomy/Index', [
            ...$this->taxonomy->catalog($request->user(), $validated['search'] ?? null, $validated['status'] ?? null),
            'filters' => $validated,
        ]);
    }

    public function storeTopic(Request $request): RedirectResponse
    {
        $this->taxonomy->createTopic($request->user(), $request->validate($this->createRules()));

        return back()->with('success', 'Awareness Topic berhasil ditambahkan.');
    }

    public function updateTopic(Request $request, AwarenessTopic $topic): RedirectResponse
    {
        $this->taxonomy->updateTopic($request->user(), $topic, $request->validate($this->updateRules()));

        return back()->with('success', 'Awareness Topic berhasil diperbarui.');
    }

    public function setTopicStatus(Request $request, AwarenessTopic $topic): RedirectResponse
    {
        $validated = $request->validate(['is_active' => ['required', 'boolean']]);
        $this->taxonomy->setTopicActive($request->user(), $topic, (bool) $validated['is_active']);

        return back()->with('success', (bool) $validated['is_active'] ? 'Awareness Topic diaktifkan kembali.' : 'Awareness Topic dinonaktifkan.');
    }

    public function storeAudience(Request $request): RedirectResponse
    {
        $this->taxonomy->createAudience($request->user(), $request->validate($this->createRules()));

        return back()->with('success', 'Audience berhasil ditambahkan.');
    }

    public function updateAudience(Request $request, AwarenessAudience $audience): RedirectResponse
    {
        $this->taxonomy->updateAudience($request->user(), $audience, $request->validate($this->updateRules()));

        return back()->with('success', 'Audience berhasil diperbarui.');
    }

    public function setAudienceStatus(Request $request, AwarenessAudience $audience): RedirectResponse
    {
        $validated = $request->validate(['is_active' => ['required', 'boolean']]);
        $this->taxonomy->setAudienceActive($request->user(), $audience, (bool) $validated['is_active']);

        return back()->with('success', (bool) $validated['is_active'] ? 'Audience diaktifkan kembali.' : 'Audience dinonaktifkan.');
    }

    private function createRules(): array
    {
        return ['code' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'], ...$this->updateRules()];
    }

    private function updateRules(): array
    {
        return ['name' => ['required', 'string', 'max:255'], 'description' => ['nullable', 'string']];
    }
}
