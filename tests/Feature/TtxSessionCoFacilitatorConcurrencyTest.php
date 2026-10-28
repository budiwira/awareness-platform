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
use App\Models\TtxPlaybook;
use App\Models\TtxSession;
use App\Models\TtxSessionFacilitator;
use App\Models\TtxSessionInject;
use App\Models\TtxSessionParticipant;
use App\Models\TtxSessionTeam;
use App\Models\User;
use App\Support\Database\DestructiveDatabaseGuard;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PDO;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class TtxSessionCoFacilitatorConcurrencyTest extends TestCase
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
            $owner->table('ttx_session_facilitators')->where('ttx_session_id', $sessionId)->delete();
            $owner->table('ttx_session_participants')->where('session_id', $sessionId)->delete();
            $owner->table('ttx_session_injects')->where('session_id', $sessionId)->delete();
            $owner->table('ttx_session_teams')->where('session_id', $sessionId)->delete();
            $owner->table('ttx_sessions')->where('id', $sessionId)->delete();
            $owner->table('ttx_injects')->where('id', $this->fixture['inject']->id)->delete();
            $owner->table('ttx_exercises')->where('id', $this->fixture['exercise']->id)->delete();
            $owner->table('ttx_playbooks')->where('id', $this->fixture['playbook']->id)->delete();
            $owner->table('subscriptions')->where('id', $this->fixture['subscription']->id)->delete();
            $owner->table('users')->whereIn('id', [$this->fixture['creator']->id, $this->fixture['coFacilitator']->id, $this->fixture['learner']->id])->delete();
            $owner->table('tenants')->where('id', $this->fixture['tenant']->id)->delete();
        }
        parent::tearDown();
    }

    #[Test]
    public function duplicate_add_genuinely_overlaps_and_produces_one_membership_and_one_success_audit(): void
    {
        [$blocked, $results] = $this->overlap([
            ['add-cofacilitator', $this->fixture['creator']->id],
            ['add-cofacilitator', $this->fixture['creator']->id],
        ]);

        $this->assertSame(2, $blocked);
        $this->assertSame(['ok', 'validation'], collect($results)->pluck('status')->sort()->values()->all());
        $this->assertSame(1, TtxSessionFacilitator::on('pgsql_owner')->where('ttx_session_id', $this->fixture['session']->id)->count());
        $this->assertSame(1, DB::connection('pgsql_owner')->table('audit_logs')->where('action', 'ttx.cofacilitator_added')->where('properties->session_id', $this->fixture['session']->id)->count());
    }

    #[Test]
    public function start_vs_remove_genuinely_overlaps_with_session_first_serialization(): void
    {
        TtxSessionFacilitator::on('pgsql_owner')->forceCreate([
            'tenant_id' => $this->fixture['tenant']->id,
            'ttx_session_id' => $this->fixture['session']->id,
            'user_id' => $this->fixture['coFacilitator']->id,
            'assigned_by' => $this->fixture['creator']->id,
            'assigned_at' => now(),
        ]);
        $this->fixture['session']->forceFill(['status' => TtxSessionStatus::Ready])->save();

        [$blocked, $results] = $this->overlap([
            ['start', $this->fixture['coFacilitator']->id],
            ['remove-cofacilitator', $this->fixture['creator']->id],
        ]);

        $session = TtxSession::on('pgsql_owner')->findOrFail($this->fixture['session']->id);
        $membershipCount = TtxSessionFacilitator::on('pgsql_owner')->where('ttx_session_id', $session->id)->count();
        $this->assertSame(2, $blocked);
        $this->assertSame(1, collect($results)->where('status', 'ok')->count());
        $this->assertContains(collect($results)->firstWhere('status', '!=', 'ok')['status'] ?? null, ['validation', 'forbidden']);
        if ($session->status === TtxSessionStatus::InProgress) {
            $this->assertSame(1, $membershipCount);
        } else {
            $this->assertSame(TtxSessionStatus::Ready, $session->status);
            $this->assertSame(0, $membershipCount);
        }
    }

    #[Test]
    public function duplicate_remove_genuinely_overlaps_and_deletes_the_membership_once(): void
    {
        TtxSessionFacilitator::on('pgsql_owner')->forceCreate([
            'tenant_id' => $this->fixture['tenant']->id,
            'ttx_session_id' => $this->fixture['session']->id,
            'user_id' => $this->fixture['coFacilitator']->id,
            'assigned_by' => $this->fixture['creator']->id,
            'assigned_at' => now(),
        ]);

        [$blocked, $results] = $this->overlap([
            ['remove-cofacilitator', $this->fixture['creator']->id],
            ['remove-cofacilitator', $this->fixture['creator']->id],
        ]);

        $this->assertSame(2, $blocked);
        $this->assertSame(['not_found', 'ok'], collect($results)->pluck('status')->sort()->values()->all());
        $this->assertSame(0, TtxSessionFacilitator::on('pgsql_owner')->where('ttx_session_id', $this->fixture['session']->id)->count());
        $this->assertSame(1, DB::connection('pgsql_owner')->table('audit_logs')->where('action', 'ttx.cofacilitator_removed')->where('properties->session_id', $this->fixture['session']->id)->count());
    }

    #[Test]
    public function two_starts_genuinely_overlap_and_release_the_first_inject_once(): void
    {
        $this->fixture['session']->forceFill(['status' => TtxSessionStatus::Ready])->save();

        [$blocked, $results] = $this->overlap([
            ['start', $this->fixture['creator']->id],
            ['start', $this->fixture['creator']->id],
        ]);

        $session = TtxSession::on('pgsql_owner')->findOrFail($this->fixture['session']->id);
        $owner = DB::connection('pgsql_owner');

        $this->assertSame(2, $blocked);
        $this->assertSame(['conflict', 'ok'], collect($results)->pluck('status')->sort()->values()->all());
        $this->assertSame(TtxSessionStatus::InProgress, $session->status);
        $this->assertSame(1, TtxSessionInject::on('pgsql_owner')->where('session_id', $session->id)->where('status', TtxSessionInjectStatus::Active)->count());
        $this->assertSame(1, $owner->table('audit_logs')->where('action', 'ttx.session_started')->where('subject_id', (string) $session->id)->count());
        $this->assertSame(1, $owner->table('audit_logs')->where('action', 'ttx.inject_released')->where('properties->session_id', $session->id)->count());
    }

    private function overlap(array $operations): array
    {
        $prefix = 'ttx-cofac-'.bin2hex(random_bytes(5));
        $readyPaths = collect($operations)->keys()->map(fn (int $index) => sys_get_temp_dir()."/{$prefix}-{$index}.ready")->all();
        $locker = $this->ownerPdo("{$prefix}-locker");
        $observer = $this->applicationObserverPdo("{$prefix}-observer");
        $workerEnvironment = [
            'DB_USERNAME' => env('DB_APP_USERNAME'),
            'DB_PASSWORD' => env('DB_APP_PASSWORD'),
        ];
        $processes = [];
        try {
            $locker->beginTransaction();
            $statement = $locker->prepare('SELECT id FROM ttx_sessions WHERE id = ? FOR UPDATE');
            $statement->execute([$this->fixture['session']->id]);
            foreach ($operations as $index => [$operation, $actorId]) {
                $process = new Process([
                    PHP_BINARY, base_path('tests/Support/ttx-session-pause-advance-worker.php'), $operation,
                    (string) $this->fixture['tenant']->id, (string) $actorId, (string) $this->fixture['session']->id,
                    $readyPaths[$index], "{$prefix}-{$index}", (string) $this->fixture['coFacilitator']->id,
                ], base_path(), env: $workerEnvironment, timeout: 20);
                $process->start();
                $processes[] = $process;
            }
            $this->waitUntil(function () use ($readyPaths, $processes): bool {
                foreach ($processes as $process) {
                    if (! $process->isRunning()) {
                        $this->fail('Concurrency worker stopped before the lock barrier: '.$process->getErrorOutput().$process->getOutput());
                    }
                }

                return collect($readyPaths)->every(fn (string $path) => is_file($path));
            });
            $blocked = 0;
            $this->waitUntil(function () use ($observer, $prefix, &$blocked) {
                $query = $observer->prepare("SELECT count(*) FROM pg_stat_activity WHERE application_name LIKE ? AND application_name NOT LIKE '%-observer' AND application_name NOT LIKE '%-locker' AND state = 'active' AND wait_event_type = 'Lock'");
                $query->execute(["{$prefix}-%"]);
                $blocked = (int) $query->fetchColumn();

                return $blocked === 2;
            });
            $locker->commit();
            $results = [];
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $results[] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }

            return [$blocked, $results];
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
        $tenant = Tenant::on('pgsql_owner')->create(['name' => 'Co-fac concurrency', 'slug' => 'cofac-concurrency-'.uniqid()]);
        $package = Package::on('pgsql_owner')->firstOrCreate(['slug' => 'test-ttx-package'], ['name' => 'Test TTX Package', 'price_monthly' => 0, 'max_users' => 100, 'features' => ['ttx'], 'includes_all_modules' => false, 'is_active' => true, 'is_free' => false]);
        $subscription = Subscription::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'package_id' => $package->id, 'kind' => 'standard', 'status' => 'active', 'started_at' => now()->subMinute()]);
        $creator = User::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'name' => 'Creator', 'email' => uniqid().'@test.local', 'password' => 'password', 'role' => UserRole::TenantAdmin, 'is_active' => true]);
        $coFacilitator = User::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'name' => 'Co-facilitator', 'email' => uniqid().'@test.local', 'password' => 'password', 'role' => UserRole::TenantAdmin, 'is_active' => true]);
        $learner = User::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'name' => 'Learner', 'email' => uniqid().'@test.local', 'password' => 'password', 'role' => UserRole::User, 'is_active' => true]);
        $playbook = TtxPlaybook::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'title' => 'Concurrency playbook', 'content' => 'Validated response steps', 'is_active' => true]);
        $exercise = TtxExercise::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'playbook_id' => $playbook->id, 'title' => 'Race', 'scenario' => 'Overlap']);
        $inject = TtxInject::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'exercise_id' => $exercise->id, 'order' => 1, 'title' => 'Inject', 'description' => 'Details']);
        $session = TtxSession::on('pgsql_owner')->forceCreate([
            'tenant_id' => $tenant->id,
            'exercise_id' => $exercise->id,
            'playbook_id' => $playbook->id,
            'title' => 'Race session',
            'created_by' => $creator->id,
            'status' => TtxSessionStatus::Draft,
            'exercise_snapshot' => ['title' => 'Race', 'scenario' => 'Overlap'],
            'playbook_snapshot' => ['title' => 'Concurrency playbook', 'content' => 'Validated response steps'],
        ]);
        $team = TtxSessionTeam::on('pgsql_owner')->forceCreate([
            'tenant_id' => $tenant->id,
            'session_id' => $session->id,
            'name' => 'Response team',
            'responsibilities' => 'Coordinate the validated incident response.',
        ]);
        TtxSessionParticipant::on('pgsql_owner')->forceCreate([
            'tenant_id' => $tenant->id,
            'session_id' => $session->id,
            'user_id' => $learner->id,
            'team_id' => $team->id,
            'session_role' => 'security',
        ]);
        TtxSessionInject::on('pgsql_owner')->forceCreate(['tenant_id' => $tenant->id, 'session_id' => $session->id, 'inject_id' => $inject->id, 'order' => 1, 'status' => TtxSessionInjectStatus::Pending, 'inject_snapshot' => ['title' => 'Inject']]);

        return compact('tenant', 'subscription', 'creator', 'coFacilitator', 'learner', 'playbook', 'exercise', 'inject', 'session');
    }

    private function waitUntil(callable $condition): void
    {
        $deadline = microtime(true) + 8;
        while (! $condition()) {
            if (microtime(true) >= $deadline) {
                $this->fail('Timed out waiting for PostgreSQL overlap proof.');
            }
            usleep(20_000);
        }
    }

    private function ownerPdo(string $applicationName): PDO
    {
        $connection = config('database.connections.pgsql_owner');
        $pdo = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $connection['host'], $connection['port'], $connection['database']), $connection['username'], $connection['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $statement = $pdo->prepare("SELECT set_config('application_name', ?, false)");
        $statement->execute([$applicationName]);

        return $pdo;
    }

    private function applicationObserverPdo(string $applicationName): PDO
    {
        $connection = config('database.connections.pgsql_owner');
        $pdo = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $connection['host'], $connection['port'], $connection['database']), env('DB_APP_USERNAME'), env('DB_APP_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $statement = $pdo->prepare("SELECT set_config('application_name', ?, false)");
        $statement->execute([$applicationName]);

        return $pdo;
    }
}
