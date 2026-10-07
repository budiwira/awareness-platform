<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('courses', function (Blueprint $table) {
            $table->id();
            $table->string('code', 100);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('retired_at')->nullable();
            $table->foreignId('retired_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('retirement_reason', 1000)->nullable();
            $table->timestamps();

            $table->unique('code');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE courses
            ADD CONSTRAINT courses_code_normalized_check
            CHECK (code = lower(btrim(code)) AND btrim(code) <> '')
        SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE courses
            ADD CONSTRAINT courses_retirement_consistency_check
            CHECK (
                (retired_at IS NULL AND retired_by IS NULL AND retirement_reason IS NULL)
                OR
                (retired_at IS NOT NULL AND retired_by IS NOT NULL
                    AND retirement_reason IS NOT NULL AND btrim(retirement_reason) <> '')
            )
        SQL);

        DB::statement('ALTER TABLE courses ENABLE ROW LEVEL SECURITY');
        DB::statement(<<<'SQL'
            CREATE POLICY courses_platform_authoring ON courses
            FOR ALL
            USING (
                NULLIF(current_setting('app.role', true), '') = 'super_admin'
                AND EXISTS (
                    SELECT 1 FROM users AS actor
                    WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                      AND actor.role = 'super_admin'
                      AND actor.is_active = true
                      AND actor.deleted_at IS NULL
                )
            )
            WITH CHECK (
                NULLIF(current_setting('app.role', true), '') = 'super_admin'
                AND EXISTS (
                    SELECT 1 FROM users AS actor
                    WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                      AND actor.role = 'super_admin'
                      AND actor.is_active = true
                      AND actor.deleted_at IS NULL
                )
            )
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('courses');
    }
};
