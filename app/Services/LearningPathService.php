<?php

namespace App\Services;

use App\Enums\LearningPathStatus;
use App\Enums\UserRole;
use App\Models\Course;
use App\Models\LearningPath;
use App\Models\User;
use App\Support\Audit\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class LearningPathService
{
    /** @param array{code: string, name: string, description?: ?string} $attributes */
    public function create(User $actor, array $attributes): LearningPath
    {
        $this->authorizeMutation($actor);
        $validated = Validator::make($attributes, $this->metadataRules(true))->validate();

        return DB::transaction(function () use ($actor, $validated): LearningPath {
            $path = LearningPath::query()->create([
                ...$validated,
                'status' => LearningPathStatus::Draft,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);
            Audit::logAs($actor, 'learning_path.created', $path, ['code' => $path->code, 'name' => $path->name]);

            return $path;
        }, 3);
    }

    /** @param array{name: string, description?: ?string} $attributes */
    public function updateMetadata(User $actor, LearningPath $path, array $attributes): LearningPath
    {
        $this->authorizeMutation($actor);
        $validated = Validator::make($attributes, $this->metadataRules(false))->validate();

        return DB::transaction(function () use ($actor, $path, $validated): LearningPath {
            app(LearningPathLifecycleLock::class)->lock((int) $path->id);
            $locked = LearningPath::query()->lockForUpdate()->findOrFail($path->id);
            $before = $locked->only(['name', 'description']);
            $locked->fill([...$validated, 'updated_by' => $actor->id])->save();
            Audit::logAs($actor, 'learning_path.updated', $locked, ['change' => 'details', 'before' => $before, 'after' => $locked->only(['name', 'description'])]);

            return $locked->fresh();
        }, 3);
    }

    /** @param list<array{course_id: int, is_required: bool}> $entries */
    public function syncCourses(User $actor, LearningPath $path, array $entries): LearningPath
    {
        $this->authorizeMutation($actor);
        $validated = Validator::make(['courses' => $entries], [
            'courses' => ['array'],
            'courses.*.course_id' => ['required', 'integer', 'distinct', 'exists:courses,id'],
            'courses.*.is_required' => ['required', 'boolean'],
        ])->validate()['courses'];

        return DB::transaction(function () use ($actor, $path, $validated): LearningPath {
            app(LearningPathLifecycleLock::class)->lock((int) $path->id);
            $locked = LearningPath::query()->lockForUpdate()->findOrFail($path->id);
            $courseIds = collect($validated)->pluck('course_id')->map(fn ($id): int => (int) $id)->sort()->values();
            foreach ($courseIds as $courseId) {
                app(CourseLifecycleLock::class)->lock($courseId);
            }
            Course::query()->whereIn('id', $courseIds)->orderBy('id')->lockForUpdate()->get();

            if ($locked->status === LearningPathStatus::Active) {
                $blockers = $this->blockersForEntries($validated);
                if ($blockers !== []) {
                    throw ValidationException::withMessages(['courses' => $blockers]);
                }
            }

            $before = $locked->courseEntries()->get(['course_id', 'position', 'is_required'])->toArray();
            $locked->courseEntries()->delete();
            foreach (array_values($validated) as $index => $entry) {
                $locked->courseEntries()->create([
                    'course_id' => (int) $entry['course_id'],
                    'position' => $index + 1,
                    'is_required' => (bool) $entry['is_required'],
                ]);
            }
            $locked->forceFill(['updated_by' => $actor->id])->save();
            Audit::logAs($actor, 'learning_path.updated', $locked, ['change' => 'courses', 'before' => $before, 'after' => $locked->courseEntries()->get(['course_id', 'position', 'is_required'])->toArray()]);

            return $locked->fresh('courseEntries.course.currentPublishedVersion');
        }, 3);
    }

    public function activate(User $actor, LearningPath $path): LearningPath
    {
        return $this->transition($actor, $path, LearningPathStatus::Active);
    }

    public function deactivate(User $actor, LearningPath $path): LearningPath
    {
        return $this->transition($actor, $path, LearningPathStatus::Inactive);
    }

    /** @return list<string> */
    public function readinessBlockers(LearningPath $path): array
    {
        $entries = $path->courseEntries()->get()->map(fn ($entry): array => [
            'course_id' => (int) $entry->course_id,
            'is_required' => (bool) $entry->is_required,
        ])->all();

        return $this->blockersForEntries($entries);
    }

    private function transition(User $actor, LearningPath $path, LearningPathStatus $target): LearningPath
    {
        $this->authorizeMutation($actor);

        return DB::transaction(function () use ($actor, $path, $target): LearningPath {
            app(LearningPathLifecycleLock::class)->lock((int) $path->id);
            $locked = LearningPath::query()->lockForUpdate()->findOrFail($path->id);
            if ($target === LearningPathStatus::Active) {
                $ids = $locked->courseEntries()->orderBy('course_id')->pluck('course_id');
                foreach ($ids as $courseId) {
                    app(CourseLifecycleLock::class)->lock((int) $courseId);
                }
                Course::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
                $blockers = $this->readinessBlockers($locked);
                if ($blockers !== []) {
                    throw ValidationException::withMessages(['status' => $blockers]);
                }
            }
            if ($locked->status === $target) {
                return $locked;
            }
            $locked->forceFill(['status' => $target, 'updated_by' => $actor->id])->save();
            Audit::logAs($actor, $target === LearningPathStatus::Active ? 'learning_path.activated' : 'learning_path.deactivated', $locked, ['code' => $locked->code]);

            return $locked->fresh();
        }, 3);
    }

    /** @param list<array{course_id: int, is_required: bool}> $entries @return list<string> */
    private function blockersForEntries(array $entries): array
    {
        if ($entries === []) {
            return ['Tambahkan setidaknya satu Course.'];
        }
        $blockers = [];
        if (! collect($entries)->contains(fn ($entry): bool => (bool) $entry['is_required'])) {
            $blockers[] = 'Tandai setidaknya satu Course sebagai wajib.';
        }
        $ids = collect($entries)->pluck('course_id')->map(fn ($id): int => (int) $id)->all();
        if (count($ids) !== count(array_unique($ids))) {
            $blockers[] = 'Course yang sama tidak boleh ditambahkan dua kali.';
        }
        $courses = Course::query()->whereIn('id', $ids)->get()->keyBy('id');
        foreach ($ids as $id) {
            $course = $courses->get($id);
            if (! $course) {
                $blockers[] = "Course #{$id} tidak tersedia.";
            } elseif ($course->retired_at !== null) {
                $blockers[] = "Course {$course->code} sudah retired; ganti sebelum aktivasi.";
            } elseif ($course->current_published_version_id === null) {
                $blockers[] = "Course {$course->code} belum memiliki versi published.";
            }
        }

        return $blockers;
    }

    /** @return array<string, mixed> */
    private function metadataRules(bool $withCode): array
    {
        return [
            ...($withCode ? ['code' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('learning_paths')]] : []),
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
        ];
    }

    private function authorizeMutation(User $actor): void
    {
        abort_unless($actor->is_active && ! $actor->trashed() && $actor->role === UserRole::SuperAdmin, 403);
    }
}
