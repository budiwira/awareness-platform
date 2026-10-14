<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const AUTHORED_TABLES = [
        'course_case_study_contents',
        'course_case_study_scenes',
        'course_case_study_options',
    ];

    public function up(): void
    {
        $this->extendExactSubtypeInvariant();
        $this->addGraphInvariant();
        $this->addPublishedImmutability();
        $this->addEvidenceInvariants();
        $this->addRlsPoliciesAndPrivileges();
    }

    private function extendExactSubtypeInvariant(): void
    {
        foreach (['learning_items', 'article_contents', 'video_contents', 'quiz_placements'] as $table) {
            DB::statement("DROP TRIGGER IF EXISTS {$table}_exact_learning_item_subtype ON {$table}");
        }

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION enforce_learning_item_exact_subtype()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            DECLARE
                item_id bigint;
                item_type varchar(20);
                article_count integer;
                video_count integer;
                quiz_count integer;
                case_study_count integer;
            BEGIN
                IF TG_TABLE_NAME = 'learning_items' THEN
                    item_id := CASE WHEN TG_OP = 'DELETE' THEN OLD.id ELSE NEW.id END;
                ELSE
                    item_id := CASE WHEN TG_OP = 'DELETE' THEN OLD.learning_item_id ELSE NEW.learning_item_id END;
                END IF;

                SELECT type INTO item_type FROM learning_items WHERE id = item_id;
                IF item_type IS NULL THEN
                    RETURN NULL;
                END IF;

                SELECT count(*) INTO article_count FROM article_contents WHERE learning_item_id = item_id;
                SELECT count(*) INTO video_count FROM video_contents WHERE learning_item_id = item_id;
                SELECT count(*) INTO quiz_count FROM quiz_placements WHERE learning_item_id = item_id;
                SELECT count(*) INTO case_study_count FROM course_case_study_contents WHERE learning_item_id = item_id;

                IF article_count + video_count + quiz_count + case_study_count <> 1
                    OR (item_type = 'article' AND article_count <> 1)
                    OR (item_type = 'video' AND video_count <> 1)
                    OR (item_type = 'quiz' AND quiz_count <> 1)
                    OR (item_type = 'case_study' AND case_study_count <> 1) THEN
                    RAISE EXCEPTION 'Learning Item must have exactly one matching subtype.' USING ERRCODE = '23514';
                END IF;

                RETURN NULL;
            END;
            $$
        SQL);

        foreach (['learning_items', 'article_contents', 'video_contents', 'quiz_placements', 'course_case_study_contents'] as $table) {
            DB::statement(<<<SQL
                CREATE CONSTRAINT TRIGGER {$table}_exact_learning_item_subtype
                AFTER INSERT OR UPDATE OR DELETE ON {$table}
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION enforce_learning_item_exact_subtype()
            SQL);
        }
    }

    private function addGraphInvariant(): void
    {
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION enforce_course_case_study_scene_options()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            DECLARE
                related_scene_id bigint;
                option_count integer;
                best_count integer;
                non_best_count integer;
            BEGIN
                IF TG_TABLE_NAME = 'course_case_study_scenes' THEN
                    related_scene_id := CASE WHEN TG_OP = 'DELETE' THEN OLD.id ELSE NEW.id END;
                ELSE
                    related_scene_id := CASE WHEN TG_OP = 'DELETE' THEN OLD.scene_id ELSE NEW.scene_id END;
                END IF;

                IF NOT EXISTS (SELECT 1 FROM course_case_study_scenes WHERE id = related_scene_id) THEN
                    RETURN NULL;
                END IF;

                SELECT count(*), count(*) FILTER (WHERE quality = 'best'), count(*) FILTER (WHERE quality <> 'best')
                INTO option_count, best_count, non_best_count
                FROM course_case_study_options
                WHERE scene_id = related_scene_id;

                IF option_count < 2 OR option_count > 4 OR best_count <> 1 OR non_best_count < 1 THEN
                    RAISE EXCEPTION 'Case Study scenes require 2-4 options, exactly one best option, and at least one non-best option.' USING ERRCODE = '23514';
                END IF;

                RETURN NULL;
            END;
            $$
        SQL);

        foreach (['course_case_study_scenes', 'course_case_study_options'] as $table) {
            DB::statement(<<<SQL
                CREATE CONSTRAINT TRIGGER {$table}_valid_option_graph
                AFTER INSERT OR UPDATE OR DELETE ON {$table}
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION enforce_course_case_study_scene_options()
            SQL);
        }
    }

    private function addPublishedImmutability(): void
    {
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_course_case_study_reparenting()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            BEGIN
                IF TG_TABLE_NAME = 'course_case_study_contents' THEN
                    IF OLD.learning_item_id IS DISTINCT FROM NEW.learning_item_id THEN
                        RAISE EXCEPTION 'Case Study content cannot be moved between Learning Items.' USING ERRCODE = '23514';
                    END IF;
                ELSIF TG_TABLE_NAME = 'course_case_study_scenes' THEN
                    IF OLD.learning_item_id IS DISTINCT FROM NEW.learning_item_id THEN
                        RAISE EXCEPTION 'Case Study scenes cannot be moved between Learning Items.' USING ERRCODE = '23514';
                    END IF;
                ELSIF TG_TABLE_NAME = 'course_case_study_options' THEN
                    IF OLD.scene_id IS DISTINCT FROM NEW.scene_id THEN
                        RAISE EXCEPTION 'Case Study options cannot be moved between scenes.' USING ERRCODE = '23514';
                    END IF;
                END IF;

                RETURN NEW;
            END;
            $$
        SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_published_course_case_study_mutation()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            DECLARE
                old_version_id bigint;
                new_version_id bigint;
                version_state varchar(20);
            BEGIN
                IF TG_TABLE_NAME = 'course_case_study_options' THEN
                    IF TG_OP IN ('UPDATE', 'DELETE') THEN
                        SELECT module.course_version_id INTO old_version_id
                        FROM course_case_study_scenes scene
                        JOIN learning_items item ON item.id = scene.learning_item_id
                        JOIN course_modules module ON module.id = item.course_module_id
                        WHERE scene.id = OLD.scene_id;
                    END IF;
                    IF TG_OP IN ('INSERT', 'UPDATE') THEN
                        SELECT module.course_version_id INTO new_version_id
                        FROM course_case_study_scenes scene
                        JOIN learning_items item ON item.id = scene.learning_item_id
                        JOIN course_modules module ON module.id = item.course_module_id
                        WHERE scene.id = NEW.scene_id;
                    END IF;
                ELSE
                    IF TG_OP IN ('UPDATE', 'DELETE') THEN
                        SELECT module.course_version_id INTO old_version_id
                        FROM learning_items item
                        JOIN course_modules module ON module.id = item.course_module_id
                        WHERE item.id = OLD.learning_item_id;
                    END IF;
                    IF TG_OP IN ('INSERT', 'UPDATE') THEN
                        SELECT module.course_version_id INTO new_version_id
                        FROM learning_items item
                        JOIN course_modules module ON module.id = item.course_module_id
                        WHERE item.id = NEW.learning_item_id;
                    END IF;
                END IF;

                IF old_version_id IS NOT NULL THEN
                    SELECT state INTO version_state FROM course_versions WHERE id = old_version_id;
                    IF version_state IS DISTINCT FROM 'draft' THEN
                        RAISE EXCEPTION 'Published Course Case Study content is immutable.' USING ERRCODE = '23514';
                    END IF;
                END IF;

                IF new_version_id IS NOT NULL THEN
                    SELECT state INTO version_state FROM course_versions WHERE id = new_version_id;
                    IF version_state IS DISTINCT FROM 'draft' THEN
                        RAISE EXCEPTION 'Case Study content can only be added to a draft Course Version.' USING ERRCODE = '23514';
                    END IF;
                END IF;

                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END;
            $$
        SQL);

        foreach (self::AUTHORED_TABLES as $table) {
            DB::statement(<<<SQL
                CREATE TRIGGER {$table}_owner_immutable
                BEFORE UPDATE ON {$table}
                FOR EACH ROW EXECUTE FUNCTION prevent_course_case_study_reparenting()
            SQL);
            DB::statement(<<<SQL
                CREATE TRIGGER {$table}_published_parent_immutable
                BEFORE INSERT OR UPDATE OR DELETE ON {$table}
                FOR EACH ROW EXECUTE FUNCTION prevent_published_course_case_study_mutation()
            SQL);
        }
    }

    private function addEvidenceInvariants(): void
    {
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION enforce_course_case_study_submission_invariants()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            DECLARE
                assignment_tenant uuid;
                assignment_learner bigint;
                assignment_version bigint;
                item_version bigint;
                item_type varchar(20);
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    RAISE EXCEPTION 'Course Case Study submissions are immutable.' USING ERRCODE = '23514';
                ELSIF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Course Case Study submissions cannot be deleted.' USING ERRCODE = '23514';
                END IF;

                SELECT tenant_id, learner_id, course_version_id
                INTO assignment_tenant, assignment_learner, assignment_version
                FROM course_assignments WHERE id = NEW.course_assignment_id;

                SELECT module.course_version_id, item.type
                INTO item_version, item_type
                FROM learning_items item
                JOIN course_modules module ON module.id = item.course_module_id
                WHERE item.id = NEW.learning_item_id;

                IF assignment_tenant IS DISTINCT FROM NEW.tenant_id
                    OR assignment_learner IS DISTINCT FROM NEW.user_id
                    OR assignment_version IS DISTINCT FROM NEW.course_version_id
                    OR item_version IS DISTINCT FROM NEW.course_version_id
                    OR item_type IS DISTINCT FROM 'case_study' THEN
                    RAISE EXCEPTION 'Course Case Study submission ancestry is invalid.' USING ERRCODE = '23514';
                END IF;

                RETURN NEW;
            END;
            $$
        SQL);
        DB::statement(<<<'SQL'
            CREATE TRIGGER course_case_study_submissions_invariants
            BEFORE INSERT OR UPDATE OR DELETE ON course_case_study_submissions
            FOR EACH ROW EXECUTE FUNCTION enforce_course_case_study_submission_invariants()
        SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION enforce_course_case_study_decision_invariants()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            DECLARE
                submission_item bigint;
                scene_item bigint;
                option_scene bigint;
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    RAISE EXCEPTION 'Course Case Study decisions are immutable.' USING ERRCODE = '23514';
                ELSIF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Course Case Study decisions cannot be deleted.' USING ERRCODE = '23514';
                END IF;

                SELECT learning_item_id INTO submission_item
                FROM course_case_study_submissions WHERE id = NEW.submission_id;
                SELECT learning_item_id INTO scene_item
                FROM course_case_study_scenes WHERE id = NEW.scene_id;
                SELECT scene_id INTO option_scene
                FROM course_case_study_options WHERE id = NEW.selected_option_id;

                IF submission_item IS NULL
                    OR scene_item IS DISTINCT FROM submission_item
                    OR option_scene IS DISTINCT FROM NEW.scene_id THEN
                    RAISE EXCEPTION 'Course Case Study decision ancestry is invalid.' USING ERRCODE = '23514';
                END IF;

                RETURN NEW;
            END;
            $$
        SQL);
        DB::statement(<<<'SQL'
            CREATE TRIGGER course_case_study_decisions_invariants
            BEFORE INSERT OR UPDATE OR DELETE ON course_case_study_decisions
            FOR EACH ROW EXECUTE FUNCTION enforce_course_case_study_decision_invariants()
        SQL);
    }

    private function addRlsPoliciesAndPrivileges(): void
    {
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION course_case_study_platform_actor()
            RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public SET row_security = off AS $$
                SELECT NULLIF(current_setting('app.role', true), '') = 'super_admin'
                  AND EXISTS (
                    SELECT 1 FROM users actor
                    WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                      AND actor.role = 'super_admin'
                      AND actor.is_active = true
                      AND actor.deleted_at IS NULL
                  )
            $$
        SQL);
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION course_case_study_platform_can_mutate_item(requested_item_id bigint)
            RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public SET row_security = off AS $$
                SELECT course_case_study_platform_actor()
                  AND EXISTS (
                    SELECT 1
                    FROM learning_items item
                    JOIN course_modules module ON module.id = item.course_module_id
                    JOIN course_versions version ON version.id = module.course_version_id
                    WHERE item.id = requested_item_id AND version.state = 'draft'
                  )
            $$
        SQL);
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION course_case_study_platform_can_mutate_scene(requested_scene_id bigint)
            RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public SET row_security = off AS $$
                SELECT EXISTS (
                    SELECT 1 FROM course_case_study_scenes scene
                    WHERE scene.id = requested_scene_id
                      AND course_case_study_platform_can_mutate_item(scene.learning_item_id)
                )
            $$
        SQL);

        foreach (self::AUTHORED_TABLES as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("CREATE POLICY {$table}_platform_select ON {$table} FOR SELECT USING (course_case_study_platform_actor())");
        }

        DB::statement('CREATE POLICY course_case_study_contents_platform_insert ON course_case_study_contents FOR INSERT WITH CHECK (course_case_study_platform_can_mutate_item(learning_item_id))');
        DB::statement('CREATE POLICY course_case_study_contents_platform_update ON course_case_study_contents FOR UPDATE USING (course_case_study_platform_can_mutate_item(learning_item_id)) WITH CHECK (course_case_study_platform_can_mutate_item(learning_item_id))');
        DB::statement('CREATE POLICY course_case_study_contents_platform_delete ON course_case_study_contents FOR DELETE USING (course_case_study_platform_can_mutate_item(learning_item_id))');
        DB::statement('CREATE POLICY course_case_study_scenes_platform_insert ON course_case_study_scenes FOR INSERT WITH CHECK (course_case_study_platform_can_mutate_item(learning_item_id))');
        DB::statement('CREATE POLICY course_case_study_scenes_platform_update ON course_case_study_scenes FOR UPDATE USING (course_case_study_platform_can_mutate_item(learning_item_id)) WITH CHECK (course_case_study_platform_can_mutate_item(learning_item_id))');
        DB::statement('CREATE POLICY course_case_study_scenes_platform_delete ON course_case_study_scenes FOR DELETE USING (course_case_study_platform_can_mutate_item(learning_item_id))');
        DB::statement('CREATE POLICY course_case_study_options_platform_insert ON course_case_study_options FOR INSERT WITH CHECK (course_case_study_platform_can_mutate_scene(scene_id))');
        DB::statement('CREATE POLICY course_case_study_options_platform_update ON course_case_study_options FOR UPDATE USING (course_case_study_platform_can_mutate_scene(scene_id)) WITH CHECK (course_case_study_platform_can_mutate_scene(scene_id))');
        DB::statement('CREATE POLICY course_case_study_options_platform_delete ON course_case_study_options FOR DELETE USING (course_case_study_platform_can_mutate_scene(scene_id))');

        DB::statement('ALTER TABLE course_case_study_submissions ENABLE ROW LEVEL SECURITY');
        DB::statement(<<<'SQL'
            CREATE POLICY course_case_study_submissions_owner_select ON course_case_study_submissions
            FOR SELECT USING (
                tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                AND user_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                AND NULLIF(current_setting('app.role', true), '') = 'user'
                AND EXISTS (
                    SELECT 1 FROM users actor
                    WHERE actor.id = course_case_study_submissions.user_id
                      AND actor.tenant_id = course_case_study_submissions.tenant_id
                      AND actor.role = 'user' AND actor.is_active = true AND actor.deleted_at IS NULL
                )
            )
        SQL);
        DB::statement('CREATE POLICY course_case_study_submissions_runtime_insert_closed ON course_case_study_submissions FOR INSERT WITH CHECK (false)');

        DB::statement('ALTER TABLE course_case_study_decisions ENABLE ROW LEVEL SECURITY');
        DB::statement(<<<'SQL'
            CREATE POLICY course_case_study_decisions_owner_select ON course_case_study_decisions
            FOR SELECT USING (
                EXISTS (
                    SELECT 1 FROM course_case_study_submissions submission
                    WHERE submission.id = course_case_study_decisions.submission_id
                      AND submission.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                      AND submission.user_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                      AND NULLIF(current_setting('app.role', true), '') = 'user'
                )
            )
        SQL);
        DB::statement('CREATE POLICY course_case_study_decisions_runtime_insert_closed ON course_case_study_decisions FOR INSERT WITH CHECK (false)');

        foreach (self::AUTHORED_TABLES as $table) {
            DB::statement("GRANT SELECT, INSERT, UPDATE, DELETE ON {$table} TO awareness_app");
        }
        DB::statement('REVOKE ALL ON course_case_study_submissions FROM awareness_app');
        DB::statement('GRANT SELECT, INSERT ON course_case_study_submissions TO awareness_app');
        DB::statement('REVOKE ALL ON course_case_study_decisions FROM awareness_app');
        DB::statement('GRANT SELECT, INSERT ON course_case_study_decisions TO awareness_app');
        DB::statement('GRANT USAGE, SELECT ON SEQUENCE course_case_study_scenes_id_seq TO awareness_app');
        DB::statement('GRANT USAGE, SELECT ON SEQUENCE course_case_study_options_id_seq TO awareness_app');
        DB::statement('GRANT USAGE, SELECT ON SEQUENCE course_case_study_submissions_id_seq TO awareness_app');
        DB::statement('GRANT USAGE, SELECT ON SEQUENCE course_case_study_decisions_id_seq TO awareness_app');
    }

    public function down(): void
    {
        if (DB::table('learning_items')->where('type', 'case_study')->exists()
            || DB::table('course_case_study_submissions')->exists()
            || DB::table('course_case_study_decisions')->exists()) {
            throw new RuntimeException('Cannot remove Course Case Study security while content or evidence exists.');
        }

        foreach (self::AUTHORED_TABLES as $table) {
            foreach (['select', 'insert', 'update', 'delete'] as $command) {
                DB::statement("DROP POLICY IF EXISTS {$table}_platform_{$command} ON {$table}");
            }
        }
        DB::statement('DROP POLICY IF EXISTS course_case_study_submissions_owner_select ON course_case_study_submissions');
        DB::statement('DROP POLICY IF EXISTS course_case_study_submissions_runtime_insert_closed ON course_case_study_submissions');
        DB::statement('DROP POLICY IF EXISTS course_case_study_decisions_owner_select ON course_case_study_decisions');
        DB::statement('DROP POLICY IF EXISTS course_case_study_decisions_runtime_insert_closed ON course_case_study_decisions');

        DB::statement('DROP TRIGGER IF EXISTS course_case_study_decisions_invariants ON course_case_study_decisions');
        DB::statement('DROP TRIGGER IF EXISTS course_case_study_submissions_invariants ON course_case_study_submissions');
        DB::statement('DROP FUNCTION IF EXISTS enforce_course_case_study_decision_invariants()');
        DB::statement('DROP FUNCTION IF EXISTS enforce_course_case_study_submission_invariants()');

        foreach (self::AUTHORED_TABLES as $table) {
            DB::statement("DROP TRIGGER IF EXISTS {$table}_published_parent_immutable ON {$table}");
            DB::statement("DROP TRIGGER IF EXISTS {$table}_owner_immutable ON {$table}");
        }
        DB::statement('DROP TRIGGER IF EXISTS course_case_study_scenes_valid_option_graph ON course_case_study_scenes');
        DB::statement('DROP TRIGGER IF EXISTS course_case_study_options_valid_option_graph ON course_case_study_options');
        DB::statement('DROP FUNCTION IF EXISTS prevent_published_course_case_study_mutation()');
        DB::statement('DROP FUNCTION IF EXISTS prevent_course_case_study_reparenting()');
        DB::statement('DROP FUNCTION IF EXISTS enforce_course_case_study_scene_options()');

        foreach (['learning_items', 'article_contents', 'video_contents', 'quiz_placements', 'course_case_study_contents'] as $table) {
            DB::statement("DROP TRIGGER IF EXISTS {$table}_exact_learning_item_subtype ON {$table}");
        }
        $this->restoreOriginalExactSubtypeInvariant();

        DB::statement('DROP FUNCTION IF EXISTS course_case_study_platform_can_mutate_scene(bigint)');
        DB::statement('DROP FUNCTION IF EXISTS course_case_study_platform_can_mutate_item(bigint)');
        DB::statement('DROP FUNCTION IF EXISTS course_case_study_platform_actor()');
    }

    private function restoreOriginalExactSubtypeInvariant(): void
    {
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION enforce_learning_item_exact_subtype()
            RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                item_id bigint;
                item_type varchar(20);
                article_count integer;
                video_count integer;
                quiz_count integer;
            BEGIN
                IF TG_TABLE_NAME = 'learning_items' THEN
                    item_id := CASE WHEN TG_OP = 'DELETE' THEN OLD.id ELSE NEW.id END;
                ELSE
                    item_id := CASE WHEN TG_OP = 'DELETE' THEN OLD.learning_item_id ELSE NEW.learning_item_id END;
                END IF;
                SELECT type INTO item_type FROM learning_items WHERE id = item_id;
                IF item_type IS NULL THEN RETURN NULL; END IF;
                SELECT count(*) INTO article_count FROM article_contents WHERE learning_item_id = item_id;
                SELECT count(*) INTO video_count FROM video_contents WHERE learning_item_id = item_id;
                SELECT count(*) INTO quiz_count FROM quiz_placements WHERE learning_item_id = item_id;
                IF article_count + video_count + quiz_count <> 1
                    OR (item_type = 'article' AND article_count <> 1)
                    OR (item_type = 'video' AND video_count <> 1)
                    OR (item_type = 'quiz' AND quiz_count <> 1) THEN
                    RAISE EXCEPTION 'Learning Item must have exactly one matching subtype.' USING ERRCODE = '23514';
                END IF;
                RETURN NULL;
            END;
            $$
        SQL);
        foreach (['learning_items', 'article_contents', 'video_contents', 'quiz_placements'] as $table) {
            DB::statement(<<<SQL
                CREATE CONSTRAINT TRIGGER {$table}_exact_learning_item_subtype
                AFTER INSERT OR UPDATE OR DELETE ON {$table}
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION enforce_learning_item_exact_subtype()
            SQL);
        }
    }
};
