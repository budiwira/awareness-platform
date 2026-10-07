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

        $orphans = $connection->table('subscriptions as subscription')
            ->leftJoin('tenants as tenant', 'tenant.id', '=', 'subscription.tenant_id')
            ->whereNull('tenant.id')
            ->count();

        if ($orphans > 0) {
            throw new RuntimeException("Cannot add the subscriptions tenant foreign key: {$orphans} orphan row(s) exist.");
        }

        Schema::connection($connection->getName())->table('subscriptions', function (Blueprint $table) {
            $table->string('kind', 20)->default('standard')->after('package_id');
            $table->timestamp('started_at')->nullable()->change();
        });

        $connection->statement(<<<'SQL'
            ALTER TABLE subscriptions
            ADD CONSTRAINT subscriptions_tenant_id_foreign
            FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT
        SQL);
        $connection->statement("ALTER TABLE subscriptions ADD CONSTRAINT subscriptions_kind_check CHECK (kind IN ('standard', 'trial'))");
        $connection->statement(<<<'SQL'
            ALTER TABLE subscriptions
            ADD CONSTRAINT subscriptions_trial_lifecycle_check CHECK (
                kind <> 'trial'
                OR (
                    status = 'pending_verification'
                    AND started_at IS NULL
                    AND ends_at IS NULL
                )
                OR (
                    status = 'active'
                    AND started_at IS NOT NULL
                    AND ends_at IS NOT NULL
                    AND ends_at > started_at
                )
                OR (
                    status = 'cancelled'
                    AND (
                        (started_at IS NULL AND ends_at IS NULL)
                        OR (started_at IS NOT NULL AND ends_at IS NOT NULL AND ends_at > started_at)
                    )
                )
            )
        SQL);
        $connection->statement("CREATE UNIQUE INDEX subscriptions_one_trial_per_tenant ON subscriptions (tenant_id) WHERE kind = 'trial'");
        $connection->statement('CREATE INDEX subscriptions_tenant_kind_status_expiry_idx ON subscriptions (tenant_id, kind, status, ends_at)');
    }

    public function down(): void
    {
        $connection = $this->connection();

        if ($connection->table('subscriptions')->whereNull('started_at')->exists()) {
            throw new RuntimeException('Cannot roll back trial lifecycle while subscriptions with null started_at exist.');
        }

        $connection->statement('DROP INDEX IF EXISTS subscriptions_tenant_kind_status_expiry_idx');
        $connection->statement('DROP INDEX IF EXISTS subscriptions_one_trial_per_tenant');
        $connection->statement('ALTER TABLE subscriptions DROP CONSTRAINT IF EXISTS subscriptions_trial_lifecycle_check');
        $connection->statement('ALTER TABLE subscriptions DROP CONSTRAINT IF EXISTS subscriptions_kind_check');
        $connection->statement('ALTER TABLE subscriptions DROP CONSTRAINT IF EXISTS subscriptions_tenant_id_foreign');

        Schema::connection($connection->getName())->table('subscriptions', function (Blueprint $table) {
            $table->timestamp('started_at')->nullable(false)->change();
            $table->dropColumn('kind');
        });
    }

    private function connection(): Connection
    {
        return DB::connection($this->getConnection() ?: config('database.default'));
    }
};
