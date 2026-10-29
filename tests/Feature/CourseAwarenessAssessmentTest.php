<?php

use App\Enums\CourseAssignmentStatus;
use App\Enums\UserRole;
use App\Models\ArticleContent;
use App\Models\Course;
use App\Models\CourseCertificate;
use App\Models\CourseItemCompletion;
use App\Models\CourseModule;
use App\Models\CourseQuizAttemptGrant;
use App\Models\CourseVersion;
use App\Models\LearningItem;
use App\Models\Package;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\QuizPlacement;
use App\Models\QuizQuestion;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CourseAssignmentService;
use App\Services\CourseLearningGainProjection;
use App\Services\CourseSequentialAccessService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

function courseAwarenessAssessmentFixture(): array
{
    $tenant = Tenant::factory()->create();
    $platform = User::factory()->superAdmin()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::User]);
    $package = Package::create([
        'name' => 'Awareness Assessment', 'slug' => 'awareness-assessment-'.uniqid(), 'price_monthly' => 100,
        'max_users' => 100, 'features' => ['training'], 'includes_all_modules' => false,
        'is_active' => true, 'is_free' => false,
    ]);
    Subscription::create([
        'tenant_id' => $tenant->id, 'package_id' => $package->id, 'kind' => 'standard',
        'status' => 'active', 'started_at' => now()->subMinute(), 'ends_at' => now()->addDay(),
    ]);
    $course = Course::forceCreate(['code' => 'awareness-assessment-'.uniqid(), 'created_by' => $platform->id]);
    $version = CourseVersion::forceCreate([
        'course_id' => $course->id, 'version_number' => 1, 'state' => 'draft',
        'title' => 'Awareness Assessment', 'learning_objectives' => ['Mengukur learning gain'], 'created_by' => $platform->id,
    ]);
    $module = CourseModule::forceCreate(['course_version_id' => $version->id, 'title' => 'Awareness', 'position' => 1]);

    [$pretestItem, $pretest, $pretestQuestions, $article, $posttestItem, $posttest, $posttestQuestions] = DB::transaction(
        function () use ($module, $version): array {
            $makeQuiz = function (string $purpose, int $position, int $passingScore) use ($module, $version): array {
                $item = LearningItem::forceCreate([
                    'course_module_id' => $module->id, 'type' => 'quiz', 'title' => ucfirst($purpose),
                    'position' => $position, 'is_required' => true,
                ]);
                $quiz = Quiz::forceCreate([
                    'training_module_id' => null, 'course_version_id' => $version->id, 'purpose' => null,
                    'title' => ucfirst($purpose), 'passing_score' => $passingScore, 'duration_minutes' => 15, 'is_active' => true,
                ]);
                QuizPlacement::forceCreate([
                    'learning_item_id' => $item->id, 'quiz_id' => $quiz->id, 'purpose' => $purpose,
                    'base_attempt_limit' => 99, 'learner_instructions' => 'Jawab berdasarkan pemahaman Anda.',
                ]);
                $questions = collect(range(1, 4))->map(fn (int $number) => QuizQuestion::forceCreate([
                    'quiz_id' => $quiz->id, 'position' => $number, 'question' => "Pertanyaan {$number}?",
                    'options' => ['Salah', 'Benar'], 'correct_index' => 1, 'explanation' => 'Jawaban kedua benar.',
                ]));

                return [$item, $quiz, $questions];
            };

            [$pretestItem, $pretest, $pretestQuestions] = $makeQuiz('pretest', 1, 100);
            $article = LearningItem::forceCreate([
                'course_module_id' => $module->id, 'type' => 'article', 'title' => 'Materi Rahasia',
                'position' => 2, 'is_required' => true,
            ]);
            ArticleContent::forceCreate(['learning_item_id' => $article->id, 'content_html' => '<p>PROTECTED-AWARENESS-CONTENT</p>']);
            [$posttestItem, $posttest, $posttestQuestions] = $makeQuiz('posttest', 3, 75);
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
            DB::statement('SET CONSTRAINTS ALL DEFERRED');

            return [$pretestItem, $pretest, $pretestQuestions, $article, $posttestItem, $posttest, $posttestQuestions];
        },
    );

    $version->forceFill(['state' => 'published', 'published_by' => $platform->id, 'published_at' => now()])->save();
    $course->forceFill(['current_published_version_id' => $version->id])->save();
    $package->courses()->attach($course->id, ['created_by' => $platform->id, 'created_at' => now()]);
    $assignment = app(CourseAssignmentService::class)->create($admin, $learner->id, $course->id);

    return compact(
        'tenant', 'platform', 'admin', 'learner', 'package', 'course', 'version', 'module', 'pretestItem',
        'pretest', 'pretestQuestions', 'article', 'posttestItem', 'posttest', 'posttestQuestions', 'assignment',
    );
}

function awarenessAttemptAnswers(QuizAttempt $attempt, iterable $questions, int $correctCount): array
{
    $answers = [];
    foreach ($questions as $index => $question) {
        $correct = array_search($question->correct_index, $attempt->option_orders[$question->id], true);
        $answers[$question->id] = $index < $correctCount ? $correct : ($correct === 0 ? 1 : 0);
    }

    return $answers;
}

function startAwarenessQuiz($test, array $fixture, string $itemKey): QuizAttempt
{
    $response = $test->actingAs($fixture['learner'])->postJson(
        route('user.courses.items.quiz.start', [$fixture['assignment'], $fixture[$itemKey]->id]),
    )->assertOk();

    return QuizAttempt::findOrFail($response->json('attempt_id'));
}

function submitAwarenessQuiz($test, array $fixture, string $itemKey, string $questionsKey, QuizAttempt $attempt, int $correctCount)
{
    return $test->actingAs($fixture['learner'])->postJson(
        route('user.courses.items.quiz.submit', [$fixture['assignment'], $fixture[$itemKey]->id, $attempt]),
        ['answers' => awarenessAttemptAnswers($attempt, $fixture[$questionsKey], $correctCount)],
    );
}

function unlockAwarenessPosttest($test, array $fixture, int $baselineCorrect = 0): void
{
    $pretest = startAwarenessQuiz($test, $fixture, 'pretestItem');
    submitAwarenessQuiz($test, $fixture, 'pretestItem', 'pretestQuestions', $pretest, $baselineCorrect)->assertOk();
    $test->actingAs($fixture['learner'])->post(
        route('user.courses.items.complete', [$fixture['assignment'], $fixture['article']->id]),
    )->assertRedirect();
}

test('submitted low and zero Pretest establishes one baseline and unlocks protected content without falsifying pass', function () {
    $fixture = courseAwarenessAssessmentFixture();
    $articleRoute = route('user.courses.items.show', [$fixture['assignment'], $fixture['article']->id]);
    $blocked = $this->actingAs($fixture['learner'])->get($articleRoute)->assertForbidden();
    expect($blocked->getContent())->not->toContain('PROTECTED-AWARENESS-CONTENT');

    $attempt = startAwarenessQuiz($this, $fixture, 'pretestItem');
    $result = submitAwarenessQuiz($this, $fixture, 'pretestItem', 'pretestQuestions', $attempt, 0)
        ->assertOk()->assertJsonPath('passed', false)->json();

    expect($result['score'])->toBe(0)
        ->and($result['message'])->toContain('Baseline Pretest')
        ->and($attempt->fresh()->passed)->toBeFalse()
        ->and($fixture['assignment']->completions()->where('learning_item_id', $fixture['pretestItem']->id)->exists())->toBeTrue()
        ->and(app(CourseSequentialAccessService::class)->itemState($fixture['assignment']->fresh(), $fixture['article']->id)['accessible'])->toBeTrue();
    $this->actingAs($fixture['learner'])->get($articleRoute)->assertOk()->assertSee('PROTECTED-AWARENESS-CONTENT', false);
    $this->actingAs($fixture['learner'])->get(
        route('user.courses.items.show', [$fixture['assignment'], $fixture['pretestItem']->id]),
    )->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('runtime.requested_item.quiz.status', 'baseline_established')
        ->where('runtime.requested_item.quiz.passing_score', null)
        ->where('runtime.awareness_assessment.baseline_pretest_score', 0)
        ->where('runtime.awareness_assessment.best_posttest_score', null));
    $this->actingAs($fixture['learner'])->postJson(
        route('user.courses.items.quiz.start', [$fixture['assignment'], $fixture['pretestItem']->id]),
    )->assertUnprocessable();

    $projection = app(CourseLearningGainProjection::class)->forAssignment($fixture['assignment']->fresh());
    expect($projection['baseline_pretest_score'])->toBe(0)
        ->and($projection['best_posttest_score'])->toBeNull()
        ->and($projection['learning_gain'])->toBeNull();
});

test('expired Pretest is preserved without baseline or unlock and permits a replacement attempt', function () {
    $fixture = courseAwarenessAssessmentFixture();
    $expired = startAwarenessQuiz($this, $fixture, 'pretestItem');
    $expired->forceFill(['deadline_at' => now()->subSecond()])->save();

    $replacement = startAwarenessQuiz($this, $fixture, 'pretestItem');
    expect($expired->fresh()->status)->toBe('expired')
        ->and($expired->fresh()->score)->toBeNull()
        ->and($replacement->id)->not->toBe($expired->id)
        ->and($replacement->attempt_number)->toBe(2)
        ->and($fixture['assignment']->completions()->where('learning_item_id', $fixture['pretestItem']->id)->exists())->toBeFalse()
        ->and(app(CourseSequentialAccessService::class)->itemState($fixture['assignment']->fresh(), $fixture['article']->id)['accessible'])->toBeFalse();
});

test('Posttest enforces cooldown three submissions exhaustion and absolute grant denial', function () {
    $fixture = courseAwarenessAssessmentFixture();
    unlockAwarenessPosttest($this, $fixture);
    $clock = now();

    foreach ([1, 2, 3] as $number) {
        $attempt = startAwarenessQuiz($this, $fixture, 'posttestItem');
        $result = submitAwarenessQuiz($this, $fixture, 'posttestItem', 'posttestQuestions', $attempt, 0)->assertOk()->json();
        expect($result['passed'])->toBeFalse()
            ->and($result['attempts_used'])->toBe($number)
            ->and($result['attempt_limit'])->toBe(3);
        if ($number < 3) {
            expect($result['cooldown_until'])->not->toBeNull();
            $this->actingAs($fixture['learner'])->get(
                route('user.courses.items.show', [$fixture['assignment'], $fixture['posttestItem']->id]),
            )->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
                ->where('runtime.requested_item.quiz.status', 'cooldown')
                ->where('runtime.requested_item.quiz.attempts_used', $number)
                ->where('runtime.requested_item.quiz.attempt_limit', 3)
                ->where('runtime.requested_item.quiz.cooldown_until', fn ($value) => is_string($value)));
            $this->actingAs($fixture['learner'])->postJson(
                route('user.courses.items.quiz.start', [$fixture['assignment'], $fixture['posttestItem']->id]),
            )->assertUnprocessable();
            $clock = $clock->copy()->addHours(2)->addSecond();
            Carbon::setTestNow($clock);
        }
    }

    expect($fixture['assignment']->fresh()->status)->toBe(CourseAssignmentStatus::NeedsAttention)
        ->and($fixture['assignment']->fresh()->completed_at)->toBeNull()
        ->and(CourseCertificate::where('course_assignment_id', $fixture['assignment']->id)->exists())->toBeFalse();
    $this->actingAs($fixture['learner'])->postJson(
        route('user.courses.items.quiz.start', [$fixture['assignment'], $fixture['posttestItem']->id]),
    )->assertUnprocessable();
    $this->actingAs($fixture['admin'])->post(
        route('tenant.course-assignments.quiz-attempt-grants.store', [$fixture['assignment'], $fixture['posttestItem']->id]),
        ['reason' => 'Tidak boleh melewati maksimum Awareness.'],
    )->assertUnprocessable();
    expect(CourseQuizAttemptGrant::where('course_assignment_id', $fixture['assignment']->id)->exists())->toBeFalse();

    $projection = app(CourseLearningGainProjection::class)->forAssignment($fixture['assignment']->fresh());
    expect($projection['best_posttest_score'])->toBe(0)
        ->and($projection['learning_gain'])->toBe(0)
        ->and($projection['posttest_attempts_used'])->toBe(3)
        ->and($projection['attempts_exhausted'])->toBeTrue();
});

test('Posttest pass on attempt one two or three completes the Course and retains the best score', function (int $passingAttempt) {
    $fixture = courseAwarenessAssessmentFixture();
    unlockAwarenessPosttest($this, $fixture, baselineCorrect: 1);
    $clock = now();

    for ($number = 1; $number <= $passingAttempt; $number++) {
        $attempt = startAwarenessQuiz($this, $fixture, 'posttestItem');
        $correct = $number === $passingAttempt ? 4 : 1;
        $result = submitAwarenessQuiz($this, $fixture, 'posttestItem', 'posttestQuestions', $attempt, $correct)->assertOk()->json();
        if ($number < $passingAttempt) {
            expect($result['passed'])->toBeFalse();
            $clock = $clock->copy()->addHours(2)->addSecond();
            Carbon::setTestNow($clock);
        }
    }

    expect($result['passed'])->toBeTrue()
        ->and($fixture['assignment']->fresh()->status)->toBe(CourseAssignmentStatus::Completed)
        ->and(CourseItemCompletion::where('course_assignment_id', $fixture['assignment']->id)->count())->toBe(3)
        ->and(CourseCertificate::where('course_assignment_id', $fixture['assignment']->id)->exists())->toBeTrue();
    $projection = app(CourseLearningGainProjection::class)->forAssignment($fixture['assignment']->fresh());
    expect($projection['best_posttest_score'])->toBe(100)
        ->and($projection['baseline_pretest_score'])->toBe(25)
        ->and($projection['learning_gain'])->toBe(75)
        ->and($projection['posttest_passed'])->toBeTrue();
})->with([1, 2, 3]);

test('Learning Gain preserves zero and negative percentage-point values', function (int $baselineCorrect, int $posttestCorrect, int $gain) {
    $fixture = courseAwarenessAssessmentFixture();
    unlockAwarenessPosttest($this, $fixture, $baselineCorrect);
    $posttest = startAwarenessQuiz($this, $fixture, 'posttestItem');
    submitAwarenessQuiz($this, $fixture, 'posttestItem', 'posttestQuestions', $posttest, $posttestCorrect)->assertOk();

    $projection = app(CourseLearningGainProjection::class)->forAssignment($fixture['assignment']->fresh());
    expect($projection['baseline_pretest_score'])->toBe($baselineCorrect * 25)
        ->and($projection['best_posttest_score'])->toBe($posttestCorrect * 25)
        ->and($projection['learning_gain'])->toBe($gain);
})->with([
    'zero gain' => [4, 4, 0],
    'negative gain' => [4, 3, -25],
]);

test('awareness assessment rejects forged authority fields IDOR and database invariant bypasses', function () {
    $fixture = courseAwarenessAssessmentFixture();
    $foreign = courseAwarenessAssessmentFixture();
    $otherLearner = User::factory()->create(['tenant_id' => $fixture['tenant']->id, 'role' => UserRole::User]);

    $route = route('user.courses.items.quiz.start', [$fixture['assignment'], $fixture['pretestItem']->id]);
    $this->actingAs($otherLearner)->postJson($route)->assertForbidden();
    $this->actingAs($foreign['learner'])->postJson($route)->assertForbidden();
    $this->actingAs($fixture['learner'])->postJson($route, [
        'purpose' => 'knowledge_check', 'score' => 100, 'baseline' => 100,
        'best_posttest_score' => 100, 'learning_gain' => 100, 'cooldown_until' => now()->subDay()->toIso8601String(),
    ])->assertUnprocessable();

    $attempt = startAwarenessQuiz($this, $fixture, 'pretestItem');
    submitAwarenessQuiz($this, $fixture, 'pretestItem', 'pretestQuestions', $attempt, 0)->assertOk();
    expect(fn () => QuizAttempt::forceCreate([
        'quiz_id' => $fixture['pretest']->id, 'user_id' => $fixture['learner']->id, 'tenant_id' => $fixture['tenant']->id,
        'course_assignment_id' => $fixture['assignment']->id, 'learning_item_id' => $fixture['pretestItem']->id,
        'attempt_number' => 2, 'status' => 'submitted', 'started_at' => now(), 'submitted_at' => now(),
        'score' => 100, 'passed' => true, 'answers' => [], 'question_order' => [], 'option_orders' => [],
    ]))->toThrow(QueryException::class);
    expect(fn () => $attempt->fresh()->forceFill(['score' => 100])->save())->toThrow(QueryException::class);
});
