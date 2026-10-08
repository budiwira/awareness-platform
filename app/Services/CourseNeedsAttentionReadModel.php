<?php

namespace App\Services;

use App\Enums\CourseAssignmentStatus;
use App\Enums\UserRole;
use App\Models\CourseAssignment;
use App\Models\QuizAttempt;
use App\Models\QuizPlacement;
use App\Models\User;

class CourseNeedsAttentionReadModel
{
    public function __construct(private readonly CourseSequentialAccessService $sequential) {}

    /** @return array<int, array<string, mixed>> */
    public function list(User $actor): array
    {
        abort_unless($actor->is_active && $actor->role === UserRole::TenantAdmin && $actor->tenant_id !== null, 403);

        return CourseAssignment::query()
            ->where('tenant_id', $actor->tenant_id)
            ->where('status', CourseAssignmentStatus::NeedsAttention)
            ->with(['learner:id,name', 'courseVersion:id,title,version_number'])
            ->latest('updated_at')
            ->get()
            ->map(function (CourseAssignment $assignment): ?array {
                $item = $this->sequential->state($assignment)['continue_item'];
                if ($item === null || $item->type !== 'quiz') {
                    return null;
                }
                $placement = QuizPlacement::query()->where('learning_item_id', $item->id)->first();
                if ($placement === null) {
                    return null;
                }
                $used = QuizAttempt::query()
                    ->where('course_assignment_id', $assignment->id)
                    ->where('learning_item_id', $item->id)
                    ->count();
                $total = $placement->base_attempt_limit + $assignment->quizAttemptGrants()->where('learning_item_id', $item->id)->count();

                return [
                    'assignment_id' => $assignment->id,
                    'learning_item_id' => $item->id,
                    'learner' => ['id' => $assignment->learner_id, 'name' => $assignment->learner->name],
                    'course_title' => $assignment->courseVersion->title,
                    'version_number' => $assignment->courseVersion->version_number,
                    'quiz_title' => $item->title,
                    'attempts_used' => $used,
                    'attempt_limit' => $total,
                    'status' => $assignment->status->value,
                    'needs_attention_at' => $assignment->updated_at?->toIso8601String(),
                ];
            })
            ->filter()
            ->values()
            ->all();
    }
}
