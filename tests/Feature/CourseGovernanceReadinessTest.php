<?php

use App\Models\ArticleContent;
use App\Models\CourseModule;
use App\Models\LearningItem;
use App\Models\User;
use App\Services\CourseDraftService;
use App\Services\CourseReadinessService;

function governanceReadyDraft(User $platform): array
{
    $course = app(CourseDraftService::class)->createCourse($platform, 'Governance Readiness');
    $version = $course->currentDraftVersion;
    attachCourseTestAwareness($version, false);
    $module = CourseModule::query()->forceCreate(['course_version_id' => $version->id, 'title' => 'Core', 'position' => 1]);
    $item = LearningItem::query()->forceCreate([
        'course_module_id' => $module->id, 'type' => 'article', 'title' => 'Required',
        'position' => 1, 'is_required' => true, 'estimated_duration_seconds' => 60,
    ]);
    ArticleContent::query()->forceCreate(['learning_item_id' => $item->id, 'content_html' => '<p>Ready.</p>']);

    return compact('course', 'version');
}

test('readiness reports actionable governance requirements and accepts a complete contract', function () {
    $platform = User::factory()->superAdmin()->create();
    $fixture = governanceReadyDraft($platform);
    $service = app(CourseReadinessService::class);

    $missing = $service->assess($platform, $fixture['version']);
    expect(array_column($missing['blocking_errors'], 'code'))->toContain(
        'governance.owner_required', 'governance.reference_required',
        'governance.last_reviewed_required', 'governance.review_due_required',
    );

    attachCourseTestGovernance($fixture['version'], $platform);
    expect($service->assess($platform, $fixture['version']->fresh())['ready'])->toBeTrue();
});

test('readiness blocks inactive owner and expired review due date without weakening B1', function () {
    $platform = User::factory()->superAdmin()->create();
    $owner = User::factory()->superAdmin()->create();
    $fixture = governanceReadyDraft($platform);
    attachCourseTestGovernance($fixture['version'], $owner);

    $owner->update(['is_active' => false]);
    $result = app(CourseReadinessService::class)->assess($platform, $fixture['version']->fresh());
    expect(array_column($result['blocking_errors'], 'code'))->toContain('governance.owner_ineligible');

    $owner->update(['is_active' => true]);
    $fixture['version']->forceFill([
        'last_reviewed_on' => today()->subYears(2),
        'review_due_on' => today()->subDay(),
    ])->save();
    $result = app(CourseReadinessService::class)->assess($platform->fresh(), $fixture['version']->fresh());
    expect(array_column($result['blocking_errors'], 'code'))->toContain('governance.review_due_expired')
        ->not->toContain('awareness.topic_required', 'awareness.audience_required');
});
