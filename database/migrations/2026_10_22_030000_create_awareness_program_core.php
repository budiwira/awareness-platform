<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('awareness_programs', function (Blueprint $table) {
            $table->id();
            $table->uuid('tenant_id');
            $table->string('name', 160);
            $table->text('description')->nullable();
            $table->string('status', 30)->default('draft');
            $table->timestampTz('start_at')->nullable();
            $table->timestampTz('due_at')->nullable();
            $table->foreignId('created_by');
            $table->timestampTz('scheduled_at')->nullable();
            $table->foreignId('scheduled_by')->nullable();
            $table->timestampTz('activated_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->foreignId('completed_by')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable();
            $table->string('cancellation_reason', 1000)->nullable();
            $table->timestampsTz();

            $table->unique(['id', 'tenant_id']);
            $table->index(['tenant_id', 'status', 'start_at']);
        });

        DB::statement('ALTER TABLE awareness_programs ADD CONSTRAINT awareness_programs_tenant_fk FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE RESTRICT');
        foreach (['created_by', 'scheduled_by', 'completed_by', 'cancelled_by'] as $actor) {
            DB::statement("ALTER TABLE awareness_programs ADD CONSTRAINT awareness_programs_{$actor}_tenant_fk FOREIGN KEY (tenant_id, {$actor}) REFERENCES users (tenant_id, id) ON DELETE RESTRICT");
        }
        DB::statement("ALTER TABLE awareness_programs ADD CONSTRAINT awareness_programs_name_check CHECK (btrim(name) <> '' AND char_length(name) <= 160)");
        DB::statement("ALTER TABLE awareness_programs ADD CONSTRAINT awareness_programs_status_check CHECK (status IN ('draft', 'scheduled', 'active', 'completed', 'cancelled'))");
        DB::statement('ALTER TABLE awareness_programs ADD CONSTRAINT awareness_programs_schedule_order_check CHECK (start_at IS NULL OR due_at IS NULL OR due_at > start_at)');
        DB::statement(<<<'SQL'
            ALTER TABLE awareness_programs ADD CONSTRAINT awareness_programs_lifecycle_check CHECK (
                (status = 'draft' AND scheduled_at IS NULL AND scheduled_by IS NULL AND activated_at IS NULL AND completed_at IS NULL AND completed_by IS NULL AND cancelled_at IS NULL AND cancelled_by IS NULL AND cancellation_reason IS NULL)
                OR (status = 'scheduled' AND start_at IS NOT NULL AND due_at IS NOT NULL AND scheduled_at IS NOT NULL AND scheduled_by IS NOT NULL AND activated_at IS NULL AND completed_at IS NULL AND completed_by IS NULL AND cancelled_at IS NULL AND cancelled_by IS NULL AND cancellation_reason IS NULL)
                OR (status = 'active' AND start_at IS NOT NULL AND due_at IS NOT NULL AND scheduled_at IS NOT NULL AND scheduled_by IS NOT NULL AND activated_at IS NOT NULL AND completed_at IS NULL AND completed_by IS NULL AND cancelled_at IS NULL AND cancelled_by IS NULL AND cancellation_reason IS NULL)
                OR (status = 'completed' AND start_at IS NOT NULL AND due_at IS NOT NULL AND scheduled_at IS NOT NULL AND scheduled_by IS NOT NULL AND activated_at IS NOT NULL AND completed_at IS NOT NULL AND completed_by IS NOT NULL AND cancelled_at IS NULL AND cancelled_by IS NULL AND cancellation_reason IS NULL)
                OR (status = 'cancelled' AND completed_at IS NULL AND completed_by IS NULL AND cancelled_at IS NOT NULL AND cancelled_by IS NOT NULL AND cancellation_reason IS NOT NULL AND btrim(cancellation_reason) <> '')
            )
        SQL);

        Schema::create('awareness_program_courses', function (Blueprint $table) {
            $table->id();
            $table->uuid('tenant_id');
            $table->foreignId('awareness_program_id');
            $table->foreignId('course_id')->constrained('courses')->restrictOnDelete();
            $table->foreignId('course_version_id')->nullable();
            $table->unsignedInteger('position');
            $table->timestampsTz();

            $table->unique(['awareness_program_id', 'course_id']);
            $table->unique(['awareness_program_id', 'position']);
            $table->index(['tenant_id', 'awareness_program_id']);
        });
        DB::statement('ALTER TABLE awareness_program_courses ADD CONSTRAINT awareness_program_courses_program_tenant_fk FOREIGN KEY (awareness_program_id, tenant_id) REFERENCES awareness_programs (id, tenant_id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE awareness_program_courses ADD CONSTRAINT awareness_program_courses_version_fk FOREIGN KEY (course_id, course_version_id) REFERENCES course_versions (course_id, id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE awareness_program_courses ADD CONSTRAINT awareness_program_courses_position_check CHECK (position > 0)');

        $this->addInvariantTriggers();
        $this->addRlsPolicies();
    }

    private function addInvariantTriggers(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.enforce_awareness_program_invariants()
            RETURNS trigger
            LANGUAGE plpgsql
            SECURITY INVOKER
            SET search_path = pg_catalog
            AS $function$
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    IF (OLD.tenant_id, OLD.created_by) IS DISTINCT FROM (NEW.tenant_id, NEW.created_by) THEN
                        RAISE EXCEPTION 'Awareness Program tenant and creator are immutable.' USING ERRCODE = '23514';
                    END IF;
                    IF OLD.status <> 'draft' AND (OLD.name, OLD.description, OLD.start_at, OLD.due_at) IS DISTINCT FROM (NEW.name, NEW.description, NEW.start_at, NEW.due_at) THEN
                        RAISE EXCEPTION 'Scheduled Awareness Program configuration is immutable.' USING ERRCODE = '23514';
                    END IF;
                    IF OLD.status = 'draft' AND NEW.status NOT IN ('draft', 'scheduled', 'cancelled')
                        OR OLD.status = 'scheduled' AND NEW.status NOT IN ('scheduled', 'active', 'cancelled')
                        OR OLD.status = 'active' AND NEW.status NOT IN ('active', 'completed', 'cancelled')
                        OR OLD.status IN ('completed', 'cancelled') AND NEW.status <> OLD.status THEN
                        RAISE EXCEPTION 'Illegal Awareness Program lifecycle transition.' USING ERRCODE = '23514';
                    END IF;

                    IF OLD.status = 'draft' AND NEW.status = 'scheduled' THEN
                        IF NEW.start_at <= statement_timestamp() THEN
                            RAISE EXCEPTION 'Awareness Program start time must be in the future.' USING ERRCODE = '23514';
                        END IF;
                        IF NOT EXISTS (SELECT 1 FROM public.awareness_program_courses item WHERE item.awareness_program_id = NEW.id) THEN
                            RAISE EXCEPTION 'Awareness Program must contain at least one Course.' USING ERRCODE = '23514';
                        END IF;
                        IF EXISTS (
                            SELECT 1
                            FROM public.awareness_program_courses item
                            JOIN public.courses course ON course.id = item.course_id
                            LEFT JOIN public.course_versions version
                              ON version.id = course.current_published_version_id
                             AND version.course_id = course.id
                             AND version.state = 'published'
                            WHERE item.awareness_program_id = NEW.id
                              AND (course.retired_at IS NOT NULL OR version.id IS NULL)
                        ) THEN
                            RAISE EXCEPTION 'Awareness Program contains a Course unavailable for new training.' USING ERRCODE = '23514';
                        END IF;
                        IF EXISTS (
                            SELECT 1
                            FROM public.awareness_program_courses item
                            WHERE item.awareness_program_id = NEW.id
                              AND NOT EXISTS (
                                  SELECT 1
                                  FROM public.subscriptions subscription
                                  JOIN public.package_course entitlement ON entitlement.package_id = subscription.package_id
                                  WHERE subscription.tenant_id = NEW.tenant_id
                                    AND subscription.status = 'active'
                                    AND (subscription.started_at IS NULL OR subscription.started_at <= statement_timestamp())
                                    AND (subscription.ends_at IS NULL OR subscription.ends_at > statement_timestamp())
                                    AND entitlement.course_id = item.course_id
                              )
                        ) THEN
                            RAISE EXCEPTION 'Awareness Program contains a Course outside the active tenant entitlement.' USING ERRCODE = '23514';
                        END IF;

                        UPDATE public.awareness_program_courses item
                        SET course_version_id = course.current_published_version_id,
                            updated_at = statement_timestamp()
                        FROM public.courses course
                        WHERE item.awareness_program_id = NEW.id AND course.id = item.course_id;
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $function$;
        SQL);
        DB::statement('CREATE TRIGGER awareness_programs_invariants BEFORE UPDATE ON awareness_programs FOR EACH ROW EXECUTE FUNCTION public.enforce_awareness_program_invariants()');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.enforce_awareness_program_course_invariants()
            RETURNS trigger
            LANGUAGE plpgsql
            SECURITY INVOKER
            SET search_path = pg_catalog
            AS $function$
            DECLARE program_status text;
            BEGIN
                SELECT status INTO program_status
                FROM public.awareness_programs
                WHERE id = CASE WHEN TG_OP = 'DELETE' THEN OLD.awareness_program_id ELSE NEW.awareness_program_id END;

                IF program_status IS DISTINCT FROM 'draft' THEN
                    RAISE EXCEPTION 'Awareness Program Courses are mutable only in Draft.' USING ERRCODE = '23514';
                END IF;
                IF TG_OP <> 'DELETE' AND NEW.course_version_id IS NOT NULL
                    AND NOT (TG_OP = 'UPDATE' AND OLD.course_version_id IS NULL AND pg_trigger_depth() > 1) THEN
                    RAISE EXCEPTION 'Draft Awareness Program Courses cannot select a Course Version.' USING ERRCODE = '23514';
                END IF;
                IF TG_OP = 'UPDATE' AND (OLD.tenant_id, OLD.awareness_program_id) IS DISTINCT FROM (NEW.tenant_id, NEW.awareness_program_id) THEN
                    RAISE EXCEPTION 'Awareness Program Course ancestry is immutable.' USING ERRCODE = '23514';
                END IF;
                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END;
            $function$;
        SQL);
        DB::statement('CREATE TRIGGER awareness_program_courses_invariants BEFORE INSERT OR UPDATE OR DELETE ON awareness_program_courses FOR EACH ROW EXECUTE FUNCTION public.enforce_awareness_program_course_invariants()');
    }

    private function addRlsPolicies(): void
    {
        DB::statement('ALTER TABLE awareness_programs ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE awareness_program_courses ENABLE ROW LEVEL SECURITY');
        DB::statement('REVOKE ALL ON awareness_programs, awareness_program_courses FROM PUBLIC');
        DB::statement('REVOKE ALL ON awareness_programs, awareness_program_courses FROM awareness_app');
        DB::statement('REVOKE ALL ON SEQUENCE awareness_programs_id_seq, awareness_program_courses_id_seq FROM PUBLIC');
        DB::statement('REVOKE ALL ON SEQUENCE awareness_programs_id_seq, awareness_program_courses_id_seq FROM awareness_app');

        $actor = <<<'SQL'
            tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
            AND NULLIF(current_setting('app.role', true), '') = 'tenant_admin'
            AND EXISTS (
                SELECT 1 FROM users actor
                WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                  AND actor.tenant_id = awareness_programs.tenant_id
                  AND actor.role = 'tenant_admin' AND actor.is_active = true AND actor.deleted_at IS NULL
            )
        SQL;
        DB::statement("CREATE POLICY awareness_programs_select ON awareness_programs FOR SELECT USING ({$actor})");
        DB::statement("CREATE POLICY awareness_programs_insert ON awareness_programs FOR INSERT WITH CHECK ({$actor} AND created_by = NULLIF(current_setting('app.user_id', true), '')::bigint AND status = 'draft')");
        DB::statement("CREATE POLICY awareness_programs_update ON awareness_programs FOR UPDATE USING ({$actor}) WITH CHECK ({$actor})");

        $child = <<<'SQL'
            tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
            AND EXISTS (
                SELECT 1 FROM awareness_programs program
                WHERE program.id = awareness_program_courses.awareness_program_id
                  AND program.tenant_id = awareness_program_courses.tenant_id
            )
        SQL;
        DB::statement("CREATE POLICY awareness_program_courses_select ON awareness_program_courses FOR SELECT USING ({$child})");
        DB::statement("CREATE POLICY awareness_program_courses_insert ON awareness_program_courses FOR INSERT WITH CHECK ({$child})");
        DB::statement("CREATE POLICY awareness_program_courses_update ON awareness_program_courses FOR UPDATE USING ({$child}) WITH CHECK ({$child})");
        DB::statement("CREATE POLICY awareness_program_courses_delete ON awareness_program_courses FOR DELETE USING ({$child})");

        DB::statement('GRANT SELECT, INSERT, UPDATE ON awareness_programs TO awareness_app');
        DB::statement('GRANT SELECT, INSERT, UPDATE, DELETE ON awareness_program_courses TO awareness_app');
        DB::statement('GRANT USAGE, SELECT ON SEQUENCE awareness_programs_id_seq, awareness_program_courses_id_seq TO awareness_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('awareness_program_courses');
        Schema::dropIfExists('awareness_programs');
        DB::statement('DROP FUNCTION IF EXISTS public.enforce_awareness_program_course_invariants()');
        DB::statement('DROP FUNCTION IF EXISTS public.enforce_awareness_program_invariants()');
    }
};
