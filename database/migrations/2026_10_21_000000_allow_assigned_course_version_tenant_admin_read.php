<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE POLICY course_versions_assigned_tenant_admin_select ON course_versions
            FOR SELECT USING (
                NULLIF(current_setting('app.role', true), '') = 'tenant_admin'
                AND EXISTS (
                    SELECT 1
                    FROM course_assignments assignment
                    WHERE assignment.course_version_id = course_versions.id
                      AND assignment.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                )
            )
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP POLICY IF EXISTS course_versions_assigned_tenant_admin_select ON course_versions');
    }
};
