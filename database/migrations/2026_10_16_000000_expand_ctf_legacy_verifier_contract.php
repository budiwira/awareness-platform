<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ctf_challenge_versions', function (Blueprint $table) {
            $table->text('hint')->nullable()->after('points');
        });

        DB::statement('ALTER TABLE ctf_solves ALTER COLUMN provenance TYPE varchar(64)');

        Schema::table('ctf_challenge_version_verifiers', function (Blueprint $table) {
            $table->boolean('requires_rekey')->default(false)->after('verifier');
        });

        DB::statement('ALTER TABLE ctf_challenge_version_verifiers ALTER COLUMN verification_key_version DROP NOT NULL');
        DB::statement('ALTER TABLE ctf_challenge_version_verifiers DROP CONSTRAINT ctf_verifiers_algorithm_check');
        DB::statement('ALTER TABLE ctf_challenge_version_verifiers DROP CONSTRAINT ctf_verifiers_key_version_check');
        DB::statement("ALTER TABLE ctf_challenge_version_verifiers ADD CONSTRAINT ctf_verifiers_algorithm_check CHECK (verifier_algorithm IN ('hmac-sha256', 'legacy-bcrypt'))");
        DB::statement(<<<'SQL'
            ALTER TABLE ctf_challenge_version_verifiers
            ADD CONSTRAINT ctf_verifiers_metadata_check CHECK (
                (
                    verifier_algorithm = 'hmac-sha256'
                    AND normalization_version = 'ascii-trim-casefold-v1'
                    AND verification_key_version IS NOT NULL
                    AND verification_key_version > 0
                    AND requires_rekey = false
                ) OR (
                    verifier_algorithm = 'legacy-bcrypt'
                    AND normalization_version = 'legacy-trim-casefold-v1'
                    AND verification_key_version IS NULL
                    AND requires_rekey = true
                )
            )
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.enforce_ctf_verifier_contract()
            RETURNS trigger
            LANGUAGE plpgsql
            SECURITY INVOKER
            SET search_path = pg_catalog
            AS $function$
            BEGIN
                IF NEW.verifier_algorithm = 'legacy-bcrypt'
                    AND NOT EXISTS (
                        SELECT 1
                        FROM public.ctf_challenge_versions version
                        WHERE version.id = NEW.challenge_version_id
                          AND version.provenance = 'legacy_snapshot'
                    ) THEN
                    RAISE EXCEPTION 'legacy-bcrypt is restricted to legacy_snapshot ChallengeVersions.' USING ERRCODE = '23514';
                END IF;

                RETURN NEW;
            END;
            $function$
            SQL);
        DB::statement('CREATE TRIGGER ctf_verifiers_contract BEFORE INSERT OR UPDATE ON ctf_challenge_version_verifiers FOR EACH ROW EXECUTE FUNCTION public.enforce_ctf_verifier_contract()');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.protect_ctf_challenge_version_immutable()
            RETURNS trigger
            LANGUAGE plpgsql
            SECURITY INVOKER
            SET search_path = pg_catalog
            AS $function$
            BEGIN
                IF OLD.state = 'retired' THEN
                    RAISE EXCEPTION 'Retired CTF ChallengeVersion is immutable.' USING ERRCODE = '23514';
                END IF;

                IF OLD.state = 'published' THEN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'Published CTF ChallengeVersion cannot be deleted.' USING ERRCODE = '23514';
                    END IF;

                    IF NEW.state <> 'retired'
                        OR NEW.challenge_id IS DISTINCT FROM OLD.challenge_id
                        OR NEW.version_number IS DISTINCT FROM OLD.version_number
                        OR NEW.title IS DISTINCT FROM OLD.title
                        OR NEW.description IS DISTINCT FROM OLD.description
                        OR NEW.category IS DISTINCT FROM OLD.category
                        OR NEW.difficulty IS DISTINCT FROM OLD.difficulty
                        OR NEW.points IS DISTINCT FROM OLD.points
                        OR NEW.hint IS DISTINCT FROM OLD.hint
                        OR NEW.provenance IS DISTINCT FROM OLD.provenance
                        OR NEW.created_by IS DISTINCT FROM OLD.created_by
                        OR NEW.published_at IS DISTINCT FROM OLD.published_at THEN
                        RAISE EXCEPTION 'Published CTF ChallengeVersion definition is immutable.' USING ERRCODE = '23514';
                    END IF;
                END IF;

                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END;
            $function$
            SQL);

        DB::statement('GRANT SELECT (challenge_version_id, verifier_algorithm, normalization_version, verification_key_version, requires_rekey, created_at, updated_at) ON ctf_challenge_version_verifiers TO awareness_ctf_authoring');
    }

    public function down(): void
    {
        throw new LogicException('CTF legacy verifier expansion cannot be rolled back after legacy snapshot material is stored.');
    }
};
