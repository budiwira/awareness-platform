<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('courses', function (Blueprint $table) {
            $table->unsignedBigInteger('current_draft_version_id')->nullable();
            $table->unsignedBigInteger('current_published_version_id')->nullable();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE courses
            ADD CONSTRAINT courses_current_draft_same_course_fk
            FOREIGN KEY (id, current_draft_version_id)
            REFERENCES course_versions (course_id, id)
            DEFERRABLE INITIALLY DEFERRED
        SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE courses
            ADD CONSTRAINT courses_current_published_same_course_fk
            FOREIGN KEY (id, current_published_version_id)
            REFERENCES course_versions (course_id, id)
            DEFERRABLE INITIALLY DEFERRED
        SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION enforce_course_current_version_pointer_states()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            BEGIN
                IF TG_TABLE_NAME = 'courses' THEN
                    IF NEW.current_draft_version_id IS NOT NULL
                        AND NOT EXISTS (
                            SELECT 1 FROM course_versions
                            WHERE id = NEW.current_draft_version_id
                              AND course_id = NEW.id
                              AND state = 'draft'
                        ) THEN
                        RAISE EXCEPTION 'Current draft pointer must reference a draft version of the same course.'
                            USING ERRCODE = '23514';
                    END IF;

                    IF NEW.current_published_version_id IS NOT NULL
                        AND NOT EXISTS (
                            SELECT 1 FROM course_versions
                            WHERE id = NEW.current_published_version_id
                              AND course_id = NEW.id
                              AND state = 'published'
                        ) THEN
                        RAISE EXCEPTION 'Current published pointer must reference a published version of the same course.'
                            USING ERRCODE = '23514';
                    END IF;
                ELSE
                    IF NEW.state <> 'draft'
                        AND EXISTS (
                            SELECT 1 FROM courses WHERE current_draft_version_id = NEW.id
                        ) THEN
                        RAISE EXCEPTION 'A current draft pointer references a non-draft version.' USING ERRCODE = '23514';
                    END IF;

                    IF NEW.state <> 'published'
                        AND EXISTS (
                            SELECT 1 FROM courses WHERE current_published_version_id = NEW.id
                        ) THEN
                        RAISE EXCEPTION 'A current published pointer references a non-published version.' USING ERRCODE = '23514';
                    END IF;
                END IF;

                RETURN NEW;
            END;
            $$
        SQL);
        DB::statement(<<<'SQL'
            CREATE CONSTRAINT TRIGGER courses_current_version_pointer_states
            AFTER INSERT OR UPDATE ON courses
            DEFERRABLE INITIALLY DEFERRED
            FOR EACH ROW EXECUTE FUNCTION enforce_course_current_version_pointer_states()
        SQL);
        DB::statement(<<<'SQL'
            CREATE CONSTRAINT TRIGGER course_versions_current_pointer_states
            AFTER UPDATE ON course_versions
            DEFERRABLE INITIALLY DEFERRED
            FOR EACH ROW EXECUTE FUNCTION enforce_course_current_version_pointer_states()
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS course_versions_current_pointer_states ON course_versions');
        DB::statement('DROP TRIGGER IF EXISTS courses_current_version_pointer_states ON courses');
        DB::statement('DROP FUNCTION IF EXISTS enforce_course_current_version_pointer_states()');

        Schema::table('courses', function (Blueprint $table) {
            $table->dropColumn(['current_draft_version_id', 'current_published_version_id']);
        });
    }
};
