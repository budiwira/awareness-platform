<?php

namespace App\Http\Controllers\Tenant;

use App\Enums\CtfEventMode;
use App\Enums\CtfEventStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\CtfEventRequest;
use App\Models\CtfChallenge;
use App\Models\CtfEvent;
use App\Models\CtfEventChallenge;
use App\Models\CtfEventParticipant;
use App\Models\CtfEventTeam;
use App\Models\User;
use App\Services\CtfEventLeaderboardProjection;
use App\Services\CtfEventService;
use App\Services\TenantEntitlement;
use App\Support\Ctf\CtfCategory;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class CtfEventController extends Controller
{
    public function __construct(
        private readonly CtfEventService $events,
        private readonly CtfEventLeaderboardProjection $leaderboard,
        private readonly TenantEntitlement $entitlement,
    ) {}

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);
        $events = CtfEvent::query()
            ->where('tenant_id', $actor->tenant_id)
            ->withCount(['challenges', 'participants', 'teams'])
            ->orderByDesc('starts_at')
            ->get()
            ->map(function (CtfEvent $event) use ($actor): array {
                $event = $this->events->reconcileTimeState($actor, $event);
                $event->loadCount(['challenges', 'participants', 'teams']);

                return $this->eventSummary($event);
            });

        return Inertia::render('Tenant/Ctf/Events/Index', ['events' => $events]);
    }

    public function create(Request $request): Response
    {
        $this->actor($request);

        return Inertia::render('Tenant/Ctf/Events/Form', ['event' => null]);
    }

    public function store(CtfEventRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $event = $this->events->createDraft(
            $request->user(),
            CtfEventMode::from($data['mode']),
            $data['title'],
            $data['description'] ?? null,
            CarbonImmutable::parse($data['starts_at']),
            CarbonImmutable::parse($data['ends_at']),
        );

        return redirect()->route('tenant.ctf.events.show', $event)->with('success', 'Event draft berhasil dibuat.');
    }

    public function show(Request $request, CtfEvent $event): Response
    {
        $actor = $this->actorForEvent($request, $event);
        $event = $this->events->reconcileTimeState($actor, $event);
        $event->loadCount(['challenges', 'participants', 'teams']);

        $challengeRows = DB::table('ctf_event_challenges as item')
            ->join('ctf_challenge_versions as version', 'version.id', '=', 'item.challenge_version_id')
            ->where('item.event_id', $event->id)
            ->where('item.tenant_id', $actor->tenant_id)
            ->orderBy('item.position')
            ->get(['item.id', 'item.challenge_id', 'item.points_snapshot', 'item.position', 'version.title', 'version.category', 'version.difficulty']);
        $selectedChallengeIds = $challengeRows->pluck('challenge_id');
        $participantRows = DB::table('ctf_event_participants as participant')
            ->join('users as learner', 'learner.id', '=', 'participant.user_id')
            ->leftJoin('ctf_event_team_members as membership', function ($join): void {
                $join->on('membership.participant_id', '=', 'participant.id')
                    ->on('membership.event_id', '=', 'participant.event_id');
            })
            ->where('participant.event_id', $event->id)
            ->where('participant.tenant_id', $actor->tenant_id)
            ->orderBy('learner.name')
            ->get(['participant.id', 'participant.user_id', 'learner.name', 'learner.email', 'membership.team_id']);
        $membershipRows = DB::table('ctf_event_team_members')
            ->where('event_id', $event->id)
            ->where('tenant_id', $actor->tenant_id)
            ->get(['team_id', 'participant_id'])
            ->groupBy('team_id');
        $teamRows = DB::table('ctf_event_teams')
            ->where('event_id', $event->id)
            ->where('tenant_id', $actor->tenant_id)
            ->orderBy('name')
            ->get(['id', 'name']);
        $eligibleChallenges = DB::table('ctf_challenges as challenge')
            ->join('ctf_challenge_versions as version', 'version.id', '=', 'challenge.current_published_version_id')
            ->where('challenge.lifecycle_state', 'active')
            ->where('challenge.is_active', true)
            ->where('version.state', 'published')
            ->whereNotIn('challenge.id', $selectedChallengeIds)
            ->orderBy('version.title')
            ->get(['challenge.id', 'version.title', 'version.category', 'version.difficulty', 'version.points'])
            ->map(fn (object $challenge): array => [
                'id' => (int) $challenge->id,
                'title' => (string) $challenge->title,
                'category' => (string) $challenge->category,
                'category_label' => CtfCategory::label((string) $challenge->category),
                'difficulty' => (string) $challenge->difficulty,
                'points' => (int) $challenge->points,
            ]);

        $participantUserIds = $event->participants->pluck('user_id');
        $eligibleLearners = User::query()
            ->where('tenant_id', $actor->tenant_id)
            ->where('role', UserRole::User)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->whereNotIn('id', $participantUserIds)
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('user_feature_access as feature_access')
                    ->whereColumn('feature_access.tenant_id', 'users.tenant_id')
                    ->whereColumn('feature_access.user_id', 'users.id')
                    ->where('feature_access.feature_key', 'ctf')
                    ->where('feature_access.is_allowed', false);
            })
            ->when(! $this->entitlement->hasFeature($actor->tenant, 'ctf'), fn ($query) => $query->whereRaw('1 = 0'))
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'tenant_id', 'role', 'is_active'])
            ->map(fn (User $learner): array => $learner->only(['id', 'name', 'email']))
            ->values();

        $leaderboard = $event->status === CtfEventStatus::Draft
            ? null
            : $this->leaderboard->leaderboard($actor, $event);

        return Inertia::render('Tenant/Ctf/Events/Show', [
            'event' => [
                ...$this->eventSummary($event),
                'description' => $event->description,
                'cancellation_reason' => $event->cancellation_reason,
                'challenges' => $challengeRows->map(fn (object $item): array => [
                    'id' => (int) $item->id,
                    'title' => (string) $item->title,
                    'category' => (string) $item->category,
                    'category_label' => CtfCategory::label((string) $item->category),
                    'difficulty' => (string) $item->difficulty,
                    'points' => (int) $item->points_snapshot,
                    'position' => (int) $item->position,
                ])->values(),
                'participants' => $participantRows->map(fn (object $participant): array => [
                    'id' => (int) $participant->id,
                    'name' => (string) $participant->name,
                    'email' => (string) $participant->email,
                    'team_id' => $participant->team_id === null ? null : (int) $participant->team_id,
                ])->values(),
                'teams' => $teamRows->map(fn (object $team): array => [
                    'id' => (int) $team->id,
                    'name' => (string) $team->name,
                    'participant_ids' => $membershipRows->get($team->id, collect())->pluck('participant_id')->map(fn ($id): int => (int) $id)->values(),
                ])->values(),
            ],
            'eligible_challenges' => $event->status === CtfEventStatus::Draft ? $eligibleChallenges : [],
            'eligible_learners' => in_array($event->status, [CtfEventStatus::Draft, CtfEventStatus::Scheduled], true) ? $eligibleLearners : [],
            'leaderboard' => $leaderboard,
            'server_now' => now()->utc()->toIso8601String(),
        ]);
    }

    public function edit(Request $request, CtfEvent $event): Response
    {
        $this->actorForEvent($request, $event);
        abort_unless($event->status === CtfEventStatus::Draft, 409, 'Hanya Event draft yang dapat diubah.');

        return Inertia::render('Tenant/Ctf/Events/Form', ['event' => [
            'id' => $event->id,
            'title' => $event->title,
            'description' => $event->description,
            'mode' => $event->mode->value,
            'starts_at' => $event->starts_at->toIso8601String(),
            'ends_at' => $event->ends_at->toIso8601String(),
        ]]);
    }

    public function update(CtfEventRequest $request, CtfEvent $event): RedirectResponse
    {
        $this->actorForEvent($request, $event);
        $data = $request->validated();
        $this->domain(fn () => $this->events->updateDraft($request->user(), $event, CtfEventMode::from($data['mode']), $data['title'], $data['description'] ?? null, CarbonImmutable::parse($data['starts_at']), CarbonImmutable::parse($data['ends_at'])));

        return redirect()->route('tenant.ctf.events.show', $event)->with('success', 'Event draft berhasil diperbarui.');
    }

    public function addChallenge(Request $request, CtfEvent $event): RedirectResponse
    {
        $this->actorForEvent($request, $event);
        $data = $request->validate(['challenge_id' => ['required', 'integer'], 'challenge_version_id' => ['prohibited'], 'points_snapshot' => ['prohibited']]);
        $this->domain(fn () => $this->events->addChallenge($request->user(), $event, CtfChallenge::query()->findOrFail($data['challenge_id'])));

        return back()->with('success', 'Challenge ditambahkan.');
    }

    public function removeChallenge(Request $request, CtfEvent $event, CtfEventChallenge $eventChallenge): RedirectResponse
    {
        $this->actorForEvent($request, $event);
        $this->domain(fn () => $this->events->removeChallenge($request->user(), $event, $eventChallenge));

        return back()->with('success', 'Challenge dihapus dari Event.');
    }

    public function reorderChallenges(Request $request, CtfEvent $event): RedirectResponse
    {
        $this->actorForEvent($request, $event);
        $data = $request->validate(['challenge_order' => ['required', 'array'], 'challenge_order.*' => ['required', 'integer', 'distinct']]);
        $this->domain(fn () => $this->events->reorderChallenges($request->user(), $event, array_map('intval', $data['challenge_order'])));

        return back()->with('success', 'Urutan Challenge diperbarui.');
    }

    public function addParticipant(Request $request, CtfEvent $event): RedirectResponse
    {
        $this->actorForEvent($request, $event);
        $data = $request->validate(['user_id' => ['required', 'integer'], 'team_id' => ['nullable', 'integer']]);
        $learner = User::query()->findOrFail($data['user_id']);
        $team = isset($data['team_id']) ? CtfEventTeam::query()->findOrFail($data['team_id']) : null;
        $this->domain(fn () => $this->events->addParticipant($request->user(), $event, $learner, $team));

        return back()->with('success', 'Participant ditambahkan.');
    }

    public function removeParticipant(Request $request, CtfEvent $event, CtfEventParticipant $participant): RedirectResponse
    {
        $this->actorForEvent($request, $event);
        $this->domain(fn () => $this->events->removeParticipant($request->user(), $event, $participant));

        return back()->with('success', 'Participant dihapus.');
    }

    public function createTeam(Request $request, CtfEvent $event): RedirectResponse
    {
        $this->actorForEvent($request, $event);
        $data = $request->validate(['name' => ['required', 'string', 'max:120', 'not_regex:/^\s*$/']]);
        $this->domain(fn () => $this->events->createTeam($request->user(), $event, $data['name']));

        return back()->with('success', 'Team dibuat.');
    }

    public function renameTeam(Request $request, CtfEvent $event, CtfEventTeam $team): RedirectResponse
    {
        $this->actorForEvent($request, $event);
        $data = $request->validate(['name' => ['required', 'string', 'max:120', 'not_regex:/^\s*$/']]);
        $this->domain(fn () => $this->events->renameTeam($request->user(), $event, $team, $data['name']));

        return back()->with('success', 'Nama Team diperbarui.');
    }

    public function removeTeam(Request $request, CtfEvent $event, CtfEventTeam $team): RedirectResponse
    {
        $this->actorForEvent($request, $event);
        $data = $request->validate(['replacement_team_id' => ['nullable', 'integer']]);
        $replacement = isset($data['replacement_team_id']) ? CtfEventTeam::query()->findOrFail($data['replacement_team_id']) : null;
        $this->domain(fn () => $this->events->removeTeam($request->user(), $event, $team, $replacement));

        return back()->with('success', 'Team dihapus.');
    }

    public function assignTeam(Request $request, CtfEvent $event, CtfEventParticipant $participant): RedirectResponse
    {
        $this->actorForEvent($request, $event);
        $data = $request->validate(['team_id' => ['required', 'integer']]);
        $team = CtfEventTeam::query()->findOrFail($data['team_id']);
        $this->domain(fn () => $participant->membership
            ? $this->events->moveParticipantToTeam($request->user(), $event, $participant, $team)
            : $this->events->assignParticipantToTeam($request->user(), $event, $participant, $team));

        return back()->with('success', 'Keanggotaan Team diperbarui.');
    }

    public function schedule(Request $request, CtfEvent $event): RedirectResponse
    {
        $this->actorForEvent($request, $event);
        try {
            $this->domain(fn () => $this->events->schedule($request->user(), $event));
        } catch (ValidationException $exception) {
            $messages = $exception->errors();
            if (isset($messages['challenges']) && str_contains(implode(' ', $messages['challenges']), 'Published Version')) {
                throw ValidationException::withMessages(['schedule' => 'Versi Challenge yang dipilih tidak lagi tersedia. Hapus lalu tambahkan Challenge kembali untuk memakai versi terbit terbaru.']);
            }
            throw $exception;
        }

        return back()->with('success', 'Event berhasil dijadwalkan.');
    }

    public function cancel(Request $request, CtfEvent $event): RedirectResponse
    {
        $this->actorForEvent($request, $event);
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000', 'not_regex:/^\s*$/']]);
        $this->domain(fn () => $this->events->cancel($request->user(), $event, $data['reason']));

        return back()->with('success', 'Event dibatalkan dan riwayat tetap disimpan.');
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor !== null && $actor->isTenantAdmin() && $actor->is_active && $actor->deleted_at === null && $actor->tenant_id !== null, 403);

        return $actor;
    }

    private function domain(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (HttpExceptionInterface $exception) {
            if ($exception->getStatusCode() !== 409) {
                throw $exception;
            }

            throw ValidationException::withMessages([
                'event' => $exception->getMessage() ?: 'Tindakan tidak valid untuk kondisi Event saat ini.',
            ]);
        }
    }

    private function actorForEvent(Request $request, CtfEvent $event): User
    {
        $actor = $this->actor($request);
        abort_unless($event->tenant_id === $actor->tenant_id, 404);

        return $actor;
    }

    /** @return array<string, mixed> */
    private function eventSummary(CtfEvent $event): array
    {
        return [
            'id' => $event->id,
            'title' => $event->title,
            'mode' => $event->mode->value,
            'status' => $event->status->value,
            'starts_at' => $event->starts_at->toIso8601String(),
            'ends_at' => $event->ends_at->toIso8601String(),
            'challenge_count' => (int) ($event->challenges_count ?? 0),
            'participant_count' => (int) ($event->participants_count ?? 0),
            'team_count' => $event->mode === CtfEventMode::Team ? (int) ($event->teams_count ?? 0) : null,
        ];
    }
}
