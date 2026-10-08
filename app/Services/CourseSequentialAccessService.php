<?php

namespace App\Services;

use App\Models\CourseAssignment;
use App\Models\CourseModule;
use App\Models\LearningItem;
use Illuminate\Support\Collection;

class CourseSequentialAccessService
{
    /**
     * @return array{items: Collection<int, array{item: LearningItem, completed: bool, accessible: bool, locked: bool, current: bool}>, continue_item: LearningItem|null, complete: bool}
     */
    public function state(CourseAssignment $assignment): array
    {
        $items = CourseModule::query()
            ->where('course_version_id', $assignment->course_version_id)
            ->orderBy('position')
            ->with(['learningItems' => fn ($query) => $query->orderBy('position')])
            ->get()
            ->flatMap(fn (CourseModule $module) => $module->learningItems)
            ->values();
        $completedIds = $assignment->completions()->pluck('learning_item_id')->map(fn ($id): int => (int) $id)->all();
        $firstIncompleteRequired = $items->first(
            fn (LearningItem $item): bool => $item->is_required && ! in_array($item->id, $completedIds, true)
        );
        $precedingRequired = [];

        $states = $items->map(function (LearningItem $item) use (&$precedingRequired, $completedIds, $firstIncompleteRequired): array {
            $completed = in_array($item->id, $completedIds, true);
            $allPrecedingRequiredComplete = collect($precedingRequired)->every(
                fn (int $id): bool => in_array($id, $completedIds, true)
            );
            $accessible = $completed
                || ($item->is_required ? $firstIncompleteRequired?->id === $item->id : $allPrecedingRequiredComplete);
            $state = [
                'item' => $item,
                'completed' => $completed,
                'accessible' => $accessible,
                'locked' => ! $accessible,
                'current' => $firstIncompleteRequired?->id === $item->id,
            ];

            if ($item->is_required) {
                $precedingRequired[] = $item->id;
            }

            return $state;
        });

        return [
            'items' => $states,
            'continue_item' => $firstIncompleteRequired,
            'complete' => $firstIncompleteRequired === null,
        ];
    }

    /** @return array{item: LearningItem, completed: bool, accessible: bool, locked: bool, current: bool}|null */
    public function itemState(CourseAssignment $assignment, int $itemId): ?array
    {
        return $this->state($assignment)['items']->first(
            fn (array $state): bool => $state['item']->id === $itemId
        );
    }
}
