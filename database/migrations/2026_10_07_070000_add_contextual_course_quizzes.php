<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $invalidQuestions = DB::table('quiz_questions')
            ->whereRaw("btrim(question) = ''")
            ->orWhereRaw("jsonb_typeof(options) <> 'array'")
            ->orWhereRaw('jsonb_array_length(options) < 2')
            ->orWhereRaw('correct_index < 0 OR correct_index >= jsonb_array_length(options)')
            ->count();

        if ($invalidQuestions > 0) {
            throw new RuntimeException("Course Quiz migration blocked: {$invalidQuestions} existing Quiz Questions violate required invariants.");
        }

        Schema::table('quizzes', function (Blueprint $table) {
            $table->unsignedBigInteger('training_module_id')->nullable()->change();
            $table->foreignId('course_version_id')->nullable()->after('training_module_id')
                ->constrained('course_versions')->cascadeOnDelete();
            $table->unique(['course_version_id', 'id']);
        });
        DB::statement('ALTER TABLE quizzes ALTER COLUMN purpose DROP NOT NULL');
        DB::statement(<<<'SQL'
            ALTER TABLE quizzes
            ADD CONSTRAINT quizzes_owner_check
            CHECK (
                (training_module_id IS NOT NULL AND course_version_id IS NULL AND purpose IS NOT NULL)
                OR
                (training_module_id IS NULL AND course_version_id IS NOT NULL AND purpose IS NULL)
            )
        SQL);

        DB::statement('DROP INDEX IF EXISTS quizzes_one_pretest_per_module');
        DB::statement('DROP INDEX IF EXISTS quizzes_one_posttest_per_module');
        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX quizzes_one_pretest_per_module
            ON quizzes (training_module_id)
            WHERE training_module_id IS NOT NULL AND purpose = 'pretest'
        SQL);
        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX quizzes_one_posttest_per_module
            ON quizzes (training_module_id)
            WHERE training_module_id IS NOT NULL AND purpose = 'posttest'
        SQL);

        Schema::table('quiz_questions', function (Blueprint $table) {
            $table->unsignedInteger('position')->nullable()->after('quiz_id');
        });
        DB::statement(<<<'SQL'
            WITH ranked AS (
                SELECT id, row_number() OVER (PARTITION BY quiz_id ORDER BY id) AS position
                FROM quiz_questions
            )
            UPDATE quiz_questions AS question
            SET position = ranked.position
            FROM ranked
            WHERE ranked.id = question.id
        SQL);
        DB::statement('ALTER TABLE quiz_questions ALTER COLUMN position SET NOT NULL');
        DB::statement('ALTER TABLE quiz_questions ADD CONSTRAINT quiz_questions_position_check CHECK (position > 0)');
        DB::statement("ALTER TABLE quiz_questions ADD CONSTRAINT quiz_questions_question_check CHECK (btrim(question) <> '')");
        DB::statement(<<<'SQL'
            ALTER TABLE quiz_questions
            ADD CONSTRAINT quiz_questions_options_check
            CHECK (jsonb_typeof(options) = 'array' AND jsonb_array_length(options) >= 2)
        SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE quiz_questions
            ADD CONSTRAINT quiz_questions_correct_index_check
            CHECK (correct_index >= 0 AND correct_index < jsonb_array_length(options))
        SQL);
        DB::statement('ALTER TABLE quiz_questions ADD CONSTRAINT quiz_questions_position_unique UNIQUE (quiz_id, position)');

        Schema::create('quiz_placements', function (Blueprint $table) {
            $table->foreignId('learning_item_id')->primary()->constrained('learning_items')->cascadeOnDelete();
            $table->foreignId('quiz_id')->unique()->constrained('quizzes')->cascadeOnDelete();
            $table->string('purpose', 30);
            $table->unsignedInteger('base_attempt_limit');
            $table->text('learner_instructions')->nullable();
            $table->timestamps();
        });
        DB::statement("ALTER TABLE quiz_placements ADD CONSTRAINT quiz_placements_purpose_check CHECK (purpose IN ('pretest', 'knowledge_check', 'module_quiz', 'posttest'))");
        DB::statement('ALTER TABLE quiz_placements ADD CONSTRAINT quiz_placements_attempt_limit_check CHECK (base_attempt_limit BETWEEN 1 AND 100)');

        $this->addQuizIntegrityTriggers();
        $this->addExactSubtypeTriggers();
        $this->replaceQuizRlsPolicies();
        $this->addPlacementRlsPolicy();
    }

    private function addQuizIntegrityTriggers(): void
    {
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_protected_quiz_mutation()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            DECLARE
                version_state varchar(20);
            BEGIN
                IF TG_OP = 'UPDATE'
                    AND OLD.course_version_id IS DISTINCT FROM NEW.course_version_id THEN
                    RAISE EXCEPTION 'Course Quiz version ownership cannot be changed after creation.' USING ERRCODE = '23514';
                END IF;

                IF TG_OP IN ('UPDATE', 'DELETE') THEN
                    IF OLD.course_version_id IS NOT NULL THEN
                        SELECT state INTO version_state FROM course_versions WHERE id = OLD.course_version_id;
                        IF version_state = 'published' THEN
                            RAISE EXCEPTION 'Published Course Quizzes are immutable.' USING ERRCODE = '23514';
                        END IF;
                    END IF;

                    IF EXISTS (
                        SELECT 1 FROM quiz_attempts
                        WHERE quiz_id = OLD.id AND status IN ('submitted', 'expired')
                    ) THEN
                        RAISE EXCEPTION 'Quizzes with terminal attempts are immutable.' USING ERRCODE = '23514';
                    END IF;
                END IF;

                IF TG_OP IN ('INSERT', 'UPDATE') AND NEW.course_version_id IS NOT NULL THEN
                    SELECT state INTO version_state FROM course_versions WHERE id = NEW.course_version_id;
                    IF version_state = 'published' THEN
                        RAISE EXCEPTION 'Quizzes cannot be added to or moved into published Course Versions.' USING ERRCODE = '23514';
                    END IF;
                END IF;

                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END;
            $$
        SQL);
        DB::statement(<<<'SQL'
            CREATE TRIGGER quizzes_protected_immutable
            BEFORE INSERT OR UPDATE OR DELETE ON quizzes
            FOR EACH ROW EXECUTE FUNCTION prevent_protected_quiz_mutation()
        SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_protected_quiz_question_mutation()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            DECLARE
                related_quiz_id bigint;
                related_course_version_id bigint;
                version_state varchar(20);
            BEGIN
                IF TG_OP IN ('UPDATE', 'DELETE') THEN
                    related_quiz_id := OLD.quiz_id;
                    SELECT course_version_id INTO related_course_version_id FROM quizzes WHERE id = related_quiz_id;
                    IF related_course_version_id IS NOT NULL THEN
                        SELECT state INTO version_state FROM course_versions WHERE id = related_course_version_id;
                        IF version_state = 'published' THEN
                            RAISE EXCEPTION 'Questions in published Course Quizzes are immutable.' USING ERRCODE = '23514';
                        END IF;
                    END IF;

                    IF EXISTS (
                        SELECT 1 FROM quiz_attempts
                        WHERE quiz_id = related_quiz_id AND status IN ('submitted', 'expired')
                    ) THEN
                        RAISE EXCEPTION 'Questions belonging to Quizzes with terminal attempts are immutable.' USING ERRCODE = '23514';
                    END IF;
                END IF;

                IF TG_OP IN ('INSERT', 'UPDATE') THEN
                    related_quiz_id := NEW.quiz_id;
                    SELECT course_version_id INTO related_course_version_id FROM quizzes WHERE id = related_quiz_id;
                    IF related_course_version_id IS NOT NULL THEN
                        SELECT state INTO version_state FROM course_versions WHERE id = related_course_version_id;
                        IF version_state = 'published' THEN
                            RAISE EXCEPTION 'Questions cannot be added to or moved into published Course Quizzes.' USING ERRCODE = '23514';
                        END IF;
                    END IF;

                    IF EXISTS (
                        SELECT 1 FROM quiz_attempts
                        WHERE quiz_id = related_quiz_id AND status IN ('submitted', 'expired')
                    ) THEN
                        RAISE EXCEPTION 'Questions cannot be added to Quizzes with terminal attempts.' USING ERRCODE = '23514';
                    END IF;
                END IF;

                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END;
            $$
        SQL);
        DB::statement(<<<'SQL'
            CREATE TRIGGER quiz_questions_protected_immutable
            BEFORE INSERT OR UPDATE OR DELETE ON quiz_questions
            FOR EACH ROW EXECUTE FUNCTION prevent_protected_quiz_question_mutation()
        SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION enforce_quiz_placement_version()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            DECLARE
                item_version_id bigint;
                quiz_version_id bigint;
                version_state varchar(20);
            BEGIN
                IF TG_OP IN ('UPDATE', 'DELETE') THEN
                    SELECT module.course_version_id INTO item_version_id
                    FROM learning_items AS item
                    JOIN course_modules AS module ON module.id = item.course_module_id
                    WHERE item.id = OLD.learning_item_id;
                    SELECT state INTO version_state FROM course_versions WHERE id = item_version_id;
                    IF version_state = 'published' THEN
                        RAISE EXCEPTION 'Quiz placements in published Course Versions are immutable.' USING ERRCODE = '23514';
                    END IF;
                END IF;

                IF TG_OP IN ('INSERT', 'UPDATE') THEN
                    SELECT module.course_version_id INTO item_version_id
                    FROM learning_items AS item
                    JOIN course_modules AS module ON module.id = item.course_module_id
                    WHERE item.id = NEW.learning_item_id;
                    SELECT course_version_id INTO quiz_version_id FROM quizzes WHERE id = NEW.quiz_id;

                    IF quiz_version_id IS NULL OR quiz_version_id <> item_version_id THEN
                        RAISE EXCEPTION 'Quiz placement and Quiz must belong to the same Course Version.' USING ERRCODE = '23514';
                    END IF;

                    SELECT state INTO version_state FROM course_versions WHERE id = item_version_id;
                    IF version_state = 'published' THEN
                        RAISE EXCEPTION 'Quiz placements cannot be added to or moved into published Course Versions.' USING ERRCODE = '23514';
                    END IF;
                END IF;

                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END;
            $$
        SQL);
        DB::statement(<<<'SQL'
            CREATE TRIGGER quiz_placements_version_and_immutability
            BEFORE INSERT OR UPDATE OR DELETE ON quiz_placements
            FOR EACH ROW EXECUTE FUNCTION enforce_quiz_placement_version()
        SQL);
    }

    private function addExactSubtypeTriggers(): void
    {
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION enforce_learning_item_exact_subtype()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            DECLARE
                item_id bigint;
                item_type varchar(20);
                article_count integer;
                video_count integer;
                quiz_count integer;
            BEGIN
                IF TG_TABLE_NAME = 'learning_items' THEN
                    item_id := CASE WHEN TG_OP = 'DELETE' THEN OLD.id ELSE NEW.id END;
                ELSE
                    item_id := CASE WHEN TG_OP = 'DELETE' THEN OLD.learning_item_id ELSE NEW.learning_item_id END;
                END IF;

                SELECT type INTO item_type FROM learning_items WHERE id = item_id;
                IF item_type IS NULL THEN
                    RETURN NULL;
                END IF;

                SELECT count(*) INTO article_count FROM article_contents WHERE learning_item_id = item_id;
                SELECT count(*) INTO video_count FROM video_contents WHERE learning_item_id = item_id;
                SELECT count(*) INTO quiz_count FROM quiz_placements WHERE learning_item_id = item_id;

                IF article_count + video_count + quiz_count <> 1
                    OR (item_type = 'article' AND article_count <> 1)
                    OR (item_type = 'video' AND video_count <> 1)
                    OR (item_type = 'quiz' AND quiz_count <> 1) THEN
                    RAISE EXCEPTION 'Learning Item must have exactly one matching subtype.' USING ERRCODE = '23514';
                END IF;

                RETURN NULL;
            END;
            $$
        SQL);

        foreach (['learning_items', 'article_contents', 'video_contents', 'quiz_placements'] as $table) {
            DB::statement(<<<SQL
                CREATE CONSTRAINT TRIGGER {$table}_exact_learning_item_subtype
                AFTER INSERT OR UPDATE OR DELETE ON {$table}
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION enforce_learning_item_exact_subtype()
            SQL);
        }

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION enforce_course_quiz_exact_placement()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            DECLARE
                related_quiz_id bigint;
                owner_version_id bigint;
                placement_count integer;
            BEGIN
                IF TG_TABLE_NAME = 'quizzes' THEN
                    related_quiz_id := CASE WHEN TG_OP = 'DELETE' THEN OLD.id ELSE NEW.id END;
                ELSE
                    related_quiz_id := CASE WHEN TG_OP = 'DELETE' THEN OLD.quiz_id ELSE NEW.quiz_id END;
                END IF;

                SELECT course_version_id INTO owner_version_id FROM quizzes WHERE id = related_quiz_id;
                IF NOT FOUND THEN
                    RETURN NULL;
                END IF;

                SELECT count(*) INTO placement_count FROM quiz_placements WHERE quiz_id = related_quiz_id;
                IF (owner_version_id IS NOT NULL AND placement_count <> 1)
                    OR (owner_version_id IS NULL AND placement_count <> 0) THEN
                    RAISE EXCEPTION 'Course Quiz must have exactly one placement and legacy Quiz must have none.' USING ERRCODE = '23514';
                END IF;

                RETURN NULL;
            END;
            $$
        SQL);
        DB::statement(<<<'SQL'
            CREATE CONSTRAINT TRIGGER quizzes_exact_course_placement
            AFTER INSERT OR UPDATE OR DELETE ON quizzes
            DEFERRABLE INITIALLY DEFERRED
            FOR EACH ROW EXECUTE FUNCTION enforce_course_quiz_exact_placement()
        SQL);
        DB::statement(<<<'SQL'
            CREATE CONSTRAINT TRIGGER quiz_placements_exact_course_placement
            AFTER INSERT OR UPDATE OR DELETE ON quiz_placements
            DEFERRABLE INITIALLY DEFERRED
            FOR EACH ROW EXECUTE FUNCTION enforce_course_quiz_exact_placement()
        SQL);
    }

    private function replaceQuizRlsPolicies(): void
    {
        DB::statement('DROP POLICY IF EXISTS quizzes_select_policy ON quizzes');
        DB::statement('DROP POLICY IF EXISTS quizzes_write_policy ON quizzes');
        DB::statement(<<<'SQL'
            CREATE POLICY quizzes_select_policy ON quizzes
            FOR SELECT USING (
                (
                    NULLIF(current_setting('app.role', true), '') = 'super_admin'
                    AND EXISTS (
                        SELECT 1 FROM users AS actor
                        WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                          AND actor.role = 'super_admin' AND actor.is_active = true AND actor.deleted_at IS NULL
                    )
                )
                OR
                (
                    course_version_id IS NULL
                    AND training_module_id IS NOT NULL
                    AND is_active = true
                    AND EXISTS (
                        SELECT 1 FROM module_assignments AS assignment
                        WHERE assignment.training_module_id = quizzes.training_module_id
                          AND assignment.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                          AND (
                              assignment.user_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                              OR NULLIF(current_setting('app.role', true), '') = 'tenant_admin'
                          )
                    )
                )
            )
        SQL);
        DB::statement(<<<'SQL'
            CREATE POLICY quizzes_write_policy ON quizzes
            FOR ALL
            USING (
                NULLIF(current_setting('app.role', true), '') = 'super_admin'
                AND EXISTS (
                    SELECT 1 FROM users AS actor
                    WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                      AND actor.role = 'super_admin' AND actor.is_active = true AND actor.deleted_at IS NULL
                )
            )
            WITH CHECK (
                NULLIF(current_setting('app.role', true), '') = 'super_admin'
                AND EXISTS (
                    SELECT 1 FROM users AS actor
                    WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                      AND actor.role = 'super_admin' AND actor.is_active = true AND actor.deleted_at IS NULL
                )
            )
        SQL);

        DB::statement('DROP POLICY IF EXISTS quiz_questions_select_policy ON quiz_questions');
        DB::statement('DROP POLICY IF EXISTS quiz_questions_write_policy ON quiz_questions');
        DB::statement(<<<'SQL'
            CREATE POLICY quiz_questions_select_policy ON quiz_questions
            FOR SELECT USING (
                (
                    NULLIF(current_setting('app.role', true), '') = 'super_admin'
                    AND EXISTS (
                        SELECT 1 FROM users AS actor
                        WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                          AND actor.role = 'super_admin' AND actor.is_active = true AND actor.deleted_at IS NULL
                    )
                )
                OR
                (
                    NULLIF(current_setting('app.role', true), '') = 'user'
                    AND EXISTS (
                        SELECT 1
                        FROM quizzes AS quiz
                        JOIN module_assignments AS assignment
                          ON assignment.training_module_id = quiz.training_module_id
                        WHERE quiz.id = quiz_questions.quiz_id
                          AND quiz.course_version_id IS NULL
                          AND quiz.is_active = true
                          AND assignment.user_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                          AND assignment.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                          AND assignment.status IN ('assigned', 'in_progress', 'completed')
                    )
                )
            )
        SQL);
        DB::statement(<<<'SQL'
            CREATE POLICY quiz_questions_write_policy ON quiz_questions
            FOR ALL
            USING (
                NULLIF(current_setting('app.role', true), '') = 'super_admin'
                AND EXISTS (
                    SELECT 1 FROM users AS actor
                    WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                      AND actor.role = 'super_admin' AND actor.is_active = true AND actor.deleted_at IS NULL
                )
            )
            WITH CHECK (
                NULLIF(current_setting('app.role', true), '') = 'super_admin'
                AND EXISTS (
                    SELECT 1 FROM users AS actor
                    WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                      AND actor.role = 'super_admin' AND actor.is_active = true AND actor.deleted_at IS NULL
                )
            )
        SQL);
    }

    private function addPlacementRlsPolicy(): void
    {
        DB::statement('ALTER TABLE quiz_placements ENABLE ROW LEVEL SECURITY');
        DB::statement(<<<'SQL'
            CREATE POLICY quiz_placements_platform_authoring ON quiz_placements
            FOR ALL
            USING (
                NULLIF(current_setting('app.role', true), '') = 'super_admin'
                AND EXISTS (
                    SELECT 1 FROM users AS actor
                    WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                      AND actor.role = 'super_admin' AND actor.is_active = true AND actor.deleted_at IS NULL
                )
            )
            WITH CHECK (
                NULLIF(current_setting('app.role', true), '') = 'super_admin'
                AND EXISTS (
                    SELECT 1 FROM users AS actor
                    WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                      AND actor.role = 'super_admin' AND actor.is_active = true AND actor.deleted_at IS NULL
                )
            )
        SQL);
    }

    public function down(): void
    {
        if (DB::table('quizzes')->whereNotNull('course_version_id')->exists()) {
            throw new RuntimeException('Cannot roll back Course Quiz ownership while Course-owned Quiz data exists.');
        }

        DB::statement('DROP TRIGGER IF EXISTS quizzes_exact_course_placement ON quizzes');
        DB::statement('DROP TRIGGER IF EXISTS learning_items_exact_learning_item_subtype ON learning_items');
        DB::statement('DROP TRIGGER IF EXISTS article_contents_exact_learning_item_subtype ON article_contents');
        DB::statement('DROP TRIGGER IF EXISTS video_contents_exact_learning_item_subtype ON video_contents');
        Schema::dropIfExists('quiz_placements');
        DB::statement('DROP FUNCTION IF EXISTS enforce_course_quiz_exact_placement()');
        DB::statement('DROP FUNCTION IF EXISTS enforce_learning_item_exact_subtype()');
        DB::statement('DROP FUNCTION IF EXISTS enforce_quiz_placement_version()');

        DB::statement('DROP TRIGGER IF EXISTS quiz_questions_protected_immutable ON quiz_questions');
        DB::statement('DROP TRIGGER IF EXISTS quizzes_protected_immutable ON quizzes');
        DB::statement('DROP FUNCTION IF EXISTS prevent_protected_quiz_question_mutation()');
        DB::statement('DROP FUNCTION IF EXISTS prevent_protected_quiz_mutation()');

        DB::statement('DROP POLICY IF EXISTS quiz_questions_select_policy ON quiz_questions');
        DB::statement('DROP POLICY IF EXISTS quiz_questions_write_policy ON quiz_questions');
        DB::statement('CREATE POLICY quiz_questions_select_policy ON quiz_questions FOR SELECT USING (true)');
        DB::statement("CREATE POLICY quiz_questions_write_policy ON quiz_questions FOR ALL WITH CHECK (NULLIF(current_setting('app.role', true), '') = 'super_admin')");
        DB::statement('DROP POLICY IF EXISTS quizzes_select_policy ON quizzes');
        DB::statement('DROP POLICY IF EXISTS quizzes_write_policy ON quizzes');
        DB::statement("CREATE POLICY quizzes_select_policy ON quizzes FOR SELECT USING (is_active = true OR NULLIF(current_setting('app.role', true), '') = 'super_admin')");
        DB::statement("CREATE POLICY quizzes_write_policy ON quizzes FOR ALL WITH CHECK (NULLIF(current_setting('app.role', true), '') = 'super_admin')");

        DB::statement('ALTER TABLE quiz_questions DROP CONSTRAINT IF EXISTS quiz_questions_position_unique');
        DB::statement('ALTER TABLE quiz_questions DROP CONSTRAINT IF EXISTS quiz_questions_correct_index_check');
        DB::statement('ALTER TABLE quiz_questions DROP CONSTRAINT IF EXISTS quiz_questions_options_check');
        DB::statement('ALTER TABLE quiz_questions DROP CONSTRAINT IF EXISTS quiz_questions_question_check');
        DB::statement('ALTER TABLE quiz_questions DROP CONSTRAINT IF EXISTS quiz_questions_position_check');
        Schema::table('quiz_questions', fn (Blueprint $table) => $table->dropColumn('position'));

        DB::statement('ALTER TABLE quizzes DROP CONSTRAINT IF EXISTS quizzes_owner_check');
        DB::statement('ALTER TABLE quizzes DROP CONSTRAINT IF EXISTS quizzes_course_version_id_id_unique');
        Schema::table('quizzes', function (Blueprint $table) {
            $table->dropForeign(['course_version_id']);
            $table->dropColumn('course_version_id');
        });
        DB::statement('ALTER TABLE quizzes ALTER COLUMN training_module_id SET NOT NULL');
        DB::statement('ALTER TABLE quizzes ALTER COLUMN purpose SET NOT NULL');

        DB::statement('DROP INDEX IF EXISTS quizzes_one_pretest_per_module');
        DB::statement('DROP INDEX IF EXISTS quizzes_one_posttest_per_module');
        DB::statement("CREATE UNIQUE INDEX quizzes_one_pretest_per_module ON quizzes (training_module_id) WHERE purpose = 'pretest'");
        DB::statement("CREATE UNIQUE INDEX quizzes_one_posttest_per_module ON quizzes (training_module_id) WHERE purpose = 'posttest'");
    }
};
