<?php

namespace App\Services;

use App\Enums\CourseAssignmentStatus;
use App\Enums\UserRole;
use App\Models\CourseAssignment;
use App\Models\CourseCertificate;
use App\Models\CourseTargetedRemediation;
use App\Models\CourseVersion;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;

class LearnerEvidenceReadModel
{
    /** @return array{certificates: array<string, mixed>} */
    public function certificates(User $learner): array
    {
        $this->authorizeLearner($learner);

        $paginator = CourseCertificate::query()
            ->where('tenant_id', $learner->tenant_id)
            ->where('learner_id', $learner->id)
            ->with('assignment:id,tenant_id,learner_id,status,completed_at')
            ->orderByDesc('issued_at')
            ->orderByDesc('id')
            ->paginate(12)
            ->withQueryString();

        $paginator->through(fn (CourseCertificate $certificate): array => [
            'course_title' => $certificate->course_title_snapshot,
            'course_version' => $certificate->course_version_snapshot,
            'status_label' => 'Diterbitkan',
            'issued_at' => $certificate->issued_at?->toIso8601String(),
            'completed_at' => $certificate->assignment->completed_at?->toIso8601String(),
            'view_url' => route('user.courses.certificate', $certificate->course_assignment_id),
        ]);

        return ['certificates' => $this->paginatorArray($paginator)];
    }

    /** @return array{history: array<string, mixed>} */
    public function history(User $learner): array
    {
        $this->authorizeLearner($learner);

        $targetIds = CourseTargetedRemediation::query()
            ->select('target_course_assignment_id')
            ->where('tenant_id', $learner->tenant_id)
            ->where('learner_id', $learner->id)
            ->whereIn('status', ['active', 'completed']);

        $paginator = CourseAssignment::query()
            ->where('tenant_id', $learner->tenant_id)
            ->where('learner_id', $learner->id)
            ->where(function ($query) use ($targetIds): void {
                $query->whereIn('status', [
                    CourseAssignmentStatus::InProgress->value,
                    CourseAssignmentStatus::Completed->value,
                    CourseAssignmentStatus::Cancelled->value,
                    CourseAssignmentStatus::NeedsAttention->value,
                ])->orWhereIn('id', $targetIds);
            })
            ->with([
                'courseVersion:id,title,version_number',
                'courseVersion.modules:id,course_version_id',
                'courseVersion.modules.learningItems:id,course_module_id,is_required',
                'completions:id,course_assignment_id,learning_item_id',
                'certificate:id,course_assignment_id',
            ])
            ->orderByRaw('COALESCE(completed_at, cancelled_at, started_at, assigned_at) DESC')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        $pageIds = $paginator->getCollection()->pluck('id');
        $additionalLearningIds = CourseTargetedRemediation::query()
            ->where('tenant_id', $learner->tenant_id)
            ->where('learner_id', $learner->id)
            ->whereIn('target_course_assignment_id', $pageIds)
            ->whereIn('status', ['active', 'completed'])
            ->pluck('target_course_assignment_id')
            ->flip();

        $paginator->through(function (CourseAssignment $assignment) use ($additionalLearningIds): array {
            $additionalLearning = $additionalLearningIds->has($assignment->id);
            $presentation = $this->historyState($assignment->status);
            $version = $assignment->getRelation('courseVersion');
            $requiredItemIds = $version instanceof CourseVersion
                ? $version->modules->flatMap->learningItems->where('is_required', true)->pluck('id')
                : collect();
            $completedRequired = $assignment->completions
                ->whereIn('learning_item_id', $requiredItemIds)
                ->count();
            $requiredTotal = $requiredItemIds->count();
            $percentage = $requiredTotal > 0
                ? (int) round($completedRequired / $requiredTotal * 100)
                : 0;

            return [
                'course_title' => $version instanceof CourseVersion ? $version->title : 'Course tersimpan',
                'course_version' => $version instanceof CourseVersion ? 'v'.$version->version_number : null,
                'kind_label' => $additionalLearning ? 'Additional Learning' : 'Course',
                'status_label' => $presentation['label'],
                'status_description' => $presentation['description'],
                'badge_variant' => $presentation['variant'],
                'assigned_at' => $assignment->assigned_at?->toIso8601String(),
                'completed_at' => $assignment->completed_at?->toIso8601String(),
                'cancelled_at' => $assignment->cancelled_at?->toIso8601String(),
                'progress' => [
                    'completed_required' => $completedRequired,
                    'required_total' => $requiredTotal,
                    'percentage' => $percentage,
                ],
                'continue_url' => $assignment->status === CourseAssignmentStatus::InProgress
                    ? route('user.courses.continue', $assignment)
                    : null,
                'certificate_url' => $assignment->certificate === null
                    ? null
                    : route('user.courses.certificate', $assignment),
            ];
        });

        return ['history' => $this->paginatorArray($paginator)];
    }

    /** @return array{label: string, description: string, variant: string} */
    private function historyState(CourseAssignmentStatus $status): array
    {
        return match ($status) {
            CourseAssignmentStatus::Completed => ['label' => 'Selesai', 'description' => 'Pembelajaran ini telah diselesaikan dan buktinya tetap tersimpan.', 'variant' => 'completed'],
            CourseAssignmentStatus::Cancelled => ['label' => 'Dibatalkan', 'description' => 'Siklus pembelajaran ini telah dibatalkan. Tidak ada tindakan lanjutan.', 'variant' => 'neutral'],
            CourseAssignmentStatus::NeedsAttention => ['label' => 'Perlu perhatian', 'description' => 'Course memerlukan tindakan sebelum dapat dilanjutkan. Progres tersimpan.', 'variant' => 'warning'],
            CourseAssignmentStatus::InProgress => ['label' => 'Sedang dipelajari', 'description' => 'Pembelajaran ini masih berlangsung. Progres tersimpan dan dapat dilanjutkan.', 'variant' => 'active'],
            CourseAssignmentStatus::Assigned => ['label' => 'Ditugaskan', 'description' => 'Pembelajaran tambahan ini telah ditugaskan.', 'variant' => 'info'],
        };
    }

    private function authorizeLearner(User $learner): void
    {
        abort_unless($learner->is_active && $learner->role === UserRole::User && $learner->tenant_id !== null, 403);
    }

    /** @return array<string, mixed> */
    private function paginatorArray(LengthAwarePaginator $paginator): array
    {
        /** @var array<string, mixed> $result */
        $result = $paginator->toArray();

        return $result;
    }
}
