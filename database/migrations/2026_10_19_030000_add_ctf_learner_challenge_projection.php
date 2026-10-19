<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.ctf_learner_challenge_projection(requested_challenge_id bigint)
            RETURNS jsonb
            LANGUAGE plpgsql
            STABLE
            SECURITY DEFINER
            SET search_path = pg_catalog, public
            SET row_security = off
            AS $function$
            DECLARE
                actor_tenant_id uuid;
                actor_user_id bigint;
                result_row record;
                version_row record;
                attempt_count integer;
                incorrect_attempts integer;
                hint_projection jsonb;
            BEGIN
                BEGIN
                    actor_tenant_id := NULLIF(pg_catalog.current_setting('app.tenant_id', true), '')::uuid;
                    actor_user_id := NULLIF(pg_catalog.current_setting('app.user_id', true), '')::bigint;
                EXCEPTION WHEN invalid_text_representation THEN
                    RETURN pg_catalog.jsonb_build_object('status', 'access_denied');
                END;

                IF actor_tenant_id IS NULL OR actor_user_id IS NULL
                   OR NULLIF(pg_catalog.current_setting('app.role', true), '') IS DISTINCT FROM 'user'
                   OR NOT EXISTS (
                       SELECT 1
                       FROM public.users actor
                       WHERE actor.id = actor_user_id
                         AND actor.tenant_id = actor_tenant_id
                         AND actor.role = 'user'
                         AND actor.is_active = true
                         AND actor.deleted_at IS NULL
                   ) THEN
                    RETURN pg_catalog.jsonb_build_object('status', 'access_denied');
                END IF;

                SELECT result.id, result.challenge_version_id, result.awarded_points_snapshot, result.solved_at
                INTO result_row
                FROM public.ctf_solves result
                WHERE result.tenant_id = actor_tenant_id
                  AND result.user_id = actor_user_id
                  AND result.challenge_id = requested_challenge_id;

                IF FOUND THEN
                    SELECT version.id, version.version_number, version.title, version.description,
                           version.category, version.difficulty, version.points
                    INTO version_row
                    FROM public.ctf_challenge_versions version
                    WHERE version.id = result_row.challenge_version_id
                      AND version.challenge_id = requested_challenge_id;
                ELSE
                    SELECT version.id, version.version_number, version.title, version.description,
                           version.category, version.difficulty, version.points
                    INTO version_row
                    FROM public.ctf_challenges challenge
                    JOIN public.ctf_challenge_versions version
                      ON version.id = challenge.current_published_version_id
                    WHERE challenge.id = requested_challenge_id
                      AND challenge.lifecycle_state = 'active'
                      AND challenge.is_active IS TRUE
                      AND challenge.status = 'published'
                      AND version.state = 'published';
                END IF;

                IF NOT FOUND THEN
                    RETURN pg_catalog.jsonb_build_object('status', 'unavailable');
                END IF;

                SELECT count(*)::integer,
                       count(*) FILTER (WHERE attempt.outcome = 'incorrect')::integer
                INTO attempt_count, incorrect_attempts
                FROM public.ctf_attempts attempt
                WHERE attempt.tenant_id = actor_tenant_id
                  AND attempt.user_id = actor_user_id
                  AND attempt.challenge_version_id = version_row.id;

                SELECT COALESCE(pg_catalog.jsonb_agg(
                    pg_catalog.jsonb_build_object(
                        'id', hint.id,
                        'position', hint.position,
                        'title', hint.title,
                        'unlock_after_incorrect_attempts', hint.unlock_after_incorrect_attempts,
                        'unlocked', unlock.id IS NOT NULL,
                        'availability', CASE
                            WHEN unlock.id IS NOT NULL THEN 'revealed'
                            WHEN result_row.id IS NOT NULL THEN 'solved'
                            WHEN hint.position > 1 AND previous_unlock.id IS NULL THEN 'sequence_locked'
                            WHEN incorrect_attempts < hint.unlock_after_incorrect_attempts THEN 'threshold_locked'
                            ELSE 'available'
                        END,
                        'lock_reason', CASE
                            WHEN unlock.id IS NOT NULL THEN NULL
                            WHEN result_row.id IS NOT NULL THEN 'already_solved'
                            WHEN hint.position > 1 AND previous_unlock.id IS NULL THEN 'previous_hint_required'
                            WHEN incorrect_attempts < hint.unlock_after_incorrect_attempts THEN 'incorrect_attempt_threshold'
                            ELSE NULL
                        END
                    ) || CASE
                        WHEN unlock.id IS NOT NULL
                            THEN pg_catalog.jsonb_build_object('body_html', hint.body_html, 'unlocked_at', unlock.unlocked_at)
                        ELSE '{}'::jsonb
                    END
                    ORDER BY hint.position
                ), '[]'::jsonb)
                INTO hint_projection
                FROM public.ctf_challenge_version_hints hint
                LEFT JOIN public.ctf_hint_unlocks unlock
                  ON unlock.hint_id = hint.id
                 AND unlock.challenge_version_id = hint.challenge_version_id
                 AND unlock.tenant_id = actor_tenant_id
                 AND unlock.user_id = actor_user_id
                LEFT JOIN public.ctf_challenge_version_hints previous_hint
                  ON previous_hint.challenge_version_id = hint.challenge_version_id
                 AND previous_hint.position = hint.position - 1
                LEFT JOIN public.ctf_hint_unlocks previous_unlock
                  ON previous_unlock.hint_id = previous_hint.id
                 AND previous_unlock.challenge_version_id = hint.challenge_version_id
                 AND previous_unlock.tenant_id = actor_tenant_id
                 AND previous_unlock.user_id = actor_user_id
                WHERE hint.challenge_version_id = version_row.id;

                RETURN pg_catalog.jsonb_build_object(
                    'status', 'available',
                    'challenge_id', requested_challenge_id,
                    'challenge_version_id', version_row.id,
                    'version_number', version_row.version_number,
                    'title', version_row.title,
                    'description', version_row.description,
                    'category', version_row.category,
                    'difficulty', version_row.difficulty,
                    'points', version_row.points,
                    'attempt_count', attempt_count,
                    'incorrect_attempt_count', incorrect_attempts,
                    'solved', result_row.id IS NOT NULL,
                    'result_id', result_row.id,
                    'awarded_points_snapshot', result_row.awarded_points_snapshot,
                    'solved_at', result_row.solved_at,
                    'hints', hint_projection
                );
            END;
            $function$;

            REVOKE ALL ON FUNCTION public.ctf_learner_challenge_projection(bigint) FROM PUBLIC;
            REVOKE ALL ON FUNCTION public.ctf_learner_challenge_projection(bigint) FROM awareness_ctf_authoring, awareness_ctf_grader;
            GRANT EXECUTE ON FUNCTION public.ctf_learner_challenge_projection(bigint) TO awareness_app;
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS public.ctf_learner_challenge_projection(bigint)');
    }
};
