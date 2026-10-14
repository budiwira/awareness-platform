<?php

use App\Enums\UserRole;
use App\Models\CourseCaseStudyOption;
use App\Models\User;
use App\Services\CourseAuthoringService;
use App\Services\CourseCaseStudyAuthoringService;
use App\Services\CourseDraftService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** @return array<string, mixed> */
function authoredCaseStudyDraft(): array
{
    $actor = User::factory()->superAdmin()->create();
    $course = app(CourseDraftService::class)->createCourse($actor, 'Course Keputusan Insiden');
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
