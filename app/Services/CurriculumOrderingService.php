<?php

namespace App\Services;

use App\Models\CourseModule;
use App\Models\CourseVersion;
use App\Models\LearningItem;
use App\Models\User;
use App\Support\Audit\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class CurriculumOrderingService
{
    /** @param list<int> $orderedModuleIds */
    public function reorderModules(User $actor, CourseVersion $version, array $orderedModuleIds): bool
    {
        Gate::forUser($actor)->authorize('reorder', $version);

        return DB::transaction(function () use ($actor, $version, $orderedModuleIds): bool {
            $lockedVersion = CourseVersion::query()->lockForUpdate()->findOrFail($version->id);
            Gate::forUser($actor)->authorize('reorder', $lockedVersion);

            $modules = CourseModule::query()
                ->where('course_version_id', $lockedVersion->id)
                ->orderBy('position')
                ->lockForUpdate()
                ->get();
            $currentIds = $modules->modelKeys();
            $this->assertCompleteMembership($orderedModuleIds, $currentIds, 'module_ids');

            if ($orderedModuleIds === $currentIds) {
                return false;
            }

            $this->applyCollisionSafePositions(CourseModule::class, $orderedModuleIds, (int) $modules->max('position'));

            Audit::logAs($actor, 'course.modules_reordered', $lockedVersion, [
                'course_id' => $lockedVersion->course_id,
                'course_version_id' => $lockedVersion->id,
                'module_ids' => $orderedModuleIds,
            ]);

            return true;
        });
    }

    /** @param list<int> $orderedItemIds */
    public function reorderLearningItems(User $actor, CourseModule $module, array $orderedItemIds): bool
    {
        return DB::transaction(function () use ($actor, $module, $orderedItemIds): bool {
            $lockedModule = CourseModule::query()->lockForUpdate()->findOrFail($module->id);
            $version = CourseVersion::query()->lockForUpdate()->findOrFail($lockedModule->course_version_id);
            Gate::forUser($actor)->authorize('reorder', $version);

            $items = LearningItem::query()
                ->where('course_module_id', $lockedModule->id)
                ->orderBy('position')
                ->lockForUpdate()
                ->get();
            $currentIds = $items->modelKeys();
            $this->assertCompleteMembership($orderedItemIds, $currentIds, 'learning_item_ids');

            if ($orderedItemIds === $currentIds) {
                return false;
            }

            $this->applyCollisionSafePositions(LearningItem::class, $orderedItemIds, (int) $items->max('position'));

            Audit::logAs($actor, 'course.learning_items_reordered', $lockedModule, [
                'course_id' => $version->course_id,
                'course_version_id' => $version->id,
                'course_module_id' => $lockedModule->id,
                'learning_item_ids' => $orderedItemIds,
            ]);

            return true;
        });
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
