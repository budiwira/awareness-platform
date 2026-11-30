<?php

use App\Enums\AwarenessProgramCompletionPolicy;
use App\Enums\CourseAssignmentStatus;
use App\Enums\UserRole;
use App\Models\ArticleContent;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseItemCompletion;
use App\Models\CourseModule;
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
use App\Services\AwarenessProgramService;
use App\Services\CourseAssignmentService;
use App\Services\CourseLearnerReadModel;
use App\Services\CourseQuizAttemptGrantService;
use App\Services\CourseTargetedRemediationService;
use App\Services\CtfEventRuntimeService;
use App\Services\LearnerDashboardReadModel;
use App\Services\LearningPathAssignmentService;
use App\Services\LearningPathService;
use App\Services\TtxSessionAccessService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\CoursePosttestTestClock;

afterEach(function (): void {
    Carbon::setTestNow();
});

function dashboardArticleCourse(User $platform, Package $package, string $title, int $requiredItems = 1): array
{
    $course = Course::forceCreate(['code' => 'dashboard-'.uniqid(), 'created_by' => $platform->id]);
    $version = CourseVersion::forceCreate([
        'course_id' => $course->id,
        'version_number' => 1,
        'state' => 'draft',
        'title' => $title,
        'description' => 'Materi Dashboard learner.',
        'learning_objectives' => ['Menerapkan perilaku aman'],
        'created_by' => $platform->id,
    ]);
    $module = CourseModule::forceCreate([
        'course_version_id' => $version->id,
        'title' => 'Materi Utama',
        'position' => 1,
    ]);
    $items = collect(range(1, $requiredItems))->map(function (int $position) use ($module): LearningItem {
        $item = LearningItem::forceCreate([
            'course_module_id' => $module->id,
            'type' => 'article',
            'title' => $position === 1 ? 'Kenali Tautan Mencurigakan' : 'Laporkan dengan Aman',
            'position' => $position,
            'is_required' => true,
        ]);
        ArticleContent::forceCreate(['learning_item_id' => $item->id, 'content_html' => '<p>Konten aman.</p>']);

        return $item;
    });
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
    $version->forceFill(['state' => 'published', 'published_by' => $platform->id, 'published_at' => now()])->save();
    $course->forceFill(['current_published_version_id' => $version->id])->save();
    $package->courses()->attach($course->id, ['created_by' => $platform->id, 'created_at' => now()]);

    return compact('course', 'version', 'items');
}

function dashboardQuizCourse(User $platform, Package $package): array
{
    $course = Course::forceCreate(['code' => 'dashboard-quiz-'.uniqid(), 'created_by' => $platform->id]);
    $version = CourseVersion::forceCreate([
        'course_id' => $course->id,
        'version_number' => 1,
        'state' => 'draft',
        'title' => 'Kesadaran Phishing',
        'learning_objectives' => ['Mengenali phishing'],
        'created_by' => $platform->id,
    ]);
    $module = CourseModule::forceCreate(['course_version_id' => $version->id, 'title' => 'Evaluasi', 'position' => 1]);
    $item = LearningItem::forceCreate([
        'course_module_id' => $module->id,
        'type' => 'quiz',
        'title' => 'Pemeriksaan Pengetahuan Phishing',
        'position' => 1,
        'is_required' => true,
    ]);
    $quiz = Quiz::forceCreate([
        'training_module_id' => null,
        'course_version_id' => $version->id,
        'purpose' => null,
        'title' => 'Pemeriksaan Pengetahuan Phishing',
        'passing_score' => 100,
        'duration_minutes' => 10,
        'is_active' => true,
    ]);
    $question = QuizQuestion::forceCreate([
        'quiz_id' => $quiz->id,
        'position' => 1,
        'question' => 'Apa respons yang aman?',
        'options' => ['Klik tautan', 'Verifikasi pengirim'],
        'correct_index' => 1,
        'explanation' => 'Verifikasi mencegah interaksi berisiko.',
    ]);
    QuizPlacement::forceCreate([
        'learning_item_id' => $item->id,
        'quiz_id' => $quiz->id,
        'purpose' => 'knowledge_check',
        'base_attempt_limit' => 1,
        'learner_instructions' => 'Pilih respons paling aman.',
    ]);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
    $version->forceFill(['state' => 'published', 'published_by' => $platform->id, 'published_at' => now()])->save();
    $course->forceFill(['current_published_version_id' => $version->id])->save();
    $package->courses()->attach($course->id, ['created_by' => $platform->id, 'created_at' => now()]);

    return compact('course', 'version', 'item', 'quiz', 'question');
}

function dashboardAwarenessCourse(User $platform, Package $package, string $title = 'Course Awareness Dashboard'): array
{
    $course = Course::forceCreate(['code' => 'dashboard-awareness-'.uniqid(), 'created_by' => $platform->id]);
    $version = CourseVersion::forceCreate([
        'course_id' => $course->id, 'version_number' => 1, 'state' => 'draft', 'title' => $title,
        'learning_objectives' => ['Mengukur perkembangan'], 'created_by' => $platform->id,
    ]);
    $module = CourseModule::forceCreate(['course_version_id' => $version->id, 'title' => 'Awareness', 'position' => 1]);
    $makeQuiz = function (string $purpose, int $position) use ($module, $version): array {
        $item = LearningItem::forceCreate([
            'course_module_id' => $module->id, 'type' => 'quiz', 'title' => ucfirst($purpose),
            'position' => $position, 'is_required' => true,
        ]);
        $quiz = Quiz::forceCreate([
            'training_module_id' => null, 'course_version_id' => $version->id, 'purpose' => null,
            'title' => ucfirst($purpose), 'passing_score' => 75, 'duration_minutes' => 10, 'is_active' => true,
        ]);
        QuizPlacement::forceCreate([
            'learning_item_id' => $item->id, 'quiz_id' => $quiz->id, 'purpose' => $purpose,
            'base_attempt_limit' => 99, 'learner_instructions' => 'Jawab sesuai pemahaman Anda.',
        ]);
        $questions = collect(range(1, 4))->map(fn (int $number) => QuizQuestion::forceCreate([
            'quiz_id' => $quiz->id, 'position' => $number, 'question' => "Pertanyaan {$purpose} {$number}?",
            'options' => ['Salah', 'Benar'], 'correct_index' => 1, 'explanation' => 'Rahasia jawaban dashboard.',
        ]));

        return [$item, $questions];
    };
    [$pretestItem, $pretestQuestions] = $makeQuiz('pretest', 1);
    $article = LearningItem::forceCreate([
        'course_module_id' => $module->id, 'type' => 'article', 'title' => 'Materi Masa Depan Rahasia',
        'position' => 2, 'is_required' => true,
    ]);
    ArticleContent::forceCreate(['learning_item_id' => $article->id, 'content_html' => '<p>DASHBOARD-LOCKED-CONTENT</p>']);
    [$posttestItem, $posttestQuestions] = $makeQuiz('posttest', 3);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
    $version->forceFill(['state' => 'published', 'published_by' => $platform->id, 'published_at' => now()])->save();
    $course->forceFill(['current_published_version_id' => $version->id])->save();
    $package->courses()->attach($course->id, ['created_by' => $platform->id, 'created_at' => now()]);

    return compact('course', 'version', 'pretestItem', 'pretestQuestions', 'article', 'posttestItem', 'posttestQuestions');
}

function dashboardStartQuiz($test, User $learner, CourseAssignment $assignment, LearningItem $item): QuizAttempt
{
    $response = $test->actingAs($learner)->postJson(
        route('user.courses.items.quiz.start', [$assignment, $item]),
    )->assertOk();

    return QuizAttempt::findOrFail($response->json('attempt_id'));
}

function dashboardSubmitQuiz($test, User $learner, CourseAssignment $assignment, LearningItem $item, Collection $questions, QuizAttempt $attempt, int $correct): array
{
    $answers = [];
    foreach ($questions as $index => $question) {
        $right = array_search($question->correct_index, $attempt->option_orders[$question->id], true);
        $answers[$question->id] = $index < $correct ? $right : ($right === 0 ? 1 : 0);
    }

    return $test->actingAs($learner)->postJson(
        route('user.courses.items.quiz.submit', [$assignment, $item, $attempt]),
        ['answers' => $answers],
    )->assertOk()->json();
}

function dashboardUnlockPosttest($test, array $fixture, CourseAssignment $assignment, array $course, int $baselineCorrect): void
{
    $pretest = dashboardStartQuiz($test, $fixture['learner'], $assignment, $course['pretestItem']);
    dashboardSubmitQuiz($test, $fixture['learner'], $assignment, $course['pretestItem'], $course['pretestQuestions'], $pretest, $baselineCorrect);
    $test->actingAs($fixture['learner'])->post(
        route('user.courses.items.complete', [$assignment, $course['article']]),
    )->assertRedirect();
}

function learnerDashboardFixture($test): array
{
    $tenant = Tenant::factory()->create(['name' => 'Organisasi Dashboard']);
    $platform = User::factory()->superAdmin()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learner = User::factory()->create([
        'tenant_id' => $tenant->id,
        'role' => UserRole::User,
        'name' => 'Ayu Learner',
    ]);
    $package = Package::create([
        'name' => 'Dashboard Learner',
        'slug' => 'dashboard-learner-'.uniqid(),
        'price_monthly' => 100,
        'max_users' => 100,
        'features' => ['training'],
        'includes_all_modules' => false,
        'is_active' => true,
        'is_free' => false,
    ]);
    $subscription = Subscription::create([
        'tenant_id' => $tenant->id,
        'package_id' => $package->id,
        'kind' => 'standard',
        'status' => 'active',
        'started_at' => now()->subMinute(),
        'ends_at' => now()->addMonth(),
    ]);

    $primary = dashboardArticleCourse($platform, $package, 'Dasar Keamanan Digital', 2);
    $primaryAssignment = app(CourseAssignmentService::class)->create($admin, $learner->id, $primary['course']->id);
    CourseItemCompletion::forceCreate([
        'course_assignment_id' => $primaryAssignment->id,
        'tenant_id' => $tenant->id,
        'learning_item_id' => $primary['items'][0]->id,
        'completion_method' => 'article',
        'completed_at' => now(),
    ]);
    $primaryAssignment->forceFill(['status' => CourseAssignmentStatus::InProgress, 'started_at' => now()])->save();

    $attention = dashboardQuizCourse($platform, $package);
    $attentionAssignment = app(CourseAssignmentService::class)->create($admin, $learner->id, $attention['course']->id);
    $started = $test->actingAs($learner)->postJson(
        route('user.courses.items.quiz.start', [$attentionAssignment, $attention['item']->id])
    )->assertOk();
    $attempt = QuizAttempt::findOrFail($started->json('attempt_id'));
    $correctDisplayed = array_search($attention['question']->correct_index, $attempt->option_orders[$attention['question']->id], true);
    $wrongDisplayed = $correctDisplayed === 0 ? 1 : 0;
    $test->actingAs($learner)->postJson(
        route('user.courses.items.quiz.submit', [$attentionAssignment, $attention['item']->id, $attempt]),
        ['answers' => [$attention['question']->id => $wrongDisplayed]],
    )->assertOk();

    $additional = dashboardArticleCourse($platform, $package, 'Penguatan Respons Phishing');
    $remediation = app(CourseTargetedRemediationService::class)->assign(
        $admin,
        $attentionAssignment->fresh(),
        $attention['item']->id,
        $additional['course']->id,
        'Catatan internal administrator yang tidak boleh terlihat oleh learner.',
    );

    return compact(
        'tenant', 'platform', 'admin', 'learner', 'package', 'subscription', 'primary',
        'primaryAssignment', 'attention', 'attentionAssignment', 'additional', 'remediation'
    );
}

test('learner Dashboard projects one authoritative next action and safe learner data', function () {
    $fixture = learnerDashboardFixture($this);

    $response = $this->actingAs($fixture['learner'])->get(route('user.dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('User/Dashboard')
            ->where('error', null)
            ->where('dashboard.tenant_name', 'Organisasi Dashboard')
            ->where('dashboard.continue_learning.state', 'available')
            ->where('dashboard.primary_action.kind', 'course')
            ->where('dashboard.primary_action.state', 'needs_attention')
            ->where('dashboard.primary_action.title', 'Kesadaran Phishing')
            ->where('dashboard.primary_action.action_label', 'Mulai Additional Learning')
            ->where('dashboard.primary_action.action_url', route('user.courses.continue', $fixture['remediation']->target_course_assignment_id))
            ->where('dashboard.continue_learning.title', 'Kesadaran Phishing')
            ->has('dashboard.action_required', 2)
            ->where('dashboard.action_required.0.kind', 'needs_attention')
            ->where('dashboard.action_required.0.title', 'Pemeriksaan Pengetahuan Phishing')
            ->where('dashboard.action_required.1.kind', 'additional_learning')
            ->where('dashboard.action_required.1.title', 'Penguatan Respons Phishing')
            ->where('dashboard.learning_summary.courses.active', 3)
            ->where('dashboard.learning_summary.paths.url', null));

    expect($response->getContent())
        ->not->toContain('Catatan internal administrator')
        ->not->toContain('correct_index')
        ->not->toContain('explanation')
        ->not->toContain('blocked_reason')
        ->not->toContain('cancellation_reason');
});

test('paused learner keeps progress visible without any runtime Continue action', function () {
    $fixture = learnerDashboardFixture($this);
    $fixture['subscription']->forceFill(['ends_at' => now()->subMinute()])->save();

    $this->actingAs($fixture['learner'])->get(route('user.dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('dashboard.continue_learning.state', 'paused')
            ->where('dashboard.continue_learning.progress.percentage', 50)
            ->where('dashboard.continue_learning.saved_progress.completed_items', 1)
            ->where('dashboard.continue_learning.action_url', null)
            ->where('dashboard.action_required.0.action_url', null)
            ->where('dashboard.action_required.1.action_url', null));
});

test('Course recovery projection exposes one safe action and Additional Learning context', function () {
    $fixture = learnerDashboardFixture($this);

    $source = $this->actingAs($fixture['learner'])
        ->get(route('user.courses.show', $fixture['attentionAssignment']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('runtime.assignment.status', 'needs_attention')
            ->where('runtime.recovery.kind', 'needs_attention')
            ->where('runtime.recovery.state', 'additional_learning')
            ->where('runtime.recovery.action_label', 'Mulai Additional Learning')
            ->where('runtime.recovery.context', 'Penguatan Respons Phishing'));

    $target = $this->actingAs($fixture['learner'])
        ->get(route('user.courses.show', $fixture['remediation']->target_course_assignment_id))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('runtime.recovery.kind', 'additional_learning')
            ->where('runtime.recovery.state', 'active')
            ->where('runtime.recovery.action_url', null));

    expect($source->getContent())->not->toContain('Catatan internal administrator')
        ->and($target->getContent())->not->toContain('Catatan internal administrator')
        ->and($source->getContent())->not->toContain('source_course_assignment_id');
});

test('attempt grant restores an authoritative learner assessment action without grant metadata', function () {
    $fixture = learnerDashboardFixture($this);
    app(CourseQuizAttemptGrantService::class)->grant(
        $fixture['admin'],
        $fixture['attentionAssignment']->fresh(),
        $fixture['attention']['item']->id,
        'Alasan grant internal yang tidak boleh terlihat learner.',
    );

    $response = $this->actingAs($fixture['learner'])
        ->get(route('user.courses.items.show', [$fixture['attentionAssignment'], $fixture['attention']['item']->id]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('runtime.assignment.status', 'in_progress')
            ->where('runtime.recovery.kind', 'attempt_restored')
            ->where('runtime.recovery.action_label', 'Lanjutkan assessment')
            ->where('runtime.requested_item.quiz.attempts_remaining', 1));

    expect($response->getContent())
        ->not->toContain('Alasan grant internal')
        ->not->toContain('granted_by')
        ->not->toContain('course_quiz_attempt_grants');
});

test('Program and Learning Path overlap remains context for one canonical Course action', function () {
    $fixture = learnerDashboardFixture($this);
    $pathService = app(LearningPathService::class);
    $path = $pathService->create($fixture['platform'], [
        'code' => 'dashboard-path-'.uniqid(),
        'name' => 'Path Aman untuk Semua',
        'description' => 'Konteks Path Dashboard.',
    ]);
    $pathService->syncCourses($fixture['platform'], $path, [
        ['course_id' => $fixture['primary']['course']->id, 'is_required' => true],
    ]);
    $path = $pathService->activate($fixture['platform'], $path);
    app(LearningPathAssignmentService::class)->assign(
        $fixture['admin'],
        $fixture['learner']->id,
        $path->id,
        AwarenessProgramCompletionPolicy::AcceptExistingCompletion,
    );

    $serverNow = CarbonImmutable::parse(DB::scalar('SELECT CURRENT_TIMESTAMP'));
    $programService = app(AwarenessProgramService::class);
    $program = $programService->create($fixture['admin'], [
        'name' => 'Program Awareness Bulanan',
        'description' => 'Konteks Program Dashboard.',
        'target_type' => 'all_learners',
        'organizational_unit_ids' => [],
        'completion_policy' => AwarenessProgramCompletionPolicy::AcceptExistingCompletion->value,
        'start_at' => $serverNow->addSeconds(3),
        'due_at' => $serverNow->addDays(7),
    ], [$fixture['primary']['course']->id]);
    $program = $programService->schedule($fixture['admin'], $program);
    usleep(3_100_000);
    $programService->reconcile($fixture['admin'], $program->refresh());
    $fixture['attentionAssignment']->forceFill([
        'status' => CourseAssignmentStatus::Cancelled,
        'cancelled_at' => now(),
        'cancelled_by' => $fixture['admin']->id,
        'cancellation_reason' => 'Menutup fixture recovery untuk menguji prioritas deadline.',
    ])->save();

    $projection = app(LearnerDashboardReadModel::class)->forLearner($fixture['learner']);
    $contexts = collect($projection['continue_learning']['contexts'])->pluck('label');
    $myLearning = app(CourseLearnerReadModel::class)->assignments($fixture['learner']);
    $courseContexts = collect($myLearning['current_learning'])
        ->firstWhere('id', $fixture['primaryAssignment']->id)['contexts'];

    expect($projection['primary_action']['action_url'])
        ->toBe(route('user.courses.items.show', [$fixture['primaryAssignment'], $fixture['primary']['items'][1]->id]))
        ->and($projection['primary_action']['authoritative_due_at'])->toBe($program->due_at->toIso8601String())
        ->and($contexts)->toContain('Program Awareness Bulanan', 'Path Aman untuk Semua')
        ->and($projection['due_soon'])->toHaveCount(1)
        ->and($projection['due_soon'][0]['title'])->toBe('Program Awareness Bulanan')
        ->and(collect($courseContexts)->pluck('label'))->toContain('Program Awareness Bulanan', 'Path Aman untuk Semua')
        ->and(collect($myLearning['current_learning'])->where('id', $fixture['primaryAssignment']->id))->toHaveCount(1)
        ->and(collect($projection['action_required'])->where('title', 'Dasar Keamanan Digital'))->toBeEmpty();
});

test('learner Dashboard isolates foreign tenants through the request and RLS context', function () {
    $fixture = learnerDashboardFixture($this);
    $foreign = learnerDashboardFixture($this);
    $otherLearner = User::factory()->create(['tenant_id' => $fixture['tenant']->id, 'role' => UserRole::User]);
    $otherCourse = dashboardArticleCourse($fixture['platform'], $fixture['package'], 'Course Learner Lain');
    app(CourseAssignmentService::class)->create($fixture['admin'], $otherLearner->id, $otherCourse['course']->id);

    $response = $this->actingAs($fixture['learner'])->get(route('user.dashboard'))->assertOk();
    $encoded = $response->getContent();

    expect($encoded)
        ->toContain('Kesadaran Phishing')
        ->not->toContain('Course Learner Lain')
        ->not->toContain((string) $foreign['tenant']->id)
        ->not->toContain('Catatan internal administrator yang tidak boleh terlihat oleh learner.');
});

test('learner Dashboard denies wrong roles and the read model rejects direct misuse', function () {
    $fixture = learnerDashboardFixture($this);

    $this->actingAs($fixture['admin'])->get(route('user.dashboard'))->assertForbidden();
    expect(fn () => app(LearnerDashboardReadModel::class)->forLearner($fixture['admin']))
        ->toThrow(HttpException::class);
});

test('empty Dashboard returns one explicit empty primary action without fake progress', function () {
    $tenant = Tenant::factory()->create();
    $learner = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::User]);

    $projection = app(LearnerDashboardReadModel::class)->forLearner($learner);

    expect($projection['primary_action'])
        ->toMatchArray(['kind' => 'none', 'state' => 'empty', 'action_label' => null, 'action_url' => null, 'progress' => null])
        ->and($projection['learning_outcome']['learning_gain'])->toBeNull();
});

test('assigned Awareness Course projects Pretest only and Dashboard read is mutation free', function () {
    $fixture = learnerDashboardFixture($this);
    app(CourseAssignmentService::class)->cancel($fixture['admin'], $fixture['primaryAssignment'], 'Isolasi fixture Awareness.');
    app(CourseAssignmentService::class)->cancel($fixture['admin'], $fixture['attentionAssignment'], 'Isolasi fixture Awareness.');
    $course = dashboardAwarenessCourse($fixture['platform'], $fixture['package']);
    $assignment = app(CourseAssignmentService::class)->create($fixture['admin'], $fixture['learner']->id, $course['course']->id);
    $before = [$assignment->status->value, $assignment->quizAttempts()->count(), $assignment->completions()->count()];

    $response = $this->actingAs($fixture['learner'])->get(route('user.dashboard'))->assertOk();
    $projection = app(LearnerDashboardReadModel::class)->forLearner($fixture['learner']);

    expect($projection['primary_action'])
        ->toMatchArray([
            'kind' => 'course', 'title' => 'Course Awareness Dashboard',
            'next_step_label' => 'Pretest', 'action_label' => 'Mulai Pretest',
            'authoritative_due_at' => null,
        ])
        ->and($projection['learning_outcome'])->toMatchArray([
            'baseline_pretest_score' => null, 'best_posttest_score' => null, 'learning_gain' => null,
        ])
        ->and([$assignment->fresh()->status->value, $assignment->quizAttempts()->count(), $assignment->completions()->count()])->toBe($before)
        ->and($response->getContent())->not->toContain('Materi Masa Depan Rahasia')
        ->not->toContain('DASHBOARD-LOCKED-CONTENT')
        ->not->toContain('Pertanyaan posttest')
        ->not->toContain('Rahasia jawaban dashboard');
});

test('active Pretest and subsequent content are projected from authoritative sequence', function () {
    $fixture = learnerDashboardFixture($this);
    app(CourseAssignmentService::class)->cancel($fixture['admin'], $fixture['primaryAssignment'], 'Isolasi fixture Awareness.');
    app(CourseAssignmentService::class)->cancel($fixture['admin'], $fixture['attentionAssignment'], 'Isolasi fixture Awareness.');
    $course = dashboardAwarenessCourse($fixture['platform'], $fixture['package']);
    $assignment = app(CourseAssignmentService::class)->create($fixture['admin'], $fixture['learner']->id, $course['course']->id);
    $attempt = dashboardStartQuiz($this, $fixture['learner'], $assignment, $course['pretestItem']);

    $active = app(LearnerDashboardReadModel::class)->forLearner($fixture['learner']);
    expect($active['primary_action']['action_label'])->toBe('Lanjutkan Pretest')
        ->and($active['primary_action']['next_step_label'])->toBe('Pretest');

    dashboardSubmitQuiz($this, $fixture['learner'], $assignment, $course['pretestItem'], $course['pretestQuestions'], $attempt, 1);
    $content = app(LearnerDashboardReadModel::class)->forLearner($fixture['learner']);
    expect($content['primary_action']['next_step_label'])->toBe('Materi Masa Depan Rahasia')
        ->and($content['primary_action']['action_label'])->toBe('Lanjutkan belajar')
        ->and($content['learning_outcome']['baseline_pretest_score'])->toBe(25)
        ->and($content['learning_outcome']['learning_gain'])->toBeNull();
});

test('Posttest cooldown never outranks another actionable Course and becomes informational fallback alone', function () {
    $fixture = learnerDashboardFixture($this);
    app(CourseAssignmentService::class)->cancel($fixture['admin'], $fixture['attentionAssignment'], 'Isolasi cooldown.');
    $course = dashboardAwarenessCourse($fixture['platform'], $fixture['package'], 'Course pada Cooldown');
    $assignment = app(CourseAssignmentService::class)->create($fixture['admin'], $fixture['learner']->id, $course['course']->id);
    dashboardUnlockPosttest($this, $fixture, $assignment, $course, 0);
    $available = app(LearnerDashboardReadModel::class)->forLearner($fixture['learner']);
    expect($available['primary_action']['title'])->toBe('Course pada Cooldown')
        ->and($available['primary_action']['action_label'])->toBe('Mulai Posttest');
    $attempt = dashboardStartQuiz($this, $fixture['learner'], $assignment, $course['posttestItem']);
    dashboardSubmitQuiz($this, $fixture['learner'], $assignment, $course['posttestItem'], $course['posttestQuestions'], $attempt, 2);

    $withActionable = app(LearnerDashboardReadModel::class)->forLearner($fixture['learner']);
    expect($withActionable['primary_action']['title'])->toBe('Dasar Keamanan Digital')
        ->and($withActionable['primary_action']['state'])->toBe('actionable');

    $this->actingAs($fixture['admin'])->patch(
        route('tenant.course-assignments.cancel', $fixture['primaryAssignment']),
        ['cancellation_reason' => 'Menyisakan cooldown.'],
    )->assertRedirect();
    $alone = app(LearnerDashboardReadModel::class)->forLearner($fixture['learner']);
    expect($alone['primary_action']['title'])->toBe('Course pada Cooldown')
        ->and($alone['primary_action']['state'])->toBe('cooldown')
        ->and($alone['primary_action']['available_at'])->not->toBeNull()
        ->and($alone['primary_action']['action_label'])->toBe('Lihat status assessment');
});

test('equivalent Course candidates use oldest start then assignment and smallest id', function () {
    $fixture = learnerDashboardFixture($this);
    app(CourseAssignmentService::class)->cancel($fixture['admin'], $fixture['attentionAssignment'], 'Isolasi tie break.');
    Carbon::setTestNow($fixture['subscription']->started_at->copy()->addSeconds(10));
    $olderCourse = dashboardArticleCourse($fixture['platform'], $fixture['package'], 'Course Lebih Lama', 2);
    $older = app(CourseAssignmentService::class)->create($fixture['admin'], $fixture['learner']->id, $olderCourse['course']->id);
    $this->actingAs($fixture['learner'])->post(
        route('user.courses.items.complete', [$older, $olderCourse['items'][0]]),
    )->assertRedirect();
    Carbon::setTestNow();

    $projection = app(LearnerDashboardReadModel::class)->forLearner($fixture['learner']);

    expect($projection['primary_action']['title'])->toBe('Course Lebih Lama')
        ->and($projection['primary_action']['authoritative_due_at'])->toBeNull();
});

test('Learning Gain preserves positive zero negative and null values with best evidence time', function (int $baselineCorrect, int $posttestCorrect, int $gain) {
    Carbon::setTestNow();
    $fixture = learnerDashboardFixture($this);
    app(CourseAssignmentService::class)->cancel($fixture['admin'], $fixture['primaryAssignment'], 'Isolasi gain.');
    app(CourseAssignmentService::class)->cancel($fixture['admin'], $fixture['attentionAssignment'], 'Isolasi gain.');
    $course = dashboardAwarenessCourse($fixture['platform'], $fixture['package']);
    $assignment = app(CourseAssignmentService::class)->create($fixture['admin'], $fixture['learner']->id, $course['course']->id);
    dashboardUnlockPosttest($this, $fixture, $assignment, $course, $baselineCorrect);
    $attempt = dashboardStartQuiz($this, $fixture['learner'], $assignment, $course['posttestItem']);
    dashboardSubmitQuiz($this, $fixture['learner'], $assignment, $course['posttestItem'], $course['posttestQuestions'], $attempt, $posttestCorrect);

    $outcome = app(LearnerDashboardReadModel::class)->forLearner($fixture['learner'])['learning_outcome'];
    expect($outcome['baseline_pretest_score'])->toBe($baselineCorrect * 25)
        ->and($outcome['best_posttest_score'])->toBe($posttestCorrect * 25)
        ->and($outcome['learning_gain'])->toBe($gain)
        ->and($outcome['baseline_submitted_at'])->not->toBeNull()
        ->and($outcome['best_posttest_submitted_at'])->not->toBeNull();
})->with([
    'positive' => [0, 2, 50],
    'zero' => [1, 1, 0],
    'negative' => [2, 1, -25],
]);

test('latest completed Course remains visible as the Dashboard learning outcome', function () {
    Carbon::setTestNow();
    $fixture = learnerDashboardFixture($this);
    app(CourseAssignmentService::class)->cancel($fixture['admin'], $fixture['primaryAssignment'], 'Isolasi hasil selesai.');
    app(CourseAssignmentService::class)->cancel($fixture['admin'], $fixture['attentionAssignment'], 'Isolasi hasil selesai.');
    $course = dashboardAwarenessCourse($fixture['platform'], $fixture['package']);
    $assignment = app(CourseAssignmentService::class)->create($fixture['admin'], $fixture['learner']->id, $course['course']->id);
    dashboardUnlockPosttest($this, $fixture, $assignment, $course, 2);
    $attempt = dashboardStartQuiz($this, $fixture['learner'], $assignment, $course['posttestItem']);
    dashboardSubmitQuiz($this, $fixture['learner'], $assignment, $course['posttestItem'], $course['posttestQuestions'], $attempt, 4);

    $projection = app(LearnerDashboardReadModel::class)->forLearner($fixture['learner']);

    expect($assignment->fresh()->status)->toBe(CourseAssignmentStatus::Completed)
        ->and($projection['primary_action']['kind'])->toBe('none')
        ->and($projection['learning_outcome'])->toMatchArray([
            'baseline_pretest_score' => 50,
            'best_posttest_score' => 100,
            'learning_gain' => 50,
        ]);
});

test('third failed Awareness Posttest remains needs attention and cannot create a fourth attempt', function () {
    $clock = CoursePosttestTestClock::freeze(3);
    $fixture = learnerDashboardFixture($this);
    app(CourseAssignmentService::class)->cancel($fixture['admin'], $fixture['primaryAssignment'], 'Isolasi exhaustion.');
    app(CourseAssignmentService::class)->cancel($fixture['admin'], $fixture['attentionAssignment'], 'Isolasi exhaustion.');
    $course = dashboardAwarenessCourse($fixture['platform'], $fixture['package']);
    $assignment = app(CourseAssignmentService::class)->create($fixture['admin'], $fixture['learner']->id, $course['course']->id);
    dashboardUnlockPosttest($this, $fixture, $assignment, $course, 0);
    foreach ([1, 2, 3] as $number) {
        $attempt = dashboardStartQuiz($this, $fixture['learner'], $assignment, $course['posttestItem']);
        dashboardSubmitQuiz($this, $fixture['learner'], $assignment, $course['posttestItem'], $course['posttestQuestions'], $attempt, 0);
        if ($number < 3) {
            $clock = $clock->copy()->addHours(2)->addSecond();
            Carbon::setTestNow($clock);
        }
    }

    $projection = app(LearnerDashboardReadModel::class)->forLearner($fixture['learner']);
    expect($assignment->fresh()->status)->toBe(CourseAssignmentStatus::NeedsAttention)
        ->and($projection['needs_attention']['visible'])->toBeTrue()
        ->and($projection['needs_attention']['reason_code'])->toBe('posttest_attempts_exhausted')
        ->and($projection['primary_action']['state'])->toBe('needs_attention')
        ->and($assignment->quizAttempts()->where('learning_item_id', $course['posttestItem']->id)->count())->toBe(3);
    $this->actingAs($fixture['learner'])->postJson(
        route('user.courses.items.quiz.start', [$assignment, $course['posttestItem']]),
    )->assertUnprocessable();
});

test('needs attention without currently permitted recovery returns null recovery action', function () {
    $fixture = learnerDashboardFixture($this);
    $fixture['subscription']->forceFill(['ends_at' => now()->subMinute()])->save();

    $projection = app(LearnerDashboardReadModel::class)->forLearner($fixture['learner']);

    expect($projection['needs_attention']['visible'])->toBeTrue()
        ->and($projection['needs_attention']['recovery_action'])->toBeNull();
});

test('Dashboard strips CTF secrets and selects assigned Event only after Course candidates', function () {
    $fixture = learnerDashboardFixture($this);
    app(CourseAssignmentService::class)->cancel($fixture['admin'], $fixture['primaryAssignment'], 'Isolasi CTF.');
    app(CourseAssignmentService::class)->cancel($fixture['admin'], $fixture['attentionAssignment'], 'Isolasi CTF.');
    $mock = Mockery::mock(CtfEventRuntimeService::class);
    $mock->shouldReceive('events')->once()->andReturn([[
        'id' => 919, 'title' => 'Event Aman', 'status' => 'active',
        'starts_at' => now()->subMinute()->toIso8601String(), 'ends_at' => now()->addHour()->toIso8601String(),
        'challenge_count' => 2, 'solved_count' => 0,
        'flag' => 'FLAG{NEVER-EXPOSE}', 'verifier' => 'SECRET-VERIFIER', 'solution' => 'SECRET-SOLUTION',
    ]]);
    app()->instance(CtfEventRuntimeService::class, $mock);

    $projection = app(LearnerDashboardReadModel::class)->forLearner($fixture['learner']);
    $encoded = json_encode($projection, JSON_THROW_ON_ERROR);

    expect($projection['primary_action'])->toMatchArray(['kind' => 'ctf_event', 'title' => 'Event Aman'])
        ->and($projection['security_activities']['ctf']['state'])->toBe('NEEDS_ACTION')
        ->and($encoded)->not->toContain('FLAG{NEVER-EXPOSE}')
        ->not->toContain('SECRET-VERIFIER')->not->toContain('SECRET-SOLUTION');
});

test('Dashboard strips hidden Tabletop data and never treats debrief alone as needs action', function () {
    $fixture = learnerDashboardFixture($this);
    app(CourseAssignmentService::class)->cancel($fixture['admin'], $fixture['primaryAssignment'], 'Isolasi Tabletop.');
    app(CourseAssignmentService::class)->cancel($fixture['admin'], $fixture['attentionAssignment'], 'Isolasi Tabletop.');
    $ctf = Mockery::mock(CtfEventRuntimeService::class);
    $ctf->shouldReceive('events')->once()->andReturn([]);
    app()->instance(CtfEventRuntimeService::class, $ctf);
    $ttx = Mockery::mock(TtxSessionAccessService::class);
    $ttx->shouldReceive('discovery')->once()->andReturn(collect([[
        'id' => 818, 'title' => 'Debrief Aman', 'scenario' => 'Skenario publik', 'status' => 'debrief',
        'scheduled_at' => now()->subHour()->toIso8601String(),
        'injects' => ['HIDDEN-INJECT'], 'responses' => ['PRIVATE-RESPONSE'], 'future_consequence' => 'SECRET-CONSEQUENCE',
    ]]));
    app()->instance(TtxSessionAccessService::class, $ttx);

    $projection = app(LearnerDashboardReadModel::class)->forLearner($fixture['learner']);
    $encoded = json_encode($projection, JSON_THROW_ON_ERROR);

    expect($projection['primary_action']['kind'])->toBe('none')
        ->and($projection['security_activities']['tabletop']['state'])->toBe('IN_PROGRESS')
        ->and($projection['security_activities']['tabletop']['status_label'])->toBe('Menunggu review')
        ->and($encoded)->not->toContain('HIDDEN-INJECT')->not->toContain('PRIVATE-RESPONSE')->not->toContain('SECRET-CONSEQUENCE');
});

test('eligible pre-cutoff owned legacy assignment is final actionable fallback', function () {
    config()->set('securaware.legacy_learning.cutover_at', now()->toIso8601String());
    $fixture = learnerDashboardFixture($this);
    app(CourseAssignmentService::class)->cancel($fixture['admin'], $fixture['primaryAssignment'], 'Isolasi legacy.');
    app(CourseAssignmentService::class)->cancel($fixture['admin'], $fixture['attentionAssignment'], 'Isolasi legacy.');
    $fixture['package']->forceFill(['includes_all_modules' => true])->save();
    $module = TrainingModule::create([
        'title' => 'Legacy Milik Learner', 'content_html' => '<p>Kompatibilitas</p>',
        'duration_minutes' => 10, 'status' => 'published', 'is_active' => true,
    ]);
    $eligible = ModuleAssignment::create([
        'tenant_id' => $fixture['tenant']->id, 'user_id' => $fixture['learner']->id,
        'training_module_id' => $module->id, 'status' => 'assigned',
    ]);
    $eligible->forceFill(['created_at' => now()->subHour(), 'updated_at' => now()->subHour()])->save();
    $foreignModule = TrainingModule::create([
        'title' => 'Legacy Learner Lain', 'content_html' => '<p>Privat</p>',
        'duration_minutes' => 10, 'status' => 'published', 'is_active' => true,
    ]);
    $foreign = ModuleAssignment::create([
        'tenant_id' => $fixture['tenant']->id, 'user_id' => User::factory()->create(['tenant_id' => $fixture['tenant']->id])->id,
        'training_module_id' => $foreignModule->id, 'status' => 'assigned',
    ]);
    $foreign->forceFill(['created_at' => now()->subHour(), 'updated_at' => now()->subHour()])->save();

    $projection = app(LearnerDashboardReadModel::class)->forLearner($fixture['learner']);
    expect($projection['primary_action'])->toMatchArray([
        'kind' => 'legacy', 'title' => 'Legacy Milik Learner', 'authoritative_due_at' => null,
    ])->and(json_encode($projection, JSON_THROW_ON_ERROR))->not->toContain('Legacy Learner Lain');
});
