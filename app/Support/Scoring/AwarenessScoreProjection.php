<?php

namespace App\Support\Scoring;

use App\Models\CaseParticipation;
use App\Models\ModuleAssignment;
use App\Models\PhishingTarget;
use App\Models\QuizAttempt;
use App\Models\Tenant;
use App\Models\TtxScore;
use App\Models\User;
use App\Services\TenantEntitlement;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;

final class AwarenessScoreProjection
{
    public function __construct(
        private readonly AwarenessScore $score,
        private readonly CtfAwarenessProjection $ctf,
        private readonly TenantEntitlement $entitlement,
    ) {}

    /** @return array{status: string, assessed: bool, overall: int, display: string, breakdown: array<int, array<string, mixed>>} */
    public function forLearner(User $learner): array
    {
        $score = $this->forLearners(collect([$learner]))->get($learner->id);
        if (! is_array($score)) {
            throw new AuthorizationException('Proyeksi Awareness Score tidak tersedia.');
        }

        return $score;
    }

    /**
     * Build the same tenant-scoped score contract for every learner consumer.
     * Subject and tenant identifiers come only from authorized User models.
     *
     * @param  Collection<int, User>  $learners
     * @return Collection<int, array{status: string, assessed: bool, overall: int, display: string, breakdown: array<int, array<string, mixed>>}> keyed by learner id
     */
    public function forLearners(Collection $learners): Collection
    {
        if ($learners->isEmpty()) {
            return collect();
        }

        $learners->each(fn (User $learner) => $this->authorizeSubject($learner));
        $tenantIds = $learners->pluck('tenant_id')->unique()->values();
        if ($tenantIds->count() !== 1) {
            throw new AuthorizationException('Awareness Score hanya dapat diproyeksikan untuk satu tenant.');
        }

        $tenantId = (string) $tenantIds->first();
        $tenant = $learners->first()->tenant;
        if (! $tenant instanceof Tenant || (string) $tenant->id !== $tenantId) {
            throw new AuthorizationException('Tenant learner tidak valid.');
        }

        $userIds = $learners->pluck('id')->map(fn (mixed $id): int => (int) $id)->values();
        $assignments = ModuleAssignment::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('user_id', $userIds)
            ->get()
            ->groupBy('user_id');
        $attempts = QuizAttempt::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('user_id', $userIds)
            ->whereNull('course_assignment_id')
            ->where('status', 'submitted')
            ->whereNotNull('score')
            ->get()
            ->groupBy('user_id');
        $cases = CaseParticipation::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('user_id', $userIds)
            ->where('status', 'completed')
            ->whereNotNull('score')
            ->get()
            ->groupBy('user_id');
        $ttxScores = TtxScore::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('user_id', $userIds)
            ->whereNotNull('score')
            ->get()
            ->groupBy('user_id');
        $phishingClicks = PhishingTarget::query()
            ->whereIn('user_id', $userIds)
            ->where('status', 'clicked')
            ->whereNotNull('clicked_at')
            ->whereHas('campaign', fn ($query) => $query
                ->where('tenant_id', $tenantId)
                ->where('status', '!=', 'draft'))
            ->get()
            ->groupBy('user_id');
        $ctfContributions = $this->ctf
            ->contributionsForUsers($tenantId, $userIds)
            ->groupBy('user_id');
        $totalCtfAwarenessWeight = $this->ctf->eligibleWeight();
        $entitledFeatures = $this->entitlement->getEntitledFeatures($tenant);

        return $learners->mapWithKeys(function (User $learner) use (
            $assignments,
            $attempts,
            $cases,
            $ctfContributions,
            $ttxScores,
            $phishingClicks,
            $totalCtfAwarenessWeight,
            $entitledFeatures,
        ): array {
            return [$learner->id => $this->score->compute(
                $assignments->get($learner->id, collect()),
                $attempts->get($learner->id, collect()),
                $cases->get($learner->id, collect()),
                $ctfContributions->get($learner->id, collect()),
                $ttxScores->get($learner->id, collect()),
                $totalCtfAwarenessWeight,
                $entitledFeatures,
                $phishingClicks->get($learner->id, collect()),
            )];
        });
    }

    private function authorizeSubject(User $learner): void
    {
        if (! $learner->isUser() || ! $learner->is_active || $learner->trashed() || $learner->tenant_id === null) {
            throw new AuthorizationException('Awareness Score hanya tersedia untuk learner aktif.');
        }
    }
}
