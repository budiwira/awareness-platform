<?php

use App\Enums\CourseAssignmentStatus;
use App\Enums\UserRole;
use App\Models\ArticleContent;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\CourseCaseStudyContent;
use App\Models\CourseCaseStudyDecision;
use App\Models\CourseCaseStudyOption;
use App\Models\CourseCaseStudyScene;
use App\Models\CourseCaseStudySubmission;
use App\Models\CourseCertificate;
use App\Models\CourseItemCompletion;
use App\Models\CourseModule;
use App\Models\CourseVersion;
use App\Models\LearningItem;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CourseAssignmentService;
use App\Services\CourseCaseStudySubmissionService;
use App\Services\CourseCompletionService;
use App\Services\CourseDraftService;
use App\Services\CourseLearnerReadModel;
use App\Services\CourseRetirementService;
use App\Services\CourseSequentialAccessService;
use App\Support\Scoring\AwarenessScore;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** @return array<string, mixed> */
function courseCaseRuntimeFixture(bool $precedingRequired = false, bool $followingRequired = false, bool $caseRequired = true): array
{
    $tenant = Tenant::factory()->create();
    $platform = User::factory()->superAdmin()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::User]);
    $package = Package::create([
        'name' => 'Case Runtime', 'slug' => 'case-runtime-'.uniqid(), 'price_monthly' => 100,
        'max_users' => 100, 'features' => ['training'], 'includes_all_modules' => false,
        'is_active' => true, 'is_free' => false,
    ]);
    $subscription = Subscription::create([
        'tenant_id' => $tenant->id, 'package_id' => $package->id, 'kind' => 'standard',
        'status' => 'active', 'started_at' => now()->subMinute(), 'ends_at' => now()->addDay(),
    ]);
    $course = Course::forceCreate(['code' => 'case-runtime-'.uniqid(), 'next_version_number' => 2, 'created_by' => $platform->id]);
    $version = CourseVersion::forceCreate([
        'course_id' => $course->id, 'version_number' => 1, 'state' => 'draft', 'title' => 'Course Case Runtime',
        'description' => 'Course keputusan.', 'learning_objectives' => ['Memilih respons'],
        'estimated_duration_minutes' => 10, 'created_by' => $platform->id,
    ]);
    $module = CourseModule::forceCreate(['course_version_id' => $version->id, 'title' => 'Keputusan', 'position' => 1]);
    $position = 1;
    $before = null;
    if ($precedingRequired) {
        $before = LearningItem::forceCreate([
            'course_module_id' => $module->id, 'type' => 'article', 'title' => 'Prasyarat',
            'position' => $position++, 'is_required' => true,
        ]);
        ArticleContent::forceCreate(['learning_item_id' => $before->id, 'content_html' => '<p>Prasyarat.</p>']);
    }
    $item = LearningItem::forceCreate([
        'course_module_id' => $module->id, 'type' => 'case_study', 'title' => 'Respons Kebocoran Data',
        'position' => $position++, 'is_required' => $caseRequired, 'estimated_duration_seconds' => 300,
    ]);
    $content = CourseCaseStudyContent::forceCreate(['learning_item_id' => $item->id, 'instructions' => 'Pilih respons untuk setiap situasi.']);
    $sceneOne = CourseCaseStudyScene::forceCreate(['learning_item_id' => $item->id, 'position' => 1, 'situation' => 'Token API terlihat di repositori.']);
    $sceneTwo = CourseCaseStudyScene::forceCreate(['learning_item_id' => $item->id, 'position' => 2, 'situation' => 'Laptop kerja hilang.']);
    $options = [];
    foreach ([
        [$sceneOne, 'Rotasi token segera.', 'best', 'Token lama harus dicabut.'],
        [$sceneOne, 'Tunggu laporan lain.', 'poor', 'Penundaan memperbesar risiko.'],
        [$sceneTwo, 'Laporkan dan lakukan remote wipe.', 'best', 'Respons cepat melindungi data.'],
        [$sceneTwo, 'Hubungi petugas keamanan.', 'acceptable', 'Langkah baik tetapi belum lengkap.'],
        [$sceneTwo, 'Abaikan selama sehari.', 'poor', 'Perangkat harus segera diamankan.'],
    ] as [$scene, $text, $quality, $feedback]) {
        $sceneId = $scene->id;
        $option = CourseCaseStudyOption::forceCreate([
            'scene_id' => $sceneId,
            'position' => CourseCaseStudyOption::where('scene_id', $sceneId)->count() + 1,
            'option_text' => $text, 'quality' => $quality, 'feedback' => $feedback,
        ]);
        $options[$sceneId][$quality] = $option;
    }
    $after = null;
    if ($followingRequired) {
        $after = LearningItem::forceCreate([
            'course_module_id' => $module->id, 'type' => 'article', 'title' => 'Materi Lanjutan',
            'position' => $position, 'is_required' => true,
        ]);
        ArticleContent::forceCreate(['learning_item_id' => $after->id, 'content_html' => '<p>Lanjutan.</p>']);
    }
    $version->forceFill(['state' => 'published', 'published_by' => $platform->id, 'published_at' => now()])->save();
    $course->forceFill(['current_published_version_id' => $version->id])->save();
    $package->courses()->attach($course->id, ['created_by' => $platform->id, 'created_at' => now()]);
    $assignment = app(CourseAssignmentService::class)->create($admin, $learner->id, $course->id);

    return compact('tenant', 'platform', 'admin', 'learner', 'package', 'subscription', 'course', 'version', 'module', 'before', 'item', 'content', 'sceneOne', 'sceneTwo', 'options', 'after', 'assignment');
}

/** @return array<int, array{scene_id: int, selected_option_id: int}> */
function caseRuntimeDecisions(array $fixture, string $first = 'best', string $second = 'acceptable'): array
{
    return [
        ['scene_id' => $fixture['sceneOne']->id, 'selected_option_id' => $fixture['options'][$fixture['sceneOne']->id][$first]->id],
        ['scene_id' => $fixture['sceneTwo']->id, 'selected_option_id' => $fixture['options'][$fixture['sceneTwo']->id][$second]->id],
    ];
}

test('existing learner can submit Course Case Study after retirement', function () {
    $fixture = courseCaseRuntimeFixture();
    app(CourseRetirementService::class)->retire($fixture['platform'], $fixture['course'], 'Case Study tetap tersedia bagi learner terdaftar.');

    $response = $this->actingAs($fixture['learner'])->postJson(
        route('user.courses.items.case-study.submit', [$fixture['assignment'], $fixture['item']->id]),
        ['decisions' => caseRuntimeDecisions($fixture)],
    )->assertOk()->json();

    expect($response)->toHaveKeys(['score', 'state', 'submission_id'])
        ->and($response['state'])->toBe('completed')
        ->and(CourseCaseStudySubmission::where('course_assignment_id', $fixture['assignment']->id)->count())->toBe(1)
        ->and(CourseCaseStudyDecision::whereHas('submission', fn ($query) => $query->where('course_assignment_id', $fixture['assignment']->id))->count())->toBe(2)
        ->and(CourseItemCompletion::where('course_assignment_id', $fixture['assignment']->id)->count())->toBe(1)
        ->and($fixture['assignment']->fresh()->status)->toBe(CourseAssignmentStatus::Completed)
        ->and($fixture['content']->fresh()->exists)->toBeTrue()
        ->and($fixture['course']->fresh()->retired_at)->not->toBeNull();
});

test('pre-submit learner HTTP projection allowlists content and keeps answer metadata secret', function () {
    $fixture = courseCaseRuntimeFixture();
    $response = $this->actingAs($fixture['learner'])->getJson(route('user.courses.items.case-study.show', [$fixture['assignment'], $fixture['item']->id]));
    $response->assertOk()->assertJsonPath('state', 'ready')->assertJsonPath('scenes.0.options.0.option_text', 'Rotasi token segera.');
    $encoded = $response->getContent();
    expect($encoded)->not->toContain('quality')->not->toContain('feedback')->not->toContain('best_option')->not->toContain('score');

    $inertia = app(CourseLearnerReadModel::class)->course($fixture['learner'], $fixture['assignment'], $fixture['item']->id);
    expect(json_encode($inertia, JSON_THROW_ON_ERROR))->not->toContain('Token lama harus dicabut.');

    $page = $this->actingAs($fixture['learner'])->get(route('user.courses.items.show', [$fixture['assignment'], $fixture['item']->id]));
    $page->assertOk()->assertInertia(fn (AssertableInertia $inertiaPage) => $inertiaPage
        ->component('User/Courses/Show')
        ->where('runtime.requested_item.type', 'case_study')
        ->where('runtime.requested_item.case_study.state', 'ready')
        ->where('runtime.requested_item.case_study.scenes.0.options.0.option_text', 'Rotasi token segera.'));
    expect($page->getContent())->not->toContain('Token lama harus dicabut.', 'quality', 'feedback');
});

test('runtime authorization denies wrong learner roles tenancy ancestry locking cancellation and expired entitlement', function () {
    $fixture = courseCaseRuntimeFixture(precedingRequired: true);
    $foreign = courseCaseRuntimeFixture();
    $route = route('user.courses.items.case-study.show', [$fixture['assignment'], $fixture['item']->id]);

    $this->actingAs($foreign['learner'])->getJson($route)->assertForbidden();
    $this->actingAs($fixture['admin'])->getJson($route)->assertForbidden();
    $this->actingAs($fixture['platform'])->getJson($route)->assertForbidden();
    $this->actingAs($fixture['learner'])->getJson($route)->assertForbidden();
    $this->actingAs($fixture['learner'])->getJson(route('user.courses.items.case-study.show', [$fixture['assignment'], $foreign['item']->id]))->assertNotFound();

    CourseItemCompletion::forceCreate([
        'course_assignment_id' => $fixture['assignment']->id, 'tenant_id' => $fixture['tenant']->id,
        'learning_item_id' => $fixture['before']->id, 'completion_method' => 'article', 'completed_at' => now(),
    ]);
    $this->actingAs($fixture['learner'])->getJson($route)->assertOk();
    $fixture['subscription']->update(['ends_at' => now()]);
    $this->actingAs($fixture['learner'])->postJson(route('user.courses.items.case-study.submit', [$fixture['assignment'], $fixture['item']->id]), ['decisions' => caseRuntimeDecisions($fixture)])->assertForbidden();
    expect(CourseCaseStudySubmission::count())->toBe(0);
});

test('valid server-authoritative submission derives score completes final item issues one certificate and exposes review', function () {
    $fixture = courseCaseRuntimeFixture();
    $response = $this->actingAs($fixture['learner'])->postJson(
        route('user.courses.items.case-study.submit', [$fixture['assignment'], $fixture['item']->id]),
        ['decisions' => caseRuntimeDecisions($fixture)],
    );
    $response->assertOk()->assertJsonPath('state', 'completed')->assertJsonPath('score', 80);
    $submission = CourseCaseStudySubmission::sole();

    expect($submission->user_id)->toBe($fixture['learner']->id)
        ->and($submission->course_version_id)->toBe($fixture['version']->id)
        ->and($submission->decisions)->toHaveCount(2)
        ->and($submission->submitted_at?->equalTo($submission->completed_at))->toBeTrue()
        ->and(CourseItemCompletion::where('completion_method', 'case_study')->count())->toBe(1)
        ->and($fixture['assignment']->fresh()->status)->toBe(CourseAssignmentStatus::Completed)
        ->and(CourseCertificate::where('course_assignment_id', $fixture['assignment']->id)->count())->toBe(1)
        ->and(AuditLog::where('action', 'course.case_study_submitted')->count())->toBe(1);

    $this->actingAs($fixture['learner'])->getJson(route('user.courses.items.case-study.review', [$fixture['assignment'], $fixture['item']->id]))
        ->assertOk()->assertJsonPath('scenes.0.options.0.quality', 'best')->assertJsonPath('scenes.0.options.0.selected', true);
    $this->actingAs($fixture['admin'])->getJson(route('user.courses.items.case-study.review', [$fixture['assignment'], $fixture['item']->id]))->assertForbidden();
});

test('score zero still completes while a non-final Case Study does not issue a premature certificate', function () {
    $fixture = courseCaseRuntimeFixture(followingRequired: true);
    $result = app(CourseCaseStudySubmissionService::class)->submit(
        $fixture['learner'], $fixture['assignment'], $fixture['item']->id, caseRuntimeDecisions($fixture, 'poor', 'poor'),
    );

    expect($result['score'])->toBe(0)
        ->and($fixture['assignment']->fresh()->status)->toBe(CourseAssignmentStatus::InProgress)
        ->and(CourseCertificate::where('course_assignment_id', $fixture['assignment']->id)->exists())->toBeFalse();
});

test('score mapping is deterministic for every representative quality mix', function (string $first, string $second, int $expected) {
    $fixture = courseCaseRuntimeFixture();
    $result = app(CourseCaseStudySubmissionService::class)->submit(
        $fixture['learner'], $fixture['assignment'], $fixture['item']->id, caseRuntimeDecisions($fixture, $first, $second),
    );

    expect($result['score'])->toBe($expected)
        ->and($fixture['assignment']->fresh()->status)->toBe(CourseAssignmentStatus::Completed);
})->with([
    'all best' => ['best', 'best', 100],
    'best and acceptable' => ['best', 'acceptable', 80],
    'best and poor' => ['best', 'poor', 50],
    'all poor' => ['poor', 'poor', 0],
]);

test('invalid exact decision sets and authority fields persist no evidence', function (string $variant) {
    $fixture = courseCaseRuntimeFixture();
    $decisions = caseRuntimeDecisions($fixture);
    $payload = match ($variant) {
        'empty' => ['decisions' => []],
        'missing scene' => ['decisions' => [$decisions[0]]],
        'duplicate scene' => ['decisions' => [$decisions[0], $decisions[0]]],
        'option from another scene' => ['decisions' => [
            ['scene_id' => $fixture['sceneOne']->id, 'selected_option_id' => $fixture['options'][$fixture['sceneTwo']->id]['best']->id],
            $decisions[1],
        ]],
        'client score' => ['decisions' => $decisions, 'score' => 100],
    };
    $this->actingAs($fixture['learner'])->postJson(
        route('user.courses.items.case-study.submit', [$fixture['assignment'], $fixture['item']->id]),
        $payload,
    )->assertUnprocessable();

    expect(CourseCaseStudySubmission::count())->toBe(0)
        ->and(CourseCaseStudyDecision::count())->toBe(0)
        ->and(CourseItemCompletion::count())->toBe(0);
})->with(['empty', 'missing scene', 'duplicate scene', 'option from another scene', 'client score']);

test('same and different payload replay return the single canonical result without duplicate side effects', function () {
    $fixture = courseCaseRuntimeFixture();
    $service = app(CourseCaseStudySubmissionService::class);
    $first = $service->submit($fixture['learner'], $fixture['assignment'], $fixture['item']->id, caseRuntimeDecisions($fixture));
    $same = $service->submit($fixture['learner'], $fixture['assignment']->fresh(), $fixture['item']->id, caseRuntimeDecisions($fixture));
    $different = $service->submit($fixture['learner'], $fixture['assignment']->fresh(), $fixture['item']->id, caseRuntimeDecisions($fixture, 'poor', 'best'));

    expect($same['submission_id'])->toBe($first['submission_id'])
        ->and($different['submission_id'])->toBe($first['submission_id'])
        ->and($different['score'])->toBe(80)
        ->and(CourseCaseStudySubmission::count())->toBe(1)
        ->and(CourseCaseStudyDecision::count())->toBe(2)
        ->and(CourseItemCompletion::count())->toBe(1)
        ->and(CourseCertificate::count())->toBe(1)
        ->and(AuditLog::where('action', 'course.case_study_submitted')->count())->toBe(1);
});

test('submission transaction rolls back all evidence when completion integration fails', function () {
    $fixture = courseCaseRuntimeFixture();
    $completion = Mockery::mock(CourseCompletionService::class);
    $completion->shouldReceive('completeSubmittedCaseStudyLocked')->once()->andThrow(new RuntimeException('forced rollback'));
    app()->instance(CourseCompletionService::class, $completion);
    $service = app(CourseCaseStudySubmissionService::class);

    expect(fn () => $service->submit($fixture['learner'], $fixture['assignment'], $fixture['item']->id, caseRuntimeDecisions($fixture)))
        ->toThrow(RuntimeException::class, 'forced rollback');
    expect(CourseCaseStudySubmission::count())->toBe(0)
        ->and(CourseCaseStudyDecision::count())->toBe(0)
        ->and(CourseItemCompletion::count())->toBe(0)
        ->and(CourseCertificate::count())->toBe(0)
        ->and(AuditLog::where('action', 'course.case_study_submitted')->count())->toBe(0);
});

test('optional Case Study completion never blocks required Course completion', function () {
    $fixture = courseCaseRuntimeFixture(followingRequired: true, caseRequired: false);
    app(CourseCompletionService::class)->completeArticle($fixture['learner'], $fixture['assignment'], $fixture['after']->id);

    expect($fixture['assignment']->fresh()->status)->toBe(CourseAssignmentStatus::Completed)
        ->and(CourseCaseStudySubmission::count())->toBe(0)
        ->and(CourseCertificate::count())->toBe(1);
});

test('required Case Study unlocks the next required item and remains readable after completion', function () {
    $fixture = courseCaseRuntimeFixture(followingRequired: true);
    $sequential = app(CourseSequentialAccessService::class);
    expect($sequential->itemState($fixture['assignment'], $fixture['after']->id)['accessible'])->toBeFalse();

    app(CourseCaseStudySubmissionService::class)->submit(
        $fixture['learner'], $fixture['assignment'], $fixture['item']->id, caseRuntimeDecisions($fixture),
    );

    expect($sequential->itemState($fixture['assignment']->fresh(), $fixture['after']->id)['accessible'])->toBeTrue();
    $this->actingAs($fixture['learner'])->getJson(route('user.courses.items.case-study.review', [$fixture['assignment'], $fixture['item']->id]))->assertOk();
});

test('expired entitlement preserves canonical evidence and restoration resumes the same review', function () {
    $fixture = courseCaseRuntimeFixture();
    $result = app(CourseCaseStudySubmissionService::class)->submit(
        $fixture['learner'], $fixture['assignment'], $fixture['item']->id, caseRuntimeDecisions($fixture),
    );
    $fixture['subscription']->update(['ends_at' => now()]);
    $this->actingAs($fixture['learner'])->getJson(route('user.courses.items.case-study.review', [$fixture['assignment'], $fixture['item']->id]))->assertForbidden();
    expect(CourseCaseStudySubmission::whereKey($result['submission_id'])->exists())->toBeTrue();

    $fixture['subscription']->update(['ends_at' => now()->addDay()]);
    $this->actingAs($fixture['learner'])->getJson(route('user.courses.items.case-study.review', [$fixture['assignment'], $fixture['item']->id]))
        ->assertOk()->assertJsonPath('submission_id', $result['submission_id']);
});

test('submission and review remain bound to the pinned published version after a replacement is published', function () {
    $fixture = courseCaseRuntimeFixture();
    $draft = app(CourseDraftService::class)->getOrCreateDraft($fixture['platform'], $fixture['course']->fresh());
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
    $replacementItem = LearningItem::query()
        ->whereIn('course_module_id', CourseModule::query()->where('course_version_id', $draft->id)->select('id'))
        ->where('type', 'case_study')
        ->firstOrFail();
    $replacementScene = $replacementItem->caseStudyContent->scenes()->firstOrFail();
    $replacementScene->update(['situation' => 'Situasi versi pengganti.']);
    DB::transaction(function () use ($fixture, $draft): void {
        Course::query()->whereKey($fixture['course']->id)->update([
            'current_draft_version_id' => null,
            'current_published_version_id' => $draft->id,
        ]);
        CourseVersion::query()->whereKey($draft->id)->update([
            'state' => 'published',
            'published_by' => $fixture['platform']->id,
            'published_at' => now(),
        ]);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
    });

    $tampered = caseRuntimeDecisions($fixture);
    $tampered[0]['selected_option_id'] = $replacementScene->options()->firstOrFail()->id;
    expect(fn () => app(CourseCaseStudySubmissionService::class)->submit(
        $fixture['learner'], $fixture['assignment'], $fixture['item']->id, $tampered,
    ))->toThrow(ValidationException::class);

    app(CourseCaseStudySubmissionService::class)->submit(
        $fixture['learner'], $fixture['assignment'], $fixture['item']->id, caseRuntimeDecisions($fixture),
    );
    $review = app(CourseCaseStudySubmissionService::class)->review($fixture['learner'], $fixture['assignment']->fresh(), $fixture['item']->id);

    expect($fixture['assignment']->fresh()->course_version_id)->toBe($fixture['version']->id)
        ->and($review['scenes'][0]['id'])->toBe($fixture['sceneOne']->id)
        ->and($review['scenes'][0]['situation'])->toBe('Token API terlihat di repositori.')
        ->and(json_encode($review, JSON_THROW_ON_ERROR))->not->toContain('Situasi versi pengganti.');
});

test('database forbids Case Study completion without complete authoritative evidence', function () {
    $fixture = courseCaseRuntimeFixture();

    expect(fn () => DB::transaction(fn () => CourseItemCompletion::forceCreate([
        'course_assignment_id' => $fixture['assignment']->id,
        'tenant_id' => $fixture['tenant']->id,
        'learning_item_id' => $fixture['item']->id,
        'completion_method' => 'case_study',
        'completed_at' => now(),
    ])))->toThrow(QueryException::class);
    expect(CourseItemCompletion::count())->toBe(0);
});

test('completed Course Case score does not enter the legacy Awareness Score case signal', function () {
    $fixture = courseCaseRuntimeFixture();
    $before = (new AwarenessScore)->compute(collect(), collect(), collect(), collect(), collect());
    app(CourseCaseStudySubmissionService::class)->submit(
        $fixture['learner'], $fixture['assignment'], $fixture['item']->id, caseRuntimeDecisions($fixture),
    );
    $after = (new AwarenessScore)->compute(collect(), collect(), collect(), collect(), collect());

    expect($after)->toBe($before)
        ->and(collect($after['breakdown'])->firstWhere('key', 'case')['score'])->toBe(0)
        ->and(CourseCaseStudySubmission::sole()->score)->toBe(80);
});

test('cancelled assignment and inactive learner cannot submit', function (string $condition) {
    $fixture = courseCaseRuntimeFixture();
    if ($condition === 'cancelled') {
        app(CourseAssignmentService::class)->cancel($fixture['admin'], $fixture['assignment'], 'Dibatalkan untuk tes.');
    } else {
        $fixture['learner']->update(['is_active' => false]);
    }

    expect(fn () => app(CourseCaseStudySubmissionService::class)->submit(
        $fixture['learner']->fresh(), $fixture['assignment']->fresh(), $fixture['item']->id, caseRuntimeDecisions($fixture),
    ))->toThrow(HttpException::class);
    expect(CourseCaseStudySubmission::count())->toBe(0);
})->with(['cancelled', 'inactive']);
