<?php

namespace App\Services;

use App\Enums\CourseAssignmentStatus;
use App\Models\LearningPath;
use App\Models\LearningPathAssignment;
use App\Models\LearningPathAssignmentCourse;
use App\Models\User;

class LearningPathAssignmentReadModel
{
    public function __construct(private readonly LearningPathAssignmentService $service) {}

    /** @return array<string, mixed> */
    public function tenantIndex(User $actor): array
    {
        $this->tenantAdmin($actor);
        $assignments = LearningPathAssignment::query()->where('tenant_id', $actor->tenant_id)
            ->with(['learner:id,name,email', 'courseSnapshots.courseAssignment:id,status'])
            ->orderByDesc('assigned_at')->get()->map(fn (LearningPathAssignment $assignment): array => $this->tenantProjection($assignment))->all();

        return [
            'assignments' => $assignments,
            'options' => [
                'learners' => User::query()->where('tenant_id', $actor->tenant_id)->where('role', 'user')->where('is_active', true)->orderBy('name')->get(['id', 'name', 'email']),
                'paths' => LearningPath::query()->where('status', 'active')->orderBy('name')->get(['id', 'code', 'name']),
                'policies' => [
                    ['value' => 'accept_existing_completion', 'label' => 'Terima penyelesaian yang sudah ada'],
                    ['value' => 'require_fresh_completion', 'label' => 'Wajibkan penyelesaian baru'],
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function tenantDetail(User $actor, LearningPathAssignment $assignment): array
    {
        $this->tenantAdmin($actor);
        abort_unless($assignment->tenant_id === $actor->tenant_id, 404);
        $assignment = $this->service->reconcile($assignment, $actor);
        $assignment->load(['learner:id,name,email', 'courseSnapshots.courseVersion:id,title,version_number', 'courseSnapshots.courseAssignment:id,status,completed_at']);

        return $this->detailProjection($assignment, true);
    }

    /** @return array{active_paths:list<array<string,mixed>>,completed_paths:list<array<string,mixed>>} */
    public function learnerIndex(User $learner): array
    {
        $this->learner($learner);
        $assignments = LearningPathAssignment::query()->where('tenant_id', $learner->tenant_id)->where('learner_id', $learner->id)
            ->whereIn('status', ['active', 'completed'])->with(['courseSnapshots.courseAssignment:id,status'])->orderByDesc('assigned_at')->get()
            ->map(fn (LearningPathAssignment $assignment): LearningPathAssignment => $this->service->reconcile($assignment, $learner))
            ->map(function (LearningPathAssignment $assignment): array {
                $assignment->load('courseSnapshots.courseAssignment:id,status');
                $progress = $this->progress($assignment);
                $steps = $assignment->courseSnapshots->map(fn (LearningPathAssignmentCourse $snapshot): array => [
                    'position' => $snapshot->position,
                    'is_required' => $snapshot->is_required,
                    'state' => $this->courseState($snapshot->courseAssignment->status),
                ])->values()->all();

                return [
                    'id' => $assignment->id,
                    'name' => $assignment->path_name_snapshot,
                    'status' => $assignment->status->value,
                    'assigned_at' => $assignment->assigned_at?->toIso8601String(),
                    'completed_at' => $assignment->completed_at?->toIso8601String(),
                    'course_count' => count($steps),
                    'optional_count' => collect($steps)->where('is_required', false)->count(),
                    'progress' => $progress,
                    'steps' => $steps,
                    'detail_url' => route('user.learning-paths.show', $assignment),
                ];
            });

        return ['active_paths' => $assignments->where('status', 'active')->values()->all(), 'completed_paths' => $assignments->where('status', 'completed')->values()->all()];
    }

    /** @return array<string, mixed> */
    public function learnerDetail(User $learner, LearningPathAssignment $assignment): array
    {
        $this->learner($learner);
        abort_unless($assignment->tenant_id === $learner->tenant_id && $assignment->learner_id === $learner->id, 404);
        $assignment = $this->service->reconcile($assignment, $learner);
        $assignment->load(['courseSnapshots.courseVersion:id,title,version_number', 'courseSnapshots.courseAssignment:id,status,completed_at']);

        return $this->detailProjection($assignment, false);
    }

    public function continueAssignment(User $learner, LearningPathAssignment $assignment): ?int
    {
        $detail = $this->learnerDetail($learner, $assignment);
        foreach ($detail['courses'] as $course) {
            if ($course['is_required'] && $course['state'] !== 'completed') {
                return in_array($course['state'], ['needs_attention', 'cancelled'], true) ? null : $course['course_assignment_id'];
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function tenantProjection(LearningPathAssignment $assignment): array
    {
        return [
            'id' => $assignment->id, 'name' => $assignment->path_name_snapshot, 'status' => $assignment->status->value,
            'assigned_at' => $assignment->assigned_at?->toIso8601String(),
            'learner' => ['name' => $assignment->learner->name, 'email' => $assignment->learner->email],
            'progress' => $this->progress($assignment),
        ];
    }

    /** @return array<string, mixed> */
    private function detailProjection(LearningPathAssignment $assignment, bool $admin): array
    {
        $courses = $assignment->courseSnapshots->map(function (LearningPathAssignmentCourse $snapshot) use ($admin): array {
            $status = $snapshot->courseAssignment->status;

            return [
                'position' => $snapshot->position, 'is_required' => $snapshot->is_required,
                'title' => $snapshot->courseVersion->title, 'version_number' => $snapshot->courseVersion->version_number,
                'course_assignment_id' => $snapshot->course_assignment_id,
                'state' => $this->courseState($status),
                'action_url' => ! $admin && $status !== CourseAssignmentStatus::Cancelled
                    ? route('user.courses.show', $snapshot->course_assignment_id)
                    : null,
            ];
        })->all();

        $blocked = collect($courses)->contains(fn (array $course): bool => $course['is_required'] && in_array($course['state'], ['needs_attention', 'cancelled'], true));
        $hasIncompleteRequired = collect($courses)->contains(fn (array $course): bool => $course['is_required'] && $course['state'] !== 'completed');

        return [
            'id' => $assignment->id, 'name' => $assignment->path_name_snapshot, 'code' => $assignment->path_code_snapshot,
            'description' => $assignment->path_description_snapshot, 'status' => $assignment->status->value,
            'completion_policy' => $assignment->completion_policy->value, 'assigned_at' => $assignment->assigned_at?->toIso8601String(),
            'completed_at' => $assignment->completed_at?->toIso8601String(), 'progress' => $this->progress($assignment),
            'learner' => $admin ? ['name' => $assignment->learner->name, 'email' => $assignment->learner->email] : null,
            'courses' => $courses,
            'blocked' => $blocked,
            'continue_url' => ! $admin && $assignment->status->value === 'active' && ! $blocked && $hasIncompleteRequired
                ? route('user.learning-paths.continue', $assignment)
                : null,
        ];
    }

    private function courseState(CourseAssignmentStatus $status): string
    {
        return match ($status) {
            CourseAssignmentStatus::Completed => 'completed',
            CourseAssignmentStatus::NeedsAttention => 'needs_attention',
            CourseAssignmentStatus::Cancelled => 'cancelled',
            default => 'available',
        };
    }

    /** @return array{required_completed:int,required_total:int,percentage:int} */
    private function progress(LearningPathAssignment $assignment): array
    {
        $required = $assignment->courseSnapshots->where('is_required', true);
        $completed = $required->filter(fn (LearningPathAssignmentCourse $row): bool => $row->courseAssignment->status === CourseAssignmentStatus::Completed)->count();

        return ['required_completed' => $completed, 'required_total' => $required->count(), 'percentage' => $required->count() ? (int) round($completed / $required->count() * 100) : 0];
    }

    private function tenantAdmin(User $actor): void
    {
        abort_unless($actor->is_active && $actor->isTenantAdmin() && $actor->tenant_id, 403);
    }

    private function learner(User $actor): void
    {
        abort_unless($actor->is_active && $actor->isUser() && $actor->tenant_id, 403);
    }
}
