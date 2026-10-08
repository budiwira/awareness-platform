<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_video_progress', function (Blueprint $table) {
            $table->id();
            $table->uuid('tenant_id');
            $table->foreignId('course_assignment_id');
            $table->foreignId('learning_item_id')->constrained('learning_items')->restrictOnDelete();
            $table->jsonb('watched_ranges')->default(DB::raw("'[]'::jsonb"));
            $table->unsignedBigInteger('covered_duration_ms')->default(0);
            $table->timestampTz('completed_at')->nullable();
            $table->timestampsTz();

            $table->unique(['course_assignment_id', 'learning_item_id']);
            $table->index(['tenant_id', 'course_assignment_id']);
        });
        DB::statement('ALTER TABLE course_video_progress ADD CONSTRAINT course_video_progress_assignment_tenant_fk FOREIGN KEY (course_assignment_id, tenant_id) REFERENCES course_assignments (id, tenant_id) ON DELETE RESTRICT');
        DB::statement("ALTER TABLE course_video_progress ADD CONSTRAINT course_video_progress_ranges_array_check CHECK (jsonb_typeof(watched_ranges) = 'array')");

        Schema::create('course_video_playback_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->foreignId('course_assignment_id');
            $table->foreignId('learning_item_id')->constrained('learning_items')->restrictOnDelete();
            $table->unsignedBigInteger('last_sequence')->default(0);
            $table->unsignedBigInteger('last_position_ms')->nullable();
            $table->unsignedBigInteger('last_client_elapsed_ms')->nullable();
            $table->timestampTz('last_server_received_at')->nullable();
            $table->timestampTz('expires_at');
            $table->timestampsTz();

            $table->index(['tenant_id', 'course_assignment_id', 'learning_item_id']);
            $table->index('expires_at');
        });
        DB::statement('ALTER TABLE course_video_playback_sessions ADD CONSTRAINT course_video_playback_sessions_assignment_tenant_fk FOREIGN KEY (course_assignment_id, tenant_id) REFERENCES course_assignments (id, tenant_id) ON DELETE RESTRICT');

        $this->addInvariantTriggers();
        $this->addRlsPolicies();
        $this->addRuntimeContentPolicies();
    }

    private function addInvariantTriggers(): void
    {
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION enforce_course_video_progress_invariants()
            RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE pinned_version_id bigint;
            DECLARE item_version_id bigint;
            DECLARE item_type varchar(20);
            DECLARE duration_ms bigint;
            DECLARE range_value jsonb;
            DECLARE range_start bigint;
            DECLARE range_end bigint;
            DECLARE previous_end bigint := NULL;
            DECLARE calculated_coverage bigint := 0;
            BEGIN
                IF TG_OP = 'UPDATE' AND
                    (OLD.tenant_id, OLD.course_assignment_id, OLD.learning_item_id)
                    IS DISTINCT FROM
                    (NEW.tenant_id, NEW.course_assignment_id, NEW.learning_item_id) THEN
                    RAISE EXCEPTION 'Course video progress identity is immutable.' USING ERRCODE = '23514';
                END IF;

                IF TG_OP = 'UPDATE' AND OLD.completed_at IS NOT NULL AND NEW.completed_at IS DISTINCT FROM OLD.completed_at THEN
                    RAISE EXCEPTION 'Completed Course video progress is immutable.' USING ERRCODE = '23514';
                END IF;

                SELECT course_version_id INTO pinned_version_id
                FROM course_assignments
                WHERE id = NEW.course_assignment_id AND tenant_id = NEW.tenant_id;

                SELECT module.course_version_id, item.type, video.duration_seconds::bigint * 1000
                INTO item_version_id, item_type, duration_ms
                FROM learning_items item
                JOIN course_modules module ON module.id = item.course_module_id
                JOIN video_contents video ON video.learning_item_id = item.id
                WHERE item.id = NEW.learning_item_id;

                IF pinned_version_id IS NULL OR item_version_id IS DISTINCT FROM pinned_version_id OR item_type <> 'video' OR duration_ms <= 0 THEN
                    RAISE EXCEPTION 'Video progress must belong to a valid Video in the assignment pinned Course Version.' USING ERRCODE = '23514';
                END IF;

                FOR range_value IN SELECT value FROM jsonb_array_elements(NEW.watched_ranges)
                LOOP
                    IF jsonb_typeof(range_value) <> 'array' OR jsonb_array_length(range_value) <> 2
                        OR jsonb_typeof(range_value->0) <> 'number' OR jsonb_typeof(range_value->1) <> 'number'
                        OR (range_value->>0) !~ '^[0-9]+$' OR (range_value->>1) !~ '^[0-9]+$' THEN
                        RAISE EXCEPTION 'Watched ranges must be integer millisecond pairs.' USING ERRCODE = '23514';
                    END IF;

                    range_start := (range_value->>0)::bigint;
                    range_end := (range_value->>1)::bigint;
                    IF range_start >= range_end OR range_end > duration_ms OR (previous_end IS NOT NULL AND range_start <= previous_end) THEN
                        RAISE EXCEPTION 'Watched ranges must be canonical, ordered, disjoint, and bounded by duration.' USING ERRCODE = '23514';
                    END IF;
                    calculated_coverage := calculated_coverage + (range_end - range_start);
                    previous_end := range_end;
                END LOOP;

                IF NEW.covered_duration_ms <> calculated_coverage THEN
                    RAISE EXCEPTION 'Covered duration must equal the canonical watched range union.' USING ERRCODE = '23514';
                END IF;

                IF NEW.completed_at IS NOT NULL AND NEW.covered_duration_ms * 100 < duration_ms * 90 THEN
                    RAISE EXCEPTION 'Video completion requires at least 90 percent unique watched coverage.' USING ERRCODE = '23514';
                END IF;

                RETURN NEW;
            END;
            $$
        SQL);
        DB::statement('CREATE TRIGGER course_video_progress_invariants BEFORE INSERT OR UPDATE ON course_video_progress FOR EACH ROW EXECUTE FUNCTION enforce_course_video_progress_invariants()');

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION enforce_course_video_session_invariants()
            RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE pinned_version_id bigint;
            DECLARE item_version_id bigint;
            DECLARE item_type varchar(20);
            DECLARE source_kind varchar(20);
            BEGIN
                IF TG_OP = 'UPDATE' AND
                    (OLD.id, OLD.tenant_id, OLD.course_assignment_id, OLD.learning_item_id, OLD.created_at)
                    IS DISTINCT FROM
                    (NEW.id, NEW.tenant_id, NEW.course_assignment_id, NEW.learning_item_id, NEW.created_at) THEN
                    RAISE EXCEPTION 'Course video playback session identity is immutable.' USING ERRCODE = '23514';
                END IF;

                IF TG_OP = 'UPDATE' AND NEW.last_sequence < OLD.last_sequence THEN
                    RAISE EXCEPTION 'Course video playback sequence cannot move backwards.' USING ERRCODE = '23514';
                END IF;

                SELECT course_version_id INTO pinned_version_id
                FROM course_assignments
                WHERE id = NEW.course_assignment_id AND tenant_id = NEW.tenant_id;

                SELECT module.course_version_id, item.type, video.source_type
                INTO item_version_id, item_type, source_kind
                FROM learning_items item
                JOIN course_modules module ON module.id = item.course_module_id
                JOIN video_contents video ON video.learning_item_id = item.id
                WHERE item.id = NEW.learning_item_id;

                IF pinned_version_id IS NULL OR item_version_id IS DISTINCT FROM pinned_version_id
                    OR item_type <> 'video' OR source_kind <> 'private' THEN
                    RAISE EXCEPTION 'Playback session must belong to a private Video in the assignment pinned Course Version.' USING ERRCODE = '23514';
                END IF;

                RETURN NEW;
            END;
            $$
        SQL);
        DB::statement('CREATE TRIGGER course_video_playback_sessions_invariants BEFORE INSERT OR UPDATE ON course_video_playback_sessions FOR EACH ROW EXECUTE FUNCTION enforce_course_video_session_invariants()');
    }

    private function addRlsPolicies(): void
    {
        foreach (['course_video_progress', 'course_video_playback_sessions'] as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement(<<<SQL
                CREATE POLICY {$table}_learner_select ON {$table} FOR SELECT USING (
                    tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                    AND NULLIF(current_setting('app.role', true), '') = 'user'
                    AND EXISTS (
                        SELECT 1 FROM course_assignments assignment
                        WHERE assignment.id = {$table}.course_assignment_id
                          AND assignment.learner_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                    )
                )
            SQL);
            DB::statement(<<<SQL
                CREATE POLICY {$table}_learner_insert ON {$table} FOR INSERT WITH CHECK (
                    tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                    AND NULLIF(current_setting('app.role', true), '') = 'user'
                    AND EXISTS (
                        SELECT 1 FROM course_assignments assignment
                        WHERE assignment.id = {$table}.course_assignment_id
                          AND assignment.learner_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                          AND assignment.status IN ('assigned', 'in_progress', 'needs_attention')
                    )
                )
            SQL);
            DB::statement(<<<SQL
                CREATE POLICY {$table}_learner_update ON {$table} FOR UPDATE
                USING (
                    tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                    AND NULLIF(current_setting('app.role', true), '') = 'user'
                    AND EXISTS (
                        SELECT 1 FROM course_assignments assignment
                        WHERE assignment.id = {$table}.course_assignment_id
                          AND assignment.learner_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                          AND assignment.status IN ('assigned', 'in_progress', 'needs_attention')
                    )
                )
                WITH CHECK (
                    tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                    AND NULLIF(current_setting('app.role', true), '') = 'user'
                )
            SQL);
        }
    }

    private function addRuntimeContentPolicies(): void
    {
        DB::statement(<<<'SQL'
            CREATE POLICY video_contents_assigned_learner_select ON video_contents FOR SELECT USING (
                EXISTS (
                    SELECT 1 FROM learning_items item
                    JOIN course_modules module ON module.id = item.course_module_id
                    WHERE item.id = video_contents.learning_item_id
                      AND course_runtime_allows_version(module.course_version_id)
                )
            )
        SQL);
        DB::statement(<<<'SQL'
            CREATE POLICY video_caption_tracks_assigned_learner_select ON video_caption_tracks FOR SELECT USING (
                EXISTS (
                    SELECT 1 FROM learning_items item
                    JOIN course_modules module ON module.id = item.course_module_id
                    WHERE item.id = video_caption_tracks.video_learning_item_id
                      AND course_runtime_allows_version(module.course_version_id)
                )
            )
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP POLICY IF EXISTS video_caption_tracks_assigned_learner_select ON video_caption_tracks');
        DB::statement('DROP POLICY IF EXISTS video_contents_assigned_learner_select ON video_contents');
        Schema::dropIfExists('course_video_playback_sessions');
        DB::statement('DROP FUNCTION IF EXISTS enforce_course_video_session_invariants()');
        Schema::dropIfExists('course_video_progress');
        DB::statement('DROP FUNCTION IF EXISTS enforce_course_video_progress_invariants()');
    }
};
