<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('phishing_campaigns', function (Blueprint $table) {
            $table->foreignId('remediation_course_id')->nullable()->after('created_by')
                ->constrained('courses')->restrictOnDelete();
        });

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION redeem_phishing_target(requested_token text)
            RETURNS TABLE (
                target_id bigint,
                tenant_id uuid,
                learner_id bigint,
                remediation_actor_id bigint,
                campaign_title text
            )
            LANGUAGE sql
            VOLATILE
            SECURITY DEFINER
            SET search_path = pg_catalog, public
            SET row_security = off
            AS $$
                UPDATE public.phishing_targets AS target
                SET status = 'clicked', clicked_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
                FROM public.phishing_campaigns AS campaign
                JOIN public.users AS actor ON actor.id = campaign.created_by
                WHERE target.campaign_id = campaign.id
                  AND target.token = requested_token
                  AND target.status = 'sent'
                  AND actor.tenant_id = campaign.tenant_id
                  AND actor.role = 'tenant_admin'
                  AND actor.is_active = true
                  AND actor.deleted_at IS NULL
                RETURNING target.id, campaign.tenant_id, target.user_id, actor.id, campaign.title
            $$
        SQL);
        DB::statement('REVOKE ALL ON FUNCTION redeem_phishing_target(text) FROM PUBLIC');
        DB::statement('GRANT EXECUTE ON FUNCTION redeem_phishing_target(text) TO awareness_app');
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS redeem_phishing_target(text)');
        Schema::table('phishing_campaigns', function (Blueprint $table) {
            $table->dropConstrainedForeignId('remediation_course_id');
        });
    }
};
