<?php

use App\Enums\UserRole;
use App\Models\CourseVersionReference;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CourseDraftService;
use App\Services\CourseGovernanceService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

test('active Platform Admin saves ordered governance with safe audit metadata', function () {
    $platform = User::factory()->superAdmin()->create();
    $owner = User::factory()->superAdmin()->create(['name' => 'Security Content Owner']);
    $course = app(CourseDraftService::class)->createCourse($platform, 'Governance Service');

    $version = app(CourseGovernanceService::class)->update($platform, $course, $course->current_draft_version_id, [
        'content_owner_id' => $owner->id,
        'last_reviewed_on' => today()->subDay()->toDateString(),
        'review_due_on' => today()->addYear()->toDateString(),
        'references' => [
            ['label' => 'Internal Information Security Policy'],
            ['label' => 'NIST SP 800-50 Rev.1', 'url' => 'https://csrc.nist.gov/publications/detail/sp/800-50/rev-1/final'],
        ],
    ]);

    expect($version->contentOwner->is($owner))->toBeTrue()
        ->and($version->governanceReferences->pluck('position')->all())->toBe([1, 2])
        ->and($version->governanceReferences->pluck('label')->all())->toBe(['Internal Information Security Policy', 'NIST SP 800-50 Rev.1']);
    $this->assertDatabaseHas('audit_logs', ['action' => 'course_version.governance_updated', 'subject_id' => (string) $version->id]);
});

test('governance rejects unsafe input ineligible owner and wrong roles', function () {
    $platform = User::factory()->superAdmin()->create();
    $tenant = Tenant::factory()->create();
    $tenantAdmin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::TenantAdmin]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::User]);
    $inactive = User::factory()->superAdmin()->create(['is_active' => false]);
    $course = app(CourseDraftService::class)->createCourse($platform, 'Governance Denials');
    $service = app(CourseGovernanceService::class);
    $payload = ['content_owner_id' => $platform->id, 'references' => [['label' => 'Policy']]];

    expect(fn () => $service->update($platform, $course, $course->current_draft_version_id, [
        'content_owner_id' => $tenantAdmin->id, 'references' => [['label' => 'Policy']],
    ]))->toThrow(ValidationException::class)
        ->and(fn () => $service->update($platform, $course, $course->current_draft_version_id, [
            'content_owner_id' => $platform->id, 'last_reviewed_on' => today()->addDay()->toDateString(), 'references' => [],
        ]))->toThrow(ValidationException::class)
        ->and(fn () => $service->update($platform, $course, $course->current_draft_version_id, [
            'content_owner_id' => $platform->id, 'last_reviewed_on' => today()->toDateString(),
            'review_due_on' => today()->toDateString(), 'references' => [],
        ]))->toThrow(ValidationException::class)
        ->and(fn () => $service->update($platform, $course, $course->current_draft_version_id, [
            'content_owner_id' => $platform->id, 'references' => [['label' => 'Unsafe', 'url' => 'data:text/html,test']],
        ]))->toThrow(ValidationException::class)
        ->and(fn () => $service->update($tenantAdmin, $course, $course->current_draft_version_id, $payload))->toThrow(AuthorizationException::class)
        ->and(fn () => $service->update($learner, $course, $course->current_draft_version_id, $payload))->toThrow(AuthorizationException::class)
        ->and(fn () => $service->update($inactive, $course, $course->current_draft_version_id, $payload))->toThrow(AuthorizationException::class);
});

test('overdue Published governance is derived as a warning without lifecycle mutation', function () {
    $platform = User::factory()->superAdmin()->create();
    $course = app(CourseDraftService::class)->createCourse($platform, 'Overdue Governance');
    $version = $course->currentDraftVersion;
    $version->forceFill([
        'content_owner_id' => $platform->id,
        'last_reviewed_on' => today()->subYears(2),
        'review_due_on' => today()->subDay(),
    ])->save();
    CourseVersionReference::query()->create(['course_version_id' => $version->id, 'label' => 'Historical policy', 'position' => 1]);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
    $version->forceFill(['state' => 'published', 'published_by' => $platform->id, 'published_at' => now()->subYear()])->save();
    $course->forceFill(['current_draft_version_id' => null, 'current_published_version_id' => $version->id])->save();

    expect(app(CourseGovernanceService::class)->reviewStatus($version->fresh()))->toBe('overdue')
        ->and($version->fresh()->state)->toBe('published')
        ->and($course->fresh()->current_published_version_id)->toBe($version->id);
});

test('draft clone copies owner and references but clears review dates', function () {
    $platform = User::factory()->superAdmin()->create();
    $course = app(CourseDraftService::class)->createCourse($platform, 'Governance Clone');
    $source = $course->currentDraftVersion;
    attachCourseTestGovernance($source, $platform);
    $source->forceFill(['state' => 'published', 'published_by' => $platform->id, 'published_at' => now()])->save();
    $course->forceFill(['current_draft_version_id' => null, 'current_published_version_id' => $source->id])->save();

    $draft = app(CourseDraftService::class)->getOrCreateDraft($platform, $course->fresh());

    expect($draft->content_owner_id)->toBe($platform->id)
        ->and($draft->last_reviewed_on)->toBeNull()
        ->and($draft->review_due_on)->toBeNull()
        ->and($draft->governanceReferences()->pluck('label')->all())->toBe(['Internal Information Security Policy'])
        ->and(CourseVersionReference::query()->where('course_version_id', $source->id)->count())->toBe(1);
});
