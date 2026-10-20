<?php

use App\Enums\CtfEventMode;
use App\Enums\CtfEventStatus;
use App\Enums\UserRole;
use App\Models\CtfEvent;
use App\Models\CtfEventParticipant;
use App\Models\CtfEventTeam;
use App\Models\CtfEventTeamMember;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CtfEventService;
use App\Services\UserAccessManager;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** @return array<string, mixed> */
function makeCtfTeamIntegrityFixture(): array
{
    $tenant = Tenant::factory()->create();
    $foreignTenant = Tenant::factory()->create();
    $package = Package::create([
        'name' => 'CTF Team Integrity '.uniqid(),
        'slug' => 'ctf-team-integrity-'.uniqid(),
        'price_monthly' => 100,
        'max_users' => 100,
        'features' => ['ctf'],
        'includes_all_modules' => false,
        'is_active' => true,
    ]);
    foreach ([$tenant, $foreignTenant] as $entitledTenant) {
        Subscription::create([
            'tenant_id' => $entitledTenant->id,
            'package_id' => $package->id,
            'status' => 'active',
            'started_at' => now()->subMinute(),
        ]);
    }

    $makeUser = function (?Tenant $forTenant, UserRole $role, string $label, bool $active = true): User {
        return User::factory()->create([
            'tenant_id' => $forTenant?->id,
            'role' => $role,
            'is_active' => $active,
            'email' => $label.'-'.uniqid().'@example.test',
        ]);
    };
    $admin = $makeUser($tenant, UserRole::TenantAdmin, 'team-admin');
    $learnerA = $makeUser($tenant, UserRole::User, 'team-a');
    $learnerB = $makeUser($tenant, UserRole::User, 'team-b');
    $learnerC = $makeUser($tenant, UserRole::User, 'team-c');
    $learnerD = $makeUser($tenant, UserRole::User, 'team-d');
    $inactive = $makeUser($tenant, UserRole::User, 'team-inactive', false);
    $foreignAdmin = $makeUser($foreignTenant, UserRole::TenantAdmin, 'team-foreign-admin');
    $foreignLearner = $makeUser($foreignTenant, UserRole::User, 'team-foreign-learner');
    $platformAdmin = $makeUser(null, UserRole::SuperAdmin, 'team-platform');

    $challengeId = DB::table('ctf_challenges')->insertGetId([
        'title' => 'Event team integrity',
        'description' => 'Pinned Event challenge',
        'category' => 'general',
        'difficulty' => 'beginner',
        'is_active' => true,
        'status' => 'published',
        'lifecycle_state' => 'active',
        'awareness_score_weight' => 100,
        'awareness_score_enabled' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $versionId = DB::table('ctf_challenge_versions')->insertGetId([
        'challenge_id' => $challengeId,
        'version_number' => 1,
        'state' => 'published',
        'title' => 'Event team integrity v1',
        'description' => 'Pinned',
        'category' => 'general',
        'difficulty' => 'beginner',
        'points' => 100,
        'provenance' => 'authored',
        'published_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::insert("INSERT INTO ctf_challenge_version_verifiers (challenge_version_id, verifier_algorithm, normalization_version, verification_key_version, verifier, created_at, updated_at) VALUES (?, 'hmac-sha256', 'ascii-trim-casefold-v1', 1, decode(?, 'hex'), now(), now())", [
        $versionId,
        bin2hex(random_bytes(32)),
    ]);
    DB::table('ctf_challenges')->where('id', $challengeId)->update(['current_published_version_id' => $versionId]);

    return compact(
        'tenant', 'foreignTenant', 'admin', 'learnerA', 'learnerB', 'learnerC', 'learnerD',
        'inactive', 'foreignAdmin', 'foreignLearner', 'platformAdmin', 'challengeId', 'versionId',
    );
}

function createCtfIntegrityEvent(array $fixture, CtfEventMode $mode, ?CarbonImmutable $start = null): CtfEvent
{
    $start ??= CarbonImmutable::now('UTC')->addHour();

    return app(CtfEventService::class)->createDraft(
        $fixture['admin'],
        $mode,
        'Event Integrity '.uniqid(),
        null,
        $start,
        $start->addHour(),
    );
}

function addCtfIntegrityChallenge(array $fixture, CtfEvent $event): void
{
    DB::table('ctf_event_challenges')->insert([
        'tenant_id' => $fixture['tenant']->id,
        'event_id' => $event->id,
        'challenge_id' => $fixture['challengeId'],
        'challenge_version_id' => $fixture['versionId'],
        'points_snapshot' => 100,
        'position' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

beforeEach(function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::now('UTC')->startOfSecond());
    $this->fixture = makeCtfTeamIntegrityFixture();
    $this->service = app(CtfEventService::class);
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

test('eligible learner roster addition is explicit and rejects duplicate foreign inactive denied and wrong-role actors', function () {
    $event = createCtfIntegrityEvent($this->fixture, CtfEventMode::Individual);
    $participant = $this->service->addParticipant($this->fixture['admin'], $event, $this->fixture['learnerA']);
    expect($participant->user_id)->toBe($this->fixture['learnerA']->id)
        ->and(CtfEventParticipant::where('event_id', $event->id)->count())->toBe(1);

    expect(fn () => $this->service->addParticipant($this->fixture['admin'], $event, $this->fixture['learnerA']))
        ->toThrow(HttpException::class);
    expect(fn () => $this->service->addParticipant($this->fixture['admin'], $event, $this->fixture['foreignLearner']))
        ->toThrow(HttpException::class);
    expect(fn () => $this->service->addParticipant($this->fixture['admin'], $event, $this->fixture['inactive']))
        ->toThrow(HttpException::class);
    $deleted = $this->fixture['learnerC'];
    $deleted->delete();
    expect(fn () => $this->service->addParticipant($this->fixture['admin'], $event, $deleted))
        ->toThrow(HttpException::class);

    app(UserAccessManager::class)->revokeFeatureAccess($this->fixture['learnerB'], 'ctf', $this->fixture['admin']);
    expect(fn () => app(CtfEventService::class)->addParticipant($this->fixture['admin'], $event, $this->fixture['learnerB']))
        ->toThrow(HttpException::class);
    expect(fn () => $this->service->addParticipant($this->fixture['learnerA'], $event, $this->fixture['learnerB']))
        ->toThrow(HttpException::class);
    expect(fn () => $this->service->addParticipant($this->fixture['platformAdmin'], $event, $this->fixture['learnerB']))
        ->toThrow(HttpException::class);
    expect(fn () => $this->service->addParticipant($this->fixture['foreignAdmin'], $event, $this->fixture['learnerB']))
        ->toThrow(HttpException::class);
});

test('draft team workflows normalize names preserve event ancestry and emit safe audits', function () {
    $event = createCtfIntegrityEvent($this->fixture, CtfEventMode::Team);
    $teamA = $this->service->createTeam($this->fixture['admin'], $event, '  Blue   Team  ');
    $teamB = $this->service->createTeam($this->fixture['admin'], $event, 'Red Team');
    expect($teamA->name)->toBe('Blue Team');
    expect(fn () => $this->service->createTeam($this->fixture['admin'], $event, 'blue team'))->toThrow(HttpException::class);
    expect(fn () => $this->service->createTeam($this->fixture['admin'], $event, '   '))->toThrow(ValidationException::class);
    $teamA = $this->service->renameTeam($this->fixture['admin'], $event, $teamA, 'Azure Team');

    $participant = $this->service->addParticipant($this->fixture['admin'], $event, $this->fixture['learnerA']);
    $membership = $this->service->assignParticipantToTeam($this->fixture['admin'], $event, $participant, $teamA);
    expect(fn () => $this->service->assignParticipantToTeam($this->fixture['admin'], $event, $participant, $teamB))
        ->toThrow(HttpException::class);
    $membership = $this->service->moveParticipantToTeam($this->fixture['admin'], $event, $participant, $teamB);
    expect($membership->team_id)->toBe($teamB->id);
    $this->service->removeTeamMember($this->fixture['admin'], $event, $membership);
    expect(CtfEventTeamMember::where('participant_id', $participant->id)->exists())->toBeFalse();

    $this->service->removeParticipant($this->fixture['admin'], $event, $participant);
    $this->service->removeTeam($this->fixture['admin'], $event, $teamA);
    $this->service->removeTeam($this->fixture['admin'], $event, $teamB);
    expect(CtfEventParticipant::whereKey($participant->id)->exists())->toBeFalse()
        ->and(CtfEventTeam::where('event_id', $event->id)->exists())->toBeFalse();

    $audits = DB::table('audit_logs')->where('subject_id', (string) $event->id)
        ->whereIn('action', [
            'ctf.event.participant.added', 'ctf.event.participant.removed',
            'ctf.event.team.created', 'ctf.event.team.renamed', 'ctf.event.team.removed',
            'ctf.event.team.member.added', 'ctf.event.team.member.moved', 'ctf.event.team.member.removed',
        ])->get();
    expect($audits->pluck('action')->unique()->sort()->values()->all())->toBe(collect([
        'ctf.event.participant.added', 'ctf.event.participant.removed',
        'ctf.event.team.created', 'ctf.event.team.renamed', 'ctf.event.team.removed',
        'ctf.event.team.member.added', 'ctf.event.team.member.moved', 'ctf.event.team.member.removed',
    ])->sort()->values()->all());
    $serialized = strtolower($audits->pluck('properties')->implode(' '));
    expect($serialized)->not->toContain('@example.test', 'candidate', 'verifier', 'raw_flag', 'flag{');
});

test('individual scheduling requires a participant and rejects all team operations and composition', function () {
    $event = createCtfIntegrityEvent($this->fixture, CtfEventMode::Individual);
    addCtfIntegrityChallenge($this->fixture, $event);
    expect(fn () => $this->service->schedule($this->fixture['admin'], $event))->toThrow(ValidationException::class);
    expect(fn () => $this->service->createTeam($this->fixture['admin'], $event, 'Forbidden'))->toThrow(HttpException::class);

    $participant = $this->service->addParticipant($this->fixture['admin'], $event, $this->fixture['learnerA']);
    $foreignTeamEvent = createCtfIntegrityEvent($this->fixture, CtfEventMode::Team);
    $foreignTeam = $this->service->createTeam($this->fixture['admin'], $foreignTeamEvent, 'Other Event');
    expect(fn () => $this->service->assignParticipantToTeam($this->fixture['admin'], $event, $participant, $foreignTeam))
        ->toThrow(HttpException::class);

    DB::table('ctf_event_teams')->insert([
        'tenant_id' => $event->tenant_id,
        'event_id' => $event->id,
        'name' => 'Privileged inconsistency',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    expect(fn () => $this->service->schedule($this->fixture['admin'], $event))->toThrow(ValidationException::class);
    DB::table('ctf_event_teams')->where('event_id', $event->id)->delete();
    expect($this->service->schedule($this->fixture['admin'], $event)->status)->toBe(CtfEventStatus::Scheduled);
});

test('team scheduling rejects missing roster missing teams unassigned participants and empty teams', function () {
    $event = createCtfIntegrityEvent($this->fixture, CtfEventMode::Team);
    addCtfIntegrityChallenge($this->fixture, $event);
    expect(fn () => $this->service->schedule($this->fixture['admin'], $event))->toThrow(ValidationException::class);

    $participant = $this->service->addParticipant($this->fixture['admin'], $event, $this->fixture['learnerA']);
    expect(fn () => $this->service->schedule($this->fixture['admin'], $event))->toThrow(ValidationException::class);
    $teamA = $this->service->createTeam($this->fixture['admin'], $event, 'Blue');
    expect(fn () => $this->service->schedule($this->fixture['admin'], $event))->toThrow(ValidationException::class);
    $this->service->assignParticipantToTeam($this->fixture['admin'], $event, $participant, $teamA);
    $this->service->createTeam($this->fixture['admin'], $event, 'Empty');
    expect(fn () => $this->service->schedule($this->fixture['admin'], $event))->toThrow(ValidationException::class);
});

test('valid team composition schedules and scheduled mutations remain atomic and activation valid', function () {
    $event = createCtfIntegrityEvent($this->fixture, CtfEventMode::Team);
    addCtfIntegrityChallenge($this->fixture, $event);
    $teamA = $this->service->createTeam($this->fixture['admin'], $event, 'Blue');
    $teamB = $this->service->createTeam($this->fixture['admin'], $event, 'Red');
    $participantA = $this->service->addParticipant($this->fixture['admin'], $event, $this->fixture['learnerA'], $teamA);
    $participantB = $this->service->addParticipant($this->fixture['admin'], $event, $this->fixture['learnerB'], $teamA);
    $participantC = $this->service->addParticipant($this->fixture['admin'], $event, $this->fixture['learnerC'], $teamB);
    $event = $this->service->schedule($this->fixture['admin'], $event);
    expect($event->status)->toBe(CtfEventStatus::Scheduled);

    expect(fn () => $this->service->addParticipant($this->fixture['admin'], $event, $this->fixture['learnerD']))
        ->toThrow(HttpException::class);
    expect(CtfEventParticipant::where('event_id', $event->id)->where('user_id', $this->fixture['learnerD']->id)->exists())->toBeFalse();
    $participantD = $this->service->addParticipant($this->fixture['admin'], $event, $this->fixture['learnerD'], $teamB);
    expect(CtfEventTeamMember::where('participant_id', $participantD->id)->value('team_id'))->toBe($teamB->id);

    $moved = $this->service->moveParticipantToTeam($this->fixture['admin'], $event, $participantB, $teamB);
    expect($moved->team_id)->toBe($teamB->id);
    expect(fn () => $this->service->removeTeamMember($this->fixture['admin'], $event, $moved))
        ->toThrow(ValidationException::class);
    expect(CtfEventTeamMember::whereKey($moved->id)->value('team_id'))->toBe($teamB->id);

    $this->service->removeParticipant($this->fixture['admin'], $event, $participantD);
    expect(CtfEventParticipant::whereKey($participantD->id)->exists())->toBeFalse()
        ->and(CtfEventTeamMember::where('participant_id', $participantD->id)->exists())->toBeFalse();
    expect(fn () => $this->service->moveParticipantToTeam($this->fixture['admin'], $event, $participantA, $teamB))
        ->toThrow(ValidationException::class);
    expect(fn () => $this->service->removeParticipant($this->fixture['admin'], $event, $participantA))
        ->toThrow(ValidationException::class);
    expect(fn () => $this->service->createTeam($this->fixture['admin'], $event, 'Empty scheduled'))
        ->toThrow(ValidationException::class);
    expect(fn () => $this->service->removeTeam($this->fixture['admin'], $event, $teamB))
        ->toThrow(ValidationException::class);

    $this->service->removeTeam($this->fixture['admin'], $event, $teamA, $teamB);
    expect(CtfEventTeam::whereKey($teamA->id)->exists())->toBeFalse()
        ->and(CtfEventTeamMember::where('participant_id', $participantA->id)->value('team_id'))->toBe($teamB->id)
        ->and(CtfEventParticipant::whereKey($participantC->id)->exists())->toBeTrue();
});

test('scheduled individual removal preserves the last-participant invariant', function () {
    $event = createCtfIntegrityEvent($this->fixture, CtfEventMode::Individual);
    addCtfIntegrityChallenge($this->fixture, $event);
    $participantA = $this->service->addParticipant($this->fixture['admin'], $event, $this->fixture['learnerA']);
    $participantB = $this->service->addParticipant($this->fixture['admin'], $event, $this->fixture['learnerB']);
    $event = $this->service->schedule($this->fixture['admin'], $event);
    $this->service->removeParticipant($this->fixture['admin'], $event, $participantB);
    expect(CtfEventParticipant::where('event_id', $event->id)->count())->toBe(1);
    expect(fn () => $this->service->removeParticipant($this->fixture['admin'], $event, $participantA))
        ->toThrow(ValidationException::class);
    expect(CtfEventParticipant::whereKey($participantA->id)->exists())->toBeTrue();
});

test('scheduled roster mutations use server starts at boundary and active terminal states reject changes', function () {
    $start = CarbonImmutable::now('UTC')->addMinute();
    $event = createCtfIntegrityEvent($this->fixture, CtfEventMode::Team, $start);
    addCtfIntegrityChallenge($this->fixture, $event);
    $team = $this->service->createTeam($this->fixture['admin'], $event, 'Blue');
    $participant = $this->service->addParticipant($this->fixture['admin'], $event, $this->fixture['learnerA'], $team);
    $event = $this->service->schedule($this->fixture['admin'], $event);

    CarbonImmutable::setTestNow($start->subSecond());
    expect($this->service->renameTeam($this->fixture['admin'], $event, $team, 'Before Start')->name)->toBe('Before Start');
    CarbonImmutable::setTestNow($start);
    expect(fn () => $this->service->renameTeam($this->fixture['admin'], $event, $team, 'At Start'))
        ->toThrow(HttpException::class);
    $event = $this->service->reconcileTimeState($this->fixture['admin'], $event, $start);
    expect($event->status)->toBe(CtfEventStatus::Active);
    expect(fn () => $this->service->removeParticipant($this->fixture['admin'], $event, $participant))
        ->toThrow(HttpException::class);
    $event = $this->service->reconcileTimeState($this->fixture['admin'], $event, $start->addHour());
    expect($event->status)->toBe(CtfEventStatus::Completed);
    expect(fn () => $this->service->renameTeam($this->fixture['admin'], $event, $team, 'Completed'))
        ->toThrow(HttpException::class);

    $cancelled = createCtfIntegrityEvent($this->fixture, CtfEventMode::Team);
    $cancelled = $this->service->cancel($this->fixture['admin'], $cancelled, 'Operasional');
    expect(fn () => $this->service->createTeam($this->fixture['admin'], $cancelled, 'Cancelled'))
        ->toThrow(HttpException::class);
});

test('activation revalidates composition and fails deterministically without mutation or fabricated membership', function () {
    $start = CarbonImmutable::now('UTC')->addMinute();
    $event = createCtfIntegrityEvent($this->fixture, CtfEventMode::Team, $start);
    addCtfIntegrityChallenge($this->fixture, $event);
    $team = $this->service->createTeam($this->fixture['admin'], $event, 'Blue');
    $participant = $this->service->addParticipant($this->fixture['admin'], $event, $this->fixture['learnerA'], $team);
    $event = $this->service->schedule($this->fixture['admin'], $event);
    DB::table('ctf_event_team_members')->where('participant_id', $participant->id)->delete();

    expect(fn () => $this->service->reconcileTimeState($this->fixture['admin'], $event, $start))
        ->toThrow(ValidationException::class);
    expect($event->fresh()->status)->toBe(CtfEventStatus::Scheduled)
        ->and(CtfEventTeamMember::where('event_id', $event->id)->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'ctf.event.activated')->where('subject_id', (string) $event->id)->exists())->toBeFalse();
});

test('access and account changes preserve historical roster and membership without automatic movement', function () {
    $event = createCtfIntegrityEvent($this->fixture, CtfEventMode::Team);
    $team = $this->service->createTeam($this->fixture['admin'], $event, 'Blue');
    $participant = $this->service->addParticipant($this->fixture['admin'], $event, $this->fixture['learnerA'], $team);
    $this->fixture['learnerA']->update(['is_active' => false]);
    app(UserAccessManager::class)->revokeFeatureAccess($this->fixture['learnerA']->fresh(), 'ctf', $this->fixture['admin']);
    Subscription::where('tenant_id', $this->fixture['tenant']->id)->update(['status' => 'expired']);

    expect(CtfEventParticipant::whereKey($participant->id)->exists())->toBeTrue()
        ->and(CtfEventTeamMember::where('participant_id', $participant->id)->value('team_id'))->toBe($team->id);
});

test('foreign event team and participant identifiers cannot cross domain boundaries', function () {
    $eventA = createCtfIntegrityEvent($this->fixture, CtfEventMode::Team);
    $eventB = createCtfIntegrityEvent($this->fixture, CtfEventMode::Team);
    $teamA = $this->service->createTeam($this->fixture['admin'], $eventA, 'A');
    $teamB = $this->service->createTeam($this->fixture['admin'], $eventB, 'B');
    $participantA = $this->service->addParticipant($this->fixture['admin'], $eventA, $this->fixture['learnerA']);
    $participantB = $this->service->addParticipant($this->fixture['admin'], $eventB, $this->fixture['learnerB']);

    expect(fn () => $this->service->assignParticipantToTeam($this->fixture['admin'], $eventA, $participantA, $teamB))
        ->toThrow(ModelNotFoundException::class);
    expect(fn () => $this->service->assignParticipantToTeam($this->fixture['admin'], $eventA, $participantB, $teamA))
        ->toThrow(ModelNotFoundException::class);
    expect(fn () => $this->service->renameTeam($this->fixture['foreignAdmin'], $eventA, $teamA, 'Forged'))
        ->toThrow(HttpException::class);

    expect(fn () => DB::table('ctf_event_team_members')->insert([
        'tenant_id' => $eventA->tenant_id,
        'event_id' => $eventA->id,
        'team_id' => $teamA->id,
        'participant_id' => $participantB->id,
        'added_by' => $this->fixture['admin']->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});
