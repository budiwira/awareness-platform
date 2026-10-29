<?php

namespace App\Services;

use App\Models\CourseAssignment;
use App\Models\QuizAttempt;
use App\Models\QuizPlacement;

final class CourseLearningGainProjection
{
    public function __construct(private readonly CourseAssessmentPolicy $policy) {}

    /**
     * @return array{
     *   baseline_pretest_score: int|null,
     *   best_posttest_score: int|null,
     *   learning_gain: int|null,
     *   pretest_submitted_at: string|null,
     *   posttest_attempts_used: int,
     *   posttest_attempts_remaining: int,
     *   cooldown_until: string|null,
     *   posttest_passed: bool,
     *   attempts_exhausted: bool
     * }
     */
    public function forAssignment(CourseAssignment $assignment): array
    {
        $placements = QuizPlacement::query()
            ->join('learning_items as item', 'item.id', '=', 'quiz_placements.learning_item_id')
            ->join('course_modules as module', 'module.id', '=', 'item.course_module_id')
            ->where('module.course_version_id', $assignment->course_version_id)
            ->whereIn('quiz_placements.purpose', [CourseAssessmentPolicy::PRETEST, CourseAssessmentPolicy::POSTTEST])
            ->select('quiz_placements.*')
            ->get()
            ->keyBy('purpose');

        /** @var QuizPlacement|null $pretest */
        $pretest = $placements->get(CourseAssessmentPolicy::PRETEST);
        /** @var QuizPlacement|null $posttest */
        $posttest = $placements->get(CourseAssessmentPolicy::POSTTEST);

        $baseline = $pretest === null ? null : QuizAttempt::query()
            ->where('course_assignment_id', $assignment->id)
            ->where('learning_item_id', $pretest->learning_item_id)
            ->where('status', 'submitted')
            ->orderBy('submitted_at')
            ->orderBy('id')
            ->first();
        $posttests = $posttest === null ? collect() : QuizAttempt::query()
            ->where('course_assignment_id', $assignment->id)
            ->where('learning_item_id', $posttest->learning_item_id)
            ->where('status', 'submitted')
            ->orderBy('submitted_at')
            ->orderBy('id')
            ->get();
        $best = $posttests->whereNotNull('score')->max('score');
        $baselineScore = $baseline?->score;
        $used = $posttests->count();
        $passed = $posttests->contains(fn (QuizAttempt $attempt): bool => $attempt->passed === true);
        $cooldown = $posttest === null ? null : $this->policy->cooldownUntil($assignment, (int) $posttest->learning_item_id, $posttest);

        return [
            'baseline_pretest_score' => $baselineScore,
            'best_posttest_score' => $best,
            'learning_gain' => $baselineScore !== null && $best !== null ? $best - $baselineScore : null,
            'pretest_submitted_at' => $baseline?->submitted_at?->toIso8601String(),
            'posttest_attempts_used' => $used,
            'posttest_attempts_remaining' => max(0, CourseAssessmentPolicy::POSTTEST_MAX_SUBMISSIONS - $used),
            'cooldown_until' => $cooldown?->toIso8601String(),
            'posttest_passed' => $passed,
            'attempts_exhausted' => ! $passed && $used >= CourseAssessmentPolicy::POSTTEST_MAX_SUBMISSIONS,
        ];
    }
}
