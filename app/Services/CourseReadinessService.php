<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\ArticleContent;
use App\Models\AwarenessAudience;
use App\Models\AwarenessTopic;
use App\Models\CourseCaseStudyContent;
use App\Models\CourseCaseStudyOption;
use App\Models\CourseCaseStudyScene;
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

        $owner = $version->contentOwner;
        if ($owner === null) {
            $this->add($errors, 'governance.owner_required', 'Pilih Content Owner sebelum Course dipublikasikan.', ['course_version_id' => $version->id]);
        } elseif ($owner->role !== UserRole::SuperAdmin || $owner->tenant_id !== null || ! $owner->is_active || $owner->deleted_at !== null) {
            $this->add($errors, 'governance.owner_ineligible', 'Pilih Content Owner aktif sebelum Course dipublikasikan.', ['course_version_id' => $version->id]);
        }
        if (! $version->governanceReferences()->exists()) {
            $this->add($errors, 'governance.reference_required', 'Tambahkan minimal satu referensi konten sebelum Course dipublikasikan.', ['course_version_id' => $version->id]);
        }
        if ($version->last_reviewed_on === null) {
            $this->add($errors, 'governance.last_reviewed_required', 'Tetapkan tanggal terakhir konten direview.', ['course_version_id' => $version->id]);
        } elseif ($version->last_reviewed_on->isAfter(today())) {
            $this->add($errors, 'governance.last_reviewed_future', 'Tanggal review terakhir tidak boleh berada di masa depan.', ['course_version_id' => $version->id]);
        }
        if ($version->review_due_on === null) {
            $this->add($errors, 'governance.review_due_required', 'Tetapkan tanggal review berikutnya.', ['course_version_id' => $version->id]);
        } elseif ($version->last_reviewed_on !== null && $version->review_due_on->lessThanOrEqualTo($version->last_reviewed_on)) {
            $this->add($errors, 'governance.review_due_invalid', 'Tetapkan tanggal review berikutnya setelah tanggal review terakhir.', ['course_version_id' => $version->id]);
        } elseif ($version->review_due_on->isBefore(today())) {
            $this->add($errors, 'governance.review_due_expired', 'Tetapkan tanggal review berikutnya yang belum kedaluwarsa.', ['course_version_id' => $version->id]);
        }

        $topicIds = $version->awarenessTopics()->pluck('awareness_topics.id');
        if ($topicIds->isEmpty()) {
            $this->add($errors, 'awareness.topic_required', 'Tambahkan minimal satu Awareness Topic sebelum Course dipublikasikan.', ['course_version_id' => $version->id]);
        } elseif (AwarenessTopic::query()->whereIn('id', $topicIds)->where('is_active', false)->exists()) {
            $this->add($errors, 'awareness.topic_inactive', 'Hapus atau ganti Awareness Topic yang sudah tidak aktif sebelum Course dipublikasikan.', ['course_version_id' => $version->id]);
        }

        $audienceIds = $version->awarenessAudiences()->pluck('awareness_audiences.id');
        if ($audienceIds->isEmpty()) {
            $this->add($errors, 'awareness.audience_required', 'Tambahkan minimal satu Audience sebelum Course dipublikasikan.', ['course_version_id' => $version->id]);
        } elseif (AwarenessAudience::query()->whereIn('id', $audienceIds)->where('is_active', false)->exists()) {
            $this->add($errors, 'awareness.audience_inactive', 'Hapus atau ganti Audience yang sudah tidak aktif sebelum Course dipublikasikan.', ['course_version_id' => $version->id]);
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
        if (trim((string) $item->title) === '') {
            $this->add($errors, 'item.title_required', 'Judul Learning Item wajib diisi.', ['learning_item_id' => $item->id]);
        }
        if ($item->type === 'case_study' && ($item->estimated_duration_seconds === null || $item->estimated_duration_seconds <= 0)) {
            $this->add($errors, 'case_study.duration_required', 'Estimasi durasi Case Study wajib lebih dari nol.', ['learning_item_id' => $item->id]);
        }

        $articleCount = ArticleContent::query()->whereKey($item->id)->count();
        $videoCount = VideoContent::query()->whereKey($item->id)->count();
        $quizCount = QuizPlacement::query()->whereKey($item->id)->count();
        $caseStudyCount = CourseCaseStudyContent::query()->whereKey($item->id)->count();
        $expectedCount = match ($item->type) {
            'article' => $articleCount,
            'video' => $videoCount,
            'quiz' => $quizCount,
            'case_study' => $caseStudyCount,
            default => 0,
        };

        if ($articleCount + $videoCount + $quizCount + $caseStudyCount !== 1 || $expectedCount !== 1) {
            $this->add($errors, 'item.subtype_invalid', 'Learning Item wajib memiliki tepat satu subtype yang sesuai.', ['learning_item_id' => $item->id]);

            return;
        }

        match ($item->type) {
            'article' => $this->assessArticle($version, $item, $errors),
            'video' => $this->assessVideo($version, $item, $errors, $warnings),
            'quiz' => $this->assessQuiz($version, $item, $errors),
            'case_study' => $this->assessCaseStudy($version, $item, $errors),
            default => $this->add($errors, 'item.type_unsupported', 'Tipe Learning Item tidak didukung.', ['learning_item_id' => $item->id]),
        };
    }

    /** @param list<array{code: string, message: string, context: array<string, int>}> $errors */
    private function assessCaseStudy(CourseVersion $version, LearningItem $item, array &$errors): void
    {
        $content = CourseCaseStudyContent::query()->findOrFail($item->id);
        if ($content->instructions !== null && trim($content->instructions) === '') {
            $this->add($errors, 'case_study.instructions_invalid', 'Instruksi Case Study harus null atau berisi teks.', ['learning_item_id' => $item->id]);
        }

        $ownedByVersion = $item->courseModule()->where('course_version_id', $version->id)->exists();
        if (! $ownedByVersion) {
            $this->add($errors, 'case_study.owner_invalid', 'Case Study wajib dimiliki oleh versi Course yang sama.', ['learning_item_id' => $item->id]);
        }

        $scenes = CourseCaseStudyScene::query()->where('learning_item_id', $item->id)->orderBy('position')->get();
        if ($scenes->isEmpty()) {
            $this->add($errors, 'case_study.scene_required', 'Case Study wajib memiliki sedikitnya satu adegan.', ['learning_item_id' => $item->id]);

            return;
        }
        if ($scenes->pluck('position')->all() !== range(1, $scenes->count())) {
            $this->add($errors, 'case_study.scene_positions_invalid', 'Urutan adegan Case Study harus berurutan mulai dari 1.', ['learning_item_id' => $item->id]);
        }

        foreach ($scenes as $scene) {
            if (trim((string) $scene->situation) === '') {
                $this->add($errors, 'case_study.situation_required', 'Situasi adegan Case Study wajib diisi.', ['learning_item_id' => $item->id, 'scene_id' => $scene->id]);
            }
            $options = CourseCaseStudyOption::query()->where('scene_id', $scene->id)->orderBy('position')->get();
            if ($options->count() < 2 || $options->count() > 4) {
                $this->add($errors, 'case_study.option_count_invalid', 'Setiap adegan Case Study wajib memiliki 2 sampai 4 opsi.', ['learning_item_id' => $item->id, 'scene_id' => $scene->id]);
            }
            if ($options->isNotEmpty() && $options->pluck('position')->all() !== range(1, $options->count())) {
                $this->add($errors, 'case_study.option_positions_invalid', 'Urutan opsi Case Study harus berurutan mulai dari 1.', ['learning_item_id' => $item->id, 'scene_id' => $scene->id]);
            }
            if ($options->where('quality', 'best')->count() !== 1) {
                $this->add($errors, 'case_study.best_option_invalid', 'Setiap adegan Case Study wajib memiliki tepat satu opsi best.', ['learning_item_id' => $item->id, 'scene_id' => $scene->id]);
            }
            if ($options->where('quality', '!=', 'best')->isEmpty()) {
                $this->add($errors, 'case_study.non_best_option_required', 'Setiap adegan Case Study wajib memiliki sedikitnya satu opsi non-best.', ['learning_item_id' => $item->id, 'scene_id' => $scene->id]);
            }
            foreach ($options as $option) {
                if (trim((string) $option->option_text) === '') {
                    $this->add($errors, 'case_study.option_text_required', 'Teks opsi Case Study wajib diisi.', ['learning_item_id' => $item->id, 'scene_id' => $scene->id, 'option_id' => $option->id]);
                }
                if (trim((string) $option->feedback) === '') {
                    $this->add($errors, 'case_study.feedback_required', 'Umpan balik opsi Case Study wajib diisi.', ['learning_item_id' => $item->id, 'scene_id' => $scene->id, 'option_id' => $option->id]);
                }
                if (! in_array($option->quality, ['best', 'acceptable', 'poor'], true)) {
                    $this->add($errors, 'case_study.quality_invalid', 'Kualitas opsi Case Study tidak valid.', ['learning_item_id' => $item->id, 'scene_id' => $scene->id, 'option_id' => $option->id]);
                }
            }
        }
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
        $validUploadedCaptions = 0;
        foreach ($captions as $caption) {
            $valid = match ($caption->source_type) {
                'uploaded' => $caption->media_asset_id !== null
                    && $this->validStoredAsset((int) $caption->media_asset_id, $version->id, ['caption']),
                'provider' => $caption->media_asset_id === null && trim((string) $caption->provider_track_id) !== '',
                default => false,
            };
            if (! $valid) {
                $this->add($errors, 'video.caption_invalid', 'Referensi caption Video tidak valid.', ['learning_item_id' => $item->id, 'caption_track_id' => $caption->id]);
            } elseif ($caption->source_type === 'uploaded') {
                $validUploadedCaptions++;
            }
        }

        if ($video->source_type === 'private' && $validUploadedCaptions === 0) {
            $target = $item->is_required ? $errors : $warnings;
            $this->add(
                $target,
                $item->is_required ? 'video.caption_required' : 'video.caption_missing',
                $item->is_required
                    ? 'Video privat wajib memerlukan minimal satu caption WebVTT yang valid sebelum Course dipublikasikan.'
                    : 'Video privat opsional belum memiliki caption WebVTT yang valid.',
                ['learning_item_id' => $item->id],
            );

            if ($item->is_required) {
                $errors = $target;
            } else {
                $warnings = $target;
            }
        } elseif ($video->source_type !== 'private' && $captions->isEmpty()) {
            $this->add($warnings, 'video.external_caption_unverified', 'Pastikan caption tersedia di penyedia Video. SecurAware tidak dapat memverifikasi caption YouTube atau Vimeo.', ['learning_item_id' => $item->id]);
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
