<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('package_course', function (Blueprint $table) {
            $table->foreignId('package_id')->constrained('packages')->restrictOnDelete();
            $table->foreignId('course_id')->constrained('courses')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->primary(['package_id', 'course_id']);
            $table->index(['course_id', 'package_id']);
        });

        DB::statement('ALTER TABLE package_course ENABLE ROW LEVEL SECURITY');
        DB::statement(<<<'SQL'
            CREATE POLICY package_course_select_policy ON package_course
            FOR SELECT USING (
                (
                    NULLIF(current_setting('app.role', true), '') = 'super_admin'
                    AND EXISTS (
                        SELECT 1 FROM users AS actor
                        WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                          AND actor.role = 'super_admin'
                          AND actor.is_active = true
                          AND actor.deleted_at IS NULL
                    )
                )
                OR
                (
                    NULLIF(current_setting('app.role', true), '') = 'tenant_admin'
                    AND EXISTS (
                        SELECT 1 FROM subscriptions AS subscription
                        WHERE subscription.package_id = package_course.package_id
                          AND subscription.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                          AND subscription.status = 'active'
                    )
                )
            )
        SQL);
        DB::statement(<<<'SQL'
            CREATE POLICY package_course_write_policy ON package_course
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
        Schema::dropIfExists('package_course');
    }
};
