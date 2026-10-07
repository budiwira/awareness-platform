<?php

namespace App\Services;

use App\Models\ArticleContent;
use App\Models\CourseVersion;
use App\Models\LearningItem;
use App\Models\MediaAsset;
use App\Models\Quiz;
use App\Models\QuizPlacement;
use App\Models\User;
use App\Models\VideoCaptionTrack;
use App\Models\VideoContent;
use App\Support\RichContentSanitizer;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

class CourseReadinessService
{
    public function __construct(private readonly VideoTelemetryCapability $telemetry) {}

    /**
     * @return array{
     *   ready: bool,
     *   blocking_errors: list<array{code: string, message: string, context: array<string, int>}>,
     *   warnings: list<array{code: string, message: string, context: array<string, int>}>
     * }
     */
    public function assess(User $actor, CourseVersion $version): array
    {
        Gate::forUser($actor)->authorize('readiness', $version);

        $version = CourseVersion::query()->findOrFail($version->id);
        $errors = [];
        $warnings = [];

        if ($version->state !== 'draft') {
            $this->add($errors, 'version.not_draft', 'Hanya versi draf yang dapat diterbitkan.', ['course_version_id' => $version->id]);
        }
        if (trim((string) $version->title) === '') {
            $this->add($errors, 'version.title_required', 'Judul versi Course wajib diisi.', ['course_version_id' => $version->id]);
        }

        $modules = $version->modules()->get();
        if ($modules->isEmpty()) {
            $this->add($errors, 'curriculum.module_required', 'Course wajib memiliki sedikitnya satu modul.', ['course_version_id' => $version->id]);
        }
        if ($modules->isNotEmpty() && $modules->pluck('position')->all() !== range(1, $modules->count())) {
            $this->add($errors, 'curriculum.module_positions_invalid', 'Urutan modul harus berurutan mulai dari 1.', ['course_version_id' => $version->id]);
        }

        $requiredItems = 0;
        foreach ($modules as $module) {
            if (trim((string) $module->title) === '') {
                $this->add($errors, 'module.title_required', 'Judul modul wajib diisi.', ['course_module_id' => $module->id]);
            }

            $items = $module->learningItems()->get();
            if ($items->isEmpty()) {
                $this->add($errors, 'module.item_required', 'Setiap modul wajib memiliki sedikitnya satu Learning Item.', ['course_module_id' => $module->id]);
            }
            if ($items->isNotEmpty() && $items->pluck('position')->all() !== range(1, $items->count())) {
                $this->add($errors, 'curriculum.item_positions_invalid', 'Urutan Learning Item harus berurutan mulai dari 1.', ['course_module_id' => $module->id]);
            }

            foreach ($items as $item) {
                $requiredItems += $item->is_required ? 1 : 0;
                $this->assessItem($version, $item, $errors, $warnings);

                if (! $item->is_required && $item->type !== 'video' && $item->estimated_duration_seconds === null) {
                    $this->add($warnings, 'item.optional_duration_missing', 'Learning Item opsional belum memiliki estimasi durasi.', ['learning_item_id' => $item->id]);
                }
            }
        }

        if ($requiredItems === 0) {
            $this->add($errors, 'curriculum.required_item_missing', 'Course wajib memiliki sedikitnya satu Learning Item wajib.', ['course_version_id' => $version->id]);
        }

        return [
            'ready' => $errors === [],
            'blocking_errors' => $errors,
            'warnings' => $warnings,
        ];
    }

    /**
     * @param  list<array{code: string, message: string, context: array<string, int>}>  $errors
     * @param  list<array{code: string, message: string, context: array<string, int>}>  $warnings
     */
    private function assessItem(CourseVersion $version, LearningItem $item, array &$errors, array &$warnings): void
    {
        $articleCount = ArticleContent::query()->whereKey($item->id)->count();
        $videoCount = VideoContent::query()->whereKey($item->id)->count();
        $quizCount = QuizPlacement::query()->whereKey($item->id)->count();
        $expectedCount = match ($item->type) {
            'article' => $articleCount,
            'video' => $videoCount,
            'quiz' => $quizCount,
            default => 0,
        };

        if ($articleCount + $videoCount + $quizCount !== 1 || $expectedCount !== 1) {
            $this->add($errors, 'item.subtype_invalid', 'Learning Item wajib memiliki tepat satu subtype yang sesuai.', ['learning_item_id' => $item->id]);

            return;
        }

        match ($item->type) {
            'article' => $this->assessArticle($version, $item, $errors),
            'video' => $this->assessVideo($version, $item, $errors, $warnings),
            'quiz' => $this->assessQuiz($version, $item, $errors),
            default => null,
        };
    }

    /** @param list<array{code: string, message: string, context: array<string, int>}> $errors */
    private function assessArticle(CourseVersion $version, LearningItem $item, array &$errors): void
    {
        $article = ArticleContent::query()->findOrFail($item->id);
        if (trim($article->content_html) === '' || RichContentSanitizer::cleanCourseArticle($article->content_html) !== $article->content_html) {
            $this->add($errors, 'article.content_invalid', 'Konten Artikel wajib terisi dan lolos sanitasi.', ['learning_item_id' => $item->id]);
        }

        preg_match_all('#<img\b[^>]*\bsrc\s*=\s*["\']/course-media/([1-9][0-9]*)["\'][^>]*>#i', $article->content_html, $matches);
        foreach (array_unique(array_map('intval', $matches[1])) as $assetId) {
            if (! $this->validStoredAsset($assetId, $version->id, ['image'])) {
                $this->add($errors, 'article.media_invalid', 'Media Artikel tidak tersedia atau bukan milik versi yang sama.', ['learning_item_id' => $item->id, 'media_asset_id' => $assetId]);
            }
        }
    }

    /**
     * @param  list<array{code: string, message: string, context: array<string, int>}>  $errors
     * @param  list<array{code: string, message: string, context: array<string, int>}>  $warnings
     */
    private function assessVideo(CourseVersion $version, LearningItem $item, array &$errors, array &$warnings): void
    {
        $video = VideoContent::query()->findOrFail($item->id);
        $sourceValid = $video->duration_seconds > 0 && match ($video->source_type) {
            'private' => $video->media_asset_id !== null && $video->external_video_id === null,
            'youtube' => $video->media_asset_id === null && preg_match('/^[A-Za-z0-9_-]{6,64}$/', (string) $video->external_video_id) === 1,
            'vimeo' => $video->media_asset_id === null && preg_match('/^[0-9]{1,20}$/', (string) $video->external_video_id) === 1,
            default => false,
        };
        if (! $sourceValid) {
            $this->add($errors, 'video.source_invalid', 'Sumber dan durasi Video tidak valid.', ['learning_item_id' => $item->id]);
        }
        if ($video->source_type === 'private' && ! $this->validStoredAsset((int) $video->media_asset_id, $version->id, ['video'])) {
            $this->add($errors, 'video.private_asset_invalid', 'Aset Video privat tidak tersedia atau bukan milik versi yang sama.', ['learning_item_id' => $item->id]);
        }
        if ($video->poster_media_asset_id !== null && ! $this->validStoredAsset((int) $video->poster_media_asset_id, $version->id, ['image', 'poster'])) {
            $this->add($errors, 'video.poster_invalid', 'Poster Video tidak tersedia atau bukan milik versi yang sama.', ['learning_item_id' => $item->id]);
        }
        if ($item->is_required && ! $this->telemetry->supportsAuthoritativeProgress($video->source_type)) {
            $this->add($errors, 'video.required_telemetry_unsupported', 'Video eksternal wajib belum memiliki telemetri progres tepercaya.', ['learning_item_id' => $item->id]);
        }

        $captions = VideoCaptionTrack::query()->where('video_learning_item_id', $item->id)->get();
        if ($captions->isEmpty()) {
            $this->add($warnings, 'video.caption_missing', 'Video belum memiliki caption.', ['learning_item_id' => $item->id]);
        }
        foreach ($captions as $caption) {
            $valid = match ($caption->source_type) {
                'uploaded' => $caption->media_asset_id !== null
                    && $this->validStoredAsset((int) $caption->media_asset_id, $version->id, ['caption']),
                'provider' => $caption->media_asset_id === null && trim((string) $caption->provider_track_id) !== '',
                default => false,
            };
            if (! $valid) {
                $this->add($errors, 'video.caption_invalid', 'Referensi caption Video tidak valid.', ['learning_item_id' => $item->id, 'caption_track_id' => $caption->id]);
            }
        }
    }

    /** @param list<array{code: string, message: string, context: array<string, int>}> $errors */
    private function assessQuiz(CourseVersion $version, LearningItem $item, array &$errors): void
    {
        $placement = QuizPlacement::query()->findOrFail($item->id);
        $quiz = Quiz::query()->find($placement->quiz_id);
        if ($quiz === null || $quiz->course_version_id !== $version->id || $quiz->training_module_id !== null) {
            $this->add($errors, 'quiz.owner_invalid', 'Quiz wajib dimiliki oleh versi Course yang sama.', ['learning_item_id' => $item->id]);

            return;
        }
        if ($placement->base_attempt_limit < 1 || $placement->base_attempt_limit > 100) {
            $this->add($errors, 'quiz.attempt_limit_invalid', 'Batas percobaan Quiz tidak valid.', ['learning_item_id' => $item->id]);
        }
        if ($quiz->passing_score < 0 || $quiz->passing_score > 100) {
            $this->add($errors, 'quiz.passing_score_invalid', 'Nilai kelulusan Quiz tidak valid.', ['learning_item_id' => $item->id]);
        }
        if (QuizPlacement::query()->where('quiz_id', $quiz->id)->count() !== 1) {
            $this->add($errors, 'quiz.shared_placement', 'Quiz Course wajib memiliki tepat satu placement.', ['quiz_id' => $quiz->id]);
        }

        $questions = $quiz->questions()->get();
        if ($questions->isEmpty()) {
            $this->add($errors, 'quiz.question_required', 'Quiz wajib memiliki sedikitnya satu pertanyaan.', ['quiz_id' => $quiz->id]);
        }
        if ($questions->isNotEmpty() && $questions->pluck('position')->all() !== range(1, $questions->count())) {
            $this->add($errors, 'quiz.question_positions_invalid', 'Urutan pertanyaan Quiz harus berurutan mulai dari 1.', ['quiz_id' => $quiz->id]);
        }
        foreach ($questions as $question) {
            $options = $question->options;
            if (! is_array($options) || count($options) < 2 || $question->correct_index < 0 || $question->correct_index >= count($options)) {
                $this->add($errors, 'quiz.question_invalid', 'Konfigurasi pertanyaan Quiz tidak valid.', ['quiz_id' => $quiz->id, 'quiz_question_id' => $question->id]);
            }
        }
    }

    /** @param list<string> $allowedKinds */
    private function validStoredAsset(int $assetId, int $versionId, array $allowedKinds): bool
    {
        $asset = MediaAsset::query()->find($assetId);
        if ($asset === null || $asset->course_version_id !== $versionId || ! in_array($asset->kind, $allowedKinds, true)) {
            return false;
        }

        return $asset->storage_disk === 'private'
            && ! str_starts_with($asset->storage_key, '/')
            && ! str_contains($asset->storage_key, '..')
            && ! str_contains($asset->storage_key, '://')
            && Storage::disk('private')->exists($asset->storage_key);
    }

    /**
     * @param  list<array{code: string, message: string, context: array<string, int>}>  $collection
     * @param  array<string, int>  $context
     */
    private function add(array &$collection, string $code, string $message, array $context): void
    {
        $collection[] = compact('code', 'message', 'context');
    }
}
