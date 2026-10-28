<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE POLICY course_modules_assigned_tenant_admin_select ON course_modules
            FOR SELECT USING (
                NULLIF(current_setting('app.role', true), '') = 'tenant_admin'
                AND EXISTS (
                    SELECT 1
                    FROM course_assignments assignment
                    WHERE assignment.course_version_id = course_modules.course_version_id
                      AND assignment.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                )
            )
        SQL);

        DB::statement(<<<'SQL'
            CREATE POLICY learning_items_assigned_tenant_admin_select ON learning_items
            FOR SELECT USING (
                NULLIF(current_setting('app.role', true), '') = 'tenant_admin'
                AND EXISTS (
                    SELECT 1
                    FROM course_modules module
                    JOIN course_assignments assignment ON assignment.course_version_id = module.course_version_id
                    WHERE module.id = learning_items.course_module_id
                      AND assignment.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                )
            )
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP POLICY IF EXISTS learning_items_assigned_tenant_admin_select ON learning_items');
        DB::statement('DROP POLICY IF EXISTS course_modules_assigned_tenant_admin_select ON course_modules');
    }
};
