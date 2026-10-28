<?php

namespace App\Services;

use App\Enums\AwarenessProgramStatus;
use App\Enums\UserRole;
use App\Models\AwarenessProgram;
use App\Models\Course;
use App\Models\OrganizationalUnit;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class AwarenessProgramReadModel
{
    public function __construct(private readonly AwarenessProgramService $service) {}

    /** @return array<string, mixed> */
    public function index(User $actor, ?string $status = null, ?string $search = null): array
    {
        $this->authorize($actor);
        $status = in_array($status, array_column(AwarenessProgramStatus::cases(), 'value'), true) ? $status : null;
        $search = trim((string) $search);

        $programs = AwarenessProgram::query()
            ->where('tenant_id', $actor->tenant_id)
            ->when($status, fn (Builder $query) => $query->where('status', $status))
            ->when($search !== '', fn (Builder $query) => $query->where('name', 'ilike', '%'.$search.'%'))
            ->withCount('programCourses')
            ->latest('updated_at')
            ->get()
            ->map(fn (AwarenessProgram $program) => $this->service->reconcile($actor, $program))
            ->map(fn (AwarenessProgram $program): array => $this->project($program))
            ->all();

        return [
            'programs' => $programs,
            'filters' => ['status' => $status, 'search' => $search],
        ];
    }

    /** @return array<string, mixed> */
    public function detail(User $actor, AwarenessProgram $program): array
    {
        $this->authorize($actor);
        abort_unless($program->tenant_id === $actor->tenant_id, 404);
        $program = $this->service->reconcile($actor, $program);
        $program->load(['programCourses.course.currentPublishedVersion:id,course_id,title,version_number', 'programCourses.courseVersion:id,course_id,title,version_number', 'targetUnits.organizationalUnit:id,tenant_id,code,name', 'participants:id,tenant_id,awareness_program_id,learner_id,organizational_unit_code_snapshot,organizational_unit_name_snapshot', 'assignmentResolutions.participant.learner:id,name', 'assignmentResolutions.programCourse.courseVersion:id,title']);

        $participantBreakdown = $program->participants->groupBy(fn ($participant) => $participant->organizational_unit_name_snapshot ?? 'Belum ditetapkan')
            ->map(fn ($participants, $name): array => ['name' => $name, 'count' => $participants->count()])->values()->all();
        $resolutionSummary = ['created' => 0, 'reused' => 0, 'blocked' => 0];
        foreach ($program->assignmentResolutions as $resolution) {
            $resolutionSummary[$resolution->outcome->value]++;
        }

        return $this->project($program) + [
            'description' => $program->description,
            'completion_policy' => $program->completion_policy->value,
            'cancellation_reason' => $program->cancellation_reason,
            'target_type' => $program->target_type->value,
            'organizational_unit_ids' => $program->targetUnits->pluck('organizational_unit_id')->all(),
            'target_units' => $program->targetUnits->map(fn ($target): array => ['code' => $target->organizationalUnit->code, 'name' => $target->organizationalUnit->name])->all(),
            'participant_count' => $program->participants->count(),
            'participant_breakdown' => $participantBreakdown,
            'snapshot_at' => $program->scheduled_at?->toIso8601String(),
            'expected_resolution_count' => $program->participants->count() * $program->programCourses->count(),
            'resolution_summary' => $resolutionSummary,
            'blocked_resolutions' => $program->assignmentResolutions->filter(fn ($resolution): bool => $resolution->outcome->value === 'blocked')->map(fn ($resolution): array => [
                'learner_name' => $resolution->participant->learner->name,
                'course_title' => $resolution->programCourse->courseVersion->title,
                'reason' => $resolution->blocked_reason === 'version_conflict'
                    ? 'Penugasan yang ada menggunakan versi Course berbeda.'
                    : 'Learner tidak lagi aktif saat Program diaktifkan.',
            ])->values()->all(),
            'courses' => $program->programCourses->map(function ($item): array {
                return [
                    'course_id' => $item->course_id,
                    'position' => $item->position,
                    'title' => data_get($item, 'courseVersion.title') ?? data_get($item, 'course.currentPublishedVersion.title') ?? 'Course tidak tersedia',
                    'version_number' => data_get($item, 'courseVersion.version_number'),
                ];
            })->all(),
            'can_edit' => $program->status === AwarenessProgramStatus::Draft,
            'can_schedule' => $program->status === AwarenessProgramStatus::Draft,
            'can_complete' => $program->status === AwarenessProgramStatus::Active,
            'can_cancel' => in_array($program->status, [AwarenessProgramStatus::Draft, AwarenessProgramStatus::Scheduled, AwarenessProgramStatus::Active], true),
            'completion_summary' => $program->status === AwarenessProgramStatus::Active
                ? $this->service->completionSummary($program)
                : null,
        ];
    }

    /** @return array<string, mixed> */
    public function formOptions(User $actor): array
    {
        $this->authorize($actor);
        $subscription = $actor->tenant?->currentSubscription();
        $ids = $subscription ? $subscription->package->courses()->pluck('courses.id') : collect();

        $unitCounts = DB::table('organizational_unit_memberships as membership')
            ->join('users as learner', function ($join): void {
                $join->on('learner.id', '=', 'membership.user_id')->on('learner.tenant_id', '=', 'membership.tenant_id');
            })
            ->where('membership.tenant_id', $actor->tenant_id)->where('learner.role', UserRole::User->value)
            ->where('learner.is_active', true)->whereNull('learner.deleted_at')
            ->groupBy('membership.organizational_unit_id')
            ->selectRaw('membership.organizational_unit_id, count(*) as aggregate')->pluck('aggregate', 'organizational_unit_id');
        $allLearners = User::query()->where('tenant_id', $actor->tenant_id)->where('role', UserRole::User)->where('is_active', true)->whereNull('deleted_at')->count();
        $assignedLearners = (int) $unitCounts->sum();

        return [
            'subscription_active' => $subscription !== null,
            'target_preview' => ['all_count' => $allLearners, 'unassigned_count' => max(0, $allLearners - $assignedLearners)],
            'organizational_units' => OrganizationalUnit::query()->where('tenant_id', $actor->tenant_id)->where('is_active', true)->orderBy('name')->get()
                ->map(fn (OrganizationalUnit $unit): array => ['id' => $unit->id, 'code' => $unit->code, 'name' => $unit->name, 'eligible_count' => (int) ($unitCounts[$unit->id] ?? 0)])->all(),
            'courses' => Course::query()
                ->whereIn('id', $ids)
                ->whereNull('retired_at')
                ->whereNotNull('current_published_version_id')
                ->with('currentPublishedVersion:id,course_id,title,description,estimated_duration_minutes')
                ->orderBy('code')
                ->get()
                ->map(fn (Course $course): array => [
                    'id' => $course->id,
                    'code' => $course->code,
                    'title' => $course->currentPublishedVersion?->title,
                    'description' => $course->currentPublishedVersion?->description,
                    'duration_minutes' => $course->currentPublishedVersion?->estimated_duration_minutes,
                ])
                ->filter(fn (array $course): bool => $course['title'] !== null)
                ->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function project(AwarenessProgram $program): array
    {
        return [
            'id' => $program->id,
            'name' => $program->name,
            'status' => $program->status->value,
            'completion_policy' => $program->completion_policy->value,
            'course_count' => $program->program_courses_count ?? $program->programCourses()->count(),
            'participant_count' => $program->relationLoaded('participants') ? $program->participants->count() : $program->participants()->count(),
            'start_at' => $program->start_at?->toIso8601String(),
            'due_at' => $program->due_at?->toIso8601String(),
            'scheduled_at' => $program->scheduled_at?->toIso8601String(),
            'activated_at' => $program->activated_at?->toIso8601String(),
            'completed_at' => $program->completed_at?->toIso8601String(),
            'cancelled_at' => $program->cancelled_at?->toIso8601String(),
        ];
    }

    private function authorize(User $actor): void
    {
        abort_unless($actor->is_active && ! $actor->trashed() && $actor->isTenantAdmin() && $actor->tenant_id !== null, 403);
    }
}
