<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\CaseParticipation;
use App\Models\CaseStudy;
use App\Services\ExpiredTrialAccess;
use App\Services\TenantEntitlement;
use App\Services\UserAccessManager;
use App\Support\Audit\Audit;
use App\Support\Scoring\ScoringCalculator;
use Illuminate\Http\Request;
use Inertia\Inertia;

class CaseStudyController extends Controller
{
    public function __construct(
        private ScoringCalculator $calculator
    ) {}

    public function index(Request $request)
    {
        abort_unless($request->user()->isUser(), 403);

        $canContinue = $this->hasActiveLegacyAccess($request);
        $cases = CaseParticipation::query()
            ->where('user_id', $request->user()->id)
            ->with(['caseStudy' => fn ($query) => $query->withCount('scenes')])
            ->orderByDesc('created_at')
            ->get()
            ->filter(fn (CaseParticipation $participation) => $participation->caseStudy !== null)
            ->map(function (CaseParticipation $participation) use ($canContinue) {
                $caseStudy = $participation->caseStudy;
                return [
                    'id' => $caseStudy->id,
                    'title' => $caseStudy->title,
                    'description' => $caseStudy->description,
                    'difficulty' => $caseStudy->difficulty,
                    'duration_minutes' => $caseStudy->duration_minutes,
                    'scenes_count' => $caseStudy->scenes_count,
                    'participation' => [
                        'id' => $participation->id,
                        'status' => $participation->status,
                        'score' => $participation->score,
                        'can_continue' => $participation->status === 'in_progress' && $canContinue,
                    ],
                ];
            })->values();

        return Inertia::render('User/Cases/Index', ['cases' => $cases]);
    }

    public function start(Request $request, string $caseStudy)
    {
        abort_unless($request->user()->isUser(), 403);
        abort(409, 'Case Study standalone baru tidak lagi tersedia. Gunakan Course untuk pembelajaran baru.');
    }

    public function run(Request $request, CaseParticipation $participation)
    {
        $this->ensureOwner($request, $participation);
        if ($participation->status === 'completed') {
            return redirect()->route('user.cases.result', $participation);
        }

        if ($redirect = app(ExpiredTrialAccess::class)->redirectBlockedGet($request)) {
            return $redirect;
        }

        $tenant = $request->user()->tenant;
        $entitlement = app(TenantEntitlement::class);
        if (! $tenant || ! $entitlement->hasFeature($tenant, 'case_studies')) {
            abort(403, 'Organisasi Anda belum mengaktifkan fitur Studi Kasus.');
        }

        // Per-user feature access check
        if (! app(UserAccessManager::class)->hasFeatureAccess($request->user(), 'case_studies')) {
            abort(403, 'Admin telah membatasi akses Anda ke fitur Studi Kasus.');
        }

        $participation->load('caseStudy.scenes');

        // KEAMANAN: hanya situation + teks opsi yang dikirim ke browser.
        // quality & feedback TIDAK pernah bocor sebelum submit.
        $scenes = $participation->caseStudy->scenes->map(fn ($s) => [
            'id' => $s->id,
            'order' => $s->order,
            'situation' => $s->situation,
            'options' => collect($s->options)->map(fn ($o) => ['text' => $o['text']])->values(),
        ]);

        return Inertia::render('User/Cases/Run', [
            'participation_id' => $participation->id,
            'case_title' => $participation->caseStudy->title,
            'scenes' => $scenes,
        ]);
    }

    public function submit(Request $request, CaseParticipation $participation)
    {
        $this->ensureOwner($request, $participation);
        app(ExpiredTrialAccess::class)->denyMutation($request);

        $tenant = $request->user()->tenant;
        $entitlement = app(TenantEntitlement::class);
        if (! $tenant || ! $entitlement->hasFeature($tenant, 'case_studies')) {
            abort(403, 'Organisasi Anda belum mengaktifkan fitur Studi Kasus.');
        }

        // Per-user feature access check
        if (! app(UserAccessManager::class)->hasFeatureAccess($request->user(), 'case_studies')) {
            abort(403, 'Admin telah membatasi akses Anda ke fitur Studi Kasus.');
        }

        if ($participation->status === 'completed') {
            return redirect()->route('user.cases.result', $participation);
        }

        $validated = $request->validate([
            'answers' => ['required', 'array'],
        ]);

        $caseStudy = $participation->caseStudy;
        $scenes = $caseStudy->scenes;

        foreach ($scenes as $scene) {
            $given = $validated['answers'][$scene->id] ?? null;

            if ($given === null) {
                return redirect()->back()->withErrors(['answers' => 'Semua scene harus dijawab.']);
            }

            $given = (int) $given;

            if ($given < 0 || $given >= count($scene->options)) {
                return redirect()->back()->withErrors(['answers' => 'Terdapat pilihan yang tidak valid.']);
            }
        }

        $decisions = [];
        foreach ($scenes as $scene) {
            $decisions[$scene->id] = (int) $validated['answers'][$scene->id];
        }

        $scoring = $this->calculator->caseStudy($scenes, $decisions);
        $score = $scoring['score'];

        $participation->update([
            'decisions' => $decisions,
            'score' => $score,
            'status' => 'completed',
            'completed_at' => now(),
        ]);

        Audit::log('case.completed', $participation, ['score' => $score]);

        return redirect()->route('user.cases.result', $participation);
    }

    public function result(Request $request, CaseParticipation $participation)
    {
        $this->ensureOwner($request, $participation);
        abort_unless($participation->status === 'completed', 403, 'Selesaikan studi kasus terlebih dahulu untuk melihat hasil.');

        $participation->load('caseStudy.scenes');

        // Setelah selesai, feedback boleh ditampilkan (user sudah berkomitmen)
        $breakdown = $participation->caseStudy->scenes->map(function ($scene) use ($participation) {
            $options = collect($scene->options)->values();
            $chosen = $participation->decisions[$scene->id] ?? null;
            $bestIndex = $options->search(fn ($o) => $o['quality'] === 'best');

            return [
                'situation' => $scene->situation,
                'chosen' => $chosen !== null ? [
                    'text' => $options[$chosen]['text'],
                    'quality' => $options[$chosen]['quality'],
                    'feedback' => $options[$chosen]['feedback'],
                ] : null,
                'best' => $bestIndex !== false ? $options[$bestIndex]['text'] : null,
            ];
        });

        return Inertia::render('User/Cases/Result', [
            'case_title' => $participation->caseStudy->title,
            'score' => $participation->score,
            'breakdown' => $breakdown,
        ]);
    }

    private function ensureOwner(Request $request, CaseParticipation $participation): void
    {
        if (! $request->user()->isUser() || $participation->user_id !== $request->user()->id) {
            abort(403, 'Anda tidak berhak mengakses partisipasi ini.');
        }
    }

    private function hasActiveLegacyAccess(Request $request): bool
    {
        $tenant = $request->user()->tenant;

        return $tenant !== null
            && ! app(ExpiredTrialAccess::class)->expired($tenant)
            && app(TenantEntitlement::class)->hasFeature($tenant, 'case_studies')
            && app(UserAccessManager::class)->hasFeatureAccess($request->user(), 'case_studies');
    }
}
