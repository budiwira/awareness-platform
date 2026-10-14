<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE learning_items DROP CONSTRAINT learning_items_type_check');
        DB::statement("ALTER TABLE learning_items ADD CONSTRAINT learning_items_type_check CHECK (type IN ('article', 'video', 'quiz', 'case_study'))");
        DB::statement('ALTER TABLE course_item_completions DROP CONSTRAINT course_item_completions_method_check');
        DB::statement("ALTER TABLE course_item_completions ADD CONSTRAINT course_item_completions_method_check CHECK (completion_method IN ('article', 'video', 'quiz', 'case_study'))");

        Schema::create('course_case_study_contents', function (Blueprint $table) {
            $table->foreignId('learning_item_id')->primary()->constrained('learning_items')->cascadeOnDelete();
            $table->text('instructions')->nullable();
            $table->timestamps();
        });
        DB::statement("ALTER TABLE course_case_study_contents ADD CONSTRAINT course_case_study_contents_instructions_check CHECK (instructions IS NULL OR btrim(instructions) <> '')");

        Schema::create('course_case_study_scenes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('learning_item_id');
            $table->unsignedInteger('position');
            $table->text('situation');
            $table->timestamps();

            $table->foreign('learning_item_id')->references('learning_item_id')->on('course_case_study_contents')->cascadeOnDelete();
            $table->unique(['learning_item_id', 'position']);
        });
        DB::statement('ALTER TABLE course_case_study_scenes ADD CONSTRAINT course_case_study_scenes_position_check CHECK (position > 0)');
        DB::statement("ALTER TABLE course_case_study_scenes ADD CONSTRAINT course_case_study_scenes_situation_check CHECK (btrim(situation) <> '')");

        Schema::create('course_case_study_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('scene_id')->constrained('course_case_study_scenes')->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->string('option_text', 255);
            $table->string('quality', 20);
            $table->text('feedback');
            $table->timestamps();

            $table->unique(['scene_id', 'position']);
            $table->unique(['id', 'scene_id']);
        });
        DB::statement('ALTER TABLE course_case_study_options ADD CONSTRAINT course_case_study_options_position_check CHECK (position > 0)');
        DB::statement("ALTER TABLE course_case_study_options ADD CONSTRAINT course_case_study_options_text_check CHECK (btrim(option_text) <> '')");
        DB::statement("ALTER TABLE course_case_study_options ADD CONSTRAINT course_case_study_options_quality_check CHECK (quality IN ('best', 'acceptable', 'poor'))");
        DB::statement("ALTER TABLE course_case_study_options ADD CONSTRAINT course_case_study_options_feedback_check CHECK (btrim(feedback) <> '')");

        Schema::create('course_case_study_submissions', function (Blueprint $table) {
            $table->id();
            $table->uuid('tenant_id');
            $table->foreignId('user_id');
            $table->foreignId('course_assignment_id');
            $table->foreignId('course_version_id')->constrained('course_versions')->restrictOnDelete();
            $table->foreignId('learning_item_id')->constrained('learning_items')->restrictOnDelete();
            $table->unsignedSmallInteger('score');
            $table->timestampTz('submitted_at');
            $table->timestampTz('completed_at');
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['course_assignment_id', 'learning_item_id']);
            $table->unique(['id', 'tenant_id']);
            $table->index(['tenant_id', 'user_id']);
        });
        DB::statement('ALTER TABLE course_case_study_submissions ADD CONSTRAINT course_case_study_submissions_assignment_tenant_fk FOREIGN KEY (course_assignment_id, tenant_id) REFERENCES course_assignments (id, tenant_id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE course_case_study_submissions ADD CONSTRAINT course_case_study_submissions_user_tenant_fk FOREIGN KEY (tenant_id, user_id) REFERENCES users (tenant_id, id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE course_case_study_submissions ADD CONSTRAINT course_case_study_submissions_score_check CHECK (score BETWEEN 0 AND 100)');
        DB::statement('ALTER TABLE course_case_study_submissions ADD CONSTRAINT course_case_study_submissions_timestamp_check CHECK (submitted_at = completed_at)');

        Schema::create('course_case_study_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('submission_id')->constrained('course_case_study_submissions')->restrictOnDelete();
            $table->foreignId('scene_id')->constrained('course_case_study_scenes')->restrictOnDelete();
            $table->unsignedBigInteger('selected_option_id');
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['submission_id', 'scene_id']);
            $table->foreign(['selected_option_id', 'scene_id'])
                ->references(['id', 'scene_id'])
                ->on('course_case_study_options')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        $hasEvidence = DB::table('course_case_study_submissions')->exists()
            || DB::table('course_case_study_decisions')->exists()
            || DB::table('learning_items')->where('type', 'case_study')->exists()
            || DB::table('course_item_completions')->where('completion_method', 'case_study')->exists();

        if ($hasEvidence) {
            throw new RuntimeException('Cannot roll back Course Case Study foundation while Case Study content or evidence exists.');
        }

        Schema::dropIfExists('course_case_study_decisions');
        Schema::dropIfExists('course_case_study_submissions');
        Schema::dropIfExists('course_case_study_options');
        Schema::dropIfExists('course_case_study_scenes');
        Schema::dropIfExists('course_case_study_contents');

        DB::statement('ALTER TABLE course_item_completions DROP CONSTRAINT course_item_completions_method_check');
        DB::statement("ALTER TABLE course_item_completions ADD CONSTRAINT course_item_completions_method_check CHECK (completion_method IN ('article', 'video', 'quiz'))");
        DB::statement('ALTER TABLE learning_items DROP CONSTRAINT learning_items_type_check');
        DB::statement("ALTER TABLE learning_items ADD CONSTRAINT learning_items_type_check CHECK (type IN ('article', 'video', 'quiz'))");
    }
};
