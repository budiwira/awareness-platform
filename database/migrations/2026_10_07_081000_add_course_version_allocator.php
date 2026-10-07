<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('courses', function (Blueprint $table) {
            $table->unsignedInteger('next_version_number')->default(1)->after('code');
        });

        DB::statement(<<<'SQL'
            UPDATE courses AS course
            SET next_version_number = COALESCE((
                SELECT max(version_number) + 1
                FROM course_versions
                WHERE course_id = course.id
            ), 1)
        SQL);
        DB::statement('ALTER TABLE courses ADD CONSTRAINT courses_next_version_number_check CHECK (next_version_number > 0)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE courses DROP CONSTRAINT IF EXISTS courses_next_version_number_check');

        Schema::table('courses', function (Blueprint $table) {
            $table->dropColumn('next_version_number');
        });
    }
};
