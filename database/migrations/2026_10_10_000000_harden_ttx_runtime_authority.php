<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** @var list<string> */
    private array $tables = [
        'ttx_sessions',
        'ttx_session_teams',
        'ttx_session_participants',
        'ttx_session_injects',
        'ttx_session_responses',
        'ttx_session_evaluations',
        'ttx_action_items',
        'ttx_after_action_summaries',
        'ttx_session_responsibility_assignments',
    ];

    public function up(): void
    {
        $this->createAuthorityFunctions();
        $this->dropExistingPolicies();
        $this->createSessionPolicies();
        $this->createPreparationPolicies();
        $this->createInjectPolicies();
        $this->createResponsePolicies();
        $this->createDebriefPolicies();
    }

    public function down(): void
    {
        $this->dropExistingPolicies();

        foreach (['ttx_sessions', 'ttx_session_participants', 'ttx_session_injects', 'ttx_session_teams', 'ttx_session_evaluations', 'ttx_action_items', 'ttx_after_action_summaries'] as $table) {
            DB::statement("CREATE POLICY {$table}_tenant_isolation ON {$table} FOR ALL USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid OR NULLIF(current_setting('app.role', true), '') = 'super_admin') WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid OR NULLIF(current_setting('app.role', true), '') = 'super_admin')");
        }

        $this->restoreResponsePolicies();
        $this->restoreResponsibilityPolicies();

        DB::statement('DROP FUNCTION IF EXISTS ttx_runtime_session_has_status(uuid, bigint, text)');
        DB::statement('DROP FUNCTION IF EXISTS ttx_runtime_discover_sessions()');
        DB::statement('DROP FUNCTION IF EXISTS ttx_runtime_can_read(uuid, bigint)');
        DB::statement('DROP FUNCTION IF EXISTS ttx_runtime_has_entitlement(uuid)');
        DB::statement('DROP FUNCTION IF EXISTS ttx_runtime_is_active_tenant_admin(uuid)');
        DB::statement('DROP FUNCTION IF EXISTS ttx_runtime_is_team_participant(uuid, bigint, bigint)');
        DB::statement('DROP FUNCTION IF EXISTS ttx_runtime_is_participant(uuid, bigint)');
        DB::statement('DROP FUNCTION IF EXISTS ttx_runtime_is_facilitator(uuid, bigint)');
    }

    private function createAuthorityFunctions(): void
    {
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION ttx_runtime_is_active_tenant_admin(requested_tenant_id uuid)
            RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public SET row_security = off AS $$
                SELECT NULLIF(current_setting('app.role', true), '') = 'tenant_admin'
                  AND requested_tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                  AND EXISTS (
                    SELECT 1 FROM users actor
                    WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                      AND actor.tenant_id = requested_tenant_id
                      AND actor.role = 'tenant_admin'
                      AND actor.is_active
                      AND actor.deleted_at IS NULL
                  )
            $$
        SQL);
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION ttx_runtime_is_facilitator(requested_tenant_id uuid, requested_session_id bigint)
            RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public SET row_security = off AS $$
                SELECT NULLIF(current_setting('app.role', true), '') = 'tenant_admin'
                  AND requested_tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                  AND EXISTS (
                    SELECT 1
                    FROM ttx_sessions session
                    JOIN users actor ON actor.id = session.created_by AND actor.tenant_id = session.tenant_id
                    WHERE session.id = requested_session_id
                      AND session.tenant_id = requested_tenant_id
                      AND session.created_by = NULLIF(current_setting('app.user_id', true), '')::bigint
                      AND actor.role = 'tenant_admin'
                      AND actor.is_active
                      AND actor.deleted_at IS NULL
                  )
            $$
        SQL);
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION ttx_runtime_is_participant(requested_tenant_id uuid, requested_session_id bigint)
            RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public SET row_security = off AS $$
                SELECT NULLIF(current_setting('app.role', true), '') = 'user'
                  AND requested_tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                  AND EXISTS (
                    SELECT 1
                    FROM ttx_session_participants participant
                    JOIN ttx_session_teams team
                      ON team.id = participant.team_id
                     AND team.session_id = participant.session_id
                     AND team.tenant_id = participant.tenant_id
                    JOIN users actor ON actor.id = participant.user_id AND actor.tenant_id = participant.tenant_id
                    WHERE participant.session_id = requested_session_id
                      AND participant.tenant_id = requested_tenant_id
                      AND participant.user_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                      AND actor.role = 'user'
                      AND actor.is_active
                      AND actor.deleted_at IS NULL
                  )
            $$
        SQL);
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION ttx_runtime_is_team_participant(requested_tenant_id uuid, requested_session_id bigint, requested_team_id bigint)
            RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public SET row_security = off AS $$
                SELECT ttx_runtime_is_participant(requested_tenant_id, requested_session_id)
                  AND EXISTS (
                    SELECT 1 FROM ttx_session_participants participant
                    WHERE participant.tenant_id = requested_tenant_id
                      AND participant.session_id = requested_session_id
                      AND participant.team_id = requested_team_id
                      AND participant.user_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                  )
            $$
        SQL);
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION ttx_runtime_has_entitlement(requested_tenant_id uuid)
            RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public SET row_security = off AS $$
                SELECT requested_tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                  AND EXISTS (
                    SELECT 1
                    FROM subscriptions subscription
                    JOIN packages package ON package.id = subscription.package_id
                    WHERE subscription.tenant_id = requested_tenant_id
                      AND subscription.status = 'active'
                      AND (subscription.started_at IS NULL OR subscription.started_at <= CURRENT_TIMESTAMP)
                      AND (subscription.ends_at IS NULL OR subscription.ends_at > CURRENT_TIMESTAMP)
                      AND jsonb_exists(package.features::jsonb, 'ttx')
                  )
            $$
        SQL);
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION ttx_runtime_can_read(requested_tenant_id uuid, requested_session_id bigint)
            RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public SET row_security = off AS $$
                SELECT (ttx_runtime_is_facilitator(requested_tenant_id, requested_session_id)
                        OR ttx_runtime_is_participant(requested_tenant_id, requested_session_id))
                   AND (
                        ttx_runtime_has_entitlement(requested_tenant_id)
                        OR EXISTS (
                            SELECT 1 FROM ttx_sessions session
                            WHERE session.tenant_id = requested_tenant_id
                              AND session.id = requested_session_id
                              AND session.status = 'completed'
                        )
                   )
            $$
        SQL);
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION ttx_runtime_session_has_status(requested_tenant_id uuid, requested_session_id bigint, requested_status text)
            RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public SET row_security = off AS $$
                SELECT EXISTS (
                    SELECT 1 FROM ttx_sessions session
                    WHERE session.tenant_id = requested_tenant_id
                      AND session.id = requested_session_id
                      AND session.status = requested_status
                )
            $$
        SQL);
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION ttx_runtime_discover_sessions()
            RETURNS TABLE(id bigint, title varchar, scenario text, status varchar, scheduled_at timestamp without time zone)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public SET row_security = off AS $$
                SELECT session.id,
                       session.title,
                       session.exercise_snapshot ->> 'title' AS scenario,
                       session.status,
                       session.scheduled_at
                FROM ttx_sessions session
                WHERE session.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                  AND (
                    (
                      NULLIF(current_setting('app.role', true), '') = 'tenant_admin'
                      AND session.created_by = NULLIF(current_setting('app.user_id', true), '')::bigint
                    )
                    OR (
                      NULLIF(current_setting('app.role', true), '') = 'user'
                      AND session.status <> 'draft'
                      AND EXISTS (
                        SELECT 1 FROM ttx_session_participants participant
                        WHERE participant.tenant_id = session.tenant_id
                          AND participant.session_id = session.id
                          AND participant.user_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                      )
                    )
                  )
                ORDER BY session.created_at DESC, session.id DESC
            $$
        SQL);
    }

    private function dropExistingPolicies(): void
    {
        $policies = DB::select(<<<'SQL'
            SELECT tablename, policyname
            FROM pg_policies
            WHERE schemaname = 'public'
              AND tablename IN (
                'ttx_sessions', 'ttx_session_teams', 'ttx_session_participants',
                'ttx_session_responsibility_assignments', 'ttx_session_injects',
                'ttx_session_responses', 'ttx_session_evaluations', 'ttx_action_items',
                'ttx_after_action_summaries'
              )
        SQL);

        foreach ($policies as $policy) {
            abort_unless(in_array($policy->tablename, $this->tables, true), 500);
            DB::statement(sprintf('DROP POLICY IF EXISTS %s ON %s', $policy->policyname, $policy->tablename));
        }
    }

    private function createSessionPolicies(): void
    {
        DB::statement(<<<'SQL'
            CREATE POLICY ttx_sessions_select ON ttx_sessions FOR SELECT USING (
                ttx_runtime_can_read(tenant_id, id)
                OR (
                    created_by = NULLIF(current_setting('app.user_id', true), '')::bigint
                    AND ttx_runtime_is_active_tenant_admin(tenant_id)
                    AND ttx_runtime_has_entitlement(tenant_id)
                )
            )
        SQL);
        DB::statement(<<<'SQL'
            CREATE POLICY ttx_sessions_insert ON ttx_sessions FOR INSERT WITH CHECK (
                tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                AND created_by = NULLIF(current_setting('app.user_id', true), '')::bigint
                AND ttx_runtime_is_active_tenant_admin(tenant_id)
                AND status = 'draft'
                AND ttx_runtime_has_entitlement(tenant_id)
            )
        SQL);
        DB::statement(<<<'SQL'
            CREATE POLICY ttx_sessions_update ON ttx_sessions FOR UPDATE
            USING (ttx_runtime_is_facilitator(tenant_id, id) AND status <> 'completed' AND ttx_runtime_has_entitlement(tenant_id))
            WITH CHECK (ttx_runtime_is_facilitator(tenant_id, id) AND ttx_runtime_has_entitlement(tenant_id))
        SQL);
        DB::statement('CREATE POLICY ttx_sessions_delete ON ttx_sessions FOR DELETE USING (false)');
    }

    private function createPreparationPolicies(): void
    {
        DB::statement(<<<'SQL'
            CREATE POLICY ttx_session_teams_select ON ttx_session_teams FOR SELECT USING (
                ttx_runtime_can_read(tenant_id, session_id)
                AND (ttx_runtime_is_facilitator(tenant_id, session_id) OR ttx_runtime_is_team_participant(tenant_id, session_id, id))
            )
        SQL);
        $this->createDraftFacilitatorPolicies('ttx_session_teams');

        DB::statement(<<<'SQL'
            CREATE POLICY ttx_session_participants_select ON ttx_session_participants FOR SELECT USING (
                (user_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                 AND tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid)
                OR (
                    ttx_runtime_can_read(tenant_id, session_id)
                    AND (
                        ttx_runtime_is_facilitator(tenant_id, session_id)
                        OR (team_id IS NOT NULL AND ttx_runtime_is_team_participant(tenant_id, session_id, team_id))
                    )
                )
            )
        SQL);
        $this->createDraftFacilitatorPolicies('ttx_session_participants');

        DB::statement(<<<'SQL'
            CREATE POLICY ttx_session_responsibility_assignments_select ON ttx_session_responsibility_assignments FOR SELECT USING (
                ttx_runtime_can_read(tenant_id, session_id)
                AND (
                    ttx_runtime_is_facilitator(tenant_id, session_id)
                    OR ttx_runtime_is_team_participant(tenant_id, session_id, session_team_id)
                )
            )
        SQL);
        $this->createDraftFacilitatorPolicies('ttx_session_responsibility_assignments');
    }

    private function createDraftFacilitatorPolicies(string $table): void
    {
        DB::statement("CREATE POLICY {$table}_insert ON {$table} FOR INSERT WITH CHECK (ttx_runtime_is_facilitator(tenant_id, session_id) AND ttx_runtime_has_entitlement(tenant_id) AND ttx_runtime_session_has_status(tenant_id, session_id, 'draft'))");
        DB::statement("CREATE POLICY {$table}_update ON {$table} FOR UPDATE USING (ttx_runtime_is_facilitator(tenant_id, session_id) AND ttx_runtime_has_entitlement(tenant_id) AND ttx_runtime_session_has_status(tenant_id, session_id, 'draft')) WITH CHECK (ttx_runtime_is_facilitator(tenant_id, session_id) AND ttx_runtime_has_entitlement(tenant_id) AND ttx_runtime_session_has_status(tenant_id, session_id, 'draft'))");
        DB::statement("CREATE POLICY {$table}_delete ON {$table} FOR DELETE USING (ttx_runtime_is_facilitator(tenant_id, session_id) AND ttx_runtime_has_entitlement(tenant_id) AND ttx_runtime_session_has_status(tenant_id, session_id, 'draft'))");
    }

    private function createInjectPolicies(): void
    {
        DB::statement(<<<'SQL'
            CREATE POLICY ttx_session_injects_select ON ttx_session_injects FOR SELECT USING (
                ttx_runtime_can_read(tenant_id, session_id)
                AND (
                    ttx_runtime_is_facilitator(tenant_id, session_id)
                    OR (ttx_runtime_is_participant(tenant_id, session_id) AND status IN ('active', 'locked'))
                )
            )
        SQL);
        DB::statement("CREATE POLICY ttx_session_injects_insert ON ttx_session_injects FOR INSERT WITH CHECK (ttx_runtime_is_facilitator(tenant_id, session_id) AND ttx_runtime_has_entitlement(tenant_id) AND ttx_runtime_session_has_status(tenant_id, session_id, 'draft'))");
        DB::statement('CREATE POLICY ttx_session_injects_update ON ttx_session_injects FOR UPDATE USING (ttx_runtime_is_facilitator(tenant_id, session_id) AND ttx_runtime_has_entitlement(tenant_id)) WITH CHECK (ttx_runtime_is_facilitator(tenant_id, session_id) AND ttx_runtime_has_entitlement(tenant_id))');
        DB::statement('CREATE POLICY ttx_session_injects_delete ON ttx_session_injects FOR DELETE USING (false)');
    }

    private function createResponsePolicies(): void
    {
        DB::statement(<<<'SQL'
            CREATE POLICY ttx_session_responses_select ON ttx_session_responses FOR SELECT USING (
                ttx_runtime_can_read(tenant_id, session_id)
                AND (
                    ttx_runtime_is_facilitator(tenant_id, session_id)
                    OR (session_team_id IS NOT NULL AND ttx_runtime_is_team_participant(tenant_id, session_id, session_team_id))
                )
            )
        SQL);
        DB::statement(<<<'SQL'
            CREATE POLICY ttx_session_responses_insert ON ttx_session_responses FOR INSERT WITH CHECK (
                ttx_runtime_has_entitlement(tenant_id)
                AND submitted_by = NULLIF(current_setting('app.user_id', true), '')::bigint
                AND session_team_id IS NOT NULL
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
        SQL);
        DB::statement(<<<'SQL'
            CREATE POLICY ttx_session_responses_update ON ttx_session_responses FOR UPDATE USING (
                ttx_runtime_has_entitlement(tenant_id)
                AND (
                    ttx_runtime_is_facilitator(tenant_id, session_id)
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
                    ttx_runtime_is_facilitator(tenant_id, session_id)
                    OR (
                        session_team_id IS NOT NULL
                        AND last_edited_by = NULLIF(current_setting('app.user_id', true), '')::bigint
                        AND ttx_runtime_is_team_participant(tenant_id, session_id, session_team_id)
                        AND ttx_runtime_session_has_status(tenant_id, session_id, 'in_progress')
                    )
                )
            )
        SQL);
        DB::statement('CREATE POLICY ttx_session_responses_delete ON ttx_session_responses FOR DELETE USING (false)');
    }

    private function createDebriefPolicies(): void
    {
        foreach (['ttx_session_evaluations', 'ttx_action_items'] as $table) {
            DB::statement("CREATE POLICY {$table}_select ON {$table} FOR SELECT USING (ttx_runtime_can_read(tenant_id, session_id) AND ttx_runtime_is_facilitator(tenant_id, session_id))");
            DB::statement("CREATE POLICY {$table}_insert ON {$table} FOR INSERT WITH CHECK (ttx_runtime_is_facilitator(tenant_id, session_id) AND ttx_runtime_has_entitlement(tenant_id) AND ttx_runtime_session_has_status(tenant_id, session_id, 'debrief'))");
            DB::statement("CREATE POLICY {$table}_update ON {$table} FOR UPDATE USING (ttx_runtime_is_facilitator(tenant_id, session_id) AND ttx_runtime_has_entitlement(tenant_id) AND ttx_runtime_session_has_status(tenant_id, session_id, 'debrief')) WITH CHECK (ttx_runtime_is_facilitator(tenant_id, session_id) AND ttx_runtime_has_entitlement(tenant_id) AND ttx_runtime_session_has_status(tenant_id, session_id, 'debrief'))");
            DB::statement("CREATE POLICY {$table}_delete ON {$table} FOR DELETE USING (false)");
        }

        DB::statement(<<<'SQL'
            CREATE POLICY ttx_after_action_summaries_select ON ttx_after_action_summaries FOR SELECT USING (
                ttx_runtime_can_read(tenant_id, session_id)
                AND (
                    ttx_runtime_is_facilitator(tenant_id, session_id)
                    OR (ttx_runtime_is_participant(tenant_id, session_id) AND ttx_runtime_session_has_status(tenant_id, session_id, 'completed'))
                )
            )
        SQL);
        DB::statement("CREATE POLICY ttx_after_action_summaries_insert ON ttx_after_action_summaries FOR INSERT WITH CHECK (ttx_runtime_is_facilitator(tenant_id, session_id) AND ttx_runtime_has_entitlement(tenant_id) AND ttx_runtime_session_has_status(tenant_id, session_id, 'debrief'))");
        DB::statement("CREATE POLICY ttx_after_action_summaries_update ON ttx_after_action_summaries FOR UPDATE USING (ttx_runtime_is_facilitator(tenant_id, session_id) AND ttx_runtime_has_entitlement(tenant_id) AND ttx_runtime_session_has_status(tenant_id, session_id, 'debrief')) WITH CHECK (ttx_runtime_is_facilitator(tenant_id, session_id) AND ttx_runtime_has_entitlement(tenant_id) AND ttx_runtime_session_has_status(tenant_id, session_id, 'debrief'))");
        DB::statement('CREATE POLICY ttx_after_action_summaries_delete ON ttx_after_action_summaries FOR DELETE USING (false)');
    }

    private function restoreResponsePolicies(): void
    {
        DB::statement("CREATE POLICY ttx_session_responses_select ON ttx_session_responses FOR SELECT USING (NULLIF(current_setting('app.role', true), '') = 'super_admin' OR (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid AND (NULLIF(current_setting('app.role', true), '') = 'tenant_admin' OR EXISTS (SELECT 1 FROM ttx_session_participants participant WHERE participant.tenant_id = ttx_session_responses.tenant_id AND participant.session_id = ttx_session_responses.session_id AND participant.team_id = ttx_session_responses.session_team_id AND participant.user_id = NULLIF(current_setting('app.user_id', true), '')::bigint))))");
        DB::statement("CREATE POLICY ttx_session_responses_insert ON ttx_session_responses FOR INSERT WITH CHECK (NULLIF(current_setting('app.role', true), '') = 'super_admin' OR (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid AND submitted_by = NULLIF(current_setting('app.user_id', true), '')::bigint AND session_team_id IS NOT NULL AND EXISTS (SELECT 1 FROM ttx_session_participants participant WHERE participant.tenant_id = ttx_session_responses.tenant_id AND participant.session_id = ttx_session_responses.session_id AND participant.team_id = ttx_session_responses.session_team_id AND participant.user_id = NULLIF(current_setting('app.user_id', true), '')::bigint)))");
        DB::statement("CREATE POLICY ttx_session_responses_update ON ttx_session_responses FOR UPDATE USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid OR NULLIF(current_setting('app.role', true), '') = 'super_admin') WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid OR NULLIF(current_setting('app.role', true), '') = 'super_admin')");
        DB::statement("CREATE POLICY ttx_session_responses_delete ON ttx_session_responses FOR DELETE USING (NULLIF(current_setting('app.role', true), '') = 'super_admin')");
    }

    private function restoreResponsibilityPolicies(): void
    {
        DB::statement("CREATE POLICY ttx_session_responsibility_assignments_select ON ttx_session_responsibility_assignments FOR SELECT USING (NULLIF(current_setting('app.role', true), '') = 'super_admin' OR tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid)");
        DB::statement("CREATE POLICY ttx_session_responsibility_assignments_mutate ON ttx_session_responsibility_assignments FOR ALL USING (NULLIF(current_setting('app.role', true), '') = 'super_admin' OR (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid AND NULLIF(current_setting('app.role', true), '') = 'tenant_admin')) WITH CHECK (NULLIF(current_setting('app.role', true), '') = 'super_admin' OR (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid AND NULLIF(current_setting('app.role', true), '') = 'tenant_admin'))");
    }
};
