<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('learning_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_module_id')->constrained('course_modules')->cascadeOnDelete();
            $table->string('type', 20);
            $table->string('title', 255);
            $table->unsignedInteger('position');
            $table->boolean('is_required')->default(true);
            $table->unsignedInteger('estimated_duration_seconds')->nullable();
            $table->timestamps();

            $table->unique(['course_module_id', 'position']);
        });

        DB::statement("ALTER TABLE learning_items ADD CONSTRAINT learning_items_type_check CHECK (type IN ('article', 'video', 'quiz'))");
        DB::statement("ALTER TABLE learning_items ADD CONSTRAINT learning_items_title_check CHECK (btrim(title) <> '')");
        DB::statement('ALTER TABLE learning_items ADD CONSTRAINT learning_items_position_check CHECK (position > 0)');
        DB::statement(<<<'SQL'
            ALTER TABLE learning_items
            ADD CONSTRAINT learning_items_duration_check
            CHECK (estimated_duration_seconds IS NULL OR estimated_duration_seconds > 0)
        SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_published_learning_item_mutation()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            DECLARE
                parent_state varchar(20);
            BEGIN
                IF TG_OP IN ('UPDATE', 'DELETE') THEN
                    SELECT version.state INTO parent_state
                    FROM course_modules AS module
                    JOIN course_versions AS version ON version.id = module.course_version_id
                    WHERE module.id = OLD.course_module_id;

                    IF parent_state = 'published' THEN
                        RAISE EXCEPTION 'Learning items in published course versions are immutable.' USING ERRCODE = '23514';
                    END IF;
                END IF;

                IF TG_OP IN ('INSERT', 'UPDATE') THEN
                    SELECT version.state INTO parent_state
                    FROM course_modules AS module
                    JOIN course_versions AS version ON version.id = module.course_version_id
                    WHERE module.id = NEW.course_module_id;

                    IF parent_state = 'published' THEN
                        RAISE EXCEPTION 'Learning items cannot be added to or moved into published course versions.' USING ERRCODE = '23514';
                    END IF;
                END IF;

                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END;
            $$
        SQL);
        DB::statement(<<<'SQL'
            CREATE TRIGGER learning_items_published_parent_immutable
            BEFORE INSERT OR UPDATE OR DELETE ON learning_items
            FOR EACH ROW EXECUTE FUNCTION prevent_published_learning_item_mutation()
        SQL);

        DB::statement('ALTER TABLE learning_items ENABLE ROW LEVEL SECURITY');
        DB::statement(<<<'SQL'
            CREATE POLICY learning_items_platform_authoring ON learning_items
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
        Schema::dropIfExists('learning_items');
        DB::statement('DROP FUNCTION IF EXISTS prevent_published_learning_item_mutation()');
    }
};
