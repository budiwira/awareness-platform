<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_content_imports', function (Blueprint $table) {
            $table->id();
            $table->string('source_type', 50);
            $table->unsignedBigInteger('source_id');
            $table->foreignId('target_course_version_id')->constrained('course_versions')->restrictOnDelete();
            $table->foreignId('target_learning_item_id')->unique()->constrained('learning_items')->restrictOnDelete();
            $table->foreignId('imported_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('imported_at');
            $table->char('source_checksum', 64);

            $table->unique(
                ['source_type', 'source_id', 'target_course_version_id'],
                'course_content_imports_source_target_unique',
            );
        });

        DB::statement("ALTER TABLE course_content_imports ADD CONSTRAINT course_content_imports_source_type_check CHECK (source_type = 'legacy_case_study')");
        DB::statement("ALTER TABLE course_content_imports ADD CONSTRAINT course_content_imports_checksum_check CHECK (source_checksum ~ '^[0-9a-f]{64}$')");
        DB::statement('ALTER TABLE course_content_imports ENABLE ROW LEVEL SECURITY');
        DB::statement('CREATE POLICY course_content_imports_platform_select ON course_content_imports FOR SELECT USING (course_case_study_platform_actor())');
        DB::statement('CREATE POLICY course_content_imports_platform_insert ON course_content_imports FOR INSERT WITH CHECK (course_case_study_platform_actor() AND imported_by = NULLIF(current_setting(\'app.user_id\', true), \'\')::bigint)');
        DB::statement('GRANT SELECT, INSERT ON course_content_imports TO awareness_app');
        DB::statement('GRANT USAGE, SELECT ON SEQUENCE course_content_imports_id_seq TO awareness_app');
    }

    public function down(): void
    {
        if (DB::table('course_content_imports')->exists()) {
            throw new RuntimeException('Cannot roll back Course content import provenance while imports exist.');
        }

        Schema::dropIfExists('course_content_imports');
    }
};
