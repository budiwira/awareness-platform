<?php

namespace App\Services\Reporting\Course;

use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Route;

final class RemediationPerformanceReadModel
{
    public function __construct(private DatabaseManager $database) {}

    /** @return array<string, mixed> */
    public function forTenant(string $tenantId, CourseReportRange $range, ?string $status = null): array
    {
        $cutoff = $range->upperExclusive;
        $cohort = $this->cohort($tenantId, $range);
        $metrics = (clone $cohort)
            ->selectRaw('COUNT(*) AS issued')
            ->selectRaw('COUNT(*) FILTER (WHERE remediation.cancelled_at IS NOT NULL AND remediation.cancelled_at < ?) AS cancelled', [$cutoff])
            ->selectRaw('COUNT(*) FILTER (WHERE remediation.completed_at IS NOT NULL AND remediation.completed_at < ? AND (remediation.cancelled_at IS NULL OR remediation.cancelled_at >= ?)) AS completed', [$cutoff, $cutoff])
            ->selectRaw('COUNT(*) FILTER (WHERE (remediation.completed_at IS NULL OR remediation.completed_at >= ?) AND (remediation.cancelled_at IS NULL OR remediation.cancelled_at >= ?)) AS active', [$cutoff, $cutoff])
            ->selectRaw('COUNT(*) FILTER (WHERE remediation.cancelled_at IS NULL OR remediation.cancelled_at >= ?) AS completion_denominator', [$cutoff])
            ->selectRaw('COUNT(*) FILTER (WHERE remediation.completed_at IS NOT NULL AND remediation.completed_at < ? AND (remediation.cancelled_at IS NULL OR remediation.cancelled_at >= ?)) AS completion_numerator', [$cutoff, $cutoff])
            ->first();

        $denominator = (int) $metrics->completion_denominator;
        $numerator = (int) $metrics->completion_numerator;

        return [
            'summary' => [
                'issued' => (int) $metrics->issued,
                'active' => (int) $metrics->active,
                'completed' => (int) $metrics->completed,
                'cancelled' => (int) $metrics->cancelled,
                'completion' => $this->metric($numerator, $denominator),
            ],
            'source_distribution' => $this->distribution($tenantId, $range, 'source'),
            'target_distribution' => $this->distribution($tenantId, $range, 'target'),
            'detail' => $this->detail($tenantId, $range, $status),
            'definitions' => [
                'cohort_basis' => 'assigned_at',
                'cutoff' => $cutoff->toIso8601ZuluString(),
                'provenance_source' => 'course_targeted_remediations',
                'admin_reason_exposed' => false,
                'multi_hop' => false,
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function distribution(string $tenantId, CourseReportRange $range, string $side): array
    {
        $courseColumn = $side.'_course_id';
        $versionColumn = $side.'_course_version_id';

        return $this->cohort($tenantId, $range)
            ->join("course_versions as {$side}_version", "{$side}_version.id", '=', "remediation.{$versionColumn}")
            ->groupBy(["remediation.{$courseColumn}", "remediation.{$versionColumn}", "{$side}_version.title", "{$side}_version.version_number"])
            ->orderByDesc('remediation_count')
            ->orderBy("{$side}_version.title")
            ->limit(10)
            ->get([
                "remediation.{$courseColumn} as course_id",
                "remediation.{$versionColumn} as course_version_id",
                "{$side}_version.title",
                "{$side}_version.version_number",
                $this->database->connection()->raw('COUNT(*) AS remediation_count'),
            ])
            ->map(fn (object $row): array => [
                'course_id' => (int) $row->course_id,
                'course_version_id' => (int) $row->course_version_id,
                'title' => (string) $row->title,
                'version_number' => (int) $row->version_number,
                'count' => (int) $row->remediation_count,
            ])->all();
    }

    /** @return array<string, mixed> */
    private function detail(string $tenantId, CourseReportRange $range, ?string $status): array
    {
        $paginator = $this->cohort($tenantId, $range)
            ->join('users as learner', function ($join): void {
                $join->on('learner.id', '=', 'remediation.learner_id')
                    ->on('learner.tenant_id', '=', 'remediation.tenant_id');
            })
            ->join('course_versions as source_version', 'source_version.id', '=', 'remediation.source_course_version_id')
            ->join('course_versions as target_version', 'target_version.id', '=', 'remediation.target_course_version_id')
            ->join('learning_items as source_item', 'source_item.id', '=', 'remediation.source_learning_item_id')
            ->join('course_assignments as target_assignment', 'target_assignment.id', '=', 'remediation.target_course_assignment_id')
            ->when($status !== null, fn (Builder $query) => $query->where('remediation.status', $status))
            ->orderByDesc('remediation.assigned_at')
            ->orderByDesc('remediation.id')
            ->paginate(15, [
                'remediation.id', 'learner.name as learner_name', 'learner.email',
                'remediation.status', 'remediation.assigned_at', 'remediation.completed_at', 'remediation.cancelled_at',
                'source_version.title as source_title', 'source_version.version_number as source_version_number',
                'source_item.title as quiz_title',
                'target_version.title as target_title', 'target_version.version_number as target_version_number',
                'target_assignment.status as target_assignment_status',
            ], 'remediation_page')
            ->withQueryString();

        $data = collect($paginator->items())->map(fn (object $row): array => [
            'id' => (int) $row->id,
            'learner' => (string) $row->learner_name,
            'email' => (string) $row->email,
            'status' => (string) $row->status,
            'assigned_at' => (string) $row->assigned_at,
            'completed_at' => $row->completed_at === null ? null : (string) $row->completed_at,
            'cancelled_at' => $row->cancelled_at === null ? null : (string) $row->cancelled_at,
            'source' => [
                'course' => (string) $row->source_title,
                'version_number' => (int) $row->source_version_number,
                'quiz' => (string) $row->quiz_title,
            ],
            'target' => [
                'course' => (string) $row->target_title,
                'version_number' => (int) $row->target_version_number,
                'assignment_status' => (string) $row->target_assignment_status,
                'blocked' => (string) $row->status === 'active' && (string) $row->target_assignment_status === 'cancelled',
            ],
            'detail_url' => Route::has('tenant.targeted-remediations.show')
                ? route('tenant.targeted-remediations.show', $row->id)
                : null,
        ])->all();

        /** @var array<string, mixed> $page */
        $page = $paginator->toArray();
        $page['data'] = $data;

        return $page;
    }

    private function cohort(string $tenantId, CourseReportRange $range): Builder
    {
        return $this->database->connection()->table('course_targeted_remediations as remediation')
            ->where('remediation.tenant_id', $tenantId)
            ->where('remediation.assigned_at', '>=', $range->from)
            ->where('remediation.assigned_at', '<', $range->upperExclusive);
    }

    /** @return array{numerator:int, denominator:int, percentage:float|null} */
    private function metric(int $numerator, int $denominator): array
    {
        return [
            'numerator' => $numerator,
            'denominator' => $denominator,
            'percentage' => $denominator === 0 ? null : round(($numerator / $denominator) * 100, 1),
        ];
    }
}
