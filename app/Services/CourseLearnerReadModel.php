<?php

namespace App\Services;

use App\Models\ArticleContent;
use App\Models\CourseAssignment;
use App\Models\CourseVersion;
use App\Models\CourseVideoProgress;
use App\Models\LearningItem;
use App\Models\User;
use App\Models\VideoContent;

class CourseLearnerReadModel
{
    public function __construct(
        private readonly CourseRuntimeAccessService $runtime,
        private readonly CourseSequentialAccessService $sequential,
        private readonly CourseQuizRuntimeService $quizRuntime,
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
        $modules = $assignment->courseVersion->modules()->get()->map(function ($module) use ($itemsByModule, $assignment): array {
            return [
                'id' => $module->id,
                'title' => $module->title,
                'description' => $module->description,
                'position' => $module->position,
                'items' => $itemsByModule->get($module->id, collect())->map(fn (array $itemState): array => $this->itemProjection($assignment, $itemState))->values()->all(),
            ];
        })->all();

        $requestedItem = null;
        if ($requestedState !== null) {
            /** @var LearningItem $item */
            $item = $requestedState['item'];
            $requestedItem = $this->itemProjection($assignment, $requestedState);
            if ($item->type === 'article') {
                $requestedItem['content_html'] = ArticleContent::query()->where('learning_item_id', $item->id)->value('content_html');
            } elseif ($item->type === 'video') {
                $requestedItem['video'] = $this->videoProjection($assignment, $item);
            } elseif ($item->type === 'quiz') {
                $requestedItem['quiz'] = $this->quizRuntime->state($learner, $assignment, $item->id);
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
    private function itemProjection(CourseAssignment $assignment, array $state): array
    {
        $projection = [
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
        if ($state['item']->type === 'quiz') {
            $projection['quiz_state'] = match (true) {
                $state['locked'] => 'locked',
                $state['completed'] => 'passed',
                default => $this->quizRuntime->state($assignment->learner, $assignment, $state['item']->id)['status'],
            };
        }

        return $projection;
    }

    /** @return array<string, mixed> */
    private function videoProjection(CourseAssignment $assignment, LearningItem $item): array
    {
        $video = VideoContent::query()
            ->with(['captionTracks' => fn ($query) => $query->orderByDesc('is_default')->orderBy('language_code')])
            ->whereKey($item->id)
            ->firstOrFail();
        $progress = CourseVideoProgress::query()
            ->where('course_assignment_id', $assignment->id)
            ->where('learning_item_id', $item->id)
            ->first();
        $durationMs = $video->duration_seconds * 1000;
        $covered = $progress === null ? 0 : $progress->covered_duration_ms;

        return [
            'source_type' => $video->source_type,
            'duration_seconds' => $video->duration_seconds,
            'media_url' => $video->source_type === 'private' && $video->media_asset_id !== null
                ? route('course-media.show', $video->media_asset_id)
                : null,
            'poster_url' => $video->poster_media_asset_id !== null
                ? route('course-media.show', $video->poster_media_asset_id)
                : null,
            'external_video_id' => $video->source_type === 'private' ? null : $video->external_video_id,
            'captions' => $video->captionTracks->map(fn ($caption): array => [
                'language_code' => $caption->language_code,
                'label' => $caption->label,
                'is_default' => $caption->is_default,
                'url' => $caption->source_type === 'uploaded' && $caption->media_asset_id !== null
                    ? route('course-media.show', $caption->media_asset_id)
                    : null,
                'provider_track_id' => $caption->source_type === 'provider' ? $caption->provider_track_id : null,
            ])->all(),
            'progress' => [
                'covered_duration_ms' => $covered,
                'coverage_percent' => $durationMs > 0 ? round(($covered / $durationMs) * 100, 2) : 0.0,
                'completed' => $progress?->completed_at !== null,
            ],
            'telemetry_enabled' => $video->source_type === 'private'
                && ($progress === null || $progress->completed_at === null)
                && in_array($assignment->status->value, ['assigned', 'in_progress', 'needs_attention'], true),
        ];
    }
}
