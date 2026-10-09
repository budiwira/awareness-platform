<?php

use App\Enums\UserRole;
use App\Models\Course;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\CourseAuthoringReadModel;
use App\Services\CourseAuthoringService;
use App\Services\CourseDraftService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

function mediaCourse(User $actor, string $code): array
{
    $course = app(CourseDraftService::class)->createCourse(
        $actor,
        'Course Media '.$code,
        'Course untuk pengujian media.',
        ['Menggunakan media dengan aman'],
        30,
    );
    $module = app(CourseAuthoringService::class)->createModule($actor, $course->fresh(), [
        'title' => 'Modul Media',
        'description' => 'Deskripsi modul media.',
    ]);
    $video = app(CourseAuthoringService::class)->createLearningItem($actor, $course->fresh(), $module->id, [
        'type' => 'video',
        'title' => 'Video Media',
        'is_required' => true,
        'estimated_duration_seconds' => 60,
        'source_type' => 'youtube',
        'external_video_id' => 'AbCdEf123',
        'duration_seconds' => 60,
    ]);

    return [$course->fresh(), $course->fresh()->currentDraftVersion, $module, $video];
}

function uploadMedia(User $actor, Course $course, int $versionId, string $kind, UploadedFile $file)
{
    return test()->actingAs($actor)->postJson(route('platform.courses.media.store', [$course, $versionId]), [
        'kind' => $kind,
        'file' => $file,
    ]);
}

function webVtt(string $name = 'caption.vtt'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, "WEBVTT\n\n00:00.000 --> 00:02.000\nHalo aman.\n");
}

function pngFile(string $name = 'image.png'): UploadedFile
{
    return UploadedFile::fake()->createWithContent(
        $name,
        base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true),
    );
}

function gifFile(string $name = 'image.gif'): UploadedFile
{
    return UploadedFile::fake()->createWithContent(
        $name,
        base64_decode('R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw==', true),
    );
}

function mp4File(string $name = 'video.mp4'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, "\x00\x00\x00\x18ftypisom\x00\x00\x02\x00isomiso2");
}

function publishMediaCourse(Course $course, User $platform): void
{
    $version = $course->fresh()->currentDraftVersion;
    $version->forceFill([
        'state' => 'published',
        'published_by' => $platform->id,
        'published_at' => now(),
    ])->save();
    $course->forceFill([
        'current_draft_version_id' => null,
        'current_published_version_id' => $version->id,
    ])->save();
}

test('Platform Admin uploads private Course media with opaque storage and safe projection', function (string $kind, UploadedFile $file, string $expectedMime) {
    Storage::fake('private');
    $platform = User::factory()->superAdmin()->create();
    [$course, $version] = mediaCourse($platform, 'media-upload-'.$kind);

    $response = uploadMedia($platform, $course, $version->id, $kind, $file);

    $response->assertCreated()
        ->assertJsonStructure(['id', 'kind', 'original_filename', 'mime_type', 'byte_size', 'url'])
        ->assertJsonMissingPath('storage_disk')
        ->assertJsonMissingPath('storage_key')
        ->assertJsonMissingPath('sha256')
        ->assertJsonPath('kind', $kind)
        ->assertJsonPath('mime_type', $expectedMime);

    $asset = MediaAsset::query()->findOrFail($response->json('id'));
    expect($asset->storage_disk)->toBe('private')
        ->and($asset->storage_key)->toMatch('#^course-media/'.$version->id.'/[0-9a-f-]{36}\.[a-z0-9]+$#')
        ->and($asset->storage_key)->not->toContain($file->getClientOriginalName())
        ->and($asset->sha256)->toMatch('/^[0-9a-f]{64}$/');
    Storage::disk('private')->assertExists($asset->storage_key);
    Storage::disk('public')->assertMissing($asset->storage_key);
    $this->assertDatabaseHas('audit_logs', [
        'actor_user_id' => $platform->id,
        'action' => 'course.media_uploaded',
        'subject_id' => (string) $asset->id,
    ]);
})->with([
    'image' => fn () => ['image', pngFile('diagram.png'), 'image/png'],
    'poster' => fn () => ['poster', pngFile('poster.png'), 'image/png'],
    'video' => fn () => ['video', mp4File(), 'video/mp4'],
    'caption' => fn () => ['caption', webVtt(), 'text/vtt'],
]);

test('Course media upload rejects wrong role inactive or deleted Platform Admin', function (string $actorType) {
    Storage::fake('private');
    $platform = User::factory()->superAdmin()->create();
    [$course, $version] = mediaCourse($platform, 'media-role-'.$actorType);
    $actor = match ($actorType) {
        'tenant' => User::factory()->tenantAdmin()->create(),
        'learner' => User::factory()->create(['role' => UserRole::User]),
        'inactive' => User::factory()->superAdmin()->create(['is_active' => false]),
        'deleted' => tap(User::factory()->superAdmin()->create(), fn (User $user) => $user->delete()),
    };

    $response = uploadMedia($actor, $course, $version->id, 'image', pngFile());

    expect($response->getStatusCode())->toBeIn([403, 404]);
    expect(MediaAsset::query()->where('course_version_id', $version->id)->exists())->toBeFalse();
})->with(['tenant', 'learner', 'inactive', 'deleted']);

test('Course media upload enforces current draft ancestry and published immutability', function () {
    Storage::fake('private');
    $platform = User::factory()->superAdmin()->create();
    [$course, $version] = mediaCourse($platform, 'media-ancestry');
    [$foreign, $foreignVersion] = mediaCourse($platform, 'media-ancestry-foreign');

    uploadMedia($platform, $course, $foreignVersion->id, 'image', pngFile('foreign.png'))
        ->assertNotFound();

    publishMediaCourse($course, $platform);

    uploadMedia($platform, $course->fresh(), $version->id, 'image', pngFile('published.png'))
        ->assertNotFound();
    expect(MediaAsset::query()->whereIn('course_version_id', [$version->id, $foreignVersion->id])->exists())->toBeFalse();
    expect($foreign->fresh()->current_draft_version_id)->toBe($foreignVersion->id);
});

test('uploaded Article image metadata persists through save and authoring reload projection', function () {
    Storage::fake('private');
    $platform = User::factory()->superAdmin()->create();
    [$course, $version, $module] = mediaCourse($platform, 'article-image-persistence');
    $upload = uploadMedia($platform, $course, $version->id, 'image', pngFile('diagram.png'))
        ->assertCreated();
    $assetId = $upload->json('id');
    $html = '<h2>Verifikasi identitas</h2><figure class="align-right"><img src="/course-media/'.$assetId.'" alt="Diagram verifikasi identitas" class="media-size-medium"><figcaption>Alur verifikasi aman</figcaption></figure>';

    $article = app(CourseAuthoringService::class)->createLearningItem($platform, $course->fresh(), $module->id, [
        'type' => 'article',
        'title' => 'Article bergambar',
        'is_required' => true,
        'estimated_duration_seconds' => 180,
        'content_html' => $html,
    ]);

    $persisted = $article->articleContent()->sole()->content_html;
    $reloaded = app(CourseAuthoringReadModel::class)->curriculum($platform, $course->fresh(), $version);
    $projected = collect($reloaded['modules'][0]['items'])->firstWhere('id', $article->id)['article']['content_html'];

    expect($persisted)->toBe($projected)
        ->and($projected)->toContain('<h2>Verifikasi identitas</h2>')
        ->and($projected)->toContain('<figure class="align-right"><img src="/course-media/'.$assetId.'" alt="Diagram verifikasi identitas" class="media-size-medium"><figcaption>Alur verifikasi aman</figcaption></figure>')
        ->and($upload->json('url'))->toEndWith('/course-media/'.$assetId)
        ->and($projected)->not->toContain('storage_key', 'style=', 'data:');
});

test('Course media upload rejects unsupported mismatched oversized empty and client-controlled fields', function (string $case) {
    Storage::fake('private');
    $platform = User::factory()->superAdmin()->create();
    [$course, $version] = mediaCourse($platform, 'media-invalid-'.$case);

    $payload = match ($case) {
        'wrong_kind' => ['kind' => 'document', 'file' => pngFile()],
        'mime_mismatch' => ['kind' => 'image', 'file' => UploadedFile::fake()->createWithContent('image.png', 'not an image')],
        'unsupported' => ['kind' => 'image', 'file' => gifFile()],
        'oversized' => ['kind' => 'image', 'file' => UploadedFile::fake()->create('large.png', 10241, 'image/png')],
        'empty' => ['kind' => 'caption', 'file' => UploadedFile::fake()->createWithContent('empty.vtt', '')],
        'controlled' => [
            'kind' => 'image', 'file' => pngFile(),
            'storage_disk' => 'public', 'storage_key' => '../../evil', 'sha256' => str_repeat('0', 64),
        ],
    };

    $response = $this->actingAs($platform)->postJson(
        route('platform.courses.media.store', [$course, $version->id]),
        $payload,
    );

    $response->assertUnprocessable();
    expect(MediaAsset::query()->where('course_version_id', $version->id)->exists())->toBeFalse()
        ->and(Storage::disk('private')->allFiles())->toBe([]);
})->with(['wrong_kind', 'mime_mismatch', 'unsupported', 'oversized', 'empty', 'controlled']);

test('authorized Course media serving streams safe MIME and denies non-platform actors and malformed IDs', function () {
    Storage::fake('private');
    $platform = User::factory()->superAdmin()->create();
    [$course, $version] = mediaCourse($platform, 'media-serving');
    $upload = uploadMedia($platform, $course, $version->id, 'image', pngFile('safe.png'));
    $asset = MediaAsset::query()->findOrFail($upload->json('id'));

    $response = $this->actingAs($platform)->get(route('course-media.show', $asset));
    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toContain('image/png')
        ->and($response->headers->get('Cache-Control'))->toContain('private', 'no-store')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff');

    foreach ([User::factory()->tenantAdmin()->create(), User::factory()->create()] as $actor) {
        expect($this->actingAs($actor)->get('/course-media/'.$asset->id)->getStatusCode())->toBeIn([403, 404]);
    }
    $this->actingAs($platform)->get('/course-media/not-a-number')->assertNotFound();
    $this->actingAs($platform)->get('/course-media/'.$asset->id.'?storage_key=../../evil')->assertOk();
});

test('caption authoring creates lists updates deletes and projects only safe fields', function () {
    Storage::fake('private');
    $platform = User::factory()->superAdmin()->create();
    [$course, $version, $module, $video] = mediaCourse($platform, 'caption-crud');
    $videoAsset = uploadMedia($platform, $course, $version->id, 'video', mp4File())->json('id');
    $posterAsset = uploadMedia($platform, $course, $version->id, 'poster', pngFile('poster.png'))->json('id');
    $firstAsset = uploadMedia($platform, $course, $version->id, 'caption', webVtt('id.vtt'))->json('id');
    $secondAsset = uploadMedia($platform, $course, $version->id, 'caption', webVtt('en.vtt'))->json('id');
    $base = route('platform.courses.captions.store', [$course, $version->id, $module->id, $video->id]);

    $created = $this->actingAs($platform)->postJson($base, [
        'language_code' => 'id', 'label' => 'Bahasa Indonesia',
        'media_asset_id' => $firstAsset, 'is_default' => true,
    ])->assertCreated()->assertJsonMissingPath('media.storage_key');
    $captionId = $created->json('id');

    $this->getJson(route('platform.courses.captions.index', [$course, $version->id, $module->id, $video->id]))
        ->assertOk()
        ->assertJsonCount(1, 'captions')
        ->assertJsonPath('captions.0.media.id', $firstAsset)
        ->assertJsonMissingPath('captions.0.media.storage_disk')
        ->assertJsonMissingPath('captions.0.media.sha256');

    $this->patchJson(route('platform.courses.captions.update', [$course, $version->id, $module->id, $video->id, $captionId]), [
        'language_code' => 'en-US', 'label' => 'English',
        'media_asset_id' => $secondAsset, 'is_default' => false,
    ])->assertOk()->assertJsonPath('language_code', 'en-US')->assertJsonPath('media.id', $secondAsset);

    app(CourseAuthoringService::class)->updateVideo($platform, $course, $module->id, $video->id, [
        'title' => 'Video Privat', 'is_required' => true, 'estimated_duration_seconds' => 60,
        'source_type' => 'private', 'media_asset_id' => $videoAsset, 'duration_seconds' => 60,
        'poster_media_asset_id' => $posterAsset,
    ]);

    $curriculum = app(CourseAuthoringReadModel::class)->curriculum($platform, $course, $version);
    expect($curriculum['modules'][0]['items'][0]['video']['media']['id'])->toBe($videoAsset)
        ->and($curriculum['modules'][0]['items'][0]['video']['poster']['id'])->toBe($posterAsset)
        ->and($curriculum['modules'][0]['items'][0]['video']['captions'][0]['media']['id'])->toBe($secondAsset)
        ->and(json_encode($curriculum))->not->toContain('storage_key', 'storage_disk', 'sha256');

    $this->deleteJson(route('platform.courses.captions.destroy', [$course, $version->id, $module->id, $video->id, $captionId]))
        ->assertNoContent();
    $this->assertDatabaseMissing('video_caption_tracks', ['id' => $captionId]);
    foreach (['course.video_caption_created', 'course.video_caption_updated', 'course.video_caption_deleted'] as $action) {
        $this->assertDatabaseHas('audit_logs', ['actor_user_id' => $platform->id, 'action' => $action]);
    }
});

test('caption authoring rejects wrong role ancestry foreign asset wrong kind and published mutation', function () {
    Storage::fake('private');
    $platform = User::factory()->superAdmin()->create();
    [$course, $version, $module, $video] = mediaCourse($platform, 'caption-security');
    [$foreign, $foreignVersion, $foreignModule] = mediaCourse($platform, 'caption-security-foreign');
    $captionAsset = uploadMedia($platform, $course, $version->id, 'caption', webVtt())->json('id');
    $foreignCaption = uploadMedia($platform, $foreign, $foreignVersion->id, 'caption', webVtt('foreign.vtt'))->json('id');
    $imageAsset = uploadMedia($platform, $course, $version->id, 'image', pngFile())->json('id');
    $route = route('platform.courses.captions.store', [$course, $version->id, $module->id, $video->id]);
    $payload = ['language_code' => 'id', 'label' => 'Indonesia', 'media_asset_id' => $captionAsset, 'is_default' => true];

    foreach ([User::factory()->tenantAdmin()->create(), User::factory()->create()] as $actor) {
        expect($this->actingAs($actor)->postJson($route, $payload)->getStatusCode())->toBeIn([403, 404]);
    }
    $this->actingAs($platform)
        ->postJson(route('platform.courses.captions.store', [$course, $version->id, $foreignModule->id, $video->id]), $payload)
        ->assertNotFound();
    $this->postJson($route, [...$payload, 'media_asset_id' => $foreignCaption])->assertUnprocessable();
    $this->postJson($route, [...$payload, 'media_asset_id' => $imageAsset])->assertUnprocessable();

    publishMediaCourse($course, $platform);
    $this->postJson($route, $payload)->assertUnprocessable()->assertJsonValidationErrors('version_id');
    expect($foreign->fresh()->current_draft_version_id)->toBe($foreignVersion->id);
});
