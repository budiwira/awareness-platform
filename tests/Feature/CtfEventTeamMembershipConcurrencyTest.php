<?php

use App\Enums\UserRole;
use App\Models\CtfEvent;
use App\Models\CtfEventParticipant;
use App\Models\CtfEventTeam;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

$GLOBALS['ctf_event_race_fixtures'] = [];

/** @return array<string, mixed> */
function makeCtfEventRaceFixture(): array
{
    $owner = DB::connection('pgsql_owner');
    $tenant = Tenant::factory()->make();
    $tenant->setConnection('pgsql_owner');
    $tenant->save();
    $package = Package::on('pgsql_owner')->create([
        'name' => 'CTF Event race '.uniqid(),
        'slug' => 'ctf-event-race-'.uniqid(),
        'price_monthly' => 100,
        'max_users' => 100,
        'features' => ['ctf'],
        'includes_all_modules' => false,
        'is_active' => true,
    ]);
    $subscription = Subscription::on('pgsql_owner')->create([
        'tenant_id' => $tenant->id,
        'package_id' => $package->id,
        'status' => 'active',
        'started_at' => now()->subMinute(),
    ]);
    $makeUser = function (UserRole $role, string $label) use ($tenant): User {
        $user = User::factory()->make([
            'tenant_id' => $tenant->id,
            'role' => $role,
            'is_active' => true,
            'email' => $label.'-'.uniqid().'@example.test',
        ]);
        $user->setConnection('pgsql_owner');
        $user->save();

        return $user;
    };
    $admin = $makeUser(UserRole::TenantAdmin, 'event-race-admin');
    $learners = collect(range(1, 4))->map(fn (int $index): User => $makeUser(UserRole::User, "event-race-{$index}"));
    $challengeId = $owner->table('ctf_challenges')->insertGetId([
        'title' => 'Event race challenge', 'description' => 'Race', 'category' => 'general',
        'difficulty' => 'beginner', 'is_active' => true, 'status' => 'published', 'lifecycle_state' => 'active',
        'awareness_score_weight' => 100, 'awareness_score_enabled' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $versionId = $owner->table('ctf_challenge_versions')->insertGetId([
        'challenge_id' => $challengeId, 'version_number' => 1, 'state' => 'published', 'title' => 'Event race v1',
        'description' => 'Race', 'category' => 'general', 'difficulty' => 'beginner', 'points' => 100,
        'provenance' => 'authored', 'published_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $owner->insert("INSERT INTO ctf_challenge_version_verifiers (challenge_version_id, verifier_algorithm, normalization_version, verification_key_version, verifier, created_at, updated_at) VALUES (?, 'hmac-sha256', 'ascii-trim-casefold-v1', 1, decode(?, 'hex'), now(), now())", [$versionId, bin2hex(random_bytes(32))]);
    $owner->table('ctf_challenges')->where('id', $challengeId)->update(['current_published_version_id' => $versionId]);

    $fixture = compact('tenant', 'package', 'subscription', 'admin', 'learners', 'challengeId', 'versionId');
    $GLOBALS['ctf_event_race_fixtures'][] = $fixture;

    return $fixture;
}

/** @return array{event: CtfEvent, teams: list<CtfEventTeam>, participants: list<CtfEventParticipant>} */
function createCtfEventRaceComposition(array $fixture, string $status = 'scheduled'): array
{
    $owner = DB::connection('pgsql_owner');
    $start = now()->addMinutes(10);
    $eventId = $owner->table('ctf_events')->insertGetId([
        'tenant_id' => $fixture['tenant']->id,
        'mode' => 'team',
        'title' => 'Race Event '.uniqid(),
        'status' => 'draft',
        'starts_at' => $start->copy()->utc()->toIso8601String(),
        'ends_at' => $start->copy()->addHour()->utc()->toIso8601String(),
        'created_by' => $fixture['admin']->id,
        'scheduled_at' => null,
        'scheduled_by' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $owner->table('ctf_event_challenges')->insert([
        'tenant_id' => $fixture['tenant']->id,
        'event_id' => $eventId,
        'challenge_id' => $fixture['challengeId'],
        'challenge_version_id' => $fixture['versionId'],
        'points_snapshot' => 100,
        'position' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $teamIds = collect(['Blue', 'Red'])->map(fn (string $name): int => $owner->table('ctf_event_teams')->insertGetId([
        'tenant_id' => $fixture['tenant']->id,
        'event_id' => $eventId,
        'name' => $name,
        'created_at' => now(),
        'updated_at' => now(),
    ]));
    $participantIds = $fixture['learners']->take(3)->map(fn (User $learner): int => $owner->table('ctf_event_participants')->insertGetId([
        'tenant_id' => $fixture['tenant']->id,
        'event_id' => $eventId,
        'user_id' => $learner->id,
        'added_by' => $fixture['admin']->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]));
    foreach ($participantIds as $index => $participantId) {
        $owner->table('ctf_event_team_members')->insert([
            'tenant_id' => $fixture['tenant']->id,
            'event_id' => $eventId,
            'team_id' => $index < 2 ? $teamIds[0] : $teamIds[1],
            'participant_id' => $participantId,
            'added_by' => $fixture['admin']->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
    if ($status === 'scheduled') {
        $owner->table('ctf_events')->where('id', $eventId)->update([
            'status' => 'scheduled',
            'scheduled_at' => now()->utc()->toIso8601String(),
            'scheduled_by' => $fixture['admin']->id,
            'updated_at' => now(),
        ]);
    }

    return [
        'event' => CtfEvent::on('pgsql_owner')->findOrFail($eventId),
        'teams' => $teamIds->map(fn (int $id): CtfEventTeam => CtfEventTeam::on('pgsql_owner')->findOrFail($id))->all(),
        'participants' => $participantIds->map(fn (int $id): CtfEventParticipant => CtfEventParticipant::on('pgsql_owner')->findOrFail($id))->all(),
    ];
}

/** @return array<string, string> */
function ctfEventRaceEnvironment(): array
{
    return [
        'APP_ENV' => 'testing',
        'DB_DATABASE' => 'awareness_testing',
        'DB_OWNER_DATABASE' => 'awareness_testing',
        'DB_USERNAME' => env('DB_APP_USERNAME'),
        'DB_PASSWORD' => env('DB_APP_PASSWORD'),
    ];
}

/** @param list<array{0: string, 1?: int, 2?: int}> $operations
 * @return list<array<string, mixed>>
 */
function runOrderedCtfEventRace(array $fixture, CtfEvent $event, array $operations): array
{
    $prefix = 'ctf-event-race-'.bin2hex(random_bytes(5));
    $config = config('database.connections.pgsql_owner');
    $locker = new PDO(
        sprintf('pgsql:host=%s;port=%s;dbname=%s', $config['host'], $config['port'], $config['database']),
        $config['username'],
        $config['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
    $observerConfig = config('database.connections.pgsql');
    $observer = new PDO(
        sprintf('pgsql:host=%s;port=%s;dbname=%s', $observerConfig['host'], $observerConfig['port'], $observerConfig['database']),
        env('DB_APP_USERNAME'),
        env('DB_APP_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
    $readyPaths = collect($operations)->keys()->map(fn (int $index): string => sys_get_temp_dir()."/{$prefix}-{$index}.ready")->all();
    $processes = [];
    try {
        $locker->beginTransaction();
        $lock = $locker->prepare('SELECT id FROM ctf_events WHERE id = ? FOR UPDATE');
        $lock->execute([$event->id]);

        foreach ($operations as $index => $operation) {
            $process = new Process([
                PHP_BINARY,
                base_path('tests/Support/ctf-event-membership-worker.php'),
                $operation[0],
                (string) $fixture['tenant']->id,
                (string) $fixture['admin']->id,
                (string) $event->id,
                $readyPaths[$index],
                "{$prefix}-{$index}",
                (string) ($operation[1] ?? 0),
                (string) ($operation[2] ?? 0),
            ], base_path(), env: ctfEventRaceEnvironment(), timeout: 25);
            $process->start();
            $processes[] = $process;

            $deadline = microtime(true) + 10;
            $blocked = false;
            do {
                if (! $process->isRunning()) {
                    throw new RuntimeException('Race worker stopped before blocking: '.$process->getErrorOutput().$process->getOutput());
                }
                $query = $observer->prepare("SELECT count(*) FROM pg_stat_activity WHERE application_name = ? AND state = 'active' AND wait_event_type = 'Lock'");
                $query->execute(["{$prefix}-{$index}"]);
                if (is_file($readyPaths[$index]) && (int) $query->fetchColumn() === 1) {
                    $blocked = true;
                    break;
                }
                usleep(50000);
            } while (microtime(true) < $deadline);
            expect(is_file($readyPaths[$index]))->toBeTrue();
            expect($blocked)->toBeTrue("Worker {$index} did not block on the Event lock.");
        }

        $locker->commit();
        $results = [];
        foreach ($processes as $process) {
            $process->wait();
            expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
            $results[] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        }

        return $results;
    } finally {
        if ($locker->inTransaction()) {
            $locker->rollBack();
        }
        foreach ($processes as $process) {
            if ($process->isRunning()) {
                $process->stop(1);
            }
        }
        foreach ($readyPaths as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}

afterEach(function (): void {
    $owner = DB::connection('pgsql_owner');
    foreach (array_reverse($GLOBALS['ctf_event_race_fixtures']) as $fixture) {
        foreach (['ctf_event_challenges', 'ctf_events'] as $table) {
            $owner->statement("ALTER TABLE {$table} DISABLE TRIGGER USER");
        }
        $eventIds = $owner->table('ctf_events')->where('tenant_id', $fixture['tenant']->id)->pluck('id');
        foreach (['ctf_event_solves', 'ctf_event_attempts', 'ctf_event_team_members', 'ctf_event_teams', 'ctf_event_participants', 'ctf_event_challenges'] as $table) {
            $owner->table($table)->whereIn('event_id', $eventIds)->delete();
        }
        $owner->table('ctf_events')->whereIn('id', $eventIds)->delete();
        foreach (array_reverse(['ctf_event_challenges', 'ctf_events']) as $table) {
            $owner->statement("ALTER TABLE {$table} ENABLE TRIGGER USER");
        }
        $owner->table('audit_logs')->where('tenant_id', $fixture['tenant']->id)->delete();
        $owner->table('ctf_challenge_version_verifiers')->where('challenge_version_id', $fixture['versionId'])->delete();
        $owner->table('ctf_challenges')->where('id', $fixture['challengeId'])->update(['current_published_version_id' => null]);
        $owner->statement('ALTER TABLE ctf_challenge_versions DISABLE TRIGGER USER');
        $owner->table('ctf_challenge_versions')->where('id', $fixture['versionId'])->delete();
        $owner->statement('ALTER TABLE ctf_challenge_versions ENABLE TRIGGER USER');
        $owner->table('ctf_challenges')->where('id', $fixture['challengeId'])->delete();
        $owner->table('subscriptions')->where('id', $fixture['subscription']->id)->delete();
        $owner->table('users')->where('tenant_id', $fixture['tenant']->id)->delete();
        $owner->table('packages')->where('id', $fixture['package']->id)->delete();
        $owner->table('tenants')->where('id', $fixture['tenant']->id)->delete();
    }
    $GLOBALS['ctf_event_race_fixtures'] = [];
});

test('schedule and roster mutation serialize on the Event lock without a stale composition snapshot', function () {
    $fixture = makeCtfEventRaceFixture();
    $composition = createCtfEventRaceComposition($fixture, 'draft');
    $results = runOrderedCtfEventRace($fixture, $composition['event'], [
        ['schedule'],
        ['add-participant', $fixture['learners'][3]->id, $composition['teams'][0]->id],
    ]);

    expect(collect($results)->pluck('status')->all())->toBe(['ok', 'ok'])
        ->and(CtfEvent::on('pgsql_owner')->findOrFail($composition['event']->id)->status->value)->toBe('scheduled')
        ->and(CtfEventParticipant::on('pgsql_owner')->where('event_id', $composition['event']->id)->count())->toBe(4)
        ->and(DB::connection('pgsql_owner')->table('ctf_event_team_members')->where('event_id', $composition['event']->id)->count())->toBe(4);
});

test('membership move first completes before activation reads the final valid composition', function () {
    $fixture = makeCtfEventRaceFixture();
    $composition = createCtfEventRaceComposition($fixture);
    $results = runOrderedCtfEventRace($fixture, $composition['event'], [
        ['move-member', $composition['participants'][1]->id, $composition['teams'][1]->id],
        ['activate'],
    ]);

    expect(collect($results)->pluck('status')->all())->toBe(['ok', 'ok'])
        ->and(CtfEvent::on('pgsql_owner')->findOrFail($composition['event']->id)->status->value)->toBe('active')
        ->and(DB::connection('pgsql_owner')->table('ctf_event_team_members')->where('participant_id', $composition['participants'][1]->id)->value('team_id'))->toBe($composition['teams'][1]->id);
});

test('activation first makes a waiting membership move reject without partial state', function () {
    $fixture = makeCtfEventRaceFixture();
    $composition = createCtfEventRaceComposition($fixture);
    $results = runOrderedCtfEventRace($fixture, $composition['event'], [
        ['activate'],
        ['move-member', $composition['participants'][1]->id, $composition['teams'][1]->id],
    ]);

    expect(collect($results)->pluck('status')->all())->toBe(['ok', 'conflict'])
        ->and(CtfEvent::on('pgsql_owner')->findOrFail($composition['event']->id)->status->value)->toBe('active')
        ->and(DB::connection('pgsql_owner')->table('ctf_event_team_members')->where('participant_id', $composition['participants'][1]->id)->value('team_id'))->toBe($composition['teams'][0]->id);
});

test('participant removal first commits atomically before activation', function () {
    $fixture = makeCtfEventRaceFixture();
    $composition = createCtfEventRaceComposition($fixture);
    $results = runOrderedCtfEventRace($fixture, $composition['event'], [
        ['remove-participant', $composition['participants'][1]->id],
        ['activate'],
    ]);

    expect(collect($results)->pluck('status')->all())->toBe(['ok', 'ok'])
        ->and(CtfEvent::on('pgsql_owner')->findOrFail($composition['event']->id)->status->value)->toBe('active')
        ->and(CtfEventParticipant::on('pgsql_owner')->whereKey($composition['participants'][1]->id)->exists())->toBeFalse()
        ->and(DB::connection('pgsql_owner')->table('ctf_event_team_members')->where('participant_id', $composition['participants'][1]->id)->exists())->toBeFalse();
});

test('activation first makes a waiting participant removal reject and preserves membership', function () {
    $fixture = makeCtfEventRaceFixture();
    $composition = createCtfEventRaceComposition($fixture);
    $results = runOrderedCtfEventRace($fixture, $composition['event'], [
        ['activate'],
        ['remove-participant', $composition['participants'][1]->id],
    ]);

    expect(collect($results)->pluck('status')->all())->toBe(['ok', 'conflict'])
        ->and(CtfEventParticipant::on('pgsql_owner')->whereKey($composition['participants'][1]->id)->exists())->toBeTrue()
        ->and(DB::connection('pgsql_owner')->table('ctf_event_team_members')->where('participant_id', $composition['participants'][1]->id)->exists())->toBeTrue();
});
