<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->assertRequiredRolesExist();
        $this->createEligibilityFunction();
        $this->createGradingFunctions();
        $this->createRuntimeFunctions();
        $this->applyLeastPrivilegeGrants();
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS public.ctf_event_learner_detail(bigint)');
        DB::statement('DROP FUNCTION IF EXISTS public.ctf_event_learner_list()');
        DB::statement('DROP FUNCTION IF EXISTS public.ctf_event_record_grade(bigint,boolean,text)');
        DB::statement('DROP FUNCTION IF EXISTS public.ctf_event_pinned_verifier(bigint)');
        DB::statement('DROP FUNCTION IF EXISTS public.ctf_event_lock_submission(bigint)');
        DB::statement('DROP FUNCTION IF EXISTS public.ctf_event_actor_eligible(uuid,bigint)');
    }

    private function createEligibilityFunction(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.ctf_event_actor_eligible(requested_tenant_id uuid, requested_event_id bigint)
            RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public SET row_security = off AS $function$
                WITH current_subscription AS (
                    SELECT package.features
                    FROM public.subscriptions subscription
                    JOIN public.packages package ON package.id = subscription.package_id
                    WHERE subscription.tenant_id = requested_tenant_id
                      AND subscription.status = 'active'
                      AND (subscription.started_at IS NULL OR subscription.started_at <= pg_catalog.statement_timestamp())
                      AND (subscription.ends_at IS NULL OR subscription.ends_at > pg_catalog.statement_timestamp())
                    ORDER BY subscription.started_at DESC NULLS LAST, subscription.id DESC
                    LIMIT 1
                )
                SELECT requested_tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                  AND NULLIF(current_setting('app.role', true), '') = 'user'
                  AND EXISTS (
                      SELECT 1
                      FROM public.users actor
                      JOIN public.ctf_event_participants participant
                        ON participant.tenant_id = actor.tenant_id
                       AND participant.user_id = actor.id
                       AND participant.event_id = requested_event_id
                      WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                        AND actor.tenant_id = requested_tenant_id
                        AND actor.role = 'user'
                        AND actor.is_active IS TRUE
                        AND actor.deleted_at IS NULL
                  )
                  AND COALESCE(
                      (SELECT pg_catalog.jsonb_exists(current_subscription.features::jsonb, 'ctf') FROM current_subscription),
                      false
                  )
                  AND NOT EXISTS (
                      SELECT 1
                      FROM public.user_feature_access feature_access
                      WHERE feature_access.tenant_id = requested_tenant_id
                        AND feature_access.user_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                        AND feature_access.feature_key = 'ctf'
                        AND feature_access.is_allowed IS FALSE
                  )
            $function$;
        SQL);
    }

    private function createGradingFunctions(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.ctf_event_lock_submission(requested_event_challenge_id bigint)
            RETURNS jsonb LANGUAGE plpgsql VOLATILE SECURITY DEFINER
            SET search_path = pg_catalog, public SET row_security = off AS $function$
            DECLARE
                actor_tenant_id uuid := NULLIF(current_setting('app.tenant_id', true), '')::uuid;
                actor_user_id bigint := NULLIF(current_setting('app.user_id', true), '')::bigint;
                target_tenant_id uuid;
                target_event_id bigint;
                locked_event public.ctf_events%ROWTYPE;
                locked_challenge public.ctf_event_challenges%ROWTYPE;
                locked_participant public.ctf_event_participants%ROWTYPE;
                locked_team public.ctf_event_teams%ROWTYPE;
                membership_team_id bigint;
                existing_solve_id bigint;
                checked_at timestamptz := pg_catalog.clock_timestamp();
                previous_status text;
            BEGIN
                IF actor_tenant_id IS NULL OR actor_user_id IS NULL
                   OR NULLIF(current_setting('app.role', true), '') <> 'user' THEN
                    RETURN pg_catalog.jsonb_build_object('status', 'access_denied');
                END IF;

                SELECT challenge.tenant_id, challenge.event_id
                  INTO target_tenant_id, target_event_id
                FROM public.ctf_event_challenges challenge
                WHERE challenge.id = requested_event_challenge_id;

                IF target_event_id IS NULL OR target_tenant_id IS DISTINCT FROM actor_tenant_id THEN
                    RETURN pg_catalog.jsonb_build_object('status', 'access_denied');
                END IF;

                SELECT * INTO locked_event
                FROM public.ctf_events event
                WHERE event.id = target_event_id AND event.tenant_id = actor_tenant_id
                FOR UPDATE;
                IF NOT FOUND THEN
                    RETURN pg_catalog.jsonb_build_object('status', 'access_denied');
                END IF;

                IF locked_event.status IN ('scheduled', 'active') AND checked_at >= locked_event.ends_at THEN
                    previous_status := locked_event.status;
                    UPDATE public.ctf_events
                    SET status = 'completed', completed_at = checked_at, updated_at = checked_at
                    WHERE id = locked_event.id;
                    INSERT INTO public.audit_logs (tenant_id, actor_user_id, action, subject_type, subject_id, properties, created_at)
                    VALUES (locked_event.tenant_id, actor_user_id, 'ctf.event.completed', 'App\Models\CtfEvent', locked_event.id::text,
                        pg_catalog.jsonb_build_object('from', previous_status), checked_at);
                    RETURN pg_catalog.jsonb_build_object('status', 'unavailable');
                END IF;
                IF locked_event.status IN ('draft', 'completed', 'cancelled') OR checked_at < locked_event.starts_at THEN
                    RETURN pg_catalog.jsonb_build_object('status', 'unavailable');
                END IF;
                IF locked_event.status = 'scheduled' THEN
                    UPDATE public.ctf_events
                    SET status = 'active', activated_at = checked_at, updated_at = checked_at
                    WHERE id = locked_event.id;
                    INSERT INTO public.audit_logs (tenant_id, actor_user_id, action, subject_type, subject_id, properties, created_at)
                    VALUES (locked_event.tenant_id, actor_user_id, 'ctf.event.activated', 'App\Models\CtfEvent', locked_event.id::text,
                        pg_catalog.jsonb_build_object('from', 'scheduled'), checked_at);
                    locked_event.status := 'active';
                    locked_event.activated_at := checked_at;
                END IF;
                IF locked_event.status <> 'active' THEN
                    RETURN pg_catalog.jsonb_build_object('status', 'unavailable');
                END IF;

                SELECT * INTO locked_challenge
                FROM public.ctf_event_challenges challenge
                WHERE challenge.id = requested_event_challenge_id
                  AND challenge.event_id = locked_event.id
                  AND challenge.tenant_id = locked_event.tenant_id
                FOR UPDATE;
                IF NOT FOUND THEN
                    RETURN pg_catalog.jsonb_build_object('status', 'access_denied');
                END IF;

                SELECT * INTO locked_participant
                FROM public.ctf_event_participants participant
                WHERE participant.event_id = locked_event.id
                  AND participant.tenant_id = locked_event.tenant_id
                  AND participant.user_id = actor_user_id
                FOR UPDATE;
                IF NOT FOUND OR NOT public.ctf_event_actor_eligible(locked_event.tenant_id, locked_event.id) THEN
                    RETURN pg_catalog.jsonb_build_object('status', 'access_denied');
                END IF;

                IF locked_event.mode = 'team' THEN
                    SELECT member.team_id INTO membership_team_id
                    FROM public.ctf_event_team_members member
                    WHERE member.event_id = locked_event.id
                      AND member.tenant_id = locked_event.tenant_id
                      AND member.participant_id = locked_participant.id;
                    IF membership_team_id IS NULL THEN
                        RETURN pg_catalog.jsonb_build_object('status', 'access_denied');
                    END IF;
                    SELECT * INTO locked_team
                    FROM public.ctf_event_teams team
                    WHERE team.id = membership_team_id
                      AND team.event_id = locked_event.id
                      AND team.tenant_id = locked_event.tenant_id
                    FOR UPDATE;
                    IF NOT FOUND THEN
                        RETURN pg_catalog.jsonb_build_object('status', 'access_denied');
                    END IF;
                    PERFORM 1
                    FROM public.ctf_event_team_members member
                    WHERE member.event_id = locked_event.id
                      AND member.team_id = locked_team.id
                      AND member.participant_id = locked_participant.id
                    FOR UPDATE;
                    IF NOT FOUND THEN
                        RETURN pg_catalog.jsonb_build_object('status', 'access_denied');
                    END IF;
                ELSE
                    membership_team_id := NULL;
                END IF;

                SELECT solve.id INTO existing_solve_id
                FROM public.ctf_event_solves solve
                WHERE solve.event_id = locked_event.id
                  AND solve.event_challenge_id = locked_challenge.id
                  AND ((locked_event.mode = 'individual' AND solve.participant_id = locked_participant.id AND solve.team_id IS NULL)
                    OR (locked_event.mode = 'team' AND solve.team_id = membership_team_id AND solve.participant_id IS NULL))
                FOR UPDATE;

                IF existing_solve_id IS NOT NULL THEN
                    RETURN pg_catalog.jsonb_build_object('status', 'already_solved', 'solve_id', existing_solve_id);
                END IF;

                PERFORM set_config('app.ctf_event_id', locked_event.id::text, true);
                PERFORM set_config('app.ctf_event_challenge_id', locked_challenge.id::text, true);
                PERFORM set_config('app.ctf_event_participant_id', locked_participant.id::text, true);
                PERFORM set_config('app.ctf_event_team_id', COALESCE(membership_team_id::text, ''), true);

                RETURN pg_catalog.jsonb_build_object(
                    'status', 'playable',
                    'tenant_id', locked_event.tenant_id,
                    'event_id', locked_event.id,
                    'event_challenge_id', locked_challenge.id,
                    'participant_id', locked_participant.id,
                    'actor_user_id', actor_user_id,
                    'team_id', membership_team_id,
                    'challenge_version_id', locked_challenge.challenge_version_id,
                    'points_snapshot', locked_challenge.points_snapshot
                );
            END;
            $function$;
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.ctf_event_pinned_verifier(requested_event_challenge_id bigint)
            RETURNS TABLE (
                challenge_version_id bigint,
                verifier_algorithm text,
                normalization_version text,
                verification_key_version integer,
                requires_rekey boolean,
                verifier_hex text
            ) LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public SET row_security = off AS $function$
                SELECT version.id,
                       verifier.verifier_algorithm::text,
                       verifier.normalization_version::text,
                       verifier.verification_key_version,
                       verifier.requires_rekey,
                       pg_catalog.encode(verifier.verifier, 'hex')
                FROM public.ctf_event_challenges event_challenge
                JOIN public.ctf_challenge_versions version
                  ON version.id = event_challenge.challenge_version_id
                 AND version.challenge_id = event_challenge.challenge_id
                JOIN public.ctf_challenge_version_verifiers verifier
                  ON verifier.challenge_version_id = version.id
                WHERE event_challenge.id = requested_event_challenge_id
                  AND event_challenge.id = NULLIF(current_setting('app.ctf_event_challenge_id', true), '')::bigint
                  AND event_challenge.event_id = NULLIF(current_setting('app.ctf_event_id', true), '')::bigint
                  AND version.state IN ('published', 'retired')
            $function$;
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.ctf_event_record_grade(
                requested_event_challenge_id bigint,
                was_correct boolean,
                requested_grading_version text
            ) RETURNS jsonb LANGUAGE plpgsql VOLATILE SECURITY DEFINER
            SET search_path = pg_catalog, public SET row_security = off AS $function$
            DECLARE
                actor_tenant_id uuid := NULLIF(current_setting('app.tenant_id', true), '')::uuid;
                actor_user_id bigint := NULLIF(current_setting('app.user_id', true), '')::bigint;
                locked_event_id bigint := NULLIF(current_setting('app.ctf_event_id', true), '')::bigint;
                locked_participant_id bigint := NULLIF(current_setting('app.ctf_event_participant_id', true), '')::bigint;
                locked_team_id bigint := NULLIF(current_setting('app.ctf_event_team_id', true), '')::bigint;
                event_mode text;
                snapshot_points integer;
                attempt_id bigint;
                solve_id bigint;
                evidence_time timestamptz := pg_catalog.clock_timestamp();
            BEGIN
                IF requested_grading_version IS NULL OR requested_grading_version = '' OR char_length(requested_grading_version) > 32
                   OR requested_event_challenge_id IS DISTINCT FROM NULLIF(current_setting('app.ctf_event_challenge_id', true), '')::bigint THEN
                    RAISE EXCEPTION 'Invalid CTF Event grading context.' USING ERRCODE = '42501';
                END IF;

                SELECT event.mode, challenge.points_snapshot
                  INTO event_mode, snapshot_points
                FROM public.ctf_events event
                JOIN public.ctf_event_challenges challenge
                  ON challenge.event_id = event.id AND challenge.tenant_id = event.tenant_id
                JOIN public.ctf_event_participants participant
                  ON participant.event_id = event.id AND participant.tenant_id = event.tenant_id
                WHERE event.id = locked_event_id
                  AND event.tenant_id = actor_tenant_id
                  AND event.status = 'active'
                  AND challenge.id = requested_event_challenge_id
                  AND participant.id = locked_participant_id
                  AND participant.user_id = actor_user_id;
                IF event_mode IS NULL THEN
                    RAISE EXCEPTION 'Invalid CTF Event grading context.' USING ERRCODE = '42501';
                END IF;
                IF event_mode = 'team' AND NOT EXISTS (
                    SELECT 1 FROM public.ctf_event_team_members member
                    WHERE member.event_id = locked_event_id
                      AND member.participant_id = locked_participant_id
                      AND member.team_id = locked_team_id
                ) THEN
                    RAISE EXCEPTION 'Invalid CTF Event Team context.' USING ERRCODE = '42501';
                END IF;

                SELECT solve.id INTO solve_id
                FROM public.ctf_event_solves solve
                WHERE solve.event_id = locked_event_id
                  AND solve.event_challenge_id = requested_event_challenge_id
                  AND ((event_mode = 'individual' AND solve.participant_id = locked_participant_id AND solve.team_id IS NULL)
                    OR (event_mode = 'team' AND solve.team_id = locked_team_id AND solve.participant_id IS NULL));
                IF solve_id IS NOT NULL THEN
                    RETURN pg_catalog.jsonb_build_object('status', 'already_solved', 'solve_id', solve_id);
                END IF;

                INSERT INTO public.ctf_event_attempts (
                    tenant_id, event_id, event_challenge_id, participant_id, actor_user_id,
                    team_id, outcome, submitted_at, grading_version, created_at, updated_at
                ) VALUES (
                    actor_tenant_id, locked_event_id, requested_event_challenge_id, locked_participant_id, actor_user_id,
                    locked_team_id, CASE WHEN was_correct THEN 'correct' ELSE 'incorrect' END,
                    evidence_time, requested_grading_version, evidence_time, evidence_time
                ) RETURNING id INTO attempt_id;

                IF NOT was_correct THEN
                    RETURN pg_catalog.jsonb_build_object('status', 'incorrect', 'attempt_id', attempt_id);
                END IF;

                INSERT INTO public.ctf_event_solves (
                    tenant_id, event_id, event_challenge_id, participant_id, team_id,
                    solved_by_user_id, winning_attempt_id, awarded_points_snapshot,
                    solved_at, grading_version, provenance, created_at, updated_at
                ) VALUES (
                    actor_tenant_id, locked_event_id, requested_event_challenge_id,
                    CASE WHEN event_mode = 'individual' THEN locked_participant_id ELSE NULL END,
                    CASE WHEN event_mode = 'team' THEN locked_team_id ELSE NULL END,
                    actor_user_id, attempt_id, snapshot_points, evidence_time,
                    requested_grading_version, 'authoritative_event_runtime', evidence_time, evidence_time
                ) RETURNING id INTO solve_id;

                INSERT INTO public.audit_logs (tenant_id, actor_user_id, action, subject_type, subject_id, properties, created_at)
                VALUES (
                    actor_tenant_id, actor_user_id, 'ctf.event.solve.created', 'App\Models\CtfEventSolve', solve_id::text,
                    pg_catalog.jsonb_build_object(
                        'event_id', locked_event_id,
                        'event_challenge_id', requested_event_challenge_id,
                        'participant_id', CASE WHEN event_mode = 'individual' THEN locked_participant_id ELSE NULL END,
                        'team_id', CASE WHEN event_mode = 'team' THEN locked_team_id ELSE NULL END,
                        'solved_by_user_id', actor_user_id,
                        'awarded_points_snapshot', snapshot_points
                    ), evidence_time
                );

                RETURN pg_catalog.jsonb_build_object('status', 'solved', 'attempt_id', attempt_id, 'solve_id', solve_id);
            END;
            $function$;
        SQL);
    }

    private function createRuntimeFunctions(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.ctf_event_learner_list()
            RETURNS jsonb LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public SET row_security = off AS $function$
                SELECT COALESCE(pg_catalog.jsonb_agg(item.payload ORDER BY item.starts_at, item.event_id), '[]'::jsonb)
                FROM (
                    SELECT event.starts_at, event.id AS event_id,
                           pg_catalog.jsonb_build_object(
                               'id', event.id,
                               'title', event.title,
                               'mode', event.mode,
                               'status', CASE
                                   WHEN event.status IN ('cancelled', 'completed') THEN event.status
                                   WHEN pg_catalog.statement_timestamp() >= event.ends_at THEN 'completed'
                                   WHEN pg_catalog.statement_timestamp() >= event.starts_at THEN 'active'
                                   ELSE 'scheduled'
                               END,
                               'starts_at', event.starts_at,
                               'ends_at', event.ends_at,
                               'team', CASE WHEN event.mode = 'team' THEN pg_catalog.jsonb_build_object('id', team.id, 'name', team.name) ELSE NULL END,
                               'challenge_count', (SELECT count(*) FROM public.ctf_event_challenges challenge WHERE challenge.event_id = event.id),
                               'solved_count', (SELECT count(*) FROM public.ctf_event_solves solve
                                   WHERE solve.event_id = event.id
                                     AND ((event.mode = 'individual' AND solve.participant_id = participant.id)
                                       OR (event.mode = 'team' AND solve.team_id = team.id)))
                           ) AS payload
                    FROM public.ctf_events event
                    JOIN public.ctf_event_participants participant
                      ON participant.event_id = event.id AND participant.tenant_id = event.tenant_id
                     AND participant.user_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                    LEFT JOIN public.ctf_event_team_members member
                      ON member.event_id = event.id AND member.participant_id = participant.id
                    LEFT JOIN public.ctf_event_teams team
                      ON team.id = member.team_id AND team.event_id = event.id
                    WHERE event.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                      AND event.status <> 'draft'
                      AND public.ctf_event_actor_eligible(event.tenant_id, event.id)
                ) item
            $function$;
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.ctf_event_learner_detail(requested_event_id bigint)
            RETURNS jsonb LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public SET row_security = off AS $function$
                SELECT pg_catalog.jsonb_build_object(
                    'id', event.id,
                    'title', event.title,
                    'mode', event.mode,
                    'status', CASE
                        WHEN event.status IN ('cancelled', 'completed') THEN event.status
                        WHEN pg_catalog.statement_timestamp() >= event.ends_at THEN 'completed'
                        WHEN pg_catalog.statement_timestamp() >= event.starts_at THEN 'active'
                        ELSE 'scheduled'
                    END,
                    'starts_at', event.starts_at,
                    'ends_at', event.ends_at,
                    'server_now', pg_catalog.statement_timestamp(),
                    'team', CASE WHEN event.mode = 'team' THEN pg_catalog.jsonb_build_object('id', team.id, 'name', team.name) ELSE NULL END,
                    'challenges', COALESCE((
                        SELECT pg_catalog.jsonb_agg(pg_catalog.jsonb_build_object(
                            'id', event_challenge.id,
                            'title', version.title,
                            'description', version.description,
                            'category', version.category,
                            'difficulty', version.difficulty,
                            'points_snapshot', event_challenge.points_snapshot,
                            'solved', EXISTS (
                                SELECT 1 FROM public.ctf_event_solves solve
                                WHERE solve.event_id = event.id
                                  AND solve.event_challenge_id = event_challenge.id
                                  AND ((event.mode = 'individual' AND solve.participant_id = participant.id)
                                    OR (event.mode = 'team' AND solve.team_id = team.id))
                            )
                        ) ORDER BY event_challenge.position)
                        FROM public.ctf_event_challenges event_challenge
                        JOIN public.ctf_challenge_versions version
                          ON version.id = event_challenge.challenge_version_id
                         AND version.challenge_id = event_challenge.challenge_id
                        WHERE event_challenge.event_id = event.id
                          AND version.state IN ('published', 'retired')
                    ), '[]'::jsonb)
                )
                FROM public.ctf_events event
                JOIN public.ctf_event_participants participant
                  ON participant.event_id = event.id AND participant.tenant_id = event.tenant_id
                 AND participant.user_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                LEFT JOIN public.ctf_event_team_members member
                  ON member.event_id = event.id AND member.participant_id = participant.id
                LEFT JOIN public.ctf_event_teams team
                  ON team.id = member.team_id AND team.event_id = event.id
                WHERE event.id = requested_event_id
                  AND event.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                  AND event.status <> 'draft'
                  AND public.ctf_event_actor_eligible(event.tenant_id, event.id)
            $function$;
        SQL);
    }

    private function applyLeastPrivilegeGrants(): void
    {
        $functions = [
            'ctf_event_actor_eligible(uuid,bigint)',
            'ctf_event_lock_submission(bigint)',
            'ctf_event_pinned_verifier(bigint)',
            'ctf_event_record_grade(bigint,boolean,text)',
            'ctf_event_learner_list()',
            'ctf_event_learner_detail(bigint)',
        ];
        foreach ($functions as $function) {
            DB::statement("REVOKE ALL ON FUNCTION public.{$function} FROM PUBLIC, awareness_app, awareness_ctf_authoring, awareness_ctf_grader");
        }

        DB::statement('GRANT EXECUTE ON FUNCTION public.ctf_event_lock_submission(bigint), public.ctf_event_pinned_verifier(bigint), public.ctf_event_record_grade(bigint,boolean,text) TO awareness_ctf_grader');
        DB::statement('GRANT EXECUTE ON FUNCTION public.ctf_event_learner_list(), public.ctf_event_learner_detail(bigint) TO awareness_app');
    }

    private function assertRequiredRolesExist(): void
    {
        foreach (['awareness_app', 'awareness_ctf_authoring', 'awareness_ctf_grader'] as $role) {
            $exists = DB::selectOne('SELECT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = ?) AS present', [$role]);
            if (! $exists || ! $exists->present) {
                throw new RuntimeException("Required database role [{$role}] is missing. Run ctf:provision-db-roles first.");
            }
        }
    }
};
