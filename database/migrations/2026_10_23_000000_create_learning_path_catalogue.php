<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('learning_paths', function (Blueprint $table) {
            $table->id();
            $table->string('code', 100)->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('status', 20)->default('draft')->index();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
        });

        DB::statement("ALTER TABLE learning_paths ADD CONSTRAINT learning_paths_code_normalized_check CHECK (code = lower(btrim(code)) AND code ~ '^[a-z0-9]+(?:-[a-z0-9]+)*$')");
        DB::statement("ALTER TABLE learning_paths ADD CONSTRAINT learning_paths_name_check CHECK (btrim(name) <> '')");
        DB::statement("ALTER TABLE learning_paths ADD CONSTRAINT learning_paths_description_check CHECK (description IS NULL OR btrim(description) <> '')");
        DB::statement("ALTER TABLE learning_paths ADD CONSTRAINT learning_paths_status_check CHECK (status IN ('draft', 'active', 'inactive'))");

        Schema::create('learning_path_courses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('learning_path_id')->constrained('learning_paths')->cascadeOnDelete();
            $table->foreignId('course_id')->constrained('courses')->restrictOnDelete();
            $table->unsignedInteger('position');
            $table->boolean('is_required')->default(true);
            $table->timestampsTz();
            $table->unique(['learning_path_id', 'course_id']);
            $table->unique(['learning_path_id', 'position']);
            $table->index(['course_id', 'learning_path_id']);
        });
        DB::statement('ALTER TABLE learning_path_courses ADD CONSTRAINT learning_path_courses_position_check CHECK (position > 0)');

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_learning_path_code_mutation()
            RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.code IS DISTINCT FROM NEW.code THEN
                    RAISE EXCEPTION 'Learning Path codes are immutable.' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$
        SQL);
        DB::statement('CREATE TRIGGER learning_paths_code_immutable BEFORE UPDATE ON learning_paths FOR EACH ROW EXECUTE FUNCTION prevent_learning_path_code_mutation()');

        $this->enableRls();
    }

    private function enableRls(): void
    {
        foreach (['learning_paths', 'learning_path_courses'] as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("REVOKE ALL ON {$table} FROM PUBLIC");
        }

        DB::statement(<<<'SQL'
            CREATE POLICY learning_paths_catalogue_select ON learning_paths FOR SELECT USING (
                EXISTS (
                    SELECT 1 FROM users actor
                    WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                      AND actor.is_active = true AND actor.deleted_at IS NULL
                      AND (
                        actor.role = 'super_admin'
                        OR (actor.role = 'tenant_admin' AND learning_paths.status = 'active')
                      )
                )
            )
        SQL);
        DB::statement(<<<'SQL'
            CREATE POLICY learning_paths_platform_mutation ON learning_paths FOR ALL
            USING (
                NULLIF(current_setting('app.role', true), '') = 'super_admin'
                AND EXISTS (SELECT 1 FROM users actor WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint AND actor.role = 'super_admin' AND actor.is_active = true AND actor.deleted_at IS NULL)
            )
            WITH CHECK (
                NULLIF(current_setting('app.role', true), '') = 'super_admin'
                AND EXISTS (SELECT 1 FROM users actor WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint AND actor.role = 'super_admin' AND actor.is_active = true AND actor.deleted_at IS NULL)
            )
        SQL);
        DB::statement(<<<'SQL'
            CREATE POLICY learning_path_courses_catalogue_select ON learning_path_courses FOR SELECT USING (
                EXISTS (SELECT 1 FROM learning_paths WHERE learning_paths.id = learning_path_id)
            )
        SQL);
        DB::statement(<<<'SQL'
            CREATE POLICY learning_path_courses_platform_mutation ON learning_path_courses FOR ALL
            USING (
                NULLIF(current_setting('app.role', true), '') = 'super_admin'
                AND EXISTS (SELECT 1 FROM users actor WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint AND actor.role = 'super_admin' AND actor.is_active = true AND actor.deleted_at IS NULL)
            )
            WITH CHECK (
                NULLIF(current_setting('app.role', true), '') = 'super_admin'
                AND EXISTS (SELECT 1 FROM users actor WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint AND actor.role = 'super_admin' AND actor.is_active = true AND actor.deleted_at IS NULL)
            )
        SQL);

        DB::statement('GRANT SELECT, INSERT, UPDATE ON learning_paths TO awareness_app');
        DB::statement('GRANT SELECT, INSERT, UPDATE, DELETE ON learning_path_courses TO awareness_app');
        DB::statement('GRANT USAGE, SELECT ON SEQUENCE learning_paths_id_seq, learning_path_courses_id_seq TO awareness_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('learning_path_courses');
        Schema::dropIfExists('learning_paths');
        DB::statement('DROP FUNCTION IF EXISTS prevent_learning_path_code_mutation()');
    }
};
