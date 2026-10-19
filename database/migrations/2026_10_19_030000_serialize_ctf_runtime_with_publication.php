<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->replaceRevealFunction(true);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.ctf_lock_current_grading_version(requested_challenge_id bigint)
            RETURNS bigint
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, public
            SET row_security = off
            AS $function$
            DECLARE
                current_version_id bigint;
            BEGIN
                SELECT challenge.current_published_version_id
                INTO current_version_id
                FROM public.ctf_challenges challenge
                WHERE challenge.id = requested_challenge_id
                  AND challenge.lifecycle_state = 'active'
                  AND challenge.is_active IS TRUE
                  AND challenge.status = 'published'
                FOR UPDATE OF challenge;

                RETURN current_version_id;
            END;
            $function$;

            REVOKE ALL ON FUNCTION public.ctf_lock_current_grading_version(bigint) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION public.ctf_lock_current_grading_version(bigint) TO awareness_ctf_grader;
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS public.ctf_lock_current_grading_version(bigint)');
        $this->replaceRevealFunction(false);
    }

    private function replaceRevealFunction(bool $lockChallenge): void
    {
        $rowLock = $lockChallenge ? 'FOR UPDATE OF challenge' : '';

        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION public.reveal_ctf_hint(requested_challenge_id bigint, requested_version_id bigint, requested_hint_id bigint)
            RETURNS jsonb
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, public
            SET row_security = off
            AS \$function\$
            DECLARE
                actor_tenant_id uuid;
                actor_user_id bigint;
                challenge_row record;
                hint_row record;
                incorrect_attempts integer;
                unlock_id bigint;
                unlocked_at timestamptz;
                created boolean := false;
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
                       SELECT 1 FROM public.users actor
                       WHERE actor.id = actor_user_id
                         AND actor.tenant_id = actor_tenant_id
                         AND actor.role = 'user'
                         AND actor.is_active = true
                         AND actor.deleted_at IS NULL
                   ) THEN
                    RETURN pg_catalog.jsonb_build_object('status', 'access_denied');
                END IF;

                PERFORM pg_catalog.pg_advisory_xact_lock(public.ctf_actor_challenge_lock_key(actor_tenant_id, actor_user_id, requested_challenge_id));

                SELECT challenge.lifecycle_state, challenge.is_active, challenge.status, challenge.current_published_version_id
                INTO challenge_row
                FROM public.ctf_challenges challenge
                WHERE challenge.id = requested_challenge_id
                {$rowLock};

                IF NOT FOUND OR challenge_row.lifecycle_state <> 'active'
                   OR challenge_row.is_active IS NOT TRUE OR challenge_row.status <> 'published' THEN
                    RETURN pg_catalog.jsonb_build_object('status', 'unavailable');
                END IF;

                IF challenge_row.current_published_version_id IS DISTINCT FROM requested_version_id THEN
                    RETURN pg_catalog.jsonb_build_object('status', 'stale_version');
                END IF;

                SELECT hint.id, hint.position, hint.title, hint.body_html, hint.unlock_after_incorrect_attempts
                INTO hint_row
                FROM public.ctf_challenge_version_hints hint
                JOIN public.ctf_challenge_versions version ON version.id = hint.challenge_version_id
                WHERE hint.id = requested_hint_id
                  AND hint.challenge_version_id = requested_version_id
                  AND version.challenge_id = requested_challenge_id
                  AND version.state = 'published';

                IF NOT FOUND THEN
                    RETURN pg_catalog.jsonb_build_object('status', 'invalid_relation');
                END IF;

                IF EXISTS (
                    SELECT 1 FROM public.ctf_solves result
                    WHERE result.tenant_id = actor_tenant_id
                      AND result.user_id = actor_user_id
                      AND result.challenge_id = requested_challenge_id
                ) THEN
                    RETURN pg_catalog.jsonb_build_object('status', 'already_solved');
                END IF;

                IF hint_row.position > 1 AND NOT EXISTS (
                    SELECT 1
                    FROM public.ctf_challenge_version_hints previous_hint
                    JOIN public.ctf_hint_unlocks previous_unlock
                      ON previous_unlock.hint_id = previous_hint.id
                     AND previous_unlock.challenge_version_id = previous_hint.challenge_version_id
                    WHERE previous_hint.challenge_version_id = requested_version_id
                      AND previous_hint.position = hint_row.position - 1
                      AND previous_unlock.tenant_id = actor_tenant_id
                      AND previous_unlock.user_id = actor_user_id
                ) THEN
                    RETURN pg_catalog.jsonb_build_object('status', 'sequence_locked');
                END IF;

                SELECT count(*) INTO incorrect_attempts
                FROM public.ctf_attempts attempt
                WHERE attempt.tenant_id = actor_tenant_id
                  AND attempt.user_id = actor_user_id
                  AND attempt.challenge_version_id = requested_version_id
                  AND attempt.outcome = 'incorrect';

                IF incorrect_attempts < hint_row.unlock_after_incorrect_attempts THEN
                    RETURN pg_catalog.jsonb_build_object(
                        'status', 'threshold_not_met',
                        'incorrect_attempts', incorrect_attempts,
                        'required_incorrect_attempts', hint_row.unlock_after_incorrect_attempts
                    );
                END IF;

                INSERT INTO public.ctf_hint_unlocks
                    (tenant_id, user_id, challenge_id, challenge_version_id, hint_id, unlocked_at, created_at)
                VALUES
                    (actor_tenant_id, actor_user_id, requested_challenge_id, requested_version_id, requested_hint_id, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
                ON CONFLICT (tenant_id, user_id, challenge_version_id, hint_id) DO NOTHING
                RETURNING id, ctf_hint_unlocks.unlocked_at INTO unlock_id, unlocked_at;

                IF unlock_id IS NULL THEN
                    SELECT evidence.id, evidence.unlocked_at INTO unlock_id, unlocked_at
                    FROM public.ctf_hint_unlocks evidence
                    WHERE evidence.tenant_id = actor_tenant_id
                      AND evidence.user_id = actor_user_id
                      AND evidence.challenge_version_id = requested_version_id
                      AND evidence.hint_id = requested_hint_id;
                ELSE
                    created := true;
                END IF;

                RETURN pg_catalog.jsonb_build_object(
                    'status', CASE WHEN created THEN 'revealed' ELSE 'already_unlocked' END,
                    'unlock_id', unlock_id,
                    'hint_id', hint_row.id,
                    'position', hint_row.position,
                    'title', hint_row.title,
                    'body_html', hint_row.body_html,
                    'incorrect_attempts', incorrect_attempts,
                    'required_incorrect_attempts', hint_row.unlock_after_incorrect_attempts,
                    'unlocked_at', unlocked_at
                );
            END;
            \$function\$;

            REVOKE ALL ON FUNCTION public.reveal_ctf_hint(bigint, bigint, bigint) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION public.reveal_ctf_hint(bigint, bigint, bigint) TO awareness_app;
            SQL);
    }
};
