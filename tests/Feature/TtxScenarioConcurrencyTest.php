<?php

namespace Tests\Feature;

use App\Models\TtxScenarioRevision;
use App\Models\TtxScenarioTemplate;
use App\Models\User;
use App\Services\TtxScenarioCatalogService;
use App\Support\Database\DestructiveDatabaseGuard;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PDO;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class TtxScenarioConcurrencyTest extends TestCase
{
    private ?int $actorId = null;

    private ?int $templateId = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(DestructiveDatabaseGuard::class)->assertApproved('awareness_testing');
        Artisan::call('migrate', ['--database' => 'pgsql_owner', '--force' => true]);
    }

    protected function tearDown(): void
    {
        $owner = DB::connection('pgsql_owner');

        if ($this->templateId !== null) {
            $revisionIds = $owner->table('ttx_scenario_revisions')
                ->where('scenario_template_id', $this->templateId)
                ->pluck('id');

            $owner->table('ttx_scenario_templates')->where('id', $this->templateId)->update([
                'current_published_revision_id' => null,
                'current_draft_revision_id' => null,
            ]);
            $owner->statement('ALTER TABLE ttx_scenario_revision_injects DISABLE TRIGGER ttx_scenario_revision_injects_immutable');
            $owner->statement('ALTER TABLE ttx_scenario_revisions DISABLE TRIGGER ttx_scenario_revisions_immutable');
            try {
                $owner->table('ttx_scenario_revision_injects')->whereIn('revision_id', $revisionIds)->delete();
                $owner->table('ttx_scenario_revisions')->whereIn('id', $revisionIds)->delete();
            } finally {
                $owner->statement('ALTER TABLE ttx_scenario_revisions ENABLE TRIGGER ttx_scenario_revisions_immutable');
                $owner->statement('ALTER TABLE ttx_scenario_revision_injects ENABLE TRIGGER ttx_scenario_revision_injects_immutable');
            }
            $owner->table('audit_logs')
                ->where('subject_type', (new TtxScenarioTemplate)->getMorphClass())
                ->where('subject_id', (string) $this->templateId)
                ->delete();
            $owner->table('ttx_scenario_templates')->where('id', $this->templateId)->delete();
        }

        if ($this->actorId !== null) {
            $owner->table('users')->where('id', $this->actorId)->delete();
        }

        parent::tearDown();
    }

    #[Test]
    public function simultaneous_create_draft_requests_converge_on_one_complete_draft(): void
    {
        [$actor, $template] = $this->publishedScenario();
        $published = $template->fresh()->currentPublishedRevision()->with('injects')->firstOrFail();

        $result = $this->runOverlappedWorkers('create-draft', $actor, $template);
        $template->refresh();
        $drafts = $template->revisions()->where('status', 'draft')->get();

        $this->assertSame(2, $result['blocked_workers']);
        $this->assertSame($result['workers'][0]['revision_id'], $result['workers'][1]['revision_id']);
        $this->assertCount(1, $drafts);
        $this->assertSame($drafts->sole()->id, $template->current_draft_revision_id);
        $this->assertSame(2, $drafts->sole()->revision_number);
        $this->assertSame(3, $template->next_revision_number);
        $this->assertSame(
            $published->injects->count(),
            $drafts->sole()->injects()->count(),
        );
        $this->assertSame(0, DB::table('ttx_scenario_revision_injects as inject')
            ->leftJoin('ttx_scenario_revisions as revision', 'revision.id', '=', 'inject.revision_id')
            ->whereNull('revision.id')->count());
        $this->assertSame(1, DB::table('audit_logs')
            ->where('action', 'ttx.scenario.draft_created')
            ->where('subject_id', (string) $template->id)->count());
    }

    #[Test]
    public function simultaneous_publish_requests_produce_one_transition_and_one_audit(): void
    {
        [$actor, $template, $draft] = $this->draftScenario();

        $result = $this->runOverlappedWorkers('publish', $actor, $template, $draft->id);
        $template->refresh();
        $draft->refresh();

        $this->assertSame(2, $result['blocked_workers']);
        $this->assertSame($draft->id, $result['workers'][0]['revision_id']);
        $this->assertSame($draft->id, $result['workers'][1]['revision_id']);
        $this->assertSame('published', $draft->status);
        $this->assertSame($draft->id, $template->current_published_revision_id);
        $this->assertNull($template->current_draft_revision_id);
        $this->assertSame(0, $template->revisions()->where('status', 'draft')->count());
        $this->assertSame(1, $template->revisions()->where('status', 'published')->count());
        $this->assertSame(1, DB::table('audit_logs')
            ->where('action', 'ttx.scenario.published')
            ->where('subject_id', (string) $template->id)->count());
    }

    /** @return array{User, TtxScenarioTemplate} */
    private function publishedScenario(): array
    {
        [$actor, $template, $draft] = $this->draftScenario();
        app(TtxScenarioCatalogService::class)->publish($actor, $template, $draft->id);

        return [$actor, $template->fresh()];
    }

    /** @return array{User, TtxScenarioTemplate, TtxScenarioRevision} */
    private function draftScenario(): array
    {
        $actor = User::factory()->superAdmin()->create();
        $template = app(TtxScenarioCatalogService::class)->createScenario($actor, [
            'title' => 'Concurrent Scenario '.bin2hex(random_bytes(4)),
            'scenario' => 'Simultaneous revision transition proof.',
            'objectives' => 'Prove PostgreSQL serialization.',
            'scope' => 'Concurrency',
            'capability_codes' => ['EX-1'],
        ]);
        $draft = $template->currentDraftRevision;
        app(TtxScenarioCatalogService::class)->addInject($actor, $template, [
            'title' => 'Concurrent Inject',
            'description' => '<p>Complete clone and publish evidence.</p>',
            'capability_codes' => ['EX-1'],
        ]);

        $this->actorId = $actor->id;
        $this->templateId = $template->id;

        return [$actor, $template, $draft];
    }

    /**
     * @return array{blocked_workers: int, workers: list<array{status: string, revision_id: int, revision_number: int}>}
     */
    private function runOverlappedWorkers(
        string $operation,
        User $actor,
        TtxScenarioTemplate $template,
        ?int $revisionId = null,
    ): array {
        $prefix = 'ttx-concurrency-'.bin2hex(random_bytes(6));
        $readyPaths = [sys_get_temp_dir()."/{$prefix}-a.ready", sys_get_temp_dir()."/{$prefix}-b.ready"];
        $processes = [];
        $locker = $this->newOwnerPdo("{$prefix}-locker");
        $observer = $this->newOwnerPdo("{$prefix}-observer");

        try {
            $locker->beginTransaction();
            $statement = $locker->prepare('SELECT id FROM ttx_scenario_templates WHERE id = ? FOR UPDATE');
            $statement->execute([$template->id]);

            foreach (['a', 'b'] as $index => $worker) {
                $process = new Process([
                    PHP_BINARY,
                    base_path('tests/Support/ttx-scenario-concurrency-worker.php'),
                    $operation,
                    (string) $actor->id,
                    (string) $template->id,
                    (string) ($revisionId ?? 0),
                    $readyPaths[$index],
                    "{$prefix}-{$worker}",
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
            $workers = [];
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $workers[] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }

            return ['blocked_workers' => $blockedWorkers, 'workers' => $workers];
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
