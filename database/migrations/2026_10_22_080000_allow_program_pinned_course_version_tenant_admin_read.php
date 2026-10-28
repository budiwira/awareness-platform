<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE POLICY course_versions_program_tenant_admin_select
            ON course_versions FOR SELECT
            USING (
                NULLIF(current_setting('app.role', true), '') = 'tenant_admin'
                AND EXISTS (
                    SELECT 1
                    FROM public.awareness_program_courses program_course
                    JOIN public.awareness_programs program
                      ON program.id = program_course.awareness_program_id
                     AND program.tenant_id = program_course.tenant_id
                    JOIN public.users actor
                      ON actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                     AND actor.tenant_id = program.tenant_id
                    WHERE program_course.course_version_id = course_versions.id
                      AND program.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                      AND actor.role = 'tenant_admin'
                      AND actor.is_active = true
                      AND actor.deleted_at IS NULL
                )
            )
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP POLICY IF EXISTS course_versions_program_tenant_admin_select ON course_versions');
    }
};
