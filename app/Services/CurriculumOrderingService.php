<?php

namespace App\Services;

use App\Models\Course;
use App\Models\CourseModule;
use App\Models\CourseVersion;
use App\Models\LearningItem;
use App\Models\User;
use App\Support\Audit\Audit;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class CurriculumOrderingService
{
    /** @param list<int> $orderedModuleIds */
    public function reorderModulesForCourse(User $actor, Course $course, array $orderedModuleIds): bool
    {
        Gate::forUser($actor)->authorize('update', $course);

        return DB::transaction(function () use ($actor, $course, $orderedModuleIds): bool {
            app(CourseLifecycleLock::class)->lock((int) $course->id);

            $lockedCourse = Course::query()->lockForUpdate()->findOrFail($course->id);
            $this->assertCourseIsNotRetired($lockedCourse);
            $lockedVersion = $this->lockedCurrentDraft($actor, $lockedCourse);

            return $this->reorderLockedModules($actor, $lockedVersion, $orderedModuleIds);
        });
    }

    /** @param list<int> $orderedModuleIds */
    public function reorderModules(User $actor, CourseVersion $version, array $orderedModuleIds): bool
    {
        Gate::forUser($actor)->authorize('reorder', $version);

        return DB::transaction(function () use ($actor, $version, $orderedModuleIds): bool {
            $courseId = CourseVersion::query()->whereKey($version->id)->value('course_id');
            if ($courseId === null) {
                throw new ModelNotFoundException;
            }

            app(CourseLifecycleLock::class)->lock((int) $courseId);

            $course = Course::query()->lockForUpdate()->findOrFail($courseId);
            $this->assertCourseIsNotRetired($course);

            $lockedVersion = CourseVersion::query()->lockForUpdate()->findOrFail($version->id);
            $this->assertActiveDraft($course, $lockedVersion);
            Gate::forUser($actor)->authorize('reorder', $lockedVersion);

            return $this->reorderLockedModules($actor, $lockedVersion, $orderedModuleIds);
        });
    }

    /** @param list<int> $orderedItemIds */
    public function reorderLearningItemsForCourse(
        User $actor,
        Course $course,
        int $moduleId,
        array $orderedItemIds,
    ): bool {
        Gate::forUser($actor)->authorize('update', $course);

        return DB::transaction(function () use ($actor, $course, $moduleId, $orderedItemIds): bool {
            app(CourseLifecycleLock::class)->lock((int) $course->id);

            $lockedCourse = Course::query()->lockForUpdate()->findOrFail($course->id);
            $this->assertCourseIsNotRetired($lockedCourse);
            $lockedVersion = $this->lockedCurrentDraft($actor, $lockedCourse);
            $lockedModule = CourseModule::query()
                ->whereKey($moduleId)
                ->where('course_version_id', $lockedVersion->id)
                ->lockForUpdate()
                ->firstOrFail();

            return $this->reorderLockedLearningItems($actor, $lockedVersion, $lockedModule, $orderedItemIds);
        });
    }

    /** @param list<int> $orderedItemIds */
    public function reorderLearningItems(User $actor, CourseModule $module, array $orderedItemIds): bool
    {
        return DB::transaction(function () use ($actor, $module, $orderedItemIds): bool {
            $parent = DB::table('course_modules')
                ->join('course_versions', 'course_versions.id', '=', 'course_modules.course_version_id')
                ->where('course_modules.id', $module->id)
                ->select('course_versions.course_id', 'course_versions.id as course_version_id')
                ->first();

            if ($parent === null) {
                throw new ModelNotFoundException;
            }

            app(CourseLifecycleLock::class)->lock((int) $parent->course_id);

            $course = Course::query()->lockForUpdate()->findOrFail($parent->course_id);
            $this->assertCourseIsNotRetired($course);

            $lockedVersion = CourseVersion::query()
                ->whereKey($parent->course_version_id)
                ->where('course_id', $course->id)
                ->lockForUpdate()
                ->firstOrFail();
            $this->assertActiveDraft($course, $lockedVersion);

            $lockedModule = CourseModule::query()->lockForUpdate()->findOrFail($module->id);
            if ($lockedModule->course_version_id !== $lockedVersion->id) {
                throw new ModelNotFoundException;
            }
            Gate::forUser($actor)->authorize('reorder', $lockedVersion);

            return $this->reorderLockedLearningItems($actor, $lockedVersion, $lockedModule, $orderedItemIds);
        });
    }

    private function lockedCurrentDraft(User $actor, Course $course): CourseVersion
    {
        $version = $course->current_draft_version_id === null
            ? null
            : CourseVersion::query()
                ->whereKey($course->current_draft_version_id)
                ->where('course_id', $course->id)
                ->where('state', 'draft')
                ->lockForUpdate()
                ->first();

        if ($version === null) {
            throw ValidationException::withMessages([
                'version_id' => 'Versi Course bukan draf aktif saat ini.',
            ]);
        }

        Gate::forUser($actor)->authorize('reorder', $version);

        return $version;
    }

    /** @param list<int> $orderedModuleIds */
    private function reorderLockedModules(User $actor, CourseVersion $version, array $orderedModuleIds): bool
    {
        $modules = CourseModule::query()
            ->where('course_version_id', $version->id)
            ->orderBy('position')
            ->lockForUpdate()
            ->get();
        $currentIds = $modules->modelKeys();
        $this->assertCompleteMembership($orderedModuleIds, $currentIds, 'module_ids');

        if ($orderedModuleIds === $currentIds) {
            return false;
        }

        $this->applyCollisionSafePositions(CourseModule::class, $orderedModuleIds, (int) $modules->max('position'));

        Audit::logAs($actor, 'course.modules_reordered', $version, [
            'course_id' => $version->course_id,
            'course_version_id' => $version->id,
            'module_ids' => $orderedModuleIds,
        ]);

        return true;
    }

    /** @param list<int> $orderedItemIds */
    private function reorderLockedLearningItems(
        User $actor,
        CourseVersion $version,
        CourseModule $module,
        array $orderedItemIds,
    ): bool {
        $items = LearningItem::query()
            ->where('course_module_id', $module->id)
            ->orderBy('position')
            ->lockForUpdate()
            ->get();
        $currentIds = $items->modelKeys();
        $this->assertCompleteMembership($orderedItemIds, $currentIds, 'learning_item_ids');

        if ($orderedItemIds === $currentIds) {
            return false;
        }

        $this->applyCollisionSafePositions(LearningItem::class, $orderedItemIds, (int) $items->max('position'));

        Audit::logAs($actor, 'course.learning_items_reordered', $module, [
            'course_id' => $version->course_id,
            'course_version_id' => $version->id,
            'course_module_id' => $module->id,
            'learning_item_ids' => $orderedItemIds,
        ]);

        return true;
    }

    private function assertCourseIsNotRetired(Course $course): void
    {
        if ($course->retired_at !== null) {
            throw ValidationException::withMessages([
                'course_id' => 'Course telah ditutup dan tidak dapat diubah kembali.',
            ]);
        }
    }

    private function assertActiveDraft(Course $course, CourseVersion $version): void
    {
        if ($version->course_id !== $course->id
            || $version->state !== 'draft'
            || $course->current_draft_version_id !== $version->id) {
            throw ValidationException::withMessages([
                'version_id' => 'Versi Course bukan draf aktif saat ini.',
            ]);
        }
    }

    /**
     * @param  list<int>  $supplied
     * @param  list<int>  $expected
     */
    private function assertCompleteMembership(array $supplied, array $expected, string $field): void
    {
        $allIntegers = array_reduce($supplied, fn (bool $valid, mixed $id): bool => $valid && is_int($id) && $id > 0, true);
        $unique = array_values(array_unique($supplied, SORT_REGULAR));
        $sortedSupplied = $supplied;
        $sortedExpected = $expected;
        sort($sortedSupplied);
        sort($sortedExpected);

        if (! $allIntegers || count($unique) !== count($supplied) || $sortedSupplied !== $sortedExpected) {
            throw ValidationException::withMessages([
                $field => 'Daftar urutan harus memuat tepat semua ID saudara satu kali.',
            ]);
        }
    }

    /** @param list<int> $orderedIds */
    private function applyCollisionSafePositions(string $modelClass, array $orderedIds, int $maximumPosition): void
    {
        $temporaryStart = $maximumPosition + count($orderedIds) + 1;

        foreach ($orderedIds as $index => $id) {
            $modelClass::query()->whereKey($id)->update(['position' => $temporaryStart + $index]);
        }

        foreach ($orderedIds as $index => $id) {
            $modelClass::query()->whereKey($id)->update(['position' => $index + 1]);
        }
    }
}
