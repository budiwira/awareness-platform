<?php

use App\Enums\UserRole;
use App\Models\CourseCaseStudyOption;
use App\Models\CourseModule;
use App\Models\LearningItem;
use App\Models\User;
use App\Services\CourseAuthoringReadModel;
use App\Services\CourseAuthoringService;
use App\Services\CourseCaseStudyAuthoringService;
use App\Services\CourseDraftService;
use App\Services\CoursePublicationService;
use App\Services\CourseReadinessService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** @return array<string, mixed> */
function authoredCaseStudyDraft(): array
{
    $actor = User::factory()->superAdmin()->create();
    $course = app(CourseDraftService::class)->createCourse($actor, 'Course Keputusan Insiden');
    attachCourseTestAwareness($course->currentDraftVersion);
    $module = app(CourseAuthoringService::class)->createModule($actor, $course, ['title' => 'Keputusan']);
    $item = app(CourseAuthoringService::class)->createLearningItem($actor, $course, $module->id, [
        'type' => 'case_study',
        'title' => 'Respons Phishing',
        'is_required' => true,
        'estimated_duration_seconds' => 600,
        'instructions' => 'Pilih respons paling aman.',
    ]);

    return compact('actor', 'course', 'module', 'item');
}

/** @return array<string, mixed> */
function validCaseScene(string $situation = 'Email mendesak meminta kata sandi.'): array
{
    return [
        'situation' => $situation,
        'options' => [
            ['option_text' => 'Laporkan melalui kanal resmi.', 'quality' => 'best', 'feedback' => 'Tepat dan aman.'],
            ['option_text' => 'Balas email tersebut.', 'quality' => 'poor', 'feedback' => 'Meningkatkan risiko.'],
        ],
    ];
}

test('Platform Admin authors an incomplete draft then manages a valid Case Study graph atomically', function () {
    $base = authoredCaseStudyDraft();
    $service = app(CourseCaseStudyAuthoringService::class);

    expect($base['item']->caseStudyContent()->exists())->toBeTrue()
        ->and($base['item']->caseStudyContent->scenes()->count())->toBe(0);

    $sceneOne = $service->createScene($base['actor'], $base['course'], $base['module']->id, $base['item']->id, validCaseScene());
    $sceneTwo = $service->createScene($base['actor'], $base['course'], $base['module']->id, $base['item']->id, validCaseScene('USB asing ditemukan di ruang rapat.'));

    $service->updateContent($base['actor'], $base['course'], $base['module']->id, $base['item']->id, [
        'title' => 'Respons Insiden Terarah',
        'is_required' => true,
        'estimated_duration_seconds' => 720,
        'instructions' => 'Baca situasi dan pilih tindakan.',
    ]);
    $service->updateScene($base['actor'], $base['course'], $base['module']->id, $base['item']->id, $sceneOne->id, [
        'situation' => 'Email palsu meminta kredensial perusahaan.',
    ]);
    $third = $service->createOption($base['actor'], $base['course'], $base['module']->id, $base['item']->id, $sceneOne->id, [
        'option_text' => 'Tanyakan kepada rekan.', 'quality' => 'acceptable', 'feedback' => 'Lebih baik, tetapi belum melalui kanal resmi.',
    ]);
    $service->updateOption($base['actor'], $base['course'], $base['module']->id, $base['item']->id, $sceneOne->id, $third->id, [
        'option_text' => 'Verifikasi kepada atasan.', 'quality' => 'acceptable', 'feedback' => 'Verifikasi membantu sebelum bertindak.',
    ]);

    $options = $sceneOne->fresh()->options;
    $service->changeOptionQualities($base['actor'], $base['course'], $base['module']->id, $base['item']->id, $sceneOne->id, [
        $options[0]->id => 'acceptable',
        $options[1]->id => 'poor',
        $options[2]->id => 'best',
    ]);
    $service->reorderOptions($base['actor'], $base['course'], $base['module']->id, $base['item']->id, $sceneOne->id, [
        $options[2]->id, $options[0]->id, $options[1]->id,
    ]);
    $service->reorderScenes($base['actor'], $base['course'], $base['module']->id, $base['item']->id, [$sceneTwo->id, $sceneOne->id]);
    $service->deleteOption($base['actor'], $base['course'], $base['module']->id, $base['item']->id, $sceneOne->id, $options[1]->id);
    $service->deleteScene($base['actor'], $base['course'], $base['module']->id, $base['item']->id, $sceneTwo->id);

    $remaining = $sceneOne->fresh('options');
    expect($base['item']->fresh()->title)->toBe('Respons Insiden Terarah')
        ->and($base['item']->caseStudyContent->fresh()->instructions)->toBe('Baca situasi dan pilih tindakan.')
        ->and($remaining->position)->toBe(1)
        ->and($remaining->options->pluck('position')->all())->toBe([1, 2])
        ->and($remaining->options->pluck('quality')->all())->toBe(['best', 'acceptable'])
        ->and(DB::table('audit_logs')->where('action', 'course.case_study_scene_created')->count())->toBe(2)
        ->and(DB::table('audit_logs')->where('action', 'course.case_study_reordered')->count())->toBe(2);
});

test('Platform HTTP creates an atomic Case Study subtype and complete initial graph', function () {
    $actor = User::factory()->superAdmin()->create();
    $course = app(CourseDraftService::class)->createCourse($actor, 'Case HTTP');
    $module = app(CourseAuthoringService::class)->createModule($actor, $course, ['title' => 'Modul HTTP']);

    $this->actingAs($actor)->post(route('platform.courses.items.store', [$course, $module->id]), [
        'type' => 'case_study',
        'title' => 'Case HTTP',
        'is_required' => true,
        'estimated_duration_seconds' => 300,
        'instructions' => 'Instruksi HTTP.',
        'scenes' => [validCaseScene()],
    ])->assertRedirect()->assertSessionHasNoErrors();

    $item = $module->learningItems()->sole();
    expect($item->type)->toBe('case_study')
        ->and($item->caseStudyContent)->not->toBeNull()
        ->and($item->caseStudyContent->scenes)->toHaveCount(1)
        ->and($item->caseStudyContent->scenes[0]->options)->toHaveCount(2);
});

test('Case Study graph commands reject invalid outcomes and foreign child IDs with controlled errors', function () {
    $base = authoredCaseStudyDraft();
    $service = app(CourseCaseStudyAuthoringService::class);
    $scene = $service->createScene($base['actor'], $base['course'], $base['module']->id, $base['item']->id, validCaseScene());
    $foreign = authoredCaseStudyDraft();
    $foreignScene = $service->createScene($foreign['actor'], $foreign['course'], $foreign['module']->id, $foreign['item']->id, validCaseScene());
    $options = $scene->fresh()->options;

    expect(fn () => $service->deleteOption($base['actor'], $base['course'], $base['module']->id, $base['item']->id, $scene->id, $options[0]->id))
        ->toThrow(ValidationException::class, 'sedikitnya 2 opsi')
        ->and(fn () => $service->updateOption($base['actor'], $base['course'], $base['module']->id, $base['item']->id, $scene->id, $options[0]->id, [
            'option_text' => 'Ubah', 'quality' => 'poor', 'feedback' => 'Ubah',
        ]))->toThrow(ValidationException::class, 'tepat satu best')
        ->and(fn () => $service->reorderScenes($base['actor'], $base['course'], $base['module']->id, $base['item']->id, [$foreignScene->id]))
        ->toThrow(ValidationException::class);

    expect(CourseCaseStudyOption::query()->where('scene_id', $scene->id)->count())->toBe(2);
});

test('Case Study authoring rejects wrong roles inactive actors and published versions at service and HTTP boundaries', function (string $actorType) {
    $base = authoredCaseStudyDraft();
    $actor = match ($actorType) {
        'tenant_admin' => User::factory()->tenantAdmin()->create(),
        'learner' => User::factory()->create(['role' => UserRole::User]),
        'inactive_platform' => User::factory()->superAdmin()->create(['is_active' => false]),
    };

    expect(fn () => app(CourseCaseStudyAuthoringService::class)->createScene($actor, $base['course'], $base['module']->id, $base['item']->id, validCaseScene()))
        ->toThrow(AuthorizationException::class);

    $this->actingAs($actor)->post(route('platform.courses.items.case-study.scenes.store', [
        $base['course'], $base['module']->id, $base['item']->id,
    ]), validCaseScene())->assertForbidden();
})->with(['tenant_admin', 'learner', 'inactive_platform']);

test('published Case Study rejects update delete and reorder without leaking a database exception', function () {
    $base = authoredCaseStudyDraft();
    $service = app(CourseCaseStudyAuthoringService::class);
    $scene = $service->createScene($base['actor'], $base['course'], $base['module']->id, $base['item']->id, validCaseScene());
    $version = $base['course']->currentDraftVersion;
    $version->forceFill(['state' => 'published', 'published_by' => $base['actor']->id, 'published_at' => now()])->save();
    $base['course']->forceFill(['current_draft_version_id' => null, 'current_published_version_id' => $version->id])->save();

    $this->actingAs($base['actor'])
        ->patch(route('platform.courses.items.case-study.scenes.update', [$base['course'], $base['module']->id, $base['item']->id, $scene->id]), ['situation' => 'Mutasi'])
        ->assertSessionHasErrors('version_id');
    $this->actingAs($base['actor'])
        ->delete(route('platform.courses.items.case-study.scenes.destroy', [$base['course'], $base['module']->id, $base['item']->id, $scene->id]))
        ->assertSessionHasErrors('version_id');
    $this->actingAs($base['actor'])
        ->put(route('platform.courses.items.case-study.scenes.reorder', [$base['course'], $base['module']->id, $base['item']->id]), ['scene_ids' => [$scene->id]])
        ->assertSessionHasErrors('version_id');

    expect($scene->fresh()->situation)->not->toBe('Mutasi');
});

test('Case Study readiness distinguishes incomplete drafts from publication-ready graphs', function () {
    $base = authoredCaseStudyDraft();
    $readiness = app(CourseReadinessService::class);
    $incomplete = $readiness->assess($base['actor'], $base['course']->currentDraftVersion);

    expect(array_column($incomplete['blocking_errors'], 'code'))->toContain('case_study.scene_required')
        ->and($base['item']->fresh())->not->toBeNull();

    app(CourseCaseStudyAuthoringService::class)->createScene(
        $base['actor'], $base['course'], $base['module']->id, $base['item']->id, validCaseScene(),
    );
    $ready = $readiness->assess($base['actor'], $base['course']->currentDraftVersion);

    expect($ready['ready'])->toBeTrue();
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
    $published = app(CoursePublicationService::class)->publish($base['actor'], $base['course'], $base['course']->currentDraftVersion);
    expect($published->state)->toBe('published');
});

test('Case Study readiness reports scene and option graph defects with item-level context', function () {
    $base = authoredCaseStudyDraft();
    $service = app(CourseCaseStudyAuthoringService::class);
    $sceneOne = $service->createScene($base['actor'], $base['course'], $base['module']->id, $base['item']->id, validCaseScene());
    $sceneTwo = $service->createScene($base['actor'], $base['course'], $base['module']->id, $base['item']->id, validCaseScene('Situasi kedua'));
    $readiness = app(CourseReadinessService::class);

    $sceneTwo->update(['position' => 3]);
    expect(array_column($readiness->assess($base['actor'], $base['course']->currentDraftVersion)['blocking_errors'], 'code'))
        ->toContain('case_study.scene_positions_invalid');
    $sceneTwo->update(['position' => 2]);

    $options = $sceneOne->options;
    $options[1]->update(['position' => 3]);
    expect(array_column($readiness->assess($base['actor'], $base['course']->currentDraftVersion)['blocking_errors'], 'code'))
        ->toContain('case_study.option_positions_invalid');
    $options[1]->update(['position' => 2]);

    $options[0]->update(['quality' => 'poor']);
    expect(array_column($readiness->assess($base['actor'], $base['course']->currentDraftVersion)['blocking_errors'], 'code'))
        ->toContain('case_study.best_option_invalid');
    $options[0]->update(['quality' => 'best']);

    $options[1]->update(['quality' => 'best']);
    $codes = array_column($readiness->assess($base['actor'], $base['course']->currentDraftVersion)['blocking_errors'], 'code');
    expect($codes)->toContain('case_study.best_option_invalid', 'case_study.non_best_option_required');
    $options[1]->update(['quality' => 'poor']);

    CourseCaseStudyOption::query()->whereKey($options[1]->id)->delete();
    expect(array_column($readiness->assess($base['actor'], $base['course']->currentDraftVersion)['blocking_errors'], 'code'))
        ->toContain('case_study.option_count_invalid');
    CourseCaseStudyOption::query()->forceCreate([
        'scene_id' => $sceneOne->id, 'position' => 2, 'option_text' => 'Pulihkan', 'quality' => 'poor', 'feedback' => 'Pulih',
    ]);

    expect($readiness->assess($base['actor'], $base['course']->currentDraftVersion)['ready'])->toBeTrue();
});

test('authoring projection contains Case Study answer metadata only behind Platform Course authorization', function () {
    $base = authoredCaseStudyDraft();
    app(CourseCaseStudyAuthoringService::class)->createScene(
        $base['actor'], $base['course'], $base['module']->id, $base['item']->id, validCaseScene(),
    );

    $projection = app(CourseAuthoringReadModel::class)->curriculum(
        $base['actor'], $base['course'], $base['course']->currentDraftVersion,
    );
    $case = $projection['modules'][0]['items'][0]['case_study'];
    expect($case['scenes'][0]['options'][0])
        ->toMatchArray(['quality' => 'best', 'feedback' => 'Tepat dan aman.']);

    $learner = User::factory()->create(['role' => UserRole::User]);
    expect(fn () => app(CourseAuthoringReadModel::class)->curriculum($learner, $base['course'], $base['course']->currentDraftVersion))
        ->toThrow(AuthorizationException::class);

    $learnerCaseRoutes = collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn ($route): bool => str_contains($route->uri(), 'case-study') && str_starts_with((string) $route->getName(), 'user.'));
    expect($learnerCaseRoutes->pluck('action.as')->sort()->values()->all())->toBe([
        'user.courses.items.case-study.review',
        'user.courses.items.case-study.show',
        'user.courses.items.case-study.submit',
    ]);
});

test('published CourseVersion deep clone preserves all four authored subtype definitions with new IDs', function () {
    $base = authoredCaseStudyDraft();
    $authoring = app(CourseAuthoringService::class);
    app(CourseCaseStudyAuthoringService::class)->createScene(
        $base['actor'], $base['course'], $base['module']->id, $base['item']->id, validCaseScene(),
    );
    $article = $authoring->createLearningItem($base['actor'], $base['course'], $base['module']->id, [
        'type' => 'article', 'title' => 'Artikel', 'is_required' => false, 'estimated_duration_seconds' => 60,
        'content_html' => '<p>Konten artikel.</p>',
    ]);
    $video = $authoring->createLearningItem($base['actor'], $base['course'], $base['module']->id, [
        'type' => 'video', 'title' => 'Video', 'is_required' => false, 'estimated_duration_seconds' => 60,
        'source_type' => 'youtube', 'external_video_id' => 'AbCdEf123', 'duration_seconds' => 60,
    ]);
    $quiz = $authoring->createLearningItem($base['actor'], $base['course'], $base['module']->id, [
        'type' => 'quiz', 'title' => 'Quiz', 'is_required' => false, 'estimated_duration_seconds' => 60,
        'purpose' => 'knowledge_check', 'base_attempt_limit' => 1, 'passing_score' => 70,
    ]);
    $authoring->createQuestion($base['actor'], $base['course'], $base['module']->id, $quiz->id, [
        'question' => 'Apa tindakan aman?', 'options' => ['A', 'B'], 'correct_index' => 0, 'explanation' => 'A benar.',
    ]);

    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
    $source = app(CoursePublicationService::class)->publish($base['actor'], $base['course'], $base['course']->currentDraftVersion);
    $draft = app(CourseDraftService::class)->getOrCreateDraft($base['actor'], $base['course']->fresh());
    $items = LearningItem::query()->whereIn('course_module_id', CourseModule::query()->select('id')->where('course_version_id', $draft->id))->orderBy('position')->get();
    $clonedCase = $items->firstWhere('type', 'case_study');
    $sourceCase = $base['item']->fresh('caseStudyContent.scenes.options');
    $clonedCase->load('caseStudyContent.scenes.options');

    expect($items->pluck('type')->all())->toBe(['case_study', 'article', 'video', 'quiz'])
        ->and($clonedCase->id)->not->toBe($sourceCase->id)
        ->and($clonedCase->caseStudyContent->instructions)->toBe($sourceCase->caseStudyContent->instructions)
        ->and($clonedCase->caseStudyContent->scenes[0]->id)->not->toBe($sourceCase->caseStudyContent->scenes[0]->id)
        ->and($clonedCase->caseStudyContent->scenes[0]->options[0]->id)->not->toBe($sourceCase->caseStudyContent->scenes[0]->options[0]->id)
        ->and($clonedCase->caseStudyContent->scenes[0]->options->pluck('quality')->all())->toBe(['best', 'poor'])
        ->and($article->fresh()->articleContent->content_html)->toBe('<p>Konten artikel.</p>')
        ->and($video->fresh()->videoContent->external_video_id)->toBe('AbCdEf123')
        ->and($quiz->fresh()->quizPlacement->quiz->questions)->toHaveCount(1)
        ->and($source->state)->toBe('published')
        ->and($clonedCase->caseStudySubmissions()->count())->toBe(0);

    app(CourseCaseStudyAuthoringService::class)->updateContent($base['actor'], $base['course']->fresh(), $draft->modules()->first()->id, $clonedCase->id, [
        'title' => 'Draf dapat diedit', 'is_required' => true, 'estimated_duration_seconds' => 700, 'instructions' => 'Instruksi draf.',
    ]);
    expect($clonedCase->fresh()->title)->toBe('Draf dapat diedit')
        ->and($sourceCase->fresh()->title)->toBe('Respons Phishing');
});
