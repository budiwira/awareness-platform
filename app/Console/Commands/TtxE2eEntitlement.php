<?php

namespace App\Console\Commands;

use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Support\Database\DatabaseSafetyException;
use App\Support\Database\DestructiveDatabaseGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class TtxE2eEntitlement extends Command
{
    protected $signature = 'ttx:e2e-entitlement {state : entitled, removed, or restored}';

    protected $description = 'Set the deterministic TTX entitlement state for gated Playwright fixtures';

    public function handle(DestructiveDatabaseGuard $databaseGuard): int
    {
        try {
            $databaseGuard->assertApproved('awareness_e2e');
        } catch (DatabaseSafetyException $exception) {
            $this->error("Safety refusal: {$exception->getMessage()}");

            return static::FAILURE;
        }

        $database = config('database.connections.'.config('database.default').'.database');
        if (! app()->environment('e2e') || $database !== 'awareness_e2e') {
            $this->error("Safety refusal: TTX E2E entitlement requires APP_ENV=e2e and DB_DATABASE=awareness_e2e (received {$database}).");

            return static::FAILURE;
        }

        DB::setDefaultConnection('pgsql_owner');

        $state = (string) $this->argument('state');
        if (! in_array($state, ['entitled', 'removed', 'restored'], true)) {
            $this->error("Unsupported entitlement state: {$state}.");

            return static::FAILURE;
        }

        $tenant = Tenant::where('slug', 'e2e')->sole();
        $subscription = Subscription::where('tenant_id', $tenant->id)
            ->where('package_id', Package::where('slug', 'pro')->sole()->id)
            ->sole();

        if ($state === 'removed') {
            $subscription->forceFill([
                'status' => 'cancelled',
                'ends_at' => now()->subMinute(),
            ])->save();
        } else {
            $subscription->forceFill([
                'status' => 'active',
                'started_at' => now()->subMinute(),
                'ends_at' => null,
            ])->save();
        }

        $this->info("TTX E2E entitlement state: {$state}");

        return static::SUCCESS;
    }
}
