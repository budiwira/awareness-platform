<?php

namespace Tests\Feature;

use App\Enums\TtxSessionInjectStatus;
use App\Enums\TtxSessionStatus;
use App\Enums\UserRole;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TtxExercise;
use App\Models\TtxInject;
use App\Models\TtxSession;
use App\Models\TtxSessionInject;
use App\Models\TtxSessionTeam;
use App\Models\User;
use App\Support\Database\DestructiveDatabaseGuard;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PDO;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class TtxSessionPauseAdvanceConcurrencyTest extends TestCase
{
    private array $fixture = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->make(DestructiveDatabaseGuard::class)->assertApproved('awareness_testing');
        Artisan::call('migrate', ['--database' => 'pgsql_owner', '--force' => true]);
        $this->fixture = $this->createFixture();
    }

    protected function tearDown(): void
    {
        if ($this->fixture !== []) {
            $owner = DB::connection('pgsql_owner');
            $sessionId = $this->fixture['session']->id;
            $owner->table('audit_logs')->where('subject_id', (string) $sessionId)->delete();
            foreach (['ttx_session_responses', 'ttx_session_injects', 'ttx_session_teams'] as $table) {
                $owner->table($table)->where('session_id', $sessionId)->delete();
            }
            $owner->table('ttx_sessions')->where('id', $sessionId)->delete();
            $owner->table('ttx_injects')->where('id', $this->fixture['inject']->id)->delete();
            $owner->table('ttx_exercises')->where('id', $this->fixture['exercise']->id)->delete();
            $owner->table('subscriptions')->where('id', $this->fixture['subscription']->id)->delete();
            $owner->table('users')->where('id', $this->fixture['actor']->id)->delete();
            $owner->table('tenants')->where('id', $this->fixture['tenant']->id)->delete();
        }
        parent::tearDown();
    }

    #[Test]
    public function pause_and_advance_genuinely_overlap_and_session_lock_allows_one_transition(): void
    {
        $prefix = 'ttx-pause-advance-'.bin2hex(random_bytes(5));
        $readyPaths = [sys_get_temp_dir()."/{$prefix}-pause.ready", sys_get_temp_dir()."/{$prefix}-advance.ready"];
        $locker = $this->newOwnerPdo("{$prefix}-locker");
        $observer = $this->newOwnerPdo("{$prefix}-observer");
        $processes = [];

        try {
            $locker->beginTransaction();
            $lock = $locker->prepare('SELECT id FROM ttx_sessions WHERE id = ? FOR UPDATE');
            $lock->execute([$this->fixture['session']->id]);

            foreach (['pause', 'advance'] as $index => $operation) {
                $process = new Process([
                    PHP_BINARY,
                    base_path('tests/Support/ttx-session-pause-advance-worker.php'),
                    $operation,
                    (string) $this->fixture['tenant']->id,
                    (string) $this->fixture['actor']->id,
                    (string) $this->fixture['session']->id,
                    $readyPaths[$index],
                    "{$prefix}-{$operation}",
                ], base_path(), timeout: 20);
                $process->start();
                $processes[] = $process;
            }

            $this->waitUntil(fn (): bool => collect($readyPaths)->every(fn (string $path): bool => is_file($path)));
            $blockedWorkers = 0;
            $this->waitUntil(function () use ($observer, $prefix, &$blockedWorkers): bool {
                $query = $observer->prepare(<<<'SQL'
                    SELECT count(*)
                    FROM pg_stat_activity
                    WHERE application_name LIKE ?
                      AND application_name NOT LIKE '%-observer'
                      AND application_name NOT LIKE '%-locker'
                      AND state = 'active'
                      AND wait_event_type = 'Lock'
                    SQL);
                $query->execute(["{$prefix}-%"]);
                $blockedWorkers = (int) $query->fetchColumn();

                return $blockedWorkers === 2;
            });

            $locker->commit();
            $results = [];
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $results[] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }

            $session = TtxSession::on('pgsql_owner')->findOrFail($this->fixture['session']->id);
            $inject = TtxSessionInject::on('pgsql_owner')->findOrFail($this->fixture['sessionInject']->id);
            $transitionAudits = DB::connection('pgsql_owner')->table('audit_logs')
                ->where('subject_id', (string) $session->id)
                ->whereIn('action', ['ttx.session_paused', 'ttx.debrief_started'])
                ->count();

            $this->assertSame(2, $blockedWorkers);
            $this->assertSame(['ok', 'validation'], collect($results)->pluck('status')->sort()->values()->all());
            $this->assertContains($session->status, [TtxSessionStatus::Paused, TtxSessionStatus::Debrief]);
            $this->assertSame(1, $transitionAudits);
            if ($session->status === TtxSessionStatus::Paused) {
                $this->assertSame(TtxSessionInjectStatus::Active, $inject->status);
                $this->assertNull($inject->locked_at);
            } else {
                $this->assertSame(TtxSessionInjectStatus::Locked, $inject->status);
                $this->assertNotNull($inject->locked_at);
            }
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

    private function createFixture(): array
    {
        $tenant = Tenant::on('pgsql_owner')->create(['name' => 'Concurrency tenant', 'slug' => 'pause-concurrency-'.uniqid()]);
        $package = Package::on('pgsql_owner')->firstOrCreate(['slug' => 'test-ttx-package'], [
            'name' => 'Test TTX Package', 'price_monthly' => 0, 'max_users' => 100,
            'features' => ['ttx'], 'includes_all_modules' => false, 'is_active' => true, 'is_free' => false,
        ]);
        $subscription = Subscription::on('pgsql_owner')->create([
            'tenant_id' => $tenant->id, 'package_id' => $package->id, 'kind' => 'standard',
            'status' => 'active', 'started_at' => now()->subMinute(),
        ]);
        $actor = User::on('pgsql_owner')->create([
            'tenant_id' => $tenant->id, 'name' => 'Concurrency facilitator',
            'email' => 'pause-concurrency-'.uniqid().'@test.local', 'password' => 'password',
            'role' => UserRole::TenantAdmin, 'is_active' => true,
        ]);
        $exercise = TtxExercise::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'title' => 'Concurrency', 'scenario' => 'Overlap']);
        $inject = TtxInject::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'exercise_id' => $exercise->id, 'order' => 1, 'title' => 'Only inject', 'description' => 'Final inject']);
        $session = TtxSession::on('pgsql_owner')->forceCreate([
            'tenant_id' => $tenant->id, 'exercise_id' => $exercise->id, 'title' => 'Pause vs Advance',
            'created_by' => $actor->id, 'status' => TtxSessionStatus::InProgress,
            'exercise_snapshot' => ['title' => 'Concurrency', 'scenario' => 'Overlap'], 'started_at' => now(),
        ]);
        TtxSessionTeam::on('pgsql_owner')->forceCreate(['tenant_id' => $tenant->id, 'session_id' => $session->id, 'name' => 'Only team']);
        $sessionInject = TtxSessionInject::on('pgsql_owner')->forceCreate([
            'tenant_id' => $tenant->id, 'session_id' => $session->id, 'inject_id' => $inject->id,
            'order' => 1, 'status' => TtxSessionInjectStatus::Active,
            'inject_snapshot' => ['title' => 'Only inject'], 'released_at' => now(), 'released_by' => $actor->id,
        ]);

        return compact('tenant', 'subscription', 'actor', 'exercise', 'inject', 'session', 'sessionInject');
    }

    private function waitUntil(callable $condition): void
    {
        $deadline = microtime(true) + 8;
        while (! $condition()) {
            if (microtime(true) >= $deadline) {
                $this->fail('Timed out while waiting for both PostgreSQL workers to overlap.');
            }
            usleep(20_000);
        }
    }

    private function newOwnerPdo(string $applicationName): PDO
    {
        $connection = config('database.connections.pgsql_owner');
        $pdo = new PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s', $connection['host'], $connection['port'], $connection['database']),
            $connection['username'],
            $connection['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $statement = $pdo->prepare("SELECT set_config('application_name', ?, false)");
        $statement->execute([$applicationName]);

        return $pdo;
    }
}
