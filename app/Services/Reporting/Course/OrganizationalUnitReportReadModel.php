<?php

namespace App\Services\Reporting\Course;

use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class OrganizationalUnitReportReadModel
{
    public function __construct(private DatabaseManager $database) {}

    /** @return array<string, mixed> */
    public function forTenant(
        string $tenantId,
        CourseReportRange $range,
        string $mode,
        ?int $programId = null,
        ?int $unitId = null,
    ): array {
        return $mode === 'historical'
            ? $this->historical($tenantId, $programId, $unitId)
            : $this->current($tenantId, $range, $unitId);
    }

    /** @return array<string, mixed> */
    private function historical(string $tenantId, ?int $programId, ?int $unitId): array
    {
        if ($programId === null) {
            return [
                'mode' => 'historical',
                'available' => false,
                'reason' => 'Pilih Program untuk membaca snapshot unit historis.',
                'program' => null,
                'units' => null,
                'learners' => null,
            ];
        }

        $program = $this->database->connection()->table('awareness_programs')
            ->where('tenant_id', $tenantId)
            ->where('id', $programId)
            ->first(['id', 'name', 'status', 'scheduled_at']);
        if ($program === null) {
            throw new NotFoundHttpException;
        }

        $hasSnapshots = $this->database->connection()->table('awareness_program_participants')
            ->where('tenant_id', $tenantId)
            ->where('awareness_program_id', $programId)
            ->whereNotNull('organizational_unit_id')
            ->exists();
        if (! $hasSnapshots) {
            return [
                'mode' => 'historical',
                'available' => false,
                'reason' => 'Program ini tidak menyimpan snapshot unit organisasi.',
                'program' => ['id' => (int) $program->id, 'name' => (string) $program->name],
                'units' => null,
                'learners' => null,
            ];
        }

        if ($unitId !== null) {
            $exists = $this->database->connection()->table('awareness_program_participants')
                ->where('tenant_id', $tenantId)
                ->where('awareness_program_id', $programId)
                ->where('organizational_unit_id', $unitId)
                ->exists();
            if (! $exists) {
                throw new NotFoundHttpException;
            }
        }

        $courseCount = $this->database->connection()->table('awareness_program_courses')
            ->where('tenant_id', $tenantId)
            ->where('awareness_program_id', $programId)
            ->count();
        $participantCells = $this->historicalParticipantCells($tenantId, $programId)
            ->when($unitId !== null, fn (Builder $builder) => $builder->where('participant.organizational_unit_id', $unitId));
        $units = $this->database->connection()->query()
            ->fromSub($participantCells, 'participant_cells')
            ->groupBy(['unit_id', 'unit_code', 'unit_name'])
            ->orderBy('unit_name')
            ->select(['unit_id', 'unit_code', 'unit_name'])
            ->selectRaw('COUNT(*) AS targeted_learners')
            ->selectRaw('COUNT(*) FILTER (WHERE completed_cells = ?) AS fully_completed', [$courseCount])
            ->selectRaw('COUNT(*) FILTER (WHERE blocked_cells > 0) AS blocked_participants')
            ->paginate(12, ['*'], 'historical_unit_page')
            ->withQueryString();

        $unitData = collect($units->items())->map(function (object $row): array {
            $completed = (int) $row->fully_completed;
            $denominator = (int) $row->targeted_learners;

            return [
                'unit_id_snapshot' => (int) $row->unit_id,
                'unit_code_snapshot' => (string) $row->unit_code,
                'unit_name_snapshot' => (string) $row->unit_name,
                'targeted_learners' => $denominator,
                'fully_completed' => $completed,
                'blocked_participants' => (int) $row->blocked_participants,
                'completion' => $this->metric($completed, $denominator),
            ];
        })->all();
        /** @var array<string, mixed> $unitPage */
        $unitPage = $units->toArray();
        $unitPage['data'] = $unitData;

        return [
            'mode' => 'historical',
            'available' => true,
            'reason' => null,
            'program' => [
                'id' => (int) $program->id,
                'name' => (string) $program->name,
                'status' => (string) $program->status,
                'scheduled_at' => (string) $program->scheduled_at,
            ],
            'units' => $unitPage,
            'learners' => $unitId === null
                ? null
                : $this->historicalLearners($tenantId, $programId, $unitId, $courseCount),
            'definition' => 'Snapshot unit saat Program dijadwalkan; perubahan membership dan nama setelahnya tidak mengubah hasil.',
        ];
    }

    private function historicalParticipantCells(string $tenantId, int $programId): Builder
    {
        return $this->database->connection()->table('awareness_program_participants as participant')
            ->leftJoin('awareness_program_assignment_resolutions as resolution', 'resolution.awareness_program_participant_id', '=', 'participant.id')
            ->leftJoin('course_assignments as assignment', 'assignment.id', '=', 'resolution.course_assignment_id')
            ->where('participant.tenant_id', $tenantId)
            ->where('participant.awareness_program_id', $programId)
            ->whereNotNull('participant.organizational_unit_id')
            ->groupBy([
                'participant.id', 'participant.organizational_unit_id',
                'participant.organizational_unit_code_snapshot', 'participant.organizational_unit_name_snapshot',
            ])
            ->selectRaw('participant.id AS participant_id')
            ->selectRaw('participant.organizational_unit_id AS unit_id')
            ->selectRaw('participant.organizational_unit_code_snapshot AS unit_code')
            ->selectRaw('participant.organizational_unit_name_snapshot AS unit_name')
            ->selectRaw("COUNT(*) FILTER (WHERE resolution.course_assignment_id IS NOT NULL AND assignment.status = 'completed') AS completed_cells")
            ->selectRaw("COUNT(*) FILTER (WHERE resolution.outcome = 'blocked') AS blocked_cells");
    }

    /** @return array<string, mixed> */
    private function historicalLearners(string $tenantId, int $programId, int $unitId, int $courseCount): array
    {
        $query = $this->database->connection()->table('awareness_program_participants as participant')
            ->join('users as learner', function ($join): void {
                $join->on('learner.id', '=', 'participant.learner_id')
                    ->on('learner.tenant_id', '=', 'participant.tenant_id');
            })
            ->leftJoin('awareness_program_assignment_resolutions as resolution', 'resolution.awareness_program_participant_id', '=', 'participant.id')
            ->leftJoin('course_assignments as assignment', 'assignment.id', '=', 'resolution.course_assignment_id')
            ->where('participant.tenant_id', $tenantId)
            ->where('participant.awareness_program_id', $programId)
            ->where('participant.organizational_unit_id', $unitId)
            ->groupBy(['participant.id', 'learner.name', 'learner.email'])
            ->orderBy('learner.name')
            ->select(['participant.id', 'learner.name', 'learner.email'])
            ->selectRaw("COUNT(*) FILTER (WHERE resolution.course_assignment_id IS NOT NULL AND assignment.status = 'completed') AS completed_cells")
            ->selectRaw("COUNT(*) FILTER (WHERE resolution.outcome = 'blocked') AS blocked_cells")
            ->paginate(15, ['*'], 'historical_learner_page')
            ->withQueryString();

        $data = collect($query->items())->map(fn (object $row): array => [
            'id' => (int) $row->id,
            'name' => (string) $row->name,
            'email' => (string) $row->email,
            'completed_cells' => (int) $row->completed_cells,
            'expected_cells' => $courseCount,
            'blocked_cells' => (int) $row->blocked_cells,
            'fully_completed' => $courseCount > 0 && (int) $row->completed_cells === $courseCount,
        ])->all();
        /** @var array<string, mixed> $result */
        $result = $query->toArray();
        $result['data'] = $data;

        return $result;
    }

    /** @return array<string, mixed> */
    private function current(string $tenantId, CourseReportRange $range, ?int $unitId): array
    {
        if ($unitId !== null) {
            $exists = $this->database->connection()->table('organizational_units')
                ->where('tenant_id', $tenantId)
                ->where('id', $unitId)
                ->exists();
            if (! $exists) {
                throw new NotFoundHttpException;
            }
        }

        $query = $this->database->connection()->table('organizational_units as unit')
            ->leftJoin('organizational_unit_memberships as membership', function ($join): void {
                $join->on('membership.organizational_unit_id', '=', 'unit.id')
                    ->on('membership.tenant_id', '=', 'unit.tenant_id');
            })
            ->leftJoin('users as learner', function ($join): void {
                $join->on('learner.id', '=', 'membership.user_id')
                    ->on('learner.tenant_id', '=', 'membership.tenant_id')
                    ->where('learner.role', 'user')
                    ->where('learner.is_active', true)
                    ->whereNull('learner.deleted_at');
            })
            ->leftJoin('course_assignments as assignment', function ($join) use ($range): void {
                $join->on('assignment.learner_id', '=', 'learner.id')
                    ->on('assignment.tenant_id', '=', 'learner.tenant_id')
                    ->where('assignment.assigned_at', '>=', $range->from)
                    ->where('assignment.assigned_at', '<', $range->upperExclusive);
            })
            ->where('unit.tenant_id', $tenantId)
            ->when($unitId !== null, fn (Builder $builder) => $builder->where('unit.id', $unitId))
            ->groupBy(['unit.id', 'unit.code', 'unit.name', 'unit.is_active'])
            ->orderByDesc('unit.is_active')
            ->orderBy('unit.name')
            ->select(['unit.id', 'unit.code', 'unit.name', 'unit.is_active'])
            ->selectRaw('COUNT(DISTINCT learner.id) AS active_learners')
            ->selectRaw('COUNT(DISTINCT assignment.id) AS assignment_cycles')
            ->selectRaw('COUNT(DISTINCT assignment.learner_id) AS assigned_learners')
            ->selectRaw('COUNT(DISTINCT assignment.id) FILTER (WHERE assignment.cancelled_at IS NULL OR assignment.cancelled_at >= ?) AS denominator', [$range->upperExclusive])
            ->selectRaw('COUNT(DISTINCT assignment.id) FILTER (WHERE (assignment.cancelled_at IS NULL OR assignment.cancelled_at >= ?) AND assignment.completed_at IS NOT NULL AND assignment.completed_at < ?) AS completed', [$range->upperExclusive, $range->upperExclusive])
            ->selectRaw("COUNT(DISTINCT assignment.id) FILTER (WHERE assignment.status = 'needs_attention') AS needs_attention")
            ->selectRaw('COUNT(DISTINCT assignment.id) FILTER (WHERE assignment.cancelled_at IS NOT NULL AND assignment.cancelled_at < ?) AS cancelled', [$range->upperExclusive]);

        $units = $query->paginate(12, ['*'], 'current_unit_page')->withQueryString();
        $data = collect($units->items())->map(function (object $row): array {
            $completed = (int) $row->completed;
            $denominator = (int) $row->denominator;

            return [
                'unit_id' => (int) $row->id,
                'unit_code' => (string) $row->code,
                'unit_name' => (string) $row->name,
                'is_active' => (bool) $row->is_active,
                'active_learners' => (int) $row->active_learners,
                'assignment_cycles' => (int) $row->assignment_cycles,
                'assigned_learners' => (int) $row->assigned_learners,
                'completed' => $completed,
                'denominator' => $denominator,
                'completion_rate' => $this->metric($completed, $denominator)['percentage'],
                'needs_attention' => (int) $row->needs_attention,
                'cancelled' => (int) $row->cancelled,
            ];
        })->all();
        /** @var array<string, mixed> $unitPage */
        $unitPage = $units->toArray();
        $unitPage['data'] = $data;

        return [
            'mode' => 'current',
            'available' => true,
            'reason' => null,
            'program' => null,
            'units' => $unitPage,
            'learners' => $unitId === null ? null : $this->currentLearners($tenantId, $range, $unitId),
            'definition' => 'Membership aktif saat permintaan diproses, dengan cohort CourseAssignment dari rentang ditugaskan yang dipilih.',
        ];
    }

    /** @return array<string, mixed> */
    private function currentLearners(string $tenantId, CourseReportRange $range, int $unitId): array
    {
        $query = $this->database->connection()->table('organizational_unit_memberships as membership')
            ->join('users as learner', function ($join): void {
                $join->on('learner.id', '=', 'membership.user_id')
                    ->on('learner.tenant_id', '=', 'membership.tenant_id');
            })
            ->leftJoin('course_assignments as assignment', function ($join) use ($range): void {
                $join->on('assignment.learner_id', '=', 'learner.id')
                    ->on('assignment.tenant_id', '=', 'learner.tenant_id')
                    ->where('assignment.assigned_at', '>=', $range->from)
                    ->where('assignment.assigned_at', '<', $range->upperExclusive);
            })
            ->where('membership.tenant_id', $tenantId)
            ->where('membership.organizational_unit_id', $unitId)
            ->where('learner.role', 'user')
            ->where('learner.is_active', true)
            ->whereNull('learner.deleted_at')
            ->groupBy(['learner.id', 'learner.name', 'learner.email'])
            ->orderBy('learner.name')
            ->select(['learner.id', 'learner.name', 'learner.email'])
            ->selectRaw('COUNT(DISTINCT assignment.id) AS assignment_cycles')
            ->selectRaw('COUNT(DISTINCT assignment.id) FILTER (WHERE assignment.cancelled_at IS NULL OR assignment.cancelled_at >= ?) AS denominator', [$range->upperExclusive])
            ->selectRaw('COUNT(DISTINCT assignment.id) FILTER (WHERE (assignment.cancelled_at IS NULL OR assignment.cancelled_at >= ?) AND assignment.completed_at IS NOT NULL AND assignment.completed_at < ?) AS completed', [$range->upperExclusive, $range->upperExclusive])
            ->selectRaw("COUNT(DISTINCT assignment.id) FILTER (WHERE assignment.status = 'needs_attention') AS needs_attention")
            ->paginate(15, ['*'], 'current_learner_page')
            ->withQueryString();

        $data = collect($query->items())->map(fn (object $row): array => [
            'id' => (int) $row->id,
            'name' => (string) $row->name,
            'email' => (string) $row->email,
            'assignment_cycles' => (int) $row->assignment_cycles,
            'completed' => (int) $row->completed,
            'denominator' => (int) $row->denominator,
            'needs_attention' => (int) $row->needs_attention,
        ])->all();
        /** @var array<string, mixed> $result */
        $result = $query->toArray();
        $result['data'] = $data;

        return $result;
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
