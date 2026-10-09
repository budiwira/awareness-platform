<?php

use App\Models\ArticleContent;
use App\Models\LearningItem;
use App\Models\MediaAsset;
use App\Models\QuizPlacement;
use App\Models\QuizQuestion;
use App\Models\User;
use App\Models\VideoCaptionTrack;
use App\Models\VideoContent;
use App\Support\RichContentSanitizer;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\ExpectationFailedException;

require_once __DIR__.'/../Support/CourseCurriculum.php';

function curriculumAsset(int $versionId, User $creator, string $kind, ?string $key = null): MediaAsset
{
    return MediaAsset::forceCreate([
        'course_version_id' => $versionId,
        'kind' => $kind,
        'storage_disk' => 'private',
        'storage_key' => $key ?? 'course/'.uniqid().'/asset.bin',
        'mime_type' => match ($kind) {
            'video' => 'video/mp4',
            'caption' => 'text/vtt',
            default => 'image/png',
        },
        'byte_size' => 1024,
        'sha256' => str_repeat('a', 64),
        'original_filename' => 'asset.bin',
        'created_by' => $creator->id,
    ]);
}

test('course article sanitizer preserves approved semantics and removes active content', function () {
    $html = <<<'HTML'
        <div class="callout callout-warning unknown" style="position:fixed"><script>alert(1)</script><hr>
        <h2>Heading dua</h2><h3>Heading tiga</h3><h4>Heading empat</h4>
        <p class="align-justify">Teks rata kiri-kanan.</p><ul><li>Poin</li></ul><ol><li>Langkah</li></ol><blockquote>Kutipan</blockquote>
        <a href="https://example.test/safe">Aman</a>
        <figure class="align-center"><img src="/course-media/42" alt="Diagram" class="media-size-medium" onerror="alert(2)"><figcaption>Keterangan</figcaption></figure>
        <img src="data:image/png;base64,AAAA" alt="Data"><img src="https://example.test/raw.png" alt="External">
        <a href="javascript:alert(3)">Bahaya</a><iframe src="https://www.youtube.com/embed/abc"></iframe></div>
        HTML;

    $clean = RichContentSanitizer::cleanCourseArticle($html);

    expect($clean)->toContain('<figure class="align-center">')
        ->toContain('<figcaption>Keterangan</figcaption>')
        ->toContain('callout-warning')
        ->toContain('<h2>Heading dua</h2>', '<h3>Heading tiga</h3>', '<h4>Heading empat</h4>')
        ->toContain('align-justify', '<ul>', '<ol>', '<blockquote>Kutipan</blockquote>')
        ->toContain('https://example.test/safe')
        ->toContain('<hr')
        ->toContain('media-size-medium')
        ->not->toContain('unknown')
        ->not->toContain('style=')
        ->not->toContain('data:image', 'example.test/raw.png')
        ->not->toContain('<script')
        ->not->toContain('onerror')
        ->not->toContain('javascript:')
        ->not->toContain('<iframe');

    $legacy = RichContentSanitizer::clean('<p>Legacy</p><iframe src="https://www.youtube.com/embed/abc"></iframe>');
    expect($legacy)->toContain('<iframe')->toContain('Legacy');

    $newCallouts = RichContentSanitizer::cleanCourseArticle('<div class="callout callout-tip">Tip</div><div class="callout callout-remember">Ingat</div>');
    expect($newCallouts)->toContain('callout-tip')->toContain('callout-remember');
});

test('course article model removes non-course image sources and stores canonical sanitized HTML', function () {
    $creator = User::factory()->superAdmin()->create();
    [, $version, $module] = curriculumDraft($creator);
    [, $otherVersion] = curriculumDraft($creator);
    $image = curriculumAsset($version->id, $creator, 'image');
    $otherImage = curriculumAsset($otherVersion->id, $creator, 'image');

    DB::transaction(function () use ($module, $image, $otherImage): void {
        $item = LearningItem::forceCreate([
            'course_module_id' => $module->id,
            'type' => 'article',
            'title' => 'Artikel',
            'position' => 1,
        ]);
        $article = ArticleContent::forceCreate([
            'learning_item_id' => $item->id,
            'content_html' => '<p>Aman</p><img src="https://example.test/raw.png"><img src="/course-media/'.$image->id.'">',
        ]);

        expect($article->content_html)->not->toContain('example.test')->toContain('/course-media/'.$image->id);
        curriculumRejects(fn () => DB::table('article_contents')->where('learning_item_id', $item->id)->update([
            'content_html' => '<p>Aman</p><img src="/course-media/'.$otherImage->id.'">',
        ]));
    });

    curriculumRejects(function () use ($module): void {
        $item = LearningItem::forceCreate([
            'course_module_id' => $module->id,
            'type' => 'article',
            'title' => 'Artikel Kosong',
            'position' => 2,
        ]);
        ArticleContent::forceCreate([
            'learning_item_id' => $item->id,
            'content_html' => '<script>alert(1)</script>',
        ]);
    });
});

test('media metadata constraints reject invalid kind size hash key and duplicates', function () {
    $creator = User::factory()->superAdmin()->create();
    [, $version] = curriculumDraft($creator);
    [, $otherVersion] = curriculumDraft($creator);
    $asset = curriculumAsset($version->id, $creator, 'image', 'course/safe/image.png');

    foreach ([
        ['kind' => 'audio'],
        ['byte_size' => 0],
        ['sha256' => str_repeat('A', 64)],
        ['storage_key' => '/public/image.png'],
        ['storage_key' => '../secret.png'],
    ] as $override) {
        curriculumRejects(fn () => MediaAsset::forceCreate([
            'course_version_id' => $version->id,
            'kind' => 'image',
            'storage_disk' => 'private',
            'storage_key' => 'course/'.uniqid().'/image.png',
            'mime_type' => 'image/png',
            'byte_size' => 100,
            'sha256' => str_repeat('b', 64),
            'created_by' => $creator->id,
            ...$override,
        ]));
    }

    curriculumRejects(fn () => curriculumAsset($version->id, $creator, 'image', $asset->storage_key));
    curriculumRejects(fn () => DB::table('media_assets')
        ->where('id', $asset->id)
        ->update(['course_version_id' => $otherVersion->id]));
});

test('video sources duration and media ownership are enforced', function () {
    $creator = User::factory()->superAdmin()->create();
    [, $versionA, $moduleA] = curriculumDraft($creator);
    [, $versionB] = curriculumDraft($creator);
    $videoA = curriculumAsset($versionA->id, $creator, 'video');
    $posterA = curriculumAsset($versionA->id, $creator, 'poster');
    $wrongKindA = curriculumAsset($versionA->id, $creator, 'image');
    $videoB = curriculumAsset($versionB->id, $creator, 'video');

    DB::transaction(function () use ($moduleA, $videoA, $posterA): void {
        $item = LearningItem::forceCreate([
            'course_module_id' => $moduleA->id,
            'type' => 'video',
            'title' => 'Video Privat',
            'position' => 1,
        ]);
        VideoContent::forceCreate([
            'learning_item_id' => $item->id,
            'source_type' => 'private',
            'media_asset_id' => $videoA->id,
            'poster_media_asset_id' => $posterA->id,
            'duration_seconds' => 120,
        ]);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
    });

    foreach ([
        'source' => ['source_type' => 'stream', 'duration_seconds' => 30],
        'duration' => ['source_type' => 'youtube', 'duration_seconds' => 0, 'external_video_id' => 'abcdef'],
        'external reference' => ['source_type' => 'youtube', 'duration_seconds' => 30, 'external_video_id' => null],
        'private reference' => ['source_type' => 'private', 'duration_seconds' => 30, 'media_asset_id' => null],
    ] as $case => $invalid) {
        try {
            curriculumRejects(function () use ($moduleA, $invalid): void {
                $item = LearningItem::forceCreate([
                    'course_module_id' => $moduleA->id,
                    'type' => 'video',
                    'title' => 'Video Invalid',
                    'position' => 2,
                ]);
                VideoContent::forceCreate(['learning_item_id' => $item->id, ...$invalid]);
            });
        } catch (ExpectationFailedException $exception) {
            throw new RuntimeException("Video {$case} constraint did not reject invalid data.", previous: $exception);
        }
    }

    curriculumRejects(function () use ($moduleA, $videoB): void {
        $item = LearningItem::forceCreate([
            'course_module_id' => $moduleA->id,
            'type' => 'video',
            'title' => 'Lintas Versi',
            'position' => 2,
        ]);
        VideoContent::forceCreate([
            'learning_item_id' => $item->id,
            'source_type' => 'private',
            'media_asset_id' => $videoB->id,
            'duration_seconds' => 30,
        ]);
    });
    curriculumRejects(function () use ($moduleA, $wrongKindA): void {
        $item = LearningItem::forceCreate([
            'course_module_id' => $moduleA->id,
            'type' => 'video',
            'title' => 'Jenis Media Salah',
            'position' => 2,
        ]);
        VideoContent::forceCreate([
            'learning_item_id' => $item->id,
            'source_type' => 'private',
            'media_asset_id' => $wrongKindA->id,
            'duration_seconds' => 30,
        ]);
    });
    curriculumRejects(function () use ($moduleA): void {
        $item = LearningItem::forceCreate([
            'course_module_id' => $moduleA->id,
            'type' => 'video',
            'title' => 'Provider Tidak Normal',
            'position' => 2,
        ]);
        VideoContent::forceCreate([
            'learning_item_id' => $item->id,
            'source_type' => 'youtube',
            'external_video_id' => 'https://youtube.test/watch?v=abc',
            'duration_seconds' => 30,
        ]);
    });
});

test('caption sources ownership kind and default uniqueness are enforced', function () {
    $creator = User::factory()->superAdmin()->create();
    [, $versionA, $moduleA] = curriculumDraft($creator);
    [, $versionB] = curriculumDraft($creator);
    $captionA = curriculumAsset($versionA->id, $creator, 'caption');
    $captionB = curriculumAsset($versionB->id, $creator, 'caption');
    $wrongKind = curriculumAsset($versionA->id, $creator, 'image');

    $video = DB::transaction(function () use ($moduleA): VideoContent {
        $item = LearningItem::forceCreate([
            'course_module_id' => $moduleA->id,
            'type' => 'video',
            'title' => 'Video Caption',
            'position' => 1,
        ]);
        $video = VideoContent::forceCreate([
            'learning_item_id' => $item->id,
            'source_type' => 'vimeo',
            'external_video_id' => '123456',
            'duration_seconds' => 90,
        ]);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');

        return $video;
    });

    VideoCaptionTrack::forceCreate([
        'video_learning_item_id' => $video->learning_item_id,
        'language_code' => 'id-ID',
        'label' => 'Bahasa Indonesia',
        'source_type' => 'uploaded',
        'media_asset_id' => $captionA->id,
        'is_default' => true,
    ]);

    curriculumRejects(fn () => VideoCaptionTrack::forceCreate([
        'video_learning_item_id' => $video->learning_item_id,
        'language_code' => 'en',
        'label' => 'English',
        'source_type' => 'uploaded',
        'media_asset_id' => $captionB->id,
    ]));
    curriculumRejects(fn () => VideoCaptionTrack::forceCreate([
        'video_learning_item_id' => $video->learning_item_id,
        'language_code' => 'en',
        'label' => 'English',
        'source_type' => 'uploaded',
        'media_asset_id' => $wrongKind->id,
    ]));
    curriculumRejects(fn () => VideoCaptionTrack::forceCreate([
        'video_learning_item_id' => $video->learning_item_id,
        'language_code' => 'en',
        'label' => 'English',
        'source_type' => 'provider',
        'provider_track_id' => 'track-en',
        'is_default' => true,
    ]));
    curriculumRejects(fn () => VideoCaptionTrack::forceCreate([
        'video_learning_item_id' => $video->learning_item_id,
        'language_code' => 'en',
        'label' => 'Missing Provider ID',
        'source_type' => 'provider',
    ]));
    curriculumRejects(fn () => DB::table('video_caption_tracks')->insert([
        'video_learning_item_id' => $video->learning_item_id,
        'language_code' => 'invalid language',
        'label' => 'Invalid',
        'source_type' => 'provider',
        'provider_track_id' => 'track-invalid',
        'is_default' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]));
});

test('every published curriculum descendant rejects insert update and delete', function () {
    $creator = User::factory()->superAdmin()->create();
    [, $version, $module] = curriculumDraft($creator);
    $image = curriculumAsset($version->id, $creator, 'image');
    $videoAsset = curriculumAsset($version->id, $creator, 'video');
    $captionAsset = curriculumAsset($version->id, $creator, 'caption');

    [$articleItem, $article, $videoItem, $video, $caption, $quizItem, $quiz, $placement, $question] = DB::transaction(
        function () use ($module, $version, $image, $videoAsset, $captionAsset): array {
            $articleItem = LearningItem::forceCreate([
                'course_module_id' => $module->id,
                'type' => 'article',
                'title' => 'Artikel',
                'position' => 1,
            ]);
            $article = ArticleContent::forceCreate([
                'learning_item_id' => $articleItem->id,
                'content_html' => '<p>Artikel.</p><img src="/course-media/'.$image->id.'">',
            ]);
            $videoItem = LearningItem::forceCreate([
                'course_module_id' => $module->id,
                'type' => 'video',
                'title' => 'Video',
                'position' => 2,
            ]);
            $video = VideoContent::forceCreate([
                'learning_item_id' => $videoItem->id,
                'source_type' => 'private',
                'media_asset_id' => $videoAsset->id,
                'duration_seconds' => 120,
            ]);
            $caption = VideoCaptionTrack::forceCreate([
                'video_learning_item_id' => $videoItem->id,
                'language_code' => 'id',
                'label' => 'Indonesia',
                'source_type' => 'uploaded',
                'media_asset_id' => $captionAsset->id,
                'is_default' => true,
            ]);
            $quizItem = LearningItem::forceCreate([
                'course_module_id' => $module->id,
                'type' => 'quiz',
                'title' => 'Quiz',
                'position' => 3,
            ]);
            $quiz = curriculumCourseQuiz($version->id);
            $placement = QuizPlacement::forceCreate([
                'learning_item_id' => $quizItem->id,
                'quiz_id' => $quiz->id,
                'purpose' => 'posttest',
                'base_attempt_limit' => 3,
            ]);
            $question = QuizQuestion::create([
                'quiz_id' => $quiz->id,
                'question' => 'Aman?',
                'options' => ['Ya', 'Tidak'],
                'correct_index' => 0,
            ]);
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
            DB::statement('SET CONSTRAINTS ALL DEFERRED');

            return [$articleItem, $article, $videoItem, $video, $caption, $quizItem, $quiz, $placement, $question];
        },
    );

    $version->forceFill([
        'state' => 'published',
        'published_by' => $creator->id,
        'published_at' => now(),
    ])->save();

    curriculumRejects(fn () => $articleItem->update(['title' => 'Diubah']));
    curriculumRejects(fn () => $articleItem->delete());
    curriculumRejects(fn () => LearningItem::forceCreate([
        'course_module_id' => $module->id,
        'type' => 'article',
        'title' => 'Terlambat',
        'position' => 4,
    ]));
    curriculumRejects(fn () => $article->update(['content_html' => '<p>Diubah.</p>']));
    curriculumRejects(fn () => $article->delete());
    curriculumRejects(fn () => $image->update(['original_filename' => 'baru.png']));
    curriculumRejects(fn () => $image->delete());
    curriculumRejects(fn () => curriculumAsset($version->id, $creator, 'image'));
    curriculumRejects(fn () => $video->update(['duration_seconds' => 121]));
    curriculumRejects(fn () => $video->delete());
    curriculumRejects(fn () => $caption->update(['label' => 'Baru']));
    curriculumRejects(fn () => $caption->delete());
    curriculumRejects(fn () => VideoCaptionTrack::forceCreate([
        'video_learning_item_id' => $videoItem->id,
        'language_code' => 'en',
        'label' => 'English',
        'source_type' => 'provider',
        'provider_track_id' => 'en-track',
    ]));
    curriculumRejects(fn () => $placement->update(['base_attempt_limit' => 4]));
    curriculumRejects(fn () => $placement->delete());
    curriculumRejects(fn () => $quiz->update(['title' => 'Diubah']));
    curriculumRejects(fn () => $quiz->delete());
    curriculumRejects(fn () => curriculumCourseQuiz($version->id, 'Quiz Terlambat'));
    curriculumRejects(fn () => $question->update(['question' => 'Diubah?']));
    curriculumRejects(fn () => $question->delete());
    curriculumRejects(fn () => QuizQuestion::create([
        'quiz_id' => $quiz->id,
        'question' => 'Tambahan?',
        'options' => ['Ya', 'Tidak'],
        'correct_index' => 0,
    ]));

    expect($videoItem->exists)->toBeTrue()->and($quizItem->exists)->toBeTrue();
});
