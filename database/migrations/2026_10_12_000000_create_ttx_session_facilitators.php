<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ttx_session_facilitators', function (Blueprint $table) {
            $table->id();
            $table->uuid('tenant_id');
            $table->foreignId('ttx_session_id');
            $table->foreignId('user_id');
            $table->foreignId('assigned_by');
            $table->timestamp('assigned_at')->useCurrent();
            $table->unique(['ttx_session_id', 'user_id'], 'ttx_session_facilitators_session_user_unique');
            $table->index(['tenant_id', 'user_id', 'ttx_session_id'], 'ttx_session_facilitators_runtime_index');
            $table->foreign(['tenant_id', 'ttx_session_id'], 'ttx_session_facilitators_tenant_session_fk')
                ->references(['tenant_id', 'id'])->on('ttx_sessions')->restrictOnDelete();
            $table->foreign(['tenant_id', 'user_id'], 'ttx_session_facilitators_tenant_user_fk')
                ->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
            $table->foreign(['tenant_id', 'assigned_by'], 'ttx_session_facilitators_tenant_assigner_fk')
                ->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE ttx_session_facilitators ENABLE ROW LEVEL SECURITY');
        DB::statement('GRANT SELECT, INSERT, DELETE ON ttx_session_facilitators TO awareness_app');
        DB::statement('GRANT USAGE, SELECT ON SEQUENCE ttx_session_facilitators_id_seq TO awareness_app');

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION ttx_runtime_is_creator(requested_tenant_id uuid, requested_session_id bigint)
            RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public SET row_security = off AS $$
                SELECT ttx_runtime_is_active_tenant_admin(requested_tenant_id)
                  AND EXISTS (
                    SELECT 1 FROM ttx_sessions session
                    WHERE session.tenant_id = requested_tenant_id
                      AND session.id = requested_session_id
                      AND session.created_by = NULLIF(current_setting('app.user_id', true), '')::bigint
                  )
            $$
        SQL);
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION ttx_runtime_is_facilitator(requested_tenant_id uuid, requested_session_id bigint)
            RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public SET row_security = off AS $$
                SELECT ttx_runtime_is_active_tenant_admin(requested_tenant_id)
                  AND EXISTS (
                    SELECT 1 FROM ttx_sessions session
                    WHERE session.tenant_id = requested_tenant_id
                      AND session.id = requested_session_id
                      AND (
                        session.created_by = NULLIF(current_setting('app.user_id', true), '')::bigint
                        OR EXISTS (
                          SELECT 1 FROM ttx_session_facilitators facilitator
                          WHERE facilitator.tenant_id = session.tenant_id
                            AND facilitator.ttx_session_id = session.id
                            AND facilitator.user_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                        )
                      )
                  )
            $$
        SQL);
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION ttx_runtime_discover_sessions()
            RETURNS TABLE(id bigint, title varchar, scenario text, status varchar, scheduled_at timestamp without time zone)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public SET row_security = off AS $$
                SELECT session.id, session.title, session.exercise_snapshot ->> 'title', session.status, session.scheduled_at
                FROM ttx_sessions session
                WHERE session.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                  AND (
                    (NULLIF(current_setting('app.role', true), '') = 'tenant_admin'
                      AND ttx_runtime_is_facilitator(session.tenant_id, session.id))
                    OR
                    (NULLIF(current_setting('app.role', true), '') = 'user'
                      AND session.status <> 'draft'
                      AND EXISTS (
                        SELECT 1 FROM ttx_session_participants participant
                        WHERE participant.tenant_id = session.tenant_id
                          AND participant.session_id = session.id
                          AND participant.user_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                      ))
                  )
                ORDER BY session.created_at DESC, session.id DESC
            $$
        SQL);

        DB::statement('CREATE POLICY ttx_session_facilitators_select ON ttx_session_facilitators FOR SELECT USING (ttx_runtime_is_facilitator(tenant_id, ttx_session_id))');
        DB::statement(<<<'SQL'
            CREATE POLICY ttx_session_facilitators_insert ON ttx_session_facilitators FOR INSERT WITH CHECK (
                ttx_runtime_is_creator(tenant_id, ttx_session_id)
                AND ttx_runtime_has_entitlement(tenant_id)
                AND assigned_by = NULLIF(current_setting('app.user_id', true), '')::bigint
                AND user_id <> assigned_by
                AND (ttx_runtime_session_has_status(tenant_id, ttx_session_id, 'draft')
                     OR ttx_runtime_session_has_status(tenant_id, ttx_session_id, 'ready'))
                AND EXISTS (
                    SELECT 1 FROM users candidate
                    WHERE candidate.id = ttx_session_facilitators.user_id
                      AND candidate.tenant_id = ttx_session_facilitators.tenant_id
                      AND candidate.role = 'tenant_admin'
                      AND candidate.is_active
                      AND candidate.deleted_at IS NULL
                )
            )
        SQL);
        DB::statement("CREATE POLICY ttx_session_facilitators_delete ON ttx_session_facilitators FOR DELETE USING (ttx_runtime_is_creator(tenant_id, ttx_session_id) AND ttx_runtime_has_entitlement(tenant_id) AND (ttx_runtime_session_has_status(tenant_id, ttx_session_id, 'draft') OR ttx_runtime_session_has_status(tenant_id, ttx_session_id, 'ready')))");
        DB::statement('CREATE POLICY ttx_session_facilitators_update ON ttx_session_facilitators FOR UPDATE USING (false) WITH CHECK (false)');

        DB::statement('DROP POLICY IF EXISTS ttx_sessions_update ON ttx_sessions');
        DB::statement(<<<'SQL'
            CREATE POLICY ttx_sessions_update ON ttx_sessions FOR UPDATE
            USING (ttx_runtime_is_facilitator(tenant_id, id) AND status NOT IN ('completed', 'cancelled') AND ttx_runtime_has_entitlement(tenant_id))
            WITH CHECK (ttx_runtime_is_facilitator(tenant_id, id) AND ttx_runtime_has_entitlement(tenant_id) AND (status <> 'cancelled' OR ttx_runtime_is_creator(tenant_id, id)))
        SQL);
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION enforce_ttx_session_identity_immutable()
            RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, public AS $$
            BEGIN
                IF NEW.tenant_id IS DISTINCT FROM OLD.tenant_id
                   OR NEW.exercise_id IS DISTINCT FROM OLD.exercise_id
                   OR NEW.created_by IS DISTINCT FROM OLD.created_by THEN
                    RAISE EXCEPTION 'TTX session ownership is immutable' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END
            $$
        SQL);
        DB::statement('CREATE TRIGGER ttx_sessions_identity_immutable BEFORE UPDATE ON ttx_sessions FOR EACH ROW EXECUTE FUNCTION enforce_ttx_session_identity_immutable()');
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS ttx_sessions_identity_immutable ON ttx_sessions');
        DB::statement('DROP FUNCTION IF EXISTS enforce_ttx_session_identity_immutable()');
        DB::statement('DROP POLICY IF EXISTS ttx_sessions_update ON ttx_sessions');
        DB::statement("CREATE POLICY ttx_sessions_update ON ttx_sessions FOR UPDATE USING (ttx_runtime_is_facilitator(tenant_id, id) AND status NOT IN ('completed', 'cancelled') AND ttx_runtime_has_entitlement(tenant_id)) WITH CHECK (ttx_runtime_is_facilitator(tenant_id, id) AND ttx_runtime_has_entitlement(tenant_id))");
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION ttx_runtime_is_facilitator(requested_tenant_id uuid, requested_session_id bigint)
            RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public SET row_security = off AS $$
                SELECT ttx_runtime_is_active_tenant_admin(requested_tenant_id)
                  AND EXISTS (
                    SELECT 1 FROM ttx_sessions session
                    WHERE session.id = requested_session_id
                      AND session.tenant_id = requested_tenant_id
                      AND session.created_by = NULLIF(current_setting('app.user_id', true), '')::bigint
                  )
            $$
        SQL);
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION ttx_runtime_discover_sessions()
            RETURNS TABLE(id bigint, title varchar, scenario text, status varchar, scheduled_at timestamp without time zone)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public SET row_security = off AS $$
                SELECT session.id, session.title, session.exercise_snapshot ->> 'title', session.status, session.scheduled_at
                FROM ttx_sessions session
                WHERE session.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                  AND ((NULLIF(current_setting('app.role', true), '') = 'tenant_admin'
                        AND session.created_by = NULLIF(current_setting('app.user_id', true), '')::bigint)
                    OR (NULLIF(current_setting('app.role', true), '') = 'user'
                        AND session.status <> 'draft'
                        AND EXISTS (SELECT 1 FROM ttx_session_participants participant
                            WHERE participant.tenant_id = session.tenant_id
                              AND participant.session_id = session.id
                              AND participant.user_id = NULLIF(current_setting('app.user_id', true), '')::bigint)))
                ORDER BY session.created_at DESC, session.id DESC
            $$
        SQL);
        DB::statement('DROP FUNCTION IF EXISTS ttx_runtime_is_creator(uuid, bigint)');
        Schema::dropIfExists('ttx_session_facilitators');
    }
};
