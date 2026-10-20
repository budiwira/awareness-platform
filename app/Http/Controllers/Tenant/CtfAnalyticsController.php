<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Services\Reporting\CtfTenantAnalyticsService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CtfAnalyticsController extends Controller
{
    public function __construct(private readonly CtfTenantAnalyticsService $analytics) {}

    public function __invoke(Request $request): Response
    {
        abort_unless($request->user()?->isTenantAdmin(), 403);

        $projection = $this->analytics->allTime();
        abort_unless(($projection['status'] ?? null) === 'available', 403);

        $cohort = $projection['current_cohort'] ?? [];
        $historical = $projection['historical_totals'] ?? [];
        $solveRate = $projection['solve_rate'] ?? [];
        $averageAttempts = $projection['average_attempts_to_solve'] ?? [];
        $categoryCoverage = $projection['category_evidence_coverage'] ?? [];
        $categories = collect($projection['category_performance'] ?? [])
            ->filter(fn (mixed $category): bool => is_array($category))
            ->map(fn (array $category): array => [
                'category' => (string) ($category['category'] ?? ''),
                'unique_attempted_learners' => (int) ($category['unique_attempted_learners'] ?? 0),
                'attempted_learner_versions' => (int) ($category['attempted_learner_versions'] ?? 0),
                'solved_attempted_pairs' => (int) ($category['solved_attempted_pairs'] ?? 0),
                'solve_rate' => $this->nullableFloat($category['solve_rate'] ?? null),
                'average_attempts_to_solve' => $this->nullableFloat($category['average_attempts_to_solve'] ?? null),
                'attempt_evidence_coverage' => [
                    'results_total' => (int) ($category['attempt_evidence_coverage']['results_total'] ?? 0),
                    'results_included' => (int) ($category['attempt_evidence_coverage']['results_included'] ?? 0),
                    'results_missing_attempt_evidence' => (int) ($category['attempt_evidence_coverage']['results_missing_attempt_evidence'] ?? 0),
                ],
            ])
            ->values()
            ->all();
        $challengeMetrics = collect($projection['hardest_challenges'] ?? [])
            ->filter(fn (mixed $challenge): bool => is_array($challenge));
        $hardestChallenges = $challengeMetrics
            ->filter(fn (array $challenge): bool => ($challenge['sample_sufficient'] ?? false) === true)
            ->take(5)
            ->map(fn (array $challenge): array => [
                'challenge_id' => (int) ($challenge['challenge_id'] ?? 0),
                'title' => (string) ($challenge['title'] ?? ''),
                'unique_attempted_learners' => (int) ($challenge['unique_attempted_learners'] ?? 0),
                'solved_attempted_pairs' => (int) ($challenge['solved_attempted_pairs'] ?? 0),
                'solve_rate' => $this->nullableFloat($challenge['solve_rate'] ?? null),
                'average_attempts_to_solve' => $this->nullableFloat($challenge['average_attempts_to_solve'] ?? null),
                'sample_sufficient' => true,
                'attempt_evidence_coverage' => [
                    'results_included' => (int) ($challenge['attempt_evidence_coverage']['results_included'] ?? 0),
                    'results_missing_attempt_evidence' => (int) ($challenge['attempt_evidence_coverage']['results_missing_attempt_evidence'] ?? 0),
                    'results_missing_version_provenance' => (int) ($challenge['attempt_evidence_coverage']['results_missing_version_provenance'] ?? 0),
                ],
            ])
            ->values()
            ->all();

        return Inertia::render('Tenant/Reports/Ctf', [
            'analytics' => [
                'scope' => 'all_time',
                'current_cohort' => [
                    'eligible_learners' => (int) ($cohort['eligible_learners'] ?? 0),
                    'participants' => (int) ($cohort['participants'] ?? 0),
                    'participation_rate' => $this->nullableFloat($cohort['participation_rate'] ?? null),
                ],
                'historical_totals' => [
                    'learners_solved' => (int) ($historical['learners_solved'] ?? 0),
                    'challenges_solved' => (int) ($historical['challenges_solved'] ?? 0),
                    'competitive_points_awarded' => (int) ($historical['competitive_points_awarded'] ?? 0),
                ],
                'solve_rate' => [
                    'attempted_pairs' => (int) ($solveRate['attempted_pairs'] ?? 0),
                    'solved_attempted_pairs' => (int) ($solveRate['solved_attempted_pairs'] ?? 0),
                    'rate' => $this->nullableFloat($solveRate['rate'] ?? null),
                    'legacy_result_without_attempt_evidence' => (int) ($solveRate['legacy_result_without_attempt_evidence'] ?? 0),
                ],
                'average_attempts_to_solve' => [
                    'value' => $this->nullableFloat($averageAttempts['value'] ?? null),
                    'results_included' => (int) ($averageAttempts['results_included'] ?? 0),
                    'results_missing_attempt_evidence' => (int) ($averageAttempts['results_missing_attempt_evidence'] ?? 0),
                    'results_missing_version_provenance' => (int) ($averageAttempts['results_missing_version_provenance'] ?? 0),
                ],
                'category_performance' => $categories,
                'category_evidence_coverage' => [
                    'results_missing_version_provenance' => (int) ($categoryCoverage['results_missing_version_provenance'] ?? 0),
                ],
                'hardest_challenges' => $hardestChallenges,
                'hardest_evidence' => [
                    'sample_threshold' => 5,
                    'insufficient_sample_count' => $challengeMetrics
                        ->reject(fn (array $challenge): bool => ($challenge['sample_sufficient'] ?? false) === true)
                        ->count(),
                ],
            ],
        ]);
    }

    private function nullableFloat(mixed $value): ?float
    {
        return $value === null ? null : (float) $value;
    }
}
