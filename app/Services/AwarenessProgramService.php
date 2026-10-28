<?php

namespace App\Services;

use App\Enums\AwarenessProgramCompletionPolicy;
use App\Enums\AwarenessProgramStatus;
use App\Enums\AwarenessProgramTargetType;
use App\Enums\CourseAssignmentStatus;
use App\Enums\UserRole;
use App\Models\AwarenessProgram;
use App\Models\AwarenessProgramAssignmentResolution;
use App\Models\AwarenessProgramCourse;
use App\Models\AwarenessProgramOrganizationalUnit;
use App\Models\AwarenessProgramParticipant;
use App\Models\Course;
use App\Models\OrganizationalUnit;
use App\Models\OrganizationalUnitMembership;
use App\Models\Subscription;
use App\Models\User;
use App\Support\Audit\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AwarenessProgramService
{
    public function create(User $actor, array $attributes, array $courseIds): AwarenessProgram
    {
        $this->authorize($actor);

        return DB::transaction(function () use ($actor, $attributes, $courseIds): AwarenessProgram {
            $program = AwarenessProgram::forceCreate([
                'tenant_id' => $actor->tenant_id,
                'name' => trim((string) $attributes['name']),
                'description' => $this->nullableTrim($attributes['description'] ?? null),
                'target_type' => $attributes['target_type'] ?? AwarenessProgramTargetType::AllLearners->value,
                'completion_policy' => $attributes['completion_policy'] ?? AwarenessProgramCompletionPolicy::AcceptExistingCompletion->value,
                'status' => AwarenessProgramStatus::Draft,
                'start_at' => $attributes['start_at'] ?? null,
                'due_at' => $attributes['due_at'] ?? null,
                'created_by' => $actor->id,
            ]);

            $this->replaceCourses($program, $courseIds);
            $this->replaceTarget($program, $attributes['organizational_unit_ids'] ?? []);
            Audit::logAs($actor, 'awareness_program.created', $program, ['course_count' => count($courseIds), 'target_type' => $program->target_type->value]);

            return $program->load('programCourses');
        }, 3);
    }

    public function updateDraft(User $actor, AwarenessProgram $program, array $attributes, array $courseIds): AwarenessProgram
    {
        $this->authorize($actor);

        return DB::transaction(function () use ($actor, $program, $attributes, $courseIds): AwarenessProgram {
            $locked = $this->lockOwned($actor, $program);
            $this->requireDraft($locked);
            $locked->forceFill([
                'name' => trim((string) $attributes['name']),
                'description' => $this->nullableTrim($attributes['description'] ?? null),
                'target_type' => $attributes['target_type'] ?? $locked->target_type->value,
                'completion_policy' => $attributes['completion_policy'] ?? $locked->completion_policy->value,
                'start_at' => $attributes['start_at'] ?? null,
                'due_at' => $attributes['due_at'] ?? null,
            ])->save();
            $this->replaceCourses($locked, $courseIds);
            $this->replaceTarget($locked, $attributes['organizational_unit_ids'] ?? []);
            Audit::logAs($actor, 'awareness_program.updated', $locked, ['course_count' => count($courseIds), 'target_type' => $locked->target_type->value]);

            return $locked->load('programCourses');
        }, 3);
    }

    public function schedule(User $actor, AwarenessProgram $program): AwarenessProgram
    {
        $this->authorize($actor);

        try {
            return DB::transaction(function () use ($actor, $program): AwarenessProgram {
                $locked = $this->lockOwned($actor, $program);
                $this->requireDraft($locked);
                $now = CarbonImmutable::now();

                if (! $locked->start_at || ! $locked->start_at->isAfter($now)) {
                    throw ValidationException::withMessages(['start_at' => 'Waktu mulai harus berada di masa depan.']);
                }
                if (! $locked->due_at || ! $locked->due_at->isAfter($locked->start_at)) {
                    throw ValidationException::withMessages(['due_at' => 'Waktu jatuh tempo harus setelah waktu mulai.']);
                }

                $items = AwarenessProgramCourse::query()
                    ->where('awareness_program_id', $locked->id)
                    ->orderBy('course_id')
                    ->lockForUpdate()
                    ->get();
                if ($items->isEmpty()) {
                    throw ValidationException::withMessages(['course_ids' => 'Pilih setidaknya satu Course.']);
                }

                foreach ($items as $item) {
                    app(CourseLifecycleLock::class)->lock((int) $item->course_id);
                }
                $courses = Course::query()->whereKey($items->pluck('course_id'))->orderBy('id')->get()->keyBy('id');
                $subscription = Subscription::query()
                    ->where('tenant_id', $actor->tenant_id)->where('status', 'active')
                    ->where(fn ($query) => $query->whereNull('started_at')->orWhere('started_at', '<=', $now))
                    ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', $now))
                    ->latest('started_at')->first();
                if (! $subscription) {
                    throw ValidationException::withMessages(['course_ids' => 'Organisasi tidak memiliki Subscription aktif.']);
                }
                $entitled = DB::table('package_course')->where('package_id', $subscription->package_id)
                    ->whereIn('course_id', $items->pluck('course_id'))->pluck('course_id')->map(fn ($id) => (int) $id)->all();

                foreach ($items as $item) {
                    $course = $courses->get($item->course_id);
                    if (! $course || $course->retired_at !== null || ! in_array((int) $item->course_id, $entitled, true)) {
                        throw ValidationException::withMessages(['course_ids' => 'Course ini tidak lagi tersedia untuk pelatihan baru.']);
                    }
                    $version = $course->currentPublishedVersion()->where('state', 'published')->first();
                    if (! $version) {
                        throw ValidationException::withMessages(['course_ids' => 'Course belum memiliki versi terbit yang memenuhi syarat.']);
                    }
                }

                $participants = $this->resolveParticipants($locked);
                if ($participants === []) {
                    throw ValidationException::withMessages(['target_type' => 'Tidak ada learner yang memenuhi syarat untuk target Program ini.']);
                }
                foreach ($participants as $participant) {
                    AwarenessProgramParticipant::forceCreate([
                        'tenant_id' => $locked->tenant_id,
                        'awareness_program_id' => $locked->id,
                        'learner_id' => $participant['learner_id'],
                        'organizational_unit_id' => $participant['organizational_unit_id'],
                        'organizational_unit_code_snapshot' => $participant['organizational_unit_code_snapshot'],
                        'organizational_unit_name_snapshot' => $participant['organizational_unit_name_snapshot'],
                    ]);
                }

                $locked->forceFill([
                    'status' => AwarenessProgramStatus::Scheduled,
                    'scheduled_at' => $now,
                    'scheduled_by' => $actor->id,
                ])->save();
                Audit::logAs($actor, 'awareness_program.scheduled', $locked, [
                    'course_count' => $items->count(),
                    'start_at' => $locked->start_at?->toIso8601String(),
                    'due_at' => $locked->due_at?->toIso8601String(),
                    'participant_count' => count($participants),
                ]);

                return $locked->refresh()->load('programCourses.courseVersion');
            }, 3);
        } catch (QueryException $exception) {
            if (str_contains($exception->getMessage(), 'unavailable for new training') || str_contains($exception->getMessage(), 'active tenant entitlement')) {
                throw ValidationException::withMessages(['course_ids' => 'Course ini tidak lagi tersedia untuk pelatihan baru.']);
            }
            throw $exception;
        }
    }

    public function reconcile(User $actor, AwarenessProgram $program): AwarenessProgram
    {
        $this->authorize($actor);

        return DB::transaction(function () use ($actor, $program): AwarenessProgram {
            $locked = $this->lockOwned($actor, $program);
            $this->activateDue($locked, $actor);

            return $locked->refresh();
        }, 3);
    }

    public function reconcileSystem(AwarenessProgram $program): AwarenessProgram
    {
        return DB::transaction(function () use ($program): AwarenessProgram {
            app(AwarenessProgramLifecycleLock::class)->lock((int) $program->id);
            $locked = AwarenessProgram::query()->whereKey($program->id)->where('tenant_id', $program->tenant_id)->lockForUpdate()->firstOrFail();
            $this->activateDue($locked, null);

            return $locked->refresh();
        }, 3);
    }

    public function cancel(User $actor, AwarenessProgram $program, string $reason): AwarenessProgram
    {
        $this->authorize($actor);
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 1000) {
            throw ValidationException::withMessages(['cancellation_reason' => 'Alasan pembatalan wajib diisi dan maksimal 1000 karakter.']);
        }

        return DB::transaction(function () use ($actor, $program, $reason): AwarenessProgram {
            $locked = $this->lockOwned($actor, $program);
            if ($locked->status === AwarenessProgramStatus::Completed || $locked->status === AwarenessProgramStatus::Cancelled) {
                throw ValidationException::withMessages(['status' => 'Program berstatus terminal dan tidak dapat dibatalkan.']);
            }
            $this->activateDue($locked, $actor);
            $locked->forceFill([
                'status' => AwarenessProgramStatus::Cancelled,
                'cancelled_at' => now(),
                'cancelled_by' => $actor->id,
                'cancellation_reason' => $reason,
            ])->save();
            Audit::logAs($actor, 'awareness_program.cancelled', $locked, ['reason' => $reason]);

            return $locked->refresh();
        }, 3);
    }

    public function complete(User $actor, AwarenessProgram $program): AwarenessProgram
    {
        $this->authorize($actor);

        return DB::transaction(function () use ($actor, $program): AwarenessProgram {
            $locked = $this->lockOwned($actor, $program);
            $this->activateDue($locked, $actor);
            $locked->refresh();

            if ($locked->status !== AwarenessProgramStatus::Active) {
                throw ValidationException::withMessages(['status' => 'Hanya Awareness Program aktif yang dapat diselesaikan.']);
            }

            $locked->forceFill([
                'status' => AwarenessProgramStatus::Completed,
                'completed_at' => now(),
                'completed_by' => $actor->id,
            ])->save();
            Audit::logAs($actor, 'awareness_program.completed', $locked, [
                'completion_summary' => $this->completionSummary($locked),
            ]);

            return $locked->refresh();
        }, 3);
    }

    /** @return array{participant_count:int, fully_completed:int, incomplete:int, needs_attention:int} */
    public function completionSummary(AwarenessProgram $program): array
    {
        $courseCount = AwarenessProgramCourse::query()
            ->where('awareness_program_id', $program->id)
            ->count();
        $participants = AwarenessProgramParticipant::query()
            ->where('awareness_program_id', $program->id)
            ->with(['resolutions.assignment:id,status'])
            ->get();

        $fullyCompleted = 0;
        $needsAttention = 0;
        foreach ($participants as $participant) {
            $resolutions = $participant->resolutions;
            if ($resolutions->contains(fn ($resolution): bool => $resolution->outcome->value === 'blocked')) {
                $needsAttention++;

                continue;
            }
            if ($courseCount > 0 && $resolutions->count() === $courseCount
                && $resolutions->every(fn ($resolution): bool => $resolution->assignment?->status === CourseAssignmentStatus::Completed)) {
                $fullyCompleted++;
            }
        }

        return [
            'participant_count' => $participants->count(),
            'fully_completed' => $fullyCompleted,
            'incomplete' => $participants->count() - $fullyCompleted - $needsAttention,
            'needs_attention' => $needsAttention,
        ];
    }

    private function lockOwned(User $actor, AwarenessProgram $program): AwarenessProgram
    {
        app(AwarenessProgramLifecycleLock::class)->lock((int) $program->id);
        $locked = AwarenessProgram::query()->whereKey($program->id)->where('tenant_id', $actor->tenant_id)->lockForUpdate()->first();
        abort_unless($locked !== null, 404);

        return $locked;
    }

    private function replaceCourses(AwarenessProgram $program, array $courseIds): void
    {
        $ids = array_values(array_map('intval', $courseIds));
        if (count($ids) !== count(array_unique($ids))) {
            throw ValidationException::withMessages(['course_ids' => 'Course yang sama tidak boleh dipilih lebih dari sekali.']);
        }

        $program->programCourses()->delete();
        foreach ($ids as $index => $courseId) {
            AwarenessProgramCourse::forceCreate([
                'tenant_id' => $program->tenant_id,
                'awareness_program_id' => $program->id,
                'course_id' => $courseId,
                'course_version_id' => null,
                'position' => $index + 1,
            ]);
        }
    }

    private function activateDue(AwarenessProgram $program, ?User $actor): void
    {
        if ($program->status !== AwarenessProgramStatus::Scheduled || ! $program->start_at || $program->start_at->isFuture()) {
            return;
        }
        $courses = AwarenessProgramCourse::query()->where('awareness_program_id', $program->id)->orderBy('course_id')->lockForUpdate()->get();
        if ($courses->isEmpty() || $courses->contains(fn (AwarenessProgramCourse $course) => $course->course_version_id === null)) {
            throw new \RuntimeException('Scheduled Awareness Program has incomplete Course pins.');
        }
        foreach ($courses as $programCourse) {
            app(CourseLifecycleLock::class)->lock((int) $programCourse->course_id);
            $course = Course::query()->findOrFail($programCourse->course_id);
            app(CourseAssignmentService::class)->assertTenantCourseEligible((string) $program->tenant_id, $course);
        }
        $participants = AwarenessProgramParticipant::query()->where('awareness_program_id', $program->id)->orderBy('learner_id')->lockForUpdate()->get();
        if ($participants->isEmpty()) {
            throw new \RuntimeException('Scheduled Awareness Program has no participant snapshot.');
        }
        User::withTrashed()->where('tenant_id', $program->tenant_id)->whereIn('id', $participants->pluck('learner_id'))->orderBy('id')->lockForUpdate()->get();

        $summary = ['created' => 0, 'reused' => 0, 'blocked' => 0];
        foreach ($participants as $participant) {
            foreach ($courses as $programCourse) {
                $existing = AwarenessProgramAssignmentResolution::query()
                    ->where('awareness_program_participant_id', $participant->id)
                    ->where('awareness_program_course_id', $programCourse->id)->first();
                if ($existing) {
                    $summary[$existing->outcome->value]++;

                    continue;
                }
                $resolution = app(CourseAssignmentService::class)->resolvePinnedForProgram(
                    (string) $program->tenant_id, (int) $participant->learner_id, (int) $programCourse->course_id,
                    (int) $programCourse->course_version_id, (int) $program->scheduled_by,
                    $program->completion_policy,
                );
                AwarenessProgramAssignmentResolution::forceCreate([
                    'tenant_id' => $program->tenant_id,
                    'awareness_program_id' => $program->id,
                    'awareness_program_participant_id' => $participant->id,
                    'awareness_program_course_id' => $programCourse->id,
                    'learner_id' => $participant->learner_id,
                    'course_id' => $programCourse->course_id,
                    'course_version_id' => $programCourse->course_version_id,
                    'course_assignment_id' => $resolution['assignment']?->id,
                    'outcome' => $resolution['outcome'],
                    'blocked_reason' => $resolution['blocked_reason'],
                    'resolved_at' => now(),
                ]);
                $summary[$resolution['outcome']]++;
            }
        }
        $program->forceFill(['status' => AwarenessProgramStatus::Active, 'activated_at' => now()])->save();
        $properties = $summary + [
            'completion_policy' => $program->completion_policy->value,
            'activated_at' => $program->activated_at?->toIso8601String(),
            'execution' => $actor ? 'request' : 'scheduler',
        ];
        $actor ? Audit::logAs($actor, 'awareness_program.activated', $program, $properties) : Audit::logForTenant((string) $program->tenant_id, 'awareness_program.activated', $program, $properties);
    }

    private function replaceTarget(AwarenessProgram $program, array $unitIds): void
    {
        $ids = array_values(array_map('intval', $unitIds));
        if (count($ids) !== count(array_unique($ids))) {
            throw ValidationException::withMessages(['organizational_unit_ids' => 'Unit organisasi yang sama tidak boleh dipilih lebih dari sekali.']);
        }
        $program->targetUnits()->delete();
        if ($program->target_type === AwarenessProgramTargetType::AllLearners) {
            if ($ids !== []) {
                throw ValidationException::withMessages(['organizational_unit_ids' => 'Target semua learner tidak menggunakan pilihan Unit organisasi.']);
            }

            return;
        }
        if ($ids === []) {
            throw ValidationException::withMessages(['organizational_unit_ids' => 'Pilih setidaknya satu Unit organisasi.']);
        }
        $units = OrganizationalUnit::query()->where('tenant_id', $program->tenant_id)->whereIn('id', $ids)->where('is_active', true)->pluck('id')->map(fn ($id) => (int) $id)->all();
        if (count($units) !== count($ids)) {
            throw ValidationException::withMessages(['organizational_unit_ids' => 'Unit organisasi tidak tersedia, tidak aktif, atau berasal dari tenant lain.']);
        }
        foreach ($ids as $unitId) {
            AwarenessProgramOrganizationalUnit::forceCreate(['tenant_id' => $program->tenant_id, 'awareness_program_id' => $program->id, 'organizational_unit_id' => $unitId]);
        }
    }

    /** @return list<array{learner_id:int, organizational_unit_id:?int, organizational_unit_code_snapshot:?string, organizational_unit_name_snapshot:?string}> */
    private function resolveParticipants(AwarenessProgram $program): array
    {
        $selectedUnitIds = [];
        if ($program->target_type === AwarenessProgramTargetType::OrganizationalUnits) {
            $targetRows = AwarenessProgramOrganizationalUnit::query()->where('awareness_program_id', $program->id)->orderBy('organizational_unit_id')->lockForUpdate()->get();
            if ($targetRows->isEmpty()) {
                throw ValidationException::withMessages(['organizational_unit_ids' => 'Pilih setidaknya satu Unit organisasi.']);
            }
            $selectedUnitIds = $targetRows->pluck('organizational_unit_id')->map(fn ($id) => (int) $id)->all();
            $units = OrganizationalUnit::query()->where('tenant_id', $program->tenant_id)->whereIn('id', $selectedUnitIds)->orderBy('id')->get();
            if ($units->count() !== count($selectedUnitIds) || $units->contains(fn (OrganizationalUnit $unit) => ! $unit->is_active)) {
                throw ValidationException::withMessages(['organizational_unit_ids' => 'Semua Unit target harus aktif saat Program dijadwalkan.']);
            }
        }

        $learnerIds = User::query()
            ->where('users.tenant_id', $program->tenant_id)
            ->where('users.role', UserRole::User)
            ->where('users.is_active', true)
            ->whereNull('users.deleted_at')
            ->when($selectedUnitIds !== [], fn ($query) => $query->whereExists(function ($membership) use ($selectedUnitIds): void {
                $membership->selectRaw('1')->from('organizational_unit_memberships')
                    ->whereColumn('organizational_unit_memberships.user_id', 'users.id')
                    ->whereColumn('organizational_unit_memberships.tenant_id', 'users.tenant_id')
                    ->whereIn('organizational_unit_memberships.organizational_unit_id', $selectedUnitIds);
            }))
            ->orderBy('users.id')->pluck('users.id')->map(fn ($id) => (int) $id)->all();

        $learners = User::query()->where('tenant_id', $program->tenant_id)->whereIn('id', $learnerIds)->orderBy('id')->lockForUpdate()->get();
        if ($selectedUnitIds !== []) {
            $units = OrganizationalUnit::query()->where('tenant_id', $program->tenant_id)->whereIn('id', $selectedUnitIds)->orderBy('id')->lockForUpdate()->get();
            if ($units->count() !== count($selectedUnitIds) || $units->contains(fn (OrganizationalUnit $unit) => ! $unit->is_active)) {
                throw ValidationException::withMessages(['organizational_unit_ids' => 'Semua Unit target harus aktif saat Program dijadwalkan.']);
            }
        }
        $memberships = OrganizationalUnitMembership::query()->where('tenant_id', $program->tenant_id)->whereIn('user_id', $learnerIds)
            ->with('organizationalUnit:id,tenant_id,code,name,is_active')->get()->keyBy('user_id');

        return $learners->map(function (User $learner) use ($memberships, $selectedUnitIds): ?array {
            $membership = $memberships->get($learner->id);
            $unit = $membership?->organizationalUnit;
            if ($selectedUnitIds !== [] && (! $unit || ! in_array((int) $unit->id, $selectedUnitIds, true) || ! $unit->is_active)) {
                return null;
            }

            return [
                'learner_id' => (int) $learner->id,
                'organizational_unit_id' => $unit?->id,
                'organizational_unit_code_snapshot' => $unit?->code,
                'organizational_unit_name_snapshot' => $unit?->name,
            ];
        })->filter()->values()->all();
    }

    private function requireDraft(AwarenessProgram $program): void
    {
        if ($program->status !== AwarenessProgramStatus::Draft) {
            throw ValidationException::withMessages(['status' => 'Hanya Program Draft yang dapat diubah atau dijadwalkan.']);
        }
    }

    private function authorize(User $actor): void
    {
        abort_unless($actor->is_active && ! $actor->trashed() && $actor->isTenantAdmin() && $actor->tenant_id !== null, 403);
    }

    private function nullableTrim(mixed $value): ?string
    {
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
