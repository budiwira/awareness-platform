<?php

use App\Enums\CourseAssignmentStatus;
use App\Enums\UserRole;
use App\Models\ArticleContent;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseModule;
use App\Models\CourseVersion;
use App\Models\CourseVideoPlaybackSession;
use App\Models\CourseVideoProgress;
use App\Models\LearningItem;
use App\Models\MediaAsset;
use App\Models\Package;
use App\Models\Quiz;
use App\Models\QuizPlacement;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\VideoCaptionTrack;
use App\Models\VideoContent;
use App\Services\CourseAssignmentService;
use App\Services\CourseRetirementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;

function videoRuntimeHttpFixture(bool $locked = false, string $sourceType = 'private', bool $required = true, bool $includeQuiz = false): array
{
    Storage::fake('private');
    $tenant = Tenant::factory()->create();
    $platform = User::factory()->superAdmin()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::User]);
    $package = Package::create([
        'name' => 'Video HTTP', 'slug' => 'video-http-'.uniqid(), 'price_monthly' => 100,
        'max_users' => 100, 'features' => ['training'], 'includes_all_modules' => false,
        'is_active' => true, 'is_free' => false,
    ]);
    $subscription = Subscription::create([
        'tenant_id' => $tenant->id, 'package_id' => $package->id, 'kind' => 'standard',
        'status' => 'active', 'started_at' => now()->subMinute(), 'ends_at' => now()->addDay(),
    ]);
    $course = Course::forceCreate(['code' => 'video-http-'.uniqid(), 'created_by' => $platform->id]);
    $version = CourseVersion::forceCreate([
        'course_id' => $course->id, 'version_number' => 1, 'state' => 'draft', 'title' => 'Video HTTP',
        'learning_objectives' => ['Menonton materi'], 'created_by' => $platform->id,
    ]);
    $module = CourseModule::forceCreate(['course_version_id' => $version->id, 'title' => 'Video', 'position' => 1]);
    $blocker = null;
    if ($locked) {
        $blocker = LearningItem::forceCreate([
            'course_module_id' => $module->id, 'type' => 'article', 'title' => 'Wajib dahulu',
            'position' => 1, 'is_required' => true,
        ]);
        ArticleContent::forceCreate(['learning_item_id' => $blocker->id, 'content_html' => '<p>Wajib</p>']);
    }
    $quizItem = null;
    if ($includeQuiz) {
        DB::transaction(function () use ($module, $version, &$quizItem): void {
            $quizItem = LearningItem::forceCreate([
                'course_module_id' => $module->id, 'type' => 'quiz', 'title' => 'Quiz Wajib',
                'position' => 1, 'is_required' => true,
            ]);
            $quiz = Quiz::forceCreate([
                'training_module_id' => null, 'course_version_id' => $version->id, 'purpose' => null,
                'title' => 'Quiz Course', 'passing_score' => 80, 'duration_minutes' => 10, 'is_active' => true,
            ]);
            QuizPlacement::forceCreate([
                'learning_item_id' => $quizItem->id, 'quiz_id' => $quiz->id,
                'purpose' => 'knowledge_check', 'base_attempt_limit' => 1,
            ]);
        });
    }

    $makeAsset = function (string $kind, string $extension, string $mime, string $content) use ($version, $platform): MediaAsset {
        $key = 'course-media/'.$version->id.'/'.fake()->uuid().'.'.$extension;
        Storage::disk('private')->put($key, $content);

        return MediaAsset::forceCreate([
            'course_version_id' => $version->id, 'kind' => $kind, 'storage_disk' => 'private',
            'storage_key' => $key, 'mime_type' => $mime, 'byte_size' => strlen($content),
            'sha256' => hash('sha256', $content), 'original_filename' => $kind.'.'.$extension, 'created_by' => $platform->id,
        ]);
    };
    $videoBytes = '0123456789abcdefghijklmnopqrstuvwxyz';
    $videoAsset = $makeAsset('video', 'mp4', 'video/mp4', $videoBytes);
    $posterAsset = $makeAsset('poster', 'png', 'image/png', 'poster-bytes');
    $captionAsset = $makeAsset('caption', 'vtt', 'text/vtt', "WEBVTT\n\n00:00.000 --> 00:02.000\nHalo aman.\n");
    $unrelatedAsset = $makeAsset('video', 'mp4', 'video/mp4', 'unrelated-video');
    $item = LearningItem::forceCreate([
        'course_module_id' => $module->id, 'type' => 'video', 'title' => 'Video Privat',
        'position' => ($locked || $includeQuiz) ? 2 : 1, 'is_required' => $required,
    ]);
    VideoContent::forceCreate([
        'learning_item_id' => $item->id, 'source_type' => $sourceType,
        'media_asset_id' => $sourceType === 'private' ? $videoAsset->id : null,
        'external_video_id' => $sourceType === 'youtube' ? 'AbCdEf123' : null,
        'duration_seconds' => 100,
        'poster_media_asset_id' => $sourceType === 'private' ? $posterAsset->id : null,
    ]);
    if ($sourceType === 'private') {
        VideoCaptionTrack::forceCreate([
            'video_learning_item_id' => $item->id, 'language_code' => 'id', 'label' => 'Bahasa Indonesia',
            'source_type' => 'uploaded', 'media_asset_id' => $captionAsset->id, 'is_default' => true,
        ]);
    }
    $version->forceFill(['state' => 'published', 'published_by' => $platform->id, 'published_at' => now()])->save();
    $course->forceFill(['current_published_version_id' => $version->id])->save();
    $assignment = CourseAssignment::forceCreate([
        'tenant_id' => $tenant->id, 'learner_id' => $learner->id,
        'course_id' => $course->id, 'course_version_id' => $version->id,
        'assigned_by' => $admin->id, 'status' => CourseAssignmentStatus::Assigned, 'assigned_at' => now(),
    ]);

    return compact('tenant', 'platform', 'admin', 'learner', 'package', 'subscription', 'course', 'version', 'assignment', 'item', 'blocker', 'quizItem', 'videoAsset', 'posterAsset', 'captionAsset', 'unrelatedAsset', 'videoBytes');
}

test('private Video learner projection is allowlisted and exposes resumable progress without storage internals', function () {
    $fixture = videoRuntimeHttpFixture();
    $response = $this->actingAs($fixture['learner'])
        ->get(route('user.courses.items.show', [$fixture['assignment'], $fixture['item']->id]));

    $response->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('User/Courses/Show')
        ->where('runtime.requested_item.video.source_type', 'private')
        ->where('runtime.requested_item.video.duration_seconds', 100)
        ->where('runtime.requested_item.video.progress.coverage_percent', 0)
        ->where('runtime.requested_item.video.resume_position_seconds', 0)
        ->where('runtime.requested_item.video.telemetry_enabled', true)
        ->where('runtime.requested_item.video.captions.0.language_code', 'id'));
    expect($response->getContent())->not->toContain('storage_key', 'storage_disk', 'sha256', $fixture['videoAsset']->storage_key);
});

test('Video resume deterministically uses the latest server receipt with rewind', function () {
    $fixture = videoRuntimeHttpFixture();
    $base = now()->subMinute();
    foreach ([
        ['id' => '10000000-0000-4000-8000-000000000001', 'position' => 80000, 'received' => $base->copy()->addSeconds(20)],
        ['id' => '10000000-0000-4000-8000-000000000002', 'position' => 42000, 'received' => $base->copy()->addSeconds(30)],
        ['id' => '10000000-0000-4000-8000-000000000003', 'position' => 44000, 'received' => $base->copy()->addSeconds(30)],
    ] as $session) {
        CourseVideoPlaybackSession::forceCreate([
            'id' => $session['id'],
            'tenant_id' => $fixture['tenant']->id,
            'course_assignment_id' => $fixture['assignment']->id,
            'learning_item_id' => $fixture['item']->id,
            'last_position_ms' => $session['position'],
            'last_server_received_at' => $session['received'],
            'expires_at' => now()->addMinutes(5),
        ]);
    }

    $this->actingAs($fixture['learner'])
        ->get(route('user.courses.items.show', [$fixture['assignment'], $fixture['item']->id]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('runtime.requested_item.video.resume_position_seconds', 39));
});

test('Video resume returns zero near the start near the end and after completion', function (int $positionMs, bool $completed) {
    $fixture = videoRuntimeHttpFixture();
    CourseVideoPlaybackSession::forceCreate([
        'tenant_id' => $fixture['tenant']->id,
        'course_assignment_id' => $fixture['assignment']->id,
        'learning_item_id' => $fixture['item']->id,
        'last_position_ms' => $positionMs,
        'last_server_received_at' => now(),
        'expires_at' => now()->addMinutes(5),
    ]);
    if ($completed) {
        CourseVideoProgress::forceCreate([
            'tenant_id' => $fixture['tenant']->id,
            'course_assignment_id' => $fixture['assignment']->id,
            'learning_item_id' => $fixture['item']->id,
            'watched_ranges' => [[0, 90000]],
            'covered_duration_ms' => 90000,
            'completed_at' => now(),
        ]);
    }

    $this->actingAs($fixture['learner'])
        ->get(route('user.courses.items.show', [$fixture['assignment'], $fixture['item']->id]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('runtime.requested_item.video.resume_position_seconds', 0));
})->with([
    'near start' => [5000, false],
    'near end' => [90000, false],
    'completed Video' => [50000, true],
]);

test('fresh recurring assignment never inherits historical Video resume evidence', function () {
    $fixture = videoRuntimeHttpFixture();
    CourseVideoPlaybackSession::forceCreate([
        'tenant_id' => $fixture['tenant']->id,
        'course_assignment_id' => $fixture['assignment']->id,
        'learning_item_id' => $fixture['item']->id,
        'last_position_ms' => 42000,
        'last_server_received_at' => now(),
        'expires_at' => now()->addMinutes(5),
    ]);
    $fixture['assignment']->forceFill([
        'status' => CourseAssignmentStatus::InProgress,
        'started_at' => now()->subHour(),
    ])->save();
    $fixture['assignment']->forceFill([
        'status' => CourseAssignmentStatus::Completed,
        'completed_at' => now(),
    ])->save();
    $fixture['package']->courses()->attach($fixture['course']->id, [
        'created_by' => $fixture['platform']->id,
        'created_at' => now(),
    ]);
    $fresh = app(CourseAssignmentService::class)->create(
        $fixture['admin'],
        $fixture['learner']->id,
        $fixture['course']->id,
    );

    $this->actingAs($fixture['learner'])
        ->get(route('user.courses.items.show', [$fresh, $fixture['item']->id]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('runtime.requested_item.video.resume_position_seconds', 0));

    expect($fixture['assignment']->videoPlaybackSessions()->value('last_position_ms'))->toBe(42000)
        ->and($fresh->videoPlaybackSessions()->count())->toBe(0);
});

test('Video session and event endpoints reject authority fields and accept only server-derived progress', function () {
    $fixture = videoRuntimeHttpFixture();
    $sessionRoute = route('user.courses.items.video.session', [$fixture['assignment'], $fixture['item']->id]);
    $eventRoute = route('user.courses.items.video.events', [$fixture['assignment'], $fixture['item']->id]);

    $this->actingAs($fixture['learner'])->postJson($sessionRoute, ['complete' => true, 'percent' => 90, 'watched' => [[0, 100]]])
        ->assertUnprocessable()->assertJsonValidationErrors(['complete', 'percent', 'watched']);
    $session = $this->postJson($sessionRoute)->assertCreated()
        ->assertJsonStructure(['session_id', 'expires_at', 'heartbeat_seconds']);
    $payload = [
        'session_id' => $session->json('session_id'), 'sequence' => 1,
        'from_seconds' => 0, 'to_seconds' => 0, 'client_elapsed_ms' => 0, 'player_state' => 'playing',
    ];
    $this->postJson($eventRoute, [...$payload, 'watched' => [[0, 100000]], 'percent' => 100, 'complete' => true])
        ->assertUnprocessable()->assertJsonValidationErrors(['watched', 'percent', 'complete']);
    $this->postJson($eventRoute, $payload)->assertOk()
        ->assertJson(['accepted' => true, 'credited' => false, 'covered_duration_ms' => 0, 'completed' => false]);
    $this->postJson($eventRoute, [...$payload, 'sequence' => 2, 'from_seconds' => -1])
        ->assertUnprocessable()->assertJsonValidationErrors('from_seconds');
    expect($fixture['assignment']->fresh()->status)->toBe(CourseAssignmentStatus::Assigned);
});

test('Video endpoints deny locked cross-tenant wrong-role external and expired-subscription requests', function () {
    $locked = videoRuntimeHttpFixture(locked: true);
    $this->actingAs($locked['learner'])->postJson(route('user.courses.items.video.session', [$locked['assignment'], $locked['item']->id]))->assertForbidden();
    $this->postJson(route('user.courses.items.video.session', [$locked['assignment'], $locked['blocker']->id]))->assertUnprocessable();

    $withQuiz = videoRuntimeHttpFixture(includeQuiz: true);
    $this->actingAs($withQuiz['learner'])->postJson(route('user.courses.items.video.session', [$withQuiz['assignment'], $withQuiz['quizItem']->id]))->assertUnprocessable();

    $external = videoRuntimeHttpFixture(sourceType: 'youtube', required: false);
    $this->actingAs($external['learner'])->postJson(route('user.courses.items.video.session', [$external['assignment'], $external['item']->id]))->assertUnprocessable();

    $fixture = videoRuntimeHttpFixture();
    $foreign = videoRuntimeHttpFixture();
    $route = route('user.courses.items.video.session', [$fixture['assignment'], $fixture['item']->id]);
    $this->actingAs($foreign['learner'])->postJson($route)->assertForbidden();
    $this->actingAs($fixture['admin'])->postJson($route)->assertForbidden();
    $fixture['subscription']->update(['ends_at' => now()]);
    $this->actingAs($fixture['learner'])->postJson($route)->assertForbidden();

    $cancelled = videoRuntimeHttpFixture();
    app(CourseAssignmentService::class)->cancel($cancelled['admin'], $cancelled['assignment'], 'Program dihentikan.');
    $this->actingAs($cancelled['learner'])->postJson(route('user.courses.items.video.session', [$cancelled['assignment'], $cancelled['item']->id]))->assertForbidden();
});

test('private Video media supports authorized GET HEAD and byte ranges without exposing storage paths', function () {
    $fixture = videoRuntimeHttpFixture();
    $url = route('course-media.show', $fixture['videoAsset']);

    $partial = $this->actingAs($fixture['learner'])->withHeader('Range', 'bytes=2-5')->get($url);
    $partial->assertStatus(206)
        ->assertHeader('Accept-Ranges', 'bytes')
        ->assertHeader('Content-Range', 'bytes 2-5/'.strlen($fixture['videoBytes']))
        ->assertHeader('Content-Length', '4')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($partial->streamedContent())->toBe('2345')
        ->and($partial->headers->get('Cache-Control'))->toContain('private', 'no-store')
        ->and($partial->headers->all())->not->toContain($fixture['videoAsset']->storage_key);

    $this->actingAs($fixture['learner'])->call('HEAD', $url)
        ->assertOk()->assertHeader('Content-Length', (string) strlen($fixture['videoBytes']));
    $this->withHeader('Range', 'bytes=999-1000')->get($url)
        ->assertStatus(416)->assertHeader('Content-Range', 'bytes */'.strlen($fixture['videoBytes']));
});

test('existing learner retains private Video access and playback after retirement', function () {
    $fixture = videoRuntimeHttpFixture();
    app(CourseRetirementService::class)->retire($fixture['platform'], $fixture['course'], 'Video tetap tersedia bagi learner terdaftar.');

    $this->actingAs($fixture['learner'])
        ->get(route('course-media.show', $fixture['videoAsset']))
        ->assertOk();
    $session = $this->postJson(route('user.courses.items.video.session', [$fixture['assignment'], $fixture['item']->id]))
        ->assertCreated()
        ->json('session_id');
    $this->postJson(route('user.courses.items.video.events', [$fixture['assignment'], $fixture['item']->id]), [
        'session_id' => $session,
        'sequence' => 1,
        'from_seconds' => 0,
        'to_seconds' => 0,
        'client_elapsed_ms' => 0,
        'player_state' => 'playing',
    ])->assertOk()->assertJsonPath('accepted', true);

    expect($fixture['assignment']->fresh()->videoPlaybackSessions()->count())->toBe(1)
        ->and($fixture['videoAsset']->fresh()->exists)->toBeTrue()
        ->and($fixture['version']->fresh()->mediaAssets()->count())->toBe(4)
        ->and($fixture['course']->fresh()->retired_at)->not->toBeNull();
});

test('poster and WebVTT require exact accessible Video ancestry while unrelated same-version media is denied', function () {
    $fixture = videoRuntimeHttpFixture();
    $this->actingAs($fixture['learner'])->get(route('course-media.show', $fixture['posterAsset']))
        ->assertOk()->assertHeader('Content-Type', 'image/png');
    $caption = $this->get(route('course-media.show', $fixture['captionAsset']));
    $caption->assertOk();
    expect($caption->headers->get('Content-Type'))->toStartWith('text/vtt')
        ->and($caption->streamedContent())->toStartWith('WEBVTT');
    $this->get(route('course-media.show', $fixture['unrelatedAsset']))->assertForbidden();

    $locked = videoRuntimeHttpFixture(locked: true);
    $this->actingAs($locked['learner'])->get(route('course-media.show', $locked['videoAsset']))->assertForbidden();
});

test('media reads create neither playback sessions nor progress and subscription reactivation resumes access', function () {
    $fixture = videoRuntimeHttpFixture();
    $url = route('course-media.show', $fixture['videoAsset']);
    $this->actingAs($fixture['learner'])->get($url)->assertOk();
    expect($fixture['assignment']->videoPlaybackSessions()->count())->toBe(0)
        ->and($fixture['assignment']->videoProgress()->count())->toBe(0)
        ->and($fixture['assignment']->fresh()->status)->toBe(CourseAssignmentStatus::Assigned);

    $fixture['subscription']->update(['ends_at' => now()]);
    $this->get($url)->assertForbidden();
    $fixture['subscription']->update(['ends_at' => now()->addDay()]);
    $this->get($url)->assertOk();
    $fixture['package']->courses()->detach();
    $this->get($url)->assertOk();
});

test('optional external Video projection exposes only safe provider identity and never authoritative telemetry', function () {
    $fixture = videoRuntimeHttpFixture(sourceType: 'youtube', required: false);
    $response = $this->actingAs($fixture['learner'])
        ->get(route('user.courses.items.show', [$fixture['assignment'], $fixture['item']->id]));

    $response->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('runtime.requested_item.required', false)
        ->where('runtime.requested_item.video.source_type', 'youtube')
        ->where('runtime.requested_item.video.external_video_id', 'AbCdEf123')
        ->where('runtime.requested_item.video.media_url', null)
        ->where('runtime.requested_item.video.telemetry_enabled', false));
    expect($response->getContent())->not->toContain('storage_key', 'watched_ranges');
});

test('Video progress endpoint is rate limited per learner assignment item and session', function () {
    $fixture = videoRuntimeHttpFixture();
    $session = $this->actingAs($fixture['learner'])
        ->postJson(route('user.courses.items.video.session', [$fixture['assignment'], $fixture['item']->id]))
        ->json('session_id');
    $route = route('user.courses.items.video.events', [$fixture['assignment'], $fixture['item']->id]);
    $payload = ['session_id' => $session, 'sequence' => 1, 'from_seconds' => 0, 'to_seconds' => 0, 'client_elapsed_ms' => 0, 'player_state' => 'playing'];

    for ($attempt = 1; $attempt <= 30; $attempt++) {
        $this->postJson($route, $payload)->assertOk();
    }
    $this->postJson($route, $payload)->assertTooManyRequests();
});

test('E2E Video completion helper is not registered in the testing environment', function () {
    expect(app()->environment())->toBe('testing')
        ->and(Route::has('user.courses.items.video.e2e-complete'))->toBeFalse();

    $this->post('/me/courses/1/items/1/video/e2e-complete')->assertNotFound();
});
