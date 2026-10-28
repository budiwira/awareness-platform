<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['awareness_topics', 'awareness_audiences'] as $tableName) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->id();
                $table->string('code', 100)->unique();
                $table->string('name', 255);
                $table->text('description')->nullable();
                $table->boolean('is_active')->default(true)->index();
                $table->timestampsTz();
            });

            DB::statement("ALTER TABLE {$tableName} ADD CONSTRAINT {$tableName}_code_normalized_check CHECK (code = lower(btrim(code)) AND code ~ '^[a-z0-9]+(?:-[a-z0-9]+)*$')");
            DB::statement("ALTER TABLE {$tableName} ADD CONSTRAINT {$tableName}_name_check CHECK (btrim(name) <> '')");
            DB::statement("ALTER TABLE {$tableName} ADD CONSTRAINT {$tableName}_description_check CHECK (description IS NULL OR btrim(description) <> '')");
        }

        Schema::create('course_version_awareness_topics', function (Blueprint $table) {
            $table->foreignId('course_version_id')->constrained('course_versions')->cascadeOnDelete();
            $table->foreignId('awareness_topic_id')->constrained('awareness_topics')->restrictOnDelete();
            $table->timestampsTz();

            $table->primary(['course_version_id', 'awareness_topic_id']);
            $table->index(['awareness_topic_id', 'course_version_id']);
        });

        Schema::create('course_version_awareness_audiences', function (Blueprint $table) {
            $table->foreignId('course_version_id')->constrained('course_versions')->cascadeOnDelete();
            $table->foreignId('awareness_audience_id')->constrained('awareness_audiences')->restrictOnDelete();
            $table->timestampsTz();

            $table->primary(['course_version_id', 'awareness_audience_id']);
            $table->index(['awareness_audience_id', 'course_version_id']);
        });

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_awareness_taxonomy_identity_mutation()
            RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'UPDATE' AND OLD.code IS DISTINCT FROM NEW.code THEN
                    RAISE EXCEPTION 'Awareness taxonomy codes are immutable.' USING ERRCODE = '23514';
                END IF;

                IF TG_OP = 'DELETE' THEN
                    IF (TG_TABLE_NAME = 'awareness_topics' AND EXISTS (
                        SELECT 1 FROM course_version_awareness_topics WHERE awareness_topic_id = OLD.id
                    )) OR (TG_TABLE_NAME = 'awareness_audiences' AND EXISTS (
                        SELECT 1 FROM course_version_awareness_audiences WHERE awareness_audience_id = OLD.id
                    )) THEN
                        RAISE EXCEPTION 'Used awareness taxonomy entries cannot be deleted.' USING ERRCODE = '23514';
                    END IF;
                    RETURN OLD;
                END IF;

                RETURN NEW;
            END;
            $$
        SQL);

        foreach (['awareness_topics', 'awareness_audiences'] as $tableName) {
            DB::statement("CREATE TRIGGER {$tableName}_identity_immutable BEFORE UPDATE OR DELETE ON {$tableName} FOR EACH ROW EXECUTE FUNCTION prevent_awareness_taxonomy_identity_mutation()");
        }

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_published_course_taxonomy_mutation()
            RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE version_id bigint;
            DECLARE version_state varchar(20);
            BEGIN
                version_id := CASE WHEN TG_OP = 'DELETE' THEN OLD.course_version_id ELSE NEW.course_version_id END;
                SELECT state INTO version_state FROM course_versions WHERE id = version_id;

                IF version_state IS DISTINCT FROM 'draft' THEN
                    RAISE EXCEPTION 'Awareness metadata is mutable only for Draft Course Versions.' USING ERRCODE = '23514';
                END IF;

                IF TG_OP = 'UPDATE' AND OLD.course_version_id IS DISTINCT FROM NEW.course_version_id THEN
                    RAISE EXCEPTION 'Awareness metadata cannot be moved between Course Versions.' USING ERRCODE = '23514';
                END IF;

                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END;
            $$
        SQL);

        foreach (['course_version_awareness_topics', 'course_version_awareness_audiences'] as $tableName) {
            DB::statement("CREATE TRIGGER {$tableName}_draft_only BEFORE INSERT OR UPDATE OR DELETE ON {$tableName} FOR EACH ROW EXECUTE FUNCTION prevent_published_course_taxonomy_mutation()");
        }

        $this->enableRls();
    }

    private function enableRls(): void
    {
        foreach (['awareness_topics', 'awareness_audiences', 'course_version_awareness_topics', 'course_version_awareness_audiences'] as $tableName) {
            DB::statement("ALTER TABLE {$tableName} ENABLE ROW LEVEL SECURITY");
            DB::statement("REVOKE ALL ON {$tableName} FROM PUBLIC");
        }

        foreach (['awareness_topics', 'awareness_audiences'] as $tableName) {
            DB::statement(<<<SQL
                CREATE POLICY {$tableName}_platform_authoring ON {$tableName}
                FOR ALL
                USING (
                    NULLIF(current_setting('app.role', true), '') = 'super_admin'
                    AND EXISTS (
                        SELECT 1 FROM users actor
                        WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                          AND actor.role = 'super_admin' AND actor.is_active = true AND actor.deleted_at IS NULL
                    )
                )
                WITH CHECK (
                    NULLIF(current_setting('app.role', true), '') = 'super_admin'
                    AND EXISTS (
                        SELECT 1 FROM users actor
                        WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                          AND actor.role = 'super_admin' AND actor.is_active = true AND actor.deleted_at IS NULL
                    )
                )
            SQL);
        }

        DB::statement(<<<'SQL'
            CREATE POLICY awareness_topics_authorized_course_read ON awareness_topics
            FOR SELECT USING (
                EXISTS (
                    SELECT 1 FROM course_version_awareness_topics mapping
                    WHERE mapping.awareness_topic_id = awareness_topics.id
                )
            )
        SQL);
        DB::statement(<<<'SQL'
            CREATE POLICY awareness_audiences_authorized_course_read ON awareness_audiences
            FOR SELECT USING (
                EXISTS (
                    SELECT 1 FROM course_version_awareness_audiences mapping
                    WHERE mapping.awareness_audience_id = awareness_audiences.id
                )
            )
        SQL);

        DB::statement(<<<'SQL'
            CREATE POLICY course_version_awareness_topics_authorized_select ON course_version_awareness_topics
            FOR SELECT USING (EXISTS (SELECT 1 FROM course_versions WHERE id = course_version_id))
        SQL);
        DB::statement(<<<'SQL'
            CREATE POLICY course_version_awareness_audiences_authorized_select ON course_version_awareness_audiences
            FOR SELECT USING (EXISTS (SELECT 1 FROM course_versions WHERE id = course_version_id))
        SQL);

        foreach (['course_version_awareness_topics', 'course_version_awareness_audiences'] as $tableName) {
            DB::statement(<<<SQL
                CREATE POLICY {$tableName}_platform_mutation ON {$tableName}
                FOR ALL
                USING (
                    NULLIF(current_setting('app.role', true), '') = 'super_admin'
                    AND EXISTS (
                        SELECT 1 FROM users actor
                        WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                          AND actor.role = 'super_admin' AND actor.is_active = true AND actor.deleted_at IS NULL
                    )
                )
                WITH CHECK (
                    NULLIF(current_setting('app.role', true), '') = 'super_admin'
                    AND EXISTS (
                        SELECT 1 FROM users actor
                        WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                          AND actor.role = 'super_admin' AND actor.is_active = true AND actor.deleted_at IS NULL
                    )
                )
            SQL);
        }

        DB::statement('GRANT SELECT, INSERT, UPDATE, DELETE ON awareness_topics, awareness_audiences TO awareness_app');
        DB::statement('GRANT SELECT, INSERT, UPDATE, DELETE ON course_version_awareness_topics, course_version_awareness_audiences TO awareness_app');
        DB::statement('GRANT USAGE, SELECT ON SEQUENCE awareness_topics_id_seq, awareness_audiences_id_seq TO awareness_app');
    }

    public function down(): void
    {
        DB::statement('DROP POLICY IF EXISTS awareness_topics_authorized_course_read ON awareness_topics');
        DB::statement('DROP POLICY IF EXISTS awareness_audiences_authorized_course_read ON awareness_audiences');
        Schema::dropIfExists('course_version_awareness_audiences');
        Schema::dropIfExists('course_version_awareness_topics');
        Schema::dropIfExists('awareness_audiences');
        Schema::dropIfExists('awareness_topics');
        DB::statement('DROP FUNCTION IF EXISTS prevent_published_course_taxonomy_mutation()');
        DB::statement('DROP FUNCTION IF EXISTS prevent_awareness_taxonomy_identity_mutation()');
    }
};
