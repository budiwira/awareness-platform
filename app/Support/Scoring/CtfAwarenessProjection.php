<?php

namespace App\Support\Scoring;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CtfAwarenessProjection
{
    public function eligibleWeight(): int
    {
        return (int) $this->eligibleChallenges()->sum('challenge.awareness_score_weight');
    }

    /**
     * Return one awareness contribution per solved eligible Challenge identity.
     *
     * @param  Collection<int, int>|array<int, int>  $userIds
     * @return Collection<int, CtfAwarenessContribution>
     */
    public function contributionsForUsers(string $tenantId, Collection|array $userIds): Collection
    {
        $ids = collect($userIds)->map(fn ($id): int => (int) $id)->unique()->values();

        if ($ids->isEmpty()) {
            return collect();
        }

        return $this->eligibleChallenges()
            ->join('ctf_solves as result', 'result.challenge_id', '=', 'challenge.id')
            ->where('result.tenant_id', $tenantId)
            ->whereIn('result.user_id', $ids)
            ->select([
                'result.user_id',
                'challenge.id as challenge_id',
                'challenge.awareness_score_weight',
            ])
            ->orderBy('result.user_id')
            ->orderBy('challenge.id')
            ->get()
            ->map(fn (object $row): CtfAwarenessContribution => new CtfAwarenessContribution(
                user_id: (int) $row->user_id,
                challenge_id: (int) $row->challenge_id,
                awareness_score_weight: (int) $row->awareness_score_weight,
            ));
    }

    /** @return Collection<int, CtfAwarenessContribution> */
    public function contributionsForUser(string $tenantId, int $userId): Collection
    {
        return $this->contributionsForUsers($tenantId, [$userId]);
    }

    private function eligibleChallenges(): Builder
    {
        return DB::table('ctf_challenges as challenge')
            ->join('ctf_challenge_versions as current_version', function ($join): void {
                $join->on('current_version.id', '=', 'challenge.current_published_version_id')
                    ->where('current_version.state', 'published');
            })
            ->where('challenge.lifecycle_state', 'active')
            ->where('challenge.awareness_score_enabled', true)
            ->whereNotNull('challenge.current_published_version_id');
    }
}
