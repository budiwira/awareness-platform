<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\CtfAuthoringRequest;
use App\Models\CtfChallenge;
use App\Services\CtfAuthoringService;
use App\Support\Ctf\CtfCategory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class CtfChallengeController extends Controller
{
    public function index(): Response
    {
        Gate::authorize('viewAny', CtfChallenge::class);
        $challenges = DB::connection('pgsql_ctf_authoring')->select(<<<'SQL'
            SELECT challenge.id, challenge.title, challenge.lifecycle_state, challenge.created_at,
                   published.version_number AS published_version_number, published.difficulty, published.points,
                   draft.id AS draft_version_id, draft.version_number AS draft_version_number,
                   verifier.verifier_algorithm, COALESCE(verifier.requires_rekey, false) AS requires_rekey
            FROM ctf_challenges challenge
            LEFT JOIN ctf_challenge_versions published ON published.id = challenge.current_published_version_id
            LEFT JOIN ctf_challenge_versions draft ON draft.challenge_id = challenge.id AND draft.state = 'draft'
            LEFT JOIN ctf_challenge_version_verifiers verifier ON verifier.challenge_version_id = published.id
            ORDER BY challenge.created_at DESC
        SQL);

        return Inertia::render('Platform/Ctf/Index', [
            'challenges' => collect($challenges)->map(fn ($challenge): array => [
                'id' => (int) $challenge->id,
                'title' => $challenge->title,
                'lifecycle' => $challenge->lifecycle_state,
                'published_version_number' => $challenge->published_version_number ? (int) $challenge->published_version_number : null,
                'draft_version_id' => $challenge->draft_version_id ? (int) $challenge->draft_version_id : null,
                'draft_version_number' => $challenge->draft_version_number ? (int) $challenge->draft_version_number : null,
                'difficulty' => $challenge->difficulty,
                'points' => $challenge->points ? (int) $challenge->points : null,
                'requires_rekey' => (bool) $challenge->requires_rekey,
                'verifier_algorithm' => $challenge->verifier_algorithm,
                'created_at' => $challenge->created_at,
            ]),
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('create', CtfChallenge::class);

        return Inertia::render('Platform/Ctf/Editor', [
            'challenge' => null,
            'categories' => CtfCategory::options(),
        ]);
    }

    public function store(CtfAuthoringRequest $request, CtfAuthoringService $authoring): RedirectResponse
    {
        Gate::authorize('create', CtfChallenge::class);
        $challenge = $authoring->create($request->user(), $request->validated());

        return redirect()->route('platform.ctf.edit', $challenge->id)->with('success', 'Challenge dibuat dengan Draft v1.');
    }

    public function edit(CtfChallenge $challenge): Response
    {
        Gate::authorize('update', $challenge);
        $db = DB::connection('pgsql_ctf_authoring');
        $identity = $db->table('ctf_challenges')->where('id', $challenge->id)->first();
        abort_unless($identity !== null, 404);
        $versions = $db->table('ctf_challenge_versions as version')
            ->leftJoin('ctf_challenge_version_verifiers as verifier', 'verifier.challenge_version_id', '=', 'version.id')
            ->where('version.challenge_id', $challenge->id)
            ->orderByDesc('version.version_number')
            ->get([
                'version.id', 'version.version_number', 'version.state', 'version.title', 'version.description',
                'version.category', 'version.difficulty', 'version.points', 'version.hint', 'version.review_required', 'version.provenance',
                'version.published_at', 'version.retired_at', 'version.created_at',
                'verifier.verifier_algorithm', 'verifier.normalization_version', 'verifier.verification_key_version',
                'verifier.requires_rekey',
            ]);
        $draft = $versions->firstWhere('state', 'draft');
        $published = $versions->firstWhere('id', $identity->current_published_version_id);
        $versionIds = $versions->pluck('id');
        $hints = $db->table('ctf_challenge_version_hints')
            ->whereIn('challenge_version_id', $versionIds)
            ->orderBy('position')
            ->get(['id', 'challenge_version_id', 'position', 'title', 'body_html', 'unlock_after_incorrect_attempts'])
            ->groupBy('challenge_version_id');
        $reviews = $db->table('ctf_challenge_version_reviews')
            ->whereIn('challenge_version_id', $versionIds)
            ->get(['challenge_version_id', 'solution_explanation_html', 'security_concept_html', 'common_mistakes_html', 'remediation_html'])
            ->keyBy('challenge_version_id');

        return Inertia::render('Platform/Ctf/Editor', [
            'challenge' => [
                'id' => (int) $identity->id,
                'lifecycle' => $identity->lifecycle_state,
                'draft' => $draft ? $this->versionPayload($draft, $hints->get($draft->id, collect()), $reviews->get($draft->id)) : null,
                'published' => $published ? $this->versionPayload($published, $hints->get($published->id, collect()), $reviews->get($published->id)) : null,
                'versions' => $versions->map(fn (object $version): array => $this->versionPayload($version, $hints->get($version->id, collect()), $reviews->get($version->id)))->values(),
            ],
            'categories' => CtfCategory::options(),
        ]);
    }

    public function updateDraft(CtfAuthoringRequest $request, CtfChallenge $challenge, int $version, CtfAuthoringService $authoring): RedirectResponse
    {
        Gate::authorize('update', $challenge);
        $authoring->updateDraft($request->user(), $challenge->id, $version, $request->validated());

        return back()->with('success', 'Draft diperbarui.');
    }

    public function createDraft(Request $request, CtfChallenge $challenge, CtfAuthoringService $authoring): RedirectResponse
    {
        Gate::authorize('update', $challenge);
        $draft = $authoring->createDraft($request->user(), $challenge->id);

        return redirect()->route('platform.ctf.edit', $challenge)->with('success', "Draft v{$draft->version_number} siap diedit.");
    }

    public function publish(Request $request, CtfChallenge $challenge, int $version, CtfAuthoringService $authoring): RedirectResponse
    {
        Gate::authorize('update', $challenge);
        $validated = $request->validate([
            'flag' => ['required', 'string', 'min:4', 'max:255'],
        ]);
        $published = $authoring->publish($request->user(), $challenge->id, $version, $validated['flag']);

        return back()->with('success', "Versi {$published->version_number} diterbitkan dan kini tidak dapat diubah.");
    }

    public function archive(Request $request, CtfChallenge $challenge, CtfAuthoringService $authoring): RedirectResponse
    {
        Gate::authorize('update', $challenge);
        $authoring->archive($request->user(), $challenge->id);

        return redirect()->route('platform.ctf.index')->with('success', 'Challenge diarsipkan. Riwayat hasil tetap tersimpan.');
    }

    /**
     * @param  Collection<int, \stdClass>  $hints
     * @return array<string, mixed>
     */
    private function versionPayload(object $version, Collection $hints, ?object $review): array
    {
        return [
            'id' => (int) $version->id,
            'version_number' => (int) $version->version_number,
            'state' => $version->state,
            'title' => $version->title,
            'description' => $version->description,
            'category' => $version->category,
            'category_label' => CtfCategory::label($version->category),
            'difficulty' => $version->difficulty,
            'points' => (int) $version->points,
            'review_required' => (bool) $version->review_required,
            'hints' => $hints->map(fn (\stdClass $hint): array => [
                'id' => (int) $hint->id,
                'position' => (int) $hint->position,
                'title' => $hint->title,
                'body_html' => $hint->body_html,
                'unlock_after_incorrect_attempts' => (int) $hint->unlock_after_incorrect_attempts,
            ])->values(),
            'review' => $review ? [
                'solution_explanation_html' => $review->solution_explanation_html,
                'security_concept_html' => $review->security_concept_html,
                'common_mistakes_html' => $review->common_mistakes_html,
                'remediation_html' => $review->remediation_html,
            ] : null,
            'provenance' => $version->provenance,
            'flag_configured' => $version->verifier_algorithm === 'hmac-sha256' && ! $version->requires_rekey,
            'requires_rekey' => (bool) $version->requires_rekey,
            'published_at' => $version->published_at,
            'retired_at' => $version->retired_at,
            'created_at' => $version->created_at,
        ];
    }
}
