<?php

namespace App\Services;

use App\Models\ArticleContent;
use App\Models\Course;
use App\Models\CourseModule;
use App\Models\CourseVersion;
use App\Models\LearningItem;
use App\Models\MediaAsset;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\QuizPlacement;
use App\Models\QuizQuestion;
use App\Models\User;
use App\Models\VideoContent;
use App\Support\Audit\Audit;
use DOMDocument;
use DOMElement;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class CourseAuthoringService
{
    /**
     * @param  array{title: string, description?: ?string, learning_objectives?: list<string>, estimated_duration_minutes?: ?int}  $attributes
     */
    public function updateOverview(User $actor, Course $course, int $versionId, array $attributes): CourseVersion
    {
        Gate::forUser($actor)->authorize('update', $course);

        return DB::transaction(function () use ($actor, $course, $versionId, $attributes): CourseVersion {
            app(CourseLifecycleLock::class)->lock((int) $course->id);

            $lockedCourse = Course::query()->lockForUpdate()->findOrFail($course->id);
            if ($lockedCourse->retired_at !== null) {
                throw ValidationException::withMessages([
                    'course_id' => 'Course telah ditutup dan tidak dapat diubah kembali.',
                ]);
            }

            $version = $this->currentDraft($actor, $lockedCourse, $versionId, true);

            $version->fill($attributes);
            $version->save();

            Audit::logAs($actor, 'course.draft_overview_updated', $version, [
                'course_id' => $lockedCourse->id,
                'course_version_id' => $version->id,
            ]);

            return $version->fresh();
        });
    }

    public function currentDraft(User $actor, Course $course, ?int $expectedVersionId = null, bool $lock = false): CourseVersion
    {
        Gate::forUser($actor)->authorize('update', $course);
        app(CourseLifecycleLock::class)->lock((int) $course->id);

        $lockedCourse = Course::query()->lockForUpdate()->findOrFail($course->id);
        if ($lockedCourse->retired_at !== null) {
            throw ValidationException::withMessages([
                'course_id' => 'Course telah ditutup dan tidak dapat diubah kembali.',
            ]);
        }

        if ($lockedCourse->current_draft_version_id === null
            || ($expectedVersionId !== null && $lockedCourse->current_draft_version_id !== $expectedVersionId)) {
            throw ValidationException::withMessages([
                'version_id' => 'Versi Course bukan draf aktif saat ini.',
            ]);
        }

        $query = CourseVersion::query()
            ->whereKey($lockedCourse->current_draft_version_id)
            ->where('course_id', $lockedCourse->id)
            ->where('state', 'draft');

        if ($lock) {
            $query->lockForUpdate();
        }

        $version = $query->first();
        if ($version === null) {
            throw ValidationException::withMessages([
                'version_id' => 'Versi Course bukan draf aktif saat ini.',
            ]);
        }

        Gate::forUser($actor)->authorize('update', $version);

        return $version;
    }

    /** @param array{title: string, description?: ?string} $attributes */
    public function createModule(User $actor, Course $course, array $attributes): CourseModule
    {
        return DB::transaction(function () use ($actor, $course, $attributes): CourseModule {
            app(CourseLifecycleLock::class)->lock((int) $course->id);

            $lockedCourse = Course::query()->lockForUpdate()->findOrFail($course->id);
            if ($lockedCourse->retired_at !== null) {
                throw ValidationException::withMessages([
                    'course_id' => 'Course telah ditutup dan tidak dapat diubah kembali.',
                ]);
            }

            $version = $this->currentDraft($actor, $lockedCourse, null, true);
            $position = ((int) CourseModule::query()->where('course_version_id', $version->id)->max('position')) + 1;
            $module = CourseModule::query()->forceCreate([
                'course_version_id' => $version->id,
                'title' => trim($attributes['title']),
                'description' => isset($attributes['description']) ? trim((string) $attributes['description']) : null,
                'position' => $position,
            ]);

            $this->auditCurriculum($actor, 'course.module_created', $course, $version, $module);

            return $module;
        });
    }

    /** @param array{title: string, description?: ?string} $attributes */
    public function updateModule(User $actor, Course $course, int $moduleId, array $attributes): CourseModule
    {
        return DB::transaction(function () use ($actor, $course, $moduleId, $attributes): CourseModule {
            [$version, $module] = $this->draftModule($actor, $course, $moduleId, true);
            $module->fill([
                'title' => trim($attributes['title']),
                'description' => isset($attributes['description']) ? trim((string) $attributes['description']) : null,
            ])->save();
            $this->auditCurriculum($actor, 'course.module_updated', $course, $version, $module);

            return $module->fresh();
        });
    }

    public function deleteModule(User $actor, Course $course, int $moduleId): void
    {
        DB::transaction(function () use ($actor, $course, $moduleId): void {
            [$version, $module] = $this->draftModule($actor, $course, $moduleId, true);
            $position = $module->position;
            $quizzes = Quiz::query()
                ->where('course_version_id', $version->id)
                ->whereIn('id', QuizPlacement::query()
                    ->select('quiz_id')
                    ->whereIn('learning_item_id', LearningItem::query()->select('id')->where('course_module_id', $module->id)))
                ->lockForUpdate()
                ->get();
            foreach ($quizzes as $quiz) {
                $this->assertQuizHasNoTerminalAttempts($quiz);
            }
            $module->delete();
            foreach ($quizzes as $quiz) {
                $quiz->delete();
            }
            CourseModule::query()
                ->where('course_version_id', $version->id)
                ->where('position', '>', $position)
                ->orderBy('position')
                ->decrement('position');
            $this->auditCurriculum($actor, 'course.module_deleted', $course, $version, $module);
        });
    }

    /** @param array<string, mixed> $attributes */
    public function createLearningItem(User $actor, Course $course, int $moduleId, array $attributes): LearningItem
    {
        return DB::transaction(function () use ($actor, $course, $moduleId, $attributes): LearningItem {
            [$version, $module] = $this->draftModule($actor, $course, $moduleId, true);
            $position = ((int) LearningItem::query()->where('course_module_id', $module->id)->max('position')) + 1;
            $item = LearningItem::query()->forceCreate([
                'course_module_id' => $module->id,
                'type' => $attributes['type'],
                'title' => trim($attributes['title']),
                'position' => $position,
                'is_required' => (bool) $attributes['is_required'],
                'estimated_duration_seconds' => $attributes['estimated_duration_seconds'] ?? null,
            ]);

            match ($item->type) {
                'article' => $this->createArticle($version, $item, $attributes),
                'video' => $this->createVideo($version, $item, $attributes),
                'quiz' => $this->createQuiz($version, $item, $attributes),
                'case_study' => app(CourseCaseStudyAuthoringService::class)->createSubtype($version, $item, $attributes),
                default => throw ValidationException::withMessages(['type' => 'Tipe Learning Item tidak didukung.']),
            };

            $this->auditCurriculum($actor, 'course.learning_item_created', $course, $version, $item, [
                'course_module_id' => $module->id,
                'type' => $item->type,
            ]);

            return $item->fresh();
        });
    }

    /** @param array<string, mixed> $attributes */
    public function updateArticle(User $actor, Course $course, int $moduleId, int $itemId, array $attributes): LearningItem
    {
        return DB::transaction(function () use ($actor, $course, $moduleId, $itemId, $attributes): LearningItem {
            [$version, $module, $item] = $this->draftItem($actor, $course, $moduleId, $itemId, 'article');
            $this->assertArticleMedia($version, $attributes['content_html']);
            $this->updateCommonItem($item, $attributes);
            ArticleContent::query()->whereKey($item->id)->firstOrFail()->update(['content_html' => $attributes['content_html']]);
            $this->auditCurriculum($actor, 'course.learning_item_updated', $course, $version, $item, ['course_module_id' => $module->id, 'type' => 'article']);

            return $item->fresh();
        });
    }

    /** @param array<string, mixed> $attributes */
    public function updateVideo(User $actor, Course $course, int $moduleId, int $itemId, array $attributes): LearningItem
    {
        return DB::transaction(function () use ($actor, $course, $moduleId, $itemId, $attributes): LearningItem {
            [$version, $module, $item] = $this->draftItem($actor, $course, $moduleId, $itemId, 'video');
            $this->updateCommonItem($item, $attributes);
            $video = VideoContent::query()->whereKey($item->id)->firstOrFail();
            $video->forceFill($this->videoAttributes($version, $attributes))->save();
            $this->auditCurriculum($actor, 'course.learning_item_updated', $course, $version, $item, ['course_module_id' => $module->id, 'type' => 'video']);

            return $item->fresh();
        });
    }

    /** @param array<string, mixed> $attributes */
    public function updateQuiz(User $actor, Course $course, int $moduleId, int $itemId, array $attributes): LearningItem
    {
        return DB::transaction(function () use ($actor, $course, $moduleId, $itemId, $attributes): LearningItem {
            [$version, $module, $item] = $this->draftItem($actor, $course, $moduleId, $itemId, 'quiz');
            $placement = QuizPlacement::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $quiz = $this->courseQuiz($version, $placement->quiz_id, true);
            $this->assertQuizHasNoTerminalAttempts($quiz);
            $this->updateCommonItem($item, $attributes);
            $placement->fill([
                'purpose' => $attributes['purpose'],
                'base_attempt_limit' => $attributes['base_attempt_limit'],
                'learner_instructions' => $attributes['learner_instructions'] ?? null,
            ])->save();
            $quiz->forceFill([
                'title' => trim($attributes['title']),
                'passing_score' => $attributes['passing_score'],
                'duration_minutes' => $attributes['duration_minutes'] ?? null,
            ])->save();
            $this->auditCurriculum($actor, 'course.learning_item_updated', $course, $version, $item, ['course_module_id' => $module->id, 'type' => 'quiz']);

            return $item->fresh();
        });
    }

    public function deleteLearningItem(User $actor, Course $course, int $moduleId, int $itemId): void
    {
        DB::transaction(function () use ($actor, $course, $moduleId, $itemId): void {
            [$version, $module, $item] = $this->draftItem($actor, $course, $moduleId, $itemId);
            $position = $item->position;
            $quiz = null;
            if ($item->type === 'quiz') {
                $placement = QuizPlacement::query()->whereKey($item->id)->firstOrFail();
                $quiz = $this->courseQuiz($version, $placement->quiz_id, true);
                $this->assertQuizHasNoTerminalAttempts($quiz);
            }

            $item->delete();
            $quiz?->delete();
            LearningItem::query()
                ->where('course_module_id', $module->id)
                ->where('position', '>', $position)
                ->orderBy('position')
                ->decrement('position');
            $this->auditCurriculum($actor, 'course.learning_item_deleted', $course, $version, $item, [
                'course_module_id' => $module->id,
                'type' => $item->type,
            ]);
        });
    }

    /** @param array<string, mixed> $attributes */
    public function createQuestion(User $actor, Course $course, int $moduleId, int $itemId, array $attributes): QuizQuestion
    {
        return DB::transaction(function () use ($actor, $course, $moduleId, $itemId, $attributes): QuizQuestion {
            [$version, , $item] = $this->draftItem($actor, $course, $moduleId, $itemId, 'quiz');
            $placement = QuizPlacement::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $quiz = $this->courseQuiz($version, $placement->quiz_id, true);
            $this->assertQuizHasNoTerminalAttempts($quiz);
            $position = ((int) QuizQuestion::query()->where('quiz_id', $quiz->id)->max('position')) + 1;
            $question = QuizQuestion::query()->forceCreate([
                'quiz_id' => $quiz->id,
                'position' => $position,
                'question' => trim($attributes['question']),
                'options' => $attributes['options'],
                'correct_index' => $attributes['correct_index'],
                'explanation' => $attributes['explanation'] ?? null,
            ]);
            $this->auditQuestion($actor, 'course.quiz_question_created', $course, $version, $item, $quiz, $question);

            return $question;
        });
    }

    /** @param array<string, mixed> $attributes */
    public function updateQuestion(User $actor, Course $course, int $moduleId, int $itemId, int $questionId, array $attributes): QuizQuestion
    {
        return DB::transaction(function () use ($actor, $course, $moduleId, $itemId, $questionId, $attributes): QuizQuestion {
            [$version, , $item] = $this->draftItem($actor, $course, $moduleId, $itemId, 'quiz');
            $placement = QuizPlacement::query()->whereKey($item->id)->firstOrFail();
            $quiz = $this->courseQuiz($version, $placement->quiz_id, true);
            $this->assertQuizHasNoTerminalAttempts($quiz);
            $question = QuizQuestion::query()->whereKey($questionId)->where('quiz_id', $quiz->id)->lockForUpdate()->firstOrFail();
            $question->fill([
                'question' => trim($attributes['question']),
                'options' => $attributes['options'],
                'correct_index' => $attributes['correct_index'],
                'explanation' => $attributes['explanation'] ?? null,
            ])->save();
            $this->auditQuestion($actor, 'course.quiz_question_updated', $course, $version, $item, $quiz, $question);

            return $question->fresh();
        });
    }

    public function deleteQuestion(User $actor, Course $course, int $moduleId, int $itemId, int $questionId): void
    {
        DB::transaction(function () use ($actor, $course, $moduleId, $itemId, $questionId): void {
            [$version, , $item] = $this->draftItem($actor, $course, $moduleId, $itemId, 'quiz');
            $placement = QuizPlacement::query()->whereKey($item->id)->firstOrFail();
            $quiz = $this->courseQuiz($version, $placement->quiz_id, true);
            $this->assertQuizHasNoTerminalAttempts($quiz);
            $question = QuizQuestion::query()->whereKey($questionId)->where('quiz_id', $quiz->id)->lockForUpdate()->firstOrFail();
            $position = $question->position;
            $question->delete();
            QuizQuestion::query()->where('quiz_id', $quiz->id)->where('position', '>', $position)->orderBy('position')->decrement('position');
            $this->auditQuestion($actor, 'course.quiz_question_deleted', $course, $version, $item, $quiz, $question);
        });
    }

    /** @param list<int> $questionIds */
    public function reorderQuestions(User $actor, Course $course, int $moduleId, int $itemId, array $questionIds): void
    {
        DB::transaction(function () use ($actor, $course, $moduleId, $itemId, $questionIds): void {
            [$version, , $item] = $this->draftItem($actor, $course, $moduleId, $itemId, 'quiz');
            $placement = QuizPlacement::query()->whereKey($item->id)->firstOrFail();
            $quiz = $this->courseQuiz($version, $placement->quiz_id, true);
            $this->assertQuizHasNoTerminalAttempts($quiz);
            $questions = QuizQuestion::query()->where('quiz_id', $quiz->id)->orderBy('position')->lockForUpdate()->get();
            $this->assertCompleteMembership($questionIds, $questions->modelKeys(), 'question_ids');
            $temporary = ((int) $questions->max('position')) + count($questionIds) + 1;
            foreach ($questionIds as $index => $id) {
                QuizQuestion::query()->whereKey($id)->update(['position' => $temporary + $index]);
            }
            foreach ($questionIds as $index => $id) {
                QuizQuestion::query()->whereKey($id)->update(['position' => $index + 1]);
            }
            Audit::logAs($actor, 'course.quiz_questions_reordered', $quiz, [
                'course_id' => $course->id,
                'course_version_id' => $version->id,
                'learning_item_id' => $item->id,
                'quiz_id' => $quiz->id,
                'question_ids' => $questionIds,
            ]);
        });
    }

    /** @return array{0: CourseVersion, 1: CourseModule} */
    public function draftModule(User $actor, Course $course, int $moduleId, bool $lock = false): array
    {
        $version = $this->currentDraft($actor, $course, null, $lock);
        $query = CourseModule::query()->whereKey($moduleId)->where('course_version_id', $version->id);
        if ($lock) {
            $query->lockForUpdate();
        }

        return [$version, $query->firstOrFail()];
    }

    /** @return array{0: CourseVersion, 1: CourseModule, 2: LearningItem} */
    public function draftItem(User $actor, Course $course, int $moduleId, int $itemId, ?string $expectedType = null): array
    {
        [$version, $module] = $this->draftModule($actor, $course, $moduleId, true);
        $query = LearningItem::query()->whereKey($itemId)->where('course_module_id', $module->id);
        if ($expectedType !== null) {
            $query->where('type', $expectedType);
        }

        return [$version, $module, $query->lockForUpdate()->firstOrFail()];
    }

    /** @param array<string, mixed> $attributes */
    private function createArticle(CourseVersion $version, LearningItem $item, array $attributes): void
    {
        $this->assertArticleMedia($version, $attributes['content_html']);
        $item->articleContent()->create(['content_html' => $attributes['content_html']]);
    }

    /** @param array<string, mixed> $attributes */
    private function createVideo(CourseVersion $version, LearningItem $item, array $attributes): void
    {
        VideoContent::query()->forceCreate(['learning_item_id' => $item->id, ...$this->videoAttributes($version, $attributes)]);
    }

    /** @param array<string, mixed> $attributes */
    private function createQuiz(CourseVersion $version, LearningItem $item, array $attributes): void
    {
        $quiz = Quiz::query()->forceCreate([
            'training_module_id' => null,
            'course_version_id' => $version->id,
            'title' => trim($attributes['title']),
            'passing_score' => $attributes['passing_score'],
            'duration_minutes' => $attributes['duration_minutes'] ?? null,
            'is_active' => true,
            'purpose' => null,
        ]);
        QuizPlacement::query()->forceCreate([
            'learning_item_id' => $item->id,
            'quiz_id' => $quiz->id,
            'purpose' => $attributes['purpose'],
            'base_attempt_limit' => $attributes['base_attempt_limit'],
            'learner_instructions' => $attributes['learner_instructions'] ?? null,
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function updateCommonItem(LearningItem $item, array $attributes): void
    {
        $item->fill([
            'title' => trim($attributes['title']),
            'is_required' => (bool) $attributes['is_required'],
            'estimated_duration_seconds' => $attributes['estimated_duration_seconds'] ?? null,
        ])->save();
    }

    /** @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    private function videoAttributes(CourseVersion $version, array $attributes): array
    {
        $source = $attributes['source_type'];
        $mediaAssetId = $source === 'private' ? (int) $attributes['media_asset_id'] : null;
        if ($mediaAssetId !== null) {
            $this->assertMediaAsset($version, $mediaAssetId, ['video'], 'media_asset_id');
        }
        $posterAssetId = isset($attributes['poster_media_asset_id']) ? (int) $attributes['poster_media_asset_id'] : null;
        if ($posterAssetId !== null) {
            $this->assertMediaAsset($version, $posterAssetId, ['image', 'poster'], 'poster_media_asset_id');
        }

        return [
            'source_type' => $source,
            'media_asset_id' => $mediaAssetId,
            'external_video_id' => $source === 'private' ? null : trim($attributes['external_video_id']),
            'duration_seconds' => $attributes['duration_seconds'],
            'poster_media_asset_id' => $posterAssetId,
        ];
    }

    private function assertArticleMedia(CourseVersion $version, string $html): void
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $document->loadHTML(
            '<?xml encoding="UTF-8"><div id="course-article-validation">'.$html.'</div>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
        );
        $root = $document->getElementById('course-article-validation');
        if ($root instanceof DOMElement) {
            foreach ($root->getElementsByTagName('img') as $image) {
                if (preg_match('#^/course-media/[1-9][0-9]*$#', $image->getAttribute('src')) === 1
                    && trim($image->getAttribute('alt')) === '') {
                    throw ValidationException::withMessages(['content_html' => 'Setiap gambar Article wajib memiliki teks alternatif.']);
                }
            }
        }

        preg_match_all('#/course-media/([1-9][0-9]*)#', $html, $matches);
        foreach (array_unique(array_map('intval', $matches[1])) as $assetId) {
            $this->assertMediaAsset($version, $assetId, ['image'], 'content_html');
        }
    }

    /** @param list<string> $kinds */
    private function assertMediaAsset(CourseVersion $version, int $assetId, array $kinds, string $field): void
    {
        $valid = MediaAsset::query()
            ->whereKey($assetId)
            ->where('course_version_id', $version->id)
            ->whereIn('kind', $kinds)
            ->exists();
        if (! $valid) {
            throw ValidationException::withMessages([$field => 'Media harus dimiliki versi Course yang sama dan bertipe sesuai.']);
        }
    }

    private function courseQuiz(CourseVersion $version, int $quizId, bool $lock = false): Quiz
    {
        $query = Quiz::query()->whereKey($quizId)->where('course_version_id', $version->id)->whereNull('training_module_id');
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->firstOrFail();
    }

    private function assertQuizHasNoTerminalAttempts(Quiz $quiz): void
    {
        if (QuizAttempt::query()->where('quiz_id', $quiz->id)->whereIn('status', ['submitted', 'expired'])->exists()) {
            throw ValidationException::withMessages(['quiz' => 'Quiz dengan riwayat percobaan final tidak dapat diubah.']);
        }
    }

    /** @param list<int> $supplied @param list<int> $expected */
    private function assertCompleteMembership(array $supplied, array $expected, string $field): void
    {
        $sortedSupplied = $supplied;
        $sortedExpected = $expected;
        sort($sortedSupplied);
        sort($sortedExpected);
        if (count(array_unique($supplied)) !== count($supplied) || $sortedSupplied !== $sortedExpected) {
            throw ValidationException::withMessages([$field => 'Daftar urutan harus memuat tepat semua ID saudara satu kali.']);
        }
    }

    /** @param array<string, mixed> $extra */
    private function auditCurriculum(User $actor, string $action, Course $course, CourseVersion $version, Model $subject, array $extra = []): void
    {
        Audit::logAs($actor, $action, $subject, [
            'course_id' => $course->id,
            'course_version_id' => $version->id,
            ...$extra,
        ]);
    }

    private function auditQuestion(User $actor, string $action, Course $course, CourseVersion $version, LearningItem $item, Quiz $quiz, QuizQuestion $question): void
    {
        Audit::logAs($actor, $action, $question, [
            'course_id' => $course->id,
            'course_version_id' => $version->id,
            'learning_item_id' => $item->id,
            'quiz_id' => $quiz->id,
            'quiz_question_id' => $question->id,
        ]);
    }
}
