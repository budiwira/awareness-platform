<?php

use App\Enums\UserRole;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\User;
use App\Services\CourseDraftService;
use Inertia\Testing\AssertableInertia as Assert;

test('Platform Admin authors governance and receives a read only Published snapshot', function () {
    $platform = User::factory()->superAdmin()->create(['name' => 'Author Admin']);
    $owner = User::factory()->superAdmin()->create(['name' => 'Content Owner']);
    $course = app(CourseDraftService::class)->createCourse($platform, 'Governance HTTP');
    $version = $course->currentDraftVersion;

    $this->actingAs($platform)
        ->get(route('platform.courses.governance.show', $course))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Platform/Courses/Governance')
            ->where('editable', true)
            ->where('governance.references', [])
            ->where('eligible_owners.1.name', 'Content Owner'));

    $this->put(route('platform.courses.governance.update', $course), [
        'version_id' => $version->id,
        'content_owner_id' => $owner->id,
        'last_reviewed_on' => today()->subDay()->toDateString(),
        'review_due_on' => today()->addYear()->toDateString(),
        'references' => [
            ['label' => 'Internal Policy', 'url' => null],
            ['label' => 'NIST', 'url' => 'https://www.nist.gov/'],
        ],
    ])->assertRedirect();

    $this->get(route('platform.courses.governance.show', $course->fresh()))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('governance.content_owner.name', 'Content Owner')
            ->where('governance.references.0.label', 'Internal Policy')
            ->where('governance.references.1.url', 'https://www.nist.gov/'));
});

test('historical Published version without governance renders a neutral state', function () {
    $platform = User::factory()->superAdmin()->create();
    $course = Course::query()->forceCreate(['code' => 'historical-governance-http', 'created_by' => $platform->id]);
    $version = CourseVersion::query()->forceCreate([
        'course_id' => $course->id, 'version_number' => 1, 'state' => 'published',
        'title' => 'Historical Course', 'learning_objectives' => [], 'created_by' => $platform->id,
        'published_by' => $platform->id, 'published_at' => now(),
    ]);
    $course->forceFill(['current_published_version_id' => $version->id])->save();

    $this->actingAs($platform)->get(route('platform.courses.governance.show', $course))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Platform/Courses/Governance')
            ->where('editable', false)
            ->where('governance.has_metadata', false)
            ->where('governance.review_status', 'not_recorded'));
});

test('governance HTTP denies Tenant Admin Learner and inactive Platform Admin', function (string $kind) {
    $platform = User::factory()->superAdmin()->create();
    $course = app(CourseDraftService::class)->createCourse($platform, 'Governance HTTP Denial');
    $actor = match ($kind) {
        'tenant' => User::factory()->create(['role' => UserRole::TenantAdmin]),
        'learner' => User::factory()->create(['role' => UserRole::User]),
        default => User::factory()->superAdmin()->create(['is_active' => false]),
    };
    $payload = ['version_id' => $course->current_draft_version_id, 'references' => []];

    $this->actingAs($actor)->get(route('platform.courses.governance.show', $course))->assertForbidden();
    $this->put(route('platform.courses.governance.update', $course), $payload)->assertForbidden();
})->with(['tenant', 'learner', 'inactive']);

test('governance HTTP rejects foreign Course version and unsafe URL', function () {
    $platform = User::factory()->superAdmin()->create();
    $course = app(CourseDraftService::class)->createCourse($platform, 'Governance HTTP Validation');
    $foreign = app(CourseDraftService::class)->createCourse($platform, 'Foreign Version');
    $this->actingAs($platform);

    $this->put(route('platform.courses.governance.update', $course), [
        'version_id' => $foreign->current_draft_version_id,
        'references' => [],
    ])->assertSessionHasErrors('version_id');
    $this->put(route('platform.courses.governance.update', $course), [
        'version_id' => $course->current_draft_version_id,
        'references' => [['label' => 'Unsafe', 'url' => 'file:///etc/passwd']],
    ])->assertSessionHasErrors('references.0.url');
});
