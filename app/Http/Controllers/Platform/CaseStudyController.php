<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\CaseStudy;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class CaseStudyController extends Controller
{
    public function index()
    {
        Gate::authorize('viewAny', CaseStudy::class);

        $cases = CaseStudy::withCount('scenes')
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function ($case) {
                return [
                    'id' => $case->id,
                    'title' => $case->title,
                    'description' => $case->description,
                    'difficulty' => $case->difficulty,
                    'duration_minutes' => $case->duration_minutes,
                    'status' => $case->status,
                    'is_active' => $case->is_active,
                    'scenes_count' => $case->scenes_count,
                    'created_at' => $case->created_at,
                ];
            });

        return Inertia::render('Platform/CaseStudies/Index', ['cases' => $cases]);
    }

    public function store()
    {
        $this->denyLegacyMutation();
    }

    public function show(CaseStudy $caseStudy)
    {
        Gate::authorize('viewAny', CaseStudy::class);

        $caseStudy->load('scenes');

        return Inertia::render('Platform/CaseStudies/Show', ['caseStudy' => $caseStudy]);
    }

    public function publish(CaseStudy $caseStudy)
    {
        $this->denyLegacyMutation();
    }

    public function archive(CaseStudy $caseStudy)
    {
        $this->denyLegacyMutation();
    }

    public function storeScene(CaseStudy $caseStudy)
    {
        $this->denyLegacyMutation();
    }

    private function denyLegacyMutation(): never
    {
        Gate::authorize('viewAny', CaseStudy::class);

        abort(409, 'Case Study standalone kini hanya tersedia sebagai arsip baca-saja. Gunakan Course untuk konten baru.');
    }
}
