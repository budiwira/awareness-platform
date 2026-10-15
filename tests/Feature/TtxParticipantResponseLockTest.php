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

final class TtxParticipantResponseLockTest extends TestCase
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
            $owner->table('audit_logs')->whereIn('subject_type', ['App\\Models\\TtxSession', 'App\\Models\\TtxSessionInject', 'App\\Models\\TtxSessionResponse'])
                ->where(function ($query) use ($sessionId) {
                    $query->where('properties->session_id', $sessionId)
                        ->orWhere('subject_id', (string) $sessionId);
                })->delete();
            foreach (['ttx_session_responses', 'ttx_session_injects', 'ttx_session_participants', 'ttx_session_teams'] as $table) {
                $owner->table($table)->where('session_id', $sessionId)->delete();
            }
            $owner->table('ttx_sessions')->where('id', $sessionId)->delete();
            $owner->table('ttx_injects')->whereIn('id', [$this->fixture['activeTemplate']->id, $this->fixture['futureTemplate']->id])->delete();
            $owner->table('ttx_exercises')->where('id', $this->fixture['exercise']->id)->delete();
            $owner->table('subscriptions')->where('id', $this->fixture['subscription']->id)->delete();
            $owner->table('users')->whereIn('id', [$this->fixture['facilitator']->id, $this->fixture['participant']->id, $this->fixture['unassigned']->id])->delete();
            $owner->table('tenants')->where('id', $this->fixture['tenant']->id)->delete();
        }
        parent::tearDown();
    }

    #[Test]
    public function lock_capability_metadata_is_narrow_and_policies_are_unchanged(): void
    {
        $owner = DB::connection('pgsql_owner');
        $function = $owner->selectOne(<<<'SQL'
            SELECT routine.prosecdef, routine.proconfig, pg_get_userbyid(routine.proowner) AS owner,
                   EXISTS (
                       SELECT 1 FROM aclexplode(routine.proacl)
                       WHERE grantee = 0 AND privilege_type = 'EXECUTE'
                   ) AS public_execute,
                   has_function_privilege('awareness_app', 'public.lock_ttx_active_inject_for_response(bigint,bigint)', 'EXECUTE') AS runtime_execute
            FROM pg_proc routine
            WHERE routine.oid = 'public.lock_ttx_active_inject_for_response(bigint,bigint)'::regprocedure
        SQL);
        $injectPolicies = collect($owner->select("SELECT policyname, cmd, qual, with_check FROM pg_policies WHERE schemaname = 'public' AND tablename = 'ttx_session_injects' ORDER BY cmd"));

        $this->assertTrue($function->prosecdef);
        $this->assertSame($owner->selectOne('SELECT current_user AS role')->role, $function->owner);
        $this->assertStringContainsString('search_path=pg_catalog', $function->proconfig);
        $this->assertStringContainsString('row_security=off', $function->proconfig);
        $this->assertFalse($function->public_execute);
        $this->assertTrue($function->runtime_execute);
        $this->assertCount(4, $injectPolicies);
        $this->assertStringContainsString('ttx_runtime_is_facilitator', $injectPolicies->firstWhere('cmd', 'UPDATE')->qual);
        $this->assertStringNotContainsString('ttx_runtime_is_participant', $injectPolicies->firstWhere('cmd', 'UPDATE')->qual);
    }

    #[Test]
    public function participant_can_lock_only_the_authoritative_active_inject_without_mutation_authority(): void
    {
        $pdo = $this->runtimePdo('ttx-response-lock-authority');
        $this->setContext($pdo, $this->fixture['participant']);

        $valid = $pdo->prepare('SELECT public.lock_ttx_active_inject_for_response(?, ?)');
        $valid->execute([$this->fixture['session']->id, $this->fixture['activeInject']->id]);
        $this->assertTrue($valid->fetchColumn());

        $future = $pdo->prepare('SELECT public.lock_ttx_active_inject_for_response(?, ?)');
        $future->execute([$this->fixture['session']->id, $this->fixture['futureInject']->id]);
        $this->assertFalse($future->fetchColumn());

        $foreign = $pdo->prepare('SELECT public.lock_ttx_active_inject_for_response(?, ?)');
        $foreign->execute([$this->fixture['session']->id + 999999, $this->fixture['activeInject']->id]);
        $this->assertFalse($foreign->fetchColumn());

        $update = $pdo->prepare("UPDATE ttx_session_injects SET status = 'locked' WHERE id = ?");
        $update->execute([$this->fixture['activeInject']->id]);
        $this->assertSame(0, $update->rowCount());

        $delete = $pdo->prepare('DELETE FROM ttx_session_injects WHERE id = ?');
        $delete->execute([$this->fixture['activeInject']->id]);
        $this->assertSame(0, $delete->rowCount());

        $this->setContext($pdo, $this->fixture['unassigned']);
        $denied = $pdo->prepare('SELECT public.lock_ttx_active_inject_for_response(?, ?)');
        $denied->execute([$this->fixture['session']->id, $this->fixture['activeInject']->id]);
        $this->assertFalse($denied->fetchColumn());
    }

    #[Test]
    public function awareness_app_participant_can_create_and_update_its_server_derived_team_response(): void
    {
        $created = $this->runWorker('response', $this->fixture['participant'], $this->fixture['activeInject']->id);
        $this->assertSame('ok', $created['status'], json_encode($created, JSON_THROW_ON_ERROR));

        $owner = DB::connection('pgsql_owner');
        $response = $owner->table('ttx_session_responses')->where('id', $created['id'])->first();
        $this->assertNotNull($response);
        $this->assertSame($this->fixture['team']->id, $response->session_team_id);
        $this->assertSame(1, $response->revision);

        $updated = $this->runWorker('update', $this->fixture['participant'], $response->id);
        $this->assertSame('ok', $updated['status'], json_encode($updated, JSON_THROW_ON_ERROR));

        $response = $owner->table('ttx_session_responses')->where('id', $response->id)->first();
        $this->assertSame(2, $response->revision);
        $this->assertSame($this->fixture['participant']->id, $response->last_edited_by);
        $this->assertSame(2, $owner->table('audit_logs')->where('action', 'ttx.response_saved')->where('properties->response_id', $response->id)->count());
    }

    #[Test]
    public function participant_response_and_advance_genuinely_serialize_without_a_late_response(): void
    {
        $prefix = 'ttx-response-advance-'.bin2hex(random_bytes(5));
        $readyPaths = [sys_get_temp_dir()."/{$prefix}-response.ready", sys_get_temp_dir()."/{$prefix}-advance.ready"];
        $locker = $this->ownerPdo("{$prefix}-locker");
        $processes = [];

        try {
            $locker->beginTransaction();
            $lock = $locker->prepare('SELECT id FROM ttx_sessions WHERE id = ? FOR UPDATE');
            $lock->execute([$this->fixture['session']->id]);

            foreach (['response', 'advance'] as $index => $operation) {
                $process = new Process([
                    PHP_BINARY,
                    base_path('tests/Support/ttx-response-advance-worker.php'),
                    $operation,
                    (string) $this->fixture['tenant']->id,
                    (string) ($operation === 'response' ? $this->fixture['participant']->id : $this->fixture['facilitator']->id),
                    (string) $this->fixture['session']->id,
                    (string) $this->fixture['activeInject']->id,
                    $readyPaths[$index],
                    "{$prefix}-{$operation}",
                ], base_path(), timeout: 20);
                $process->start();
                $processes[] = $process;
            }

            $this->waitUntil(fn (): bool => collect($readyPaths)->every(fn (string $path): bool => is_file($path)));
            usleep(250_000);
            foreach ($processes as $process) {
                $this->assertTrue($process->isRunning(), 'Worker did not remain blocked on the held Session lock: '.$process->getOutput().' '.$process->getErrorOutput());
            }

            $locker->commit();
            $results = [];
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $results[] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }

            $owner = DB::connection('pgsql_owner');
            $session = TtxSession::on('pgsql_owner')->findOrFail($this->fixture['session']->id);
            $inject = TtxSessionInject::on('pgsql_owner')->findOrFail($this->fixture['activeInject']->id);
            $response = $owner->table('ttx_session_responses')->where('session_inject_id', $inject->id)->first();

            $this->assertSame('ok', collect($results)->firstWhere('operation', 'advance')['status'], json_encode($results, JSON_THROW_ON_ERROR));
            $this->assertSame(TtxSessionStatus::InProgress, $session->status);
            $this->assertSame(TtxSessionInjectStatus::Locked, $inject->status);
            $this->assertSame(TtxSessionInjectStatus::Active, TtxSessionInject::on('pgsql_owner')->findOrFail($this->fixture['futureInject']->id)->status);
            $this->assertContains(collect($results)->pluck('status')->sort()->values()->all(), [
                ['conflict', 'ok'],
                ['ok', 'ok'],
            ]);
            $this->assertLessThanOrEqual(1, $owner->table('ttx_session_responses')->where('session_inject_id', $inject->id)->count());
            if ($response !== null) {
                $this->assertNotNull($response->locked_at);
                $this->assertSame($this->fixture['team']->id, $response->session_team_id);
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
        $tenant = Tenant::on('pgsql_owner')->create(['name' => 'TTX response lock', 'slug' => 'ttx-response-lock-'.uniqid()]);
        $package = Package::on('pgsql_owner')->firstOrCreate(['slug' => 'test-ttx-package'], [
            'name' => 'Test TTX Package', 'price_monthly' => 0, 'max_users' => 100,
            'features' => ['ttx'], 'includes_all_modules' => false, 'is_active' => true, 'is_free' => false,
        ]);
        $subscription = Subscription::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'package_id' => $package->id, 'kind' => 'standard', 'status' => 'active', 'started_at' => now()->subMinute()]);
        $facilitator = User::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'name' => 'Facilitator', 'email' => uniqid().'@test.local', 'password' => 'password', 'role' => UserRole::TenantAdmin, 'is_active' => true]);
        $participant = User::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'name' => 'Participant', 'email' => uniqid().'@test.local', 'password' => 'password', 'role' => UserRole::User, 'is_active' => true]);
        $unassigned = User::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'name' => 'Unassigned', 'email' => uniqid().'@test.local', 'password' => 'password', 'role' => UserRole::User, 'is_active' => true]);
        $exercise = TtxExercise::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'title' => 'Response race', 'scenario' => 'Concurrent response']);
        $activeTemplate = TtxInject::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'exercise_id' => $exercise->id, 'order' => 1, 'title' => 'Active']);
        $futureTemplate = TtxInject::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'exercise_id' => $exercise->id, 'order' => 2, 'title' => 'Future']);
        $session = TtxSession::on('pgsql_owner')->forceCreate(['tenant_id' => $tenant->id, 'exercise_id' => $exercise->id, 'title' => 'Response race', 'created_by' => $facilitator->id, 'status' => TtxSessionStatus::InProgress, 'exercise_snapshot' => ['title' => 'Response race'], 'started_at' => now()]);
        $team = TtxSessionTeam::on('pgsql_owner')->forceCreate(['tenant_id' => $tenant->id, 'session_id' => $session->id, 'name' => 'Security']);
        TtxSessionParticipant::on('pgsql_owner')->forceCreate(['tenant_id' => $tenant->id, 'session_id' => $session->id, 'user_id' => $participant->id, 'team_id' => $team->id, 'session_role' => 'security']);
        $activeInject = TtxSessionInject::on('pgsql_owner')->forceCreate(['tenant_id' => $tenant->id, 'session_id' => $session->id, 'inject_id' => $activeTemplate->id, 'order' => 1, 'status' => TtxSessionInjectStatus::Active, 'inject_snapshot' => ['title' => 'Active'], 'released_at' => now(), 'released_by' => $facilitator->id]);
        $futureInject = TtxSessionInject::on('pgsql_owner')->forceCreate(['tenant_id' => $tenant->id, 'session_id' => $session->id, 'inject_id' => $futureTemplate->id, 'order' => 2, 'status' => TtxSessionInjectStatus::Pending, 'inject_snapshot' => ['title' => 'Future']]);

        return compact('tenant', 'subscription', 'facilitator', 'participant', 'unassigned', 'exercise', 'activeTemplate', 'futureTemplate', 'session', 'team', 'activeInject', 'futureInject');
    }

    private function setContext(PDO $pdo, User $actor): void
    {
        $statement = $pdo->prepare("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'user', false)");
        $statement->execute([$this->fixture['tenant']->id, (string) $actor->id]);
    }

    private function runWorker(string $operation, User $actor, int $targetId): array
    {
        $prefix = "ttx-{$operation}-".bin2hex(random_bytes(5));
        $readyPath = sys_get_temp_dir()."/{$prefix}.ready";
        $process = new Process([
            PHP_BINARY,
            base_path('tests/Support/ttx-response-advance-worker.php'),
            $operation,
            (string) $this->fixture['tenant']->id,
            (string) $actor->id,
            (string) $this->fixture['session']->id,
            (string) $targetId,
            $readyPath,
            $prefix,
        ], base_path(), timeout: 20);

        try {
            $process->run();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());

            return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        } finally {
            if (is_file($readyPath)) {
                unlink($readyPath);
            }
        }
    }

    private function runtimePdo(string $applicationName): PDO
    {
        $connection = config('database.connections.pgsql');
        $pdo = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $connection['host'], $connection['port'], $connection['database']), env('DB_APP_USERNAME'), env('DB_APP_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $statement = $pdo->prepare("SELECT set_config('application_name', ?, false)");
        $statement->execute([$applicationName]);

        return $pdo;
    }

    private function ownerPdo(string $applicationName): PDO
    {
        $connection = config('database.connections.pgsql_owner');
        $pdo = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $connection['host'], $connection['port'], $connection['database']), $connection['username'], $connection['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $statement = $pdo->prepare("SELECT set_config('application_name', ?, false)");
        $statement->execute([$applicationName]);

        return $pdo;
    }

    private function waitUntil(callable $condition): void
    {
        $deadline = microtime(true) + 8;
        while (! $condition()) {
            if (microtime(true) >= $deadline) {
                $this->fail('Timed out while waiting for PostgreSQL workers to overlap.');
            }
            usleep(20_000);
        }
    }
}
