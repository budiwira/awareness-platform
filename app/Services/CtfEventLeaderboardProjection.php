<?php

namespace App\Services;

use App\Enums\CtfEventMode;
use App\Enums\CtfEventStatus;
use App\Models\CtfEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class CtfEventLeaderboardProjection
{
    public const PAGE_SIZE = 20;

    /**
     * @return array{
     *     event_id: int,
     *     mode: string,
     *     status: string,
     *     entries: list<array<string, int|string|null>>,
     *     own: array<string, int|string|null>|null,
     *     pagination: array{current_page: int, per_page: int, total: int, last_page: int, from: int|null, to: int|null}
     * }
     */
    public function leaderboard(User $actor, CtfEvent $event, int $page = 1): array
    {
        abort_unless($actor->isTenantAdmin() || $actor->isUser(), 403);
        abort_if(! $actor->is_active || $actor->deleted_at !== null, 403);
        abort_if($actor->tenant_id === null || $actor->tenant_id !== $event->tenant_id, 404);

        return DB::transaction(function () use ($actor, $event, $page): array {
            DB::statement(
                'SELECT set_config(\'app.tenant_id\', ?, true), set_config(\'app.user_id\', ?, true), set_config(\'app.role\', ?, true)',
                [(string) $actor->tenant_id, (string) $actor->id, $actor->role->value],
            );

            $authorizedEvent = DB::selectOne(<<<'SQL'
                SELECT event.id, event.mode, event.status
                FROM ctf_events event
                WHERE event.id = ?
                  AND event.tenant_id = ?::uuid
                  AND (
                      ? = 'tenant_admin'
                      OR (
                          ? = 'user'
                          AND EXISTS (
                              SELECT 1
                              FROM ctf_event_participants participant
                              WHERE participant.event_id = event.id
                                AND participant.tenant_id = event.tenant_id
                                AND participant.user_id = ?
                          )
                      )
                  )
                SQL, [
                $event->id,
                $actor->tenant_id,
                $actor->role->value,
                $actor->role->value,
                $actor->id,
            ]);

            abort_if($authorizedEvent === null, 404);
            abort_if((string) $authorizedEvent->status === CtfEventStatus::Draft->value, 404);

            $mode = CtfEventMode::from((string) $authorizedEvent->mode);
            if ($mode === CtfEventMode::Individual && $actor->isUser()) {
                $result = $this->learnerIndividualRows(
                    (int) $authorizedEvent->id,
                    (string) $actor->tenant_id,
                    (int) $actor->id,
                    $page,
                );
            } else {
                $result = $mode === CtfEventMode::Individual
                    ? $this->administrativeIndividualRows((int) $authorizedEvent->id, (string) $actor->tenant_id, $page)
                    : $this->teamRows((int) $authorizedEvent->id, (string) $actor->tenant_id, $page);
            }

            return [
                'event_id' => (int) $authorizedEvent->id,
                'mode' => $mode->value,
                'status' => (string) $authorizedEvent->status,
                'entries' => $result['entries'],
                'own' => $result['own'],
                'pagination' => $result['pagination'],
            ];
        });
    }

    /**
     * @return array{
     *     entries: list<array<string, int|string|null>>,
     *     own: null,
     *     pagination: array{current_page: int, per_page: int, total: int, last_page: int, from: int|null, to: int|null}
     * }
     */
    private function administrativeIndividualRows(int $eventId, string $tenantId, int $page): array
    {
        $total = (int) DB::scalar(<<<'SQL'
            SELECT count(*)
            FROM ctf_event_participants participant
            JOIN users learner
              ON learner.id = participant.user_id
             AND learner.tenant_id = participant.tenant_id
            WHERE participant.event_id = ?
              AND participant.tenant_id = ?::uuid
            SQL, [$eventId, $tenantId]);
        $pagination = $this->pagination($page, $total);

        $rows = DB::select(<<<'SQL'
            WITH aggregated AS (
                SELECT participant.id AS participant_id,
                       participant.user_id,
                       learner.name AS display_name,
                       learner.avatar_path,
                       COALESCE(sum(solve.awarded_points_snapshot), 0)::bigint AS total_points,
                       count(solve.id)::bigint AS challenges_solved,
                       max(solve.solved_at) AS last_solved_at
                FROM ctf_event_participants participant
                JOIN users learner
                  ON learner.id = participant.user_id
                 AND learner.tenant_id = participant.tenant_id
                LEFT JOIN ctf_event_solves solve
                  ON solve.event_id = participant.event_id
                 AND solve.participant_id = participant.id
                 AND solve.team_id IS NULL
                WHERE participant.event_id = ?
                  AND participant.tenant_id = ?::uuid
                GROUP BY participant.id, participant.user_id, learner.name, learner.avatar_path
            ), ranked AS (
                SELECT aggregated.*,
                       row_number() OVER (
                           ORDER BY total_points DESC,
                                    challenges_solved DESC,
                                    last_solved_at ASC NULLS LAST,
                                    participant_id ASC
                       )::bigint AS rank
                FROM aggregated
            )
            SELECT * FROM ranked
            WHERE rank BETWEEN ? AND ?
            ORDER BY rank
            SQL, [$eventId, $tenantId, $pagination['from'] ?? 1, $pagination['to'] ?? 0]);

        return [
            'entries' => array_map($this->mapIndividualRow(...), $rows),
            'own' => null,
            'pagination' => $pagination,
        ];
    }

    /**
     * @return array{
     *     entries: list<array<string, int|string|null>>,
     *     own: array<string, int|string|null>|null,
     *     pagination: array{current_page: int, per_page: int, total: int, last_page: int, from: int|null, to: int|null}
     * }
     */
    private function learnerIndividualRows(int $eventId, string $tenantId, int $actorId, int $page): array
    {
        $total = (int) DB::scalar(<<<'SQL'
            SELECT count(*)
            FROM ctf_event_participants participant
            JOIN users learner
              ON learner.id = participant.user_id
             AND learner.tenant_id = participant.tenant_id
            WHERE participant.event_id = ?
              AND participant.tenant_id = ?::uuid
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
            SQL, [$eventId, $tenantId]);
        $pagination = $this->pagination($page, $total);

        $rows = DB::select(<<<'SQL'
            WITH aggregated AS (
                SELECT participant.id AS participant_id,
                       participant.user_id,
                       learner.name AS display_name,
                       learner.avatar_path,
                       COALESCE(sum(solve.awarded_points_snapshot), 0)::bigint AS total_points,
                       count(solve.id)::bigint AS challenges_solved,
                       max(solve.solved_at) AS last_solved_at,
                       (
                           learner.is_active IS TRUE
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
                       ) AS is_public
                FROM ctf_event_participants participant
                JOIN users learner
                  ON learner.id = participant.user_id
                 AND learner.tenant_id = participant.tenant_id
                LEFT JOIN ctf_event_solves solve
                  ON solve.event_id = participant.event_id
                 AND solve.participant_id = participant.id
                 AND solve.team_id IS NULL
                WHERE participant.event_id = ?
                  AND participant.tenant_id = ?::uuid
                GROUP BY participant.id, participant.user_id, learner.name, learner.avatar_path,
                         learner.is_active, learner.deleted_at, learner.show_on_leaderboard,
                         learner.tenant_id, learner.id
            ), public_ranked AS (
                SELECT aggregated.*,
                       row_number() OVER (
                           ORDER BY total_points DESC,
                                    challenges_solved DESC,
                                    last_solved_at ASC NULLS LAST,
                                    participant_id ASC
                       )::bigint AS rank
                FROM aggregated
                WHERE is_public
            ), own_ranked AS (
                SELECT aggregated.*,
                       row_number() OVER (
                           ORDER BY total_points DESC,
                                    challenges_solved DESC,
                                    last_solved_at ASC NULLS LAST,
                                    participant_id ASC
                       )::bigint AS rank
                FROM aggregated
                WHERE is_public OR user_id = ?
            )
            SELECT 'entry'::text AS row_kind, public_ranked.*
            FROM public_ranked
            WHERE rank BETWEEN ? AND ?
            UNION ALL
            SELECT 'own'::text AS row_kind, own_ranked.*
            FROM own_ranked
            WHERE user_id = ?
            ORDER BY row_kind, rank
            SQL, [
            $eventId,
            $tenantId,
            $actorId,
            $pagination['from'] ?? 1,
            $pagination['to'] ?? 0,
            $actorId,
        ]);

        $entries = [];
        $own = null;

        foreach ($rows as $row) {
            $entry = $this->mapIndividualRow($row);
            if ($row->row_kind === 'own') {
                $own = $entry;
            } else {
                $entries[] = $entry;
            }
        }

        return ['entries' => $entries, 'own' => $own, 'pagination' => $pagination];
    }

    /** @return array<string, int|string|null> */
    private function mapIndividualRow(object $row): array
    {
        return [
            'rank' => (int) $row->rank,
            'participant_id' => (int) $row->participant_id,
            'user_id' => (int) $row->user_id,
            'display_name' => (string) $row->display_name,
            'avatar_path' => $row->avatar_path === null ? null : (string) $row->avatar_path,
            'total_points' => (int) $row->total_points,
            'challenges_solved' => (int) $row->challenges_solved,
            'last_solved_at' => $row->last_solved_at === null ? null : (string) $row->last_solved_at,
        ];
    }

    /**
     * @return array{
     *     entries: list<array<string, int|string|null>>,
     *     own: null,
     *     pagination: array{current_page: int, per_page: int, total: int, last_page: int, from: int|null, to: int|null}
     * }
     */
    private function teamRows(int $eventId, string $tenantId, int $page): array
    {
        $total = (int) DB::scalar(<<<'SQL'
            SELECT count(*)
            FROM ctf_event_teams team
            WHERE team.event_id = ?
              AND team.tenant_id = ?::uuid
            SQL, [$eventId, $tenantId]);
        $pagination = $this->pagination($page, $total);

        $rows = DB::select(<<<'SQL'
            WITH aggregated AS (
                SELECT team.id AS team_id,
                       team.name AS team_name,
                       COALESCE(sum(solve.awarded_points_snapshot), 0)::bigint AS total_points,
                       count(solve.id)::bigint AS challenges_solved,
                       max(solve.solved_at) AS last_solved_at
                FROM ctf_event_teams team
                LEFT JOIN ctf_event_solves solve
                  ON solve.event_id = team.event_id
                 AND solve.team_id = team.id
                 AND solve.participant_id IS NULL
                WHERE team.event_id = ?
                  AND team.tenant_id = ?::uuid
                GROUP BY team.id, team.name
            ), ranked AS (
                SELECT aggregated.*,
                       row_number() OVER (
                           ORDER BY total_points DESC,
                                    challenges_solved DESC,
                                    last_solved_at ASC NULLS LAST,
                                    team_id ASC
                       )::bigint AS rank
                FROM aggregated
            )
            SELECT * FROM ranked
            WHERE rank BETWEEN ? AND ?
            ORDER BY rank
            SQL, [$eventId, $tenantId, $pagination['from'] ?? 1, $pagination['to'] ?? 0]);

        return [
            'entries' => array_map(static fn (object $row): array => [
                'rank' => (int) $row->rank,
                'team_id' => (int) $row->team_id,
                'team_name' => (string) $row->team_name,
                'total_points' => (int) $row->total_points,
                'challenges_solved' => (int) $row->challenges_solved,
                'last_solved_at' => $row->last_solved_at === null ? null : (string) $row->last_solved_at,
            ], $rows),
            'own' => null,
            'pagination' => $pagination,
        ];
    }

    /** @return array{current_page: int, per_page: int, total: int, last_page: int, from: int|null, to: int|null} */
    private function pagination(int $requestedPage, int $total): array
    {
        $lastPage = max(1, (int) ceil($total / self::PAGE_SIZE));
        $currentPage = min(max(1, $requestedPage), $lastPage);
        $from = $total === 0 ? null : (($currentPage - 1) * self::PAGE_SIZE) + 1;
        $to = $from === null ? null : min($from + self::PAGE_SIZE - 1, $total);

        return [
            'current_page' => $currentPage,
            'per_page' => self::PAGE_SIZE,
            'total' => $total,
            'last_page' => $lastPage,
            'from' => $from,
            'to' => $to,
        ];
    }
}
