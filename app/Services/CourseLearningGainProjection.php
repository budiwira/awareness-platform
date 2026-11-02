<?php

namespace App\Services;

use App\Models\CourseAssignment;
use App\Models\QuizAttempt;
use App\Models\QuizPlacement;
use App\Support\AuthoritativeClock;
use Illuminate\Support\Collection;

final class CourseLearningGainProjection
{
    public function __construct(private readonly AuthoritativeClock $clock) {}

    /**
     * @return array{
     *   baseline_pretest_score: int|null,
     *   best_posttest_score: int|null,
     *   learning_gain: int|null,
     *   pretest_submitted_at: string|null,
     *   best_posttest_submitted_at: string|null,
     *   posttest_attempts_used: int,
     *   posttest_attempts_remaining: int,
     *   cooldown_until: string|null,
     *   posttest_passed: bool,
     *   attempts_exhausted: bool
     * }
     */
    public function forAssignment(CourseAssignment $assignment): array
    {
        return $this->forAssignments(collect([$assignment]))[$assignment->id];
    }

    /**
     * Resolve assessment evidence in a fixed query count for reporting/export callers.
     *
     * @param  Collection<int, CourseAssignment>  $assignments
     * @return array<int, array{baseline_pretest_score:int|null, best_posttest_score:int|null, learning_gain:int|null, pretest_submitted_at:string|null, best_posttest_submitted_at:string|null, posttest_attempts_used:int, posttest_attempts_remaining:int, cooldown_until:string|null, posttest_passed:bool, attempts_exhausted:bool}>
     */
    public function forAssignments(Collection $assignments): array
    {
        if ($assignments->isEmpty()) {
            return [];
        }

        $placementsByVersion = QuizPlacement::query()
            ->join('learning_items as item', 'item.id', '=', 'quiz_placements.learning_item_id')
            ->join('course_modules as module', 'module.id', '=', 'item.course_module_id')
            ->whereIn('module.course_version_id', $assignments->pluck('course_version_id')->unique())
            ->whereIn('quiz_placements.purpose', [CourseAssessmentPolicy::PRETEST, CourseAssessmentPolicy::POSTTEST])
            ->select('quiz_placements.*', 'module.course_version_id as projection_course_version_id')
            ->get()
            ->groupBy(fn (QuizPlacement $placement): int => (int) $placement->getAttribute('projection_course_version_id'));

        $attemptsByAssignment = QuizAttempt::query()
            ->whereIn('course_assignment_id', $assignments->pluck('id'))
            ->where('status', 'submitted')
            ->orderBy('submitted_at')
            ->orderBy('id')
            ->get()
            ->groupBy('course_assignment_id');

        return $assignments->mapWithKeys(function (CourseAssignment $assignment) use ($placementsByVersion, $attemptsByAssignment): array {
            /** @var Collection<int, QuizPlacement> $versionPlacements */
            $versionPlacements = $placementsByVersion->get($assignment->course_version_id, collect());
            $placements = $versionPlacements->keyBy('purpose');

            /** @var QuizPlacement|null $pretest */
            $pretest = $placements->get(CourseAssessmentPolicy::PRETEST);
            /** @var QuizPlacement|null $posttest */
            $posttest = $placements->get(CourseAssessmentPolicy::POSTTEST);
            /** @var Collection<int, QuizAttempt> $assignmentAttempts */
            $assignmentAttempts = $attemptsByAssignment->get($assignment->id, collect());

            $baseline = $pretest === null
                ? null
                : $assignmentAttempts->where('learning_item_id', $pretest->learning_item_id)->first();
            $posttests = $posttest === null
                ? collect()
                : $assignmentAttempts->where('learning_item_id', $posttest->learning_item_id)->values();
            $best = $posttests->whereNotNull('score')->max('score');
            /** @var QuizAttempt|null $bestAttempt */
            $bestAttempt = $best === null
                ? null
                : $posttests->first(fn (QuizAttempt $attempt): bool => $attempt->score === $best);
            $baselineScore = $baseline?->score;
            $used = $posttests->count();
            $passed = $posttests->contains(fn (QuizAttempt $attempt): bool => $attempt->passed === true);
            /** @var QuizAttempt|null $latest */
            $latest = $posttests->last();
            $cooldown = $latest !== null && $latest->passed !== true && $latest->submitted_at !== null
                ? $latest->submitted_at->copy()->addHours(CourseAssessmentPolicy::POSTTEST_COOLDOWN_HOURS)
                : null;
            if ($cooldown !== null && $this->clock->now()->greaterThanOrEqualTo($cooldown)) {
                $cooldown = null;
            }

            return [$assignment->id => [
                'baseline_pretest_score' => $baselineScore,
                'best_posttest_score' => $best,
                'learning_gain' => $baselineScore !== null && $best !== null ? $best - $baselineScore : null,
                'pretest_submitted_at' => $baseline?->submitted_at?->toIso8601String(),
                'best_posttest_submitted_at' => $bestAttempt?->submitted_at?->toIso8601String(),
                'posttest_attempts_used' => $used,
                'posttest_attempts_remaining' => max(0, CourseAssessmentPolicy::POSTTEST_MAX_SUBMISSIONS - $used),
                'cooldown_until' => $cooldown?->toIso8601String(),
                'posttest_passed' => $passed,
                'attempts_exhausted' => ! $passed && $used >= CourseAssessmentPolicy::POSTTEST_MAX_SUBMISSIONS,
            ]];
        })->all();
    }
}
