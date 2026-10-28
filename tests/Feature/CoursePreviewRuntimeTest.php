<?php

use App\Enums\UserRole;
use App\Models\ArticleContent;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\CourseCaseStudyContent;
use App\Models\CourseCaseStudyDecision;
use App\Models\CourseCaseStudyOption;
use App\Models\CourseCaseStudyScene;
use App\Models\CourseCaseStudySubmission;
use App\Models\CourseCertificate;
use App\Models\CourseItemCompletion;
use App\Models\CourseModule;
use App\Models\CourseQuizAttemptGrant;
use App\Models\CourseVersion;
use App\Models\CourseVideoPlaybackSession;
use App\Models\CourseVideoProgress;
use App\Models\LearningItem;
use App\Models\MediaAsset;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\QuizPlacement;
use App\Models\QuizQuestion;
use App\Models\User;
use App\Models\VideoContent;
use App\Services\CoursePreviewTokenService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;

function coursePreviewFixture(string $state = 'draft'): array
{
    Storage::fake('private');
    $platform = User::factory()->superAdmin()->create();
    $course = Course::forceCreate(['code' => 'preview-'.uniqid(), 'created_by' => $platform->id]);
    $version = CourseVersion::forceCreate([
        'course_id' => $course->id,
        'version_number' => 1,
        'state' => 'draft',
        'title' => 'Preview Aman',
        'description' => 'Course untuk Preview tanpa persistence.',
        'learning_objectives' => ['Mengenali risiko'],
        'estimated_duration_minutes' => 15,
        'created_by' => $platform->id,
        'published_by' => null,
        'published_at' => null,
    ]);
    $course->forceFill([
        'current_draft_version_id' => $version->id,
        'current_published_version_id' => null,
    ])->save();
    $module = CourseModule::forceCreate(['course_version_id' => $version->id, 'title' => 'Fondasi', 'position' => 1]);
    $article = LearningItem::forceCreate(['course_module_id' => $module->id, 'type' => 'article', 'title' => 'Kenali Risiko', 'position' => 1, 'is_required' => true]);
    ArticleContent::forceCreate(['learning_item_id' => $article->id, 'content_html' => '<p>Konten aman.</p><script>alert(1)</script>']);
    $optional = LearningItem::forceCreate(['course_module_id' => $module->id, 'type' => 'article', 'title' => 'Bacaan Opsional', 'position' => 2, 'is_required' => false]);
    ArticleContent::forceCreate(['learning_item_id' => $optional->id, 'content_html' => '<p>Opsional.</p>']);

    $videoAsset = MediaAsset::forceCreate([
        'course_version_id' => $version->id,
        'kind' => 'video',
        'storage_disk' => 'private',
        'storage_key' => 'course-media/'.$version->id.'/'.fake()->uuid().'.mp4',
        'mime_type' => 'video/mp4',
        'byte_size' => 10,
        'sha256' => hash('sha256', '0123456789'),
        'original_filename' => 'preview.mp4',
        'created_by' => $platform->id,
    ]);
    Storage::disk('private')->put($videoAsset->storage_key, '0123456789');
    $video = LearningItem::forceCreate(['course_module_id' => $module->id, 'type' => 'video', 'title' => 'Respons Aman', 'position' => 3, 'is_required' => true]);
    VideoContent::forceCreate(['learning_item_id' => $video->id, 'source_type' => 'private', 'media_asset_id' => $videoAsset->id, 'duration_seconds' => 10]);

    $quizItem = LearningItem::forceCreate(['course_module_id' => $module->id, 'type' => 'quiz', 'title' => 'Quiz Akhir', 'position' => 4, 'is_required' => true]);
    $quiz = Quiz::forceCreate(['training_module_id' => null, 'course_version_id' => $version->id, 'title' => 'Quiz Preview', 'purpose' => null, 'passing_score' => 100, 'duration_minutes' => 10, 'is_active' => true]);
    QuizPlacement::forceCreate(['learning_item_id' => $quizItem->id, 'quiz_id' => $quiz->id, 'purpose' => 'knowledge_check', 'base_attempt_limit' => 2]);
    $question = QuizQuestion::forceCreate(['quiz_id' => $quiz->id, 'position' => 1, 'question' => 'Tindakan aman?', 'options' => ['Klik segera', 'Verifikasi dan laporkan'], 'correct_index' => 1, 'explanation' => 'Selalu verifikasi sumber.']);

    if ($state === 'published') {
        $version->forceFill(['state' => 'published', 'published_by' => $platform->id, 'published_at' => now()])->save();
        $course->forceFill(['current_draft_version_id' => null, 'current_published_version_id' => $version->id])->save();
    }

    return compact('platform', 'course', 'version', 'module', 'article', 'optional', 'video', 'videoAsset', 'quizItem', 'quiz', 'question');
}

function previewRuntimeCounts(): array
{
    return [
        'assignments' => DB::table('course_assignments')->count(),
        'completions' => CourseItemCompletion::count(),
        'video_progress' => CourseVideoProgress::count(),
        'video_sessions' => CourseVideoPlaybackSession::count(),
        'quiz_attempts' => QuizAttempt::whereNotNull('course_assignment_id')->count(),
        'case_submissions' => CourseCaseStudySubmission::count(),
        'case_decisions' => CourseCaseStudyDecision::count(),
        'grants' => CourseQuizAttemptGrant::count(),
        'certificates' => CourseCertificate::count(),
        'learner_audits' => AuditLog::whereIn('action', [
            'course.assignment_created',
            'course.quiz_started',
            'course.quiz_submitted',
            'course.quiz_needs_attention',
            'course.completed',
            'course.certificate_issued',
            'course.quiz_extra_attempt_granted',
            'course.case_study_submitted',
        ])->count(),
    ];
}

function coursePreviewCaseFixture(): array
{
    $platform = User::factory()->superAdmin()->create();
    $course = Course::forceCreate(['code' => 'preview-case-'.uniqid(), 'created_by' => $platform->id]);
    $version = CourseVersion::forceCreate([
        'course_id' => $course->id, 'version_number' => 1, 'state' => 'draft', 'title' => 'Preview Case Study',
        'description' => 'Latihan keputusan tanpa persistence.', 'learning_objectives' => ['Memilih respons aman'],
        'estimated_duration_minutes' => 10, 'created_by' => $platform->id,
    ]);
    $course->forceFill(['current_draft_version_id' => $version->id])->save();
    $module = CourseModule::forceCreate(['course_version_id' => $version->id, 'title' => 'Keputusan', 'position' => 1]);
    $item = LearningItem::forceCreate(['course_module_id' => $module->id, 'type' => 'case_study', 'title' => 'Respons Insiden', 'position' => 1, 'is_required' => true]);
    CourseCaseStudyContent::forceCreate(['learning_item_id' => $item->id, 'instructions' => 'Pilih satu respons per adegan.']);
    $scene = CourseCaseStudyScene::forceCreate(['learning_item_id' => $item->id, 'position' => 1, 'situation' => 'Email mendesak meminta kredensial.']);
    $best = CourseCaseStudyOption::forceCreate(['scene_id' => $scene->id, 'position' => 1, 'option_text' => 'Laporkan melalui kanal resmi.', 'quality' => 'best', 'feedback' => 'Tindakan paling aman.']);
    $poor = CourseCaseStudyOption::forceCreate(['scene_id' => $scene->id, 'position' => 2, 'option_text' => 'Kirim kredensial.', 'quality' => 'poor', 'feedback' => 'Kredensial tidak boleh dibagikan.']);

    return compact('platform', 'course', 'version', 'module', 'item', 'scene', 'best', 'poor');
}

function previewCorrectDisplayedIndex(array $active, QuizQuestion $question): int
{
    return array_search($question->correct_index, $active['option_orders'][(string) $question->id], true);
}

test('Platform Admin completes Article Video Quiz and Preview completion with zero learner persistence or audit', function () {
    $fixture = coursePreviewFixture();
    $before = previewRuntimeCounts();
    $base = [$fixture['course'], $fixture['version']->id];
    $show = $this->actingAs($fixture['platform'])->get(route('platform.courses.preview.show', $base));
    $show->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('Platform/Courses/Preview')
        ->where('runtime.preview.version_state', 'draft')
        ->where('runtime.progress.required_completed', 0)
        ->where('runtime.modules.0.items.0.accessible', true)
        ->where('runtime.modules.0.items.2.locked', true));
    $token = $show->inertiaProps('preview_state');

    $article = $this->postJson(route('platform.courses.preview.article.complete', [...$base, $fixture['article']->id]), ['preview_state' => $token])->assertOk();
    $token = $article->json('preview_state');
    expect($article->json('runtime.requested_item.content_html'))->toBe('<p>Konten aman.</p>')
        ->and($article->json('runtime.modules.0.items.2.accessible'))->toBeTrue();

    $videoView = $this->postJson(route('platform.courses.preview.view', $base), ['preview_state' => $token, 'item_id' => $fixture['video']->id])->assertOk();
    $token = $videoView->json('preview_state');
    expect($videoView->json('runtime.requested_item.video.media_url'))->toContain('/course-media/'.$fixture['videoAsset']->id)
        ->and($videoView->json('runtime.requested_item.video'))->not->toHaveKey('resume_position_seconds');
    $session = $this->postJson(route('platform.courses.preview.video.session', [...$base, $fixture['video']->id]), ['preview_state' => $token])->assertCreated();
    $token = $session->json('preview_state');
    $eventRoute = route('platform.courses.preview.video.events', [...$base, $fixture['video']->id]);
    $anchor = ['preview_state' => $token, 'session_id' => $session->json('session_id'), 'sequence' => 1, 'from_seconds' => 0, 'to_seconds' => 0, 'client_elapsed_ms' => 0, 'player_state' => 'playing'];
    $first = $this->postJson($eventRoute, $anchor)->assertOk();
    $this->travel(9)->seconds();
    $videoDone = $this->postJson($eventRoute, [...$anchor, 'preview_state' => $first->json('preview_state'), 'sequence' => 2, 'to_seconds' => 9, 'client_elapsed_ms' => 9000, 'player_state' => 'ended'])->assertOk();
    expect($videoDone->json('completed'))->toBeTrue()->and($videoDone->json('coverage_percent'))->toBe(90);
    $token = $videoDone->json('preview_state');

    $quizView = $this->postJson(route('platform.courses.preview.view', $base), ['preview_state' => $token, 'item_id' => $fixture['quizItem']->id])->assertOk();
    $token = $quizView->json('preview_state');
    $startRoute = route('platform.courses.preview.quiz.start', [...$base, $fixture['quizItem']->id]);
    $submitRoute = route('platform.courses.preview.quiz.submit', [...$base, $fixture['quizItem']->id]);
    $attempt = $this->postJson($startRoute, ['preview_state' => $token])->assertCreated();
    expect(json_encode($attempt->json()))->not->toContain('correct_index', 'explanation');
    $token = $attempt->json('preview_state');
    $decoded = app(CoursePreviewTokenService::class)->decrypt($token, $fixture['platform'], $fixture['course'], $fixture['version']);
    $active = $decoded['quizzes'][(string) $fixture['quizItem']->id]['active'];
    $correctIndex = previewCorrectDisplayedIndex($active, $fixture['question']);
    $failed = $this->postJson($submitRoute, ['preview_state' => $token, 'answers' => [$fixture['question']->id => $correctIndex === 0 ? 1 : 0]])->assertOk();
    expect($failed->json('passed'))->toBeFalse()->and(json_encode($failed->json()))->not->toContain('correct_index', 'explanation');
    $token = $failed->json('preview_state');
    $this->postJson(route('platform.courses.preview.quiz.review', [...$base, $fixture['quizItem']->id]), ['preview_state' => $token])->assertForbidden();

    $retry = $this->postJson($startRoute, ['preview_state' => $token])->assertCreated();
    $token = $retry->json('preview_state');
    $decoded = app(CoursePreviewTokenService::class)->decrypt($token, $fixture['platform'], $fixture['course'], $fixture['version']);
    $active = $decoded['quizzes'][(string) $fixture['quizItem']->id]['active'];
    $correctIndex = previewCorrectDisplayedIndex($active, $fixture['question']);
    $passed = $this->postJson($submitRoute, ['preview_state' => $token, 'answers' => [$fixture['question']->id => $correctIndex]])->assertOk();
    expect($passed->json('passed'))->toBeTrue();
    $token = $passed->json('preview_state');
    $passedState = app(CoursePreviewTokenService::class)->decrypt($token, $fixture['platform'], $fixture['course'], $fixture['version']);
    expect(json_encode($passedState))->not->toContain('correct_index', 'explanation');
    $review = $this->postJson(route('platform.courses.preview.quiz.review', [...$base, $fixture['quizItem']->id]), ['preview_state' => $token])->assertOk();
    expect($review->json('questions.0'))->toHaveKeys(['correct_index', 'correct', 'explanation']);

    $complete = $this->postJson(route('platform.courses.preview.view', $base), ['preview_state' => $token])->assertOk();
    expect($complete->json('runtime.required_complete'))->toBeTrue()
        ->and($complete->json('runtime.progress.optional_completed'))->toBe(0);
    $reset = $this->postJson(route('platform.courses.preview.reset', $base), ['preview_state' => $complete->json('preview_state')])->assertOk();
    expect($reset->json('runtime.required_complete'))->toBeFalse()
        ->and($reset->json('runtime.progress.required_completed'))->toBe(0)
        ->and(previewRuntimeCounts())->toBe($before);
});

test('Case Study Preview hides answer metadata before submit then returns immutable educational review with zero persistence', function () {
    $fixture = coursePreviewCaseFixture();
    $before = previewRuntimeCounts();
    $base = [$fixture['course'], $fixture['version']->id];
    $show = $this->actingAs($fixture['platform'])->get(route('platform.courses.preview.show', $base))->assertOk();
    $view = $this->postJson(route('platform.courses.preview.view', $base), [
        'preview_state' => $show->inertiaProps('preview_state'),
        'item_id' => $fixture['item']->id,
    ])->assertOk();
    expect($view->json('runtime.requested_item.case_study.state'))->toBe('ready')
        ->and(json_encode($view->json('runtime.requested_item.case_study')))->not->toContain('quality', 'feedback', 'best', 'score');

    $submitRoute = route('platform.courses.preview.case-study.submit', [...$base, $fixture['item']->id]);
    $submitted = $this->postJson($submitRoute, [
        'preview_state' => $view->json('preview_state'),
        'decisions' => [['scene_id' => $fixture['scene']->id, 'selected_option_id' => $fixture['poor']->id]],
    ])->assertOk();
    expect($submitted->json('runtime.requested_item.case_study.state'))->toBe('completed')
        ->and($submitted->json('runtime.requested_item.case_study.score'))->toBe(0)
        ->and($submitted->json('runtime.requested_item.case_study.scenes.0.options.0.best'))->toBeTrue()
        ->and($submitted->json('runtime.requested_item.case_study.scenes.0.options.1.selected'))->toBeTrue()
        ->and($submitted->json('runtime.required_complete'))->toBeTrue();

    $replayed = $this->postJson($submitRoute, [
        'preview_state' => $submitted->json('preview_state'),
        'decisions' => [['scene_id' => $fixture['scene']->id, 'selected_option_id' => $fixture['best']->id]],
    ])->assertOk();
    expect($replayed->json('runtime.requested_item.case_study.score'))->toBe(0)
        ->and($replayed->json('runtime.requested_item.case_study.scenes.0.selected_option_id'))->toBe($fixture['poor']->id);

    $this->postJson($submitRoute, [
        'preview_state' => $replayed->json('preview_state'),
        'decisions' => [['scene_id' => $fixture['scene']->id, 'selected_option_id' => $fixture['poor']->id]],
        'score' => 100,
    ])->assertUnprocessable()->assertJsonValidationErrors('score');

    $reset = $this->postJson(route('platform.courses.preview.reset', $base), ['preview_state' => $replayed->json('preview_state')])->assertOk();
    expect($reset->json('runtime.required_complete'))->toBeFalse()
        ->and(previewRuntimeCounts())->toBe($before);
});

test('Preview token fails closed for missing malformed tampered expired foreign bound format and oversized state', function () {
    $fixture = coursePreviewFixture();
    $base = [$fixture['course'], $fixture['version']->id];
    $token = $this->actingAs($fixture['platform'])->get(route('platform.courses.preview.show', $base))->inertiaProps('preview_state');
    $route = route('platform.courses.preview.view', $base);

    $this->postJson($route, [])->assertUnprocessable()->assertJsonValidationErrors('preview_state');
    foreach (['invalid', base64_encode(random_bytes(30)), substr($token, 0, -2).'xx'] as $invalid) {
        $this->postJson($route, ['preview_state' => $invalid])->assertUnprocessable()->assertJsonValidationErrors('preview_state');
    }
    $otherAdmin = User::factory()->superAdmin()->create();
    $this->actingAs($otherAdmin)->postJson($route, ['preview_state' => $token])->assertUnprocessable();
    $other = coursePreviewFixture();
    $this->actingAs($fixture['platform'])->postJson(route('platform.courses.preview.view', [$other['course'], $other['version']->id]), ['preview_state' => $token])->assertUnprocessable();

    $badState = app(CoursePreviewTokenService::class)->decrypt($token, $fixture['platform'], $fixture['course'], $fixture['version']);
    $badState['format'] = 999;
    $this->postJson($route, ['preview_state' => Crypt::encryptString(json_encode($badState))])->assertUnprocessable();
    $foreignItemState = app(CoursePreviewTokenService::class)->decrypt($token, $fixture['platform'], $fixture['course'], $fixture['version']);
    $foreignItemState['videos']['999999'] = [
        'session_id' => fake()->uuid(), 'sequence' => 0, 'last_position_ms' => null,
        'last_client_elapsed_ms' => null, 'last_server_at' => null, 'expires_at' => now()->addMinute()->timestamp, 'ranges' => [],
    ];
    $this->postJson($route, ['preview_state' => Crypt::encryptString(json_encode($foreignItemState))])->assertUnprocessable();
    $stringIdState = app(CoursePreviewTokenService::class)->decrypt($token, $fixture['platform'], $fixture['course'], $fixture['version']);
    $stringIdState['completed_item_ids'] = [(string) $fixture['article']->id];
    $this->postJson($route, ['preview_state' => Crypt::encryptString(json_encode($stringIdState))])->assertUnprocessable();
    $answerKeyState = app(CoursePreviewTokenService::class)->decrypt($token, $fixture['platform'], $fixture['course'], $fixture['version']);
    $answerKeyState['correct_index'] = 1;
    $this->postJson($route, ['preview_state' => Crypt::encryptString(json_encode($answerKeyState))])->assertUnprocessable();
    $foreignCaseState = app(CoursePreviewTokenService::class)->decrypt($token, $fixture['platform'], $fixture['course'], $fixture['version']);
    $foreignCaseState['case_studies'][(string) $fixture['article']->id] = [
        'score' => 100,
        'submitted_at' => now()->timestamp,
        'decisions' => [['scene_id' => 999999, 'selected_option_id' => 999999]],
    ];
    $foreignCaseState['completed_item_ids'] = [$fixture['article']->id];
    $this->postJson($route, ['preview_state' => Crypt::encryptString(json_encode($foreignCaseState))])->assertUnprocessable();
    $this->postJson($route, ['preview_state' => str_repeat('x', (int) config('course_preview.max_token_bytes') + 1)])->assertUnprocessable();
    $this->travel((int) config('course_preview.ttl_minutes') + 1)->minutes();
    $this->postJson($route, ['preview_state' => $token])->assertUnprocessable();
});

test('Preview authorizes only active Platform Admin and isolates exact current draft and published versions', function () {
    $draft = coursePreviewFixture();
    $tenantAdmin = User::factory()->tenantAdmin()->create();
    $learner = User::factory()->create(['role' => UserRole::User]);
    foreach ([$tenantAdmin, $learner] as $actor) {
        $this->actingAs($actor)->get(route('platform.courses.preview.show', [$draft['course'], $draft['version']->id]))->assertForbidden();
    }
    $inactive = User::factory()->superAdmin()->create(['is_active' => false]);
    $this->actingAs($inactive)->get(route('platform.courses.preview.show', [$draft['course'], $draft['version']->id]))->assertForbidden();

    $published = $draft['version'];
    $published->forceFill(['state' => 'published', 'published_by' => $draft['platform']->id, 'published_at' => now()])->save();
    $newDraft = CourseVersion::forceCreate([
        'course_id' => $draft['course']->id, 'version_number' => 2, 'state' => 'draft', 'title' => 'Draft v2',
        'learning_objectives' => [], 'created_by' => $draft['platform']->id,
    ]);
    $draftModule = CourseModule::forceCreate(['course_version_id' => $newDraft->id, 'title' => 'Draft', 'position' => 1]);
    $draftItem = LearningItem::forceCreate(['course_module_id' => $draftModule->id, 'type' => 'article', 'title' => 'Only Draft', 'position' => 1, 'is_required' => true]);
    ArticleContent::forceCreate(['learning_item_id' => $draftItem->id, 'content_html' => '<p>Draft only.</p>']);
    $draft['course']->forceFill(['current_draft_version_id' => $newDraft->id, 'current_published_version_id' => $published->id])->save();

    $draftResponse = $this->actingAs($draft['platform'])->get(route('platform.courses.preview.show', [$draft['course'], $newDraft->id]))->assertOk();
    $publishedResponse = $this->get(route('platform.courses.preview.show', [$draft['course'], $published->id]))->assertOk();
    expect($draftResponse->getContent())->toContain('Only Draft')->not->toContain('Kenali Risiko')
        ->and($publishedResponse->getContent())->toContain('Kenali Risiko')->not->toContain('Only Draft');
    $draftToken = $draftResponse->inertiaProps('preview_state');
    $this->postJson(route('platform.courses.preview.view', [$draft['course'], $published->id]), ['preview_state' => $draftToken])->assertUnprocessable();
    $this->postJson(route('platform.courses.preview.view', [$draft['course'], $newDraft->id]), ['preview_state' => $draftToken, 'item_id' => $draft['article']->id])->assertNotFound();

    $draft['course']->forceFill(['current_draft_version_id' => null])->save();
    $this->get(route('platform.courses.preview.show', [$draft['course'], $newDraft->id]))->assertNotFound();
});

test('Preview Video and Quiz reject client authority aliases and required exhaustion is ephemeral Needs Attention', function () {
    $fixture = coursePreviewFixture();
    $base = [$fixture['course'], $fixture['version']->id];
    $token = $this->actingAs($fixture['platform'])->get(route('platform.courses.preview.show', $base))->inertiaProps('preview_state');
    $token = $this->postJson(route('platform.courses.preview.article.complete', [...$base, $fixture['article']->id]), ['preview_state' => $token])->json('preview_state');
    $this->postJson(route('platform.courses.preview.video.session', [...$base, $fixture['video']->id]), ['preview_state' => $token, 'complete' => true, 'percent' => 100, 'watched' => [[0, 10]]])
        ->assertUnprocessable()->assertJsonValidationErrors(['complete', 'percent', 'watched']);
    $this->postJson(route('platform.courses.preview.quiz.start', [...$base, $fixture['quizItem']->id]), ['preview_state' => $token, 'score' => 100, 'passed' => true, 'attempt_number' => 99])
        ->assertUnprocessable()->assertJsonValidationErrors(['score', 'passed', 'attempt_number']);
});
