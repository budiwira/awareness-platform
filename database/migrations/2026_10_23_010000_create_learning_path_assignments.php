<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('learning_path_assignments', function (Blueprint $table) {
            $table->id();
            $table->uuid('tenant_id');
            $table->foreignId('learner_id');
            $table->foreignId('learning_path_id')->constrained('learning_paths')->restrictOnDelete();
            $table->string('path_code_snapshot', 100);
            $table->string('path_name_snapshot');
            $table->text('path_description_snapshot')->nullable();
            $table->string('completion_policy', 40)->default('accept_existing_completion');
            $table->string('status', 20)->default('active');
            $table->foreignId('assigned_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('assigned_at');
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('cancellation_reason', 1000)->nullable();
            $table->timestampsTz();
            $table->unique(['id', 'tenant_id', 'learner_id'], 'learning_path_assignments_ancestry_unique');
            $table->index(['tenant_id', 'learner_id', 'status'], 'learning_path_assignments_learner_idx');
        });
        DB::statement('ALTER TABLE learning_path_assignments ADD CONSTRAINT learning_path_assignments_tenant_fk FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE learning_path_assignments ADD CONSTRAINT learning_path_assignments_learner_fk FOREIGN KEY (tenant_id, learner_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT');
        DB::statement("ALTER TABLE learning_path_assignments ADD CONSTRAINT learning_path_assignments_status_check CHECK (status IN ('active', 'completed', 'cancelled'))");
        DB::statement("ALTER TABLE learning_path_assignments ADD CONSTRAINT learning_path_assignments_policy_check CHECK (completion_policy IN ('accept_existing_completion', 'require_fresh_completion'))");
        DB::statement("ALTER TABLE learning_path_assignments ADD CONSTRAINT learning_path_assignments_terminal_evidence_check CHECK ((status = 'active' AND completed_at IS NULL AND cancelled_at IS NULL AND cancelled_by IS NULL AND cancellation_reason IS NULL) OR (status = 'completed' AND completed_at IS NOT NULL AND cancelled_at IS NULL AND cancelled_by IS NULL AND cancellation_reason IS NULL) OR (status = 'cancelled' AND completed_at IS NULL AND cancelled_at IS NOT NULL AND cancelled_by IS NOT NULL AND cancellation_reason IS NOT NULL AND btrim(cancellation_reason) <> ''))");
        DB::statement("CREATE UNIQUE INDEX learning_path_assignments_one_active ON learning_path_assignments (tenant_id, learner_id, learning_path_id) WHERE status = 'active'");

        Schema::create('learning_path_assignment_courses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('learning_path_assignment_id');
            $table->uuid('tenant_id');
            $table->foreignId('learner_id');
            $table->foreignId('course_id');
            $table->foreignId('course_version_id');
            $table->unsignedInteger('position');
            $table->boolean('is_required');
            $table->foreignId('course_assignment_id');
            $table->timestampsTz();
            $table->unique(['learning_path_assignment_id', 'course_id'], 'learning_path_assignment_courses_course_unique');
            $table->unique(['learning_path_assignment_id', 'position'], 'learning_path_assignment_courses_position_unique');
            $table->index(['course_assignment_id', 'learning_path_assignment_id'], 'learning_path_assignment_courses_resolution_idx');
        });
        DB::statement('ALTER TABLE learning_path_assignment_courses ADD CONSTRAINT learning_path_assignment_courses_path_fk FOREIGN KEY (learning_path_assignment_id, tenant_id, learner_id) REFERENCES learning_path_assignments (id, tenant_id, learner_id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE learning_path_assignment_courses ADD CONSTRAINT learning_path_assignment_courses_version_fk FOREIGN KEY (course_id, course_version_id) REFERENCES course_versions (course_id, id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE learning_path_assignment_courses ADD CONSTRAINT learning_path_assignment_courses_assignment_fk FOREIGN KEY (course_assignment_id, tenant_id, learner_id, course_id, course_version_id) REFERENCES course_assignments (id, tenant_id, learner_id, course_id, course_version_id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE learning_path_assignment_courses ADD CONSTRAINT learning_path_assignment_courses_position_check CHECK (position > 0)');

        $this->addImmutability();
        $this->addRls();
    }

    private function addImmutability(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.enforce_learning_path_assignment_immutability()
            RETURNS trigger LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog AS $function$
            BEGIN
                IF OLD.status IN ('completed', 'cancelled') THEN
                    RAISE EXCEPTION 'Terminal Learning Path assignments are immutable.' USING ERRCODE = '23514';
                END IF;
                IF OLD.tenant_id IS DISTINCT FROM NEW.tenant_id OR OLD.learner_id IS DISTINCT FROM NEW.learner_id
                    OR OLD.learning_path_id IS DISTINCT FROM NEW.learning_path_id OR OLD.path_code_snapshot IS DISTINCT FROM NEW.path_code_snapshot
                    OR OLD.path_name_snapshot IS DISTINCT FROM NEW.path_name_snapshot OR OLD.path_description_snapshot IS DISTINCT FROM NEW.path_description_snapshot
                    OR OLD.completion_policy IS DISTINCT FROM NEW.completion_policy OR OLD.assigned_by IS DISTINCT FROM NEW.assigned_by
                    OR OLD.assigned_at IS DISTINCT FROM NEW.assigned_at THEN
                    RAISE EXCEPTION 'Learning Path assignment snapshots are immutable.' USING ERRCODE = '23514';
                END IF;
                IF NEW.status NOT IN ('completed', 'cancelled') THEN
                    RAISE EXCEPTION 'Learning Path assignment lifecycle transition is invalid.' USING ERRCODE = '23514';
                END IF;
                IF NEW.status = 'completed' AND (NOT EXISTS (SELECT 1 FROM public.learning_path_assignment_courses snapshot WHERE snapshot.learning_path_assignment_id = OLD.id AND snapshot.is_required) OR EXISTS (SELECT 1 FROM public.learning_path_assignment_courses snapshot JOIN public.course_assignments assignment ON assignment.id = snapshot.course_assignment_id WHERE snapshot.learning_path_assignment_id = OLD.id AND snapshot.is_required AND assignment.status <> 'completed')) THEN
                    RAISE EXCEPTION 'Required Course assignments are not complete.' USING ERRCODE = '23514';
                END IF;
                IF NEW.status = 'cancelled' AND NULLIF(current_setting('app.role', true), '') IS NOT NULL AND NULLIF(current_setting('app.role', true), '') <> 'tenant_admin' THEN
                    RAISE EXCEPTION 'Only a Tenant Admin may cancel a Learning Path assignment.' USING ERRCODE = '42501';
                END IF;
                RETURN NEW;
            END;
            $function$;
        SQL);
        DB::statement('CREATE TRIGGER learning_path_assignments_immutable BEFORE UPDATE ON learning_path_assignments FOR EACH ROW EXECUTE FUNCTION public.enforce_learning_path_assignment_immutability()');
        DB::statement("CREATE OR REPLACE FUNCTION public.enforce_learning_path_assignment_course_immutability() RETURNS trigger LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog AS 'BEGIN IF TG_OP <> ''INSERT'' THEN RAISE EXCEPTION ''Learning Path Course snapshots are immutable.'' USING ERRCODE = ''23514''; END IF; RETURN NEW; END;' ");
        DB::statement('CREATE TRIGGER learning_path_assignment_courses_immutable BEFORE UPDATE OR DELETE ON learning_path_assignment_courses FOR EACH ROW EXECUTE FUNCTION public.enforce_learning_path_assignment_course_immutability()');
    }

    private function addRls(): void
    {
        foreach (['learning_path_assignments', 'learning_path_assignment_courses'] as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("REVOKE ALL ON {$table} FROM PUBLIC");
            DB::statement("REVOKE ALL ON {$table} FROM awareness_app");
            $tenantAdmin = "{$table}.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid AND NULLIF(current_setting('app.role', true), '') = 'tenant_admin' AND EXISTS (SELECT 1 FROM users actor WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint AND actor.tenant_id = {$table}.tenant_id AND actor.role = 'tenant_admin' AND actor.is_active AND actor.deleted_at IS NULL)";
            $learner = "{$table}.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid AND {$table}.learner_id = NULLIF(current_setting('app.user_id', true), '')::bigint AND NULLIF(current_setting('app.role', true), '') = 'user' AND EXISTS (SELECT 1 FROM users actor WHERE actor.id = {$table}.learner_id AND actor.tenant_id = {$table}.tenant_id AND actor.role = 'user' AND actor.is_active AND actor.deleted_at IS NULL)";
            DB::statement("CREATE POLICY {$table}_select ON {$table} FOR SELECT USING (({$tenantAdmin}) OR ({$learner}))");
            DB::statement("CREATE POLICY {$table}_insert ON {$table} FOR INSERT WITH CHECK ({$tenantAdmin})");
        }
        DB::statement('CREATE POLICY learning_path_assignments_update ON learning_path_assignments FOR UPDATE USING (tenant_id = NULLIF(current_setting(\'app.tenant_id\', true), \'\')::uuid AND NULLIF(current_setting(\'app.role\', true), \'\') = \'tenant_admin\' AND EXISTS (SELECT 1 FROM users actor WHERE actor.id = NULLIF(current_setting(\'app.user_id\', true), \'\')::bigint AND actor.tenant_id = learning_path_assignments.tenant_id AND actor.role = \'tenant_admin\' AND actor.is_active AND actor.deleted_at IS NULL)) WITH CHECK (tenant_id = NULLIF(current_setting(\'app.tenant_id\', true), \'\')::uuid)');
        DB::statement('CREATE POLICY learning_path_assignments_learner_completion_update ON learning_path_assignments FOR UPDATE USING (tenant_id = NULLIF(current_setting(\'app.tenant_id\', true), \'\')::uuid AND learner_id = NULLIF(current_setting(\'app.user_id\', true), \'\')::bigint AND NULLIF(current_setting(\'app.role\', true), \'\') = \'user\') WITH CHECK (tenant_id = NULLIF(current_setting(\'app.tenant_id\', true), \'\')::uuid AND learner_id = NULLIF(current_setting(\'app.user_id\', true), \'\')::bigint AND status = \'completed\')');
        DB::statement('GRANT SELECT, INSERT, UPDATE ON learning_path_assignments TO awareness_app');
        DB::statement('GRANT SELECT, INSERT ON learning_path_assignment_courses TO awareness_app');
        DB::statement('REVOKE ALL ON SEQUENCE learning_path_assignments_id_seq, learning_path_assignment_courses_id_seq FROM PUBLIC');
        DB::statement('GRANT USAGE, SELECT ON SEQUENCE learning_path_assignments_id_seq, learning_path_assignment_courses_id_seq TO awareness_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('learning_path_assignment_courses');
        Schema::dropIfExists('learning_path_assignments');
        DB::statement('DROP FUNCTION IF EXISTS public.enforce_learning_path_assignment_course_immutability()');
        DB::statement('DROP FUNCTION IF EXISTS public.enforce_learning_path_assignment_immutability()');
    }
};
