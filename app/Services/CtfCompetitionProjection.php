<?php

namespace App\Services;

use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

class CtfCompetitionProjection
{
    public function __construct(private TenantEntitlement $entitlement) {}

    /**
     * @return array{
     *     entries: array<int, array<string, mixed>>,
     *     own: array<string, mixed>|null,
     *     total_participants: int
     * }
     */
    public function leaderboard(Tenant $tenant, ?int $ownUserId = null, int $limit = 20): array
    {
        if (! $this->entitlement->hasFeature($tenant, 'ctf')) {
            return ['entries' => [], 'own' => null, 'total_participants' => 0];
        }

        $limit = max(1, min($limit, 100));
        $ownUserId ??= 0;

        $rows = DB::select(<<<'SQL'
            WITH aggregated AS (
                SELECT learner.id AS user_id,
                       learner.name AS display_name,
                       learner.avatar_path,
                       sum(result.awarded_points_snapshot)::bigint AS total_points,
                       count(result.id)::bigint AS challenges_solved,
                       max(result.solved_at) AS last_solved_at
                FROM users learner
                JOIN ctf_solves result
                  ON result.tenant_id = learner.tenant_id
                 AND result.user_id = learner.id
                WHERE learner.tenant_id = ?::uuid
                  AND learner.role = 'user'
                  AND learner.is_active IS TRUE
                  AND learner.deleted_at IS NULL
                  AND learner.show_on_leaderboard IS TRUE
                  AND NOT EXISTS (
                      SELECT 1
                      FROM user_feature_access feature_access
                      WHERE feature_access.tenant_id = learner.tenant_id
                        AND feature_access.user_id = learner.id
                        AND feature_access.feature_key = 'ctf'
                        AND feature_access.is_allowed IS FALSE
                  )
                GROUP BY learner.id, learner.name, learner.avatar_path
            ), ranked AS (
                SELECT aggregated.*,
                       row_number() OVER (
                           ORDER BY total_points DESC,
                                    challenges_solved DESC,
                                    last_solved_at ASC,
                                    user_id ASC
                       )::bigint AS rank,
                       count(*) OVER ()::bigint AS total_participants
                FROM aggregated
            )
            SELECT ranked.*
            FROM ranked
            WHERE rank <= ? OR user_id = ?
            ORDER BY rank
            SQL, [$tenant->id, $limit, $ownUserId]);

        $entries = [];
        $own = null;
        $totalParticipants = 0;

        foreach ($rows as $row) {
            $entry = [
                'user_id' => (int) $row->user_id,
                'display_name' => (string) $row->display_name,
                'avatar_path' => $row->avatar_path,
                'total_points' => (int) $row->total_points,
                'challenges_solved' => (int) $row->challenges_solved,
                'last_solved_at' => (string) $row->last_solved_at,
                'rank' => (int) $row->rank,
            ];
            $totalParticipants = (int) $row->total_participants;

            if ($entry['rank'] <= $limit) {
                $entries[] = $entry;
            }
            if ($entry['user_id'] === $ownUserId) {
                $own = $entry;
            }
        }

        return [
            'entries' => $entries,
            'own' => $own,
            'total_participants' => $totalParticipants,
        ];
    }
}
