<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $invalid = DB::selectOne(<<<'SQL'
            SELECT
                EXISTS (
                    SELECT 1
                    FROM quiz_attempts attempt
                    JOIN quiz_placements placement ON placement.learning_item_id = attempt.learning_item_id
                    WHERE attempt.course_assignment_id IS NOT NULL
                      AND attempt.status = 'submitted'
                      AND placement.purpose = 'pretest'
                    GROUP BY attempt.course_assignment_id, attempt.learning_item_id
                    HAVING COUNT(*) > 1
                ) AS repeated_pretest,
                EXISTS (
                    SELECT 1
                    FROM quiz_attempts attempt
                    JOIN quiz_placements placement ON placement.learning_item_id = attempt.learning_item_id
                    WHERE attempt.course_assignment_id IS NOT NULL
                      AND attempt.status = 'submitted'
                      AND placement.purpose = 'posttest'
                    GROUP BY attempt.course_assignment_id, attempt.learning_item_id
                    HAVING COUNT(*) > 3
                ) AS excessive_posttest
        SQL);
        if ($invalid->repeated_pretest || $invalid->excessive_posttest) {
            throw new RuntimeException('Existing Course awareness attempts violate the one-baseline or three-posttest invariant.');
        }

        $this->installAttemptInvariant();
        $this->installGrantInvariant(true);
    }

    public function down(): void
    {
        $this->installGenericAttemptInvariant();
        $this->installGrantInvariant(false);
    }

    private function installAttemptInvariant(): void
    {
        $immutableIdentity = Schema::hasColumn('quiz_attempts', 'module_assignment_id')
            && Schema::hasColumn('quiz_attempts', 'assessment_purpose')
            ? '(OLD.quiz_id, OLD.user_id, OLD.tenant_id, OLD.module_assignment_id, OLD.assessment_purpose, OLD.course_assignment_id, OLD.learning_item_id, OLD.attempt_number) IS DISTINCT FROM (NEW.quiz_id, NEW.user_id, NEW.tenant_id, NEW.module_assignment_id, NEW.assessment_purpose, NEW.course_assignment_id, NEW.learning_item_id, NEW.attempt_number)'
            : '(OLD.quiz_id, OLD.user_id, OLD.tenant_id, OLD.course_assignment_id, OLD.learning_item_id, OLD.attempt_number) IS DISTINCT FROM (NEW.quiz_id, NEW.user_id, NEW.tenant_id, NEW.course_assignment_id, NEW.learning_item_id, NEW.attempt_number)';
        $sql = <<<'SQL'
            CREATE OR REPLACE FUNCTION enforce_course_quiz_attempt_invariants()
            RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE assignment_tenant uuid;
            DECLARE assignment_learner bigint;
            DECLARE assignment_version bigint;
            DECLARE item_version bigint;
            DECLARE placed_quiz bigint;
            DECLARE placement_purpose text;
            DECLARE submitted_count integer;
            DECLARE latest_failed_at timestamptz;
            DECLARE already_passed boolean;
            BEGIN
                IF TG_OP = 'UPDATE' AND __IMMUTABLE_IDENTITY__ THEN
                    RAISE EXCEPTION 'Quiz attempt ownership and numbering are immutable.' USING ERRCODE = '23514';
                END IF;

                IF TG_OP = 'UPDATE' AND OLD.course_assignment_id IS NOT NULL
                   AND OLD.status IN ('submitted', 'expired')
                   AND (OLD.status, OLD.started_at, OLD.deadline_at, OLD.submitted_at, OLD.score, OLD.passed, OLD.answers, OLD.question_order, OLD.option_orders)
                       IS DISTINCT FROM
                       (NEW.status, NEW.started_at, NEW.deadline_at, NEW.submitted_at, NEW.score, NEW.passed, NEW.answers, NEW.question_order, NEW.option_orders) THEN
                    RAISE EXCEPTION 'Terminal Course Quiz attempts are immutable.' USING ERRCODE = '23514';
                END IF;

                IF NEW.course_assignment_id IS NULL THEN
                    RETURN NEW;
                END IF;

                SELECT tenant_id, learner_id, course_version_id
                INTO assignment_tenant, assignment_learner, assignment_version
                FROM course_assignments WHERE id = NEW.course_assignment_id FOR UPDATE;
                SELECT module.course_version_id INTO item_version
                FROM learning_items item JOIN course_modules module ON module.id = item.course_module_id
                WHERE item.id = NEW.learning_item_id AND item.type = 'quiz';
                SELECT quiz_id, purpose INTO placed_quiz, placement_purpose
                FROM quiz_placements WHERE learning_item_id = NEW.learning_item_id;

                IF assignment_tenant IS DISTINCT FROM NEW.tenant_id
                    OR assignment_learner IS DISTINCT FROM NEW.user_id
                    OR assignment_version IS DISTINCT FROM item_version
                    OR placed_quiz IS DISTINCT FROM NEW.quiz_id
                    OR NOT EXISTS (SELECT 1 FROM quizzes quiz WHERE quiz.id = NEW.quiz_id AND quiz.course_version_id = assignment_version) THEN
                    RAISE EXCEPTION 'Course Quiz attempt linkage is invalid.' USING ERRCODE = '23514';
                END IF;

                IF placement_purpose IN ('pretest', 'posttest') THEN
                    SELECT COUNT(*), COALESCE(bool_or(attempt.passed), false)
                    INTO submitted_count, already_passed
                    FROM quiz_attempts attempt
                    WHERE attempt.course_assignment_id = NEW.course_assignment_id
                      AND attempt.learning_item_id = NEW.learning_item_id
                      AND attempt.status = 'submitted'
                      AND attempt.id <> NEW.id;

                    IF placement_purpose = 'pretest'
                       AND submitted_count > 0
                       AND (TG_OP = 'INSERT' OR NEW.status = 'submitted') THEN
                        RAISE EXCEPTION 'Course Pretest baseline may be submitted only once.' USING ERRCODE = '23514';
                    END IF;

                    IF placement_purpose = 'posttest' THEN
                        IF already_passed AND (TG_OP = 'INSERT' OR NEW.status = 'submitted') THEN
                            RAISE EXCEPTION 'Course Posttest is already passed.' USING ERRCODE = '23514';
                        END IF;
                        IF submitted_count >= 3 AND (TG_OP = 'INSERT' OR NEW.status = 'submitted') THEN
                            RAISE EXCEPTION 'Course Posttest permits at most three submissions.' USING ERRCODE = '23514';
                        END IF;

                        IF TG_OP = 'INSERT' AND NEW.status IN ('in_progress', 'submitted') THEN
                            SELECT attempt.submitted_at INTO latest_failed_at
                            FROM quiz_attempts attempt
                            WHERE attempt.course_assignment_id = NEW.course_assignment_id
                              AND attempt.learning_item_id = NEW.learning_item_id
                              AND attempt.status = 'submitted'
                              AND attempt.passed = false
                            ORDER BY attempt.submitted_at DESC, attempt.id DESC
                            LIMIT 1;
                            IF latest_failed_at IS NOT NULL
                               AND latest_failed_at + INTERVAL '2 hours' > CURRENT_TIMESTAMP THEN
                                RAISE EXCEPTION 'Course Posttest retry cooldown is active.' USING ERRCODE = '23514';
                            END IF;
                        END IF;
                    END IF;
                END IF;

                RETURN NEW;
            END;
            $$
        SQL;
        DB::statement(str_replace('__IMMUTABLE_IDENTITY__', $immutableIdentity, $sql));
    }

    private function installGenericAttemptInvariant(): void
    {
        $immutableIdentity = Schema::hasColumn('quiz_attempts', 'module_assignment_id')
            && Schema::hasColumn('quiz_attempts', 'assessment_purpose')
            ? '(OLD.quiz_id, OLD.user_id, OLD.tenant_id, OLD.module_assignment_id, OLD.assessment_purpose, OLD.course_assignment_id, OLD.learning_item_id, OLD.attempt_number) IS DISTINCT FROM (NEW.quiz_id, NEW.user_id, NEW.tenant_id, NEW.module_assignment_id, NEW.assessment_purpose, NEW.course_assignment_id, NEW.learning_item_id, NEW.attempt_number)'
            : '(OLD.quiz_id, OLD.user_id, OLD.tenant_id, OLD.course_assignment_id, OLD.learning_item_id, OLD.attempt_number) IS DISTINCT FROM (NEW.quiz_id, NEW.user_id, NEW.tenant_id, NEW.course_assignment_id, NEW.learning_item_id, NEW.attempt_number)';
        $sql = <<<'SQL'
            CREATE OR REPLACE FUNCTION enforce_course_quiz_attempt_invariants()
            RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE assignment_tenant uuid;
            DECLARE assignment_learner bigint;
            DECLARE assignment_version bigint;
            DECLARE item_version bigint;
            DECLARE placed_quiz bigint;
            BEGIN
                IF TG_OP = 'UPDATE' AND __IMMUTABLE_IDENTITY__ THEN
                    RAISE EXCEPTION 'Quiz attempt ownership and numbering are immutable.' USING ERRCODE = '23514';
                END IF;
                IF NEW.course_assignment_id IS NULL THEN RETURN NEW; END IF;
                SELECT tenant_id, learner_id, course_version_id INTO assignment_tenant, assignment_learner, assignment_version
                FROM course_assignments WHERE id = NEW.course_assignment_id;
                SELECT module.course_version_id INTO item_version FROM learning_items item
                JOIN course_modules module ON module.id = item.course_module_id
                WHERE item.id = NEW.learning_item_id AND item.type = 'quiz';
                SELECT quiz_id INTO placed_quiz FROM quiz_placements WHERE learning_item_id = NEW.learning_item_id;
                IF assignment_tenant IS DISTINCT FROM NEW.tenant_id OR assignment_learner IS DISTINCT FROM NEW.user_id
                    OR assignment_version IS DISTINCT FROM item_version OR placed_quiz IS DISTINCT FROM NEW.quiz_id
                    OR NOT EXISTS (SELECT 1 FROM quizzes quiz WHERE quiz.id = NEW.quiz_id AND quiz.course_version_id = assignment_version) THEN
                    RAISE EXCEPTION 'Course Quiz attempt linkage is invalid.' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$
        SQL;
        DB::statement(str_replace('__IMMUTABLE_IDENTITY__', $immutableIdentity, $sql));
    }

    private function installGrantInvariant(bool $blockAwareness): void
    {
        $awarenessGuard = $blockAwareness
            ? "OR placement_purpose IN ('pretest', 'posttest')"
            : '';
        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION public.enforce_course_quiz_grant_invariants()
            RETURNS trigger
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog
            SET row_security = off
            AS \$function\$
            DECLARE assignment_row public.course_assignments%ROWTYPE;
            DECLARE item_version bigint;
            DECLARE first_incomplete_required bigint;
            DECLARE base_limit integer;
            DECLARE placement_purpose text;
            DECLARE attempts_used integer;
            DECLARE grants_used integer;
            BEGIN
                IF TG_OP <> 'INSERT' THEN
                    RAISE EXCEPTION 'Course Quiz attempt grants are append-only.' USING ERRCODE = '23514';
                END IF;
                SELECT * INTO assignment_row FROM public.course_assignments WHERE id = NEW.course_assignment_id;
                SELECT module.course_version_id INTO item_version
                FROM public.learning_items item JOIN public.course_modules module ON module.id = item.course_module_id
                WHERE item.id = NEW.learning_item_id AND item.type = 'quiz' AND item.is_required = true;
                SELECT item.id INTO first_incomplete_required
                FROM public.course_modules module JOIN public.learning_items item ON item.course_module_id = module.id
                LEFT JOIN public.course_item_completions completion ON completion.course_assignment_id = assignment_row.id AND completion.learning_item_id = item.id
                WHERE module.course_version_id = assignment_row.course_version_id AND item.is_required = true AND completion.id IS NULL
                ORDER BY module.position, item.position LIMIT 1;
                SELECT placement.base_attempt_limit, placement.purpose INTO base_limit, placement_purpose
                FROM public.quiz_placements placement WHERE placement.learning_item_id = NEW.learning_item_id;
                SELECT count(*) INTO attempts_used FROM public.quiz_attempts
                WHERE course_assignment_id = NEW.course_assignment_id AND learning_item_id = NEW.learning_item_id
                  AND status IN ('submitted', 'expired');
                SELECT count(*) INTO grants_used FROM public.course_quiz_attempt_grants
                WHERE course_assignment_id = NEW.course_assignment_id AND learning_item_id = NEW.learning_item_id;
                IF assignment_row.id IS NULL OR assignment_row.tenant_id IS DISTINCT FROM NEW.tenant_id
                    OR assignment_row.status <> 'needs_attention' OR assignment_row.course_version_id IS DISTINCT FROM item_version
                    OR first_incomplete_required IS DISTINCT FROM NEW.learning_item_id OR base_limit IS NULL
                    OR attempts_used < base_limit + grants_used {$awarenessGuard}
                    OR EXISTS (SELECT 1 FROM public.course_item_completions WHERE course_assignment_id = NEW.course_assignment_id AND learning_item_id = NEW.learning_item_id) THEN
                    RAISE EXCEPTION 'Course Quiz attempt grant is not currently eligible.' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            \$function\$
        SQL);
        DB::statement('ALTER FUNCTION public.enforce_course_quiz_grant_invariants() OWNER TO CURRENT_USER');
        DB::statement('REVOKE ALL ON FUNCTION public.enforce_course_quiz_grant_invariants() FROM PUBLIC');
    }
};
