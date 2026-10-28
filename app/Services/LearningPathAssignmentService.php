<?php

namespace App\Services;

use App\Enums\AwarenessProgramCompletionPolicy;
use App\Enums\CourseAssignmentStatus;
use App\Enums\LearningPathAssignmentStatus;
use App\Enums\LearningPathStatus;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\LearningPath;
use App\Models\LearningPathAssignment;
use App\Models\LearningPathAssignmentCourse;
use App\Models\User;
use App\Support\Audit\Audit;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LearningPathAssignmentService
{
    /** @return array<string, mixed> */
    public function review(User $actor, int $learnerId, int $pathId, AwarenessProgramCompletionPolicy $policy): array
    {
        $this->authorizeTenantAdmin($actor);

        return DB::transaction(function () use ($actor, $learnerId, $pathId, $policy): array {
            $learner = $this->eligibleLearner($actor, $learnerId);
            $path = LearningPath::query()->whereKey($pathId)->where('status', LearningPathStatus::Active)->first();
            if (! $path) {
                throw ValidationException::withMessages(['learning_path_id' => 'Learning Path aktif tidak ditemukan.']);
            }
            $rows = $path->courseEntries()->with('course.currentPublishedVersion')->get();
            if ($rows->isEmpty()) {
                throw ValidationException::withMessages(['learning_path_id' => 'Learning Path tidak memiliki Course.']);
            }

            return [
                'learner' => ['id' => $learner->id, 'name' => $learner->name, 'email' => $learner->email],
                'path' => ['id' => $path->id, 'code' => $path->code, 'name' => $path->name],
                'completion_policy' => $policy->value,
                'courses' => $rows->map(function ($row) use ($actor, $learner, $policy): array {
                    $course = $row->course;
                    app(CourseAssignmentService::class)->assertTenantCourseEligible((string) $actor->tenant_id, $course);
                    $version = $course->currentPublishedVersion;
                    if ($course->retired_at !== null || ! $version || $version->state !== 'published') {
                        throw ValidationException::withMessages(['learning_path_id' => 'Salah satu Course tidak lagi tersedia untuk penugasan baru.']);
                    }

                    return [
                        'course_id' => $course->id, 'title' => $version->title, 'version' => $version->version_number,
                        'position' => $row->position, 'is_required' => $row->is_required,
                        'expectation' => $this->resolutionExpectation((string) $actor->tenant_id, (int) $learner->id, (int) $course->id, (int) $version->id, $policy),
                    ];
                })->all(),
            ];
        });
    }

    public function assign(User $actor, int $learnerId, int $pathId, AwarenessProgramCompletionPolicy $policy): LearningPathAssignment
    {
        $this->authorizeTenantAdmin($actor);

        try {
            return DB::transaction(function () use ($actor, $learnerId, $pathId, $policy): LearningPathAssignment {
                app(LearningPathLifecycleLock::class)->lock($pathId);
                $path = LearningPath::query()
                    ->whereKey($pathId)
                    ->where('status', LearningPathStatus::Active)
                    ->first();
                if (! $path) {
                    throw ValidationException::withMessages(['learning_path_id' => 'Learning Path aktif tidak ditemukan.']);
                }
                if (LearningPathAssignment::query()->where('tenant_id', $actor->tenant_id)->where('learner_id', $learnerId)->where('learning_path_id', $path->id)->where('status', LearningPathAssignmentStatus::Active)->lockForUpdate()->exists()) {
                    throw ValidationException::withMessages(['learning_path_id' => 'Learner sudah memiliki penugasan aktif untuk Path ini.']);
                }
                $definitions = $path->courseEntries()->orderBy('position')->get();
                if ($definitions->isEmpty() || ! $definitions->contains(fn ($row): bool => (bool) $row->is_required)) {
                    throw ValidationException::withMessages(['learning_path_id' => 'Definisi Learning Path tidak siap untuk penugasan.']);
                }

                foreach ($definitions->pluck('course_id')->map(fn ($id): int => (int) $id)->sort() as $courseId) {
                    app(CourseLifecycleLock::class)->lock($courseId);
                }
                $learner = $this->eligibleLearner($actor, $learnerId);
                $courses = Course::query()->whereIn('id', $definitions->pluck('course_id'))->with('currentPublishedVersion')->orderBy('id')->get()->keyBy('id');
                foreach ($definitions as $definition) {
                    $course = $courses->get($definition->course_id);
                    if (! $course || $course->retired_at !== null || ! $course->currentPublishedVersion || $course->currentPublishedVersion->state !== 'published') {
                        throw ValidationException::withMessages(['learning_path_id' => 'Salah satu Course tidak lagi tersedia untuk penugasan baru.']);
                    }
                    app(CourseAssignmentService::class)->assertTenantCourseEligible((string) $actor->tenant_id, $course);
                }

                $assignment = LearningPathAssignment::forceCreate([
                    'tenant_id' => $actor->tenant_id, 'learner_id' => $learner->id, 'learning_path_id' => $path->id,
                    'path_code_snapshot' => $path->code, 'path_name_snapshot' => $path->name, 'path_description_snapshot' => $path->description,
                    'completion_policy' => $policy, 'status' => LearningPathAssignmentStatus::Active,
                    'assigned_by' => $actor->id, 'assigned_at' => now(),
                ]);
                $summary = ['created' => 0, 'reused' => 0];
                foreach ($definitions as $definition) {
                    $course = $courses->get($definition->course_id);
                    $resolution = app(CourseAssignmentService::class)->resolvePinned(
                        (string) $actor->tenant_id, (int) $learner->id, (int) $course->id,
                        (int) $course->current_published_version_id, (int) $actor->id, $policy,
                    );
                    if ($resolution['outcome'] === 'blocked' || ! $resolution['assignment']) {
                        throw ValidationException::withMessages(['learning_path_id' => $resolution['blocked_reason'] === 'version_conflict'
                            ? 'Learner memiliki penugasan aktif pada versi Course yang berbeda.'
                            : 'Learner tidak memenuhi syarat penugasan Learning Path.']);
                    }
                    LearningPathAssignmentCourse::forceCreate([
                        'learning_path_assignment_id' => $assignment->id, 'tenant_id' => $assignment->tenant_id,
                        'learner_id' => $learner->id, 'course_id' => $course->id,
                        'course_version_id' => $course->current_published_version_id, 'position' => $definition->position,
                        'is_required' => $definition->is_required, 'course_assignment_id' => $resolution['assignment']->id,
                    ]);
                    $summary[$resolution['outcome']]++;
                }
                Audit::logAs($actor, 'learning_path_assignment.created', $assignment, $summary + ['completion_policy' => $policy->value]);
                $this->reconcileLocked($assignment, $actor);

                return $assignment->fresh('courseSnapshots.courseAssignment');
            }, 3);
        } catch (QueryException $exception) {
            if (str_contains($exception->getMessage(), 'learning_path_assignments_one_active')) {
                throw ValidationException::withMessages(['learning_path_id' => 'Learner sudah memiliki penugasan aktif untuk Path ini.']);
            }
            throw $exception;
        }
    }

    public function cancel(User $actor, LearningPathAssignment $assignment, string $reason): LearningPathAssignment
    {
        $this->authorizeTenantAdmin($actor);
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 1000) {
            throw ValidationException::withMessages(['cancellation_reason' => 'Alasan pembatalan wajib diisi dan maksimal 1000 karakter.']);
        }

        return DB::transaction(function () use ($actor, $assignment, $reason): LearningPathAssignment {
            $locked = LearningPathAssignment::query()->whereKey($assignment->id)->where('tenant_id', $actor->tenant_id)->lockForUpdate()->first();
            abort_unless($locked !== null, 404);
            if ($locked->status !== LearningPathAssignmentStatus::Active) {
                throw ValidationException::withMessages(['status' => 'Hanya Learning Path aktif yang dapat dibatalkan.']);
            }
            $locked->forceFill(['status' => LearningPathAssignmentStatus::Cancelled, 'cancelled_at' => now(), 'cancelled_by' => $actor->id, 'cancellation_reason' => $reason])->save();
            Audit::logAs($actor, 'learning_path_assignment.cancelled', $locked, ['reason' => $reason]);

            return $locked->fresh();
        }, 3);
    }

    public function reconcile(LearningPathAssignment $assignment, ?User $actor = null): LearningPathAssignment
    {
        return DB::transaction(function () use ($assignment, $actor): LearningPathAssignment {
            $locked = LearningPathAssignment::query()->whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            $this->reconcileLocked($locked, $actor);

            return $locked->fresh();
        }, 3);
    }

    public function reconcileLinkedCourseAssignment(int $courseAssignmentId, ?User $actor = null): void
    {
        $ids = LearningPathAssignmentCourse::query()->where('course_assignment_id', $courseAssignmentId)->pluck('learning_path_assignment_id');
        foreach ($ids as $id) {
            $assignment = LearningPathAssignment::query()->find($id);
            if ($assignment) {
                $this->reconcile($assignment, $actor);
            }
        }
    }

    private function reconcileLocked(LearningPathAssignment $assignment, ?User $actor): void
    {
        if ($assignment->status !== LearningPathAssignmentStatus::Active) {
            return;
        }
        $required = LearningPathAssignmentCourse::query()->where('learning_path_assignment_id', $assignment->id)->where('is_required', true)->get();
        if ($required->isEmpty() || $required->contains(fn ($row): bool => $row->courseAssignment()->value('status') !== CourseAssignmentStatus::Completed)) {
            return;
        }
        $assignment->forceFill(['status' => LearningPathAssignmentStatus::Completed, 'completed_at' => now()])->save();
        $properties = ['required_course_count' => $required->count()];
        $actor ? Audit::logAs($actor, 'learning_path_assignment.completed', $assignment, $properties) : Audit::logForTenant((string) $assignment->tenant_id, 'learning_path_assignment.completed', $assignment, $properties);
    }

    private function eligibleLearner(User $actor, int $learnerId): User
    {
        $learner = User::withTrashed()->whereKey($learnerId)->where('tenant_id', $actor->tenant_id)->lockForUpdate()->first();
        if (! $learner || ! $learner->isUser() || ! $learner->is_active || $learner->trashed()) {
            throw ValidationException::withMessages(['learner_id' => 'Learner aktif tidak ditemukan di organisasi Anda.']);
        }

        return $learner;
    }

    private function resolutionExpectation(string $tenantId, int $learnerId, int $courseId, int $versionId, AwarenessProgramCompletionPolicy $policy): string
    {
        if ($policy === AwarenessProgramCompletionPolicy::AcceptExistingCompletion && CourseAssignment::query()->where(['tenant_id' => $tenantId, 'learner_id' => $learnerId, 'course_id' => $courseId, 'course_version_id' => $versionId, 'status' => CourseAssignmentStatus::Completed])->exists()) {
            return 'reuse_completed';
        }
        $open = CourseAssignment::query()->where(['tenant_id' => $tenantId, 'learner_id' => $learnerId, 'course_id' => $courseId])->whereIn('status', CourseAssignmentStatus::openValues())->first();
        if ($open) {
            return $open->course_version_id === $versionId ? 'reuse_open' : 'version_conflict';
        }

        return 'create';
    }

    private function authorizeTenantAdmin(User $actor): void
    {
        abort_unless($actor->is_active && $actor->isTenantAdmin() && $actor->tenant_id !== null, 403);
    }
}
