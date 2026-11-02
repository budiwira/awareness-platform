<?php

namespace App\Services;

use App\Models\CourseAssignment;
use App\Models\QuizAttempt;
use App\Models\QuizPlacement;
use App\Support\AuthoritativeClock;
use Illuminate\Support\Carbon;

final class CourseAssessmentPolicy
{
    public const PRETEST = 'pretest';

    public const POSTTEST = 'posttest';

    public const POSTTEST_MAX_SUBMISSIONS = 3;

    public const POSTTEST_COOLDOWN_HOURS = 2;

    public function __construct(private readonly AuthoritativeClock $clock) {}

    public function isPretest(QuizPlacement $placement): bool
    {
        return $placement->purpose === self::PRETEST;
    }

    public function isPosttest(QuizPlacement $placement): bool
    {
        return $placement->purpose === self::POSTTEST;
    }

    public function isAwarenessAssessment(QuizPlacement $placement): bool
    {
        return $this->isPretest($placement) || $this->isPosttest($placement);
    }

    /** @return array{used: int, total: int, remaining: int} */
    public function budget(CourseAssignment $assignment, int $itemId, QuizPlacement $placement): array
    {
        $attempts = QuizAttempt::query()
            ->where('course_assignment_id', $assignment->id)
            ->where('learning_item_id', $itemId);

        if ($this->isPretest($placement)) {
            $used = (clone $attempts)->where('status', 'submitted')->exists() ? 1 : 0;
            $total = 1;
        } elseif ($this->isPosttest($placement)) {
            $used = (clone $attempts)->where('status', 'submitted')->count();
            $total = self::POSTTEST_MAX_SUBMISSIONS;
        } else {
            $used = (clone $attempts)->count();
            $total = $placement->base_attempt_limit
                + $assignment->quizAttemptGrants()->where('learning_item_id', $itemId)->count();
        }

        return ['used' => $used, 'total' => $total, 'remaining' => max(0, $total - $used)];
    }

    public function cooldownUntil(CourseAssignment $assignment, int $itemId, QuizPlacement $placement): ?Carbon
    {
        if (! $this->isPosttest($placement)) {
            return null;
        }

        $latest = QuizAttempt::query()
            ->where('course_assignment_id', $assignment->id)
            ->where('learning_item_id', $itemId)
            ->where('status', 'submitted')
            ->orderByDesc('submitted_at')
            ->orderByDesc('id')
            ->first();

        if ($latest === null || $latest->passed === true || $latest->submitted_at === null) {
            return null;
        }

        $until = $latest->submitted_at->copy()->addHours(self::POSTTEST_COOLDOWN_HOURS);

        return $this->clock->now()->lessThan($until) ? $until : null;
    }
}
