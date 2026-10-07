<?php

use App\Models\ModuleAssignment;
use App\Models\Package;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\QuizQuestion;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TrainingModule;
use App\Models\User;
use Illuminate\Support\Carbon;

function makeQuizCbtFixture(): array
{
    $tenant = Tenant::factory()->create();
    $Package = Package::create(['name' => 'Quiz-'.uniqid(), 'slug' => 'quiz-'.uniqid(), 'price_monthly' => 100, 'max_users' => 100, 'features' => ['training'], 'includes_all_modules' => true, 'is_active' => true]);
    Subscription::create(['tenant_id' => $tenant->id, 'package_id' => $Package->id, 'status' => 'active', 'started_at' => now()]);
    $user = User::factory()->create(['tenant_id' => $tenant->id]);
    $module = TrainingModule::create(['title' => 'Phishing', 'content' => 'x', 'duration_minutes' => 10, 'status' => 'published', 'is_active' => true]);
    $quiz = Quiz::create(['training_module_id' => $module->id, 'title' => 'Quiz P', 'passing_score' => 50, 'duration_minutes' => 30]);
    $module->update(['posttest_quiz_id' => $quiz->id]);

    $q1 = QuizQuestion::create(['quiz_id' => $quiz->id, 'question' => 'Q1?', 'options' => ['A', 'B'], 'correct_index' => 0]);
    $q2 = QuizQuestion::create(['quiz_id' => $quiz->id, 'question' => 'Q2?', 'options' => ['C', 'D'], 'correct_index' => 1]);

    $assignment = ModuleAssignment::create([
        'user_id' => $user->id,
        'tenant_id' => $tenant->id,
        'training_module_id' => $module->id,
        'status' => 'assigned',
    ]);

    return [$user, $quiz, $q1, $q2, $assignment];
}

test('start creates attempt with deadline and randomization', function () {
    [$user, $quiz, $q1, $q2, $assignment] = makeQuizCbtFixture();

    $response = $this->actingAs($user)
        ->postJson(route('user.training.quiz.start', $assignment))
        ->assertOk();

    $data = $response->json();

    expect($data)->toHaveKeys(['attempt_id', 'quiz', 'questions', 'deadline_at', 'started_at']);
    expect($data['questions'])->toHaveCount(2);
    expect($data['questions'][0])->not->toHaveKey('correct_index');

    $attempt = QuizAttempt::find($data['attempt_id']);
    expect($attempt->status)->toBe('in_progress');
    expect($attempt->deadline_at)->not->toBeNull();
    expect($attempt->question_order)->toHaveCount(2);
    expect($attempt->option_orders)->toHaveKeys([$q1->id, $q2->id]);
});

test('attempt payload does not contain correct_index', function () {
    [$user, $quiz, $q1, $q2, $assignment] = makeQuizCbtFixture();

    $response = $this->actingAs($user)
        ->postJson(route('user.training.quiz.start', $assignment))
        ->assertOk();

    $data = $response->json();

    foreach ($data['questions'] as $question) {
        expect($question)->not->toHaveKey('correct_index');
    }
});

test('submit before deadline creates submitted attempt with correct score', function () {
    [$user, $quiz, $q1, $q2, $assignment] = makeQuizCbtFixture();

    $startResponse = $this->actingAs($user)
        ->postJson(route('user.training.quiz.start', $assignment))
        ->assertOk();

    $attemptId = $startResponse->json('attempt_id');
    $attempt = QuizAttempt::find($attemptId);

    // Map jawaban ke posisi teracak
    $answers = [];
    $optionOrderQ1 = $attempt->option_orders[$q1->id];
    $optionOrderQ2 = $attempt->option_orders[$q2->id];

    // Cari posisi shuffled yang mengarah ke correct_index
    $shuffledIndexQ1 = array_search(0, $optionOrderQ1); // correct_index q1 = 0
    $shuffledIndexQ2 = array_search(1, $optionOrderQ2); // correct_index q2 = 1

    $answers[$q1->id] = $shuffledIndexQ1;
    $answers[$q2->id] = $shuffledIndexQ2;

    $this->actingAs($user)
        ->postJson(route('user.training.quiz.submit', $attemptId), ['answers' => $answers])
        ->assertOk()
        ->assertJson(['score' => 100, 'passed' => true, 'status' => 'submitted']);

    $this->assertDatabaseHas('quiz_attempts', [
        'id' => $attemptId,
        'status' => 'submitted',
        'score' => 100,
        'passed' => true,
    ]);

    $this->assertDatabaseHas('module_assignments', [
        'id' => $assignment->id,
        'status' => 'completed',
        'score' => 100,
    ]);
});

test('submit after deadline creates expired attempt', function () {
    [$user, $quiz, $q1, $q2, $assignment] = makeQuizCbtFixture();

    $startResponse = $this->actingAs($user)
        ->postJson(route('user.training.quiz.start', $assignment))
        ->assertOk();

    $attemptId = $startResponse->json('attempt_id');
    $attempt = QuizAttempt::find($attemptId);

    // Paksa deadline lewat
    $attempt->update(['deadline_at' => now()->subMinutes(5)]);

    $answers = [];
    $answers[$q1->id] = array_search(0, $attempt->option_orders[$q1->id]);
    $answers[$q2->id] = array_search(1, $attempt->option_orders[$q2->id]);

    $this->actingAs($user)
        ->postJson(route('user.training.quiz.submit', $attemptId), ['answers' => $answers])
        ->assertOk()
        ->assertJson(['status' => 'expired']);

    $this->assertDatabaseHas('quiz_attempts', [
        'id' => $attemptId,
        'status' => 'expired',
        'score' => null,
        'passed' => false,
        'answers' => null,
    ]);
    $this->assertDatabaseHas('module_assignments', [
        'id' => $assignment->id,
        'status' => 'assigned',
        'completed_at' => null,
    ]);
    $this->assertDatabaseHas('audit_logs', ['action' => 'quiz.expired']);
});

test('submission just before deadline is scored normally', function () {
    Carbon::setTestNow('2026-10-07 10:00:00');
    [$user, $quiz, $q1, $q2, $assignment] = makeQuizCbtFixture();

    $startResponse = $this->actingAs($user)
        ->postJson(route('user.training.quiz.start', $assignment))
        ->assertOk();
    $attempt = QuizAttempt::findOrFail($startResponse->json('attempt_id'));
    $attempt->update(['deadline_at' => now()->addSecond()]);
    $answers = [
        $q1->id => array_search(0, $attempt->option_orders[$q1->id]),
        $q2->id => array_search(1, $attempt->option_orders[$q2->id]),
    ];

    $this->postJson(route('user.training.quiz.submit', $attempt), ['answers' => $answers])
        ->assertOk()
        ->assertJson(['status' => 'submitted', 'score' => 100, 'passed' => true]);

    Carbon::setTestNow();
});

test('terminal attempt cannot be submitted twice', function () {
    [$user, $quiz, $q1, $q2, $assignment] = makeQuizCbtFixture();
    $attemptId = $this->actingAs($user)
        ->postJson(route('user.training.quiz.start', $assignment))
        ->assertOk()
        ->json('attempt_id');
    $attempt = QuizAttempt::findOrFail($attemptId);
    $answers = [
        $q1->id => array_search(0, $attempt->option_orders[$q1->id]),
        $q2->id => array_search(1, $attempt->option_orders[$q2->id]),
    ];

    $this->postJson(route('user.training.quiz.submit', $attempt), ['answers' => $answers])->assertOk();
    $this->postJson(route('user.training.quiz.submit', $attempt), ['answers' => $answers])->assertUnprocessable();

    expect(QuizAttempt::findOrFail($attemptId)->status)->toBe('submitted');
});

test('already expired attempt cannot be submitted again', function () {
    [$user, $quiz, $q1, $q2, $assignment] = makeQuizCbtFixture();
    $attemptId = $this->actingAs($user)
        ->postJson(route('user.training.quiz.start', $assignment))
        ->assertOk()
        ->json('attempt_id');
    QuizAttempt::whereKey($attemptId)->update([
        'status' => 'expired',
        'submitted_at' => now(),
        'passed' => false,
    ]);

    $this->postJson(route('user.training.quiz.submit', $attemptId), ['answers' => [$q1->id => 0]])
        ->assertUnprocessable();
});

test('expired in_progress attempt is finalized on next start', function () {
    [$user, $quiz, $q1, $q2, $assignment] = makeQuizCbtFixture();

    // Buat attempt pertama
    $firstResponse = $this->actingAs($user)
        ->postJson(route('user.training.quiz.start', $assignment))
        ->assertOk();

    $firstAttemptId = $firstResponse->json('attempt_id');
    $firstAttempt = QuizAttempt::find($firstAttemptId);

    // Paksa deadline lewat
    $firstAttempt->update(['deadline_at' => now()->subMinutes(5)]);

    // Start lagi
    $this->actingAs($user)
        ->postJson(route('user.training.quiz.start', $assignment))
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Attempt kedaluwarsa telah diselesaikan. Attempt berikutnya tersedia setelah masa tunggu 2 jam.');

    // Attempt pertama harus expired
    $firstAttempt->refresh();
    expect($firstAttempt->status)->toBe('expired');

    expect(QuizAttempt::where('user_id', $user->id)->count())->toBe(1);
});

test('cannot start quiz after passing', function () {
    [$user, $quiz, $q1, $q2, $assignment] = makeQuizCbtFixture();

    // Start dan lulus
    $startResponse = $this->actingAs($user)
        ->postJson(route('user.training.quiz.start', $assignment))
        ->assertOk();

    $attemptId = $startResponse->json('attempt_id');
    $attempt = QuizAttempt::find($attemptId);

    $optionOrderQ1 = $attempt->option_orders[$q1->id];
    $optionOrderQ2 = $attempt->option_orders[$q2->id];

    $shuffledIndexQ1 = array_search(0, $optionOrderQ1);
    $shuffledIndexQ2 = array_search(1, $optionOrderQ2);

    $answers = [
        $q1->id => $shuffledIndexQ1,
        $q2->id => $shuffledIndexQ2,
    ];

    $this->actingAs($user)
        ->postJson(route('user.training.quiz.submit', $attemptId), ['answers' => $answers])
        ->assertOk()
        ->assertJson(['passed' => true]);

    // Coba start lagi
    $this->actingAs($user)
        ->postJson(route('user.training.quiz.start', $assignment))
        ->assertStatus(422)
        ->assertJson(['message' => 'Assignment sudah selesai. Tidak dapat memulai assessment baru.']);
});

test('user cannot access another user attempt', function () {
    [$user, $quiz, $q1, $q2, $assignment] = makeQuizCbtFixture();
    $other = User::factory()->create(['tenant_id' => $user->tenant_id]);

    $startResponse = $this->actingAs($user)
        ->postJson(route('user.training.quiz.start', $assignment))
        ->assertOk();

    $attemptId = $startResponse->json('attempt_id');

    $this->actingAs($other)
        ->getJson(route('user.training.quiz.attempt', $attemptId))
        ->assertForbidden();

    $this->actingAs($other)
        ->postJson(route('user.training.quiz.submit', $attemptId), ['answers' => []])
        ->assertForbidden();
});

test('continuing in_progress attempt returns same attempt', function () {
    [$user, $quiz, $q1, $q2, $assignment] = makeQuizCbtFixture();

    $firstResponse = $this->actingAs($user)
        ->postJson(route('user.training.quiz.start', $assignment))
        ->assertOk();

    $firstAttemptId = $firstResponse->json('attempt_id');

    // Start lagi tanpa submit
    $secondResponse = $this->actingAs($user)
        ->postJson(route('user.training.quiz.start', $assignment))
        ->assertOk();

    $secondAttemptId = $secondResponse->json('attempt_id');

    expect($secondAttemptId)->toBe($firstAttemptId);
});

test('completed assignment quiz page redirects to terminal training state', function () {
    [$user, $quiz, $q1, $q2, $assignment] = makeQuizCbtFixture();

    // Buat attempt lulus
    $startResponse = $this->actingAs($user)
        ->postJson(route('user.training.quiz.start', $assignment))
        ->assertOk();

    $attemptId = $startResponse->json('attempt_id');
    $attempt = QuizAttempt::find($attemptId);

    $optionOrderQ1 = $attempt->option_orders[$q1->id];
    $optionOrderQ2 = $attempt->option_orders[$q2->id];

    $shuffledIndexQ1 = array_search(0, $optionOrderQ1);
    $shuffledIndexQ2 = array_search(1, $optionOrderQ2);

    $answers = [
        $q1->id => $shuffledIndexQ1,
        $q2->id => $shuffledIndexQ2,
    ];

    $this->actingAs($user)
        ->postJson(route('user.training.quiz.submit', $attemptId), ['answers' => $answers])
        ->assertOk();

    // Akses halaman quiz
    $this->actingAs($user)
        ->get(route('user.training.quiz', $assignment))
        ->assertRedirect(route('user.training.show', $assignment))
        ->assertSessionHasErrors('quiz');
});
