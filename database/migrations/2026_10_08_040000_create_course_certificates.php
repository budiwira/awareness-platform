<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_certificates', function (Blueprint $table) {
            $table->id();
            $table->uuid('verification_code')->unique();
            $table->uuid('tenant_id');
            $table->foreignId('course_assignment_id')->unique();
            $table->foreignId('learner_id');
            $table->foreignId('course_id')->constrained('courses')->restrictOnDelete();
            $table->foreignId('course_version_id');
            $table->string('learner_name_snapshot');
            $table->string('course_title_snapshot');
            $table->string('course_version_snapshot', 100);
            $table->timestampTz('issued_at');
            $table->timestampsTz();

            $table->index(['tenant_id', 'learner_id']);
        });

        DB::statement('ALTER TABLE course_certificates ADD CONSTRAINT course_certificates_assignment_tenant_fk FOREIGN KEY (course_assignment_id, tenant_id) REFERENCES course_assignments (id, tenant_id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE course_certificates ADD CONSTRAINT course_certificates_learner_tenant_fk FOREIGN KEY (tenant_id, learner_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE course_certificates ADD CONSTRAINT course_certificates_version_fk FOREIGN KEY (course_id, course_version_id) REFERENCES course_versions (course_id, id) ON DELETE RESTRICT');
        DB::statement("ALTER TABLE course_certificates ADD CONSTRAINT course_certificates_snapshots_check CHECK (btrim(learner_name_snapshot) <> '' AND btrim(course_title_snapshot) <> '' AND btrim(course_version_snapshot) <> '')");

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION enforce_course_certificate_invariants()
            RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE assignment_row course_assignments%ROWTYPE;
            DECLARE learner_name text;
            DECLARE version_title text;
            DECLARE snapshot_version_number integer;
            BEGIN
                IF TG_OP IN ('UPDATE', 'DELETE') THEN
                    RAISE EXCEPTION 'Course certificates are immutable.' USING ERRCODE = '23514';
                END IF;

                SELECT * INTO assignment_row
                FROM course_assignments
                WHERE id = NEW.course_assignment_id AND tenant_id = NEW.tenant_id;

                IF NOT FOUND OR assignment_row.status <> 'completed' OR assignment_row.completed_at IS NULL THEN
                    RAISE EXCEPTION 'A Course certificate requires a completed assignment.' USING ERRCODE = '23514';
                END IF;

                IF (NEW.learner_id, NEW.course_id, NEW.course_version_id)
                    IS DISTINCT FROM
                   (assignment_row.learner_id, assignment_row.course_id, assignment_row.course_version_id) THEN
                    RAISE EXCEPTION 'Course certificate identity must match its assignment.' USING ERRCODE = '23514';
                END IF;

                SELECT name INTO learner_name FROM users WHERE id = assignment_row.learner_id AND tenant_id = assignment_row.tenant_id;
                SELECT version.title, version.version_number INTO version_title, snapshot_version_number
                FROM course_versions version WHERE version.id = assignment_row.course_version_id AND version.course_id = assignment_row.course_id;

                IF NEW.learner_name_snapshot IS DISTINCT FROM learner_name
                    OR NEW.course_title_snapshot IS DISTINCT FROM version_title
                    OR NEW.course_version_snapshot IS DISTINCT FROM ('v' || snapshot_version_number::text) THEN
                    RAISE EXCEPTION 'Course certificate snapshots must match issuance state.' USING ERRCODE = '23514';
                END IF;

                RETURN NEW;
            END;
            $$
        SQL);
        DB::statement('CREATE TRIGGER course_certificates_invariants BEFORE INSERT OR UPDATE OR DELETE ON course_certificates FOR EACH ROW EXECUTE FUNCTION enforce_course_certificate_invariants()');

        DB::statement('ALTER TABLE course_certificates ENABLE ROW LEVEL SECURITY');
        DB::statement(<<<'SQL'
            CREATE POLICY course_certificates_select ON course_certificates FOR SELECT USING (
                tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                AND (
                    learner_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                    OR NULLIF(current_setting('app.role', true), '') = 'tenant_admin'
                )
            )
        SQL);
        DB::statement(<<<'SQL'
            CREATE POLICY course_certificates_insert ON course_certificates FOR INSERT WITH CHECK (
                tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                AND learner_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                AND NULLIF(current_setting('app.role', true), '') = 'user'
                AND EXISTS (
                    SELECT 1 FROM course_assignments assignment
                    WHERE assignment.id = course_certificates.course_assignment_id
                      AND assignment.tenant_id = course_certificates.tenant_id
                      AND assignment.learner_id = course_certificates.learner_id
                      AND assignment.status = 'completed'
                )
            )
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('course_certificates');
        DB::statement('DROP FUNCTION IF EXISTS enforce_course_certificate_invariants()');
    }
};
