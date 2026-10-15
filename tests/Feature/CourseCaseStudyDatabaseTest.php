<?php

use App\Enums\CourseAssignmentStatus;
use App\Enums\UserRole;
use App\Models\ArticleContent;
use App\Models\CaseParticipation;
use App\Models\CaseStudy;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseCaseStudyContent;
use App\Models\CourseCaseStudyDecision;
use App\Models\CourseCaseStudyOption;
use App\Models\CourseCaseStudyScene;
use App\Models\CourseCaseStudySubmission;
use App\Models\CourseModule;
use App\Models\CourseVersion;
use App\Models\LearningItem;
use App\Models\Quiz;
use App\Models\QuizPlacement;
use App\Models\Tenant;
use App\Models\User;
use App\Models\VideoContent;
use App\Support\Scoring\AwarenessScore;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function courseCaseStudyBase(string $state = 'draft'): array
{
    $platform = User::factory()->superAdmin()->create();
    $course = Course::forceCreate(['code' => 'case-course-'.uniqid(), 'created_by' => $platform->id]);
    $version = CourseVersion::forceCreate([
        'course_id' => $course->id,
        'version_number' => 1,
        'state' => $state,
        'title' => 'Course Case Study',
        'learning_objectives' => [],
        'created_by' => $platform->id,
        'published_by' => $state === 'published' ? $platform->id : null,
        'published_at' => $state === 'published' ? now() : null,
    ]);
    $module = CourseModule::forceCreate([
        'course_version_id' => $version->id,
        'title' => 'Pengambilan Keputusan',
        'position' => 1,
    ]);

    return compact('platform', 'course', 'version', 'module');
}

/** @param list<string> $qualities */
function courseCaseStudyGraph(array $qualities = ['best', 'poor']): array
{
    $base = courseCaseStudyBase();

    return DB::transaction(function () use ($base, $qualities): array {
        $item = LearningItem::forceCreate([
            'course_module_id' => $base['module']->id,
            'type' => 'case_study',
            'title' => 'Respons Insiden',
            'position' => 1,
            'is_required' => true,
            'estimated_duration_seconds' => 600,
        ]);
        $content = CourseCaseStudyContent::forceCreate([
            'learning_item_id' => $item->id,
            'instructions' => 'Pilih respons paling aman.',
        ]);
        $scene = CourseCaseStudyScene::forceCreate([
            'learning_item_id' => $item->id,
            'position' => 1,
            'situation' => 'Sebuah email meminta kredensial Anda.',
        ]);
        $options = collect($qualities)->map(fn (string $quality, int $index) => CourseCaseStudyOption::forceCreate([
            'scene_id' => $scene->id,
            'position' => $index + 1,
            'option_text' => 'Pilihan '.($index + 1),
            'quality' => $quality,
            'feedback' => 'Umpan balik '.($index + 1),
        ]));

        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');

        return [...$base, ...compact('item', 'content', 'scene', 'options')];
    });
}

function courseCaseStudyRejects(Closure $operation): void
{
    expect(fn () => DB::transaction(function () use ($operation): void {
        $operation();
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    }))->toThrow(QueryException::class);
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
}

function courseCaseStudyAssignment(array $graph): array
{
    $tenant = Tenant::factory()->create();
    $admin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::TenantAdmin]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::User]);
    $graph['version']->forceFill([
        'state' => 'published',
        'published_by' => $graph['platform']->id,
        'published_at' => now(),
    ])->save();
    $assignment = CourseAssignment::forceCreate([
        'tenant_id' => $tenant->id,
        'learner_id' => $learner->id,
        'course_id' => $graph['course']->id,
        'course_version_id' => $graph['version']->id,
        'assigned_by' => $admin->id,
        'status' => CourseAssignmentStatus::Assigned,
        'assigned_at' => now(),
    ]);

    return compact('tenant', 'admin', 'learner', 'assignment');
}

test('course case study foundation exposes the exact schema and guarded relationships', function () {
    foreach (['course_case_study_contents', 'course_case_study_scenes', 'course_case_study_options', 'course_case_study_submissions', 'course_case_study_decisions'] as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
    }

    expect(Schema::getColumnListing('course_case_study_submissions'))->toBe([
        'id', 'tenant_id', 'user_id', 'course_assignment_id', 'course_version_id', 'learning_item_id', 'score', 'submitted_at', 'completed_at', 'created_at',
    ])->and(Schema::getColumnListing('course_case_study_decisions'))->toBe([
        'id', 'submission_id', 'scene_id', 'selected_option_id', 'created_at',
    ]);

    $graph = courseCaseStudyGraph();
    expect($graph['item']->caseStudyContent->is($graph['content']))->toBeTrue()
        ->and($graph['content']->scenes->first()->is($graph['scene']))->toBeTrue()
        ->and($graph['scene']->options)->toHaveCount(2)
        ->and((new CourseCaseStudyOption)->getHidden())->toContain('quality', 'feedback')
        ->and((new CourseCaseStudySubmission)->getGuarded())->toContain('tenant_id', 'user_id', 'score')
        ->and((new CourseCaseStudyDecision)->getGuarded())->toContain('submission_id', 'selected_option_id');
});

test('case study graph requires two to four options exactly one best and one non-best', function (array $qualities, bool $valid) {
    if ($valid) {
        expect(courseCaseStudyGraph($qualities)['options'])->toHaveCount(count($qualities));

        return;
    }

    courseCaseStudyRejects(fn () => courseCaseStudyGraph($qualities));
})->with([
    'zero options' => [[], false],
    'one option' => [['best'], false],
    'two options' => [['best', 'poor'], true],
    'four options' => [['best', 'acceptable', 'poor', 'poor'], true],
    'five options' => [['best', 'acceptable', 'poor', 'poor', 'acceptable'], false],
    'zero best' => [['acceptable', 'poor'], false],
    'two best' => [['best', 'best'], false],
    'no non-best' => [['best', 'best'], false],
]);

test('case study authored checks reject blank text invalid quality positions and duplicate positions', function () {
    $graph = courseCaseStudyGraph();

    courseCaseStudyRejects(fn () => CourseCaseStudyScene::forceCreate(['learning_item_id' => $graph['item']->id, 'position' => 2, 'situation' => ' ']));
    courseCaseStudyRejects(fn () => CourseCaseStudyOption::forceCreate(['scene_id' => $graph['scene']->id, 'position' => 3, 'option_text' => ' ', 'quality' => 'poor', 'feedback' => 'Feedback']));
    courseCaseStudyRejects(fn () => CourseCaseStudyOption::forceCreate(['scene_id' => $graph['scene']->id, 'position' => 3, 'option_text' => 'Valid', 'quality' => 'unknown', 'feedback' => 'Feedback']));
    courseCaseStudyRejects(fn () => CourseCaseStudyOption::forceCreate(['scene_id' => $graph['scene']->id, 'position' => 3, 'option_text' => 'Valid', 'quality' => 'poor', 'feedback' => ' ']));
    courseCaseStudyRejects(fn () => CourseCaseStudyOption::forceCreate(['scene_id' => $graph['scene']->id, 'position' => 0, 'option_text' => 'Valid', 'quality' => 'poor', 'feedback' => 'Feedback']));
    courseCaseStudyRejects(fn () => CourseCaseStudyOption::forceCreate(['scene_id' => $graph['scene']->id, 'position' => 1, 'option_text' => 'Duplikat', 'quality' => 'poor', 'feedback' => 'Feedback']));
});

test('exact subtype accepts case study and preserves article video and quiz semantics', function () {
    $case = courseCaseStudyGraph();
    expect($case['item']->type)->toBe('case_study');

    $articleBase = courseCaseStudyBase();
    DB::transaction(function () use ($articleBase): void {
        $item = LearningItem::forceCreate(['course_module_id' => $articleBase['module']->id, 'type' => 'article', 'title' => 'Article', 'position' => 1, 'is_required' => true]);
        ArticleContent::forceCreate(['learning_item_id' => $item->id, 'content_html' => '<p>Aman</p>']);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
    });

    $videoBase = courseCaseStudyBase();
    DB::transaction(function () use ($videoBase): void {
        $item = LearningItem::forceCreate(['course_module_id' => $videoBase['module']->id, 'type' => 'video', 'title' => 'Video', 'position' => 1, 'is_required' => true]);
        VideoContent::forceCreate(['learning_item_id' => $item->id, 'source_type' => 'youtube', 'external_video_id' => 'abc12345', 'duration_seconds' => 60]);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
    });

    $quizBase = courseCaseStudyBase();
    DB::transaction(function () use ($quizBase): void {
        $item = LearningItem::forceCreate(['course_module_id' => $quizBase['module']->id, 'type' => 'quiz', 'title' => 'Quiz', 'position' => 1, 'is_required' => true]);
        $quiz = Quiz::forceCreate(['training_module_id' => null, 'course_version_id' => $quizBase['version']->id, 'title' => 'Quiz Course', 'passing_score' => 80, 'duration_minutes' => 10, 'is_active' => true, 'purpose' => null]);
        QuizPlacement::forceCreate(['learning_item_id' => $item->id, 'quiz_id' => $quiz->id, 'purpose' => 'posttest', 'base_attempt_limit' => 3]);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
    });
});

test('exact subtype rejects missing and mismatched case study subtype rows', function () {
    $missing = courseCaseStudyBase();
    courseCaseStudyRejects(fn () => LearningItem::forceCreate(['course_module_id' => $missing['module']->id, 'type' => 'case_study', 'title' => 'Missing', 'position' => 1, 'is_required' => true]));

    $caseWithArticle = courseCaseStudyGraph();
    courseCaseStudyRejects(fn () => ArticleContent::forceCreate(['learning_item_id' => $caseWithArticle['item']->id, 'content_html' => '<p>Tidak sah</p>']));

    $articleWithCase = courseCaseStudyBase();
    courseCaseStudyRejects(function () use ($articleWithCase): void {
        $item = LearningItem::forceCreate(['course_module_id' => $articleWithCase['module']->id, 'type' => 'article', 'title' => 'Article', 'position' => 1, 'is_required' => true]);
        ArticleContent::forceCreate(['learning_item_id' => $item->id, 'content_html' => '<p>Aman</p>']);
        CourseCaseStudyContent::forceCreate(['learning_item_id' => $item->id]);
    });
});

test('draft case study graph is mutable but published graph and type are immutable', function () {
    $graph = courseCaseStudyGraph();
    $graph['content']->update(['instructions' => 'Instruksi diperbarui.']);
    $graph['scene']->update(['situation' => 'Situasi diperbarui.']);
    $graph['options']->last()->update(['feedback' => 'Feedback diperbarui.']);

    $graph['version']->forceFill(['state' => 'published', 'published_by' => $graph['platform']->id, 'published_at' => now()])->save();

    courseCaseStudyRejects(fn () => $graph['content']->update(['instructions' => 'Dilarang']));
    courseCaseStudyRejects(fn () => $graph['scene']->update(['situation' => 'Dilarang']));
    courseCaseStudyRejects(fn () => CourseCaseStudyOption::forceCreate(['scene_id' => $graph['scene']->id, 'position' => 3, 'option_text' => 'Baru', 'quality' => 'poor', 'feedback' => 'Dilarang']));
    courseCaseStudyRejects(fn () => $graph['options']->first()->delete());
    courseCaseStudyRejects(fn () => $graph['item']->forceFill(['type' => 'article'])->save());
});

test('submission and decision evidence enforce identity ancestry uniqueness and immutability', function () {
    $graph = courseCaseStudyGraph();
    $actors = courseCaseStudyAssignment($graph);
    $submittedAt = now();
    $submission = CourseCaseStudySubmission::forceCreate([
        'tenant_id' => $actors['tenant']->id,
        'user_id' => $actors['learner']->id,
        'course_assignment_id' => $actors['assignment']->id,
        'course_version_id' => $graph['version']->id,
        'learning_item_id' => $graph['item']->id,
        'score' => 50,
        'submitted_at' => $submittedAt,
        'completed_at' => $submittedAt,
    ]);
    $decision = CourseCaseStudyDecision::forceCreate([
        'submission_id' => $submission->id,
        'scene_id' => $graph['scene']->id,
        'selected_option_id' => $graph['options']->last()->id,
    ]);

    expect($submission->assignment->is($actors['assignment']))->toBeTrue()
        ->and($decision->selectedOption->is($graph['options']->last()))->toBeTrue();
    courseCaseStudyRejects(fn () => CourseCaseStudySubmission::forceCreate($submission->getAttributes()));
    courseCaseStudyRejects(fn () => $submission->forceFill(['score' => 100])->save());
    courseCaseStudyRejects(fn () => $submission->delete());
    courseCaseStudyRejects(fn () => $decision->forceFill(['selected_option_id' => $graph['options']->first()->id])->save());
    courseCaseStudyRejects(fn () => $decision->delete());

    foreach ([-1, 101] as $score) {
        $other = courseCaseStudyGraph();
        $otherActors = courseCaseStudyAssignment($other);
        courseCaseStudyRejects(fn () => CourseCaseStudySubmission::forceCreate([
            'tenant_id' => $otherActors['tenant']->id,
            'user_id' => $otherActors['learner']->id,
            'course_assignment_id' => $otherActors['assignment']->id,
            'course_version_id' => $other['version']->id,
            'learning_item_id' => $other['item']->id,
            'score' => $score,
            'submitted_at' => now(),
            'completed_at' => now(),
        ]));
    }

    $foreign = courseCaseStudyGraph();
    courseCaseStudyRejects(fn () => CourseCaseStudyDecision::forceCreate(['submission_id' => $submission->id, 'scene_id' => $foreign['scene']->id, 'selected_option_id' => $foreign['options']->first()->id]));
    courseCaseStudyRejects(fn () => CourseCaseStudyDecision::forceCreate(['submission_id' => $submission->id, 'scene_id' => $graph['scene']->id, 'selected_option_id' => $foreign['options']->first()->id]));
    courseCaseStudyRejects(fn () => CourseCaseStudyDecision::forceCreate(['submission_id' => $submission->id, 'scene_id' => $graph['scene']->id, 'selected_option_id' => $graph['options']->first()->id]));
});

test('course case study submissions remain outside legacy awareness score semantics', function () {
    $graph = courseCaseStudyGraph();
    $actors = courseCaseStudyAssignment($graph);
    $submittedAt = now();
    CourseCaseStudySubmission::forceCreate([
        'tenant_id' => $actors['tenant']->id,
        'user_id' => $actors['learner']->id,
        'course_assignment_id' => $actors['assignment']->id,
        'course_version_id' => $graph['version']->id,
        'learning_item_id' => $graph['item']->id,
        'score' => 100,
        'submitted_at' => $submittedAt,
        'completed_at' => $submittedAt,
    ]);

    $result = (new AwarenessScore)->compute(collect(), collect(), collect(), collect(), collect());
    $caseSignal = collect($result['breakdown'])->firstWhere('key', 'case');

    expect($caseSignal['score'])->toBe(0)
        ->and(CourseCaseStudySubmission::count())->toBe(1);
});

test('legacy case score remains authoritative without double counting Course Case submissions', function () {
    $graph = courseCaseStudyGraph();
    $actors = courseCaseStudyAssignment($graph);
    $legacyCase = CaseStudy::create([
        'title' => 'Legacy Score Boundary',
        'difficulty' => 'beginner',
        'duration_minutes' => 10,
    ]);
    $legacyParticipation = CaseParticipation::create([
        'tenant_id' => $actors['tenant']->id,
        'user_id' => $actors['learner']->id,
        'case_study_id' => $legacyCase->id,
        'status' => 'completed',
        'score' => 60,
        'decisions' => ['legacy' => 0],
        'completed_at' => now(),
    ]);
    CourseCaseStudySubmission::forceCreate([
        'tenant_id' => $actors['tenant']->id,
        'user_id' => $actors['learner']->id,
        'course_assignment_id' => $actors['assignment']->id,
        'course_version_id' => $graph['version']->id,
        'learning_item_id' => $graph['item']->id,
        'score' => 100,
        'submitted_at' => now(),
        'completed_at' => now(),
    ]);

    $result = (new AwarenessScore)->compute(
        collect(), collect(), collect([$legacyParticipation]), collect(), collect()
    );

    expect(collect($result['breakdown'])->firstWhere('key', 'case')['score'])->toBe(60)
        ->and(CourseCaseStudySubmission::count())->toBe(1);
});
