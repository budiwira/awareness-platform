<?php

use App\Enums\CourseAssignmentStatus;
use App\Enums\UserRole;
use App\Models\ArticleContent;
use App\Models\Course;
use App\Models\CourseModule;
use App\Models\CourseVersion;
use App\Models\LearningItem;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CourseAssignmentService;
use App\Services\CourseCompletionService;
use App\Services\CourseDraftService;
use App\Services\CourseLearnerReadModel;
use App\Services\CourseRetirementService;
use App\Services\LearnerEvidenceReadModel;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\HttpException;

function courseUxFixture(int $versionNumber = 2): array
{
    $tenant = Tenant::factory()->create();
    $platform = User::factory()->superAdmin()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::User, 'name' => 'Nadia Learner']);
    $inactiveLearner = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::User, 'is_active' => false]);
    $package = Package::create([
        'name' => 'UX Package', 'slug' => 'ux-package-'.uniqid(), 'price_monthly' => 0,
        'max_users' => 20, 'features' => ['training'], 'includes_all_modules' => false,
        'is_active' => true, 'is_free' => false,
    ]);
    $subscription = Subscription::create([
        'tenant_id' => $tenant->id, 'package_id' => $package->id, 'kind' => 'standard',
        'status' => 'active', 'started_at' => now()->subMinute(), 'ends_at' => now()->addDay(),
    ]);
    $course = Course::forceCreate(['code' => 'ux-'.uniqid(), 'next_version_number' => $versionNumber + 1, 'created_by' => $platform->id]);
    $version = CourseVersion::forceCreate([
        'course_id' => $course->id, 'version_number' => $versionNumber, 'state' => 'draft',
        'title' => 'Course UX Aman', 'description' => 'Deskripsi Course.',
        'learning_objectives' => ['Mengenali risiko'], 'created_by' => $platform->id,
    ]);
    $module = CourseModule::forceCreate(['course_version_id' => $version->id, 'title' => 'Modul Utama', 'position' => 1]);
    $items = collect([1, 2])->map(function (int $position) use ($module): LearningItem {
        $item = LearningItem::forceCreate([
            'course_module_id' => $module->id, 'type' => 'article', 'title' => 'Artikel '.$position,
            'position' => $position, 'is_required' => true,
        ]);
        ArticleContent::forceCreate(['learning_item_id' => $item->id, 'content_html' => '<p>Konten aman.</p>']);

        return $item;
    });
    $optionalItem = LearningItem::forceCreate([
        'course_module_id' => $module->id, 'type' => 'article', 'title' => 'Artikel Opsional',
        'position' => 3, 'is_required' => false,
    ]);
    ArticleContent::forceCreate(['learning_item_id' => $optionalItem->id, 'content_html' => '<p>Konten opsional.</p>']);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
    $version->forceFill(['state' => 'published', 'published_by' => $platform->id, 'published_at' => now()])->save();
    $course->forceFill(['current_published_version_id' => $version->id])->save();
    $package->courses()->attach($course->id, ['created_by' => $platform->id, 'created_at' => now()]);
    $assignment = app(CourseAssignmentService::class)->create($admin, $learner->id, $course->id);

    return compact('tenant', 'platform', 'admin', 'learner', 'inactiveLearner', 'package', 'subscription', 'course', 'version', 'items', 'optionalItem', 'assignment');
}

test('Learner Course card keeps runtime and certificate states independent', function () {
    $card = file_get_contents(resource_path('js/Components/CourseCard.vue'));

    expect($card)
        ->toContain('!props.assignment.runtime_available')
        ->toContain('assignment.certificate_available')
        ->toContain('v-if="canOpenCourse"')
        ->toContain('props.assignment.runtime_available')
        ->toContain('Akses belajar sedang dijeda')
        ->not->toContain('Lanjutkan pembelajaran</Link>');
});

test('Learner Quiz submission refreshes authoritative progression without replacing the visible result', function () {
    $show = file_get_contents(resource_path('js/Pages/User/Courses/Show.vue'));

    expect($show)
        ->toContain("quizResult.value = data;\n        quizAttempt.value = null;")
        ->toContain("if (props.previewMode) await previewPost('platform.courses.preview.view', [], { item_id: runtime.value.requested_item.id });\n        else router.reload({ only: ['runtime'], preserveScroll: true });")
        ->toContain('watch(() => props.runtime, (next) => { runtime.value = next; });');
});

test('Tenant historical assignment progress stays pinned through replacement publication and retirement', function () {
    $fixture = courseUxFixture(1);
    app(CourseCompletionService::class)->completeArticle($fixture['learner'], $fixture['assignment'], $fixture['items'][0]->id);

    $assertProgress = function (int $completed, int $total, int $percentage) use ($fixture): void {
        $this->actingAs($fixture['admin'])->get(route('tenant.course-assignments.show', $fixture['assignment']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('assignment.version_number', 1)
                ->where('assignment.progress.required_completed', $completed)
                ->where('assignment.progress.required_total', $total)
                ->where('assignment.progress.percentage', $percentage)
                ->where('assignment.progress.optional_total', 1));
    };

    $assertProgress(1, 2, 50);

    $draft = app(CourseDraftService::class)->getOrCreateDraft($fixture['platform'], $fixture['course']->fresh());
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
    LearningItem::query()
        ->whereIn('course_module_id', CourseModule::query()->where('course_version_id', $draft->id)->select('id'))
        ->where('is_required', true)
        ->orderBy('id')
        ->firstOrFail()
        ->update(['is_required' => false]);
    DB::transaction(function () use ($draft, $fixture): void {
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

    expect($fixture['assignment']->fresh()->course_version_id)->toBe($fixture['version']->id);
    $assertProgress(1, 2, 50);

    app(CourseRetirementService::class)->retire($fixture['platform'], $fixture['course']->fresh(), 'Digantikan kurikulum baru.');
    $assertProgress(1, 2, 50);

    app(CourseCompletionService::class)->completeArticle($fixture['learner'], $fixture['assignment']->fresh(), $fixture['items'][1]->id);
    $assertProgress(2, 2, 100);

    $foreignAdmin = User::factory()->tenantAdmin()->create();
    $this->actingAs($foreignAdmin)->get(route('tenant.course-assignments.show', $fixture['assignment']))->assertForbidden();
});

test('Tenant Course assignment UX projection is allowlisted filterable and server-authoritative', function () {
    $fixture = courseUxFixture();

    $this->actingAs($fixture['admin'])->get(route('tenant.course-assignments.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Tenant/CourseAssignments/Index')
            ->has('assignments', 1)
            ->where('assignments.0.learner.name', 'Nadia Learner')
            ->where('assignments.0.course_title', 'Course UX Aman')
            ->where('assignments.0.progress.required_total', 2)
            ->where('assignments.0.progress.percentage', 0)
            ->has('options.learners', 1)
            ->has('options.courses', 1)
            ->where('options.subscription_active', true));

    $this->actingAs($fixture['admin'])->get(route('tenant.course-assignments.index', ['status' => 'completed']))
        ->assertInertia(fn (Assert $page) => $page->has('assignments', 0)->where('filters.status', 'completed'));

    $foreignAdmin = User::factory()->tenantAdmin()->create();
    $this->actingAs($foreignAdmin)->get(route('tenant.course-assignments.show', $fixture['assignment']))->assertForbidden();
});

test('Tenant Course assignment options expose safe empty prerequisites without broadening eligibility', function (string $scenario) {
    $fixture = courseUxFixture();

    match ($scenario) {
        'no entitled Course' => $fixture['package']->courses()->detach($fixture['course']->id),
        'no active learner' => $fixture['learner']->update(['is_active' => false]),
        'inactive subscription' => $fixture['subscription']->update(['ends_at' => now()]),
    };

    $this->actingAs($fixture['admin'])->get(route('tenant.course-assignments.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Tenant/CourseAssignments/Index')
            ->has('options.learners', $scenario === 'no active learner' ? 0 : 1)
            ->has('options.courses', in_array($scenario, ['no entitled Course', 'inactive subscription'], true) ? 0 : 1)
            ->where('options.subscription_active', $scenario !== 'inactive subscription'));
})->with(['no entitled Course', 'no active learner', 'inactive subscription']);

test('Learner Course UX uses required-only progress and preserves entitlement removal continuity', function () {
    $fixture = courseUxFixture();
    app(CourseCompletionService::class)->completeArticle($fixture['learner'], $fixture['assignment'], $fixture['items'][0]->id);
    $fixture['package']->courses()->detach($fixture['course']->id);

    $this->actingAs($fixture['learner'])->get(route('user.courses.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('User/Courses/Index')
            ->has('current_learning', 1)
            ->has('completed_history', 0)
            ->where('current_learning.0.progress.required_completed', 1)
            ->where('current_learning.0.progress.required_total', 2)
            ->where('current_learning.0.progress.percentage', 50)
            ->where('current_learning.0.contexts', [])
            ->where('current_learning.0.topic', null)
            ->where('current_learning.0.artwork_variant', fn (int $variant): bool => $variant >= 0 && $variant <= 5)
            ->where('current_learning.0.runtime_available', true));
    $this->actingAs($fixture['learner'])->get(route('user.courses.show', $fixture['assignment']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('runtime.progress.percentage', 50)
            ->where('runtime.continue_learning.item_id', $fixture['items'][1]->id));
});

test('Course Detail and focused player projections remain learner-owned tenant-isolated and role-protected', function () {
    $owned = courseUxFixture();
    $foreign = courseUxFixture();

    $this->actingAs($owned['learner'])->get(route('user.courses.show', $owned['assignment']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('User/Courses/Show')
            ->where('runtime.assignment.id', $owned['assignment']->id)
            ->where('runtime.requested_item', null)
            ->where('runtime.continue_learning.item_id', $owned['items'][0]->id)
            ->where('runtime.modules.0.items.0.accessible', true)
            ->where('runtime.modules.0.items.1.locked', true));

    $this->actingAs($owned['learner'])->get(route('user.courses.items.show', [$owned['assignment'], $owned['items'][0]->id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('User/Courses/Show')
            ->where('runtime.assignment.id', $owned['assignment']->id)
            ->where('runtime.requested_item.id', $owned['items'][0]->id)
            ->where('runtime.requested_item.type', 'article')
            ->where('runtime.navigation.previous', null)
            ->where('runtime.navigation.next', null));

    $this->actingAs($foreign['learner'])->get(route('user.courses.show', $owned['assignment']))->assertForbidden();
    $this->actingAs($foreign['learner'])->get(route('user.courses.items.show', [$owned['assignment'], $owned['items'][0]->id]))->assertForbidden();
    $this->actingAs($owned['admin'])->get(route('user.courses.show', $owned['assignment']))->assertForbidden();
});

test('Cancelled Course is history-only and expired subscription pauses rather than deletes progress', function () {
    $fixture = courseUxFixture();
    app(CourseCompletionService::class)->completeArticle($fixture['learner'], $fixture['assignment'], $fixture['items'][0]->id);
    $fixture['subscription']->update(['ends_at' => now()]);

    $this->actingAs($fixture['learner'])->get(route('user.courses.index'))
        ->assertInertia(fn (Assert $page) => $page->has('current_learning', 1)->where('current_learning.0.runtime_available', false));
    $this->actingAs($fixture['learner'])->get(route('user.courses.show', $fixture['assignment']))->assertForbidden();
    expect($fixture['assignment']->completions()->count())->toBe(1);

    $fixture['subscription']->update(['ends_at' => now()->addDay()]);
    app(CourseAssignmentService::class)->cancel($fixture['admin'], $fixture['assignment']->fresh(), 'Program organisasi berubah.');
    $this->actingAs($fixture['learner'])->get(route('user.courses.index'))
        ->assertInertia(fn (Assert $page) => $page->has('current_learning', 0)->has('completed_history', 0));
    $this->actingAs($fixture['admin'])->get(route('tenant.course-assignments.show', $fixture['assignment']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('assignment.status', 'cancelled')
            ->where('assignment.cancellation_reason', 'Program organisasi berubah.')
            ->where('assignment.can_cancel', false));
});

test('My Learning separates one current assignment from deterministic completed history', function () {
    $fixture = courseUxFixture();
    $completion = app(CourseCompletionService::class);
    $completion->completeArticle($fixture['learner'], $fixture['assignment'], $fixture['items'][0]->id);
    $completion->completeArticle($fixture['learner'], $fixture['assignment']->fresh(), $fixture['items'][1]->id);
    $first = $fixture['assignment']->fresh();
    $first->forceFill(['completed_at' => now()->subDay()])->save();

    $second = app(CourseAssignmentService::class)->create($fixture['admin'], $fixture['learner']->id, $fixture['course']->id);
    $completion->completeArticle($fixture['learner'], $second, $fixture['items'][0]->id);
    $completion->completeArticle($fixture['learner'], $second->fresh(), $fixture['items'][1]->id);
    $third = app(CourseAssignmentService::class)->create($fixture['admin'], $fixture['learner']->id, $fixture['course']->id);

    $this->actingAs($fixture['learner'])->get(route('user.courses.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('current_learning', 1)
            ->where('current_learning.0.id', $third->id)
            ->has('completed_history', 2)
            ->where('completed_history.0.id', $second->id)
            ->where('completed_history.1.id', $first->id)
            ->where('current_learning.0.artwork_variant', fn (int $variant): bool => $variant === abs(crc32((string) $fixture['course']->id)) % 6)
            ->where('completed_history.0.artwork_variant', fn (int $variant): bool => $variant === abs(crc32((string) $fixture['course']->id)) % 6)
            ->where('completed_history.1.artwork_variant', fn (int $variant): bool => $variant === abs(crc32((string) $fixture['course']->id)) % 6));
});

test('My Learning keeps needs attention safe and paused Course non actionable', function () {
    $attention = courseUxFixture();
    $this->actingAs($attention['learner']);
    $attention['assignment']->forceFill([
        'status' => CourseAssignmentStatus::InProgress,
        'started_at' => now(),
    ])->save();
    $attention['assignment']->forceFill(['status' => CourseAssignmentStatus::NeedsAttention])->save();

    $response = $this->actingAs($attention['learner'])->get(route('user.courses.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('current_learning.0.status', 'needs_attention')
            ->where('current_learning.0.runtime_available', true));

    expect($response->getContent())
        ->not->toContain('blocked_reason')
        ->not->toContain('cancellation_reason')
        ->not->toContain('correct_index');

    $attention['subscription']->forceFill(['ends_at' => now()->subMinute()])->save();
    $this->actingAs($attention['learner'])->get(route('user.courses.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('current_learning.0.status', 'needs_attention')
            ->where('current_learning.0.runtime_available', false)
            ->where('current_learning.0.saved_progress.completed_items', 0));
});

test('My Learning rejects wrong roles and isolates foreign tenant projections', function () {
    $owned = courseUxFixture();
    $foreign = courseUxFixture();

    $this->actingAs($owned['learner'])->get(route('user.courses.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('current_learning', 1)
            ->where('current_learning.0.id', $owned['assignment']->id)
            ->where('current_learning', fn ($items): bool => collect($items)->where('id', $foreign['assignment']->id)->isEmpty()));

    $this->actingAs($owned['admin'])->get(route('user.courses.index'))->assertForbidden();
    expect(fn () => app(CourseLearnerReadModel::class)->assignments($owned['admin']))
        ->toThrow(HttpException::class);
});

test('repeated Course completions issue distinct valid assignment certificates', function () {
    $fixture = courseUxFixture();
    $completion = app(CourseCompletionService::class);
    $completion->completeArticle($fixture['learner'], $fixture['assignment'], $fixture['items'][0]->id);
    $completion->completeArticle($fixture['learner'], $fixture['assignment']->fresh(), $fixture['items'][1]->id);
    $first = $fixture['assignment']->fresh();

    $second = app(CourseAssignmentService::class)->create($fixture['admin'], $fixture['learner']->id, $fixture['course']->id);
    $completion->completeArticle($fixture['learner'], $second, $fixture['items'][0]->id);
    $completion->completeArticle($fixture['learner'], $second->fresh(), $fixture['items'][1]->id);
    $second->refresh();

    expect($first->certificate)->not->toBeNull()
        ->and($second->certificate)->not->toBeNull()
        ->and($first->certificate->id)->not->toBe($second->certificate->id)
        ->and($first->certificate->verification_code)->not->toBe($second->certificate->verification_code)
        ->and($first->certificate->course_assignment_id)->toBe($first->id)
        ->and($second->certificate->course_assignment_id)->toBe($second->id);

    $this->actingAs($fixture['learner'])->get(route('user.courses.certificate', $first))->assertOk();
    $this->actingAs($fixture['learner'])->get(route('user.courses.certificate', $second))->assertOk();
});

test('Certificate views use immutable snapshots and enforce learner and tenant ownership', function () {
    $fixture = courseUxFixture();
    $completion = app(CourseCompletionService::class);
    $completion->completeArticle($fixture['learner'], $fixture['assignment'], $fixture['items'][0]->id);
    $completion->completeArticle($fixture['learner'], $fixture['assignment']->fresh(), $fixture['items'][1]->id);
    $fixture['learner']->update(['name' => 'Nama Setelah Selesai']);

    $this->actingAs($fixture['learner'])->get(route('user.courses.certificate', $fixture['assignment']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Courses/Certificate')
            ->where('certificate.learner_name', 'Nadia Learner')
            ->where('certificate.course_title', 'Course UX Aman')
            ->where('certificate.course_version', 'v2')
            ->missing('certificate.learner_id')
            ->missing('certificate.course_id'));
    $this->actingAs($fixture['admin'])->get(route('tenant.course-assignments.certificate', $fixture['assignment']))->assertOk();
    $otherLearner = User::factory()->create(['tenant_id' => $fixture['tenant']->id]);
    $this->actingAs($otherLearner)->get(route('user.courses.certificate', $fixture['assignment']))->assertForbidden();
    $foreignAdmin = User::factory()->tenantAdmin()->create();
    $this->actingAs($foreignAdmin)->get(route('tenant.course-assignments.certificate', $fixture['assignment']))->assertForbidden();
});

test('learner evidence destinations preserve recurring assignment cycles after retirement and entitlement loss', function () {
    $fixture = courseUxFixture();
    $completion = app(CourseCompletionService::class);
    $assignments = app(CourseAssignmentService::class);

    $completion->completeArticle($fixture['learner'], $fixture['assignment'], $fixture['items'][0]->id);
    $completion->completeArticle($fixture['learner'], $fixture['assignment']->fresh(), $fixture['items'][1]->id);
    $first = $fixture['assignment']->fresh();

    $this->travel(1)->minutes();
    $second = $assignments->create($fixture['admin'], $fixture['learner']->id, $fixture['course']->id);
    $completion->completeArticle($fixture['learner'], $second, $fixture['items'][0]->id);
    $completion->completeArticle($fixture['learner'], $second->fresh(), $fixture['items'][1]->id);
    $second->refresh();

    $this->travel(1)->minutes();
    $cancelled = $assignments->create($fixture['admin'], $fixture['learner']->id, $fixture['course']->id);
    $assignments->cancel($fixture['admin'], $cancelled, 'Siklus tidak lagi diperlukan.');

    $fixture['package']->courses()->detach($fixture['course']->id);
    app(CourseRetirementService::class)->retire($fixture['platform'], $fixture['course']->fresh(), 'Materi telah digantikan.');

    $this->actingAs($fixture['learner'])->get(route('user.certificates.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('User/Progress/Certificates')
            ->has('certificates.data', 2)
            ->where('certificates.current_page', 1)
            ->where('certificates.per_page', 12)
            ->where('certificates.data.0.course_title', 'Course UX Aman')
            ->where('certificates.data.0.view_url', route('user.courses.certificate', $second))
            ->where('certificates.data.1.course_title', 'Course UX Aman')
            ->where('certificates.data.1.view_url', route('user.courses.certificate', $first))
            ->missing('certificates.data.0.tenant_id')
            ->missing('certificates.data.0.learner_id')
            ->missing('certificates.data.0.verification_code')
            ->missing('certificates.data.0.reference'));

    $this->actingAs($fixture['learner'])->get(route('user.learning-history.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('User/Progress/LearningHistory')
            ->has('history.data', 3)
            ->where('history.current_page', 1)
            ->where('history.per_page', 15)
            ->where('history.data.0.status_label', 'Dibatalkan')
            ->where('history.data.1.status_label', 'Selesai')
            ->where('history.data.2.status_label', 'Selesai')
            ->where('history.data.1.certificate_url', route('user.courses.certificate', $second))
            ->where('history.data.2.certificate_url', route('user.courses.certificate', $first))
            ->missing('history.data.0.cancellation_reason')
            ->missing('history.data.0.tenant_id')
            ->missing('history.data.0.learner_id'));

    $this->actingAs($fixture['learner'])->get(route('user.courses.certificate', $first))->assertOk();
    $this->actingAs($fixture['learner'])->get(route('user.courses.certificate', $second))->assertOk();
});

test('learner evidence routes isolate learners tenants roles and invalid assignment references', function () {
    $owned = courseUxFixture();
    $foreign = courseUxFixture();
    $completion = app(CourseCompletionService::class);
    $completion->completeArticle($owned['learner'], $owned['assignment'], $owned['items'][0]->id);
    $completion->completeArticle($owned['learner'], $owned['assignment']->fresh(), $owned['items'][1]->id);
    $completion->completeArticle($foreign['learner'], $foreign['assignment'], $foreign['items'][0]->id);
    $completion->completeArticle($foreign['learner'], $foreign['assignment']->fresh(), $foreign['items'][1]->id);

    $sameTenantLearner = User::factory()->create(['tenant_id' => $owned['tenant']->id, 'role' => UserRole::User]);
    $this->actingAs($sameTenantLearner)->get(route('user.certificates.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('certificates.data', 0));
    $this->actingAs($sameTenantLearner)->get(route('user.learning-history.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('history.data', 0));
    $this->actingAs($sameTenantLearner)->get(route('user.courses.certificate', $owned['assignment']))->assertForbidden();

    $this->actingAs($owned['learner'])->get(route('user.courses.certificate', $foreign['assignment']))->assertForbidden();
    $this->actingAs($owned['learner'])->get('/me/courses/999999999/certificate')->assertNotFound();
    $this->actingAs($owned['admin'])->get(route('user.certificates.index'))->assertForbidden();
    $this->actingAs($owned['admin'])->get(route('user.learning-history.index'))->assertForbidden();
    $this->actingAs($owned['platform'])->get(route('user.certificates.index'))->assertForbidden();
    $this->actingAs($owned['platform'])->get(route('user.learning-history.index'))->assertForbidden();

    auth()->logout();
    $this->get(route('user.certificates.index'))->assertRedirect(route('login'));
    $this->get(route('user.learning-history.index'))->assertRedirect(route('login'));

    expect(fn () => app(LearnerEvidenceReadModel::class)->certificates($owned['admin']))
        ->toThrow(HttpException::class)
        ->and(fn () => app(LearnerEvidenceReadModel::class)->history($owned['admin']))
        ->toThrow(HttpException::class);
});

test('Course dashboard stats remain explicitly separate from Awareness Score inputs', function () {
    $fixture = courseUxFixture();
    $before = $this->actingAs($fixture['learner'])->get(route('user.dashboard'));
    $scoreBefore = $before->viewData('page')['props']['dashboard']['awareness_score']['overall'];
    $completion = app(CourseCompletionService::class);
    $completion->completeArticle($fixture['learner'], $fixture['assignment'], $fixture['items'][0]->id);
    $completion->completeArticle($fixture['learner'], $fixture['assignment']->fresh(), $fixture['items'][1]->id);

    $this->actingAs($fixture['learner'])->get(route('user.dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('dashboard.awareness_score.overall', $scoreBefore)
            ->where('dashboard.learning_summary.courses.completed', 1)
            ->where('dashboard.learning_summary.courses.active', 0));
});
