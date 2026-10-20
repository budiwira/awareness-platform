<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->assertRequiredRolesExist();

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.ctf_event_completed_review(
                requested_event_id bigint,
                requested_event_challenge_id bigint
            ) RETURNS jsonb
            LANGUAGE plpgsql
            STABLE
            SECURITY DEFINER
            SET search_path = pg_catalog, public
            SET row_security = off
            AS $function$
            DECLARE
                actor_tenant_id uuid;
                actor_user_id bigint;
                pinned_version_id bigint;
                review_row record;
            BEGIN
                BEGIN
                    actor_tenant_id := NULLIF(pg_catalog.current_setting('app.tenant_id', true), '')::uuid;
                    actor_user_id := NULLIF(pg_catalog.current_setting('app.user_id', true), '')::bigint;
                EXCEPTION WHEN invalid_text_representation THEN
                    RETURN pg_catalog.jsonb_build_object('status', 'access_denied');
                END;

                IF actor_tenant_id IS NULL OR actor_user_id IS NULL
                   OR NULLIF(pg_catalog.current_setting('app.role', true), '') IS DISTINCT FROM 'user' THEN
                    RETURN pg_catalog.jsonb_build_object('status', 'access_denied');
                END IF;

                SELECT event_challenge.challenge_version_id
                  INTO pinned_version_id
                FROM public.ctf_events event
                JOIN public.ctf_event_challenges event_challenge
                  ON event_challenge.event_id = event.id
                 AND event_challenge.tenant_id = event.tenant_id
                JOIN public.ctf_challenge_versions version
                  ON version.id = event_challenge.challenge_version_id
                 AND version.challenge_id = event_challenge.challenge_id
                WHERE event.id = requested_event_id
                  AND event.tenant_id = actor_tenant_id
                  AND event.status = 'completed'
                  AND event_challenge.id = requested_event_challenge_id
                  AND version.state IN ('published', 'retired')
                  AND public.ctf_event_actor_eligible(event.tenant_id, event.id);

                IF NOT FOUND THEN
                    RETURN pg_catalog.jsonb_build_object('status', 'access_denied');
                END IF;

                SELECT review.solution_explanation_html,
                       review.security_concept_html,
                       review.common_mistakes_html,
                       review.remediation_html
                  INTO review_row
                FROM public.ctf_challenge_version_reviews review
                WHERE review.challenge_version_id = pinned_version_id;

                IF NOT FOUND THEN
                    RETURN pg_catalog.jsonb_build_object(
                        'status', 'available',
                        'review_available', false
                    );
                END IF;

                RETURN pg_catalog.jsonb_build_object(
                    'status', 'available',
                    'review_available', true,
                    'solution_explanation_html', review_row.solution_explanation_html,
                    'security_concept_html', review_row.security_concept_html,
                    'common_mistakes_html', review_row.common_mistakes_html,
                    'remediation_html', review_row.remediation_html
                );
            END;
            $function$;
            SQL);

        DB::statement('REVOKE ALL ON FUNCTION public.ctf_event_completed_review(bigint,bigint) FROM PUBLIC, awareness_app, awareness_ctf_authoring, awareness_ctf_grader');
        DB::statement('GRANT EXECUTE ON FUNCTION public.ctf_event_completed_review(bigint,bigint) TO awareness_app');
    }

    public function down(): void
    {
        DB::statement('REVOKE ALL ON FUNCTION public.ctf_event_completed_review(bigint,bigint) FROM PUBLIC, awareness_app, awareness_ctf_authoring, awareness_ctf_grader');
        DB::statement('DROP FUNCTION IF EXISTS public.ctf_event_completed_review(bigint,bigint)');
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
