<?php

namespace App\Http\Controllers\User;

use App\Exceptions\CtfGradingUnavailableException;
use App\Http\Controllers\Controller;
use App\Models\CtfChallenge;
use App\Models\CtfSolve;
use App\Services\CtfGradingService;
use App\Services\CtfLearningService;
use App\Services\ExpiredTrialAccess;
use App\Services\TenantEntitlement;
use App\Services\UserAccessManager;
use App\Support\Ctf\CtfCategory;
use App\Support\Ctf\CtfGradingOutcome;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use LogicException;

class CtfController extends Controller
{
    public function index(Request $request)
    {
        if ($redirect = app(ExpiredTrialAccess::class)->redirectBlockedGet($request)) {
            return $redirect;
        }

        $tenant = $request->user()->tenant;
        $entitlement = app(TenantEntitlement::class);

        if (! $tenant || ! $entitlement->hasFeature($tenant, 'ctf')) {
            return Inertia::render('Shared/FeatureLocked', [
                'title' => 'Fitur CTF Terkunci',
                'message' => 'Organisasi Anda belum mengaktifkan fitur Capture The Flag.',
                'cta' => 'Hubungi admin organisasi untuk upgrade',
            ])->toResponse(request())->setStatusCode(403);
        }

        // Per-user feature access check
        if (! app(UserAccessManager::class)->hasFeatureAccess($request->user(), 'ctf')) {
            return Inertia::render('Shared/FeatureLocked', [
                'title' => 'Akses Dibatasi',
                'message' => 'Admin telah membatasi akses Anda ke fitur CTF.',
                'cta' => 'Hubungi admin organisasi',
            ])->toResponse(request())->setStatusCode(403);
        }

        $solves = CtfSolve::where('user_id', $request->user()->id)
            ->get()
            ->keyBy('challenge_id');

        $challenges = CtfChallenge::query()
            ->join('ctf_challenge_versions as current_version', 'current_version.id', '=', 'ctf_challenges.current_published_version_id')
            ->where('ctf_challenges.is_active', true)
            ->where('ctf_challenges.status', 'published')
            ->where('current_version.state', 'published')
            ->orderBy('current_version.points')
            ->get([
                'ctf_challenges.id',
                'current_version.title',
                'current_version.description',
                'current_version.category',
                'current_version.difficulty',
                'current_version.points',
            ])
            ->map(fn ($c) => [
                'id' => $c->id,
                'title' => $c->title,
                'description' => $c->description,
                'category' => $c->category,
                'category_key' => CtfCategory::canonicalKey($c->category),
                'category_label' => CtfCategory::label($c->category),
                'difficulty' => $c->difficulty,
                'points' => $c->points,
                'solved' => $solves->has($c->id),
                'solved_points' => $solves->get($c->id)?->awarded_points_snapshot,
            ]);

        return Inertia::render('User/Ctf/Index', [
            'challenges' => $challenges,
            'categories' => CtfCategory::options(),
        ]);
    }

    public function show(Request $request, CtfChallenge $challenge, CtfLearningService $learning)
    {
        if ($redirect = app(ExpiredTrialAccess::class)->redirectBlockedGet($request)) {
            return $redirect;
        }

        $projection = $learning->challengeProjection($request->user(), (int) $challenge->id);
        abort_if($projection['status'] === 'access_denied', 403, 'Akses CTF tidak tersedia.');
        abort_unless($projection['status'] === 'available', 404);
        $projection['category_label'] = CtfCategory::label($projection['category']);

        $review = null;
        if ($projection['solved'] === true) {
            $review = $learning->postSolveReview($request->user(), (int) $challenge->id);
            abort_if($review['status'] === 'access_denied', 403, 'Akses CTF tidak tersedia.');
            abort_unless($review['status'] === 'available', 404);
        }

        return Inertia::render('User/Ctf/Show', ['challenge' => $projection, 'review' => $review]);
    }

    public function revealHint(Request $request, CtfChallenge $challenge, int $hint, CtfLearningService $learning)
    {
        app(ExpiredTrialAccess::class)->denyMutation($request);
        $validated = $request->validate([
            'challenge_version_id' => ['required', 'integer', 'min:1'],
            'tenant_id' => ['prohibited'],
            'user_id' => ['prohibited'],
        ]);
        $outcome = $learning->revealHint(
            $request->user(),
            (int) $challenge->id,
            (int) $validated['challenge_version_id'],
            $hint,
        );

        return match ($outcome['status']) {
            'revealed', 'already_unlocked' => redirect()->back()->with('success', 'Hint berhasil dibuka.'),
            'stale_version' => redirect()->back()->withErrors(['hint' => 'Challenge ini telah diperbarui. Muat ulang untuk melanjutkan.'])->setStatusCode(409),
            'threshold_not_met' => redirect()->back()->withErrors(['hint' => 'Hint belum tersedia. Lakukan percobaan sesuai ambang yang ditentukan.'])->setStatusCode(409),
            'sequence_locked' => redirect()->back()->withErrors(['hint' => 'Buka hint sebelumnya terlebih dahulu.'])->setStatusCode(409),
            'already_solved' => redirect()->route('user.ctf.show', $challenge),
            'access_denied' => abort(403, 'Akses CTF tidak tersedia.'),
            default => abort(404),
        };
    }

    public function submit(Request $request, CtfChallenge $challenge, CtfGradingService $grading)
    {
        app(ExpiredTrialAccess::class)->denyMutation($request);

        $validated = $request->validate([
            'flag' => [
                'required',
                'bail',
                'string',
                'max:255',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (is_string($value) && trim($value) === '') {
                        $fail('Flag wajib diisi.');
                    }
                },
            ],
            'tenant_id' => ['prohibited'],
            'user_id' => ['prohibited'],
            'challenge_version_id' => ['prohibited'],
            'points' => ['prohibited'],
            'outcome' => ['prohibited'],
            'correct' => ['prohibited'],
            'solved_at' => ['prohibited'],
            'grading_version' => ['prohibited'],
        ]);

        $user = $request->user();
        try {
            $outcome = $grading->grade($user, $challenge, $validated['flag']);
        } catch (CtfGradingUnavailableException|LogicException $exception) {
            Log::error('CTF grading unavailable.', [
                'challenge_id' => $challenge->id,
                'actor_user_id' => $user->id,
                'exception' => $exception::class,
            ]);

            return redirect()->back()
                ->withErrors(['flag' => 'Verifikasi flag sementara tidak tersedia. Silakan coba lagi.'])
                ->setStatusCode(503);
        }

        return match ($outcome->status) {
            CtfGradingOutcome::INCORRECT => redirect()->back()->withErrors(['flag' => 'Flag salah. Coba lagi.']),
            CtfGradingOutcome::RATE_LIMITED => redirect()->back()
                ->withErrors(['flag' => 'Terlalu banyak percobaan. Silakan tunggu sebelum mencoba lagi.'])
                ->setStatusCode(429),
            CtfGradingOutcome::ACCESS_DENIED => abort(403, 'Akses CTF tidak tersedia.'),
            CtfGradingOutcome::UNAVAILABLE => redirect()->route('user.ctf.index')
                ->withErrors(['flag' => 'Challenge tidak tersedia untuk dinilai.'])
                ->setStatusCode(409),
            default => redirect()->route('user.ctf.show', $challenge),
        };
    }
}
