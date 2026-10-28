<?php

namespace App\Services;

use App\Enums\AwarenessProgramCompletionPolicy;
use App\Enums\CourseAssignmentStatus;
use App\Enums\CourseTargetedRemediationStatus;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseTargetedRemediation;
use App\Models\LearningItem;
use App\Models\QuizAttempt;
use App\Models\User;
use App\Support\Audit\Audit;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CourseTargetedRemediationService
{
    /** @return array<string, mixed> */
    public function review(User $actor, CourseAssignment $source, int $itemId, int $targetCourseId): array
    {
        $this->authorizeTenantAdmin($actor);

        return DB::transaction(function () use ($actor, $source, $itemId, $targetCourseId): array {
            $seed = CourseAssignment::query()->whereKey($source->id)->where('tenant_id', $actor->tenant_id)->firstOrFail();
            foreach (collect([(int) $seed->course_id, $targetCourseId])->unique()->sort() as $courseId) {
                app(CourseLifecycleLock::class)->lock($courseId);
            }
            $locked = CourseAssignment::query()->whereKey($seed->id)->where('tenant_id', $actor->tenant_id)->lockForUpdate()->firstOrFail();
            $evidence = $this->sourceEvidence($locked, $itemId);
            $target = $this->eligibleTarget((string) $actor->tenant_id, $targetCourseId, (int) $locked->course_id);
            $version = $target->currentPublishedVersion;
            $expectation = app(CourseAssignmentService::class)->resolutionExpectation(
                (string) $actor->tenant_id,
                (int) $locked->learner_id,
                (int) $target->id,
                (int) $version->id,
                AwarenessProgramCompletionPolicy::RequireFreshCompletion,
            );

            if ($expectation === 'version_conflict') {
                throw ValidationException::withMessages(['target_course_id' => 'Learner memiliki penugasan aktif pada versi Course target yang berbeda.']);
            }

            return [
                'source' => [
                    'assignment_id' => $locked->id,
                    'course_title' => $locked->courseVersion()->value('title'),
                    'quiz_title' => $evidence['item']->title,
                    'attempts_used' => $evidence['attempts_used'],
                    'attempt_limit' => $evidence['attempt_limit'],
                ],
                'target' => [
                    'course_id' => $target->id,
                    'title' => $version->title,
                    'version' => $version->version_number,
                    'resolution' => $expectation,
                ],
                'completion_policy' => AwarenessProgramCompletionPolicy::RequireFreshCompletion->value,
            ];
        }, 3);
    }

    public function assign(User $actor, CourseAssignment $source, int $itemId, int $targetCourseId, string $reason): CourseTargetedRemediation
    {
        $this->authorizeTenantAdmin($actor);
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 1000) {
            throw ValidationException::withMessages(['reason' => 'Alasan internal wajib diisi dan maksimal 1000 karakter.']);
        }

        try {
            return DB::transaction(function () use ($actor, $source, $itemId, $targetCourseId, $reason): CourseTargetedRemediation {
                $seed = CourseAssignment::query()->whereKey($source->id)->where('tenant_id', $actor->tenant_id)->firstOrFail();
                foreach (collect([(int) $seed->course_id, $targetCourseId])->unique()->sort() as $courseId) {
                    app(CourseLifecycleLock::class)->lock($courseId);
                }
                $locked = CourseAssignment::query()->whereKey($seed->id)->where('tenant_id', $actor->tenant_id)->lockForUpdate()->firstOrFail();
                $evidence = $this->sourceEvidence($locked, $itemId);

                $existing = CourseTargetedRemediation::query()
                    ->where('tenant_id', $actor->tenant_id)
                    ->where('source_course_assignment_id', $locked->id)
                    ->where('source_learning_item_id', $itemId)
                    ->where('status', '!=', CourseTargetedRemediationStatus::Cancelled)
                    ->lockForUpdate()
                    ->first();
                if ($existing) {
                    if ((int) $existing->target_course_id !== $targetCourseId) {
                        throw ValidationException::withMessages(['target_course_id' => 'Quiz sumber ini sudah memiliki pembelajaran tambahan yang tidak dibatalkan.']);
                    }

                    return $existing;
                }

                $target = $this->eligibleTarget((string) $actor->tenant_id, $targetCourseId, (int) $locked->course_id);
                $version = $target->currentPublishedVersion;
                $resolution = app(CourseAssignmentService::class)->resolvePinned(
                    (string) $actor->tenant_id,
                    (int) $locked->learner_id,
                    (int) $target->id,
                    (int) $version->id,
                    (int) $actor->id,
                    AwarenessProgramCompletionPolicy::RequireFreshCompletion,
                );
                if ($resolution['outcome'] === 'blocked' || ! $resolution['assignment']) {
                    throw ValidationException::withMessages(['target_course_id' => $resolution['blocked_reason'] === 'version_conflict'
                        ? 'Learner memiliki penugasan aktif pada versi Course target yang berbeda.'
                        : 'Learner tidak memenuhi syarat penugasan Course target.']);
                }

                $remediation = CourseTargetedRemediation::forceCreate([
                    'tenant_id' => $locked->tenant_id,
                    'learner_id' => $locked->learner_id,
                    'source_course_assignment_id' => $locked->id,
                    'source_learning_item_id' => $itemId,
                    'source_quiz_attempt_id' => $evidence['attempt']->id,
                    'source_course_id' => $locked->course_id,
                    'source_course_version_id' => $locked->course_version_id,
                    'target_course_id' => $target->id,
                    'target_course_version_id' => $version->id,
                    'target_course_assignment_id' => $resolution['assignment']->id,
                    'reason' => $reason,
                    'status' => CourseTargetedRemediationStatus::Active,
                    'assigned_by' => $actor->id,
                    'assigned_at' => now(),
                ]);
                Audit::logAs($actor, 'course.targeted_remediation.created', $remediation, [
                    'source_course_assignment_id' => $locked->id,
                    'source_learning_item_id' => $itemId,
                    'source_quiz_attempt_id' => $evidence['attempt']->id,
                    'target_course_id' => $target->id,
                    'target_course_version_id' => $version->id,
                    'target_course_assignment_id' => $resolution['assignment']->id,
                    'resolution' => $resolution['outcome'],
                ]);

                return $remediation->fresh();
            }, 3);
        } catch (QueryException $exception) {
            if (! str_contains($exception->getMessage(), 'course_targeted_remediations_one_non_cancelled_source')) {
                throw $exception;
            }
            $existing = CourseTargetedRemediation::query()
                ->where('tenant_id', $actor->tenant_id)
                ->where('source_course_assignment_id', $source->id)
                ->where('source_learning_item_id', $itemId)
                ->where('status', '!=', CourseTargetedRemediationStatus::Cancelled)
                ->first();
            if ($existing && (int) $existing->target_course_id === $targetCourseId) {
                return $existing;
            }
            throw ValidationException::withMessages(['target_course_id' => 'Quiz sumber ini sudah memiliki pembelajaran tambahan yang tidak dibatalkan.']);
        }
    }

    public function cancel(User $actor, CourseTargetedRemediation $remediation, string $reason): CourseTargetedRemediation
    {
        $this->authorizeTenantAdmin($actor);
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 1000) {
            throw ValidationException::withMessages(['cancellation_reason' => 'Alasan pembatalan wajib diisi dan maksimal 1000 karakter.']);
        }

        return DB::transaction(function () use ($actor, $remediation, $reason): CourseTargetedRemediation {
            $locked = CourseTargetedRemediation::query()->whereKey($remediation->id)->where('tenant_id', $actor->tenant_id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== CourseTargetedRemediationStatus::Active) {
                throw ValidationException::withMessages(['status' => 'Hanya pembelajaran tambahan aktif yang dapat dibatalkan.']);
            }
            $locked->forceFill([
                'status' => CourseTargetedRemediationStatus::Cancelled,
                'cancelled_at' => now(),
                'cancelled_by' => $actor->id,
                'cancellation_reason' => $reason,
            ])->save();
            Audit::logAs($actor, 'course.targeted_remediation.cancelled', $locked, ['reason' => $reason]);

            return $locked->fresh();
        }, 3);
    }

    public function reconcileLinkedCourseAssignment(int $courseAssignmentId, ?User $actor = null): void
    {
        if ($actor?->isUser()) {
            return;
        }
        $ids = CourseTargetedRemediation::query()
            ->where('target_course_assignment_id', $courseAssignmentId)
            ->where('status', CourseTargetedRemediationStatus::Active)
            ->pluck('id');
        foreach ($ids as $id) {
            DB::transaction(function () use ($id, $actor): void {
                $remediation = CourseTargetedRemediation::query()->whereKey($id)->lockForUpdate()->first();
                if (! $remediation || $remediation->status !== CourseTargetedRemediationStatus::Active) {
                    return;
                }
                $target = CourseAssignment::query()->whereKey($remediation->target_course_assignment_id)->lockForUpdate()->first();
                if (! $target || $target->status !== CourseAssignmentStatus::Completed) {
                    return;
                }
                $remediation->forceFill(['status' => CourseTargetedRemediationStatus::Completed, 'completed_at' => now()])->save();
                $properties = ['target_course_assignment_id' => $target->id];
                $actor
                    ? Audit::logAs($actor, 'course.targeted_remediation.completed', $remediation, $properties)
                    : Audit::logForTenant((string) $remediation->tenant_id, 'course.targeted_remediation.completed', $remediation, $properties);
            }, 3);
        }
    }

    /** @return array{item: LearningItem, attempt: QuizAttempt, attempts_used: int, attempt_limit: int} */
    private function sourceEvidence(CourseAssignment $source, int $itemId): array
    {
        if ($source->status !== CourseAssignmentStatus::NeedsAttention) {
            throw ValidationException::withMessages(['source_assignment' => 'Penugasan sumber tidak lagi berstatus perlu perhatian.']);
        }
        if (CourseTargetedRemediation::query()->where('target_course_assignment_id', $source->id)->exists()) {
            throw ValidationException::withMessages(['source_assignment' => 'Pembelajaran tambahan bertingkat belum didukung.']);
        }
        $evidence = app(CourseQuizExhaustionEvidence::class)->forItem($source, $itemId);
        if ($evidence === null) {
            throw ValidationException::withMessages(['source_learning_item_id' => 'Bukti Quiz sumber belum terminal atau batas attempt belum habis.']);
        }

        return $evidence;
    }

    private function eligibleTarget(string $tenantId, int $targetCourseId, int $sourceCourseId): Course
    {
        if ($targetCourseId === $sourceCourseId) {
            throw ValidationException::withMessages(['target_course_id' => 'Course target harus berbeda dari Course sumber.']);
        }
        $target = Course::query()->whereKey($targetCourseId)->with('currentPublishedVersion')->first();
        if (! $target || $target->retired_at !== null || ! $target->currentPublishedVersion || $target->currentPublishedVersion->state !== 'published') {
            throw ValidationException::withMessages(['target_course_id' => 'Course target tidak tersedia untuk penugasan baru.']);
        }
        app(CourseAssignmentService::class)->assertTenantCourseEligible($tenantId, $target);

        return $target;
    }

    private function authorizeTenantAdmin(User $actor): void
    {
        abort_unless($actor->is_active && $actor->isTenantAdmin() && $actor->tenant_id !== null, 403);
    }
}
