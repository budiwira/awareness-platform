<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('awareness_programs', function (Blueprint $table) {
            $table->string('target_type', 30)->default('all_learners')->after('description');
        });
        DB::statement("ALTER TABLE awareness_programs ADD CONSTRAINT awareness_programs_target_type_check CHECK (target_type IN ('all_learners', 'organizational_units'))");

        Schema::create('awareness_program_organizational_units', function (Blueprint $table) {
            $table->id();
            $table->uuid('tenant_id');
            $table->foreignId('awareness_program_id');
            $table->foreignId('organizational_unit_id');
            $table->timestampsTz();
            $table->unique(['awareness_program_id', 'organizational_unit_id'], 'awareness_program_units_unique');
            $table->unique(['id', 'tenant_id', 'awareness_program_id'], 'awareness_program_units_ancestry_unique');
        });
        DB::statement('ALTER TABLE awareness_program_organizational_units ADD CONSTRAINT awareness_program_units_program_tenant_fk FOREIGN KEY (awareness_program_id, tenant_id) REFERENCES awareness_programs (id, tenant_id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE awareness_program_organizational_units ADD CONSTRAINT awareness_program_units_unit_tenant_fk FOREIGN KEY (tenant_id, organizational_unit_id) REFERENCES organizational_units (tenant_id, id) ON DELETE RESTRICT');

        Schema::create('awareness_program_participants', function (Blueprint $table) {
            $table->id();
            $table->uuid('tenant_id');
            $table->foreignId('awareness_program_id');
            $table->foreignId('learner_id');
            $table->foreignId('organizational_unit_id')->nullable();
            $table->string('organizational_unit_code_snapshot', 100)->nullable();
            $table->string('organizational_unit_name_snapshot', 255)->nullable();
            $table->timestampsTz();
            $table->unique(['awareness_program_id', 'learner_id'], 'awareness_program_participants_unique');
            $table->unique(['id', 'tenant_id', 'awareness_program_id', 'learner_id'], 'awareness_program_participants_ancestry_unique');
        });
        DB::statement('ALTER TABLE awareness_program_participants ADD CONSTRAINT awareness_program_participants_program_tenant_fk FOREIGN KEY (awareness_program_id, tenant_id) REFERENCES awareness_programs (id, tenant_id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE awareness_program_participants ADD CONSTRAINT awareness_program_participants_learner_tenant_fk FOREIGN KEY (tenant_id, learner_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE awareness_program_participants ADD CONSTRAINT awareness_program_participants_unit_tenant_fk FOREIGN KEY (tenant_id, organizational_unit_id) REFERENCES organizational_units (tenant_id, id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE awareness_program_participants ADD CONSTRAINT awareness_program_participants_unit_snapshot_check CHECK ((organizational_unit_id IS NULL AND organizational_unit_code_snapshot IS NULL AND organizational_unit_name_snapshot IS NULL) OR (organizational_unit_id IS NOT NULL AND organizational_unit_code_snapshot IS NOT NULL AND organizational_unit_name_snapshot IS NOT NULL))');

        DB::statement('CREATE UNIQUE INDEX awareness_program_courses_resolution_ancestry_unique ON awareness_program_courses (id, tenant_id, awareness_program_id, course_id, course_version_id)');
        DB::statement('CREATE UNIQUE INDEX course_assignments_resolution_provenance_unique ON course_assignments (id, tenant_id, learner_id, course_id, course_version_id)');

        Schema::create('awareness_program_assignment_resolutions', function (Blueprint $table) {
            $table->id();
            $table->uuid('tenant_id');
            $table->foreignId('awareness_program_id');
            $table->foreignId('awareness_program_participant_id');
            $table->foreignId('awareness_program_course_id');
            $table->foreignId('learner_id');
            $table->foreignId('course_id');
            $table->foreignId('course_version_id');
            $table->foreignId('course_assignment_id')->nullable();
            $table->string('outcome', 20);
            $table->string('blocked_reason', 30)->nullable();
            $table->timestampTz('resolved_at');
            $table->timestampsTz();
            $table->unique(['awareness_program_participant_id', 'awareness_program_course_id'], 'awareness_program_resolutions_unique');
            $table->index(['tenant_id', 'awareness_program_id', 'outcome'], 'awareness_program_resolutions_summary_idx');
        });
        DB::statement('ALTER TABLE awareness_program_assignment_resolutions ADD CONSTRAINT awareness_program_resolutions_program_tenant_fk FOREIGN KEY (awareness_program_id, tenant_id) REFERENCES awareness_programs (id, tenant_id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE awareness_program_assignment_resolutions ADD CONSTRAINT awareness_program_resolutions_participant_fk FOREIGN KEY (awareness_program_participant_id, tenant_id, awareness_program_id, learner_id) REFERENCES awareness_program_participants (id, tenant_id, awareness_program_id, learner_id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE awareness_program_assignment_resolutions ADD CONSTRAINT awareness_program_resolutions_course_fk FOREIGN KEY (awareness_program_course_id, tenant_id, awareness_program_id, course_id, course_version_id) REFERENCES awareness_program_courses (id, tenant_id, awareness_program_id, course_id, course_version_id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE awareness_program_assignment_resolutions ADD CONSTRAINT awareness_program_resolutions_assignment_fk FOREIGN KEY (course_assignment_id, tenant_id, learner_id, course_id, course_version_id) REFERENCES course_assignments (id, tenant_id, learner_id, course_id, course_version_id) ON DELETE RESTRICT');
        DB::statement("ALTER TABLE awareness_program_assignment_resolutions ADD CONSTRAINT awareness_program_resolutions_outcome_check CHECK (outcome IN ('created', 'reused', 'blocked'))");
        DB::statement("ALTER TABLE awareness_program_assignment_resolutions ADD CONSTRAINT awareness_program_resolutions_reason_check CHECK ((outcome IN ('created', 'reused') AND course_assignment_id IS NOT NULL AND blocked_reason IS NULL) OR (outcome = 'blocked' AND course_assignment_id IS NULL AND blocked_reason IN ('version_conflict', 'learner_inactive')))");

        $this->addInvariants();
        $this->addRls();
    }

    private function addInvariants(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.enforce_awareness_program_c2_invariants()
            RETURNS trigger LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog AS $function$
            BEGIN
                IF TG_OP = 'UPDATE' AND OLD.status <> 'draft' AND OLD.target_type IS DISTINCT FROM NEW.target_type THEN
                    RAISE EXCEPTION 'Scheduled Awareness Program target is immutable.' USING ERRCODE = '23514';
                END IF;
                IF TG_OP = 'UPDATE' AND OLD.status = 'draft' AND NEW.status = 'scheduled' THEN
                    IF NEW.target_type = 'all_learners' AND EXISTS (SELECT 1 FROM public.awareness_program_organizational_units WHERE awareness_program_id = NEW.id) THEN
                        RAISE EXCEPTION 'All-learners Programs cannot select Organizational Units.' USING ERRCODE = '23514';
                    END IF;
                    IF NEW.target_type = 'organizational_units' AND NOT EXISTS (SELECT 1 FROM public.awareness_program_organizational_units WHERE awareness_program_id = NEW.id) THEN
                        RAISE EXCEPTION 'Organizational Unit targeting requires at least one Unit.' USING ERRCODE = '23514';
                    END IF;
                    IF NOT EXISTS (SELECT 1 FROM public.awareness_program_participants WHERE awareness_program_id = NEW.id) THEN
                        RAISE EXCEPTION 'Awareness Program requires an eligible participant snapshot.' USING ERRCODE = '23514';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $function$;
        SQL);
        DB::statement('CREATE TRIGGER awareness_programs_c2_invariants BEFORE UPDATE ON awareness_programs FOR EACH ROW EXECUTE FUNCTION public.enforce_awareness_program_c2_invariants()');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.enforce_awareness_program_target_rows()
            RETURNS trigger LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog AS $function$
            DECLARE program_status text; DECLARE program_target text; DECLARE unit_active boolean;
            BEGIN
                SELECT status, target_type INTO program_status, program_target FROM public.awareness_programs
                WHERE id = CASE WHEN TG_OP = 'DELETE' THEN OLD.awareness_program_id ELSE NEW.awareness_program_id END;
                IF program_status IS DISTINCT FROM 'draft' THEN RAISE EXCEPTION 'Program target is mutable only in Draft.' USING ERRCODE = '23514'; END IF;
                IF TG_OP <> 'DELETE' THEN
                    IF program_target <> 'organizational_units' THEN RAISE EXCEPTION 'Organizational Units require Unit targeting.' USING ERRCODE = '23514'; END IF;
                    SELECT is_active INTO unit_active FROM public.organizational_units WHERE tenant_id = NEW.tenant_id AND id = NEW.organizational_unit_id;
                    IF unit_active IS DISTINCT FROM true THEN RAISE EXCEPTION 'Selected Organizational Unit must be active.' USING ERRCODE = '23514'; END IF;
                END IF;
                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END;
            $function$;
        SQL);
        DB::statement('CREATE TRIGGER awareness_program_target_rows_invariants BEFORE INSERT OR UPDATE OR DELETE ON awareness_program_organizational_units FOR EACH ROW EXECUTE FUNCTION public.enforce_awareness_program_target_rows()');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.enforce_awareness_program_snapshot_immutability()
            RETURNS trigger LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog AS $function$
            DECLARE program_status text;
            BEGIN
                SELECT status INTO program_status FROM public.awareness_programs WHERE id = COALESCE(NEW.awareness_program_id, OLD.awareness_program_id);
                IF TG_OP <> 'INSERT' OR program_status IS DISTINCT FROM 'draft' THEN
                    RAISE EXCEPTION 'Program participant snapshots are immutable.' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $function$;
        SQL);
        DB::statement('CREATE TRIGGER awareness_program_participants_immutable BEFORE INSERT OR UPDATE OR DELETE ON awareness_program_participants FOR EACH ROW EXECUTE FUNCTION public.enforce_awareness_program_snapshot_immutability()');
        DB::statement("CREATE OR REPLACE FUNCTION public.enforce_awareness_program_resolution_immutability() RETURNS trigger LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog AS 'BEGIN IF TG_OP <> ''INSERT'' THEN RAISE EXCEPTION ''Program assignment resolutions are immutable.'' USING ERRCODE = ''23514''; END IF; RETURN NEW; END;' ");
        DB::statement('CREATE TRIGGER awareness_program_resolutions_immutable BEFORE UPDATE OR DELETE ON awareness_program_assignment_resolutions FOR EACH ROW EXECUTE FUNCTION public.enforce_awareness_program_resolution_immutability()');
    }

    private function addRls(): void
    {
        foreach (['awareness_program_organizational_units', 'awareness_program_participants', 'awareness_program_assignment_resolutions'] as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("REVOKE ALL ON {$table} FROM PUBLIC");
            DB::statement("REVOKE ALL ON {$table} FROM awareness_app");
            $actor = "{$table}.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid AND NULLIF(current_setting('app.role', true), '') = 'tenant_admin' AND EXISTS (SELECT 1 FROM users actor WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint AND actor.tenant_id = {$table}.tenant_id AND actor.role = 'tenant_admin' AND actor.is_active AND actor.deleted_at IS NULL)";
            DB::statement("CREATE POLICY {$table}_select ON {$table} FOR SELECT USING ({$actor})");
            DB::statement("CREATE POLICY {$table}_insert ON {$table} FOR INSERT WITH CHECK ({$actor})");
            if ($table === 'awareness_program_organizational_units') {
                DB::statement("CREATE POLICY {$table}_update ON {$table} FOR UPDATE USING ({$actor}) WITH CHECK ({$actor})");
                DB::statement("CREATE POLICY {$table}_delete ON {$table} FOR DELETE USING ({$actor})");
                DB::statement("GRANT SELECT, INSERT, UPDATE, DELETE ON {$table} TO awareness_app");
            } elseif ($table === 'awareness_program_participants') {
                DB::statement("CREATE POLICY {$table}_update ON {$table} FOR UPDATE USING ({$actor}) WITH CHECK ({$actor})");
                DB::statement("GRANT SELECT, INSERT, UPDATE ON {$table} TO awareness_app");
            } else {
                DB::statement("GRANT SELECT, INSERT ON {$table} TO awareness_app");
            }
        }
        DB::statement('REVOKE ALL ON SEQUENCE awareness_program_organizational_units_id_seq, awareness_program_participants_id_seq, awareness_program_assignment_resolutions_id_seq FROM PUBLIC');
        DB::statement('GRANT USAGE, SELECT ON SEQUENCE awareness_program_organizational_units_id_seq, awareness_program_participants_id_seq, awareness_program_assignment_resolutions_id_seq TO awareness_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('awareness_program_assignment_resolutions');
        Schema::dropIfExists('awareness_program_participants');
        Schema::dropIfExists('awareness_program_organizational_units');
        DB::statement('DROP INDEX IF EXISTS awareness_program_courses_resolution_ancestry_unique');
        DB::statement('DROP INDEX IF EXISTS course_assignments_resolution_provenance_unique');
        DB::statement('DROP FUNCTION IF EXISTS public.enforce_awareness_program_resolution_immutability()');
        DB::statement('DROP FUNCTION IF EXISTS public.enforce_awareness_program_snapshot_immutability()');
        DB::statement('DROP FUNCTION IF EXISTS public.enforce_awareness_program_target_rows()');
        DB::statement('DROP TRIGGER IF EXISTS awareness_programs_c2_invariants ON awareness_programs');
        DB::statement('DROP FUNCTION IF EXISTS public.enforce_awareness_program_c2_invariants()');
        Schema::table('awareness_programs', fn (Blueprint $table) => $table->dropColumn('target_type'));
    }
};
