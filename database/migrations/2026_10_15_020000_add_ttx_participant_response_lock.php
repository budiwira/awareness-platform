<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.lock_ttx_active_inject_for_response(
                requested_session_id bigint,
                requested_inject_id bigint
            ) RETURNS boolean
            LANGUAGE plpgsql
            VOLATILE
            SECURITY DEFINER
            SET search_path = pg_catalog
            SET row_security = off
            AS $function$
            DECLARE
                locked_session_id bigint;
                locked_inject_id bigint;
                requested_tenant_id uuid;
                requested_user_id bigint;
            BEGIN
                -- The owning migration role already has unrestricted table authority.
                -- Keeping that path permits trusted owner-side domain tests and maintenance
                -- without granting any additional runtime capability.
                IF pg_has_role(
                    session_user,
                    (SELECT relation.relowner FROM pg_catalog.pg_class relation
                     WHERE relation.oid = 'public.ttx_sessions'::pg_catalog.regclass),
                    'USAGE'
                ) THEN
                    SELECT session.id INTO locked_session_id
                    FROM public.ttx_sessions session
                    WHERE session.id = requested_session_id
                      AND session.status = 'in_progress'
                    FOR UPDATE;

                    IF locked_session_id IS NULL THEN
                        RETURN false;
                    END IF;

                    SELECT inject.id INTO locked_inject_id
                    FROM public.ttx_session_injects inject
                    WHERE inject.id = requested_inject_id
                      AND inject.session_id = requested_session_id
                      AND inject.status = 'active'
                    FOR UPDATE;

                    RETURN locked_inject_id IS NOT NULL;
                END IF;

                IF NULLIF(pg_catalog.current_setting('app.role', true), '') IS DISTINCT FROM 'user' THEN
                    RETURN false;
                END IF;

                requested_tenant_id := NULLIF(pg_catalog.current_setting('app.tenant_id', true), '')::uuid;
                requested_user_id := NULLIF(pg_catalog.current_setting('app.user_id', true), '')::bigint;

                IF requested_tenant_id IS NULL OR requested_user_id IS NULL THEN
                    RETURN false;
                END IF;

                SELECT session.id INTO locked_session_id
                FROM public.ttx_sessions session
                JOIN public.users actor
                  ON actor.id = requested_user_id
                 AND actor.tenant_id = session.tenant_id
                WHERE session.id = requested_session_id
                  AND session.tenant_id = requested_tenant_id
                  AND session.status = 'in_progress'
                  AND actor.role = 'user'
                  AND actor.is_active
                  AND actor.deleted_at IS NULL
                  AND public.ttx_runtime_has_entitlement(session.tenant_id)
                  AND EXISTS (
                      SELECT 1
                      FROM public.ttx_session_participants participant
                      JOIN public.ttx_session_teams team
                        ON team.id = participant.team_id
                       AND team.session_id = participant.session_id
                       AND team.tenant_id = participant.tenant_id
                      WHERE participant.tenant_id = session.tenant_id
                        AND participant.session_id = session.id
                        AND participant.user_id = requested_user_id
                        AND participant.team_id IS NOT NULL
                  )
                FOR UPDATE OF session;

                IF locked_session_id IS NULL THEN
                    RETURN false;
                END IF;

                SELECT inject.id INTO locked_inject_id
                FROM public.ttx_session_injects inject
                WHERE inject.id = requested_inject_id
                  AND inject.tenant_id = requested_tenant_id
                  AND inject.session_id = locked_session_id
                  AND inject.status = 'active'
                FOR UPDATE;

                RETURN locked_inject_id IS NOT NULL;
            END;
            $function$
        SQL);

        DB::statement('ALTER FUNCTION public.lock_ttx_active_inject_for_response(bigint, bigint) OWNER TO CURRENT_USER');
        DB::statement('REVOKE ALL ON FUNCTION public.lock_ttx_active_inject_for_response(bigint, bigint) FROM PUBLIC');
        DB::statement('GRANT EXECUTE ON FUNCTION public.lock_ttx_active_inject_for_response(bigint, bigint) TO awareness_app');
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS public.lock_ttx_active_inject_for_response(bigint, bigint)');
    }
};
