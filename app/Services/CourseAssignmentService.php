<?php

namespace App\Services;

use App\Enums\CourseAssignmentStatus;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseVersion;
use App\Models\Subscription;
use App\Models\User;
use App\Support\Audit\Audit;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CourseAssignmentService
{
    public function create(User $actor, int $learnerId, int $courseId): CourseAssignment
    {
        $this->authorizeTenantAdmin($actor);

        try {
            return DB::transaction(function () use ($actor, $learnerId, $courseId): CourseAssignment {
                $learner = User::query()
                    ->whereKey($learnerId)
                    ->where('tenant_id', $actor->tenant_id)
                    ->lockForUpdate()
                    ->first();

                if (! $learner) {
                    throw ValidationException::withMessages(['learner_id' => 'Learner tidak ditemukan di organisasi Anda.']);
                }

                if (! $learner->isUser() || ! $learner->is_active || $learner->trashed()) {
                    throw ValidationException::withMessages(['learner_id' => 'Learner harus aktif dan memiliki peran learner.']);
                }

                $course = Course::query()->whereKey($courseId)->lockForUpdate()->first();
                if (! $course || $course->retired_at !== null) {
                    throw ValidationException::withMessages(['course_id' => 'Course tidak tersedia untuk penugasan.']);
                }

                $subscription = Subscription::query()
                    ->where('tenant_id', $actor->tenant_id)
                    ->where('status', 'active')
                    ->where(fn ($query) => $query->whereNull('started_at')->orWhere('started_at', '<=', now()))
                    ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
                    ->latest('started_at')
                    ->lockForUpdate()
                    ->first();

                if (! $subscription) {
                    throw ValidationException::withMessages(['course_id' => 'Organisasi tidak memiliki Subscription aktif.']);
                }

                if (! DB::table('package_course')->where('package_id', $subscription->package_id)->where('course_id', $course->id)->exists()) {
                    throw ValidationException::withMessages(['course_id' => 'Course tidak termasuk dalam Package organisasi Anda.']);
                }

                $version = CourseVersion::query()
                    ->whereKey($course->current_published_version_id)
                    ->where('course_id', $course->id)
                    ->where('state', 'published')
                    ->lockForUpdate()
                    ->first();

                if (! $version) {
                    throw ValidationException::withMessages(['course_id' => 'Course belum memiliki versi terbit saat ini.']);
                }

                if (CourseAssignment::query()
                    ->where('tenant_id', $actor->tenant_id)
                    ->where('learner_id', $learner->id)
                    ->where('course_id', $course->id)
                    ->where('status', '<>', CourseAssignmentStatus::Cancelled->value)
                    ->lockForUpdate()
                    ->exists()) {
                    throw ValidationException::withMessages(['course_id' => 'Course sudah pernah ditugaskan dan belum dibatalkan.']);
                }

                $assignment = CourseAssignment::forceCreate([
                    'tenant_id' => $actor->tenant_id,
                    'learner_id' => $learner->id,
                    'course_id' => $course->id,
                    'course_version_id' => $version->id,
                    'assigned_by' => $actor->id,
                    'status' => CourseAssignmentStatus::Assigned,
                    'assigned_at' => now(),
                ]);

                Audit::logAs($actor, 'course.assignment_created', $assignment, [
                    'learner_id' => $learner->id,
                    'course_id' => $course->id,
                    'course_version_id' => $version->id,
                ]);

                return $assignment;
            }, 3);
        } catch (QueryException $exception) {
            if (str_contains($exception->getMessage(), 'course_assignments_one_non_cancelled')) {
                throw ValidationException::withMessages(['course_id' => 'Course sudah pernah ditugaskan dan belum dibatalkan.']);
            }

            throw $exception;
        }
    }

    public function cancel(User $actor, CourseAssignment $assignment, string $reason): CourseAssignment
    {
        $this->authorizeTenantAdmin($actor);
        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > 1000) {
            throw ValidationException::withMessages(['cancellation_reason' => 'Alasan pembatalan wajib diisi dan maksimal 1000 karakter.']);
        }

        return DB::transaction(function () use ($actor, $assignment, $reason): CourseAssignment {
            $locked = CourseAssignment::query()
                ->whereKey($assignment->id)
                ->where('tenant_id', $actor->tenant_id)
                ->lockForUpdate()
                ->first();

            if (! $locked) {
                abort(403, 'Penugasan Course bukan milik organisasi Anda.');
            }

            if (! in_array($locked->status, [CourseAssignmentStatus::Assigned, CourseAssignmentStatus::InProgress, CourseAssignmentStatus::NeedsAttention], true)) {
                throw ValidationException::withMessages(['status' => 'Penugasan berstatus terminal dan tidak dapat dibatalkan.']);
            }

            $locked->forceFill([
                'status' => CourseAssignmentStatus::Cancelled,
                'cancelled_at' => now(),
                'cancelled_by' => $actor->id,
                'cancellation_reason' => $reason,
            ])->save();

            Audit::logAs($actor, 'course.assignment_cancelled', $locked, [
                'reason' => $reason,
                'cancelled_by' => $actor->id,
            ]);

            return $locked;
        }, 3);
    }

    private function authorizeTenantAdmin(User $actor): void
    {
        abort_unless($actor->is_active && $actor->isTenantAdmin() && $actor->tenant_id !== null, 403);
    }
}
