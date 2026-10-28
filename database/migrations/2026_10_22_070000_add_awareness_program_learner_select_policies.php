<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $activeLearner = <<<'SQL'
            NULLIF(current_setting('app.role', true), '') = 'user'
            AND EXISTS (
                SELECT 1
                FROM public.users learner
                WHERE learner.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                  AND learner.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                  AND learner.role = 'user'
                  AND learner.is_active = true
                  AND learner.deleted_at IS NULL
            )
        SQL;

        $tenantAdminCourseMutation = <<<'SQL'
            awareness_program_courses.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
            AND NULLIF(current_setting('app.role', true), '') = 'tenant_admin'
            AND EXISTS (
                SELECT 1
                FROM public.users actor
                WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                  AND actor.tenant_id = awareness_program_courses.tenant_id
                  AND actor.role = 'tenant_admin'
                  AND actor.is_active = true
                  AND actor.deleted_at IS NULL
            )
            AND EXISTS (
                SELECT 1
                FROM public.awareness_programs program
                WHERE program.id = awareness_program_courses.awareness_program_id
                  AND program.tenant_id = awareness_program_courses.tenant_id
            )
        SQL;

        DB::statement('DROP POLICY awareness_program_courses_insert ON awareness_program_courses');
        DB::statement('DROP POLICY awareness_program_courses_update ON awareness_program_courses');
        DB::statement('DROP POLICY awareness_program_courses_delete ON awareness_program_courses');
        DB::statement("CREATE POLICY awareness_program_courses_insert ON awareness_program_courses FOR INSERT WITH CHECK ({$tenantAdminCourseMutation})");
        DB::statement("CREATE POLICY awareness_program_courses_update ON awareness_program_courses FOR UPDATE USING ({$tenantAdminCourseMutation}) WITH CHECK ({$tenantAdminCourseMutation})");
        DB::statement("CREATE POLICY awareness_program_courses_delete ON awareness_program_courses FOR DELETE USING ({$tenantAdminCourseMutation})");

        DB::statement(<<<SQL
            CREATE POLICY awareness_programs_learner_select
            ON awareness_programs FOR SELECT
            USING (
                {$activeLearner}
                AND awareness_programs.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                AND EXISTS (
                    SELECT 1
                    FROM public.awareness_program_participants participant
                    WHERE participant.awareness_program_id = awareness_programs.id
                      AND participant.tenant_id = awareness_programs.tenant_id
                      AND participant.learner_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                )
            )
        SQL);
        DB::statement(<<<SQL
            CREATE POLICY awareness_program_courses_learner_select
            ON awareness_program_courses FOR SELECT
            USING (
                {$activeLearner}
                AND awareness_program_courses.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                AND EXISTS (
                    SELECT 1
                    FROM public.awareness_program_participants participant
                    WHERE participant.awareness_program_id = awareness_program_courses.awareness_program_id
                      AND participant.tenant_id = awareness_program_courses.tenant_id
                      AND participant.learner_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                )
            )
        SQL);
        DB::statement(<<<SQL
            CREATE POLICY awareness_program_participants_learner_select
            ON awareness_program_participants FOR SELECT
            USING (
                {$activeLearner}
                AND awareness_program_participants.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                AND awareness_program_participants.learner_id = NULLIF(current_setting('app.user_id', true), '')::bigint
            )
        SQL);
        DB::statement(<<<SQL
            CREATE POLICY awareness_program_resolutions_learner_select
            ON awareness_program_assignment_resolutions FOR SELECT
            USING (
                {$activeLearner}
                AND awareness_program_assignment_resolutions.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                AND awareness_program_assignment_resolutions.learner_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                AND EXISTS (
                    SELECT 1
                    FROM public.awareness_program_participants participant
                    WHERE participant.id = awareness_program_assignment_resolutions.awareness_program_participant_id
                      AND participant.tenant_id = awareness_program_assignment_resolutions.tenant_id
                      AND participant.awareness_program_id = awareness_program_assignment_resolutions.awareness_program_id
                      AND participant.learner_id = awareness_program_assignment_resolutions.learner_id
                )
            )
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP POLICY IF EXISTS awareness_program_resolutions_learner_select ON awareness_program_assignment_resolutions');
        DB::statement('DROP POLICY IF EXISTS awareness_program_participants_learner_select ON awareness_program_participants');
        DB::statement('DROP POLICY IF EXISTS awareness_program_courses_learner_select ON awareness_program_courses');
        DB::statement('DROP POLICY IF EXISTS awareness_programs_learner_select ON awareness_programs');

        $legacyCourseMutation = <<<'SQL'
            awareness_program_courses.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
            AND EXISTS (
                SELECT 1
                FROM public.awareness_programs program
                WHERE program.id = awareness_program_courses.awareness_program_id
                  AND program.tenant_id = awareness_program_courses.tenant_id
            )
        SQL;
        DB::statement('DROP POLICY awareness_program_courses_insert ON awareness_program_courses');
        DB::statement('DROP POLICY awareness_program_courses_update ON awareness_program_courses');
        DB::statement('DROP POLICY awareness_program_courses_delete ON awareness_program_courses');
        DB::statement("CREATE POLICY awareness_program_courses_insert ON awareness_program_courses FOR INSERT WITH CHECK ({$legacyCourseMutation})");
        DB::statement("CREATE POLICY awareness_program_courses_update ON awareness_program_courses FOR UPDATE USING ({$legacyCourseMutation}) WITH CHECK ({$legacyCourseMutation})");
        DB::statement("CREATE POLICY awareness_program_courses_delete ON awareness_program_courses FOR DELETE USING ({$legacyCourseMutation})");
    }
};
