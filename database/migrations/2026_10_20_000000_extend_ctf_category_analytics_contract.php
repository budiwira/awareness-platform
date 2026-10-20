<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.ctf_tenant_analytics_projection()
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
                actor_role text;
                projection jsonb;
            BEGIN
                BEGIN
                    actor_tenant_id := NULLIF(pg_catalog.current_setting('app.tenant_id', true), '')::uuid;
                    actor_user_id := NULLIF(pg_catalog.current_setting('app.user_id', true), '')::bigint;
                    actor_role := NULLIF(pg_catalog.current_setting('app.role', true), '');
                EXCEPTION WHEN invalid_text_representation THEN
                    RETURN pg_catalog.jsonb_build_object('status', 'access_denied');
                END;

                IF actor_tenant_id IS NULL
                   OR actor_user_id IS NULL
                   OR actor_role IS DISTINCT FROM 'tenant_admin'
                   OR NOT EXISTS (
                       SELECT 1
                       FROM public.users actor
                       WHERE actor.id = actor_user_id
                         AND actor.tenant_id = actor_tenant_id
                         AND actor.role = 'tenant_admin'
                         AND actor.is_active IS TRUE
                         AND actor.deleted_at IS NULL
                   ) THEN
                    RETURN pg_catalog.jsonb_build_object('status', 'access_denied');
                END IF;

                WITH current_subscription AS (
                    SELECT package.features
                    FROM public.subscriptions subscription
                    JOIN public.packages package ON package.id = subscription.package_id
                    WHERE subscription.tenant_id = actor_tenant_id
                      AND subscription.status = 'active'
                      AND (subscription.started_at IS NULL OR subscription.started_at <= pg_catalog.statement_timestamp())
                      AND (subscription.ends_at IS NULL OR subscription.ends_at > pg_catalog.statement_timestamp())
                    ORDER BY subscription.started_at DESC NULLS LAST, subscription.id DESC
                    LIMIT 1
                ), tenant_entitlement AS (
                    SELECT COALESCE(
                        (SELECT pg_catalog.jsonb_exists(current_subscription.features::jsonb, 'ctf')
                         FROM current_subscription),
                        false
                    ) AS has_ctf
                ), eligible_learners AS (
                    SELECT learner.id
                    FROM public.users learner
                    CROSS JOIN tenant_entitlement entitlement
                    WHERE entitlement.has_ctf IS TRUE
                      AND learner.tenant_id = actor_tenant_id
                      AND learner.role = 'user'
                      AND learner.is_active IS TRUE
                      AND learner.deleted_at IS NULL
                      AND NOT EXISTS (
                          SELECT 1
                          FROM public.user_feature_access feature_access
                          WHERE feature_access.tenant_id = actor_tenant_id
                            AND feature_access.user_id = learner.id
                            AND feature_access.feature_key = 'ctf'
                            AND feature_access.is_allowed IS FALSE
                      )
                ), current_participants AS (
                    SELECT DISTINCT eligible.id
                    FROM eligible_learners eligible
                    JOIN public.ctf_attempts attempt
                      ON attempt.tenant_id = actor_tenant_id
                     AND attempt.user_id = eligible.id
                ), historical_results AS (
                    SELECT result.*
                    FROM public.ctf_solves result
                    WHERE result.tenant_id = actor_tenant_id
                ), attempted_pairs AS (
                    SELECT DISTINCT attempt.user_id, version.challenge_id
                    FROM public.ctf_attempts attempt
                    JOIN public.ctf_challenge_versions version
                      ON version.id = attempt.challenge_version_id
                    WHERE attempt.tenant_id = actor_tenant_id
                ), solved_attempted_pairs AS (
                    SELECT attempted.user_id, attempted.challenge_id
                    FROM attempted_pairs attempted
                    JOIN historical_results result
                      ON result.user_id = attempted.user_id
                     AND result.challenge_id = attempted.challenge_id
                ), exact_attempt_counts AS (
                    SELECT result.id AS result_id,
                           result.challenge_id,
                           result.challenge_version_id,
                           CASE
                               WHEN result.challenge_version_id IS NULL THEN NULL
                               ELSE (
                                   SELECT count(*)::bigint
                                   FROM public.ctf_attempts attempt
                                   WHERE attempt.tenant_id = result.tenant_id
                                     AND attempt.user_id = result.user_id
                                     AND attempt.challenge_version_id = result.challenge_version_id
                                     AND attempt.submitted_at <= result.solved_at
                               )
                           END AS attempt_count
                    FROM historical_results result
                ), challenge_ids AS (
                    SELECT challenge_id FROM attempted_pairs
                    UNION
                    SELECT challenge_id FROM historical_results
                ), challenge_metrics AS (
                    SELECT challenge_id.challenge_id,
                           challenge.title,
                           (SELECT count(*) FROM attempted_pairs attempted WHERE attempted.challenge_id = challenge_id.challenge_id)::bigint AS unique_attempted_learners,
                           (SELECT count(*) FROM solved_attempted_pairs solved WHERE solved.challenge_id = challenge_id.challenge_id)::bigint AS solved_attempted_pairs,
                           (SELECT avg(exact.attempt_count)::numeric FROM exact_attempt_counts exact WHERE exact.challenge_id = challenge_id.challenge_id AND exact.attempt_count > 0) AS average_attempts_to_solve,
                           (SELECT count(*) FROM exact_attempt_counts exact WHERE exact.challenge_id = challenge_id.challenge_id AND exact.attempt_count > 0)::bigint AS results_included,
                           (SELECT count(*) FROM exact_attempt_counts exact WHERE exact.challenge_id = challenge_id.challenge_id AND exact.challenge_version_id IS NOT NULL AND exact.attempt_count = 0)::bigint AS results_missing_attempt_evidence,
                           (SELECT count(*) FROM exact_attempt_counts exact WHERE exact.challenge_id = challenge_id.challenge_id AND exact.challenge_version_id IS NULL)::bigint AS results_missing_version_provenance
                    FROM challenge_ids challenge_id
                    JOIN public.ctf_challenges challenge ON challenge.id = challenge_id.challenge_id
                ), category_attempt_pairs AS (
                    SELECT DISTINCT attempt.user_id,
                           attempt.challenge_version_id,
                           version.category
                    FROM public.ctf_attempts attempt
                    JOIN public.ctf_challenge_versions version ON version.id = attempt.challenge_version_id
                    WHERE attempt.tenant_id = actor_tenant_id
                ), category_results AS (
                    SELECT result.id,
                           result.user_id,
                           result.challenge_version_id,
                           result.awarded_points_snapshot,
                           version.category,
                           (
                               SELECT count(*)::bigint
                               FROM public.ctf_attempts attempt
                               WHERE attempt.tenant_id = result.tenant_id
                                 AND attempt.user_id = result.user_id
                                 AND attempt.challenge_version_id = result.challenge_version_id
                                 AND attempt.submitted_at <= result.solved_at
                           ) AS attempt_count
                    FROM historical_results result
                    JOIN public.ctf_challenge_versions version ON version.id = result.challenge_version_id
                ), category_labels AS (
                    SELECT category FROM category_attempt_pairs
                    UNION
                    SELECT category FROM category_results
                ), category_metrics AS (
                    SELECT label.category,
                           (SELECT count(DISTINCT attempt.user_id) FROM category_attempt_pairs attempt WHERE attempt.category = label.category)::bigint AS unique_attempted_learners,
                           (SELECT count(*) FROM category_attempt_pairs attempt WHERE attempt.category = label.category)::bigint AS attempted_learner_versions,
                           (SELECT count(*) FROM category_results result WHERE result.category = label.category AND result.attempt_count > 0)::bigint AS solved_attempted_pairs,
                           (SELECT avg(result.attempt_count)::numeric FROM category_results result WHERE result.category = label.category AND result.attempt_count > 0) AS average_attempts_to_solve,
                           (SELECT count(*) FROM category_results result WHERE result.category = label.category)::bigint AS results_total,
                           (SELECT count(*) FROM category_results result WHERE result.category = label.category AND result.attempt_count > 0)::bigint AS results_included,
                           (SELECT count(*) FROM category_results result WHERE result.category = label.category AND result.attempt_count = 0)::bigint AS results_missing_attempt_evidence,
                           COALESCE((SELECT sum(result.awarded_points_snapshot) FROM category_results result WHERE result.category = label.category), 0)::bigint AS competitive_points_awarded
                    FROM category_labels label
                )
                SELECT pg_catalog.jsonb_build_object(
                    'status', 'available',
                    'scope', 'all_time',
                    'current_cohort', pg_catalog.jsonb_build_object(
                        'eligible_learners', (SELECT count(*) FROM eligible_learners),
                        'participants', (SELECT count(*) FROM current_participants),
                        'participation_rate', CASE
                            WHEN (SELECT count(*) FROM eligible_learners) = 0 THEN NULL
                            ELSE pg_catalog.round(
                                (SELECT count(*) FROM current_participants)::numeric
                                / (SELECT count(*) FROM eligible_learners)::numeric * 100,
                                2
                            )
                        END
                    ),
                    'historical_totals', pg_catalog.jsonb_build_object(
                        'learners_solved', (SELECT count(DISTINCT result.user_id) FROM historical_results result),
                        'challenges_solved', (SELECT count(*) FROM historical_results),
                        'competitive_points_awarded', COALESCE((SELECT sum(result.awarded_points_snapshot) FROM historical_results result), 0),
                        'missing_version_provenance', (SELECT count(*) FROM historical_results result WHERE result.challenge_version_id IS NULL)
                    ),
                    'solve_rate', pg_catalog.jsonb_build_object(
                        'attempted_pairs', (SELECT count(*) FROM attempted_pairs),
                        'solved_attempted_pairs', (SELECT count(*) FROM solved_attempted_pairs),
                        'rate', CASE
                            WHEN (SELECT count(*) FROM attempted_pairs) = 0 THEN NULL
                            ELSE pg_catalog.round(
                                (SELECT count(*) FROM solved_attempted_pairs)::numeric
                                / (SELECT count(*) FROM attempted_pairs)::numeric * 100,
                                2
                            )
                        END,
                        'legacy_result_without_attempt_evidence', (
                            SELECT count(*)
                            FROM historical_results result
                            WHERE NOT EXISTS (
                                SELECT 1
                                FROM attempted_pairs attempted
                                WHERE attempted.user_id = result.user_id
                                  AND attempted.challenge_id = result.challenge_id
                            )
                        )
                    ),
                    'average_attempts_to_solve', pg_catalog.jsonb_build_object(
                        'value', (SELECT avg(exact.attempt_count)::numeric FROM exact_attempt_counts exact WHERE exact.attempt_count > 0),
                        'results_included', (SELECT count(*) FROM exact_attempt_counts exact WHERE exact.attempt_count > 0),
                        'results_missing_attempt_evidence', (
                            SELECT count(*) FROM exact_attempt_counts exact
                            WHERE exact.challenge_version_id IS NOT NULL AND exact.attempt_count = 0
                        ),
                        'results_missing_version_provenance', (
                            SELECT count(*) FROM exact_attempt_counts exact WHERE exact.challenge_version_id IS NULL
                        )
                    ),
                    'hardest_challenges', COALESCE((
                        SELECT pg_catalog.jsonb_agg(
                            pg_catalog.jsonb_build_object(
                                'challenge_id', metrics.challenge_id,
                                'title', metrics.title,
                                'unique_attempted_learners', metrics.unique_attempted_learners,
                                'solved_attempted_pairs', metrics.solved_attempted_pairs,
                                'solve_rate', CASE
                                    WHEN metrics.unique_attempted_learners = 0 THEN NULL
                                    ELSE pg_catalog.round(metrics.solved_attempted_pairs::numeric / metrics.unique_attempted_learners::numeric * 100, 2)
                                END,
                                'average_attempts_to_solve', metrics.average_attempts_to_solve,
                                'sample_sufficient', metrics.unique_attempted_learners >= 5,
                                'attempt_evidence_coverage', pg_catalog.jsonb_build_object(
                                    'results_included', metrics.results_included,
                                    'results_missing_attempt_evidence', metrics.results_missing_attempt_evidence,
                                    'results_missing_version_provenance', metrics.results_missing_version_provenance
                                )
                            )
                            ORDER BY
                                CASE WHEN metrics.unique_attempted_learners = 0 THEN NULL ELSE metrics.solved_attempted_pairs::numeric / metrics.unique_attempted_learners::numeric END ASC NULLS LAST,
                                metrics.average_attempts_to_solve DESC NULLS LAST,
                                metrics.unique_attempted_learners DESC,
                                metrics.challenge_id ASC
                        )
                        FROM challenge_metrics metrics
                    ), '[]'::jsonb),
                    'category_performance', COALESCE((
                        SELECT pg_catalog.jsonb_agg(
                            pg_catalog.jsonb_build_object(
                                'category', metrics.category,
                                'unique_attempted_learners', metrics.unique_attempted_learners,
                                'attempted_learner_versions', metrics.attempted_learner_versions,
                                'solved_attempted_pairs', metrics.solved_attempted_pairs,
                                'solve_rate', CASE
                                    WHEN metrics.attempted_learner_versions = 0 THEN NULL
                                    ELSE pg_catalog.round(metrics.solved_attempted_pairs::numeric / metrics.attempted_learner_versions::numeric * 100, 2)
                                END,
                                'average_attempts_to_solve', metrics.average_attempts_to_solve,
                                'attempt_evidence_coverage', pg_catalog.jsonb_build_object(
                                    'results_total', metrics.results_total,
                                    'results_included', metrics.results_included,
                                    'results_missing_attempt_evidence', metrics.results_missing_attempt_evidence
                                ),
                                'competitive_points_awarded', metrics.competitive_points_awarded
                            )
                            ORDER BY metrics.category
                        )
                        FROM category_metrics metrics
                    ), '[]'::jsonb),
                    'category_evidence_coverage', pg_catalog.jsonb_build_object(
                        'results_missing_version_provenance', (
                            SELECT count(*) FROM historical_results result WHERE result.challenge_version_id IS NULL
                        )
                    )
                )
                INTO projection;

                RETURN projection;
            END;
            $function$;

            REVOKE ALL ON FUNCTION public.ctf_tenant_analytics_projection() FROM PUBLIC;
            REVOKE ALL ON FUNCTION public.ctf_tenant_analytics_projection() FROM awareness_ctf_authoring, awareness_ctf_grader;
            GRANT EXECUTE ON FUNCTION public.ctf_tenant_analytics_projection() TO awareness_app;
            SQL);
    }

    public function down(): void
    {
        $foundation = require database_path('migrations/2026_10_19_040000_add_ctf_competitive_analytics_foundation.php');

        if (! $foundation instanceof Migration) {
            throw new RuntimeException('Unable to restore the CTF competitive analytics foundation.');
        }

        $foundation->up();
    }
};
