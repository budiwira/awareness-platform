<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('module_assignments', function (Blueprint $table) {
            $table->timestamp('cancelled_at')->nullable()->after('completed_at');
            $table->foreignId('cancelled_by')->nullable()->after('cancelled_at')
                ->constrained('users')->restrictOnDelete();
            $table->text('cancellation_reason')->nullable()->after('cancelled_by');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE module_assignments
            ADD CONSTRAINT module_assignments_status_check
            CHECK (status IN ('assigned', 'in_progress', 'completed', 'cancelled'))
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE module_assignments
            ADD CONSTRAINT module_assignments_cancellation_evidence_check
            CHECK (
                (status = 'cancelled'
                    AND cancelled_at IS NOT NULL
                    AND cancelled_by IS NOT NULL
                    AND BTRIM(cancellation_reason) <> '')
                OR
                (status <> 'cancelled'
                    AND cancelled_at IS NULL
                    AND cancelled_by IS NULL
                    AND cancellation_reason IS NULL)
            )
            SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE module_assignments DROP CONSTRAINT IF EXISTS module_assignments_cancellation_evidence_check');
        DB::statement('ALTER TABLE module_assignments DROP CONSTRAINT IF EXISTS module_assignments_status_check');

        Schema::table('module_assignments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropColumn(['cancelled_at', 'cancellation_reason']);
        });
    }
};
