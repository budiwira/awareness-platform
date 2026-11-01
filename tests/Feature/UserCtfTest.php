<?php

use App\Exceptions\CtfGradingUnavailableException;
use App\Models\CtfChallenge;
use App\Models\CtfSolve;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CtfVerifierService;
use App\Support\Ctf\CtfFlagNormalizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\Process\Process;

$GLOBALS['ctf_committed_fixtures'] = [];

afterEach(function (): void {
    RateLimiter::clear('');
    $runtime = DB::connection();
    while ($runtime->transactionLevel() > 0) {
        $runtime->rollBack();
    }

    $owner = DB::connection('pgsql_owner');

    foreach (array_reverse($GLOBALS['ctf_committed_fixtures']) as $fixture) {
        [$tenant, $user, $challenge, $package, $subscription] = $fixture;
        $owner->statement('ALTER TABLE ctf_solves DISABLE TRIGGER ctf_solves_immutable');
        $owner->statement('ALTER TABLE ctf_attempts DISABLE TRIGGER ctf_attempts_immutable');
        $owner->statement('ALTER TABLE ctf_challenge_versions DISABLE TRIGGER ctf_challenge_versions_immutable');
        try {
            $owner->table('ctf_solves')->where('user_id', $user->id)->delete();
            $versionIds = $owner->table('ctf_challenge_versions')->where('challenge_id', $challenge->id)->pluck('id');
            $owner->table('ctf_attempts')->whereIn('challenge_version_id', $versionIds)->delete();
            $owner->table('audit_logs')->where('tenant_id', $tenant->id)->where('action', 'ctf.result.created')->delete();
            $owner->table('ctf_challenge_version_verifiers')->whereIn('challenge_version_id', $versionIds)->delete();
            $owner->table('ctf_challenges')->where('id', $challenge->id)->update(['current_published_version_id' => null]);
            $owner->table('ctf_challenge_versions')->whereIn('id', $versionIds)->delete();
        } finally {
            $owner->statement('ALTER TABLE ctf_challenge_versions ENABLE TRIGGER ctf_challenge_versions_immutable');
            $owner->statement('ALTER TABLE ctf_attempts ENABLE TRIGGER ctf_attempts_immutable');
            $owner->statement('ALTER TABLE ctf_solves ENABLE TRIGGER ctf_solves_immutable');
        }
        CtfChallenge::on('pgsql_owner')->whereKey($challenge->id)->delete();
        Subscription::on('pgsql_owner')->whereKey($subscription->id)->delete();
        Package::on('pgsql_owner')->whereKey($package->id)->delete();
        User::on('pgsql_owner')->whereKey($user->id)->forceDelete();
        Tenant::on('pgsql_owner')->whereKey($tenant->id)->delete();
    }

    $GLOBALS['ctf_committed_fixtures'] = [];
});

function makeCtfFixture(string $algorithm = 'hmac-sha256', int $points = 100): array
{
    $provenance = $algorithm === 'hmac-sha256' ? 'authored' : 'legacy_snapshot';
    $tenant = Tenant::factory()->make();
    $tenant->setConnection('pgsql_owner');
    $tenant->save();
    $Package = Package::on('pgsql_owner')->create([
        'name' => 'Ent-'.uniqid(),
        'slug' => 'ent-'.uniqid(),
        'price_monthly' => 100,
        'max_users' => 100,
        'features' => ['ctf'],
        'includes_all_modules' => false,
        'is_active' => true,
    ]);
    $subscription = Subscription::on('pgsql_owner')->create([
        'tenant_id' => $tenant->id,
        'package_id' => $Package->id,
        'status' => 'active',
        'started_at' => now(),
    ]);
    $user = User::factory()->make(['tenant_id' => $tenant->id]);
    $user->setConnection('pgsql_owner');
    $user->save();

    $challenge = CtfChallenge::on('pgsql_owner')->create([
        'title' => 'Email Misterius',
        'category' => 'phishing',
        'difficulty' => 'beginner',
        'is_active' => true,
        'status' => 'published',
        'awareness_score_weight' => 100,
        'awareness_score_enabled' => true,
    ]);
    $versionId = DB::connection('pgsql_owner')->table('ctf_challenge_versions')->insertGetId([
        'challenge_id' => $challenge->id,
        'version_number' => 1,
        'state' => 'published',
        'title' => $challenge->title,
        'description' => $challenge->description,
        'category' => $challenge->category,
        'difficulty' => $challenge->difficulty,
        'points' => $points,
        'hint' => $challenge->hint,
        'provenance' => $provenance,
        'published_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $candidate = 'FLAG{jangan_klik_link}';
    $verifier = $algorithm === 'hmac-sha256'
        ? hash_hmac('sha256', CtfFlagNormalizer::canonical($candidate), (string) config('ctf.verification.keys.1'), true)
        : Hash::make(CtfFlagNormalizer::legacy($candidate));
    $normalization = $algorithm === 'hmac-sha256' ? CtfFlagNormalizer::CANONICAL_VERSION : CtfFlagNormalizer::LEGACY_VERSION;
    $keyVersion = $algorithm === 'hmac-sha256' ? 1 : null;
    $requiresRekey = $algorithm !== 'hmac-sha256';
    DB::connection('pgsql_owner')->statement(<<<'SQL'
        INSERT INTO ctf_challenge_version_verifiers
            (challenge_version_id, verifier_algorithm, normalization_version, verification_key_version, verifier, requires_rekey, created_at, updated_at)
        VALUES (?, ?, ?, ?, decode(?, 'hex'), ?, now(), now())
        SQL, [$versionId, $algorithm, $normalization, $keyVersion, bin2hex($verifier), $requiresRekey]);
    DB::connection('pgsql_owner')->table('ctf_challenges')->where('id', $challenge->id)->update([
        'current_published_version_id' => $versionId,
    ]);
    $challenge->refresh();

    $GLOBALS['ctf_committed_fixtures'][] = [$tenant, $user, $challenge, $Package, $subscription];

    return [$user, $challenge, $versionId, $candidate];
}

/** @return array<int, array<string, int|string|null>> */
function runConcurrentCtfGrades(User $user, CtfChallenge $challenge, array $candidates): array
{
    $owner = DB::connection('pgsql_owner');
    $lockKey = random_int(100000, 2000000000);
    $suffix = bin2hex(random_bytes(4));
    $owner->unprepared(<<<SQL
        CREATE OR REPLACE FUNCTION public.ctf_test_overlap_gate()
        RETURNS trigger LANGUAGE plpgsql AS \$function\$
        BEGIN
            IF current_setting('application_name', true) LIKE 'ctf-concurrency-{$suffix}-%' THEN
                PERFORM pg_advisory_xact_lock({$lockKey});
            END IF;
            RETURN NEW;
        END;
        \$function\$;
        DROP TRIGGER IF EXISTS ctf_test_overlap_gate ON ctf_attempts;
        CREATE TRIGGER ctf_test_overlap_gate BEFORE INSERT ON ctf_attempts
        FOR EACH ROW EXECUTE FUNCTION public.ctf_test_overlap_gate();
        SQL);
    $owner->select('SELECT pg_advisory_lock(?)', [$lockKey]);

    $environment = [
        'APP_ENV' => 'testing',
        'DB_DATABASE' => config('database.connections.pgsql.database'),
        'DB_OWNER_DATABASE' => config('database.connections.pgsql_owner.database'),
        'DB_USERNAME' => config('database.connections.pgsql.username'),
        'DB_PASSWORD' => config('database.connections.pgsql.password'),
        'DB_APP_USERNAME' => env('DB_APP_USERNAME'),
        'DB_APP_PASSWORD' => env('DB_APP_PASSWORD'),
        'DB_OWNER_USERNAME' => config('database.connections.pgsql_owner.username'),
        'DB_OWNER_PASSWORD' => config('database.connections.pgsql_owner.password'),
        'DB_CTF_GRADER_USERNAME' => config('database.connections.pgsql_ctf_grader.username'),
        'DB_CTF_GRADER_PASSWORD' => config('database.connections.pgsql_ctf_grader.password'),
        'CTF_FLAG_VERIFICATION_KEY_V1' => config('ctf.verification.keys.1'),
    ];
    $processes = [];

    try {
        foreach ($candidates as $index => $candidate) {
            $process = new Process([PHP_BINARY, base_path('tests/Support/ctf-grading-worker.php')], base_path(), $environment);
            $process->setInput(json_encode([
                'tenant_id' => $user->tenant_id,
                'user_id' => $user->id,
                'challenge_id' => $challenge->id,
                'candidate' => $candidate,
                'application_name' => "ctf-concurrency-{$suffix}-{$index}",
            ], JSON_THROW_ON_ERROR));
            $process->setTimeout(20);
            $process->start();
            $processes[] = $process;
        }

        $deadline = microtime(true) + 10;
        do {
            $waiting = (int) $owner->table('pg_locks')
                ->where('locktype', 'advisory')
                ->where('granted', false)
                ->where('objid', $lockKey)
                ->count();
            $allWorkerWaits = (int) $owner->table('pg_locks as lock')
                ->join('pg_stat_activity as activity', 'activity.pid', '=', 'lock.pid')
                ->where('lock.locktype', 'advisory')
                ->where('lock.granted', false)
                ->where('activity.application_name', 'like', "ctf-concurrency-{$suffix}-%")
                ->count();
            // One grader reaches the Attempt gate while the other waits on the
            // shared actor+Challenge lock. Waiting for both proves both calls
            // crossed the pre-transaction replay check before releasing them.
            if ($waiting === 1 && $allWorkerWaits === count($processes)) {
                break;
            }
            usleep(50000);
        } while (microtime(true) < $deadline);

        $diagnostics = collect($processes)->map(fn (Process $process): array => [
            'running' => $process->isRunning(),
            'output' => $process->getIncrementalOutput(),
            'error' => $process->getIncrementalErrorOutput(),
        ])->all();
        expect($waiting)->toBe(1, json_encode($diagnostics, JSON_THROW_ON_ERROR));
        expect($allWorkerWaits)->toBe(count($processes), json_encode($diagnostics, JSON_THROW_ON_ERROR));
        $owner->select('SELECT pg_advisory_unlock(?)', [$lockKey]);

        return array_map(function (Process $process): array {
            $process->wait();
            expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());

            return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        }, $processes);
    } finally {
        $owner->select('SELECT pg_advisory_unlock(?)', [$lockKey]);
        foreach ($processes as $process) {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
        $owner->unprepared('DROP TRIGGER IF EXISTS ctf_test_overlap_gate ON ctf_attempts; DROP FUNCTION IF EXISTS public.ctf_test_overlap_gate();');
    }
}

test('challenge payload never contains flag', function () {
    [$user, $challenge] = makeCtfFixture();

    $this->actingAs($user)
        ->get(route('user.ctf.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('User/Ctf/Index')
            ->has('categories', 8)
            ->has('challenges', 1, fn (Assert $c) => $c
                ->where('category', 'phishing')
                ->where('category_key', 'security_investigation')
                ->where('category_label', 'Security Investigation')
                ->missing('flag')->missing('flag_hash')->missing('hint')->etc())
        );
});

test('catalog uses current Version points while solved display preserves the awarded snapshot', function () {
    [$user, $challenge, $versionId] = makeCtfFixture('hmac-sha256', 275);

    CtfSolve::on('pgsql_owner')->create([
        'user_id' => $user->id,
        'tenant_id' => $user->tenant_id,
        'challenge_id' => $challenge->id,
        'challenge_version_id' => $versionId,
        'awarded_points_snapshot' => 125,
        'grading_version' => 'ctf-hmac-sha256-v1',
        'provenance' => 'legacy_snapshot_unknown_definition',
        'solved_at' => now(),
    ]);

    $this->actingAs($user)
        ->get(route('user.ctf.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('challenges.0.id', $challenge->id)
            ->where('challenges.0.points', 275)
            ->where('challenges.0.solved', true)
            ->where('challenges.0.solved_points', 125)
        );
});

test('correct flag creates Result snapshot and audit', function () {
    [$user, $challenge] = makeCtfFixture();

    $this->actingAs($user)
        ->post(route('user.ctf.submit', $challenge), ['flag' => 'FLAG{jangan_klik_link}'])
        ->assertRedirect(route('user.ctf.show', $challenge));

    $this->assertDatabaseHas('ctf_solves', [
        'user_id' => $user->id,
        'challenge_id' => $challenge->id,
        'awarded_points_snapshot' => 100,
        'tenant_id' => $user->tenant_id,
    ]);
    $this->assertDatabaseHas('ctf_attempts', ['user_id' => $user->id, 'outcome' => 'correct']);
    $this->assertDatabaseHas('audit_logs', ['action' => 'ctf.result.created']);
});

test('flag comparison is trimmed and case-insensitive', function () {
    [$user, $challenge] = makeCtfFixture();

    $this->actingAs($user)
        ->post(route('user.ctf.submit', $challenge), ['flag' => '  flag{JANGAN_KLIK_LINK} '])
        ->assertRedirect(route('user.ctf.show', $challenge));

    $this->assertDatabaseHas('ctf_solves', ['user_id' => $user->id]);
});

test('wrong flag creates an incorrect Attempt without legacy audit noise', function () {
    [$user, $challenge] = makeCtfFixture();

    $this->actingAs($user)
        ->post(route('user.ctf.submit', $challenge), ['flag' => 'FLAG{salah}'])
        ->assertSessionHasErrors('flag');

    $this->assertDatabaseMissing('ctf_solves', ['user_id' => $user->id]);
    $this->assertDatabaseHas('ctf_attempts', ['user_id' => $user->id, 'outcome' => 'incorrect']);
    $this->assertDatabaseMissing('audit_logs', ['action' => 'ctf.failed_attempt']);
});

test('duplicate solve is prevented', function () {
    [$user, $challenge] = makeCtfFixture();

    CtfSolve::on('pgsql_owner')->create([
        'user_id' => $user->id,
        'tenant_id' => $user->tenant_id,
        'challenge_id' => $challenge->id,
        'challenge_version_id' => DB::connection('pgsql_owner')->table('ctf_challenge_versions')->where('challenge_id', $challenge->id)->value('id'),
        'awarded_points_snapshot' => 100,
        'grading_version' => 'ctf-hmac-sha256-v1',
        'solved_at' => now(),
    ]);

    $this->actingAs($user)
        ->post(route('user.ctf.submit', $challenge), ['flag' => 'FLAG{jangan_klik_link}'])
        ->assertRedirect(route('user.ctf.show', $challenge));

    $this->assertEquals(1, CtfSolve::where('user_id', $user->id)->count());
});

test('canonical HMAC grading derives score and creates immutable evidence exactly once', function () {
    [$user, $challenge, $versionId, $candidate] = makeCtfFixture('hmac-sha256', 275);

    $this->actingAs($user)
        ->post(route('user.ctf.submit', $challenge), ['flag' => "  {$candidate}  "])
        ->assertRedirect(route('user.ctf.show', $challenge));

    $this->assertDatabaseHas('ctf_attempts', [
        'tenant_id' => $user->tenant_id,
        'user_id' => $user->id,
        'challenge_version_id' => $versionId,
        'outcome' => 'correct',
    ]);
    $this->assertDatabaseHas('ctf_solves', [
        'tenant_id' => $user->tenant_id,
        'user_id' => $user->id,
        'challenge_id' => $challenge->id,
        'challenge_version_id' => $versionId,
        'awarded_points_snapshot' => 275,
        'provenance' => 'authoritative_runtime',
    ]);

    $this->actingAs($user)
        ->post(route('user.ctf.submit', $challenge), ['flag' => $candidate])
        ->assertRedirect(route('user.ctf.show', $challenge));

    expect(DB::connection('pgsql_owner')->table('ctf_attempts')->where('user_id', $user->id)->count())->toBe(1)
        ->and(DB::connection('pgsql_owner')->table('ctf_solves')->where('user_id', $user->id)->count())->toBe(1)
        ->and(DB::connection('pgsql_owner')->table('audit_logs')->where('tenant_id', $user->tenant_id)->where('action', 'ctf.result.created')->count())->toBe(1);
});

test('malformed and forged grading payloads create no evidence', function () {
    [$user, $challenge, $versionId] = makeCtfFixture('hmac-sha256');

    foreach ([[], ['flag' => '   '], ['flag' => str_repeat('x', 256)], ['flag' => ['not-a-string']], ['flag' => 'FLAG{wrong}', 'points' => 9999]] as $payload) {
        $this->actingAs($user)->post(route('user.ctf.submit', $challenge), $payload)->assertSessionHasErrors();
    }

    expect(DB::connection('pgsql_owner')->table('ctf_attempts')->where('challenge_version_id', $versionId)->count())->toBe(0)
        ->and(DB::connection('pgsql_owner')->table('ctf_solves')->where('challenge_id', $challenge->id)->count())->toBe(0);
});

test('rate limit is five per learner and version and creates no sixth Attempt', function () {
    [$user, $challenge, $versionId] = makeCtfFixture('hmac-sha256');

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->actingAs($user)
            ->post(route('user.ctf.submit', $challenge), ['flag' => 'FLAG{wrong-'.$attempt.'}'])
            ->assertSessionHasErrors('flag');
    }

    $this->actingAs($user)
        ->post(route('user.ctf.submit', $challenge), ['flag' => 'FLAG{sixth}'])
        ->assertStatus(429)
        ->assertSessionHasErrors('flag');

    expect(DB::connection('pgsql_owner')->table('ctf_attempts')->where('challenge_version_id', $versionId)->count())->toBe(5);
});

test('named rate-limit keys isolate tenant learner and ChallengeVersion', function () {
    $resolver = RateLimiter::limiter('ctf-submissions');
    expect($resolver)->not->toBeNull();

    $limits = [
        $resolver('tenant-a', 10, 100),
        $resolver('tenant-a', 11, 100),
        $resolver('tenant-a', 10, 101),
        $resolver('tenant-b', 10, 100),
    ];
    expect(collect($limits)->pluck('key')->unique()->count())->toBe(4);

    for ($attempt = 0; $attempt < $limits[0]->maxAttempts; $attempt++) {
        RateLimiter::hit($limits[0]->key, $limits[0]->decaySeconds);
    }

    expect(RateLimiter::tooManyAttempts($limits[0]->key, $limits[0]->maxAttempts))->toBeTrue()
        ->and(RateLimiter::tooManyAttempts($limits[1]->key, $limits[1]->maxAttempts))->toBeFalse()
        ->and(RateLimiter::tooManyAttempts($limits[2]->key, $limits[2]->maxAttempts))->toBeFalse()
        ->and(RateLimiter::tooManyAttempts($limits[3]->key, $limits[3]->maxAttempts))->toBeFalse();
});

test('non playable challenge states create no grading evidence', function (string $state) {
    [$user, $challenge, $versionId] = makeCtfFixture('hmac-sha256');
    $owner = DB::connection('pgsql_owner');

    match ($state) {
        'archived' => $owner->table('ctf_challenges')->where('id', $challenge->id)->update(['lifecycle_state' => 'archived']),
        'missing-current' => $owner->table('ctf_challenges')->where('id', $challenge->id)->update(['current_published_version_id' => null]),
        'retired' => $owner->table('ctf_challenge_versions')->where('id', $versionId)->update(['state' => 'retired']),
    };

    $this->actingAs($user)
        ->post(route('user.ctf.submit', $challenge), ['flag' => 'FLAG{jangan_klik_link}'])
        ->assertStatus(409);

    expect($owner->table('ctf_attempts')->where('challenge_version_id', $versionId)->count())->toBe(0)
        ->and($owner->table('ctf_solves')->where('challenge_id', $challenge->id)->count())->toBe(0);
})->with(['archived', 'missing-current', 'retired']);

test('verifier dispatch fails closed for unknown algorithm and missing HMAC key', function () {
    $service = app(CtfVerifierService::class);

    expect(fn () => $service->verify('unknown', CtfFlagNormalizer::CANONICAL_VERSION, 1, random_bytes(32), false, 'FLAG{x}'))
        ->toThrow(CtfGradingUnavailableException::class);

    config()->set('ctf.verification.keys.99', null);
    expect(fn () => $service->verify('hmac-sha256', CtfFlagNormalizer::CANONICAL_VERSION, 99, random_bytes(32), false, 'FLAG{x}'))
        ->toThrow(CtfGradingUnavailableException::class);
});

test('current playable legacy verifier fails closed without creating evidence', function () {
    [$user, $challenge, $versionId, $candidate] = makeCtfFixture('legacy-bcrypt');

    $this->actingAs($user)
        ->post(route('user.ctf.submit', $challenge), ['flag' => $candidate])
        ->assertStatus(503)
        ->assertSessionHasErrors('flag');

    expect(DB::connection('pgsql_owner')->table('ctf_attempts')->where('challenge_version_id', $versionId)->count())->toBe(0)
        ->and(DB::connection('pgsql_owner')->table('ctf_solves')->where('challenge_id', $challenge->id)->count())->toBe(0);
});

test('two overlapping correct submissions reconcile to one Result and audit', function () {
    [$user, $challenge, $versionId, $candidate] = makeCtfFixture('hmac-sha256', 325);
    $outcomes = runConcurrentCtfGrades($user, $challenge, [$candidate, $candidate]);

    expect(collect($outcomes)->pluck('status')->sort()->values()->all())->toBe(['reconciled', 'solved'])
        ->and(DB::connection('pgsql_owner')->table('ctf_attempts')->where('challenge_version_id', $versionId)->where('outcome', 'correct')->count())->toBe(2)
        ->and(DB::connection('pgsql_owner')->table('ctf_solves')->where('challenge_id', $challenge->id)->count())->toBe(1)
        ->and(DB::connection('pgsql_owner')->table('ctf_solves')->where('challenge_id', $challenge->id)->sum('awarded_points_snapshot'))->toBe(325)
        ->and(DB::connection('pgsql_owner')->table('audit_logs')->where('tenant_id', $user->tenant_id)->where('action', 'ctf.result.created')->count())->toBe(1);
});

test('overlapping correct and incorrect submissions preserve both Attempts and one Result', function () {
    [$user, $challenge, $versionId, $candidate] = makeCtfFixture('hmac-sha256');
    $outcomes = runConcurrentCtfGrades($user, $challenge, [$candidate, 'FLAG{wrong-concurrent}']);

    expect(collect($outcomes)->pluck('status')->sort()->values()->all())->toBe(['incorrect', 'solved'])
        ->and(DB::connection('pgsql_owner')->table('ctf_attempts')->where('challenge_version_id', $versionId)->count())->toBe(2)
        ->and(DB::connection('pgsql_owner')->table('ctf_solves')->where('challenge_id', $challenge->id)->count())->toBe(1);
});
