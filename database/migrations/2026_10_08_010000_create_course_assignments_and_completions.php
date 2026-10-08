<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_assignments', function (Blueprint $table) {
            $table->id();
            $table->uuid('tenant_id');
            $table->foreignId('learner_id');
            $table->foreignId('course_id')->constrained('courses')->restrictOnDelete();
            $table->foreignId('course_version_id');
            $table->foreignId('assigned_by');
            $table->string('status', 30)->default('assigned');
            $table->timestampTz('assigned_at');
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable();
            $table->string('cancellation_reason', 1000)->nullable();
            $table->timestampsTz();

            $table->unique(['id', 'tenant_id']);
            $table->index(['tenant_id', 'learner_id', 'status']);
        });

        DB::statement('ALTER TABLE course_assignments ADD CONSTRAINT course_assignments_tenant_fk FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE course_assignments ADD CONSTRAINT course_assignments_learner_tenant_fk FOREIGN KEY (tenant_id, learner_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE course_assignments ADD CONSTRAINT course_assignments_assigner_tenant_fk FOREIGN KEY (tenant_id, assigned_by) REFERENCES users (tenant_id, id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE course_assignments ADD CONSTRAINT course_assignments_canceller_tenant_fk FOREIGN KEY (tenant_id, cancelled_by) REFERENCES users (tenant_id, id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE course_assignments ADD CONSTRAINT course_assignments_course_version_fk FOREIGN KEY (course_id, course_version_id) REFERENCES course_versions (course_id, id) ON DELETE RESTRICT');
        DB::statement("ALTER TABLE course_assignments ADD CONSTRAINT course_assignments_status_check CHECK (status IN ('assigned', 'in_progress', 'needs_attention', 'completed', 'cancelled'))");
        DB::statement(<<<'SQL'
            ALTER TABLE course_assignments
            ADD CONSTRAINT course_assignments_timeline_check CHECK (
                (status = 'assigned' AND started_at IS NULL AND completed_at IS NULL AND cancelled_at IS NULL AND cancelled_by IS NULL AND cancellation_reason IS NULL)
                OR (status IN ('in_progress', 'needs_attention') AND started_at IS NOT NULL AND completed_at IS NULL AND cancelled_at IS NULL AND cancelled_by IS NULL AND cancellation_reason IS NULL)
                OR (status = 'completed' AND started_at IS NOT NULL AND completed_at IS NOT NULL AND cancelled_at IS NULL AND cancelled_by IS NULL AND cancellation_reason IS NULL)
                OR (status = 'cancelled' AND completed_at IS NULL AND cancelled_at IS NOT NULL AND cancelled_by IS NOT NULL AND cancellation_reason IS NOT NULL AND btrim(cancellation_reason) <> '')
            )
        SQL);
        DB::statement('ALTER TABLE course_assignments ADD CONSTRAINT course_assignments_reason_length_check CHECK (cancellation_reason IS NULL OR char_length(cancellation_reason) <= 1000)');
        DB::statement('CREATE UNIQUE INDEX course_assignments_one_non_cancelled ON course_assignments (tenant_id, learner_id, course_id) WHERE status <> \'cancelled\'');

        Schema::create('course_item_completions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_assignment_id');
            $table->uuid('tenant_id');
            $table->foreignId('learning_item_id')->constrained('learning_items')->restrictOnDelete();
            $table->string('completion_method', 20);
            $table->timestampTz('completed_at');
            $table->timestampsTz();

            $table->unique(['course_assignment_id', 'learning_item_id']);
            $table->index(['tenant_id', 'course_assignment_id']);
        });
        DB::statement('ALTER TABLE course_item_completions ADD CONSTRAINT course_item_completions_assignment_tenant_fk FOREIGN KEY (course_assignment_id, tenant_id) REFERENCES course_assignments (id, tenant_id) ON DELETE RESTRICT');
        DB::statement("ALTER TABLE course_item_completions ADD CONSTRAINT course_item_completions_method_check CHECK (completion_method IN ('article', 'video', 'quiz'))");

        $this->addInvariantTriggers();
        $this->addRlsPolicies();
        $this->addTenantAssignmentContentPolicies();
        $this->extendPublishedContentPolicies();
    }

    private function addInvariantTriggers(): void
    {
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
        DB::statement('CREATE TRIGGER course_assignments_invariants BEFORE UPDATE ON course_assignments FOR EACH ROW EXECUTE FUNCTION enforce_course_assignment_invariants()');

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION enforce_course_item_completion_invariants()
            RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE pinned_version_id bigint;
            DECLARE item_version_id bigint;
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    RAISE EXCEPTION 'Course item completions are immutable.' USING ERRCODE = '23514';
                END IF;

                SELECT course_version_id INTO pinned_version_id
                FROM course_assignments WHERE id = NEW.course_assignment_id AND tenant_id = NEW.tenant_id;

                SELECT module.course_version_id INTO item_version_id
                FROM learning_items item
                JOIN course_modules module ON module.id = item.course_module_id
                WHERE item.id = NEW.learning_item_id;

                IF pinned_version_id IS NULL OR item_version_id IS DISTINCT FROM pinned_version_id THEN
                    RAISE EXCEPTION 'Completion item must belong to the assignment pinned Course Version.' USING ERRCODE = '23514';
                END IF;

                RETURN NEW;
            END;
            $$
        SQL);
        DB::statement('CREATE TRIGGER course_item_completions_invariants BEFORE INSERT OR UPDATE ON course_item_completions FOR EACH ROW EXECUTE FUNCTION enforce_course_item_completion_invariants()');
    }

    private function addRlsPolicies(): void
    {
        DB::statement('ALTER TABLE course_assignments ENABLE ROW LEVEL SECURITY');
        DB::statement(<<<'SQL'
            CREATE POLICY course_assignments_select ON course_assignments FOR SELECT USING (
                tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                AND (
                    (NULLIF(current_setting('app.role', true), '') = 'tenant_admin' AND EXISTS (
                        SELECT 1 FROM users actor WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                        AND actor.tenant_id = course_assignments.tenant_id AND actor.role = 'tenant_admin' AND actor.is_active AND actor.deleted_at IS NULL
                    ))
                    OR learner_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                )
            )
        SQL);
        DB::statement(<<<'SQL'
            CREATE POLICY course_assignments_insert ON course_assignments FOR INSERT WITH CHECK (
                tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                AND assigned_by = NULLIF(current_setting('app.user_id', true), '')::bigint
                AND NULLIF(current_setting('app.role', true), '') = 'tenant_admin'
            )
        SQL);
        DB::statement(<<<'SQL'
            CREATE POLICY course_assignments_update ON course_assignments FOR UPDATE
            USING (
                tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                AND (NULLIF(current_setting('app.role', true), '') = 'tenant_admin' OR learner_id = NULLIF(current_setting('app.user_id', true), '')::bigint)
            )
            WITH CHECK (
                tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                AND (NULLIF(current_setting('app.role', true), '') = 'tenant_admin' OR learner_id = NULLIF(current_setting('app.user_id', true), '')::bigint)
            )
        SQL);

        DB::statement('ALTER TABLE course_item_completions ENABLE ROW LEVEL SECURITY');
        DB::statement(<<<'SQL'
            CREATE POLICY course_item_completions_select ON course_item_completions FOR SELECT USING (
                tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                AND EXISTS (
                    SELECT 1 FROM course_assignments assignment
                    WHERE assignment.id = course_item_completions.course_assignment_id
                    AND (assignment.learner_id = NULLIF(current_setting('app.user_id', true), '')::bigint OR NULLIF(current_setting('app.role', true), '') = 'tenant_admin')
                )
            )
        SQL);
        DB::statement(<<<'SQL'
            CREATE POLICY course_item_completions_insert ON course_item_completions FOR INSERT WITH CHECK (
                tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                AND NULLIF(current_setting('app.role', true), '') = 'user'
                AND EXISTS (
                    SELECT 1 FROM course_assignments assignment
                    WHERE assignment.id = course_item_completions.course_assignment_id
                    AND assignment.learner_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                    AND assignment.status IN ('assigned', 'in_progress', 'needs_attention')
                )
            )
        SQL);
    }

    private function extendPublishedContentPolicies(): void
    {
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION course_runtime_allows_version(requested_version_id bigint)
            RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public SET row_security = off AS $$
                SELECT NULLIF(current_setting('app.role', true), '') = 'user'
                  AND EXISTS (
                    SELECT 1 FROM course_assignments assignment
                    JOIN course_versions version ON version.id = assignment.course_version_id AND version.state = 'published'
                    WHERE assignment.course_version_id = requested_version_id
                      AND assignment.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                      AND assignment.learner_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                      AND assignment.status <> 'cancelled'
                      AND EXISTS (
                        SELECT 1 FROM subscriptions subscription
                        WHERE subscription.tenant_id = assignment.tenant_id
                          AND subscription.status = 'active'
                          AND (subscription.started_at IS NULL OR subscription.started_at <= CURRENT_TIMESTAMP)
                          AND (subscription.ends_at IS NULL OR subscription.ends_at > CURRENT_TIMESTAMP)
                      )
                  )
            $$
        SQL);
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION course_runtime_allows_course(requested_course_id bigint)
            RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public SET row_security = off AS $$
                SELECT EXISTS (
                    SELECT 1 FROM course_assignments assignment
                    WHERE assignment.course_id = requested_course_id
                      AND course_runtime_allows_version(assignment.course_version_id)
                )
            $$
        SQL);

        $conditions = [
            'courses' => 'course_runtime_allows_course(courses.id)',
            'course_versions' => 'course_runtime_allows_version(course_versions.id)',
            'course_modules' => 'course_runtime_allows_version(course_modules.course_version_id)',
            'learning_items' => 'EXISTS (SELECT 1 FROM course_modules module WHERE module.id = learning_items.course_module_id AND course_runtime_allows_version(module.course_version_id))',
            'article_contents' => 'EXISTS (SELECT 1 FROM learning_items item JOIN course_modules module ON module.id = item.course_module_id WHERE item.id = article_contents.learning_item_id AND course_runtime_allows_version(module.course_version_id))',
            'media_assets' => 'course_runtime_allows_version(media_assets.course_version_id)',
        ];

        foreach ($conditions as $table => $condition) {
            DB::statement(<<<SQL
                CREATE POLICY {$table}_assigned_learner_select ON {$table} FOR SELECT USING (
                    {$condition}
                )
            SQL);
        }
    }

    private function addTenantAssignmentContentPolicies(): void
    {
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION course_tenant_admin_can_assign_course(requested_course_id bigint)
            RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public SET row_security = off AS $$
                SELECT NULLIF(current_setting('app.role', true), '') = 'tenant_admin'
                  AND EXISTS (
                    SELECT 1 FROM users actor
                    JOIN subscriptions subscription ON subscription.tenant_id = actor.tenant_id
                    JOIN package_course entitlement ON entitlement.package_id = subscription.package_id
                    JOIN courses course ON course.id = entitlement.course_id
                    JOIN course_versions version ON version.id = course.current_published_version_id
                    WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                      AND actor.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                      AND actor.role = 'tenant_admin' AND actor.is_active AND actor.deleted_at IS NULL
                      AND subscription.status = 'active'
                      AND (subscription.started_at IS NULL OR subscription.started_at <= CURRENT_TIMESTAMP)
                      AND (subscription.ends_at IS NULL OR subscription.ends_at > CURRENT_TIMESTAMP)
                      AND entitlement.course_id = requested_course_id
                      AND course.retired_at IS NULL AND version.state = 'published'
                  )
            $$
        SQL);
        DB::statement('CREATE POLICY courses_tenant_assignment_select ON courses FOR SELECT USING (course_tenant_admin_can_assign_course(courses.id))');
        DB::statement(<<<'SQL'
            CREATE POLICY course_versions_tenant_assignment_select ON course_versions FOR SELECT USING (
                EXISTS (
                    SELECT 1 FROM courses course
                    WHERE course.current_published_version_id = course_versions.id
                      AND course_tenant_admin_can_assign_course(course.id)
                )
            )
        SQL);
    }

    public function down(): void
    {
        foreach (['courses', 'course_versions', 'course_modules', 'learning_items', 'article_contents', 'media_assets'] as $table) {
            DB::statement("DROP POLICY IF EXISTS {$table}_assigned_learner_select ON {$table}");
        }
        DB::statement('DROP POLICY IF EXISTS course_versions_tenant_assignment_select ON course_versions');
        DB::statement('DROP POLICY IF EXISTS courses_tenant_assignment_select ON courses');
        DB::statement('DROP FUNCTION IF EXISTS course_tenant_admin_can_assign_course(bigint)');
        DB::statement('DROP FUNCTION IF EXISTS course_runtime_allows_course(bigint)');
        DB::statement('DROP FUNCTION IF EXISTS course_runtime_allows_version(bigint)');
        Schema::dropIfExists('course_item_completions');
        DB::statement('DROP FUNCTION IF EXISTS enforce_course_item_completion_invariants()');
        DB::statement('DROP TRIGGER IF EXISTS course_assignments_invariants ON course_assignments');
        Schema::dropIfExists('course_assignments');
        DB::statement('DROP FUNCTION IF EXISTS enforce_course_assignment_invariants()');
    }
};
