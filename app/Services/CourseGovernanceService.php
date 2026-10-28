<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\CourseVersionReference;
use App\Models\User;
use App\Support\Audit\Audit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class CourseGovernanceService
{
    /**
     * @param  array{content_owner_id?: ?int, last_reviewed_on?: ?string, review_due_on?: ?string, references?: list<array{label: string, url?: ?string}>}  $attributes
     */
    public function update(User $actor, Course $course, int $versionId, array $attributes): CourseVersion
    {
        Gate::forUser($actor)->authorize('update', CourseVersion::query()->findOrFail($versionId));

        $validated = Validator::make($attributes, [
            'content_owner_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where(fn ($query) => $query
                ->where('role', UserRole::SuperAdmin->value)
                ->whereNull('tenant_id')->where('is_active', true)->whereNull('deleted_at'))],
            'last_reviewed_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'review_due_on' => ['nullable', 'date_format:Y-m-d', 'after:last_reviewed_on'],
            'references' => ['array', 'max:20'],
            'references.*.label' => ['required', 'string', 'max:500', 'not_regex:/[\x00-\x1F\x7F]/'],
            'references.*.url' => ['nullable', 'string', 'max:2048', 'url:http,https'],
        ], [
            'content_owner_id.exists' => 'Pilih Content Owner Platform Admin yang aktif.',
            'last_reviewed_on.before_or_equal' => 'Tanggal review terakhir tidak boleh berada di masa depan.',
            'review_due_on.after' => 'Tanggal review berikutnya harus setelah tanggal review terakhir.',
            'references.max' => 'Maksimal 20 referensi dapat disimpan.',
            'references.*.url.url' => 'URL referensi harus menggunakan skema http atau https.',
        ])->validate();

        return DB::transaction(function () use ($actor, $course, $versionId, $validated): CourseVersion {
            app(CourseLifecycleLock::class)->lock((int) $course->id);
            $lockedCourse = Course::query()->lockForUpdate()->findOrFail($course->id);
            $version = CourseVersion::query()->lockForUpdate()->findOrFail($versionId);

            if ($lockedCourse->retired_at !== null || $lockedCourse->current_draft_version_id !== $version->id
                || $version->course_id !== $lockedCourse->id || $version->state !== 'draft') {
                throw ValidationException::withMessages(['version_id' => 'Governance hanya dapat diubah pada Draft Course aktif saat ini.']);
            }

            $before = $this->auditSnapshot($version);
            $version->forceFill([
                'content_owner_id' => $validated['content_owner_id'] ?? null,
                'last_reviewed_on' => $validated['last_reviewed_on'] ?? null,
                'review_due_on' => $validated['review_due_on'] ?? null,
            ])->save();

            CourseVersionReference::query()->where('course_version_id', $version->id)->delete();
            foreach (array_values($validated['references'] ?? []) as $index => $reference) {
                $version->governanceReferences()->create([
                    'label' => trim($reference['label']),
                    'url' => isset($reference['url']) && trim((string) $reference['url']) !== '' ? trim($reference['url']) : null,
                    'position' => $index + 1,
                ]);
            }
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
            DB::statement('SET CONSTRAINTS ALL DEFERRED');

            $fresh = $version->fresh(['contentOwner', 'governanceReferences']);
            if (! $fresh instanceof CourseVersion) {
                throw new RuntimeException('Course governance could not be reloaded.');
            }
            Audit::logAs($actor, 'course_version.governance_updated', $fresh, [
                'course_id' => $lockedCourse->id,
                'before' => $before,
                'after' => $this->auditSnapshot($fresh),
            ]);

            return $fresh;
        });
    }

    /** @return list<User> */
    public function eligibleOwners(User $actor): array
    {
        abort_unless($actor->role === UserRole::SuperAdmin && $actor->is_active && $actor->deleted_at === null, 403);

        return User::query()->where('role', UserRole::SuperAdmin)->whereNull('tenant_id')
            ->where('is_active', true)->whereNull('deleted_at')->orderBy('name')->orderBy('email')->get()->all();
    }

    public function reviewStatus(CourseVersion $version): string
    {
        if ($version->review_due_on === null) {
            return 'not_recorded';
        }
        $due = Carbon::parse($version->review_due_on)->startOfDay();
        if ($due->isBefore(today())) {
            return 'overdue';
        }

        return $due->lessThanOrEqualTo(today()->addDays(30)) ? 'due' : 'current';
    }

    /** @return array{content_owner_id: ?int, last_reviewed_on: ?string, review_due_on: ?string, reference_count: int} */
    private function auditSnapshot(CourseVersion $version): array
    {
        return [
            'content_owner_id' => $version->content_owner_id,
            'last_reviewed_on' => $version->last_reviewed_on?->toDateString(),
            'review_due_on' => $version->review_due_on?->toDateString(),
            'reference_count' => $version->governanceReferences()->count(),
        ];
    }
}
