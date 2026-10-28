<?php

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
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

function courseUxFixture(): array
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
    $course = Course::forceCreate(['code' => 'ux-'.uniqid(), 'created_by' => $platform->id]);
    $version = CourseVersion::forceCreate([
        'course_id' => $course->id, 'version_number' => 2, 'state' => 'draft',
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
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
    $version->forceFill(['state' => 'published', 'published_by' => $platform->id, 'published_at' => now()])->save();
    $course->forceFill(['current_published_version_id' => $version->id])->save();
    $package->courses()->attach($course->id, ['created_by' => $platform->id, 'created_at' => now()]);
    $assignment = app(CourseAssignmentService::class)->create($admin, $learner->id, $course->id);

    return compact('tenant', 'platform', 'admin', 'learner', 'inactiveLearner', 'package', 'subscription', 'course', 'version', 'items', 'assignment');
}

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
            ->where('current_learning.0.runtime_available', true));
    $this->actingAs($fixture['learner'])->get(route('user.courses.show', $fixture['assignment']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('runtime.progress.percentage', 50)
            ->where('runtime.continue_learning.item_id', $fixture['items'][1]->id));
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
