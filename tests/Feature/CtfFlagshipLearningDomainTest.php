<?php

use App\Enums\UserRole;
use App\Models\CtfChallenge;
use App\Models\CtfChallengeVersion;
use App\Models\CtfChallengeVersionHint;
use App\Models\CtfChallengeVersionReview;
use App\Models\CtfSolve;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CtfAuthoringService;
use App\Services\CtfLearningService;
use App\Support\Ctf\CtfFlagNormalizer;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\Process\Process;

$GLOBALS['ctf_flagship_learning_fixtures'] = [];
$GLOBALS['ctf_flagship_platform_admin_ids'] = [];

/** @return array<string, mixed> */
function makeCtfFlagshipLearningFixture(): array
{
    $owner = DB::connection('pgsql_owner');
    $tenant = Tenant::factory()->make();
    $tenant->setConnection('pgsql_owner');
    $tenant->save();
    $foreignTenant = Tenant::factory()->make();
    $foreignTenant->setConnection('pgsql_owner');
    $foreignTenant->save();

    $package = Package::on('pgsql_owner')->create([
        'name' => 'CTF Flagship '.uniqid(),
        'slug' => 'ctf-flagship-'.uniqid(),
        'price_monthly' => 100,
        'max_users' => 100,
        'features' => ['ctf'],
        'includes_all_modules' => false,
        'is_active' => true,
    ]);
    $foreignPackage = Package::on('pgsql_owner')->create([
        'name' => 'CTF Flagship Foreign '.uniqid(),
        'slug' => 'ctf-flagship-foreign-'.uniqid(),
        'price_monthly' => 100,
        'max_users' => 100,
        'features' => ['ctf'],
        'includes_all_modules' => false,
        'is_active' => true,
    ]);
    $subscriptions = [
        Subscription::on('pgsql_owner')->create([
            'tenant_id' => $tenant->id,
            'package_id' => $package->id,
            'status' => 'active',
            'started_at' => now()->subMinute(),
        ]),
        Subscription::on('pgsql_owner')->create([
            'tenant_id' => $foreignTenant->id,
            'package_id' => $foreignPackage->id,
            'status' => 'active',
            'started_at' => now()->subMinute(),
        ]),
    ];

    $learner = User::factory()->make(['tenant_id' => $tenant->id, 'role' => UserRole::User, 'is_active' => true]);
    $learner->setConnection('pgsql_owner');
    $learner->save();
    $otherLearner = User::factory()->make(['tenant_id' => $tenant->id, 'role' => UserRole::User, 'is_active' => true]);
    $otherLearner->setConnection('pgsql_owner');
    $otherLearner->save();
    $foreignLearner = User::factory()->make(['tenant_id' => $foreignTenant->id, 'role' => UserRole::User, 'is_active' => true]);
    $foreignLearner->setConnection('pgsql_owner');
    $foreignLearner->save();
    $tenantAdmin = User::factory()->make(['tenant_id' => $tenant->id, 'role' => UserRole::TenantAdmin, 'is_active' => true]);
    $tenantAdmin->setConnection('pgsql_owner');
    $tenantAdmin->save();

    $challenge = CtfChallenge::on('pgsql_owner')->create([
        'title' => 'Flagship learning challenge',
        'description' => 'Inspect the evidence.',
        'category' => 'phishing',
        'difficulty' => 'beginner',
        'hint' => 'Legacy compatibility hint',
        'is_active' => true,
        'status' => 'published',
        'awareness_score_weight' => 125,
        'awareness_score_enabled' => true,
    ]);
    $publishedVersionId = $owner->table('ctf_challenge_versions')->insertGetId([
        'challenge_id' => $challenge->id,
        'version_number' => 1,
        'state' => 'draft',
        'title' => 'Flagship v1',
        'description' => 'Inspect the evidence.',
        'category' => 'phishing',
        'difficulty' => 'beginner',
        'points' => 150,
        'hint' => 'Legacy compatibility hint',
        'review_required' => false,
        'provenance' => 'authored',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $hintIds = [];
    foreach ([
        [1, 'Mulai', '<p>Periksa pengirim.</p>', 0],
        [2, 'Konteks', '<p>Bandingkan domain.</p>', 1],
        [3, 'Verifikasi', '<p>Periksa tujuan tautan.</p>', 2],
    ] as [$position, $title, $body, $threshold]) {
        $hintIds[$position] = $owner->table('ctf_challenge_version_hints')->insertGetId([
            'challenge_version_id' => $publishedVersionId,
            'position' => $position,
            'title' => $title,
            'body_html' => $body,
            'unlock_after_incorrect_attempts' => $threshold,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
    $reviewId = $owner->table('ctf_challenge_version_reviews')->insertGetId([
        'challenge_version_id' => $publishedVersionId,
        'solution_explanation_html' => '<p>Solusi tepat.</p>',
        'security_concept_html' => '<p>Validasi identitas.</p>',
        'common_mistakes_html' => null,
        'remediation_html' => '<p>Laporkan pesan.</p>',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $owner->table('ctf_challenge_versions')->where('id', $publishedVersionId)->update([
        'state' => 'published',
        'published_at' => now(),
        'updated_at' => now(),
    ]);
    $draftVersionId = $owner->table('ctf_challenge_versions')->insertGetId([
        'challenge_id' => $challenge->id,
        'version_number' => 2,
        'state' => 'draft',
        'title' => 'Flagship v2 draft',
        'category' => 'phishing',
        'difficulty' => 'intermediate',
        'points' => 175,
        'hint' => '<script>alert(1)</script><strong>Petunjuk lama</strong>',
        'provenance' => 'authored',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $owner->table('ctf_challenges')->where('id', $challenge->id)->update([
        'current_published_version_id' => $publishedVersionId,
    ]);
    $emptyLegacyChallenge = CtfChallenge::on('pgsql_owner')->create([
        'title' => 'Empty legacy hint challenge',
        'category' => 'general',
        'difficulty' => 'beginner',
        'hint' => '   ',
        'is_active' => true,
        'status' => 'draft',
        'awareness_score_weight' => 50,
        'awareness_score_enabled' => true,
    ]);
    $emptyLegacyVersionId = $owner->table('ctf_challenge_versions')->insertGetId([
        'challenge_id' => $emptyLegacyChallenge->id,
        'version_number' => 1,
        'state' => 'draft',
        'title' => 'Empty legacy draft',
        'category' => 'general',
        'difficulty' => 'beginner',
        'points' => 50,
        'hint' => '   ',
        'provenance' => 'authored',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $fixture = compact(
        'tenant',
        'foreignTenant',
        'package',
        'foreignPackage',
        'subscriptions',
        'learner',
        'otherLearner',
        'foreignLearner',
        'tenantAdmin',
        'challenge',
        'publishedVersionId',
        'draftVersionId',
        'hintIds',
        'reviewId',
        'emptyLegacyChallenge',
        'emptyLegacyVersionId',
    );
    $GLOBALS['ctf_flagship_learning_fixtures'][] = $fixture;

    return $fixture;
}

function cleanupCtfFlagshipLearningFixture(array $fixture): void
{
    while (DB::connection()->transactionLevel() > 0) {
        DB::connection()->rollBack();
    }

    $owner = DB::connection('pgsql_owner');
    $challengeIds = [$fixture['challenge']->id, $fixture['emptyLegacyChallenge']->id];
    $versionIds = $owner->table('ctf_challenge_versions')->whereIn('challenge_id', $challengeIds)->pluck('id');
    $tables = [
        'ctf_hint_unlocks',
        'ctf_challenge_version_reviews',
        'ctf_challenge_version_hints',
        'ctf_solves',
        'ctf_attempts',
        'ctf_challenge_versions',
    ];
    foreach ($tables as $table) {
        $owner->statement("ALTER TABLE {$table} DISABLE TRIGGER USER");
    }
    try {
        $owner->table('ctf_hint_unlocks')->whereIn('challenge_id', $challengeIds)->delete();
        $owner->table('ctf_solves')->whereIn('challenge_id', $challengeIds)->delete();
        $owner->table('ctf_attempts')->whereIn('challenge_version_id', $versionIds)->delete();
        $owner->table('ctf_challenge_version_reviews')->whereIn('challenge_version_id', $versionIds)->delete();
        $owner->table('ctf_challenge_version_hints')->whereIn('challenge_version_id', $versionIds)->delete();
        $owner->table('ctf_challenge_version_verifiers')->whereIn('challenge_version_id', $versionIds)->delete();
        $owner->table('ctf_challenges')->whereIn('id', $challengeIds)->update(['current_published_version_id' => null]);
        $owner->table('ctf_challenge_versions')->whereIn('id', $versionIds)->delete();
        $owner->table('ctf_challenges')->whereIn('id', $challengeIds)->delete();
    } finally {
        foreach (array_reverse($tables) as $table) {
            $owner->statement("ALTER TABLE {$table} ENABLE TRIGGER USER");
        }
    }

    User::on('pgsql_owner')->whereIn('id', [
        $fixture['learner']->id,
        $fixture['otherLearner']->id,
        $fixture['foreignLearner']->id,
        $fixture['tenantAdmin']->id,
    ])->forceDelete();
    foreach ($fixture['subscriptions'] as $subscription) {
        Subscription::on('pgsql_owner')->whereKey($subscription->id)->delete();
    }
    Package::on('pgsql_owner')->whereIn('id', [$fixture['package']->id, $fixture['foreignPackage']->id])->delete();
    Tenant::on('pgsql_owner')->whereIn('id', [$fixture['tenant']->id, $fixture['foreignTenant']->id])->delete();
}

afterEach(function (): void {
    foreach (array_reverse($GLOBALS['ctf_flagship_learning_fixtures']) as $fixture) {
        cleanupCtfFlagshipLearningFixture($fixture);
    }
    $GLOBALS['ctf_flagship_learning_fixtures'] = [];
    User::on('pgsql_owner')->whereIn('id', $GLOBALS['ctf_flagship_platform_admin_ids'])->forceDelete();
    $GLOBALS['ctf_flagship_platform_admin_ids'] = [];
});

/** @return array<string, mixed> */
function makeCtfPublicationRaceFixture(): array
{
    $fixture = makeCtfFlagshipLearningFixture();
    $owner = DB::connection('pgsql_owner');
    $admin = User::factory()->superAdmin()->make();
    $admin->setConnection('pgsql_owner');
    $admin->save();
    $GLOBALS['ctf_flagship_platform_admin_ids'][] = $admin->id;

    $oldCandidate = 'FLAG{publication-race-v1}';
    $keyVersion = (int) config('ctf.verification.current_key_version');
    $key = (string) config("ctf.verification.keys.{$keyVersion}");
    $verifierHex = hash_hmac('sha256', CtfFlagNormalizer::canonical($oldCandidate), $key);
    $owner->statement(<<<'SQL'
        INSERT INTO ctf_challenge_version_verifiers
            (challenge_version_id, verifier_algorithm, normalization_version, verification_key_version, verifier, requires_rekey, created_at, updated_at)
        VALUES (?, 'hmac-sha256', 'ascii-trim-casefold-v1', ?, decode(?, 'hex'), false, now(), now())
        SQL, [$fixture['publishedVersionId'], $keyVersion, $verifierHex]);

    app(CtfAuthoringService::class)->updateDraft($admin, $fixture['challenge']->id, $fixture['draftVersionId'], [
        'title' => 'Flagship v2 replacement',
        'description' => 'Replacement publication.',
        'category' => 'phishing',
        'difficulty' => 'intermediate',
        'points' => 175,
        'flag' => 'FLAG{publication-race-v2}',
        'hints' => [
            ['position' => 1, 'title' => 'V2 hint', 'body_html' => '<p>V2 only.</p>', 'unlock_after_incorrect_attempts' => 0],
        ],
        'review' => [
            'solution_explanation_html' => '<p>V2 solution.</p>',
            'security_concept_html' => '<p>V2 concept.</p>',
            'common_mistakes_html' => null,
            'remediation_html' => '<p>V2 remediation.</p>',
        ],
    ]);

    return [...$fixture, 'admin' => $admin, 'oldCandidate' => $oldCandidate];
}

/** @return array<string, string> */
function ctfRaceWorkerEnvironment(): array
{
    return [
        'APP_ENV' => 'testing',
        'DB_DATABASE' => config('database.connections.pgsql.database'),
        'DB_OWNER_DATABASE' => config('database.connections.pgsql_owner.database'),
        'DB_USERNAME' => config('database.connections.pgsql.username'),
        'DB_PASSWORD' => config('database.connections.pgsql.password'),
        'DB_APP_USERNAME' => env('DB_APP_USERNAME'),
        'DB_APP_PASSWORD' => env('DB_APP_PASSWORD'),
        'DB_OWNER_USERNAME' => config('database.connections.pgsql_owner.username'),
        'DB_OWNER_PASSWORD' => config('database.connections.pgsql_owner.password'),
        'DB_CTF_AUTHORING_USERNAME' => config('database.connections.pgsql_ctf_authoring.username'),
        'DB_CTF_AUTHORING_PASSWORD' => config('database.connections.pgsql_ctf_authoring.password'),
        'DB_CTF_GRADER_USERNAME' => config('database.connections.pgsql_ctf_grader.username'),
        'DB_CTF_GRADER_PASSWORD' => config('database.connections.pgsql_ctf_grader.password'),
        'CTF_FLAG_VERIFICATION_KEY_V1' => config('ctf.verification.keys.1'),
    ];
}

function waitForCtfWorkerLock(string $applicationName, Process $process): void
{
    $owner = DB::connection('pgsql_owner');
    $deadline = microtime(true) + 10;
    do {
        $waiting = (bool) $owner->table('pg_locks as lock')
            ->join('pg_stat_activity as activity', 'activity.pid', '=', 'lock.pid')
            ->where('activity.application_name', $applicationName)
            ->where('lock.granted', false)
            ->exists();
        if ($waiting) {
            return;
        }
        if (! $process->isRunning()) {
            break;
        }
        usleep(50000);
    } while (microtime(true) < $deadline);

    expect($waiting)->toBeTrue(json_encode([
        'application_name' => $applicationName,
        'running' => $process->isRunning(),
        'output' => $process->getIncrementalOutput(),
        'error' => $process->getIncrementalErrorOutput(),
    ], JSON_THROW_ON_ERROR));
}

function startCtfPublisher(array $fixture, string $applicationName, ?int $barrierLockKey = null): Process
{
    $payload = [
        'operation' => 'publish',
        'actor_id' => $fixture['admin']->id,
        'challenge_id' => $fixture['challenge']->id,
        'version_id' => $fixture['draftVersionId'],
        'flag' => 'FLAG{publication-race-v2}',
        'application_name' => $applicationName,
    ];
    if ($barrierLockKey !== null) {
        $payload['barrier_lock_key'] = $barrierLockKey;
    }
    $process = new Process(
        [PHP_BINARY, base_path('tests/Support/ctf-authoring-worker.php'), json_encode($payload, JSON_THROW_ON_ERROR)],
        base_path(),
        ctfRaceWorkerEnvironment(),
    );
    $process->setTimeout(20);
    $process->start();

    return $process;
}

function startCtfReveal(array $fixture, string $applicationName, ?int $barrierLockKey = null): Process
{
    $payload = [
        'tenant_id' => $fixture['tenant']->id,
        'user_id' => $fixture['learner']->id,
        'challenge_id' => $fixture['challenge']->id,
        'version_id' => $fixture['publishedVersionId'],
        'hint_id' => $fixture['hintIds'][1],
        'application_name' => $applicationName,
    ];
    if ($barrierLockKey !== null) {
        $payload['barrier_lock_key'] = $barrierLockKey;
    }
    $process = new Process([PHP_BINARY, base_path('tests/Support/ctf-hint-reveal-worker.php')], base_path(), ctfRaceWorkerEnvironment());
    $process->setInput(json_encode($payload, JSON_THROW_ON_ERROR));
    $process->setTimeout(20);
    $process->start();

    return $process;
}

function startCtfGrade(array $fixture, string $applicationName): Process
{
    $process = new Process([PHP_BINARY, base_path('tests/Support/ctf-grading-worker.php')], base_path(), ctfRaceWorkerEnvironment());
    $process->setInput(json_encode([
        'tenant_id' => $fixture['tenant']->id,
        'user_id' => $fixture['learner']->id,
        'challenge_id' => $fixture['challenge']->id,
        'candidate' => $fixture['oldCandidate'],
        'application_name' => $applicationName,
    ], JSON_THROW_ON_ERROR));
    $process->setTimeout(20);
    $process->start();

    return $process;
}

function ctfFlagshipPdo(string $connection): PDO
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

function setCtfFlagshipContext(PDO $pdo, string $tenantId, int $userId, string $role = 'user'): void
{
    $statement = $pdo->prepare("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', ?, false)");
    $statement->execute([$tenantId, (string) $userId, $role]);
}

function expectCtfFlagshipDenied(PDO $pdo, string $sql, array $bindings = []): void
{
    $pdo->beginTransaction();
    try {
        $statement = $pdo->prepare($sql);
        expect(fn () => $statement->execute($bindings))->toThrow(PDOException::class);
    } finally {
        $pdo->rollBack();
    }
}

function releaseCtfRuntimeTestLocks(): void
{
    $runtime = DB::connection();
    $runtime->commit();
    $runtime->beginTransaction();
}

test('flagship learning schema enforces constraints grandfathering and idempotent legacy hint migration', function () {
    $fixture = makeCtfFlagshipLearningFixture();
    $owner = DB::connection('pgsql_owner');

    expect((bool) $owner->table('ctf_challenge_versions')->where('id', $fixture['publishedVersionId'])->value('review_required'))->toBeFalse();

    expect(fn () => $owner->table('ctf_challenge_version_hints')->insert([
        'challenge_version_id' => $fixture['draftVersionId'], 'position' => 4, 'body_html' => '<p>Invalid</p>',
        'unlock_after_incorrect_attempts' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]))->toThrow(QueryException::class);
    expect(fn () => $owner->table('ctf_challenge_version_hints')->insert([
        'challenge_version_id' => $fixture['draftVersionId'], 'position' => 1, 'body_html' => '<p>Invalid</p>',
        'unlock_after_incorrect_attempts' => -1, 'created_at' => now(), 'updated_at' => now(),
    ]))->toThrow(QueryException::class);

    $owner->table('ctf_challenge_version_hints')->insert([
        'challenge_version_id' => $fixture['draftVersionId'], 'position' => 1, 'body_html' => '<p>Draft hint</p>',
        'unlock_after_incorrect_attempts' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);
    expect(fn () => $owner->table('ctf_challenge_version_hints')->insert([
        'challenge_version_id' => $fixture['draftVersionId'], 'position' => 1, 'body_html' => '<p>Duplicate</p>',
        'unlock_after_incorrect_attempts' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]))->toThrow(QueryException::class);
    expect(fn () => $owner->table('ctf_challenge_version_hints')->insert([
        'challenge_version_id' => $fixture['draftVersionId'], 'position' => 3, 'body_html' => '<p>Gap</p>',
        'unlock_after_incorrect_attempts' => 2, 'created_at' => now(), 'updated_at' => now(),
    ]))->toThrow(QueryException::class);
    $owner->table('ctf_challenge_version_hints')->where('challenge_version_id', $fixture['draftVersionId'])->update([
        'unlock_after_incorrect_attempts' => 2,
    ]);
    expect(fn () => $owner->table('ctf_challenge_version_hints')->insert([
        'challenge_version_id' => $fixture['draftVersionId'], 'position' => 2, 'body_html' => '<p>Lower threshold</p>',
        'unlock_after_incorrect_attempts' => 1, 'created_at' => now(), 'updated_at' => now(),
    ]))->toThrow(QueryException::class);
    expect(fn () => $owner->table('ctf_challenge_version_reviews')->insert([
        'challenge_version_id' => $fixture['publishedVersionId'], 'solution_explanation_html' => '<p>x</p>',
        'security_concept_html' => '<p>x</p>', 'remediation_html' => '<p>x</p>', 'created_at' => now(), 'updated_at' => now(),
    ]))->toThrow(QueryException::class);
    expect(fn () => $owner->table('ctf_challenge_versions')->where('id', $fixture['draftVersionId'])->delete())->toThrow(QueryException::class);

    $owner->table('ctf_challenge_version_hints')->where('challenge_version_id', $fixture['draftVersionId'])->delete();
    $migration = require database_path('migrations/2026_10_19_020000_add_ctf_flagship_learning_domain.php');
    $method = new ReflectionMethod($migration, 'backfillLegacyHints');
    $method->invoke($migration);
    $method->invoke($migration);

    $legacyHint = DB::table('ctf_challenge_version_hints')->where('challenge_version_id', $fixture['draftVersionId'])->first();
    expect($legacyHint)->not->toBeNull()
        ->and((int) $legacyHint->position)->toBe(1)
        ->and((int) $legacyHint->unlock_after_incorrect_attempts)->toBe(0)
        ->and($legacyHint->title)->toBeNull()
        ->and($legacyHint->body_html)->toContain('<strong>Petunjuk lama</strong>')
        ->and($legacyHint->body_html)->not->toContain('<script')
        ->and(DB::table('ctf_challenge_version_hints')->where('challenge_version_id', $fixture['draftVersionId'])->count())->toBe(1)
        ->and(DB::table('ctf_challenge_version_hints')->where('challenge_version_id', $fixture['emptyLegacyVersionId'])->count())->toBe(0);

    $compatibilityColumns = $owner->table('information_schema.columns')
        ->where('table_schema', 'public')
        ->where(function ($query): void {
            $query->where(fn ($nested) => $nested->where('table_name', 'ctf_challenge_versions')->where('column_name', 'hint'))
                ->orWhere(fn ($nested) => $nested->where('table_name', 'ctf_challenges')->where('column_name', 'hint'));
        })->count();
    expect($compatibilityColumns)->toBe(2);
});

test('draft learning children are authorable while published and retired children are database immutable', function () {
    $fixture = makeCtfFlagshipLearningFixture();
    $authoring = ctfFlagshipPdo('pgsql_ctf_authoring');
    $owner = DB::connection('pgsql_owner');

    $authoring->beginTransaction();
    $hint = $authoring->prepare("INSERT INTO ctf_challenge_version_hints (challenge_version_id,position,title,body_html,unlock_after_incorrect_attempts,created_at,updated_at) VALUES (?,1,'Draft','<p>Draft</p>',0,now(),now()) RETURNING id");
    $hint->execute([$fixture['draftVersionId']]);
    $draftHintId = (int) $hint->fetchColumn();
    expect($authoring->exec("UPDATE ctf_challenge_version_hints SET title='Updated' WHERE id={$draftHintId}"))->toBe(1);
    expect($authoring->exec("DELETE FROM ctf_challenge_version_hints WHERE id={$draftHintId}"))->toBe(1);
    $authoring->rollBack();

    expectCtfFlagshipDenied($authoring, "INSERT INTO ctf_challenge_version_hints (challenge_version_id,position,body_html,unlock_after_incorrect_attempts,created_at,updated_at) VALUES ({$fixture['publishedVersionId']},1,'<p>Forged</p>',0,now(),now())");
    expect($authoring->exec("UPDATE ctf_challenge_version_hints SET body_html='<p>Mutated</p>' WHERE id={$fixture['hintIds'][1]}"))->toBe(0);
    expect($authoring->exec("DELETE FROM ctf_challenge_version_hints WHERE id={$fixture['hintIds'][1]}"))->toBe(0);
    expect($authoring->exec("UPDATE ctf_challenge_version_reviews SET remediation_html='<p>Mutated</p>' WHERE id={$fixture['reviewId']}"))->toBe(0);

    $owner->table('ctf_challenge_versions')->where('id', $fixture['publishedVersionId'])->update([
        'state' => 'retired', 'retired_at' => now(), 'updated_at' => now(),
    ]);
    expect(fn () => $owner->table('ctf_challenge_version_hints')->where('id', $fixture['hintIds'][1])->update(['title' => 'No']))->toThrow(QueryException::class);
    expect(fn () => $owner->table('ctf_challenge_version_reviews')->where('id', $fixture['reviewId'])->delete())->toThrow(QueryException::class);
});

test('hint reveal uses authoritative attempts sequence and immutable idempotent evidence without score effects', function () {
    $fixture = makeCtfFlagshipLearningFixture();
    $owner = DB::connection('pgsql_owner');
    $service = app(CtfLearningService::class);
    $points = (int) $owner->table('ctf_challenge_versions')->where('id', $fixture['publishedVersionId'])->value('points');
    $awarenessWeight = (int) $owner->table('ctf_challenges')->where('id', $fixture['challenge']->id)->value('awareness_score_weight');

    $first = $service->revealHint($fixture['learner'], $fixture['challenge']->id, $fixture['publishedVersionId'], $fixture['hintIds'][1]);
    $duplicate = $service->revealHint($fixture['learner'], $fixture['challenge']->id, $fixture['publishedVersionId'], $fixture['hintIds'][1]);
    $locked = $service->revealHint($fixture['learner'], $fixture['challenge']->id, $fixture['publishedVersionId'], $fixture['hintIds'][2]);

    expect($first['status'])->toBe('revealed')
        ->and($first['body_html'])->toBe('<p>Periksa pengirim.</p>')
        ->and($first)->not->toHaveKeys(['verifier', 'candidate', 'verification_key_version'])
        ->and($duplicate['status'])->toBe('already_unlocked')
        ->and($duplicate['unlock_id'])->toBe($first['unlock_id'])
        ->and($locked['status'])->toBe('threshold_not_met')
        ->and($locked)->not->toHaveKey('body_html');

    $owner->table('ctf_attempts')->insert([
        'tenant_id' => $fixture['tenant']->id, 'user_id' => $fixture['learner']->id,
        'challenge_version_id' => $fixture['publishedVersionId'], 'outcome' => 'incorrect',
        'submitted_at' => now(), 'grading_version' => 'test', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $second = $service->revealHint($fixture['learner'], $fixture['challenge']->id, $fixture['publishedVersionId'], $fixture['hintIds'][2]);
    $third = $service->revealHint($fixture['learner'], $fixture['challenge']->id, $fixture['publishedVersionId'], $fixture['hintIds'][3]);

    expect($second['status'])->toBe('revealed')
        ->and($third['status'])->toBe('threshold_not_met')
        ->and(DB::table('ctf_hint_unlocks')->where('user_id', $fixture['learner']->id)->count())->toBe(2)
        ->and((int) $owner->table('ctf_challenge_versions')->where('id', $fixture['publishedVersionId'])->value('points'))->toBe($points)
        ->and((int) $owner->table('ctf_challenges')->where('id', $fixture['challenge']->id)->value('awareness_score_weight'))->toBe($awarenessWeight)
        ->and($owner->table('ctf_solves')->where('user_id', $fixture['learner']->id)->count())->toBe(0);

    expect(fn () => DB::table('ctf_hint_unlocks')->where('id', $first['unlock_id'])->update(['unlocked_at' => now()->subDay()]))->toThrow(QueryException::class);
    expect(fn () => DB::table('ctf_hint_unlocks')->where('id', $first['unlock_id'])->delete())->toThrow(QueryException::class);
});

test('hint reveal denies forged relation foreign context wrong role stale state archive and solved actors', function () {
    $fixture = makeCtfFlagshipLearningFixture();
    $service = app(CtfLearningService::class);
    $owner = DB::connection('pgsql_owner');

    $wrongRelation = $service->revealHint($fixture['learner'], $fixture['challenge']->id, $fixture['publishedVersionId'], PHP_INT_MAX);
    expect($wrongRelation['status'])->toBe('invalid_relation');

    $sequenceLocked = $service->revealHint($fixture['otherLearner'], $fixture['challenge']->id, $fixture['publishedVersionId'], $fixture['hintIds'][2]);
    expect($sequenceLocked['status'])->toBe('sequence_locked');

    $directApp = ctfFlagshipPdo('pgsql');
    setCtfFlagshipContext($directApp, $fixture['foreignTenant']->id, $fixture['learner']->id);
    $foreignContext = json_decode((string) $directApp->query("SELECT public.reveal_ctf_hint({$fixture['challenge']->id}, {$fixture['publishedVersionId']}, {$fixture['hintIds'][1]})")->fetchColumn(), true, flags: JSON_THROW_ON_ERROR);
    expect($foreignContext['status'])->toBe('access_denied');

    expect($service->revealHint($fixture['tenantAdmin'], $fixture['challenge']->id, $fixture['publishedVersionId'], $fixture['hintIds'][1])['status'])->toBe('access_denied');
    $fixture['otherLearner']->forceFill(['is_active' => false])->save();
    expect($service->revealHint($fixture['otherLearner'], $fixture['challenge']->id, $fixture['publishedVersionId'], $fixture['hintIds'][1])['status'])->toBe('access_denied');
    $fixture['otherLearner']->forceFill(['is_active' => true])->save();

    releaseCtfRuntimeTestLocks();
    $owner->table('ctf_challenges')->where('id', $fixture['challenge']->id)->update(['lifecycle_state' => 'archived']);
    expect($service->revealHint($fixture['learner'], $fixture['challenge']->id, $fixture['publishedVersionId'], $fixture['hintIds'][1])['status'])->toBe('unavailable');
    releaseCtfRuntimeTestLocks();
    $owner->table('ctf_challenges')->where('id', $fixture['challenge']->id)->update(['lifecycle_state' => 'active']);

    $draftHintId = $owner->table('ctf_challenge_version_hints')->insertGetId([
        'challenge_version_id' => $fixture['draftVersionId'], 'position' => 1, 'body_html' => '<p>Draft only</p>',
        'unlock_after_incorrect_attempts' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $owner->table('ctf_challenges')->where('id', $fixture['challenge']->id)->update(['current_published_version_id' => $fixture['draftVersionId']]);
    expect($service->revealHint($fixture['learner'], $fixture['challenge']->id, $fixture['publishedVersionId'], $fixture['hintIds'][1])['status'])->toBe('stale_version');
    expect($service->revealHint($fixture['learner'], $fixture['challenge']->id, $fixture['draftVersionId'], $draftHintId)['status'])->toBe('invalid_relation');
    expect($owner->table('ctf_hint_unlocks')->where('user_id', $fixture['learner']->id)->count())->toBe(0);
    releaseCtfRuntimeTestLocks();
    $owner->table('ctf_challenges')->where('id', $fixture['challenge']->id)->update(['current_published_version_id' => $fixture['publishedVersionId']]);

    $owner->table('ctf_solves')->insert([
        'tenant_id' => $fixture['tenant']->id, 'user_id' => $fixture['learner']->id,
        'challenge_id' => $fixture['challenge']->id, 'challenge_version_id' => $fixture['publishedVersionId'],
        'awarded_points_snapshot' => 150, 'grading_version' => 'test', 'provenance' => 'authoritative_runtime',
        'solved_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    expect($service->revealHint($fixture['learner'], $fixture['challenge']->id, $fixture['publishedVersionId'], $fixture['hintIds'][1])['status'])->toBe('already_solved');

    $owner->table('ctf_challenge_versions')->where('id', $fixture['publishedVersionId'])->update([
        'state' => 'retired', 'retired_at' => now(), 'updated_at' => now(),
    ]);
    expect($service->revealHint($fixture['learner'], $fixture['challenge']->id, $fixture['publishedVersionId'], $fixture['hintIds'][1])['status'])->toBe('invalid_relation');
});

test('concurrent hint reveal converges to one canonical evidence row', function () {
    $fixture = makeCtfFlagshipLearningFixture();
    $owner = DB::connection('pgsql_owner');
    $lockKey = (int) $owner->scalar(
        'SELECT public.ctf_actor_challenge_lock_key(?::uuid, ?::bigint, ?::bigint)',
        [$fixture['tenant']->id, $fixture['learner']->id, $fixture['challenge']->id],
    );
    $owner->select('SELECT pg_advisory_lock(?)', [$lockKey]);

    $environment = [
        'APP_ENV' => 'testing',
        'DB_DATABASE' => config('database.connections.pgsql.database'),
        'DB_OWNER_DATABASE' => config('database.connections.pgsql_owner.database'),
        'DB_USERNAME' => env('DB_APP_USERNAME'),
        'DB_PASSWORD' => env('DB_APP_PASSWORD'),
    ];
    $processes = [];
    try {
        foreach ([1, 2] as $index) {
            $process = new Process([PHP_BINARY, base_path('tests/Support/ctf-hint-reveal-worker.php')], base_path(), $environment);
            $process->setInput(json_encode([
                'tenant_id' => $fixture['tenant']->id,
                'user_id' => $fixture['learner']->id,
                'challenge_id' => $fixture['challenge']->id,
                'version_id' => $fixture['publishedVersionId'],
                'hint_id' => $fixture['hintIds'][1],
                'worker' => $index,
            ], JSON_THROW_ON_ERROR));
            $process->setTimeout(20);
            $process->start();
            $processes[] = $process;
        }

        usleep(250000);
        $owner->select('SELECT pg_advisory_unlock(?)', [$lockKey]);
        $statuses = [];
        foreach ($processes as $process) {
            $process->wait();
            expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
            $statuses[] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR)['status'];
        }

        sort($statuses);
        expect($statuses)->toBe(['already_unlocked', 'revealed'])
            ->and($owner->table('ctf_hint_unlocks')->where('user_id', $fixture['learner']->id)->where('hint_id', $fixture['hintIds'][1])->count())->toBe(1);
    } finally {
        $owner->select('SELECT pg_advisory_unlock(?)', [$lockKey]);
        foreach ($processes as $process) {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
    }
});

test('replacement publication winning the Challenge lock makes an old-version reveal stale', function () {
    $fixture = makeCtfPublicationRaceFixture();
    $owner = DB::connection('pgsql_owner');
    $barrier = random_int(100000, 2000000000);
    $suffix = bin2hex(random_bytes(4));
    $publishName = "ctf-publish-wins-{$suffix}";
    $revealName = "ctf-reveal-loses-{$suffix}";
    $processes = [];
    $owner->select('SELECT pg_advisory_lock(?)', [$barrier]);

    try {
        $publisher = startCtfPublisher($fixture, $publishName, $barrier);
        $processes[] = $publisher;
        waitForCtfWorkerLock($publishName, $publisher);

        $reveal = startCtfReveal($fixture, $revealName);
        $processes[] = $reveal;
        waitForCtfWorkerLock($revealName, $reveal);

        $owner->select('SELECT pg_advisory_unlock(?)', [$barrier]);
        $publisher->wait();
        $reveal->wait();

        expect($publisher->isSuccessful())->toBeTrue($publisher->getErrorOutput())
            ->and(json_decode($publisher->getOutput(), true, flags: JSON_THROW_ON_ERROR)['status'])->toBe('ok')
            ->and($reveal->isSuccessful())->toBeTrue($reveal->getErrorOutput())
            ->and(json_decode($reveal->getOutput(), true, flags: JSON_THROW_ON_ERROR)['status'])->toBe('stale_version')
            ->and($owner->table('ctf_hint_unlocks')
                ->where('user_id', $fixture['learner']->id)
                ->where('challenge_version_id', $fixture['publishedVersionId'])
                ->count())->toBe(0)
            ->and((int) $owner->table('ctf_challenges')->where('id', $fixture['challenge']->id)->value('current_published_version_id'))
            ->toBe($fixture['draftVersionId']);
    } finally {
        $owner->select('SELECT pg_advisory_unlock(?)', [$barrier]);
        foreach ($processes as $process) {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
    }
});

test('old-version reveal winning the Challenge lock completes before replacement publication', function () {
    $fixture = makeCtfPublicationRaceFixture();
    $owner = DB::connection('pgsql_owner');
    $barrier = random_int(100000, 2000000000);
    $suffix = bin2hex(random_bytes(4));
    $revealName = "ctf-reveal-wins-{$suffix}";
    $publishName = "ctf-publish-waits-{$suffix}";
    $processes = [];
    $owner->select('SELECT pg_advisory_lock(?)', [$barrier]);

    try {
        $reveal = startCtfReveal($fixture, $revealName, $barrier);
        $processes[] = $reveal;
        waitForCtfWorkerLock($revealName, $reveal);

        $publisher = startCtfPublisher($fixture, $publishName);
        $processes[] = $publisher;
        waitForCtfWorkerLock($publishName, $publisher);

        $owner->select('SELECT pg_advisory_unlock(?)', [$barrier]);
        $reveal->wait();
        $publisher->wait();

        expect($reveal->isSuccessful())->toBeTrue($reveal->getErrorOutput())
            ->and(json_decode($reveal->getOutput(), true, flags: JSON_THROW_ON_ERROR)['status'])->toBe('revealed')
            ->and($publisher->isSuccessful())->toBeTrue($publisher->getErrorOutput())
            ->and(json_decode($publisher->getOutput(), true, flags: JSON_THROW_ON_ERROR)['status'])->toBe('ok')
            ->and($owner->table('ctf_hint_unlocks')
                ->where('user_id', $fixture['learner']->id)
                ->where('challenge_version_id', $fixture['publishedVersionId'])
                ->count())->toBe(1)
            ->and((int) $owner->table('ctf_challenges')->where('id', $fixture['challenge']->id)->value('current_published_version_id'))
            ->toBe($fixture['draftVersionId']);
    } finally {
        $owner->select('SELECT pg_advisory_unlock(?)', [$barrier]);
        foreach ($processes as $process) {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
    }
});

test('replacement publication winning the Challenge lock rejects stale grading evidence', function () {
    $fixture = makeCtfPublicationRaceFixture();
    $owner = DB::connection('pgsql_owner');
    $barrier = random_int(100000, 2000000000);
    $suffix = bin2hex(random_bytes(4));
    $publishName = "ctf-publish-grade-wins-{$suffix}";
    $gradeName = "ctf-grade-loses-{$suffix}";
    $processes = [];
    $owner->select('SELECT pg_advisory_lock(?)', [$barrier]);

    try {
        $publisher = startCtfPublisher($fixture, $publishName, $barrier);
        $processes[] = $publisher;
        waitForCtfWorkerLock($publishName, $publisher);

        $grader = startCtfGrade($fixture, $gradeName);
        $processes[] = $grader;
        waitForCtfWorkerLock($gradeName, $grader);

        $owner->select('SELECT pg_advisory_unlock(?)', [$barrier]);
        $publisher->wait();
        $grader->wait();

        expect($publisher->isSuccessful())->toBeTrue($publisher->getErrorOutput())
            ->and($grader->isSuccessful())->toBeTrue($grader->getErrorOutput())
            ->and(json_decode($grader->getOutput(), true, flags: JSON_THROW_ON_ERROR)['status'])->toBe('unavailable')
            ->and($owner->table('ctf_attempts')->where('challenge_version_id', $fixture['publishedVersionId'])->count())->toBe(0)
            ->and($owner->table('ctf_solves')->where('challenge_id', $fixture['challenge']->id)->count())->toBe(0);
    } finally {
        $owner->select('SELECT pg_advisory_unlock(?)', [$barrier]);
        foreach ($processes as $process) {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
    }
});

test('grading winning the Challenge lock commits old-version evidence before replacement publication', function () {
    $fixture = makeCtfPublicationRaceFixture();
    $owner = DB::connection('pgsql_owner');
    $barrier = random_int(100000, 2000000000);
    $suffix = bin2hex(random_bytes(4));
    $function = "ctf_test_grade_publish_gate_{$suffix}";
    $trigger = "ctf_test_grade_publish_gate_{$suffix}";
    $gradeName = "ctf-grade-wins-{$suffix}";
    $publishName = "ctf-publish-grade-waits-{$suffix}";
    $processes = [];

    $owner->unprepared(<<<SQL
        CREATE FUNCTION public.{$function}()
        RETURNS trigger LANGUAGE plpgsql AS \$gate\$
        BEGIN
            IF pg_catalog.current_setting('application_name', true) = '{$gradeName}' THEN
                PERFORM pg_catalog.pg_advisory_xact_lock({$barrier});
            END IF;
            RETURN NEW;
        END;
        \$gate\$;
        CREATE TRIGGER {$trigger} BEFORE INSERT ON public.ctf_attempts
        FOR EACH ROW EXECUTE FUNCTION public.{$function}();
        SQL);
    $owner->select('SELECT pg_advisory_lock(?)', [$barrier]);

    try {
        $grader = startCtfGrade($fixture, $gradeName);
        $processes[] = $grader;
        waitForCtfWorkerLock($gradeName, $grader);

        $publisher = startCtfPublisher($fixture, $publishName);
        $processes[] = $publisher;
        waitForCtfWorkerLock($publishName, $publisher);

        $owner->select('SELECT pg_advisory_unlock(?)', [$barrier]);
        $grader->wait();
        $publisher->wait();

        expect($grader->isSuccessful())->toBeTrue($grader->getErrorOutput())
            ->and(json_decode($grader->getOutput(), true, flags: JSON_THROW_ON_ERROR)['status'])->toBe('solved')
            ->and($publisher->isSuccessful())->toBeTrue($publisher->getErrorOutput())
            ->and($owner->table('ctf_solves')
                ->where('challenge_id', $fixture['challenge']->id)
                ->where('challenge_version_id', $fixture['publishedVersionId'])
                ->count())->toBe(1)
            ->and((int) $owner->table('ctf_challenges')->where('id', $fixture['challenge']->id)->value('current_published_version_id'))
            ->toBe($fixture['draftVersionId']);
    } finally {
        $owner->select('SELECT pg_advisory_unlock(?)', [$barrier]);
        foreach ($processes as $process) {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
        $owner->unprepared("DROP TRIGGER IF EXISTS {$trigger} ON public.ctf_attempts; DROP FUNCTION IF EXISTS public.{$function}();");
    }
});

test('solve and reveal concurrency preserves the canonical Result without a post-solve unlock', function () {
    $fixture = makeCtfPublicationRaceFixture();
    $owner = DB::connection('pgsql_owner');
    $barrier = random_int(100000, 2000000000);
    $suffix = bin2hex(random_bytes(4));
    $function = "ctf_test_solve_reveal_gate_{$suffix}";
    $trigger = "ctf_test_solve_reveal_gate_{$suffix}";
    $gradeName = "ctf-solve-wins-{$suffix}";
    $revealName = "ctf-reveal-after-solve-{$suffix}";
    $processes = [];

    $owner->unprepared(<<<SQL
        CREATE FUNCTION public.{$function}()
        RETURNS trigger LANGUAGE plpgsql AS \$gate\$
        BEGIN
            IF pg_catalog.current_setting('application_name', true) = '{$gradeName}' THEN
                PERFORM pg_catalog.pg_advisory_xact_lock({$barrier});
            END IF;
            RETURN NEW;
        END;
        \$gate\$;
        CREATE TRIGGER {$trigger} BEFORE INSERT ON public.ctf_attempts
        FOR EACH ROW EXECUTE FUNCTION public.{$function}();
        SQL);
    $owner->select('SELECT pg_advisory_lock(?)', [$barrier]);

    try {
        $grader = startCtfGrade($fixture, $gradeName);
        $processes[] = $grader;
        waitForCtfWorkerLock($gradeName, $grader);

        $reveal = startCtfReveal($fixture, $revealName);
        $processes[] = $reveal;
        waitForCtfWorkerLock($revealName, $reveal);

        $owner->select('SELECT pg_advisory_unlock(?)', [$barrier]);
        $grader->wait();
        $reveal->wait();

        expect($grader->isSuccessful())->toBeTrue($grader->getErrorOutput())
            ->and(json_decode($grader->getOutput(), true, flags: JSON_THROW_ON_ERROR)['status'])->toBe('solved')
            ->and($reveal->isSuccessful())->toBeTrue($reveal->getErrorOutput())
            ->and(json_decode($reveal->getOutput(), true, flags: JSON_THROW_ON_ERROR)['status'])->toBe('already_solved')
            ->and($owner->table('ctf_solves')->where('challenge_id', $fixture['challenge']->id)->count())->toBe(1)
            ->and($owner->table('ctf_hint_unlocks')->where('challenge_id', $fixture['challenge']->id)->count())->toBe(0);
    } finally {
        $owner->select('SELECT pg_advisory_unlock(?)', [$barrier]);
        foreach ($processes as $process) {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
        $owner->unprepared("DROP TRIGGER IF EXISTS {$trigger} ON public.ctf_attempts; DROP FUNCTION IF EXISTS public.{$function}();");
    }
});

test('database roles and SECURITY DEFINER functions preserve least privilege', function () {
    $fixture = makeCtfFlagshipLearningFixture();
    $owner = DB::connection('pgsql_owner');
    $app = ctfFlagshipPdo('pgsql');
    $authoring = ctfFlagshipPdo('pgsql_ctf_authoring');
    $grader = ctfFlagshipPdo('pgsql_ctf_grader');
    setCtfFlagshipContext($app, $fixture['tenant']->id, $fixture['learner']->id);

    expectCtfFlagshipDenied($app, 'SELECT * FROM ctf_attempts');
    expectCtfFlagshipDenied($app, 'SELECT body_html FROM ctf_challenge_version_hints');
    expectCtfFlagshipDenied($app, 'INSERT INTO ctf_hint_unlocks (tenant_id,user_id,challenge_id,challenge_version_id,hint_id,unlocked_at,created_at) VALUES (?,?,?,?,?,now(),now())', [
        $fixture['tenant']->id, $fixture['learner']->id, $fixture['challenge']->id, $fixture['publishedVersionId'], $fixture['hintIds'][1],
    ]);
    expectCtfFlagshipDenied($authoring, 'SELECT * FROM ctf_hint_unlocks');
    expectCtfFlagshipDenied($grader, 'SELECT * FROM ctf_challenge_version_hints');
    expectCtfFlagshipDenied($grader, "INSERT INTO ctf_challenge_version_reviews (challenge_version_id,solution_explanation_html,security_concept_html,remediation_html,created_at,updated_at) VALUES (?,'x','x','x',now(),now())", [$fixture['draftVersionId']]);

    $function = $owner->selectOne(<<<'SQL'
        SELECT procedure.prosecdef,
               procedure.proconfig,
               pg_get_userbyid(procedure.proowner) AS owner_name,
               has_function_privilege('awareness_app', procedure.oid, 'EXECUTE') AS app_execute,
               has_function_privilege('awareness_ctf_grader', procedure.oid, 'EXECUTE') AS grader_execute
        FROM pg_proc procedure
        JOIN pg_namespace namespace ON namespace.oid = procedure.pronamespace
        WHERE namespace.nspname = 'public' AND procedure.proname = 'reveal_ctf_hint'
        SQL);
    $publicExecute = (bool) $owner->scalar("SELECT has_function_privilege('public', 'public.reveal_ctf_hint(bigint,bigint,bigint)', 'EXECUTE')");
    $gradingLock = $owner->selectOne(<<<'SQL'
        SELECT procedure.prosecdef,
               procedure.proconfig,
               has_function_privilege('awareness_app', procedure.oid, 'EXECUTE') AS app_execute,
               has_function_privilege('awareness_ctf_grader', procedure.oid, 'EXECUTE') AS grader_execute
        FROM pg_proc procedure
        JOIN pg_namespace namespace ON namespace.oid = procedure.pronamespace
        WHERE namespace.nspname = 'public' AND procedure.proname = 'ctf_lock_current_grading_version'
        SQL);
    $publicGradingLockExecute = (bool) $owner->scalar("SELECT has_function_privilege('public', 'public.ctf_lock_current_grading_version(bigint)', 'EXECUTE')");

    expect((bool) $function->prosecdef)->toBeTrue()
        ->and((string) $function->proconfig)->toContain('search_path=pg_catalog, public')
        ->and((string) $function->proconfig)->toContain('row_security=off')
        ->and((bool) $function->app_execute)->toBeTrue()
        ->and((bool) $function->grader_execute)->toBeFalse()
        ->and($publicExecute)->toBeFalse()
        ->and((bool) $gradingLock->prosecdef)->toBeTrue()
        ->and((string) $gradingLock->proconfig)->toContain('search_path=pg_catalog, public')
        ->and((string) $gradingLock->proconfig)->toContain('row_security=off')
        ->and((bool) $gradingLock->app_execute)->toBeFalse()
        ->and((bool) $gradingLock->grader_execute)->toBeTrue()
        ->and($publicGradingLockExecute)->toBeFalse();
});

test('post-solve review resolves exact Result version including archived history without fallback', function () {
    $fixture = makeCtfFlagshipLearningFixture();
    $owner = DB::connection('pgsql_owner');
    $service = app(CtfLearningService::class);

    expect($service->postSolveReview($fixture['learner'], $fixture['challenge']->id)['status'])->toBe('not_solved');
    $resultId = $owner->table('ctf_solves')->insertGetId([
        'tenant_id' => $fixture['tenant']->id, 'user_id' => $fixture['learner']->id,
        'challenge_id' => $fixture['challenge']->id, 'challenge_version_id' => $fixture['publishedVersionId'],
        'awarded_points_snapshot' => 150, 'grading_version' => 'test', 'provenance' => 'authoritative_runtime',
        'solved_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $owner->table('ctf_challenges')->where('id', $fixture['challenge']->id)->update(['lifecycle_state' => 'archived']);

    $review = $service->postSolveReview($fixture['learner'], $fixture['challenge']->id);
    expect($review['status'])->toBe('available')
        ->and($review['review_available'])->toBeTrue()
        ->and($review['result_id'])->toBe($resultId)
        ->and($review['challenge_version_id'])->toBe($fixture['publishedVersionId'])
        ->and($review['awarded_points_snapshot'])->toBe(150)
        ->and($review['solution_explanation_html'])->toBe('<p>Solusi tepat.</p>');

    $solve = CtfSolve::on('pgsql_owner')->findOrFail($resultId);
    expect($solve->challengeVersion()->firstOrFail()->id)->toBe($fixture['publishedVersionId']);
    $version = CtfChallengeVersion::on('pgsql_owner')->findOrFail($fixture['publishedVersionId']);
    expect($version->hints)->toHaveCount(3)
        ->and($version->review)->toBeInstanceOf(CtfChallengeVersionReview::class)
        ->and($version->solves)->toHaveCount(1)
        ->and($version->hints->first())->toBeInstanceOf(CtfChallengeVersionHint::class);

    $owner->table('ctf_challenge_versions')->where('id', $fixture['emptyLegacyVersionId'])->update([
        'state' => 'published', 'published_at' => now(), 'updated_at' => now(),
    ]);
    $owner->table('ctf_challenges')->where('id', $fixture['emptyLegacyChallenge']->id)->update([
        'status' => 'published', 'current_published_version_id' => $fixture['emptyLegacyVersionId'],
    ]);
    $owner->table('ctf_solves')->insert([
        'tenant_id' => $fixture['tenant']->id, 'user_id' => $fixture['otherLearner']->id,
        'challenge_id' => $fixture['emptyLegacyChallenge']->id, 'challenge_version_id' => $fixture['emptyLegacyVersionId'],
        'awarded_points_snapshot' => 50, 'grading_version' => 'test', 'provenance' => 'authoritative_runtime',
        'solved_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $missingReview = $service->postSolveReview($fixture['otherLearner'], $fixture['emptyLegacyChallenge']->id);
    expect($missingReview['status'])->toBe('available')
        ->and($missingReview['review_available'])->toBeFalse()
        ->and($missingReview)->not->toHaveKeys([
            'solution_explanation_html', 'security_concept_html', 'common_mistakes_html', 'remediation_html',
        ]);
});

test('learner projection omits locked bodies and persists only authoritative unlocked content', function () {
    $fixture = makeCtfFlagshipLearningFixture();
    $service = app(CtfLearningService::class);

    $locked = $service->challengeProjection($fixture['learner'], $fixture['challenge']->id);
    expect($locked['status'])->toBe('available')
        ->and($locked['challenge_version_id'])->toBe($fixture['publishedVersionId'])
        ->and($locked['attempt_count'])->toBe(0)
        ->and($locked['incorrect_attempt_count'])->toBe(0)
        ->and($locked['hints'][0]['availability'])->toBe('available')
        ->and($locked['hints'][0])->not->toHaveKey('body_html')
        ->and($locked['hints'][1]['availability'])->toBe('sequence_locked')
        ->and($locked['hints'][1])->not->toHaveKey('body_html');

    expect($service->revealHint($fixture['learner'], $fixture['challenge']->id, $fixture['publishedVersionId'], $fixture['hintIds'][1])['status'])->toBe('revealed');
    $reloaded = $service->challengeProjection($fixture['learner'], $fixture['challenge']->id);
    expect($reloaded['hints'][0]['unlocked'])->toBeTrue()
        ->and($reloaded['hints'][0]['body_html'])->toBe('<p>Periksa pengirim.</p>')
        ->and($reloaded['hints'][1]['availability'])->toBe('threshold_locked')
        ->and($reloaded['hints'][1])->not->toHaveKey('body_html');
});

test('learner projection follows Result version after replacement and archive', function () {
    $fixture = makeCtfFlagshipLearningFixture();
    $owner = DB::connection('pgsql_owner');
    $service = app(CtfLearningService::class);
    $owner->table('ctf_solves')->insert([
        'tenant_id' => $fixture['tenant']->id, 'user_id' => $fixture['learner']->id,
        'challenge_id' => $fixture['challenge']->id, 'challenge_version_id' => $fixture['publishedVersionId'],
        'awarded_points_snapshot' => 111, 'grading_version' => 'test', 'provenance' => 'authoritative_runtime',
        'solved_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $owner->table('ctf_challenges')->where('id', $fixture['challenge']->id)->update([
        'lifecycle_state' => 'archived', 'status' => 'archived', 'is_active' => false, 'current_published_version_id' => null,
    ]);

    $projection = $service->challengeProjection($fixture['learner'], $fixture['challenge']->id);
    expect($projection['status'])->toBe('available')
        ->and($projection['solved'])->toBeTrue()
        ->and($projection['challenge_version_id'])->toBe($fixture['publishedVersionId'])
        ->and($projection['awarded_points_snapshot'])->toBe(111)
        ->and($service->challengeProjection($fixture['otherLearner'], $fixture['challenge']->id)['status'])->toBe('unavailable');
});

test('projection function is read only least privilege and rejects untrusted contexts', function () {
    $fixture = makeCtfFlagshipLearningFixture();
    $owner = DB::connection('pgsql_owner');
    $app = ctfFlagshipPdo('pgsql');
    $authoring = ctfFlagshipPdo('pgsql_ctf_authoring');
    $grader = ctfFlagshipPdo('pgsql_ctf_grader');
    setCtfFlagshipContext($app, $fixture['tenant']->id, $fixture['learner']->id);

    expectCtfFlagshipDenied($app, 'SELECT * FROM ctf_challenge_version_hints');
    expectCtfFlagshipDenied($app, 'SELECT * FROM ctf_hint_unlocks');
    expectCtfFlagshipDenied($app, 'SELECT * FROM ctf_attempts');
    expectCtfFlagshipDenied($app, 'INSERT INTO ctf_hint_unlocks (tenant_id,user_id,challenge_id,challenge_version_id,hint_id,unlocked_at,created_at) VALUES (?,?,?,?,?,now(),now())', [
        $fixture['tenant']->id, $fixture['learner']->id, $fixture['challenge']->id, $fixture['publishedVersionId'], $fixture['hintIds'][1],
    ]);
    expectCtfFlagshipDenied($authoring, 'SELECT public.ctf_learner_challenge_projection(?)', [$fixture['challenge']->id]);
    expectCtfFlagshipDenied($grader, 'SELECT public.ctf_learner_challenge_projection(?)', [$fixture['challenge']->id]);

    $function = $owner->selectOne(<<<'SQL'
        SELECT procedure.prosecdef, procedure.provolatile, procedure.proconfig,
               pg_get_functiondef(procedure.oid) AS definition,
               has_function_privilege('awareness_app', procedure.oid, 'EXECUTE') AS app_execute,
               has_function_privilege('awareness_ctf_authoring', procedure.oid, 'EXECUTE') AS authoring_execute,
               has_function_privilege('awareness_ctf_grader', procedure.oid, 'EXECUTE') AS grader_execute
        FROM pg_proc procedure
        JOIN pg_namespace namespace ON namespace.oid = procedure.pronamespace
        WHERE namespace.nspname = 'public' AND procedure.proname = 'ctf_learner_challenge_projection'
        SQL);
    expect((bool) $function->prosecdef)->toBeTrue()
        ->and($function->provolatile)->toBe('s')
        ->and((string) $function->proconfig)->toContain('search_path=pg_catalog, public')
        ->and((string) $function->definition)->not->toMatch('/\b(INSERT|UPDATE|DELETE)\b/i')
        ->and((bool) $function->app_execute)->toBeTrue()
        ->and((bool) $function->authoring_execute)->toBeFalse()
        ->and((bool) $function->grader_execute)->toBeFalse()
        ->and((bool) $owner->scalar("SELECT has_function_privilege('public', 'public.ctf_learner_challenge_projection(bigint)', 'EXECUTE')"))->toBeFalse();

    $withoutContext = json_decode((string) $app->query("SELECT public.ctf_learner_challenge_projection({$fixture['challenge']->id})")->fetchColumn(), true, flags: JSON_THROW_ON_ERROR);
    expect($withoutContext['status'])->toBe('available');
    setCtfFlagshipContext($app, $fixture['foreignTenant']->id, $fixture['learner']->id);
    $forged = json_decode((string) $app->query("SELECT public.ctf_learner_challenge_projection({$fixture['challenge']->id})")->fetchColumn(), true, flags: JSON_THROW_ON_ERROR);
    expect($forged['status'])->toBe('access_denied');
});

test('learner detail exposes safe projection and denies wrong roles and archived unsolved actors', function () {
    $fixture = makeCtfFlagshipLearningFixture();

    $this->actingAs($fixture['learner'])->get(route('user.ctf.show', $fixture['challenge']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('User/Ctf/Show')
            ->where('challenge.challenge_version_id', $fixture['publishedVersionId'])
            ->missing('challenge.hints.0.body_html')
            ->where('review', null));
    $this->actingAs($fixture['tenantAdmin'])->get(route('user.ctf.show', $fixture['challenge']))->assertForbidden();
    $fixture['otherLearner']->forceFill(['is_active' => false])->save();
    $this->actingAs($fixture['otherLearner'])->get(route('user.ctf.show', $fixture['challenge']))->assertForbidden();

    DB::connection('pgsql_owner')->table('ctf_challenges')->where('id', $fixture['challenge']->id)->update(['lifecycle_state' => 'archived']);
    $this->actingAs($fixture['foreignLearner'])->get(route('user.ctf.show', $fixture['challenge']))->assertNotFound();
});

test('learner reveal endpoint maps stale version to conflict without evidence', function () {
    $fixture = makeCtfFlagshipLearningFixture();
    DB::connection('pgsql_owner')->table('ctf_challenges')->where('id', $fixture['challenge']->id)->update([
        'current_published_version_id' => $fixture['draftVersionId'],
    ]);

    $this->actingAs($fixture['learner'])
        ->post(route('user.ctf.hints.reveal', [$fixture['challenge'], $fixture['hintIds'][1]]), [
            'challenge_version_id' => $fixture['publishedVersionId'],
        ])
        ->assertStatus(409)
        ->assertSessionHasErrors(['hint' => 'Challenge ini telah diperbarui. Muat ulang untuk melanjutkan.']);

    expect(DB::connection('pgsql_owner')->table('ctf_hint_unlocks')->where('user_id', $fixture['learner']->id)->count())->toBe(0);
});
