<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('GRANT SELECT (id, is_active, status, lifecycle_state, current_published_version_id) ON ctf_challenges TO awareness_ctf_grader');
        DB::statement('GRANT SELECT ON ctf_solves TO awareness_ctf_grader');
        DB::statement('GRANT INSERT (tenant_id, actor_user_id, action, subject_type, subject_id, properties, created_at) ON audit_logs TO awareness_ctf_grader');
        DB::statement('GRANT USAGE, SELECT ON SEQUENCE audit_logs_id_seq TO awareness_ctf_grader');

        DB::statement('DROP POLICY IF EXISTS ctf_solves_grader_select ON ctf_solves');
        DB::statement(<<<'SQL'
            CREATE POLICY ctf_solves_grader_select ON ctf_solves
            FOR SELECT TO awareness_ctf_grader
            USING (
                tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                AND user_id = NULLIF(current_setting('app.user_id', true), '')::bigint
            )
            SQL);

        DB::statement('DROP POLICY IF EXISTS audit_logs_ctf_grader_insert ON audit_logs');
        DB::statement(<<<'SQL'
            CREATE POLICY audit_logs_ctf_grader_insert ON audit_logs
            AS RESTRICTIVE
            FOR INSERT TO awareness_ctf_grader
            WITH CHECK (
                tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                AND actor_user_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                AND action = 'ctf.result.created'
                AND subject_type = 'App\Models\CtfSolve'
                AND subject_id IS NOT NULL
            )
            SQL);

        DB::statement('REVOKE SELECT, UPDATE, DELETE ON audit_logs FROM awareness_ctf_grader');
        DB::statement('REVOKE UPDATE, DELETE ON ctf_attempts, ctf_solves FROM awareness_ctf_grader');
    }

    public function down(): void
    {
        DB::statement('DROP POLICY IF EXISTS audit_logs_ctf_grader_insert ON audit_logs');
        DB::statement('DROP POLICY IF EXISTS ctf_solves_grader_select ON ctf_solves');
        DB::statement('REVOKE ALL ON audit_logs FROM awareness_ctf_grader');
        DB::statement('REVOKE ALL ON SEQUENCE audit_logs_id_seq FROM awareness_ctf_grader');
        DB::statement('REVOKE SELECT ON ctf_solves FROM awareness_ctf_grader');
        DB::statement('REVOKE SELECT (id, is_active, status, lifecycle_state, current_published_version_id) ON ctf_challenges FROM awareness_ctf_grader');
    }
};
