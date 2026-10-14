<?php

namespace App\Services;

use App\Models\CourseAssignment;
use App\Models\CourseCaseStudyContent;
use App\Models\CourseCaseStudyDecision;
use App\Models\CourseCaseStudySubmission;
use App\Models\LearningItem;
use App\Models\User;
use App\Support\Audit\Audit;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CourseCaseStudySubmissionService
{
    public function __construct(
        private readonly CourseRuntimeAccessService $runtime,
        private readonly CourseSequentialAccessService $sequential,
        private readonly CourseCompletionService $completion,
    ) {}

    /** @return array<string, mixed> */
    public function projection(User $learner, CourseAssignment $assignment, int $itemId): array
    {
        $this->runtime->assertReadable($learner, $assignment);
        [$item, $content] = $this->context($assignment, $itemId, true);
        $submission = $this->submission($assignment, $itemId);

        if ($submission !== null) {
            return $this->reviewProjection($submission, $item, $content);
        }

        return [
            'state' => 'ready',
            'item' => [
                'id' => $item->id,
                'title' => $item->title,
                'estimated_duration_seconds' => $item->estimated_duration_seconds,
                'instructions' => $content->instructions,
            ],
            'scenes' => $content->scenes->map(fn ($scene): array => [
                'id' => $scene->id,
                'position' => $scene->position,
                'situation' => $scene->situation,
                'options' => $scene->options->map(fn ($option): array => [
                    'id' => $option->id,
                    'position' => $option->position,
                    'option_text' => $option->option_text,
                ])->values()->all(),
            ])->values()->all(),
        ];
    }

    /**
     * @param  array<int, array{scene_id: int, selected_option_id: int}>  $decisions
     * @return array<string, mixed>
     */
    public function submit(User $learner, CourseAssignment $assignment, int $itemId, array $decisions): array
    {
        try {
            return DB::transaction(function () use ($learner, $assignment, $itemId, $decisions): array {
                $locked = CourseAssignment::query()->whereKey($assignment->id)->lockForUpdate()->firstOrFail();
                $this->runtime->assertReadable($learner, $locked);

                $existing = $this->submission($locked, $itemId);
                if ($existing !== null) {
                    return $this->review($learner, $locked, $itemId);
                }

                $this->runtime->assertMutable($learner, $locked);
                [$item, $content] = $this->context($locked, $itemId);
                $selected = $this->validateDecisionSet($content, $decisions);
                $score = (int) round($selected->sum(fn ($option): int => match ($option->quality) {
                    'best' => 100,
                    'acceptable' => 60,
                    'poor' => 0,
                    default => throw ValidationException::withMessages(['decisions' => 'Graph Case Study tidak valid.']),
                }) / $content->scenes->count());
                $completedAt = now();
                $submission = CourseCaseStudySubmission::forceCreate([
                    'tenant_id' => $locked->tenant_id,
                    'user_id' => $learner->id,
                    'course_assignment_id' => $locked->id,
                    'course_version_id' => $locked->course_version_id,
                    'learning_item_id' => $item->id,
                    'score' => $score,
                    'submitted_at' => $completedAt,
                    'completed_at' => $completedAt,
                ]);

                foreach ($content->scenes as $scene) {
                    CourseCaseStudyDecision::forceCreate([
                        'submission_id' => $submission->id,
                        'scene_id' => $scene->id,
                        'selected_option_id' => $selected->get($scene->id)->id,
                    ]);
                }

                $this->completion->completeSubmittedCaseStudyLocked($learner, $locked, $item, $submission);
                Audit::logAs($learner, 'course.case_study_submitted', $submission, [
                    'tenant_id' => $locked->tenant_id,
                    'learner_id' => $learner->id,
                    'course_assignment_id' => $locked->id,
                    'course_version_id' => $locked->course_version_id,
                    'learning_item_id' => $item->id,
                    'submission_id' => $submission->id,
                    'scene_count' => $content->scenes->count(),
                    'score' => $score,
                ]);

                return $this->reviewProjection($submission->fresh('decisions'), $item, $content);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            $canonical = $this->submission($assignment, $itemId);
            if ($canonical === null) {
                throw ValidationException::withMessages(['decisions' => 'Submission bersamaan belum dapat diselesaikan. Silakan coba lagi.']);
            }

            return $this->review($learner, $assignment->fresh(), $itemId);
        }
    }

    /** @return array<string, mixed> */
    public function review(User $learner, CourseAssignment $assignment, int $itemId): array
    {
        $this->runtime->assertReadable($learner, $assignment);
        [$item, $content] = $this->context($assignment, $itemId, true);
        $submission = $this->submission($assignment, $itemId);
        abort_if($submission === null, 404);

        return $this->reviewProjection($submission, $item, $content);
    }

    /** @return array{0: LearningItem, 1: CourseCaseStudyContent} */
    private function context(CourseAssignment $assignment, int $itemId, bool $allowCompleted = false): array
    {
        $state = $this->sequential->itemState($assignment, $itemId);
        abort_if($state === null, 404);
        abort_unless($state['accessible'] || ($allowCompleted && $state['completed']), 403, 'Item Course masih terkunci.');
        /** @var LearningItem $item */
        $item = $state['item'];
        abort_unless($item->type === 'case_study', 422, 'Item Course bukan Case Study.');
        $content = CourseCaseStudyContent::query()
            ->with(['scenes.options'])
            ->where('learning_item_id', $item->id)
            ->firstOrFail();
        abort_if($content->scenes->isEmpty(), 422, 'Graph Case Study tidak valid.');

        return [$item, $content];
    }

    private function submission(CourseAssignment $assignment, int $itemId): ?CourseCaseStudySubmission
    {
        return CourseCaseStudySubmission::query()
            ->with('decisions')
            ->where('course_assignment_id', $assignment->id)
            ->where('learning_item_id', $itemId)
            ->first();
    }

    /**
     * @param  array<int, array{scene_id: int, selected_option_id: int}>  $decisions
     * @return Collection<int, mixed>
     */
    private function validateDecisionSet(CourseCaseStudyContent $content, array $decisions): Collection
    {
        $scenes = $content->scenes->keyBy('id');
        $submitted = collect($decisions)->keyBy(fn (array $decision): int => (int) $decision['scene_id']);
        if ($submitted->count() !== count($decisions)
            || $submitted->keys()->map(fn ($id): int => (int) $id)->sort()->values()->all() !== $scenes->keys()->map(fn ($id): int => (int) $id)->sort()->values()->all()) {
            throw ValidationException::withMessages(['decisions' => 'Keputusan harus tepat satu untuk setiap scene.']);
        }

        return $scenes->mapWithKeys(function ($scene) use ($submitted): array {
            $decision = $submitted->get($scene->id);
            $option = $scene->options->firstWhere('id', (int) $decision['selected_option_id']);
            if ($option === null) {
                throw ValidationException::withMessages(['decisions' => 'Opsi yang dipilih tidak sesuai dengan scene.']);
            }

            return [$scene->id => $option];
        });
    }

    /** @return array<string, mixed> */
    private function reviewProjection(CourseCaseStudySubmission $submission, LearningItem $item, CourseCaseStudyContent $content): array
    {
        $selectedByScene = $submission->decisions->keyBy('scene_id');

        return [
            'state' => 'completed',
            'submission_id' => $submission->id,
            'score' => $submission->score,
            'submitted_at' => $submission->submitted_at?->toIso8601String(),
            'item' => ['id' => $item->id, 'title' => $item->title, 'instructions' => $content->instructions],
            'scenes' => $content->scenes->map(function ($scene) use ($selectedByScene): array {
                $decision = $selectedByScene->get($scene->id);

                return [
                    'id' => $scene->id,
                    'position' => $scene->position,
                    'situation' => $scene->situation,
                    'selected_option_id' => $decision?->selected_option_id,
                    'options' => $scene->options->map(fn ($option): array => [
                        'id' => $option->id,
                        'position' => $option->position,
                        'option_text' => $option->option_text,
                        'quality' => $option->quality,
                        'feedback' => $option->feedback,
                        'best' => $option->quality === 'best',
                        'selected' => $decision?->selected_option_id === $option->id,
                    ])->values()->all(),
                ];
            })->values()->all(),
        ];
    }
}
