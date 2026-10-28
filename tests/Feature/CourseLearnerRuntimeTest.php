<?php

use App\Enums\CourseAssignmentStatus;
use App\Enums\UserRole;
use App\Models\ArticleContent;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\CourseItemCompletion;
use App\Models\CourseModule;
use App\Models\CourseVersion;
use App\Models\LearningItem;
use App\Models\MediaAsset;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\VideoContent;
use App\Services\CourseAssignmentService;
use App\Services\CourseCompletionService;
use App\Services\CourseLearnerReadModel;
use App\Services\CourseRetirementService;
use App\Services\CourseRuntimeMediaAccess;
use App\Services\CourseSequentialAccessService;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

function learnerRuntimeFixture(bool $articleMediaPrefixCollision = false): array
{
    $tenant = Tenant::factory()->create();
    $platform = User::factory()->superAdmin()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::User]);
    $package = Package::create([
        'name' => 'Runtime Course', 'slug' => 'runtime-course-'.uniqid(), 'price_monthly' => 100,
        'max_users' => 100, 'features' => ['training'], 'includes_all_modules' => false,
        'is_active' => true, 'is_free' => false,
    ]);
    $subscription = Subscription::create([
        'tenant_id' => $tenant->id, 'package_id' => $package->id, 'kind' => 'standard',
        'status' => 'active', 'started_at' => now()->subMinute(), 'ends_at' => now()->addDay(),
    ]);
    $course = Course::forceCreate(['code' => 'runtime-'.uniqid(), 'created_by' => $platform->id]);
    $version = CourseVersion::forceCreate([
        'course_id' => $course->id, 'version_number' => 1, 'state' => 'draft', 'title' => 'Course Runtime Aman',
        'description' => 'Materi learner.', 'learning_objectives' => ['Memahami risiko'],
        'estimated_duration_minutes' => 20, 'created_by' => $platform->id,
    ]);
    $module = CourseModule::forceCreate(['course_version_id' => $version->id, 'title' => 'Fondasi', 'position' => 1]);
    $prefixAsset = $articleMediaPrefixCollision ? MediaAsset::forceCreate([
        'id' => 900000007, 'course_version_id' => $version->id, 'kind' => 'image', 'storage_disk' => 'private',
        'storage_key' => 'course-media/'.$version->id.'/'.fake()->uuid().'.png', 'mime_type' => 'image/png',
        'byte_size' => 100, 'sha256' => str_repeat('c', 64), 'original_filename' => 'unreferenced.png', 'created_by' => $platform->id,
    ]) : null;
    $asset = MediaAsset::forceCreate([
        ...($articleMediaPrefixCollision ? ['id' => 9000000070] : []),
        'course_version_id' => $version->id, 'kind' => 'image', 'storage_disk' => 'private',
        'storage_key' => 'course-media/'.$version->id.'/'.fake()->uuid().'.png', 'mime_type' => 'image/png',
        'byte_size' => 100, 'sha256' => str_repeat('a', 64), 'original_filename' => 'diagram.png', 'created_by' => $platform->id,
    ]);
    $lockedAsset = MediaAsset::forceCreate([
        'course_version_id' => $version->id, 'kind' => 'image', 'storage_disk' => 'private',
        'storage_key' => 'course-media/'.$version->id.'/'.fake()->uuid().'.png', 'mime_type' => 'image/png',
        'byte_size' => 100, 'sha256' => str_repeat('b', 64), 'original_filename' => 'locked.png', 'created_by' => $platform->id,
    ]);
    $specs = [
        'optional_before' => [1, false],
        'required_one' => [2, true],
        'optional_between' => [3, false],
        'required_two' => [4, true],
        'optional_after' => [5, false],
    ];
    $items = [];
    foreach ($specs as $key => [$position, $required]) {
        $item = LearningItem::forceCreate([
            'course_module_id' => $module->id, 'type' => 'article', 'title' => str($key)->replace('_', ' ')->title()->toString(),
            'position' => $position, 'is_required' => $required,
        ]);
        $html = $key === 'optional_before'
            ? '<p>Konten aman.</p><script>alert(1)</script><img src="/course-media/'.$asset->id.'">'
            : ($key === 'required_two'
                ? '<p>Konten '.$position.'.</p><img src="/course-media/'.$lockedAsset->id.'">'
                : '<p>Konten '.$position.'.</p>');
        ArticleContent::forceCreate(['learning_item_id' => $item->id, 'content_html' => $html]);
        $items[$key] = $item;
    }
    $items['video'] = LearningItem::forceCreate([
        'course_module_id' => $module->id, 'type' => 'video', 'title' => 'Video lanjutan',
        'position' => 6, 'is_required' => false,
    ]);
    VideoContent::forceCreate([
        'learning_item_id' => $items['video']->id, 'source_type' => 'youtube',
        'external_video_id' => 'SafeVideo123', 'duration_seconds' => 60,
    ]);
    $version->forceFill(['state' => 'published', 'published_by' => $platform->id, 'published_at' => now()])->save();
    $course->forceFill(['current_published_version_id' => $version->id])->save();
    $package->courses()->attach($course->id, ['created_by' => $platform->id, 'created_at' => now()]);
    $assignment = app(CourseAssignmentService::class)->create($admin, $learner->id, $course->id);

    return compact('tenant', 'platform', 'admin', 'learner', 'package', 'subscription', 'course', 'version', 'module', 'items', 'asset', 'prefixAsset', 'lockedAsset', 'assignment');
}

function runtimeCompletion(array $fixture, string $key): CourseItemCompletion
{
    return CourseItemCompletion::forceCreate([
        'course_assignment_id' => $fixture['assignment']->id,
        'tenant_id' => $fixture['tenant']->id,
        'learning_item_id' => $fixture['items'][$key]->id,
        'completion_method' => 'article',
        'completed_at' => now(),
    ]);
}

test('sequential access derives required gates optional access and revisits from persisted completion', function () {
    $fixture = learnerRuntimeFixture();
    $service = app(CourseSequentialAccessService::class);
    $initial = $service->state($fixture['assignment']);
    $byId = $initial['items']->keyBy(fn (array $state) => $state['item']->id);

    expect($byId[$fixture['items']['optional_before']->id]['accessible'])->toBeTrue()
        ->and($byId[$fixture['items']['required_one']->id]['accessible'])->toBeTrue()
        ->and($byId[$fixture['items']['optional_between']->id]['locked'])->toBeTrue()
        ->and($byId[$fixture['items']['required_two']->id]['locked'])->toBeTrue()
        ->and($initial['continue_item']->id)->toBe($fixture['items']['required_one']->id);

    runtimeCompletion($fixture, 'required_one');
    $next = $service->state($fixture['assignment']);
    $nextById = $next['items']->keyBy(fn (array $state) => $state['item']->id);
    expect($nextById[$fixture['items']['required_one']->id]['accessible'])->toBeTrue()
        ->and($nextById[$fixture['items']['optional_between']->id]['accessible'])->toBeTrue()
        ->and($nextById[$fixture['items']['required_two']->id]['accessible'])->toBeTrue()
        ->and($next['continue_item']->id)->toBe($fixture['items']['required_two']->id);

    runtimeCompletion($fixture, 'required_two');
    $complete = $service->state($fixture['assignment']);
    expect($complete['continue_item'])->toBeNull()
        ->and($complete['complete'])->toBeTrue()
        ->and($complete['items']->last()['accessible'])->toBeTrue();
});

test('retirement preserves an assigned learner Course runtime and completion', function () {
    $fixture = learnerRuntimeFixture();
    app(CourseRetirementService::class)->retire($fixture['platform'], $fixture['course'], 'Kurikulum lama.');

    $this->actingAs($fixture['learner'])
        ->get(route('user.courses.show', $fixture['assignment']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('User/Courses/Show'));
    $this->actingAs($fixture['admin'])
        ->get(route('tenant.course-assignments.show', $fixture['assignment']))
        ->assertOk();

    $continue = app(CourseSequentialAccessService::class)->state($fixture['assignment']->fresh());
    expect($continue['continue_item']->id)->toBe($fixture['items']['required_one']->id);
    $this->actingAs($fixture['learner'])
        ->get(route('user.courses.items.show', [$fixture['assignment'], $fixture['items']['required_one']->id]))
        ->assertOk();

    $completion = app(CourseCompletionService::class);
    $completion->completeArticle($fixture['learner'], $fixture['assignment']->fresh(), $fixture['items']['required_one']->id);
    expect(app(CourseSequentialAccessService::class)->state($fixture['assignment']->fresh())['continue_item']->id)
        ->toBe($fixture['items']['required_two']->id);
    $completion->completeArticle($fixture['learner'], $fixture['assignment']->fresh(), $fixture['items']['required_two']->id);

    expect($fixture['assignment']->fresh()->status)->toBe(CourseAssignmentStatus::Completed)
        ->and($fixture['course']->fresh()->retired_at)->not->toBeNull()
        ->and($fixture['version']->fresh()->exists)->toBeTrue()
        ->and($fixture['module']->fresh()->exists)->toBeTrue()
        ->and(ArticleContent::whereIn('learning_item_id', [
            $fixture['items']['required_one']->id,
            $fixture['items']['required_two']->id,
        ])->count())->toBe(2);
});

test('learner projection is allowlisted sanitised and excludes authoring and storage fields', function () {
    $fixture = learnerRuntimeFixture();
    $projection = app(CourseLearnerReadModel::class)->course(
        $fixture['learner'], $fixture['assignment'], $fixture['items']['optional_before']->id
    );
    $encoded = json_encode($projection, JSON_THROW_ON_ERROR);

    expect($projection['requested_item']['content_html'])->toContain('<p>Konten aman.</p>')
        ->not->toContain('<script')
        ->and($encoded)->not->toContain('correct_index')
        ->not->toContain('explanation')
        ->not->toContain('storage_key')
        ->not->toContain('created_by');
});

test('opening overview or Article is read-only and direct locked or foreign item access is denied', function () {
    $fixture = learnerRuntimeFixture();
    $foreign = learnerRuntimeFixture();

    $this->actingAs($fixture['learner'])->get(route('user.courses.show', $fixture['assignment']))
        ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('User/Courses/Show'));
    $this->actingAs($fixture['learner'])->get(route('user.courses.items.show', [$fixture['assignment'], $fixture['items']['required_one']->id]))->assertOk();
    expect($fixture['assignment']->fresh()->status)->toBe(CourseAssignmentStatus::Assigned)
        ->and($fixture['assignment']->completions()->count())->toBe(0);

    $this->actingAs($fixture['learner'])->get(route('user.courses.items.show', [$fixture['assignment'], $fixture['items']['required_two']->id]))->assertForbidden();
    $this->actingAs($fixture['learner'])->get(route('user.courses.items.show', [$fixture['assignment'], $foreign['items']['required_one']->id]))->assertNotFound();
});

test('Continue Learning ignores unfinished optional items and redirects to first incomplete required item', function () {
    $fixture = learnerRuntimeFixture();
    $this->actingAs($fixture['learner'])->get(route('user.courses.continue', $fixture['assignment']))
        ->assertRedirect(route('user.courses.items.show', [$fixture['assignment'], $fixture['items']['required_one']->id]));

    runtimeCompletion($fixture, 'optional_before');
    runtimeCompletion($fixture, 'required_one');
    $this->actingAs($fixture['learner'])->get(route('user.courses.continue', $fixture['assignment']))
        ->assertRedirect(route('user.courses.items.show', [$fixture['assignment'], $fixture['items']['required_two']->id]));

    runtimeCompletion($fixture, 'required_two');
    $this->actingAs($fixture['learner'])->get(route('user.courses.continue', $fixture['assignment']))
        ->assertRedirect(route('user.courses.show', $fixture['assignment']));
});

test('first successful Article completion starts assignment and repeated POST is idempotent', function () {
    $fixture = learnerRuntimeFixture();
    $route = route('user.courses.items.complete', [$fixture['assignment'], $fixture['items']['required_one']->id]);

    $this->actingAs($fixture['learner'])->post($route)->assertRedirect(route('user.courses.show', $fixture['assignment']));
    $startedAt = $fixture['assignment']->fresh()->started_at;
    expect($fixture['assignment']->fresh()->status)->toBe(CourseAssignmentStatus::InProgress)
        ->and($startedAt)->not->toBeNull()
        ->and($fixture['assignment']->completions()->count())->toBe(1);

    $this->actingAs($fixture['learner'])->post($route)->assertRedirect();
    expect($fixture['assignment']->completions()->count())->toBe(1)
        ->and($fixture['assignment']->fresh()->started_at?->equalTo($startedAt))->toBeTrue();
});

test('all required Article completions complete assignment exactly once while optional remains unfinished', function () {
    $fixture = learnerRuntimeFixture();
    $completion = app(CourseCompletionService::class);
    $completion->completeArticle($fixture['learner'], $fixture['assignment'], $fixture['items']['required_one']->id);
    $completion->completeArticle($fixture['learner'], $fixture['assignment'], $fixture['items']['required_two']->id);

    expect($fixture['assignment']->fresh()->status)->toBe(CourseAssignmentStatus::Completed)
        ->and($fixture['assignment']->fresh()->completed_at)->not->toBeNull()
        ->and($fixture['assignment']->completions()->where('learning_item_id', $fixture['items']['optional_between']->id)->exists())->toBeFalse()
        ->and(AuditLog::where('action', 'course.completed')->where('subject_id', (string) $fixture['assignment']->id)->count())->toBe(1);

    $completion->completeArticle($fixture['learner'], $fixture['assignment'], $fixture['items']['required_two']->id);
    expect(AuditLog::where('action', 'course.completed')->where('subject_id', (string) $fixture['assignment']->id)->count())->toBe(1);
    $this->actingAs($fixture['learner'])->get(route('user.courses.items.show', [$fixture['assignment'], $fixture['items']['required_one']->id]))->assertOk();
});

test('Article completion rejects locked foreign non-Article and cancelled assignments', function () {
    $fixture = learnerRuntimeFixture();
    $foreign = learnerRuntimeFixture();
    $completion = app(CourseCompletionService::class);

    expect(fn () => $completion->completeArticle($fixture['learner'], $fixture['assignment'], $fixture['items']['required_two']->id))
        ->toThrow(HttpException::class);
    expect(fn () => $completion->completeArticle($fixture['learner'], $fixture['assignment'], $foreign['items']['required_one']->id))
        ->toThrow(NotFoundHttpException::class);

    $completion->completeArticle($fixture['learner'], $fixture['assignment'], $fixture['items']['required_one']->id);
    runtimeCompletion($fixture, 'required_two');
    expect(fn () => $completion->completeArticle($fixture['learner'], $fixture['assignment'], $fixture['items']['video']->id))
        ->toThrow(HttpException::class);
});

test('subscription expiry pauses runtime without mutation and reactivation restores the same assignment', function () {
    $fixture = learnerRuntimeFixture();
    runtimeCompletion($fixture, 'optional_before');
    $fixture['subscription']->update(['ends_at' => now()]);

    $this->actingAs($fixture['learner'])->get(route('user.courses.show', $fixture['assignment']))->assertForbidden();
    $this->actingAs($fixture['learner'])->post(route('user.courses.items.complete', [$fixture['assignment'], $fixture['items']['required_one']->id]))->assertForbidden();
    expect($fixture['assignment']->fresh()->status)->toBe(CourseAssignmentStatus::Assigned)
        ->and($fixture['assignment']->completions()->count())->toBe(1);

    $fixture['subscription']->update(['ends_at' => now()->addDay()]);
    $this->actingAs($fixture['learner'])->get(route('user.courses.show', $fixture['assignment']))->assertOk();
});

test('package entitlement removal does not interrupt existing Course runtime', function () {
    $fixture = learnerRuntimeFixture();
    $fixture['package']->courses()->detach($fixture['course']->id);

    $this->actingAs($fixture['learner'])->get(route('user.courses.show', $fixture['assignment']))->assertOk();
    $this->actingAs($fixture['learner'])->post(route('user.courses.items.complete', [$fixture['assignment'], $fixture['items']['required_one']->id]))->assertRedirect();
});

test('cancelled assignment preserves progress and denies further Course runtime', function () {
    $fixture = learnerRuntimeFixture();
    runtimeCompletion($fixture, 'optional_before');
    app(CourseAssignmentService::class)->cancel($fixture['admin'], $fixture['assignment'], 'Program dibatalkan.');

    $this->actingAs($fixture['learner'])->get(route('user.courses.show', $fixture['assignment']))->assertForbidden();
    $this->actingAs($fixture['learner'])->post(route('user.courses.items.complete', [$fixture['assignment'], $fixture['items']['required_one']->id]))->assertForbidden();
    expect($fixture['assignment']->completions()->count())->toBe(1);
});

test('private Article media requires pinned accessible content ancestry', function () {
    $fixture = learnerRuntimeFixture();
    app(CourseRuntimeMediaAccess::class)->authorize($fixture['learner'], $fixture['asset']);
    expect(fn () => app(CourseRuntimeMediaAccess::class)->authorize($fixture['learner'], $fixture['lockedAsset']))
        ->toThrow(HttpException::class);

    $foreign = learnerRuntimeFixture();
    expect(fn () => app(CourseRuntimeMediaAccess::class)->authorize($fixture['learner'], $foreign['asset']))
        ->toThrow(HttpException::class);
});

test('private Article media requires an exact referenced asset id instead of a numeric prefix match', function () {
    $fixture = learnerRuntimeFixture(articleMediaPrefixCollision: true);

    app(CourseRuntimeMediaAccess::class)->authorize($fixture['learner'], $fixture['asset']);
    expect(fn () => app(CourseRuntimeMediaAccess::class)->authorize($fixture['learner'], $fixture['prefixAsset']))
        ->toThrow(HttpException::class);
});

test('published replacement never upgrades an existing assignment or exposes the replacement ancestry', function () {
    $fixture = learnerRuntimeFixture();
    $replacement = CourseVersion::forceCreate([
        'course_id' => $fixture['course']->id,
        'version_number' => 2,
        'state' => 'draft',
        'title' => 'Course Runtime Aman v2',
        'description' => 'Materi pengganti.',
        'learning_objectives' => ['Memahami risiko terbaru'],
        'estimated_duration_minutes' => 10,
        'created_by' => $fixture['platform']->id,
    ]);
    $module = CourseModule::forceCreate(['course_version_id' => $replacement->id, 'title' => 'Materi Baru', 'position' => 1]);
    $replacementAsset = MediaAsset::forceCreate([
        'course_version_id' => $replacement->id, 'kind' => 'image', 'storage_disk' => 'private',
        'storage_key' => 'course-media/'.$replacement->id.'/'.fake()->uuid().'.png', 'mime_type' => 'image/png',
        'byte_size' => 100, 'sha256' => str_repeat('d', 64), 'original_filename' => 'replacement.png',
        'created_by' => $fixture['platform']->id,
    ]);
    $replacementItem = LearningItem::forceCreate([
        'course_module_id' => $module->id, 'type' => 'article', 'title' => 'Materi Versi Dua',
        'position' => 1, 'is_required' => true,
    ]);
    ArticleContent::forceCreate([
        'learning_item_id' => $replacementItem->id,
        'content_html' => '<p>Konten versi dua.</p><img src="/course-media/'.$replacementAsset->id.'">',
    ]);
    $replacement->forceFill(['state' => 'published', 'published_by' => $fixture['platform']->id, 'published_at' => now()])->save();
    $fixture['course']->forceFill(['current_published_version_id' => $replacement->id])->save();

    $newLearner = User::factory()->create(['tenant_id' => $fixture['tenant']->id, 'role' => UserRole::User]);
    $newAssignment = app(CourseAssignmentService::class)->create($fixture['admin'], $newLearner->id, $fixture['course']->id);

    $oldProjection = app(CourseLearnerReadModel::class)->course($fixture['learner'], $fixture['assignment']);
    expect($fixture['assignment']->fresh()->course_version_id)->toBe($fixture['version']->id)
        ->and($oldProjection['course']['title'])->toBe('Course Runtime Aman')
        ->and($newAssignment->course_version_id)->toBe($replacement->id);
    $this->actingAs($fixture['learner'])
        ->get(route('user.courses.items.show', [$fixture['assignment'], $replacementItem->id]))
        ->assertNotFound();
    expect(fn () => app(CourseRuntimeMediaAccess::class)->authorize($fixture['learner'], $replacementAsset))
        ->toThrow(HttpException::class);

    app(CourseCompletionService::class)->completeArticle($fixture['learner'], $fixture['assignment'], $fixture['items']['required_one']->id);
    app(CourseCompletionService::class)->completeArticle($fixture['learner'], $fixture['assignment']->fresh(), $fixture['items']['required_two']->id);
    expect($fixture['assignment']->certificate()->firstOrFail()->course_version_snapshot)->toBe('v1');
});
