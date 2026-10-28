<?php

use App\Enums\UserRole;
use App\Exceptions\CoursePublicationBlocked;
use App\Models\ArticleContent;
use App\Models\CourseModule;
use App\Models\LearningItem;
use App\Models\User;
use App\Services\CourseDraftService;
use App\Services\CoursePublicationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function publicationReadyCourse(User $actor, string $code, bool $withWarning = false): array
{
    $course = app(CourseDraftService::class)->createCourse($actor, 'Course Siap Terbit '.$code);
    $version = $course->currentDraftVersion;
    attachCourseTestAwareness($version);
    $module = CourseModule::forceCreate([
        'course_version_id' => $version->id,
        'title' => 'Modul Utama',
        'position' => 1,
    ]);

    DB::transaction(function () use ($module, $withWarning): void {
        $required = LearningItem::forceCreate([
            'course_module_id' => $module->id,
            'type' => 'article',
            'title' => 'Artikel Wajib',
            'position' => 1,
            'is_required' => true,
            'estimated_duration_seconds' => 60,
        ]);
        ArticleContent::forceCreate([
            'learning_item_id' => $required->id,
            'content_html' => '<p>Konten siap diterbitkan.</p>',
        ]);

        if ($withWarning) {
            $optional = LearningItem::forceCreate([
                'course_module_id' => $module->id,
                'type' => 'article',
                'title' => 'Artikel Opsional',
                'position' => 2,
                'is_required' => false,
                'estimated_duration_seconds' => null,
            ]);
            ArticleContent::forceCreate([
                'learning_item_id' => $optional->id,
                'content_html' => '<p>Konten opsional.</p>',
            ]);
        }

        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
    });

    return [$course, $version, $module];
}

test('ready current draft publishes atomically and becomes immutable', function () {
    $platform = User::factory()->superAdmin()->create();
    [$course, $version, $module] = publicationReadyCourse($platform, 'publish-ready');
    $service = app(CoursePublicationService::class);

    $published = $service->publish($platform, $course, $version);

    expect($published->state)->toBe('published')
        ->and($published->published_by)->toBe($platform->id)
        ->and($published->published_at)->not->toBeNull()
        ->and($course->fresh()->current_draft_version_id)->toBeNull()
        ->and($course->fresh()->current_published_version_id)->toBe($version->id);

    $this->assertDatabaseHas('audit_logs', [
        'actor_user_id' => $platform->id,
        'action' => 'course.published',
        'subject_id' => (string) $version->id,
    ]);

    expect(fn () => $module->fresh()->update(['title' => 'Mutasi terlarang']))
        ->toThrow(QueryException::class);
});

test('serialized stale publication requests converge without duplicate version or audit', function () {
    $platform = User::factory()->superAdmin()->create();
    [$course, $version] = publicationReadyCourse($platform, 'publish-warning', true);
    $service = app(CoursePublicationService::class);
    $secondRequestCourse = $course->fresh();
    $secondRequestVersion = $version->fresh();

    $first = $service->publish($platform, $course, $version);
    $second = $service->publish($platform, $secondRequestCourse, $secondRequestVersion);

    expect($first->id)->toBe($second->id)
        ->and($second->state)->toBe('published')
        ->and(DB::table('audit_logs')->where('action', 'course.published')->where('subject_id', (string) $version->id)->count())->toBe(1)
        ->and($course->fresh()->versions()->count())->toBe(1);
});

test('not-ready draft is rejected with zero lifecycle mutation', function () {
    $platform = User::factory()->superAdmin()->create();
    $course = app(CourseDraftService::class)->createCourse($platform, 'Belum Siap');
    $version = $course->currentDraftVersion;

    try {
        app(CoursePublicationService::class)->publish($platform, $course, $version);
        $this->fail('Publication should have been blocked.');
    } catch (CoursePublicationBlocked $exception) {
        expect(array_column($exception->readiness['blocking_errors'], 'code'))
            ->toContain('curriculum.module_required');
    }

    expect($version->fresh()->state)->toBe('draft')
        ->and($version->fresh()->published_by)->toBeNull()
        ->and($version->fresh()->published_at)->toBeNull()
        ->and($course->fresh()->current_draft_version_id)->toBe($version->id)
        ->and($course->fresh()->current_published_version_id)->toBeNull()
        ->and(DB::table('audit_logs')->where('action', 'course.published')->count())->toBe(0);
});

test('publication rejects another Course version and unauthorized actors', function () {
    $platform = User::factory()->superAdmin()->create();
    $tenantAdmin = User::factory()->create(['role' => UserRole::TenantAdmin]);
    $inactivePlatform = User::factory()->superAdmin()->create(['is_active' => false]);
    [$course, $version] = publicationReadyCourse($platform, 'publish-owner');
    [, $foreignVersion] = publicationReadyCourse($platform, 'publish-foreign');
    $service = app(CoursePublicationService::class);

    expect(fn () => $service->publish($platform, $course, $foreignVersion))
        ->toThrow(RuntimeException::class, 'does not belong')
        ->and(fn () => $service->publish($tenantAdmin, $course, $version))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $service->publish($inactivePlatform, $course, $version))
        ->toThrow(AuthorizationException::class);
});
