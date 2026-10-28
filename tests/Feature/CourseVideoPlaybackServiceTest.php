<?php

use App\Enums\CourseAssignmentStatus;
use App\Enums\UserRole;
use App\Models\ArticleContent;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseModule;
use App\Models\CourseVersion;
use App\Models\LearningItem;
use App\Models\MediaAsset;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\VideoContent;
use App\Services\CourseAssignmentService;
use App\Services\CourseSequentialAccessService;
use App\Services\CourseVideoPlaybackService;
use Carbon\CarbonImmutable;
use Symfony\Component\HttpKernel\Exception\HttpException;

function videoPlaybackFixture(bool $locked = false, string $sourceType = 'private', bool $required = true): array
{
    $platform = User::factory()->superAdmin()->create();
    $tenant = Tenant::factory()->create();
    $admin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::TenantAdmin]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::User]);
    $package = Package::create([
        'name' => 'Video Runtime', 'slug' => 'video-runtime-'.uniqid(), 'price_monthly' => 100,
        'max_users' => 100, 'features' => ['training'], 'includes_all_modules' => false,
        'is_active' => true, 'is_free' => false,
    ]);
    $subscription = Subscription::create([
        'tenant_id' => $tenant->id, 'package_id' => $package->id,
        'kind' => 'standard', 'status' => 'active', 'started_at' => now()->subMinute(), 'ends_at' => now()->addDay(),
    ]);
    $course = Course::forceCreate(['code' => 'playback-'.uniqid(), 'created_by' => $platform->id]);
    $version = CourseVersion::forceCreate([
        'course_id' => $course->id, 'version_number' => 1, 'state' => 'draft', 'title' => 'Video Runtime',
        'learning_objectives' => [], 'created_by' => $platform->id,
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
    $asset = MediaAsset::forceCreate([
        'course_version_id' => $version->id, 'kind' => 'video', 'storage_disk' => 'private',
        'storage_key' => 'course-media/'.$version->id.'/'.fake()->uuid().'.mp4', 'mime_type' => 'video/mp4',
        'byte_size' => 100, 'sha256' => str_repeat('a', 64), 'original_filename' => 'video.mp4', 'created_by' => $platform->id,
    ]);
    $item = LearningItem::forceCreate([
        'course_module_id' => $module->id, 'type' => 'video', 'title' => 'Video Aman',
        'position' => $locked ? 2 : 1, 'is_required' => $required,
    ]);
    VideoContent::forceCreate([
        'learning_item_id' => $item->id, 'source_type' => $sourceType,
        'media_asset_id' => $sourceType === 'private' ? $asset->id : null,
        'external_video_id' => $sourceType === 'youtube' ? 'AbCdEf123' : null,
        'duration_seconds' => 100,
    ]);
    $followingRequired = null;
    if (! $required) {
        $followingRequired = LearningItem::forceCreate([
            'course_module_id' => $module->id, 'type' => 'article', 'title' => 'Article wajib',
            'position' => 2, 'is_required' => true,
        ]);
        ArticleContent::forceCreate(['learning_item_id' => $followingRequired->id, 'content_html' => '<p>Wajib</p>']);
    }
    $version->forceFill(['state' => 'published', 'published_by' => $platform->id, 'published_at' => now()])->save();
    $course->forceFill(['current_published_version_id' => $version->id])->save();
    $package->courses()->attach($course->id, ['created_by' => $platform->id, 'created_at' => now()]);
    $assignment = CourseAssignment::forceCreate([
        'tenant_id' => $tenant->id, 'learner_id' => $learner->id,
        'course_id' => $course->id, 'course_version_id' => $version->id,
        'assigned_by' => $admin->id, 'status' => CourseAssignmentStatus::Assigned, 'assigned_at' => now(),
    ]);

    return compact('tenant', 'admin', 'learner', 'package', 'subscription', 'course', 'assignment', 'item', 'blocker', 'followingRequired');
}

/** @return array{sequence: int, from_seconds: float, to_seconds: float, client_elapsed_ms: int, player_state: string} */
function playbackEvent(int $sequence, float $from, float $to, int $elapsed, string $state = 'playing'): array
{
    return ['sequence' => $sequence, 'from_seconds' => $from, 'to_seconds' => $to, 'client_elapsed_ms' => $elapsed, 'player_state' => $state];
}

test('creating a private Video playback session is read-only until contiguous playback is credited', function () {
    $fixture = videoPlaybackFixture();
    $service = app(CourseVideoPlaybackService::class);
    $session = $service->createSession($fixture['learner'], $fixture['assignment'], $fixture['item']->id);

    expect($session->id)->toBeUuid()
        ->and($session->is_credit_authoritative)->toBeTrue()
        ->and($fixture['assignment']->fresh()->status)->toBe(CourseAssignmentStatus::Assigned)
        ->and($fixture['assignment']->videoProgress()->exists())->toBeFalse()
        ->and($session->expires_at->isFuture())->toBeTrue()
        ->and($session->fresh()->expires_at->isFuture())->toBeTrue();

    $anchor = $service->recordEvent($fixture['learner'], $fixture['assignment'], $fixture['item']->id, $session->id, playbackEvent(1, 0, 0, 0));
    expect($anchor)->toMatchArray(['accepted' => true, 'credited' => false, 'covered_duration_ms' => 0]);

    $this->travel(10)->seconds();
    $credited = $service->recordEvent($fixture['learner'], $fixture['assignment'], $fixture['item']->id, $session->id, playbackEvent(2, 0, 10, 10000));
    expect($credited)->toMatchArray(['accepted' => true, 'credited' => true, 'covered_duration_ms' => 10000, 'coverage_percent' => 10.0, 'completed' => false])
        ->and($fixture['assignment']->fresh()->status)->toBe(CourseAssignmentStatus::InProgress)
        ->and($fixture['assignment']->fresh()->started_at)->not->toBeNull();
});

test('a new Video session atomically takes over progress credit without blocking stale playback', function () {
    $fixture = videoPlaybackFixture();
    $service = app(CourseVideoPlaybackService::class);
    $first = $service->createSession($fixture['learner'], $fixture['assignment'], $fixture['item']->id);
    $service->recordEvent($fixture['learner'], $fixture['assignment'], $fixture['item']->id, $first->id, playbackEvent(1, 0, 0, 0));

    $second = $service->createSession($fixture['learner'], $fixture['assignment'], $fixture['item']->id);
    expect($first->fresh()->is_credit_authoritative)->toBeFalse()
        ->and($second->fresh()->is_credit_authoritative)->toBeTrue()
        ->and($fixture['assignment']->videoPlaybackSessions()->where('is_credit_authoritative', true)->count())->toBe(1);

    $this->travel(10)->seconds();
    $stale = $service->recordEvent($fixture['learner'], $fixture['assignment'], $fixture['item']->id, $first->id, playbackEvent(2, 0, 10, 10000));
    expect($stale)->toMatchArray([
        'accepted' => true,
        'credited' => false,
        'covered_duration_ms' => 0,
        'coverage_percent' => 0.0,
        'completed' => false,
    ])->and($first->fresh()->last_position_ms)->toBe(10000);

    $service->recordEvent($fixture['learner'], $fixture['assignment'], $fixture['item']->id, $second->id, playbackEvent(1, 20, 20, 0, 'seeking'));
    $this->travel(10)->seconds();
    $authoritative = $service->recordEvent($fixture['learner'], $fixture['assignment'], $fixture['item']->id, $second->id, playbackEvent(2, 20, 30, 10000));
    expect($authoritative)->toMatchArray([
        'accepted' => true,
        'credited' => true,
        'covered_duration_ms' => 10000,
        'coverage_percent' => 10.0,
        'completed' => false,
    ]);
});

test('single-pass unique coverage completes a private Video and reuses Course completion reconciliation', function () {
    $fixture = videoPlaybackFixture();
    $service = app(CourseVideoPlaybackService::class);
    $session = $service->createSession($fixture['learner'], $fixture['assignment'], $fixture['item']->id);
    $service->recordEvent($fixture['learner'], $fixture['assignment'], $fixture['item']->id, $session->id, playbackEvent(1, 0, 0, 0));

    $result = [];
    for ($sequence = 2; $sequence <= 10; $sequence++) {
        $start = ($sequence - 2) * 10;
        $this->travel(10)->seconds();
        $result = $service->recordEvent($fixture['learner'], $fixture['assignment'], $fixture['item']->id, $session->id, playbackEvent($sequence, $start, $start + 10, ($sequence - 1) * 10000));
    }

    expect($result)->toMatchArray(['covered_duration_ms' => 90000, 'coverage_percent' => 90.0, 'completed' => true])
        ->and($fixture['assignment']->completions()->where('learning_item_id', $fixture['item']->id)->value('completion_method'))->toBe('video')
        ->and($fixture['assignment']->fresh()->status)->toBe(CourseAssignmentStatus::Completed)
        ->and(AuditLog::where('action', 'course.completed')->where('subject_id', (string) $fixture['assignment']->id)->count())->toBe(1);

    $replay = $service->recordEvent($fixture['learner'], $fixture['assignment'], $fixture['item']->id, $session->id, playbackEvent(10, 80, 90, 90000));
    expect($replay)->toMatchArray(['accepted' => false, 'credited' => false, 'covered_duration_ms' => 90000, 'completed' => true]);
});

test('89.99 percent remains incomplete and exact 90 percent completes', function () {
    $fixture = videoPlaybackFixture();
    $service = app(CourseVideoPlaybackService::class);
    $session = $service->createSession($fixture['learner'], $fixture['assignment'], $fixture['item']->id);
    $service->recordEvent($fixture['learner'], $fixture['assignment'], $fixture['item']->id, $session->id, playbackEvent(1, 0, 0, 0));

    for ($sequence = 2; $sequence <= 9; $sequence++) {
        $start = ($sequence - 2) * 10;
        $this->travel(10)->seconds();
        $service->recordEvent($fixture['learner'], $fixture['assignment'], $fixture['item']->id, $session->id, playbackEvent($sequence, $start, $start + 10, ($sequence - 1) * 10000));
    }
    $this->travel(10)->seconds();
    $below = $service->recordEvent($fixture['learner'], $fixture['assignment'], $fixture['item']->id, $session->id, playbackEvent(10, 80, 89.99, 89990));
    expect($below)->toMatchArray(['covered_duration_ms' => 89990, 'coverage_percent' => 89.99, 'completed' => false]);

    $this->travel(10)->milliseconds();
    $exact = $service->recordEvent($fixture['learner'], $fixture['assignment'], $fixture['item']->id, $session->id, playbackEvent(11, 89.99, 90, 90000, 'ended'));
    expect($exact)->toMatchArray(['covered_duration_ms' => 90000, 'coverage_percent' => 90.0, 'completed' => true]);
});

test('replay bulk claim seek pause overlap and out-of-order events do not inflate unique coverage', function () {
    $fixture = videoPlaybackFixture();
    $service = app(CourseVideoPlaybackService::class);
    $first = $service->createSession($fixture['learner'], $fixture['assignment'], $fixture['item']->id);
    $service->recordEvent($fixture['learner'], $fixture['assignment'], $fixture['item']->id, $first->id, playbackEvent(1, 0, 0, 0));
    $this->travel(10)->seconds();
    $service->recordEvent($fixture['learner'], $fixture['assignment'], $fixture['item']->id, $first->id, playbackEvent(2, 0, 10, 10000));

    $replay = $service->recordEvent($fixture['learner'], $fixture['assignment'], $fixture['item']->id, $first->id, playbackEvent(2, 10, 20, 20000));
    $bulk = $service->recordEvent($fixture['learner'], $fixture['assignment'], $fixture['item']->id, $first->id, playbackEvent(3, 10, 90, 100000));
    $pause = $service->recordEvent($fixture['learner'], $fixture['assignment'], $fixture['item']->id, $first->id, playbackEvent(4, 90, 90, 101000, 'paused'));
    expect($replay)->toMatchArray(['accepted' => false, 'credited' => false, 'covered_duration_ms' => 10000])
        ->and($bulk)->toMatchArray(['accepted' => true, 'credited' => false, 'covered_duration_ms' => 10000])
        ->and($pause)->toMatchArray(['accepted' => true, 'credited' => false, 'covered_duration_ms' => 10000]);

    $second = $service->createSession($fixture['learner'], $fixture['assignment'], $fixture['item']->id);
    $service->recordEvent($fixture['learner'], $fixture['assignment'], $fixture['item']->id, $second->id, playbackEvent(1, 5, 5, 0, 'seeking'));
    $this->travel(10)->seconds();
    $overlap = $service->recordEvent($fixture['learner'], $fixture['assignment'], $fixture['item']->id, $second->id, playbackEvent(2, 5, 15, 10000));
    expect($overlap)->toMatchArray(['credited' => true, 'covered_duration_ms' => 15000, 'coverage_percent' => 15.0]);

    $bounded = $service->createSession($fixture['learner'], $fixture['assignment'], $fixture['item']->id);
    $service->recordEvent($fixture['learner'], $fixture['assignment'], $fixture['item']->id, $bounded->id, playbackEvent(1, 95, 95, 0, 'seeking'));
    $this->travel(10)->seconds();
    $clamped = $service->recordEvent($fixture['learner'], $fixture['assignment'], $fixture['item']->id, $bounded->id, playbackEvent(2, 95, 120, 10000));
    expect($clamped)->toMatchArray(['credited' => true, 'covered_duration_ms' => 20000, 'coverage_percent' => 20.0]);
});

test('session creation rejects locked external expired-subscription foreign and wrong-role access', function () {
    $service = app(CourseVideoPlaybackService::class);
    $locked = videoPlaybackFixture(locked: true);
    expect(fn () => $service->createSession($locked['learner'], $locked['assignment'], $locked['item']->id))->toThrow(HttpException::class);

    $external = videoPlaybackFixture(sourceType: 'youtube');
    expect(fn () => $service->createSession($external['learner'], $external['assignment'], $external['item']->id))->toThrow(HttpException::class);

    $fixture = videoPlaybackFixture();
    $fixture['subscription']->update(['ends_at' => now()]);
    expect(fn () => $service->createSession($fixture['learner'], $fixture['assignment'], $fixture['item']->id))->toThrow(HttpException::class);
    $fixture['subscription']->update(['ends_at' => now()->addDay()]);
    expect($service->createSession($fixture['learner'], $fixture['assignment'], $fixture['item']->id)->id)->toBeUuid();

    $foreign = videoPlaybackFixture();
    expect(fn () => $service->createSession($fixture['learner'], $foreign['assignment'], $foreign['item']->id))->toThrow(HttpException::class)
        ->and(fn () => $service->createSession($fixture['admin'], $fixture['assignment'], $fixture['item']->id))->toThrow(HttpException::class);
});

test('expired playback sessions reject events without creating progress', function () {
    CarbonImmutable::setTestNow(now());
    $fixture = videoPlaybackFixture();
    $service = app(CourseVideoPlaybackService::class);
    $session = $service->createSession($fixture['learner'], $fixture['assignment'], $fixture['item']->id);
    $this->travel((int) config('course_video.session_idle_seconds') + 1)->seconds();

    expect(fn () => $service->recordEvent($fixture['learner'], $fixture['assignment'], $fixture['item']->id, $session->id, playbackEvent(1, 0, 0, 0)))
        ->toThrow(HttpException::class)
        ->and($fixture['assignment']->videoProgress()->exists())->toBeFalse();
});

test('optional Video completion does not complete Course or block the following required item', function () {
    $fixture = videoPlaybackFixture(required: false);
    $service = app(CourseVideoPlaybackService::class);
    $session = $service->createSession($fixture['learner'], $fixture['assignment'], $fixture['item']->id);
    $service->recordEvent($fixture['learner'], $fixture['assignment'], $fixture['item']->id, $session->id, playbackEvent(1, 0, 0, 0));
    for ($sequence = 2; $sequence <= 10; $sequence++) {
        $start = ($sequence - 2) * 10;
        $this->travel(10)->seconds();
        $service->recordEvent($fixture['learner'], $fixture['assignment'], $fixture['item']->id, $session->id, playbackEvent($sequence, $start, $start + 10, ($sequence - 1) * 10000));
    }

    $next = app(CourseSequentialAccessService::class)->itemState($fixture['assignment'], $fixture['followingRequired']->id);
    expect($fixture['assignment']->fresh()->status)->toBe(CourseAssignmentStatus::InProgress)
        ->and($fixture['assignment']->fresh()->completed_at)->toBeNull()
        ->and($next['accessible'])->toBeTrue();
});

test('subscription pause preserves coverage and reactivation plus entitlement removal resumes it', function () {
    $fixture = videoPlaybackFixture();
    $service = app(CourseVideoPlaybackService::class);
    $first = $service->createSession($fixture['learner'], $fixture['assignment'], $fixture['item']->id);
    $service->recordEvent($fixture['learner'], $fixture['assignment'], $fixture['item']->id, $first->id, playbackEvent(1, 0, 0, 0));
    $this->travel(10)->seconds();
    $service->recordEvent($fixture['learner'], $fixture['assignment'], $fixture['item']->id, $first->id, playbackEvent(2, 0, 10, 10000));

    $fixture['subscription']->update(['ends_at' => now()]);
    expect(fn () => $service->recordEvent($fixture['learner'], $fixture['assignment'], $fixture['item']->id, $first->id, playbackEvent(3, 10, 20, 20000)))
        ->toThrow(HttpException::class)
        ->and($fixture['assignment']->videoProgress()->value('covered_duration_ms'))->toBe(10000);

    $fixture['subscription']->update(['ends_at' => now()->addDay()]);
    $fixture['package']->courses()->detach($fixture['course']->id);
    $second = $service->createSession($fixture['learner'], $fixture['assignment'], $fixture['item']->id);
    $service->recordEvent($fixture['learner'], $fixture['assignment'], $fixture['item']->id, $second->id, playbackEvent(1, 10, 10, 0));
    $this->travel(10)->seconds();
    $resumed = $service->recordEvent($fixture['learner'], $fixture['assignment'], $fixture['item']->id, $second->id, playbackEvent(2, 10, 20, 10000));
    expect($resumed)->toMatchArray(['covered_duration_ms' => 20000, 'coverage_percent' => 20.0]);
});

test('cancellation wins against a stale playback session without crediting progress', function () {
    $fixture = videoPlaybackFixture();
    $service = app(CourseVideoPlaybackService::class);
    $session = $service->createSession($fixture['learner'], $fixture['assignment'], $fixture['item']->id);
    app(CourseAssignmentService::class)->cancel($fixture['admin'], $fixture['assignment'], 'Program dihentikan saat Video aktif.');

    expect(fn () => $service->recordEvent(
        $fixture['learner'],
        $fixture['assignment'],
        $fixture['item']->id,
        $session->id,
        playbackEvent(1, 0, 10, 10000),
    ))->toThrow(HttpException::class)
        ->and($fixture['assignment']->videoProgress()->exists())->toBeFalse()
        ->and($fixture['assignment']->fresh()->status)->toBe(CourseAssignmentStatus::Cancelled);
});
