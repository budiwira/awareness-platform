<?php

use App\Enums\AwarenessProgramCompletionPolicy;
use App\Enums\AwarenessProgramStatus;
use App\Enums\AwarenessProgramTargetType;
use App\Enums\CourseAssignmentStatus;
use App\Enums\UserRole;
use App\Models\ArticleContent;
use App\Models\AwarenessProgram;
use App\Models\AwarenessProgramAssignmentResolution;
use App\Models\AwarenessProgramCourse;
use App\Models\AwarenessProgramParticipant;
use App\Models\Course;
use App\Models\CourseCertificate;
use App\Models\CourseItemCompletion;
use App\Models\CourseModule;
use App\Models\CourseQuizAttemptGrant;
use App\Models\CourseVersion;
use App\Models\LearningItem;
use App\Models\ModuleAssignment;
use App\Models\Package;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\QuizPlacement;
use App\Models\QuizQuestion;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TrainingModule;
use App\Models\User;
use App\Services\AwarenessProgramLearnerReadModel;
use App\Services\AwarenessProgramService;
use App\Services\CourseAssignmentLifecycleService;
use App\Services\CourseAssignmentService;
use App\Services\CourseLearningGainProjection;
use App\Services\CourseQuizExhaustionEvidence;
use App\Services\CourseSequentialAccessService;
use App\Services\CourseTargetedRemediationService;
use App\Services\LearningPathAssignmentReadModel;
use App\Services\LearningPathAssignmentService;
use App\Services\LearningPathService;
use App\Services\Reporting\Course\CoursePerformanceReadModel;
use App\Services\Reporting\Course\CourseReportRange;
use App\Services\Reporting\LearningEvidenceReconciliation;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Support\CoursePosttestTestClock;

afterEach(function (): void {
    Carbon::setTestNow();
});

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

test('tenant report exposes learning evidence without assessment secrets or runtime grants', function () {
    $fixture = courseAwarenessAssessmentFixture();
    unlockAwarenessPosttest($this, $fixture, 2);

    $posttest = startAwarenessQuiz($this, $fixture, 'posttestItem');
    submitAwarenessQuiz($this, $fixture, 'posttestItem', 'posttestQuestions', $posttest, 4)
        ->assertOk()
        ->assertJsonPath('score', 100)
        ->assertJsonPath('passed', true);

    $response = $this->actingAs($fixture['admin'])->get(route('tenant.reports'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('report.learning_evidence.course.average_pretest', 50)
            ->where('report.learning_evidence.course.average_best_posttest', 100)
            ->where('report.learning_evidence.course.average_learning_gain', 50));

    foreach ([
        'Pertanyaan 1?',
        'Jawaban kedua benar.',
        'Jawab berdasarkan pemahaman Anda.',
        'correct_index',
        'option_orders',
        'course_quiz_attempt_grants',
    ] as $secret) {
        $response->assertDontSee($secret, false);
    }
});

test('platform reporting reconciles authoritative Course states and assessment evidence across tenants on each request', function () {
    $clock = CoursePosttestTestClock::freeze(3);
    $alpha = courseAwarenessAssessmentFixture();
    $alpha['tenant']->forceFill(['name' => 'Alpha Reporting'])->save();
    unlockAwarenessPosttest($this, $alpha, 2);
    $alphaPosttest = startAwarenessQuiz($this, $alpha, 'posttestItem');
    submitAwarenessQuiz($this, $alpha, 'posttestItem', 'posttestQuestions', $alphaPosttest, 4)->assertOk();

    $assignedLearner = User::factory()->create(['tenant_id' => $alpha['tenant']->id, 'role' => UserRole::User]);
    app(CourseAssignmentService::class)->create($alpha['admin'], $assignedLearner->id, $alpha['course']->id);
    $progressLearner = User::factory()->create(['tenant_id' => $alpha['tenant']->id, 'role' => UserRole::User]);
    $inProgress = app(CourseAssignmentService::class)->create($alpha['admin'], $progressLearner->id, $alpha['course']->id);
    app(CourseAssignmentLifecycleService::class)->start($inProgress);

    $beta = courseAwarenessAssessmentFixture();
    $beta['tenant']->forceFill(['name' => 'Beta Reporting'])->save();
    unlockAwarenessPosttest($this, $beta, 2);
    for ($attemptNumber = 1; $attemptNumber <= 3; $attemptNumber++) {
        $attempt = startAwarenessQuiz($this, $beta, 'posttestItem');
        submitAwarenessQuiz($this, $beta, 'posttestItem', 'posttestQuestions', $attempt, 1)->assertOk();
        if ($attemptNumber < 3) {
            $clock = $clock->copy()->addHours(2)->addSecond();
            Carbon::setTestNow($clock);
        }
    }
    Carbon::setTestNow();

    expect($beta['assignment']->fresh()->status)->toBe(CourseAssignmentStatus::NeedsAttention);

    $response = $this->actingAs($alpha['platform'])->get(route('platform.reports'))->assertOk();
    $response->assertInertia(fn (AssertableInertia $page) => $page
        ->where('rows.0.name', 'Alpha Reporting')
        ->where('rows.0.course.assigned', 1)
        ->where('rows.0.course.in_progress', 1)
        ->where('rows.0.course.needs_attention', 0)
        ->where('rows.0.course.completed', 1)
        ->where('rows.0.course.average_pretest', 50)
        ->where('rows.0.course.average_best_posttest', 100)
        ->where('rows.0.course.average_learning_gain', 50)
        ->where('rows.1.name', 'Beta Reporting')
        ->where('rows.1.course.assigned', 0)
        ->where('rows.1.course.in_progress', 0)
        ->where('rows.1.course.needs_attention', 1)
        ->where('rows.1.course.completed', 0)
        ->where('rows.1.course.average_pretest', 50)
        ->where('rows.1.course.average_best_posttest', 25)
        ->where('rows.1.course.average_learning_gain', -25)
        ->where('learning_sources.course.assignments', 4)
        ->where('learning_sources.course.average_pretest', 50)
        ->where('learning_sources.course.average_best_posttest', 62.5)
        ->where('learning_sources.course.average_learning_gain', 12.5));

    $newLearner = User::factory()->create(['tenant_id' => $beta['tenant']->id, 'role' => UserRole::User]);
    app(CourseAssignmentService::class)->create($beta['admin'], $newLearner->id, $beta['course']->id);

    $this->actingAs($alpha['platform'])->get(route('platform.reports'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('rows.1.course.assigned', 1)
            ->where('learning_sources.course.assignments', 5));
});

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

test('learning gain batch projection keeps reporting query count constant', function () {
    $first = courseAwarenessAssessmentFixture();
    $second = courseAwarenessAssessmentFixture();
    $assignments = collect([$first['assignment']->fresh(), $second['assignment']->fresh()]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $projections = app(CourseLearningGainProjection::class)->forAssignments($assignments);
    $queryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($projections)->toHaveCount(2)
        ->and($projections[$first['assignment']->id]['baseline_pretest_score'])->toBeNull()
        ->and($projections[$second['assignment']->id]['baseline_pretest_score'])->toBeNull()
        ->and($queryCount)->toBe(2);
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
    $clock = CoursePosttestTestClock::freeze(3);
    $fixture = courseAwarenessAssessmentFixture();
    unlockAwarenessPosttest($this, $fixture);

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

test('exhausted Awareness Posttest propagates non-completion across Course Program Path remediation and reporting', function () {
    $clock = CoursePosttestTestClock::freeze(3);
    $fixture = courseAwarenessAssessmentFixture();
    $programs = app(AwarenessProgramService::class);
    $serverNow = CarbonImmutable::parse(DB::scalar('SELECT CURRENT_TIMESTAMP'));
    $program = AwarenessProgram::forceCreate([
        'tenant_id' => $fixture['tenant']->id,
        'name' => 'Program Contract Awareness',
        'target_type' => AwarenessProgramTargetType::AllLearners->value,
        'completion_policy' => AwarenessProgramCompletionPolicy::AcceptExistingCompletion->value,
        'status' => AwarenessProgramStatus::Draft,
        'start_at' => $serverNow->addHour(),
        'due_at' => $serverNow->addDay(),
        'created_by' => $fixture['admin']->id,
    ]);
    $programCourse = AwarenessProgramCourse::forceCreate([
        'tenant_id' => $fixture['tenant']->id,
        'awareness_program_id' => $program->id,
        'course_id' => $fixture['course']->id,
        'course_version_id' => null,
        'position' => 1,
    ]);
    $participant = AwarenessProgramParticipant::forceCreate([
        'tenant_id' => $fixture['tenant']->id,
        'awareness_program_id' => $program->id,
        'learner_id' => $fixture['learner']->id,
    ]);
    $program->forceFill([
        'status' => AwarenessProgramStatus::Scheduled,
        'scheduled_at' => now(),
        'scheduled_by' => $fixture['admin']->id,
    ])->save();
    $program->forceFill([
        'status' => AwarenessProgramStatus::Active,
        'activated_at' => now(),
    ])->save();
    $programCourse->refresh();
    AwarenessProgramAssignmentResolution::forceCreate([
        'tenant_id' => $fixture['tenant']->id,
        'awareness_program_id' => $program->id,
        'awareness_program_participant_id' => $participant->id,
        'awareness_program_course_id' => $programCourse->id,
        'learner_id' => $fixture['learner']->id,
        'course_id' => $fixture['course']->id,
        'course_version_id' => $fixture['version']->id,
        'course_assignment_id' => $fixture['assignment']->id,
        'outcome' => 'reused',
        'resolved_at' => now(),
    ]);

    $pathService = app(LearningPathService::class);
    $path = $pathService->create($fixture['platform'], [
        'code' => 'awareness-contract-'.uniqid(),
        'name' => 'Path Contract Awareness',
    ]);
    $pathService->syncCourses($fixture['platform'], $path, [[
        'course_id' => $fixture['course']->id,
        'is_required' => true,
    ]]);
    $path = $pathService->activate($fixture['platform'], $path);
    $pathAssignment = app(LearningPathAssignmentService::class)->assign(
        $fixture['admin'],
        $fixture['learner']->id,
        $path->id,
        AwarenessProgramCompletionPolicy::AcceptExistingCompletion,
    );

    unlockAwarenessPosttest($this, $fixture, baselineCorrect: 1);
    $baseline = app(CourseLearningGainProjection::class)->forAssignment($fixture['assignment']->fresh())['baseline_pretest_score'];
    foreach ([1, 2, 3] as $number) {
        $attempt = startAwarenessQuiz($this, $fixture, 'posttestItem');
        submitAwarenessQuiz($this, $fixture, 'posttestItem', 'posttestQuestions', $attempt, 0)->assertOk();
        if ($number < 3) {
            $clock = $clock->copy()->addHours(2)->addSecond();
            Carbon::setTestNow($clock);
        }
    }

    $assignment = $fixture['assignment']->fresh();
    expect($assignment->status)->toBe(CourseAssignmentStatus::NeedsAttention)
        ->and($assignment->completed_at)->toBeNull()
        ->and($assignment->completions()->where('learning_item_id', $fixture['posttestItem']->id)->exists())->toBeFalse()
        ->and($assignment->completions()->count())->toBe(2)
        ->and($assignment->certificate()->exists())->toBeFalse();

    $this->actingAs($fixture['learner'])->get(route('user.courses.show', $assignment))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('runtime.assignment.status', 'needs_attention')
            ->where('runtime.progress.required_completed', 2)
            ->where('runtime.progress.required_total', 3)
            ->where('runtime.required_complete', false)
            ->where('runtime.certificate_available', false)
            ->where('runtime.awareness_assessment.attempts_exhausted', true));
    $this->actingAs($fixture['learner'])->get(route('user.courses.certificate', $assignment))->assertNotFound();
    $this->actingAs($fixture['admin'])->get(route('tenant.course-assignments.certificate', $assignment))->assertNotFound();
    $this->actingAs($fixture['learner'])->postJson(
        route('user.courses.items.complete', [$assignment, $fixture['posttestItem']->id]),
        ['status' => 'completed', 'completion_method' => 'article'],
    )->assertUnprocessable();
    $this->actingAs($fixture['learner'])->postJson(
        route('user.courses.items.complete', [$assignment, $fixture['posttestItem']->id]),
        ['status' => 'completed'],
    )->assertUnprocessable();
    expect($assignment->fresh()->status)->toBe(CourseAssignmentStatus::NeedsAttention)
        ->and($assignment->certificate()->exists())->toBeFalse();

    $programSummary = $programs->completionSummary($program->fresh());
    $programProjection = app(AwarenessProgramLearnerReadModel::class)->detail($fixture['learner'], $program->fresh());
    expect($programSummary)->toMatchArray(['fully_completed' => 0, 'incomplete' => 1])
        ->and($programProjection['completed_course_count'])->toBe(0)
        ->and($programProjection['learning_complete'])->toBeFalse()
        ->and($programProjection['courses'][0]['state'])->toBe('needs_attention')
        ->and($programProjection['courses'][0]['certificate_url'])->toBeNull();

    $pathAssignment = app(LearningPathAssignmentService::class)->reconcile($pathAssignment->fresh(), $fixture['learner']);
    $pathProjection = app(LearningPathAssignmentReadModel::class)->learnerDetail($fixture['learner'], $pathAssignment);
    expect($pathAssignment->status->value)->toBe('active')
        ->and($pathAssignment->completed_at)->toBeNull()
        ->and($pathProjection['progress'])->toBe(['required_completed' => 0, 'required_total' => 1, 'percentage' => 0])
        ->and($pathProjection['courses'][0]['state'])->toBe('needs_attention')
        ->and($pathProjection['blocked'])->toBeTrue()
        ->and($pathProjection['continue_url'])->toBeNull();

    $range = CourseReportRange::make(now()->subDay()->toDateString(), now()->addDay()->toDateString());
    $courseReport = app(CoursePerformanceReadModel::class)->courses((string) $fixture['tenant']->id, $range, $fixture['course']->id)['data'][0];
    expect($courseReport)->toMatchArray([
        'assignment_cycles' => 1,
        'completed' => 0,
        'denominator' => 1,
        'completion_rate' => 0.0,
        'needs_attention' => 1,
    ]);

    $evidence = app(CourseQuizExhaustionEvidence::class)->forItem($assignment, $fixture['posttestItem']->id);
    expect($evidence)->not->toBeNull()
        ->and($evidence['attempts_used'])->toBe(3)
        ->and($evidence['grant_count'])->toBe(0);

    $target = Course::forceCreate(['code' => 'awareness-remediation-'.uniqid(), 'created_by' => $fixture['platform']->id]);
    $targetVersion = CourseVersion::forceCreate([
        'course_id' => $target->id, 'version_number' => 1, 'state' => 'published',
        'title' => 'Additional Learning Awareness', 'learning_objectives' => [],
        'created_by' => $fixture['platform']->id, 'published_by' => $fixture['platform']->id, 'published_at' => now(),
    ]);
    $target->forceFill(['current_published_version_id' => $targetVersion->id])->save();
    $fixture['package']->courses()->attach($target->id, ['created_by' => $fixture['platform']->id, 'created_at' => now()]);
    $remediation = app(CourseTargetedRemediationService::class)->assign(
        $fixture['admin'], $assignment, $fixture['posttestItem']->id, $target->id, 'Penguatan setelah Posttest Awareness habis.',
    );

    $projectionAfterRemediation = app(CourseLearningGainProjection::class)->forAssignment($assignment->fresh());
    expect($remediation->source_course_assignment_id)->toBe($assignment->id)
        ->and($remediation->source_quiz_attempt_id)->toBe($evidence['attempt']->id)
        ->and($assignment->fresh()->status)->toBe(CourseAssignmentStatus::NeedsAttention)
        ->and($assignment->fresh()->completed_at)->toBeNull()
        ->and($assignment->certificate()->exists())->toBeFalse()
        ->and($assignment->quizAttemptGrants()->count())->toBe(0)
        ->and($projectionAfterRemediation['baseline_pretest_score'])->toBe($baseline)
        ->and($projectionAfterRemediation['posttest_attempts_used'])->toBe(3)
        ->and($projectionAfterRemediation['attempts_exhausted'])->toBeTrue();
});

test('Posttest pass on attempt one two or three completes the Course and retains the best score', function (int $passingAttempt) {
    $clock = CoursePosttestTestClock::freeze(3);
    $fixture = courseAwarenessAssessmentFixture();
    unlockAwarenessPosttest($this, $fixture, baselineCorrect: 1);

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

test('Posttest retry remains blocked before and opens exactly at the two hour boundary', function () {
    CoursePosttestTestClock::run(2, function (Carbon $clock): void {
        $fixture = courseAwarenessAssessmentFixture();
        unlockAwarenessPosttest($this, $fixture);
        $first = startAwarenessQuiz($this, $fixture, 'posttestItem');
        submitAwarenessQuiz($this, $fixture, 'posttestItem', 'posttestQuestions', $first, 0)->assertOk();

        Carbon::setTestNow($clock->copy()->addHours(2)->subSecond());
        $this->actingAs($fixture['learner'])->postJson(
            route('user.courses.items.quiz.start', [$fixture['assignment'], $fixture['posttestItem']->id]),
        )->assertUnprocessable();

        Carbon::setTestNow($clock->copy()->addHours(2));
        $retry = startAwarenessQuiz($this, $fixture, 'posttestItem');

        expect($retry->attempt_number)->toBe(2)
            ->and($retry->started_at->greaterThanOrEqualTo($first->fresh()->submitted_at))->toBeTrue();
    }, boundaryBufferSeconds: 0);
});

test('Posttest database clock fixture clears frozen Carbon time after failure', function () {
    $failure = null;

    try {
        CoursePosttestTestClock::run(2, function (): never {
            expect(Carbon::hasTestNow())->toBeTrue();

            throw new RuntimeException('synthetic clock cleanup failure');
        });
    } catch (RuntimeException $exception) {
        $failure = $exception;
    }

    expect($failure?->getMessage())->toBe('synthetic clock cleanup failure')
        ->and(Carbon::hasTestNow())->toBeFalse();
});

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

test('reconciled reporting preserves null zero and negative Course metrics', function (?int $baselineCorrect, ?int $posttestCorrect, ?int $expectedBaseline, ?int $expectedPosttest, ?int $expectedGain) {
    $fixture = courseAwarenessAssessmentFixture();

    if ($baselineCorrect !== null) {
        unlockAwarenessPosttest($this, $fixture, $baselineCorrect);
    }
    if ($posttestCorrect !== null) {
        $posttest = startAwarenessQuiz($this, $fixture, 'posttestItem');
        submitAwarenessQuiz($this, $fixture, 'posttestItem', 'posttestQuestions', $posttest, $posttestCorrect)->assertOk();
    }

    $report = app(LearningEvidenceReconciliation::class)->forLearner($fixture['learner']);
    expect($report['course']['assignments'][0]['baseline_pretest_score'])->toBe($expectedBaseline)
        ->and($report['course']['assignments'][0]['best_posttest_score'])->toBe($expectedPosttest)
        ->and($report['course']['assignments'][0]['learning_gain'])->toBe($expectedGain)
        ->and($report['course']['summary']['average_learning_gain'])->toEqual($expectedGain);
})->with([
    'unavailable evidence remains null' => [null, null, null, null, null],
    'zero remains evidence' => [0, 0, 0, 0, 0],
    'negative remains evidence' => [4, 3, 100, 75, -25],
]);

test('mixed tenant reporting keeps canonical Course and legacy history separate', function () {
    $fixture = courseAwarenessAssessmentFixture();
    $legacyOnlyLearner = User::factory()->create(['tenant_id' => $fixture['tenant']->id, 'role' => UserRole::User]);
    $legacyModule = TrainingModule::forceCreate([
        'title' => 'Legacy Security', 'content' => 'Historical', 'duration_minutes' => 10,
    ]);
    ModuleAssignment::forceCreate([
        'tenant_id' => $fixture['tenant']->id,
        'user_id' => $fixture['learner']->id,
        'training_module_id' => $legacyModule->id,
        'status' => 'completed',
        'score' => 80,
        'completed_at' => now(),
    ]);
    ModuleAssignment::forceCreate([
        'tenant_id' => $fixture['tenant']->id,
        'user_id' => $legacyOnlyLearner->id,
        'training_module_id' => $legacyModule->id,
        'status' => 'cancelled',
        'cancelled_at' => now(),
        'cancelled_by' => $fixture['admin']->id,
        'cancellation_reason' => 'Riwayat dibatalkan',
    ]);

    $report = app(LearningEvidenceReconciliation::class)->forTenant($fixture['tenant']->id);
    $learner = app(LearningEvidenceReconciliation::class)->forLearner($fixture['learner']);

    expect($report['course']['total_assignments'])->toBe(1)
        ->and($report['course']['completed'])->toBe(0)
        ->and($report['course']['average_learning_gain'])->toBeNull()
        ->and($report['legacy']['total_assignments'])->toBe(2)
        ->and($report['legacy']['completed'])->toBe(1)
        ->and($report['legacy']['cancelled'])->toBe(1)
        ->and($report['legacy']['average_historical_score'])->toBe(80.0)
        ->and($report['legacy']['learning_gain'])->toBeNull()
        ->and($learner['course']['assignments'][0]['source'])->toBe('canonical_course')
        ->and($learner['legacy']['assignments'][0]['source'])->toBe('legacy_training')
        ->and($learner['legacy']['assignments'][0]['learning_gain'])->toBeNull();
});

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
