<?php

namespace App\Services\Reporting\Course;

use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class TopicPerformanceReadModel
{
    public function __construct(private DatabaseManager $database) {}

    /** @return array<string, mixed> */
    public function forTenant(string $tenantId, CourseReportRange $range, ?string $topicCode = null): array
    {
        if ($topicCode !== null) {
            $this->assertTenantTopic($tenantId, $topicCode);
        }

        $query = $this->cohortQuery($tenantId, $range)
            ->join('course_version_awareness_topics as mapping', 'mapping.course_version_id', '=', 'assignment.course_version_id')
            ->join('awareness_topics as topic', 'topic.id', '=', 'mapping.awareness_topic_id')
            ->when($topicCode !== null, fn (Builder $builder) => $builder->where('topic.code', $topicCode))
            ->groupBy(['topic.id', 'topic.code', 'topic.name', 'topic.is_active'])
            ->orderByDesc('assignment_cycles')
            ->orderBy('topic.name')
            ->select(['topic.id', 'topic.code', 'topic.name', 'topic.is_active'])
            ->selectRaw('COUNT(DISTINCT assignment.id) AS assignment_cycles')
            ->selectRaw('COUNT(DISTINCT assignment.learner_id) AS unique_learners')
            ->selectRaw('COUNT(DISTINCT assignment.id) FILTER (WHERE assignment.cancelled_at IS NULL OR assignment.cancelled_at >= ?) AS denominator', [$range->upperExclusive])
            ->selectRaw('COUNT(DISTINCT assignment.id) FILTER (WHERE (assignment.cancelled_at IS NULL OR assignment.cancelled_at >= ?) AND assignment.completed_at IS NOT NULL AND assignment.completed_at < ?) AS completed', [$range->upperExclusive, $range->upperExclusive])
            ->selectRaw("COUNT(DISTINCT assignment.id) FILTER (WHERE assignment.status = 'needs_attention') AS needs_attention")
            ->selectRaw('COUNT(DISTINCT assignment.id) FILTER (WHERE assignment.cancelled_at IS NOT NULL AND assignment.cancelled_at < ?) AS cancelled', [$range->upperExclusive]);

        $topics = $query->paginate(12, ['*'], 'topic_page')->withQueryString();
        $data = collect($topics->items())->map(function (object $row): array {
            $completed = (int) $row->completed;
            $denominator = (int) $row->denominator;

            return [
                'id' => (int) $row->id,
                'code' => (string) $row->code,
                'name' => (string) $row->name,
                'is_active' => (bool) $row->is_active,
                'assignment_cycles' => (int) $row->assignment_cycles,
                'unique_learners' => (int) $row->unique_learners,
                'completed' => $completed,
                'denominator' => $denominator,
                'completion_rate' => $denominator === 0 ? null : round(($completed / $denominator) * 100, 1),
                'needs_attention' => (int) $row->needs_attention,
                'cancelled' => (int) $row->cancelled,
            ];
        })->all();
        /** @var array<string, mixed> $topicPage */
        $topicPage = $topics->toArray();
        $topicPage['data'] = $data;

        return [
            'topics' => $topicPage,
            'detail' => $topicCode === null ? null : $this->detail($tenantId, $range, $topicCode),
            'definitions' => [
                'identity' => 'stable_topic_code',
                'taxonomy_source' => 'course_assignment_pinned_course_version',
                'multi_label' => true,
                'warning' => 'Satu siklus Course dapat muncul pada beberapa topik; baris tidak boleh dijumlahkan sebagai total organisasi.',
            ],
        ];
    }

    private function cohortQuery(string $tenantId, CourseReportRange $range): Builder
    {
        return $this->database->connection()->table('course_assignments as assignment')
            ->where('assignment.tenant_id', $tenantId)
            ->where('assignment.assigned_at', '>=', $range->from)
            ->where('assignment.assigned_at', '<', $range->upperExclusive);
    }

    /** @return array<string, mixed> */
    private function detail(string $tenantId, CourseReportRange $range, string $topicCode): array
    {
        $query = $this->cohortQuery($tenantId, $range)
            ->join('course_version_awareness_topics as mapping', 'mapping.course_version_id', '=', 'assignment.course_version_id')
            ->join('awareness_topics as topic', 'topic.id', '=', 'mapping.awareness_topic_id')
            ->join('users as learner', function ($join): void {
                $join->on('learner.id', '=', 'assignment.learner_id')
                    ->on('learner.tenant_id', '=', 'assignment.tenant_id');
            })
            ->join('course_versions as version', 'version.id', '=', 'assignment.course_version_id')
            ->where('topic.code', $topicCode)
            ->orderByDesc('assignment.assigned_at')
            ->orderByDesc('assignment.id')
            ->select([
                'assignment.id', 'learner.name as learner_name', 'learner.email',
                'version.title as version_title', 'version.version_number',
                'assignment.assigned_at', 'assignment.completed_at', 'assignment.status',
            ])
            ->paginate(15, ['*'], 'topic_assignment_page')
            ->withQueryString();

        $data = collect($query->items())->map(fn (object $row): array => [
            'id' => (int) $row->id,
            'learner' => (string) $row->learner_name,
            'email' => (string) $row->email,
            'version' => sprintf('%s - v%d', $row->version_title, $row->version_number),
            'assigned_at' => (string) $row->assigned_at,
            'completed_at' => $row->completed_at === null ? null : (string) $row->completed_at,
            'status' => (string) $row->status,
        ])->all();
        /** @var array<string, mixed> $assignments */
        $assignments = $query->toArray();
        $assignments['data'] = $data;

        return ['code' => $topicCode, 'assignments' => $assignments];
    }

    private function assertTenantTopic(string $tenantId, string $topicCode): void
    {
        $exists = $this->database->connection()->table('course_assignments as assignment')
            ->join('course_version_awareness_topics as mapping', 'mapping.course_version_id', '=', 'assignment.course_version_id')
            ->join('awareness_topics as topic', 'topic.id', '=', 'mapping.awareness_topic_id')
            ->where('assignment.tenant_id', $tenantId)
            ->where('topic.code', $topicCode)
            ->exists();

        if (! $exists) {
            throw new NotFoundHttpException;
        }
    }
}
