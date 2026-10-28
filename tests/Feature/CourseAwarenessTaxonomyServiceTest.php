<?php

use App\Enums\UserRole;
use App\Models\ArticleContent;
use App\Models\AuditLog;
use App\Models\CourseModule;
use App\Models\LearningItem;
use App\Models\User;
use App\Services\AwarenessTaxonomyService;
use App\Services\CourseDraftService;
use App\Services\CoursePublicationService;
use App\Services\CourseReadinessService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

function awarenessReadyDraft(User $platform): array
{
    $course = app(CourseDraftService::class)->createCourse($platform, 'Course Awareness');
    $version = $course->currentDraftVersion;
    $module = CourseModule::query()->forceCreate(['course_version_id' => $version->id, 'title' => 'Modul', 'position' => 1]);
    $item = LearningItem::query()->forceCreate(['course_module_id' => $module->id, 'type' => 'article', 'title' => 'Artikel', 'position' => 1, 'is_required' => true]);
    ArticleContent::query()->forceCreate(['learning_item_id' => $item->id, 'content_html' => '<p>Konten awareness.</p>']);

    return compact('course', 'version');
}

test('Platform Admin manages catalogs with stable code and meaningful audit events', function () {
    $platform = User::factory()->superAdmin()->create();
    $service = app(AwarenessTaxonomyService::class);
    $topic = $service->createTopic($platform, ['code' => 'phishing', 'name' => 'Phishing', 'description' => 'Ancaman phishing.']);
    $audience = $service->createAudience($platform, ['code' => 'general-workforce', 'name' => 'General Workforce']);

    $service->updateTopic($platform, $topic, ['name' => 'Phishing Awareness', 'description' => null]);
    $service->setTopicActive($platform, $topic->fresh(), false);
    $service->setTopicActive($platform, $topic->fresh(), true);
    $service->updateAudience($platform, $audience, ['name' => 'Seluruh Karyawan', 'description' => 'Relevan bagi semua learner.']);
    $service->setAudienceActive($platform, $audience->fresh(), false);
    $service->setAudienceActive($platform, $audience->fresh(), true);

    expect($topic->fresh()->code)->toBe('phishing')
        ->and(AuditLog::query()->whereIn('action', [
            'awareness_topic.created', 'awareness_topic.updated', 'awareness_topic.deactivated', 'awareness_topic.reactivated',
            'awareness_audience.created', 'awareness_audience.updated', 'awareness_audience.deactivated', 'awareness_audience.reactivated',
        ])->count())->toBe(8);
});

test('catalog and mapping mutation deny Tenant Admin Learner and inactive Platform Admin', function (string $actorType) {
    $platform = User::factory()->superAdmin()->create();
    $actor = match ($actorType) {
        'tenant' => User::factory()->create(['role' => UserRole::TenantAdmin]),
        'learner' => User::factory()->create(['role' => UserRole::User]),
        default => User::factory()->superAdmin()->create(['is_active' => false]),
    };
    ['course' => $course, 'version' => $version] = awarenessReadyDraft($platform);
    $service = app(AwarenessTaxonomyService::class);

    expect(fn () => $service->createTopic($actor, ['code' => 'denied', 'name' => 'Denied']))->toThrow(HttpException::class)
        ->and(fn () => $service->syncVersion($actor, $course, $version->id, [], []))->toThrow(HttpException::class);
})->with(['tenant', 'learner', 'inactive']);

test('Draft mappings accept only active catalog choices and audit exact before and after state', function () {
    $platform = User::factory()->superAdmin()->create();
    ['course' => $course, 'version' => $version] = awarenessReadyDraft($platform);
    $service = app(AwarenessTaxonomyService::class);
    $topic = $service->createTopic($platform, ['code' => 'incident-reporting', 'name' => 'Incident Reporting']);
    $inactiveTopic = $service->createTopic($platform, ['code' => 'privacy', 'name' => 'Privacy']);
    $service->setTopicActive($platform, $inactiveTopic, false);
    $audience = $service->createAudience($platform, ['code' => 'management', 'name' => 'Management']);

    $updated = $service->syncVersion($platform, $course, $version->id, [$topic->id], [$audience->id]);

    expect($updated->awarenessTopics->pluck('id')->all())->toBe([$topic->id])
        ->and($updated->awarenessAudiences->pluck('id')->all())->toBe([$audience->id])
        ->and(AuditLog::query()->where('action', 'course.awareness_taxonomy_updated')->count())->toBe(1)
        ->and(fn () => $service->syncVersion($platform, $course, $version->id, [$inactiveTopic->id], [$audience->id]))->toThrow(ValidationException::class);
});

test('readiness blocks missing and inactive awareness metadata then permits valid metadata', function () {
    $platform = User::factory()->superAdmin()->create();
    ['course' => $course, 'version' => $version] = awarenessReadyDraft($platform);
    $taxonomy = app(AwarenessTaxonomyService::class);
    $readiness = app(CourseReadinessService::class);
    attachCourseTestGovernance($version, $platform);

    expect(array_column($readiness->assess($platform, $version)['blocking_errors'], 'code'))
        ->toContain('awareness.topic_required', 'awareness.audience_required');

    $topic = $taxonomy->createTopic($platform, ['code' => 'data-handling', 'name' => 'Data Handling']);
    $audience = $taxonomy->createAudience($platform, ['code' => 'technical-workforce', 'name' => 'Technical Workforce']);
    $taxonomy->syncVersion($platform, $course, $version->id, [$topic->id], [$audience->id]);
    expect($readiness->assess($platform, $version->fresh())['ready'])->toBeTrue();

    $taxonomy->setTopicActive($platform, $topic, false);
    expect(array_column($readiness->assess($platform, $version->fresh())['blocking_errors'], 'code'))->toContain('awareness.topic_inactive');
});

test('published mappings clone exactly and the new Draft can diverge independently', function () {
    $platform = User::factory()->superAdmin()->create();
    ['course' => $course, 'version' => $version] = awarenessReadyDraft($platform);
    $taxonomy = app(AwarenessTaxonomyService::class);
    $topic = $taxonomy->createTopic($platform, ['code' => 'social-engineering', 'name' => 'Social Engineering']);
    $replacement = $taxonomy->createTopic($platform, ['code' => 'password-authentication', 'name' => 'Password & Authentication']);
    $audience = $taxonomy->createAudience($platform, ['code' => 'general-workforce', 'name' => 'General Workforce']);
    $taxonomy->syncVersion($platform, $course, $version->id, [$topic->id], [$audience->id]);

    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
    attachCourseTestGovernance($version, $platform);
    $published = app(CoursePublicationService::class)->publish($platform, $course, $version);
    $draft = app(CourseDraftService::class)->getOrCreateDraft($platform, $course->fresh());
    expect($draft->awarenessTopics()->pluck('awareness_topics.id')->all())->toBe([$topic->id])
        ->and($draft->awarenessAudiences()->pluck('awareness_audiences.id')->all())->toBe([$audience->id]);

    $taxonomy->syncVersion($platform, $course->fresh(), $draft->id, [$replacement->id], [$audience->id]);
    expect($published->awarenessTopics()->pluck('awareness_topics.id')->all())->toBe([$topic->id])
        ->and($draft->awarenessTopics()->pluck('awareness_topics.id')->all())->toBe([$replacement->id]);
});
