<?php

namespace App\Services;

use App\Enums\CourseAssignmentStatus;
use App\Enums\CourseTargetedRemediationStatus;
use App\Models\Course;
use App\Models\CourseItemCompletion;
use App\Models\CourseTargetedRemediation;
use App\Models\LearningItem;
use App\Models\User;

class CourseTargetedRemediationReadModel
{
    public function __construct(private readonly CourseTargetedRemediationService $service) {}

    /** @return list<array<string, mixed>> */
    public function targetOptions(User $actor): array
    {
        $this->tenantAdmin($actor);
        $subscription = $actor->tenant?->currentSubscription();
        if (! $subscription) {
            return [];
        }

        return Course::query()
            ->whereNull('retired_at')
            ->whereNotNull('current_published_version_id')
            ->whereHas('packages', fn ($query) => $query->where('packages.id', $subscription->package_id))
            ->with('currentPublishedVersion:id,course_id,title,version_number,state')
            ->orderBy('code')
            ->get()
            ->filter(fn (Course $course): bool => $course->currentPublishedVersion?->state === 'published')
            ->map(fn (Course $course): array => [
                'course_id' => $course->id,
                'title' => $course->currentPublishedVersion->title,
                'version_number' => $course->currentPublishedVersion->version_number,
            ])->values()->all();
    }

    /** @return array<string, mixed> */
    public function tenantDetail(User $actor, CourseTargetedRemediation $remediation): array
    {
        $this->tenantAdmin($actor);
        abort_unless($remediation->tenant_id === $actor->tenant_id, 404);
        $this->service->reconcileLinkedCourseAssignment((int) $remediation->target_course_assignment_id, $actor);
        $remediation = $remediation->fresh([
            'learner:id,name,email',
            'sourceAssignment.courseVersion:id,title,version_number',
            'sourceLearningItem:id,title',
            'targetAssignment:id,status,completed_at',
            'targetCourseVersion:id,title,version_number',
        ]);

        return [
            'id' => $remediation->id,
            'status' => $remediation->status->value,
            'reason' => $remediation->reason,
            'assigned_at' => $remediation->assigned_at?->toIso8601String(),
            'completed_at' => $remediation->completed_at?->toIso8601String(),
            'cancelled_at' => $remediation->cancelled_at?->toIso8601String(),
            'cancellation_reason' => $remediation->cancellation_reason,
            'learner' => ['name' => $remediation->learner->name, 'email' => $remediation->learner->email],
            'source' => [
                'assignment_id' => $remediation->source_course_assignment_id,
                'course_title' => $remediation->sourceAssignment->courseVersion->title,
                'version_number' => $remediation->sourceAssignment->courseVersion->version_number,
                'quiz_title' => $remediation->sourceLearningItem->title,
            ],
            'target' => [
                'assignment_id' => $remediation->target_course_assignment_id,
                'course_title' => $remediation->targetCourseVersion->title,
                'version_number' => $remediation->targetCourseVersion->version_number,
                'assignment_status' => $remediation->targetAssignment->status->value,
            ],
        ];
    }

    /** @return array{active_remediations:list<array<string,mixed>>,completed_remediations:list<array<string,mixed>>} */
    public function learnerIndex(User $learner): array
    {
        abort_unless($learner->is_active && $learner->isUser() && $learner->tenant_id, 403);
        $rows = CourseTargetedRemediation::query()
            ->where('tenant_id', $learner->tenant_id)
            ->where('learner_id', $learner->id)
            ->whereIn('status', [CourseTargetedRemediationStatus::Active, CourseTargetedRemediationStatus::Completed])
            ->with(['targetAssignment:id,status,completed_at', 'targetCourseVersion:id,title,version_number'])
            ->orderByDesc('assigned_at')->get();

        $runtimeAvailable = $learner->tenant?->currentSubscription() !== null;
        $projected = $rows->map(function (CourseTargetedRemediation $row) use ($runtimeAvailable): array {
            $row = $row->fresh(['targetAssignment:id,status,completed_at', 'targetCourseVersion:id,title,version_number']);
            $derivedCompleted = $row->status === CourseTargetedRemediationStatus::Active
                && $row->targetAssignment->status->value === 'completed';
            $status = $derivedCompleted ? 'completed' : $row->status->value;
            $targetState = $row->targetAssignment->status->value;
            $canContinue = $runtimeAvailable && in_array($targetState, CourseAssignmentStatus::openValues(), true);

            return [
                '_status' => $status,
                'course_title' => $row->targetCourseVersion->title,
                'version_number' => $row->targetCourseVersion->version_number,
                'assigned_at' => $row->assigned_at?->toIso8601String(),
                'completed_at' => ($row->completed_at ?? ($derivedCompleted ? $row->targetAssignment->completed_at : null))?->toIso8601String(),
                'display_state' => $status === 'completed' ? 'completed' : ($canContinue ? 'available' : 'unavailable'),
                'status_label' => $status === 'completed' ? 'Selesai' : ($canContinue ? 'Aktif' : ($runtimeAvailable ? 'Tindakan diperlukan' : 'Dijeda')),
                'message' => $status === 'completed'
                    ? 'Pembelajaran tambahan telah selesai dan bukti penyelesaiannya tetap tersimpan.'
                    : ($canContinue
                        ? 'Pembelajaran tambahan ini siap dilanjutkan.'
                        : ($runtimeAvailable ? 'Progres Anda tetap tersimpan. Tindakan berikutnya belum tersedia.' : 'Akses belajar sedang dijeda. Progres Anda tetap tersimpan.')),
                'progress' => $this->progress($row),
                'course_url' => route('user.courses.show', $row->target_course_assignment_id),
                'action_label' => $status === 'completed' ? 'Tinjau Course' : ($canContinue ? ($targetState === 'assigned' ? 'Mulai belajar' : 'Lanjutkan belajar') : null),
                'action_url' => $status === 'completed'
                    ? ($runtimeAvailable ? route('user.courses.show', $row->target_course_assignment_id) : null)
                    : ($canContinue ? route('user.courses.continue', $row->target_course_assignment_id) : null),
            ];
        });

        return [
            'active_remediations' => $projected->where('_status', 'active')->map(fn (array $row): array => collect($row)->except('_status')->all())->values()->all(),
            'completed_remediations' => $projected->where('_status', 'completed')->map(fn (array $row): array => collect($row)->except('_status')->all())->values()->all(),
        ];
    }

    /** @return array{required_completed:int,required_total:int,percentage:int} */
    private function progress(CourseTargetedRemediation $remediation): array
    {
        $requiredIds = LearningItem::query()
            ->join('course_modules', 'course_modules.id', '=', 'learning_items.course_module_id')
            ->where('course_modules.course_version_id', $remediation->target_course_version_id)
            ->where('learning_items.is_required', true)
            ->pluck('learning_items.id');
        $completed = CourseItemCompletion::query()
            ->where('tenant_id', $remediation->tenant_id)
            ->where('course_assignment_id', $remediation->target_course_assignment_id)
            ->whereIn('learning_item_id', $requiredIds)
            ->count();
        $total = $requiredIds->count();

        return [
            'required_completed' => $completed,
            'required_total' => $total,
            'percentage' => $total === 0 ? 100 : (int) round(($completed / $total) * 100),
        ];
    }

    private function tenantAdmin(User $actor): void
    {
        abort_unless($actor->is_active && $actor->isTenantAdmin() && $actor->tenant_id, 403);
    }
}
