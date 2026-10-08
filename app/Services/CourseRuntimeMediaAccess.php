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
                ->where('article_contents.content_html', 'like', '%/course-media/'.$asset->id.'%')
                ->pluck('learning_items.id');

            if ($articleIds->contains(fn ($id): bool => $this->sequential->itemState($assignment, (int) $id)['accessible'] ?? false)) {
                return;
            }
        }

        abort(403, 'Media Course tidak tersedia untuk learner ini.');
    }
}
