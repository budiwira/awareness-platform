<?php

namespace App\Services;

use App\Models\CourseAssignment;
use App\Models\LearningItem;
use App\Models\MediaAsset;
use App\Models\User;

class CourseRuntimeMediaAccess
{
    public function __construct(
        private readonly CourseRuntimeAccessService $runtime,
        private readonly CourseSequentialAccessService $sequential,
    ) {}

    public function authorize(User $learner, MediaAsset $asset): void
    {
        $assignments = CourseAssignment::query()
            ->where('tenant_id', $learner->tenant_id)
            ->where('learner_id', $learner->id)
            ->where('course_version_id', $asset->course_version_id)
            ->where('status', '<>', 'cancelled')
            ->get();

        foreach ($assignments as $assignment) {
            $this->runtime->assertReadable($learner, $assignment);
            $articleIds = LearningItem::query()
                ->join('course_modules', 'course_modules.id', '=', 'learning_items.course_module_id')
                ->join('article_contents', 'article_contents.learning_item_id', '=', 'learning_items.id')
                ->where('course_modules.course_version_id', $assignment->course_version_id)
                ->where('learning_items.type', 'article')
                ->get(['learning_items.id as learning_item_id', 'article_contents.content_html'])
                ->filter(function ($article) use ($asset): bool {
                    $contentHtml = (string) $article->getAttribute('content_html');
                    preg_match_all(
                        '#<img\b[^>]*\bsrc\s*=\s*["\']/course-media/([1-9][0-9]*)["\'][^>]*>#i',
                        $contentHtml,
                        $matches,
                    );

                    return in_array((string) $asset->id, $matches[1], true);
                })
                ->pluck('learning_item_id');
            $videoIds = LearningItem::query()
                ->join('course_modules', 'course_modules.id', '=', 'learning_items.course_module_id')
                ->join('video_contents', 'video_contents.learning_item_id', '=', 'learning_items.id')
                ->leftJoin('video_caption_tracks', 'video_caption_tracks.video_learning_item_id', '=', 'learning_items.id')
                ->where('course_modules.course_version_id', $assignment->course_version_id)
                ->where('learning_items.type', 'video')
                ->where(function ($query) use ($asset): void {
                    $query->where('video_contents.media_asset_id', $asset->id)
                        ->orWhere('video_contents.poster_media_asset_id', $asset->id)
                        ->orWhere('video_caption_tracks.media_asset_id', $asset->id);
                })
                ->distinct()
                ->pluck('learning_items.id');

            if ($articleIds->merge($videoIds)->contains(fn ($id): bool => $this->sequential->itemState($assignment, (int) $id)['accessible'] ?? false)) {
                return;
            }
        }

        abort(403, 'Media Course tidak tersedia untuk learner ini.');
    }
}
