<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX CONCURRENTLY IF NOT EXISTS course_assignments_one_open
            ON course_assignments (tenant_id, learner_id, course_id)
            WHERE status IN ('assigned', 'in_progress', 'needs_attention')
        SQL);
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS course_assignments_one_non_cancelled');
    }

    public function down(): void
    {
        $incompatible = DB::table('course_assignments')
            ->select(['tenant_id', 'learner_id', 'course_id'])
            ->where('status', '<>', 'cancelled')
            ->groupBy(['tenant_id', 'learner_id', 'course_id'])
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($incompatible) {
            throw new RuntimeException('Cannot restore legacy CourseAssignment uniqueness because recurring completion data already exists.');
        }

        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX CONCURRENTLY IF NOT EXISTS course_assignments_one_non_cancelled
            ON course_assignments (tenant_id, learner_id, course_id)
            WHERE status <> 'cancelled'
        SQL);
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS course_assignments_one_open');
    }
};
