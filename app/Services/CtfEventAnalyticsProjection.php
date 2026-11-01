<?php

namespace App\Services;

use App\Enums\CtfEventMode;
use App\Enums\CtfEventStatus;
use App\Models\CtfEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class CtfEventAnalyticsProjection
{
    public function __construct(
        private CtfEventAnalyticsMetadataProjection $metadata,
        private CtfEventLeaderboardProjection $leaderboard,
        private CtfEventService $events,
    ) {}

    /** @return array<string, mixed> */
    public function forEvent(User $actor, CtfEvent $event): array
    {
        $metadata = $this->metadata->forEvent($actor, $event);
        $event = $this->events->reconcileTimeState($actor, $event);

        $aggregates = DB::transaction(function () use ($actor, $event): array {
            DB::statement(
                'SELECT set_config(\'app.tenant_id\', ?, true), set_config(\'app.user_id\', ?, true), set_config(\'app.role\', ?, true)',
                [(string) $actor->tenant_id, (string) $actor->id, $actor->role->value],
            );

            $summary = DB::selectOne(<<<'SQL'
                SELECT
                    (SELECT count(*) FROM ctf_event_participants WHERE event_id = ? AND tenant_id = ?::uuid)::bigint AS participant_count,
                    (SELECT count(*) FROM ctf_event_teams WHERE event_id = ? AND tenant_id = ?::uuid)::bigint AS team_count,
                    (SELECT count(*) FROM ctf_event_solves WHERE event_id = ? AND tenant_id = ?::uuid)::bigint AS solve_count,
                    (SELECT count(*) FROM ctf_event_attempts WHERE event_id = ? AND tenant_id = ?::uuid AND outcome = 'incorrect')::bigint AS incorrect_attempt_count,
                    CASE WHEN ? = 'individual' THEN
                        (SELECT count(DISTINCT subject_id) FROM (
                            SELECT participant_id AS subject_id FROM ctf_event_attempts WHERE event_id = ? AND tenant_id = ?::uuid AND team_id IS NULL
                            UNION
                            SELECT participant_id AS subject_id FROM ctf_event_solves WHERE event_id = ? AND tenant_id = ?::uuid AND team_id IS NULL
                        ) engaged WHERE subject_id IS NOT NULL)::bigint
                    ELSE
                        (SELECT count(DISTINCT subject_id) FROM (
                            SELECT team_id AS subject_id FROM ctf_event_attempts WHERE event_id = ? AND tenant_id = ?::uuid AND team_id IS NOT NULL
                            UNION
                            SELECT team_id AS subject_id FROM ctf_event_solves WHERE event_id = ? AND tenant_id = ?::uuid AND team_id IS NOT NULL
                        ) engaged WHERE subject_id IS NOT NULL)::bigint
                    END AS engaged_unit_count
                SQL, [
                $event->id, $event->tenant_id,
                $event->id, $event->tenant_id,
                $event->id, $event->tenant_id,
                $event->id, $event->tenant_id,
                $event->mode->value,
                $event->id, $event->tenant_id, $event->id, $event->tenant_id,
                $event->id, $event->tenant_id, $event->id, $event->tenant_id,
            ]);

            $challengeRows = DB::select(<<<'SQL'
                WITH solve_totals AS (
                    SELECT event_challenge_id,
                           count(DISTINCT CASE WHEN ? = 'individual' THEN participant_id ELSE team_id END)::bigint AS solved_units
                    FROM ctf_event_solves
                    WHERE event_id = ? AND tenant_id = ?::uuid
                    GROUP BY event_challenge_id
                ), incorrect_totals AS (
                    SELECT event_challenge_id, count(*)::bigint AS incorrect_attempts
                    FROM ctf_event_attempts
                    WHERE event_id = ? AND tenant_id = ?::uuid AND outcome = 'incorrect'
                    GROUP BY event_challenge_id
                ), activity_totals AS (
                    SELECT event_challenge_id, count(*)::bigint AS activity_count
                    FROM (
                        SELECT event_challenge_id FROM ctf_event_attempts WHERE event_id = ? AND tenant_id = ?::uuid
                        UNION ALL
                        SELECT event_challenge_id FROM ctf_event_solves WHERE event_id = ? AND tenant_id = ?::uuid
                    ) activity
                    GROUP BY event_challenge_id
                )
                SELECT challenge.id AS event_challenge_id,
                       COALESCE(solve_totals.solved_units, 0)::bigint AS solved_units,
                       COALESCE(incorrect_totals.incorrect_attempts, 0)::bigint AS incorrect_attempts,
                       COALESCE(activity_totals.activity_count, 0)::bigint AS activity_count
                FROM ctf_event_challenges challenge
                LEFT JOIN solve_totals ON solve_totals.event_challenge_id = challenge.id
                LEFT JOIN incorrect_totals ON incorrect_totals.event_challenge_id = challenge.id
                LEFT JOIN activity_totals ON activity_totals.event_challenge_id = challenge.id
                WHERE challenge.event_id = ? AND challenge.tenant_id = ?::uuid
                ORDER BY challenge.position, challenge.id
                SQL, [
                $event->mode->value, $event->id, $event->tenant_id,
                $event->id, $event->tenant_id,
                $event->id, $event->tenant_id, $event->id, $event->tenant_id,
                $event->id, $event->tenant_id,
            ]);

            return ['summary' => $summary, 'challenges' => $challengeRows];
        });

        $eligibleUnits = $event->mode === CtfEventMode::Individual
            ? (int) $aggregates['summary']->participant_count
            : (int) $aggregates['summary']->team_count;
        $engagedUnits = (int) $aggregates['summary']->engaged_unit_count;
        $isPreStartWithoutActivity = in_array($event->status, [CtfEventStatus::Draft, CtfEventStatus::Scheduled], true)
            && $engagedUnits === 0;
        $challengeEvidence = collect($aggregates['challenges'])->keyBy(fn (object $row): int => (int) $row->event_challenge_id);
        $challenges = collect($metadata)->map(function (array $item) use ($challengeEvidence, $eligibleUnits): array {
            $evidence = $challengeEvidence->get($item['event_challenge_id']);
            $solvedUnits = (int) $evidence->solved_units;
            $incorrectAttempts = (int) $evidence->incorrect_attempts;
            $activityCount = (int) $evidence->activity_count;

            return [
                ...$item,
                'eligible_units' => $eligibleUnits,
                'solved_units' => $solvedUnits,
                'solve_rate' => $activityCount === 0 ? null : $this->rate($solvedUnits, $eligibleUnits),
                'incorrect_attempts' => $incorrectAttempts,
                'has_activity' => $activityCount > 0,
                'status_label' => match (true) {
                    $activityCount === 0 => 'Belum ada aktivitas',
                    $solvedUnits === 0 => 'Belum terselesaikan',
                    $solvedUnits === $eligibleUnits => 'Terselesaikan semua',
                    default => 'Aktivitas berlangsung',
                },
            ];
        })->values();

        $categories = $challenges->groupBy('category')->map(function ($items, string $category) use ($eligibleUnits): array {
            $challengeCount = $items->count();
            $successfulSolves = (int) $items->sum('solved_units');
            $hasActivity = $items->contains(fn (array $item): bool => $item['has_activity']);
            $opportunities = $eligibleUnits * $challengeCount;

            return [
                'category' => $category,
                'challenge_count' => $challengeCount,
                'solve_opportunities' => $opportunities,
                'successful_solves' => $successfulSolves,
                'solve_rate' => $hasActivity ? $this->rate($successfulSolves, $opportunities) : null,
            ];
        })->sortBy('category')->values();

        $hardest = $challenges
            ->filter(fn (array $item): bool => $eligibleUnits > 0 && $item['has_activity'])
            ->sort(function (array $left, array $right): int {
                return [$left['solve_rate'], -$left['incorrect_attempts'], $left['position'], $left['event_challenge_id']]
                    <=> [$right['solve_rate'], -$right['incorrect_attempts'], $right['position'], $right['event_challenge_id']];
            })
            ->first();

        $leaderboard = $event->status === CtfEventStatus::Draft
            ? ['event_id' => $event->id, 'mode' => $event->mode->value, 'status' => $event->status->value, 'entries' => [], 'own' => null]
            : $this->leaderboard->leaderboard($actor, $event);

        return [
            'event' => [
                'id' => $event->id,
                'title' => $event->title,
                'status' => $event->status->value,
                'mode' => $event->mode->value,
                'starts_at' => $event->starts_at->toIso8601String(),
                'ends_at' => $event->ends_at->toIso8601String(),
            ],
            'summary' => [
                'challenge_count' => $challenges->count(),
                'participant_count' => (int) $aggregates['summary']->participant_count,
                'team_count' => $event->mode === CtfEventMode::Team ? (int) $aggregates['summary']->team_count : null,
                'solve_count' => (int) $aggregates['summary']->solve_count,
                'incorrect_attempt_count' => (int) $aggregates['summary']->incorrect_attempt_count,
                'eligible_unit_count' => $eligibleUnits,
                'engaged_unit_count' => $engagedUnits,
                'engagement_rate' => $isPreStartWithoutActivity ? null : $this->rate($engagedUnits, $eligibleUnits),
                'total_possible_snapshot_points' => (int) $challenges->sum('points_snapshot'),
            ],
            'challenges' => $challenges->all(),
            'hardest_challenge' => $hardest,
            'categories' => $categories->all(),
            'leaderboard' => $leaderboard,
            'state_message' => match ($event->status) {
                CtfEventStatus::Draft => 'Belum ada aktivitas. Event masih dalam konfigurasi.',
                CtfEventStatus::Scheduled => 'Event belum dimulai. Aktivitas dan standings masih nol.',
                CtfEventStatus::Active => 'Menampilkan evidence Event yang tersimpan saat halaman dimuat.',
                CtfEventStatus::Completed => 'Event selesai. Analytics dan standings bersifat final.',
                CtfEventStatus::Cancelled => 'Cancelled. Evidence sebelum pembatalan tetap dipertahankan.',
            },
        ];
    }

    private function rate(int $numerator, int $denominator): ?float
    {
        return $denominator === 0 ? null : round(($numerator / $denominator) * 100, 2);
    }
}
