<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE POLICY quiz_placements_tenant_reporting_select ON quiz_placements
            FOR SELECT USING (
                NULLIF(current_setting('app.role', true), '') = 'tenant_admin'
                AND EXISTS (
                    SELECT 1
                    FROM users actor
                    WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                      AND actor.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                      AND actor.role = 'tenant_admin'
                      AND actor.is_active = true
                      AND actor.deleted_at IS NULL
                )
                AND EXISTS (
                    SELECT 1
                    FROM learning_items item
                    JOIN course_modules module ON module.id = item.course_module_id
                    JOIN course_assignments assignment ON assignment.course_version_id = module.course_version_id
                    WHERE item.id = quiz_placements.learning_item_id
                      AND assignment.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                )
            )
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP POLICY IF EXISTS quiz_placements_tenant_reporting_select ON quiz_placements');
    }
};
