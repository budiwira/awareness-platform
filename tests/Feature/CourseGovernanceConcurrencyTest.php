<?php

use App\Enums\UserRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

test('governance update versus publish serializes without partial Published metadata', function () {
    $owner = DB::connection('pgsql_owner');
    $slug = 'governance-race-'.Str::lower(Str::random(10));
    $fixture = $owner->transaction(function () use ($owner, $slug): array {
        $platformId = $owner->table('users')->insertGetId([
            'name' => 'Governance Race Platform', 'email' => $slug.'@test.local', 'password' => 'password',
            'role' => UserRole::SuperAdmin->value, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $courseId = $owner->table('courses')->insertGetId(['code' => $slug, 'created_by' => $platformId, 'next_version_number' => 2, 'created_at' => now(), 'updated_at' => now()]);
        $versionId = $owner->table('course_versions')->insertGetId([
            'course_id' => $courseId, 'version_number' => 1, 'state' => 'draft', 'title' => 'Governance Race',
            'learning_objectives' => '[]', 'created_by' => $platformId, 'content_owner_id' => $platformId,
            'last_reviewed_on' => today()->subDay(), 'review_due_on' => today()->addYear(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $owner->table('courses')->where('id', $courseId)->update(['current_draft_version_id' => $versionId]);
        $topicId = $owner->table('awareness_topics')->insertGetId(['code' => $slug.'-topic', 'name' => 'Race Topic', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $audienceId = $owner->table('awareness_audiences')->insertGetId(['code' => $slug.'-audience', 'name' => 'Race Audience', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $owner->table('course_version_awareness_topics')->insert(['course_version_id' => $versionId, 'awareness_topic_id' => $topicId, 'created_at' => now(), 'updated_at' => now()]);
        $owner->table('course_version_awareness_audiences')->insert(['course_version_id' => $versionId, 'awareness_audience_id' => $audienceId, 'created_at' => now(), 'updated_at' => now()]);
        $owner->table('course_version_references')->insert(['course_version_id' => $versionId, 'label' => 'Initial policy', 'position' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $moduleId = $owner->table('course_modules')->insertGetId(['course_version_id' => $versionId, 'title' => 'Core', 'position' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $itemId = $owner->table('learning_items')->insertGetId(['course_module_id' => $moduleId, 'type' => 'article', 'title' => 'Required', 'position' => 1, 'is_required' => true, 'estimated_duration_seconds' => 60, 'created_at' => now(), 'updated_at' => now()]);
        $owner->table('article_contents')->insert(['learning_item_id' => $itemId, 'content_html' => '<p>Ready.</p>', 'created_at' => now(), 'updated_at' => now()]);
        $owner->statement('SET CONSTRAINTS ALL IMMEDIATE');

        return compact('platformId', 'courseId', 'versionId', 'topicId', 'audienceId', 'moduleId', 'itemId');
    });

    $prefix = 'governance-race-'.bin2hex(random_bytes(5));
    $release = sys_get_temp_dir()."/{$prefix}.release";
    $processes = [];
    $readyPaths = [];
    try {
        foreach (['update', 'publish'] as $index => $operation) {
            $ready = sys_get_temp_dir()."/{$prefix}-{$index}.ready";
            $readyPaths[] = $ready;
            $process = new Process([
                PHP_BINARY, base_path('tests/Support/course-governance-concurrency-worker.php'), $operation,
                (string) $fixture['platformId'], (string) $fixture['courseId'], (string) $fixture['versionId'],
                $ready, $release, "{$prefix}-{$operation}",
            ], base_path(), timeout: 30, env: [
                'APP_ENV' => 'testing', 'DB_URL' => '', 'DB_CONNECTION' => 'pgsql',
                'DB_DATABASE' => config('database.connections.pgsql.database'), 'DB_OWNER_DATABASE' => config('database.connections.pgsql_owner.database'),
                'COURSE_TEST_DATABASE' => getenv('COURSE_TEST_DATABASE'), 'GLOBAL_TEST_DATABASE' => getenv('GLOBAL_TEST_DATABASE'),
                'DB_USERNAME' => env('DB_APP_USERNAME'), 'DB_PASSWORD' => env('DB_APP_PASSWORD'),
                'DB_OWNER_USERNAME' => config('database.connections.pgsql_owner.username'),
                'DB_OWNER_PASSWORD' => config('database.connections.pgsql_owner.password'),
            ]);
            $process->start();
            $processes[] = $process;
        }
        $deadline = microtime(true) + 12;
        while (! collect($readyPaths)->every(fn (string $path): bool => is_file($path)) && microtime(true) < $deadline) {
            usleep(20_000);
        }
        expect(collect($readyPaths)->every(fn (string $path): bool => is_file($path)))->toBeTrue();
        file_put_contents($release, 'go');
        $results = [];
        foreach ($processes as $process) {
            $process->wait();
            expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
            $results[] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        }

        $version = $owner->table('course_versions')->where('id', $fixture['versionId'])->first();
        expect($version->state)->toBe('published')
            ->and($version->content_owner_id)->toBe($fixture['platformId'])
            ->and($version->last_reviewed_on)->not->toBeNull()
            ->and($version->review_due_on)->not->toBeNull()
            ->and($owner->table('course_version_references')->where('course_version_id', $fixture['versionId'])->count())->toBe(1)
            ->and(collect($results)->where('status', 'ok')->count())->toBeGreaterThanOrEqual(1)
            ->and($owner->table('audit_logs')->where('action', 'course.published')->where('subject_id', (string) $fixture['versionId'])->count())->toBe(1);
    } finally {
        foreach ($processes as $process) {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
        foreach ([...$readyPaths, $release] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        $owner->transaction(function () use ($owner, $fixture): void {
            foreach (['course_versions', 'course_version_references', 'course_modules', 'learning_items', 'article_contents', 'course_version_awareness_topics', 'course_version_awareness_audiences'] as $table) {
                $owner->statement("ALTER TABLE {$table} DISABLE TRIGGER USER");
            }
            $owner->table('audit_logs')->where('actor_user_id', $fixture['platformId'])->delete();
            $owner->table('article_contents')->where('learning_item_id', $fixture['itemId'])->delete();
            $owner->table('learning_items')->where('id', $fixture['itemId'])->delete();
            $owner->table('course_modules')->where('id', $fixture['moduleId'])->delete();
            $owner->table('course_version_references')->where('course_version_id', $fixture['versionId'])->delete();
            $owner->table('course_version_awareness_topics')->where('course_version_id', $fixture['versionId'])->delete();
            $owner->table('course_version_awareness_audiences')->where('course_version_id', $fixture['versionId'])->delete();
            $owner->table('courses')->where('id', $fixture['courseId'])->update(['current_draft_version_id' => null, 'current_published_version_id' => null]);
            $owner->table('course_versions')->where('id', $fixture['versionId'])->delete();
            $owner->table('courses')->where('id', $fixture['courseId'])->delete();
            $owner->table('awareness_topics')->where('id', $fixture['topicId'])->delete();
            $owner->table('awareness_audiences')->where('id', $fixture['audienceId'])->delete();
            $owner->table('users')->where('id', $fixture['platformId'])->delete();
            $owner->statement('SET CONSTRAINTS ALL IMMEDIATE');
            foreach (array_reverse(['course_versions', 'course_version_references', 'course_modules', 'learning_items', 'article_contents', 'course_version_awareness_topics', 'course_version_awareness_audiences']) as $table) {
                $owner->statement("ALTER TABLE {$table} ENABLE TRIGGER USER");
            }
        });
    }
});
