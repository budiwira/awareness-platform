<?php

namespace App\Services;

use App\Enums\CourseAssignmentStatus;
use App\Enums\UserRole;
use App\Models\CourseAssignment;
use App\Models\QuizAttempt;
use App\Models\User;

class CourseNeedsAttentionReadModel
{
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
                $blockedAttempt = QuizAttempt::query()
                    ->where('course_assignment_id', $assignment->id)
                    ->whereIn('status', ['submitted', 'expired'])
                    ->latest('id')
                    ->first();
                if ($blockedAttempt === null || $blockedAttempt->learning_item_id === null) {
                    return null;
                }
                $used = QuizAttempt::query()
                    ->where('course_assignment_id', $assignment->id)
                    ->where('learning_item_id', $blockedAttempt->learning_item_id)
                    ->whereIn('status', ['submitted', 'expired'])
                    ->count();

                return [
                    'assignment_id' => $assignment->id,
                    'learning_item_id' => $blockedAttempt->learning_item_id,
                    'learner' => ['id' => $assignment->learner_id, 'name' => $assignment->learner->name],
                    'course_title' => $assignment->courseVersion->title,
                    'version_number' => $assignment->courseVersion->version_number,
                    'quiz_title' => 'Quiz wajib',
                    'attempts_used' => $used,
                    'attempt_limit' => $used,
                    'status' => $assignment->status->value,
                    'needs_attention_at' => $assignment->updated_at?->toIso8601String(),
                ];
            })
            ->filter()
            ->values()
            ->all();
    }
}
