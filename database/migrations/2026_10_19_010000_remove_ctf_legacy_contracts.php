<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $nonCanonicalPlayable = DB::selectOne(<<<'SQL'
            SELECT EXISTS (
                SELECT 1
                FROM ctf_challenges challenge
                JOIN ctf_challenge_versions version
                  ON version.id = challenge.current_published_version_id
                LEFT JOIN ctf_challenge_version_verifiers verifier
                  ON verifier.challenge_version_id = version.id
                WHERE challenge.lifecycle_state = 'active'
                  AND challenge.is_active = true
                  AND challenge.status = 'published'
                  AND version.state = 'published'
                  AND (
                      verifier.challenge_version_id IS NULL
                      OR verifier.verifier_algorithm <> 'hmac-sha256'
                      OR verifier.normalization_version <> 'ascii-trim-casefold-v1'
                      OR verifier.verification_key_version IS NULL
                      OR verifier.requires_rekey
                  )
            ) AS present
            SQL);

        if ($nonCanonicalPlayable?->present) {
            throw new LogicException('CTF legacy contract removal requires every current playable version to use a canonical HMAC verifier.');
        }

        $invalidResult = DB::selectOne(<<<'SQL'
            SELECT EXISTS (
                SELECT 1
                FROM ctf_solves result
                LEFT JOIN ctf_challenge_versions version
                  ON version.id = result.challenge_version_id
                WHERE result.challenge_version_id IS NULL
                   OR version.id IS NULL
                   OR version.challenge_id <> result.challenge_id
            ) AS present
            SQL);

        if ($invalidResult?->present) {
            throw new LogicException('CTF legacy contract removal refused because canonical Result version provenance is incomplete.');
        }

        DB::statement('DROP POLICY IF EXISTS ctf_solves_grader_insert ON ctf_solves');
        DB::statement('REVOKE UPDATE ON ctf_challenges FROM awareness_ctf_authoring');

        DB::statement('ALTER TABLE ctf_solves DROP COLUMN points');
        DB::statement('ALTER TABLE ctf_challenges DROP COLUMN points');
        DB::statement('ALTER TABLE ctf_challenges DROP COLUMN flag_hash');

        DB::statement(<<<'SQL'
            GRANT UPDATE (
                title,
                description,
                category,
                difficulty,
                hint,
                is_active,
                status,
                lifecycle_state,
                current_published_version_id,
                archived_by,
                archived_at,
                updated_at
            ) ON ctf_challenges TO awareness_ctf_authoring
            SQL);

        DB::statement(<<<'SQL'
            CREATE POLICY ctf_solves_grader_insert ON ctf_solves
            FOR INSERT TO awareness_ctf_grader
            WITH CHECK (
                tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                AND user_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                AND challenge_version_id IS NOT NULL
                AND EXISTS (
                    SELECT 1
                    FROM ctf_challenge_versions version
                    WHERE version.id = challenge_version_id
                      AND version.challenge_id = ctf_solves.challenge_id
                      AND version.points = awarded_points_snapshot
                )
            )
            SQL);
    }

    public function down(): void
    {
        throw new LogicException('CTF legacy contracts cannot be restored without fabricating obsolete score and verifier data. Restore a verified backup or use a forward fix.');
    }
};
