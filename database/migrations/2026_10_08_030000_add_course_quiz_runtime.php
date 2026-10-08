<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $hasLegacyAssignmentLink = Schema::hasColumn('quiz_attempts', 'module_assignment_id')
            && Schema::hasColumn('quiz_attempts', 'assessment_purpose');

        Schema::table('quiz_attempts', function (Blueprint $table) {
            $table->foreignId('course_assignment_id')->nullable();
            $table->foreignId('learning_item_id')->nullable()
                ->constrained('learning_items')->restrictOnDelete();
            $table->unsignedInteger('attempt_number')->nullable();
        });
        if ($hasLegacyAssignmentLink) {
            DB::statement('ALTER TABLE quiz_attempts ALTER COLUMN module_assignment_id DROP NOT NULL');
            DB::statement('ALTER TABLE quiz_attempts ALTER COLUMN assessment_purpose DROP NOT NULL');
        }
        DB::statement('ALTER TABLE quiz_attempts ADD CONSTRAINT quiz_attempts_course_assignment_tenant_fk FOREIGN KEY (course_assignment_id, tenant_id) REFERENCES course_assignments (id, tenant_id) ON DELETE RESTRICT');
        DB::statement($hasLegacyAssignmentLink
            ? <<<'SQL'
                ALTER TABLE quiz_attempts ADD CONSTRAINT quiz_attempts_owner_check CHECK (
                    (module_assignment_id IS NOT NULL AND assessment_purpose IS NOT NULL AND course_assignment_id IS NULL AND learning_item_id IS NULL AND attempt_number IS NULL)
                    OR
                    (module_assignment_id IS NULL AND assessment_purpose IS NULL AND course_assignment_id IS NOT NULL AND learning_item_id IS NOT NULL AND attempt_number IS NOT NULL)
                )
            SQL
            : <<<'SQL'
                ALTER TABLE quiz_attempts ADD CONSTRAINT quiz_attempts_owner_check CHECK (
                    (course_assignment_id IS NULL AND learning_item_id IS NULL AND attempt_number IS NULL)
                    OR
                    (course_assignment_id IS NOT NULL AND learning_item_id IS NOT NULL AND attempt_number IS NOT NULL)
                )
            SQL);
        DB::statement('ALTER TABLE quiz_attempts ADD CONSTRAINT quiz_attempts_attempt_number_check CHECK (attempt_number IS NULL OR attempt_number > 0)');
        DB::statement('CREATE UNIQUE INDEX quiz_attempts_course_attempt_number_unique ON quiz_attempts (course_assignment_id, learning_item_id, attempt_number) WHERE course_assignment_id IS NOT NULL');
        DB::statement("CREATE UNIQUE INDEX quiz_attempts_one_active_course_item ON quiz_attempts (course_assignment_id, learning_item_id) WHERE course_assignment_id IS NOT NULL AND status = 'in_progress'");
        DB::statement('CREATE INDEX quiz_attempts_course_assignment_status_index ON quiz_attempts (course_assignment_id, status) WHERE course_assignment_id IS NOT NULL');

        Schema::create('course_quiz_attempt_grants', function (Blueprint $table) {
            $table->id();
            $table->uuid('tenant_id');
            $table->foreignId('course_assignment_id');
            $table->foreignId('learning_item_id')->constrained('learning_items')->restrictOnDelete();
            $table->foreignId('granted_by');
            $table->string('reason', 1000);
            $table->timestampTz('created_at');

            $table->index(['tenant_id', 'course_assignment_id', 'learning_item_id'], 'course_quiz_grants_assignment_item_index');
        });
        DB::statement('ALTER TABLE course_quiz_attempt_grants ADD CONSTRAINT course_quiz_grants_assignment_tenant_fk FOREIGN KEY (course_assignment_id, tenant_id) REFERENCES course_assignments (id, tenant_id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE course_quiz_attempt_grants ADD CONSTRAINT course_quiz_grants_actor_tenant_fk FOREIGN KEY (tenant_id, granted_by) REFERENCES users (tenant_id, id) ON DELETE RESTRICT');
        DB::statement("ALTER TABLE course_quiz_attempt_grants ADD CONSTRAINT course_quiz_grants_reason_check CHECK (btrim(reason) <> '' AND char_length(reason) <= 1000)");

        $this->addInvariantTriggers($hasLegacyAssignmentLink);
        $this->extendCourseAssignmentTransitionGuard();
        $this->replaceAttemptRls();
        $this->addGrantRls();
        $this->extendQuizContentRls();
    }

    private function addInvariantTriggers(bool $hasLegacyAssignmentLink): void
    {
        $immutableIdentity = $hasLegacyAssignmentLink
            ? '(OLD.quiz_id, OLD.user_id, OLD.tenant_id, OLD.module_assignment_id, OLD.assessment_purpose, OLD.course_assignment_id, OLD.learning_item_id, OLD.attempt_number) IS DISTINCT FROM (NEW.quiz_id, NEW.user_id, NEW.tenant_id, NEW.module_assignment_id, NEW.assessment_purpose, NEW.course_assignment_id, NEW.learning_item_id, NEW.attempt_number)'
            : '(OLD.quiz_id, OLD.user_id, OLD.tenant_id, OLD.course_assignment_id, OLD.learning_item_id, OLD.attempt_number) IS DISTINCT FROM (NEW.quiz_id, NEW.user_id, NEW.tenant_id, NEW.course_assignment_id, NEW.learning_item_id, NEW.attempt_number)';
        DB::statement(<<<SQL
            CREATE OR REPLACE FUNCTION enforce_course_quiz_attempt_invariants()
            RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE assignment_tenant uuid;
            DECLARE assignment_learner bigint;
            DECLARE assignment_version bigint;
            DECLARE item_version bigint;
            DECLARE placed_quiz bigint;
            BEGIN
                IF TG_OP = 'UPDATE' AND {$immutableIdentity} THEN
                    RAISE EXCEPTION 'Quiz attempt ownership and numbering are immutable.' USING ERRCODE = '23514';
                END IF;

                IF NEW.course_assignment_id IS NULL THEN
                    RETURN NEW;
                END IF;

                SELECT tenant_id, learner_id, course_version_id
                INTO assignment_tenant, assignment_learner, assignment_version
                FROM course_assignments WHERE id = NEW.course_assignment_id;
                SELECT module.course_version_id INTO item_version
                FROM learning_items item JOIN course_modules module ON module.id = item.course_module_id
                WHERE item.id = NEW.learning_item_id AND item.type = 'quiz';
                SELECT quiz_id INTO placed_quiz FROM quiz_placements WHERE learning_item_id = NEW.learning_item_id;

                IF assignment_tenant IS DISTINCT FROM NEW.tenant_id
                    OR assignment_learner IS DISTINCT FROM NEW.user_id
                    OR assignment_version IS DISTINCT FROM item_version
                    OR placed_quiz IS DISTINCT FROM NEW.quiz_id
                    OR NOT EXISTS (SELECT 1 FROM quizzes quiz WHERE quiz.id = NEW.quiz_id AND quiz.course_version_id = assignment_version) THEN
                    RAISE EXCEPTION 'Course Quiz attempt linkage is invalid.' USING ERRCODE = '23514';
                END IF;

                RETURN NEW;
            END;
            \$\$
        SQL);
        DB::statement('CREATE TRIGGER quiz_attempts_course_invariants BEFORE INSERT OR UPDATE ON quiz_attempts FOR EACH ROW EXECUTE FUNCTION enforce_course_quiz_attempt_invariants()');

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION enforce_course_quiz_grant_invariants()
            RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE assignment_row course_assignments%ROWTYPE;
            DECLARE item_version bigint;
            DECLARE first_incomplete_required bigint;
            DECLARE base_limit integer;
            DECLARE attempts_used integer;
            DECLARE grants_used integer;
            BEGIN
                IF TG_OP <> 'INSERT' THEN
                    RAISE EXCEPTION 'Course Quiz attempt grants are append-only.' USING ERRCODE = '23514';
                END IF;

                SELECT * INTO assignment_row FROM course_assignments WHERE id = NEW.course_assignment_id;
                SELECT module.course_version_id INTO item_version
                FROM learning_items item JOIN course_modules module ON module.id = item.course_module_id
                WHERE item.id = NEW.learning_item_id AND item.type = 'quiz' AND item.is_required = true;
                SELECT item.id INTO first_incomplete_required
                FROM course_modules module
                JOIN learning_items item ON item.course_module_id = module.id
                LEFT JOIN course_item_completions completion
                  ON completion.course_assignment_id = assignment_row.id AND completion.learning_item_id = item.id
                WHERE module.course_version_id = assignment_row.course_version_id
                  AND item.is_required = true AND completion.id IS NULL
                ORDER BY module.position, item.position LIMIT 1;
                SELECT placement.base_attempt_limit INTO base_limit
                FROM quiz_placements placement WHERE placement.learning_item_id = NEW.learning_item_id;
                SELECT count(*) INTO attempts_used FROM quiz_attempts
                WHERE course_assignment_id = NEW.course_assignment_id AND learning_item_id = NEW.learning_item_id
                  AND status IN ('submitted', 'expired');
                SELECT count(*) INTO grants_used FROM course_quiz_attempt_grants
                WHERE course_assignment_id = NEW.course_assignment_id AND learning_item_id = NEW.learning_item_id;

                IF assignment_row.id IS NULL
                    OR assignment_row.tenant_id IS DISTINCT FROM NEW.tenant_id
                    OR assignment_row.status <> 'needs_attention'
                    OR assignment_row.course_version_id IS DISTINCT FROM item_version
                    OR first_incomplete_required IS DISTINCT FROM NEW.learning_item_id
                    OR base_limit IS NULL OR attempts_used < base_limit + grants_used
                    OR EXISTS (SELECT 1 FROM course_item_completions WHERE course_assignment_id = NEW.course_assignment_id AND learning_item_id = NEW.learning_item_id) THEN
                    RAISE EXCEPTION 'Course Quiz attempt grant is not currently eligible.' USING ERRCODE = '23514';
                END IF;

                RETURN NEW;
            END;
            $$
        SQL);
        DB::statement('CREATE TRIGGER course_quiz_attempt_grants_invariants BEFORE INSERT OR UPDATE OR DELETE ON course_quiz_attempt_grants FOR EACH ROW EXECUTE FUNCTION enforce_course_quiz_grant_invariants()');
    }

    private function replaceAttemptRls(): void
    {
        DB::statement('DROP POLICY IF EXISTS quiz_attempts_tenant_isolation ON quiz_attempts');
        DB::statement(<<<'SQL'
            CREATE POLICY quiz_attempts_legacy_runtime ON quiz_attempts FOR ALL
            USING (
                course_assignment_id IS NULL AND (
                    tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                    OR user_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                    OR NULLIF(current_setting('app.role', true), '') = 'super_admin'
                )
            )
            WITH CHECK (
                course_assignment_id IS NULL AND (
                    tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                    OR NULLIF(current_setting('app.role', true), '') = 'super_admin'
                )
            )
        SQL);
        DB::statement(<<<'SQL'
            CREATE POLICY quiz_attempts_course_select ON quiz_attempts FOR SELECT USING (
                course_assignment_id IS NOT NULL
                AND tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                AND (
                    user_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                    OR NULLIF(current_setting('app.role', true), '') = 'tenant_admin'
                )
            )
        SQL);
        DB::statement(<<<'SQL'
            CREATE POLICY quiz_attempts_course_insert ON quiz_attempts FOR INSERT WITH CHECK (
                course_assignment_id IS NOT NULL
                AND NULLIF(current_setting('app.role', true), '') = 'user'
                AND user_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                AND tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
            )
        SQL);
        DB::statement(<<<'SQL'
            CREATE POLICY quiz_attempts_course_update ON quiz_attempts FOR UPDATE
            USING (
                course_assignment_id IS NOT NULL
                AND NULLIF(current_setting('app.role', true), '') = 'user'
                AND user_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                AND tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
            )
            WITH CHECK (
                course_assignment_id IS NOT NULL
                AND NULLIF(current_setting('app.role', true), '') = 'user'
                AND user_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                AND tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
            )
        SQL);
    }

    private function extendCourseAssignmentTransitionGuard(): void
    {
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION enforce_course_assignment_invariants()
            RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE actor_role text := NULLIF(current_setting('app.role', true), '');
            DECLARE actor_id bigint := NULLIF(current_setting('app.user_id', true), '')::bigint;
            DECLARE grant_id bigint := NULLIF(current_setting('app.course_quiz_grant_id', true), '')::bigint;
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    IF (OLD.tenant_id, OLD.learner_id, OLD.course_id, OLD.course_version_id, OLD.assigned_by, OLD.assigned_at)
                        IS DISTINCT FROM
                       (NEW.tenant_id, NEW.learner_id, NEW.course_id, NEW.course_version_id, NEW.assigned_by, NEW.assigned_at) THEN
                        RAISE EXCEPTION 'Course assignment identity and pinned version are immutable.' USING ERRCODE = '23514';
                    END IF;

                    IF OLD.status = 'assigned' AND NEW.status NOT IN ('assigned', 'in_progress', 'cancelled')
                        OR OLD.status = 'in_progress' AND NEW.status NOT IN ('in_progress', 'needs_attention', 'completed', 'cancelled')
                        OR OLD.status = 'needs_attention' AND NEW.status NOT IN ('needs_attention', 'in_progress', 'cancelled')
                        OR OLD.status IN ('completed', 'cancelled') AND NEW.status <> OLD.status THEN
                        RAISE EXCEPTION 'Illegal Course assignment status transition.' USING ERRCODE = '23514';
                    END IF;

                    IF NEW.status = 'cancelled' AND OLD.status <> 'cancelled' AND actor_role IS NOT NULL
                        AND (actor_role <> 'tenant_admin' OR actor_id IS DISTINCT FROM NEW.cancelled_by) THEN
                        RAISE EXCEPTION 'Only the acting Tenant Admin may cancel a Course assignment.' USING ERRCODE = '42501';
                    END IF;

                    IF OLD.status = 'needs_attention' AND NEW.status = 'in_progress' AND actor_role IS NOT NULL
                        AND (actor_role <> 'tenant_admin' OR NOT EXISTS (
                            SELECT 1 FROM course_quiz_attempt_grants attempt_grant
                            WHERE attempt_grant.id = grant_id AND attempt_grant.course_assignment_id = NEW.id AND attempt_grant.granted_by = actor_id
                        )) THEN
                        RAISE EXCEPTION 'Needs Attention requires the acting Tenant Admin grant.' USING ERRCODE = '42501';
                    END IF;

                    IF NEW.status IN ('in_progress', 'completed') AND NEW.status <> OLD.status AND actor_role IS NOT NULL
                        AND NOT (OLD.status = 'needs_attention' AND NEW.status = 'in_progress')
                        AND (actor_role <> 'user' OR actor_id IS DISTINCT FROM NEW.learner_id) THEN
                        RAISE EXCEPTION 'Only the assigned learner may advance Course runtime state.' USING ERRCODE = '42501';
                    END IF;
                END IF;

                RETURN NEW;
            END;
            $$
        SQL);
    }

    private function addGrantRls(): void
    {
        DB::statement('ALTER TABLE course_quiz_attempt_grants ENABLE ROW LEVEL SECURITY');
        DB::statement(<<<'SQL'
            CREATE POLICY course_quiz_grants_select ON course_quiz_attempt_grants FOR SELECT USING (
                tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                AND (
                    NULLIF(current_setting('app.role', true), '') = 'tenant_admin'
                    OR EXISTS (
                        SELECT 1 FROM course_assignments assignment
                        WHERE assignment.id = course_quiz_attempt_grants.course_assignment_id
                          AND assignment.learner_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                    )
                )
            )
        SQL);
        DB::statement(<<<'SQL'
            CREATE POLICY course_quiz_grants_insert ON course_quiz_attempt_grants FOR INSERT WITH CHECK (
                tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                AND granted_by = NULLIF(current_setting('app.user_id', true), '')::bigint
                AND NULLIF(current_setting('app.role', true), '') = 'tenant_admin'
            )
        SQL);
    }

    private function extendQuizContentRls(): void
    {
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION course_quiz_runtime_allows_item(requested_item_id bigint)
            RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public SET row_security = off AS $$
                SELECT NULLIF(current_setting('app.role', true), '') = 'user'
                  AND EXISTS (
                    SELECT 1 FROM learning_items item
                    JOIN course_modules module ON module.id = item.course_module_id
                    JOIN course_versions version ON version.id = module.course_version_id AND version.state = 'published'
                    JOIN course_assignments assignment ON assignment.course_version_id = version.id
                    JOIN subscriptions subscription ON subscription.tenant_id = assignment.tenant_id
                    WHERE item.id = requested_item_id AND item.type = 'quiz'
                      AND assignment.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                      AND assignment.learner_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                      AND assignment.status <> 'cancelled'
                      AND subscription.status = 'active'
                      AND (subscription.started_at IS NULL OR subscription.started_at <= CURRENT_TIMESTAMP)
                      AND (subscription.ends_at IS NULL OR subscription.ends_at > CURRENT_TIMESTAMP)
                  )
            $$
        SQL);
        DB::statement('CREATE POLICY quiz_placements_course_learner_select ON quiz_placements FOR SELECT USING (course_quiz_runtime_allows_item(quiz_placements.learning_item_id))');
        DB::statement('CREATE POLICY quizzes_course_learner_select ON quizzes FOR SELECT USING (course_version_id IS NOT NULL AND EXISTS (SELECT 1 FROM quiz_placements placement WHERE placement.quiz_id = quizzes.id AND course_quiz_runtime_allows_item(placement.learning_item_id)))');
        DB::statement('CREATE POLICY quiz_questions_course_learner_select ON quiz_questions FOR SELECT USING (EXISTS (SELECT 1 FROM quiz_placements placement WHERE placement.quiz_id = quiz_questions.quiz_id AND course_quiz_runtime_allows_item(placement.learning_item_id)))');
    }

    public function down(): void
    {
        if (DB::table('quiz_attempts')->whereNotNull('course_assignment_id')->exists()
            || DB::table('course_quiz_attempt_grants')->exists()) {
            throw new RuntimeException('Cannot roll back Course Quiz runtime while Course attempts or grants exist.');
        }

        DB::statement('DROP POLICY IF EXISTS quiz_questions_course_learner_select ON quiz_questions');
        DB::statement('DROP POLICY IF EXISTS quizzes_course_learner_select ON quizzes');
        DB::statement('DROP POLICY IF EXISTS quiz_placements_course_learner_select ON quiz_placements');
        DB::statement('DROP FUNCTION IF EXISTS course_quiz_runtime_allows_item(bigint)');
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION enforce_course_assignment_invariants()
            RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE actor_role text := NULLIF(current_setting('app.role', true), '');
            DECLARE actor_id bigint := NULLIF(current_setting('app.user_id', true), '')::bigint;
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    IF (OLD.tenant_id, OLD.learner_id, OLD.course_id, OLD.course_version_id, OLD.assigned_by, OLD.assigned_at)
                        IS DISTINCT FROM
                       (NEW.tenant_id, NEW.learner_id, NEW.course_id, NEW.course_version_id, NEW.assigned_by, NEW.assigned_at) THEN
                        RAISE EXCEPTION 'Course assignment identity and pinned version are immutable.' USING ERRCODE = '23514';
                    END IF;
                    IF OLD.status = 'assigned' AND NEW.status NOT IN ('assigned', 'in_progress', 'cancelled')
                        OR OLD.status = 'in_progress' AND NEW.status NOT IN ('in_progress', 'needs_attention', 'completed', 'cancelled')
                        OR OLD.status = 'needs_attention' AND NEW.status NOT IN ('needs_attention', 'in_progress', 'cancelled')
                        OR OLD.status IN ('completed', 'cancelled') AND NEW.status <> OLD.status THEN
                        RAISE EXCEPTION 'Illegal Course assignment status transition.' USING ERRCODE = '23514';
                    END IF;
                    IF NEW.status = 'cancelled' AND OLD.status <> 'cancelled' AND actor_role IS NOT NULL
                        AND (actor_role <> 'tenant_admin' OR actor_id IS DISTINCT FROM NEW.cancelled_by) THEN
                        RAISE EXCEPTION 'Only the acting Tenant Admin may cancel a Course assignment.' USING ERRCODE = '42501';
                    END IF;
                    IF NEW.status IN ('in_progress', 'completed') AND NEW.status <> OLD.status AND actor_role IS NOT NULL
                        AND (actor_role <> 'user' OR actor_id IS DISTINCT FROM NEW.learner_id) THEN
                        RAISE EXCEPTION 'Only the assigned learner may advance Course runtime state.' USING ERRCODE = '42501';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$
        SQL);
        Schema::dropIfExists('course_quiz_attempt_grants');
        DB::statement('DROP FUNCTION IF EXISTS enforce_course_quiz_grant_invariants()');
        DB::statement('DROP POLICY IF EXISTS quiz_attempts_course_update ON quiz_attempts');
        DB::statement('DROP POLICY IF EXISTS quiz_attempts_course_insert ON quiz_attempts');
        DB::statement('DROP POLICY IF EXISTS quiz_attempts_course_select ON quiz_attempts');
        DB::statement('DROP POLICY IF EXISTS quiz_attempts_legacy_runtime ON quiz_attempts');
        DB::statement(<<<'SQL'
            CREATE POLICY quiz_attempts_tenant_isolation ON quiz_attempts FOR ALL
            USING (
                tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                OR user_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                OR NULLIF(current_setting('app.role', true), '') = 'super_admin'
            )
            WITH CHECK (
                tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                OR NULLIF(current_setting('app.role', true), '') = 'super_admin'
            )
        SQL);
        DB::statement('DROP TRIGGER IF EXISTS quiz_attempts_course_invariants ON quiz_attempts');
        DB::statement('DROP FUNCTION IF EXISTS enforce_course_quiz_attempt_invariants()');
        DB::statement('DROP INDEX IF EXISTS quiz_attempts_course_assignment_status_index');
        DB::statement('DROP INDEX IF EXISTS quiz_attempts_one_active_course_item');
        DB::statement('DROP INDEX IF EXISTS quiz_attempts_course_attempt_number_unique');
        DB::statement('ALTER TABLE quiz_attempts DROP CONSTRAINT IF EXISTS quiz_attempts_attempt_number_check');
        DB::statement('ALTER TABLE quiz_attempts DROP CONSTRAINT IF EXISTS quiz_attempts_owner_check');
        DB::statement('ALTER TABLE quiz_attempts DROP CONSTRAINT IF EXISTS quiz_attempts_course_assignment_tenant_fk');
        Schema::table('quiz_attempts', function (Blueprint $table) {
            $table->dropForeign(['learning_item_id']);
            $table->dropColumn(['course_assignment_id', 'learning_item_id', 'attempt_number']);
        });
        if (Schema::hasColumn('quiz_attempts', 'module_assignment_id') && Schema::hasColumn('quiz_attempts', 'assessment_purpose')) {
            DB::statement('ALTER TABLE quiz_attempts ALTER COLUMN module_assignment_id SET NOT NULL');
            DB::statement('ALTER TABLE quiz_attempts ALTER COLUMN assessment_purpose SET NOT NULL');
        }
    }
};
