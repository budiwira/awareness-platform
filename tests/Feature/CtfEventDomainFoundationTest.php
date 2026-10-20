<?php

use App\Enums\CtfEventMode;
use App\Enums\CtfEventStatus;
use App\Enums\UserRole;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CtfEventService;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

$GLOBALS['ctf_event_foundation_fixtures'] = [];

afterEach(function (): void {
    $owner = DB::connection('pgsql_owner');
    foreach (array_reverse($GLOBALS['ctf_event_foundation_fixtures']) as $fixture) {
        foreach (['ctf_event_solves', 'ctf_event_attempts', 'ctf_event_challenges', 'ctf_events'] as $table) {
            $owner->statement("ALTER TABLE {$table} DISABLE TRIGGER USER");
        }
        $eventIds = $owner->table('ctf_events')->whereIn('tenant_id', [$fixture['tenant']->id, $fixture['foreignTenant']->id])->pluck('id');
        foreach (['ctf_event_solves', 'ctf_event_attempts', 'ctf_event_team_members', 'ctf_event_teams', 'ctf_event_participants', 'ctf_event_challenges'] as $table) {
            $owner->table($table)->whereIn('event_id', $eventIds)->delete();
        }
        $owner->table('ctf_events')->whereIn('id', $eventIds)->delete();
        foreach (array_reverse(['ctf_event_solves', 'ctf_event_attempts', 'ctf_event_challenges', 'ctf_events']) as $table) {
            $owner->statement("ALTER TABLE {$table} ENABLE TRIGGER USER");
        }

        $challengeIds = [$fixture['challengeId'], $fixture['otherChallengeId']];
        $versionIds = [$fixture['versionId'], $fixture['draftVersionId'], $fixture['otherVersionId']];
        $owner->table('ctf_challenge_version_verifiers')->whereIn('challenge_version_id', $versionIds)->delete();
        $owner->table('ctf_challenges')->whereIn('id', $challengeIds)->update(['current_published_version_id' => null]);
        $owner->statement('ALTER TABLE ctf_challenge_versions DISABLE TRIGGER USER');
        $owner->table('ctf_challenge_versions')->whereIn('id', $versionIds)->delete();
        $owner->statement('ALTER TABLE ctf_challenge_versions ENABLE TRIGGER USER');
        $owner->table('ctf_challenges')->whereIn('id', $challengeIds)->delete();

        $userIds = collect([$fixture['admin'], $fixture['learner'], $fixture['otherLearner'], $fixture['foreignAdmin'], $fixture['foreignLearner'], $fixture['platformAdmin']])->pluck('id');
        $owner->table('audit_logs')->whereIn('actor_user_id', $userIds)->delete();
        $owner->table('subscriptions')->whereIn('tenant_id', [$fixture['tenant']->id, $fixture['foreignTenant']->id])->delete();
        $owner->table('users')->whereIn('id', $userIds)->delete();
        $owner->table('packages')->where('id', $fixture['packageId'])->delete();
        $owner->table('tenants')->whereIn('id', [$fixture['tenant']->id, $fixture['foreignTenant']->id])->delete();
    }
    $GLOBALS['ctf_event_foundation_fixtures'] = [];
});
use Symfony\Component\HttpKernel\Exception\HttpException;

function ctfEventPdo(string $connection): PDO
{
    $config = config("database.connections.{$connection}");
    $username = $connection === 'pgsql' ? env('DB_APP_USERNAME') : $config['username'];
    $password = $connection === 'pgsql' ? env('DB_APP_PASSWORD') : $config['password'];

    return new PDO(
        sprintf('pgsql:host=%s;port=%s;dbname=%s', $config['host'], $config['port'], $config['database']),
        $username,
        $password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

function setCtfEventContext(PDO $pdo, ?string $tenantId, ?int $userId, string $role): void
{
    $statement = $pdo->prepare("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', ?, false)");
    $statement->execute([$tenantId ?? '', $userId === null ? '' : (string) $userId, $role]);
}

function expectCtfEventDenied(PDO $pdo, string $sql, array $bindings = []): void
{
    $pdo->beginTransaction();
    try {
        $statement = $pdo->prepare($sql);
        expect(fn () => $statement->execute($bindings))->toThrow(PDOException::class);
    } finally {
        $pdo->rollBack();
    }
}

function expectCtfEventQueryFailure(ConnectionInterface $connection, Closure $callback): void
{
    $failed = false;
    try {
        $connection->transaction($callback);
    } catch (QueryException) {
        $failed = true;
    }
    expect($failed)->toBeTrue();
}

/** @return array<string, mixed> */
function makeCtfEventFixture(bool $committed = false): array
{
    $connection = $committed ? 'pgsql_owner' : 'pgsql';
    $owner = DB::connection($connection);
    $tenant = Tenant::factory()->make();
    $tenant->setConnection($connection);
    $tenant->save();
    $foreignTenant = Tenant::factory()->make();
    $foreignTenant->setConnection($connection);
    $foreignTenant->save();

    $package = Package::on($connection)->create([
        'name' => 'CTF Event '.uniqid(), 'slug' => 'ctf-event-'.uniqid(), 'price_monthly' => 100,
        'max_users' => 100, 'features' => ['ctf'], 'includes_all_modules' => false, 'is_active' => true,
    ]);
    foreach ([$tenant, $foreignTenant] as $entitledTenant) {
        Subscription::on($connection)->create([
            'tenant_id' => $entitledTenant->id, 'package_id' => $package->id, 'status' => 'active',
            'started_at' => now()->subMinute(),
        ]);
    }

    $makeUser = function (Tenant $forTenant, UserRole $role, string $label) use ($connection): User {
        $user = User::factory()->make([
            'tenant_id' => $forTenant->id, 'role' => $role, 'is_active' => true,
            'email' => strtolower($label).'-'.uniqid().'@example.test',
        ]);
        $user->setConnection($connection);
        $user->save();

        return $user;
    };
    $admin = $makeUser($tenant, UserRole::TenantAdmin, 'event-admin');
    $learner = $makeUser($tenant, UserRole::User, 'event-learner');
    $otherLearner = $makeUser($tenant, UserRole::User, 'event-other');
    $foreignAdmin = $makeUser($foreignTenant, UserRole::TenantAdmin, 'event-foreign-admin');
    $foreignLearner = $makeUser($foreignTenant, UserRole::User, 'event-foreign-learner');
    $platformAdmin = User::factory()->make(['tenant_id' => null, 'role' => UserRole::SuperAdmin, 'is_active' => true]);
    $platformAdmin->setConnection($connection);
    $platformAdmin->save();

    $challengeId = $owner->table('ctf_challenges')->insertGetId([
        'title' => 'Event challenge', 'description' => 'Pinned challenge', 'category' => 'phishing',
        'difficulty' => 'beginner', 'is_active' => true, 'status' => 'published', 'lifecycle_state' => 'active',
        'awareness_score_weight' => 100, 'awareness_score_enabled' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $otherChallengeId = $owner->table('ctf_challenges')->insertGetId([
        'title' => 'Other challenge', 'description' => 'Other', 'category' => 'general',
        'difficulty' => 'beginner', 'is_active' => true, 'status' => 'published', 'lifecycle_state' => 'active',
        'awareness_score_weight' => 80, 'awareness_score_enabled' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $versionId = $owner->table('ctf_challenge_versions')->insertGetId([
        'challenge_id' => $challengeId, 'version_number' => 1, 'state' => 'published', 'title' => 'Event v1',
        'description' => 'Pinned', 'category' => 'phishing', 'difficulty' => 'beginner', 'points' => 100,
        'provenance' => 'authored', 'published_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $draftVersionId = $owner->table('ctf_challenge_versions')->insertGetId([
        'challenge_id' => $challengeId, 'version_number' => 2, 'state' => 'draft', 'title' => 'Event v2',
        'description' => 'Draft', 'category' => 'phishing', 'difficulty' => 'beginner', 'points' => 120,
        'provenance' => 'authored', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $otherVersionId = $owner->table('ctf_challenge_versions')->insertGetId([
        'challenge_id' => $otherChallengeId, 'version_number' => 1, 'state' => 'published', 'title' => 'Other v1',
        'description' => 'Other', 'category' => 'general', 'difficulty' => 'beginner', 'points' => 80,
        'provenance' => 'authored', 'published_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    foreach ([$versionId, $draftVersionId, $otherVersionId] as $id) {
        $owner->insert("INSERT INTO ctf_challenge_version_verifiers (challenge_version_id, verifier_algorithm, normalization_version, verification_key_version, verifier, created_at, updated_at) VALUES (?, 'hmac-sha256', 'ascii-trim-casefold-v1', 1, decode(?, 'hex'), now(), now())", [$id, bin2hex(random_bytes(32))]);
    }
    $owner->table('ctf_challenges')->where('id', $challengeId)->update(['current_published_version_id' => $versionId]);
    $owner->table('ctf_challenges')->where('id', $otherChallengeId)->update(['current_published_version_id' => $otherVersionId]);

    $packageId = $package->id;
    $fixture = compact(
        'tenant', 'foreignTenant', 'admin', 'learner', 'otherLearner', 'foreignAdmin', 'foreignLearner',
        'platformAdmin', 'packageId', 'connection', 'challengeId', 'otherChallengeId', 'versionId', 'draftVersionId', 'otherVersionId',
    );
    if ($committed) {
        $GLOBALS['ctf_event_foundation_fixtures'][] = $fixture;
    }

    return $fixture;
}

function insertCtfEvent(array $fixture, array $overrides = []): int
{
    return DB::connection($fixture['connection'])->table('ctf_events')->insertGetId(array_merge([
        'tenant_id' => $fixture['tenant']->id,
        'mode' => 'team',
        'title' => 'Event '.Str::random(8),
        'status' => 'draft',
        'starts_at' => now()->addHour(),
        'ends_at' => now()->addHours(2),
        'created_by' => $fixture['admin']->id,
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides));
}

test('event schema carries no secret columns and required constraints exist', function () {
    foreach (['ctf_events', 'ctf_event_challenges', 'ctf_event_participants', 'ctf_event_teams', 'ctf_event_team_members', 'ctf_event_attempts', 'ctf_event_solves'] as $table) {
        expect(Schema::connection('pgsql_owner')->hasTable($table))->toBeTrue();
    }
    $attemptColumns = Schema::connection('pgsql_owner')->getColumnListing('ctf_event_attempts');
    expect($attemptColumns)->toContain('outcome', 'grading_version', 'actor_user_id')
        ->not->toContain('candidate', 'candidate_hash', 'flag', 'raw_flag', 'verifier');
    $challengeColumns = Schema::connection('pgsql_owner')->getColumnListing('ctf_event_challenges');
    expect($challengeColumns)->not->toContain('title', 'description', 'category', 'difficulty', 'verifier', 'flag');
});

test('event structural constraints reject cross-event membership and duplicate roster configuration', function () {
    $fixture = makeCtfEventFixture();
    $owner = DB::connection($fixture['connection']);
    $eventA = insertCtfEvent($fixture);
    $eventB = insertCtfEvent($fixture);
    $participantA = $owner->table('ctf_event_participants')->insertGetId([
        'tenant_id' => $fixture['tenant']->id, 'event_id' => $eventA, 'user_id' => $fixture['learner']->id,
        'added_by' => $fixture['admin']->id, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $participantB = $owner->table('ctf_event_participants')->insertGetId([
        'tenant_id' => $fixture['tenant']->id, 'event_id' => $eventB, 'user_id' => $fixture['otherLearner']->id,
        'added_by' => $fixture['admin']->id, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $teamA = $owner->table('ctf_event_teams')->insertGetId([
        'tenant_id' => $fixture['tenant']->id, 'event_id' => $eventA, 'name' => 'Blue', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $teamB = $owner->table('ctf_event_teams')->insertGetId([
        'tenant_id' => $fixture['tenant']->id, 'event_id' => $eventB, 'name' => 'Blue', 'created_at' => now(), 'updated_at' => now(),
    ]);

    expectCtfEventQueryFailure($owner, fn () => $owner->table('ctf_event_participants')->insert([
        'tenant_id' => $fixture['tenant']->id, 'event_id' => $eventA, 'user_id' => $fixture['learner']->id,
        'added_by' => $fixture['admin']->id, 'created_at' => now(), 'updated_at' => now(),
    ]));
    expectCtfEventQueryFailure($owner, fn () => $owner->table('ctf_event_team_members')->insert([
        'tenant_id' => $fixture['tenant']->id, 'event_id' => $eventA, 'team_id' => $teamA,
        'participant_id' => $participantB, 'added_by' => $fixture['admin']->id, 'created_at' => now(), 'updated_at' => now(),
    ]));
    $owner->table('ctf_event_team_members')->insert([
        'tenant_id' => $fixture['tenant']->id, 'event_id' => $eventA, 'team_id' => $teamA,
        'participant_id' => $participantA, 'added_by' => $fixture['admin']->id, 'created_at' => now(), 'updated_at' => now(),
    ]);
    expectCtfEventQueryFailure($owner, fn () => $owner->table('ctf_event_team_members')->insert([
        'tenant_id' => $fixture['tenant']->id, 'event_id' => $eventA, 'team_id' => $teamA,
        'participant_id' => $participantA, 'added_by' => $fixture['admin']->id, 'created_at' => now(), 'updated_at' => now(),
    ]));
    expect($teamB)->toBeInt();
});

test('event challenge constraints pin exact matching versions and reject duplicate challenge or position', function () {
    $fixture = makeCtfEventFixture();
    $owner = DB::connection($fixture['connection']);
    $event = insertCtfEvent($fixture);
    $base = [
        'tenant_id' => $fixture['tenant']->id, 'event_id' => $event, 'challenge_id' => $fixture['challengeId'],
        'challenge_version_id' => $fixture['versionId'], 'points_snapshot' => 100, 'position' => 1,
        'created_at' => now(), 'updated_at' => now(),
    ];
    $owner->table('ctf_event_challenges')->insert($base);
    expectCtfEventQueryFailure($owner, fn () => $owner->table('ctf_event_challenges')->insert(array_merge($base, ['position' => 2])));
    expectCtfEventQueryFailure($owner, fn () => $owner->table('ctf_event_challenges')->insert(array_merge($base, [
        'challenge_id' => $fixture['otherChallengeId'], 'challenge_version_id' => $fixture['otherVersionId'],
    ])));
    $otherEvent = insertCtfEvent($fixture);
    expectCtfEventQueryFailure($owner, fn () => $owner->table('ctf_event_challenges')->insert(array_merge($base, [
        'event_id' => $otherEvent, 'challenge_version_id' => $fixture['otherVersionId'],
    ])));
});

test('event solve XOR and individual and team uniqueness are database enforced', function () {
    $fixture = makeCtfEventFixture();
    $owner = DB::connection($fixture['connection']);
    $event = insertCtfEvent($fixture);
    $eventChallenge = $owner->table('ctf_event_challenges')->insertGetId([
        'tenant_id' => $fixture['tenant']->id, 'event_id' => $event, 'challenge_id' => $fixture['challengeId'],
        'challenge_version_id' => $fixture['versionId'], 'points_snapshot' => 100, 'position' => 1,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $participant = $owner->table('ctf_event_participants')->insertGetId([
        'tenant_id' => $fixture['tenant']->id, 'event_id' => $event, 'user_id' => $fixture['learner']->id,
        'added_by' => $fixture['admin']->id, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $team = $owner->table('ctf_event_teams')->insertGetId([
        'tenant_id' => $fixture['tenant']->id, 'event_id' => $event, 'name' => 'Team One', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $attempt = fn (?int $teamId = null): int => $owner->table('ctf_event_attempts')->insertGetId([
        'tenant_id' => $fixture['tenant']->id, 'event_id' => $event, 'event_challenge_id' => $eventChallenge,
        'participant_id' => $participant, 'actor_user_id' => $fixture['learner']->id, 'team_id' => $teamId,
        'outcome' => 'correct', 'submitted_at' => now(), 'grading_version' => 'test-v1', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $solve = fn (int $attemptId, ?int $participantId, ?int $teamId): array => [
        'tenant_id' => $fixture['tenant']->id, 'event_id' => $event, 'event_challenge_id' => $eventChallenge,
        'participant_id' => $participantId, 'team_id' => $teamId, 'solved_by_user_id' => $fixture['learner']->id,
        'winning_attempt_id' => $attemptId, 'awarded_points_snapshot' => 100, 'solved_at' => now(),
        'grading_version' => 'test-v1', 'provenance' => 'event_runtime', 'created_at' => now(), 'updated_at' => now(),
    ];

    expectCtfEventQueryFailure($owner, fn () => $owner->table('ctf_event_solves')->insert($solve($attempt(), null, null)));
    expectCtfEventQueryFailure($owner, fn () => $owner->table('ctf_event_solves')->insert($solve($attempt($team), $participant, $team)));
    $owner->table('ctf_event_solves')->insert($solve($attempt(), $participant, null));
    expectCtfEventQueryFailure($owner, fn () => $owner->table('ctf_event_solves')->insert($solve($attempt(), $participant, null)));
    $owner->table('ctf_event_solves')->insert($solve($attempt($team), null, $team));
    expectCtfEventQueryFailure($owner, fn () => $owner->table('ctf_event_solves')->insert($solve($attempt($team), null, $team)));
});

test('event RLS isolates tenants and grants no platform authoring or grader bypass', function () {
    $fixture = makeCtfEventFixture(committed: true);
    $ownEvent = insertCtfEvent($fixture);
    $foreignEvent = insertCtfEvent($fixture, [
        'tenant_id' => $fixture['foreignTenant']->id, 'created_by' => $fixture['foreignAdmin']->id,
    ]);
    DB::connection('pgsql_owner')->table('ctf_event_participants')->insert([
        'tenant_id' => $fixture['tenant']->id, 'event_id' => $ownEvent, 'user_id' => $fixture['learner']->id,
        'added_by' => $fixture['admin']->id, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $app = ctfEventPdo('pgsql');
    $authoring = ctfEventPdo('pgsql_ctf_authoring');
    $grader = ctfEventPdo('pgsql_ctf_grader');

    setCtfEventContext($app, $fixture['tenant']->id, $fixture['admin']->id, 'tenant_admin');
    expect((int) $app->query('SELECT count(*) FROM ctf_events')->fetchColumn())->toBe(1);
    expectCtfEventDenied($app, 'INSERT INTO ctf_events (tenant_id,mode,title,status,starts_at,ends_at,created_by,created_at,updated_at) VALUES (?,\'individual\',\'Forged\',\'draft\',now(),now()+interval \'1 hour\',?,now(),now())', [
        $fixture['foreignTenant']->id, $fixture['foreignAdmin']->id,
    ]);

    setCtfEventContext($app, $fixture['tenant']->id, $fixture['learner']->id, 'user');
    expect((int) $app->query('SELECT count(*) FROM ctf_events')->fetchColumn())->toBe(1);
    setCtfEventContext($app, $fixture['tenant']->id, $fixture['otherLearner']->id, 'user');
    expect((int) $app->query('SELECT count(*) FROM ctf_events')->fetchColumn())->toBe(0);
    setCtfEventContext($app, null, $fixture['platformAdmin']->id, 'super_admin');
    expect((int) $app->query('SELECT count(*) FROM ctf_events')->fetchColumn())->toBe(0);

    expectCtfEventDenied($authoring, 'SELECT * FROM ctf_events');
    expectCtfEventDenied($grader, 'SELECT * FROM ctf_events');
    expect((bool) DB::connection('pgsql_owner')->scalar("SELECT has_table_privilege('awareness_ctf_authoring', 'ctf_event_solves', 'SELECT')"))->toBeFalse()
        ->and((bool) DB::connection('pgsql_owner')->scalar("SELECT has_table_privilege('awareness_ctf_grader', 'ctf_event_attempts', 'INSERT')"))->toBeFalse()
        ->and($foreignEvent)->toBeInt();
});

test('event lifecycle service schedules reconciles and cancels with immutable evidence boundaries', function () {
    $fixture = makeCtfEventFixture();
    $service = app(CtfEventService::class);
    $start = CarbonImmutable::now('UTC')->addHour();
    $event = $service->createDraft($fixture['admin'], CtfEventMode::Individual, 'Tenant Event', null, $start, $start->addHour());
    expect($event->status)->toBe(CtfEventStatus::Draft);

    DB::table('ctf_event_challenges')->insert([
        'tenant_id' => $fixture['tenant']->id, 'event_id' => $event->id, 'challenge_id' => $fixture['challengeId'],
        'challenge_version_id' => $fixture['versionId'], 'points_snapshot' => 100, 'position' => 1,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $service->addParticipant($fixture['admin'], $event, $fixture['learner']);
    $scheduled = $service->schedule($fixture['admin'], $event);
    expect($scheduled->status)->toBe(CtfEventStatus::Scheduled);
    expectCtfEventQueryFailure(DB::connection(), fn () => DB::table('ctf_event_challenges')->where('event_id', $event->id)->update(['points_snapshot' => 999]));

    expect($scheduled->starts_at->toImmutable()->utc()->toIso8601String())->toBe($start->toIso8601String())
        ->and($scheduled->ends_at->toImmutable()->utc()->toIso8601String())->toBe($start->addHour()->toIso8601String());
    expect($service->reconcileTimeState($fixture['admin'], $scheduled, $start->subSecond())->status)->toBe(CtfEventStatus::Scheduled);
    $active = $service->reconcileTimeState($fixture['admin'], $scheduled, $start);
    expect($active->status)->toBe(CtfEventStatus::Active);
    $completed = $service->reconcileTimeState($fixture['admin'], $active, $start->addHour());
    expect($completed->status)->toBe(CtfEventStatus::Completed)
        ->and($completed->completed_at)->not->toBeNull();
    expect(fn () => $service->cancel($fixture['admin'], $completed, 'Too late'))->toThrow(HttpException::class);

    $cancelledDraft = $service->createDraft($fixture['admin'], CtfEventMode::Team, 'Cancelled Event', null, $start, $start->addHour());
    expect(fn () => $service->cancel($fixture['admin'], $cancelledDraft, ' '))->toThrow(ValidationException::class);
    $cancelled = $service->cancel($fixture['admin'], $cancelledDraft, 'Keamanan operasional.');
    expect($cancelled->status)->toBe(CtfEventStatus::Cancelled)
        ->and($cancelled->cancellation_reason)->toBe('Keamanan operasional.');
    expect(fn () => $service->cancel($fixture['admin'], $cancelled, 'Again'))->toThrow(HttpException::class);
});

test('scheduling rejects missing or non published challenge and late reconciliation never activates gameplay', function () {
    $fixture = makeCtfEventFixture();
    $service = app(CtfEventService::class);
    $start = CarbonImmutable::now('UTC')->subHours(2);
    $empty = $service->createDraft($fixture['admin'], CtfEventMode::Individual, 'Empty', null, $start, $start->addHour());
    expect(fn () => $service->schedule($fixture['admin'], $empty))->toThrow(ValidationException::class);

    $draftPinned = $service->createDraft($fixture['admin'], CtfEventMode::Individual, 'Draft pin', null, $start, $start->addHour());
    DB::table('ctf_event_challenges')->insert([
        'tenant_id' => $fixture['tenant']->id, 'event_id' => $draftPinned->id, 'challenge_id' => $fixture['challengeId'],
        'challenge_version_id' => $fixture['draftVersionId'], 'points_snapshot' => 120, 'position' => 1,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    expect(fn () => $service->schedule($fixture['admin'], $draftPinned))->toThrow(ValidationException::class);

    $expired = $service->createDraft($fixture['admin'], CtfEventMode::Individual, 'Expired', null, $start, $start->addHour());
    DB::table('ctf_event_challenges')->insert([
        'tenant_id' => $fixture['tenant']->id, 'event_id' => $expired->id, 'challenge_id' => $fixture['challengeId'],
        'challenge_version_id' => $fixture['versionId'], 'points_snapshot' => 100, 'position' => 1,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $service->addParticipant($fixture['admin'], $expired, $fixture['learner']);
    $expired = $service->schedule($fixture['admin'], $expired);
    $expired = $service->reconcileTimeState($fixture['admin'], $expired, CarbonImmutable::now('UTC'));
    expect($expired->status)->toBe(CtfEventStatus::Completed)
        ->and($expired->activated_at)->toBeNull();
});

test('event foundation never writes standalone CTF evidence', function () {
    $fixture = makeCtfEventFixture();
    $beforeAttempts = DB::connection('pgsql_owner')->table('ctf_attempts')->count();
    $beforeSolves = DB::connection('pgsql_owner')->table('ctf_solves')->count();
    $start = CarbonImmutable::now('UTC')->addHour();
    app(CtfEventService::class)->createDraft($fixture['admin'], CtfEventMode::Individual, 'Isolation proof', null, $start, $start->addHour());
    expect(DB::connection('pgsql_owner')->table('ctf_attempts')->count())->toBe($beforeAttempts)
        ->and(DB::connection('pgsql_owner')->table('ctf_solves')->count())->toBe($beforeSolves);
});
