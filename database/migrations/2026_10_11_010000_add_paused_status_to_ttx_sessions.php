<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE ttx_sessions DROP CONSTRAINT ttx_sessions_status_check');
        DB::statement("ALTER TABLE ttx_sessions ADD CONSTRAINT ttx_sessions_status_check CHECK (status IN ('draft', 'ready', 'in_progress', 'paused', 'debrief', 'completed'))");
    }

    public function down(): void
    {
        if (DB::table('ttx_sessions')->where('status', 'paused')->exists()) {
            throw new RuntimeException('Cannot rollback paused session status while paused ttx_sessions rows exist. Resume or otherwise resolve them explicitly first.');
        }

        DB::statement('ALTER TABLE ttx_sessions DROP CONSTRAINT ttx_sessions_status_check');
        DB::statement("ALTER TABLE ttx_sessions ADD CONSTRAINT ttx_sessions_status_check CHECK (status IN ('draft', 'ready', 'in_progress', 'debrief', 'completed'))");
    }
};
