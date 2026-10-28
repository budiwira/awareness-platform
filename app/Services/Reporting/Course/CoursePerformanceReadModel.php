<?php

namespace App\Services\Reporting\Course;

use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use UnexpectedValueException;

final class CoursePerformanceReadModel
{
    public function __construct(private DatabaseManager $database) {}

    /**
     * @return array{
     *   data: list<array{
     *     course_id: int,
     *     course_title: string,
     *     pinned_versions: int,
     *     assignment_cycles: int,
     *     unique_learners: int,
     *     completed: int,
     *     denominator: int,
     *     completion_rate: float|null,
     *     needs_attention: int,
     *     cancelled: int
     *   }>,
     *   current_page: int,
     *   last_page: int,
     *   per_page: int,
     *   total: int,
     *   links: array<int, array{url: string|null, label: string, active: bool}>
     * }
     */
    public function courses(string $tenantId, CourseReportRange $range, ?int $courseId = null): array
    {
        if ($courseId !== null) {
            $this->assertTenantCourse($tenantId, $courseId);
        }

        $query = $this->cohortQuery($tenantId, $range)
            ->join('course_versions as version', 'version.id', '=', 'assignment.course_version_id')
            ->when($courseId !== null, fn (Builder $builder) => $builder->where('assignment.course_id', $courseId))
            ->groupBy('assignment.course_id')
            ->selectRaw('assignment.course_id')
            ->selectRaw('(array_agg(version.title ORDER BY assignment.assigned_at DESC, assignment.id DESC))[1] AS course_title')
            ->selectRaw('COUNT(DISTINCT assignment.course_version_id) AS pinned_versions')
            ->selectRaw('COUNT(*) AS assignment_cycles')
            ->selectRaw('COUNT(DISTINCT assignment.learner_id) AS unique_learners')
            ->selectRaw(
                'COUNT(*) FILTER (WHERE (assignment.cancelled_at IS NULL OR assignment.cancelled_at >= ?) AND assignment.completed_at IS NOT NULL AND assignment.completed_at < ?) AS completed',
                [$range->upperExclusive, $range->upperExclusive],
            )
            ->selectRaw(
                'COUNT(*) FILTER (WHERE assignment.cancelled_at IS NULL OR assignment.cancelled_at >= ?) AS denominator',
                [$range->upperExclusive],
            )
            ->selectRaw(
                'COUNT(*) FILTER (WHERE assignment.cancelled_at IS NOT NULL AND assignment.cancelled_at < ?) AS cancelled',
                [$range->upperExclusive],
            )
            ->orderByRaw('COUNT(*) DESC')
            ->orderBy('course_title');

        $paginator = $query->paginate(12, ['*'], 'performance_page')->withQueryString();
        $courseIds = collect($paginator->items())->pluck('course_id')->map(fn ($id): int => (int) $id);
        $needsAttention = $this->database->connection()->table('course_assignments')
            ->where('tenant_id', $tenantId)
            ->where('status', 'needs_attention')
            ->whereIn('course_id', $courseIds)
            ->selectRaw('course_id, COUNT(*) AS total')
            ->groupBy('course_id')
            ->pluck('total', 'course_id');

        $data = [];
        foreach ($paginator->items() as $row) {
            if (! is_object($row)) {
                throw new UnexpectedValueException('Course performance query returned an invalid row.');
            }

            $values = get_object_vars($row);
            $courseKey = (int) $values['course_id'];
            $denominator = (int) $values['denominator'];
            $completed = (int) $values['completed'];

            $data[] = [
                'course_id' => $courseKey,
                'course_title' => (string) $values['course_title'],
                'pinned_versions' => (int) $values['pinned_versions'],
                'assignment_cycles' => (int) $values['assignment_cycles'],
                'unique_learners' => (int) $values['unique_learners'],
                'completed' => $completed,
                'denominator' => $denominator,
                'completion_rate' => $this->percentage($completed, $denominator),
                'needs_attention' => (int) ($needsAttention[$courseKey] ?? 0),
                'cancelled' => (int) $values['cancelled'],
            ];
        }

        /** @var array{data: list<array<string, mixed>>, current_page: int, last_page: int, per_page: int, total: int, links: array<int, array{url: string|null, label: string, active: bool}>} $result */
        $result = $paginator->toArray();
        $result['data'] = $data;

        return $result;
    }

    /**
     * @return array{
     *   course: array{id: int, title: string}|null,
     *   assignments: array{
     *     data: list<array{id: int, learner: string, email: string, version: string, assigned_at: string, started_at: string|null, completed_at: string|null, status: string}>,
     *     current_page: int,
     *     last_page: int,
     *     per_page: int,
     *     total: int,
     *     links: array<int, array{url: string|null, label: string, active: bool}>
     *   }|null
     * }
     */
    public function drilldown(string $tenantId, CourseReportRange $range, ?int $courseId, ?string $status): array
    {
        if ($courseId === null) {
            return ['course' => null, 'assignments' => null];
        }

        $this->assertTenantCourse($tenantId, $courseId);
        $query = $this->cohortQuery($tenantId, $range)
            ->join('users as learner', function ($join): void {
                $join->on('learner.id', '=', 'assignment.learner_id')
                    ->on('learner.tenant_id', '=', 'assignment.tenant_id');
            })
            ->join('course_versions as version', 'version.id', '=', 'assignment.course_version_id')
            ->where('assignment.course_id', $courseId)
            ->when($status !== null, fn (Builder $builder) => $builder->where('assignment.status', $status))
            ->orderByDesc('assignment.assigned_at')
            ->orderByDesc('assignment.id')
            ->select([
                'assignment.id',
                'learner.name as learner_name',
                'learner.email',
                'version.title as version_title',
                'version.version_number',
                'assignment.assigned_at',
                'assignment.started_at',
                'assignment.completed_at',
                'assignment.status',
            ]);

        $paginator = $query->paginate(15, ['*'], 'page')->withQueryString();
        $title = $paginator->isEmpty()
            ? $this->database->connection()->table('course_assignments as assignment')
                ->join('course_versions as version', 'version.id', '=', 'assignment.course_version_id')
                ->where('assignment.tenant_id', $tenantId)
                ->where('assignment.course_id', $courseId)
                ->orderByDesc('assignment.assigned_at')
                ->value('version.title')
            : data_get($paginator->items(), '0.version_title');

        $data = [];
        foreach ($paginator->items() as $row) {
            if (! is_object($row)) {
                throw new UnexpectedValueException('Course drilldown query returned an invalid row.');
            }

            $values = get_object_vars($row);
            $data[] = [
                'id' => (int) $values['id'],
                'learner' => (string) $values['learner_name'],
                'email' => (string) $values['email'],
                'version' => sprintf('%s Â· v%d', $values['version_title'], $values['version_number']),
                'assigned_at' => (string) $values['assigned_at'],
                'started_at' => isset($values['started_at']) ? (string) $values['started_at'] : null,
                'completed_at' => isset($values['completed_at']) ? (string) $values['completed_at'] : null,
                'status' => (string) $values['status'],
            ];
        }

        /** @var array{data: list<array<string, mixed>>, current_page: int, last_page: int, per_page: int, total: int, links: array<int, array{url: string|null, label: string, active: bool}>} $assignments */
        $assignments = $paginator->toArray();
        $assignments['data'] = $data;

        return [
            'course' => ['id' => $courseId, 'title' => (string) $title],
            'assignments' => $assignments,
        ];
    }

    private function cohortQuery(string $tenantId, CourseReportRange $range): Builder
    {
        return $this->database->connection()->table('course_assignments as assignment')
            ->where('assignment.tenant_id', $tenantId)
            ->where('assignment.assigned_at', '>=', $range->from)
            ->where('assignment.assigned_at', '<', $range->upperExclusive);
    }

    private function assertTenantCourse(string $tenantId, int $courseId): void
    {
        $exists = $this->database->connection()->table('course_assignments')
            ->where('tenant_id', $tenantId)
            ->where('course_id', $courseId)
            ->exists();

        if (! $exists) {
            throw new NotFoundHttpException;
        }
    }

    private function percentage(int $numerator, int $denominator): ?float
    {
        return $denominator === 0 ? null : round(($numerator / $denominator) * 100, 1);
    }
}
