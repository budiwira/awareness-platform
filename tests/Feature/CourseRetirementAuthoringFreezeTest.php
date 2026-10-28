<?php

use App\Models\MediaAsset;
use App\Models\User;
use App\Models\VideoCaptionTrack;
use App\Services\CourseAuthoringService;
use App\Services\CourseCaseStudyAuthoringService;
use App\Services\CourseDraftService;
use App\Services\CourseMediaService;
use App\Services\CoursePublicationService;
use App\Services\CourseRetirementService;
use App\Services\CurriculumOrderingService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

test('retired Course rejects authoring mutations through production services', function () {
    Storage::fake('private');
    $platform = User::factory()->superAdmin()->create();
    $drafts = app(CourseDraftService::class);
    $authoring = app(CourseAuthoringService::class);
    $course = $drafts->createCourse($platform, 'Course Authoring Freeze');
    $version = $course->currentDraftVersion;
    $module = $authoring->createModule($platform, $course, ['title' => 'Modul utama']);
    $secondModule = $authoring->createModule($platform, $course->fresh(), ['title' => 'Modul kedua']);
    $article = $authoring->createLearningItem($platform, $course->fresh(), $module->id, [
        'type' => 'article',
        'title' => 'Artikel',
        'is_required' => true,
        'estimated_duration_seconds' => 60,
        'content_html' => '<p>Konten aman.</p>',
    ]);
    $video = $authoring->createLearningItem($platform, $course->fresh(), $module->id, [
        'type' => 'video',
        'title' => 'Video',
        'is_required' => false,
        'estimated_duration_seconds' => 60,
        'source_type' => 'youtube',
        'external_video_id' => 'AbCdEf123',
        'duration_seconds' => 60,
    ]);
    $quiz = $authoring->createLearningItem($platform, $course->fresh(), $module->id, [
        'type' => 'quiz',
        'title' => 'Quiz',
        'is_required' => false,
        'estimated_duration_seconds' => 60,
        'purpose' => 'knowledge_check',
        'base_attempt_limit' => 1,
        'passing_score' => 70,
    ]);
    $caseStudy = $authoring->createLearningItem($platform, $course->fresh(), $module->id, [
        'type' => 'case_study',
        'title' => 'Case Study',
        'is_required' => false,
        'estimated_duration_seconds' => 300,
        'instructions' => 'Pilih respons aman.',
    ]);
    $caseStudyAuthoring = app(CourseCaseStudyAuthoringService::class);
    $scene = $caseStudyAuthoring->createScene($platform, $course->fresh(), $module->id, $caseStudy->id, [
        'situation' => 'Email meminta kata sandi.',
        'options' => [
            ['option_text' => 'Laporkan.', 'quality' => 'best', 'feedback' => 'Aman.'],
            ['option_text' => 'Balas.', 'quality' => 'poor', 'feedback' => 'Tidak aman.'],
        ],
    ]);
    $bestOption = $scene->options->firstWhere('quality', 'best');
    $quizQuestion = $authoring->createQuestion($platform, $course->fresh(), $module->id, $quiz->id, [
        'question' => 'Tindakan aman?',
        'options' => ['Laporkan', 'Abaikan'],
        'correct_index' => 0,
    ]);
    $asset = MediaAsset::forceCreate([
        'course_version_id' => $version->id,
        'kind' => 'caption',
        'storage_disk' => 'private',
        'storage_key' => 'course-media/'.$version->id.'/caption.vtt',
        'mime_type' => 'text/vtt',
        'byte_size' => 20,
        'sha256' => hash('sha256', 'WEBVTT caption'),
        'original_filename' => 'caption.vtt',
        'created_by' => $platform->id,
    ]);
    $caption = VideoCaptionTrack::forceCreate([
        'video_learning_item_id' => $video->id,
        'language_code' => 'id',
        'label' => 'Bahasa Indonesia',
        'source_type' => 'uploaded',
        'media_asset_id' => $asset->id,
        'is_default' => false,
    ]);

    app(CourseRetirementService::class)->retire($platform, $course, 'Course ditutup untuk pengujian.');

    $mediaFile = UploadedFile::fake()->createWithContent('retired.png', base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
        true,
    ));
    $media = app(CourseMediaService::class);
    $operations = [
        fn () => $drafts->getOrCreateDraft($platform, $course->fresh()),
        fn () => $authoring->updateOverview($platform, $course->fresh(), $version->id, ['title' => 'Ubah judul']),
        fn () => $authoring->createModule($platform, $course->fresh(), ['title' => 'Modul baru']),
        fn () => $authoring->updateModule($platform, $course->fresh(), $module->id, ['title' => 'Ubah modul']),
        fn () => $authoring->deleteModule($platform, $course->fresh(), $secondModule->id),
        fn () => app(CurriculumOrderingService::class)->reorderModules($platform, $version, [$secondModule->id, $module->id]),
        fn () => $authoring->createLearningItem($platform, $course->fresh(), $module->id, [
            'type' => 'article',
            'title' => 'Item baru',
            'is_required' => true,
            'estimated_duration_seconds' => 60,
            'content_html' => '<p>Konten aman.</p>',
        ]),
        fn () => $authoring->updateArticle($platform, $course->fresh(), $module->id, $article->id, [
            'title' => 'Ubah artikel',
            'is_required' => true,
            'estimated_duration_seconds' => 60,
            'content_html' => '<p>Konten berubah.</p>',
        ]),
        fn () => $authoring->deleteLearningItem($platform, $course->fresh(), $module->id, $article->id),
        fn () => app(CurriculumOrderingService::class)->reorderLearningItems($platform, $module, [
            $caseStudy->id,
            $quiz->id,
            $video->id,
            $article->id,
        ]),
        fn () => $authoring->updateVideo($platform, $course->fresh(), $module->id, $video->id, [
            'title' => 'Ubah video',
            'is_required' => false,
            'estimated_duration_seconds' => 60,
            'source_type' => 'youtube',
            'external_video_id' => 'AbCdEf123',
            'duration_seconds' => 60,
        ]),
        fn () => $authoring->updateQuiz($platform, $course->fresh(), $module->id, $quiz->id, [
            'title' => 'Ubah quiz',
            'is_required' => false,
            'estimated_duration_seconds' => 60,
            'purpose' => 'knowledge_check',
            'base_attempt_limit' => 1,
            'passing_score' => 70,
        ]),
        fn () => $authoring->createQuestion($platform, $course->fresh(), $module->id, $quiz->id, [
            'question' => 'Tindakan aman?',
            'options' => ['Laporkan', 'Abaikan'],
            'correct_index' => 0,
        ]),
        fn () => $authoring->updateQuestion($platform, $course->fresh(), $module->id, $quiz->id, $quizQuestion->id, [
            'question' => 'Tindakan aman yang diperbarui?',
            'options' => ['Laporkan', 'Abaikan'],
            'correct_index' => 0,
        ]),
        fn () => $authoring->deleteQuestion($platform, $course->fresh(), $module->id, $quiz->id, $quizQuestion->id),
        fn () => $media->upload($platform, $course->fresh(), $version->id, 'image', $mediaFile),
        fn () => $media->createCaption($platform, $course->fresh(), $version->id, $module->id, $video->id, [
            'media_asset_id' => $asset->id,
            'language_code' => 'en',
            'label' => 'English',
            'is_default' => false,
        ]),
        fn () => $media->updateCaption($platform, $course->fresh(), $version->id, $module->id, $video->id, $caption->id, [
            'media_asset_id' => $asset->id,
            'language_code' => 'id',
            'label' => 'Caption update',
            'is_default' => false,
        ]),
        fn () => $media->deleteCaption($platform, $course->fresh(), $version->id, $module->id, $video->id, $caption->id),
        fn () => $caseStudyAuthoring->updateContent($platform, $course->fresh(), $module->id, $caseStudy->id, [
            'title' => 'Ubah Case Study',
            'is_required' => false,
            'estimated_duration_seconds' => 300,
            'instructions' => 'Instruksi berubah.',
        ]),
        fn () => $caseStudyAuthoring->createScene($platform, $course->fresh(), $module->id, $caseStudy->id, [
            'situation' => 'Email meminta kata sandi.',
            'options' => [
                ['option_text' => 'Laporkan.', 'quality' => 'best', 'feedback' => 'Aman.'],
                ['option_text' => 'Balas.', 'quality' => 'poor', 'feedback' => 'Tidak aman.'],
            ],
        ]),
        fn () => $caseStudyAuthoring->updateScene($platform, $course->fresh(), $module->id, $caseStudy->id, $scene->id, [
            'situation' => 'Situasi berubah.',
        ]),
        fn () => $caseStudyAuthoring->deleteScene($platform, $course->fresh(), $module->id, $caseStudy->id, $scene->id),
        fn () => $caseStudyAuthoring->createOption($platform, $course->fresh(), $module->id, $caseStudy->id, $scene->id, [
            'option_text' => 'Hubungi tim keamanan.',
            'quality' => 'best',
            'feedback' => 'Tindakan aman.',
        ]),
        fn () => $caseStudyAuthoring->updateOption($platform, $course->fresh(), $module->id, $caseStudy->id, $scene->id, $bestOption->id, [
            'option_text' => 'Laporkan melalui kanal resmi.',
            'quality' => 'best',
            'feedback' => 'Tindakan aman.',
        ]),
        fn () => $caseStudyAuthoring->deleteOption($platform, $course->fresh(), $module->id, $caseStudy->id, $scene->id, $bestOption->id),
        fn () => app(CoursePublicationService::class)->publish($platform, $course->fresh(), $version->fresh()),
    ];

    foreach ($operations as $operation) {
        expect($operation)->toThrow(ValidationException::class);
    }

    expect($course->fresh()->currentDraftVersion->id)->toBe($version->id)
        ->and($version->fresh()->state)->toBe('draft')
        ->and($module->fresh()->learningItems()->count())->toBe(4)
        ->and($module->fresh()->learningItems()->orderBy('position')->pluck('id')->all())->toBe([
            $article->id,
            $video->id,
            $quiz->id,
            $caseStudy->id,
        ])
        ->and($quizQuestion->fresh()->question)->toBe('Tindakan aman?')
        ->and($scene->fresh()->situation)->toBe('Email meminta kata sandi.')
        ->and($scene->options()->count())->toBe(2)
        ->and(Storage::disk('private')->allFiles())->toBe([]);
});
