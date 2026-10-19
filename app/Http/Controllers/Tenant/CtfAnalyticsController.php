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
            ],
        ]);
    }

    private function nullableFloat(mixed $value): ?float
    {
        return $value === null ? null : (float) $value;
    }
}
