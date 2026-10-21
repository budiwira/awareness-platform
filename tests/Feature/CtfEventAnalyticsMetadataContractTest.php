<?php

use App\Enums\UserRole;
use App\Models\CtfEvent;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CtfEventAnalyticsMetadataProjection;
use App\Services\TenantEntitlement;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

$GLOBALS['ctf_event_analytics_metadata_fixtures'] = [];

function ctfEventAnalyticsMetadataPdo(string $connection): PDO
{
    $config = config("database.connections.{$connection}");

    return new PDO(
        sprintf('pgsql:host=%s;port=%s;dbname=%s', $config['host'], $config['port'], $config['database']),
        $connection === 'pgsql' ? env('DB_APP_USERNAME') : $config['username'],
        $connection === 'pgsql' ? env('DB_APP_PASSWORD') : $config['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

function setCtfEventAnalyticsMetadataContext(PDO $pdo, ?Tenant $tenant, User $actor): void
{
    $statement = $pdo->prepare(
        "SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', ?, false)",
    );
    $statement->execute([$tenant?->id ?? '', (string) $actor->id, $actor->role->value]);
}

/** @return list<array<string, mixed>> */
function selectCtfEventAnalyticsMetadata(PDO $pdo, int $eventId): array
{
    $statement = $pdo->prepare('SELECT * FROM public.ctf_event_admin_challenge_metadata(?::bigint)');
    $statement->execute([$eventId]);

    return $statement->fetchAll(PDO::FETCH_ASSOC);
}

/** @return array<string, mixed> */
function makeCtfEventAnalyticsMetadataFixture(): array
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
        'name' => 'Event metadata '.uniqid(),
        'slug' => 'event-metadata-'.uniqid(),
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

        return $user;
    };
    $admin = $makeUser($tenant, UserRole::TenantAdmin, 'metadata-admin');
    $foreignAdmin = $makeUser($foreignTenant, UserRole::TenantAdmin, 'metadata-foreign');
    $learner = $makeUser($tenant, UserRole::User, 'metadata-learner');
    $inactiveAdmin = $makeUser($tenant, UserRole::TenantAdmin, 'metadata-inactive', false);
    $platformAdmin = $makeUser(null, UserRole::SuperAdmin, 'metadata-platform');

    $challengeIds = [];
    $versionIds = [];
    foreach ([
        ['Pinned Alpha v1', 'phishing', 'beginner', 100],
        ['Pinned Beta v1', 'network', 'advanced', 250],
    ] as [$title, $category, $difficulty, $points]) {
        $challengeId = $owner->table('ctf_challenges')->insertGetId([
            'title' => $title,
            'description' => 'Mutable standalone body.',
            'category' => $category,
            'difficulty' => $difficulty,
            'is_active' => true,
            'status' => 'published',
            'lifecycle_state' => 'active',
            'awareness_score_weight' => $points,
            'awareness_score_enabled' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $versionId = $owner->table('ctf_challenge_versions')->insertGetId([
            'challenge_id' => $challengeId,
            'version_number' => 1,
            'state' => 'published',
            'title' => $title,
            'description' => 'PROTECTED CONTENT BODY',
            'category' => $category,
            'difficulty' => $difficulty,
            'points' => $points,
            'provenance' => 'authored-internal',
            'published_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $owner->insert("INSERT INTO ctf_challenge_version_verifiers (challenge_version_id, verifier_algorithm, normalization_version, verification_key_version, verifier, created_at, updated_at) VALUES (?, 'hmac-sha256', 'ascii-trim-casefold-v1', 7, decode(?, 'hex'), ?, ?)", [
            $versionId, bin2hex(random_bytes(32)), $now, $now,
        ]);
        $owner->table('ctf_challenges')->where('id', $challengeId)->update([
            'current_published_version_id' => $versionId,
        ]);
        $challengeIds[] = $challengeId;
        $versionIds[] = $versionId;
    }

    $eventId = $owner->table('ctf_events')->insertGetId([
        'tenant_id' => $tenant->id,
        'mode' => 'individual',
        'title' => 'Historical metadata Event',
        'status' => 'draft',
        'starts_at' => $now->addHour(),
        'ends_at' => $now->addHours(2),
        'created_by' => $admin->id,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $foreignEventId = $owner->table('ctf_events')->insertGetId([
        'tenant_id' => $foreignTenant->id,
        'mode' => 'individual',
        'title' => 'Foreign metadata Event',
        'status' => 'draft',
        'starts_at' => $now->addHour(),
        'ends_at' => $now->addHours(2),
        'created_by' => $foreignAdmin->id,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $eventChallengeIds = [];
    foreach ([
        [$challengeIds[1], $versionIds[1], 777, 1],
        [$challengeIds[0], $versionIds[0], 111, 2],
    ] as [$challengeId, $versionId, $pointsSnapshot, $position]) {
        $eventChallengeIds[] = $owner->table('ctf_event_challenges')->insertGetId([
            'tenant_id' => $tenant->id,
            'event_id' => $eventId,
            'challenge_id' => $challengeId,
            'challenge_version_id' => $versionId,
            'points_snapshot' => $pointsSnapshot,
            'position' => $position,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
    $owner->table('ctf_event_challenges')->insert([
        'tenant_id' => $foreignTenant->id,
        'event_id' => $foreignEventId,
        'challenge_id' => $challengeIds[0],
        'challenge_version_id' => $versionIds[0],
        'points_snapshot' => 909,
        'position' => 1,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $fixture = compact(
        'tenant', 'foreignTenant', 'package', 'admin', 'foreignAdmin', 'learner', 'inactiveAdmin', 'platformAdmin',
        'challengeIds', 'versionIds', 'eventId', 'foreignEventId', 'eventChallengeIds', 'now',
    );
    $GLOBALS['ctf_event_analytics_metadata_fixtures'][] = $fixture;

    return $fixture;
}

afterEach(function (): void {
    DB::disconnect('pgsql');
    DB::disconnect('pgsql_ctf_authoring');
    DB::disconnect('pgsql_ctf_grader');
    Cache::flush();
    $owner = DB::connection('pgsql_owner');

    foreach (array_reverse($GLOBALS['ctf_event_analytics_metadata_fixtures']) as $fixture) {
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
        $owner->table('ctf_challenge_version_hints')->whereIn('challenge_version_id', $allVersionIds)->delete();
        $owner->table('ctf_challenge_version_reviews')->whereIn('challenge_version_id', $allVersionIds)->delete();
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
            $fixture['admin'], $fixture['foreignAdmin'], $fixture['learner'], $fixture['inactiveAdmin'], $fixture['platformAdmin'],
        ])->pluck('id');
        $owner->table('audit_logs')->whereIn('actor_user_id', $userIds)->delete();
        $owner->table('subscriptions')->whereIn('tenant_id', [$fixture['tenant']->id, $fixture['foreignTenant']->id])->delete();
        $owner->table('users')->whereIn('id', $userIds)->delete();
        $owner->table('packages')->where('id', $fixture['package']->id)->delete();
        $owner->table('tenants')->whereIn('id', [$fixture['tenant']->id, $fixture['foreignTenant']->id])->delete();
    }
    $GLOBALS['ctf_event_analytics_metadata_fixtures'] = [];
});

test('active own Tenant Admin receives the exact safe pinned metadata in position order', function () {
    $fixture = makeCtfEventAnalyticsMetadataFixture();
    $event = CtfEvent::on('pgsql_owner')->findOrFail($fixture['eventId']);
    $rows = app(CtfEventAnalyticsMetadataProjection::class)->forEvent($fixture['admin'], $event);

    expect($rows)->toBe([
        [
            'event_challenge_id' => $fixture['eventChallengeIds'][0],
            'title' => 'Pinned Beta v1',
            'category' => 'network',
            'difficulty' => 'advanced',
            'position' => 1,
            'points_snapshot' => 777,
        ],
        [
            'event_challenge_id' => $fixture['eventChallengeIds'][1],
            'title' => 'Pinned Alpha v1',
            'category' => 'phishing',
            'difficulty' => 'beginner',
            'position' => 2,
            'points_snapshot' => 111,
        ],
    ]);
    expect(array_keys($rows[0]))->toBe([
        'event_challenge_id', 'title', 'category', 'difficulty', 'position', 'points_snapshot',
    ]);
    $serialized = strtolower(json_encode($rows, JSON_THROW_ON_ERROR));
    foreach (['flag', 'verifier', 'digest', 'key_version', 'hint', 'review', 'solution', 'description', 'content', 'candidate', 'provenance'] as $secretKey) {
        expect($serialized)->not->toContain($secretKey);
    }
});

test('later Published v2 and retired pinned v1 cannot drift historical metadata or Event points', function () {
    $fixture = makeCtfEventAnalyticsMetadataFixture();
    $owner = DB::connection('pgsql_owner');
    $owner->statement('ALTER TABLE ctf_challenge_versions DISABLE TRIGGER ctf_challenge_versions_immutable');
    try {
        $owner->table('ctf_challenge_versions')->where('id', $fixture['versionIds'][0])->update([
            'state' => 'retired',
            'retired_at' => $fixture['now'],
        ]);
        $replacementId = $owner->table('ctf_challenge_versions')->insertGetId([
            'challenge_id' => $fixture['challengeIds'][0],
            'version_number' => 2,
            'state' => 'published',
            'title' => 'Drifted Alpha v2',
            'description' => 'Different protected body.',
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

    $event = CtfEvent::on('pgsql_owner')->findOrFail($fixture['eventId']);
    $row = collect(app(CtfEventAnalyticsMetadataProjection::class)->forEvent($fixture['admin'], $event))
        ->firstWhere('event_challenge_id', $fixture['eventChallengeIds'][1]);
    expect($row)->toMatchArray([
        'title' => 'Pinned Alpha v1',
        'category' => 'phishing',
        'difficulty' => 'beginner',
        'points_snapshot' => 111,
    ])->not->toContain('Drifted Alpha v2', 'malware', 999);
});

test('function supports every repository-authorized Event state including Draft', function (string $status) {
    $fixture = makeCtfEventAnalyticsMetadataFixture();
    $owner = DB::connection('pgsql_owner');
    $attributes = match ($status) {
        'draft' => [],
        'scheduled' => ['scheduled_at' => $fixture['now'], 'scheduled_by' => $fixture['admin']->id],
        'active' => ['scheduled_at' => $fixture['now'], 'scheduled_by' => $fixture['admin']->id, 'activated_at' => $fixture['now']],
        'completed' => ['scheduled_at' => $fixture['now'], 'scheduled_by' => $fixture['admin']->id, 'activated_at' => $fixture['now'], 'completed_at' => $fixture['now']],
        'cancelled' => ['cancelled_at' => $fixture['now'], 'cancelled_by' => $fixture['admin']->id, 'cancellation_reason' => 'Contract test'],
    };
    $owner->statement('ALTER TABLE ctf_events DISABLE TRIGGER ctf_events_lifecycle_guard');
    try {
        $owner->table('ctf_events')->where('id', $fixture['eventId'])->update(array_merge(['status' => $status], $attributes));
    } finally {
        $owner->statement('ALTER TABLE ctf_events ENABLE TRIGGER ctf_events_lifecycle_guard');
    }

    $rows = app(CtfEventAnalyticsMetadataProjection::class)->forEvent(
        $fixture['admin'],
        CtfEvent::on('pgsql_owner')->findOrFail($fixture['eventId']),
    );
    expect($rows)->toHaveCount(2);
})->with(['draft', 'scheduled', 'active', 'completed', 'cancelled']);

test('service and function deny foreign tenant wrong roles inactive admin and revoked entitlement', function () {
    $fixture = makeCtfEventAnalyticsMetadataFixture();
    $projection = app(CtfEventAnalyticsMetadataProjection::class);
    $event = CtfEvent::on('pgsql_owner')->findOrFail($fixture['eventId']);
    $foreignEvent = CtfEvent::on('pgsql_owner')->findOrFail($fixture['foreignEventId']);

    foreach ([$fixture['learner'], $fixture['platformAdmin'], $fixture['inactiveAdmin']] as $actor) {
        expect(fn () => $projection->forEvent($actor, $event))->toThrow(HttpException::class);
    }
    expect(fn () => $projection->forEvent($fixture['admin'], $foreignEvent))->toThrow(HttpException::class);

    $app = ctfEventAnalyticsMetadataPdo('pgsql');
    foreach ([$fixture['learner'], $fixture['platformAdmin'], $fixture['inactiveAdmin'], $fixture['foreignAdmin']] as $actor) {
        setCtfEventAnalyticsMetadataContext($app, $actor->tenant_id === null ? null : ($actor === $fixture['foreignAdmin'] ? $fixture['foreignTenant'] : $fixture['tenant']), $actor);
        expect(selectCtfEventAnalyticsMetadata($app, $fixture['eventId']))->toBe([]);
    }

    DB::connection('pgsql_owner')->table('subscriptions')->where('tenant_id', $fixture['tenant']->id)->delete();
    Cache::flush();
    $withoutEntitlement = new CtfEventAnalyticsMetadataProjection(new TenantEntitlement);
    expect(fn () => $withoutEntitlement->forEvent($fixture['admin'], $event))->toThrow(HttpException::class);
});

test('narrow execute bypasses only historical row visibility and excludes foreign Event rows', function () {
    $fixture = makeCtfEventAnalyticsMetadataFixture();
    $owner = DB::connection('pgsql_owner');
    $owner->statement('ALTER TABLE ctf_challenge_versions DISABLE TRIGGER ctf_challenge_versions_immutable');
    try {
        $owner->table('ctf_challenge_versions')->where('id', $fixture['versionIds'][0])->update([
            'state' => 'retired',
            'retired_at' => $fixture['now'],
        ]);
        $owner->table('ctf_challenges')->where('id', $fixture['challengeIds'][0])->update([
            'current_published_version_id' => null,
        ]);
    } finally {
        $owner->statement('ALTER TABLE ctf_challenge_versions ENABLE TRIGGER ctf_challenge_versions_immutable');
    }

    $app = ctfEventAnalyticsMetadataPdo('pgsql');
    setCtfEventAnalyticsMetadataContext($app, $fixture['tenant'], $fixture['admin']);
    $direct = $app->prepare('SELECT id FROM ctf_challenge_versions WHERE id = ?');
    $direct->execute([$fixture['versionIds'][0]]);
    expect($direct->fetchAll(PDO::FETCH_ASSOC))->toBe([])
        ->and(selectCtfEventAnalyticsMetadata($app, $fixture['eventId']))->toHaveCount(2)
        ->and(selectCtfEventAnalyticsMetadata($app, $fixture['foreignEventId']))->toBe([]);

    expect((bool) $owner->scalar("SELECT has_function_privilege('awareness_app', 'public.ctf_event_admin_challenge_metadata(bigint)', 'EXECUTE')"))->toBeTrue()
        ->and((bool) $owner->scalar(<<<'SQL'
            SELECT EXISTS (
                SELECT 1
                FROM pg_catalog.pg_proc function
                JOIN pg_catalog.pg_namespace namespace ON namespace.oid = function.pronamespace
                CROSS JOIN LATERAL pg_catalog.aclexplode(
                    COALESCE(function.proacl, pg_catalog.acldefault('f', function.proowner))
                ) privilege
                WHERE namespace.nspname = 'public'
                  AND function.proname = 'ctf_event_admin_challenge_metadata'
                  AND privilege.grantee = 0
                  AND privilege.privilege_type = 'EXECUTE'
            )
            SQL))->toBeFalse()
        ->and((bool) $owner->scalar("SELECT has_function_privilege('awareness_ctf_authoring', 'public.ctf_event_admin_challenge_metadata(bigint)', 'EXECUTE')"))->toBeFalse()
        ->and((bool) $owner->scalar("SELECT has_function_privilege('awareness_ctf_grader', 'public.ctf_event_admin_challenge_metadata(bigint)', 'EXECUTE')"))->toBeFalse();

    foreach (['pgsql_ctf_authoring', 'pgsql_ctf_grader'] as $connection) {
        $pdo = ctfEventAnalyticsMetadataPdo($connection);
        $statement = $pdo->prepare('SELECT * FROM public.ctf_event_admin_challenge_metadata(?::bigint)');
        expect(fn () => $statement->execute([$fixture['eventId']]))->toThrow(PDOException::class);
    }
});
