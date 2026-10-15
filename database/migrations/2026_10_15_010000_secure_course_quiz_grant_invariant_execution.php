<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->replaceInvariantFunction(securityDefiner: true);

        DB::statement('ALTER FUNCTION public.enforce_course_quiz_grant_invariants() OWNER TO CURRENT_USER');
        DB::statement('REVOKE ALL ON FUNCTION public.enforce_course_quiz_grant_invariants() FROM PUBLIC');
    }

    public function down(): void
    {
        $this->replaceInvariantFunction(securityDefiner: false);

        DB::statement('ALTER FUNCTION public.enforce_course_quiz_grant_invariants() RESET ALL');
        DB::statement('GRANT EXECUTE ON FUNCTION public.enforce_course_quiz_grant_invariants() TO PUBLIC');
    }

    private function replaceInvariantFunction(bool $securityDefiner): void
    {
        $security = $securityDefiner
            ? "SECURITY DEFINER\n            SET search_path = pg_catalog\n            SET row_security = off"
            : 'SECURITY INVOKER';

        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION public.enforce_course_quiz_grant_invariants()
            RETURNS trigger
            LANGUAGE plpgsql
            {$security}
            AS \$function\$
            DECLARE assignment_row public.course_assignments%ROWTYPE;
            DECLARE item_version bigint;
            DECLARE first_incomplete_required bigint;
            DECLARE base_limit integer;
            DECLARE attempts_used integer;
            DECLARE grants_used integer;
            BEGIN
                IF TG_OP <> 'INSERT' THEN
                    RAISE EXCEPTION 'Course Quiz attempt grants are append-only.' USING ERRCODE = '23514';
                END IF;

                SELECT * INTO assignment_row
                FROM public.course_assignments
                WHERE id = NEW.course_assignment_id;

                SELECT module.course_version_id INTO item_version
                FROM public.learning_items item
                JOIN public.course_modules module ON module.id = item.course_module_id
                WHERE item.id = NEW.learning_item_id AND item.type = 'quiz' AND item.is_required = true;

                SELECT item.id INTO first_incomplete_required
                FROM public.course_modules module
                JOIN public.learning_items item ON item.course_module_id = module.id
                LEFT JOIN public.course_item_completions completion
                  ON completion.course_assignment_id = assignment_row.id AND completion.learning_item_id = item.id
                WHERE module.course_version_id = assignment_row.course_version_id
                  AND item.is_required = true AND completion.id IS NULL
                ORDER BY module.position, item.position LIMIT 1;

                SELECT placement.base_attempt_limit INTO base_limit
                FROM public.quiz_placements placement
                WHERE placement.learning_item_id = NEW.learning_item_id;

                SELECT count(*) INTO attempts_used
                FROM public.quiz_attempts
                WHERE course_assignment_id = NEW.course_assignment_id
                  AND learning_item_id = NEW.learning_item_id
                  AND status IN ('submitted', 'expired');

                SELECT count(*) INTO grants_used
                FROM public.course_quiz_attempt_grants
                WHERE course_assignment_id = NEW.course_assignment_id
                  AND learning_item_id = NEW.learning_item_id;

                IF assignment_row.id IS NULL
                    OR assignment_row.tenant_id IS DISTINCT FROM NEW.tenant_id
                    OR assignment_row.status <> 'needs_attention'
                    OR assignment_row.course_version_id IS DISTINCT FROM item_version
                    OR first_incomplete_required IS DISTINCT FROM NEW.learning_item_id
                    OR base_limit IS NULL OR attempts_used < base_limit + grants_used
                    OR EXISTS (
                        SELECT 1
                        FROM public.course_item_completions
                        WHERE course_assignment_id = NEW.course_assignment_id
                          AND learning_item_id = NEW.learning_item_id
                    ) THEN
                    RAISE EXCEPTION 'Course Quiz attempt grant is not currently eligible.' USING ERRCODE = '23514';
                END IF;

                RETURN NEW;
            END;
            \$function\$
        SQL);
    }
};
