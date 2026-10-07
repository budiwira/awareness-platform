<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id')->constrained('courses')->restrictOnDelete();
            $table->unsignedInteger('version_number');
            $table->unsignedBigInteger('based_on_version_id')->nullable();
            $table->string('state', 20)->default('draft');
            $table->string('title', 255);
            $table->text('description')->nullable();
            $table->jsonb('learning_objectives')->default(DB::raw("'[]'::jsonb"));
            $table->unsignedInteger('estimated_duration_minutes')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('published_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('published_at')->nullable();
            $table->timestamps();

            $table->unique(['course_id', 'version_number']);
            $table->unique(['course_id', 'id']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE course_versions
            ADD CONSTRAINT course_versions_based_on_same_course_fk
            FOREIGN KEY (course_id, based_on_version_id)
            REFERENCES course_versions (course_id, id)
            ON DELETE RESTRICT
        SQL);
        DB::statement("ALTER TABLE course_versions ADD CONSTRAINT course_versions_state_check CHECK (state IN ('draft', 'published'))");
        DB::statement('ALTER TABLE course_versions ADD CONSTRAINT course_versions_number_check CHECK (version_number > 0)');
        DB::statement("ALTER TABLE course_versions ADD CONSTRAINT course_versions_title_check CHECK (btrim(title) <> '')");
        DB::statement(<<<'SQL'
            ALTER TABLE course_versions
            ADD CONSTRAINT course_versions_duration_check
            CHECK (estimated_duration_minutes IS NULL OR estimated_duration_minutes > 0)
        SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE course_versions
            ADD CONSTRAINT course_versions_objectives_array_check
            CHECK (jsonb_typeof(learning_objectives) = 'array')
        SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE course_versions
            ADD CONSTRAINT course_versions_publication_consistency_check
            CHECK (
                (state = 'draft' AND published_by IS NULL AND published_at IS NULL)
                OR
                (state = 'published' AND published_by IS NOT NULL AND published_at IS NOT NULL)
            )
        SQL);
        DB::statement("CREATE UNIQUE INDEX course_versions_one_draft_per_course ON course_versions (course_id) WHERE state = 'draft'");

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_published_course_version_mutation()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            BEGIN
                IF OLD.state = 'published' THEN
                    RAISE EXCEPTION 'Published course versions are immutable.' USING ERRCODE = '23514';
                END IF;

                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END;
            $$
        SQL);
        DB::statement(<<<'SQL'
            CREATE TRIGGER course_versions_published_immutable
            BEFORE UPDATE OR DELETE ON course_versions
            FOR EACH ROW EXECUTE FUNCTION prevent_published_course_version_mutation()
        SQL);

        DB::statement('ALTER TABLE course_versions ENABLE ROW LEVEL SECURITY');
        DB::statement(<<<'SQL'
            CREATE POLICY course_versions_platform_authoring ON course_versions
            FOR ALL
            USING (
                NULLIF(current_setting('app.role', true), '') = 'super_admin'
                AND EXISTS (
                    SELECT 1 FROM users AS actor
                    WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                      AND actor.role = 'super_admin'
                      AND actor.is_active = true
                      AND actor.deleted_at IS NULL
                )
            )
            WITH CHECK (
                NULLIF(current_setting('app.role', true), '') = 'super_admin'
                AND EXISTS (
                    SELECT 1 FROM users AS actor
                    WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                      AND actor.role = 'super_admin'
                      AND actor.is_active = true
                      AND actor.deleted_at IS NULL
                )
            )
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('course_versions');
        DB::statement('DROP FUNCTION IF EXISTS prevent_published_course_version_mutation()');
    }
};
