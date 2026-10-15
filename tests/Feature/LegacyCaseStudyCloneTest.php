<?php

use App\Enums\UserRole;
use App\Models\CaseParticipation;
use App\Models\CaseScene;
use App\Models\CaseStudy;
use App\Models\CourseContentImport;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CourseAuthoringService;
use App\Services\CourseDraftService;
use App\Services\LegacyCaseStudyCloneService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

/** @param list<array<string, string>>|null $options */
function legacyCaseDefinition(?array $options = null): CaseStudy
{
    $source = CaseStudy::query()->create([
        'title' => 'Legacy Phishing',
        'description' => 'Pilih tindakan untuk menangani phishing.',
        'difficulty' => 'intermediate',
        'duration_minutes' => 12,
        'is_active' => true,
        'status' => 'published',
    ]);
    CaseScene::query()->create([
        'case_study_id' => $source->id,
        'order' => 1,
        'situation' => 'Email mencurigakan masuk.',
        'options' => $options ?? [
            ['text' => 'Laporkan.', 'quality' => 'best', 'feedback' => 'Tindakan tepat.'],
            ['text' => 'Klik tautan.', 'quality' => 'poor', 'feedback' => 'Tindakan berisiko.'],
        ],
    ]);

    return $source;
}

/** @return array<string, mixed> */
function legacyCloneTarget(User $actor, string $title = 'Target Clone'): array
{
    $course = app(CourseDraftService::class)->createCourse($actor, $title);
    $module = app(CourseAuthoringService::class)->createModule($actor, $course, ['title' => 'Modul Clone']);

    return compact('course', 'module');
}

test('authorized Platform Admin clones valid legacy definition with provenance audit and no learner history', function () {
    $actor = User::factory()->superAdmin()->create();
    $target = legacyCloneTarget($actor);
    $source = legacyCaseDefinition();
    $tenant = Tenant::factory()->create();
    $learner = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::User]);
    $participation = CaseParticipation::query()->create([
        'user_id' => $learner->id,
        'tenant_id' => $tenant->id,
        'case_study_id' => $source->id,
        'status' => 'completed',
        'score' => 100,
        'decisions' => ['1' => 0],
        'completed_at' => now(),
    ]);

    $item = app(LegacyCaseStudyCloneService::class)->clone($actor, $source, $target['course'], $target['module']->id);
    $import = CourseContentImport::query()->sole();

    expect($item->type)->toBe('case_study')
        ->and($item->title)->toBe('Legacy Phishing')
        ->and($item->estimated_duration_seconds)->toBe(720)
        ->and($item->caseStudyContent->instructions)->toBe('Pilih tindakan untuk menangani phishing.')
        ->and($item->caseStudyContent->scenes)->toHaveCount(1)
        ->and($item->caseStudyContent->scenes[0]->options->pluck('quality')->all())->toBe(['best', 'poor'])
        ->and($import->source_type)->toBe('legacy_case_study')
        ->and($import->source_id)->toBe($source->id)
        ->and($import->target_learning_item_id)->toBe($item->id)
        ->and($import->source_checksum)->toMatch('/^[0-9a-f]{64}$/')
        ->and(CaseParticipation::query()->whereKey($participation->id)->exists())->toBeTrue()
        ->and($item->caseStudySubmissions()->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'legacy.case_study_cloned')->where('subject_id', (string) $item->id)->count())->toBe(1);
});

test('Platform legacy clone endpoint resolves only validated source and target context', function () {
    $actor = User::factory()->superAdmin()->create();
    $target = legacyCloneTarget($actor);
    $source = legacyCaseDefinition();

    $this->actingAs($actor)->post(route('platform.courses.items.case-study.legacy-clone.store', [
        $target['course'], $target['module']->id,
    ]), ['source_case_study_id' => $source->id])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($target['module']->learningItems()->count())->toBe(1)
        ->and(CourseContentImport::query()->count())->toBe(1);
});

test('Course Curriculum exposes an allowlisted legacy import catalog only to an authorized Platform Admin', function () {
    $actor = User::factory()->superAdmin()->create();
    $target = legacyCloneTarget($actor);
    $source = legacyCaseDefinition();

    $this->actingAs($actor)->get(route('platform.courses.curriculum.show', $target['course']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Platform/Courses/Curriculum')
            ->where('legacyCaseStudies.0.id', $source->id)
            ->where('legacyCaseStudies.0.title', 'Legacy Phishing')
            ->where('legacyCaseStudies.0.difficulty', 'intermediate')
            ->where('legacyCaseStudies.0.duration_minutes', 12)
            ->where('legacyCaseStudies.0.status', 'published')
            ->missing('legacyCaseStudies.0.description')
            ->missing('legacyCaseStudies.0.scenes')
            ->has('readiness.blocking_errors'));

    $tenantAdmin = User::factory()->tenantAdmin()->create();
    $learner = User::factory()->create(['role' => UserRole::User]);
    $this->actingAs($tenantAdmin)->get(route('platform.courses.curriculum.show', $target['course']))->assertForbidden();
    $this->actingAs($learner)->get(route('platform.courses.curriculum.show', $target['course']))->assertForbidden();
});

test('legacy clone rejects invalid source definitions without normalization or partial destination', function (array $options, string $message) {
    $actor = User::factory()->superAdmin()->create();
    $target = legacyCloneTarget($actor);
    $source = legacyCaseDefinition($options);

    expect(fn () => app(LegacyCaseStudyCloneService::class)->clone($actor, $source, $target['course'], $target['module']->id))
        ->toThrow(ValidationException::class, $message)
        ->and($target['module']->learningItems()->count())->toBe(0)
        ->and(CourseContentImport::query()->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'legacy.case_study_cloned')->count())->toBe(0);
})->with([
    'one option' => [[['text' => 'Satu', 'quality' => 'best', 'feedback' => 'Ada']], '2 sampai 4 opsi'],
    'two best' => [[
        ['text' => 'Satu', 'quality' => 'best', 'feedback' => 'Ada'],
        ['text' => 'Dua', 'quality' => 'best', 'feedback' => 'Ada'],
    ], 'tepat satu best'],
    'blank feedback' => [[
        ['text' => 'Satu', 'quality' => 'best', 'feedback' => ''],
        ['text' => 'Dua', 'quality' => 'poor', 'feedback' => 'Ada'],
    ], 'Umpan balik'],
    'invalid quality' => [[
        ['text' => 'Satu', 'quality' => 'perfect', 'feedback' => 'Ada'],
        ['text' => 'Dua', 'quality' => 'poor', 'feedback' => 'Ada'],
    ], 'Kualitas opsi'],
]);

test('duplicate legacy clone into the same target draft is rejected with one item and one success audit', function () {
    $actor = User::factory()->superAdmin()->create();
    $target = legacyCloneTarget($actor);
    $source = legacyCaseDefinition();
    $service = app(LegacyCaseStudyCloneService::class);

    $first = $service->clone($actor, $source, $target['course'], $target['module']->id);
    expect(fn () => $service->clone($actor, $source, $target['course'], $target['module']->id))
        ->toThrow(ValidationException::class, 'sudah pernah di-clone')
        ->and($target['module']->learningItems()->count())->toBe(1)
        ->and($target['module']->learningItems()->first()->id)->toBe($first->id)
        ->and(CourseContentImport::query()->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'legacy.case_study_cloned')->count())->toBe(1);
});

test('legacy clone rejects wrong roles foreign module and non-draft target', function (string $actorType) {
    $platform = User::factory()->superAdmin()->create();
    $target = legacyCloneTarget($platform);
    $source = legacyCaseDefinition();
    $actor = match ($actorType) {
        'tenant_admin' => User::factory()->tenantAdmin()->create(),
        'learner' => User::factory()->create(['role' => UserRole::User]),
        'inactive_platform' => User::factory()->superAdmin()->create(['is_active' => false]),
    };

    expect(fn () => app(LegacyCaseStudyCloneService::class)->clone($actor, $source, $target['course'], $target['module']->id))
        ->toThrow(AuthorizationException::class);

    $this->actingAs($actor)->post(route('platform.courses.items.case-study.legacy-clone.store', [$target['course'], $target['module']->id]), [
        'source_case_study_id' => $source->id,
    ])->assertForbidden();
})->with(['tenant_admin', 'learner', 'inactive_platform']);

test('legacy clone rejects tampered module ancestry and a target without current draft', function () {
    $actor = User::factory()->superAdmin()->create();
    $target = legacyCloneTarget($actor);
    $foreign = legacyCloneTarget($actor, 'Foreign Target');
    $source = legacyCaseDefinition();
    $service = app(LegacyCaseStudyCloneService::class);

    expect(fn () => $service->clone($actor, $source, $target['course'], $foreign['module']->id))
        ->toThrow(ModelNotFoundException::class);

    $version = $target['course']->currentDraftVersion;
    $version->forceFill(['state' => 'published', 'published_by' => $actor->id, 'published_at' => now()])->save();
    $target['course']->forceFill(['current_draft_version_id' => null, 'current_published_version_id' => $version->id])->save();

    expect(fn () => $service->clone($actor, $source, $target['course']->fresh(), $target['module']->id))
        ->toThrow(ValidationException::class, 'bukan draf aktif');
});
