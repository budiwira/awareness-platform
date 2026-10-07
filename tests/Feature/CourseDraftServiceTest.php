<?php

use App\Enums\UserRole;
use App\Models\ArticleContent;
use App\Models\Course;
use App\Models\CourseModule;
use App\Models\CourseVersion;
use App\Models\LearningItem;
use App\Models\MediaAsset;
use App\Models\Quiz;
use App\Models\QuizPlacement;
use App\Models\QuizQuestion;
use App\Models\User;
use App\Models\VideoCaptionTrack;
use App\Models\VideoContent;
use App\Services\CourseDraftService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

function publishCourseDraftForClone(Course $course, CourseVersion $version, User $actor): void
{
    DB::transaction(function () use ($course, $version, $actor): void {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
        $course->forceFill(['current_draft_version_id' => null])->save();
        $version->forceFill([
            'state' => 'published',
            'published_by' => $actor->id,
            'published_at' => now(),
        ])->save();
        $course->forceFill(['current_published_version_id' => $version->id])->save();
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
    });
}

function cloneTestAsset(CourseVersion $version, User $actor, string $kind, string $key, string $contents, string $filename): MediaAsset
{
    Storage::disk('private')->put($key, $contents);

    return MediaAsset::forceCreate([
        'course_version_id' => $version->id,
        'kind' => $kind,
        'storage_disk' => 'private',
        'storage_key' => $key,
        'mime_type' => match ($kind) {
            'video' => 'video/mp4',
            'caption' => 'text/vtt',
            default => 'image/png',
        },
        'byte_size' => strlen($contents),
        'sha256' => hash('sha256', $contents),
        'original_filename' => $filename,
        'created_by' => $actor->id,
    ]);
}

test('platform admin creates a normalized Course and initial draft with an audit event', function () {
    $platform = User::factory()->superAdmin()->create();
    $service = app(CourseDraftService::class);

    $course = $service->createCourse(
        $platform,
        '  SECURITY-BASICS  ',
        'Dasar Keamanan',
        'Deskripsi aman',
        ['Mengenali risiko'],
        30,
    );

    expect($course->code)->toBe('security-basics')
        ->and($course->next_version_number)->toBe(2)
        ->and($course->current_published_version_id)->toBeNull()
        ->and($course->currentDraftVersion->version_number)->toBe(1)
        ->and($course->currentDraftVersion->state)->toBe('draft')
        ->and($course->currentDraftVersion->title)->toBe('Dasar Keamanan');

    $this->assertDatabaseHas('audit_logs', [
        'actor_user_id' => $platform->id,
        'action' => 'course.created',
        'subject_id' => (string) $course->id,
    ]);
});

test('Course creation and draft access reject invalid input and unauthorized actors', function () {
    $platform = User::factory()->superAdmin()->create();
    $tenantAdmin = User::factory()->create(['role' => UserRole::TenantAdmin]);
    $inactivePlatform = User::factory()->superAdmin()->create(['is_active' => false]);
    $service = app(CourseDraftService::class);

    expect(fn () => $service->createCourse($platform, '../unsafe', 'Judul'))
        ->toThrow(ValidationException::class)
        ->and(fn () => $service->createCourse($tenantAdmin, 'tenant-course', 'Judul'))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $service->createCourse($inactivePlatform, 'inactive-course', 'Judul'))
        ->toThrow(AuthorizationException::class);

    $course = $service->createCourse($platform, 'authorized-course', 'Judul');

    expect(fn () => $service->getOrCreateDraft($tenantAdmin, $course))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $service->getOrCreateDraft($inactivePlatform, $course))
        ->toThrow(AuthorizationException::class);
});

test('existing current draft is returned without allocating or auditing a clone', function () {
    $platform = User::factory()->superAdmin()->create();
    $service = app(CourseDraftService::class);
    $course = $service->createCourse($platform, 'existing-draft', 'Draft');
    $draft = $course->currentDraftVersion;

    $returned = $service->getOrCreateDraft($platform, $course);

    expect($returned->is($draft))->toBeTrue()
        ->and($course->fresh()->next_version_number)->toBe(2)
        ->and(DB::table('audit_logs')->where('action', 'course.draft_cloned')->count())->toBe(0);
});

test('serialized stale draft requests converge on one cloned version and audit event', function () {
    $platform = User::factory()->superAdmin()->create();
    $service = app(CourseDraftService::class);
    $course = $service->createCourse($platform, 'serialized-draft', 'Versi Terbit');
    $published = $course->currentDraftVersion;
    publishCourseDraftForClone($course, $published, $platform);
    $firstRequestCourse = $course->fresh();
    $secondRequestCourse = $course->fresh();

    $first = $service->getOrCreateDraft($platform, $firstRequestCourse);
    $second = $service->getOrCreateDraft($platform, $secondRequestCourse);

    expect($first->id)->toBe($second->id)
        ->and($course->fresh()->versions()->count())->toBe(2)
        ->and($course->fresh()->next_version_number)->toBe(3)
        ->and(DB::table('audit_logs')->where('action', 'course.draft_cloned')->where('subject_id', (string) $first->id)->count())->toBe(1);
});

test('published Course is deep cloned with independent curriculum and remapped private media', function () {
    Storage::fake('private');
    $platform = User::factory()->superAdmin()->create();
    $service = app(CourseDraftService::class);
    $course = $service->createCourse($platform, 'deep-clone', 'Versi Terbit', 'Deskripsi', ['Objektif'], 45);
    $published = $course->currentDraftVersion;

    $image = cloneTestAsset($published, $platform, 'image', 'published/image.png', 'image-bytes', 'image.png');
    $video = cloneTestAsset($published, $platform, 'video', 'published/video.mp4', 'video-bytes', 'video.mp4');
    $poster = cloneTestAsset($published, $platform, 'poster', 'published/poster.png', 'poster-bytes', 'poster.png');
    $caption = cloneTestAsset($published, $platform, 'caption', 'published/id.vtt', 'caption-bytes', 'id.vtt');

    DB::transaction(function () use ($published, $image, $video, $poster, $caption): void {
        $module = CourseModule::forceCreate([
            'course_version_id' => $published->id,
            'title' => 'Modul Utama',
            'description' => 'Modul deskripsi',
            'position' => 1,
        ]);

        $articleItem = LearningItem::forceCreate([
            'course_module_id' => $module->id,
            'type' => 'article',
            'title' => 'Artikel',
            'position' => 1,
            'is_required' => true,
            'estimated_duration_seconds' => 120,
        ]);
        ArticleContent::forceCreate([
            'learning_item_id' => $articleItem->id,
            'content_html' => '<p>Referensi teks /course-media/'.$image->id.'</p><img src="/course-media/'.$image->id.'" alt="Diagram">',
        ]);

        $videoItem = LearningItem::forceCreate([
            'course_module_id' => $module->id,
            'type' => 'video',
            'title' => 'Video',
            'position' => 2,
            'is_required' => true,
            'estimated_duration_seconds' => 180,
        ]);
        VideoContent::forceCreate([
            'learning_item_id' => $videoItem->id,
            'source_type' => 'private',
            'media_asset_id' => $video->id,
            'external_video_id' => null,
            'duration_seconds' => 180,
            'poster_media_asset_id' => $poster->id,
        ]);
        VideoCaptionTrack::forceCreate([
            'video_learning_item_id' => $videoItem->id,
            'language_code' => 'id',
            'label' => 'Bahasa Indonesia',
            'source_type' => 'uploaded',
            'media_asset_id' => $caption->id,
            'provider_track_id' => null,
            'is_default' => true,
        ]);

        $quizItem = LearningItem::forceCreate([
            'course_module_id' => $module->id,
            'type' => 'quiz',
            'title' => 'Kuis',
            'position' => 3,
            'is_required' => true,
        ]);
        $quiz = Quiz::forceCreate([
            'training_module_id' => null,
            'course_version_id' => $published->id,
            'title' => 'Kuis Utama',
            'passing_score' => 80,
            'duration_minutes' => 10,
            'is_active' => true,
            'purpose' => null,
        ]);
        QuizQuestion::forceCreate([
            'quiz_id' => $quiz->id,
            'position' => 1,
            'question' => 'Pilihan aman?',
            'options' => ['Ya', 'Tidak'],
            'correct_index' => 0,
            'explanation' => 'Penjelasan.',
        ]);
        QuizPlacement::forceCreate([
            'learning_item_id' => $quizItem->id,
            'quiz_id' => $quiz->id,
            'purpose' => 'knowledge_check',
            'base_attempt_limit' => 2,
            'learner_instructions' => 'Pilih jawaban terbaik.',
        ]);

        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
    });
    publishCourseDraftForClone($course, $published, $platform);

    $draft = $service->getOrCreateDraft($platform, $course->fresh());
    $newModule = $draft->modules()->firstOrFail();
    $newItems = $newModule->learningItems()->get();
    $newAssets = $draft->mediaAssets()->orderBy('id')->get();
    $newArticle = ArticleContent::findOrFail($newItems[0]->id);
    $newVideo = VideoContent::findOrFail($newItems[1]->id);
    $newCaption = VideoCaptionTrack::where('video_learning_item_id', $newItems[1]->id)->firstOrFail();
    $newPlacement = QuizPlacement::findOrFail($newItems[2]->id);
    $newQuiz = Quiz::findOrFail($newPlacement->quiz_id);

    expect($draft->version_number)->toBe(2)
        ->and($draft->based_on_version_id)->toBe($published->id)
        ->and($draft->title)->toBe($published->title)
        ->and($newModule->id)->not->toBe(CourseModule::where('course_version_id', $published->id)->value('id'))
        ->and($newItems)->toHaveCount(3)
        ->and($newItems->pluck('position')->all())->toBe([1, 2, 3])
        ->and($newItems->pluck('is_required')->all())->toBe([true, true, true])
        ->and($newAssets)->toHaveCount(4)
        ->and($newAssets->pluck('id')->intersect([$image->id, $video->id, $poster->id, $caption->id]))->toBeEmpty()
        ->and($newAssets->pluck('storage_key')->intersect([$image->storage_key, $video->storage_key, $poster->storage_key, $caption->storage_key]))->toBeEmpty();

    $newImage = $newAssets->firstWhere('kind', 'image');
    expect($newArticle->content_html)->toContain('/course-media/'.$newImage->id)
        ->and($newArticle->content_html)->toContain('Referensi teks /course-media/'.$image->id)
        ->and($newVideo->media_asset_id)->toBe($newAssets->firstWhere('kind', 'video')->id)
        ->and($newVideo->poster_media_asset_id)->toBe($newAssets->firstWhere('kind', 'poster')->id)
        ->and($newCaption->media_asset_id)->toBe($newAssets->firstWhere('kind', 'caption')->id)
        ->and($newQuiz->id)->not->toBe(Quiz::where('course_version_id', $published->id)->value('id'))
        ->and($newQuiz->questions()->pluck('position')->all())->toBe([1])
        ->and($newPlacement->base_attempt_limit)->toBe(2);

    foreach ([$image, $video, $poster, $caption] as $original) {
        Storage::disk('private')->assertExists($original->storage_key);
    }
    foreach ($newAssets as $asset) {
        Storage::disk('private')->assertExists($asset->storage_key);
    }

    $this->assertDatabaseHas('audit_logs', [
        'actor_user_id' => $platform->id,
        'action' => 'course.draft_cloned',
        'subject_id' => (string) $draft->id,
    ]);
});

test('clone failure rolls back the database and removes only newly copied objects', function () {
    Storage::fake('private');
    $platform = User::factory()->superAdmin()->create();
    $service = app(CourseDraftService::class);
    $course = $service->createCourse($platform, 'failed-clone', 'Versi Terbit');
    $published = $course->currentDraftVersion;
    $first = cloneTestAsset($published, $platform, 'image', 'published/first.png', 'first', 'first.png');

    MediaAsset::forceCreate([
        'course_version_id' => $published->id,
        'kind' => 'image',
        'storage_disk' => 'private',
        'storage_key' => 'published/missing.png',
        'mime_type' => 'image/png',
        'byte_size' => 7,
        'sha256' => hash('sha256', 'missing'),
        'original_filename' => 'missing.png',
        'created_by' => $platform->id,
    ]);
    publishCourseDraftForClone($course, $published, $platform);

    expect(fn () => $service->getOrCreateDraft($platform, $course->fresh()))
        ->toThrow(RuntimeException::class, 'unavailable');

    expect($course->fresh()->current_draft_version_id)->toBeNull()
        ->and($course->fresh()->next_version_number)->toBe(2)
        ->and(CourseVersion::where('course_id', $course->id)->count())->toBe(1)
        ->and(Storage::disk('private')->allFiles())->toBe([$first->storage_key]);
});

test('committed disposable draft version number is never reused', function () {
    $platform = User::factory()->superAdmin()->create();
    $service = app(CourseDraftService::class);
    $course = $service->createCourse($platform, 'monotonic-versions', 'Versi Terbit');
    $published = $course->currentDraftVersion;
    publishCourseDraftForClone($course, $published, $platform);

    $versionTwo = $service->getOrCreateDraft($platform, $course->fresh());
    DB::transaction(function () use ($course, $versionTwo): void {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
        $course->fresh()->forceFill(['current_draft_version_id' => null])->save();
        $versionTwo->delete();
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
    });

    $versionThree = $service->getOrCreateDraft($platform, $course->fresh());

    expect($versionThree->version_number)->toBe(3)
        ->and($course->fresh()->next_version_number)->toBe(4);
});
