<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $before = DB::selectOne(<<<'SQL'
            SELECT count(*) AS result_count,
                   COALESCE(sum(points), 0) AS legacy_points,
                   COALESCE(sum(awarded_points_snapshot), 0) AS snapshot_points
            FROM ctf_solves
            SQL);

        DB::statement(<<<'SQL'
            INSERT INTO ctf_challenge_versions (
                challenge_id, version_number, state, title, description, category,
                difficulty, points, hint, provenance, created_by, published_at,
                retired_at, created_at, updated_at
            )
            SELECT challenge.id,
                   1,
                   CASE
                       WHEN challenge.lifecycle_state = 'archived' OR challenge.status = 'archived' THEN 'retired'
                       WHEN challenge.lifecycle_state = 'active'
                            AND challenge.status = 'published'
                            AND challenge.is_active = true THEN 'published'
                       ELSE 'draft'
                   END,
                   challenge.title,
                   challenge.description,
                   challenge.category,
                   challenge.difficulty,
                   challenge.points,
                   challenge.hint,
                   'legacy_snapshot',
                   challenge.created_by,
                   CASE
                       WHEN challenge.lifecycle_state = 'active'
                            AND challenge.status = 'published'
                            AND challenge.is_active = true THEN CURRENT_TIMESTAMP
                       ELSE NULL
                   END,
                   CASE
                       WHEN challenge.lifecycle_state = 'archived' OR challenge.status = 'archived' THEN CURRENT_TIMESTAMP
                       ELSE NULL
                   END,
                   CURRENT_TIMESTAMP,
                   CURRENT_TIMESTAMP
            FROM ctf_challenges challenge
            WHERE NOT EXISTS (
                SELECT 1
                FROM ctf_challenge_versions existing
                WHERE existing.challenge_id = challenge.id
                  AND existing.provenance = 'legacy_snapshot'
            )
            SQL);

        DB::statement(<<<'SQL'
            INSERT INTO ctf_challenge_version_verifiers (
                challenge_version_id, verifier_algorithm, normalization_version,
                verification_key_version, verifier, requires_rekey, created_at, updated_at
            )
            SELECT version.id,
                   'legacy-bcrypt',
                   'legacy-trim-casefold-v1',
                   NULL,
                   convert_to(challenge.flag_hash, 'UTF8'),
                   true,
                   CURRENT_TIMESTAMP,
                   CURRENT_TIMESTAMP
            FROM ctf_challenge_versions version
            JOIN ctf_challenges challenge ON challenge.id = version.challenge_id
            WHERE version.provenance = 'legacy_snapshot'
              AND NOT EXISTS (
                  SELECT 1
                  FROM ctf_challenge_version_verifiers verifier
                  WHERE verifier.challenge_version_id = version.id
              )
            SQL);

        DB::statement(<<<'SQL'
            UPDATE ctf_challenges challenge
            SET current_published_version_id = version.id
            FROM ctf_challenge_versions version
            WHERE version.challenge_id = challenge.id
              AND version.provenance = 'legacy_snapshot'
              AND version.state = 'published'
              AND challenge.current_published_version_id IS NULL
            SQL);

        DB::statement('ALTER TABLE ctf_solves DISABLE TRIGGER ctf_solves_immutable');
        try {
            DB::statement(<<<'SQL'
                UPDATE ctf_solves result
                SET challenge_version_id = version.id,
                    grading_version = COALESCE(result.grading_version, 'legacy-bcrypt-v1'),
                    provenance = 'legacy_snapshot_unknown_definition'
                FROM ctf_challenge_versions version
                WHERE version.challenge_id = result.challenge_id
                  AND version.provenance = 'legacy_snapshot'
                  AND result.challenge_version_id IS NULL
                SQL);
        } finally {
            DB::statement('ALTER TABLE ctf_solves ENABLE TRIGGER ctf_solves_immutable');
        }

        $after = DB::selectOne(<<<'SQL'
            SELECT count(*) AS result_count,
                   COALESCE(sum(points), 0) AS legacy_points,
                   COALESCE(sum(awarded_points_snapshot), 0) AS snapshot_points,
                   count(*) FILTER (WHERE challenge_version_id IS NULL) AS unlinked_results
            FROM ctf_solves
            SQL);

        if ((int) $after->result_count !== (int) $before->result_count
            || (int) $after->legacy_points !== (int) $before->legacy_points
            || (int) $after->snapshot_points !== (int) $before->snapshot_points
            || (int) $after->unlinked_results !== 0) {
            throw new RuntimeException('CTF legacy snapshot backfill reconciliation failed.');
        }
    }

    public function down(): void
    {
        throw new LogicException('CTF legacy snapshots and historical Result linkage are irreversible evidence migrations.');
    }
};
