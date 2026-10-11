<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ttx_sessions', function (Blueprint $table) {
            $table->timestampTz('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable();
            $table->text('cancellation_reason')->nullable();
        });

        DB::statement('ALTER TABLE ttx_sessions ADD CONSTRAINT ttx_sessions_tenant_canceller_fk FOREIGN KEY (tenant_id, cancelled_by) REFERENCES users (tenant_id, id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE ttx_sessions DROP CONSTRAINT ttx_sessions_status_check');
        DB::statement("ALTER TABLE ttx_sessions ADD CONSTRAINT ttx_sessions_status_check CHECK (status IN ('draft', 'ready', 'in_progress', 'paused', 'debrief', 'completed', 'cancelled'))");
        DB::statement(<<<'SQL'
            ALTER TABLE ttx_sessions
            ADD CONSTRAINT ttx_sessions_cancellation_metadata_check CHECK (
                (
                    status = 'cancelled'
                    AND cancelled_at IS NOT NULL
                    AND cancelled_by IS NOT NULL
                    AND cancellation_reason IS NOT NULL
                    AND BTRIM(cancellation_reason) <> ''
                    AND CHAR_LENGTH(cancellation_reason) <= 2000
                    AND completed_at IS NULL
                )
                OR (
                    status <> 'cancelled'
                    AND cancelled_at IS NULL
                    AND cancelled_by IS NULL
                    AND cancellation_reason IS NULL
                )
            )
        SQL);

        $this->createRuntimeReadFunction(true);
        $this->createHardenedPolicies(true);
    }

    public function down(): void
    {
        if (DB::table('ttx_sessions')->where('status', 'cancelled')->exists()) {
            throw new RuntimeException('Cannot rollback cancelled session status while cancelled ttx_sessions rows exist. Cancellation evidence must not be discarded.');
        }

        $this->createRuntimeReadFunction(false);
        $this->createHardenedPolicies(false);

        DB::statement('ALTER TABLE ttx_sessions DROP CONSTRAINT ttx_sessions_cancellation_metadata_check');
        DB::statement('ALTER TABLE ttx_sessions DROP CONSTRAINT ttx_sessions_tenant_canceller_fk');
        DB::statement('ALTER TABLE ttx_sessions DROP CONSTRAINT ttx_sessions_status_check');
        DB::statement("ALTER TABLE ttx_sessions ADD CONSTRAINT ttx_sessions_status_check CHECK (status IN ('draft', 'ready', 'in_progress', 'paused', 'debrief', 'completed'))");

        Schema::table('ttx_sessions', function (Blueprint $table) {
            $table->dropColumn(['cancelled_at', 'cancelled_by', 'cancellation_reason']);
        });
    }

    private function createRuntimeReadFunction(bool $includeCancelled): void
    {
        $historicalStatuses = $includeCancelled ? "('completed', 'cancelled')" : "('completed')";

        DB::statement(<<<SQL
            CREATE OR REPLACE FUNCTION ttx_runtime_can_read(requested_tenant_id uuid, requested_session_id bigint)
            RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public SET row_security = off AS \$\$
                SELECT (ttx_runtime_is_facilitator(requested_tenant_id, requested_session_id)
                        OR ttx_runtime_is_participant(requested_tenant_id, requested_session_id))
                   AND (
                        ttx_runtime_has_entitlement(requested_tenant_id)
                        OR EXISTS (
                            SELECT 1 FROM ttx_sessions session
                            WHERE session.tenant_id = requested_tenant_id
                              AND session.id = requested_session_id
                              AND session.status IN {$historicalStatuses}
                        )
                   )
            \$\$
        SQL);
    }

    private function createHardenedPolicies(bool $cancelAware): void
    {
        DB::statement('DROP POLICY IF EXISTS ttx_sessions_update ON ttx_sessions');
        DB::statement('DROP POLICY IF EXISTS ttx_session_injects_update ON ttx_session_injects');
        DB::statement('DROP POLICY IF EXISTS ttx_session_responses_update ON ttx_session_responses');

        $blockedStatuses = $cancelAware ? "('completed', 'cancelled')" : "('completed')";
        DB::statement(<<<SQL
            CREATE POLICY ttx_sessions_update ON ttx_sessions FOR UPDATE
            USING (ttx_runtime_is_facilitator(tenant_id, id) AND status NOT IN {$blockedStatuses} AND ttx_runtime_has_entitlement(tenant_id))
            WITH CHECK (ttx_runtime_is_facilitator(tenant_id, id) AND ttx_runtime_has_entitlement(tenant_id))
        SQL);

        $injectStatusGuard = $cancelAware ? " AND ttx_runtime_session_has_status(tenant_id, session_id, 'in_progress')" : '';
        DB::statement(<<<SQL
            CREATE POLICY ttx_session_injects_update ON ttx_session_injects FOR UPDATE
            USING (ttx_runtime_is_facilitator(tenant_id, session_id) AND ttx_runtime_has_entitlement(tenant_id){$injectStatusGuard})
            WITH CHECK (ttx_runtime_is_facilitator(tenant_id, session_id) AND ttx_runtime_has_entitlement(tenant_id){$injectStatusGuard})
        SQL);

        $facilitatorStatusGuard = $cancelAware ? " AND ttx_runtime_session_has_status(tenant_id, session_id, 'in_progress')" : '';
        DB::statement(<<<SQL
            CREATE POLICY ttx_session_responses_update ON ttx_session_responses FOR UPDATE USING (
                ttx_runtime_has_entitlement(tenant_id)
                AND (
                    (ttx_runtime_is_facilitator(tenant_id, session_id){$facilitatorStatusGuard})
                    OR (
                        session_team_id IS NOT NULL
                        AND ttx_runtime_is_team_participant(tenant_id, session_id, session_team_id)
                        AND ttx_runtime_session_has_status(tenant_id, session_id, 'in_progress')
                        AND EXISTS (
                            SELECT 1 FROM ttx_session_injects inject
                            WHERE inject.tenant_id = ttx_session_responses.tenant_id
                              AND inject.session_id = ttx_session_responses.session_id
                              AND inject.id = ttx_session_responses.session_inject_id
                              AND inject.status = 'active'
                        )
                    )
                )
            ) WITH CHECK (
                ttx_runtime_has_entitlement(tenant_id)
                AND (
                    (ttx_runtime_is_facilitator(tenant_id, session_id){$facilitatorStatusGuard})
                    OR (
                        session_team_id IS NOT NULL
                        AND last_edited_by = NULLIF(current_setting('app.user_id', true), '')::bigint
                        AND ttx_runtime_is_team_participant(tenant_id, session_id, session_team_id)
                        AND ttx_runtime_session_has_status(tenant_id, session_id, 'in_progress')
                    )
                )
            )
        SQL);
    }
};
