<?php

namespace App\Services;

use App\Models\ArticleContent;
use App\Models\Course;
use App\Models\CourseCaseStudyContent;
use App\Models\CourseCaseStudyOption;
use App\Models\CourseCaseStudyScene;
use App\Models\CourseModule;
use App\Models\CourseVersion;
use App\Models\LearningItem;
use App\Models\MediaAsset;
use App\Models\Quiz;
use App\Models\QuizPlacement;
use App\Models\QuizQuestion;
use App\Models\User;
use App\Models\VideoCaptionTrack;
use App\Models\VideoContent;
use App\Support\Audit\Audit;
use App\Support\CourseMediaRules;
use DOMDocument;
use DOMElement;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class CourseDraftService
{
    /**
     * @param  list<string>  $learningObjectives
     */
    public function createCourse(
        User $actor,
        string $title,
        ?string $description = null,
        array $learningObjectives = [],
        ?int $estimatedDurationMinutes = null,
    ): Course {
        Gate::forUser($actor)->authorize('create', Course::class);

        $input = Validator::make([
            'title' => trim($title),
            'description' => $description === null ? null : trim($description),
            'learning_objectives' => $learningObjectives,
            'estimated_duration_minutes' => $estimatedDurationMinutes,
        ], [
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'learning_objectives' => ['array', 'max:100'],
            'learning_objectives.*' => ['required', 'string', 'max:1000'],
            'estimated_duration_minutes' => ['nullable', 'integer', 'min:1'],
        ])->validate();

        return DB::transaction(function () use ($actor, $input): Course {
            $course = Course::query()->forceCreate([
                'code' => 'pending-'.Str::uuid()->toString(),
                'next_version_number' => 2,
                'created_by' => $actor->id,
            ]);
            $course->forceFill(['code' => $this->generatedCode($course->id)])->save();

            $draft = CourseVersion::query()->forceCreate([
                'course_id' => $course->id,
                'version_number' => 1,
                'based_on_version_id' => null,
                'state' => 'draft',
                'title' => $input['title'],
                'description' => $input['description'],
                'learning_objectives' => $input['learning_objectives'],
                'estimated_duration_minutes' => $input['estimated_duration_minutes'],
                'created_by' => $actor->id,
                'published_by' => null,
                'published_at' => null,
            ]);

            $course->current_draft_version_id = $draft->id;
            $course->save();

            Audit::logAs($actor, 'course.created', $course, [
                'course_id' => $course->id,
                'draft_version_id' => $draft->id,
                'version_number' => 1,
            ]);

            return $course->fresh(['currentDraftVersion']);
        });
    }

    private function generatedCode(int $courseId): string
    {
        $base = 'crs-'.str_pad((string) $courseId, 6, '0', STR_PAD_LEFT);
        if (! Course::query()->where('code', $base)->whereKeyNot($courseId)->exists()) {
            return $base;
        }

        do {
            $candidate = $base.'-'.Str::lower(Str::random(8));
        } while (Course::query()->where('code', $candidate)->exists());

        return $candidate;
    }

    public function getOrCreateDraft(User $actor, Course $course): CourseVersion
    {
        Gate::forUser($actor)->authorize('update', $course);

        /** @var list<array{disk: string, key: string}> $copiedObjects */
        $copiedObjects = [];

        try {
            return DB::transaction(function () use ($actor, $course, &$copiedObjects): CourseVersion {
                app(CourseLifecycleLock::class)->lock((int) $course->id);

                $lockedCourse = Course::query()->lockForUpdate()->findOrFail($course->id);

                if ($lockedCourse->retired_at !== null) {
                    throw ValidationException::withMessages([
                        'course_id' => 'Course telah ditutup dan tidak dapat dibatalkan kembali.',
                    ]);
                }

                if ($lockedCourse->current_draft_version_id !== null) {
                    $draft = CourseVersion::query()->lockForUpdate()->findOrFail($lockedCourse->current_draft_version_id);

                    if ($draft->course_id !== $lockedCourse->id || $draft->state !== 'draft') {
                        throw new RuntimeException('Course current draft pointer is inconsistent.');
                    }

                    return $draft;
                }

                if ($lockedCourse->current_published_version_id === null) {
                    throw new RuntimeException('Course has neither a current draft nor a current published version.');
                }

                $source = CourseVersion::query()->lockForUpdate()->findOrFail($lockedCourse->current_published_version_id);

                if ($source->course_id !== $lockedCourse->id || $source->state !== 'published') {
                    throw new RuntimeException('Course current published pointer is inconsistent.');
                }

                $versionNumber = (int) $lockedCourse->next_version_number;
                $lockedCourse->next_version_number = $versionNumber + 1;
                $lockedCourse->save();

                $draft = $this->cloneVersion($actor, $source, $versionNumber, $copiedObjects);

                $lockedCourse->current_draft_version_id = $draft->id;
                $lockedCourse->save();

                Audit::logAs($actor, 'course.draft_cloned', $draft, [
                    'course_id' => $lockedCourse->id,
                    'source_version_id' => $source->id,
                    'draft_version_id' => $draft->id,
                    'version_number' => $versionNumber,
                ]);

                return $draft;
            });
        } catch (Throwable $exception) {
            foreach (array_reverse($copiedObjects) as $object) {
                Storage::disk($object['disk'])->delete($object['key']);
            }

            throw $exception;
        }
    }

    /**
     * @param  list<array{disk: string, key: string}>  $copiedObjects
     */
    private function cloneVersion(User $actor, CourseVersion $source, int $versionNumber, array &$copiedObjects): CourseVersion
    {
        $draft = CourseVersion::query()->forceCreate([
            'course_id' => $source->course_id,
            'version_number' => $versionNumber,
            'based_on_version_id' => $source->id,
            'state' => 'draft',
            'title' => $source->title,
            'description' => $source->description,
            'learning_objectives' => $source->learning_objectives,
            'estimated_duration_minutes' => $source->estimated_duration_minutes,
            'content_owner_id' => $source->content_owner_id,
            'last_reviewed_on' => null,
            'review_due_on' => null,
            'created_by' => $actor->id,
            'published_by' => null,
            'published_at' => null,
        ]);

        $now = now();
        $references = DB::table('course_version_references')->where('course_version_id', $source->id)->orderBy('position')->get();
        if ($references->isNotEmpty()) {
            DB::table('course_version_references')->insert($references->map(fn ($reference): array => [
                'course_version_id' => $draft->id,
                'label' => $reference->label,
                'url' => $reference->url,
                'position' => $reference->position,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all());
        }
        $topicIds = DB::table('course_version_awareness_topics')->where('course_version_id', $source->id)->pluck('awareness_topic_id');
        if ($topicIds->isNotEmpty()) {
            DB::table('course_version_awareness_topics')->insert($topicIds->map(fn ($id): array => [
                'course_version_id' => $draft->id,
                'awareness_topic_id' => $id,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all());
        }
        $audienceIds = DB::table('course_version_awareness_audiences')->where('course_version_id', $source->id)->pluck('awareness_audience_id');
        if ($audienceIds->isNotEmpty()) {
            DB::table('course_version_awareness_audiences')->insert($audienceIds->map(fn ($id): array => [
                'course_version_id' => $draft->id,
                'awareness_audience_id' => $id,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all());
        }

        /** @var array<int, int> $assetIds */
        $assetIds = [];
        foreach (MediaAsset::query()->where('course_version_id', $source->id)->orderBy('id')->get() as $sourceAsset) {
            $assetIds[$sourceAsset->id] = $this->cloneMediaAsset($actor, $sourceAsset, $draft, $copiedObjects)->id;
        }

        foreach (CourseModule::query()->where('course_version_id', $source->id)->orderBy('position')->get() as $sourceModule) {
            $module = CourseModule::query()->forceCreate([
                'course_version_id' => $draft->id,
                'title' => $sourceModule->title,
                'description' => $sourceModule->description,
                'position' => $sourceModule->position,
            ]);

            foreach (LearningItem::query()->where('course_module_id', $sourceModule->id)->orderBy('position')->get() as $sourceItem) {
                $item = LearningItem::query()->forceCreate([
                    'course_module_id' => $module->id,
                    'type' => $sourceItem->type,
                    'title' => $sourceItem->title,
                    'position' => $sourceItem->position,
                    'is_required' => $sourceItem->is_required,
                    'estimated_duration_seconds' => $sourceItem->estimated_duration_seconds,
                ]);

                match ($sourceItem->type) {
                    'article' => $this->cloneArticle($sourceItem, $item, $assetIds),
                    'video' => $this->cloneVideo($sourceItem, $item, $assetIds),
                    'quiz' => $this->cloneQuiz($sourceItem, $item, $draft),
                    'case_study' => $this->cloneCaseStudy($sourceItem, $item),
                    default => throw new RuntimeException('Unsupported Learning Item type encountered during clone.'),
                };
            }
        }

        return $draft;
    }

    /**
     * @param  list<array{disk: string, key: string}>  $copiedObjects
     */
    private function cloneMediaAsset(User $actor, MediaAsset $source, CourseVersion $draft, array &$copiedObjects): MediaAsset
    {
        if ($source->storage_disk !== 'private') {
            throw new RuntimeException('Course media cloning only permits the approved private disk.');
        }

        $this->verifyStoredAsset($source->storage_disk, $source->storage_key, $source->byte_size, $source->sha256);

        $extension = CourseMediaRules::extension($source->kind, $source->mime_type);
        if ($extension === null) {
            throw new RuntimeException('Course media clone has unsupported trusted metadata.');
        }
        $newKey = "course-media/{$draft->id}/".Str::uuid()->toString().'.'.$extension;
        $disk = Storage::disk($source->storage_disk);
        $copiedObjects[] = ['disk' => $source->storage_disk, 'key' => $newKey];

        if (! $disk->copy($source->storage_key, $newKey)) {
            throw new RuntimeException('Course media copy failed.');
        }

        $this->verifyStoredAsset($source->storage_disk, $newKey, $source->byte_size, $source->sha256);

        return MediaAsset::query()->forceCreate([
            'course_version_id' => $draft->id,
            'kind' => $source->kind,
            'storage_disk' => $source->storage_disk,
            'storage_key' => $newKey,
            'mime_type' => $source->mime_type,
            'byte_size' => $source->byte_size,
            'sha256' => $source->sha256,
            'original_filename' => $source->original_filename,
            'created_by' => $actor->id,
        ]);
    }

    private function verifyStoredAsset(string $diskName, string $key, int|string $expectedBytes, string $expectedHash): void
    {
        if ($diskName !== 'private' || str_starts_with($key, '/') || str_contains($key, '..') || str_contains($key, '://')) {
            throw new RuntimeException('Course media storage reference is unsafe.');
        }

        $stream = Storage::disk($diskName)->readStream($key);
        if ($stream === null || $stream === false) {
            throw new RuntimeException('Course media source is unavailable.');
        }

        try {
            $hash = hash_init('sha256');
            $bytes = hash_update_stream($hash, $stream);
            $actualHash = hash_final($hash);
        } finally {
            fclose($stream);
        }

        if ($bytes !== (int) $expectedBytes || ! hash_equals(strtolower($expectedHash), $actualHash)) {
            throw new RuntimeException('Course media integrity verification failed.');
        }
    }

    /** @param array<int, int> $assetIds */
    private function cloneArticle(LearningItem $sourceItem, LearningItem $item, array $assetIds): void
    {
        $source = ArticleContent::query()->findOrFail($sourceItem->id);

        ArticleContent::query()->forceCreate([
            'learning_item_id' => $item->id,
            'content_html' => $this->remapArticleMedia($source->content_html, $assetIds),
        ]);
    }

    /** @param array<int, int> $assetIds */
    private function remapArticleMedia(string $html, array $assetIds): string
    {
        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument('1.0', 'UTF-8');
        $loaded = $document->loadHTML(
            '<?xml encoding="UTF-8"><div id="course-clone-root">'.$html.'</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD,
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            throw new RuntimeException('Article content could not be parsed safely.');
        }

        foreach ($document->getElementsByTagName('img') as $image) {
            $source = $image->getAttribute('src');
            if (preg_match('#^/course-media/([1-9][0-9]*)$#', $source, $matches) !== 1) {
                continue;
            }

            $sourceId = (int) $matches[1];
            if (! isset($assetIds[$sourceId])) {
                throw new RuntimeException('Article references media outside the source Course Version.');
            }

            $image->setAttribute('src', '/course-media/'.$assetIds[$sourceId]);
        }

        $root = $document->getElementById('course-clone-root');
        if (! $root instanceof DOMElement) {
            throw new RuntimeException('Article content could not be isolated safely.');
        }

        $result = '';
        foreach ($root->childNodes as $child) {
            $result .= $document->saveHTML($child);
        }

        return $result;
    }

    /** @param array<int, int> $assetIds */
    private function cloneVideo(LearningItem $sourceItem, LearningItem $item, array $assetIds): void
    {
        $source = VideoContent::query()->findOrFail($sourceItem->id);
        $mediaAssetId = $this->mappedAssetId($source->media_asset_id, $assetIds);
        $posterAssetId = $this->mappedAssetId($source->poster_media_asset_id, $assetIds);

        VideoContent::query()->forceCreate([
            'learning_item_id' => $item->id,
            'source_type' => $source->source_type,
            'media_asset_id' => $mediaAssetId,
            'external_video_id' => $source->external_video_id,
            'duration_seconds' => $source->duration_seconds,
            'poster_media_asset_id' => $posterAssetId,
        ]);

        foreach (VideoCaptionTrack::query()->where('video_learning_item_id', $sourceItem->id)->orderBy('id')->get() as $caption) {
            VideoCaptionTrack::query()->forceCreate([
                'video_learning_item_id' => $item->id,
                'language_code' => $caption->language_code,
                'label' => $caption->label,
                'source_type' => $caption->source_type,
                'media_asset_id' => $this->mappedAssetId($caption->media_asset_id, $assetIds),
                'provider_track_id' => $caption->provider_track_id,
                'is_default' => $caption->is_default,
            ]);
        }
    }

    private function cloneQuiz(LearningItem $sourceItem, LearningItem $item, CourseVersion $draft): void
    {
        $placement = QuizPlacement::query()->where('learning_item_id', $sourceItem->id)->firstOrFail();
        $sourceQuiz = Quiz::query()->whereKey($placement->quiz_id)
            ->where('course_version_id', $sourceItem->courseModule->course_version_id)
            ->whereNull('training_module_id')
            ->firstOrFail();

        $quiz = Quiz::query()->forceCreate([
            'training_module_id' => null,
            'course_version_id' => $draft->id,
            'title' => $sourceQuiz->title,
            'passing_score' => $sourceQuiz->passing_score,
            'duration_minutes' => $sourceQuiz->duration_minutes,
            'is_active' => $sourceQuiz->is_active,
            'purpose' => null,
        ]);

        foreach (QuizQuestion::query()->where('quiz_id', $sourceQuiz->id)->orderBy('position')->get() as $question) {
            QuizQuestion::query()->forceCreate([
                'quiz_id' => $quiz->id,
                'position' => $question->position,
                'question' => $question->question,
                'options' => $question->options,
                'correct_index' => $question->correct_index,
                'explanation' => $question->explanation,
            ]);
        }

        QuizPlacement::query()->forceCreate([
            'learning_item_id' => $item->id,
            'quiz_id' => $quiz->id,
            'purpose' => $placement->purpose,
            'base_attempt_limit' => $placement->base_attempt_limit,
            'learner_instructions' => $placement->learner_instructions,
        ]);
    }

    private function cloneCaseStudy(LearningItem $sourceItem, LearningItem $item): void
    {
        $source = CourseCaseStudyContent::query()->findOrFail($sourceItem->id);
        CourseCaseStudyContent::query()->forceCreate([
            'learning_item_id' => $item->id,
            'instructions' => $source->instructions,
        ]);

        foreach (CourseCaseStudyScene::query()->where('learning_item_id', $sourceItem->id)->orderBy('position')->get() as $sourceScene) {
            $scene = CourseCaseStudyScene::query()->forceCreate([
                'learning_item_id' => $item->id,
                'position' => $sourceScene->position,
                'situation' => $sourceScene->situation,
            ]);
            foreach (CourseCaseStudyOption::query()->where('scene_id', $sourceScene->id)->orderBy('position')->get() as $sourceOption) {
                CourseCaseStudyOption::query()->forceCreate([
                    'scene_id' => $scene->id,
                    'position' => $sourceOption->position,
                    'option_text' => $sourceOption->option_text,
                    'quality' => $sourceOption->quality,
                    'feedback' => $sourceOption->feedback,
                ]);
            }
        }
    }

    /** @param array<int, int> $assetIds */
    private function mappedAssetId(mixed $sourceId, array $assetIds): ?int
    {
        if ($sourceId === null) {
            return null;
        }

        $sourceId = (int) $sourceId;
        if (! isset($assetIds[$sourceId])) {
            throw new RuntimeException('Course content references media outside the source Course Version.');
        }

        return $assetIds[$sourceId];
    }
}
