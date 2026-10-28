<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_targeted_remediations', function (Blueprint $table) {
            $table->id();
            $table->uuid('tenant_id');
            $table->foreignId('learner_id');
            $table->foreignId('source_course_assignment_id');
            $table->foreignId('source_learning_item_id')->constrained('learning_items')->restrictOnDelete();
            $table->foreignId('source_quiz_attempt_id')->constrained('quiz_attempts')->restrictOnDelete();
            $table->foreignId('source_course_id');
            $table->foreignId('source_course_version_id');
            $table->foreignId('target_course_id');
            $table->foreignId('target_course_version_id');
            $table->foreignId('target_course_assignment_id');
            $table->string('reason', 1000);
            $table->string('status', 20)->default('active');
            $table->foreignId('assigned_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('assigned_at');
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('cancellation_reason', 1000)->nullable();
            $table->timestampsTz();
            $table->unique(['id', 'tenant_id', 'learner_id'], 'course_targeted_remediations_ancestry_unique');
            $table->index(['tenant_id', 'learner_id', 'status'], 'course_targeted_remediations_learner_idx');
            $table->index(['target_course_assignment_id', 'status'], 'course_targeted_remediations_target_idx');
        });

        DB::statement('ALTER TABLE course_targeted_remediations ADD CONSTRAINT course_targeted_remediations_tenant_fk FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE course_targeted_remediations ADD CONSTRAINT course_targeted_remediations_learner_fk FOREIGN KEY (tenant_id, learner_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE course_targeted_remediations ADD CONSTRAINT course_targeted_remediations_source_assignment_fk FOREIGN KEY (source_course_assignment_id, tenant_id, learner_id, source_course_id, source_course_version_id) REFERENCES course_assignments (id, tenant_id, learner_id, course_id, course_version_id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE course_targeted_remediations ADD CONSTRAINT course_targeted_remediations_target_assignment_fk FOREIGN KEY (target_course_assignment_id, tenant_id, learner_id, target_course_id, target_course_version_id) REFERENCES course_assignments (id, tenant_id, learner_id, course_id, course_version_id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE course_targeted_remediations ADD CONSTRAINT course_targeted_remediations_source_version_fk FOREIGN KEY (source_course_id, source_course_version_id) REFERENCES course_versions (course_id, id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE course_targeted_remediations ADD CONSTRAINT course_targeted_remediations_target_version_fk FOREIGN KEY (target_course_id, target_course_version_id) REFERENCES course_versions (course_id, id) ON DELETE RESTRICT');
        DB::statement("ALTER TABLE course_targeted_remediations ADD CONSTRAINT course_targeted_remediations_status_check CHECK (status IN ('active', 'completed', 'cancelled'))");
        DB::statement('ALTER TABLE course_targeted_remediations ADD CONSTRAINT course_targeted_remediations_distinct_course_check CHECK (source_course_id <> target_course_id)');
        DB::statement("ALTER TABLE course_targeted_remediations ADD CONSTRAINT course_targeted_remediations_reason_check CHECK (btrim(reason) <> '')");
        DB::statement("ALTER TABLE course_targeted_remediations ADD CONSTRAINT course_targeted_remediations_terminal_evidence_check CHECK ((status = 'active' AND completed_at IS NULL AND cancelled_at IS NULL AND cancelled_by IS NULL AND cancellation_reason IS NULL) OR (status = 'completed' AND completed_at IS NOT NULL AND cancelled_at IS NULL AND cancelled_by IS NULL AND cancellation_reason IS NULL) OR (status = 'cancelled' AND completed_at IS NULL AND cancelled_at IS NOT NULL AND cancelled_by IS NOT NULL AND NULLIF(btrim(cancellation_reason), '') IS NOT NULL))");
        DB::statement("CREATE UNIQUE INDEX course_targeted_remediations_one_non_cancelled_source ON course_targeted_remediations (tenant_id, source_course_assignment_id, source_learning_item_id) WHERE status <> 'cancelled'");

        $this->addIntegrityTrigger();
        $this->addRls();
    }

    private function addIntegrityTrigger(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.enforce_course_targeted_remediation_integrity()
            RETURNS trigger LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog AS $function$
            DECLARE
                source_status text;
                target_status text;
                latest_attempt_id bigint;
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Targeted remediation evidence cannot be deleted.' USING ERRCODE = '23514';
                END IF;

                IF TG_OP = 'UPDATE' THEN
                    IF OLD.status IN ('completed', 'cancelled') THEN
                        RAISE EXCEPTION 'Terminal targeted remediation evidence is immutable.' USING ERRCODE = '23514';
                    END IF;
                    IF OLD.tenant_id IS DISTINCT FROM NEW.tenant_id OR OLD.learner_id IS DISTINCT FROM NEW.learner_id
                        OR OLD.source_course_assignment_id IS DISTINCT FROM NEW.source_course_assignment_id
                        OR OLD.source_learning_item_id IS DISTINCT FROM NEW.source_learning_item_id
                        OR OLD.source_quiz_attempt_id IS DISTINCT FROM NEW.source_quiz_attempt_id
                        OR OLD.source_course_id IS DISTINCT FROM NEW.source_course_id
                        OR OLD.source_course_version_id IS DISTINCT FROM NEW.source_course_version_id
                        OR OLD.target_course_id IS DISTINCT FROM NEW.target_course_id
                        OR OLD.target_course_version_id IS DISTINCT FROM NEW.target_course_version_id
                        OR OLD.target_course_assignment_id IS DISTINCT FROM NEW.target_course_assignment_id
                        OR OLD.reason IS DISTINCT FROM NEW.reason OR OLD.assigned_by IS DISTINCT FROM NEW.assigned_by
                        OR OLD.assigned_at IS DISTINCT FROM NEW.assigned_at OR OLD.created_at IS DISTINCT FROM NEW.created_at THEN
                        RAISE EXCEPTION 'Targeted remediation provenance is immutable.' USING ERRCODE = '23514';
                    END IF;
                    IF NEW.status NOT IN ('completed', 'cancelled') THEN
                        RAISE EXCEPTION 'Targeted remediation lifecycle transition is invalid.' USING ERRCODE = '23514';
                    END IF;
                    IF NEW.status = 'completed' THEN
                        SELECT assignment.status INTO target_status FROM public.course_assignments assignment
                        WHERE assignment.id = OLD.target_course_assignment_id;
                        IF target_status IS DISTINCT FROM 'completed' THEN
                            RAISE EXCEPTION 'Target Course assignment is not complete.' USING ERRCODE = '23514';
                        END IF;
                    END IF;
                    IF NEW.status = 'cancelled' AND NULLIF(current_setting('app.role', true), '') IS NOT NULL
                        AND NULLIF(current_setting('app.role', true), '') <> 'tenant_admin' THEN
                        RAISE EXCEPTION 'Only a Tenant Admin may cancel targeted remediation.' USING ERRCODE = '42501';
                    END IF;
                    RETURN NEW;
                END IF;

                SELECT assignment.status INTO source_status FROM public.course_assignments assignment
                WHERE assignment.id = NEW.source_course_assignment_id;
                IF source_status IS DISTINCT FROM 'needs_attention' THEN
                    RAISE EXCEPTION 'Source Course assignment no longer needs attention.' USING ERRCODE = '23514';
                END IF;
                SELECT attempt.id INTO latest_attempt_id FROM public.quiz_attempts attempt
                WHERE attempt.course_assignment_id = NEW.source_course_assignment_id
                    AND attempt.learning_item_id = NEW.source_learning_item_id
                    AND attempt.tenant_id = NEW.tenant_id AND attempt.user_id = NEW.learner_id
                    AND attempt.status IN ('submitted', 'expired')
                ORDER BY attempt.submitted_at DESC NULLS LAST, attempt.id DESC LIMIT 1;
                IF latest_attempt_id IS DISTINCT FROM NEW.source_quiz_attempt_id THEN
                    RAISE EXCEPTION 'Source Quiz attempt is not the deterministic latest terminal attempt.' USING ERRCODE = '23514';
                END IF;
                IF EXISTS (SELECT 1 FROM public.course_targeted_remediations prior WHERE prior.target_course_assignment_id = NEW.source_course_assignment_id) THEN
                    RAISE EXCEPTION 'A remediation target cannot become another remediation source.' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $function$;
        SQL);
        DB::statement('CREATE TRIGGER course_targeted_remediations_integrity BEFORE INSERT OR UPDATE OR DELETE ON course_targeted_remediations FOR EACH ROW EXECUTE FUNCTION public.enforce_course_targeted_remediation_integrity()');
    }

    private function addRls(): void
    {
        DB::statement('ALTER TABLE course_targeted_remediations ENABLE ROW LEVEL SECURITY');
        DB::statement('REVOKE ALL ON course_targeted_remediations FROM PUBLIC');
        DB::statement('REVOKE ALL ON course_targeted_remediations FROM awareness_app');
        $tenantAdmin = "course_targeted_remediations.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid AND NULLIF(current_setting('app.role', true), '') = 'tenant_admin' AND EXISTS (SELECT 1 FROM users actor WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint AND actor.tenant_id = course_targeted_remediations.tenant_id AND actor.role = 'tenant_admin' AND actor.is_active AND actor.deleted_at IS NULL)";
        $learner = "course_targeted_remediations.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid AND course_targeted_remediations.learner_id = NULLIF(current_setting('app.user_id', true), '')::bigint AND NULLIF(current_setting('app.role', true), '') = 'user' AND EXISTS (SELECT 1 FROM users actor WHERE actor.id = course_targeted_remediations.learner_id AND actor.tenant_id = course_targeted_remediations.tenant_id AND actor.role = 'user' AND actor.is_active AND actor.deleted_at IS NULL)";
        DB::statement("CREATE POLICY course_targeted_remediations_select ON course_targeted_remediations FOR SELECT USING (({$tenantAdmin}) OR ({$learner}))");
        DB::statement("CREATE POLICY course_targeted_remediations_insert ON course_targeted_remediations FOR INSERT WITH CHECK ({$tenantAdmin})");
        DB::statement("CREATE POLICY course_targeted_remediations_update ON course_targeted_remediations FOR UPDATE USING ({$tenantAdmin}) WITH CHECK ({$tenantAdmin})");
        DB::statement(<<<'SQL'
            CREATE POLICY course_versions_targeted_remediation_learner_select ON course_versions
            FOR SELECT USING (
                NULLIF(current_setting('app.role', true), '') = 'user'
                AND EXISTS (
                    SELECT 1 FROM course_targeted_remediations remediation
                    WHERE remediation.target_course_version_id = course_versions.id
                      AND remediation.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                      AND remediation.learner_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                )
            )
        SQL);
        DB::statement('GRANT SELECT, INSERT, UPDATE ON course_targeted_remediations TO awareness_app');
        DB::statement('REVOKE ALL ON SEQUENCE course_targeted_remediations_id_seq FROM PUBLIC');
        DB::statement('GRANT USAGE, SELECT ON SEQUENCE course_targeted_remediations_id_seq TO awareness_app');
    }

    public function down(): void
    {
        DB::statement('DROP POLICY IF EXISTS course_versions_targeted_remediation_learner_select ON course_versions');
        Schema::dropIfExists('course_targeted_remediations');
        DB::statement('DROP FUNCTION IF EXISTS public.enforce_course_targeted_remediation_integrity()');
    }
};
