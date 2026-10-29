<?php

namespace App\Services;

use App\Enums\CourseAssignmentStatus;
use App\Enums\UserRole;
use App\Models\CourseAssignment;
use App\Models\CourseQuizAttemptGrant;
use App\Models\QuizAttempt;
use App\Models\QuizPlacement;
use App\Models\User;
use App\Support\Audit\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CourseQuizAttemptGrantService
{
    public function grant(User $actor, CourseAssignment $assignment, int $itemId, string $reason): CourseQuizAttemptGrant
    {
        abort_unless(
            $actor->is_active
            && $actor->role === UserRole::TenantAdmin
            && $actor->tenant_id !== null
            && $actor->tenant_id === $assignment->tenant_id,
            403,
        );
        abort_unless($actor->tenant?->currentSubscription() !== null, 403, 'Subscription organisasi tidak aktif.');
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 1000) {
            throw ValidationException::withMessages(['reason' => 'Alasan wajib diisi dan maksimal 1000 karakter.']);
        }

        return DB::transaction(function () use ($actor, $assignment, $itemId, $reason): CourseQuizAttemptGrant {
            $locked = CourseAssignment::query()
                ->whereKey($assignment->id)
                ->where('tenant_id', $actor->tenant_id)
                ->lockForUpdate()
                ->firstOrFail();
            abort_unless($locked->status === CourseAssignmentStatus::NeedsAttention, 409, 'Penugasan tidak lagi memerlukan tambahan attempt.');

            $blockedAttempt = QuizAttempt::query()
                ->where('course_assignment_id', $locked->id)
                ->whereIn('status', ['submitted', 'expired'])
                ->latest('id')
                ->first();
            abort_unless(
                $blockedAttempt !== null && (int) $blockedAttempt->learning_item_id === $itemId,
                422,
                'Item bukan Quiz wajib yang sedang terblokir.',
            );
            $placement = QuizPlacement::query()->where('learning_item_id', $itemId)->firstOrFail();
            abort_if(
                in_array($placement->purpose, [CourseAssessmentPolicy::PRETEST, CourseAssessmentPolicy::POSTTEST], true),
                422,
                'Pretest dan Posttest Awareness tidak menerima tambahan attempt.',
            );

            $grant = CourseQuizAttemptGrant::forceCreate([
                'tenant_id' => $locked->tenant_id,
                'course_assignment_id' => $locked->id,
                'learning_item_id' => $itemId,
                'granted_by' => $actor->id,
                'reason' => $reason,
                'created_at' => now(),
            ]);
            DB::statement("SELECT set_config('app.course_quiz_grant_id', ?, true)", [(string) $grant->id]);
            $locked->forceFill(['status' => CourseAssignmentStatus::InProgress])->save();
            Audit::logAs($actor, 'course.quiz_extra_attempt_granted', $grant, [
                'assignment_id' => $locked->id,
                'course_id' => $locked->course_id,
                'learning_item_id' => $itemId,
                'learner_id' => $locked->learner_id,
                'reason' => $reason,
            ]);

            return $grant;
        }, 3);
    }
}
