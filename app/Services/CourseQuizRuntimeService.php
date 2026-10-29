<?php

namespace App\Services;

use App\Enums\CourseAssignmentStatus;
use App\Models\CourseAssignment;
use App\Models\LearningItem;
use App\Models\QuizAttempt;
use App\Models\QuizPlacement;
use App\Models\User;
use App\Support\Audit\Audit;
use App\Support\Scoring\ScoringCalculator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CourseQuizRuntimeService
{
    public function __construct(
        private readonly CourseRuntimeAccessService $runtime,
        private readonly CourseSequentialAccessService $sequential,
        private readonly CourseAssignmentLifecycleService $lifecycle,
        private readonly CourseCompletionService $completion,
        private readonly ScoringCalculator $calculator,
        private readonly CourseAssessmentPolicy $assessmentPolicy,
        private readonly CourseLearningGainProjection $learningGain,
    ) {}

    /** @return array<string, mixed> */
    public function state(User $learner, CourseAssignment $assignment, int $itemId): array
    {
        $this->runtime->assertReadable($learner, $assignment);
        [$item, $placement] = $this->context($assignment, $itemId, true);
        $completed = $assignment->completions()->where('learning_item_id', $itemId)->exists();
        $passed = $this->attempts($assignment, $itemId)->where('passed', true)->latest('submitted_at')->first();
        $active = $this->attempts($assignment, $itemId)->where('status', 'in_progress')->first();
        $budget = $this->assessmentPolicy->budget($assignment, $itemId, $placement);
        $cooldownUntil = $this->assessmentPolicy->cooldownUntil($assignment, $itemId, $placement);

        $status = match (true) {
            $this->assessmentPolicy->isPretest($placement) && $completed => 'baseline_established',
            $completed || $passed !== null => 'passed',
            $assignment->status === CourseAssignmentStatus::NeedsAttention && $item->is_required => 'needs_attention',
            $active !== null => 'in_progress',
            $cooldownUntil !== null => 'cooldown',
            $budget['remaining'] < 1 => 'failed_retry_unavailable',
            $budget['used'] > 0 => 'failed_retry_available',
            default => 'available',
        };

        return [
            'status' => $status,
            'purpose' => $placement->purpose,
            'instructions' => $placement->learner_instructions,
            'passing_score' => $this->assessmentPolicy->isPretest($placement) ? null : $placement->quiz->passing_score,
            'duration_minutes' => $placement->quiz->duration_minutes,
            'question_count' => $placement->quiz->questions()->count(),
            'attempts_used' => $budget['used'],
            'attempt_limit' => $budget['total'],
            'attempts_remaining' => $budget['remaining'],
            'active_attempt_id' => $active?->id,
            'passed_attempt_id' => $passed?->id,
            'cooldown_until' => $cooldownUntil?->toIso8601String(),
            'assessment' => $this->learningGain->forAssignment($assignment),
        ];
    }

    /** @return array<string, mixed> */
    public function start(User $learner, CourseAssignment $assignment, int $itemId): array
    {
        try {
            $result = DB::transaction(function () use ($learner, $assignment, $itemId): array {
                $locked = CourseAssignment::query()->whereKey($assignment->id)->lockForUpdate()->firstOrFail();
                $this->runtime->assertMutable($learner, $locked);
                abort_if($locked->status === CourseAssignmentStatus::NeedsAttention, 422, 'Quiz memerlukan tambahan attempt dari Admin Organisasi.');
                [$item, $placement] = $this->context($locked, $itemId);
                abort_if(
                    $locked->completions()->where('learning_item_id', $itemId)->exists(),
                    422,
                    $this->assessmentPolicy->isPretest($placement) ? 'Baseline Pretest sudah ditetapkan.' : 'Quiz ini sudah lulus.',
                );

                $active = $this->attempts($locked, $itemId)->where('status', 'in_progress')->lockForUpdate()->first();
                if ($active !== null && ! $this->expired($active)) {
                    return ['attempt' => $active, 'error' => null];
                }
                if ($active !== null) {
                    $this->expire($active, $locked, $item, $placement);
                }

                $cooldownUntil = $this->assessmentPolicy->cooldownUntil($locked, $itemId, $placement);
                if ($cooldownUntil !== null) {
                    return ['attempt' => null, 'error' => 'Posttest dapat dicoba kembali setelah '.$cooldownUntil->toIso8601String().'.'];
                }

                $budget = $this->assessmentPolicy->budget($locked, $itemId, $placement);
                if ($budget['remaining'] < 1) {
                    $this->markNeedsAttentionIfRequired($locked, $item);

                    return ['attempt' => null, 'error' => 'Batas attempt Quiz telah habis.'];
                }

                $questions = $placement->quiz->questions()->get();
                abort_if($questions->isEmpty(), 422, 'Quiz belum memiliki pertanyaan.');
                $questionOrder = $questions->pluck('id')->shuffle()->values()->all();
                $optionOrders = [];
                foreach ($questions as $question) {
                    $indices = range(0, count($question->options) - 1);
                    shuffle($indices);
                    $optionOrders[$question->id] = $indices;
                }
                $startedAt = now();
                $attempt = QuizAttempt::forceCreate([
                    'quiz_id' => $placement->quiz_id,
                    'user_id' => $learner->id,
                    'tenant_id' => $locked->tenant_id,
                    'course_assignment_id' => $locked->id,
                    'learning_item_id' => $item->id,
                    'attempt_number' => $this->attempts($locked, $itemId)->count() + 1,
                    'status' => 'in_progress',
                    'started_at' => $startedAt,
                    'deadline_at' => $placement->quiz->duration_minutes
                        ? $startedAt->copy()->addMinutes($placement->quiz->duration_minutes)
                        : null,
                    'question_order' => $questionOrder,
                    'option_orders' => $optionOrders,
                ]);
                $this->lifecycle->start($locked);
                Audit::logAs($learner, 'course.quiz_started', $attempt, [
                    'course_assignment_id' => $locked->id,
                    'learning_item_id' => $item->id,
                    'attempt_number' => $attempt->attempt_number,
                ]);

                return ['attempt' => $attempt, 'error' => null];
            }, 3);
        } catch (UniqueConstraintViolationException) {
            $active = $this->attempts($assignment, $itemId)->where('status', 'in_progress')->first();
            if ($active === null) {
                throw ValidationException::withMessages(['attempt' => 'Attempt Quiz tidak dapat dibuat bersamaan. Silakan coba lagi.']);
            }
            $result = ['attempt' => $active, 'error' => null];
        }

        if (! $result['attempt'] instanceof QuizAttempt) {
            throw ValidationException::withMessages(['attempt' => $result['error']]);
        }

        return $this->attemptPayload($learner, $assignment, $itemId, $result['attempt']);
    }

    /** @return array<string, mixed> */
    public function attemptPayload(User $learner, CourseAssignment $assignment, int $itemId, QuizAttempt $attempt): array
    {
        $this->runtime->assertMutable($learner, $assignment);
        $this->assertAttemptLink($learner, $assignment, $itemId, $attempt);
        abort_unless($attempt->status === 'in_progress', 422, 'Attempt ini sudah diselesaikan.');
        abort_if($this->expired($attempt), 422, 'Attempt sudah kedaluwarsa. Mulai ulang untuk melanjutkan.');

        $questions = $attempt->quiz->questions->keyBy('id');
        $projection = [];
        foreach ($attempt->question_order ?? [] as $position => $questionId) {
            $question = $questions->get($questionId);
            if ($question === null) {
                continue;
            }
            $options = collect($attempt->option_orders[$questionId] ?? [])
                ->map(fn (int $originalIndex): mixed => $question->options[$originalIndex] ?? null)
                ->filter(fn (mixed $option): bool => $option !== null)
                ->values()->all();
            $projection[] = [
                'id' => $question->id,
                'position' => $position + 1,
                'question' => $question->question,
                'options' => $options,
                'answer' => $attempt->answers[$question->id] ?? null,
            ];
        }

        return [
            'attempt_id' => $attempt->id,
            'attempt_number' => $attempt->attempt_number,
            'started_at' => $attempt->started_at?->toIso8601String(),
            'deadline_at' => $attempt->deadline_at?->toIso8601String(),
            'questions' => $projection,
        ];
    }

    /** @param array<int|string, mixed> $answers
     * @return array<string, mixed>
     */
    public function submit(User $learner, CourseAssignment $assignment, int $itemId, QuizAttempt $attempt, array $answers): array
    {
        return DB::transaction(function () use ($learner, $assignment, $itemId, $attempt, $answers): array {
            $lockedAssignment = CourseAssignment::query()->whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            $this->runtime->assertReadable($learner, $lockedAssignment);
            $lockedAttempt = QuizAttempt::query()->whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            $this->assertAttemptLink($learner, $lockedAssignment, $itemId, $lockedAttempt);
            if ($lockedAttempt->status !== 'in_progress') {
                return $this->terminalResult($lockedAssignment, $lockedAttempt);
            }
            $this->runtime->assertMutable($learner, $lockedAssignment);
            [$item, $placement] = $this->context($lockedAssignment, $itemId, true);

            if ($this->expired($lockedAttempt)) {
                $this->expire($lockedAttempt, $lockedAssignment, $item, $placement);

                return $this->terminalResult($lockedAssignment, $lockedAttempt->fresh());
            }

            $questions = $lockedAttempt->quiz->questions()->get();
            $scoring = $this->calculator->quiz(
                $questions,
                $answers,
                $lockedAttempt->option_orders ?? [],
                $lockedAttempt->quiz->passing_score,
            );
            $lockedAttempt->forceFill([
                'status' => 'submitted',
                'submitted_at' => now(),
                'answers' => $answers,
                'score' => $scoring['score'],
                'passed' => $scoring['passed'],
            ])->save();

            if ($this->assessmentPolicy->isPretest($placement)) {
                $this->completion->completeSubmittedPretestLocked($learner, $lockedAssignment, $item, $lockedAttempt);
            } elseif ($scoring['passed']) {
                $this->completion->completePassedQuizLocked($learner, $lockedAssignment, $item, $lockedAttempt);
            } else {
                $this->markNeedsAttentionIfRequired($lockedAssignment, $item, $placement);
            }
            Audit::logAs($learner, 'course.quiz_submitted', $lockedAttempt, [
                'course_assignment_id' => $lockedAssignment->id,
                'learning_item_id' => $item->id,
                'score' => $scoring['score'],
                'passed' => $scoring['passed'],
            ]);

            return $this->terminalResult($lockedAssignment->fresh(), $lockedAttempt);
        }, 3);
    }

    /** @return array<string, mixed> */
    public function review(User $learner, CourseAssignment $assignment, int $itemId, QuizAttempt $attempt): array
    {
        $this->runtime->assertReadable($learner, $assignment);
        $this->assertAttemptLink($learner, $assignment, $itemId, $attempt);
        abort_unless($attempt->status === 'submitted' && $attempt->passed === true, 403, 'Review jawaban hanya tersedia setelah lulus.');
        $questions = $attempt->quiz->questions->keyBy('id');
        $review = [];
        foreach ($attempt->question_order ?? [] as $questionId) {
            $question = $questions->get($questionId);
            if ($question === null) {
                continue;
            }
            $optionOrder = $attempt->option_orders[$questionId] ?? [];
            $displayedAnswer = $attempt->answers[$questionId] ?? null;
            $originalAnswer = $displayedAnswer !== null && isset($optionOrder[$displayedAnswer])
                ? $optionOrder[$displayedAnswer]
                : null;
            $review[] = [
                'question' => $question->question,
                'options' => $question->options,
                'submitted_answer_index' => $originalAnswer,
                'correct_index' => $question->correct_index,
                'correct' => $originalAnswer === $question->correct_index,
                'explanation' => $question->explanation,
            ];
        }

        return ['attempt_id' => $attempt->id, 'score' => $attempt->score, 'passed' => true, 'questions' => $review];
    }

    /** @return array{0: LearningItem, 1: QuizPlacement} */
    private function context(CourseAssignment $assignment, int $itemId, bool $allowCompleted = false): array
    {
        $state = $this->sequential->itemState($assignment, $itemId);
        abort_if($state === null, 404);
        abort_unless($state['accessible'] || ($allowCompleted && $state['completed']), 403, 'Item Course masih terkunci.');
        /** @var LearningItem $item */
        $item = $state['item'];
        abort_unless($item->type === 'quiz', 422, 'Item Course bukan Quiz.');
        $placement = QuizPlacement::query()->with('quiz.questions')->where('learning_item_id', $item->id)->firstOrFail();
        abort_unless($placement->quiz->course_version_id === $assignment->course_version_id, 422, 'Quiz tidak sesuai Course Version yang ditugaskan.');

        return [$item, $placement];
    }

    private function assertAttemptLink(User $learner, CourseAssignment $assignment, int $itemId, QuizAttempt $attempt): void
    {
        abort_unless(
            $attempt->course_assignment_id === $assignment->id
            && $attempt->learning_item_id === $itemId
            && $attempt->user_id === $learner->id
            && $attempt->tenant_id === $learner->tenant_id,
            403,
            'Attempt Quiz tidak dapat diakses.',
        );
    }

    private function attempts(CourseAssignment $assignment, int $itemId)
    {
        return QuizAttempt::query()
            ->where('course_assignment_id', $assignment->id)
            ->where('learning_item_id', $itemId);
    }

    private function expired(QuizAttempt $attempt): bool
    {
        return $attempt->deadline_at !== null && now()->greaterThan($attempt->deadline_at);
    }

    private function expire(QuizAttempt $attempt, CourseAssignment $assignment, LearningItem $item, QuizPlacement $placement): void
    {
        $attempt->forceFill(['status' => 'expired', 'submitted_at' => now(), 'score' => null, 'passed' => false, 'answers' => null])->save();
        if (! $this->assessmentPolicy->isAwarenessAssessment($placement)) {
            $this->markNeedsAttentionIfRequired($assignment, $item, $placement);
        }
        Audit::logAs($assignment->learner, 'course.quiz_expired', $attempt, [
            'course_assignment_id' => $assignment->id,
            'learning_item_id' => $item->id,
        ]);
    }

    private function markNeedsAttentionIfRequired(CourseAssignment $assignment, LearningItem $item, ?QuizPlacement $placement = null): void
    {
        if (! $item->is_required || $assignment->status === CourseAssignmentStatus::NeedsAttention) {
            return;
        }
        $placement ??= QuizPlacement::query()->where('learning_item_id', $item->id)->firstOrFail();
        if ($this->assessmentPolicy->isPretest($placement)
            || $this->assessmentPolicy->budget($assignment, $item->id, $placement)['remaining'] > 0) {
            return;
        }
        $assignment->forceFill(['status' => CourseAssignmentStatus::NeedsAttention])->save();
        Audit::logAs($assignment->learner, 'course.quiz_needs_attention', $assignment, ['learning_item_id' => $item->id]);
    }

    /** @return array<string, mixed> */
    private function terminalResult(CourseAssignment $assignment, QuizAttempt $attempt): array
    {
        $placement = QuizPlacement::query()->where('learning_item_id', $attempt->learning_item_id)->firstOrFail();
        $budget = $this->assessmentPolicy->budget($assignment, (int) $attempt->learning_item_id, $placement);
        $cooldownUntil = $this->assessmentPolicy->cooldownUntil($assignment, (int) $attempt->learning_item_id, $placement);
        $awareness = $this->learningGain->forAssignment($assignment);

        return [
            'attempt_id' => $attempt->id,
            'status' => $attempt->status,
            'score' => $attempt->score,
            'passed' => $attempt->passed === true,
            'attempts_used' => $budget['used'],
            'attempt_limit' => $budget['total'],
            'attempts_remaining' => $budget['remaining'],
            'assignment_status' => $assignment->status->value,
            'review_allowed' => $attempt->status === 'submitted' && $attempt->passed === true,
            'cooldown_until' => $cooldownUntil?->toIso8601String(),
            'assessment' => $awareness,
            'message' => $this->assessmentPolicy->isPretest($placement) && $attempt->status === 'submitted'
                ? 'Baseline Pretest telah ditetapkan. Anda dapat melanjutkan pembelajaran.'
                : ($attempt->passed
                    ? 'Quiz lulus. Item Course telah selesai.'
                    : ($assignment->status === CourseAssignmentStatus::NeedsAttention
                    ? 'Batas attempt telah habis. Hubungi Admin Organisasi untuk bantuan.'
                    : ($cooldownUntil !== null
                        ? 'Posttest belum lulus. Percobaan berikutnya tersedia setelah masa tunggu.'
                        : 'Quiz belum lulus. Anda dapat mencoba kembali.'))),
        ];
    }
}
