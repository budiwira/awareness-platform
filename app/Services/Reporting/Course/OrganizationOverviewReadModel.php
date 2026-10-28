<?php

namespace App\Services\Reporting\Course;

use App\Enums\UserRole;
use Illuminate\Database\DatabaseManager;

final class OrganizationOverviewReadModel
{
    public function __construct(private DatabaseManager $database) {}

    /**
     * @return array{
     *   active_learners: int,
     *   assignment_cycles: int,
     *   unique_learners: int,
     *   cohort_completion: array{numerator: int, denominator: int, percentage: float|null},
     *   completions: int,
     *   needs_attention: int,
     *   cancelled: int
     * }
     */
    public function forTenant(string $tenantId, CourseReportRange $range): array
    {
        $connection = $this->database->connection();
        $activeLearners = $connection->table('users')
            ->where('tenant_id', $tenantId)
            ->where('role', UserRole::User->value)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->count();

        $cohort = $connection->table('course_assignments')
            ->where('tenant_id', $tenantId)
            ->where('assigned_at', '>=', $range->from)
            ->where('assigned_at', '<', $range->upperExclusive)
            ->selectRaw('COUNT(*) AS assignment_cycles')
            ->selectRaw('COUNT(DISTINCT learner_id) AS unique_learners')
            ->selectRaw(
                'COUNT(*) FILTER (WHERE cancelled_at IS NULL OR cancelled_at >= ?) AS denominator',
                [$range->upperExclusive],
            )
            ->selectRaw(
                'COUNT(*) FILTER (WHERE (cancelled_at IS NULL OR cancelled_at >= ?) AND completed_at IS NOT NULL AND completed_at < ?) AS numerator',
                [$range->upperExclusive, $range->upperExclusive],
            )
            ->selectRaw(
                'COUNT(*) FILTER (WHERE cancelled_at IS NOT NULL AND cancelled_at < ?) AS cancelled',
                [$range->upperExclusive],
            )
            ->first();

        $denominator = (int) ($cohort->denominator ?? 0);
        $numerator = (int) ($cohort->numerator ?? 0);

        return [
            'active_learners' => (int) $activeLearners,
            'assignment_cycles' => (int) ($cohort->assignment_cycles ?? 0),
            'unique_learners' => (int) ($cohort->unique_learners ?? 0),
            'cohort_completion' => [
                'numerator' => $numerator,
                'denominator' => $denominator,
                'percentage' => $this->percentage($numerator, $denominator),
            ],
            'completions' => $connection->table('course_assignments')
                ->where('tenant_id', $tenantId)
                ->where('completed_at', '>=', $range->from)
                ->where('completed_at', '<', $range->upperExclusive)
                ->count(),
            'needs_attention' => $connection->table('course_assignments')
                ->where('tenant_id', $tenantId)
                ->where('status', 'needs_attention')
                ->count(),
            'cancelled' => (int) ($cohort->cancelled ?? 0),
        ];
    }

    /** @return list<array{month: string, assignments: int, completions: int}> */
    public function activityTrend(string $tenantId, CourseReportRange $range): array
    {
        $connection = $this->database->connection();
        $assignments = $connection->table('course_assignments')
            ->where('tenant_id', $tenantId)
            ->where('assigned_at', '>=', $range->from)
            ->where('assigned_at', '<', $range->upperExclusive)
            ->selectRaw("to_char(date_trunc('month', assigned_at AT TIME ZONE 'UTC'), 'YYYY-MM') AS month")
            ->selectRaw('COUNT(*) AS total')
            ->groupByRaw("date_trunc('month', assigned_at AT TIME ZONE 'UTC')")
            ->pluck('total', 'month');
        $completions = $connection->table('course_assignments')
            ->where('tenant_id', $tenantId)
            ->where('completed_at', '>=', $range->from)
            ->where('completed_at', '<', $range->upperExclusive)
            ->selectRaw("to_char(date_trunc('month', completed_at AT TIME ZONE 'UTC'), 'YYYY-MM') AS month")
            ->selectRaw('COUNT(*) AS total')
            ->groupByRaw("date_trunc('month', completed_at AT TIME ZONE 'UTC')")
            ->pluck('total', 'month');

        $result = [];
        $month = $range->from->startOfMonth();
        $lastMonth = $range->to->startOfMonth();
        while ($month->lessThanOrEqualTo($lastMonth)) {
            $key = $month->format('Y-m');
            $result[] = [
                'month' => $key,
                'assignments' => (int) ($assignments[$key] ?? 0),
                'completions' => (int) ($completions[$key] ?? 0),
            ];
            $month = $month->addMonth();
        }

        return $result;
    }

    private function percentage(int $numerator, int $denominator): ?float
    {
        return $denominator === 0 ? null : round(($numerator / $denominator) * 100, 1);
    }
}
