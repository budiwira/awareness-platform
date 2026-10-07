<?php

use App\Enums\UserRole;
use App\Models\ArticleContent;
use App\Models\CourseModule;
use App\Models\CourseVersion;
use App\Models\LearningItem;
use App\Models\MediaAsset;
use App\Models\Quiz;
use App\Models\QuizPlacement;
use App\Models\QuizQuestion;
use App\Models\User;
use App\Models\VideoContent;
use App\Services\CourseDraftService;
use App\Services\CourseReadinessService;
use App\Services\CurriculumOrderingService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

function curriculumServiceCourse(User $actor, string $code): array
{
    $course = app(CourseDraftService::class)->createCourse($actor, $code, 'Course '.$code);

    return [$course, $course->currentDraftVersion];
}

function curriculumServiceModule(CourseVersion $version, int $position, string $title = 'Modul'): CourseModule
{
    return CourseModule::forceCreate([
        'course_version_id' => $version->id,
        'title' => $title.' '.$position,
        'position' => $position,
    ]);
}

function curriculumServiceArticle(CourseModule $module, int $position, bool $required = true, ?int $duration = 60): LearningItem
{
    return DB::transaction(function () use ($module, $position, $required, $duration): LearningItem {
        $item = LearningItem::forceCreate([
            'course_module_id' => $module->id,
            'type' => 'article',
            'title' => 'Artikel '.$position,
            'position' => $position,
            'is_required' => $required,
            'estimated_duration_seconds' => $duration,
        ]);
        ArticleContent::forceCreate([
            'learning_item_id' => $item->id,
            'content_html' => '<p>Konten aman.</p>',
        ]);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');

        return $item;
    });
}

function curriculumReadinessCodes(array $result, string $key): array
{
    return array_column($result[$key], 'code');
}

test('module and Learning Item reorder assigns canonical positions and audits only changes', function () {
    $platform = User::factory()->superAdmin()->create();
    [, $version] = curriculumServiceCourse($platform, 'ordering-success');
    $modules = collect([
        curriculumServiceModule($version, 1),
        curriculumServiceModule($version, 2),
        curriculumServiceModule($version, 3),
    ]);
    $items = collect([
        curriculumServiceArticle($modules[0], 1),
        curriculumServiceArticle($modules[0], 2),
        curriculumServiceArticle($modules[0], 3),
    ]);
    $service = app(CurriculumOrderingService::class);

    expect($service->reorderModules($platform, $version, [$modules[2]->id, $modules[0]->id, $modules[1]->id]))->toBeTrue()
        ->and($version->modules()->pluck('id')->all())->toBe([$modules[2]->id, $modules[0]->id, $modules[1]->id])
        ->and($version->modules()->pluck('position')->all())->toBe([1, 2, 3])
        ->and($service->reorderLearningItems($platform, $modules[0], [$items[1]->id, $items[2]->id, $items[0]->id]))->toBeTrue()
        ->and($modules[0]->learningItems()->pluck('id')->all())->toBe([$items[1]->id, $items[2]->id, $items[0]->id])
        ->and($modules[0]->learningItems()->pluck('position')->all())->toBe([1, 2, 3])
        ->and($service->reorderModules($platform, $version, [$modules[2]->id, $modules[0]->id, $modules[1]->id]))->toBeFalse();

    expect(DB::table('audit_logs')->where('action', 'course.modules_reordered')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'course.learning_items_reordered')->count())->toBe(1);
});

test('reorder rejects duplicate missing foreign published and unauthorized requests', function () {
    $platform = User::factory()->superAdmin()->create();
    $tenantAdmin = User::factory()->create(['role' => UserRole::TenantAdmin]);
    [$course, $version] = curriculumServiceCourse($platform, 'ordering-rejections');
    $first = curriculumServiceModule($version, 1);
    $second = curriculumServiceModule($version, 2);
    [, $foreignVersion] = curriculumServiceCourse($platform, 'ordering-foreign');
    $foreign = curriculumServiceModule($foreignVersion, 1);
    $service = app(CurriculumOrderingService::class);

    expect(fn () => $service->reorderModules($platform, $version, [$first->id, $first->id]))
        ->toThrow(ValidationException::class)
        ->and(fn () => $service->reorderModules($platform, $version, [$first->id]))
        ->toThrow(ValidationException::class)
        ->and(fn () => $service->reorderModules($platform, $version, [$first->id, $foreign->id]))
        ->toThrow(ValidationException::class)
        ->and(fn () => $service->reorderModules($tenantAdmin, $version, [$second->id, $first->id]))
        ->toThrow(AuthorizationException::class);

    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
    DB::transaction(function () use ($course, $version, $platform): void {
        $course->forceFill(['current_draft_version_id' => null])->save();
        $version->forceFill(['state' => 'published', 'published_by' => $platform->id, 'published_at' => now()])->save();
        $course->forceFill(['current_published_version_id' => $version->id])->save();
    });

    expect(fn () => $service->reorderModules($platform, $version->fresh(), [$second->id, $first->id]))
        ->toThrow(AuthorizationException::class);
});

test('minimal valid Article curriculum is ready and warnings remain nonblocking', function () {
    $platform = User::factory()->superAdmin()->create();
    [, $version] = curriculumServiceCourse($platform, 'readiness-valid');
    $module = curriculumServiceModule($version, 1);
    curriculumServiceArticle($module, 1);
    curriculumServiceArticle($module, 2, false, null);

    $result = app(CourseReadinessService::class)->assess($platform, $version);

    expect($result['ready'])->toBeTrue()
        ->and($result['blocking_errors'])->toBe([])
        ->and(curriculumReadinessCodes($result, 'warnings'))->toBe(['item.optional_duration_missing']);
});

test('readiness reports missing modules empty modules and missing required items with stable codes', function () {
    $platform = User::factory()->superAdmin()->create();
    [, $noModules] = curriculumServiceCourse($platform, 'readiness-no-modules');
    [, $emptyVersion] = curriculumServiceCourse($platform, 'readiness-empty-module');
    curriculumServiceModule($emptyVersion, 1);
    [, $optionalVersion] = curriculumServiceCourse($platform, 'readiness-no-required');
    $optionalModule = curriculumServiceModule($optionalVersion, 1);
    curriculumServiceArticle($optionalModule, 1, false);
    $service = app(CourseReadinessService::class);

    expect(curriculumReadinessCodes($service->assess($platform, $noModules), 'blocking_errors'))
        ->toContain('curriculum.module_required', 'curriculum.required_item_missing')
        ->and(curriculumReadinessCodes($service->assess($platform, $emptyVersion), 'blocking_errors'))
        ->toContain('module.item_required', 'curriculum.required_item_missing')
        ->and(curriculumReadinessCodes($service->assess($platform, $optionalVersion), 'blocking_errors'))
        ->toContain('curriculum.required_item_missing');
});

test('required external Video blocks for unsupported telemetry while optional external Video only warns', function () {
    $platform = User::factory()->superAdmin()->create();
    [, $requiredVersion] = curriculumServiceCourse($platform, 'required-external-video');
    $requiredModule = curriculumServiceModule($requiredVersion, 1);
    $requiredVideo = LearningItem::forceCreate([
        'course_module_id' => $requiredModule->id,
        'type' => 'video',
        'title' => 'Video wajib',
        'position' => 1,
        'is_required' => true,
    ]);
    VideoContent::forceCreate([
        'learning_item_id' => $requiredVideo->id,
        'source_type' => 'youtube',
        'external_video_id' => 'abcDEF_123',
        'duration_seconds' => 120,
    ]);

    [, $optionalVersion] = curriculumServiceCourse($platform, 'optional-external-video');
    $optionalModule = curriculumServiceModule($optionalVersion, 1);
    curriculumServiceArticle($optionalModule, 1, true);
    $optionalVideo = LearningItem::forceCreate([
        'course_module_id' => $optionalModule->id,
        'type' => 'video',
        'title' => 'Video opsional',
        'position' => 2,
        'is_required' => false,
    ]);
    VideoContent::forceCreate([
        'learning_item_id' => $optionalVideo->id,
        'source_type' => 'vimeo',
        'external_video_id' => '123456789',
        'duration_seconds' => 120,
    ]);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');

    $service = app(CourseReadinessService::class);
    $requiredResult = $service->assess($platform, $requiredVersion);
    $optionalResult = $service->assess($platform, $optionalVersion);

    expect($requiredResult['ready'])->toBeFalse()
        ->and(curriculumReadinessCodes($requiredResult, 'blocking_errors'))->toContain('video.required_telemetry_unsupported')
        ->and(curriculumReadinessCodes($requiredResult, 'warnings'))->toContain('video.caption_missing')
        ->and($optionalResult['ready'])->toBeTrue()
        ->and(curriculumReadinessCodes($optionalResult, 'warnings'))->toContain('video.caption_missing');
});

test('readiness detects missing physical Article and private Video media without exposing storage keys', function () {
    Storage::fake('private');
    $platform = User::factory()->superAdmin()->create();
    [, $version] = curriculumServiceCourse($platform, 'readiness-media');
    $module = curriculumServiceModule($version, 1);
    $imageBytes = 'image';
    $videoBytes = 'video';
    Storage::disk('private')->put('draft/image.png', $imageBytes);
    Storage::disk('private')->put('draft/video.mp4', $videoBytes);
    $image = MediaAsset::forceCreate([
        'course_version_id' => $version->id,
        'kind' => 'image', 'storage_disk' => 'private', 'storage_key' => 'draft/image.png',
        'mime_type' => 'image/png', 'byte_size' => strlen($imageBytes), 'sha256' => hash('sha256', $imageBytes),
        'created_by' => $platform->id,
    ]);
    $videoAsset = MediaAsset::forceCreate([
        'course_version_id' => $version->id,
        'kind' => 'video', 'storage_disk' => 'private', 'storage_key' => 'draft/video.mp4',
        'mime_type' => 'video/mp4', 'byte_size' => strlen($videoBytes), 'sha256' => hash('sha256', $videoBytes),
        'created_by' => $platform->id,
    ]);

    DB::transaction(function () use ($module, $image, $videoAsset): void {
        $article = LearningItem::forceCreate([
            'course_module_id' => $module->id, 'type' => 'article', 'title' => 'Artikel',
            'position' => 1, 'is_required' => true,
        ]);
        ArticleContent::forceCreate([
            'learning_item_id' => $article->id,
            'content_html' => '<p>Materi.</p><img src="/course-media/'.$image->id.'" alt="Diagram">',
        ]);
        $video = LearningItem::forceCreate([
            'course_module_id' => $module->id, 'type' => 'video', 'title' => 'Video',
            'position' => 2, 'is_required' => true,
        ]);
        VideoContent::forceCreate([
            'learning_item_id' => $video->id,
            'source_type' => 'private', 'media_asset_id' => $videoAsset->id, 'duration_seconds' => 60,
        ]);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
    });
    Storage::disk('private')->delete([$image->storage_key, $videoAsset->storage_key]);

    $result = app(CourseReadinessService::class)->assess($platform, $version);
    $serialized = json_encode($result, JSON_THROW_ON_ERROR);

    expect($result['ready'])->toBeFalse()
        ->and(curriculumReadinessCodes($result, 'blocking_errors'))->toContain('article.media_invalid', 'video.private_asset_invalid')
        ->and($serialized)->not->toContain('draft/image.png', 'draft/video.mp4');
});

test('Quiz readiness requires questions and accepts deterministic valid questions', function () {
    $platform = User::factory()->superAdmin()->create();
    [, $version] = curriculumServiceCourse($platform, 'readiness-quiz');
    $module = curriculumServiceModule($version, 1);
    $item = LearningItem::forceCreate([
        'course_module_id' => $module->id, 'type' => 'quiz', 'title' => 'Kuis',
        'position' => 1, 'is_required' => true,
    ]);
    $quiz = Quiz::forceCreate([
        'training_module_id' => null, 'course_version_id' => $version->id, 'purpose' => null,
        'title' => 'Kuis Course', 'passing_score' => 80, 'duration_minutes' => 10, 'is_active' => true,
    ]);
    QuizPlacement::forceCreate([
        'learning_item_id' => $item->id, 'quiz_id' => $quiz->id,
        'purpose' => 'module_quiz', 'base_attempt_limit' => 2,
    ]);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');

    $service = app(CourseReadinessService::class);
    $invalid = $service->assess($platform, $version);
    QuizQuestion::forceCreate([
        'quiz_id' => $quiz->id, 'position' => 1, 'question' => 'Apa tindakan aman?',
        'options' => ['Verifikasi', 'Abaikan'], 'correct_index' => 0,
    ]);
    $valid = $service->assess($platform, $version);

    expect(curriculumReadinessCodes($invalid, 'blocking_errors'))->toContain('quiz.question_required')
        ->and($valid['ready'])->toBeTrue();
});

test('readiness direct invocation rejects Tenant Admin', function () {
    $platform = User::factory()->superAdmin()->create();
    $tenantAdmin = User::factory()->create(['role' => UserRole::TenantAdmin]);
    [, $version] = curriculumServiceCourse($platform, 'readiness-authorization');

    expect(fn () => app(CourseReadinessService::class)->assess($tenantAdmin, $version))
        ->toThrow(AuthorizationException::class);
});
