<?php

use App\Enums\CourseAssignmentStatus;
use App\Enums\UserRole;
use App\Models\ArticleContent;
use App\Models\AuditLog;
use App\Models\Course;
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
use App\Services\CourseRetirementService;
use App\Services\CourseSequentialAccessService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

function courseQuizRuntimeFixture(bool $required = true, int $attemptLimit = 2): array
{
    $tenant = Tenant::factory()->create();
    $platform = User::factory()->superAdmin()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::User]);
    $package = Package::create([
        'name' => 'Course Quiz', 'slug' => 'course-quiz-'.uniqid(), 'price_monthly' => 100,
        'max_users' => 100, 'features' => ['training'], 'includes_all_modules' => false,
        'is_active' => true, 'is_free' => false,
    ]);
    $subscription = Subscription::create([
        'tenant_id' => $tenant->id, 'package_id' => $package->id, 'kind' => 'standard',
        'status' => 'active', 'started_at' => now()->subMinute(), 'ends_at' => now()->addDay(),
    ]);
    $course = Course::forceCreate(['code' => 'quiz-runtime-'.uniqid(), 'created_by' => $platform->id]);
    $version = CourseVersion::forceCreate([
        'course_id' => $course->id, 'version_number' => 1, 'state' => 'draft',
        'title' => 'Course Quiz Aman', 'learning_objectives' => ['Menguji pemahaman'], 'created_by' => $platform->id,
    ]);
    $module = CourseModule::forceCreate(['course_version_id' => $version->id, 'title' => 'Quiz', 'position' => 1]);
    [$item, $quiz, $questions] = DB::transaction(function () use ($module, $version, $required, $attemptLimit): array {
        $item = LearningItem::forceCreate([
            'course_module_id' => $module->id, 'type' => 'quiz', 'title' => 'Quiz Kontekstual',
            'position' => 1, 'is_required' => $required,
        ]);
        $quiz = Quiz::forceCreate([
            'training_module_id' => null, 'course_version_id' => $version->id, 'purpose' => null,
            'title' => 'Quiz Kontekstual', 'passing_score' => 100, 'duration_minutes' => 15, 'is_active' => true,
        ]);
        QuizPlacement::forceCreate([
            'learning_item_id' => $item->id, 'quiz_id' => $quiz->id,
            'purpose' => 'knowledge_check', 'base_attempt_limit' => $attemptLimit,
            'learner_instructions' => 'Pilih jawaban terbaik.',
        ]);
        $questions = collect([
            QuizQuestion::forceCreate(['quiz_id' => $quiz->id, 'position' => 1, 'question' => 'Pertanyaan satu?', 'options' => ['Salah', 'Benar'], 'correct_index' => 1, 'explanation' => 'Jawaban kedua benar.']),
            QuizQuestion::forceCreate(['quiz_id' => $quiz->id, 'position' => 2, 'question' => 'Pertanyaan dua?', 'options' => ['Benar', 'Salah'], 'correct_index' => 0, 'explanation' => 'Jawaban pertama benar.']),
        ]);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');

        return [$item, $quiz, $questions];
    });
    $next = DB::transaction(function () use ($module, $required): LearningItem {
        $next = LearningItem::forceCreate([
            'course_module_id' => $module->id, 'type' => 'article', 'title' => 'Artikel Berikutnya',
            'position' => 2, 'is_required' => ! $required,
        ]);
        ArticleContent::forceCreate(['learning_item_id' => $next->id, 'content_html' => '<p>Lanjut.</p>']);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');

        return $next;
    });
    $version->forceFill(['state' => 'published', 'published_by' => $platform->id, 'published_at' => now()])->save();
    $course->forceFill(['current_published_version_id' => $version->id])->save();
    $package->courses()->attach($course->id, ['created_by' => $platform->id, 'created_at' => now()]);
    $assignment = app(CourseAssignmentService::class)->create($admin, $learner->id, $course->id);

    return compact('tenant', 'platform', 'admin', 'learner', 'package', 'subscription', 'course', 'version', 'module', 'item', 'quiz', 'questions', 'next', 'assignment');
}

function courseQuizAnswers(QuizAttempt $attempt, iterable $questions, bool $correct): array
{
    $answers = [];
    foreach ($questions as $question) {
        $correctDisplayed = array_search($question->correct_index, $attempt->option_orders[$question->id], true);
        $answers[$question->id] = $correct ? $correctDisplayed : ($correctDisplayed === 0 ? 1 : 0);
    }

    return $answers;
}

function startCourseQuiz($test, array $fixture): QuizAttempt
{
    $response = $test->actingAs($fixture['learner'])->postJson(route('user.courses.items.quiz.start', [$fixture['assignment'], $fixture['item']->id]));
    $response->assertOk()->assertJsonMissing(['correct_index'])->assertJsonMissing(['explanation']);

    return QuizAttempt::findOrFail($response->json('attempt_id'));
}

test('learner starts and resumes one stable shuffled Course Quiz attempt with server-owned lifecycle', function () {
    $fixture = courseQuizRuntimeFixture();
    $attempt = startCourseQuiz($this, $fixture);
    $firstPayload = $this->actingAs($fixture['learner'])->getJson(route('user.courses.items.quiz.attempt', [$fixture['assignment'], $fixture['item']->id, $attempt]))
        ->assertOk()->json();
    $resumed = $this->actingAs($fixture['learner'])->postJson(route('user.courses.items.quiz.start', [$fixture['assignment'], $fixture['item']->id]))
        ->assertOk()->json();

    expect($attempt->attempt_number)->toBe(1)
        ->and($fixture['assignment']->fresh()->status)->toBe(CourseAssignmentStatus::InProgress)
        ->and($resumed['attempt_id'])->toBe($attempt->id)
        ->and($resumed['questions'])->toBe($firstPayload['questions'])
        ->and(QuizAttempt::where('course_assignment_id', $fixture['assignment']->id)->count())->toBe(1);

    $this->actingAs($fixture['learner'])->postJson(route('user.courses.items.quiz.start', [$fixture['assignment'], $fixture['item']->id]), [
        'attempt_number' => 99, 'score' => 100, 'passed' => true,
    ])->assertUnprocessable();
});

test('existing learner can start and submit a Course Quiz after retirement', function () {
    $fixture = courseQuizRuntimeFixture();
    app(CourseRetirementService::class)->retire($fixture['platform'], $fixture['course'], 'Quiz tetap tersedia bagi learner terdaftar.');

    $attempt = startCourseQuiz($this, $fixture);
    $result = $this->actingAs($fixture['learner'])->postJson(
        route('user.courses.items.quiz.submit', [$fixture['assignment'], $fixture['item']->id, $attempt]),
        ['answers' => courseQuizAnswers($attempt, $fixture['questions'], true)],
    )->assertOk()->json();

    expect($result['passed'])->toBeTrue()
        ->and($fixture['assignment']->fresh()->status)->toBe(CourseAssignmentStatus::Completed)
        ->and(QuizAttempt::where('course_assignment_id', $fixture['assignment']->id)->count())->toBe(1)
        ->and(CourseItemCompletion::where('course_assignment_id', $fixture['assignment']->id)
            ->where('learning_item_id', $fixture['item']->id)->count())->toBe(1)
        ->and($fixture['quiz']->fresh()->exists)->toBeTrue();
});

test('learner Quiz page projection exposes runtime state without answer keys', function () {
    $fixture = courseQuizRuntimeFixture();
    $response = $this->actingAs($fixture['learner'])
        ->get(route('user.courses.items.show', [$fixture['assignment'], $fixture['item']->id]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('User/Courses/Show')
            ->where('runtime.requested_item.type', 'quiz')
            ->where('runtime.requested_item.quiz.status', 'available')
            ->where('runtime.requested_item.quiz.attempt_limit', 2));

    expect($response->getContent())->not->toContain('correct_index')
        ->not->toContain('explanation');
});

test('Course Quiz start rejects wrong learner cross tenant locked foreign and non Quiz items', function () {
    $fixture = courseQuizRuntimeFixture();
    $foreign = courseQuizRuntimeFixture();
    $otherLearner = User::factory()->create(['tenant_id' => $fixture['tenant']->id, 'role' => UserRole::User]);

    $this->actingAs($otherLearner)->postJson(route('user.courses.items.quiz.start', [$fixture['assignment'], $fixture['item']->id]))->assertForbidden();
    $this->actingAs($foreign['learner'])->postJson(route('user.courses.items.quiz.start', [$fixture['assignment'], $fixture['item']->id]))->assertForbidden();
    $this->actingAs($fixture['learner'])->postJson(route('user.courses.items.quiz.start', [$fixture['assignment'], $foreign['item']->id]))->assertNotFound();
    $this->actingAs($fixture['learner'])->postJson(route('user.courses.items.quiz.start', [$fixture['assignment'], $fixture['next']->id]))->assertForbidden();
});

test('failed Course Quiz responses remain confidential and final required failure persists Needs Attention', function () {
    $fixture = courseQuizRuntimeFixture(required: true, attemptLimit: 2);
    $attempt = startCourseQuiz($this, $fixture);
    $failed = $this->actingAs($fixture['learner'])->postJson(
        route('user.courses.items.quiz.submit', [$fixture['assignment'], $fixture['item']->id, $attempt]),
        ['answers' => courseQuizAnswers($attempt, $fixture['questions'], false)],
    )->assertOk()->assertJsonMissing(['correct_index'])->assertJsonMissing(['explanation'])->json();

    expect($failed['passed'])->toBeFalse()
        ->and($failed['attempts_remaining'])->toBe(1)
        ->and($fixture['assignment']->fresh()->status)->toBe(CourseAssignmentStatus::InProgress)
        ->and($fixture['assignment']->completions()->count())->toBe(0);
    $this->actingAs($fixture['learner'])->getJson(route('user.courses.items.quiz.review', [$fixture['assignment'], $fixture['item']->id, $attempt]))->assertForbidden();

    $second = startCourseQuiz($this, $fixture);
    $final = $this->actingAs($fixture['learner'])->postJson(
        route('user.courses.items.quiz.submit', [$fixture['assignment'], $fixture['item']->id, $second]),
        ['answers' => courseQuizAnswers($second, $fixture['questions'], false)],
    )->assertOk()->assertJsonMissing(['correct_index'])->assertJsonMissing(['explanation'])->json();

    expect($final['attempts_remaining'])->toBe(0)
        ->and($final['assignment_status'])->toBe('needs_attention')
        ->and($fixture['assignment']->fresh()->status)->toBe(CourseAssignmentStatus::NeedsAttention)
        ->and($fixture['assignment']->completions()->count())->toBe(0);
    $this->actingAs($fixture['learner'])->get(route('user.courses.continue', $fixture['assignment']))
        ->assertRedirect(route('user.courses.items.show', [$fixture['assignment'], $fixture['item']->id]));
});

test('Tenant Admin grants exactly one attempt then learner passes completes Course and unlocks review', function () {
    $fixture = courseQuizRuntimeFixture(required: true, attemptLimit: 1);
    $failedAttempt = startCourseQuiz($this, $fixture);
    $this->actingAs($fixture['learner'])->postJson(
        route('user.courses.items.quiz.submit', [$fixture['assignment'], $fixture['item']->id, $failedAttempt]),
        ['answers' => courseQuizAnswers($failedAttempt, $fixture['questions'], false)],
    )->assertOk();

    $grantRoute = route('tenant.course-assignments.quiz-attempt-grants.store', [$fixture['assignment'], $fixture['item']->id]);
    $this->actingAs($fixture['admin'])->post($grantRoute, ['reason' => 'Remediasi selesai dan learner siap mengulang.'])->assertRedirect();
    expect(CourseQuizAttemptGrant::where('course_assignment_id', $fixture['assignment']->id)->count())->toBe(1)
        ->and($fixture['assignment']->fresh()->status)->toBe(CourseAssignmentStatus::InProgress)
        ->and(AuditLog::where('action', 'course.quiz_extra_attempt_granted')->count())->toBe(1);
    $this->actingAs($fixture['admin'])->post($grantRoute, ['reason' => 'Duplikat'])->assertConflict();
    expect(CourseQuizAttemptGrant::where('course_assignment_id', $fixture['assignment']->id)->count())->toBe(1);

    $passedAttempt = startCourseQuiz($this, $fixture);
    $passed = $this->actingAs($fixture['learner'])->postJson(
        route('user.courses.items.quiz.submit', [$fixture['assignment'], $fixture['item']->id, $passedAttempt]),
        ['answers' => courseQuizAnswers($passedAttempt, $fixture['questions'], true)],
    )->assertOk()->json();
    expect($passed['passed'])->toBeTrue()
        ->and($passed['review_allowed'])->toBeTrue()
        ->and($fixture['assignment']->fresh()->status)->toBe(CourseAssignmentStatus::Completed)
        ->and(CourseItemCompletion::where('course_assignment_id', $fixture['assignment']->id)->where('completion_method', 'quiz')->count())->toBe(1);

    $review = $this->actingAs($fixture['learner'])->getJson(route('user.courses.items.quiz.review', [$fixture['assignment'], $fixture['item']->id, $passedAttempt]))
        ->assertOk()->assertJsonPath('passed', true)->json();
    expect($review['questions'][0])->toHaveKeys(['submitted_answer_index', 'correct_index', 'correct', 'explanation']);

    $replayed = $this->actingAs($fixture['learner'])->postJson(
        route('user.courses.items.quiz.submit', [$fixture['assignment'], $fixture['item']->id, $passedAttempt]),
        ['answers' => courseQuizAnswers($passedAttempt, $fixture['questions'], true)],
    )->assertOk()->json();
    expect($replayed['score'])->toBe($passed['score'])
        ->and(CourseItemCompletion::where('course_assignment_id', $fixture['assignment']->id)->count())->toBe(1);
});

test('optional exhausted Quiz remains incomplete without Needs Attention and next required item stays accessible', function () {
    $fixture = courseQuizRuntimeFixture(required: false, attemptLimit: 1);
    $attempt = startCourseQuiz($this, $fixture);
    $result = $this->actingAs($fixture['learner'])->postJson(
        route('user.courses.items.quiz.submit', [$fixture['assignment'], $fixture['item']->id, $attempt]),
        ['answers' => courseQuizAnswers($attempt, $fixture['questions'], false)],
    )->assertOk()->json();

    expect($result['attempts_remaining'])->toBe(0)
        ->and($fixture['assignment']->fresh()->status)->toBe(CourseAssignmentStatus::InProgress)
        ->and($fixture['assignment']->completions()->where('learning_item_id', $fixture['item']->id)->exists())->toBeFalse()
        ->and(app(CourseSequentialAccessService::class)->itemState($fixture['assignment'], $fixture['next']->id)['accessible'])->toBeTrue();
});

test('grant validates role tenant reason subscription and authoritative request fields', function () {
    $fixture = courseQuizRuntimeFixture(required: true, attemptLimit: 1);
    $attempt = startCourseQuiz($this, $fixture);
    $this->actingAs($fixture['learner'])->postJson(
        route('user.courses.items.quiz.submit', [$fixture['assignment'], $fixture['item']->id, $attempt]),
        ['answers' => courseQuizAnswers($attempt, $fixture['questions'], false)],
    );
    $route = route('tenant.course-assignments.quiz-attempt-grants.store', [$fixture['assignment'], $fixture['item']->id]);

    $this->actingAs($fixture['learner'])->post($route, ['reason' => 'Tidak berwenang'])->assertForbidden();
    $this->actingAs($fixture['admin'])->post($route, ['reason' => '   '])->assertSessionHasErrors('reason');
    $this->actingAs($fixture['admin'])->post($route, ['reason' => 'Valid', 'quantity' => 4])->assertSessionHasErrors('quantity');
    $this->actingAs($fixture['admin'])->post(
        route('tenant.course-assignments.quiz-attempt-grants.store', [$fixture['assignment'], $fixture['next']->id]),
        ['reason' => 'Item bukan blocker'],
    )->assertUnprocessable();

    $foreign = courseQuizRuntimeFixture();
    $this->actingAs($foreign['admin'])->post($route, ['reason' => 'Lintas tenant'])->assertForbidden();
    $fixture['subscription']->update(['ends_at' => now()]);
    $this->actingAs($fixture['admin'])->post($route, ['reason' => 'Subscription habis'])->assertForbidden();
    expect(CourseQuizAttemptGrant::where('course_assignment_id', $fixture['assignment']->id)->count())->toBe(0);
});

test('Tenant Admin Needs Attention page is own-tenant allowlisted and contains no answers', function () {
    $fixture = courseQuizRuntimeFixture(required: true, attemptLimit: 1);
    $attempt = startCourseQuiz($this, $fixture);
    $this->actingAs($fixture['learner'])->postJson(
        route('user.courses.items.quiz.submit', [$fixture['assignment'], $fixture['item']->id, $attempt]),
        ['answers' => courseQuizAnswers($attempt, $fixture['questions'], false)],
    )->assertOk();

    $response = $this->actingAs($fixture['admin'])->get(route('tenant.course-assignments.needs-attention'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Tenant/CourseAssignments/NeedsAttention')
            ->has('assignments', 1)
            ->where('assignments.0.assignment_id', $fixture['assignment']->id)
            ->where('assignments.0.learning_item_id', $fixture['item']->id)
            ->where('assignments.0.quiz_title', 'Quiz Kontekstual')
            ->where('assignments.0.attempts_used', 1)
            ->where('assignments.0.attempt_limit', 1));
    expect($response->getContent())->not->toContain('correct_index')
        ->not->toContain('explanation')
        ->not->toContain('Jawaban kedua benar');

    $this->actingAs($fixture['learner'])->get(route('tenant.course-assignments.needs-attention'))->assertForbidden();
    $foreign = courseQuizRuntimeFixture(required: true, attemptLimit: 1);
    $this->actingAs($foreign['admin'])->get(route('tenant.course-assignments.needs-attention'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->has('assignments', 0));
});

test('subscription expiry blocks start and submission while preserving attempts and package removal does not', function () {
    $fixture = courseQuizRuntimeFixture();
    $attempt = startCourseQuiz($this, $fixture);
    $fixture['subscription']->update(['ends_at' => now()]);

    $this->actingAs($fixture['learner'])->postJson(route('user.courses.items.quiz.start', [$fixture['assignment'], $fixture['item']->id]))->assertForbidden();
    $this->actingAs($fixture['learner'])->postJson(
        route('user.courses.items.quiz.submit', [$fixture['assignment'], $fixture['item']->id, $attempt]),
        ['answers' => courseQuizAnswers($attempt, $fixture['questions'], true)],
    )->assertForbidden();
    expect($attempt->fresh()->status)->toBe('in_progress');

    $fixture['subscription']->update(['ends_at' => now()->addDay()]);
    $fixture['package']->courses()->detach($fixture['course']->id);
    $this->actingAs($fixture['learner'])->postJson(
        route('user.courses.items.quiz.submit', [$fixture['assignment'], $fixture['item']->id, $attempt]),
        ['answers' => courseQuizAnswers($attempt, $fixture['questions'], true)],
    )->assertOk()->assertJsonPath('passed', true);
});

test('expired attempt is terminal server-side and exhausted required Quiz becomes Needs Attention', function () {
    $fixture = courseQuizRuntimeFixture(required: true, attemptLimit: 1);
    $attempt = startCourseQuiz($this, $fixture);
    $attempt->forceFill(['deadline_at' => now()->subSecond()])->save();

    $this->actingAs($fixture['learner'])
        ->postJson(route('user.courses.items.quiz.start', [$fixture['assignment'], $fixture['item']->id]))
        ->assertUnprocessable();
    expect($attempt->fresh()->status)->toBe('expired')
        ->and($attempt->fresh()->answers)->toBeNull()
        ->and($fixture['assignment']->fresh()->status)->toBe(CourseAssignmentStatus::NeedsAttention)
        ->and($fixture['assignment']->completions()->count())->toBe(0);
});

test('cancelled assignment cannot submit and preserves the in-progress Course Quiz attempt', function () {
    $fixture = courseQuizRuntimeFixture();
    $attempt = startCourseQuiz($this, $fixture);
    app(CourseAssignmentService::class)->cancel($fixture['admin'], $fixture['assignment'], 'Program dihentikan.');

    $this->actingAs($fixture['learner'])->postJson(
        route('user.courses.items.quiz.submit', [$fixture['assignment'], $fixture['item']->id, $attempt]),
        ['answers' => courseQuizAnswers($attempt, $fixture['questions'], true)],
    )->assertForbidden();
    expect($attempt->fresh()->status)->toBe('in_progress')
        ->and($fixture['assignment']->fresh()->status)->toBe(CourseAssignmentStatus::Cancelled);
});

test('cancellation wins against a stale extra-attempt grant request without creating a grant', function () {
    $fixture = courseQuizRuntimeFixture(required: true, attemptLimit: 1);
    $attempt = startCourseQuiz($this, $fixture);
    $this->actingAs($fixture['learner'])->postJson(
        route('user.courses.items.quiz.submit', [$fixture['assignment'], $fixture['item']->id, $attempt]),
        ['answers' => courseQuizAnswers($attempt, $fixture['questions'], false)],
    )->assertOk();
    expect($fixture['assignment']->fresh()->status)->toBe(CourseAssignmentStatus::NeedsAttention);

    app(CourseAssignmentService::class)->cancel($fixture['admin'], $fixture['assignment']->fresh(), 'Program dihentikan sebelum grant.');
    $this->actingAs($fixture['admin'])->post(
        route('tenant.course-assignments.quiz-attempt-grants.store', [$fixture['assignment'], $fixture['item']->id]),
        ['reason' => 'Permintaan stale setelah pembatalan.'],
    )->assertConflict();

    expect(CourseQuizAttemptGrant::where('course_assignment_id', $fixture['assignment']->id)->count())->toBe(0)
        ->and(AuditLog::where('action', 'course.quiz_extra_attempt_granted')->where('tenant_id', $fixture['tenant']->id)->count())->toBe(0)
        ->and($fixture['assignment']->fresh()->status)->toBe(CourseAssignmentStatus::Cancelled);
});

test('database rejects invalid Course linkage and a duplicate active attempt', function () {
    $fixture = courseQuizRuntimeFixture();
    $foreign = courseQuizRuntimeFixture();
    $attempt = startCourseQuiz($this, $fixture);

    expect(fn () => QuizAttempt::forceCreate([
        'quiz_id' => $fixture['quiz']->id,
        'user_id' => $fixture['learner']->id,
        'tenant_id' => $fixture['tenant']->id,
        'course_assignment_id' => $fixture['assignment']->id,
        'learning_item_id' => $foreign['item']->id,
        'attempt_number' => 2,
        'status' => 'submitted',
        'started_at' => now(),
        'submitted_at' => now(),
        'score' => 0,
        'passed' => false,
    ]))->toThrow(QueryException::class);

    expect(fn () => QuizAttempt::forceCreate([
        'quiz_id' => $fixture['quiz']->id,
        'user_id' => $fixture['learner']->id,
        'tenant_id' => $fixture['tenant']->id,
        'course_assignment_id' => $fixture['assignment']->id,
        'learning_item_id' => $fixture['item']->id,
        'attempt_number' => 2,
        'status' => 'in_progress',
        'started_at' => now(),
        'question_order' => $attempt->question_order,
        'option_orders' => $attempt->option_orders,
    ]))->toThrow(QueryException::class);
});
