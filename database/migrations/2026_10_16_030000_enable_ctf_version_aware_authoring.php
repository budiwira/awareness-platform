<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ctf_challenges', function (Blueprint $table) {
            $table->string('flag_hash')->nullable()->change();
        });

        DB::statement("CREATE UNIQUE INDEX ctf_challenge_versions_one_draft_per_challenge ON ctf_challenge_versions (challenge_id) WHERE state = 'draft'");

        DB::statement('GRANT INSERT (tenant_id, actor_user_id, action, subject_type, subject_id, properties, created_at) ON audit_logs TO awareness_ctf_authoring');
        DB::statement('GRANT USAGE, SELECT ON SEQUENCE audit_logs_id_seq TO awareness_ctf_authoring');
        DB::statement('REVOKE SELECT, UPDATE, DELETE ON audit_logs FROM awareness_ctf_authoring');
        DB::statement('DROP POLICY IF EXISTS ctf_verifiers_authoring_select ON ctf_challenge_version_verifiers');
        DB::statement('CREATE POLICY ctf_verifiers_authoring_select ON ctf_challenge_version_verifiers FOR SELECT TO awareness_ctf_authoring USING (true)');
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.clone_canonical_ctf_verifier(source_version_id bigint, target_version_id bigint)
            RETURNS void
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, public
            AS $function$
            BEGIN
                INSERT INTO public.ctf_challenge_version_verifiers
                    (challenge_version_id, verifier_algorithm, normalization_version, verification_key_version, verifier, requires_rekey, created_at, updated_at)
                SELECT target.id, source_verifier.verifier_algorithm, source_verifier.normalization_version,
                       source_verifier.verification_key_version, source_verifier.verifier, false, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
                FROM public.ctf_challenge_versions source
                JOIN public.ctf_challenge_version_verifiers source_verifier ON source_verifier.challenge_version_id = source.id
                JOIN public.ctf_challenge_versions target ON target.id = target_version_id
                WHERE source.id = source_version_id
                  AND source.challenge_id = target.challenge_id
                  AND source.state = 'published'
                  AND target.state = 'draft'
                  AND source_verifier.verifier_algorithm = 'hmac-sha256'
                  AND source_verifier.requires_rekey = false;

                IF NOT FOUND THEN
                    RAISE EXCEPTION 'Canonical CTF verifier clone contract rejected.' USING ERRCODE = '23514';
                END IF;
            END;
            $function$
        SQL);
        DB::statement('REVOKE ALL ON FUNCTION public.clone_canonical_ctf_verifier(bigint, bigint) FROM PUBLIC');
        DB::statement('GRANT EXECUTE ON FUNCTION public.clone_canonical_ctf_verifier(bigint, bigint) TO awareness_ctf_authoring');
    }

    public function down(): void
    {
        DB::statement('REVOKE ALL ON audit_logs FROM awareness_ctf_authoring');
        DB::statement('REVOKE ALL ON SEQUENCE audit_logs_id_seq FROM awareness_ctf_authoring');
        DB::statement('DROP POLICY IF EXISTS ctf_verifiers_authoring_select ON ctf_challenge_version_verifiers');
        DB::statement('DROP FUNCTION IF EXISTS public.clone_canonical_ctf_verifier(bigint, bigint)');
        DB::statement('DROP INDEX IF EXISTS ctf_challenge_versions_one_draft_per_challenge');

        if (DB::table('ctf_challenges')->whereNull('flag_hash')->exists()) {
            throw new LogicException('CTF authoring rollback requires a forward fix because canonical challenges have no legacy flag_hash.');
        }

        DB::statement('ALTER TABLE ctf_challenges ALTER COLUMN flag_hash SET NOT NULL');
    }
};
