<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->assertRequiredRolesExist();

        Schema::table('ctf_challenges', function (Blueprint $table) {
            $table->string('lifecycle_state', 16)->default('active');
            $table->unsignedInteger('awareness_score_weight')->nullable();
            $table->boolean('awareness_score_enabled')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('archived_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('archived_at')->nullable();
        });

        DB::statement("UPDATE ctf_challenges SET lifecycle_state = CASE WHEN status = 'archived' THEN 'archived' ELSE 'active' END, awareness_score_weight = points, awareness_score_enabled = is_active");
        DB::statement('ALTER TABLE ctf_challenges ALTER COLUMN awareness_score_weight SET NOT NULL');
        DB::statement("ALTER TABLE ctf_challenges ADD CONSTRAINT ctf_challenges_lifecycle_state_check CHECK (lifecycle_state IN ('active', 'archived'))");
        DB::statement('ALTER TABLE ctf_challenges ADD CONSTRAINT ctf_challenges_awareness_score_weight_check CHECK (awareness_score_weight > 0)');

        Schema::create('ctf_challenge_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('challenge_id')->constrained('ctf_challenges')->restrictOnDelete();
            $table->unsignedInteger('version_number');
            $table->string('state', 16)->default('draft');
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('category');
            $table->string('difficulty');
            $table->unsignedInteger('points');
            $table->string('provenance', 32)->default('authored');
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('retired_at')->nullable();
            $table->timestamps();
            $table->unique(['challenge_id', 'version_number'], 'ctf_challenge_versions_challenge_version_unique');
            $table->index(['challenge_id', 'state'], 'ctf_challenge_versions_challenge_state_index');
        });
        DB::statement("ALTER TABLE ctf_challenge_versions ADD CONSTRAINT ctf_challenge_versions_state_check CHECK (state IN ('draft', 'published', 'retired'))");
        DB::statement('ALTER TABLE ctf_challenge_versions ADD CONSTRAINT ctf_challenge_versions_points_check CHECK (points > 0)');
        DB::statement("CREATE UNIQUE INDEX ctf_challenge_versions_one_published_per_challenge ON ctf_challenge_versions (challenge_id) WHERE state = 'published'");

        Schema::table('ctf_challenges', function (Blueprint $table) {
            $table->foreignId('current_published_version_id')->nullable();
            $table->foreign('current_published_version_id', 'ctf_challenges_current_published_version_fk')
                ->references('id')->on('ctf_challenge_versions')->restrictOnDelete();
        });

        Schema::create('ctf_challenge_version_verifiers', function (Blueprint $table) {
            $table->foreignId('challenge_version_id')->primary()
                ->constrained('ctf_challenge_versions')->cascadeOnDelete();
            $table->string('verifier_algorithm', 32);
            $table->string('normalization_version', 32);
            $table->unsignedSmallInteger('verification_key_version');
            $table->binary('verifier');
            $table->timestamps();
        });
        DB::statement("ALTER TABLE ctf_challenge_version_verifiers ADD CONSTRAINT ctf_verifiers_algorithm_check CHECK (verifier_algorithm IN ('hmac-sha256'))");
        DB::statement('ALTER TABLE ctf_challenge_version_verifiers ADD CONSTRAINT ctf_verifiers_key_version_check CHECK (verification_key_version > 0)');

        Schema::create('ctf_attempts', function (Blueprint $table) {
            $table->id();
            $table->uuid('tenant_id');
            $table->foreignId('user_id');
            $table->foreignId('challenge_version_id');
            $table->string('outcome', 16);
            $table->timestamp('submitted_at');
            $table->string('grading_version', 32);
            $table->timestamps();
            $table->foreign('tenant_id', 'ctf_attempts_tenant_fk')->references('id')->on('tenants')->restrictOnDelete();
            $table->foreign('user_id', 'ctf_attempts_user_fk')->references('id')->on('users')->restrictOnDelete();
            $table->foreign(['tenant_id', 'user_id'], 'ctf_attempts_tenant_user_fk')->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
            $table->foreign('challenge_version_id', 'ctf_attempts_challenge_version_fk')->references('id')->on('ctf_challenge_versions')->restrictOnDelete();
            $table->index(['tenant_id', 'user_id', 'challenge_version_id', 'id'], 'ctf_attempts_actor_version_order_index');
            $table->index(['challenge_version_id', 'submitted_at'], 'ctf_attempts_version_submitted_index');
        });
        DB::statement("ALTER TABLE ctf_attempts ADD CONSTRAINT ctf_attempts_outcome_check CHECK (outcome IN ('correct', 'incorrect'))");

        Schema::table('ctf_solves', function (Blueprint $table) {
            $table->foreignId('challenge_version_id')->nullable();
            $table->unsignedInteger('awarded_points_snapshot')->nullable();
            $table->string('grading_version', 32)->nullable();
            $table->string('provenance', 32)->default('legacy_unversioned');
        });
        DB::statement('UPDATE ctf_solves SET awarded_points_snapshot = points');
        DB::statement('ALTER TABLE ctf_solves ALTER COLUMN awarded_points_snapshot SET NOT NULL');
        DB::statement('ALTER TABLE ctf_solves ADD CONSTRAINT ctf_solves_awarded_points_snapshot_check CHECK (awarded_points_snapshot >= 0)');
        DB::statement('ALTER TABLE ctf_solves ADD CONSTRAINT ctf_solves_challenge_version_fk FOREIGN KEY (challenge_version_id) REFERENCES ctf_challenge_versions (id) ON DELETE RESTRICT');

        DB::statement('ALTER TABLE ctf_solves DROP CONSTRAINT ctf_solves_challenge_id_foreign');
        DB::statement('ALTER TABLE ctf_solves ADD CONSTRAINT ctf_solves_challenge_id_foreign FOREIGN KEY (challenge_id) REFERENCES ctf_challenges (id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE ctf_solves DROP CONSTRAINT ctf_solves_user_id_foreign');
        DB::statement('ALTER TABLE ctf_solves ADD CONSTRAINT ctf_solves_user_id_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE ctf_solves DROP CONSTRAINT ctf_solves_tenant_user_fk');
        DB::statement('ALTER TABLE ctf_solves ADD CONSTRAINT ctf_solves_tenant_user_fk FOREIGN KEY (tenant_id, user_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE ctf_solves DROP CONSTRAINT ctf_solves_user_id_challenge_id_unique');
        DB::statement('ALTER TABLE ctf_solves ADD CONSTRAINT ctf_solves_tenant_user_challenge_unique UNIQUE (tenant_id, user_id, challenge_id)');
        DB::statement('CREATE INDEX ctf_solves_tenant_user_solved_index ON ctf_solves (tenant_id, user_id, solved_at)');
        DB::statement('CREATE INDEX ctf_solves_tenant_challenge_version_index ON ctf_solves (tenant_id, challenge_version_id)');

        $this->createImmutabilityTriggers();
        $this->replacePoliciesAndGrants();
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS ctf_solves_immutable ON ctf_solves');
        DB::statement('DROP TRIGGER IF EXISTS ctf_attempts_immutable ON ctf_attempts');
        DB::statement('DROP TRIGGER IF EXISTS ctf_challenge_versions_immutable ON ctf_challenge_versions');
        DB::statement('DROP FUNCTION IF EXISTS public.protect_ctf_evidence_immutable()');
        DB::statement('DROP FUNCTION IF EXISTS public.protect_ctf_challenge_version_immutable()');

        DB::statement('ALTER TABLE ctf_solves DROP CONSTRAINT IF EXISTS ctf_solves_tenant_user_challenge_unique');
        DB::statement('ALTER TABLE ctf_solves ADD CONSTRAINT ctf_solves_user_id_challenge_id_unique UNIQUE (user_id, challenge_id)');
        DB::statement('ALTER TABLE ctf_solves DROP CONSTRAINT ctf_solves_challenge_id_foreign');
        DB::statement('ALTER TABLE ctf_solves ADD CONSTRAINT ctf_solves_challenge_id_foreign FOREIGN KEY (challenge_id) REFERENCES ctf_challenges (id) ON DELETE CASCADE');
        DB::statement('ALTER TABLE ctf_solves DROP CONSTRAINT ctf_solves_user_id_foreign');
        DB::statement('ALTER TABLE ctf_solves ADD CONSTRAINT ctf_solves_user_id_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
        DB::statement('ALTER TABLE ctf_solves DROP CONSTRAINT ctf_solves_tenant_user_fk');
        DB::statement('ALTER TABLE ctf_solves ADD CONSTRAINT ctf_solves_tenant_user_fk FOREIGN KEY (tenant_id, user_id) REFERENCES users (tenant_id, id) ON DELETE CASCADE');

        Schema::table('ctf_solves', function (Blueprint $table) {
            $table->dropForeign('ctf_solves_challenge_version_fk');
            $table->dropIndex('ctf_solves_tenant_user_solved_index');
            $table->dropIndex('ctf_solves_tenant_challenge_version_index');
            $table->dropColumn(['challenge_version_id', 'awarded_points_snapshot', 'grading_version', 'provenance']);
        });

        Schema::dropIfExists('ctf_attempts');
        Schema::dropIfExists('ctf_challenge_version_verifiers');
        Schema::table('ctf_challenges', function (Blueprint $table) {
            $table->dropForeign('ctf_challenges_current_published_version_fk');
            $table->dropColumn('current_published_version_id');
        });
        Schema::dropIfExists('ctf_challenge_versions');
        Schema::table('ctf_challenges', function (Blueprint $table) {
            $table->dropForeign(['created_by']);
            $table->dropForeign(['archived_by']);
            $table->dropColumn(['lifecycle_state', 'awareness_score_weight', 'awareness_score_enabled', 'created_by', 'archived_by', 'archived_at']);
        });

        DB::statement('GRANT SELECT, INSERT, UPDATE, DELETE ON ctf_challenges, ctf_solves TO awareness_app');
        DB::statement('GRANT USAGE, SELECT ON SEQUENCE ctf_solves_id_seq TO awareness_app');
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

    private function createImmutabilityTriggers(): void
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
            $function$
        SQL);
        DB::statement('CREATE TRIGGER ctf_challenge_versions_immutable BEFORE UPDATE OR DELETE ON ctf_challenge_versions FOR EACH ROW EXECUTE FUNCTION public.protect_ctf_challenge_version_immutable()');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.protect_ctf_evidence_immutable()
            RETURNS trigger
            LANGUAGE plpgsql
            SECURITY INVOKER
            SET search_path = pg_catalog
            AS $function$
            BEGIN
                RAISE EXCEPTION 'CTF assessment evidence is append-only.' USING ERRCODE = '23514';
            END;
            $function$
        SQL);
        DB::statement('CREATE TRIGGER ctf_attempts_immutable BEFORE UPDATE OR DELETE ON ctf_attempts FOR EACH ROW EXECUTE FUNCTION public.protect_ctf_evidence_immutable()');
        DB::statement('CREATE TRIGGER ctf_solves_immutable BEFORE UPDATE OR DELETE ON ctf_solves FOR EACH ROW EXECUTE FUNCTION public.protect_ctf_evidence_immutable()');
    }

    private function replacePoliciesAndGrants(): void
    {
        foreach (['ctf_challenge_versions', 'ctf_challenge_version_verifiers', 'ctf_attempts'] as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("REVOKE ALL ON {$table} FROM PUBLIC, awareness_app, awareness_ctf_authoring, awareness_ctf_grader");
        }

        DB::statement('REVOKE DELETE ON ctf_challenges FROM awareness_app');
        DB::statement('REVOKE INSERT, UPDATE, DELETE ON ctf_solves FROM awareness_app');
        DB::statement('REVOKE USAGE, SELECT ON SEQUENCE ctf_solves_id_seq FROM awareness_app');
        DB::statement('REVOKE ALL ON SEQUENCE ctf_challenge_versions_id_seq, ctf_attempts_id_seq FROM PUBLIC, awareness_app, awareness_ctf_authoring, awareness_ctf_grader');

        DB::statement('GRANT SELECT, INSERT, UPDATE ON ctf_challenges TO awareness_ctf_authoring');
        DB::statement('GRANT SELECT, INSERT, UPDATE ON ctf_challenge_versions TO awareness_ctf_authoring');
        DB::statement('GRANT SELECT (challenge_version_id, verifier_algorithm, normalization_version, verification_key_version, created_at, updated_at), INSERT, UPDATE ON ctf_challenge_version_verifiers TO awareness_ctf_authoring');
        DB::statement('GRANT USAGE, SELECT ON SEQUENCE ctf_challenges_id_seq, ctf_challenge_versions_id_seq TO awareness_ctf_authoring');

        DB::statement('GRANT SELECT ON ctf_challenge_versions, ctf_challenge_version_verifiers TO awareness_ctf_grader');
        DB::statement('GRANT INSERT ON ctf_attempts, ctf_solves TO awareness_ctf_grader');
        DB::statement('GRANT USAGE, SELECT ON SEQUENCE ctf_attempts_id_seq, ctf_solves_id_seq TO awareness_ctf_grader');

        DB::statement('GRANT SELECT ON ctf_challenge_versions TO awareness_app');
        DB::statement('GRANT SELECT ON ctf_solves TO awareness_app');

        DB::statement('DROP POLICY IF EXISTS ctf_challenges_authoring_select ON ctf_challenges');
        DB::statement('DROP POLICY IF EXISTS ctf_challenges_authoring_insert ON ctf_challenges');
        DB::statement('DROP POLICY IF EXISTS ctf_challenges_authoring_update ON ctf_challenges');
        DB::statement('CREATE POLICY ctf_challenges_authoring_select ON ctf_challenges FOR SELECT TO awareness_ctf_authoring USING (true)');
        DB::statement('CREATE POLICY ctf_challenges_authoring_insert ON ctf_challenges FOR INSERT TO awareness_ctf_authoring WITH CHECK (true)');
        DB::statement('CREATE POLICY ctf_challenges_authoring_update ON ctf_challenges FOR UPDATE TO awareness_ctf_authoring USING (true) WITH CHECK (true)');

        DB::statement("CREATE POLICY ctf_challenge_versions_app_select ON ctf_challenge_versions FOR SELECT TO awareness_app USING (state = 'published' AND EXISTS (SELECT 1 FROM ctf_challenges challenge WHERE challenge.id = challenge_id AND challenge.lifecycle_state = 'active' AND challenge.current_published_version_id = ctf_challenge_versions.id))");
        DB::statement('CREATE POLICY ctf_challenge_versions_authoring_select ON ctf_challenge_versions FOR SELECT TO awareness_ctf_authoring USING (true)');
        DB::statement("CREATE POLICY ctf_challenge_versions_grader_select ON ctf_challenge_versions FOR SELECT TO awareness_ctf_grader USING (state = 'published')");
        DB::statement("CREATE POLICY ctf_challenge_versions_authoring_insert ON ctf_challenge_versions FOR INSERT TO awareness_ctf_authoring WITH CHECK (state = 'draft')");
        DB::statement("CREATE POLICY ctf_challenge_versions_authoring_update ON ctf_challenge_versions FOR UPDATE TO awareness_ctf_authoring USING (state IN ('draft', 'published')) WITH CHECK (state IN ('draft', 'published', 'retired'))");

        DB::statement("CREATE POLICY ctf_verifiers_authoring_insert ON ctf_challenge_version_verifiers FOR INSERT TO awareness_ctf_authoring WITH CHECK (EXISTS (SELECT 1 FROM ctf_challenge_versions version WHERE version.id = challenge_version_id AND version.state = 'draft'))");
        DB::statement("CREATE POLICY ctf_verifiers_authoring_update ON ctf_challenge_version_verifiers FOR UPDATE TO awareness_ctf_authoring USING (EXISTS (SELECT 1 FROM ctf_challenge_versions version WHERE version.id = challenge_version_id AND version.state = 'draft')) WITH CHECK (EXISTS (SELECT 1 FROM ctf_challenge_versions version WHERE version.id = challenge_version_id AND version.state = 'draft'))");
        DB::statement('CREATE POLICY ctf_verifiers_grader_select ON ctf_challenge_version_verifiers FOR SELECT TO awareness_ctf_grader USING (true)');

        DB::statement("CREATE POLICY ctf_attempts_grader_insert ON ctf_attempts FOR INSERT TO awareness_ctf_grader WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid AND user_id = NULLIF(current_setting('app.user_id', true), '')::bigint)");

        DB::statement('DROP POLICY IF EXISTS ctf_solves_select ON ctf_solves');
        DB::statement('DROP POLICY IF EXISTS ctf_solves_insert ON ctf_solves');
        DB::statement('DROP POLICY IF EXISTS ctf_solves_super_update ON ctf_solves');
        DB::statement('DROP POLICY IF EXISTS ctf_solves_super_delete ON ctf_solves');
        DB::statement("CREATE POLICY ctf_solves_app_select ON ctf_solves FOR SELECT TO awareness_app USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid)");
        DB::statement("CREATE POLICY ctf_solves_grader_insert ON ctf_solves FOR INSERT TO awareness_ctf_grader WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid AND user_id = NULLIF(current_setting('app.user_id', true), '')::bigint AND ((challenge_version_id IS NULL AND awarded_points_snapshot = points) OR (challenge_version_id IS NOT NULL AND EXISTS (SELECT 1 FROM ctf_challenge_versions version WHERE version.id = challenge_version_id AND version.challenge_id = ctf_solves.challenge_id AND version.points = awarded_points_snapshot))) )");

        DB::unprepared(<<<'SQL'
            DO $backup$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'awareness_backup') THEN
                    GRANT SELECT ON ctf_challenge_versions, ctf_challenge_version_verifiers, ctf_attempts TO awareness_backup;
                    CREATE POLICY securaware_backup_select ON ctf_challenge_versions FOR SELECT TO awareness_backup USING (true);
                    CREATE POLICY securaware_backup_select ON ctf_challenge_version_verifiers FOR SELECT TO awareness_backup USING (true);
                    CREATE POLICY securaware_backup_select ON ctf_attempts FOR SELECT TO awareness_backup USING (true);
                END IF;
            END
            $backup$
        SQL);
    }
};
