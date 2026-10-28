<?php

namespace App\Services\Reporting\Course;

use App\Models\CourseAssignment;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class NeedsAttentionReportReadModel
{
    public function __construct(private DatabaseManager $database) {}

    /** @return array<string, mixed> */
    public function forTenant(
        string $tenantId,
        ?int $courseId = null,
        ?int $unitId = null,
        ?string $remediationState = null,
    ): array {
        $query = $this->filteredQuery($tenantId, $courseId, $unitId, $remediationState)
            ->orderBy('event.created_at')
            ->orderBy('assignment.id');

        $paginator = $query->paginate(20, [
            'assignment.id as assignment_id',
            'learner.name as learner_name',
            'learner.email',
            'version.title as course_title',
            'version.version_number',
            'item.title as quiz_title',
            'event.created_at as needs_attention_at',
            'attempt_counts.attempts_used',
            'terminal_attempt.attempt_number as attempt_limit',
            'grant_counts.grant_count',
            'remediation.status as remediation_status',
            'unit.name as current_unit_name',
        ], 'attention_page')->withQueryString();

        $data = collect($paginator->items())->map(fn (object $row): array => $this->projection($row))->all();

        /** @var array<string, mixed> $queue */
        $queue = $paginator->toArray();
        $queue['data'] = $data;

        return [
            'queue' => $queue,
            'filter_options' => $this->filterOptions($tenantId),
            'definitions' => [
                'scope' => 'current_action_queue',
                'current_state' => 'course_assignments.status_needs_attention',
                'timestamp_source' => 'latest_matching_course.quiz_needs_attention_audit_event',
                'attempt_limit_source' => 'latest_matching_terminal_attempt_number',
                'organizational_unit' => 'current_membership',
                'date_range_applied' => false,
                'raw_answers_exposed' => false,
                'admin_reason_exposed' => false,
            ],
        ];
    }

    /** @return array{courses:list<array{id:int,title:string}>, units:list<array{id:int,name:string}>} */
    private function filterOptions(string $tenantId): array
    {
        $courses = $this->baseQuery($tenantId)
            ->groupBy('assignment.course_id')
            ->orderByRaw('MAX(version.title)')
            ->get(['assignment.course_id as id', $this->database->connection()->raw('MAX(version.title) AS title')])
            ->map(fn (object $row): array => ['id' => (int) $row->id, 'title' => (string) $row->title])
            ->all();
        $units = $this->baseQuery($tenantId)
            ->whereNotNull('unit.id')
            ->groupBy('unit.id')
            ->orderByRaw('MAX(unit.name)')
            ->get(['unit.id', $this->database->connection()->raw('MAX(unit.name) AS name')])
            ->map(fn (object $row): array => ['id' => (int) $row->id, 'name' => (string) $row->name])
            ->all();

        return ['courses' => $courses, 'units' => $units];
    }

    /** @return list<array<string, mixed>> */
    public function exportRows(
        string $tenantId,
        ?int $courseId,
        ?int $unitId,
        ?string $remediationState,
        int $limit,
    ): array {
        return $this->filteredQuery($tenantId, $courseId, $unitId, $remediationState)
            ->orderBy('event.created_at')
            ->orderBy('assignment.id')
            ->limit($limit)
            ->get([
                'assignment.id as assignment_id',
                'learner.name as learner_name',
                'learner.email',
                'version.title as course_title',
                'version.version_number',
                'item.title as quiz_title',
                'event.created_at as needs_attention_at',
                'attempt_counts.attempts_used',
                'terminal_attempt.attempt_number as attempt_limit',
                'grant_counts.grant_count',
                'remediation.status as remediation_status',
                'unit.name as current_unit_name',
            ])
            ->map(fn (object $row): array => $this->projection($row))
            ->all();
    }

    private function filteredQuery(
        string $tenantId,
        ?int $courseId,
        ?int $unitId,
        ?string $remediationState,
    ): Builder {
        if ($courseId !== null) {
            $this->assertTenantCourse($tenantId, $courseId);
        }
        if ($unitId !== null) {
            $this->assertTenantUnit($tenantId, $unitId);
        }

        return $this->baseQuery($tenantId)
            ->when($courseId !== null, fn (Builder $builder) => $builder->where('assignment.course_id', $courseId))
            ->when($unitId !== null, fn (Builder $builder) => $builder->where('membership.organizational_unit_id', $unitId))
            ->when($remediationState === 'none', fn (Builder $builder) => $builder->whereNull('remediation.id'))
            ->when(
                $remediationState !== null && $remediationState !== 'none',
                fn (Builder $builder) => $builder->where('remediation.status', $remediationState),
            );
    }

    /** @return array<string, mixed> */
    private function projection(object $row): array
    {
        $grants = (int) ($row->grant_count ?? 0);
        $remediationStatus = $row->remediation_status === null ? null : (string) $row->remediation_status;

        return [
            'learner' => (string) $row->learner_name,
            'email' => (string) $row->email,
            'course' => (string) $row->course_title,
            'version_number' => (int) $row->version_number,
            'quiz' => (string) $row->quiz_title,
            'needs_attention_at' => (string) $row->needs_attention_at,
            'attempts' => [
                'used' => (int) $row->attempts_used,
                'limit' => (int) $row->attempt_limit,
            ],
            'extra_attempt' => [
                'granted' => $grants > 0,
                'label' => $grants > 0 ? 'Tambahan percobaan diberikan' : 'Belum ada tambahan percobaan',
            ],
            'remediation' => [
                'state' => $remediationStatus ?? 'none',
                'label' => match ($remediationStatus) {
                    'active' => 'Aktif',
                    'completed' => 'Selesai',
                    'cancelled' => 'Dibatalkan',
                    default => 'Belum ada pembelajaran tambahan',
                },
            ],
            'current_unit' => $row->current_unit_name === null ? null : (string) $row->current_unit_name,
            'detail_url' => route('tenant.course-assignments.show', $row->assignment_id),
        ];
    }

    private function baseQuery(string $tenantId): Builder
    {
        $events = $this->database->connection()->table('audit_logs')
            ->where('tenant_id', $tenantId)
            ->where('action', 'course.quiz_needs_attention')
            ->where('subject_type', (new CourseAssignment)->getMorphClass())
            ->orderBy('subject_id')
            ->orderByDesc('id')
            ->selectRaw('DISTINCT ON (subject_id) id, subject_id, properties, created_at');
        $terminalAttempts = $this->database->connection()->table('quiz_attempts')
            ->where('tenant_id', $tenantId)
            ->whereIn('status', ['submitted', 'expired'])
            ->orderBy('course_assignment_id')
            ->orderBy('learning_item_id')
            ->orderByRaw('submitted_at DESC NULLS LAST')
            ->orderByDesc('id')
            ->selectRaw('DISTINCT ON (course_assignment_id, learning_item_id) id, course_assignment_id, learning_item_id, attempt_number, passed');
        $attemptCounts = $this->database->connection()->table('quiz_attempts')
            ->where('tenant_id', $tenantId)
            ->groupBy(['course_assignment_id', 'learning_item_id'])
            ->selectRaw('course_assignment_id, learning_item_id, COUNT(*) AS attempts_used');
        $grantCounts = $this->database->connection()->table('course_quiz_attempt_grants')
            ->where('tenant_id', $tenantId)
            ->groupBy(['course_assignment_id', 'learning_item_id'])
            ->selectRaw('course_assignment_id, learning_item_id, COUNT(*) AS grant_count');
        $remediations = $this->database->connection()->table('course_targeted_remediations')
            ->where('tenant_id', $tenantId)
            ->orderBy('source_course_assignment_id')
            ->orderBy('source_learning_item_id')
            ->orderByRaw("(status <> 'cancelled') DESC")
            ->orderByDesc('id')
            ->selectRaw('DISTINCT ON (source_course_assignment_id, source_learning_item_id) id, source_course_assignment_id, source_learning_item_id, status');

        return $this->database->connection()->table('course_assignments as assignment')
            ->join('users as learner', function ($join): void {
                $join->on('learner.id', '=', 'assignment.learner_id')
                    ->on('learner.tenant_id', '=', 'assignment.tenant_id');
            })
            ->join('course_versions as version', 'version.id', '=', 'assignment.course_version_id')
            ->joinSub($events, 'event', fn ($join) => $join->whereRaw('event.subject_id = CAST(assignment.id AS text)'))
            ->join('learning_items as item', fn ($join) => $join->whereRaw("item.id = CAST(event.properties->>'learning_item_id' AS bigint)"))
            ->join('course_modules as module', function ($join): void {
                $join->on('module.id', '=', 'item.course_module_id')
                    ->on('module.course_version_id', '=', 'assignment.course_version_id');
            })
            ->joinSub($terminalAttempts, 'terminal_attempt', function ($join): void {
                $join->on('terminal_attempt.course_assignment_id', '=', 'assignment.id')
                    ->on('terminal_attempt.learning_item_id', '=', 'item.id');
            })
            ->joinSub($attemptCounts, 'attempt_counts', function ($join): void {
                $join->on('attempt_counts.course_assignment_id', '=', 'assignment.id')
                    ->on('attempt_counts.learning_item_id', '=', 'item.id');
            })
            ->leftJoinSub($grantCounts, 'grant_counts', function ($join): void {
                $join->on('grant_counts.course_assignment_id', '=', 'assignment.id')
                    ->on('grant_counts.learning_item_id', '=', 'item.id');
            })
            ->leftJoinSub($remediations, 'remediation', function ($join): void {
                $join->on('remediation.source_course_assignment_id', '=', 'assignment.id')
                    ->on('remediation.source_learning_item_id', '=', 'item.id');
            })
            ->leftJoin('organizational_unit_memberships as membership', function ($join): void {
                $join->on('membership.user_id', '=', 'assignment.learner_id')
                    ->on('membership.tenant_id', '=', 'assignment.tenant_id');
            })
            ->leftJoin('organizational_units as unit', function ($join): void {
                $join->on('unit.id', '=', 'membership.organizational_unit_id')
                    ->on('unit.tenant_id', '=', 'membership.tenant_id');
            })
            ->where('assignment.tenant_id', $tenantId)
            ->where('assignment.status', 'needs_attention')
            ->where('item.type', 'quiz')
            ->where('item.is_required', true)
            ->where('terminal_attempt.passed', false)
            ->whereNotExists(function (Builder $query): void {
                $query->selectRaw('1')
                    ->from('quiz_attempts as active_attempt')
                    ->whereColumn('active_attempt.course_assignment_id', 'assignment.id')
                    ->whereColumn('active_attempt.learning_item_id', 'item.id')
                    ->where('active_attempt.status', 'in_progress');
            });
    }

    private function assertTenantCourse(string $tenantId, int $courseId): void
    {
        if (! $this->database->connection()->table('course_assignments')->where('tenant_id', $tenantId)->where('course_id', $courseId)->exists()) {
            throw new NotFoundHttpException;
        }
    }

    private function assertTenantUnit(string $tenantId, int $unitId): void
    {
        if (! $this->database->connection()->table('organizational_units')->where('tenant_id', $tenantId)->where('id', $unitId)->exists()) {
            throw new NotFoundHttpException;
        }
    }
}
