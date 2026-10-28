<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('awareness_programs', function (Blueprint $table) {
            $table->string('completion_policy', 40)
                ->default('accept_existing_completion')
                ->after('target_type');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE awareness_programs
            ADD CONSTRAINT awareness_programs_completion_policy_check
            CHECK (completion_policy IN ('accept_existing_completion', 'require_fresh_completion'))
        SQL);
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.enforce_awareness_program_completion_policy()
            RETURNS trigger
            LANGUAGE plpgsql
            SECURITY INVOKER
            SET search_path = pg_catalog
            AS $function$
            BEGIN
                IF OLD.status <> 'draft' AND OLD.completion_policy IS DISTINCT FROM NEW.completion_policy THEN
                    RAISE EXCEPTION 'Awareness Program completion policy is immutable after Draft.' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $function$;
        SQL);
        DB::statement('CREATE TRIGGER awareness_programs_completion_policy_immutable BEFORE UPDATE ON awareness_programs FOR EACH ROW EXECUTE FUNCTION public.enforce_awareness_program_completion_policy()');
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS awareness_programs_completion_policy_immutable ON awareness_programs');
        DB::statement('DROP FUNCTION IF EXISTS public.enforce_awareness_program_completion_policy()');
        DB::statement('ALTER TABLE awareness_programs DROP CONSTRAINT IF EXISTS awareness_programs_completion_policy_check');

        Schema::table('awareness_programs', function (Blueprint $table) {
            $table->dropColumn('completion_policy');
        });
    }
};
