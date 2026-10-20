<?php

use App\Enums\CtfEventMode;
use App\Enums\CtfEventStatus;
use App\Enums\UserRole;
use App\Models\CtfChallenge;
use App\Models\CtfEvent;
use App\Models\CtfEventChallenge;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CtfEventService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

$GLOBALS['ctf_event_draft_configuration_fixtures'] = [];

/** @return array<string, mixed> */
function makeCtfEventDraftConfigurationFixture(): array
{
    $owner = DB::connection('pgsql_owner');
    $now = CarbonImmutable::parse((string) $owner->scalar('SELECT CURRENT_TIMESTAMP'))->utc();
    $tenant = Tenant::factory()->make();
    $tenant->setConnection('pgsql_owner');
    $tenant->save();
    $foreignTenant = Tenant::factory()->make();
    $foreignTenant->setConnection('pgsql_owner');
    $foreignTenant->save();
    $package = Package::on('pgsql_owner')->create([
        'name' => 'Event Draft '.uniqid(),
        'slug' => 'event-draft-'.uniqid(),
        'price_monthly' => 0,
        'max_users' => 100,
        'features' => ['ctf'],
        'includes_all_modules' => false,
        'is_active' => true,
    ]);
    foreach ([$tenant, $foreignTenant] as $entitledTenant) {
        Subscription::on('pgsql_owner')->create([
            'tenant_id' => $entitledTenant->id,
            'package_id' => $package->id,
            'status' => 'active',
            'started_at' => $now->subMinute(),
        ]);
    }

    $makeUser = function (?Tenant $forTenant, UserRole $role, string $label, bool $active = true): User {
        $user = User::factory()->make([
            'tenant_id' => $forTenant?->id,
            'role' => $role,
            'is_active' => $active,
            'email' => $label.'-'.uniqid().'@example.test',
        ]);
        $user->setConnection('pgsql_owner');
        $user->save();

        return User::query()->findOrFail($user->id);
    };
    $admin = $makeUser($tenant, UserRole::TenantAdmin, 'draft-admin');
    $foreignAdmin = $makeUser($foreignTenant, UserRole::TenantAdmin, 'draft-foreign-admin');
    $learner = $makeUser($tenant, UserRole::User, 'draft-learner');
    $platformAdmin = $makeUser(null, UserRole::SuperAdmin, 'draft-platform');
    $inactiveAdmin = $makeUser($tenant, UserRole::TenantAdmin, 'draft-inactive', false);

    $challengeIds = [];
    $versionIds = [];
    foreach ([100, 200, 300] as $index => $points) {
        $challengeId = $owner->table('ctf_challenges')->insertGetId([
            'title' => "Draft Challenge {$index}",
            'description' => 'Safe platform metadata.',
            'category' => 'general',
            'difficulty' => 'beginner',
            'is_active' => true,
            'status' => 'published',
            'lifecycle_state' => 'active',
            'awareness_score_weight' => 100,
            'awareness_score_enabled' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $versionId = $owner->table('ctf_challenge_versions')->insertGetId([
            'challenge_id' => $challengeId,
            'version_number' => 1,
            'state' => 'published',
            'title' => "Published Version {$index}",
            'description' => 'Version metadata.',
            'category' => 'general',
            'difficulty' => 'beginner',
            'points' => $points,
            'hint' => 'SECRET HINT MUST NOT COPY',
            'provenance' => 'authored',
            'published_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $owner->insert("INSERT INTO ctf_challenge_version_verifiers (challenge_version_id, verifier_algorithm, normalization_version, verification_key_version, verifier, created_at, updated_at) VALUES (?, 'hmac-sha256', 'ascii-trim-casefold-v1', 1, decode(?, 'hex'), ?, ?)", [
            $versionId, bin2hex(random_bytes(32)), $now, $now,
        ]);
        $owner->table('ctf_challenges')->where('id', $challengeId)->update([
            'current_published_version_id' => $versionId,
        ]);
        $challengeIds[] = $challengeId;
        $versionIds[] = $versionId;
    }
    $unpublishedChallengeId = $owner->table('ctf_challenges')->insertGetId([
        'title' => 'No Published Version',
        'description' => 'Must be rejected.',
        'category' => 'general',
        'difficulty' => 'beginner',
        'is_active' => true,
        'status' => 'draft',
        'lifecycle_state' => 'active',
        'awareness_score_weight' => 100,
        'awareness_score_enabled' => true,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $challengeIds[] = $unpublishedChallengeId;

    $fixture = compact(
        'tenant', 'foreignTenant', 'package', 'admin', 'foreignAdmin', 'learner', 'platformAdmin', 'inactiveAdmin',
        'challengeIds', 'versionIds', 'unpublishedChallengeId', 'now',
    );
    $GLOBALS['ctf_event_draft_configuration_fixtures'][] = $fixture;

    return $fixture;
}

function createCtfEventDraftConfigurationEvent(
    array $fixture,
    CtfEventMode $mode = CtfEventMode::Individual,
    ?User $actor = null,
): CtfEvent {
    $actor ??= $fixture['admin'];

    return app(CtfEventService::class)->createDraft(
        $actor,
        $mode,
        'Draft Configuration Event',
        'Initial description.',
        $fixture['now']->addHour(),
        $fixture['now']->addHours(2),
    );
}

function addCtfEventDraftConfigurationParticipant(array $fixture, CtfEvent $event, ?User $actor = null): void
{
    app(CtfEventService::class)->addParticipant($actor ?? $fixture['admin'], $event, $fixture['learner']);
}

afterEach(function (): void {
    $runtime = DB::connection();
    while ($runtime->transactionLevel() > 0) {
        $runtime->rollBack();
    }

    $owner = DB::connection('pgsql_owner');
    foreach (array_reverse($GLOBALS['ctf_event_draft_configuration_fixtures']) as $fixture) {
        $eventIds = $owner->table('ctf_events')
            ->whereIn('tenant_id', [$fixture['tenant']->id, $fixture['foreignTenant']->id])
            ->pluck('id');
        $owner->statement('ALTER TABLE ctf_event_challenges DISABLE TRIGGER ctf_event_challenges_draft_only');
        $owner->statement('ALTER TABLE ctf_events DISABLE TRIGGER ctf_events_lifecycle_guard');
        try {
            foreach (['ctf_event_solves', 'ctf_event_attempts', 'ctf_event_team_members', 'ctf_event_teams', 'ctf_event_participants', 'ctf_event_challenges'] as $table) {
                $owner->table($table)->whereIn('event_id', $eventIds)->delete();
            }
            $owner->table('ctf_events')->whereIn('id', $eventIds)->delete();
        } finally {
            $owner->statement('ALTER TABLE ctf_events ENABLE TRIGGER ctf_events_lifecycle_guard');
            $owner->statement('ALTER TABLE ctf_event_challenges ENABLE TRIGGER ctf_event_challenges_draft_only');
        }

        $allVersionIds = $owner->table('ctf_challenge_versions')
            ->whereIn('challenge_id', $fixture['challengeIds'])
            ->pluck('id');
        $owner->table('ctf_challenge_version_verifiers')->whereIn('challenge_version_id', $allVersionIds)->delete();
        $owner->table('ctf_challenges')->whereIn('id', $fixture['challengeIds'])->update(['current_published_version_id' => null]);
        $owner->statement('ALTER TABLE ctf_challenge_versions DISABLE TRIGGER ctf_challenge_versions_immutable');
        try {
            $owner->table('ctf_challenge_versions')->whereIn('id', $allVersionIds)->delete();
        } finally {
            $owner->statement('ALTER TABLE ctf_challenge_versions ENABLE TRIGGER ctf_challenge_versions_immutable');
        }
        $owner->table('ctf_challenges')->whereIn('id', $fixture['challengeIds'])->delete();
        $userIds = collect([
            $fixture['admin'], $fixture['foreignAdmin'], $fixture['learner'], $fixture['platformAdmin'], $fixture['inactiveAdmin'],
        ])->pluck('id');
        $owner->table('audit_logs')->whereIn('actor_user_id', $userIds)->delete();
        $owner->table('subscriptions')->whereIn('tenant_id', [$fixture['tenant']->id, $fixture['foreignTenant']->id])->delete();
        $owner->table('users')->whereIn('id', $userIds)->delete();
        $owner->table('packages')->where('id', $fixture['package']->id)->delete();
        $owner->table('tenants')->whereIn('id', [$fixture['tenant']->id, $fixture['foreignTenant']->id])->delete();
    }
    $GLOBALS['ctf_event_draft_configuration_fixtures'] = [];
});

test('Draft Event updates only allowlisted configuration and supports a safe clean mode change', function () {
    $fixture = makeCtfEventDraftConfigurationFixture();
    $event = createCtfEventDraftConfigurationEvent($fixture, CtfEventMode::Team);
    $original = $event->only([
        'tenant_id', 'status', 'created_by', 'scheduled_at', 'scheduled_by', 'activated_at',
        'completed_at', 'cancelled_at', 'cancelled_by', 'cancellation_reason',
    ]);

    $updated = app(CtfEventService::class)->updateDraft(
        $fixture['admin'],
        $event,
        CtfEventMode::Individual,
        '  Updated Draft  ',
        '  Updated description.  ',
        $fixture['now']->addHours(3),
        $fixture['now']->addHours(5),
    );

    expect($updated->title)->toBe('Updated Draft')
        ->and($updated->description)->toBe('Updated description.')
        ->and($updated->mode)->toBe(CtfEventMode::Individual)
        ->and($updated->starts_at->utc()->toIso8601String())->toBe($fixture['now']->addHours(3)->toIso8601String())
        ->and($updated->ends_at->utc()->toIso8601String())->toBe($fixture['now']->addHours(5)->toIso8601String())
        ->and($updated->only(array_keys($original)))->toBe($original);
});

test('Draft update rejects invalid windows Team configuration and every non Draft state', function () {
    $fixture = makeCtfEventDraftConfigurationFixture();
    $service = app(CtfEventService::class);
    $event = createCtfEventDraftConfigurationEvent($fixture, CtfEventMode::Team);
    expect(fn () => $service->updateDraft(
        $fixture['admin'], $event, CtfEventMode::Team, 'Invalid', null,
        $fixture['now']->addHours(2), $fixture['now']->addHour(),
    ))->toThrow(ValidationException::class);

    $service->createTeam($fixture['admin'], $event, 'Blue Team');
    expect(fn () => $service->updateDraft(
        $fixture['admin'], $event, CtfEventMode::Individual, 'Still team', null,
        $fixture['now']->addHour(), $fixture['now']->addHours(2),
    ))->toThrow(HttpException::class);

    foreach ([CtfEventStatus::Scheduled, CtfEventStatus::Active, CtfEventStatus::Completed, CtfEventStatus::Cancelled] as $status) {
        $candidate = createCtfEventDraftConfigurationEvent($fixture);
        if ($status === CtfEventStatus::Cancelled) {
            $candidate = $service->cancel($fixture['admin'], $candidate, 'Cancelled for contract test.');
        } else {
            $service->addChallenge($fixture['admin'], $candidate, CtfChallenge::findOrFail($fixture['challengeIds'][0]));
            addCtfEventDraftConfigurationParticipant($fixture, $candidate);
            $candidate = $service->schedule($fixture['admin'], $candidate);
            if ($status !== CtfEventStatus::Scheduled) {
                $candidate = $service->reconcileTimeState($fixture['admin'], $candidate, $candidate->starts_at);
            }
            if ($status === CtfEventStatus::Completed) {
                $candidate = $service->reconcileTimeState($fixture['admin'], $candidate, $candidate->ends_at);
            }
        }
        expect(fn () => $service->updateDraft(
            $fixture['admin'], $candidate, CtfEventMode::Individual, 'Rejected', null,
            $fixture['now']->addHour(), $fixture['now']->addHours(2),
        ))->toThrow(HttpException::class);
    }
});

test('Draft configuration denies foreign inactive learner and Platform principals', function () {
    $fixture = makeCtfEventDraftConfigurationFixture();
    $service = app(CtfEventService::class);
    $event = createCtfEventDraftConfigurationEvent($fixture);
    $foreignEvent = createCtfEventDraftConfigurationEvent($fixture, actor: $fixture['foreignAdmin']);
    $challenge = CtfChallenge::findOrFail($fixture['challengeIds'][0]);

    foreach ([$fixture['foreignAdmin'], $fixture['learner'], $fixture['platformAdmin'], $fixture['inactiveAdmin']] as $actor) {
        expect(fn () => $service->updateDraft(
            $actor, $event, CtfEventMode::Individual, 'Forbidden', null,
            $fixture['now']->addHour(), $fixture['now']->addHours(2),
        ))->toThrow(HttpException::class)
            ->and(fn () => $service->addChallenge($actor, $event, $challenge))->toThrow(HttpException::class);
    }
    expect(fn () => $service->addChallenge($fixture['admin'], $foreignEvent, $challenge))->toThrow(HttpException::class);
});

test('Challenge addition resolves Published Version and points server side without copying secrets', function () {
    $fixture = makeCtfEventDraftConfigurationFixture();
    $service = app(CtfEventService::class);
    $event = createCtfEventDraftConfigurationEvent($fixture);
    $challenge = CtfChallenge::findOrFail($fixture['challengeIds'][0]);
    $challenge->forceFill(['current_published_version_id' => $fixture['versionIds'][1]]);

    $added = $service->addChallenge($fixture['admin'], $event, $challenge);
    expect($added->challenge_id)->toBe($fixture['challengeIds'][0])
        ->and($added->challenge_version_id)->toBe($fixture['versionIds'][0])
        ->and($added->points_snapshot)->toBe(100)
        ->and($added->position)->toBe(1)
        ->and(array_keys($added->getAttributes()))->not->toContain('verifier', 'flag', 'hint', 'title', 'description');

    expect(fn () => $service->addChallenge($fixture['admin'], $event, $challenge))->toThrow(HttpException::class)
        ->and(fn () => $service->addChallenge(
            $fixture['admin'],
            $event,
            CtfChallenge::findOrFail($fixture['unpublishedChallengeId']),
        ))->toThrow(ValidationException::class);
});

test('retired pinned Version remains visible schedule fails and explicit remove re-add pins replacement', function () {
    $fixture = makeCtfEventDraftConfigurationFixture();
    $service = app(CtfEventService::class);
    $event = createCtfEventDraftConfigurationEvent($fixture);
    $challenge = CtfChallenge::findOrFail($fixture['challengeIds'][0]);
    $pinned = $service->addChallenge($fixture['admin'], $event, $challenge);
    addCtfEventDraftConfigurationParticipant($fixture, $event);

    $owner = DB::connection('pgsql_owner');
    $owner->statement('ALTER TABLE ctf_challenge_versions DISABLE TRIGGER ctf_challenge_versions_immutable');
    try {
        $owner->table('ctf_challenge_versions')->where('id', $fixture['versionIds'][0])->update([
            'state' => 'retired', 'retired_at' => $fixture['now'],
        ]);
        $replacementId = $owner->table('ctf_challenge_versions')->insertGetId([
            'challenge_id' => $fixture['challengeIds'][0],
            'version_number' => 2,
            'state' => 'published',
            'title' => 'Replacement Version',
            'description' => 'Replacement metadata.',
            'category' => 'general',
            'difficulty' => 'beginner',
            'points' => 450,
            'provenance' => 'authored',
            'published_at' => $fixture['now'],
            'created_at' => $fixture['now'],
            'updated_at' => $fixture['now'],
        ]);
        $owner->insert("INSERT INTO ctf_challenge_version_verifiers (challenge_version_id, verifier_algorithm, normalization_version, verification_key_version, verifier, created_at, updated_at) VALUES (?, 'hmac-sha256', 'ascii-trim-casefold-v1', 1, decode(?, 'hex'), ?, ?)", [
            $replacementId, bin2hex(random_bytes(32)), $fixture['now'], $fixture['now'],
        ]);
        $owner->table('ctf_challenges')->where('id', $fixture['challengeIds'][0])->update([
            'current_published_version_id' => $replacementId,
        ]);
    } finally {
        $owner->statement('ALTER TABLE ctf_challenge_versions ENABLE TRIGGER ctf_challenge_versions_immutable');
    }

    expect(fn () => $service->schedule($fixture['admin'], $event))->toThrow(ValidationException::class)
        ->and($pinned->fresh()->challenge_version_id)->toBe($fixture['versionIds'][0]);
    $service->removeChallenge($fixture['admin'], $event, $pinned);
    $repinned = $service->addChallenge($fixture['admin'], $event, $challenge);
    expect($repinned->challenge_version_id)->toBe($replacementId)
        ->and($repinned->points_snapshot)->toBe(450);
});

test('Challenge removal and reorder are exact tenant scoped Draft mutations with contiguous safe positions', function () {
    $fixture = makeCtfEventDraftConfigurationFixture();
    $service = app(CtfEventService::class);
    $event = createCtfEventDraftConfigurationEvent($fixture);
    $rows = collect(array_slice($fixture['challengeIds'], 0, 3))
        ->map(fn (int $id): CtfEventChallenge => $service->addChallenge(
            $fixture['admin'], $event, CtfChallenge::findOrFail($id),
        ));
    $orderedIds = [$rows[2]->id, $rows[0]->id, $rows[1]->id];
    $service->reorderChallenges($fixture['admin'], $event, $orderedIds);

    expect(CtfEventChallenge::query()->where('event_id', $event->id)->orderBy('position')->pluck('id')->all())
        ->toBe($orderedIds)
        ->and(CtfEventChallenge::query()->where('event_id', $event->id)->orderBy('position')->pluck('position')->all())
        ->toBe([1, 2, 3]);
    foreach ([[$rows[0]->id, $rows[0]->id, $rows[2]->id], [$rows[0]->id, $rows[1]->id]] as $invalidOrder) {
        expect(fn () => $service->reorderChallenges($fixture['admin'], $event, $invalidOrder))
            ->toThrow(ValidationException::class);
    }

    $foreignEvent = createCtfEventDraftConfigurationEvent($fixture, actor: $fixture['foreignAdmin']);
    $foreignRow = $service->addChallenge(
        $fixture['foreignAdmin'], $foreignEvent, CtfChallenge::findOrFail($fixture['challengeIds'][0]),
    );
    expect(fn () => $service->removeChallenge($fixture['admin'], $event, $foreignRow))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $service->reorderChallenges(
            $fixture['admin'], $event, [$rows[0]->id, $rows[1]->id, $foreignRow->id],
        ))->toThrow(ValidationException::class);

    $service->removeChallenge($fixture['admin'], $event, $rows[1]);
    expect(CtfEventChallenge::query()->whereKey($rows[1]->id)->exists())->toBeFalse();
    addCtfEventDraftConfigurationParticipant($fixture, $event);
    $scheduled = $service->schedule($fixture['admin'], $event);
    expect(fn () => $service->removeChallenge($fixture['admin'], $scheduled, $rows[0]))->toThrow(HttpException::class)
        ->and(fn () => $service->reorderChallenges($fixture['admin'], $scheduled, [$rows[2]->id, $rows[0]->id]))
        ->toThrow(HttpException::class);
});

test('Draft configuration audits are transactional and contain safe metadata only', function () {
    $fixture = makeCtfEventDraftConfigurationFixture();
    $service = app(CtfEventService::class);
    $event = createCtfEventDraftConfigurationEvent($fixture);
    $service->updateDraft(
        $fixture['admin'], $event, CtfEventMode::Individual, 'Audit Event', null,
        $fixture['now']->addHour(), $fixture['now']->addHours(2),
    );
    $first = $service->addChallenge(
        $fixture['admin'], $event, CtfChallenge::findOrFail($fixture['challengeIds'][0]),
    );
    $second = $service->addChallenge(
        $fixture['admin'], $event, CtfChallenge::findOrFail($fixture['challengeIds'][1]),
    );
    $service->reorderChallenges($fixture['admin'], $event, [$second->id, $first->id]);
    $service->removeChallenge($fixture['admin'], $event, $first);

    $audits = DB::table('audit_logs')
        ->where('actor_user_id', $fixture['admin']->id)
        ->whereIn('action', [
            'ctf.event.draft.updated', 'ctf.event.challenge.added',
            'ctf.event.challenge.removed', 'ctf.event.challenge.reordered',
        ])
        ->get();
    expect($audits->pluck('action')->countBy()->all())->toBe([
        'ctf.event.draft.updated' => 1,
        'ctf.event.challenge.added' => 2,
        'ctf.event.challenge.reordered' => 1,
        'ctf.event.challenge.removed' => 1,
    ])->and(strtolower($audits->pluck('properties')->implode(' ')))
        ->not->toContain('flag', 'verifier', 'candidate', 'secret hint');
});
