<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('course_video_playback_sessions', function (Blueprint $table) {
            $table->boolean('is_credit_authoritative')->default(false);
        });

        DB::statement(<<<'SQL'
            WITH ranked_sessions AS (
                SELECT id,
                    row_number() OVER (
                        PARTITION BY course_assignment_id, learning_item_id
                        ORDER BY created_at DESC, id DESC
                    ) AS authority_rank
                FROM course_video_playback_sessions
            )
            UPDATE course_video_playback_sessions AS session
            SET is_credit_authoritative = true
            FROM ranked_sessions AS ranked
            WHERE ranked.id = session.id
              AND ranked.authority_rank = 1
        SQL);

        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX course_video_sessions_one_credit_authority
            ON course_video_playback_sessions (course_assignment_id, learning_item_id)
            WHERE is_credit_authoritative
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS course_video_sessions_one_credit_authority');

        Schema::table('course_video_playback_sessions', function (Blueprint $table) {
            $table->dropColumn('is_credit_authoritative');
        });
    }
};
