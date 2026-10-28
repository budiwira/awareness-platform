<?php

namespace App\Console\Commands;

use App\Models\AwarenessProgram;
use App\Services\AwarenessProgramService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class ReconcileAwarenessPrograms extends Command
{
    protected $signature = 'awareness-programs:reconcile {--limit=100 : Maximum due Programs to process}';

    protected $description = 'Activate due Awareness Programs from immutable participant snapshots';

    public function handle(AwarenessProgramService $service): int
    {
        $limit = max(1, min(1000, (int) $this->option('limit')));
        $due = DB::connection('pgsql_owner')->table('awareness_programs')
            ->where('status', 'scheduled')->where('start_at', '<=', DB::raw('CURRENT_TIMESTAMP'))
            ->orderBy('tenant_id')->orderBy('id')->limit($limit)
            ->get(['id', 'tenant_id', 'scheduled_by']);
        $failed = 0;
        foreach ($due as $candidate) {
            try {
                DB::statement("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'tenant_admin', false)", [
                    (string) $candidate->tenant_id, (string) $candidate->scheduled_by,
                ]);
                $program = AwarenessProgram::query()->whereKey($candidate->id)->where('tenant_id', $candidate->tenant_id)->firstOrFail();
                $service->reconcileSystem($program);
                $this->line("Reconciled Awareness Program {$candidate->id}.");
            } catch (Throwable $exception) {
                $failed++;
                $this->error("Awareness Program {$candidate->id} failed: {$exception->getMessage()}");
            } finally {
                DB::statement("SELECT set_config('app.tenant_id', '', false), set_config('app.user_id', '', false), set_config('app.role', '', false)");
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
