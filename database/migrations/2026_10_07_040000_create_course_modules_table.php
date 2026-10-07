<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_modules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_version_id')->constrained('course_versions')->cascadeOnDelete();
            $table->string('title', 255);
            $table->text('description')->nullable();
            $table->unsignedInteger('position');
            $table->timestamps();

            $table->unique(['course_version_id', 'position']);
        });

        DB::statement("ALTER TABLE course_modules ADD CONSTRAINT course_modules_title_check CHECK (btrim(title) <> '')");
        DB::statement('ALTER TABLE course_modules ADD CONSTRAINT course_modules_position_check CHECK (position > 0)');

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_published_course_module_mutation()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            DECLARE
                parent_state varchar(20);
            BEGIN
                IF TG_OP IN ('UPDATE', 'DELETE') THEN
                    SELECT state INTO parent_state
                    FROM course_versions
                    WHERE id = OLD.course_version_id;

                    IF parent_state = 'published' THEN
                        RAISE EXCEPTION 'Modules in published course versions are immutable.' USING ERRCODE = '23514';
                    END IF;
                END IF;

                IF TG_OP IN ('INSERT', 'UPDATE') THEN
                    SELECT state INTO parent_state
                    FROM course_versions
                    WHERE id = NEW.course_version_id;

                    IF parent_state = 'published' THEN
                        RAISE EXCEPTION 'Modules cannot be added to or moved into published course versions.' USING ERRCODE = '23514';
                    END IF;
                END IF;

                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END;
            $$
        SQL);
        DB::statement(<<<'SQL'
            CREATE TRIGGER course_modules_published_parent_immutable
            BEFORE INSERT OR UPDATE OR DELETE ON course_modules
            FOR EACH ROW EXECUTE FUNCTION prevent_published_course_module_mutation()
        SQL);

        DB::statement('ALTER TABLE course_modules ENABLE ROW LEVEL SECURITY');
        DB::statement(<<<'SQL'
            CREATE POLICY course_modules_platform_authoring ON course_modules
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
        Schema::dropIfExists('course_modules');
        DB::statement('DROP FUNCTION IF EXISTS prevent_published_course_module_mutation()');
    }
};
