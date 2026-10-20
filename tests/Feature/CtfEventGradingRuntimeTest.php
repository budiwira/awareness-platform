<?php

use App\Enums\CtfEventMode;
use App\Enums\CtfEventStatus;
use App\Enums\UserRole;
use App\Models\CtfEvent;
use App\Models\CtfEventChallenge;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CtfEventGradingService;
use App\Services\CtfEventRuntimeService;
use App\Support\Ctf\CtfEventGradingOutcome;
use App\Support\Ctf\CtfFlagNormalizer;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Process\Process;

$GLOBALS['ctf_event_grading_fixtures'] = [];

function ctfEventDatabaseNow(): CarbonImmutable
{
    return CarbonImmutable::parse((string) DB::connection('pgsql_owner')->scalar('SELECT CURRENT_TIMESTAMP'));
}

/** @return array<string, mixed> */
function makeCtfEventGradingFixture(
    CtfEventMode $mode = CtfEventMode::Individual,
    CtfEventStatus $status = CtfEventStatus::Active,
    ?DateTimeInterface $startsAt = null,
    ?DateTimeInterface $endsAt = null,
    bool $retirePinnedVersion = false,
): array {
    $owner = DB::connection('pgsql_owner');
    $databaseNow = ctfEventDatabaseNow();
    $startsAt ??= $status === CtfEventStatus::Scheduled
        ? $databaseNow->addHour()
        : $databaseNow->subMinute();
    $endsAt ??= $status === CtfEventStatus::Scheduled
        ? $databaseNow->addHours(2)
        : $databaseNow->addHour();
    $tenant = Tenant::factory()->make();
    $tenant->setConnection('pgsql_owner');
    $tenant->save();
    $foreignTenant = Tenant::factory()->make();
    $foreignTenant->setConnection('pgsql_owner');
    $foreignTenant->save();
    $package = Package::on('pgsql_owner')->create([
        'name' => 'Event Grading '.uniqid(),
        'slug' => 'event-grading-'.uniqid(),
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
    $admin = $makeUser($tenant, UserRole::TenantAdmin, 'event-admin');
    $learnerA = $makeUser($tenant, UserRole::User, 'event-a');
    $learnerB = $makeUser($tenant, UserRole::User, 'event-b');
    $learnerC = $makeUser($tenant, UserRole::User, 'event-c');
    $outsider = $makeUser($tenant, UserRole::User, 'event-outsider');
    $foreignLearner = $makeUser($foreignTenant, UserRole::User, 'event-foreign');
    $platformAdmin = $makeUser(null, UserRole::SuperAdmin, 'event-platform');

    $challengeId = $owner->table('ctf_challenges')->insertGetId([
        'title' => 'Current mutable identity',
        'description' => 'Identity content must not drive Event runtime.',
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
    $candidate = 'FLAG{event-pinned-'.bin2hex(random_bytes(5)).'}';
    $pinnedVersionId = $owner->table('ctf_challenge_versions')->insertGetId([
        'challenge_id' => $challengeId,
        'version_number' => 1,
        'state' => $retirePinnedVersion ? 'retired' : 'published',
        'title' => 'Pinned Event Version',
        'description' => 'Safe pinned description.',
        'category' => 'phishing',
        'difficulty' => 'advanced',
        'points' => 999,
        'hint' => 'SECRET HINT BODY',
        'provenance' => 'authored',
        'published_at' => now()->subDay(),
        'retired_at' => $retirePinnedVersion ? now()->subHour() : null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $verifier = hash_hmac('sha256', CtfFlagNormalizer::canonical($candidate), (string) config('ctf.verification.keys.1'), true);
    $owner->statement(<<<'SQL'
        INSERT INTO ctf_challenge_version_verifiers
            (challenge_version_id, verifier_algorithm, normalization_version, verification_key_version, verifier, requires_rekey, created_at, updated_at)
        VALUES (?, 'hmac-sha256', 'ascii-trim-casefold-v1', 1, decode(?, 'hex'), false, now(), now())
        SQL, [$pinnedVersionId, bin2hex($verifier)]);
    $currentVersionId = $pinnedVersionId;
    if ($retirePinnedVersion) {
        $currentVersionId = $owner->table('ctf_challenge_versions')->insertGetId([
            'challenge_id' => $challengeId,
            'version_number' => 2,
            'state' => 'published',
            'title' => 'New Standalone Version',
            'description' => 'Must not affect the Event.',
            'category' => 'malware',
            'difficulty' => 'beginner',
            'points' => 5,
            'provenance' => 'authored',
            'published_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $newVerifier = hash_hmac('sha256', CtfFlagNormalizer::canonical('FLAG{new-version}'), (string) config('ctf.verification.keys.1'), true);
        $owner->statement(<<<'SQL'
            INSERT INTO ctf_challenge_version_verifiers
                (challenge_version_id, verifier_algorithm, normalization_version, verification_key_version, verifier, requires_rekey, created_at, updated_at)
            VALUES (?, 'hmac-sha256', 'ascii-trim-casefold-v1', 1, decode(?, 'hex'), false, now(), now())
            SQL, [$currentVersionId, bin2hex($newVerifier)]);
    }
    $owner->table('ctf_challenges')->where('id', $challengeId)->update(['current_published_version_id' => $currentVersionId]);

    $eventId = $owner->table('ctf_events')->insertGetId([
        'tenant_id' => $tenant->id,
        'mode' => $mode->value,
        'title' => 'Secure Event '.uniqid(),
        'description' => 'Server-authoritative runtime.',
        'status' => CtfEventStatus::Draft->value,
        'starts_at' => $startsAt,
        'ends_at' => $endsAt,
        'created_by' => $admin->id,
        'scheduled_at' => null,
        'scheduled_by' => null,
        'activated_at' => null,
        'completed_at' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $eventChallengeId = $owner->table('ctf_event_challenges')->insertGetId([
        'tenant_id' => $tenant->id,
        'event_id' => $eventId,
        'challenge_id' => $challengeId,
        'challenge_version_id' => $pinnedVersionId,
        'points_snapshot' => 73,
        'position' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $participants = [];
    foreach ([$learnerA, $learnerB, $learnerC] as $learner) {
        $participants[$learner->id] = $owner->table('ctf_event_participants')->insertGetId([
            'tenant_id' => $tenant->id,
            'event_id' => $eventId,
            'user_id' => $learner->id,
            'added_by' => $admin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
    $teamIds = [];
    if ($mode === CtfEventMode::Team) {
        foreach (['Alpha', 'Beta'] as $name) {
            $teamIds[] = $owner->table('ctf_event_teams')->insertGetId([
                'tenant_id' => $tenant->id,
                'event_id' => $eventId,
                'name' => $name,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        foreach ([$learnerA, $learnerB] as $learner) {
            $owner->table('ctf_event_team_members')->insert([
                'tenant_id' => $tenant->id,
                'event_id' => $eventId,
                'team_id' => $teamIds[0],
                'participant_id' => $participants[$learner->id],
                'added_by' => $admin->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        $owner->table('ctf_event_team_members')->insert([
            'tenant_id' => $tenant->id,
            'event_id' => $eventId,
            'team_id' => $teamIds[1],
            'participant_id' => $participants[$learnerC->id],
            'added_by' => $admin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    if ($status !== CtfEventStatus::Draft) {
        $owner->statement('ALTER TABLE ctf_events DISABLE TRIGGER ctf_events_lifecycle_guard');
        try {
            $owner->table('ctf_events')->where('id', $eventId)->update([
                'status' => $status->value,
                'scheduled_at' => $databaseNow->subHour(),
                'scheduled_by' => $admin->id,
                'activated_at' => $status === CtfEventStatus::Active ? $databaseNow->subMinute() : null,
                'completed_at' => $status === CtfEventStatus::Completed ? $databaseNow : null,
                'cancelled_at' => $status === CtfEventStatus::Cancelled ? $databaseNow : null,
                'cancelled_by' => $status === CtfEventStatus::Cancelled ? $admin->id : null,
                'cancellation_reason' => $status === CtfEventStatus::Cancelled ? 'Cancelled for state-boundary verification.' : null,
            ]);
        } finally {
            $owner->statement('ALTER TABLE ctf_events ENABLE TRIGGER ctf_events_lifecycle_guard');
        }
    }

    $fixture = compact(
        'tenant', 'foreignTenant', 'package', 'subscriptions', 'admin', 'learnerA', 'learnerB', 'learnerC',
        'outsider', 'foreignLearner', 'platformAdmin', 'challengeId', 'pinnedVersionId', 'currentVersionId',
        'candidate', 'eventId', 'eventChallengeId', 'participants', 'teamIds',
    );
    $GLOBALS['ctf_event_grading_fixtures'][] = $fixture;

    return $fixture;
}

afterEach(function (): void {
    RateLimiter::clear('');
    $runtime = DB::connection();
    while ($runtime->transactionLevel() > 0) {
        $runtime->rollBack();
    }
    $owner = DB::connection('pgsql_owner');
    foreach (array_reverse($GLOBALS['ctf_event_grading_fixtures']) as $fixture) {
        foreach (['ctf_event_attempts', 'ctf_event_solves'] as $table) {
            $owner->statement("ALTER TABLE {$table} DISABLE TRIGGER ctf_event_".($table === 'ctf_event_attempts' ? 'attempts' : 'solves').'_immutable');
        }
        $owner->statement('ALTER TABLE ctf_event_challenges DISABLE TRIGGER ctf_event_challenges_draft_only');
        $owner->statement('ALTER TABLE ctf_events DISABLE TRIGGER ctf_events_lifecycle_guard');
        $owner->statement('ALTER TABLE ctf_challenge_versions DISABLE TRIGGER ctf_challenge_versions_immutable');
        try {
            $owner->table('audit_logs')->where('tenant_id', $fixture['tenant']->id)->delete();
            $owner->table('user_feature_access')->whereIn('user_id', [
                $fixture['learnerA']->id,
                $fixture['learnerB']->id,
                $fixture['learnerC']->id,
                $fixture['outsider']->id,
            ])->delete();
            foreach (['ctf_event_solves', 'ctf_event_attempts', 'ctf_event_team_members', 'ctf_event_teams', 'ctf_event_participants', 'ctf_event_challenges'] as $table) {
                $owner->table($table)->where('event_id', $fixture['eventId'])->delete();
            }
            $owner->table('ctf_events')->where('id', $fixture['eventId'])->delete();
            $versionIds = $owner->table('ctf_challenge_versions')->where('challenge_id', $fixture['challengeId'])->pluck('id');
            $owner->statement('ALTER TABLE ctf_challenge_version_reviews DISABLE TRIGGER ctf_version_reviews_draft_only');
            try {
                $owner->table('ctf_challenge_version_reviews')->whereIn('challenge_version_id', $versionIds)->delete();
            } finally {
                $owner->statement('ALTER TABLE ctf_challenge_version_reviews ENABLE TRIGGER ctf_version_reviews_draft_only');
            }
            $owner->table('ctf_challenge_version_verifiers')->whereIn('challenge_version_id', $versionIds)->delete();
            $owner->table('ctf_challenges')->where('id', $fixture['challengeId'])->update(['current_published_version_id' => null]);
            $owner->table('ctf_challenge_versions')->whereIn('id', $versionIds)->delete();
            $owner->table('ctf_challenges')->where('id', $fixture['challengeId'])->delete();
        } finally {
            $owner->statement('ALTER TABLE ctf_challenge_versions ENABLE TRIGGER ctf_challenge_versions_immutable');
            $owner->statement('ALTER TABLE ctf_events ENABLE TRIGGER ctf_events_lifecycle_guard');
            $owner->statement('ALTER TABLE ctf_event_challenges ENABLE TRIGGER ctf_event_challenges_draft_only');
            $owner->statement('ALTER TABLE ctf_event_solves ENABLE TRIGGER ctf_event_solves_immutable');
            $owner->statement('ALTER TABLE ctf_event_attempts ENABLE TRIGGER ctf_event_attempts_immutable');
        }
        foreach ([$fixture['admin'], $fixture['learnerA'], $fixture['learnerB'], $fixture['learnerC'], $fixture['outsider']] as $user) {
            User::on('pgsql_owner')->whereKey($user->id)->forceDelete();
        }
        User::on('pgsql_owner')->whereKey($fixture['foreignLearner']->id)->forceDelete();
        User::on('pgsql_owner')->whereKey($fixture['platformAdmin']->id)->forceDelete();
        foreach ($fixture['subscriptions'] as $subscription) {
            Subscription::on('pgsql_owner')->whereKey($subscription->id)->delete();
        }
        Tenant::on('pgsql_owner')->whereKey($fixture['tenant']->id)->delete();
        Tenant::on('pgsql_owner')->whereKey($fixture['foreignTenant']->id)->delete();
        Package::on('pgsql_owner')->whereKey($fixture['package']->id)->delete();
    }
    $GLOBALS['ctf_event_grading_fixtures'] = [];
});

function gradeCtfEvent(array $fixture, User $actor, ?string $candidate = null): CtfEventGradingOutcome
{
    $challenge = CtfEventChallenge::on('pgsql_owner')->findOrFail($fixture['eventChallengeId']);

    return app(CtfEventGradingService::class)->grade($actor, $challenge, $candidate ?? $fixture['candidate']);
}

/** @param array<string, mixed> $fixture */
function addCtfEventReview(array $fixture, int $versionId, string $marker): void
{
    $owner = DB::connection('pgsql_owner');
    $owner->statement('ALTER TABLE ctf_challenge_version_reviews DISABLE TRIGGER ctf_version_reviews_draft_only');
    try {
        $owner->table('ctf_challenge_version_reviews')->insert([
            'challenge_version_id' => $versionId,
            'solution_explanation_html' => "<p>{$marker} solution</p>",
            'security_concept_html' => "<p>{$marker} concept</p>",
            'common_mistakes_html' => "<p>{$marker} mistakes</p>",
            'remediation_html' => "<p>{$marker} remediation</p>",
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    } finally {
        $owner->statement('ALTER TABLE ctf_challenge_version_reviews ENABLE TRIGGER ctf_version_reviews_draft_only');
    }
}

/** @return array<string, string|false> */
function ctfEventWorkerEnvironment(): array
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
        'DB_CTF_GRADER_USERNAME' => config('database.connections.pgsql_ctf_grader.username'),
        'DB_CTF_GRADER_PASSWORD' => config('database.connections.pgsql_ctf_grader.password'),
        'CTF_FLAG_VERIFICATION_KEY_V1' => config('ctf.verification.keys.1'),
    ];
}

/** @param array<string, mixed> $payload */
function startCtfEventWorker(array $payload): Process
{
    $process = new Process([PHP_BINARY, base_path('tests/Support/ctf-event-grading-worker.php')], base_path(), ctfEventWorkerEnvironment());
    $process->setInput(json_encode($payload, JSON_THROW_ON_ERROR));
    $process->setTimeout(25);
    $process->start();

    return $process;
}

/** @return array<string, mixed> */
function finishCtfEventWorker(Process $process): array
{
    $process->wait();
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());

    return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
}

function waitForCtfEventWorkerLock(string $applicationName): void
{
    $connection = config('database.connections.pgsql_owner');
    $observer = new PDO(
        sprintf('pgsql:host=%s;port=%s;dbname=%s', $connection['host'], $connection['port'], $connection['database']),
        $connection['username'],
        $connection['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
    $deadline = microtime(true) + 8;
    do {
        $statement = $observer->prepare(<<<'SQL'
            SELECT count(*)
            FROM pg_stat_activity activity
            JOIN pg_locks lock ON lock.pid = activity.pid
            WHERE activity.application_name = ? AND lock.granted IS FALSE
            SQL);
        $statement->execute([$applicationName]);
        if ((int) $statement->fetchColumn() > 0) {
            return;
        }
        usleep(50000);
    } while (microtime(true) < $deadline);

    throw new RuntimeException("Worker [{$applicationName}] did not reach the expected database lock.");
}

/** @return list<array<string, mixed>> */
function runOverlappedCtfEventGrades(array $fixture, array $actors, array $candidates): array
{
    $owner = DB::connection('pgsql_owner');
    $suffix = bin2hex(random_bytes(4));
    $lockKey = random_int(100000, 2000000000);
    $owner->unprepared(<<<SQL
        CREATE OR REPLACE FUNCTION public.ctf_event_test_overlap_gate()
        RETURNS trigger LANGUAGE plpgsql AS \$function\$
        BEGIN
            IF current_setting('application_name', true) LIKE 'ctf-event-grade-{$suffix}-%' THEN
                PERFORM pg_advisory_xact_lock({$lockKey});
            END IF;
            RETURN NEW;
        END;
        \$function\$;
        DROP TRIGGER IF EXISTS ctf_event_test_overlap_gate ON ctf_event_attempts;
        CREATE TRIGGER ctf_event_test_overlap_gate BEFORE INSERT ON ctf_event_attempts
        FOR EACH ROW EXECUTE FUNCTION public.ctf_event_test_overlap_gate();
        SQL);
    $owner->select('SELECT pg_advisory_lock(?)', [$lockKey]);
    $processes = [];

    try {
        foreach ($actors as $index => $actor) {
            $applicationName = "ctf-event-grade-{$suffix}-{$index}";
            $processes[] = startCtfEventWorker([
                'operation' => 'grade',
                'actor_id' => $actor->id,
                'event_challenge_id' => $fixture['eventChallengeId'],
                'candidate' => $candidates[$index],
                'application_name' => $applicationName,
            ]);
            waitForCtfEventWorkerLock($applicationName);
        }
    } catch (Throwable $exception) {
        foreach ($processes as $process) {
            $process->stop(0);
        }
        $owner->select('SELECT pg_advisory_unlock(?)', [$lockKey]);
        $owner->unprepared('DROP TRIGGER IF EXISTS ctf_event_test_overlap_gate ON ctf_event_attempts; DROP FUNCTION IF EXISTS public.ctf_event_test_overlap_gate()');
        throw $exception;
    }
    $owner->select('SELECT pg_advisory_unlock(?)', [$lockKey]);

    try {
        return array_map(fn (Process $process): array => finishCtfEventWorker($process), $processes);
    } finally {
        $owner->unprepared('DROP TRIGGER IF EXISTS ctf_event_test_overlap_gate ON ctf_event_attempts; DROP FUNCTION IF EXISTS public.ctf_event_test_overlap_gate()');
    }
}

/** @return array{array<string, mixed>, array<string, mixed>} */
function runCtfEventLifecycleRace(array $fixture, string $operation, bool $gradingFirst, bool $waitPastEnd = false): array
{
    $owner = DB::connection('pgsql_owner');
    $suffix = bin2hex(random_bytes(4));
    $gradeName = "ctf-event-grade-{$suffix}-0";
    $lifecycleName = "ctf-event-lifecycle-{$suffix}";
    $gradePayload = [
        'operation' => 'grade',
        'actor_id' => $fixture['learnerA']->id,
        'event_challenge_id' => $fixture['eventChallengeId'],
        'candidate' => $fixture['candidate'],
        'application_name' => $gradeName,
    ];
    $lifecyclePayload = [
        'operation' => $operation,
        'actor_id' => $fixture['admin']->id,
        'event_id' => $fixture['eventId'],
        'application_name' => $lifecycleName,
    ];

    if ($gradingFirst) {
        $lockKey = random_int(100000, 2000000000);
        $owner->unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION public.ctf_event_test_overlap_gate()
            RETURNS trigger LANGUAGE plpgsql AS \$function\$
            BEGIN
                IF current_setting('application_name', true) = '{$gradeName}' THEN
                    PERFORM pg_advisory_xact_lock({$lockKey});
                END IF;
                RETURN NEW;
            END;
            \$function\$;
            DROP TRIGGER IF EXISTS ctf_event_test_overlap_gate ON ctf_event_attempts;
            CREATE TRIGGER ctf_event_test_overlap_gate BEFORE INSERT ON ctf_event_attempts
            FOR EACH ROW EXECUTE FUNCTION public.ctf_event_test_overlap_gate();
            SQL);
        $owner->select('SELECT pg_advisory_lock(?)', [$lockKey]);
        try {
            $grade = startCtfEventWorker($gradePayload);
            waitForCtfEventWorkerLock($gradeName);
            if ($waitPastEnd) {
                usleep(2500000);
            }
            $lifecycle = startCtfEventWorker($lifecyclePayload);
            waitForCtfEventWorkerLock($lifecycleName);
            $owner->select('SELECT pg_advisory_unlock(?)', [$lockKey]);

            return [finishCtfEventWorker($grade), finishCtfEventWorker($lifecycle)];
        } catch (Throwable $exception) {
            isset($grade) && $grade->isRunning() && $grade->stop(0);
            isset($lifecycle) && $lifecycle->isRunning() && $lifecycle->stop(0);
            $owner->select('SELECT pg_advisory_unlock(?)', [$lockKey]);
            throw $exception;
        } finally {
            $owner->unprepared('DROP TRIGGER IF EXISTS ctf_event_test_overlap_gate ON ctf_event_attempts; DROP FUNCTION IF EXISTS public.ctf_event_test_overlap_gate()');
        }
    }

    $owner->beginTransaction();
    try {
        $owner->table('ctf_events')->where('id', $fixture['eventId'])->lockForUpdate()->first();
        $lifecycle = startCtfEventWorker($lifecyclePayload);
        waitForCtfEventWorkerLock($lifecycleName);
        $grade = startCtfEventWorker($gradePayload);
        waitForCtfEventWorkerLock($gradeName);
        $owner->commit();
    } catch (Throwable $exception) {
        isset($grade) && $grade->isRunning() && $grade->stop(0);
        isset($lifecycle) && $lifecycle->isRunning() && $lifecycle->stop(0);
        if ($owner->transactionLevel() > 0) {
            $owner->rollBack();
        }
        throw $exception;
    }

    return [finishCtfEventWorker($grade), finishCtfEventWorker($lifecycle)];
}

test('individual grading creates only Event evidence from the pinned snapshot and replay is deterministic', function () {
    $fixture = makeCtfEventGradingFixture();
    $owner = DB::connection('pgsql_owner');
    $standaloneAttempts = $owner->table('ctf_attempts')->count();
    $standaloneSolves = $owner->table('ctf_solves')->count();

    $result = gradeCtfEvent($fixture, $fixture['learnerA']);
    $attempt = $owner->table('ctf_event_attempts')->where('id', $result->attemptId)->first();
    $solve = $owner->table('ctf_event_solves')->where('id', $result->solveId)->first();

    expect($result->status)->toBe(CtfEventGradingOutcome::SOLVED)
        ->and($attempt->outcome)->toBe('correct')
        ->and((int) $attempt->participant_id)->toBe($fixture['participants'][$fixture['learnerA']->id])
        ->and($attempt->team_id)->toBeNull()
        ->and((int) $solve->participant_id)->toBe($fixture['participants'][$fixture['learnerA']->id])
        ->and($solve->team_id)->toBeNull()
        ->and((int) $solve->awarded_points_snapshot)->toBe(73)
        ->and((int) $solve->winning_attempt_id)->toBe($result->attemptId)
        ->and($owner->table('ctf_attempts')->count())->toBe($standaloneAttempts)
        ->and($owner->table('ctf_solves')->count())->toBe($standaloneSolves);

    $replay = gradeCtfEvent($fixture, $fixture['learnerA']);
    expect($replay->status)->toBe(CtfEventGradingOutcome::ALREADY_SOLVED)
        ->and($replay->solveId)->toBe($result->solveId)
        ->and($owner->table('ctf_event_attempts')->where('event_id', $fixture['eventId'])->count())->toBe(1);
});

test('incorrect submission is append only without Solve or noisy audit and candidate never persists', function () {
    $fixture = makeCtfEventGradingFixture();
    $candidate = 'FLAG{candidate-must-never-persist-'.bin2hex(random_bytes(4)).'}';
    $result = gradeCtfEvent($fixture, $fixture['learnerA'], $candidate);
    $owner = DB::connection('pgsql_owner');

    expect($result->status)->toBe(CtfEventGradingOutcome::INCORRECT)
        ->and($owner->table('ctf_event_attempts')->where('event_id', $fixture['eventId'])->count())->toBe(1)
        ->and($owner->table('ctf_event_solves')->where('event_id', $fixture['eventId'])->count())->toBe(0)
        ->and($owner->table('audit_logs')->where('tenant_id', $fixture['tenant']->id)->where('action', 'ctf.event.solve.created')->count())->toBe(0);

    $stored = json_encode([
        $owner->table('ctf_event_attempts')->where('event_id', $fixture['eventId'])->get(),
        $owner->table('ctf_event_solves')->where('event_id', $fixture['eventId'])->get(),
        $owner->table('audit_logs')->where('tenant_id', $fixture['tenant']->id)->get(),
    ], JSON_THROW_ON_ERROR);
    expect($stored)->not->toContain($candidate, CtfFlagNormalizer::canonical($candidate), 'candidate-must-never-persist');
});

test('retired pinned Version remains gradeable after newer standalone publication', function () {
    $fixture = makeCtfEventGradingFixture(retirePinnedVersion: true);
    $result = gradeCtfEvent($fixture, $fixture['learnerA']);
    $solve = DB::connection('pgsql_owner')->table('ctf_event_solves')->where('id', $result->solveId)->first();
    $attempt = DB::connection('pgsql_owner')->table('ctf_event_attempts')->where('id', $result->attemptId)->first();

    expect($result->status)->toBe(CtfEventGradingOutcome::SOLVED)
        ->and($fixture['currentVersionId'])->not->toBe($fixture['pinnedVersionId'])
        ->and((int) $attempt->event_challenge_id)->toBe($fixture['eventChallengeId'])
        ->and((int) $solve->awarded_points_snapshot)->toBe(73);
});

test('Team subject and identity are derived server side and shared Solve retains winning actor', function () {
    $fixture = makeCtfEventGradingFixture(CtfEventMode::Team);
    $winner = gradeCtfEvent($fixture, $fixture['learnerA']);
    $teammate = gradeCtfEvent($fixture, $fixture['learnerB']);
    $solve = DB::connection('pgsql_owner')->table('ctf_event_solves')->where('id', $winner->solveId)->first();
    $attempt = DB::connection('pgsql_owner')->table('ctf_event_attempts')->where('id', $winner->attemptId)->first();

    expect($winner->status)->toBe(CtfEventGradingOutcome::SOLVED)
        ->and($teammate->status)->toBe(CtfEventGradingOutcome::ALREADY_SOLVED)
        ->and((int) $attempt->team_id)->toBe($fixture['teamIds'][0])
        ->and((int) $solve->team_id)->toBe($fixture['teamIds'][0])
        ->and($solve->participant_id)->toBeNull()
        ->and((int) $solve->solved_by_user_id)->toBe($fixture['learnerA']->id)
        ->and(DB::connection('pgsql_owner')->table('ctf_event_attempts')->where('event_id', $fixture['eventId'])->count())->toBe(1);
});

test('current learner eligibility and explicit participation are enforced and restoration resumes history', function () {
    $fixture = makeCtfEventGradingFixture();
    $owner = DB::connection('pgsql_owner');

    expect(gradeCtfEvent($fixture, $fixture['outsider'])->status)->toBe(CtfEventGradingOutcome::ACCESS_DENIED)
        ->and(gradeCtfEvent($fixture, $fixture['foreignLearner'])->status)->toBe(CtfEventGradingOutcome::ACCESS_DENIED)
        ->and(gradeCtfEvent($fixture, $fixture['admin'])->status)->toBe(CtfEventGradingOutcome::ACCESS_DENIED)
        ->and(gradeCtfEvent($fixture, $fixture['platformAdmin'])->status)->toBe(CtfEventGradingOutcome::ACCESS_DENIED);

    $owner->table('users')->where('id', $fixture['learnerA']->id)->update(['is_active' => false]);
    expect(gradeCtfEvent($fixture, $fixture['learnerA'])->status)->toBe(CtfEventGradingOutcome::ACCESS_DENIED);
    $owner->table('users')->where('id', $fixture['learnerA']->id)->update(['is_active' => true]);
    $owner->table('users')->where('id', $fixture['learnerA']->id)->update(['deleted_at' => ctfEventDatabaseNow()]);
    expect(gradeCtfEvent($fixture, $fixture['learnerA'])->status)->toBe(CtfEventGradingOutcome::ACCESS_DENIED);
    $owner->table('users')->where('id', $fixture['learnerA']->id)->update(['deleted_at' => null]);
    $owner->table('user_feature_access')->insert([
        'tenant_id' => $fixture['tenant']->id,
        'user_id' => $fixture['learnerA']->id,
        'feature_key' => 'ctf',
        'is_allowed' => false,
        'granted_by' => $fixture['admin']->id,
        'granted_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    expect(gradeCtfEvent($fixture, $fixture['learnerA'])->status)->toBe(CtfEventGradingOutcome::ACCESS_DENIED);
    $owner->table('user_feature_access')->where('user_id', $fixture['learnerA']->id)->where('feature_key', 'ctf')->delete();
    $owner->table('subscriptions')->where('id', $fixture['subscriptions'][0]->id)->update(['ends_at' => ctfEventDatabaseNow()->subSecond()]);
    expect(gradeCtfEvent($fixture, $fixture['learnerA'])->status)->toBe(CtfEventGradingOutcome::ACCESS_DENIED);
    $owner->table('subscriptions')->where('id', $fixture['subscriptions'][0]->id)->update(['ends_at' => ctfEventDatabaseNow()->addHour()]);

    expect(gradeCtfEvent($fixture, $fixture['learnerA'])->status)->toBe(CtfEventGradingOutcome::SOLVED)
        ->and($owner->table('ctf_event_participants')->where('event_id', $fixture['eventId'])->count())->toBe(3);
});

test('server time denies early play activates scheduled Event and completes expired Event', function () {
    $databaseNow = ctfEventDatabaseNow();
    $early = makeCtfEventGradingFixture(
        status: CtfEventStatus::Scheduled,
        startsAt: $databaseNow->addHour(),
        endsAt: $databaseNow->addHours(2),
    );
    expect(gradeCtfEvent($early, $early['learnerA'])->status)->toBe(CtfEventGradingOutcome::UNAVAILABLE)
        ->and(DB::connection('pgsql_owner')->table('ctf_events')->where('id', $early['eventId'])->value('status'))->toBe('scheduled');

    $started = makeCtfEventGradingFixture(
        status: CtfEventStatus::Scheduled,
        startsAt: $databaseNow->subMinute(),
        endsAt: $databaseNow->addHour(),
    );
    expect(gradeCtfEvent($started, $started['learnerA'])->status)->toBe(CtfEventGradingOutcome::SOLVED)
        ->and(DB::connection('pgsql_owner')->table('ctf_events')->where('id', $started['eventId'])->value('status'))->toBe('active');

    $expired = makeCtfEventGradingFixture(
        status: CtfEventStatus::Scheduled,
        startsAt: $databaseNow->subHours(2),
        endsAt: $databaseNow->subHour(),
    );
    expect(gradeCtfEvent($expired, $expired['learnerA'])->status)->toBe(CtfEventGradingOutcome::UNAVAILABLE)
        ->and(DB::connection('pgsql_owner')->table('ctf_events')->where('id', $expired['eventId'])->value('status'))->toBe('completed')
        ->and(DB::connection('pgsql_owner')->table('ctf_event_attempts')->where('event_id', $expired['eventId'])->count())->toBe(0);
});

test('actor and aggregate Team rate limits reject without EventAttempt and isolate Challenge keys', function () {
    config()->set('ctf.event_actor_submissions_per_minute', 2);
    config()->set('ctf.event_team_submissions_per_minute', 3);
    $individual = makeCtfEventGradingFixture();
    expect(gradeCtfEvent($individual, $individual['learnerA'], 'wrong-1')->status)->toBe(CtfEventGradingOutcome::INCORRECT)
        ->and(gradeCtfEvent($individual, $individual['learnerA'], 'wrong-2')->status)->toBe(CtfEventGradingOutcome::INCORRECT)
        ->and(gradeCtfEvent($individual, $individual['learnerA'], 'wrong-3')->status)->toBe(CtfEventGradingOutcome::RATE_LIMITED)
        ->and(DB::connection('pgsql_owner')->table('ctf_event_attempts')->where('event_id', $individual['eventId'])->count())->toBe(2);

    config()->set('ctf.event_actor_submissions_per_minute', 10);
    config()->set('ctf.event_team_submissions_per_minute', 2);
    $team = makeCtfEventGradingFixture(CtfEventMode::Team);
    expect(gradeCtfEvent($team, $team['learnerA'], 'wrong-a')->status)->toBe(CtfEventGradingOutcome::INCORRECT)
        ->and(gradeCtfEvent($team, $team['learnerB'], 'wrong-b')->status)->toBe(CtfEventGradingOutcome::INCORRECT)
        ->and(gradeCtfEvent($team, $team['learnerA'], 'wrong-c')->status)->toBe(CtfEventGradingOutcome::RATE_LIMITED)
        ->and(DB::connection('pgsql_owner')->table('ctf_event_attempts')->where('event_id', $team['eventId'])->count())->toBe(2);

    $actorResolver = RateLimiter::limiter('ctf-event-actor-submissions');
    $teamResolver = RateLimiter::limiter('ctf-event-team-submissions');
    $actorKey = $actorResolver($team['tenant']->id, $team['eventId'], $team['learnerA']->id, $team['eventChallengeId'])->key;
    $otherChallengeKey = $actorResolver($team['tenant']->id, $team['eventId'], $team['learnerA']->id, $team['eventChallengeId'] + 1)->key;
    $teamKey = $teamResolver($team['tenant']->id, $team['eventId'], $team['teamIds'][0], $team['eventChallengeId'])->key;
    expect($actorKey)->not->toBe($otherChallengeKey)
        ->and($actorKey.$teamKey)->not->toContain('wrong-a', 'FLAG{', 'verifier')
        ->and((new ReflectionMethod(CtfEventGradingService::class, 'grade'))->getNumberOfParameters())->toBe(3);
});

test('learner runtime returns only explicit non-Draft Events and exact pinned safe content', function () {
    $fixture = makeCtfEventGradingFixture(retirePinnedVersion: true);
    $draft = makeCtfEventGradingFixture(status: CtfEventStatus::Draft);
    $runtime = app(CtfEventRuntimeService::class);
    $events = $runtime->events($fixture['learnerA']);
    $detail = $runtime->event($fixture['learnerA'], CtfEvent::on('pgsql_owner')->findOrFail($fixture['eventId']));
    $serialized = json_encode([$events, $detail], JSON_THROW_ON_ERROR);

    expect(collect($events)->pluck('id')->all())->toContain($fixture['eventId'])
        ->not->toContain($draft['eventId'])
        ->and($detail['challenges'][0]['title'])->toBe('Pinned Event Version')
        ->and($detail['challenges'][0]['category'])->toBe('phishing')
        ->and($detail['challenges'][0]['difficulty'])->toBe('advanced')
        ->and($detail['challenges'][0]['points_snapshot'])->toBe(73)
        ->and($serialized)->not->toContain('SECRET HINT BODY', 'verifier', 'raw_flag', 'current_published_version_id', 'review', 'solution');

    expect(fn () => $runtime->event($fixture['outsider'], CtfEvent::on('pgsql_owner')->findOrFail($fixture['eventId'])))
        ->toThrow(NotFoundHttpException::class);
    expect($runtime->events($fixture['foreignLearner']))->toBe([]);
    expect(fn () => $runtime->event($fixture['foreignLearner'], CtfEvent::on('pgsql_owner')->findOrFail($fixture['eventId'])))
        ->toThrow(NotFoundHttpException::class);

    $teamFixture = makeCtfEventGradingFixture(CtfEventMode::Team);
    $teamDetail = $runtime->event($teamFixture['learnerA'], CtfEvent::on('pgsql_owner')->findOrFail($teamFixture['eventId']));
    expect($teamDetail['team'])->toBe(['id' => $teamFixture['teamIds'][0], 'name' => 'Alpha']);
});

test('completed Event review returns only the exact retired pinned Version learner-safe fields', function () {
    $fixture = makeCtfEventGradingFixture(status: CtfEventStatus::Completed, retirePinnedVersion: true);
    addCtfEventReview($fixture, $fixture['pinnedVersionId'], 'PINNED-V1');
    addCtfEventReview($fixture, $fixture['currentVersionId'], 'CURRENT-V2');

    $review = app(CtfEventRuntimeService::class)->completedReview(
        $fixture['learnerA'],
        CtfEvent::on('pgsql_owner')->findOrFail($fixture['eventId']),
        CtfEventChallenge::on('pgsql_owner')->findOrFail($fixture['eventChallengeId']),
    );
    $serialized = json_encode($review, JSON_THROW_ON_ERROR);

    expect(array_keys($review))->toEqualCanonicalizing([
        'status', 'review_available', 'solution_explanation_html', 'security_concept_html',
        'common_mistakes_html', 'remediation_html',
    ])->and($review['status'])->toBe('available')
        ->and($review['review_available'])->toBeTrue()
        ->and($review['solution_explanation_html'])->toBe('<p>PINNED-V1 solution</p>')
        ->and($review['security_concept_html'])->toBe('<p>PINNED-V1 concept</p>')
        ->and($review['common_mistakes_html'])->toBe('<p>PINNED-V1 mistakes</p>')
        ->and($review['remediation_html'])->toBe('<p>PINNED-V1 remediation</p>')
        ->and($serialized)->not->toContain(
            'CURRENT-V2', 'FLAG{', 'verifier', 'digest', 'key_version', 'candidate',
            'challenge_version_id', 'author', 'SECRET HINT BODY',
        );
});

test('completed Event review denies every non-completed Event state', function (CtfEventStatus $status) {
    $fixture = makeCtfEventGradingFixture(status: $status);
    addCtfEventReview($fixture, $fixture['pinnedVersionId'], 'STATE');

    expect(fn () => app(CtfEventRuntimeService::class)->completedReview(
        $fixture['learnerA'],
        CtfEvent::on('pgsql_owner')->findOrFail($fixture['eventId']),
        CtfEventChallenge::on('pgsql_owner')->findOrFail($fixture['eventChallengeId']),
    ))->toThrow(NotFoundHttpException::class);
})->with([
    'draft' => CtfEventStatus::Draft,
    'scheduled' => CtfEventStatus::Scheduled,
    'active' => CtfEventStatus::Active,
    'cancelled' => CtfEventStatus::Cancelled,
]);

test('completed Event review revalidates participant tenant actor and current entitlement', function () {
    $fixture = makeCtfEventGradingFixture(status: CtfEventStatus::Completed);
    addCtfEventReview($fixture, $fixture['pinnedVersionId'], 'AUTHORIZED');
    $runtime = app(CtfEventRuntimeService::class);
    $event = CtfEvent::on('pgsql_owner')->findOrFail($fixture['eventId']);
    $challenge = CtfEventChallenge::on('pgsql_owner')->findOrFail($fixture['eventChallengeId']);
    $denied = fn (User $actor) => $runtime->completedReview($actor, $event, $challenge);

    expect(fn () => $denied($fixture['outsider']))->toThrow(NotFoundHttpException::class);
    expect(fn () => $denied($fixture['foreignLearner']))->toThrow(NotFoundHttpException::class);
    expect(fn () => $denied($fixture['admin']))->toThrow(NotFoundHttpException::class);
    expect(fn () => $denied($fixture['platformAdmin']))->toThrow(NotFoundHttpException::class);

    $owner = DB::connection('pgsql_owner');
    $owner->table('users')->where('id', $fixture['learnerA']->id)->update(['is_active' => false]);
    expect(fn () => $denied($fixture['learnerA']))->toThrow(NotFoundHttpException::class);
    $owner->table('users')->where('id', $fixture['learnerA']->id)->update(['is_active' => true]);

    $owner->table('user_feature_access')->insert([
        'tenant_id' => $fixture['tenant']->id,
        'user_id' => $fixture['learnerA']->id,
        'feature_key' => 'ctf',
        'is_allowed' => false,
        'granted_by' => $fixture['admin']->id,
        'granted_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    expect(fn () => $denied($fixture['learnerA']))->toThrow(NotFoundHttpException::class);
    $owner->table('user_feature_access')->where('user_id', $fixture['learnerA']->id)->where('feature_key', 'ctf')->delete();
    expect($denied($fixture['learnerA'])['status'])->toBe('available');
});

test('completed Event review denies a foreign EventChallenge and preserves the privilege boundary', function () {
    $fixtureA = makeCtfEventGradingFixture(status: CtfEventStatus::Completed);
    $fixtureB = makeCtfEventGradingFixture(status: CtfEventStatus::Completed);
    addCtfEventReview($fixtureA, $fixtureA['pinnedVersionId'], 'EVENT-A');
    addCtfEventReview($fixtureB, $fixtureB['pinnedVersionId'], 'EVENT-B');
    $runtime = app(CtfEventRuntimeService::class);

    expect(fn () => $runtime->completedReview(
        $fixtureA['learnerA'],
        CtfEvent::on('pgsql_owner')->findOrFail($fixtureA['eventId']),
        CtfEventChallenge::on('pgsql_owner')->findOrFail($fixtureB['eventChallengeId']),
    ))->toThrow(NotFoundHttpException::class);

    $owner = DB::connection('pgsql_owner');
    expect((bool) $owner->scalar("SELECT has_function_privilege('awareness_app', 'public.ctf_event_completed_review(bigint,bigint)', 'EXECUTE')"))->toBeTrue()
        ->and((bool) $owner->scalar("SELECT has_table_privilege('awareness_app', 'ctf_challenge_version_reviews', 'SELECT')"))->toBeFalse()
        ->and((bool) $owner->scalar("SELECT has_function_privilege('awareness_ctf_grader', 'public.ctf_event_completed_review(bigint,bigint)', 'EXECUTE')"))->toBeFalse()
        ->and((bool) $owner->scalar("SELECT has_function_privilege('awareness_ctf_authoring', 'public.ctf_event_completed_review(bigint,bigint)', 'EXECUTE')"))->toBeFalse()
        ->and((bool) $owner->scalar(<<<'SQL'
            SELECT NOT EXISTS (
                SELECT 1
                FROM pg_catalog.pg_proc procedure,
                     LATERAL pg_catalog.aclexplode(COALESCE(procedure.proacl, pg_catalog.acldefault('f', procedure.proowner))) acl
                WHERE procedure.oid = 'public.ctf_event_completed_review(bigint,bigint)'::regprocedure
                  AND acl.grantee = 0
                  AND acl.privilege_type = 'EXECUTE'
            )
            SQL))->toBeTrue();

    $connection = config('database.connections.pgsql');
    $appPdo = new PDO(
        sprintf('pgsql:host=%s;port=%s;dbname=%s', $connection['host'], $connection['port'], $connection['database']),
        env('DB_APP_USERNAME'),
        env('DB_APP_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
    $directSelectDenied = false;
    $appPdo->beginTransaction();
    $context = $appPdo->prepare("SELECT set_config('app.tenant_id', ?, true), set_config('app.user_id', ?, true), set_config('app.role', 'user', true)");
    $context->execute([(string) $fixtureA['tenant']->id, (string) $fixtureA['learnerA']->id]);
    $function = $appPdo->prepare('SELECT public.ctf_event_completed_review(?::bigint, ?::bigint)');
    $function->execute([$fixtureA['eventId'], $fixtureA['eventChallengeId']]);
    $functionPayload = json_decode((string) $function->fetchColumn(), true, flags: JSON_THROW_ON_ERROR);
    expect($functionPayload['status'])->toBe('available');

    try {
        $appPdo->query('SELECT count(*) FROM public.ctf_challenge_version_reviews');
    } catch (PDOException) {
        $directSelectDenied = true;
    } finally {
        $appPdo->rollBack();
    }
    expect($directSelectDenied)->toBeTrue();
});

test('learner Event HTTP list exposes only rostered non-Draft Events and denies revoked access', function () {
    $fixture = makeCtfEventGradingFixture(status: CtfEventStatus::Scheduled);
    $draft = makeCtfEventGradingFixture(status: CtfEventStatus::Draft);

    $response = $this->actingAs($fixture['learnerA'])->get(route('user.ctf.events.index'));
    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('User/Ctf/Events/Index')
        ->has('events', 1)
        ->where('events.0.id', $fixture['eventId'])
        ->where('events.0.status', 'scheduled')
        ->where('events.0.challenge_count', 1)
        ->missing('events.0.challenge_version_id'));
    expect($response->getContent())->not->toContain(
        $fixture['candidate'], 'SECRET HINT BODY', 'verifier', 'digest', 'review',
        (string) $draft['eventId'],
    );

    $this->actingAs($fixture['outsider'])->get(route('user.ctf.events.show', $fixture['eventId']))->assertNotFound();
    $this->actingAs($fixture['foreignLearner'])->get(route('user.ctf.events.show', $fixture['eventId']))->assertNotFound();
    $this->actingAs($fixture['admin'])->get(route('user.ctf.events.index'))->assertForbidden();
    $this->actingAs($fixture['platformAdmin'])->get(route('user.ctf.events.index'))->assertForbidden();
    auth()->logout();
    $this->get(route('user.ctf.events.index'))->assertRedirect('/login');

    DB::connection('pgsql_owner')->table('user_feature_access')->insert([
        'tenant_id' => $fixture['tenant']->id,
        'user_id' => $fixture['learnerA']->id,
        'feature_key' => 'ctf',
        'is_allowed' => false,
        'granted_by' => $fixture['admin']->id,
        'granted_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $this->actingAs($fixture['learnerA'])->get(route('user.ctf.events.index'))->assertForbidden();
    $this->getJson(route('user.ctf.events.leaderboard', $fixture['eventId']))->assertNotFound();
});

test('scheduled learner Event is read only with pinned safe Challenge and zero-score leaderboard', function () {
    $fixture = makeCtfEventGradingFixture(status: CtfEventStatus::Scheduled, retirePinnedVersion: true);

    $response = $this->actingAs($fixture['learnerA'])->get(route('user.ctf.events.show', $fixture['eventId']));
    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('User/Ctf/Events/Show')
        ->where('event.status', 'scheduled')
        ->where('event.challenges.0.title', 'Pinned Event Version')
        ->where('event.challenges.0.points_snapshot', 73)
        ->where('event.challenges.0.solved', false)
        ->where('leaderboard.entries.0.total_points', 0));

    $challenge = $this->get(route('user.ctf.events.challenges.show', [$fixture['eventId'], $fixture['eventChallengeId']]));
    $challenge->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('User/Ctf/Events/Challenge')
        ->where('event.status', 'scheduled')
        ->where('challenge.title', 'Pinned Event Version')
        ->where('review', null));
    expect($challenge->getContent())->not->toContain(
        $fixture['candidate'], 'SECRET HINT BODY', 'New Standalone Version', 'review_available', 'verifier',
    );
    $this->post(route('user.ctf.events.challenges.submit', [$fixture['eventId'], $fixture['eventChallengeId']]), ['flag' => 'wrong'])
        ->assertNotFound();
});

test('active individual Event HTTP submission is server authoritative secret safe and rate limited', function () {
    $fixture = makeCtfEventGradingFixture();
    $route = route('user.ctf.events.challenges.submit', [$fixture['eventId'], $fixture['eventChallengeId']]);
    $candidate = 'FLAG{browser-secret-'.bin2hex(random_bytes(4)).'}';

    $wrong = $this->actingAs($fixture['learnerA'])->from(route('user.ctf.events.challenges.show', [$fixture['eventId'], $fixture['eventChallengeId']]))
        ->post($route, ['flag' => $candidate, 'team_id' => 999]);
    $wrong->assertSessionHasErrors('team_id');
    expect(serialize(session()->all()))->not->toContain($candidate);
    expect(DB::connection('pgsql_owner')->table('ctf_event_attempts')->where('event_id', $fixture['eventId'])->count())->toBe(0);

    $wrong = $this->post($route, ['flag' => 'definitely-wrong']);
    $wrong->assertSessionHasErrors(['flag' => 'Flag belum tepat.']);
    expect(DB::connection('pgsql_owner')->table('ctf_event_attempts')->where('event_id', $fixture['eventId'])->count())->toBe(1)
        ->and(DB::connection('pgsql_owner')->table('ctf_solves')->where('user_id', $fixture['learnerA']->id)->count())->toBe(0);

    $correct = $this->post($route, ['flag' => $fixture['candidate']]);
    $correct->assertRedirect(route('user.ctf.events.challenges.show', [$fixture['eventId'], $fixture['eventChallengeId']]))
        ->assertSessionHas('success', 'Challenge berhasil diselesaikan.');
    expect(DB::connection('pgsql_owner')->table('ctf_event_solves')->where('event_id', $fixture['eventId'])->count())->toBe(1)
        ->and(DB::connection('pgsql_owner')->table('ctf_solves')->where('user_id', $fixture['learnerA']->id)->count())->toBe(0);

    $this->post($route, ['flag' => $fixture['candidate']])
        ->assertSessionHas('success', 'Challenge ini sudah diselesaikan.');

    $limited = makeCtfEventGradingFixture();
    config()->set('ctf.event_actor_submissions_per_minute', 1);
    $limitedRoute = route('user.ctf.events.challenges.submit', [$limited['eventId'], $limited['eventChallengeId']]);
    $this->actingAs($limited['learnerA'])->post($limitedRoute, ['flag' => 'wrong-one'])->assertSessionHasErrors('flag');
    $this->post($limitedRoute, ['flag' => 'wrong-two'])
        ->assertStatus(429)
        ->assertSessionHasErrors(['flag' => 'Terlalu banyak percobaan. Coba lagi beberapa saat.']);
    expect(DB::connection('pgsql_owner')->table('ctf_event_attempts')->where('event_id', $limited['eventId'])->count())->toBe(1);
});

test('Team Event solve is shared server derived and reflected in Team leaderboard', function () {
    $fixture = makeCtfEventGradingFixture(CtfEventMode::Team);
    $submitRoute = route('user.ctf.events.challenges.submit', [$fixture['eventId'], $fixture['eventChallengeId']]);

    $this->actingAs($fixture['learnerA'])->post($submitRoute, ['flag' => $fixture['candidate']])
        ->assertSessionHas('success', 'Challenge berhasil diselesaikan untuk Team Anda.');
    expect(DB::connection('pgsql_owner')->table('ctf_event_solves')->where('event_id', $fixture['eventId'])->count())->toBe(1);

    $this->actingAs($fixture['learnerB'])
        ->get(route('user.ctf.events.challenges.show', [$fixture['eventId'], $fixture['eventChallengeId']]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('challenge.solved', true));
    $this->get(route('user.ctf.events.show', $fixture['eventId']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('event.team.name', 'Alpha')
            ->where('leaderboard.mode', 'team')
            ->where('leaderboard.entries.0.team_name', 'Alpha')
            ->where('leaderboard.entries.0.total_points', 73));
});

test('completed review remains exact-version while cancelled and crafted Event relations stay hidden', function () {
    $completed = makeCtfEventGradingFixture(status: CtfEventStatus::Completed, retirePinnedVersion: true);
    addCtfEventReview($completed, $completed['pinnedVersionId'], 'EVENT-V1');
    addCtfEventReview($completed, $completed['currentVersionId'], 'STANDALONE-V2');

    $review = $this->actingAs($completed['learnerA'])->get(route('user.ctf.events.challenges.show', [$completed['eventId'], $completed['eventChallengeId']]));
    $review->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('User/Ctf/Events/Challenge')
        ->where('event.status', 'completed')
        ->where('review.review_available', true)
        ->where('review.solution_explanation_html', '<p>EVENT-V1 solution</p>'));
    expect($review->getContent())->not->toContain('STANDALONE-V2', $completed['candidate'], 'verifier', 'digest');
    $this->post(route('user.ctf.events.challenges.submit', [$completed['eventId'], $completed['eventChallengeId']]), ['flag' => 'wrong'])
        ->assertNotFound();

    $cancelled = makeCtfEventGradingFixture(status: CtfEventStatus::Cancelled);
    addCtfEventReview($cancelled, $cancelled['pinnedVersionId'], 'CANCELLED-SECRET');
    $cancelledPage = $this->actingAs($cancelled['learnerA'])->get(route('user.ctf.events.challenges.show', [$cancelled['eventId'], $cancelled['eventChallengeId']]));
    $cancelledPage->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('event.status', 'cancelled')
        ->where('review', null));
    expect($cancelledPage->getContent())->not->toContain('CANCELLED-SECRET', 'review_available');

    $other = makeCtfEventGradingFixture();
    $this->actingAs($completed['learnerA'])
        ->get(route('user.ctf.events.challenges.show', [$completed['eventId'], $other['eventChallengeId']]))
        ->assertNotFound();
    $this->get(route('user.ctf.events.show', $other['eventId']))->assertNotFound();
    $this->getJson(route('user.ctf.events.leaderboard', $other['eventId']))->assertNotFound();
});

test('Event evidence is database immutable and successful audit is minimal', function () {
    $fixture = makeCtfEventGradingFixture();
    $result = gradeCtfEvent($fixture, $fixture['learnerA']);
    $owner = DB::connection('pgsql_owner');
    $audit = $owner->table('audit_logs')->where('action', 'ctf.event.solve.created')->where('subject_id', (string) $result->solveId)->first();
    $properties = json_decode($audit->properties, true, flags: JSON_THROW_ON_ERROR);

    expect(array_keys($properties))->toEqualCanonicalizing([
        'event_id', 'event_challenge_id', 'participant_id', 'team_id', 'solved_by_user_id', 'awarded_points_snapshot',
    ])->and(json_encode($properties, JSON_THROW_ON_ERROR))->not->toContain('FLAG{', 'verifier', 'candidate');
    expect(fn () => $owner->table('ctf_event_attempts')->where('id', $result->attemptId)->update(['outcome' => 'incorrect']))
        ->toThrow(QueryException::class);
    expect(fn () => $owner->table('ctf_event_solves')->where('id', $result->solveId)->delete())
        ->toThrow(QueryException::class);
});

test('database roles expose only narrow Event functions and never broad verifier or evidence mutation', function () {
    $owner = DB::connection('pgsql_owner');
    expect((bool) $owner->scalar("SELECT has_function_privilege('awareness_ctf_grader', 'public.ctf_event_lock_submission(bigint)', 'EXECUTE')"))->toBeTrue()
        ->and((bool) $owner->scalar("SELECT has_function_privilege('awareness_ctf_grader', 'public.ctf_event_pinned_verifier(bigint)', 'EXECUTE')"))->toBeTrue()
        ->and((bool) $owner->scalar("SELECT has_function_privilege('awareness_app', 'public.ctf_event_learner_detail(bigint)', 'EXECUTE')"))->toBeTrue()
        ->and((bool) $owner->scalar("SELECT has_function_privilege('awareness_app', 'public.ctf_event_pinned_verifier(bigint)', 'EXECUTE')"))->toBeFalse()
        ->and((bool) $owner->scalar("SELECT has_table_privilege('awareness_app', 'ctf_challenge_version_verifiers', 'SELECT')"))->toBeFalse()
        ->and((bool) $owner->scalar("SELECT has_table_privilege('awareness_ctf_grader', 'ctf_event_attempts', 'INSERT')"))->toBeFalse()
        ->and((bool) $owner->scalar("SELECT has_table_privilege('awareness_ctf_grader', 'ctf_event_solves', 'INSERT')"))->toBeFalse()
        ->and((bool) $owner->scalar(<<<'SQL'
            SELECT NOT EXISTS (
                SELECT 1
                FROM pg_catalog.pg_proc procedure,
                     LATERAL pg_catalog.aclexplode(COALESCE(procedure.proacl, pg_catalog.acldefault('f', procedure.proowner))) acl
                WHERE procedure.oid = 'public.ctf_event_pinned_verifier(bigint)'::regprocedure
                  AND acl.grantee = 0
                  AND acl.privilege_type = 'EXECUTE'
            )
            SQL))->toBeTrue()
        ->and((bool) $owner->scalar("SELECT has_function_privilege('awareness_ctf_authoring', 'public.ctf_event_pinned_verifier(bigint)', 'EXECUTE')"))->toBeFalse();
});

test('individual correct submissions genuinely overlap and converge to one Solve and one winning Attempt', function () {
    $fixture = makeCtfEventGradingFixture();
    $results = runOverlappedCtfEventGrades(
        $fixture,
        [$fixture['learnerA'], $fixture['learnerA']],
        [$fixture['candidate'], $fixture['candidate']],
    );

    expect(collect($results)->pluck('status')->sort()->values()->all())->toBe(['already_solved', 'solved'])
        ->and(DB::connection('pgsql_owner')->table('ctf_event_solves')->where('event_id', $fixture['eventId'])->count())->toBe(1)
        ->and(DB::connection('pgsql_owner')->table('ctf_event_attempts')->where('event_id', $fixture['eventId'])->count())->toBe(1);
});

test('two Team members genuinely overlap and converge to one Team Solve with winning provenance', function () {
    $fixture = makeCtfEventGradingFixture(CtfEventMode::Team);
    $results = runOverlappedCtfEventGrades(
        $fixture,
        [$fixture['learnerA'], $fixture['learnerB']],
        [$fixture['candidate'], $fixture['candidate']],
    );
    $winner = collect($results)->firstWhere('status', 'solved');
    $solve = DB::connection('pgsql_owner')->table('ctf_event_solves')->where('id', $winner['solve_id'])->first();

    expect(collect($results)->pluck('status')->sort()->values()->all())->toBe(['already_solved', 'solved'])
        ->and((int) $solve->team_id)->toBe($fixture['teamIds'][0])
        ->and(in_array((int) $solve->solved_by_user_id, [$fixture['learnerA']->id, $fixture['learnerB']->id], true))->toBeTrue()
        ->and(DB::connection('pgsql_owner')->table('ctf_event_solves')->where('event_id', $fixture['eventId'])->count())->toBe(1);
});

test('correct and incorrect overlaps preserve internally consistent evidence in either order', function () {
    $incorrectFirst = makeCtfEventGradingFixture();
    $firstResults = runOverlappedCtfEventGrades(
        $incorrectFirst,
        [$incorrectFirst['learnerA'], $incorrectFirst['learnerA']],
        ['definitely-wrong', $incorrectFirst['candidate']],
    );
    expect(collect($firstResults)->pluck('status')->sort()->values()->all())->toBe(['incorrect', 'solved'])
        ->and(DB::connection('pgsql_owner')->table('ctf_event_attempts')->where('event_id', $incorrectFirst['eventId'])->count())->toBe(2)
        ->and(DB::connection('pgsql_owner')->table('ctf_event_solves')->where('event_id', $incorrectFirst['eventId'])->count())->toBe(1);

    $correctFirst = makeCtfEventGradingFixture();
    $secondResults = runOverlappedCtfEventGrades(
        $correctFirst,
        [$correctFirst['learnerA'], $correctFirst['learnerA']],
        [$correctFirst['candidate'], 'definitely-wrong'],
    );
    expect(collect($secondResults)->pluck('status')->sort()->values()->all())->toBe(['already_solved', 'solved'])
        ->and(DB::connection('pgsql_owner')->table('ctf_event_attempts')->where('event_id', $correctFirst['eventId'])->count())->toBe(1)
        ->and(DB::connection('pgsql_owner')->table('ctf_event_solves')->where('event_id', $correctFirst['eventId'])->count())->toBe(1);
});

test('submission and cancellation serialize on Event lock in both winner orders', function () {
    $submissionFirst = makeCtfEventGradingFixture();
    [$gradeWon, $cancelWaited] = runCtfEventLifecycleRace($submissionFirst, 'cancel', true);
    expect($gradeWon['status'])->toBe('solved')
        ->and($cancelWaited['status'])->toBe('cancelled')
        ->and(DB::connection('pgsql_owner')->table('ctf_event_solves')->where('event_id', $submissionFirst['eventId'])->count())->toBe(1);

    $cancelFirst = makeCtfEventGradingFixture();
    [$gradeWaited, $cancelWon] = runCtfEventLifecycleRace($cancelFirst, 'cancel', false);
    expect($cancelWon['status'])->toBe('cancelled')
        ->and($gradeWaited['status'])->toBe('unavailable')
        ->and(DB::connection('pgsql_owner')->table('ctf_event_attempts')->where('event_id', $cancelFirst['eventId'])->count())->toBe(0);
});

test('submission and end reconciliation serialize without partial grading evidence', function () {
    $databaseNow = ctfEventDatabaseNow();
    $submissionFirst = makeCtfEventGradingFixture(endsAt: $databaseNow->addSeconds(2));
    [$gradeWon, $completionWaited] = runCtfEventLifecycleRace($submissionFirst, 'complete', true, true);
    expect($gradeWon['status'])->toBe('solved')
        ->and($completionWaited['status'])->toBe('completed')
        ->and(DB::connection('pgsql_owner')->table('ctf_event_solves')->where('event_id', $submissionFirst['eventId'])->count())->toBe(1);

    $completionFirst = makeCtfEventGradingFixture(
        startsAt: $databaseNow->subHours(2),
        endsAt: $databaseNow->subSecond(),
    );
    [$gradeWaited, $completionWon] = runCtfEventLifecycleRace($completionFirst, 'complete', false);
    expect($completionWon['status'])->toBe('completed')
        ->and($gradeWaited['status'])->toBe('unavailable')
        ->and(DB::connection('pgsql_owner')->table('ctf_event_attempts')->where('event_id', $completionFirst['eventId'])->count())->toBe(0);
});
