<?php

namespace App\Services;

use App\Enums\CtfEventMode;
use App\Enums\CtfEventStatus;
use App\Models\CtfEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class CtfEventLeaderboardProjection
{
    /**
     * @return array{
     *     event_id: int,
     *     mode: string,
     *     status: string,
     *     entries: list<array<string, int|string|null>>
     * }
     */
    public function leaderboard(User $actor, CtfEvent $event): array
    {
        abort_unless($actor->isTenantAdmin() || $actor->isUser(), 403);
        abort_if(! $actor->is_active || $actor->deleted_at !== null, 403);
        abort_if($actor->tenant_id === null || $actor->tenant_id !== $event->tenant_id, 404);

        return DB::transaction(function () use ($actor, $event): array {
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
            $rows = $mode === CtfEventMode::Individual
                ? $this->individualRows((int) $authorizedEvent->id, (string) $actor->tenant_id)
                : $this->teamRows((int) $authorizedEvent->id, (string) $actor->tenant_id);

            return [
                'event_id' => (int) $authorizedEvent->id,
                'mode' => $mode->value,
                'status' => (string) $authorizedEvent->status,
                'entries' => $rows,
            ];
        });
    }

    /** @return list<array<string, int|string|null>> */
    private function individualRows(int $eventId, string $tenantId): array
    {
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
            SELECT * FROM ranked ORDER BY rank
            SQL, [$eventId, $tenantId]);

        return array_map(static fn (object $row): array => [
            'rank' => (int) $row->rank,
            'participant_id' => (int) $row->participant_id,
            'user_id' => (int) $row->user_id,
            'display_name' => (string) $row->display_name,
            'avatar_path' => $row->avatar_path === null ? null : (string) $row->avatar_path,
            'total_points' => (int) $row->total_points,
            'challenges_solved' => (int) $row->challenges_solved,
            'last_solved_at' => $row->last_solved_at === null ? null : (string) $row->last_solved_at,
        ], $rows);
    }

    /** @return list<array<string, int|string|null>> */
    private function teamRows(int $eventId, string $tenantId): array
    {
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
            SELECT * FROM ranked ORDER BY rank
            SQL, [$eventId, $tenantId]);

        return array_map(static fn (object $row): array => [
            'rank' => (int) $row->rank,
            'team_id' => (int) $row->team_id,
            'team_name' => (string) $row->team_name,
            'total_points' => (int) $row->total_points,
            'challenges_solved' => (int) $row->challenges_solved,
            'last_solved_at' => $row->last_solved_at === null ? null : (string) $row->last_solved_at,
        ], $rows);
    }
}
