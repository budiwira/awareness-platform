<?php

namespace App\Services;

use App\Models\AwarenessAudience;
use App\Models\AwarenessTopic;
use App\Models\Course;
use App\Models\CourseModule;
use App\Models\CourseVersion;
use App\Models\MediaAsset;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

class CourseAuthoringReadModel
{
    /** @return array{courses: list<array<string, mixed>>, meta: array<string, int>} */
    public function index(User $actor, ?string $search, ?string $status, int $page = 1): array
    {
        Gate::forUser($actor)->authorize('viewAny', Course::class);

        $query = Course::query()
            ->select('courses.*')
            ->selectRaw('(SELECT count(*) FROM course_modules AS cm WHERE cm.course_version_id = COALESCE(courses.current_draft_version_id, courses.current_published_version_id)) AS module_count')
            ->selectRaw('(SELECT count(*) FROM learning_items AS li JOIN course_modules AS cm ON cm.id = li.course_module_id WHERE cm.course_version_id = COALESCE(courses.current_draft_version_id, courses.current_published_version_id)) AS learning_item_count')
            ->with([
                'currentDraftVersion:id,course_id,version_number,state,title,updated_at',
                'currentPublishedVersion:id,course_id,version_number,state,title,published_at,updated_at',
            ]);

        if ($search !== null && trim($search) !== '') {
            $term = trim($search);
            $query->where(function (Builder $builder) use ($term): void {
                $builder->where('code', 'ilike', '%'.$term.'%')
                    ->orWhereHas('currentDraftVersion', fn (Builder $version) => $version->where('title', 'ilike', '%'.$term.'%'))
                    ->orWhereHas('currentPublishedVersion', fn (Builder $version) => $version->where('title', 'ilike', '%'.$term.'%'));
            });
        }

        match ($status) {
            'draft' => $query->whereNotNull('current_draft_version_id'),
            'published' => $query->whereNotNull('current_published_version_id'),
            'retired' => $query->whereNotNull('retired_at'),
            default => null,
        };

        /** @var LengthAwarePaginator<int, Course> $paginator */
        $paginator = $query->orderByDesc('updated_at')->paginate(20, ['*'], 'page', $page);

        return [
            'courses' => collect($paginator->items())->map(fn (Course $course): array => $this->courseSummary($course))->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function overview(User $actor, Course $course): array
    {
        Gate::forUser($actor)->authorize('view', $course);

        $course->load([
            'currentDraftVersion:id,course_id,version_number,based_on_version_id,state,title,description,learning_objectives,estimated_duration_minutes,created_at,updated_at',
            'currentPublishedVersion:id,course_id,version_number,state,title,description,learning_objectives,estimated_duration_minutes,published_at,updated_at',
            'currentDraftVersion.awarenessTopics:id,code,name,description,is_active',
            'currentDraftVersion.awarenessAudiences:id,code,name,description,is_active',
            'currentPublishedVersion.awarenessTopics:id,code,name,description,is_active',
            'currentPublishedVersion.awarenessAudiences:id,code,name,description,is_active',
        ]);

        return [
            'id' => $course->id,
            'code' => $course->code,
            'retired_at' => $course->retired_at?->toIso8601String(),
            'draft' => $this->versionOverview($course->currentDraftVersion),
            'published' => $this->versionOverview($course->currentPublishedVersion),
        ];
    }

    /** @return array<string, mixed> */
    public function publishedSummary(User $actor, Course $course, CourseVersion $version): array
    {
        Gate::forUser($actor)->authorize('view', $course);

        return [
            'course_id' => $course->id,
            'code' => $course->code,
            'version' => $this->versionOverview($version),
        ];
    }

    /** @return array<string, mixed> */
    public function curriculum(User $actor, Course $course, CourseVersion $version): array
    {
        Gate::forUser($actor)->authorize('view', $course);
        Gate::forUser($actor)->authorize('view', $version);

        $version->load([
            'modules:id,course_version_id,title,description,position',
            'modules.learningItems:id,course_module_id,type,title,position,is_required,estimated_duration_seconds',
            'modules.learningItems.articleContent:learning_item_id,content_html',
            'modules.learningItems.videoContent:learning_item_id,source_type,media_asset_id,external_video_id,duration_seconds,poster_media_asset_id',
            'modules.learningItems.videoContent.mediaAsset:id,course_version_id,kind,mime_type,byte_size,original_filename',
            'modules.learningItems.videoContent.posterMediaAsset:id,course_version_id,kind,mime_type,byte_size,original_filename',
            'modules.learningItems.videoContent.captionTracks:id,video_learning_item_id,language_code,label,source_type,media_asset_id,provider_track_id,is_default',
            'modules.learningItems.videoContent.captionTracks.mediaAsset:id,course_version_id,kind,mime_type,byte_size,original_filename',
            'modules.learningItems.quizPlacement:learning_item_id,quiz_id,purpose,base_attempt_limit,learner_instructions',
            'modules.learningItems.quizPlacement.quiz:id,course_version_id,title,passing_score,duration_minutes,is_active',
            'modules.learningItems.quizPlacement.quiz.questions:id,quiz_id,position,question,options,correct_index,explanation',
            'modules.learningItems.caseStudyContent:learning_item_id,instructions',
            'modules.learningItems.caseStudyContent.scenes:id,learning_item_id,position,situation',
            'modules.learningItems.caseStudyContent.scenes.options:id,scene_id,position,option_text,quality,feedback',
        ]);

        return [
            'course' => ['id' => $course->id, 'code' => $course->code],
            'version' => [
                'id' => $version->id,
                'version_number' => $version->version_number,
                'state' => $version->state,
                'title' => $version->title,
            ],
            'modules' => $version->modules->map(fn (CourseModule $module): array => [
                'id' => $module->id,
                'title' => $module->title,
                'description' => $module->description,
                'position' => $module->position,
                'items' => $module->learningItems->map(fn ($item): array => [
                    'id' => $item->id,
                    'type' => $item->type,
                    'title' => $item->title,
                    'position' => $item->position,
                    'is_required' => $item->is_required,
                    'estimated_duration_seconds' => $item->estimated_duration_seconds,
                    'article' => $item->articleContent === null ? null : [
                        'content_html' => $item->articleContent->content_html,
                    ],
                    'video' => $item->videoContent === null ? null : [
                        'source_type' => $item->videoContent->source_type,
                        'media_asset_id' => $item->videoContent->media_asset_id,
                        'external_video_id' => $item->videoContent->external_video_id,
                        'duration_seconds' => $item->videoContent->duration_seconds,
                        'poster_media_asset_id' => $item->videoContent->poster_media_asset_id,
                        'media' => $this->mediaProjection($item->videoContent->mediaAsset),
                        'poster' => $this->mediaProjection($item->videoContent->posterMediaAsset),
                        'captions' => $item->videoContent->captionTracks->map(fn ($caption): array => [
                            'id' => $caption->id,
                            'language_code' => $caption->language_code,
                            'label' => $caption->label,
                            'source_type' => $caption->source_type,
                            'provider_track_id' => $caption->provider_track_id,
                            'is_default' => $caption->is_default,
                            'media' => $caption->mediaAsset === null ? null : [
                                'id' => $caption->mediaAsset->id,
                                'kind' => $caption->mediaAsset->kind,
                                'original_filename' => $caption->mediaAsset->original_filename,
                                'mime_type' => $caption->mediaAsset->mime_type,
                                'byte_size' => $caption->mediaAsset->byte_size,
                                'url' => route('course-media.show', $caption->mediaAsset, false),
                            ],
                        ])->all(),
                    ],
                    'quiz' => $item->quizPlacement === null ? null : [
                        'id' => $item->quizPlacement->quiz->id,
                        'title' => $item->quizPlacement->quiz->title,
                        'purpose' => $item->quizPlacement->purpose,
                        'base_attempt_limit' => $item->quizPlacement->base_attempt_limit,
                        'learner_instructions' => $item->quizPlacement->learner_instructions,
                        'passing_score' => $item->quizPlacement->quiz->passing_score,
                        'duration_minutes' => $item->quizPlacement->quiz->duration_minutes,
                        'questions' => $item->quizPlacement->quiz->questions->map(fn ($question): array => [
                            'id' => $question->id,
                            'position' => $question->position,
                            'question' => $question->question,
                            'options' => $question->options,
                            'correct_index' => $question->correct_index,
                            'explanation' => $question->explanation,
                        ])->all(),
                    ],
                    'case_study' => $item->caseStudyContent === null ? null : [
                        'instructions' => $item->caseStudyContent->instructions,
                        'scenes' => $item->caseStudyContent->scenes->map(fn ($scene): array => [
                            'id' => $scene->id,
                            'position' => $scene->position,
                            'situation' => $scene->situation,
                            'options' => $scene->options->map(fn ($option): array => [
                                'id' => $option->id,
                                'position' => $option->position,
                                'option_text' => $option->option_text,
                                'quality' => $option->quality,
                                'feedback' => $option->feedback,
                            ])->all(),
                        ])->all(),
                    ],
                ])->all(),
            ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function courseSummary(Course $course): array
    {
        $display = $course->currentDraftVersion ?? $course->currentPublishedVersion;

        return [
            'id' => $course->id,
            'code' => $course->code,
            'title' => $display?->title,
            'state' => $course->currentDraftVersion !== null ? 'draft' : ($course->currentPublishedVersion !== null ? 'published' : 'empty'),
            'version_number' => $display?->version_number,
            'draft' => $course->currentDraftVersion === null ? null : [
                'id' => $course->currentDraftVersion->id,
                'version_number' => $course->currentDraftVersion->version_number,
                'title' => $course->currentDraftVersion->title,
            ],
            'published' => $course->currentPublishedVersion === null ? null : [
                'id' => $course->currentPublishedVersion->id,
                'version_number' => $course->currentPublishedVersion->version_number,
                'title' => $course->currentPublishedVersion->title,
            ],
            'module_count' => (int) $course->getAttribute('module_count'),
            'learning_item_count' => (int) $course->getAttribute('learning_item_count'),
            'updated_at' => $course->updated_at?->toIso8601String(),
            'retired' => $course->retired_at !== null,
        ];
    }

    /** @return array<string, mixed>|null */
    private function versionOverview(?CourseVersion $version): ?array
    {
        if ($version === null) {
            return null;
        }

        return [
            'id' => $version->id,
            'version_number' => $version->version_number,
            'state' => $version->state,
            'based_on_version_id' => $version->based_on_version_id,
            'title' => $version->title,
            'description' => $version->description,
            'learning_objectives' => $version->learning_objectives,
            'estimated_duration_minutes' => $version->estimated_duration_minutes,
            'published_at' => $version->published_at?->toIso8601String(),
            'updated_at' => $version->updated_at?->toIso8601String(),
            'awareness_topics' => $version->awarenessTopics->map(fn (AwarenessTopic $topic): array => [
                'id' => $topic->id,
                'code' => $topic->code,
                'name' => $topic->name,
                'description' => $topic->description,
                'is_active' => (bool) $topic->is_active,
            ])->all(),
            'awareness_audiences' => $version->awarenessAudiences->map(fn (AwarenessAudience $audience): array => [
                'id' => $audience->id,
                'code' => $audience->code,
                'name' => $audience->name,
                'description' => $audience->description,
                'is_active' => (bool) $audience->is_active,
            ])->all(),
        ];
    }

    /** @return array<string, mixed>|null */
    private function mediaProjection(?MediaAsset $asset): ?array
    {
        if ($asset === null) {
            return null;
        }

        return [
            'id' => $asset->id,
            'kind' => $asset->kind,
            'original_filename' => $asset->original_filename,
            'mime_type' => $asset->mime_type,
            'byte_size' => $asset->byte_size,
            'url' => route('course-media.show', $asset, false),
        ];
    }
}
