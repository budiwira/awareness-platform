<?php

namespace App\Services;

use App\Models\ArticleContent;
use App\Models\CourseAssignment;
use App\Models\CourseVersion;
use App\Models\LearningItem;
use App\Models\User;

class CourseLearnerReadModel
{
    public function __construct(
        private readonly CourseRuntimeAccessService $runtime,
        private readonly CourseSequentialAccessService $sequential,
    ) {}

    /** @return array<int, array<string, mixed>> */
    public function assignments(User $learner): array
    {
        $available = $learner->tenant?->currentSubscription() !== null;

        return CourseAssignment::query()
            ->where('learner_id', $learner->id)
            ->where('tenant_id', $learner->tenant_id)
            ->with('courseVersion:id,title,version_number')
            ->latest('assigned_at')
            ->get()
            ->map(function (CourseAssignment $assignment) use ($available): array {
                $version = $assignment->getRelation('courseVersion');

                return [
                    'id' => $assignment->id,
                    'status' => $assignment->status->value,
                    'assigned_at' => $assignment->assigned_at?->toIso8601String(),
                    'completed_at' => $assignment->completed_at?->toIso8601String(),
                    'title' => $version instanceof CourseVersion ? $version->title : 'Course tersimpan',
                    'version_number' => $version instanceof CourseVersion ? $version->version_number : null,
                    'runtime_available' => $available && $assignment->status->value !== 'cancelled',
                ];
            })->all();
    }

    /** @return array<string, mixed> */
    public function course(User $learner, CourseAssignment $assignment, ?int $requestedItemId = null): array
    {
        $this->runtime->assertReadable($learner, $assignment);
        $assignment->loadMissing('courseVersion:id,course_id,version_number,title,description,learning_objectives,estimated_duration_minutes');
        $state = $this->sequential->state($assignment);
        $requestedState = $requestedItemId === null ? null : $state['items']->first(
            fn (array $itemState): bool => $itemState['item']->id === $requestedItemId
        );

        if ($requestedItemId !== null) {
            abort_if($requestedState === null, 404);
            abort_unless($requestedState['accessible'], 403, 'Item Course masih terkunci.');
        }

        $itemsByModule = $state['items']->groupBy(fn (array $itemState): int => $itemState['item']->course_module_id);
        $modules = $assignment->courseVersion->modules()->get()->map(function ($module) use ($itemsByModule): array {
            return [
                'id' => $module->id,
                'title' => $module->title,
                'description' => $module->description,
                'position' => $module->position,
                'items' => $itemsByModule->get($module->id, collect())->map(fn (array $itemState): array => $this->itemProjection($itemState))->values()->all(),
            ];
        })->all();

        $requestedItem = null;
        if ($requestedState !== null) {
            /** @var LearningItem $item */
            $item = $requestedState['item'];
            $requestedItem = $this->itemProjection($requestedState);
            if ($item->type === 'article') {
                $requestedItem['content_html'] = ArticleContent::query()->where('learning_item_id', $item->id)->value('content_html');
            }
        }

        return [
            'assignment' => [
                'id' => $assignment->id,
                'status' => $assignment->status->value,
                'assigned_at' => $assignment->assigned_at?->toIso8601String(),
                'started_at' => $assignment->started_at?->toIso8601String(),
                'completed_at' => $assignment->completed_at?->toIso8601String(),
            ],
            'course' => [
                'title' => $assignment->courseVersion->title,
                'description' => $assignment->courseVersion->description,
                'learning_objectives' => $assignment->courseVersion->learning_objectives,
                'estimated_duration_minutes' => $assignment->courseVersion->estimated_duration_minutes,
                'version_number' => $assignment->courseVersion->version_number,
            ],
            'modules' => $modules,
            'continue_learning' => $state['continue_item'] ? [
                'item_id' => $state['continue_item']->id,
                'title' => $state['continue_item']->title,
            ] : null,
            'required_complete' => $state['complete'],
            'requested_item' => $requestedItem,
        ];
    }

    /** @param array{item: LearningItem, completed: bool, accessible: bool, locked: bool, current: bool} $state */
    private function itemProjection(array $state): array
    {
        return [
            'id' => $state['item']->id,
            'type' => $state['item']->type,
            'title' => $state['item']->title,
            'position' => $state['item']->position,
            'required' => $state['item']->is_required,
            'completed' => $state['completed'],
            'accessible' => $state['accessible'],
            'locked' => $state['locked'],
            'current' => $state['current'],
        ];
    }
}
