<?php

namespace App\Services;

use App\Exceptions\CoursePublicationBlocked;
use App\Models\Course;
use App\Models\CourseModule;
use App\Models\CourseVersion;
use App\Models\LearningItem;
use App\Models\Quiz;
use App\Models\User;
use App\Support\Audit\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class CoursePublicationService
{
    public function __construct(private readonly CourseReadinessService $readiness) {}

    public function publish(User $actor, Course $course, CourseVersion $version): CourseVersion
    {
        Gate::forUser($actor)->authorize('publish', $version);

        return DB::transaction(function () use ($actor, $course, $version): CourseVersion {
            app(CourseLifecycleLock::class)->lock((int) $course->id);

            $lockedCourse = Course::query()->lockForUpdate()->findOrFail($course->id);
            if ($lockedCourse->retired_at !== null) {
                throw ValidationException::withMessages([
                    'course_id' => 'Course sudah ditutup dan tidak dapat diterbitkan.',
                ]);
            }

            $lockedVersion = CourseVersion::query()->lockForUpdate()->findOrFail($version->id);

            if ($lockedVersion->course_id !== $lockedCourse->id) {
                throw new RuntimeException('Course Version does not belong to the requested Course.');
            }

            if ($lockedVersion->state === 'published') {
                if ($lockedCourse->current_published_version_id === $lockedVersion->id
                    && $lockedCourse->current_draft_version_id === null) {
                    return $lockedVersion;
                }

                throw new RuntimeException('Published Course Version is not the current published version.');
            }

            if ($lockedVersion->state !== 'draft'
                || $lockedCourse->current_draft_version_id !== $lockedVersion->id) {
                throw new RuntimeException('Course Version is not the current draft.');
            }

            $this->lockAuthoringGraph($lockedVersion);
            $result = $this->readiness->assess($actor, $lockedVersion);
            if (! $result['ready']) {
                throw new CoursePublicationBlocked($result);
            }

            $lockedCourse->current_draft_version_id = null;
            $lockedCourse->current_published_version_id = $lockedVersion->id;
            $lockedCourse->save();

            $lockedVersion->forceFill([
                'state' => 'published',
                'published_by' => $actor->id,
                'published_at' => now(),
            ])->save();

            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
            DB::statement('SET CONSTRAINTS ALL DEFERRED');

            Audit::logAs($actor, 'course.published', $lockedVersion, [
                'course_id' => $lockedCourse->id,
                'course_version_id' => $lockedVersion->id,
                'version_number' => $lockedVersion->version_number,
            ]);

            return $lockedVersion->fresh();
        });
    }

    private function lockAuthoringGraph(CourseVersion $version): void
    {
        DB::statement(<<<'SQL'
            LOCK TABLE course_modules, learning_items, article_contents, media_assets,
                video_contents, video_caption_tracks, quizzes, quiz_questions, quiz_placements,
                course_case_study_contents, course_case_study_scenes, course_case_study_options,
                course_version_references
            IN SHARE MODE
        SQL);

        $moduleIds = CourseModule::query()
            ->where('course_version_id', $version->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id');
        $itemIds = LearningItem::query()
            ->whereIn('course_module_id', $moduleIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id');
        $quizIds = Quiz::query()
            ->where('course_version_id', $version->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id');

        DB::table('article_contents')->whereIn('learning_item_id', $itemIds)->orderBy('learning_item_id')->lockForUpdate()->get();
        DB::table('media_assets')->where('course_version_id', $version->id)->orderBy('id')->lockForUpdate()->get();
        DB::table('video_contents')->whereIn('learning_item_id', $itemIds)->orderBy('learning_item_id')->lockForUpdate()->get();
        DB::table('video_caption_tracks')->whereIn('video_learning_item_id', $itemIds)->orderBy('id')->lockForUpdate()->get();
        DB::table('quiz_questions')->whereIn('quiz_id', $quizIds)->orderBy('id')->lockForUpdate()->get();
        DB::table('quiz_placements')->whereIn('learning_item_id', $itemIds)->orderBy('learning_item_id')->lockForUpdate()->get();
        DB::table('course_case_study_contents')->whereIn('learning_item_id', $itemIds)->orderBy('learning_item_id')->lockForUpdate()->get();
        $sceneIds = DB::table('course_case_study_scenes')->whereIn('learning_item_id', $itemIds)->orderBy('id')->lockForUpdate()->pluck('id');
        DB::table('course_case_study_options')->whereIn('scene_id', $sceneIds)->orderBy('id')->lockForUpdate()->get();
        DB::table('course_version_references')->where('course_version_id', $version->id)->orderBy('id')->lockForUpdate()->get();
    }
}
