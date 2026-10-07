<?php

use App\Models\ArticleContent;
use App\Models\LearningItem;
use App\Models\Quiz;
use App\Models\QuizPlacement;
use App\Models\User;
use App\Models\VideoContent;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../Support/CourseCurriculum.php';

test('learning items enforce type order duration and required defaults', function () {
    $creator = User::factory()->superAdmin()->create();
    [, , $moduleA] = curriculumDraft($creator);
    [, , $moduleB] = curriculumDraft($creator);
    $moduleB->update(['position' => 2]);
    $first = curriculumArticle($moduleA);
    $other = curriculumArticle($moduleB);

    expect($first->fresh()->is_required)->toBeTrue()
        ->and($first->courseModule->is($moduleA))->toBeTrue()
        ->and($moduleA->learningItems->pluck('id')->all())->toBe([$first->id])
        ->and($other->position)->toBe(1);

    curriculumRejects(fn () => LearningItem::forceCreate([
        'course_module_id' => $moduleA->id,
        'type' => 'document',
        'title' => 'Invalid',
        'position' => 2,
    ]));
    curriculumRejects(fn () => LearningItem::forceCreate([
        'course_module_id' => $moduleA->id,
        'type' => 'article',
        'title' => 'Posisi nol',
        'position' => 0,
    ]));
    curriculumRejects(fn () => LearningItem::forceCreate([
        'course_module_id' => $moduleA->id,
        'type' => 'article',
        'title' => 'Durasi nol',
        'position' => 2,
        'estimated_duration_seconds' => 0,
    ]));
    curriculumRejects(fn () => LearningItem::forceCreate([
        'course_module_id' => $moduleA->id,
        'type' => 'article',
        'title' => 'Posisi duplikat',
        'position' => 1,
    ]));

    curriculumRejects(fn () => DB::table('learning_items')
        ->where('id', $first->id)
        ->update(['course_module_id' => $moduleB->id]));
    curriculumRejects(fn () => DB::table('course_modules')
        ->where('id', $moduleA->id)
        ->update(['course_version_id' => $moduleB->course_version_id]));
});

test('deferred database invariant accepts exactly one matching subtype', function (string $type) {
    $creator = User::factory()->superAdmin()->create();
    [, $version, $module] = curriculumDraft($creator);

    DB::transaction(function () use ($version, $module, $type): void {
        $item = LearningItem::forceCreate([
            'course_module_id' => $module->id,
            'type' => $type,
            'title' => ucfirst($type),
            'position' => 1,
        ]);

        if ($type === 'article') {
            ArticleContent::forceCreate(['learning_item_id' => $item->id, 'content_html' => '<p>Artikel.</p>']);
        } elseif ($type === 'video') {
            VideoContent::forceCreate([
                'learning_item_id' => $item->id,
                'source_type' => 'youtube',
                'external_video_id' => 'dQw4w9WgXcQ',
                'duration_seconds' => 120,
            ]);
        } else {
            $quiz = Quiz::forceCreate([
                'training_module_id' => null,
                'course_version_id' => $version->id,
                'purpose' => null,
                'title' => 'Quiz Course',
                'passing_score' => 80,
            ]);
            QuizPlacement::forceCreate([
                'learning_item_id' => $item->id,
                'quiz_id' => $quiz->id,
                'purpose' => 'knowledge_check',
                'base_attempt_limit' => 2,
            ]);
        }

        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
    });

    expect(LearningItem::sole()->type)->toBe($type);
})->with(['article', 'video', 'quiz']);

test('deferred database invariant rejects missing mismatched and multiple subtypes', function () {
    $creator = User::factory()->superAdmin()->create();
    [, , $module] = curriculumDraft($creator);

    curriculumRejects(fn () => LearningItem::forceCreate([
        'course_module_id' => $module->id,
        'type' => 'article',
        'title' => 'Tanpa subtype',
        'position' => 1,
    ]));

    curriculumRejects(function () use ($module): void {
        $item = LearningItem::forceCreate([
            'course_module_id' => $module->id,
            'type' => 'video',
            'title' => 'Subtype salah',
            'position' => 1,
        ]);
        ArticleContent::forceCreate(['learning_item_id' => $item->id, 'content_html' => '<p>Salah.</p>']);
    });

    curriculumRejects(function () use ($module): void {
        $item = LearningItem::forceCreate([
            'course_module_id' => $module->id,
            'type' => 'article',
            'title' => 'Dua subtype',
            'position' => 1,
        ]);
        ArticleContent::forceCreate(['learning_item_id' => $item->id, 'content_html' => '<p>Artikel.</p>']);
        VideoContent::forceCreate([
            'learning_item_id' => $item->id,
            'source_type' => 'vimeo',
            'external_video_id' => '123456',
            'duration_seconds' => 90,
        ]);
    });
});
