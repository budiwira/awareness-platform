<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('DROP POLICY IF EXISTS case_studies_write_policy ON case_studies');
        DB::statement('DROP POLICY IF EXISTS case_studies_super_update ON case_studies');
        DB::statement('DROP POLICY IF EXISTS case_studies_super_delete ON case_studies');
        DB::statement('DROP POLICY IF EXISTS case_studies_select_policy ON case_studies');
        DB::statement(<<<'SQL'
            CREATE POLICY case_studies_legacy_select ON case_studies
            FOR SELECT USING (
                NULLIF(current_setting('app.role', true), '') = 'super_admin'
                OR EXISTS (
                    SELECT 1
                    FROM case_participations participation
                    WHERE participation.case_study_id = case_studies.id
                      AND participation.user_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                      AND participation.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                      AND NULLIF(current_setting('app.role', true), '') = 'user'
                )
            )
        SQL);

        DB::statement('DROP POLICY IF EXISTS case_scenes_write_policy ON case_scenes');
        DB::statement('DROP POLICY IF EXISTS case_scenes_super_update ON case_scenes');
        DB::statement('DROP POLICY IF EXISTS case_scenes_super_delete ON case_scenes');
        DB::statement('DROP POLICY IF EXISTS case_scenes_select_policy ON case_scenes');
        DB::statement(<<<'SQL'
            CREATE POLICY case_scenes_legacy_select ON case_scenes
            FOR SELECT USING (
                NULLIF(current_setting('app.role', true), '') = 'super_admin'
                OR EXISTS (
                    SELECT 1
                    FROM case_participations participation
                    WHERE participation.case_study_id = case_scenes.case_study_id
                      AND participation.user_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                      AND participation.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                      AND NULLIF(current_setting('app.role', true), '') = 'user'
                )
            )
        SQL);

        DB::statement('DROP POLICY IF EXISTS case_participations_tenant_isolation ON case_participations');
        DB::statement(<<<'SQL'
            CREATE POLICY case_participations_legacy_select ON case_participations
            FOR SELECT USING (
                (
                    user_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                    AND tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                    AND NULLIF(current_setting('app.role', true), '') = 'user'
                )
                OR (
                    tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                    AND NULLIF(current_setting('app.role', true), '') = 'tenant_admin'
                )
            )
        SQL);
        DB::statement(<<<'SQL'
            CREATE POLICY case_participations_legacy_complete ON case_participations
            FOR UPDATE
            USING (
                user_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                AND tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                AND NULLIF(current_setting('app.role', true), '') = 'user'
                AND status = 'in_progress'
            )
            WITH CHECK (
                user_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                AND tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                AND NULLIF(current_setting('app.role', true), '') = 'user'
                AND status = 'completed'
                AND score BETWEEN 0 AND 100
                AND decisions IS NOT NULL
                AND completed_at IS NOT NULL
            )
        SQL);

        DB::statement('REVOKE INSERT, UPDATE, DELETE ON case_studies FROM awareness_app');
        DB::statement('REVOKE INSERT, UPDATE, DELETE ON case_scenes FROM awareness_app');
        DB::statement('REVOKE INSERT, UPDATE, DELETE ON case_participations FROM awareness_app');
        DB::statement('GRANT SELECT ON case_studies, case_scenes, case_participations TO awareness_app');
        DB::statement('GRANT UPDATE (status, score, decisions, completed_at, updated_at) ON case_participations TO awareness_app');
        DB::statement('REVOKE USAGE, SELECT ON SEQUENCE case_studies_id_seq FROM awareness_app');
        DB::statement('REVOKE USAGE, SELECT ON SEQUENCE case_scenes_id_seq FROM awareness_app');
        DB::statement('REVOKE USAGE, SELECT ON SEQUENCE case_participations_id_seq FROM awareness_app');

        DB::statement('ALTER TABLE case_participations DROP CONSTRAINT case_participations_case_study_id_foreign');
        DB::statement('ALTER TABLE case_participations ADD CONSTRAINT case_participations_case_study_id_foreign FOREIGN KEY (case_study_id) REFERENCES case_studies (id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE case_participations DROP CONSTRAINT case_participations_user_id_foreign');
        DB::statement('ALTER TABLE case_participations ADD CONSTRAINT case_participations_user_id_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE case_scenes DROP CONSTRAINT case_scenes_case_study_id_foreign');
        DB::statement('ALTER TABLE case_scenes ADD CONSTRAINT case_scenes_case_study_id_foreign FOREIGN KEY (case_study_id) REFERENCES case_studies (id) ON DELETE RESTRICT');

        DB::statement(<<<'SQL'
            ALTER TABLE case_participations
            ADD CONSTRAINT case_participations_legacy_state_check CHECK (
                (
                    status = 'in_progress'
                    AND score IS NULL
                    AND decisions IS NULL
                    AND completed_at IS NULL
                )
                OR (
                    status = 'completed'
                    AND score BETWEEN 0 AND 100
                    AND decisions IS NOT NULL
                    AND completed_at IS NOT NULL
                )
            )
        SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE case_participations DROP CONSTRAINT IF EXISTS case_participations_legacy_state_check');

        DB::statement('ALTER TABLE case_participations DROP CONSTRAINT case_participations_case_study_id_foreign');
        DB::statement('ALTER TABLE case_participations ADD CONSTRAINT case_participations_case_study_id_foreign FOREIGN KEY (case_study_id) REFERENCES case_studies (id) ON DELETE CASCADE');
        DB::statement('ALTER TABLE case_participations DROP CONSTRAINT case_participations_user_id_foreign');
        DB::statement('ALTER TABLE case_participations ADD CONSTRAINT case_participations_user_id_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
        DB::statement('ALTER TABLE case_scenes DROP CONSTRAINT case_scenes_case_study_id_foreign');
        DB::statement('ALTER TABLE case_scenes ADD CONSTRAINT case_scenes_case_study_id_foreign FOREIGN KEY (case_study_id) REFERENCES case_studies (id) ON DELETE CASCADE');

        DB::statement('DROP POLICY IF EXISTS case_participations_legacy_complete ON case_participations');
        DB::statement('DROP POLICY IF EXISTS case_participations_legacy_select ON case_participations');
        DB::statement(<<<'SQL'
            CREATE POLICY case_participations_tenant_isolation ON case_participations
            FOR ALL
            USING (
                tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                OR user_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                OR NULLIF(current_setting('app.role', true), '') = 'super_admin'
            )
            WITH CHECK (
                tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                OR NULLIF(current_setting('app.role', true), '') = 'super_admin'
            )
        SQL);

        DB::statement('DROP POLICY IF EXISTS case_scenes_legacy_select ON case_scenes');
        DB::statement('CREATE POLICY case_scenes_select_policy ON case_scenes FOR SELECT USING (true)');
        DB::statement("CREATE POLICY case_scenes_write_policy ON case_scenes FOR ALL WITH CHECK (NULLIF(current_setting('app.role', true), '') = 'super_admin')");
        DB::statement("CREATE POLICY case_scenes_super_update ON case_scenes FOR UPDATE USING (NULLIF(current_setting('app.role', true), '') = 'super_admin') WITH CHECK (NULLIF(current_setting('app.role', true), '') = 'super_admin')");
        DB::statement("CREATE POLICY case_scenes_super_delete ON case_scenes FOR DELETE USING (NULLIF(current_setting('app.role', true), '') = 'super_admin')");

        DB::statement('DROP POLICY IF EXISTS case_studies_legacy_select ON case_studies');
        DB::statement("CREATE POLICY case_studies_select_policy ON case_studies FOR SELECT USING (is_active = true OR NULLIF(current_setting('app.role', true), '') = 'super_admin')");
        DB::statement("CREATE POLICY case_studies_write_policy ON case_studies FOR ALL WITH CHECK (NULLIF(current_setting('app.role', true), '') = 'super_admin')");
        DB::statement("CREATE POLICY case_studies_super_update ON case_studies FOR UPDATE USING (NULLIF(current_setting('app.role', true), '') = 'super_admin') WITH CHECK (NULLIF(current_setting('app.role', true), '') = 'super_admin')");
        DB::statement("CREATE POLICY case_studies_super_delete ON case_studies FOR DELETE USING (NULLIF(current_setting('app.role', true), '') = 'super_admin')");

        DB::statement('GRANT SELECT, INSERT, UPDATE, DELETE ON case_studies, case_scenes, case_participations TO awareness_app');
        DB::statement('GRANT USAGE, SELECT ON SEQUENCE case_studies_id_seq, case_scenes_id_seq, case_participations_id_seq TO awareness_app');
    }
};
