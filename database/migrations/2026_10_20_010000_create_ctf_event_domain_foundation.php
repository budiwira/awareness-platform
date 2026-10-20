<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var list<string> */
    private array $tables = [
        'ctf_events',
        'ctf_event_challenges',
        'ctf_event_participants',
        'ctf_event_teams',
        'ctf_event_team_members',
        'ctf_event_attempts',
        'ctf_event_solves',
    ];

    public function up(): void
    {
        $this->assertRequiredRolesExist();

        Schema::table('ctf_challenge_versions', function (Blueprint $table) {
            $table->unique(['challenge_id', 'id'], 'ctf_challenge_versions_challenge_id_id_unique');
        });

        Schema::create('ctf_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('tenant_id');
            $table->string('mode', 16);
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('status', 16)->default('draft');
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at');
            $table->foreignId('created_by');
            $table->timestampTz('scheduled_at')->nullable();
            $table->foreignId('scheduled_by')->nullable();
            $table->timestampTz('activated_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->timestampsTz();
            $table->unique(['tenant_id', 'id'], 'ctf_events_tenant_id_id_unique');
            $table->index(['tenant_id', 'status', 'starts_at', 'ends_at'], 'ctf_events_tenant_status_window_index');
            $table->foreign('tenant_id', 'ctf_events_tenant_fk')->references('id')->on('tenants')->restrictOnDelete();
            $table->foreign(['tenant_id', 'created_by'], 'ctf_events_tenant_creator_fk')->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
            $table->foreign(['tenant_id', 'scheduled_by'], 'ctf_events_tenant_scheduler_fk')->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
            $table->foreign(['tenant_id', 'cancelled_by'], 'ctf_events_tenant_canceller_fk')->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });

        Schema::create('ctf_event_challenges', function (Blueprint $table) {
            $table->id();
            $table->uuid('tenant_id');
            $table->foreignId('event_id');
            $table->foreignId('challenge_id');
            $table->foreignId('challenge_version_id');
            $table->unsignedInteger('points_snapshot');
            $table->unsignedInteger('position');
            $table->timestampsTz();
            $table->unique(['tenant_id', 'event_id', 'id'], 'ctf_event_challenges_tenant_event_id_unique');
            $table->unique(['event_id', 'challenge_id'], 'ctf_event_challenges_event_challenge_unique');
            $table->unique(['event_id', 'position'], 'ctf_event_challenges_event_position_unique');
            $table->index('challenge_version_id', 'ctf_event_challenges_version_index');
            $table->foreign(['tenant_id', 'event_id'], 'ctf_event_challenges_tenant_event_fk')->references(['tenant_id', 'id'])->on('ctf_events')->restrictOnDelete();
            $table->foreign(['challenge_id', 'challenge_version_id'], 'ctf_event_challenges_challenge_version_fk')->references(['challenge_id', 'id'])->on('ctf_challenge_versions')->restrictOnDelete();
        });

        Schema::create('ctf_event_participants', function (Blueprint $table) {
            $table->id();
            $table->uuid('tenant_id');
            $table->foreignId('event_id');
            $table->foreignId('user_id');
            $table->foreignId('added_by');
            $table->timestampsTz();
            $table->unique(['tenant_id', 'event_id', 'id'], 'ctf_event_participants_tenant_event_id_unique');
            $table->unique(['event_id', 'user_id'], 'ctf_event_participants_event_user_unique');
            $table->index(['tenant_id', 'user_id', 'event_id'], 'ctf_event_participants_actor_index');
            $table->foreign(['tenant_id', 'event_id'], 'ctf_event_participants_tenant_event_fk')->references(['tenant_id', 'id'])->on('ctf_events')->restrictOnDelete();
            $table->foreign(['tenant_id', 'user_id'], 'ctf_event_participants_tenant_user_fk')->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
            $table->foreign(['tenant_id', 'added_by'], 'ctf_event_participants_tenant_adder_fk')->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });

        Schema::create('ctf_event_teams', function (Blueprint $table) {
            $table->id();
            $table->uuid('tenant_id');
            $table->foreignId('event_id');
            $table->string('name');
            $table->timestampsTz();
            $table->unique(['tenant_id', 'event_id', 'id'], 'ctf_event_teams_tenant_event_id_unique');
            $table->unique(['event_id', 'name'], 'ctf_event_teams_event_name_unique');
            $table->foreign(['tenant_id', 'event_id'], 'ctf_event_teams_tenant_event_fk')->references(['tenant_id', 'id'])->on('ctf_events')->restrictOnDelete();
        });

        Schema::create('ctf_event_team_members', function (Blueprint $table) {
            $table->id();
            $table->uuid('tenant_id');
            $table->foreignId('event_id');
            $table->foreignId('team_id');
            $table->foreignId('participant_id');
            $table->foreignId('added_by');
            $table->timestampsTz();
            $table->unique(['event_id', 'participant_id'], 'ctf_event_team_members_event_participant_unique');
            $table->index(['event_id', 'team_id'], 'ctf_event_team_members_event_team_index');
            $table->foreign(['tenant_id', 'event_id'], 'ctf_event_team_members_tenant_event_fk')->references(['tenant_id', 'id'])->on('ctf_events')->restrictOnDelete();
            $table->foreign(['tenant_id', 'event_id', 'team_id'], 'ctf_event_team_members_team_fk')->references(['tenant_id', 'event_id', 'id'])->on('ctf_event_teams')->restrictOnDelete();
            $table->foreign(['tenant_id', 'event_id', 'participant_id'], 'ctf_event_team_members_participant_fk')->references(['tenant_id', 'event_id', 'id'])->on('ctf_event_participants')->restrictOnDelete();
            $table->foreign(['tenant_id', 'added_by'], 'ctf_event_team_members_tenant_adder_fk')->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });

        Schema::create('ctf_event_attempts', function (Blueprint $table) {
            $table->id();
            $table->uuid('tenant_id');
            $table->foreignId('event_id');
            $table->foreignId('event_challenge_id');
            $table->foreignId('participant_id');
            $table->foreignId('actor_user_id');
            $table->foreignId('team_id')->nullable();
            $table->string('outcome', 16);
            $table->timestampTz('submitted_at');
            $table->string('grading_version', 32);
            $table->timestampsTz();
            $table->unique(['tenant_id', 'event_id', 'event_challenge_id', 'id'], 'ctf_event_attempts_source_unique');
            $table->index(['event_id', 'event_challenge_id', 'actor_user_id', 'submitted_at', 'id'], 'ctf_event_attempts_actor_time_index');
            $table->index(['event_id', 'team_id', 'event_challenge_id', 'submitted_at'], 'ctf_event_attempts_team_time_index');
            $table->foreign(['tenant_id', 'event_id'], 'ctf_event_attempts_tenant_event_fk')->references(['tenant_id', 'id'])->on('ctf_events')->restrictOnDelete();
            $table->foreign(['tenant_id', 'event_id', 'event_challenge_id'], 'ctf_event_attempts_challenge_fk')->references(['tenant_id', 'event_id', 'id'])->on('ctf_event_challenges')->restrictOnDelete();
            $table->foreign(['tenant_id', 'event_id', 'participant_id'], 'ctf_event_attempts_participant_fk')->references(['tenant_id', 'event_id', 'id'])->on('ctf_event_participants')->restrictOnDelete();
            $table->foreign(['tenant_id', 'actor_user_id'], 'ctf_event_attempts_actor_fk')->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
            $table->foreign(['tenant_id', 'event_id', 'team_id'], 'ctf_event_attempts_team_fk')->references(['tenant_id', 'event_id', 'id'])->on('ctf_event_teams')->restrictOnDelete();
        });

        Schema::create('ctf_event_solves', function (Blueprint $table) {
            $table->id();
            $table->uuid('tenant_id');
            $table->foreignId('event_id');
            $table->foreignId('event_challenge_id');
            $table->foreignId('participant_id')->nullable();
            $table->foreignId('team_id')->nullable();
            $table->foreignId('solved_by_user_id');
            $table->foreignId('winning_attempt_id');
            $table->unsignedInteger('awarded_points_snapshot');
            $table->timestampTz('solved_at');
            $table->string('grading_version', 32);
            $table->string('provenance', 32);
            $table->timestampsTz();
            $table->unique('winning_attempt_id', 'ctf_event_solves_winning_attempt_unique');
            $table->index(['event_id', 'participant_id', 'solved_at'], 'ctf_event_solves_participant_rank_index');
            $table->index(['event_id', 'team_id', 'solved_at'], 'ctf_event_solves_team_rank_index');
            $table->foreign(['tenant_id', 'event_id'], 'ctf_event_solves_tenant_event_fk')->references(['tenant_id', 'id'])->on('ctf_events')->restrictOnDelete();
            $table->foreign(['tenant_id', 'event_id', 'event_challenge_id'], 'ctf_event_solves_challenge_fk')->references(['tenant_id', 'event_id', 'id'])->on('ctf_event_challenges')->restrictOnDelete();
            $table->foreign(['tenant_id', 'event_id', 'participant_id'], 'ctf_event_solves_participant_fk')->references(['tenant_id', 'event_id', 'id'])->on('ctf_event_participants')->restrictOnDelete();
            $table->foreign(['tenant_id', 'event_id', 'team_id'], 'ctf_event_solves_team_fk')->references(['tenant_id', 'event_id', 'id'])->on('ctf_event_teams')->restrictOnDelete();
            $table->foreign(['tenant_id', 'solved_by_user_id'], 'ctf_event_solves_actor_fk')->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
            $table->foreign(['tenant_id', 'event_id', 'event_challenge_id', 'winning_attempt_id'], 'ctf_event_solves_attempt_fk')->references(['tenant_id', 'event_id', 'event_challenge_id', 'id'])->on('ctf_event_attempts')->restrictOnDelete();
        });

        $this->createConstraints();
        $this->createGuardFunctionsAndTriggers();
        $this->createAccessFunctions();
        $this->createPoliciesAndGrants();
    }

    public function down(): void
    {
        foreach (array_reverse($this->tables) as $table) {
            Schema::dropIfExists($table);
        }

        DB::statement('DROP FUNCTION IF EXISTS public.ctf_event_version_ready(bigint, bigint)');
        DB::statement('DROP FUNCTION IF EXISTS public.ctf_event_runtime_can_read(uuid, bigint)');
        DB::statement('DROP FUNCTION IF EXISTS public.ctf_event_runtime_is_participant(uuid, bigint)');
        DB::statement('DROP FUNCTION IF EXISTS public.ctf_event_runtime_is_tenant_admin(uuid)');
        DB::statement('DROP FUNCTION IF EXISTS public.protect_ctf_event_evidence_immutable()');
        DB::statement('DROP FUNCTION IF EXISTS public.protect_ctf_event_challenge_mutation()');
        DB::statement('DROP FUNCTION IF EXISTS public.protect_ctf_event_lifecycle()');

        Schema::table('ctf_challenge_versions', function (Blueprint $table) {
            $table->dropUnique('ctf_challenge_versions_challenge_id_id_unique');
        });
    }

    private function createConstraints(): void
    {
        DB::statement("ALTER TABLE ctf_events ADD CONSTRAINT ctf_events_mode_check CHECK (mode IN ('individual', 'team'))");
        DB::statement("ALTER TABLE ctf_events ADD CONSTRAINT ctf_events_status_check CHECK (status IN ('draft', 'scheduled', 'active', 'completed', 'cancelled'))");
        DB::statement('ALTER TABLE ctf_events ADD CONSTRAINT ctf_events_window_check CHECK (ends_at > starts_at)');
        DB::statement("ALTER TABLE ctf_events ADD CONSTRAINT ctf_events_title_check CHECK (BTRIM(title) <> '')");
        DB::statement(<<<'SQL'
            ALTER TABLE ctf_events ADD CONSTRAINT ctf_events_lifecycle_metadata_check CHECK (
                (status = 'draft' AND scheduled_at IS NULL AND scheduled_by IS NULL AND activated_at IS NULL AND completed_at IS NULL)
                OR (status = 'scheduled' AND scheduled_at IS NOT NULL AND scheduled_by IS NOT NULL AND activated_at IS NULL AND completed_at IS NULL)
                OR (status = 'active' AND scheduled_at IS NOT NULL AND scheduled_by IS NOT NULL AND activated_at IS NOT NULL AND completed_at IS NULL)
                OR (status = 'completed' AND scheduled_at IS NOT NULL AND scheduled_by IS NOT NULL AND completed_at IS NOT NULL)
                OR status = 'cancelled'
            )
        SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE ctf_events ADD CONSTRAINT ctf_events_cancellation_metadata_check CHECK (
                (status = 'cancelled' AND cancelled_at IS NOT NULL AND cancelled_by IS NOT NULL
                    AND cancellation_reason IS NOT NULL AND BTRIM(cancellation_reason) <> '' AND CHAR_LENGTH(cancellation_reason) <= 2000)
                OR (status <> 'cancelled' AND cancelled_at IS NULL AND cancelled_by IS NULL AND cancellation_reason IS NULL)
            )
        SQL);
        DB::statement('ALTER TABLE ctf_event_challenges ADD CONSTRAINT ctf_event_challenges_points_check CHECK (points_snapshot > 0)');
        DB::statement('ALTER TABLE ctf_event_challenges ADD CONSTRAINT ctf_event_challenges_position_check CHECK (position > 0)');
        DB::statement("ALTER TABLE ctf_event_teams ADD CONSTRAINT ctf_event_teams_name_check CHECK (BTRIM(name) <> '')");
        DB::statement("ALTER TABLE ctf_event_attempts ADD CONSTRAINT ctf_event_attempts_outcome_check CHECK (outcome IN ('correct', 'incorrect'))");
        DB::statement('ALTER TABLE ctf_event_solves ADD CONSTRAINT ctf_event_solves_points_check CHECK (awarded_points_snapshot > 0)');
        DB::statement('ALTER TABLE ctf_event_solves ADD CONSTRAINT ctf_event_solves_subject_xor_check CHECK ((participant_id IS NOT NULL) <> (team_id IS NOT NULL))');
        DB::statement('CREATE UNIQUE INDEX ctf_event_solves_individual_unique ON ctf_event_solves (event_id, event_challenge_id, participant_id) WHERE participant_id IS NOT NULL AND team_id IS NULL');
        DB::statement('CREATE UNIQUE INDEX ctf_event_solves_team_unique ON ctf_event_solves (event_id, event_challenge_id, team_id) WHERE team_id IS NOT NULL AND participant_id IS NULL');
    }

    private function createGuardFunctionsAndTriggers(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.protect_ctf_event_lifecycle()
            RETURNS trigger LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, public AS $function$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF OLD.status <> 'draft' THEN
                        RAISE EXCEPTION 'Scheduled CTF Events are retained historically.' USING ERRCODE = '23514';
                    END IF;
                    RETURN OLD;
                END IF;

                IF NEW.tenant_id IS DISTINCT FROM OLD.tenant_id OR NEW.created_by IS DISTINCT FROM OLD.created_by THEN
                    RAISE EXCEPTION 'CTF Event ownership is immutable.' USING ERRCODE = '23514';
                END IF;
                IF OLD.status IN ('completed', 'cancelled') THEN
                    RAISE EXCEPTION 'Terminal CTF Events are immutable.' USING ERRCODE = '23514';
                END IF;
                IF OLD.status <> 'draft' AND (
                    NEW.mode IS DISTINCT FROM OLD.mode OR NEW.starts_at IS DISTINCT FROM OLD.starts_at OR NEW.ends_at IS DISTINCT FROM OLD.ends_at
                ) THEN
                    RAISE EXCEPTION 'Scheduled CTF Event mode and runtime window are immutable.' USING ERRCODE = '23514';
                END IF;
                IF NOT (
                    (OLD.status = 'draft' AND NEW.status IN ('draft', 'scheduled', 'cancelled'))
                    OR (OLD.status = 'scheduled' AND NEW.status IN ('scheduled', 'active', 'completed', 'cancelled'))
                    OR (OLD.status = 'active' AND NEW.status IN ('active', 'completed', 'cancelled'))
                ) THEN
                    RAISE EXCEPTION 'Invalid CTF Event lifecycle transition.' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $function$;
        SQL);
        DB::statement('CREATE TRIGGER ctf_events_lifecycle_guard BEFORE UPDATE OR DELETE ON ctf_events FOR EACH ROW EXECUTE FUNCTION public.protect_ctf_event_lifecycle()');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.protect_ctf_event_challenge_mutation()
            RETURNS trigger LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, public AS $function$
            DECLARE parent_status text;
            BEGIN
                SELECT status INTO parent_status FROM public.ctf_events
                WHERE id = COALESCE(NEW.event_id, OLD.event_id) AND tenant_id = COALESCE(NEW.tenant_id, OLD.tenant_id);
                IF parent_status IS DISTINCT FROM 'draft' THEN
                    RAISE EXCEPTION 'CTF Event challenges are frozen after scheduling.' USING ERRCODE = '23514';
                END IF;
                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END;
            $function$;
        SQL);
        DB::statement('CREATE TRIGGER ctf_event_challenges_draft_only BEFORE INSERT OR UPDATE OR DELETE ON ctf_event_challenges FOR EACH ROW EXECUTE FUNCTION public.protect_ctf_event_challenge_mutation()');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.protect_ctf_event_evidence_immutable()
            RETURNS trigger LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog AS $function$
            BEGIN
                RAISE EXCEPTION 'CTF Event evidence is append-only.' USING ERRCODE = '23514';
            END;
            $function$;
        SQL);
        DB::statement('CREATE TRIGGER ctf_event_attempts_immutable BEFORE UPDATE OR DELETE ON ctf_event_attempts FOR EACH ROW EXECUTE FUNCTION public.protect_ctf_event_evidence_immutable()');
        DB::statement('CREATE TRIGGER ctf_event_solves_immutable BEFORE UPDATE OR DELETE ON ctf_event_solves FOR EACH ROW EXECUTE FUNCTION public.protect_ctf_event_evidence_immutable()');
    }

    private function createAccessFunctions(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.ctf_event_runtime_is_tenant_admin(requested_tenant_id uuid)
            RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public SET row_security = off AS $function$
                SELECT requested_tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                  AND NULLIF(current_setting('app.role', true), '') = 'tenant_admin'
                  AND EXISTS (
                    SELECT 1 FROM public.users actor
                    WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                      AND actor.tenant_id = requested_tenant_id
                      AND actor.role = 'tenant_admin' AND actor.is_active AND actor.deleted_at IS NULL
                  )
            $function$;
        SQL);
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.ctf_event_runtime_is_participant(requested_tenant_id uuid, requested_event_id bigint)
            RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public SET row_security = off AS $function$
                SELECT requested_tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                  AND NULLIF(current_setting('app.role', true), '') = 'user'
                  AND EXISTS (
                    SELECT 1 FROM public.users actor
                    JOIN public.ctf_event_participants participant
                      ON participant.tenant_id = actor.tenant_id AND participant.user_id = actor.id
                    WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                      AND actor.tenant_id = requested_tenant_id
                      AND actor.role = 'user' AND actor.is_active AND actor.deleted_at IS NULL
                      AND participant.event_id = requested_event_id
                  )
            $function$;
        SQL);
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.ctf_event_runtime_can_read(requested_tenant_id uuid, requested_event_id bigint)
            RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public SET row_security = off AS $function$
                SELECT public.ctf_event_runtime_is_tenant_admin(requested_tenant_id)
                    OR public.ctf_event_runtime_is_participant(requested_tenant_id, requested_event_id)
            $function$;
        SQL);
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.ctf_event_version_ready(requested_challenge_id bigint, requested_version_id bigint)
            RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public SET row_security = off AS $function$
                SELECT public.ctf_event_runtime_is_tenant_admin(NULLIF(current_setting('app.tenant_id', true), '')::uuid)
                  AND EXISTS (
                    SELECT 1
                    FROM public.ctf_challenges challenge
                    JOIN public.ctf_challenge_versions version
                      ON version.challenge_id = challenge.id AND version.id = requested_version_id
                    JOIN public.ctf_challenge_version_verifiers verifier
                      ON verifier.challenge_version_id = version.id
                    WHERE challenge.id = requested_challenge_id
                      AND challenge.lifecycle_state = 'active'
                      AND challenge.current_published_version_id = version.id
                      AND version.state = 'published'
                      AND verifier.verifier_algorithm = 'hmac-sha256'
                      AND verifier.normalization_version <> ''
                      AND verifier.verification_key_version > 0
                      AND OCTET_LENGTH(verifier.verifier) > 0
                  )
            $function$;
        SQL);

        foreach (['ctf_event_runtime_is_tenant_admin(uuid)', 'ctf_event_runtime_is_participant(uuid,bigint)', 'ctf_event_runtime_can_read(uuid,bigint)', 'ctf_event_version_ready(bigint,bigint)'] as $function) {
            DB::statement("REVOKE ALL ON FUNCTION public.{$function} FROM PUBLIC, awareness_ctf_authoring, awareness_ctf_grader");
            DB::statement("GRANT EXECUTE ON FUNCTION public.{$function} TO awareness_app");
        }
    }

    private function createPoliciesAndGrants(): void
    {
        foreach ($this->tables as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("REVOKE ALL ON {$table} FROM PUBLIC, awareness_app, awareness_ctf_authoring, awareness_ctf_grader");
        }

        DB::statement('GRANT SELECT, INSERT, UPDATE, DELETE ON ctf_events, ctf_event_challenges, ctf_event_participants, ctf_event_teams, ctf_event_team_members TO awareness_app');
        DB::statement('GRANT SELECT ON ctf_event_attempts, ctf_event_solves TO awareness_app');
        DB::statement('GRANT USAGE, SELECT ON SEQUENCE ctf_events_id_seq, ctf_event_challenges_id_seq, ctf_event_participants_id_seq, ctf_event_teams_id_seq, ctf_event_team_members_id_seq TO awareness_app');

        DB::statement('CREATE POLICY ctf_events_select ON ctf_events FOR SELECT TO awareness_app USING (public.ctf_event_runtime_can_read(tenant_id, id))');
        DB::statement('CREATE POLICY ctf_events_insert ON ctf_events FOR INSERT TO awareness_app WITH CHECK (public.ctf_event_runtime_is_tenant_admin(tenant_id) AND created_by = NULLIF(current_setting(\'app.user_id\', true), \'\')::bigint AND status = \'draft\')');
        DB::statement('CREATE POLICY ctf_events_update ON ctf_events FOR UPDATE TO awareness_app USING (public.ctf_event_runtime_is_tenant_admin(tenant_id)) WITH CHECK (public.ctf_event_runtime_is_tenant_admin(tenant_id))');
        DB::statement("CREATE POLICY ctf_events_delete ON ctf_events FOR DELETE TO awareness_app USING (public.ctf_event_runtime_is_tenant_admin(tenant_id) AND status = 'draft')");

        foreach (['ctf_event_challenges', 'ctf_event_participants', 'ctf_event_teams', 'ctf_event_team_members'] as $table) {
            DB::statement("CREATE POLICY {$table}_select ON {$table} FOR SELECT TO awareness_app USING (public.ctf_event_runtime_can_read(tenant_id, event_id))");
            DB::statement("CREATE POLICY {$table}_insert ON {$table} FOR INSERT TO awareness_app WITH CHECK (public.ctf_event_runtime_is_tenant_admin(tenant_id))");
            DB::statement("CREATE POLICY {$table}_update ON {$table} FOR UPDATE TO awareness_app USING (public.ctf_event_runtime_is_tenant_admin(tenant_id)) WITH CHECK (public.ctf_event_runtime_is_tenant_admin(tenant_id))");
            DB::statement("CREATE POLICY {$table}_delete ON {$table} FOR DELETE TO awareness_app USING (public.ctf_event_runtime_is_tenant_admin(tenant_id))");
        }

        DB::statement('CREATE POLICY ctf_event_attempts_select ON ctf_event_attempts FOR SELECT TO awareness_app USING (public.ctf_event_runtime_is_tenant_admin(tenant_id) OR (public.ctf_event_runtime_is_participant(tenant_id, event_id) AND actor_user_id = NULLIF(current_setting(\'app.user_id\', true), \'\')::bigint))');
        DB::statement('CREATE POLICY ctf_event_solves_select ON ctf_event_solves FOR SELECT TO awareness_app USING (public.ctf_event_runtime_can_read(tenant_id, event_id))');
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
