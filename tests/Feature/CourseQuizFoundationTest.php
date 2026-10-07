<?php

use App\Models\LearningItem;
use App\Models\ModuleAssignment;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\QuizPlacement;
use App\Models\QuizQuestion;
use App\Models\Tenant;
use App\Models\TrainingModule;
use App\Models\User;
use App\Services\AssessmentLifecycle;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../Support/CourseCurriculum.php';

test('quiz ownership accepts legacy or Course ownership exclusively', function () {
    $creator = User::factory()->superAdmin()->create();
    $legacyModule = TrainingModule::create(['title' => 'Legacy', 'content' => 'Legacy', 'duration_minutes' => 10]);
    $legacy = Quiz::create(['training_module_id' => $legacyModule->id, 'title' => 'Legacy Quiz', 'passing_score' => 70]);
    [, $version, $courseModule] = curriculumDraft($creator);
    $courseQuiz = curriculumCourseQuiz($version->id);

    DB::transaction(function () use ($courseModule, $courseQuiz): void {
        $item = LearningItem::forceCreate([
            'course_module_id' => $courseModule->id,
            'type' => 'quiz',
            'title' => 'Course Quiz Item',
            'position' => 1,
        ]);
        QuizPlacement::forceCreate([
            'learning_item_id' => $item->id,
            'quiz_id' => $courseQuiz->id,
            'purpose' => 'posttest',
            'base_attempt_limit' => 3,
        ]);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
    });

    curriculumRejects(fn () => curriculumCourseQuiz($version->id, 'Orphan Course Quiz'));

    expect($legacy->fresh()->purpose)->toBe('posttest')
        ->and($legacy->course_version_id)->toBeNull()
        ->and($courseQuiz->training_module_id)->toBeNull()
        ->and($courseQuiz->purpose)->toBeNull()
        ->and($courseQuiz->courseVersion->is($version))->toBeTrue();

    curriculumRejects(fn () => Quiz::forceCreate([
        'training_module_id' => $legacyModule->id,
        'course_version_id' => $version->id,
        'purpose' => 'posttest',
        'title' => 'Dual Owner',
        'passing_score' => 70,
    ]));
    curriculumRejects(fn () => Quiz::forceCreate([
        'training_module_id' => null,
        'course_version_id' => null,
        'purpose' => null,
        'title' => 'No Owner',
        'passing_score' => 70,
    ]));
    curriculumRejects(fn () => Quiz::forceCreate([
        'training_module_id' => null,
        'course_version_id' => $version->id,
        'purpose' => 'posttest',
        'title' => 'Course Purpose Salah',
        'passing_score' => 70,
    ]));
});

test('legacy replacement history keeps role semantics while current assessments resolve from module pointers', function () {
    $module = TrainingModule::create(['title' => 'Legacy', 'content' => 'Legacy', 'duration_minutes' => 10]);
    $pretests = collect(range(1, 3))->map(fn (int $number) => Quiz::create([
        'training_module_id' => $module->id,
        'title' => "Pretest {$number}",
        'passing_score' => 70,
        'purpose' => 'pretest',
    ]));
    $posttests = collect(range(1, 3))->map(fn (int $number) => Quiz::create([
        'training_module_id' => $module->id,
        'title' => "Posttest {$number}",
        'passing_score' => 70,
        'purpose' => 'posttest',
    ]));
    $module->update([
        'pretest_quiz_id' => $pretests->last()->id,
        'posttest_quiz_id' => $posttests->last()->id,
    ]);

    $lifecycle = app(AssessmentLifecycle::class);

    expect($module->quizzes()->where('purpose', 'pretest')->count())->toBe(3)
        ->and($module->quizzes()->where('purpose', 'posttest')->count())->toBe(3)
        ->and($pretests->pluck('purpose')->unique()->all())->toBe(['pretest'])
        ->and($posttests->pluck('purpose')->unique()->all())->toBe(['posttest'])
        ->and($lifecycle->quiz($module->fresh(), 'pretest')?->id)->toBe($pretests->last()->id)
        ->and($lifecycle->quiz($module->fresh(), 'posttest')?->id)->toBe($posttests->last()->id);
});

test('historical posttest attempts remain valid after the current pointer moves to a replacement', function () {
    $tenant = Tenant::factory()->create();
    $learner = User::factory()->create(['tenant_id' => $tenant->id]);
    $module = TrainingModule::create(['title' => 'Legacy', 'content' => 'Legacy', 'duration_minutes' => 10]);
    $historical = Quiz::create(['training_module_id' => $module->id, 'title' => 'Historical', 'passing_score' => 70, 'purpose' => 'posttest']);
    Quiz::create(['training_module_id' => $module->id, 'title' => 'Replacement', 'passing_score' => 70, 'purpose' => 'posttest']);
    $current = Quiz::create(['training_module_id' => $module->id, 'title' => 'Current', 'passing_score' => 70, 'purpose' => 'posttest']);
    $module->update(['posttest_quiz_id' => $current->id]);
    $assignment = ModuleAssignment::create([
        'tenant_id' => $tenant->id,
        'user_id' => $learner->id,
        'training_module_id' => $module->id,
        'status' => 'completed',
        'score' => 100,
        'completed_at' => now(),
    ]);
    $attempt = QuizAttempt::create([
        'quiz_id' => $historical->id,
        'user_id' => $learner->id,
        'tenant_id' => $tenant->id,
        'status' => 'submitted',
        'score' => 100,
        'passed' => true,
        'answers' => [],
        'submitted_at' => now(),
    ]);

    expect($attempt->fresh()->quiz_id)->toBe($historical->id)
        ->and($historical->fresh()->purpose)->toBe('posttest')
        ->and($assignment->fresh()->training_module_id)->toBe($module->id)
        ->and(app(AssessmentLifecycle::class)->quiz($module->fresh(), 'posttest')?->id)->toBe($current->id);
});

test('quiz placement enforces purpose attempts uniqueness and same Course Version', function () {
    $creator = User::factory()->superAdmin()->create();
    [, $versionA, $moduleA] = curriculumDraft($creator);
    [, $versionB] = curriculumDraft($creator);
    $quizA = curriculumCourseQuiz($versionA->id, 'Quiz A');
    $legacyModule = TrainingModule::create(['title' => 'Legacy', 'content' => 'Legacy', 'duration_minutes' => 10]);
    $legacyQuiz = Quiz::create(['training_module_id' => $legacyModule->id, 'title' => 'Legacy', 'passing_score' => 70]);

    DB::transaction(function () use ($moduleA, $quizA): void {
        $item = LearningItem::forceCreate([
            'course_module_id' => $moduleA->id,
            'type' => 'quiz',
            'title' => 'Quiz Item',
            'position' => 1,
        ]);
        QuizPlacement::forceCreate([
            'learning_item_id' => $item->id,
            'quiz_id' => $quizA->id,
            'purpose' => 'module_quiz',
            'base_attempt_limit' => 3,
        ]);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
    });

    curriculumRejects(fn () => DB::table('quizzes')
        ->where('id', $quizA->id)
        ->update(['course_version_id' => $versionB->id]));

    foreach ([
        [$versionB->id, null, 'knowledge_check', 1],
        [null, $legacyQuiz, 'knowledge_check', 1],
        [$versionA->id, null, 'final', 1],
        [$versionA->id, null, 'posttest', 0],
        [$versionA->id, null, 'posttest', 101],
    ] as [$quizVersionId, $existingQuiz, $purpose, $limit]) {
        curriculumRejects(function () use ($moduleA, $quizVersionId, $existingQuiz, $purpose, $limit): void {
            $quiz = $existingQuiz ?? curriculumCourseQuiz($quizVersionId, 'Invalid Placement Quiz');
            $item = LearningItem::forceCreate([
                'course_module_id' => $moduleA->id,
                'type' => 'quiz',
                'title' => 'Invalid Placement',
                'position' => 2,
            ]);
            QuizPlacement::forceCreate([
                'learning_item_id' => $item->id,
                'quiz_id' => $quiz->id,
                'purpose' => $purpose,
                'base_attempt_limit' => $limit,
            ]);
        });
    }

    curriculumRejects(function () use ($moduleA, $quizA): void {
        $item = LearningItem::forceCreate([
            'course_module_id' => $moduleA->id,
            'type' => 'quiz',
            'title' => 'Quiz Dipakai Lagi',
            'position' => 2,
        ]);
        QuizPlacement::forceCreate([
            'learning_item_id' => $item->id,
            'quiz_id' => $quizA->id,
            'purpose' => 'posttest',
            'base_attempt_limit' => 1,
        ]);
    });
});

test('quiz questions have deterministic positive unique positions and validated answer data', function () {
    $module = TrainingModule::create(['title' => 'Legacy', 'content' => 'Legacy', 'duration_minutes' => 10]);
    $quiz = Quiz::create(['training_module_id' => $module->id, 'title' => 'Ordered Quiz', 'passing_score' => 70]);
    $first = QuizQuestion::create(['quiz_id' => $quiz->id, 'question' => 'Pertama?', 'options' => ['A', 'B'], 'correct_index' => 0]);
    $second = QuizQuestion::create(['quiz_id' => $quiz->id, 'question' => 'Kedua?', 'options' => ['A', 'B'], 'correct_index' => 1]);

    expect($first->position)->toBe(1)
        ->and($second->position)->toBe(2)
        ->and($quiz->questions()->pluck('id')->all())->toBe([$first->id, $second->id]);

    curriculumRejects(fn () => QuizQuestion::forceCreate([
        'quiz_id' => $quiz->id, 'position' => 2, 'question' => 'Duplikat?',
        'options' => ['A', 'B'], 'correct_index' => 0,
    ]));
    curriculumRejects(fn () => QuizQuestion::forceCreate([
        'quiz_id' => $quiz->id, 'position' => 0, 'question' => 'Nol?',
        'options' => ['A', 'B'], 'correct_index' => 0,
    ]));
    curriculumRejects(fn () => QuizQuestion::forceCreate([
        'quiz_id' => $quiz->id, 'position' => 3, 'question' => '  ',
        'options' => ['A', 'B'], 'correct_index' => 0,
    ]));
    curriculumRejects(fn () => QuizQuestion::forceCreate([
        'quiz_id' => $quiz->id, 'position' => 3, 'question' => 'Kurang opsi?',
        'options' => ['A'], 'correct_index' => 0,
    ]));
    curriculumRejects(fn () => QuizQuestion::forceCreate([
        'quiz_id' => $quiz->id, 'position' => 3, 'question' => 'Index salah?',
        'options' => ['A', 'B'], 'correct_index' => 2,
    ]));
    curriculumRejects(fn () => DB::table('quiz_questions')->insert([
        'quiz_id' => $quiz->id,
        'position' => 3,
        'question' => 'Bukan array?',
        'options' => '{}',
        'correct_index' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]));
});

test('terminal attempts protect legacy quiz and questions from destructive authoring', function () {
    $tenant = Tenant::factory()->create();
    $learner = User::factory()->create(['tenant_id' => $tenant->id]);
    $module = TrainingModule::create(['title' => 'Legacy', 'content' => 'Legacy', 'duration_minutes' => 10]);
    $quiz = Quiz::create(['training_module_id' => $module->id, 'title' => 'Historical Quiz', 'passing_score' => 70]);
    $question = QuizQuestion::create(['quiz_id' => $quiz->id, 'question' => 'Historis?', 'options' => ['A', 'B'], 'correct_index' => 0]);
    $assignment = ModuleAssignment::create([
        'tenant_id' => $tenant->id,
        'user_id' => $learner->id,
        'training_module_id' => $module->id,
        'status' => 'completed',
        'completed_at' => now(),
    ]);
    QuizAttempt::create([
        'quiz_id' => $quiz->id,
        'user_id' => $learner->id,
        'tenant_id' => $tenant->id,
        'status' => 'submitted',
        'score' => 100,
        'passed' => true,
        'answers' => [$question->id => 0],
        'submitted_at' => now(),
    ]);

    curriculumRejects(fn () => $quiz->delete());
    curriculumRejects(fn () => $quiz->update(['title' => 'Diubah']));
    curriculumRejects(fn () => $question->delete());
    curriculumRejects(fn () => $question->update(['question' => 'Diubah?']));
    curriculumRejects(fn () => QuizQuestion::create([
        'quiz_id' => $quiz->id, 'question' => 'Tambahan?', 'options' => ['A', 'B'], 'correct_index' => 0,
    ]));

    expect($assignment->exists)->toBeTrue();
});

test('draft Course Quiz remains editable before publication', function () {
    $creator = User::factory()->superAdmin()->create();
    [, $version, $module] = curriculumDraft($creator);
    $quiz = curriculumCourseQuiz($version->id);
    $question = QuizQuestion::create(['quiz_id' => $quiz->id, 'question' => 'Draft?', 'options' => ['A', 'B'], 'correct_index' => 0]);

    DB::transaction(function () use ($module, $quiz): void {
        $item = LearningItem::forceCreate([
            'course_module_id' => $module->id,
            'type' => 'quiz',
            'title' => 'Quiz Draft',
            'position' => 1,
        ]);
        QuizPlacement::forceCreate([
            'learning_item_id' => $item->id,
            'quiz_id' => $quiz->id,
            'purpose' => 'pretest',
            'base_attempt_limit' => 1,
        ]);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
    });

    $quiz->update(['title' => 'Quiz Draft Baru']);
    $question->update(['question' => 'Draft baru?']);

    expect($quiz->fresh()->title)->toBe('Quiz Draft Baru')
        ->and($question->fresh()->question)->toBe('Draft baru?');
});

test('legacy Platform Quiz routes do not expose or mutate Course-owned Quiz', function () {
    $creator = User::factory()->superAdmin()->create();
    [, $version, $module] = curriculumDraft($creator);
    $quiz = curriculumCourseQuiz($version->id);

    DB::transaction(function () use ($module, $quiz): void {
        $item = LearningItem::forceCreate([
            'course_module_id' => $module->id,
            'type' => 'quiz',
            'title' => 'Dormant Quiz',
            'position' => 1,
        ]);
        QuizPlacement::forceCreate([
            'learning_item_id' => $item->id,
            'quiz_id' => $quiz->id,
            'purpose' => 'knowledge_check',
            'base_attempt_limit' => 1,
        ]);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
    });

    $this->actingAs($creator)->get(route('platform.quizzes.show', $quiz))->assertNotFound();
    $this->post(route('platform.quizzes.questions.store', $quiz), [
        'question' => 'Tidak boleh',
        'options' => ['A', 'B'],
        'correct_index' => 0,
    ])->assertNotFound();
    $this->get(route('platform.quizzes.index'))->assertOk()->assertDontSee('Dormant Quiz');
});
