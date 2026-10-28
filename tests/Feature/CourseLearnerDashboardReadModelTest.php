<?php

use App\Enums\AwarenessProgramCompletionPolicy;
use App\Enums\CourseAssignmentStatus;
use App\Enums\UserRole;
use App\Models\ArticleContent;
use App\Models\Course;
use App\Models\CourseItemCompletion;
use App\Models\CourseModule;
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
use App\Services\AwarenessProgramService;
use App\Services\CourseAssignmentService;
use App\Services\CourseLearnerReadModel;
use App\Services\CourseQuizAttemptGrantService;
use App\Services\CourseTargetedRemediationService;
use App\Services\LearnerDashboardReadModel;
use App\Services\LearningPathAssignmentService;
use App\Services\LearningPathService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\HttpKernel\Exception\HttpException;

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
            ->where('dashboard.continue_learning.title', 'Dasar Keamanan Digital')
            ->where('dashboard.continue_learning.next_item', 'Laporkan dengan Aman')
            ->where('dashboard.continue_learning.progress.percentage', 50)
            ->where('dashboard.continue_learning.action_url', route('user.courses.continue', $fixture['primaryAssignment']))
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

    $projection = app(LearnerDashboardReadModel::class)->forLearner($fixture['learner']);
    $contexts = collect($projection['continue_learning']['contexts'])->pluck('label');
    $myLearning = app(CourseLearnerReadModel::class)->assignments($fixture['learner']);
    $courseContexts = collect($myLearning['current_learning'])
        ->firstWhere('id', $fixture['primaryAssignment']->id)['contexts'];

    expect($projection['continue_learning']['action_url'])
        ->toBe(route('user.courses.continue', $fixture['primaryAssignment']))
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

    $response = $this->actingAs($fixture['learner'])->get(route('user.dashboard'))->assertOk();
    $encoded = $response->getContent();

    expect($encoded)
        ->toContain('Dasar Keamanan Digital')
        ->not->toContain((string) $foreign['tenant']->id)
        ->not->toContain('Catatan internal administrator yang tidak boleh terlihat oleh learner.');
});

test('learner Dashboard denies wrong roles and the read model rejects direct misuse', function () {
    $fixture = learnerDashboardFixture($this);

    $this->actingAs($fixture['admin'])->get(route('user.dashboard'))->assertForbidden();
    expect(fn () => app(LearnerDashboardReadModel::class)->forLearner($fixture['admin']))
        ->toThrow(HttpException::class);
});
