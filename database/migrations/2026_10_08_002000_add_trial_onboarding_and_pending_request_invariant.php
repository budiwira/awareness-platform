<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $connection = $this->connection();
        $duplicates = $connection->table('package_requests')
            ->select('tenant_id')
            ->where('status', 'pending')
            ->groupBy('tenant_id')
            ->havingRaw('COUNT(*) > 1')
            ->count();

        if ($duplicates > 0) {
            throw new RuntimeException("Cannot enforce one pending package request: {$duplicates} tenant(s) have duplicates.");
        }

        Schema::connection($connection->getName())->table('tenants', function (Blueprint $table) {
            $table->timestamp('onboarding_completed_at')->nullable()->after('status');
        });

        $connection->table('tenants')
            ->whereNull('onboarding_completed_at')
            ->update(['onboarding_completed_at' => now()]);

        $connection->statement(<<<'SQL'
            CREATE UNIQUE INDEX package_requests_one_pending_per_tenant
            ON package_requests (tenant_id)
            WHERE status = 'pending'
        SQL);
    }

    public function down(): void
    {
        $connection = $this->connection();
        $connection->statement('DROP INDEX IF EXISTS package_requests_one_pending_per_tenant');

        Schema::connection($connection->getName())->table('tenants', function (Blueprint $table) {
            $table->dropColumn('onboarding_completed_at');
        });
    }

    private function connection(): Connection
    {
        return DB::connection($this->getConnection() ?: config('database.default'));
    }
};
