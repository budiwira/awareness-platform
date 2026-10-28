<?php

use App\Enums\CourseAssignmentStatus;
use App\Enums\UserRole;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseModule;
use App\Models\CourseVersion;
use App\Models\CourseVideoPlaybackSession;
use App\Models\CourseVideoProgress;
use App\Models\LearningItem;
use App\Models\MediaAsset;
use App\Models\Tenant;
use App\Models\User;
use App\Models\VideoContent;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function videoRuntimeDatabaseFixture(): array
{
    $platform = User::factory()->superAdmin()->create();
    $tenant = Tenant::factory()->create();
    $admin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::TenantAdmin]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::User]);
    $course = Course::forceCreate(['code' => 'video-runtime-'.uniqid(), 'created_by' => $platform->id]);
    $version = CourseVersion::forceCreate([
        'course_id' => $course->id, 'version_number' => 1, 'state' => 'draft',
        'title' => 'Runtime Video', 'learning_objectives' => [], 'created_by' => $platform->id,
    ]);
    $module = CourseModule::forceCreate(['course_version_id' => $version->id, 'title' => 'Video', 'position' => 1]);
    $asset = MediaAsset::forceCreate([
        'course_version_id' => $version->id, 'kind' => 'video', 'storage_disk' => 'private',
        'storage_key' => 'course-media/'.$version->id.'/'.fake()->uuid().'.mp4', 'mime_type' => 'video/mp4',
        'byte_size' => 100, 'sha256' => str_repeat('a', 64), 'original_filename' => 'video.mp4', 'created_by' => $platform->id,
    ]);
    $item = LearningItem::forceCreate([
        'course_module_id' => $module->id, 'type' => 'video', 'title' => 'Video Aman',
        'position' => 1, 'is_required' => true,
    ]);
    VideoContent::forceCreate([
        'learning_item_id' => $item->id, 'source_type' => 'private',
        'media_asset_id' => $asset->id, 'duration_seconds' => 100,
    ]);
    $assignment = CourseAssignment::forceCreate([
        'tenant_id' => $tenant->id, 'learner_id' => $learner->id,
        'course_id' => $course->id, 'course_version_id' => $version->id,
        'assigned_by' => $admin->id, 'status' => CourseAssignmentStatus::Assigned, 'assigned_at' => now(),
    ]);

    return compact('tenant', 'learner', 'assignment', 'item');
}

function videoRuntimeDatabaseRejects(Closure $operation): void
{
    expect(fn () => DB::transaction($operation))->toThrow(QueryException::class);
}

test('video progress enforces pinned Video ancestry canonical ranges unique coverage and immutable identity', function () {
    $fixture = videoRuntimeDatabaseFixture();
    $progress = CourseVideoProgress::forceCreate([
        'tenant_id' => $fixture['tenant']->id,
        'course_assignment_id' => $fixture['assignment']->id,
        'learning_item_id' => $fixture['item']->id,
        'watched_ranges' => [[0, 10000], [20000, 30000]],
        'covered_duration_ms' => 20000,
    ]);

    expect($progress->covered_duration_ms)->toBe(20000);
    videoRuntimeDatabaseRejects(fn () => CourseVideoProgress::forceCreate([
        'tenant_id' => $fixture['tenant']->id,
        'course_assignment_id' => $fixture['assignment']->id,
        'learning_item_id' => $fixture['item']->id,
        'watched_ranges' => [[0, 10000]],
        'covered_duration_ms' => 10000,
    ]));
    videoRuntimeDatabaseRejects(fn () => $progress->forceFill([
        'watched_ranges' => [[0, 10000], [10000, 20000]],
        'covered_duration_ms' => 20000,
    ])->save());
    videoRuntimeDatabaseRejects(fn () => $progress->refresh()->forceFill([
        'watched_ranges' => [[0, 89999]],
        'covered_duration_ms' => 89999,
        'completed_at' => now(),
    ])->save());

    $progress->refresh()->forceFill([
        'watched_ranges' => [[0, 90000]],
        'covered_duration_ms' => 90000,
        'completed_at' => now(),
    ])->save();
    expect($progress->refresh()->completed_at)->not->toBeNull();
});

test('playback sessions require private Video pinned ancestry and monotonic sequence', function () {
    $fixture = videoRuntimeDatabaseFixture();
    $session = CourseVideoPlaybackSession::forceCreate([
        'tenant_id' => $fixture['tenant']->id,
        'course_assignment_id' => $fixture['assignment']->id,
        'learning_item_id' => $fixture['item']->id,
        'last_sequence' => 2,
        'expires_at' => now()->addMinutes(5),
    ]);

    expect($session->id)->toBeUuid();
    videoRuntimeDatabaseRejects(fn () => $session->forceFill(['last_sequence' => 1])->save());

    $foreign = videoRuntimeDatabaseFixture();
    videoRuntimeDatabaseRejects(fn () => CourseVideoPlaybackSession::forceCreate([
        'tenant_id' => $fixture['tenant']->id,
        'course_assignment_id' => $fixture['assignment']->id,
        'learning_item_id' => $foreign['item']->id,
        'expires_at' => now()->addMinutes(5),
    ]));
});

test('playback sessions permit exactly one credit authority per assignment Video', function () {
    $fixture = videoRuntimeDatabaseFixture();
    $first = CourseVideoPlaybackSession::forceCreate([
        'tenant_id' => $fixture['tenant']->id,
        'course_assignment_id' => $fixture['assignment']->id,
        'learning_item_id' => $fixture['item']->id,
        'is_credit_authoritative' => true,
        'expires_at' => now()->addMinutes(5),
    ]);

    videoRuntimeDatabaseRejects(fn () => CourseVideoPlaybackSession::forceCreate([
        'tenant_id' => $fixture['tenant']->id,
        'course_assignment_id' => $fixture['assignment']->id,
        'learning_item_id' => $fixture['item']->id,
        'is_credit_authoritative' => true,
        'expires_at' => now()->addMinutes(5),
    ]));

    $first->forceFill(['is_credit_authoritative' => false])->save();
    $second = CourseVideoPlaybackSession::forceCreate([
        'tenant_id' => $fixture['tenant']->id,
        'course_assignment_id' => $fixture['assignment']->id,
        'learning_item_id' => $fixture['item']->id,
        'is_credit_authoritative' => true,
        'expires_at' => now()->addMinutes(5),
    ]);

    expect($second->is_credit_authoritative)->toBeTrue()
        ->and(CourseVideoPlaybackSession::query()
            ->where('course_assignment_id', $fixture['assignment']->id)
            ->where('learning_item_id', $fixture['item']->id)
            ->where('is_credit_authoritative', true)
            ->count())->toBe(1);
});

test('video runtime tables expose learner-only RLS commands and no delete path', function () {
    foreach (['course_video_progress', 'course_video_playback_sessions'] as $table) {
        $relation = DB::selectOne('SELECT relrowsecurity FROM pg_class WHERE oid = ?::regclass', [$table]);
        $policies = collect(DB::select("SELECT cmd, qual, with_check FROM pg_policies WHERE schemaname = 'public' AND tablename = ?", [$table]));

        expect($relation->relrowsecurity)->toBeTrue()
            ->and($policies->pluck('cmd'))->toContain('SELECT', 'INSERT', 'UPDATE')
            ->and($policies->pluck('cmd'))->not->toContain('DELETE')
            ->and($policies->pluck('qual')->filter()->implode(' '))->toContain('app.role', "'user'");
    }
});
