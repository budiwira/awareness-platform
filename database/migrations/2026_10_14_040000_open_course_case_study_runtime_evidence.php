<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION course_case_study_runtime_allows_item(requested_item_id bigint)
            RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public SET row_security = off AS $$
                SELECT NULLIF(current_setting('app.role', true), '') = 'user'
                  AND EXISTS (
                    SELECT 1
                    FROM learning_items item
                    JOIN course_modules module ON module.id = item.course_module_id
                    JOIN course_assignments assignment ON assignment.course_version_id = module.course_version_id
                    JOIN users actor ON actor.id = assignment.learner_id AND actor.tenant_id = assignment.tenant_id
                    WHERE item.id = requested_item_id
                      AND item.type = 'case_study'
                      AND assignment.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                      AND assignment.learner_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                      AND assignment.status <> 'cancelled'
                      AND actor.role = 'user' AND actor.is_active = true AND actor.deleted_at IS NULL
                      AND course_runtime_allows_version(module.course_version_id)
                  )
            $$
        SQL);
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION course_case_study_runtime_can_insert_submission(
                requested_tenant uuid,
                requested_user bigint,
                requested_assignment bigint,
                requested_version bigint,
                requested_item bigint
            ) RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public SET row_security = off AS $$
                SELECT NULLIF(current_setting('app.role', true), '') = 'user'
                  AND requested_tenant = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                  AND requested_user = NULLIF(current_setting('app.user_id', true), '')::bigint
                  AND EXISTS (
                    SELECT 1
                    FROM course_assignments assignment
                    JOIN course_versions version ON version.id = assignment.course_version_id
                    JOIN learning_items item ON item.id = requested_item
                    JOIN course_modules module ON module.id = item.course_module_id
                    JOIN users actor ON actor.id = assignment.learner_id AND actor.tenant_id = assignment.tenant_id
                    WHERE assignment.id = requested_assignment
                      AND assignment.tenant_id = requested_tenant
                      AND assignment.learner_id = requested_user
                      AND assignment.course_version_id = requested_version
                      AND assignment.status IN ('assigned', 'in_progress', 'needs_attention')
                      AND version.state = 'published'
                      AND module.course_version_id = requested_version
                      AND item.type = 'case_study'
                      AND actor.role = 'user' AND actor.is_active = true AND actor.deleted_at IS NULL
                      AND course_runtime_allows_version(requested_version)
                  )
            $$
        SQL);
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION course_case_study_runtime_can_insert_decision(
                requested_submission bigint,
                requested_scene bigint,
                requested_option bigint
            ) RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public SET row_security = off AS $$
                SELECT NULLIF(current_setting('app.role', true), '') = 'user'
                  AND EXISTS (
                    SELECT 1
                    FROM course_case_study_submissions submission
                    JOIN course_case_study_scenes scene ON scene.id = requested_scene
                    JOIN course_case_study_options option ON option.id = requested_option AND option.scene_id = scene.id
                    WHERE submission.id = requested_submission
                      AND submission.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                      AND submission.user_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                      AND scene.learning_item_id = submission.learning_item_id
                  )
            $$
        SQL);

        DB::statement('CREATE POLICY course_case_study_contents_learner_select ON course_case_study_contents FOR SELECT USING (course_case_study_runtime_allows_item(learning_item_id))');
        DB::statement('CREATE POLICY course_case_study_scenes_learner_select ON course_case_study_scenes FOR SELECT USING (course_case_study_runtime_allows_item(learning_item_id))');
        DB::statement(<<<'SQL'
            CREATE POLICY course_case_study_options_learner_select ON course_case_study_options FOR SELECT USING (
                EXISTS (
                    SELECT 1 FROM course_case_study_scenes scene
                    WHERE scene.id = course_case_study_options.scene_id
                      AND course_case_study_runtime_allows_item(scene.learning_item_id)
                )
            )
        SQL);

        DB::statement('DROP POLICY course_case_study_submissions_runtime_insert_closed ON course_case_study_submissions');
        DB::statement(<<<'SQL'
            CREATE POLICY course_case_study_submissions_runtime_insert ON course_case_study_submissions
            FOR INSERT WITH CHECK (
                course_case_study_runtime_can_insert_submission(
                    tenant_id, user_id, course_assignment_id, course_version_id, learning_item_id
                )
            )
        SQL);
        DB::statement('DROP POLICY course_case_study_decisions_runtime_insert_closed ON course_case_study_decisions');
        DB::statement(<<<'SQL'
            CREATE POLICY course_case_study_decisions_runtime_insert ON course_case_study_decisions
            FOR INSERT WITH CHECK (
                course_case_study_runtime_can_insert_decision(submission_id, scene_id, selected_option_id)
            )
        SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION enforce_course_item_completion_invariants()
            RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE pinned_version_id bigint;
            DECLARE item_version_id bigint;
            DECLARE authored_scene_count integer;
            DECLARE submitted_decision_count integer;
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    RAISE EXCEPTION 'Course item completions are immutable.' USING ERRCODE = '23514';
                END IF;

                SELECT course_version_id INTO pinned_version_id
                FROM course_assignments WHERE id = NEW.course_assignment_id AND tenant_id = NEW.tenant_id;
                SELECT module.course_version_id INTO item_version_id
                FROM learning_items item
                JOIN course_modules module ON module.id = item.course_module_id
                WHERE item.id = NEW.learning_item_id;

                IF pinned_version_id IS NULL OR item_version_id IS DISTINCT FROM pinned_version_id THEN
                    RAISE EXCEPTION 'Completion item must belong to the assignment pinned Course Version.' USING ERRCODE = '23514';
                END IF;

                IF NEW.completion_method = 'case_study' THEN
                    SELECT count(*) INTO authored_scene_count
                    FROM course_case_study_scenes WHERE learning_item_id = NEW.learning_item_id;
                    SELECT count(*) INTO submitted_decision_count
                    FROM course_case_study_decisions decision
                    JOIN course_case_study_submissions submission ON submission.id = decision.submission_id
                    WHERE submission.course_assignment_id = NEW.course_assignment_id
                      AND submission.learning_item_id = NEW.learning_item_id;
                    IF authored_scene_count = 0 OR submitted_decision_count IS DISTINCT FROM authored_scene_count THEN
                        RAISE EXCEPTION 'Case Study completion requires complete authoritative submission evidence.' USING ERRCODE = '23514';
                    END IF;
                END IF;

                RETURN NEW;
            END;
            $$
        SQL);
    }

    public function down(): void
    {
        if (DB::table('course_case_study_submissions')->exists()
            || DB::table('course_case_study_decisions')->exists()
            || DB::table('course_item_completions')->where('completion_method', 'case_study')->exists()) {
            throw new RuntimeException('Cannot close Course Case Study runtime while learner evidence exists.');
        }

        DB::statement('DROP POLICY IF EXISTS course_case_study_decisions_runtime_insert ON course_case_study_decisions');
        DB::statement('CREATE POLICY course_case_study_decisions_runtime_insert_closed ON course_case_study_decisions FOR INSERT WITH CHECK (false)');
        DB::statement('DROP POLICY IF EXISTS course_case_study_submissions_runtime_insert ON course_case_study_submissions');
        DB::statement('CREATE POLICY course_case_study_submissions_runtime_insert_closed ON course_case_study_submissions FOR INSERT WITH CHECK (false)');
        DB::statement('DROP POLICY IF EXISTS course_case_study_options_learner_select ON course_case_study_options');
        DB::statement('DROP POLICY IF EXISTS course_case_study_scenes_learner_select ON course_case_study_scenes');
        DB::statement('DROP POLICY IF EXISTS course_case_study_contents_learner_select ON course_case_study_contents');
        DB::statement('DROP FUNCTION IF EXISTS course_case_study_runtime_can_insert_decision(bigint, bigint, bigint)');
        DB::statement('DROP FUNCTION IF EXISTS course_case_study_runtime_can_insert_submission(uuid, bigint, bigint, bigint, bigint)');
        DB::statement('DROP FUNCTION IF EXISTS course_case_study_runtime_allows_item(bigint)');

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION enforce_course_item_completion_invariants()
            RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE pinned_version_id bigint;
            DECLARE item_version_id bigint;
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    RAISE EXCEPTION 'Course item completions are immutable.' USING ERRCODE = '23514';
                END IF;
                SELECT course_version_id INTO pinned_version_id
                FROM course_assignments WHERE id = NEW.course_assignment_id AND tenant_id = NEW.tenant_id;
                SELECT module.course_version_id INTO item_version_id
                FROM learning_items item
                JOIN course_modules module ON module.id = item.course_module_id
                WHERE item.id = NEW.learning_item_id;
                IF pinned_version_id IS NULL OR item_version_id IS DISTINCT FROM pinned_version_id THEN
                    RAISE EXCEPTION 'Completion item must belong to the assignment pinned Course Version.' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$
        SQL);
    }
};
