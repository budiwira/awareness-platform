<?php

use App\Enums\CtfEventMode;
use App\Enums\CtfEventStatus;
use App\Enums\UserRole;
use App\Models\CtfEvent;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CtfEventAnalyticsProjection;
use App\Services\CtfEventLeaderboardProjection;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

$GLOBALS['ctf_event_leaderboard_fixtures'] = [];

/** @return array<string, mixed> */
function makeCtfEventLeaderboardFixture(CtfEventMode $mode = CtfEventMode::Individual, int $learnerCount = 6): array
{
    $owner = DB::connection('pgsql_owner');
    $now = CarbonImmutable::parse((string) $owner->scalar('SELECT CURRENT_TIMESTAMP'));

    $tenant = Tenant::factory()->make();
    $tenant->setConnection('pgsql_owner');
    $tenant->save();
    $foreignTenant = Tenant::factory()->make();
    $foreignTenant->setConnection('pgsql_owner');
    $foreignTenant->save();
    $package = Package::on('pgsql_owner')->create([
        'name' => 'Event Leaderboard '.uniqid(),
        'slug' => 'event-leaderboard-'.uniqid(),
        'price_monthly' => 100,
        'max_users' => 100,
        'features' => ['ctf'],
        'includes_all_modules' => false,
        'is_active' => true,
    ]);
    $subscriptions = [];
    foreach ([$tenant, $foreignTenant] as $entitledTenant) {
        $subscriptions[] = Subscription::on('pgsql_owner')->create([
            'tenant_id' => $entitledTenant->id,
            'package_id' => $package->id,
            'kind' => 'standard',
            'status' => 'active',
            'started_at' => now()->subHour(),
        ]);
    }

    $makeUser = function (?Tenant $forTenant, UserRole $role, string $name, bool $show = true): User {
        $user = User::factory()->make([
            'tenant_id' => $forTenant?->id,
            'role' => $role,
            'name' => $name,
            'email' => strtolower(str_replace(' ', '-', $name)).'-'.uniqid().'@example.test',
            'is_active' => true,
            'show_on_leaderboard' => $show,
        ]);
        $user->setConnection('pgsql_owner');
        $user->save();

        return $user;
    };

    $admin = $makeUser($tenant, UserRole::TenantAdmin, 'Event Admin');
    $inactiveAdmin = $makeUser($tenant, UserRole::TenantAdmin, 'Inactive Event Admin');
    $inactiveAdmin->setConnection('pgsql_owner');
    $inactiveAdmin->forceFill(['is_active' => false])->save();
    $foreignAdmin = $makeUser($foreignTenant, UserRole::TenantAdmin, 'Foreign Event Admin');
    $learners = [];
    for ($index = 0; $index < $learnerCount; $index++) {
        $learners[] = $makeUser($tenant, UserRole::User, "Event Learner {$index}", $index !== 1);
    }
    $outsider = $makeUser($tenant, UserRole::User, 'Event Outsider');
    $foreignLearner = $makeUser($foreignTenant, UserRole::User, 'Foreign Event Learner');
    $platformAdmin = $makeUser(null, UserRole::SuperAdmin, 'Platform Event Admin');

    $challengeIds = [];
    $versionIds = [];
    foreach ([60, 40, 100, 30] as $position => $points) {
        $challengeId = $owner->table('ctf_challenges')->insertGetId([
            'title' => "Event Leaderboard Challenge {$position}",
            'description' => 'Leaderboard fixture content.',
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
            'title' => "Pinned Leaderboard Version {$position}",
            'description' => 'Pinned safe content.',
            'category' => 'general',
            'difficulty' => 'beginner',
            'points' => $points * 10,
            'hint' => 'LEADERBOARD SECRET HINT',
            'provenance' => 'authored',
            'published_at' => $now->subDay(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $owner->table('ctf_challenges')->where('id', $challengeId)->update([
            'current_published_version_id' => $versionId,
        ]);
        $challengeIds[] = $challengeId;
        $versionIds[] = $versionId;
    }

    $eventId = $owner->table('ctf_events')->insertGetId([
        'tenant_id' => $tenant->id,
        'mode' => $mode->value,
        'title' => 'Leaderboard Event '.uniqid(),
        'description' => 'Explicit Event competition.',
        'status' => CtfEventStatus::Draft->value,
        'starts_at' => $now->addHour(),
        'ends_at' => $now->addHours(2),
        'created_by' => $admin->id,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $eventChallengeIds = [];
    foreach ($challengeIds as $position => $challengeId) {
        $eventChallengeIds[] = $owner->table('ctf_event_challenges')->insertGetId([
            'tenant_id' => $tenant->id,
            'event_id' => $eventId,
            'challenge_id' => $challengeId,
            'challenge_version_id' => $versionIds[$position],
            'points_snapshot' => [60, 40, 100, 30][$position],
            'position' => $position + 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    $participantIds = [];
    foreach ($learners as $learner) {
        $participantIds[] = $owner->table('ctf_event_participants')->insertGetId([
            'tenant_id' => $tenant->id,
            'event_id' => $eventId,
            'user_id' => $learner->id,
            'added_by' => $admin->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    $teamIds = [];
    if ($mode === CtfEventMode::Team) {
        foreach (['Alpha', 'Beta', 'Gamma', 'Delta'] as $name) {
            $teamIds[] = $owner->table('ctf_event_teams')->insertGetId([
                'tenant_id' => $tenant->id,
                'event_id' => $eventId,
                'name' => $name,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        $teamAssignments = [0, 0, 1, 2, 3, 3];
        foreach ($participantIds as $index => $participantId) {
            $owner->table('ctf_event_team_members')->insert([
                'tenant_id' => $tenant->id,
                'event_id' => $eventId,
                'team_id' => $teamIds[$teamAssignments[$index]],
                'participant_id' => $participantId,
                'added_by' => $admin->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    setCtfEventLeaderboardStatus($eventId, CtfEventStatus::Scheduled, $admin->id, $now);

    $fixture = compact(
        'tenant', 'foreignTenant', 'package', 'subscriptions', 'admin', 'inactiveAdmin', 'foreignAdmin', 'learners', 'outsider', 'foreignLearner', 'platformAdmin',
        'challengeIds', 'versionIds', 'eventId', 'eventChallengeIds', 'participantIds', 'teamIds', 'now',
    );
    $GLOBALS['ctf_event_leaderboard_fixtures'][] = $fixture;

    return $fixture;
}

function setCtfEventLeaderboardStatus(int $eventId, CtfEventStatus $status, int $adminId, CarbonImmutable $now): void
{
    $owner = DB::connection('pgsql_owner');
    $owner->statement('ALTER TABLE ctf_events DISABLE TRIGGER ctf_events_lifecycle_guard');
    try {
        $owner->table('ctf_events')->where('id', $eventId)->update([
            'status' => $status->value,
            'scheduled_at' => $status === CtfEventStatus::Draft ? null : $now->subMinute(),
            'scheduled_by' => $status === CtfEventStatus::Draft ? null : $adminId,
            'activated_at' => $status === CtfEventStatus::Active ? $now : null,
            'completed_at' => $status === CtfEventStatus::Completed ? $now : null,
            'cancelled_at' => $status === CtfEventStatus::Cancelled ? $now : null,
            'cancelled_by' => $status === CtfEventStatus::Cancelled ? $adminId : null,
            'cancellation_reason' => $status === CtfEventStatus::Cancelled ? 'Event cancelled safely.' : null,
            'updated_at' => $now,
        ]);
    } finally {
        $owner->statement('ALTER TABLE ctf_events ENABLE TRIGGER ctf_events_lifecycle_guard');
    }
}

function recordCtfEventLeaderboardSolve(
    array $fixture,
    int $subjectIndex,
    int $challengeIndex,
    CarbonImmutable $solvedAt,
    ?int $actorIndex = null,
): void {
    $owner = DB::connection('pgsql_owner');
    $actorIndex ??= $subjectIndex;
    $teamId = $fixture['teamIds'][$subjectIndex] ?? null;
    $participantId = $fixture['participantIds'][$actorIndex];
    $attemptId = $owner->table('ctf_event_attempts')->insertGetId([
        'tenant_id' => $fixture['tenant']->id,
        'event_id' => $fixture['eventId'],
        'event_challenge_id' => $fixture['eventChallengeIds'][$challengeIndex],
        'participant_id' => $participantId,
        'actor_user_id' => $fixture['learners'][$actorIndex]->id,
        'team_id' => $teamId,
        'outcome' => 'correct',
        'submitted_at' => $solvedAt,
        'grading_version' => 'leaderboard-test-v1',
        'created_at' => $solvedAt,
        'updated_at' => $solvedAt,
    ]);
    $owner->table('ctf_event_solves')->insert([
        'tenant_id' => $fixture['tenant']->id,
        'event_id' => $fixture['eventId'],
        'event_challenge_id' => $fixture['eventChallengeIds'][$challengeIndex],
        'participant_id' => $teamId === null ? $fixture['participantIds'][$subjectIndex] : null,
        'team_id' => $teamId,
        'solved_by_user_id' => $fixture['learners'][$actorIndex]->id,
        'winning_attempt_id' => $attemptId,
        'awarded_points_snapshot' => [60, 40, 100, 30][$challengeIndex],
        'solved_at' => $solvedAt,
        'grading_version' => 'leaderboard-test-v1',
        'provenance' => 'authoritative_event_runtime',
        'created_at' => $solvedAt,
        'updated_at' => $solvedAt,
    ]);
}

function recordCtfEventAnalyticsIncorrectAttempt(array $fixture, int $participantIndex, int $challengeIndex, ?int $teamIndex = null): void
{
    DB::connection('pgsql_owner')->table('ctf_event_attempts')->insert([
        'tenant_id' => $fixture['tenant']->id,
        'event_id' => $fixture['eventId'],
        'event_challenge_id' => $fixture['eventChallengeIds'][$challengeIndex],
        'participant_id' => $fixture['participantIds'][$participantIndex],
        'actor_user_id' => $fixture['learners'][$participantIndex]->id,
        'team_id' => $teamIndex === null ? null : $fixture['teamIds'][$teamIndex],
        'outcome' => 'incorrect',
        'submitted_at' => $fixture['now'],
        'grading_version' => 'analytics-test-v1',
        'created_at' => $fixture['now'],
        'updated_at' => $fixture['now'],
    ]);
}

afterEach(function (): void {
    $runtime = DB::connection();
    while ($runtime->transactionLevel() > 0) {
        $runtime->rollBack();
    }

    $owner = DB::connection('pgsql_owner');
    foreach (array_reverse($GLOBALS['ctf_event_leaderboard_fixtures']) as $fixture) {
        $owner->statement('ALTER TABLE ctf_event_attempts DISABLE TRIGGER ctf_event_attempts_immutable');
        $owner->statement('ALTER TABLE ctf_event_solves DISABLE TRIGGER ctf_event_solves_immutable');
        $owner->statement('ALTER TABLE ctf_event_challenges DISABLE TRIGGER ctf_event_challenges_draft_only');
        $owner->statement('ALTER TABLE ctf_events DISABLE TRIGGER ctf_events_lifecycle_guard');
        $owner->statement('ALTER TABLE ctf_challenge_versions DISABLE TRIGGER ctf_challenge_versions_immutable');
        try {
            foreach (['ctf_event_solves', 'ctf_event_attempts', 'ctf_event_team_members', 'ctf_event_teams', 'ctf_event_participants', 'ctf_event_challenges'] as $table) {
                $owner->table($table)->where('event_id', $fixture['eventId'])->delete();
            }
            $owner->table('ctf_events')->where('id', $fixture['eventId'])->delete();
            $allVersionIds = $owner->table('ctf_challenge_versions')
                ->whereIn('challenge_id', $fixture['challengeIds'])
                ->pluck('id');
            $owner->table('ctf_challenges')->whereIn('id', $fixture['challengeIds'])->update(['current_published_version_id' => null]);
            $owner->table('ctf_challenge_versions')->whereIn('id', $allVersionIds)->delete();
            $owner->table('ctf_challenges')->whereIn('id', $fixture['challengeIds'])->delete();
            foreach ([$fixture['admin'], $fixture['inactiveAdmin'], $fixture['foreignAdmin'], ...$fixture['learners'], $fixture['outsider'], $fixture['foreignLearner'], $fixture['platformAdmin']] as $user) {
                User::on('pgsql_owner')->whereKey($user->id)->forceDelete();
            }
            Subscription::on('pgsql_owner')->whereIn('id', collect($fixture['subscriptions'])->pluck('id'))->delete();
            Tenant::on('pgsql_owner')->whereIn('id', [$fixture['tenant']->id, $fixture['foreignTenant']->id])->delete();
            Package::on('pgsql_owner')->whereKey($fixture['package']->id)->delete();
        } finally {
            $owner->statement('ALTER TABLE ctf_challenge_versions ENABLE TRIGGER ctf_challenge_versions_immutable');
            $owner->statement('ALTER TABLE ctf_events ENABLE TRIGGER ctf_events_lifecycle_guard');
            $owner->statement('ALTER TABLE ctf_event_challenges ENABLE TRIGGER ctf_event_challenges_draft_only');
            $owner->statement('ALTER TABLE ctf_event_solves ENABLE TRIGGER ctf_event_solves_immutable');
            $owner->statement('ALTER TABLE ctf_event_attempts ENABLE TRIGGER ctf_event_attempts_immutable');
        }
    }
    $GLOBALS['ctf_event_leaderboard_fixtures'] = [];
});

test('individual learner Event leaderboard ranks only visible eligible participants with deterministic ties', function () {
    $fixture = makeCtfEventLeaderboardFixture();
    $time = $fixture['now'];
    recordCtfEventLeaderboardSolve($fixture, 0, 0, $time->addMinutes(5));
    recordCtfEventLeaderboardSolve($fixture, 0, 1, $time->addMinutes(10));
    recordCtfEventLeaderboardSolve($fixture, 1, 0, $time->addMinutes(2));
    recordCtfEventLeaderboardSolve($fixture, 1, 1, $time->addMinutes(8));
    recordCtfEventLeaderboardSolve($fixture, 2, 2, $time->addMinutes(7));
    recordCtfEventLeaderboardSolve($fixture, 3, 2, $time->addMinutes(7));

    $projection = app(CtfEventLeaderboardProjection::class)->leaderboard(
        $fixture['learners'][0],
        CtfEvent::on('pgsql_owner')->findOrFail($fixture['eventId']),
    );
    $entries = $projection['entries'];

    expect(array_column($entries, 'participant_id'))->toBe([
        $fixture['participantIds'][0],
        $fixture['participantIds'][2],
        $fixture['participantIds'][3],
        $fixture['participantIds'][4],
        $fixture['participantIds'][5],
    ])->and(array_column($entries, 'rank'))->toBe([1, 2, 3, 4, 5])
        ->and($entries[0]['total_points'])->toBe(100)
        ->and($entries[0]['challenges_solved'])->toBe(2)
        ->and($entries[3]['total_points'])->toBe(0)
        ->and($entries[3]['challenges_solved'])->toBe(0)
        ->and($entries[3]['last_solved_at'])->toBeNull()
        ->and($entries[0]['user_id'])->toBe($fixture['learners'][0]->id)
        ->and($projection['own']['participant_id'])->toBe($fixture['participantIds'][0]);
});

test('Event leaderboard paginates a bounded visible population while preserving global ranks and private own result', function () {
    $fixture = makeCtfEventLeaderboardFixture(CtfEventMode::Individual, 46);
    $route = route('user.ctf.events.leaderboard', $fixture['eventId']);

    $response = $this->actingAs($fixture['learners'][0])
        ->getJson("{$route}?page=2")
        ->assertOk()
        ->assertJsonPath('pagination.current_page', 2)
        ->assertJsonPath('pagination.per_page', CtfEventLeaderboardProjection::PAGE_SIZE)
        ->assertJsonPath('pagination.total', 45)
        ->assertJsonPath('pagination.last_page', 3)
        ->assertJsonPath('pagination.from', 21)
        ->assertJsonPath('pagination.to', 40)
        ->assertJsonCount(CtfEventLeaderboardProjection::PAGE_SIZE, 'entries');

    $payload = $response->json();

    expect(array_column($payload['entries'], 'rank'))->toBe(range(21, 40))
        ->and(array_column($payload['entries'], 'user_id'))->not->toContain($fixture['learners'][1]->id)
        ->and($payload['own']['user_id'])->toBe($fixture['learners'][0]->id)
        ->and($payload['own']['rank'])->toBe(1);

    $administrative = $this->actingAs($fixture['admin'])
        ->getJson(route('tenant.ctf.events.leaderboard', ['event' => $fixture['eventId'], 'page' => 1]))
        ->assertOk()
        ->assertJsonPath('pagination.total', 46)
        ->assertJsonPath('pagination.current_page', 1)
        ->assertJsonCount(CtfEventLeaderboardProjection::PAGE_SIZE, 'entries')
        ->json();

    expect(array_column($administrative['entries'], 'rank'))->toBe(range(1, 20))
        ->and(array_column($administrative['entries'], 'user_id'))->toContain($fixture['learners'][1]->id);

    $this->actingAs($fixture['learners'][0])->getJson("{$route}?page=0")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('page');
});

test('opted out learner is private to peers but retains own result while Tenant Admin retains full standings', function () {
    $fixture = makeCtfEventLeaderboardFixture();
    recordCtfEventLeaderboardSolve($fixture, 1, 0, $fixture['now']->addMinutes(2));
    recordCtfEventLeaderboardSolve($fixture, 1, 1, $fixture['now']->addMinutes(8));
    recordCtfEventLeaderboardSolve($fixture, 0, 0, $fixture['now']->addMinutes(3));
    $event = CtfEvent::on('pgsql_owner')->findOrFail($fixture['eventId']);

    $peer = app(CtfEventLeaderboardProjection::class)->leaderboard($fixture['learners'][0], $event);
    $private = app(CtfEventLeaderboardProjection::class)->leaderboard($fixture['learners'][1], $event);
    $administrative = app(CtfEventLeaderboardProjection::class)->leaderboard($fixture['admin'], $event);

    expect(array_column($peer['entries'], 'user_id'))->not->toContain($fixture['learners'][1]->id)
        ->and($peer['own']['user_id'])->toBe($fixture['learners'][0]->id)
        ->and($private['own'])->toMatchArray([
            'rank' => 1,
            'participant_id' => $fixture['participantIds'][1],
            'user_id' => $fixture['learners'][1]->id,
            'total_points' => 100,
            'challenges_solved' => 2,
        ])
        ->and(array_column($private['entries'], 'user_id'))->not->toContain($fixture['learners'][1]->id)
        ->and(array_column($administrative['entries'], 'user_id'))->toContain($fixture['learners'][1]->id)
        ->and($administrative['own'])->toBeNull();

    $this->actingAs($fixture['admin'])
        ->get(route('tenant.ctf.events.show', $fixture['eventId']))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('Tenant/Ctf/Events/Show')
            ->has('event.participants', 6)
            ->where('event.participants.1.name', $fixture['learners'][1]->name)
            ->has('leaderboard.entries', 6));
});

test('inactive deleted and CTF denied participants are absent only from learner visible individual standings', function () {
    $fixture = makeCtfEventLeaderboardFixture();
    $owner = DB::connection('pgsql_owner');
    $owner->table('users')->where('id', $fixture['learners'][2]->id)->update(['is_active' => false]);
    $owner->table('users')->where('id', $fixture['learners'][3]->id)->update(['deleted_at' => $fixture['now']]);
    $featureAccessId = $owner->table('user_feature_access')->insertGetId([
        'tenant_id' => $fixture['tenant']->id,
        'user_id' => $fixture['learners'][4]->id,
        'feature_key' => 'ctf',
        'is_allowed' => false,
        'granted_by' => $fixture['admin']->id,
        'granted_at' => $fixture['now'],
        'created_at' => $fixture['now'],
        'updated_at' => $fixture['now'],
    ]);

    try {
        $event = CtfEvent::on('pgsql_owner')->findOrFail($fixture['eventId']);
        $learner = app(CtfEventLeaderboardProjection::class)->leaderboard($fixture['learners'][0], $event);
        $admin = app(CtfEventLeaderboardProjection::class)->leaderboard($fixture['admin'], $event);

        expect(array_column($learner['entries'], 'user_id'))->toBe([
            $fixture['learners'][0]->id,
            $fixture['learners'][5]->id,
        ])->and($learner['entries'])->toHaveCount(2)
            ->and($admin['entries'])->toHaveCount(6);
    } finally {
        $owner->table('user_feature_access')->where('id', $featureAccessId)->delete();
        $owner->table('users')->where('id', $fixture['learners'][2]->id)->update(['is_active' => true]);
        $owner->table('users')->where('id', $fixture['learners'][3]->id)->update(['deleted_at' => null]);
    }
});

test('Event score remains pinned to awarded snapshots while privacy preference takes effect immediately', function () {
    $fixture = makeCtfEventLeaderboardFixture();
    recordCtfEventLeaderboardSolve($fixture, 0, 0, $fixture['now']);
    $event = CtfEvent::on('pgsql_owner')->findOrFail($fixture['eventId']);
    $before = app(CtfEventLeaderboardProjection::class)->leaderboard($fixture['learners'][0], $event);

    $owner = DB::connection('pgsql_owner');
    $owner->statement('ALTER TABLE ctf_challenge_versions DISABLE TRIGGER ctf_challenge_versions_immutable');
    try {
        $owner->table('ctf_challenge_versions')->where('id', $fixture['versionIds'][0])->update(['points' => 999999]);
        $afterPointChange = app(CtfEventLeaderboardProjection::class)->leaderboard($fixture['learners'][0], $event);

        $owner->transaction(function () use ($fixture, $owner): void {
            $owner->table('ctf_challenge_versions')->where('id', $fixture['versionIds'][0])->update([
                'state' => 'retired',
                'retired_at' => $fixture['now'],
            ]);
            $replacementId = $owner->table('ctf_challenge_versions')->insertGetId([
                'challenge_id' => $fixture['challengeIds'][0],
                'version_number' => 2,
                'state' => 'published',
                'title' => 'Replacement Standalone Version',
                'description' => 'Must not alter Event history.',
                'category' => 'malware',
                'difficulty' => 'advanced',
                'points' => 1,
                'provenance' => 'authored',
                'published_at' => $fixture['now'],
                'created_at' => $fixture['now'],
                'updated_at' => $fixture['now'],
            ]);
            $owner->table('ctf_challenges')->where('id', $fixture['challengeIds'][0])->update([
                'current_published_version_id' => $replacementId,
            ]);
        });
    } finally {
        $owner->statement('ALTER TABLE ctf_challenge_versions ENABLE TRIGGER ctf_challenge_versions_immutable');
    }
    $owner->table('users')->where('id', $fixture['learners'][0]->id)->update(['show_on_leaderboard' => false]);

    $after = app(CtfEventLeaderboardProjection::class)->leaderboard($fixture['learners'][0], $event);
    expect($afterPointChange)->toBe($before)
        ->and(array_column($after['entries'], 'user_id'))->not->toContain($fixture['learners'][0]->id)
        ->and($after['own']['total_points'])->toBe(60)
        ->and(json_encode($after, JSON_THROW_ON_ERROR))->not->toContain('awareness', 'standalone');
});

test('Team Event leaderboard owns score by Team with provenance only actor and deterministic zero rows', function () {
    $fixture = makeCtfEventLeaderboardFixture(CtfEventMode::Team);
    recordCtfEventLeaderboardSolve($fixture, 0, 0, $fixture['now']->addMinutes(10), 0);
    recordCtfEventLeaderboardSolve($fixture, 0, 1, $fixture['now']->addMinutes(12), 1);
    recordCtfEventLeaderboardSolve($fixture, 1, 2, $fixture['now']->addMinutes(5), 2);
    recordCtfEventLeaderboardSolve($fixture, 2, 2, $fixture['now']->addMinutes(5), 3);

    DB::connection('pgsql_owner')->table('ctf_event_team_members')
        ->where('event_id', $fixture['eventId'])
        ->where('participant_id', $fixture['participantIds'][1])
        ->update(['team_id' => $fixture['teamIds'][3]]);

    $projection = app(CtfEventLeaderboardProjection::class)->leaderboard(
        $fixture['learners'][1],
        CtfEvent::on('pgsql_owner')->findOrFail($fixture['eventId']),
    );
    $entries = $projection['entries'];

    expect(array_column($entries, 'team_id'))->toBe([
        $fixture['teamIds'][0],
        $fixture['teamIds'][1],
        $fixture['teamIds'][2],
        $fixture['teamIds'][3],
    ])->and($entries[0]['total_points'])->toBe(100)
        ->and($entries[0]['challenges_solved'])->toBe(2)
        ->and($entries[3]['total_points'])->toBe(0)
        ->and(array_keys($entries[0]))->toBe([
            'rank', 'team_id', 'team_name', 'total_points', 'challenges_solved', 'last_solved_at',
        ])
        ->and($projection['own'])->toBeNull()
        ->and(json_encode($projection, JSON_THROW_ON_ERROR))->not->toContain('solved_by_user_id', 'user_id', 'participant_id');
});

test('Event leaderboard executes one set based aggregate query without per row lookups', function () {
    $fixture = makeCtfEventLeaderboardFixture();
    $connection = DB::connection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    app(CtfEventLeaderboardProjection::class)->leaderboard(
        $fixture['learners'][0],
        CtfEvent::on('pgsql_owner')->findOrFail($fixture['eventId']),
    );

    $aggregateQueries = collect($connection->getQueryLog())
        ->pluck('query')
        ->filter(fn (string $query): bool => str_contains($query, 'WITH aggregated AS'));
    $connection->disableQueryLog();

    expect($aggregateQueries)->toHaveCount(1)
        ->and($aggregateQueries->first())->toContain('row_number() OVER', 'LEFT JOIN ctf_event_solves');
});

test('participant and own Tenant Admin access Event leaderboard while unauthorized principals are denied', function () {
    $fixture = makeCtfEventLeaderboardFixture();
    $learnerRoute = route('user.ctf.events.leaderboard', $fixture['eventId']);
    $tenantRoute = route('tenant.ctf.events.leaderboard', $fixture['eventId']);

    $this->get($learnerRoute)->assertRedirect(route('login'));
    $this->actingAs($fixture['learners'][0])->get($learnerRoute)->assertOk();
    $this->actingAs($fixture['admin'])->get($tenantRoute)->assertOk();
    $this->actingAs($fixture['outsider'])->get($learnerRoute)->assertNotFound();
    $this->actingAs($fixture['foreignLearner'])->get($learnerRoute)->assertNotFound();
    $this->actingAs($fixture['platformAdmin'])->get($learnerRoute)->assertForbidden();
    $this->actingAs($fixture['platformAdmin'])->get($tenantRoute)->assertForbidden();
    $this->actingAs($fixture['admin'])->get($learnerRoute)->assertForbidden();
    $this->actingAs($fixture['learners'][0])->get($tenantRoute)->assertForbidden();
});

test('Event leaderboard response is an exact safe projection without attempts secrets or unrelated scores', function () {
    $fixture = makeCtfEventLeaderboardFixture();
    recordCtfEventLeaderboardSolve($fixture, 0, 0, $fixture['now']);

    $response = $this->actingAs($fixture['learners'][0])
        ->getJson(route('user.ctf.events.leaderboard', $fixture['eventId']))
        ->assertOk()
        ->assertJsonStructure([
            'event_id', 'mode', 'status',
            'entries' => [[
                'rank', 'participant_id', 'user_id', 'display_name', 'avatar_path',
                'total_points', 'challenges_solved', 'last_solved_at',
            ]],
            'own' => [
                'rank', 'participant_id', 'user_id', 'display_name', 'avatar_path',
                'total_points', 'challenges_solved', 'last_solved_at',
            ],
            'pagination' => [
                'current_page', 'per_page', 'total', 'last_page', 'from', 'to',
            ],
        ]);
    $payload = $response->json();
    $encoded = json_encode($payload, JSON_THROW_ON_ERROR);

    expect(array_keys($payload))->toBe(['event_id', 'mode', 'status', 'entries', 'own', 'pagination'])
        ->and(array_keys($payload['entries'][0]))->toBe([
            'rank', 'participant_id', 'user_id', 'display_name', 'avatar_path',
            'total_points', 'challenges_solved', 'last_solved_at',
        ])
        ->and(array_column($payload['entries'], 'user_id'))->not->toContain($fixture['learners'][1]->id)
        ->and($encoded)->not->toContain($fixture['learners'][1]->name)
        ->and($encoded)->not->toContain(
            '@example.test', 'tenant_id', 'attempt', 'outcome', 'candidate', 'verifier',
            'raw_flag', 'hint', 'show_on_leaderboard', 'awareness', 'standalone',
        );
});

test('Scheduled Active Completed and Cancelled standings remain visible while Draft is inaccessible', function () {
    $fixture = makeCtfEventLeaderboardFixture();
    $route = route('user.ctf.events.leaderboard', $fixture['eventId']);

    foreach ([
        CtfEventStatus::Scheduled,
        CtfEventStatus::Active,
        CtfEventStatus::Completed,
        CtfEventStatus::Cancelled,
    ] as $status) {
        setCtfEventLeaderboardStatus($fixture['eventId'], $status, $fixture['admin']->id, $fixture['now']);
        $this->actingAs($fixture['learners'][0])->getJson($route)
            ->assertOk()
            ->assertJsonPath('status', $status->value)
            ->assertJsonCount(5, 'entries');
    }

    setCtfEventLeaderboardStatus($fixture['eventId'], CtfEventStatus::Draft, $fixture['admin']->id, $fixture['now']);
    $this->actingAs($fixture['learners'][0])->getJson($route)->assertNotFound();
    $this->actingAs($fixture['admin'])
        ->getJson(route('tenant.ctf.events.leaderboard', $fixture['eventId']))
        ->assertNotFound();
});

test('Individual Event analytics uses Participant denominators authoritative evidence and the existing leaderboard', function () {
    $fixture = makeCtfEventLeaderboardFixture(CtfEventMode::Individual, 3);
    recordCtfEventLeaderboardSolve($fixture, 0, 0, $fixture['now']->addMinute());
    recordCtfEventAnalyticsIncorrectAttempt($fixture, 1, 1);
    recordCtfEventAnalyticsIncorrectAttempt($fixture, 1, 1);
    $event = CtfEvent::on('pgsql_owner')->findOrFail($fixture['eventId']);

    $analytics = app(CtfEventAnalyticsProjection::class)->forEvent($fixture['admin'], $event);
    $leaderboard = app(CtfEventLeaderboardProjection::class)->leaderboard($fixture['admin'], $event);

    expect($analytics['summary'])->toMatchArray([
        'challenge_count' => 4,
        'participant_count' => 3,
        'team_count' => null,
        'solve_count' => 1,
        'incorrect_attempt_count' => 2,
        'eligible_unit_count' => 3,
        'engaged_unit_count' => 2,
        'engagement_rate' => 66.67,
        'total_possible_snapshot_points' => 230,
    ])->and($analytics['challenges'][0])->toMatchArray([
        'eligible_units' => 3,
        'solved_units' => 1,
        'solve_rate' => 33.33,
        'incorrect_attempts' => 0,
    ])->and($analytics['challenges'][1])->toMatchArray([
        'eligible_units' => 3,
        'solved_units' => 0,
        'solve_rate' => 0.0,
        'incorrect_attempts' => 2,
    ])->and($analytics['hardest_challenge']['event_challenge_id'])->toBe($fixture['eventChallengeIds'][1])
        ->and($analytics['categories'])->toBe([[
            'category' => 'general',
            'challenge_count' => 4,
            'solve_opportunities' => 12,
            'successful_solves' => 1,
            'solve_rate' => 8.33,
        ]])
        ->and($analytics['leaderboard'])->toBe($leaderboard)
        ->and($analytics['leaderboard']['entries'])->toHaveCount(3)
        ->and($analytics['leaderboard']['entries'][2]['total_points'])->toBe(0);
});

test('Team Event analytics uses Teams regardless of member count and counts Team activity once', function () {
    $fixture = makeCtfEventLeaderboardFixture(CtfEventMode::Team);
    recordCtfEventLeaderboardSolve($fixture, 0, 0, $fixture['now']->addMinute(), 0);
    recordCtfEventLeaderboardSolve($fixture, 1, 0, $fixture['now']->addMinutes(2), 2);
    recordCtfEventAnalyticsIncorrectAttempt($fixture, 3, 1, 2);
    $event = CtfEvent::on('pgsql_owner')->findOrFail($fixture['eventId']);

    $analytics = app(CtfEventAnalyticsProjection::class)->forEvent($fixture['admin'], $event);
    $leaderboard = app(CtfEventLeaderboardProjection::class)->leaderboard($fixture['admin'], $event);

    expect($analytics['summary'])->toMatchArray([
        'participant_count' => 6,
        'team_count' => 4,
        'eligible_unit_count' => 4,
        'engaged_unit_count' => 3,
        'engagement_rate' => 75.0,
        'solve_count' => 2,
        'incorrect_attempt_count' => 1,
    ])->and($analytics['challenges'][0])->toMatchArray([
        'eligible_units' => 4,
        'solved_units' => 2,
        'solve_rate' => 50.0,
    ])->and($analytics['challenges'][1]['incorrect_attempts'])->toBe(1)
        ->and($analytics['leaderboard'])->toBe($leaderboard)
        ->and($analytics['leaderboard']['entries'])->toHaveCount(4)
        ->and($analytics['leaderboard']['entries'][3]['total_points'])->toBe(0);
});

test('Event analytics retains retired v1 metadata points and all rows after v2 publication', function () {
    $fixture = makeCtfEventLeaderboardFixture(CtfEventMode::Individual, 3);
    recordCtfEventLeaderboardSolve($fixture, 0, 0, $fixture['now']);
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
            'title' => 'Replacement v2 must not drift',
            'description' => 'Protected replacement content.',
            'category' => 'malware',
            'difficulty' => 'advanced',
            'points' => 999,
            'provenance' => 'authored',
            'published_at' => $fixture['now'],
            'created_at' => $fixture['now'],
            'updated_at' => $fixture['now'],
        ]);
        $owner->table('ctf_challenges')->where('id', $fixture['challengeIds'][0])->update([
            'current_published_version_id' => $replacementId,
        ]);
    } finally {
        $owner->statement('ALTER TABLE ctf_challenge_versions ENABLE TRIGGER ctf_challenge_versions_immutable');
    }

    $analytics = app(CtfEventAnalyticsProjection::class)->forEvent(
        $fixture['admin'],
        CtfEvent::on('pgsql_owner')->findOrFail($fixture['eventId']),
    );

    expect($analytics['challenges'])->toHaveCount(4)
        ->and($analytics['challenges'][0])->toMatchArray([
            'title' => 'Pinned Leaderboard Version 0',
            'category' => 'general',
            'difficulty' => 'beginner',
            'points_snapshot' => 60,
        ])
        ->and(json_encode($analytics, JSON_THROW_ON_ERROR))->not->toContain(
            'Replacement v2 must not drift', 'malware', 'Protected replacement content',
        );
});

test('Event analytics HTTP boundary denies unauthorized actors revoked entitlement and leaks no protected evidence', function () {
    $fixture = makeCtfEventLeaderboardFixture(CtfEventMode::Individual, 3);
    recordCtfEventLeaderboardSolve($fixture, 0, 0, $fixture['now']);
    recordCtfEventAnalyticsIncorrectAttempt($fixture, 1, 1);
    $route = route('tenant.ctf.events.analytics', $fixture['eventId']);

    $this->get($route)->assertRedirect(route('login'));
    $this->actingAs($fixture['foreignAdmin'])->get($route)->assertNotFound();
    $this->actingAs($fixture['inactiveAdmin'])->get($route)->assertForbidden();
    $this->actingAs($fixture['learners'][0])->get($route)->assertForbidden();
    $this->actingAs($fixture['platformAdmin'])->get($route)->assertForbidden();

    $response = $this->actingAs($fixture['admin'])->get($route)->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Tenant/Ctf/Events/Analytics')
            ->where('analytics.event.id', $fixture['eventId'])
            ->has('analytics.challenges', 4)
            ->has('analytics.leaderboard.entries', 3));
    $payload = $response->viewData('page')['props']['analytics'];
    $encoded = strtolower(json_encode($payload, JSON_THROW_ON_ERROR));
    expect($encoded)->not->toContain(
        'candidate', 'raw_flag', 'verifier', 'digest', 'key_version', 'user_agent',
        'ip_address', 'hint', 'review', 'solution', 'description', 'provenance',
        $fixture['foreignLearner']->email,
    );

    Subscription::on('pgsql_owner')->where('tenant_id', $fixture['tenant']->id)->delete();
    Cache::flush();
    $this->actingAs($fixture['admin'])->get($route)->assertForbidden();
});

test('Draft and Scheduled analytics distinguish no activity from a meaningful zero rate', function (CtfEventStatus $status, string $message) {
    $fixture = makeCtfEventLeaderboardFixture(CtfEventMode::Individual, 1);
    setCtfEventLeaderboardStatus($fixture['eventId'], $status, $fixture['admin']->id, $fixture['now']);

    $analytics = app(CtfEventAnalyticsProjection::class)->forEvent(
        $fixture['admin'],
        CtfEvent::on('pgsql_owner')->findOrFail($fixture['eventId']),
    );

    expect($analytics['summary']['engagement_rate'])->toBeNull()
        ->and($analytics['challenges'][0]['solve_rate'])->toBeNull()
        ->and($analytics['categories'][0]['solve_rate'])->toBeNull()
        ->and($analytics['hardest_challenge'])->toBeNull()
        ->and($analytics['state_message'])->toContain($message);
})->with([
    'Draft' => [CtfEventStatus::Draft, 'Belum ada aktivitas'],
    'Scheduled' => [CtfEventStatus::Scheduled, 'belum dimulai'],
]);

test('Completed and Cancelled analytics keep final or partial persisted evidence distinct', function (CtfEventStatus $status, string $message) {
    $fixture = makeCtfEventLeaderboardFixture(CtfEventMode::Individual, 3);
    recordCtfEventLeaderboardSolve($fixture, 0, 0, $fixture['now']->subMinutes(2));
    recordCtfEventAnalyticsIncorrectAttempt($fixture, 1, 1);
    setCtfEventLeaderboardStatus($fixture['eventId'], $status, $fixture['admin']->id, $fixture['now']);

    $analytics = app(CtfEventAnalyticsProjection::class)->forEvent(
        $fixture['admin'],
        CtfEvent::on('pgsql_owner')->findOrFail($fixture['eventId']),
    );

    expect($analytics['event']['status'])->toBe($status->value)
        ->and($analytics['summary'])->toMatchArray([
            'solve_count' => 1,
            'incorrect_attempt_count' => 1,
            'engaged_unit_count' => 2,
            'engagement_rate' => 66.67,
        ])
        ->and($analytics['challenges'][0]['solve_rate'])->toBe(33.33)
        ->and($analytics['leaderboard']['entries'][0]['total_points'])->toBe(60)
        ->and($analytics['state_message'])->toContain($message);
})->with([
    'Completed' => [CtfEventStatus::Completed, 'bersifat final'],
    'Cancelled' => [CtfEventStatus::Cancelled, 'Evidence sebelum pembatalan'],
]);
