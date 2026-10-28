<?php

use App\Enums\UserRole;
use App\Models\AwarenessAudience;
use App\Models\AwarenessTopic;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\User;
use App\Services\AwarenessTaxonomyService;
use App\Services\CourseDraftService;
use App\Services\CoursePublicationService;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

test('Platform Admin manages the shared taxonomy over HTTP and code remains stable', function () {
    $platform = User::factory()->superAdmin()->create();

    $this->actingAs($platform)
        ->get(route('platform.course-taxonomy.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Platform/CourseTaxonomy/Index')
            ->has('topics', 0)
            ->has('audiences', 0));

    $this->post(route('platform.course-taxonomy.topics.store'), [
        'code' => 'business-email-compromise',
        'name' => 'Business Email Compromise',
        'description' => 'Penipuan melalui kanal email bisnis.',
    ])->assertRedirect();
    $this->post(route('platform.course-taxonomy.audiences.store'), [
        'code' => 'people-handling-payments',
        'name' => 'People Handling Payments',
        'description' => 'Karyawan yang memproses pembayaran.',
    ])->assertRedirect();

    $topic = AwarenessTopic::query()->where('code', 'business-email-compromise')->sole();
    $audience = AwarenessAudience::query()->where('code', 'people-handling-payments')->sole();
    $this->patch(route('platform.course-taxonomy.topics.update', $topic), [
        'code' => 'repurpose-not-allowed',
        'name' => 'BEC Awareness',
        'description' => null,
    ])->assertRedirect();
    $this->patch(route('platform.course-taxonomy.audiences.status', $audience), ['is_active' => false])->assertRedirect();

    expect($topic->fresh()->code)->toBe('business-email-compromise')
        ->and($topic->fresh()->name)->toBe('BEC Awareness')
        ->and($audience->fresh()->is_active)->toBeFalse();

    $this->post(route('platform.course-taxonomy.topics.store'), [
        'code' => 'business-email-compromise',
        'name' => 'Duplicate',
    ])->assertSessionHasErrors('code');
});

test('Course awareness HTTP surface maps a Draft and renders Published metadata read only', function () {
    $platform = User::factory()->superAdmin()->create();
    $course = app(CourseDraftService::class)->createCourse($platform, 'Course Metadata HTTP');
    $version = $course->currentDraftVersion;
    $taxonomy = app(AwarenessTaxonomyService::class);
    $topic = $taxonomy->createTopic($platform, ['code' => 'phishing-http', 'name' => 'Phishing']);
    $audience = $taxonomy->createAudience($platform, ['code' => 'general-workforce-http', 'name' => 'General Workforce']);

    $this->actingAs($platform)
        ->get(route('platform.courses.awareness.show', $course))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Platform/Courses/Awareness')
            ->where('editable', true)
            ->where('taxonomy.selected_topic_ids', [])
            ->where('taxonomy.selected_audience_ids', []));

    $this->put(route('platform.courses.awareness.update', $course), [
        'version_id' => $version->id,
        'topic_ids' => [$topic->id],
        'audience_ids' => [$audience->id],
    ])->assertRedirect();

    $module = $version->modules()->create(['title' => 'Modul HTTP', 'position' => 1]);
    $item = $module->learningItems()->create(['type' => 'article', 'title' => 'Artikel HTTP', 'position' => 1, 'is_required' => true]);
    $item->articleContent()->create(['content_html' => '<p>Konten awareness.</p>']);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
    attachCourseTestGovernance($version, $platform);
    app(CoursePublicationService::class)->publish($platform, $course->fresh(), $version->fresh());

    $this->get(route('platform.courses.awareness.show', $course->fresh()))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Platform/Courses/Awareness')
            ->where('editable', false)
            ->where('taxonomy.selected_topics.0.code', 'phishing-http')
            ->where('taxonomy.selected_audiences.0.code', 'general-workforce-http'));

    $this->put(route('platform.courses.awareness.update', $course->fresh()), [
        'version_id' => $version->id,
        'topic_ids' => [$topic->id],
        'audience_ids' => [$audience->id],
    ])->assertNotFound();
});

test('existing Published CourseVersion without taxonomy remains readable without backfill', function () {
    $platform = User::factory()->superAdmin()->create();
    $course = Course::query()->forceCreate(['code' => 'legacy-published-no-taxonomy', 'next_version_number' => 2, 'created_by' => $platform->id]);
    $version = CourseVersion::query()->forceCreate([
        'course_id' => $course->id,
        'version_number' => 1,
        'state' => 'published',
        'title' => 'Published Legacy Course',
        'learning_objectives' => [],
        'published_by' => $platform->id,
        'published_at' => now(),
        'created_by' => $platform->id,
    ]);
    $course->forceFill(['current_published_version_id' => $version->id])->save();

    $this->actingAs($platform)
        ->get(route('platform.courses.awareness.show', $course))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Platform/Courses/Awareness')
            ->where('editable', false)
            ->where('taxonomy.selected_topics', [])
            ->where('taxonomy.selected_audiences', []));

    expect(AwarenessTopic::query()->count())->toBe(0)
        ->and(AwarenessAudience::query()->count())->toBe(0);
});

test('Tenant Admin Learner and inactive Platform Admin cannot access taxonomy management or Course mapping routes', function (string $kind) {
    $platform = User::factory()->superAdmin()->create();
    $course = app(CourseDraftService::class)->createCourse($platform, 'Course Authorization HTTP');
    $actor = match ($kind) {
        'tenant' => User::factory()->create(['role' => UserRole::TenantAdmin]),
        'learner' => User::factory()->create(['role' => UserRole::User]),
        default => User::factory()->superAdmin()->create(['is_active' => false]),
    };

    $this->actingAs($actor)->get(route('platform.course-taxonomy.index'))->assertForbidden();
    $this->post(route('platform.course-taxonomy.topics.store'), ['code' => 'denied-http', 'name' => 'Denied'])->assertForbidden();
    $this->get(route('platform.courses.awareness.show', $course))->assertForbidden();
    $this->put(route('platform.courses.awareness.update', $course), [
        'version_id' => $course->current_draft_version_id,
        'topic_ids' => [],
        'audience_ids' => [],
    ])->assertForbidden();
})->with(['tenant', 'learner', 'inactive']);
