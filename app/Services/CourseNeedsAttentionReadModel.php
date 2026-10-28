<?php

namespace App\Services;

use App\Enums\CourseAssignmentStatus;
use App\Enums\UserRole;
use App\Models\CourseAssignment;
use App\Models\CourseTargetedRemediation;
use App\Models\User;

class CourseNeedsAttentionReadModel
{
    public function __construct(private readonly CourseQuizExhaustionEvidence $exhaustion) {}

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
                $evidence = $this->exhaustion->latestForAssignment($assignment);
                if ($evidence === null) {
                    return null;
                }

                $remediation = CourseTargetedRemediation::query()
                    ->where('source_course_assignment_id', $assignment->id)
                    ->where('source_learning_item_id', $evidence['item']->id)
                    ->where('status', '!=', 'cancelled')
                    ->first();
                $isRemediationTarget = CourseTargetedRemediation::query()
                    ->where('target_course_assignment_id', $assignment->id)->exists();

                return [
                    'assignment_id' => $assignment->id,
                    'learning_item_id' => $evidence['item']->id,
                    'learner' => ['id' => $assignment->learner_id, 'name' => $assignment->learner->name],
                    'course_title' => $assignment->courseVersion->title,
                    'source_course_id' => $assignment->course_id,
                    'version_number' => $assignment->courseVersion->version_number,
                    'quiz_title' => $evidence['item']->title,
                    'attempts_used' => $evidence['attempts_used'],
                    'attempt_limit' => $evidence['attempt_limit'],
                    'status' => $assignment->status->value,
                    'needs_attention_at' => $evidence['needs_attention_at'],
                    'extra_attempt' => [
                        'granted' => $evidence['grant_count'] > 0,
                        'label' => $evidence['grant_count'] > 0 ? 'Tambahan percobaan diberikan' : 'Belum ada tambahan percobaan',
                    ],
                    'remediation_eligible' => ! $isRemediationTarget,
                    'remediation' => $remediation ? [
                        'status' => $remediation->status->value,
                        'url' => route('tenant.targeted-remediations.show', $remediation),
                    ] : null,
                ];
            })
            ->filter()
            ->values()
            ->all();
    }
}
