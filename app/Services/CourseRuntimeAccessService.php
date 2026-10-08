<?php

namespace App\Services;

use App\Enums\CourseAssignmentStatus;
use App\Models\CourseAssignment;
use App\Models\User;

class CourseRuntimeAccessService
{
    public function assertReadable(User $learner, CourseAssignment $assignment): void
    {
        abort_unless(
            $learner->is_active
            && $learner->isUser()
            && $learner->tenant_id !== null
            && $assignment->tenant_id === $learner->tenant_id
            && $assignment->learner_id === $learner->id,
            403,
        );
        abort_if($assignment->status === CourseAssignmentStatus::Cancelled, 403, 'Penugasan Course telah dibatalkan.');
        abort_unless($learner->tenant?->currentSubscription() !== null, 403, 'Akses Course dijeda karena Subscription organisasi tidak aktif.');
    }

    public function assertMutable(User $learner, CourseAssignment $assignment): void
    {
        $this->assertReadable($learner, $assignment);
        abort_unless(
            in_array($assignment->status, [
                CourseAssignmentStatus::Assigned,
                CourseAssignmentStatus::InProgress,
                CourseAssignmentStatus::NeedsAttention,
            ], true),
            422,
            'Penugasan Course sudah berstatus terminal.',
        );
    }
}
