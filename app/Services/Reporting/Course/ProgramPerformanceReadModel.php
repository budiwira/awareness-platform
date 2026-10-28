<?php

namespace App\Services\Reporting\Course;

use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use UnexpectedValueException;

final class ProgramPerformanceReadModel
{
    public function __construct(private DatabaseManager $database) {}

    /** @return array<string, mixed> */
    public function forTenant(
        string $tenantId,
        CourseReportRange $range,
        ?int $programId = null,
        ?string $status = null,
    ): array {
        if ($programId !== null) {
            $this->assertTenantProgram($tenantId, $programId);
        }

        $participantCounts = $this->database->connection()->table('awareness_program_participants')
            ->selectRaw('awareness_program_id, COUNT(*) AS participant_count')
            ->groupBy('awareness_program_id');
        $courseCounts = $this->database->connection()->table('awareness_program_courses')
            ->selectRaw('awareness_program_id, COUNT(*) AS course_count')
            ->groupBy('awareness_program_id');

        $query = $this->database->connection()->table('awareness_programs as program')
            ->leftJoinSub($participantCounts, 'participant_counts', 'participant_counts.awareness_program_id', '=', 'program.id')
            ->leftJoinSub($courseCounts, 'course_counts', 'course_counts.awareness_program_id', '=', 'program.id')
            ->where('program.tenant_id', $tenantId)
            ->whereNotNull('program.scheduled_at')
            ->where('program.scheduled_at', '>=', $range->from)
            ->where('program.scheduled_at', '<', $range->upperExclusive)
            ->when($programId !== null, fn (Builder $builder) => $builder->where('program.id', $programId))
            ->when(
                $status !== null,
                fn (Builder $builder) => $builder->where('program.status', $status),
                fn (Builder $builder) => $builder->where('program.status', '<>', 'cancelled'),
            )
            ->orderByDesc('program.scheduled_at')
            ->orderByDesc('program.id')
            ->select([
                'program.id',
                'program.name',
                'program.status',
                'program.target_type',
                'program.completion_policy',
                'program.scheduled_at',
                'program.start_at',
                'program.due_at',
            ])
            ->selectRaw('COALESCE(participant_counts.participant_count, 0) AS participant_count')
            ->selectRaw('COALESCE(course_counts.course_count, 0) AS course_count');

        $paginator = $query->paginate(12, ['*'], 'program_page')->withQueryString();
        $programIds = collect($paginator->items())->map(fn (object $row): int => (int) $row->id);
        $cellMetrics = $this->cellMetrics($tenantId, $programIds->all());
        $participantMetrics = $this->participantMetrics($tenantId, $programIds->all());

        $data = [];
        foreach ($paginator->items() as $row) {
            if (! is_object($row)) {
                throw new UnexpectedValueException('Program performance query returned an invalid row.');
            }

            $values = get_object_vars($row);
            $id = (int) $values['id'];
            $participants = (int) $values['participant_count'];
            $courses = (int) $values['course_count'];
            $expectedCells = $participants * $courses;
            $cells = $cellMetrics[$id] ?? null;
            $people = $participantMetrics[$id] ?? null;
            $fullyCompleted = (int) ($people->fully_completed ?? 0);

            $data[] = [
                'id' => $id,
                'name' => (string) $values['name'],
                'status' => (string) $values['status'],
                'target_type' => (string) $values['target_type'],
                'completion_policy' => (string) $values['completion_policy'],
                'scheduled_at' => (string) $values['scheduled_at'],
                'start_at' => (string) $values['start_at'],
                'due_at' => (string) $values['due_at'],
                'targeted_learners' => $participants,
                'course_count' => $courses,
                'expected_cells' => $expectedCells,
                'resolved_cells' => (int) ($cells->resolved_cells ?? 0),
                'successful_cells' => (int) ($cells->successful_cells ?? 0),
                'blocked_resolutions' => (int) ($cells->blocked_resolutions ?? 0),
                'blocked_participants' => (int) ($people->blocked_participants ?? 0),
                'participant_completion' => $this->metric($fullyCompleted, $participants),
                'cell_completion' => $this->metric((int) ($cells->completed_cells ?? 0), $expectedCells),
                'overdue_participants' => CarbonImmutable::parse((string) $values['due_at'])->lessThan($range->asOf)
                    ? $participants - $fullyCompleted
                    : 0,
            ];
        }

        /** @var array<string, mixed> $programs */
        $programs = $paginator->toArray();
        $programs['data'] = $data;

        return [
            'programs' => $programs,
            'detail' => $programId === null ? null : $this->detail($tenantId, $programId),
            'definitions' => [
                'range_basis' => 'scheduled_at',
                'participant_denominator' => 'immutable_program_participants',
                'cell_denominator' => 'participants_x_program_courses',
                'cancelled_default' => 'excluded',
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function detail(string $tenantId, int $programId): array
    {
        $courseCount = $this->database->connection()->table('awareness_program_courses')
            ->where('tenant_id', $tenantId)
            ->where('awareness_program_id', $programId)
            ->count();

        $participants = $this->database->connection()->table('awareness_program_participants as participant')
            ->join('users as learner', function ($join): void {
                $join->on('learner.id', '=', 'participant.learner_id')
                    ->on('learner.tenant_id', '=', 'participant.tenant_id');
            })
            ->leftJoin('awareness_program_assignment_resolutions as resolution', function ($join): void {
                $join->on('resolution.awareness_program_participant_id', '=', 'participant.id')
                    ->on('resolution.tenant_id', '=', 'participant.tenant_id');
            })
            ->leftJoin('course_assignments as assignment', 'assignment.id', '=', 'resolution.course_assignment_id')
            ->where('participant.tenant_id', $tenantId)
            ->where('participant.awareness_program_id', $programId)
            ->groupBy([
                'participant.id', 'learner.name', 'learner.email',
                'participant.organizational_unit_code_snapshot',
                'participant.organizational_unit_name_snapshot',
            ])
            ->orderBy('learner.name')
            ->orderBy('participant.id')
            ->select([
                'participant.id',
                'learner.name as learner_name',
                'learner.email',
                'participant.organizational_unit_code_snapshot as unit_code',
                'participant.organizational_unit_name_snapshot as unit_name',
            ])
            ->selectRaw("COUNT(*) FILTER (WHERE resolution.outcome IN ('created', 'reused')) AS successful_cells")
            ->selectRaw("COUNT(*) FILTER (WHERE resolution.outcome = 'blocked') AS blocked_cells")
            ->selectRaw("COUNT(*) FILTER (WHERE resolution.course_assignment_id IS NOT NULL AND assignment.status = 'completed') AS completed_cells")
            ->paginate(15, ['*'], 'program_participant_page')
            ->withQueryString();

        $participantData = [];
        foreach ($participants->items() as $row) {
            $completed = (int) $row->completed_cells;
            $blocked = (int) $row->blocked_cells;
            $participantData[] = [
                'id' => (int) $row->id,
                'learner' => (string) $row->learner_name,
                'email' => (string) $row->email,
                'unit_code_snapshot' => $row->unit_code === null ? null : (string) $row->unit_code,
                'unit_name_snapshot' => $row->unit_name === null ? null : (string) $row->unit_name,
                'successful_cells' => (int) $row->successful_cells,
                'blocked_cells' => $blocked,
                'completed_cells' => $completed,
                'expected_cells' => $courseCount,
                'fully_completed' => $courseCount > 0 && $completed === $courseCount,
                'state' => $courseCount > 0 && $completed === $courseCount
                    ? 'completed'
                    : ($blocked > 0 ? 'blocked' : 'incomplete'),
            ];
        }

        /** @var array<string, mixed> $participantPage */
        $participantPage = $participants->toArray();
        $participantPage['data'] = $participantData;

        $courses = $this->database->connection()->table('awareness_program_courses as program_course')
            ->join('course_versions as version', 'version.id', '=', 'program_course.course_version_id')
            ->where('program_course.tenant_id', $tenantId)
            ->where('program_course.awareness_program_id', $programId)
            ->orderBy('program_course.position')
            ->get([
                'program_course.course_id',
                'program_course.course_version_id',
                'program_course.position',
                'version.title',
                'version.version_number',
            ])
            ->map(fn (object $row): array => [
                'course_id' => (int) $row->course_id,
                'course_version_id' => (int) $row->course_version_id,
                'position' => (int) $row->position,
                'title' => (string) $row->title,
                'version_number' => (int) $row->version_number,
            ])->all();

        return ['participants' => $participantPage, 'pinned_courses' => $courses];
    }

    /** @param list<int> $programIds */
    private function cellMetrics(string $tenantId, array $programIds): array
    {
        if ($programIds === []) {
            return [];
        }

        return $this->database->connection()->table('awareness_program_assignment_resolutions as resolution')
            ->leftJoin('course_assignments as assignment', 'assignment.id', '=', 'resolution.course_assignment_id')
            ->where('resolution.tenant_id', $tenantId)
            ->whereIn('resolution.awareness_program_id', $programIds)
            ->groupBy('resolution.awareness_program_id')
            ->selectRaw('resolution.awareness_program_id')
            ->selectRaw('COUNT(*) AS resolved_cells')
            ->selectRaw("COUNT(*) FILTER (WHERE resolution.outcome IN ('created', 'reused')) AS successful_cells")
            ->selectRaw("COUNT(*) FILTER (WHERE resolution.outcome = 'blocked') AS blocked_resolutions")
            ->selectRaw("COUNT(*) FILTER (WHERE resolution.course_assignment_id IS NOT NULL AND assignment.status = 'completed') AS completed_cells")
            ->get()
            ->keyBy('awareness_program_id')
            ->all();
    }

    /** @param list<int> $programIds */
    private function participantMetrics(string $tenantId, array $programIds): array
    {
        if ($programIds === []) {
            return [];
        }

        $courseCounts = $this->database->connection()->table('awareness_program_courses')
            ->where('tenant_id', $tenantId)
            ->whereIn('awareness_program_id', $programIds)
            ->selectRaw('awareness_program_id, COUNT(*) AS course_count')
            ->groupBy('awareness_program_id');
        $participantCells = $this->database->connection()->table('awareness_program_participants as participant')
            ->leftJoin('awareness_program_assignment_resolutions as resolution', 'resolution.awareness_program_participant_id', '=', 'participant.id')
            ->leftJoin('course_assignments as assignment', 'assignment.id', '=', 'resolution.course_assignment_id')
            ->where('participant.tenant_id', $tenantId)
            ->whereIn('participant.awareness_program_id', $programIds)
            ->groupBy('participant.awareness_program_id', 'participant.id')
            ->selectRaw('participant.awareness_program_id, participant.id AS participant_id')
            ->selectRaw("COUNT(*) FILTER (WHERE resolution.course_assignment_id IS NOT NULL AND assignment.status = 'completed') AS completed_cells")
            ->selectRaw("COUNT(*) FILTER (WHERE resolution.outcome = 'blocked') AS blocked_cells");

        return $this->database->connection()->query()
            ->fromSub($participantCells, 'participant_cells')
            ->joinSub($courseCounts, 'course_counts', 'course_counts.awareness_program_id', '=', 'participant_cells.awareness_program_id')
            ->groupBy('participant_cells.awareness_program_id')
            ->selectRaw('participant_cells.awareness_program_id')
            ->selectRaw('COUNT(*) FILTER (WHERE participant_cells.completed_cells = course_counts.course_count AND course_counts.course_count > 0) AS fully_completed')
            ->selectRaw('COUNT(*) FILTER (WHERE participant_cells.blocked_cells > 0) AS blocked_participants')
            ->get()
            ->keyBy('awareness_program_id')
            ->all();
    }

    private function assertTenantProgram(string $tenantId, int $programId): void
    {
        $exists = $this->database->connection()->table('awareness_programs')
            ->where('tenant_id', $tenantId)
            ->where('id', $programId)
            ->exists();

        if (! $exists) {
            throw new NotFoundHttpException;
        }
    }

    /** @return array{numerator: int, denominator: int, percentage: float|null} */
    private function metric(int $numerator, int $denominator): array
    {
        return [
            'numerator' => $numerator,
            'denominator' => $denominator,
            'percentage' => $denominator === 0 ? null : round(($numerator / $denominator) * 100, 1),
        ];
    }
}
