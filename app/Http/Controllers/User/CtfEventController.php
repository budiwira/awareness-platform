<?php

namespace App\Http\Controllers\User;

use App\Exceptions\CtfGradingUnavailableException;
use App\Http\Controllers\Controller;
use App\Models\CtfEvent;
use App\Models\CtfEventChallenge;
use App\Models\User;
use App\Services\CtfEventGradingService;
use App\Services\CtfEventLeaderboardProjection;
use App\Services\CtfEventRuntimeService;
use App\Services\TenantEntitlement;
use App\Services\UserAccessManager;
use App\Support\Ctf\CtfEventGradingOutcome;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;
use LogicException;

class CtfEventController extends Controller
{
    public function __construct(
        private readonly CtfEventRuntimeService $runtime,
        private readonly CtfEventLeaderboardProjection $leaderboard,
        private readonly CtfEventGradingService $grading,
        private readonly TenantEntitlement $entitlement,
        private readonly UserAccessManager $access,
    ) {}

    public function index(Request $request): Response
    {
        return Inertia::render('User/Ctf/Events/Index', [
            'events' => $this->runtime->events($this->actor($request)),
        ]);
    }

    public function show(Request $request, CtfEvent $event): Response
    {
        $actor = $this->actor($request);
        $payload = $this->runtime->event($actor, $event);

        return Inertia::render('User/Ctf/Events/Show', [
            'event' => $payload,
            'leaderboard' => $this->leaderboard->leaderboard($actor, $event),
        ]);
    }

    public function challenge(Request $request, CtfEvent $event, CtfEventChallenge $eventChallenge): Response
    {
        $actor = $this->actor($request);
        $payload = $this->runtime->event($actor, $event);
        $challenge = $this->challengeFromPayload($payload, $eventChallenge);
        $review = ($payload['status'] ?? null) === 'completed'
            ? $this->runtime->completedReview($actor, $event, $eventChallenge)
            : null;

        return Inertia::render('User/Ctf/Events/Challenge', [
            'event' => $this->eventSummary($payload),
            'challenge' => $challenge,
            'review' => $review,
        ]);
    }

    public function submit(Request $request, CtfEvent $event, CtfEventChallenge $eventChallenge): RedirectResponse
    {
        $actor = $this->actor($request);
        $payload = $this->runtime->event($actor, $event);
        $this->challengeFromPayload($payload, $eventChallenge);
        abort_unless(($payload['status'] ?? null) === 'active', 404);

        $validated = $request->validate([
            'flag' => ['required', 'bail', 'string', 'max:255', 'not_regex:/^\s*$/'],
            'tenant_id' => ['prohibited'],
            'user_id' => ['prohibited'],
            'participant_id' => ['prohibited'],
            'team_id' => ['prohibited'],
            'challenge_version_id' => ['prohibited'],
            'points' => ['prohibited'],
            'outcome' => ['prohibited'],
            'correct' => ['prohibited'],
            'solved_at' => ['prohibited'],
            'grading_version' => ['prohibited'],
        ]);

        $candidate = $validated['flag'];
        unset($validated['flag']);

        try {
            $outcome = $this->grading->grade($actor, $eventChallenge, $candidate);
        } catch (CtfGradingUnavailableException|LogicException $exception) {
            Log::error('CTF Event grading unavailable.', [
                'event_id' => $event->id,
                'event_challenge_id' => $eventChallenge->id,
                'actor_user_id' => $actor->id,
                'exception' => $exception::class,
            ]);

            return redirect()->back()
                ->withErrors(['flag' => 'Verifikasi flag sementara tidak tersedia. Silakan coba lagi.'])
                ->setStatusCode(503);
        } finally {
            $candidate = '';
        }

        $challengeRoute = route('user.ctf.events.challenges.show', [$event, $eventChallenge]);

        return match ($outcome->status) {
            CtfEventGradingOutcome::INCORRECT => redirect()->back()->withErrors(['flag' => 'Flag belum tepat.']),
            CtfEventGradingOutcome::SOLVED => redirect($challengeRoute)->with(
                'success',
                ($payload['mode'] ?? null) === 'team'
                    ? 'Challenge berhasil diselesaikan untuk Team Anda.'
                    : 'Challenge berhasil diselesaikan.',
            ),
            CtfEventGradingOutcome::ALREADY_SOLVED => redirect($challengeRoute)
                ->with('success', 'Challenge ini sudah diselesaikan.'),
            CtfEventGradingOutcome::RATE_LIMITED => redirect()->back()
                ->withErrors(['flag' => 'Terlalu banyak percobaan. Coba lagi beberapa saat.'])
                ->setStatusCode(429),
            CtfEventGradingOutcome::ACCESS_DENIED => abort(404),
            default => redirect()->route('user.ctf.events.show', $event)
                ->withErrors(['event' => 'Event sudah tidak menerima submission. Muat ulang untuk melihat status terbaru.'])
                ->setStatusCode(409),
        };
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        abort_unless(
            $actor->tenant !== null
            && $this->entitlement->hasFeature($actor->tenant, 'ctf')
            && $this->access->hasFeatureAccess($actor, 'ctf'),
            403,
        );

        return $actor;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function challengeFromPayload(array $payload, CtfEventChallenge $eventChallenge): array
    {
        $challenge = collect($payload['challenges'] ?? [])->first(
            static fn (mixed $item): bool => is_array($item) && ($item['id'] ?? null) === $eventChallenge->id,
        );
        abort_unless(is_array($challenge), 404);

        return $challenge;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function eventSummary(array $payload): array
    {
        return collect($payload)->except('challenges')->all();
    }
}
