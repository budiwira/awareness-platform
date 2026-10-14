<?php

namespace App\Services;

use App\Models\ArticleContent;
use App\Models\CourseAssignment;
use App\Models\CourseCertificate;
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
        private readonly CourseCaseStudySubmissionService $caseStudyRuntime,
    ) {}

    /** @return array<int, array<string, mixed>> */
    public function assignments(User $learner): array
    {
        $available = $learner->tenant?->currentSubscription() !== null;

        return CourseAssignment::query()
            ->where('learner_id', $learner->id)
            ->where('tenant_id', $learner->tenant_id)
            ->where('status', '<>', 'cancelled')
            ->with('courseVersion:id,title,version_number')
            ->latest('assigned_at')
            ->get()
            ->map(function (CourseAssignment $assignment) use ($available): array {
                $version = $assignment->getRelation('courseVersion');

                $progress = $this->progress($assignment);

                return [
                    'id' => $assignment->id,
                    'status' => $assignment->status->value,
                    'assigned_at' => $assignment->assigned_at?->toIso8601String(),
                    'completed_at' => $assignment->completed_at?->toIso8601String(),
                    'title' => $version instanceof CourseVersion ? $version->title : 'Course tersimpan',
                    'version_number' => $version instanceof CourseVersion ? $version->version_number : null,
                    'runtime_available' => $available && $assignment->status->value !== 'cancelled',
                    'progress' => $progress,
                    'certificate_available' => $assignment->status->value === 'completed' && $assignment->certificate()->exists(),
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
        $navigation = ['previous' => null, 'next' => null];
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
            } elseif ($item->type === 'case_study') {
                $requestedItem['case_study'] = $this->caseStudyRuntime->projection($learner, $assignment, $item->id);
            }
            $ordered = $state['items']->values();
            $index = $ordered->search(fn (array $itemState): bool => $itemState['item']->id === $item->id);
            if ($index !== false) {
                $previous = $ordered->slice(0, $index)->reverse()->first(fn (array $itemState): bool => $itemState['accessible']);
                $next = $ordered->slice($index + 1)->first(fn (array $itemState): bool => $itemState['accessible']);
                $navigation = [
                    'previous' => $previous ? ['item_id' => $previous['item']->id, 'title' => $previous['item']->title] : null,
                    'next' => $next ? ['item_id' => $next['item']->id, 'title' => $next['item']->title] : null,
                ];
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
            'learner_name' => $learner->name,
            'progress' => $this->progress($assignment),
            'modules' => $modules,
            'continue_learning' => $state['continue_item'] ? [
                'item_id' => $state['continue_item']->id,
                'title' => $state['continue_item']->title,
            ] : null,
            'required_complete' => $state['complete'],
            'certificate_available' => $assignment->status->value === 'completed' && $assignment->certificate()->exists(),
            'navigation' => $navigation,
            'requested_item' => $requestedItem,
        ];
    }

    /** @return array<string, mixed> */
    public function certificate(User $learner, CourseAssignment $assignment): array
    {
        abort_unless($assignment->tenant_id === $learner->tenant_id && $assignment->learner_id === $learner->id, 403);
        $certificate = CourseCertificate::query()->where('course_assignment_id', $assignment->id)->firstOrFail();

        return [
            'learner_name' => $certificate->learner_name_snapshot,
            'course_title' => $certificate->course_title_snapshot,
            'course_version' => $certificate->course_version_snapshot,
            'issued_at' => $certificate->issued_at?->toIso8601String(),
            'verification_code' => $certificate->verification_code,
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
            'estimated_duration_seconds' => $state['item']->estimated_duration_seconds,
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

    /** @return array{required_completed: int, required_total: int, percentage: int, optional_completed: int, optional_total: int} */
    private function progress(CourseAssignment $assignment): array
    {
        $items = LearningItem::query()
            ->join('course_modules', 'course_modules.id', '=', 'learning_items.course_module_id')
            ->where('course_modules.course_version_id', $assignment->course_version_id)
            ->get(['learning_items.id', 'learning_items.is_required']);
        $completedIds = $assignment->completions()->pluck('learning_item_id');
        $required = $items->where('is_required', true);
        $optional = $items->where('is_required', false);
        $requiredCompleted = $required->whereIn('id', $completedIds)->count();

        return [
            'required_completed' => $requiredCompleted,
            'required_total' => $required->count(),
            'percentage' => $required->isEmpty() ? 100 : (int) round(($requiredCompleted / $required->count()) * 100),
            'optional_completed' => $optional->whereIn('id', $completedIds)->count(),
            'optional_total' => $optional->count(),
        ];
    }
}
