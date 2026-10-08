<?php

use App\Enums\UserRole;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Str;

function courseVideoRuntimeAppPdo(): PDO
{
    return new PDO(
        sprintf('pgsql:host=%s;port=%s;dbname=%s', config('database.connections.pgsql.host'), config('database.connections.pgsql.port'), config('database.connections.pgsql.database')),
        env('DB_APP_USERNAME'),
        env('DB_APP_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

test('RLS isolates Video progress sessions and published Video content to the assigned learner', function () {
    $tenant = Tenant::on('pgsql_owner')->create(['name' => 'Video RLS', 'slug' => 'video-rls-'.uniqid()]);
    $foreignTenant = Tenant::on('pgsql_owner')->create(['name' => 'Foreign Video RLS', 'slug' => 'foreign-video-rls-'.uniqid()]);
    $platform = User::on('pgsql_owner')->create(['name' => 'Platform', 'email' => uniqid().'@example.test', 'password' => 'password', 'role' => UserRole::SuperAdmin, 'is_active' => true]);
    $admin = User::on('pgsql_owner')->create(['name' => 'Admin', 'email' => uniqid().'@example.test', 'password' => 'password', 'tenant_id' => $tenant->id, 'role' => UserRole::TenantAdmin, 'is_active' => true]);
    $learner = User::on('pgsql_owner')->create(['name' => 'Learner', 'email' => uniqid().'@example.test', 'password' => 'password', 'tenant_id' => $tenant->id, 'role' => UserRole::User, 'is_active' => true]);
    $otherLearner = User::on('pgsql_owner')->create(['name' => 'Other', 'email' => uniqid().'@example.test', 'password' => 'password', 'tenant_id' => $tenant->id, 'role' => UserRole::User, 'is_active' => true]);
    $foreignLearner = User::on('pgsql_owner')->create(['name' => 'Foreign', 'email' => uniqid().'@example.test', 'password' => 'password', 'tenant_id' => $foreignTenant->id, 'role' => UserRole::User, 'is_active' => true]);
    $package = Package::on('pgsql_owner')->create(['name' => 'Video RLS', 'slug' => 'video-rls-'.uniqid(), 'price_monthly' => 0, 'max_users' => 10, 'features' => [], 'includes_all_modules' => false, 'is_active' => true, 'is_free' => false]);
    $subscription = Subscription::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'package_id' => $package->id, 'kind' => 'standard', 'status' => 'active', 'started_at' => now()->subMinute()]);

    $pdo = courseVideoRuntimeAppPdo();
    $setContext = function (User $actor) use ($pdo): void {
        $statement = $pdo->prepare("SELECT set_config('app.user_id', ?, false), set_config('app.role', ?, false), set_config('app.tenant_id', ?, false)");
        $statement->execute([(string) $actor->id, $actor->role->value, $actor->tenant_id ?? '']);
    };

    try {
        $pdo->beginTransaction();
        $setContext($platform);
        $courseId = (int) $pdo->query("INSERT INTO courses (code, created_by, created_at, updated_at) VALUES ('video-rls-".uniqid()."', {$platform->id}, now(), now()) RETURNING id")->fetchColumn();
        $versionId = (int) $pdo->query("INSERT INTO course_versions (course_id, version_number, state, title, learning_objectives, created_by, created_at, updated_at) VALUES ({$courseId}, 1, 'draft', 'Video RLS', '[]', {$platform->id}, now(), now()) RETURNING id")->fetchColumn();
        $moduleId = (int) $pdo->query("INSERT INTO course_modules (course_version_id, title, position, created_at, updated_at) VALUES ({$versionId}, 'Video', 1, now(), now()) RETURNING id")->fetchColumn();
        $assetId = (int) $pdo->query("INSERT INTO media_assets (course_version_id, kind, storage_disk, storage_key, mime_type, byte_size, sha256, original_filename, created_by, created_at) VALUES ({$versionId}, 'video', 'private', 'course-media/{$versionId}/".Str::uuid().".mp4', 'video/mp4', 100, '".str_repeat('a', 64)."', 'video.mp4', {$platform->id}, now()) RETURNING id")->fetchColumn();
        $itemId = (int) $pdo->query("INSERT INTO learning_items (course_module_id, type, title, position, is_required, created_at, updated_at) VALUES ({$moduleId}, 'video', 'Video Aman', 1, true, now(), now()) RETURNING id")->fetchColumn();
        $pdo->exec("INSERT INTO video_contents (learning_item_id, source_type, media_asset_id, duration_seconds, created_at, updated_at) VALUES ({$itemId}, 'private', {$assetId}, 100, now(), now())");
        $pdo->exec("UPDATE course_versions SET state='published', published_by={$platform->id}, published_at=now() WHERE id={$versionId}");
        $pdo->exec("UPDATE courses SET current_published_version_id={$versionId} WHERE id={$courseId}");

        $setContext($admin);
        $assignmentId = (int) $pdo->query("INSERT INTO course_assignments (tenant_id, learner_id, course_id, course_version_id, assigned_by, status, assigned_at, created_at, updated_at) VALUES ('{$tenant->id}', {$learner->id}, {$courseId}, {$versionId}, {$admin->id}, 'assigned', now(), now(), now()) RETURNING id")->fetchColumn();

        $setContext($learner);
        $pdo->exec("INSERT INTO course_video_progress (tenant_id, course_assignment_id, learning_item_id, watched_ranges, covered_duration_ms, created_at, updated_at) VALUES ('{$tenant->id}', {$assignmentId}, {$itemId}, '[[0,1000]]', 1000, now(), now())");
        $sessionId = Str::uuid()->toString();
        $pdo->exec("INSERT INTO course_video_playback_sessions (id, tenant_id, course_assignment_id, learning_item_id, expires_at, created_at, updated_at) VALUES ('{$sessionId}', '{$tenant->id}', {$assignmentId}, {$itemId}, now() + interval '5 minutes', now(), now())");
        expect((int) $pdo->query('SELECT count(*) FROM course_video_progress')->fetchColumn())->toBe(1)
            ->and((int) $pdo->query('SELECT count(*) FROM course_video_playback_sessions')->fetchColumn())->toBe(1)
            ->and((int) $pdo->query("SELECT count(*) FROM video_contents WHERE learning_item_id={$itemId}")->fetchColumn())->toBe(1)
            ->and($pdo->exec("DELETE FROM course_video_progress WHERE course_assignment_id={$assignmentId}"))->toBe(0)
            ->and($pdo->exec("DELETE FROM course_video_playback_sessions WHERE id='{$sessionId}'"))->toBe(0);

        foreach ([$otherLearner, $foreignLearner, $admin, $platform] as $unauthorized) {
            $setContext($unauthorized);
            expect((int) $pdo->query('SELECT count(*) FROM course_video_progress')->fetchColumn())->toBe(0)
                ->and((int) $pdo->query('SELECT count(*) FROM course_video_playback_sessions')->fetchColumn())->toBe(0);
        }

        $setContext($otherLearner);
        $pdo->exec('SAVEPOINT denied_video_write');
        try {
            $pdo->exec("INSERT INTO course_video_progress (tenant_id, course_assignment_id, learning_item_id, watched_ranges, covered_duration_ms, created_at, updated_at) VALUES ('{$tenant->id}', {$assignmentId}, {$itemId}, '[]', 0, now(), now())");
            $this->fail('RLS should reject progress writes by another learner.');
        } catch (PDOException) {
            $pdo->exec('ROLLBACK TO SAVEPOINT denied_video_write');
        }

        $pdo->rollBack();
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        Subscription::on('pgsql_owner')->whereKey($subscription->id)->delete();
        Package::on('pgsql_owner')->whereKey($package->id)->delete();
        User::on('pgsql_owner')->whereIn('id', [$platform->id, $admin->id, $learner->id, $otherLearner->id, $foreignLearner->id])->forceDelete();
        Tenant::on('pgsql_owner')->whereIn('id', [$tenant->id, $foreignTenant->id])->delete();
    }
});
