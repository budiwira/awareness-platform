<?php

use App\Enums\UserRole;
use App\Models\ArticleContent;
use App\Models\CourseModule;
use App\Models\CourseVersion;
use App\Models\LearningItem;
use App\Models\MediaAsset;
use App\Models\Tenant;
use App\Models\User;
use App\Models\VideoCaptionTrack;
use App\Models\VideoContent;
use App\Services\CourseDraftService;
use App\Services\CourseMediaOrphanCleanupService;
use App\Services\CourseRetirementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

function cleanupCourseFixture(): array
{
    $platform = User::factory()->superAdmin()->create();
    $course = app(CourseDraftService::class)->createCourse($platform, 'Cleanup Media');

    return [$platform, $course, $course->currentDraftVersion];
}

function cleanupAsset(CourseVersion $version, User $actor, string $kind, string $name, bool $old = true, bool $store = true): MediaAsset
{
    $extension = match ($kind) {
        'video' => 'mp4',
        'caption' => 'vtt',
        default => 'png',
    };
    $mime = match ($kind) {
        'video' => 'video/mp4',
        'caption' => 'text/vtt',
        default => 'image/png',
    };
    $bytes = "asset-{$kind}-{$name}";
    $key = "course-media/{$version->id}/{$name}.{$extension}";
    if ($store) {
        Storage::disk('private')->put($key, $bytes);
    }

    return MediaAsset::query()->forceCreate([
        'course_version_id' => $version->id,
        'kind' => $kind,
        'storage_disk' => 'private',
        'storage_key' => $key,
        'mime_type' => $mime,
        'byte_size' => strlen($bytes),
        'sha256' => hash('sha256', $bytes),
        'original_filename' => "{$name}.{$extension}",
        'created_by' => $actor->id,
        'created_at' => $old ? now()->subHours(25) : now(),
    ]);
}

function cleanupModule(CourseVersion $version): CourseModule
{
    return CourseModule::query()->forceCreate([
        'course_version_id' => $version->id,
        'title' => 'Modul Cleanup',
        'position' => 1,
    ]);
}

test('Course media cleanup is dry-run by default and reports candidate count and bytes without deletion', function () {
    Storage::fake('private');
    [$platform, $course, $version] = cleanupCourseFixture();
    $asset = cleanupAsset($version, $platform, 'video', 'dry-run');

    $this->artisan('course-media:cleanup-orphans')
        ->expectsOutputToContain('Mode: DRY RUN; grace: 24 jam.')
        ->expectsOutputToContain("Kandidat: 1 aset / {$asset->byte_size} byte.")
        ->assertSuccessful();

    expect($asset->fresh())->not->toBeNull();
    Storage::disk('private')->assertExists($asset->storage_key);
    expect($course->fresh()->current_draft_version_id)->toBe($version->id);
});

test('old unreferenced draft media is deleted while fresh media is protected and reruns are idempotent', function () {
    Storage::fake('private');
    [$platform, , $version] = cleanupCourseFixture();
    $old = cleanupAsset($version, $platform, 'image', 'old-orphan');
    $fresh = cleanupAsset($version, $platform, 'image', 'fresh-orphan', false);
    $service = app(CourseMediaOrphanCleanupService::class);

    $first = $service->cleanup(true, 24);
    $second = $service->cleanup(true, 24);

    expect($first['candidate_ids'])->toBe([$old->id])
        ->and($first['deleted_count'])->toBe(1)
        ->and($first['deleted_bytes'])->toBe($old->byte_size)
        ->and($second['candidate_count'])->toBe(0)
        ->and($fresh->fresh())->not->toBeNull();
    Storage::disk('private')->assertMissing($old->storage_key);
    Storage::disk('private')->assertExists($fresh->storage_key);
});

test('all draft reference types protect article video poster and caption media', function () {
    Storage::fake('private');
    [$platform, , $version] = cleanupCourseFixture();
    $articleAsset = cleanupAsset($version, $platform, 'image', 'article');
    $videoAsset = cleanupAsset($version, $platform, 'video', 'video');
    $posterAsset = cleanupAsset($version, $platform, 'poster', 'poster');
    $captionAsset = cleanupAsset($version, $platform, 'caption', 'caption');
    $module = cleanupModule($version);
    $articleItem = LearningItem::query()->forceCreate(['course_module_id' => $module->id, 'type' => 'article', 'title' => 'Artikel', 'position' => 1, 'is_required' => true]);
    ArticleContent::query()->forceCreate(['learning_item_id' => $articleItem->id, 'content_html' => '<img src="/course-media/'.$articleAsset->id.'" alt="Diagram">']);
    $videoItem = LearningItem::query()->forceCreate(['course_module_id' => $module->id, 'type' => 'video', 'title' => 'Video', 'position' => 2, 'is_required' => true]);
    VideoContent::query()->forceCreate(['learning_item_id' => $videoItem->id, 'source_type' => 'private', 'media_asset_id' => $videoAsset->id, 'external_video_id' => null, 'duration_seconds' => 60, 'poster_media_asset_id' => $posterAsset->id]);
    VideoCaptionTrack::query()->forceCreate(['video_learning_item_id' => $videoItem->id, 'language_code' => 'id', 'label' => 'Indonesia', 'source_type' => 'uploaded', 'media_asset_id' => $captionAsset->id, 'provider_track_id' => null, 'is_default' => true]);

    $report = app(CourseMediaOrphanCleanupService::class)->cleanup(true, 24);

    expect($report['candidate_count'])->toBe(0);
    foreach ([$articleAsset, $videoAsset, $posterAsset, $captionAsset] as $asset) {
        expect($asset->fresh())->not->toBeNull();
        Storage::disk('private')->assertExists($asset->storage_key);
    }
});

test('published assigned and retired Course media are preserved across tenant histories', function () {
    Storage::fake('private');
    [$platform, $publishedCourse, $publishedVersion] = cleanupCourseFixture();
    $publishedAsset = cleanupAsset($publishedVersion, $platform, 'video', 'published-history');
    DB::transaction(function () use ($publishedCourse, $publishedVersion, $platform): void {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
        $publishedCourse->forceFill(['current_draft_version_id' => null])->save();
        $publishedVersion->forceFill(['state' => 'published', 'published_by' => $platform->id, 'published_at' => now()])->save();
        $publishedCourse->forceFill(['current_published_version_id' => $publishedVersion->id])->save();
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
    });
    foreach (['alpha', 'bravo'] as $suffix) {
        $tenant = Tenant::factory()->create(['slug' => "cleanup-{$suffix}"]);
        $admin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::TenantAdmin]);
        $learner = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::User]);
        DB::table('course_assignments')->insert([
            'tenant_id' => $tenant->id,
            'learner_id' => $learner->id,
            'course_id' => $publishedCourse->id,
            'course_version_id' => $publishedVersion->id,
            'assigned_by' => $admin->id,
            'status' => 'assigned',
            'assigned_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    [, $retiredCourse, $retiredVersion] = cleanupCourseFixture();
    $retiredAsset = cleanupAsset($retiredVersion, $platform, 'caption', 'retired-history');
    app(CourseRetirementService::class)->retire($platform, $retiredCourse, 'Arsip historis lintas tenant.');

    $report = app(CourseMediaOrphanCleanupService::class)->cleanup(true, 24);

    expect($report['candidate_count'])->toBe(0)
        ->and($publishedAsset->fresh())->not->toBeNull()
        ->and($retiredAsset->fresh())->not->toBeNull()
        ->and(DB::table('course_assignments')->where('course_version_id', $publishedVersion->id)->count())->toBe(2);
    Storage::disk('private')->assertExists($publishedAsset->storage_key);
    Storage::disk('private')->assertExists($retiredAsset->storage_key);
});

test('storage failure retains the database row and reports a retryable failure', function () {
    Storage::fake('private');
    [$platform, , $version] = cleanupCourseFixture();
    $asset = cleanupAsset($version, $platform, 'video', 'missing-storage', true, false);

    $report = app(CourseMediaOrphanCleanupService::class)->cleanup(true, 24);

    expect($report['failed_count'])->toBe(1)
        ->and($report['failed'])->toBe([['id' => $asset->id, 'reason' => 'storage_object_missing']])
        ->and($asset->fresh())->not->toBeNull();
});

test('locked final recheck preserves an asset referenced after candidate discovery', function () {
    Storage::fake('private');
    [$platform, , $version] = cleanupCourseFixture();
    $asset = cleanupAsset($version, $platform, 'image', 'race');
    $service = app(CourseMediaOrphanCleanupService::class);
    $candidateIds = $service->candidates(24)->pluck('id')->map(fn ($id): int => (int) $id)->all();
    $module = cleanupModule($version);
    $item = LearningItem::query()->forceCreate(['course_module_id' => $module->id, 'type' => 'article', 'title' => 'Race', 'position' => 1, 'is_required' => true]);
    ArticleContent::query()->forceCreate(['learning_item_id' => $item->id, 'content_html' => '<img src="/course-media/'.$asset->id.'" alt="Race">']);

    $results = $service->cleanupCandidateIds($candidateIds, 24);

    expect($candidateIds)->toBe([$asset->id])
        ->and($results[$asset->id])->toBe(['deleted' => false, 'bytes' => 0, 'reason' => 'no_longer_candidate'])
        ->and($asset->fresh())->not->toBeNull();
    Storage::disk('private')->assertExists($asset->storage_key);
});

test('cleanup command rejects ambiguous modes and invalid grace periods', function () {
    $this->artisan('course-media:cleanup-orphans', ['--dry-run' => true, '--delete' => true])->assertExitCode(2);
    $this->artisan('course-media:cleanup-orphans', ['--grace-hours' => 0])->assertExitCode(2);
});
