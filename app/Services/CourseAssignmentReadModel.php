<?php

namespace App\Services;

use App\Enums\CourseAssignmentStatus;
use App\Enums\UserRole;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseCertificate;
use App\Models\LearningItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class CourseAssignmentReadModel
{
    /** @return array<string, mixed> */
    public function index(User $actor, ?string $status = null, ?string $search = null): array
    {
        $this->authorize($actor);
        $allowedStatuses = array_column(CourseAssignmentStatus::cases(), 'value');
        $status = in_array($status, $allowedStatuses, true) ? $status : null;
        $search = trim((string) $search);

        $query = CourseAssignment::query()
            ->where('tenant_id', $actor->tenant_id)
            ->with(['learner:id,name,email', 'courseVersion:id,title,version_number', 'canceller:id,name'])
            ->withCount('completions')
            ->latest('assigned_at');

        if ($status !== null) {
            $query->where('status', $status);
        }
        if ($search !== '') {
            $query->where(function (Builder $builder) use ($search): void {
                $builder->whereHas('learner', fn (Builder $learner) => $learner
                    ->where('name', 'ilike', '%'.$search.'%')
                    ->orWhere('email', 'ilike', '%'.$search.'%'))
                    ->orWhereHas('courseVersion', fn (Builder $version) => $version->where('title', 'ilike', '%'.$search.'%'));
            });
        }

        return [
            'assignments' => $query->get()->map(fn (CourseAssignment $assignment): array => $this->project($assignment))->all(),
            'filters' => ['status' => $status, 'search' => $search],
            'options' => $this->assignmentOptions($actor),
        ];
    }

    /** @return array<string, mixed> */
    public function detail(User $actor, CourseAssignment $assignment): array
    {
        $this->authorize($actor);
        abort_unless($assignment->tenant_id === $actor->tenant_id, 403);
        $assignment->loadMissing(['learner:id,name,email', 'courseVersion:id,title,version_number', 'assigner:id,name', 'canceller:id,name']);

        return $this->project($assignment) + [
            'assigned_by' => $assignment->assigner?->name,
            'cancelled_by' => $assignment->canceller?->name,
            'cancellation_reason' => $assignment->cancellation_reason,
            'can_cancel' => in_array($assignment->status, [CourseAssignmentStatus::Assigned, CourseAssignmentStatus::InProgress, CourseAssignmentStatus::NeedsAttention], true),
        ];
    }

    /** @return array<string, mixed> */
    public function certificate(User $actor, CourseAssignment $assignment): array
    {
        $this->authorize($actor);
        abort_unless($assignment->tenant_id === $actor->tenant_id, 403);
        $certificate = $assignment->certificate()->firstOrFail();

        return $this->certificateProjection($certificate);
    }

    /** @return array<string, mixed> */
    private function assignmentOptions(User $actor): array
    {
        $subscription = $actor->tenant?->currentSubscription();
        $courseIds = $subscription === null
            ? collect()
            : $subscription->package->courses()->pluck('courses.id');

        return [
            'learners' => User::query()
                ->where('tenant_id', $actor->tenant_id)
                ->where('role', UserRole::User)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->orderBy('name')
                ->get(['id', 'name', 'email'])
                ->map(fn (User $learner): array => ['id' => $learner->id, 'name' => $learner->name, 'email' => $learner->email])
                ->all(),
            'courses' => Course::query()
                ->whereIn('id', $courseIds)
                ->whereNull('retired_at')
                ->whereNotNull('current_published_version_id')
                ->with('currentPublishedVersion:id,course_id,title,version_number')
                ->orderBy('code')
                ->get()
                ->map(fn (Course $course): array => [
                    'id' => $course->id,
                    'title' => $course->currentPublishedVersion?->title,
                    'version_number' => $course->currentPublishedVersion?->version_number,
                ])->filter(fn (array $course): bool => $course['title'] !== null)->values()->all(),
            'subscription_active' => $subscription !== null,
        ];
    }

    /** @return array<string, mixed> */
    private function project(CourseAssignment $assignment): array
    {
        $requiredIds = LearningItem::query()
            ->join('course_modules', 'course_modules.id', '=', 'learning_items.course_module_id')
            ->where('course_modules.course_version_id', $assignment->course_version_id)
            ->where('learning_items.is_required', true)
            ->pluck('learning_items.id');
        $optionalIds = LearningItem::query()
            ->join('course_modules', 'course_modules.id', '=', 'learning_items.course_module_id')
            ->where('course_modules.course_version_id', $assignment->course_version_id)
            ->where('learning_items.is_required', false)
            ->pluck('learning_items.id');
        $requiredCompleted = $assignment->completions()->whereIn('learning_item_id', $requiredIds)->count();
        $optionalCompleted = $assignment->completions()->whereIn('learning_item_id', $optionalIds)->count();
        $requiredTotal = $requiredIds->count();

        return [
            'id' => $assignment->id,
            'learner' => ['id' => $assignment->learner_id, 'name' => $assignment->learner->name, 'email' => $assignment->learner->email],
            'course_title' => $assignment->courseVersion->title,
            'version_number' => $assignment->courseVersion->version_number,
            'status' => $assignment->status->value,
            'assigned_at' => $assignment->assigned_at?->toIso8601String(),
            'started_at' => $assignment->started_at?->toIso8601String(),
            'completed_at' => $assignment->completed_at?->toIso8601String(),
            'cancelled_at' => $assignment->cancelled_at?->toIso8601String(),
            'progress' => [
                'required_completed' => $requiredCompleted,
                'required_total' => $requiredTotal,
                'percentage' => $requiredTotal === 0 ? 100 : (int) round(($requiredCompleted / $requiredTotal) * 100),
                'optional_completed' => $optionalCompleted,
                'optional_total' => $optionalIds->count(),
            ],
            'certificate_available' => $assignment->status === CourseAssignmentStatus::Completed && $assignment->certificate()->exists(),
        ];
    }

    /** @return array<string, mixed> */
    private function certificateProjection(CourseCertificate $certificate): array
    {
        return [
            'learner_name' => $certificate->learner_name_snapshot,
            'course_title' => $certificate->course_title_snapshot,
            'course_version' => $certificate->course_version_snapshot,
            'issued_at' => $certificate->issued_at?->toIso8601String(),
            'verification_code' => $certificate->verification_code,
        ];
    }

    private function authorize(User $actor): void
    {
        abort_unless($actor->is_active && $actor->role === UserRole::TenantAdmin && $actor->tenant_id !== null, 403);
    }
}
