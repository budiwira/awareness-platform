<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\CourseAssignment;
use App\Models\CourseQuizAttemptGrant;
use App\Models\LearningItem;
use App\Models\QuizAttempt;

class CourseQuizExhaustionEvidence
{
    /** @return array{item: LearningItem, attempt: QuizAttempt, attempts_used: int, attempt_limit: int, grant_count: int, needs_attention_at: string}|null */
    public function forItem(CourseAssignment $assignment, int $itemId): ?array
    {
        $item = LearningItem::query()
            ->join('course_modules', 'course_modules.id', '=', 'learning_items.course_module_id')
            ->where('learning_items.id', $itemId)
            ->where('course_modules.course_version_id', $assignment->course_version_id)
            ->where('learning_items.type', 'quiz')
            ->where('learning_items.is_required', true)
            ->select('learning_items.*')
            ->first();
        if (! $item) {
            return null;
        }

        $event = AuditLog::query()
            ->where('action', 'course.quiz_needs_attention')
            ->where('subject_type', $assignment->getMorphClass())
            ->where('subject_id', (string) $assignment->id)
            ->latest('id')
            ->first();
        if ((int) data_get($event?->properties, 'learning_item_id') !== $itemId) {
            return null;
        }

        $attempts = QuizAttempt::query()
            ->where('course_assignment_id', $assignment->id)
            ->where('learning_item_id', $itemId);
        if ((clone $attempts)->where('status', 'in_progress')->exists()) {
            return null;
        }

        $attempt = (clone $attempts)
            ->whereIn('status', ['submitted', 'expired'])
            ->orderByRaw('submitted_at DESC NULLS LAST')
            ->orderByDesc('id')
            ->first();
        $used = (clone $attempts)->count();
        if (! $attempt || $attempt->passed === true) {
            return null;
        }

        $grantCount = CourseQuizAttemptGrant::query()
            ->where('course_assignment_id', $assignment->id)
            ->where('learning_item_id', $itemId)
            ->count();

        return [
            'item' => $item,
            'attempt' => $attempt,
            'attempts_used' => $used,
            'attempt_limit' => (int) $attempt->attempt_number,
            'grant_count' => $grantCount,
            'needs_attention_at' => $event->created_at->toIso8601String(),
        ];
    }

    /** @return array{item: LearningItem, attempt: QuizAttempt, attempts_used: int, attempt_limit: int, grant_count: int, needs_attention_at: string}|null */
    public function latestForAssignment(CourseAssignment $assignment): ?array
    {
        $event = AuditLog::query()
            ->where('action', 'course.quiz_needs_attention')
            ->where('subject_type', $assignment->getMorphClass())
            ->where('subject_id', (string) $assignment->id)
            ->latest('id')
            ->first();
        $itemId = (int) data_get($event?->properties, 'learning_item_id');

        return $itemId > 0 ? $this->forItem($assignment, $itemId) : null;
    }
}
