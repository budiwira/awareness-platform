<?php

use App\Support\RichContentSanitizer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->assertRequiredRolesExist();

        Schema::table('ctf_challenge_versions', function (Blueprint $table) {
            // Phase 1C activates this marker only after review authoring exists.
            $table->boolean('review_required')->default(false);
            $table->unique(['id', 'challenge_id'], 'ctf_challenge_versions_id_challenge_unique');
        });

        Schema::create('ctf_challenge_version_hints', function (Blueprint $table) {
            $table->id();
            $table->foreignId('challenge_version_id');
            $table->unsignedSmallInteger('position');
            $table->string('title')->nullable();
            $table->text('body_html');
            $table->unsignedInteger('unlock_after_incorrect_attempts')->default(0);
            $table->timestamps();

            $table->foreign('challenge_version_id', 'ctf_version_hints_version_fk')
                ->references('id')->on('ctf_challenge_versions')->restrictOnDelete();
            $table->unique(['challenge_version_id', 'position'], 'ctf_version_hints_version_position_unique');
            $table->unique(['id', 'challenge_version_id'], 'ctf_version_hints_id_version_unique');
        });
        DB::statement('ALTER TABLE ctf_challenge_version_hints ADD CONSTRAINT ctf_version_hints_position_check CHECK (position BETWEEN 1 AND 3)');
        DB::statement('ALTER TABLE ctf_challenge_version_hints ADD CONSTRAINT ctf_version_hints_threshold_check CHECK (unlock_after_incorrect_attempts >= 0)');
        DB::statement("ALTER TABLE ctf_challenge_version_hints ADD CONSTRAINT ctf_version_hints_body_check CHECK (btrim(body_html) <> '')");

        Schema::create('ctf_challenge_version_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('challenge_version_id');
            $table->text('solution_explanation_html');
            $table->text('security_concept_html');
            $table->text('common_mistakes_html')->nullable();
            $table->text('remediation_html');
            $table->timestamps();

            $table->foreign('challenge_version_id', 'ctf_version_reviews_version_fk')
                ->references('id')->on('ctf_challenge_versions')->restrictOnDelete();
            $table->unique('challenge_version_id', 'ctf_version_reviews_version_unique');
        });
        DB::statement("ALTER TABLE ctf_challenge_version_reviews ADD CONSTRAINT ctf_version_reviews_solution_check CHECK (btrim(solution_explanation_html) <> '')");
        DB::statement("ALTER TABLE ctf_challenge_version_reviews ADD CONSTRAINT ctf_version_reviews_concept_check CHECK (btrim(security_concept_html) <> '')");
        DB::statement("ALTER TABLE ctf_challenge_version_reviews ADD CONSTRAINT ctf_version_reviews_remediation_check CHECK (btrim(remediation_html) <> '')");

        Schema::create('ctf_hint_unlocks', function (Blueprint $table) {
            $table->id();
            $table->uuid('tenant_id');
            $table->foreignId('user_id');
            $table->foreignId('challenge_id');
            $table->foreignId('challenge_version_id');
            $table->foreignId('hint_id');
            $table->timestampTz('unlocked_at');
            $table->timestampTz('created_at')->useCurrent();

            $table->foreign('tenant_id', 'ctf_hint_unlocks_tenant_fk')->references('id')->on('tenants')->restrictOnDelete();
            $table->foreign(['tenant_id', 'user_id'], 'ctf_hint_unlocks_tenant_user_fk')->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
            $table->foreign('challenge_id', 'ctf_hint_unlocks_challenge_fk')->references('id')->on('ctf_challenges')->restrictOnDelete();
            $table->foreign(
                ['challenge_version_id', 'challenge_id'],
                'ctf_hint_unlocks_version_challenge_fk',
            )->references(['id', 'challenge_id'])->on('ctf_challenge_versions')->restrictOnDelete();
            $table->foreign(
                ['hint_id', 'challenge_version_id'],
                'ctf_hint_unlocks_hint_version_fk',
            )->references(['id', 'challenge_version_id'])->on('ctf_challenge_version_hints')->restrictOnDelete();
            $table->unique(
                ['tenant_id', 'user_id', 'challenge_version_id', 'hint_id'],
                'ctf_hint_unlocks_actor_version_hint_unique',
            );
            $table->index(
                ['tenant_id', 'user_id', 'challenge_version_id', 'unlocked_at'],
                'ctf_hint_unlocks_actor_version_time_index',
            );
        });

        DB::statement("CREATE INDEX ctf_attempts_incorrect_actor_version_index ON ctf_attempts (tenant_id, user_id, challenge_version_id) WHERE outcome = 'incorrect'");

        $this->backfillLegacyHints();
        $this->createIntegrityTriggers();
        $this->replacePoliciesAndGrants();
        $this->createRuntimeFunctions();
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS public.ctf_post_solve_review(bigint)');
        DB::statement('DROP FUNCTION IF EXISTS public.reveal_ctf_hint(bigint, bigint, bigint)');
        DB::statement('DROP FUNCTION IF EXISTS public.ctf_actor_challenge_lock_key(uuid, bigint, bigint)');

        Schema::dropIfExists('ctf_hint_unlocks');
        Schema::dropIfExists('ctf_challenge_version_reviews');
        Schema::dropIfExists('ctf_challenge_version_hints');
        DB::statement('DROP FUNCTION IF EXISTS public.validate_ctf_hint_sequence()');
        DB::statement('DROP FUNCTION IF EXISTS public.protect_ctf_version_learning_child()');
        DB::statement('DROP FUNCTION IF EXISTS public.protect_ctf_hint_unlock_immutable()');
        DB::statement('DROP INDEX IF EXISTS ctf_attempts_incorrect_actor_version_index');

        Schema::table('ctf_challenge_versions', function (Blueprint $table) {
            $table->dropUnique('ctf_challenge_versions_id_challenge_unique');
            $table->dropColumn('review_required');
        });

        $this->restoreChallengeVersionImmutabilityFunction();
    }

    private function backfillLegacyHints(): void
    {
        DB::table('ctf_challenge_versions')
            ->whereNotNull('hint')
            ->whereRaw("btrim(hint) <> ''")
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('ctf_challenge_version_hints')
                    ->whereColumn('ctf_challenge_version_hints.challenge_version_id', 'ctf_challenge_versions.id')
                    ->where('ctf_challenge_version_hints.position', 1);
            })
            ->orderBy('id')
            ->eachById(function (object $version): void {
                $body = RichContentSanitizer::cleanCtfRichContent((string) $version->hint);
                if (trim(strip_tags($body)) === '') {
                    return;
                }

                DB::table('ctf_challenge_version_hints')->insertOrIgnore([
                    'challenge_version_id' => $version->id,
                    'position' => 1,
                    'title' => null,
                    'body_html' => $body,
                    'unlock_after_incorrect_attempts' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });
    }

    private function createIntegrityTriggers(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.protect_ctf_challenge_version_immutable()
            RETURNS trigger
            LANGUAGE plpgsql
            SECURITY INVOKER
            SET search_path = pg_catalog
            AS $function$
            BEGIN
                IF OLD.state = 'retired' THEN
                    RAISE EXCEPTION 'Retired CTF ChallengeVersion is immutable.' USING ERRCODE = '23514';
                END IF;

                IF OLD.state = 'published' THEN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'Published CTF ChallengeVersion cannot be deleted.' USING ERRCODE = '23514';
                    END IF;

                    IF NEW.state <> 'retired'
                        OR NEW.challenge_id IS DISTINCT FROM OLD.challenge_id
                        OR NEW.version_number IS DISTINCT FROM OLD.version_number
                        OR NEW.title IS DISTINCT FROM OLD.title
                        OR NEW.description IS DISTINCT FROM OLD.description
                        OR NEW.category IS DISTINCT FROM OLD.category
                        OR NEW.difficulty IS DISTINCT FROM OLD.difficulty
                        OR NEW.points IS DISTINCT FROM OLD.points
                        OR NEW.hint IS DISTINCT FROM OLD.hint
                        OR NEW.review_required IS DISTINCT FROM OLD.review_required
                        OR NEW.provenance IS DISTINCT FROM OLD.provenance
                        OR NEW.created_by IS DISTINCT FROM OLD.created_by
                        OR NEW.published_at IS DISTINCT FROM OLD.published_at THEN
                        RAISE EXCEPTION 'Published CTF ChallengeVersion definition is immutable.' USING ERRCODE = '23514';
                    END IF;
                END IF;

                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END;
            $function$;
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.protect_ctf_version_learning_child()
            RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, public
            AS $function$
            DECLARE
                version_id bigint := CASE WHEN TG_OP = 'DELETE' THEN OLD.challenge_version_id ELSE NEW.challenge_version_id END;
                version_state text;
            BEGIN
                IF TG_OP = 'UPDATE' AND NEW.challenge_version_id <> OLD.challenge_version_id THEN
                    RAISE EXCEPTION 'CTF learning content cannot move between ChallengeVersions.' USING ERRCODE = '23514';
                END IF;

                SELECT state INTO version_state
                FROM public.ctf_challenge_versions
                WHERE id = version_id;

                IF version_state IS DISTINCT FROM 'draft' THEN
                    RAISE EXCEPTION 'CTF learning content is mutable only for Draft ChallengeVersions.' USING ERRCODE = '23514';
                END IF;

                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END;
            $function$;

            CREATE TRIGGER ctf_version_hints_draft_only
            BEFORE INSERT OR UPDATE OR DELETE ON public.ctf_challenge_version_hints
            FOR EACH ROW EXECUTE FUNCTION public.protect_ctf_version_learning_child();

            CREATE TRIGGER ctf_version_reviews_draft_only
            BEFORE INSERT OR UPDATE OR DELETE ON public.ctf_challenge_version_reviews
            FOR EACH ROW EXECUTE FUNCTION public.protect_ctf_version_learning_child();
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.validate_ctf_hint_sequence()
            RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, public
            AS $function$
            DECLARE
                version_id bigint := CASE WHEN TG_OP = 'DELETE' THEN OLD.challenge_version_id ELSE NEW.challenge_version_id END;
                hint_count integer;
                minimum_position integer;
                maximum_position integer;
            BEGIN
                SELECT count(*), min(position), max(position)
                INTO hint_count, minimum_position, maximum_position
                FROM public.ctf_challenge_version_hints
                WHERE challenge_version_id = version_id;

                IF hint_count > 0 AND (minimum_position <> 1 OR maximum_position <> hint_count) THEN
                    RAISE EXCEPTION 'CTF hint positions must be contiguous from 1.' USING ERRCODE = '23514';
                END IF;

                IF EXISTS (
                    SELECT 1
                    FROM public.ctf_challenge_version_hints current_hint
                    JOIN public.ctf_challenge_version_hints previous_hint
                      ON previous_hint.challenge_version_id = current_hint.challenge_version_id
                     AND previous_hint.position = current_hint.position - 1
                    WHERE current_hint.challenge_version_id = version_id
                      AND current_hint.unlock_after_incorrect_attempts < previous_hint.unlock_after_incorrect_attempts
                ) THEN
                    RAISE EXCEPTION 'CTF hint thresholds must be non-decreasing.' USING ERRCODE = '23514';
                END IF;

                RETURN NULL;
            END;
            $function$;

            CREATE CONSTRAINT TRIGGER ctf_version_hints_sequence
            AFTER INSERT OR UPDATE OR DELETE ON public.ctf_challenge_version_hints
            DEFERRABLE INITIALLY DEFERRED
            FOR EACH ROW EXECUTE FUNCTION public.validate_ctf_hint_sequence();
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.protect_ctf_hint_unlock_immutable()
            RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, public
            AS $function$
            BEGIN
                RAISE EXCEPTION 'CTF HintUnlock evidence is immutable.' USING ERRCODE = '23514';
            END;
            $function$;

            CREATE TRIGGER ctf_hint_unlocks_immutable
            BEFORE UPDATE OR DELETE ON public.ctf_hint_unlocks
            FOR EACH ROW EXECUTE FUNCTION public.protect_ctf_hint_unlock_immutable();
            SQL);
    }

    private function replacePoliciesAndGrants(): void
    {
        foreach (['ctf_challenge_version_hints', 'ctf_challenge_version_reviews', 'ctf_hint_unlocks'] as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("REVOKE ALL ON {$table} FROM PUBLIC, awareness_app, awareness_ctf_authoring, awareness_ctf_grader");
        }
        DB::statement('REVOKE ALL ON SEQUENCE ctf_challenge_version_hints_id_seq, ctf_challenge_version_reviews_id_seq, ctf_hint_unlocks_id_seq FROM PUBLIC, awareness_app, awareness_ctf_authoring, awareness_ctf_grader');

        DB::statement('GRANT SELECT, INSERT, UPDATE, DELETE ON ctf_challenge_version_hints, ctf_challenge_version_reviews TO awareness_ctf_authoring');
        DB::statement('GRANT USAGE, SELECT ON SEQUENCE ctf_challenge_version_hints_id_seq, ctf_challenge_version_reviews_id_seq TO awareness_ctf_authoring');

        foreach (['ctf_challenge_version_hints', 'ctf_challenge_version_reviews'] as $table) {
            DB::statement("CREATE POLICY {$table}_authoring_select ON {$table} FOR SELECT TO awareness_ctf_authoring USING (EXISTS (SELECT 1 FROM ctf_challenge_versions version WHERE version.id = challenge_version_id))");
            DB::statement("CREATE POLICY {$table}_authoring_insert ON {$table} FOR INSERT TO awareness_ctf_authoring WITH CHECK (EXISTS (SELECT 1 FROM ctf_challenge_versions version WHERE version.id = challenge_version_id AND version.state = 'draft'))");
            DB::statement("CREATE POLICY {$table}_authoring_update ON {$table} FOR UPDATE TO awareness_ctf_authoring USING (EXISTS (SELECT 1 FROM ctf_challenge_versions version WHERE version.id = challenge_version_id AND version.state = 'draft')) WITH CHECK (EXISTS (SELECT 1 FROM ctf_challenge_versions version WHERE version.id = challenge_version_id AND version.state = 'draft'))");
            DB::statement("CREATE POLICY {$table}_authoring_delete ON {$table} FOR DELETE TO awareness_ctf_authoring USING (EXISTS (SELECT 1 FROM ctf_challenge_versions version WHERE version.id = challenge_version_id AND version.state = 'draft'))");
        }

        DB::unprepared(<<<'SQL'
            DO $block$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'awareness_backup') THEN
                    GRANT SELECT ON ctf_challenge_version_hints, ctf_challenge_version_reviews, ctf_hint_unlocks TO awareness_backup;
                    CREATE POLICY securaware_backup_select ON ctf_challenge_version_hints FOR SELECT TO awareness_backup USING (true);
                    CREATE POLICY securaware_backup_select ON ctf_challenge_version_reviews FOR SELECT TO awareness_backup USING (true);
                    CREATE POLICY securaware_backup_select ON ctf_hint_unlocks FOR SELECT TO awareness_backup USING (true);
                END IF;
            END;
            $block$;
            SQL);
    }

    private function createRuntimeFunctions(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.ctf_actor_challenge_lock_key(actor_tenant_id uuid, actor_user_id bigint, challenge_id bigint)
            RETURNS bigint
            LANGUAGE sql
            IMMUTABLE
            PARALLEL SAFE
            SET search_path = pg_catalog, public
            AS $function$
                SELECT pg_catalog.hashtextextended(
                    'securaware:ctf:actor-challenge:' || actor_tenant_id::text || ':' || actor_user_id::text || ':' || challenge_id::text,
                    1129596492
                )
            $function$;

            REVOKE ALL ON FUNCTION public.ctf_actor_challenge_lock_key(uuid, bigint, bigint) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION public.ctf_actor_challenge_lock_key(uuid, bigint, bigint) TO awareness_app, awareness_ctf_grader;
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.reveal_ctf_hint(requested_challenge_id bigint, requested_version_id bigint, requested_hint_id bigint)
            RETURNS jsonb
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, public
            SET row_security = off
            AS $function$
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
                WHERE challenge.id = requested_challenge_id;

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
            $function$;

            REVOKE ALL ON FUNCTION public.reveal_ctf_hint(bigint, bigint, bigint) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION public.reveal_ctf_hint(bigint, bigint, bigint) TO awareness_app;
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.ctf_post_solve_review(requested_challenge_id bigint)
            RETURNS jsonb
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, public
            SET row_security = off
            AS $function$
            DECLARE
                actor_tenant_id uuid;
                actor_user_id bigint;
                result_row record;
                review_row record;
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

                SELECT result.id, result.challenge_version_id, result.awarded_points_snapshot, result.solved_at,
                       version.category, version.difficulty
                INTO result_row
                FROM public.ctf_solves result
                JOIN public.ctf_challenge_versions version ON version.id = result.challenge_version_id
                WHERE result.tenant_id = actor_tenant_id
                  AND result.user_id = actor_user_id
                  AND result.challenge_id = requested_challenge_id;

                IF NOT FOUND THEN
                    RETURN pg_catalog.jsonb_build_object('status', 'not_solved');
                END IF;

                SELECT review.solution_explanation_html, review.security_concept_html,
                       review.common_mistakes_html, review.remediation_html
                INTO review_row
                FROM public.ctf_challenge_version_reviews review
                WHERE review.challenge_version_id = result_row.challenge_version_id;

                IF NOT FOUND THEN
                    RETURN pg_catalog.jsonb_build_object(
                        'status', 'available',
                        'review_available', false,
                        'result_id', result_row.id,
                        'challenge_version_id', result_row.challenge_version_id,
                        'awarded_points_snapshot', result_row.awarded_points_snapshot,
                        'solved_at', result_row.solved_at,
                        'category', result_row.category,
                        'difficulty', result_row.difficulty
                    );
                END IF;

                RETURN pg_catalog.jsonb_build_object(
                    'status', 'available',
                    'review_available', true,
                    'result_id', result_row.id,
                    'challenge_version_id', result_row.challenge_version_id,
                    'awarded_points_snapshot', result_row.awarded_points_snapshot,
                    'solved_at', result_row.solved_at,
                    'category', result_row.category,
                    'difficulty', result_row.difficulty,
                    'solution_explanation_html', review_row.solution_explanation_html,
                    'security_concept_html', review_row.security_concept_html,
                    'common_mistakes_html', review_row.common_mistakes_html,
                    'remediation_html', review_row.remediation_html
                );
            END;
            $function$;

            REVOKE ALL ON FUNCTION public.ctf_post_solve_review(bigint) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION public.ctf_post_solve_review(bigint) TO awareness_app;
            SQL);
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

    private function restoreChallengeVersionImmutabilityFunction(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.protect_ctf_challenge_version_immutable()
            RETURNS trigger
            LANGUAGE plpgsql
            SECURITY INVOKER
            SET search_path = pg_catalog
            AS $function$
            BEGIN
                IF OLD.state = 'retired' THEN
                    RAISE EXCEPTION 'Retired CTF ChallengeVersion is immutable.' USING ERRCODE = '23514';
                END IF;

                IF OLD.state = 'published' THEN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'Published CTF ChallengeVersion cannot be deleted.' USING ERRCODE = '23514';
                    END IF;

                    IF NEW.state <> 'retired'
                        OR NEW.challenge_id IS DISTINCT FROM OLD.challenge_id
                        OR NEW.version_number IS DISTINCT FROM OLD.version_number
                        OR NEW.title IS DISTINCT FROM OLD.title
                        OR NEW.description IS DISTINCT FROM OLD.description
                        OR NEW.category IS DISTINCT FROM OLD.category
                        OR NEW.difficulty IS DISTINCT FROM OLD.difficulty
                        OR NEW.points IS DISTINCT FROM OLD.points
                        OR NEW.provenance IS DISTINCT FROM OLD.provenance
                        OR NEW.created_by IS DISTINCT FROM OLD.created_by
                        OR NEW.published_at IS DISTINCT FROM OLD.published_at THEN
                        RAISE EXCEPTION 'Published CTF ChallengeVersion definition is immutable.' USING ERRCODE = '23514';
                    END IF;
                END IF;

                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END;
            $function$;
            SQL);
    }
};
