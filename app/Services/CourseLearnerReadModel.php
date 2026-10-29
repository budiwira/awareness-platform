<?php

namespace App\Services;

use App\Enums\CourseAssignmentStatus;
use App\Models\ArticleContent;
use App\Models\AwarenessAudience;
use App\Models\AwarenessProgramAssignmentResolution;
use App\Models\AwarenessTopic;
use App\Models\CourseAssignment;
use App\Models\CourseCertificate;
use App\Models\CourseTargetedRemediation;
use App\Models\CourseVersion;
use App\Models\CourseVideoPlaybackSession;
use App\Models\CourseVideoProgress;
use App\Models\LearningItem;
use App\Models\LearningPathAssignmentCourse;
use App\Models\User;
use App\Models\VideoContent;

class CourseLearnerReadModel
{
    public function __construct(
        private readonly CourseRuntimeAccessService $runtime,
        private readonly CourseSequentialAccessService $sequential,
        private readonly CourseQuizRuntimeService $quizRuntime,
        private readonly CourseCaseStudySubmissionService $caseStudyRuntime,
        private readonly CourseLearningGainProjection $learningGain,
    ) {}

    /** @return array{current_learning: array<int, array<string, mixed>>, completed_history: array<int, array<string, mixed>>} */
    public function assignments(User $learner): array
    {
        $this->authorizeLearner($learner);
        $available = $learner->tenant?->currentSubscription() !== null;
        $assignments = CourseAssignment::query()
            ->where('learner_id', $learner->id)
            ->where('tenant_id', $learner->tenant_id)
            ->whereIn('status', [...CourseAssignmentStatus::openValues(), CourseAssignmentStatus::Completed->value])
            ->whereNotIn('id', CourseTargetedRemediation::query()
                ->select('target_course_assignment_id')
                ->where('tenant_id', $learner->tenant_id)
                ->where('learner_id', $learner->id)
                ->whereIn('status', ['active', 'completed']))
            ->with('courseVersion.awarenessTopics:id,name')
            ->withCount('completions')
            ->orderByRaw("CASE status WHEN 'in_progress' THEN 0 WHEN 'assigned' THEN 1 WHEN 'needs_attention' THEN 2 WHEN 'completed' THEN 3 ELSE 4 END")
            ->orderByDesc('completed_at')
            ->orderByDesc('id')
            ->get();
        $contexts = $this->assignmentContexts($learner, $assignments->pluck('id')->all());
        $assignments = $assignments->map(fn (CourseAssignment $assignment): array => $this->assignmentProjection(
            $assignment,
            $available,
            $contexts[$assignment->id] ?? [],
        ));

        return [
            'current_learning' => $assignments->whereIn('status', CourseAssignmentStatus::openValues())->values()->all(),
            'completed_history' => $assignments->where('status', 'completed')->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function course(User $learner, CourseAssignment $assignment, ?int $requestedItemId = null): array
    {
        $this->runtime->assertReadable($learner, $assignment);
        $assignment->loadMissing([
            'courseVersion:id,course_id,version_number,title,description,learning_objectives,estimated_duration_minutes',
            'courseVersion.awarenessTopics:id,code,name,description,is_active',
            'courseVersion.awarenessAudiences:id,code,name,description,is_active',
        ]);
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
                'awareness_topics' => $assignment->courseVersion->awarenessTopics->map(fn (AwarenessTopic $topic): array => ['code' => $topic->code, 'name' => $topic->name])->all(),
                'awareness_audiences' => $assignment->courseVersion->awarenessAudiences->map(fn (AwarenessAudience $audience): array => ['code' => $audience->code, 'name' => $audience->name])->all(),
            ],
            'learner_name' => $learner->name,
            'progress' => $this->progress($assignment),
            'awareness_assessment' => $this->learningGain->forAssignment($assignment),
            'modules' => $modules,
            'continue_learning' => $state['continue_item'] ? [
                'item_id' => $state['continue_item']->id,
                'title' => $state['continue_item']->title,
            ] : null,
            'required_complete' => $state['complete'],
            'certificate_available' => $assignment->status->value === 'completed' && $assignment->certificate()->exists(),
            'recovery' => $this->recoveryProjection($assignment, $state),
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

    /** @return array<string, mixed> */
    private function assignmentProjection(CourseAssignment $assignment, bool $available, array $contexts): array
    {
        $version = $assignment->getRelation('courseVersion');

        return [
            'id' => $assignment->id,
            'status' => $assignment->status->value,
            'assigned_at' => $assignment->assigned_at?->toIso8601String(),
            'completed_at' => $assignment->completed_at?->toIso8601String(),
            'title' => $version instanceof CourseVersion ? $version->title : 'Course tersimpan',
            'version_number' => $version instanceof CourseVersion ? $version->version_number : null,
            'topic' => $version instanceof CourseVersion ? $version->awarenessTopics->first()?->name : null,
            'contexts' => $contexts,
            'artwork_variant' => abs(crc32((string) $assignment->course_id)) % 6,
            'runtime_available' => $available,
            'progress' => $this->progress($assignment),
            'saved_progress' => $available ? null : ['completed_items' => $assignment->completions_count],
            'certificate_available' => $assignment->status->value === 'completed' && $assignment->certificate()->exists(),
        ];
    }

    /**
     * @param  array{continue_item: LearningItem|null}  $state
     * @return array<string, mixed>|null
     */
    private function recoveryProjection(CourseAssignment $assignment, array $state): ?array
    {
        $targetRemediation = CourseTargetedRemediation::query()
            ->where('tenant_id', $assignment->tenant_id)
            ->where('learner_id', $assignment->learner_id)
            ->where('target_course_assignment_id', $assignment->id)
            ->whereIn('status', ['active', 'completed'])
            ->latest('assigned_at')
            ->first();

        if ($targetRemediation !== null) {
            $completed = $targetRemediation->status->value === 'completed'
                || $assignment->status === CourseAssignmentStatus::Completed;

            return [
                'kind' => 'additional_learning',
                'state' => $completed ? 'completed' : 'active',
                'title' => $completed ? 'Additional Learning selesai' : 'Additional Learning',
                'message' => $completed
                    ? 'Pembelajaran tambahan ini telah selesai dan bukti penyelesaiannya tetap tersimpan.'
                    : 'Pembelajaran tambahan ini ditugaskan untuk membantu Anda melanjutkan pelatihan.',
                'action_label' => null,
                'action_url' => null,
            ];
        }

        if ($assignment->status === CourseAssignmentStatus::NeedsAttention) {
            $linked = CourseTargetedRemediation::query()
                ->where('tenant_id', $assignment->tenant_id)
                ->where('learner_id', $assignment->learner_id)
                ->where('source_course_assignment_id', $assignment->id)
                ->whereIn('status', ['active', 'completed'])
                ->with(['targetAssignment:id,status', 'targetCourseVersion:id,title'])
                ->latest('assigned_at')
                ->first();
            $continueItem = $state['continue_item'];

            if ($linked !== null) {
                $completed = $linked->status->value === 'completed'
                    || $linked->targetAssignment->status === CourseAssignmentStatus::Completed;
                $targetOpen = in_array($linked->targetAssignment->status->value, CourseAssignmentStatus::openValues(), true);

                return [
                    'kind' => 'needs_attention',
                    'state' => $completed ? 'additional_learning_completed' : ($targetOpen ? 'additional_learning' : 'waiting'),
                    'title' => $completed ? 'Additional Learning selesai' : 'Tindakan diperlukan',
                    'message' => $completed
                        ? 'Pembelajaran tambahan telah selesai. Assessment sumber masih memerlukan tindakan yang diizinkan server.'
                        : ($targetOpen
                            ? 'Selesaikan Additional Learning yang ditugaskan sebelum kembali ke Course ini.'
                            : 'Progres Anda tetap tersimpan. Tindakan berikutnya belum tersedia.'),
                    'context' => $linked->targetCourseVersion->title,
                    'action_label' => $completed && $continueItem !== null
                        ? 'Lihat status assessment'
                        : ($targetOpen ? ($linked->targetAssignment->status === CourseAssignmentStatus::Assigned ? 'Mulai Additional Learning' : 'Lanjutkan Additional Learning') : null),
                    'action_url' => $completed && $continueItem !== null
                        ? route('user.courses.items.show', [$assignment, $continueItem->id])
                        : ($targetOpen ? route('user.courses.continue', $linked->targetAssignment) : null),
                ];
            }

            return [
                'kind' => 'needs_attention',
                'state' => 'waiting',
                'title' => 'Tindakan diperlukan',
                'message' => 'Assessment wajib memerlukan perhatian sebelum Course dapat dilanjutkan. Progres Anda tetap tersimpan.',
                'context' => null,
                'action_label' => $continueItem === null ? null : 'Lihat status assessment',
                'action_url' => $continueItem === null ? null : route('user.courses.items.show', [$assignment, $continueItem->id]),
            ];
        }

        $continueItem = $state['continue_item'];
        if ($continueItem?->type === 'quiz'
            && $assignment->quizAttemptGrants()->where('learning_item_id', $continueItem->id)->exists()) {
            $quiz = $this->quizRuntime->state($assignment->learner, $assignment, $continueItem->id);
            if ($quiz['status'] !== 'passed' && $quiz['attempts_remaining'] > 0) {
                return [
                    'kind' => 'attempt_restored',
                    'state' => 'available',
                    'title' => 'Assessment tersedia kembali',
                    'message' => 'Anda dapat melanjutkan assessment ini. Progres Course sebelumnya tetap tersimpan.',
                    'context' => null,
                    'action_label' => 'Lanjutkan assessment',
                    'action_url' => route('user.courses.items.show', [$assignment, $continueItem->id]),
                ];
            }
        }

        return null;
    }

    /**
     * @param  list<int>  $assignmentIds
     * @return array<int, list<array{type: string, label: string}>>
     */
    private function assignmentContexts(User $learner, array $assignmentIds): array
    {
        if ($assignmentIds === []) {
            return [];
        }

        $contexts = [];
        AwarenessProgramAssignmentResolution::query()
            ->where('tenant_id', $learner->tenant_id)
            ->where('learner_id', $learner->id)
            ->whereIn('course_assignment_id', $assignmentIds)
            ->with('participant.program:id,name')
            ->get()
            ->each(function (AwarenessProgramAssignmentResolution $resolution) use (&$contexts): void {
                if ($resolution->course_assignment_id !== null && $resolution->participant?->program !== null) {
                    $contexts[$resolution->course_assignment_id][] = [
                        'type' => 'Program',
                        'label' => $resolution->participant->program->name,
                    ];
                }
            });

        LearningPathAssignmentCourse::query()
            ->where('tenant_id', $learner->tenant_id)
            ->where('learner_id', $learner->id)
            ->whereIn('course_assignment_id', $assignmentIds)
            ->with('pathAssignment:id,path_name_snapshot')
            ->get()
            ->each(function (LearningPathAssignmentCourse $pathCourse) use (&$contexts): void {
                if ($pathCourse->course_assignment_id !== null && $pathCourse->pathAssignment !== null) {
                    $contexts[$pathCourse->course_assignment_id][] = [
                        'type' => 'Learning Path',
                        'label' => $pathCourse->pathAssignment->path_name_snapshot,
                    ];
                }
            });

        return collect($contexts)->map(fn (array $items): array => collect($items)
            ->unique(fn (array $context): string => $context['type'].'|'.$context['label'])
            ->values()
            ->all())->all();
    }

    private function authorizeLearner(User $learner): void
    {
        abort_unless(
            $learner->is_active
            && ! $learner->trashed()
            && $learner->isUser()
            && $learner->tenant_id !== null,
            403,
        );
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
        $resumePositionSeconds = $this->videoResumePositionSeconds($assignment, $item, $durationMs, $progress);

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
            'resume_position_seconds' => $resumePositionSeconds,
            'telemetry_enabled' => $video->source_type === 'private'
                && ($progress === null || $progress->completed_at === null)
                && in_array($assignment->status->value, ['assigned', 'in_progress', 'needs_attention'], true),
        ];
    }

    private function videoResumePositionSeconds(
        CourseAssignment $assignment,
        LearningItem $item,
        int $durationMs,
        ?CourseVideoProgress $progress,
    ): float {
        if ($progress?->completed_at !== null
            || ! in_array($assignment->status->value, CourseAssignmentStatus::openValues(), true)) {
            return 0.0;
        }

        $positionMs = CourseVideoPlaybackSession::query()
            ->where('course_assignment_id', $assignment->id)
            ->where('learning_item_id', $item->id)
            ->whereNotNull('last_server_received_at')
            ->whereNotNull('last_position_ms')
            ->orderByDesc('last_server_received_at')
            ->orderByDesc('id')
            ->value('last_position_ms');

        if ($positionMs === null) {
            return 0.0;
        }

        $nearStartMs = (int) config('course_video.resume_near_start_seconds') * 1000;
        $nearEndMs = (int) config('course_video.resume_near_end_seconds') * 1000;
        if ($positionMs <= $nearStartMs || $positionMs >= max(0, $durationMs - $nearEndMs)) {
            return 0.0;
        }

        $rewindMs = (int) config('course_video.resume_rewind_seconds') * 1000;

        return round(max(0, $positionMs - $rewindMs) / 1000, 3);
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
