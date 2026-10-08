<?php

namespace App\Services;

use App\Enums\CourseAssignmentStatus;
use App\Models\CourseAssignment;
use App\Models\CourseItemCompletion;
use App\Models\LearningItem;
use App\Models\User;
use App\Support\Audit\Audit;
use Illuminate\Support\Facades\DB;

class CourseCompletionService
{
    public function __construct(
        private readonly CourseRuntimeAccessService $runtime,
        private readonly CourseSequentialAccessService $sequential,
    ) {}

    public function completeArticle(User $learner, CourseAssignment $assignment, int $itemId): CourseItemCompletion
    {
        return DB::transaction(function () use ($learner, $assignment, $itemId): CourseItemCompletion {
            $locked = CourseAssignment::query()->whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            $this->runtime->assertReadable($learner, $locked);

            $existing = CourseItemCompletion::query()
                ->where('course_assignment_id', $locked->id)
                ->where('learning_item_id', $itemId)
                ->first();
            if ($existing) {
                return $existing;
            }

            $this->runtime->assertMutable($learner, $locked);
            $itemState = $this->sequential->itemState($locked, $itemId);
            abort_if($itemState === null, 404);
            abort_unless($itemState['accessible'], 403, 'Item Course masih terkunci.');
            abort_unless($itemState['item']->type === 'article', 422, 'Hanya Article yang dapat diselesaikan pada fase ini.');

            CourseItemCompletion::query()->insertOrIgnore([
                'course_assignment_id' => $locked->id,
                'tenant_id' => $locked->tenant_id,
                'learning_item_id' => $itemId,
                'completion_method' => 'article',
                'completed_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($locked->status === CourseAssignmentStatus::Assigned) {
                $locked->forceFill(['status' => CourseAssignmentStatus::InProgress, 'started_at' => now()])->save();
            }

            $this->reconcileLocked($learner, $locked);

            return CourseItemCompletion::query()
                ->where('course_assignment_id', $locked->id)
                ->where('learning_item_id', $itemId)
                ->firstOrFail();
        }, 3);
    }

    public function reconcile(CourseAssignment $assignment, User $learner): CourseAssignment
    {
        return DB::transaction(function () use ($assignment, $learner): CourseAssignment {
            $locked = CourseAssignment::query()->whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            $this->runtime->assertMutable($learner, $locked);
            $this->reconcileLocked($learner, $locked);

            return $locked->fresh();
        }, 3);
    }

    private function reconcileLocked(User $learner, CourseAssignment $assignment): void
    {
        $requiredIds = LearningItem::query()
            ->join('course_modules', 'course_modules.id', '=', 'learning_items.course_module_id')
            ->where('course_modules.course_version_id', $assignment->course_version_id)
            ->where('learning_items.is_required', true)
            ->pluck('learning_items.id');
        $completedRequired = $assignment->completions()->whereIn('learning_item_id', $requiredIds)->count();

        if ($requiredIds->count() !== $completedRequired || $assignment->status === CourseAssignmentStatus::Completed) {
            return;
        }

        if ($assignment->status === CourseAssignmentStatus::NeedsAttention) {
            $assignment->forceFill(['status' => CourseAssignmentStatus::InProgress])->save();
        }
        $assignment->forceFill([
            'status' => CourseAssignmentStatus::Completed,
            'completed_at' => now(),
        ])->save();

        Audit::logAs($learner, 'course.completed', $assignment, [
            'course_id' => $assignment->course_id,
            'course_version_id' => $assignment->course_version_id,
        ]);
    }
}
