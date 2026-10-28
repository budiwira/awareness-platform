<?php

namespace App\Services\Reporting\Course;

use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class PathPerformanceReadModel
{
    public function __construct(private DatabaseManager $database) {}

    /** @return array<string, mixed> */
    public function forTenant(string $tenantId, CourseReportRange $range, ?int $pathId = null): array
    {
        if ($pathId !== null) {
            $this->assertTenantPath($tenantId, $pathId);
        }

        $cutoff = $range->upperExclusive;
        $query = $this->cohort($tenantId, $range, $pathId)
            ->leftJoin('learning_path_assignment_courses as snapshot', 'snapshot.learning_path_assignment_id', '=', 'path_assignment.id')
            ->leftJoin('course_assignments as child_assignment', 'child_assignment.id', '=', 'snapshot.course_assignment_id')
            ->groupBy([
                'path_assignment.learning_path_id',
                'path_assignment.path_code_snapshot',
                'path_assignment.path_name_snapshot',
            ])
            ->orderBy('path_assignment.path_name_snapshot')
            ->select([
                'path_assignment.learning_path_id',
                'path_assignment.path_code_snapshot',
                'path_assignment.path_name_snapshot',
            ])
            ->selectRaw('COUNT(DISTINCT path_assignment.id) AS issued')
            ->selectRaw('COUNT(DISTINCT path_assignment.id) FILTER (WHERE path_assignment.cancelled_at IS NOT NULL AND path_assignment.cancelled_at < ?) AS cancelled', [$cutoff])
            ->selectRaw('COUNT(DISTINCT path_assignment.id) FILTER (WHERE path_assignment.completed_at IS NOT NULL AND path_assignment.completed_at < ? AND (path_assignment.cancelled_at IS NULL OR path_assignment.cancelled_at >= ?)) AS completed', [$cutoff, $cutoff])
            ->selectRaw('COUNT(DISTINCT path_assignment.id) FILTER (WHERE (path_assignment.completed_at IS NULL OR path_assignment.completed_at >= ?) AND (path_assignment.cancelled_at IS NULL OR path_assignment.cancelled_at >= ?)) AS active', [$cutoff, $cutoff])
            ->selectRaw('COUNT(DISTINCT path_assignment.id) FILTER (WHERE path_assignment.cancelled_at IS NULL OR path_assignment.cancelled_at >= ?) AS completion_denominator', [$cutoff])
            ->selectRaw('COUNT(DISTINCT path_assignment.id) FILTER (WHERE path_assignment.completed_at IS NOT NULL AND path_assignment.completed_at < ? AND (path_assignment.cancelled_at IS NULL OR path_assignment.cancelled_at >= ?)) AS completion_numerator', [$cutoff, $cutoff])
            ->selectRaw('COUNT(snapshot.id) FILTER (WHERE snapshot.is_required AND (path_assignment.cancelled_at IS NULL OR path_assignment.cancelled_at >= ?)) AS required_total', [$cutoff])
            ->selectRaw('COUNT(snapshot.id) FILTER (WHERE snapshot.is_required AND child_assignment.completed_at IS NOT NULL AND child_assignment.completed_at < ? AND (path_assignment.cancelled_at IS NULL OR path_assignment.cancelled_at >= ?)) AS required_completed', [$cutoff, $cutoff])
            ->selectRaw("COUNT(DISTINCT path_assignment.id) FILTER (WHERE path_assignment.status = 'active' AND snapshot.is_required AND child_assignment.status IN ('needs_attention', 'cancelled')) AS blocked_active");

        $paginator = $query->paginate(12, ['*'], 'path_page')->withQueryString();
        $rows = collect($paginator->items())->map(function (object $row): array {
            $denominator = (int) $row->completion_denominator;
            $numerator = (int) $row->completion_numerator;
            $requiredTotal = (int) $row->required_total;
            $requiredCompleted = (int) $row->required_completed;

            return [
                'learning_path_id' => (int) $row->learning_path_id,
                'code_snapshot' => (string) $row->path_code_snapshot,
                'name_snapshot' => (string) $row->path_name_snapshot,
                'issued' => (int) $row->issued,
                'active' => (int) $row->active,
                'completed' => (int) $row->completed,
                'cancelled' => (int) $row->cancelled,
                'completion' => $this->metric($numerator, $denominator),
                'required_progress' => $this->metric($requiredCompleted, $requiredTotal),
                'blocked_active' => (int) $row->blocked_active,
            ];
        })->all();

        /** @var array<string, mixed> $paths */
        $paths = $paginator->toArray();
        $paths['data'] = $rows;

        return [
            'paths' => $paths,
            'detail' => $pathId === null ? null : $this->detail($tenantId, $range, $pathId),
            'definitions' => [
                'cohort_basis' => 'assigned_at',
                'cutoff' => $range->upperExclusive->toIso8601ZuluString(),
                'snapshot_source' => 'learning_path_assignments_and_courses',
                'optional_rows' => 'excluded_from_required_progress',
                'blocked_label' => 'Perlu perhatian administrator',
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function detail(string $tenantId, CourseReportRange $range, int $pathId): array
    {
        $cutoff = $range->upperExclusive;
        $assignments = $this->cohort($tenantId, $range, $pathId)
            ->join('users as learner', function ($join): void {
                $join->on('learner.id', '=', 'path_assignment.learner_id')
                    ->on('learner.tenant_id', '=', 'path_assignment.tenant_id');
            })
            ->leftJoin('learning_path_assignment_courses as snapshot', 'snapshot.learning_path_assignment_id', '=', 'path_assignment.id')
            ->leftJoin('course_assignments as child_assignment', 'child_assignment.id', '=', 'snapshot.course_assignment_id')
            ->groupBy([
                'path_assignment.id', 'learner.name', 'learner.email',
                'path_assignment.path_code_snapshot', 'path_assignment.path_name_snapshot',
                'path_assignment.status', 'path_assignment.assigned_at',
                'path_assignment.completed_at', 'path_assignment.cancelled_at',
            ])
            ->orderByDesc('path_assignment.assigned_at')
            ->orderByDesc('path_assignment.id')
            ->select([
                'path_assignment.id', 'learner.name as learner_name', 'learner.email',
                'path_assignment.path_code_snapshot', 'path_assignment.path_name_snapshot',
                'path_assignment.status', 'path_assignment.assigned_at',
                'path_assignment.completed_at', 'path_assignment.cancelled_at',
            ])
            ->selectRaw('COUNT(snapshot.id) FILTER (WHERE snapshot.is_required) AS required_total')
            ->selectRaw('COUNT(snapshot.id) FILTER (WHERE snapshot.is_required AND child_assignment.completed_at IS NOT NULL AND child_assignment.completed_at < ?) AS required_completed', [$cutoff])
            ->selectRaw("COUNT(snapshot.id) FILTER (WHERE snapshot.is_required AND child_assignment.status IN ('needs_attention', 'cancelled')) AS blocked_required")
            ->paginate(15, ['*'], 'path_assignment_page')
            ->withQueryString();

        $assignmentIds = collect($assignments->items())->map(fn (object $row): int => (int) $row->id)->all();
        $courses = $assignmentIds === [] ? collect() : $this->database->connection()->table('learning_path_assignment_courses as snapshot')
            ->join('course_versions as version', 'version.id', '=', 'snapshot.course_version_id')
            ->join('course_assignments as child_assignment', 'child_assignment.id', '=', 'snapshot.course_assignment_id')
            ->where('snapshot.tenant_id', $tenantId)
            ->whereIn('snapshot.learning_path_assignment_id', $assignmentIds)
            ->orderBy('snapshot.learning_path_assignment_id')
            ->orderBy('snapshot.position')
            ->get([
                'snapshot.learning_path_assignment_id', 'snapshot.position', 'snapshot.is_required',
                'snapshot.course_assignment_id', 'version.title', 'version.version_number',
                'child_assignment.status as assignment_status',
            ])
            ->groupBy('learning_path_assignment_id');

        $data = collect($assignments->items())->map(function (object $row) use ($courses): array {
            $requiredTotal = (int) $row->required_total;
            $requiredCompleted = (int) $row->required_completed;

            return [
                'id' => (int) $row->id,
                'learner' => (string) $row->learner_name,
                'email' => (string) $row->email,
                'code_snapshot' => (string) $row->path_code_snapshot,
                'name_snapshot' => (string) $row->path_name_snapshot,
                'status' => (string) $row->status,
                'assigned_at' => (string) $row->assigned_at,
                'completed_at' => $row->completed_at === null ? null : (string) $row->completed_at,
                'cancelled_at' => $row->cancelled_at === null ? null : (string) $row->cancelled_at,
                'required_progress' => $this->metric($requiredCompleted, $requiredTotal),
                'blocked' => (int) $row->blocked_required > 0,
                'detail_url' => Route::has('tenant.learning-path-assignments.show')
                    ? route('tenant.learning-path-assignments.show', $row->id)
                    : null,
                'courses' => collect($courses->get($row->id, collect()))->map(fn (object $course): array => [
                    'position' => (int) $course->position,
                    'required' => (bool) $course->is_required,
                    'title' => (string) $course->title,
                    'version_number' => (int) $course->version_number,
                    'assignment_status' => (string) $course->assignment_status,
                ])->all(),
            ];
        })->all();

        /** @var array<string, mixed> $page */
        $page = $assignments->toArray();
        $page['data'] = $data;

        return ['assignments' => $page];
    }

    private function cohort(string $tenantId, CourseReportRange $range, ?int $pathId): Builder
    {
        return $this->database->connection()->table('learning_path_assignments as path_assignment')
            ->where('path_assignment.tenant_id', $tenantId)
            ->where('path_assignment.assigned_at', '>=', $range->from)
            ->where('path_assignment.assigned_at', '<', $range->upperExclusive)
            ->when($pathId !== null, fn (Builder $query) => $query->where('path_assignment.learning_path_id', $pathId));
    }

    private function assertTenantPath(string $tenantId, int $pathId): void
    {
        $exists = $this->database->connection()->table('learning_path_assignments')
            ->where('tenant_id', $tenantId)
            ->where('learning_path_id', $pathId)
            ->exists();

        if (! $exists) {
            throw new NotFoundHttpException;
        }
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
