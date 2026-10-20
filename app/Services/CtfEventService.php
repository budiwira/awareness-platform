<?php

namespace App\Services;

use App\Enums\CtfEventMode;
use App\Enums\CtfEventStatus;
use App\Models\CtfChallenge;
use App\Models\CtfEvent;
use App\Models\CtfEventChallenge;
use App\Models\CtfEventParticipant;
use App\Models\CtfEventTeam;
use App\Models\CtfEventTeamMember;
use App\Models\User;
use App\Support\Audit\Audit;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CtfEventService
{
    public function __construct(
        private readonly TenantEntitlement $entitlement,
        private readonly UserAccessManager $access,
    ) {}

    public function createDraft(
        User $actor,
        CtfEventMode $mode,
        string $title,
        ?string $description,
        CarbonInterface $startsAt,
        CarbonInterface $endsAt,
    ): CtfEvent {
        $this->authorizeTenantAdmin($actor, requireEntitlement: true);
        $title = trim($title);
        if ($title === '' || $endsAt->lessThanOrEqualTo($startsAt)) {
            throw ValidationException::withMessages([
                'event' => 'Judul dan rentang waktu Event tidak valid.',
            ]);
        }

        return DB::transaction(function () use ($actor, $mode, $title, $description, $startsAt, $endsAt): CtfEvent {
            $this->setTransactionContext($actor);
            $event = CtfEvent::query()->create([
                'tenant_id' => $actor->tenant_id,
                'mode' => $mode,
                'title' => $title,
                'description' => $description === null ? null : trim($description),
                'status' => CtfEventStatus::Draft,
                'starts_at' => $this->databaseTimestamp($startsAt),
                'ends_at' => $this->databaseTimestamp($endsAt),
                'created_by' => $actor->id,
            ]);
            Audit::logAs($actor, 'ctf.event.created', $event, ['mode' => $mode->value]);

            return $event;
        });
    }

    public function updateDraft(
        User $actor,
        CtfEvent $event,
        CtfEventMode $mode,
        string $title,
        ?string $description,
        CarbonInterface $startsAt,
        CarbonInterface $endsAt,
    ): CtfEvent {
        $this->authorizeTenantAdmin($actor, requireEntitlement: true, event: $event);
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > 255 || $endsAt->lessThanOrEqualTo($startsAt)) {
            throw ValidationException::withMessages([
                'event' => 'Judul dan rentang waktu Event tidak valid.',
            ]);
        }

        return DB::transaction(function () use ($actor, $event, $mode, $title, $description, $startsAt, $endsAt): CtfEvent {
            $this->setTransactionContext($actor);
            $locked = $this->lockEvent($actor, $event);
            abort_unless($locked->status === CtfEventStatus::Draft, 409, 'Hanya Event draft yang dapat diubah.');

            if ($locked->mode === CtfEventMode::Team && $mode === CtfEventMode::Individual) {
                $hasTeamConfiguration = CtfEventTeam::query()
                    ->where('event_id', $locked->id)
                    ->exists()
                    || CtfEventTeamMember::query()->where('event_id', $locked->id)->exists();
                abort_if($hasTeamConfiguration, 409, 'Hapus konfigurasi Team sebelum mengubah Event menjadi individual.');
            }

            $beforeMode = $locked->mode->value;
            $locked->forceFill([
                'mode' => $mode,
                'title' => $title,
                'description' => $description === null || trim($description) === '' ? null : trim($description),
                'starts_at' => $this->databaseTimestamp($startsAt),
                'ends_at' => $this->databaseTimestamp($endsAt),
            ])->save();
            Audit::logAs($actor, 'ctf.event.draft.updated', $locked, [
                'event_id' => $locked->id,
                'before_mode' => $beforeMode,
                'after_mode' => $mode->value,
            ]);

            return $locked->fresh();
        });
    }

    public function addChallenge(User $actor, CtfEvent $event, CtfChallenge $challenge): CtfEventChallenge
    {
        $this->authorizeTenantAdmin($actor, requireEntitlement: true, event: $event);

        return DB::transaction(function () use ($actor, $event, $challenge): CtfEventChallenge {
            $this->setTransactionContext($actor);
            $lockedEvent = $this->lockEvent($actor, $event);
            abort_unless($lockedEvent->status === CtfEventStatus::Draft, 409, 'Challenge hanya dapat diubah pada Event draft.');
            abort_if(CtfEventChallenge::query()
                ->where('event_id', $lockedEvent->id)
                ->where('challenge_id', $challenge->id)
                ->exists(), 409, 'Challenge sudah dipilih untuk Event.');

            $published = DB::table('ctf_challenges as challenge')
                ->join('ctf_challenge_versions as version', function ($join): void {
                    $join->on('version.id', '=', 'challenge.current_published_version_id')
                        ->on('version.challenge_id', '=', 'challenge.id');
                })
                ->where('challenge.id', $challenge->id)
                ->where('challenge.lifecycle_state', 'active')
                ->where('challenge.is_active', true)
                ->where('version.state', 'published')
                ->first(['challenge.id as challenge_id', 'version.id as version_id', 'version.points']);
            if ($published === null || ! (bool) DB::scalar('SELECT public.ctf_event_version_ready(?, ?)', [
                $challenge->id,
                $published->version_id,
            ])) {
                throw ValidationException::withMessages([
                    'challenge' => 'Challenge harus memiliki Published Version aktif dengan verifier yang siap.',
                ]);
            }

            $nextPosition = (int) CtfEventChallenge::query()
                ->where('event_id', $lockedEvent->id)
                ->max('position') + 1;
            $eventChallenge = CtfEventChallenge::query()->create([
                'tenant_id' => $lockedEvent->tenant_id,
                'event_id' => $lockedEvent->id,
                'challenge_id' => (int) $published->challenge_id,
                'challenge_version_id' => (int) $published->version_id,
                'points_snapshot' => (int) $published->points,
                'position' => $nextPosition,
            ]);
            Audit::logAs($actor, 'ctf.event.challenge.added', $lockedEvent, [
                'event_id' => $lockedEvent->id,
                'challenge_id' => $eventChallenge->challenge_id,
                'event_challenge_id' => $eventChallenge->id,
            ]);

            return $eventChallenge;
        });
    }

    public function removeChallenge(User $actor, CtfEvent $event, CtfEventChallenge $eventChallenge): void
    {
        $this->authorizeTenantAdmin($actor, requireEntitlement: true, event: $event);

        DB::transaction(function () use ($actor, $event, $eventChallenge): void {
            $this->setTransactionContext($actor);
            $lockedEvent = $this->lockEvent($actor, $event);
            abort_unless($lockedEvent->status === CtfEventStatus::Draft, 409, 'Challenge hanya dapat diubah pada Event draft.');
            $lockedChallenge = CtfEventChallenge::query()
                ->where('tenant_id', $lockedEvent->tenant_id)
                ->where('event_id', $lockedEvent->id)
                ->whereKey($eventChallenge->id)
                ->lockForUpdate()
                ->firstOrFail();
            $metadata = [
                'event_id' => $lockedEvent->id,
                'challenge_id' => $lockedChallenge->challenge_id,
                'event_challenge_id' => $lockedChallenge->id,
            ];
            $lockedChallenge->delete();
            Audit::logAs($actor, 'ctf.event.challenge.removed', $lockedEvent, $metadata);
        });
    }

    /** @param list<int> $orderedEventChallengeIds */
    public function reorderChallenges(User $actor, CtfEvent $event, array $orderedEventChallengeIds): void
    {
        $this->authorizeTenantAdmin($actor, requireEntitlement: true, event: $event);

        DB::transaction(function () use ($actor, $event, $orderedEventChallengeIds): void {
            $this->setTransactionContext($actor);
            $lockedEvent = $this->lockEvent($actor, $event);
            abort_unless($lockedEvent->status === CtfEventStatus::Draft, 409, 'Challenge hanya dapat diubah pada Event draft.');
            $lockedChallenges = CtfEventChallenge::query()
                ->where('tenant_id', $lockedEvent->tenant_id)
                ->where('event_id', $lockedEvent->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id', 'position']);
            $currentIds = $lockedChallenges->pluck('id')->map(fn ($id): int => (int) $id)->all();
            $validIds = count($orderedEventChallengeIds) === count(array_unique($orderedEventChallengeIds))
                && collect($orderedEventChallengeIds)->every(fn ($id): bool => is_int($id) && $id > 0)
                && array_values(array_diff($currentIds, $orderedEventChallengeIds)) === []
                && array_values(array_diff($orderedEventChallengeIds, $currentIds)) === [];
            if (! $validIds) {
                throw ValidationException::withMessages([
                    'challenge_order' => 'Urutan harus memuat tepat seluruh Event Challenge tanpa duplikasi.',
                ]);
            }

            $offset = max(1, (int) $lockedChallenges->max('position'));
            foreach ($lockedChallenges as $lockedChallenge) {
                CtfEventChallenge::query()->whereKey($lockedChallenge->id)->update([
                    'position' => $lockedChallenge->position + $offset,
                ]);
            }
            foreach ($orderedEventChallengeIds as $index => $eventChallengeId) {
                CtfEventChallenge::query()->whereKey($eventChallengeId)->update(['position' => $index + 1]);
            }
            Audit::logAs($actor, 'ctf.event.challenge.reordered', $lockedEvent, [
                'event_id' => $lockedEvent->id,
                'event_challenge_ids' => $orderedEventChallengeIds,
            ]);
        });
    }

    public function schedule(User $actor, CtfEvent $event): CtfEvent
    {
        $this->authorizeTenantAdmin($actor, requireEntitlement: true, event: $event);

        return DB::transaction(function () use ($actor, $event): CtfEvent {
            $this->setTransactionContext($actor);
            $locked = CtfEvent::query()->lockForUpdate()->findOrFail($event->id);
            abort_unless($locked->status === CtfEventStatus::Draft, 409, 'Hanya Event draft yang dapat dijadwalkan.');

            $challenges = DB::table('ctf_event_challenges')
                ->where('tenant_id', $locked->tenant_id)
                ->where('event_id', $locked->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id', 'challenge_id', 'challenge_version_id', 'points_snapshot']);
            if ($challenges->isEmpty()) {
                throw ValidationException::withMessages(['challenges' => 'Event harus memiliki minimal satu Challenge.']);
            }
            foreach ($challenges as $challenge) {
                $ready = (bool) DB::scalar('SELECT public.ctf_event_version_ready(?, ?)', [
                    $challenge->challenge_id,
                    $challenge->challenge_version_id,
                ]);
                if (! $ready || (int) $challenge->points_snapshot < 1) {
                    throw ValidationException::withMessages(['challenges' => 'Semua Challenge harus memakai Published Version dengan verifier yang siap.']);
                }
            }

            $this->assertActivationValid($locked);

            $locked->forceFill([
                'status' => CtfEventStatus::Scheduled,
                'scheduled_at' => $this->databaseTimestamp(now()),
                'scheduled_by' => $actor->id,
            ])->save();
            Audit::logAs($actor, 'ctf.event.scheduled', $locked, [
                'challenge_ids' => $challenges->pluck('id')->map(fn ($id): int => (int) $id)->all(),
            ]);

            return $locked->fresh();
        });
    }

    public function reconcileTimeState(User $actor, CtfEvent $event, ?CarbonInterface $at = null): CtfEvent
    {
        $this->authorizeTenantAdmin($actor, requireEntitlement: false, event: $event);
        $instant = CarbonImmutable::instance($at ?? now())->utc();

        return DB::transaction(function () use ($actor, $event, $instant): CtfEvent {
            $this->setTransactionContext($actor);
            $locked = CtfEvent::query()->lockForUpdate()->findOrFail($event->id);
            if (in_array($locked->status, [CtfEventStatus::Completed, CtfEventStatus::Cancelled], true)) {
                return $locked;
            }

            if ($locked->status === CtfEventStatus::Scheduled && $instant->greaterThanOrEqualTo($locked->ends_at)) {
                $locked->forceFill([
                    'status' => CtfEventStatus::Completed,
                    'completed_at' => $this->databaseTimestamp($instant),
                ])->save();
                Audit::logAs($actor, 'ctf.event.completed', $locked, ['from' => CtfEventStatus::Scheduled->value]);
            } elseif ($locked->status === CtfEventStatus::Scheduled && $instant->greaterThanOrEqualTo($locked->starts_at)) {
                $this->assertActivationValid($locked);
                $locked->forceFill([
                    'status' => CtfEventStatus::Active,
                    'activated_at' => $this->databaseTimestamp($instant),
                ])->save();
                Audit::logAs($actor, 'ctf.event.activated', $locked, ['from' => CtfEventStatus::Scheduled->value]);
            } elseif ($locked->status === CtfEventStatus::Active && $instant->greaterThanOrEqualTo($locked->ends_at)) {
                $locked->forceFill([
                    'status' => CtfEventStatus::Completed,
                    'completed_at' => $this->databaseTimestamp($instant),
                ])->save();
                Audit::logAs($actor, 'ctf.event.completed', $locked, ['from' => CtfEventStatus::Active->value]);
            }

            return $locked->fresh();
        });
    }

    public function addParticipant(User $actor, CtfEvent $event, User $learner, ?CtfEventTeam $team = null): CtfEventParticipant
    {
        $this->authorizeTenantAdmin($actor, requireEntitlement: true, event: $event);

        return DB::transaction(function () use ($actor, $event, $learner, $team): CtfEventParticipant {
            $this->setTransactionContext($actor);
            $lockedEvent = $this->lockEvent($actor, $event);
            $this->assertRosterMutable($lockedEvent);
            $lockedLearner = User::query()->withTrashed()->lockForUpdate()->findOrFail($learner->id);
            $this->assertEligibleLearner($lockedEvent, $lockedLearner);
            abort_if(CtfEventParticipant::query()
                ->where('event_id', $lockedEvent->id)
                ->where('user_id', $lockedLearner->id)
                ->exists(), 409, 'Learner sudah terdaftar pada Event.');

            $participant = CtfEventParticipant::query()->create([
                'tenant_id' => $lockedEvent->tenant_id,
                'event_id' => $lockedEvent->id,
                'user_id' => $lockedLearner->id,
                'added_by' => $actor->id,
            ]);

            if ($lockedEvent->mode === CtfEventMode::Team) {
                if ($lockedEvent->status === CtfEventStatus::Scheduled) {
                    abort_if($team === null, 409, 'Participant Event terjadwal harus ditambahkan ke Team secara atomik.');
                }
                if ($team !== null) {
                    $lockedTeam = $this->lockTeam($lockedEvent, $team->id);
                    $membership = $this->createMembership($actor, $lockedEvent, $participant, $lockedTeam);
                    Audit::logAs($actor, 'ctf.event.team.member.added', $lockedEvent, [
                        'participant_id' => $participant->id,
                        'team_id' => $lockedTeam->id,
                        'membership_id' => $membership->id,
                    ]);
                }
            } else {
                abort_if($team !== null, 409, 'Event individual tidak memiliki Team.');
            }

            if ($lockedEvent->status === CtfEventStatus::Scheduled) {
                $this->assertActivationValid($lockedEvent, lockRows: false);
            }
            Audit::logAs($actor, 'ctf.event.participant.added', $lockedEvent, [
                'participant_id' => $participant->id,
                'user_id' => $lockedLearner->id,
                'team_id' => $team?->id,
            ]);

            return $participant->fresh();
        });
    }

    public function removeParticipant(User $actor, CtfEvent $event, CtfEventParticipant $participant): void
    {
        $this->authorizeTenantAdmin($actor, requireEntitlement: true, event: $event);

        DB::transaction(function () use ($actor, $event, $participant): void {
            $this->setTransactionContext($actor);
            $lockedEvent = $this->lockEvent($actor, $event);
            $this->assertRosterMutable($lockedEvent);
            $lockedParticipant = $this->lockParticipant($lockedEvent, $participant->id);
            $teamId = CtfEventTeamMember::query()
                ->where('event_id', $lockedEvent->id)
                ->where('participant_id', $lockedParticipant->id)
                ->value('team_id');
            $lockedTeam = $teamId === null ? null : $this->lockTeam($lockedEvent, (int) $teamId);
            $membership = CtfEventTeamMember::query()
                ->where('event_id', $lockedEvent->id)
                ->where('participant_id', $lockedParticipant->id)
                ->lockForUpdate()
                ->first();

            if ($membership !== null) {
                $membershipId = $membership->id;
                $membership->delete();
                Audit::logAs($actor, 'ctf.event.team.member.removed', $lockedEvent, [
                    'participant_id' => $lockedParticipant->id,
                    'team_id' => $lockedTeam?->id,
                    'membership_id' => $membershipId,
                ]);
            }
            $participantId = $lockedParticipant->id;
            $userId = $lockedParticipant->user_id;
            $lockedParticipant->delete();

            if ($lockedEvent->status === CtfEventStatus::Scheduled) {
                $this->assertActivationValid($lockedEvent, lockRows: false);
            }
            Audit::logAs($actor, 'ctf.event.participant.removed', $lockedEvent, [
                'participant_id' => $participantId,
                'user_id' => $userId,
                'team_id' => $lockedTeam?->id,
            ]);
        });
    }

    public function createTeam(User $actor, CtfEvent $event, string $name): CtfEventTeam
    {
        $this->authorizeTenantAdmin($actor, requireEntitlement: true, event: $event);
        $name = $this->normalizeTeamName($name);

        return DB::transaction(function () use ($actor, $event, $name): CtfEventTeam {
            $this->setTransactionContext($actor);
            $lockedEvent = $this->lockEvent($actor, $event);
            $this->assertRosterMutable($lockedEvent);
            abort_unless($lockedEvent->mode === CtfEventMode::Team, 409, 'Event individual tidak memiliki Team.');
            abort_if($this->teamNameExists($lockedEvent, $name), 409, 'Nama Team sudah digunakan pada Event.');

            $team = CtfEventTeam::query()->create([
                'tenant_id' => $lockedEvent->tenant_id,
                'event_id' => $lockedEvent->id,
                'name' => $name,
            ]);
            if ($lockedEvent->status === CtfEventStatus::Scheduled) {
                $this->assertActivationValid($lockedEvent, lockRows: false);
            }
            Audit::logAs($actor, 'ctf.event.team.created', $lockedEvent, ['team_id' => $team->id]);

            return $team;
        });
    }

    public function renameTeam(User $actor, CtfEvent $event, CtfEventTeam $team, string $name): CtfEventTeam
    {
        $this->authorizeTenantAdmin($actor, requireEntitlement: true, event: $event);
        $name = $this->normalizeTeamName($name);

        return DB::transaction(function () use ($actor, $event, $team, $name): CtfEventTeam {
            $this->setTransactionContext($actor);
            $lockedEvent = $this->lockEvent($actor, $event);
            $this->assertRosterMutable($lockedEvent);
            abort_unless($lockedEvent->mode === CtfEventMode::Team, 409, 'Event individual tidak memiliki Team.');
            $lockedTeam = $this->lockTeam($lockedEvent, $team->id);
            abort_if($this->teamNameExists($lockedEvent, $name, $lockedTeam->id), 409, 'Nama Team sudah digunakan pada Event.');
            $before = $lockedTeam->name;
            $lockedTeam->forceFill(['name' => $name])->save();
            if ($lockedEvent->status === CtfEventStatus::Scheduled) {
                $this->assertActivationValid($lockedEvent, lockRows: false);
            }
            Audit::logAs($actor, 'ctf.event.team.renamed', $lockedEvent, [
                'team_id' => $lockedTeam->id,
                'before' => $before,
                'after' => $name,
            ]);

            return $lockedTeam->fresh();
        });
    }

    public function removeTeam(User $actor, CtfEvent $event, CtfEventTeam $team, ?CtfEventTeam $replacement = null): void
    {
        $this->authorizeTenantAdmin($actor, requireEntitlement: true, event: $event);

        DB::transaction(function () use ($actor, $event, $team, $replacement): void {
            $this->setTransactionContext($actor);
            $lockedEvent = $this->lockEvent($actor, $event);
            $this->assertRosterMutable($lockedEvent);
            abort_unless($lockedEvent->mode === CtfEventMode::Team, 409, 'Event individual tidak memiliki Team.');
            abort_if($replacement !== null && $replacement->id === $team->id, 409, 'Team pengganti harus berbeda.');

            $memberParticipantIds = CtfEventTeamMember::query()
                ->where('event_id', $lockedEvent->id)
                ->where('team_id', $team->id)
                ->orderBy('participant_id')
                ->pluck('participant_id');
            CtfEventParticipant::query()->whereIn('id', $memberParticipantIds)->orderBy('id')->lockForUpdate()->get();
            $teamIds = collect([$team->id, $replacement?->id])->filter()->unique()->sort()->values();
            $lockedTeams = CtfEventTeam::query()
                ->where('event_id', $lockedEvent->id)
                ->whereIn('id', $teamIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $lockedTeam = $lockedTeams->get($team->id);
            abort_if($lockedTeam === null, 404);
            $lockedReplacement = $replacement === null ? null : $lockedTeams->get($replacement->id);
            abort_if($replacement !== null && $lockedReplacement === null, 404);
            $memberships = CtfEventTeamMember::query()
                ->where('event_id', $lockedEvent->id)
                ->where('team_id', $lockedTeam->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($memberships as $membership) {
                if ($lockedReplacement !== null) {
                    $membership->forceFill(['team_id' => $lockedReplacement->id])->save();
                    Audit::logAs($actor, 'ctf.event.team.member.moved', $lockedEvent, [
                        'participant_id' => $membership->participant_id,
                        'from_team_id' => $lockedTeam->id,
                        'to_team_id' => $lockedReplacement->id,
                        'membership_id' => $membership->id,
                    ]);
                } else {
                    $membershipId = $membership->id;
                    $participantId = $membership->participant_id;
                    $membership->delete();
                    Audit::logAs($actor, 'ctf.event.team.member.removed', $lockedEvent, [
                        'participant_id' => $participantId,
                        'team_id' => $lockedTeam->id,
                        'membership_id' => $membershipId,
                    ]);
                }
            }
            $teamId = $lockedTeam->id;
            $lockedTeam->delete();
            if ($lockedEvent->status === CtfEventStatus::Scheduled) {
                $this->assertActivationValid($lockedEvent, lockRows: false);
            }
            Audit::logAs($actor, 'ctf.event.team.removed', $lockedEvent, [
                'team_id' => $teamId,
                'replacement_team_id' => $lockedReplacement?->id,
            ]);
        });
    }

    public function assignParticipantToTeam(User $actor, CtfEvent $event, CtfEventParticipant $participant, CtfEventTeam $team): CtfEventTeamMember
    {
        $this->authorizeTenantAdmin($actor, requireEntitlement: true, event: $event);

        return DB::transaction(function () use ($actor, $event, $participant, $team): CtfEventTeamMember {
            $this->setTransactionContext($actor);
            $lockedEvent = $this->lockEvent($actor, $event);
            $this->assertRosterMutable($lockedEvent);
            abort_unless($lockedEvent->mode === CtfEventMode::Team, 409, 'Event individual tidak memiliki Team.');
            $lockedParticipant = $this->lockParticipant($lockedEvent, $participant->id);
            $lockedTeam = $this->lockTeam($lockedEvent, $team->id);
            abort_if(CtfEventTeamMember::query()
                ->where('event_id', $lockedEvent->id)
                ->where('participant_id', $lockedParticipant->id)
                ->exists(), 409, 'Participant sudah menjadi anggota Team.');
            $membership = $this->createMembership($actor, $lockedEvent, $lockedParticipant, $lockedTeam);
            if ($lockedEvent->status === CtfEventStatus::Scheduled) {
                $this->assertActivationValid($lockedEvent, lockRows: false);
            }
            Audit::logAs($actor, 'ctf.event.team.member.added', $lockedEvent, [
                'participant_id' => $lockedParticipant->id,
                'team_id' => $lockedTeam->id,
                'membership_id' => $membership->id,
            ]);

            return $membership;
        });
    }

    public function moveParticipantToTeam(User $actor, CtfEvent $event, CtfEventParticipant $participant, CtfEventTeam $destination): CtfEventTeamMember
    {
        $this->authorizeTenantAdmin($actor, requireEntitlement: true, event: $event);

        return DB::transaction(function () use ($actor, $event, $participant, $destination): CtfEventTeamMember {
            $this->setTransactionContext($actor);
            $lockedEvent = $this->lockEvent($actor, $event);
            $this->assertRosterMutable($lockedEvent);
            abort_unless($lockedEvent->mode === CtfEventMode::Team, 409, 'Event individual tidak memiliki Team.');
            $lockedParticipant = $this->lockParticipant($lockedEvent, $participant->id);
            $sourceTeamId = CtfEventTeamMember::query()
                ->where('event_id', $lockedEvent->id)
                ->where('participant_id', $lockedParticipant->id)
                ->value('team_id');
            abort_if($sourceTeamId === null, 409, 'Participant belum memiliki Team.');
            abort_if((int) $sourceTeamId === $destination->id, 409, 'Participant sudah berada pada Team tujuan.');
            $lockedTeams = CtfEventTeam::query()
                ->where('event_id', $lockedEvent->id)
                ->whereIn('id', [(int) $sourceTeamId, $destination->id])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $source = $lockedTeams->get((int) $sourceTeamId);
            $target = $lockedTeams->get($destination->id);
            abort_if($source === null || $target === null, 404);
            $membership = CtfEventTeamMember::query()
                ->where('event_id', $lockedEvent->id)
                ->where('participant_id', $lockedParticipant->id)
                ->lockForUpdate()
                ->firstOrFail();
            $membership->forceFill(['team_id' => $target->id])->save();
            if ($lockedEvent->status === CtfEventStatus::Scheduled) {
                $this->assertActivationValid($lockedEvent, lockRows: false);
            }
            Audit::logAs($actor, 'ctf.event.team.member.moved', $lockedEvent, [
                'participant_id' => $lockedParticipant->id,
                'from_team_id' => $source->id,
                'to_team_id' => $target->id,
                'membership_id' => $membership->id,
            ]);

            return $membership->fresh();
        });
    }

    public function removeTeamMember(User $actor, CtfEvent $event, CtfEventTeamMember $membership): void
    {
        $this->authorizeTenantAdmin($actor, requireEntitlement: true, event: $event);

        DB::transaction(function () use ($actor, $event, $membership): void {
            $this->setTransactionContext($actor);
            $lockedEvent = $this->lockEvent($actor, $event);
            $this->assertRosterMutable($lockedEvent);
            abort_unless($lockedEvent->mode === CtfEventMode::Team, 409, 'Event individual tidak memiliki Team.');
            $lockedParticipant = $this->lockParticipant($lockedEvent, $membership->participant_id);
            $lockedTeam = $this->lockTeam($lockedEvent, $membership->team_id);
            $lockedMembership = CtfEventTeamMember::query()
                ->where('event_id', $lockedEvent->id)
                ->whereKey($membership->id)
                ->lockForUpdate()
                ->firstOrFail();
            $membershipId = $lockedMembership->id;
            $lockedMembership->delete();
            if ($lockedEvent->status === CtfEventStatus::Scheduled) {
                $this->assertActivationValid($lockedEvent, lockRows: false);
            }
            Audit::logAs($actor, 'ctf.event.team.member.removed', $lockedEvent, [
                'participant_id' => $lockedParticipant->id,
                'team_id' => $lockedTeam->id,
                'membership_id' => $membershipId,
            ]);
        });
    }

    public function cancel(User $actor, CtfEvent $event, string $reason): CtfEvent
    {
        $this->authorizeTenantAdmin($actor, requireEntitlement: false, event: $event);
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 2000) {
            throw ValidationException::withMessages(['cancellation_reason' => 'Alasan pembatalan wajib diisi dan maksimal 2000 karakter.']);
        }

        return DB::transaction(function () use ($actor, $event, $reason): CtfEvent {
            $this->setTransactionContext($actor);
            $locked = CtfEvent::query()->lockForUpdate()->findOrFail($event->id);
            abort_unless(in_array($locked->status, [CtfEventStatus::Draft, CtfEventStatus::Scheduled, CtfEventStatus::Active], true), 409, 'Event terminal tidak dapat dibatalkan.');
            $from = $locked->status->value;
            $locked->forceFill([
                'status' => CtfEventStatus::Cancelled,
                'cancelled_at' => $this->databaseTimestamp(now()),
                'cancelled_by' => $actor->id,
                'cancellation_reason' => $reason,
            ])->save();
            Audit::logAs($actor, 'ctf.event.cancelled', $locked, ['from' => $from]);

            return $locked->fresh();
        });
    }

    private function authorizeTenantAdmin(User $actor, bool $requireEntitlement, ?CtfEvent $event = null): void
    {
        abort_unless($actor->is_active && $actor->deleted_at === null && $actor->isTenantAdmin() && $actor->tenant_id !== null, 403);
        abort_unless($event === null || $event->tenant_id === $actor->tenant_id, 403);
        if ($requireEntitlement) {
            abort_unless($actor->tenant !== null && $this->entitlement->hasFeature($actor->tenant, 'ctf'), 403);
        }
    }

    private function lockEvent(User $actor, CtfEvent $event): CtfEvent
    {
        $locked = CtfEvent::query()->lockForUpdate()->findOrFail($event->id);
        abort_unless($locked->tenant_id === $actor->tenant_id, 403);

        return $locked;
    }

    private function lockParticipant(CtfEvent $event, int $participantId): CtfEventParticipant
    {
        return CtfEventParticipant::query()
            ->where('tenant_id', $event->tenant_id)
            ->where('event_id', $event->id)
            ->whereKey($participantId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function lockTeam(CtfEvent $event, int $teamId): CtfEventTeam
    {
        return CtfEventTeam::query()
            ->where('tenant_id', $event->tenant_id)
            ->where('event_id', $event->id)
            ->whereKey($teamId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function assertEligibleLearner(CtfEvent $event, User $learner): void
    {
        abort_unless(
            $learner->tenant_id === $event->tenant_id
            && $learner->isUser()
            && $learner->is_active
            && $learner->deleted_at === null,
            422,
            'Participant harus learner aktif dari tenant Event.',
        );
        abort_unless($this->access->hasFeatureAccess($learner, 'ctf'), 403, 'Learner tidak memiliki akses CTF aktif.');
    }

    private function assertRosterMutable(CtfEvent $event): void
    {
        if ($event->status === CtfEventStatus::Draft) {
            return;
        }
        abort_unless($event->status === CtfEventStatus::Scheduled, 409, 'Roster Event tidak dapat diubah pada status ini.');
        abort_if(now()->utc()->greaterThanOrEqualTo($event->starts_at->utc()), 409, 'Roster Event tidak dapat diubah setelah waktu mulai tercapai.');
    }

    private function assertActivationValid(CtfEvent $event, bool $lockRows = true): void
    {
        $participantQuery = CtfEventParticipant::query()
            ->where('event_id', $event->id)
            ->orderBy('id');
        $teamQuery = CtfEventTeam::query()
            ->where('event_id', $event->id)
            ->orderBy('id');
        $membershipQuery = CtfEventTeamMember::query()
            ->where('event_id', $event->id)
            ->orderBy('id');
        if ($lockRows) {
            $participantQuery->lockForUpdate();
            $teamQuery->lockForUpdate();
            $membershipQuery->lockForUpdate();
        }
        $participants = $participantQuery->get(['id']);
        $teams = $teamQuery->get(['id']);
        $memberships = $membershipQuery->get(['id', 'participant_id', 'team_id']);

        if ($event->mode === CtfEventMode::Individual) {
            if ($participants->isEmpty() || $teams->isNotEmpty() || $memberships->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'composition' => 'Event individual memerlukan minimal satu Participant tanpa Team atau membership.',
                ]);
            }

            return;
        }

        $participantIds = $participants->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $memberParticipantIds = $memberships->pluck('participant_id')->map(fn ($id): int => (int) $id)->all();
        $emptyTeam = $teams->contains(fn ($team): bool => ! $memberships->contains('team_id', $team->id));
        if (
            $participantIds === []
            || $teams->isEmpty()
            || count($memberParticipantIds) !== count($participantIds)
            || array_diff($participantIds, $memberParticipantIds) !== []
            || $emptyTeam
        ) {
            throw ValidationException::withMessages([
                'composition' => 'Event Team memerlukan Participant, Team, tepat satu membership per Participant, dan tanpa Team kosong.',
            ]);
        }
    }

    private function createMembership(
        User $actor,
        CtfEvent $event,
        CtfEventParticipant $participant,
        CtfEventTeam $team,
    ): CtfEventTeamMember {
        return CtfEventTeamMember::query()->create([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'team_id' => $team->id,
            'participant_id' => $participant->id,
            'added_by' => $actor->id,
        ]);
    }

    private function normalizeTeamName(string $name): string
    {
        $normalized = preg_replace('/\s+/u', ' ', trim($name)) ?? '';
        if ($normalized === '' || mb_strlen($normalized) > 255) {
            throw ValidationException::withMessages(['name' => 'Nama Team wajib diisi dan maksimal 255 karakter.']);
        }

        return $normalized;
    }

    private function teamNameExists(CtfEvent $event, string $name, ?int $exceptTeamId = null): bool
    {
        return CtfEventTeam::query()
            ->where('event_id', $event->id)
            ->when($exceptTeamId !== null, fn ($query) => $query->whereKeyNot($exceptTeamId))
            ->whereRaw('LOWER(name) = LOWER(?)', [$name])
            ->exists();
    }

    private function setTransactionContext(User $actor): void
    {
        DB::statement("SELECT set_config('app.tenant_id', ?, true), set_config('app.user_id', ?, true), set_config('app.role', ?, true), set_config('TimeZone', 'UTC', true)", [
            (string) $actor->tenant_id,
            (string) $actor->id,
            $actor->role->value,
        ]);
    }

    private function databaseTimestamp(CarbonInterface $timestamp): string
    {
        return CarbonImmutable::instance($timestamp)->utc()->toIso8601String();
    }
}
