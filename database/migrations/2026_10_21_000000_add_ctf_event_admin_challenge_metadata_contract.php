<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->assertRequiredRolesExist();

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.ctf_event_admin_challenge_metadata(requested_event_id bigint)
            RETURNS TABLE (
                event_challenge_id bigint,
                title varchar,
                category varchar,
                difficulty varchar,
                "position" integer,
                points_snapshot integer
            )
            LANGUAGE plpgsql
            STABLE
            SECURITY DEFINER
            SET search_path = pg_catalog, public
            SET row_security = off
            AS $function$
            DECLARE
                actor_tenant_id uuid;
                actor_user_id bigint;
            BEGIN
                BEGIN
                    actor_tenant_id := NULLIF(pg_catalog.current_setting('app.tenant_id', true), '')::uuid;
                    actor_user_id := NULLIF(pg_catalog.current_setting('app.user_id', true), '')::bigint;
                EXCEPTION WHEN invalid_text_representation THEN
                    RETURN;
                END;

                IF actor_tenant_id IS NULL
                   OR actor_user_id IS NULL
                   OR NULLIF(pg_catalog.current_setting('app.role', true), '') IS DISTINCT FROM 'tenant_admin'
                   OR NOT EXISTS (
                       SELECT 1
                       FROM public.users actor
                       WHERE actor.id = actor_user_id
                         AND actor.tenant_id = actor_tenant_id
                         AND actor.role = 'tenant_admin'
                         AND actor.is_active IS TRUE
                         AND actor.deleted_at IS NULL
                   )
                   OR NOT EXISTS (
                       SELECT 1
                       FROM public.ctf_events event
                       WHERE event.id = requested_event_id
                         AND event.tenant_id = actor_tenant_id
                   ) THEN
                    RETURN;
                END IF;

                RETURN QUERY
                SELECT event_challenge.id,
                       version.title,
                       version.category,
                       version.difficulty,
                       event_challenge.position,
                       event_challenge.points_snapshot
                FROM public.ctf_event_challenges event_challenge
                JOIN public.ctf_challenge_versions version
                  ON version.id = event_challenge.challenge_version_id
                 AND version.challenge_id = event_challenge.challenge_id
                WHERE event_challenge.event_id = requested_event_id
                  AND event_challenge.tenant_id = actor_tenant_id
                ORDER BY event_challenge.position, event_challenge.id;
            END;
            $function$;
            SQL);

        DB::statement('REVOKE ALL ON FUNCTION public.ctf_event_admin_challenge_metadata(bigint) FROM PUBLIC, awareness_app, awareness_ctf_authoring, awareness_ctf_grader');
        DB::statement('GRANT EXECUTE ON FUNCTION public.ctf_event_admin_challenge_metadata(bigint) TO awareness_app');
    }

    public function down(): void
    {
        DB::statement('REVOKE ALL ON FUNCTION public.ctf_event_admin_challenge_metadata(bigint) FROM PUBLIC, awareness_app, awareness_ctf_authoring, awareness_ctf_grader');
        DB::statement('DROP FUNCTION IF EXISTS public.ctf_event_admin_challenge_metadata(bigint)');
    }

    private function assertRequiredRolesExist(): void
    {
        foreach (['awareness_app', 'awareness_ctf_authoring', 'awareness_ctf_grader'] as $role) {
            $exists = DB::selectOne('SELECT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = ?) AS present', [$role]);
            if (! $exists?->present) {
                throw new LogicException("Required PostgreSQL role [{$role}] is missing.");
            }
        }
    }
};
