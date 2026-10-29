<?php

use App\Enums\UserRole;
use App\Models\CourseAssignment;
use App\Models\User;
use App\Services\CourseLearnerReadModel;
use App\Services\CourseLifecycleLock;
use App\Support\Database\DestructiveDatabaseGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

function seedCommittedCourseConcurrencyFixture(string $scenario): array
{
    $expectedDatabase = config('database.connections.pgsql.database');
    expect(app()->environment())->toBe('testing')
        ->and($expectedDatabase)->toBeIn(['awareness_testing', 'awareness_course_testing']);
    app(DestructiveDatabaseGuard::class)->assertApproved($expectedDatabase);

    $runtimeDatabase = DB::connection('pgsql')->selectOne('SELECT current_database() AS database')->database;
    $ownerDatabase = DB::connection('pgsql_owner')->selectOne('SELECT current_database() AS database')->database;
    expect($runtimeDatabase)->toBe($expectedDatabase)
        ->and($ownerDatabase)->toBe($expectedDatabase)
        ->and($runtimeDatabase)->not->toBe('awareness_dev')
        ->and($ownerDatabase)->not->toBe('awareness_dev');

    $owner = DB::connection('pgsql_owner');
    $tenantId = (string) Str::uuid();
    $slug = 'course-concurrency-'.Str::lower(Str::random(12));
    $emailPrefix = $slug;

    return $owner->transaction(function () use ($owner, $scenario, $tenantId, $slug, $emailPrefix): array {
        $owner->table('tenants')->insert([
            'id' => $tenantId, 'name' => $slug, 'slug' => $slug,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $platformId = $owner->table('users')->insertGetId([
            'name' => 'Course Platform', 'email' => $emailPrefix.'-platform@example.test', 'password' => 'password',
            'role' => UserRole::SuperAdmin->value, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $adminId = $owner->table('users')->insertGetId([
            'name' => 'Course Tenant Admin', 'email' => $emailPrefix.'-admin@example.test', 'password' => 'password',
            'tenant_id' => $tenantId, 'role' => UserRole::TenantAdmin->value, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $learnerId = $owner->table('users')->insertGetId([
            'name' => 'Course Learner', 'email' => $emailPrefix.'-learner@example.test', 'password' => 'password',
            'tenant_id' => $tenantId, 'role' => UserRole::User->value, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $packageId = $owner->table('packages')->insertGetId([
            'name' => $slug, 'slug' => $slug, 'price_monthly' => 0, 'max_users' => 10,
            'features' => '[]', 'includes_all_modules' => false, 'is_active' => true, 'is_free' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $owner->table('subscriptions')->insert([
            'tenant_id' => $tenantId, 'package_id' => $packageId, 'kind' => 'standard',
            'status' => 'active', 'started_at' => now()->subMinute(), 'ends_at' => now()->addDay(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $courseId = $owner->table('courses')->insertGetId([
            'code' => $slug, 'created_by' => $platformId, 'next_version_number' => 2,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $versionId = $owner->table('course_versions')->insertGetId([
            'course_id' => $courseId, 'version_number' => 1, 'state' => 'draft',
            'title' => 'Course Concurrency', 'learning_objectives' => '[]',
            'created_by' => $platformId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $moduleId = $owner->table('course_modules')->insertGetId([
            'course_version_id' => $versionId, 'title' => 'Modul', 'position' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $itemIds = [];
        $quizId = null;
        $questionId = null;
        $videoAssetId = null;
        $itemTypes = match ($scenario) {
            'certificate' => ['article', 'article'],
            'quiz-start', 'quiz-grant', 'awareness-pretest-start', 'awareness-pretest-submit',
            'awareness-posttest-final-start', 'awareness-posttest-third-submit',
            'awareness-posttest-cooldown', 'awareness-posttest-grant' => ['quiz'],
            'video' => ['video', 'article'],
            'assignment' => [],
            default => throw new InvalidArgumentException("Unknown fixture scenario [{$scenario}]."),
        };

        foreach ($itemTypes as $position => $type) {
            $itemId = $owner->table('learning_items')->insertGetId([
                'course_module_id' => $moduleId, 'type' => $type, 'title' => 'Item '.($position + 1),
                'position' => $position + 1, 'is_required' => true,
                'estimated_duration_seconds' => null,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $itemIds[] = $itemId;

            if ($type === 'article') {
                $owner->table('article_contents')->insert([
                    'learning_item_id' => $itemId, 'content_html' => '<p>Konten aman.</p>',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            } elseif ($type === 'quiz') {
                $quizId = $owner->table('quizzes')->insertGetId([
                    'training_module_id' => null, 'purpose' => null, 'course_version_id' => $versionId,
                    'title' => 'Quiz Concurrency', 'passing_score' => 70, 'is_active' => true,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $questionId = $owner->table('quiz_questions')->insertGetId([
                    'quiz_id' => $quizId, 'position' => 1, 'question' => 'Pilihan aman?',
                    'options' => '["Laporkan","Abaikan"]', 'correct_index' => 0,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $purpose = str_contains($scenario, 'pretest')
                    ? 'pretest'
                    : (str_contains($scenario, 'posttest') ? 'posttest' : 'knowledge_check');
                $owner->table('quiz_placements')->insert([
                    'learning_item_id' => $itemId, 'quiz_id' => $quizId,
                    'base_attempt_limit' => $purpose === 'posttest' ? 3 : 1,
                    'purpose' => $purpose, 'created_at' => now(), 'updated_at' => now(),
                ]);
            } elseif ($type === 'video') {
                $videoAssetId = $owner->table('media_assets')->insertGetId([
                    'course_version_id' => $versionId, 'kind' => 'video', 'storage_disk' => 'private',
                    'storage_key' => 'course-media/'.$versionId.'/'.Str::uuid().'.mp4', 'mime_type' => 'video/mp4',
                    'byte_size' => 100, 'sha256' => str_repeat('a', 64), 'original_filename' => 'video.mp4',
                    'created_by' => $platformId, 'created_at' => now(),
                ]);
                $owner->table('video_contents')->insert([
                    'learning_item_id' => $itemId, 'source_type' => 'private',
                    'media_asset_id' => $videoAssetId, 'duration_seconds' => 100,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }

        $owner->statement('SET CONSTRAINTS ALL IMMEDIATE');
        $owner->statement('SET CONSTRAINTS ALL DEFERRED');
        $owner->table('course_versions')->where('id', $versionId)->update([
            'state' => 'published', 'published_by' => $platformId, 'published_at' => now(), 'updated_at' => now(),
        ]);
        $owner->table('courses')->where('id', $courseId)->update([
            'current_published_version_id' => $versionId, 'updated_at' => now(),
        ]);
        $owner->table('package_course')->insert([
            'package_id' => $packageId, 'course_id' => $courseId,
            'created_by' => $platformId, 'created_at' => now(),
        ]);
        $assignmentId = null;
        if ($scenario !== 'assignment') {
            $assignmentId = $owner->table('course_assignments')->insertGetId([
                'tenant_id' => $tenantId, 'learner_id' => $learnerId, 'course_id' => $courseId,
                'course_version_id' => $versionId, 'assigned_by' => $adminId,
                'status' => match ($scenario) {
                    'quiz-grant', 'awareness-posttest-grant' => 'needs_attention',
                    'awareness-posttest-third-submit' => 'in_progress',
                    default => 'assigned',
                },
                'assigned_at' => now(),
                'started_at' => in_array($scenario, ['quiz-grant', 'awareness-posttest-grant', 'awareness-posttest-third-submit'], true) ? now() : null,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($scenario === 'certificate') {
                $owner->table('course_item_completions')->insert([
                    'course_assignment_id' => $assignmentId, 'tenant_id' => $tenantId,
                    'learning_item_id' => $itemIds[0], 'completion_method' => 'article', 'completed_at' => now(),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            } elseif ($scenario === 'quiz-grant') {
                $owner->table('quiz_attempts')->insert([
                    'quiz_id' => $quizId, 'user_id' => $learnerId, 'tenant_id' => $tenantId,
                    'course_assignment_id' => $assignmentId, 'learning_item_id' => $itemIds[0],
                    'attempt_number' => 1, 'status' => 'expired', 'started_at' => now()->subMinute(),
                    'submitted_at' => now(), 'score' => null, 'passed' => false,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            } elseif ($scenario === 'awareness-pretest-submit') {
                $owner->table('quiz_attempts')->insert([
                    'quiz_id' => $quizId, 'user_id' => $learnerId, 'tenant_id' => $tenantId,
                    'course_assignment_id' => $assignmentId, 'learning_item_id' => $itemIds[0],
                    'attempt_number' => 1, 'status' => 'in_progress', 'started_at' => now()->subMinute(),
                    'question_order' => json_encode([$questionId]),
                    'option_orders' => json_encode([$questionId => [0, 1]]),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            } elseif (str_starts_with($scenario, 'awareness-posttest-')) {
                $submittedAttempts = match ($scenario) {
                    'awareness-posttest-cooldown' => [now()->subHours(2)],
                    'awareness-posttest-final-start', 'awareness-posttest-third-submit' => [now()->subHours(5), now()->subHours(3)],
                    'awareness-posttest-grant' => [now()->subHours(7), now()->subHours(5), now()->subHours(3)],
                    default => [],
                };
                foreach ($submittedAttempts as $index => $submittedAt) {
                    $owner->table('quiz_attempts')->insert([
                        'quiz_id' => $quizId, 'user_id' => $learnerId, 'tenant_id' => $tenantId,
                        'course_assignment_id' => $assignmentId, 'learning_item_id' => $itemIds[0],
                        'attempt_number' => $index + 1, 'status' => 'submitted',
                        'started_at' => $submittedAt->copy()->subMinute(), 'submitted_at' => $submittedAt,
                        'score' => 0, 'passed' => false, 'answers' => json_encode([$questionId => 1]),
                        'question_order' => json_encode([$questionId]),
                        'option_orders' => json_encode([$questionId => [0, 1]]),
                        'created_at' => $submittedAt, 'updated_at' => $submittedAt,
                    ]);
                }
                if ($scenario === 'awareness-posttest-third-submit') {
                    $owner->table('quiz_attempts')->insert([
                        'quiz_id' => $quizId, 'user_id' => $learnerId, 'tenant_id' => $tenantId,
                        'course_assignment_id' => $assignmentId, 'learning_item_id' => $itemIds[0],
                        'attempt_number' => 3, 'status' => 'in_progress', 'started_at' => now()->subMinute(),
                        'question_order' => json_encode([$questionId]),
                        'option_orders' => json_encode([$questionId => [0, 1]]),
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            } elseif ($scenario === 'video') {
                $owner->table('course_video_progress')->insert([
                    'tenant_id' => $tenantId, 'course_assignment_id' => $assignmentId,
                    'learning_item_id' => $itemIds[0], 'watched_ranges' => '[[0,80000]]',
                    'covered_duration_ms' => 80000, 'completed_at' => null,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $owner->table('course_video_playback_sessions')->insert([
                    'id' => (string) Str::uuid(), 'tenant_id' => $tenantId,
                    'course_assignment_id' => $assignmentId, 'learning_item_id' => $itemIds[0],
                    'is_credit_authoritative' => true,
                    'last_sequence' => 8, 'last_position_ms' => 80000, 'last_client_elapsed_ms' => 80000,
                    'last_server_received_at' => DB::raw("CURRENT_TIMESTAMP - INTERVAL '10 seconds'"),
                    'expires_at' => DB::raw("CURRENT_TIMESTAMP + INTERVAL '5 minutes'"),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
        $owner->statement('SET CONSTRAINTS ALL DEFERRED');

        return compact(
            'tenantId', 'slug', 'platformId', 'adminId', 'learnerId', 'packageId',
            'courseId', 'versionId', 'moduleId', 'itemIds', 'quizId', 'questionId', 'videoAssetId', 'assignmentId',
        ) + ['videoSessionId' => $scenario === 'video' ? $owner->table('course_video_playback_sessions')
            ->where('course_assignment_id', $assignmentId)->value('id') : null];
    });
}

function cleanupCommittedCourseConcurrencyFixture(array $fixture): void
{
    $owner = DB::connection('pgsql_owner');
    $tenantId = $fixture['tenantId'];
    $versionId = $fixture['versionId'];
    $itemIds = $fixture['itemIds'];
    $assignmentIds = $owner->transaction(function () use ($owner, $fixture, $tenantId): array {
        $assignmentId = $fixture['assignmentId'];
        $courseId = $fixture['courseId'];
        $versionIds = $owner->table('course_versions')->where('course_id', $courseId)->pluck('id');
        $moduleIds = $owner->table('course_modules')->whereIn('course_version_id', $versionIds)->pluck('id');
        $itemIds = $owner->table('learning_items')->whereIn('course_module_id', $moduleIds)->pluck('id');
        $quizIds = $owner->table('quizzes')->whereIn('course_version_id', $versionIds)->pluck('id');
        $assignmentIds = $owner->table('course_assignments')->where('course_id', $courseId)->pluck('id');
        $protectedTables = [
            'course_assignments', 'course_certificates', 'course_item_completions',
            'course_case_study_submissions', 'course_quiz_attempt_grants', 'quiz_attempts',
            'course_video_progress', 'course_video_playback_sessions', 'course_versions',
            'course_modules', 'learning_items', 'article_contents', 'video_contents',
            'quizzes', 'quiz_questions', 'quiz_placements', 'media_assets',
            'course_version_references',
            'course_version_awareness_topics', 'course_version_awareness_audiences',
        ];

        foreach ($protectedTables as $table) {
            $owner->statement("ALTER TABLE {$table} DISABLE TRIGGER USER");
        }
        $owner->table('audit_logs')
            ->where(fn ($query) => $query
                ->where('tenant_id', $tenantId)
                ->orWhere('actor_user_id', $fixture['platformId']))
            ->delete();
        if ($assignmentIds->isNotEmpty()) {
            $owner->table('course_certificates')->whereIn('course_assignment_id', $assignmentIds)->delete();
            $owner->table('course_case_study_submissions')->whereIn('course_assignment_id', $assignmentIds)->delete();
            $owner->table('course_quiz_attempt_grants')->whereIn('course_assignment_id', $assignmentIds)->delete();
            $owner->table('quiz_attempts')->whereIn('course_assignment_id', $assignmentIds)->delete();
            $owner->table('course_video_progress')->whereIn('course_assignment_id', $assignmentIds)->delete();
            $owner->table('course_video_playback_sessions')->whereIn('course_assignment_id', $assignmentIds)->delete();
            $owner->table('course_item_completions')->whereIn('course_assignment_id', $assignmentIds)->delete();
            $owner->table('course_assignments')->whereIn('id', $assignmentIds)->delete();
        }
        $owner->table('package_course')->where('course_id', $courseId)->delete();
        $owner->table('course_version_references')->whereIn('course_version_id', $versionIds)->delete();
        $owner->table('course_version_awareness_topics')->whereIn('course_version_id', $versionIds)->delete();
        $owner->table('course_version_awareness_audiences')->whereIn('course_version_id', $versionIds)->delete();
        if ($itemIds->isNotEmpty()) {
            $owner->table('article_contents')->whereIn('learning_item_id', $itemIds)->delete();
            $owner->table('video_contents')->whereIn('learning_item_id', $itemIds)->delete();
            $owner->table('quiz_placements')->whereIn('learning_item_id', $itemIds)->delete();
        }
        if ($quizIds->isNotEmpty()) {
            $owner->table('quiz_questions')->whereIn('quiz_id', $quizIds)->delete();
            $owner->table('quizzes')->whereIn('id', $quizIds)->delete();
        }
        $owner->table('media_assets')->whereIn('course_version_id', $versionIds)->delete();
        $owner->table('learning_items')->whereIn('id', $itemIds)->delete();
        $owner->table('course_modules')->whereIn('id', $moduleIds)->delete();
        $owner->table('courses')->where('id', $courseId)->update([
            'current_published_version_id' => null, 'current_draft_version_id' => null,
        ]);
        $owner->table('course_versions')->whereIn('id', $versionIds)->delete();
        $owner->table('courses')->where('id', $courseId)->delete();
        $owner->table('awareness_topics')->whereIn('code', [
            'course-race-topic-'.$courseId,
            'course-race-topic-alt-'.$courseId,
        ])->delete();
        $owner->table('awareness_audiences')->where('code', 'course-race-audience-'.$courseId)->delete();

        $owner->statement('SET CONSTRAINTS ALL IMMEDIATE');
        foreach (array_reverse($protectedTables) as $table) {
            $owner->statement("ALTER TABLE {$table} ENABLE TRIGGER USER");
        }
        $owner->statement('SET CONSTRAINTS ALL DEFERRED');
        $owner->table('subscriptions')->where('tenant_id', $tenantId)->delete();
        $owner->table('packages')->where('id', $fixture['packageId'])->delete();
        $owner->table('users')->whereIn('id', [$fixture['platformId'], $fixture['adminId'], $fixture['learnerId']])->delete();
        $owner->table('tenants')->where('id', $tenantId)->delete();

        return $assignmentIds->all();
    });

    expect($owner->table('courses')->where('id', $fixture['courseId'])->count())->toBe(0)
        ->and($owner->table('course_assignments')->where('course_id', $fixture['courseId'])->count())->toBe(0)
        ->and($owner->table('course_certificates')->whereIn('course_assignment_id', $assignmentIds)->count())->toBe(0)
        ->and($owner->table('course_item_completions')->whereIn('course_assignment_id', $assignmentIds)->count())->toBe(0)
        ->and($owner->table('quiz_attempts')->whereIn('course_assignment_id', $assignmentIds)->count())->toBe(0)
        ->and($owner->table('course_quiz_attempt_grants')->whereIn('course_assignment_id', $assignmentIds)->count())->toBe(0)
        ->and($owner->table('course_video_progress')->whereIn('course_assignment_id', $assignmentIds)->count())->toBe(0)
        ->and($owner->table('course_video_playback_sessions')->whereIn('course_assignment_id', $assignmentIds)->count())->toBe(0)
        ->and($owner->table('tenants')->where('id', $tenantId)->count())->toBe(0)
        ->and($owner->table('packages')->where('id', $fixture['packageId'])->count())->toBe(0)
        ->and($owner->table('subscriptions')->where('tenant_id', $tenantId)->count())->toBe(0)
        ->and($owner->table('users')->whereIn('id', [$fixture['platformId'], $fixture['adminId'], $fixture['learnerId']])->count())->toBe(0)
        ->and($owner->table('course_versions')->where('course_id', $fixture['courseId'])->count())->toBe(0)
        ->and($owner->table('course_modules')->whereIn('course_version_id', fn ($query) => $query->select('id')->from('course_versions')->where('course_id', $fixture['courseId']))->count())->toBe(0)
        ->and($owner->table('learning_items')->whereIn('course_module_id', fn ($query) => $query->select('course_modules.id')->from('course_modules')->join('course_versions', 'course_versions.id', '=', 'course_modules.course_version_id')->where('course_versions.course_id', $fixture['courseId']))->count())->toBe(0)
        ->and($owner->table('audit_logs')->where(fn ($query) => $query
            ->where('tenant_id', $tenantId)
            ->orWhere('actor_user_id', $fixture['platformId']))->count())->toBe(0);
}

/**
 * @return array{0: array<int, Process>, 1: PDO, 2: PDO, 3: array<int, string>, 4: string}
 */
function startCourseConcurrencyWorkers(array $fixture, string $operation, int $actorId, string $role, array $arguments = []): array
{
    return startCourseConcurrencyWorkerSpecs($fixture, $actorId, $role, [
        ['operation' => $operation, 'arguments' => $arguments],
        ['operation' => $operation, 'arguments' => $arguments],
    ]);
}

/**
 * @param  array<int, array{operation: string, arguments: array<string, mixed>}>  $specs
 * @return array{0: array<int, Process>, 1: PDO, 2: PDO, 3: array<int, string>, 4: string}
 */
function startCourseConcurrencyWorkerSpecs(array $fixture, int $actorId, string $role, array $specs, ?int $lockId = null): array
{
    $connection = config('database.connections.pgsql_owner');
    $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', $connection['host'], $connection['port'], $connection['database']);
    $prefix = 'course-race-'.bin2hex(random_bytes(5));
    $readyPaths = array_map(fn (int $index): string => sys_get_temp_dir()."/{$prefix}-{$index}.ready", array_keys($specs));
    $locker = new PDO($dsn, $connection['username'], $connection['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $observer = new PDO($dsn, $connection['username'], $connection['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $assignmentOperation = collect($specs)->every(fn (array $spec): bool => $spec['operation'] === 'assignment');
    $lockTable = $assignmentOperation ? 'users' : 'course_assignments';
    $lockId ??= $assignmentOperation ? $fixture['learnerId'] : $fixture['assignmentId'];
    $locker->beginTransaction();
    $lock = $locker->prepare("SELECT id FROM {$lockTable} WHERE id = ? FOR UPDATE");
    $lock->execute([$lockId]);

    $processes = [];
    $runtimeUsername = getenv('DB_APP_USERNAME');
    $runtimePassword = getenv('DB_APP_PASSWORD');
    $ownerUsername = config('database.connections.pgsql_owner.username');
    $ownerPassword = config('database.connections.pgsql_owner.password');
    $expectedDatabase = config('database.connections.pgsql.database');
    if (! is_string($runtimeUsername) || $runtimeUsername === '' || ! is_string($runtimePassword) || $runtimePassword === '') {
        throw new RuntimeException('Course concurrency workers require the configured application database credentials.');
    }
    if (! is_string($ownerUsername) || $ownerUsername === '' || ! is_string($ownerPassword) || $ownerPassword === '') {
        throw new RuntimeException('Course concurrency workers require the configured owner database credentials.');
    }

    foreach ($readyPaths as $index => $readyPath) {
        $spec = $specs[$index];
        $processes[] = new Process([
            PHP_BINARY, base_path('tests/Support/course-concurrency-worker.php'),
            $spec['operation'], (string) $fixture['tenantId'], (string) $actorId, $role,
            json_encode($fixture, JSON_THROW_ON_ERROR), json_encode($spec['arguments'], JSON_THROW_ON_ERROR),
            $readyPath, "{$prefix}-{$index}",
        ], base_path(), timeout: 30, env: [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'pgsql',
            'DB_DATABASE' => $expectedDatabase,
            'DB_OWNER_DATABASE' => $expectedDatabase,
            'DB_URL' => '',
            'COURSE_TEST_DATABASE' => $expectedDatabase,
            'GLOBAL_TEST_DATABASE' => getenv('GLOBAL_TEST_DATABASE'),
            'DB_USERNAME' => $runtimeUsername,
            'DB_PASSWORD' => $runtimePassword,
            'DB_OWNER_USERNAME' => $ownerUsername,
            'DB_OWNER_PASSWORD' => $ownerPassword,
        ]);
        $processes[array_key_last($processes)]->start();
    }

    return [$processes, $locker, $observer, $readyPaths, $prefix];
}

function releaseConcurrentCourseWorkers(array $processes, PDO $locker, PDO $observer, array $readyPaths, string $prefix): array
{
    try {
        $deadline = microtime(true) + 12;
        do {
            if (collect($readyPaths)->every(fn (string $path): bool => is_file($path))) {
                break;
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);
        if (! collect($readyPaths)->every(fn (string $path): bool => is_file($path))) {
            throw new RuntimeException('Concurrency workers did not become ready: '.json_encode(array_map(fn (Process $process): array => [
                'running' => $process->isRunning(),
                'stdout' => $process->getOutput(),
                'stderr' => $process->getErrorOutput(),
            ], $processes), JSON_THROW_ON_ERROR));
        }

        $blocked = 0;
        do {
            $query = $observer->prepare('SELECT count(DISTINCT activity.pid)
                FROM pg_locks l
                JOIN pg_stat_activity activity ON activity.pid = l.pid
                WHERE activity.application_name LIKE ? AND NOT l.granted');
            $query->execute(["{$prefix}-%"]);
            $blocked = (int) $query->fetchColumn();
            if ($blocked === count($processes)) {
                break;
            }
            $finishedWorkers = array_filter($processes, fn (Process $process): bool => ! $process->isRunning());
            if ($finishedWorkers !== []) {
                throw new RuntimeException('A concurrency worker finished before reaching the fixture lock: '
                    .json_encode(array_map(fn (Process $process): array => [
                        'running' => $process->isRunning(),
                        'exit_code' => $process->getExitCode(),
                        'stdout' => $process->getOutput(),
                        'stderr' => $process->getErrorOutput(),
                    ], $processes), JSON_THROW_ON_ERROR));
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);
        if ($blocked !== count($processes)) {
            $activity = $observer->prepare('SELECT activity.application_name, l.locktype, l.mode, l.relation::regclass::text AS relation, l.granted
                FROM pg_locks l
                JOIN pg_stat_activity activity ON activity.pid = l.pid
                WHERE activity.application_name LIKE ?');
            $activity->execute(["{$prefix}-%"]);
            $workerActivity = $activity->fetchAll(PDO::FETCH_ASSOC);
            $workerOutput = array_map(fn (Process $process): array => [
                'running' => $process->isRunning(),
                'stdout' => $process->getOutput(),
                'stderr' => $process->getErrorOutput(),
            ], $processes);
            throw new RuntimeException('Expected both workers to wait on the fixture lock; observed '
                .json_encode(['activity' => $workerActivity, 'workers' => $workerOutput], JSON_THROW_ON_ERROR));
        }
        $locker->commit();

        $results = [];
        foreach ($processes as $process) {
            $process->wait();
            expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
            $results[] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        }

        return $results;
    } finally {
        if ($locker->inTransaction()) {
            $locker->rollBack();
        }
        foreach ($processes as $process) {
            if ($process->isRunning()) {
                $process->stop(1);
            }
        }
        foreach ($readyPaths as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}

test('concurrent duplicate Course assignment requests create one assignment and one audit event', function () {
    $fixture = seedCommittedCourseConcurrencyFixture('assignment');
    try {
        [$processes, $locker, $observer, $readyPaths, $prefix] = startCourseConcurrencyWorkers(
            $fixture, 'assignment', $fixture['adminId'], UserRole::TenantAdmin->value,
        );
        $results = releaseConcurrentCourseWorkers($processes, $locker, $observer, $readyPaths, $prefix);

        expect(collect($results)->pluck('status')->sort()->values()->all())->toBe(['conflict', 'ok'])
            ->and(collect($results)->where('status', 'ok')->pluck('assignment_id')->unique())->toHaveCount(1);
        $assignmentId = collect($results)->firstWhere('status', 'ok')['assignment_id'];
        $owner = DB::connection('pgsql_owner');
        expect($owner->table('course_assignments')->where('tenant_id', $fixture['tenantId'])->where('learner_id', $fixture['learnerId'])->where('course_id', $fixture['courseId'])->where('status', '<>', 'cancelled')->count())->toBe(1)
            ->and($owner->table('course_item_completions')->where('course_assignment_id', $assignmentId)->count())->toBe(0)
            ->and($owner->table('audit_logs')->where('action', 'course.assignment_created')->where('subject_id', (string) $assignmentId)->count())->toBe(1);
    } finally {
        cleanupCommittedCourseConcurrencyFixture($fixture);
    }
});

test('concurrent completion calls issue and return one authoritative certificate', function () {
    $fixture = seedCommittedCourseConcurrencyFixture('certificate');
    try {
        [$processes, $locker, $observer, $readyPaths, $prefix] = startCourseConcurrencyWorkers(
            $fixture, 'complete-article', $fixture['learnerId'], UserRole::User->value,
            ['item_id' => $fixture['itemIds'][1]],
        );
        $results = releaseConcurrentCourseWorkers($processes, $locker, $observer, $readyPaths, $prefix);

        expect(collect($results)->pluck('status')->unique()->all())->toBe(['ok'])
            ->and(collect($results)->pluck('certificate_id')->unique())->toHaveCount(1);
        expect(collect($results)->pluck('verification_code')->unique())->toHaveCount(1);
        $owner = DB::connection('pgsql_owner');
        $certificates = $owner->table('course_certificates')->where('course_assignment_id', $fixture['assignmentId'])->get();
        expect($certificates)->toHaveCount(1)
            ->and($certificates->pluck('verification_code')->unique())->toHaveCount(1)
            ->and($owner->table('course_item_completions')->where('course_assignment_id', $fixture['assignmentId'])->where('learning_item_id', $fixture['itemIds'][1])->count())->toBe(1)
            ->and($owner->table('audit_logs')->where('action', 'course.certificate_issued')->where('subject_id', (string) $certificates->first()->id)->count())->toBe(1);
    } finally {
        cleanupCommittedCourseConcurrencyFixture($fixture);
    }
});

test('concurrent Course Quiz starts converge on one shuffled active attempt', function () {
    $fixture = seedCommittedCourseConcurrencyFixture('quiz-start');
    try {
        [$processes, $locker, $observer, $readyPaths, $prefix] = startCourseConcurrencyWorkers(
            $fixture, 'quiz-start', $fixture['learnerId'], UserRole::User->value,
            ['item_id' => $fixture['itemIds'][0]],
        );
        $results = releaseConcurrentCourseWorkers($processes, $locker, $observer, $readyPaths, $prefix);

        expect(collect($results)->pluck('status')->unique()->all())->toBe(['ok'])
            ->and(collect($results)->pluck('attempt_id')->unique())->toHaveCount(1)
            ->and(collect($results)->pluck('question_order')->unique())->toHaveCount(1)
            ->and(collect($results)->pluck('option_orders')->unique())->toHaveCount(1)
            ->and(collect($results)->every(fn (array $result): bool => ! array_key_exists('score', $result) && ! array_key_exists('passed', $result)))->toBeTrue();
        $owner = DB::connection('pgsql_owner');
        expect($owner->table('quiz_attempts')->where('course_assignment_id', $fixture['assignmentId'])->where('learning_item_id', $fixture['itemIds'][0])->where('status', 'in_progress')->count())->toBe(1)
            ->and($owner->table('quiz_attempts')->where('course_assignment_id', $fixture['assignmentId'])->where('learning_item_id', $fixture['itemIds'][0])->value('attempt_number'))->toBe(1)
            ->and($owner->table('audit_logs')->where('action', 'course.quiz_started')->count())->toBe(1);
    } finally {
        cleanupCommittedCourseConcurrencyFixture($fixture);
    }
});

test('concurrent Tenant Admin Quiz grants issue one grant for the same exhausted state', function () {
    $fixture = seedCommittedCourseConcurrencyFixture('quiz-grant');
    try {
        [$processes, $locker, $observer, $readyPaths, $prefix] = startCourseConcurrencyWorkers(
            $fixture, 'quiz-grant', $fixture['adminId'], UserRole::TenantAdmin->value,
            ['item_id' => $fixture['itemIds'][0], 'reason' => 'Remediasi selesai.'],
        );
        $results = releaseConcurrentCourseWorkers($processes, $locker, $observer, $readyPaths, $prefix);

        expect(collect($results)->pluck('status')->sort()->values()->all())->toBe(['conflict', 'ok']);
        $owner = DB::connection('pgsql_owner');
        $grantIds = $owner->table('course_quiz_attempt_grants')->where('course_assignment_id', $fixture['assignmentId'])->where('learning_item_id', $fixture['itemIds'][0])->pluck('id');
        expect($grantIds)->toHaveCount(1)
            ->and($owner->table('course_assignments')->where('id', $fixture['assignmentId'])->value('status'))->toBe('in_progress')
            ->and($owner->table('audit_logs')->where('action', 'course.quiz_extra_attempt_granted')->whereIn('subject_id', $grantIds->map(fn ($id): string => (string) $id))->count())->toBe(1);
    } finally {
        cleanupCommittedCourseConcurrencyFixture($fixture);
    }
});

test('concurrent awareness Pretest starts converge on one active baseline attempt', function () {
    $fixture = seedCommittedCourseConcurrencyFixture('awareness-pretest-start');
    try {
        [$processes, $locker, $observer, $readyPaths, $prefix] = startCourseConcurrencyWorkers(
            $fixture, 'quiz-start', $fixture['learnerId'], UserRole::User->value,
            ['item_id' => $fixture['itemIds'][0]],
        );
        $results = releaseConcurrentCourseWorkers($processes, $locker, $observer, $readyPaths, $prefix);

        expect(collect($results)->pluck('status')->unique()->all())->toBe(['ok'])
            ->and(collect($results)->pluck('attempt_id')->unique())->toHaveCount(1)
            ->and(DB::connection('pgsql_owner')->table('quiz_attempts')
                ->where('course_assignment_id', $fixture['assignmentId'])->count())->toBe(1);
    } finally {
        cleanupCommittedCourseConcurrencyFixture($fixture);
    }
});

test('concurrent awareness Pretest submissions establish one immutable baseline completion', function () {
    $fixture = seedCommittedCourseConcurrencyFixture('awareness-pretest-submit');
    try {
        $attemptId = (int) DB::connection('pgsql_owner')->table('quiz_attempts')
            ->where('course_assignment_id', $fixture['assignmentId'])->value('id');
        [$processes, $locker, $observer, $readyPaths, $prefix] = startCourseConcurrencyWorkers(
            $fixture, 'quiz-submit', $fixture['learnerId'], UserRole::User->value,
            ['item_id' => $fixture['itemIds'][0], 'attempt_id' => $attemptId, 'answers' => [$fixture['questionId'] => 1]],
        );
        $results = releaseConcurrentCourseWorkers($processes, $locker, $observer, $readyPaths, $prefix);
        $owner = DB::connection('pgsql_owner');

        expect(collect($results)->pluck('worker_status')->unique()->all())->toBe(['ok'])
            ->and(collect($results)->pluck('attempt_id')->unique())->toHaveCount(1)
            ->and($owner->table('quiz_attempts')->where('course_assignment_id', $fixture['assignmentId'])->where('status', 'submitted')->count())->toBe(1)
            ->and($owner->table('course_item_completions')->where('course_assignment_id', $fixture['assignmentId'])->where('learning_item_id', $fixture['itemIds'][0])->count())->toBe(1)
            ->and($owner->table('audit_logs')->where('action', 'course.quiz_submitted')->where('subject_id', (string) $attemptId)->count())->toBe(1);
    } finally {
        cleanupCommittedCourseConcurrencyFixture($fixture);
    }
});

test('concurrent final Posttest starts converge on exactly one third attempt', function () {
    $fixture = seedCommittedCourseConcurrencyFixture('awareness-posttest-final-start');
    try {
        [$processes, $locker, $observer, $readyPaths, $prefix] = startCourseConcurrencyWorkers(
            $fixture, 'quiz-start', $fixture['learnerId'], UserRole::User->value,
            ['item_id' => $fixture['itemIds'][0]],
        );
        $results = releaseConcurrentCourseWorkers($processes, $locker, $observer, $readyPaths, $prefix);

        expect(collect($results)->pluck('status')->unique()->all())->toBe(['ok'])
            ->and(collect($results)->pluck('attempt_id')->unique())->toHaveCount(1)
            ->and(collect($results)->pluck('attempt_number')->unique()->all())->toBe([3])
            ->and(DB::connection('pgsql_owner')->table('quiz_attempts')->where('course_assignment_id', $fixture['assignmentId'])->count())->toBe(3);
    } finally {
        cleanupCommittedCourseConcurrencyFixture($fixture);
    }
});

test('concurrent third Posttest submissions exhaust once without completion or certificate', function () {
    $fixture = seedCommittedCourseConcurrencyFixture('awareness-posttest-third-submit');
    try {
        $attemptId = (int) DB::connection('pgsql_owner')->table('quiz_attempts')
            ->where('course_assignment_id', $fixture['assignmentId'])->where('attempt_number', 3)->value('id');
        [$processes, $locker, $observer, $readyPaths, $prefix] = startCourseConcurrencyWorkers(
            $fixture, 'quiz-submit', $fixture['learnerId'], UserRole::User->value,
            ['item_id' => $fixture['itemIds'][0], 'attempt_id' => $attemptId, 'answers' => [$fixture['questionId'] => 1]],
        );
        $results = releaseConcurrentCourseWorkers($processes, $locker, $observer, $readyPaths, $prefix);
        $owner = DB::connection('pgsql_owner');

        expect(collect($results)->pluck('worker_status')->unique()->all())->toBe(['ok'])
            ->and(collect($results)->pluck('assignment_status')->unique()->all())->toBe(['needs_attention'])
            ->and($owner->table('quiz_attempts')->where('course_assignment_id', $fixture['assignmentId'])->where('status', 'submitted')->count())->toBe(3)
            ->and($owner->table('course_assignments')->where('id', $fixture['assignmentId'])->value('status'))->toBe('needs_attention')
            ->and($owner->table('course_item_completions')->where('course_assignment_id', $fixture['assignmentId'])->count())->toBe(0)
            ->and($owner->table('course_certificates')->where('course_assignment_id', $fixture['assignmentId'])->count())->toBe(0)
            ->and($owner->table('audit_logs')->where('action', 'course.quiz_submitted')->where('subject_id', (string) $attemptId)->count())->toBe(1);
    } finally {
        cleanupCommittedCourseConcurrencyFixture($fixture);
    }
});

test('Posttest cooldown boundary race creates at most one active retry', function () {
    $fixture = seedCommittedCourseConcurrencyFixture('awareness-posttest-cooldown');
    try {
        [$processes, $locker, $observer, $readyPaths, $prefix] = startCourseConcurrencyWorkers(
            $fixture, 'quiz-start', $fixture['learnerId'], UserRole::User->value,
            ['item_id' => $fixture['itemIds'][0]],
        );
        $results = releaseConcurrentCourseWorkers($processes, $locker, $observer, $readyPaths, $prefix);

        expect(collect($results)->pluck('status')->unique()->all())->toBe(['ok'])
            ->and(collect($results)->pluck('attempt_id')->unique())->toHaveCount(1)
            ->and(DB::connection('pgsql_owner')->table('quiz_attempts')->where('course_assignment_id', $fixture['assignmentId'])->where('status', 'in_progress')->count())->toBe(1);
    } finally {
        cleanupCommittedCourseConcurrencyFixture($fixture);
    }
});

test('concurrent grants cannot bypass the absolute Awareness Posttest maximum', function () {
    $fixture = seedCommittedCourseConcurrencyFixture('awareness-posttest-grant');
    try {
        [$processes, $locker, $observer, $readyPaths, $prefix] = startCourseConcurrencyWorkers(
            $fixture, 'quiz-grant', $fixture['adminId'], UserRole::TenantAdmin->value,
            ['item_id' => $fixture['itemIds'][0], 'reason' => 'Tidak boleh menambah Posttest.'],
        );
        $results = releaseConcurrentCourseWorkers($processes, $locker, $observer, $readyPaths, $prefix);

        expect(collect($results)->pluck('status')->unique()->all())->toBe(['conflict'])
            ->and(DB::connection('pgsql_owner')->table('course_quiz_attempt_grants')
                ->where('course_assignment_id', $fixture['assignmentId'])->count())->toBe(0);
    } finally {
        cleanupCommittedCourseConcurrencyFixture($fixture);
    }
});

test('concurrent duplicate Video telemetry cannot inflate unique coverage or completion evidence', function () {
    $fixture = seedCommittedCourseConcurrencyFixture('video');
    try {
        [$processes, $locker, $observer, $readyPaths, $prefix] = startCourseConcurrencyWorkers(
            $fixture, 'video-event', $fixture['learnerId'], UserRole::User->value,
            [
                'item_id' => $fixture['itemIds'][0], 'session_id' => $fixture['videoSessionId'],
                'sequence' => 9, 'from_seconds' => 80, 'to_seconds' => 90,
                'client_elapsed_ms' => 90000, 'player_state' => 'ended',
            ],
        );
        $results = releaseConcurrentCourseWorkers($processes, $locker, $observer, $readyPaths, $prefix);

        expect(collect($results)->where('credited', true)->count())->toBe(1, json_encode($results, JSON_THROW_ON_ERROR))
            ->and(collect($results)->pluck('covered_duration_ms')->unique()->all())->toBe([90000])
            ->and(collect($results)->pluck('completed')->unique()->all())->toBe([true]);
        $owner = DB::connection('pgsql_owner');
        $progress = $owner->table('course_video_progress')->where('course_assignment_id', $fixture['assignmentId'])->where('learning_item_id', $fixture['itemIds'][0])->first();
        expect($progress)->not->toBeNull()
            ->and((int) $progress->covered_duration_ms)->toBe(90000)
            ->and((int) $owner->table('course_item_completions')->where('course_assignment_id', $fixture['assignmentId'])->where('learning_item_id', $fixture['itemIds'][0])->count())->toBe(1)
            ->and($owner->table('course_assignments')->where('id', $fixture['assignmentId'])->value('status'))->toBe('in_progress')
            ->and($owner->table('course_certificates')->where('course_assignment_id', $fixture['assignmentId'])->count())->toBe(0);
    } finally {
        cleanupCommittedCourseConcurrencyFixture($fixture);
    }
});

test('Video race A concurrent session starts leave exactly one credit authority', function () {
    $fixture = seedCommittedCourseConcurrencyFixture('video');
    try {
        [$processes, $locker, $observer, $readyPaths, $prefix] = startCourseConcurrencyWorkers(
            $fixture,
            'video-session',
            $fixture['learnerId'],
            UserRole::User->value,
            ['item_id' => $fixture['itemIds'][0]],
        );
        $results = releaseConcurrentCourseWorkers($processes, $locker, $observer, $readyPaths, $prefix);
        $owner = DB::connection('pgsql_owner');

        expect(collect($results)->pluck('status')->unique()->all())->toBe(['ok'])
            ->and(collect($results)->pluck('session_id')->unique())->toHaveCount(2)
            ->and($owner->table('course_video_playback_sessions')->where('course_assignment_id', $fixture['assignmentId'])->count())->toBe(3)
            ->and($owner->table('course_video_playback_sessions')->where('course_assignment_id', $fixture['assignmentId'])->where('is_credit_authoritative', true)->count())->toBe(1);
    } finally {
        cleanupCommittedCourseConcurrencyFixture($fixture);
    }
});

test('Video race B stale event versus takeover never lets the replaced session add credit', function () {
    $fixture = seedCommittedCourseConcurrencyFixture('video');
    try {
        [$processes, $locker, $observer, $readyPaths, $prefix] = startCourseConcurrencyWorkerSpecs(
            $fixture,
            $fixture['learnerId'],
            UserRole::User->value,
            [
                ['operation' => 'video-event', 'arguments' => [
                    'item_id' => $fixture['itemIds'][0], 'session_id' => $fixture['videoSessionId'],
                    'sequence' => 9, 'from_seconds' => 80, 'to_seconds' => 90,
                    'client_elapsed_ms' => 90000, 'player_state' => 'playing',
                ]],
                ['operation' => 'video-session', 'arguments' => ['item_id' => $fixture['itemIds'][0]]],
            ],
        );
        $results = releaseConcurrentCourseWorkers($processes, $locker, $observer, $readyPaths, $prefix);
        $owner = DB::connection('pgsql_owner');
        $event = collect($results)->first(fn (array $result): bool => array_key_exists('credited', $result));
        $newSessionId = collect($results)->first(fn (array $result): bool => array_key_exists('session_id', $result))['session_id'];
        $coverage = (int) $owner->table('course_video_progress')->where('course_assignment_id', $fixture['assignmentId'])->value('covered_duration_ms');

        expect($coverage)->toBeIn([80000, 90000])
            ->and($event['credited'])->toBe($coverage === 90000)
            ->and($owner->table('course_video_playback_sessions')->where('id', $newSessionId)->value('is_credit_authoritative'))->toBeTrue()
            ->and($owner->table('course_video_playback_sessions')->where('id', $fixture['videoSessionId'])->value('is_credit_authoritative'))->toBeFalse();
    } finally {
        cleanupCommittedCourseConcurrencyFixture($fixture);
    }
});

test('Video race C disjoint old and current ranges credit only the current authority', function () {
    $fixture = seedCommittedCourseConcurrencyFixture('video');
    try {
        $owner = DB::connection('pgsql_owner');
        $owner->table('course_video_playback_sessions')->where('id', $fixture['videoSessionId'])->update(['is_credit_authoritative' => false]);
        $currentId = (string) Str::uuid();
        $owner->table('course_video_playback_sessions')->insert([
            'id' => $currentId, 'tenant_id' => $fixture['tenantId'], 'course_assignment_id' => $fixture['assignmentId'],
            'learning_item_id' => $fixture['itemIds'][0], 'is_credit_authoritative' => true,
            'last_sequence' => 1, 'last_position_ms' => 90000, 'last_client_elapsed_ms' => 90000,
            'last_server_received_at' => DB::raw("CURRENT_TIMESTAMP - INTERVAL '10 seconds'"),
            'expires_at' => DB::raw("CURRENT_TIMESTAMP + INTERVAL '5 minutes'"),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        [$processes, $locker, $observer, $readyPaths, $prefix] = startCourseConcurrencyWorkerSpecs(
            $fixture,
            $fixture['learnerId'],
            UserRole::User->value,
            [
                ['operation' => 'video-event', 'arguments' => ['item_id' => $fixture['itemIds'][0], 'session_id' => $fixture['videoSessionId'], 'sequence' => 9, 'from_seconds' => 80, 'to_seconds' => 90, 'client_elapsed_ms' => 90000, 'player_state' => 'playing']],
                ['operation' => 'video-event', 'arguments' => ['item_id' => $fixture['itemIds'][0], 'session_id' => $currentId, 'sequence' => 2, 'from_seconds' => 90, 'to_seconds' => 100, 'client_elapsed_ms' => 100000, 'player_state' => 'ended']],
            ],
        );
        $results = releaseConcurrentCourseWorkers($processes, $locker, $observer, $readyPaths, $prefix);

        expect(collect($results)->where('credited', true))->toHaveCount(1, json_encode($results, JSON_THROW_ON_ERROR))
            ->and(collect($results)->firstWhere('credited', true)['covered_duration_ms'])->toBe(90000)
            ->and((int) $owner->table('course_video_progress')->where('course_assignment_id', $fixture['assignmentId'])->value('covered_duration_ms'))->toBe(90000);
    } finally {
        cleanupCommittedCourseConcurrencyFixture($fixture);
    }
});

test('Video race D near threshold creates exactly one completion from the current session', function () {
    $fixture = seedCommittedCourseConcurrencyFixture('video');
    try {
        $owner = DB::connection('pgsql_owner');
        $owner->table('course_video_playback_sessions')->where('id', $fixture['videoSessionId'])->update(['is_credit_authoritative' => false]);
        $currentId = (string) Str::uuid();
        $owner->table('course_video_playback_sessions')->insert([
            'id' => $currentId, 'tenant_id' => $fixture['tenantId'], 'course_assignment_id' => $fixture['assignmentId'],
            'learning_item_id' => $fixture['itemIds'][0], 'is_credit_authoritative' => true,
            'last_sequence' => 8, 'last_position_ms' => 80000, 'last_client_elapsed_ms' => 80000,
            'last_server_received_at' => DB::raw("CURRENT_TIMESTAMP - INTERVAL '10 seconds'"),
            'expires_at' => DB::raw("CURRENT_TIMESTAMP + INTERVAL '5 minutes'"),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $arguments = fn (string $sessionId): array => ['item_id' => $fixture['itemIds'][0], 'session_id' => $sessionId, 'sequence' => 9, 'from_seconds' => 80, 'to_seconds' => 90, 'client_elapsed_ms' => 90000, 'player_state' => 'ended'];
        [$processes, $locker, $observer, $readyPaths, $prefix] = startCourseConcurrencyWorkerSpecs(
            $fixture,
            $fixture['learnerId'],
            UserRole::User->value,
            [
                ['operation' => 'video-event', 'arguments' => $arguments($fixture['videoSessionId'])],
                ['operation' => 'video-event', 'arguments' => $arguments($currentId)],
            ],
        );
        $results = releaseConcurrentCourseWorkers($processes, $locker, $observer, $readyPaths, $prefix);

        expect(collect($results)->where('credited', true))->toHaveCount(1, json_encode($results, JSON_THROW_ON_ERROR))
            ->and(collect($results)->firstWhere('credited', true)['completed'])->toBeTrue()
            ->and($owner->table('course_item_completions')->where('course_assignment_id', $fixture['assignmentId'])->where('learning_item_id', $fixture['itemIds'][0])->count())->toBe(1);
    } finally {
        cleanupCommittedCourseConcurrencyFixture($fixture);
    }
});

test('Video race E concurrent fresh recurring sessions cannot inherit historical evidence', function () {
    $fixture = seedCommittedCourseConcurrencyFixture('video');
    try {
        $owner = DB::connection('pgsql_owner');
        $owner->table('course_assignments')->where('id', $fixture['assignmentId'])->update(['status' => 'in_progress', 'started_at' => now()->subHour(), 'updated_at' => now()]);
        $owner->table('course_assignments')->where('id', $fixture['assignmentId'])->update(['status' => 'completed', 'completed_at' => now(), 'updated_at' => now()]);
        $freshId = $owner->table('course_assignments')->insertGetId([
            'tenant_id' => $fixture['tenantId'], 'learner_id' => $fixture['learnerId'], 'course_id' => $fixture['courseId'],
            'course_version_id' => $fixture['versionId'], 'assigned_by' => $fixture['adminId'], 'status' => 'assigned',
            'assigned_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        [$processes, $locker, $observer, $readyPaths, $prefix] = startCourseConcurrencyWorkerSpecs(
            $fixture,
            $fixture['learnerId'],
            UserRole::User->value,
            [
                ['operation' => 'video-session', 'arguments' => ['assignment_id' => $freshId, 'item_id' => $fixture['itemIds'][0]]],
                ['operation' => 'video-session', 'arguments' => ['assignment_id' => $freshId, 'item_id' => $fixture['itemIds'][0]]],
            ],
            $freshId,
        );
        $results = releaseConcurrentCourseWorkers($processes, $locker, $observer, $readyPaths, $prefix);
        $projection = app(CourseLearnerReadModel::class)->course(
            User::query()->findOrFail($fixture['learnerId']),
            CourseAssignment::query()->findOrFail($freshId),
            $fixture['itemIds'][0],
        );

        expect(collect($results)->pluck('status')->unique()->all())->toBe(['ok'])
            ->and($projection['requested_item']['video']['resume_position_seconds'])->toBe(0.0)
            ->and($owner->table('course_video_playback_sessions')->where('course_assignment_id', $fixture['assignmentId'])->value('last_position_ms'))->toBe(80000)
            ->and($owner->table('course_video_playback_sessions')->where('course_assignment_id', $freshId)->whereNotNull('last_position_ms')->count())->toBe(0)
            ->and($owner->table('course_video_playback_sessions')->where('course_assignment_id', $freshId)->where('is_credit_authoritative', true)->count())->toBe(1);
    } finally {
        cleanupCommittedCourseConcurrencyFixture($fixture);
    }
});

function startCourseLifecycleWorker(
    array $fixture,
    string $operation,
    int $actorId,
    string $role,
    array $arguments = [],
): array {
    $expectedDatabase = config('database.connections.pgsql.database');
    $runtimeUsername = getenv('DB_APP_USERNAME');
    $runtimePassword = getenv('DB_APP_PASSWORD');
    $ownerUsername = config('database.connections.pgsql_owner.username');
    $ownerPassword = config('database.connections.pgsql_owner.password');
    $prefix = 'course-lifecycle-'.bin2hex(random_bytes(5));
    $readyPath = sys_get_temp_dir()."/{$prefix}.ready";
    $releasePath = sys_get_temp_dir()."/{$prefix}.release";

    if (! is_string($runtimeUsername) || $runtimeUsername === ''
        || ! is_string($runtimePassword) || $runtimePassword === ''
        || ! is_string($ownerUsername) || $ownerUsername === ''
        || ! is_string($ownerPassword) || $ownerPassword === '') {
        throw new RuntimeException('Course lifecycle workers require configured application and owner database credentials.');
    }

    $process = new Process([
        PHP_BINARY, base_path('tests/Support/course-lifecycle-lock-worker.php'),
        $operation, (string) $fixture['tenantId'], (string) $actorId, $role,
        json_encode($fixture, JSON_THROW_ON_ERROR), json_encode($arguments, JSON_THROW_ON_ERROR),
        $readyPath, $prefix, $releasePath,
    ], base_path(), timeout: 30, env: [
        'APP_ENV' => 'testing',
        'DB_CONNECTION' => 'pgsql',
        'DB_DATABASE' => $expectedDatabase,
        'DB_OWNER_DATABASE' => $expectedDatabase,
        'DB_URL' => '',
        'COURSE_TEST_DATABASE' => $expectedDatabase,
        'GLOBAL_TEST_DATABASE' => getenv('GLOBAL_TEST_DATABASE'),
        'DB_USERNAME' => $runtimeUsername,
        'DB_PASSWORD' => $runtimePassword,
        'DB_OWNER_USERNAME' => $ownerUsername,
        'DB_OWNER_PASSWORD' => $ownerPassword,
    ]);
    $process->start();

    return compact('process', 'readyPath', 'releasePath', 'prefix');
}

function courseLifecycleObserver(): PDO
{
    $connection = config('database.connections.pgsql_owner');

    return new PDO(
        sprintf('pgsql:host=%s;port=%s;dbname=%s', $connection['host'], $connection['port'], $connection['database']),
        $connection['username'],
        $connection['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

function waitForCourseLifecycleReady(array $worker): void
{
    $deadline = microtime(true) + 12;
    while (! is_file($worker['readyPath']) && microtime(true) < $deadline) {
        if (! $worker['process']->isRunning()) {
            throw new RuntimeException('Course lifecycle worker exited before its ready signal: '
                .$worker['process']->getErrorOutput().$worker['process']->getOutput());
        }
        usleep(20_000);
    }

    if (! is_file($worker['readyPath'])) {
        throw new RuntimeException('Timed out waiting for a Course lifecycle worker ready signal.');
    }
}

function waitForCourseLifecycleLockWait(PDO $observer, array $worker, ?string $lockType = null): void
{
    $deadline = microtime(true) + 12;
    do {
        if ($lockType === null) {
            $query = $observer->prepare('SELECT count(*) FROM pg_locks locks
                JOIN pg_stat_activity activity ON activity.pid = locks.pid
                WHERE activity.application_name = ? AND NOT locks.granted');
        } else {
            $query = $observer->prepare('SELECT count(*) FROM pg_locks locks
                JOIN pg_stat_activity activity ON activity.pid = locks.pid
                WHERE activity.application_name = ? AND locks.locktype = ? AND NOT locks.granted');
        }
        $lockType === null ? $query->execute([$worker['prefix']]) : $query->execute([$worker['prefix'], $lockType]);
        if ((int) $query->fetchColumn() > 0) {
            return;
        }
        if (! $worker['process']->isRunning()) {
            throw new RuntimeException('Course lifecycle worker exited before waiting for its lock: '
                .$worker['process']->getErrorOutput().$worker['process']->getOutput());
        }
        usleep(20_000);
    } while (microtime(true) < $deadline);

    $activity = $observer->prepare('SELECT locks.locktype, locks.mode, locks.granted, locks.relation::regclass::text AS relation
        FROM pg_locks locks JOIN pg_stat_activity activity ON activity.pid = locks.pid
        WHERE activity.application_name = ?');
    $activity->execute([$worker['prefix']]);
    throw new RuntimeException('Course lifecycle worker did not enter the expected lock wait: '
        .json_encode([
            'activity' => $activity->fetchAll(PDO::FETCH_ASSOC),
            'stdout' => $worker['process']->getOutput(),
            'stderr' => $worker['process']->getErrorOutput(),
        ], JSON_THROW_ON_ERROR));
}

function stopCourseLifecycleWorker(array $worker): void
{
    if ($worker['process']->isRunning()) {
        $worker['process']->stop(1);
    }
    foreach (['readyPath', 'releasePath'] as $pathKey) {
        if (is_file($worker[$pathKey])) {
            unlink($worker[$pathKey]);
        }
    }
}

function waitForCourseLifecycleAdvisoryLock(PDO $observer, array $worker): void
{
    $deadline = microtime(true) + 12;
    do {
        $query = $observer->prepare('SELECT count(*) FROM pg_locks locks
            JOIN pg_stat_activity activity ON activity.pid = locks.pid
            WHERE activity.application_name = ? AND locks.locktype = \'advisory\' AND locks.granted');
        $query->execute([$worker['prefix']]);
        if ((int) $query->fetchColumn() > 0) {
            return;
        }
        if (! $worker['process']->isRunning()) {
            throw new RuntimeException('Lifecycle worker exited before acquiring the Course advisory lock: '
                .$worker['process']->getErrorOutput().$worker['process']->getOutput());
        }
        usleep(20_000);
    } while (microtime(true) < $deadline);

    throw new RuntimeException('Lifecycle worker did not acquire the Course advisory lock.');
}

function prepareCourseLifecycleDraft(array $fixture, bool $withVideo = false): int
{
    $owner = DB::connection('pgsql_owner');

    return $owner->transaction(function () use ($owner, $fixture, $withVideo): int {
        $owner->statement('SET CONSTRAINTS ALL DEFERRED');
        $draftId = $owner->table('course_versions')->insertGetId([
            'course_id' => $fixture['courseId'],
            'version_number' => 2,
            'based_on_version_id' => $fixture['versionId'],
            'state' => 'draft',
            'title' => 'Course Retirement Race Draft',
            'learning_objectives' => '[]',
            'content_owner_id' => $fixture['platformId'],
            'last_reviewed_on' => now()->toDateString(),
            'review_due_on' => now()->addYear()->toDateString(),
            'created_by' => $fixture['platformId'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $owner->table('course_version_references')->insert([
            'course_version_id' => $draftId,
            'label' => 'Course concurrency fixture reference',
            'url' => 'https://example.test/course-concurrency',
            'position' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $moduleId = $owner->table('course_modules')->insertGetId([
            'course_version_id' => $draftId,
            'title' => 'Draft Module',
            'position' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $articleId = $owner->table('learning_items')->insertGetId([
            'course_module_id' => $moduleId,
            'type' => 'article',
            'title' => 'Required Article',
            'position' => 1,
            'is_required' => true,
            'estimated_duration_seconds' => 60,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $owner->table('article_contents')->insert([
            'learning_item_id' => $articleId,
            'content_html' => '<p>Retirement race test content.</p>',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($withVideo) {
            $videoId = $owner->table('learning_items')->insertGetId([
                'course_module_id' => $moduleId,
                'type' => 'video',
                'title' => 'Draft Video',
                'position' => 2,
                'is_required' => false,
                'estimated_duration_seconds' => 60,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $owner->table('video_contents')->insert([
                'learning_item_id' => $videoId,
                'source_type' => 'youtube',
                'external_video_id' => 'AbCdEf123',
                'duration_seconds' => 60,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $owner->table('courses')->where('id', $fixture['courseId'])->update([
            'current_draft_version_id' => $draftId,
            'next_version_number' => 3,
            'updated_at' => now(),
        ]);
        $topicId = $owner->table('awareness_topics')->insertGetId([
            'code' => 'course-race-topic-'.$fixture['courseId'],
            'name' => 'Course Race Topic',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $owner->table('awareness_topics')->insert([
            'code' => 'course-race-topic-alt-'.$fixture['courseId'],
            'name' => 'Course Race Topic Alternative',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $audienceId = $owner->table('awareness_audiences')->insertGetId([
            'code' => 'course-race-audience-'.$fixture['courseId'],
            'name' => 'Course Race Audience',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $owner->table('course_version_awareness_topics')->insert([
            'course_version_id' => $draftId,
            'awareness_topic_id' => $topicId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $owner->table('course_version_awareness_audiences')->insert([
            'course_version_id' => $draftId,
            'awareness_audience_id' => $audienceId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $owner->statement('SET CONSTRAINTS ALL IMMEDIATE');

        return $draftId;
    });
}

/**
 * Start the first real service behind a Course row lock, then prove the second
 * independent worker is blocked on the lifecycle advisory lock before release.
 *
 * @return array{0: array<string, mixed>, 1: array<string, mixed>}
 */
function runOrderedCourseLifecycleRace(
    array $fixture,
    string $firstOperation,
    int $firstActorId,
    string $firstRole,
    array $firstArguments,
    string $secondOperation,
    int $secondActorId,
    string $secondRole,
    array $secondArguments = [],
): array {
    $locker = courseLifecycleObserver();
    $observer = courseLifecycleObserver();
    $locker->beginTransaction();
    $lock = $locker->prepare('SELECT id FROM courses WHERE id = ? FOR UPDATE');
    $lock->execute([$fixture['courseId']]);
    $first = null;
    $second = null;

    try {
        $first = startCourseLifecycleWorker($fixture, $firstOperation, $firstActorId, $firstRole, $firstArguments);
        waitForCourseLifecycleReady($first);
        waitForCourseLifecycleAdvisoryLock($observer, $first);

        $second = startCourseLifecycleWorker($fixture, $secondOperation, $secondActorId, $secondRole, $secondArguments);
        waitForCourseLifecycleReady($second);
        waitForCourseLifecycleLockWait($observer, $second, 'advisory');

        $locker->commit();
        foreach ([$first, $second] as $worker) {
            $worker['process']->wait();
            expect($worker['process']->isSuccessful())->toBeTrue($worker['process']->getErrorOutput());
        }

        return [
            json_decode($first['process']->getOutput(), true, flags: JSON_THROW_ON_ERROR),
            json_decode($second['process']->getOutput(), true, flags: JSON_THROW_ON_ERROR),
        ];
    } finally {
        if ($locker->inTransaction()) {
            $locker->rollBack();
        }
        foreach ([$first, $second] as $worker) {
            if ($worker !== null) {
                stopCourseLifecycleWorker($worker);
            }
        }
    }
}

test('Course lifecycle lock rejects unsupported Course IDs', function () {
    expect(fn () => DB::transaction(fn () => app(CourseLifecycleLock::class)->lock(2_147_483_648)))
        ->toThrow(LogicException::class, 'outside the supported advisory-lock key range');
});

test('Tenant Admin assignment acquires the lifecycle lock before Platform lifecycle update', function () {
    $fixture = seedCommittedCourseConcurrencyFixture('assignment');
    $observer = courseLifecycleObserver();
    $assignmentWorker = null;
    $platformWorker = null;
    $learnerLocker = null;

    try {
        $learnerLocker = courseLifecycleObserver();
        $learnerLocker->beginTransaction();
        $lockLearner = $learnerLocker->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE');
        $lockLearner->execute([$fixture['learnerId']]);

        $assignmentWorker = startCourseLifecycleWorker(
            $fixture,
            'assignment',
            $fixture['adminId'],
            UserRole::TenantAdmin->value,
        );
        waitForCourseLifecycleReady($assignmentWorker);
        waitForCourseLifecycleLockWait($observer, $assignmentWorker);

        $advisory = $observer->prepare('SELECT count(*) FROM pg_locks locks
            JOIN pg_stat_activity activity ON activity.pid = locks.pid
            WHERE activity.application_name = ? AND locks.locktype = \'advisory\' AND locks.granted');
        $advisory->execute([$assignmentWorker['prefix']]);
        expect((int) $advisory->fetchColumn())->toBe(1);

        $platformWorker = startCourseLifecycleWorker(
            $fixture,
            'platform-lifecycle',
            $fixture['platformId'],
            UserRole::SuperAdmin->value,
        );
        waitForCourseLifecycleLockWait($observer, $platformWorker, 'advisory');

        $learnerLocker->commit();
        $assignmentWorker['process']->wait();
        expect($assignmentWorker['process']->isSuccessful())->toBeTrue($assignmentWorker['process']->getErrorOutput());
        $assignment = json_decode($assignmentWorker['process']->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        expect($assignment['status'])->toBe('ok');

        waitForCourseLifecycleReady($platformWorker);
        file_put_contents($platformWorker['releasePath'], 'release');
        $platformWorker['process']->wait();
        expect($platformWorker['process']->isSuccessful())->toBeTrue($platformWorker['process']->getErrorOutput())
            ->and(json_decode($platformWorker['process']->getOutput(), true, flags: JSON_THROW_ON_ERROR)['status'])->toBe('ok');

        $owner = DB::connection('pgsql_owner');
        expect($owner->table('course_assignments')->where('course_id', $fixture['courseId'])->where('status', '<>', 'cancelled')->count())->toBe(1)
            ->and($owner->table('courses')->where('id', $fixture['courseId'])->value('retired_by'))->toBe($fixture['platformId']);
    } finally {
        if ($learnerLocker?->inTransaction()) {
            $learnerLocker->rollBack();
        }
        if ($assignmentWorker !== null) {
            stopCourseLifecycleWorker($assignmentWorker);
        }
        if ($platformWorker !== null) {
            if (is_array($platformWorker) && isset($platformWorker['releasePath'])) {
                file_put_contents($platformWorker['releasePath'], 'release');
            }
            stopCourseLifecycleWorker($platformWorker);
        }
        cleanupCommittedCourseConcurrencyFixture($fixture);
    }
});

test('Platform lifecycle update revalidates Tenant Admin assignment after the shared lock', function () {
    $fixture = seedCommittedCourseConcurrencyFixture('assignment');
    $observer = courseLifecycleObserver();
    $platformWorker = null;
    $assignmentWorker = null;

    try {
        $platformWorker = startCourseLifecycleWorker(
            $fixture,
            'platform-lifecycle',
            $fixture['platformId'],
            UserRole::SuperAdmin->value,
        );
        waitForCourseLifecycleReady($platformWorker);

        $assignmentWorker = startCourseLifecycleWorker(
            $fixture,
            'assignment',
            $fixture['adminId'],
            UserRole::TenantAdmin->value,
        );
        waitForCourseLifecycleLockWait($observer, $assignmentWorker, 'advisory');

        file_put_contents($platformWorker['releasePath'], 'release');
        $platformWorker['process']->wait();
        expect($platformWorker['process']->isSuccessful())->toBeTrue($platformWorker['process']->getErrorOutput());

        $assignmentWorker['process']->wait();
        expect($assignmentWorker['process']->isSuccessful())->toBeTrue($assignmentWorker['process']->getErrorOutput());
        $assignment = json_decode($assignmentWorker['process']->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        expect($assignment['status'])->toBe('conflict');

        $owner = DB::connection('pgsql_owner');
        expect($owner->table('courses')->where('id', $fixture['courseId'])->value('retired_by'))->toBe($fixture['platformId'])
            ->and($owner->table('course_assignments')->where('course_id', $fixture['courseId'])->count())->toBe(0);
    } finally {
        foreach ([$platformWorker, $assignmentWorker] as $worker) {
            if ($worker !== null) {
                if ($worker === $platformWorker) {
                    file_put_contents($worker['releasePath'], 'release');
                }
                stopCourseLifecycleWorker($worker);
            }
        }
        cleanupCommittedCourseConcurrencyFixture($fixture);
    }
});

test('actual assignment-first retirement race commits assignment before retirement', function () {
    $fixture = seedCommittedCourseConcurrencyFixture('assignment');

    try {
        [$assignment, $retirement] = runOrderedCourseLifecycleRace(
            $fixture,
            'assignment',
            $fixture['adminId'],
            UserRole::TenantAdmin->value,
            [],
            'retire',
            $fixture['platformId'],
            UserRole::SuperAdmin->value,
        );

        $owner = DB::connection('pgsql_owner');
        expect($assignment['status'])->toBe('ok')
            ->and($retirement['status'])->toBe('ok')
            ->and($owner->table('course_assignments')->where('course_id', $fixture['courseId'])->where('status', '<>', 'cancelled')->count())->toBe(1)
            ->and($owner->table('courses')->where('id', $fixture['courseId'])->value('retired_by'))->toBe($fixture['platformId']);
    } finally {
        cleanupCommittedCourseConcurrencyFixture($fixture);
    }
});

test('actual retirement-first assignment race rejects assignment after retirement commits', function () {
    $fixture = seedCommittedCourseConcurrencyFixture('assignment');

    try {
        [$retirement, $assignment] = runOrderedCourseLifecycleRace(
            $fixture,
            'retire',
            $fixture['platformId'],
            UserRole::SuperAdmin->value,
            [],
            'assignment',
            $fixture['adminId'],
            UserRole::TenantAdmin->value,
        );

        $owner = DB::connection('pgsql_owner');
        expect($retirement['status'])->toBe('ok')
            ->and($assignment['status'])->toBe('conflict')
            ->and($owner->table('courses')->where('id', $fixture['courseId'])->whereNotNull('retired_at')->exists())->toBeTrue()
            ->and($owner->table('course_assignments')->where('course_id', $fixture['courseId'])->count())->toBe(0);
    } finally {
        cleanupCommittedCourseConcurrencyFixture($fixture);
    }
});

test('actual publication-first retirement race publishes before retirement', function () {
    $fixture = seedCommittedCourseConcurrencyFixture('assignment');
    $draftId = prepareCourseLifecycleDraft($fixture);

    try {
        [$publication, $retirement] = runOrderedCourseLifecycleRace(
            $fixture,
            'publish',
            $fixture['platformId'],
            UserRole::SuperAdmin->value,
            ['version_id' => $draftId],
            'retire',
            $fixture['platformId'],
            UserRole::SuperAdmin->value,
        );

        $owner = DB::connection('pgsql_owner');
        expect($publication['status'])->toBe('ok')
            ->and($retirement['status'])->toBe('ok')
            ->and($owner->table('course_versions')->where('id', $draftId)->value('state'))->toBe('published')
            ->and($owner->table('courses')->where('id', $fixture['courseId'])->value('current_published_version_id'))->toBe($draftId);
    } finally {
        cleanupCommittedCourseConcurrencyFixture($fixture);
    }
});

test('actual retirement-first publication race rejects publication after retirement', function () {
    $fixture = seedCommittedCourseConcurrencyFixture('assignment');
    $draftId = prepareCourseLifecycleDraft($fixture);

    try {
        [$retirement, $publication] = runOrderedCourseLifecycleRace(
            $fixture,
            'retire',
            $fixture['platformId'],
            UserRole::SuperAdmin->value,
            [],
            'publish',
            $fixture['platformId'],
            UserRole::SuperAdmin->value,
            ['version_id' => $draftId],
        );

        $owner = DB::connection('pgsql_owner');
        expect($retirement['status'])->toBe('ok')
            ->and($publication['status'])->toBe('conflict')
            ->and($owner->table('course_versions')->where('id', $draftId)->value('state'))->toBe('draft')
            ->and($owner->table('courses')->where('id', $fixture['courseId'])->value('current_published_version_id'))->toBe($fixture['versionId']);
    } finally {
        cleanupCommittedCourseConcurrencyFixture($fixture);
    }
});

test('actual awareness mapping first publication race publishes the complete replacement', function () {
    $fixture = seedCommittedCourseConcurrencyFixture('assignment');
    $draftId = prepareCourseLifecycleDraft($fixture);
    $owner = DB::connection('pgsql_owner');
    $topicId = (int) $owner->table('awareness_topics')->where('code', 'course-race-topic-alt-'.$fixture['courseId'])->value('id');
    $audienceId = (int) $owner->table('awareness_audiences')->where('code', 'course-race-audience-'.$fixture['courseId'])->value('id');

    try {
        [$mapping, $publication] = runOrderedCourseLifecycleRace(
            $fixture,
            'awareness-sync',
            $fixture['platformId'],
            UserRole::SuperAdmin->value,
            ['version_id' => $draftId, 'topic_ids' => [$topicId], 'audience_ids' => [$audienceId]],
            'publish',
            $fixture['platformId'],
            UserRole::SuperAdmin->value,
            ['version_id' => $draftId],
        );

        expect($mapping['status'])->toBe('ok')
            ->and($publication['status'])->toBe('ok')
            ->and($owner->table('course_versions')->where('id', $draftId)->value('state'))->toBe('published')
            ->and($owner->table('course_version_awareness_topics')->where('course_version_id', $draftId)->pluck('awareness_topic_id')->all())->toBe([$topicId])
            ->and($owner->table('course_version_awareness_audiences')->where('course_version_id', $draftId)->pluck('awareness_audience_id')->all())->toBe([$audienceId]);
    } finally {
        cleanupCommittedCourseConcurrencyFixture($fixture);
    }
});

test('actual publication first awareness mapping race rejects mutation and preserves published metadata', function () {
    $fixture = seedCommittedCourseConcurrencyFixture('assignment');
    $draftId = prepareCourseLifecycleDraft($fixture);
    $owner = DB::connection('pgsql_owner');
    $originalTopicId = (int) $owner->table('awareness_topics')->where('code', 'course-race-topic-'.$fixture['courseId'])->value('id');
    $replacementTopicId = (int) $owner->table('awareness_topics')->where('code', 'course-race-topic-alt-'.$fixture['courseId'])->value('id');
    $audienceId = (int) $owner->table('awareness_audiences')->where('code', 'course-race-audience-'.$fixture['courseId'])->value('id');

    try {
        [$publication, $mapping] = runOrderedCourseLifecycleRace(
            $fixture,
            'publish',
            $fixture['platformId'],
            UserRole::SuperAdmin->value,
            ['version_id' => $draftId],
            'awareness-sync',
            $fixture['platformId'],
            UserRole::SuperAdmin->value,
            ['version_id' => $draftId, 'topic_ids' => [$replacementTopicId], 'audience_ids' => [$audienceId]],
        );

        expect($publication['status'])->toBe('ok')
            ->and($mapping['status'])->toBe('conflict')
            ->and($owner->table('course_versions')->where('id', $draftId)->value('state'))->toBe('published')
            ->and($owner->table('course_version_awareness_topics')->where('course_version_id', $draftId)->pluck('awareness_topic_id')->all())->toBe([$originalTopicId])
            ->and($owner->table('course_version_awareness_audiences')->where('course_version_id', $draftId)->pluck('awareness_audience_id')->all())->toBe([$audienceId]);
    } finally {
        cleanupCommittedCourseConcurrencyFixture($fixture);
    }
});

test('actual Draft-first retirement race preserves the committed Draft', function () {
    $fixture = seedCommittedCourseConcurrencyFixture('assignment');

    try {
        [$draft, $retirement] = runOrderedCourseLifecycleRace(
            $fixture,
            'draft',
            $fixture['platformId'],
            UserRole::SuperAdmin->value,
            [],
            'retire',
            $fixture['platformId'],
            UserRole::SuperAdmin->value,
        );

        $owner = DB::connection('pgsql_owner');
        expect($draft['status'])->toBe('ok')
            ->and($retirement['status'])->toBe('ok')
            ->and($owner->table('course_versions')->where('id', $draft['version_id'])->where('state', 'draft')->exists())->toBeTrue()
            ->and($owner->table('courses')->where('id', $fixture['courseId'])->value('current_draft_version_id'))->toBe($draft['version_id']);
    } finally {
        cleanupCommittedCourseConcurrencyFixture($fixture);
    }
});

test('actual retirement-first Draft race rejects creation after retirement', function () {
    $fixture = seedCommittedCourseConcurrencyFixture('assignment');

    try {
        [$retirement, $draft] = runOrderedCourseLifecycleRace(
            $fixture,
            'retire',
            $fixture['platformId'],
            UserRole::SuperAdmin->value,
            [],
            'draft',
            $fixture['platformId'],
            UserRole::SuperAdmin->value,
        );

        $owner = DB::connection('pgsql_owner');
        expect($retirement['status'])->toBe('ok')
            ->and($draft['status'])->toBe('conflict')
            ->and($owner->table('course_versions')->where('course_id', $fixture['courseId'])->count())->toBe(1)
            ->and($owner->table('courses')->where('id', $fixture['courseId'])->value('current_draft_version_id'))->toBeNull();
    } finally {
        cleanupCommittedCourseConcurrencyFixture($fixture);
    }
});

test('actual module-reorder-first retirement race commits ordering before retirement', function () {
    $fixture = seedCommittedCourseConcurrencyFixture('assignment');
    $draftId = prepareCourseLifecycleDraft($fixture);
    $owner = DB::connection('pgsql_owner');
    $firstModuleId = (int) $owner->table('course_modules')->where('course_version_id', $draftId)->value('id');
    $secondModuleId = (int) $owner->table('course_modules')->insertGetId([
        'course_version_id' => $draftId,
        'title' => 'Second Draft Module',
        'position' => 2,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    try {
        [$reorder, $retirement] = runOrderedCourseLifecycleRace(
            $fixture,
            'reorder-modules',
            $fixture['platformId'],
            UserRole::SuperAdmin->value,
            ['module_ids' => [$secondModuleId, $firstModuleId]],
            'retire',
            $fixture['platformId'],
            UserRole::SuperAdmin->value,
        );

        expect($reorder['status'])->toBe('ok')
            ->and($reorder['changed'])->toBeTrue()
            ->and($retirement['status'])->toBe('ok')
            ->and($owner->table('course_modules')->where('course_version_id', $draftId)->orderBy('position')->pluck('id')->all())
            ->toBe([$secondModuleId, $firstModuleId]);
    } finally {
        cleanupCommittedCourseConcurrencyFixture($fixture);
    }
});

test('actual retirement-first module reorder race rejects ordering without position changes', function () {
    $fixture = seedCommittedCourseConcurrencyFixture('assignment');
    $draftId = prepareCourseLifecycleDraft($fixture);
    $owner = DB::connection('pgsql_owner');
    $firstModuleId = (int) $owner->table('course_modules')->where('course_version_id', $draftId)->value('id');
    $secondModuleId = (int) $owner->table('course_modules')->insertGetId([
        'course_version_id' => $draftId,
        'title' => 'Second Draft Module',
        'position' => 2,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    try {
        [$retirement, $reorder] = runOrderedCourseLifecycleRace(
            $fixture,
            'retire',
            $fixture['platformId'],
            UserRole::SuperAdmin->value,
            [],
            'reorder-modules',
            $fixture['platformId'],
            UserRole::SuperAdmin->value,
            ['module_ids' => [$secondModuleId, $firstModuleId]],
        );

        expect($retirement['status'])->toBe('ok')
            ->and($reorder['status'])->toBe('conflict')
            ->and($owner->table('course_modules')->where('course_version_id', $draftId)->orderBy('position')->pluck('id')->all())
            ->toBe([$firstModuleId, $secondModuleId]);
    } finally {
        cleanupCommittedCourseConcurrencyFixture($fixture);
    }
});

test('actual media-upload-first retirement race preserves the uploaded historical asset', function () {
    $fixture = seedCommittedCourseConcurrencyFixture('assignment');
    $draftId = prepareCourseLifecycleDraft($fixture, withVideo: true);
    $path = sys_get_temp_dir().'/course-retirement-upload-'.bin2hex(random_bytes(6)).'.png';
    file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true));
    $storageKey = null;

    try {
        [$upload, $retirement] = runOrderedCourseLifecycleRace(
            $fixture,
            'media-upload',
            $fixture['platformId'],
            UserRole::SuperAdmin->value,
            ['version_id' => $draftId, 'kind' => 'image', 'path' => $path, 'original_name' => 'race.png', 'mime_type' => 'image/png'],
            'retire',
            $fixture['platformId'],
            UserRole::SuperAdmin->value,
        );
        $storageKey = $upload['storage_key'] ?? null;
        $owner = DB::connection('pgsql_owner');

        expect($upload['status'])->toBe('ok')
            ->and($retirement['status'])->toBe('ok')
            ->and($owner->table('media_assets')->where('id', $upload['asset_id'])->exists())->toBeTrue()
            ->and($storageKey)->not->toBeNull()
            ->and(Storage::disk('private')->exists($storageKey))->toBeTrue();
    } finally {
        if ($storageKey !== null) {
            Storage::disk('private')->delete($storageKey);
        }
        if (is_file($path)) {
            unlink($path);
        }
        cleanupCommittedCourseConcurrencyFixture($fixture);
    }
});

test('actual retirement-first media upload race rejects without asset or private file', function () {
    $fixture = seedCommittedCourseConcurrencyFixture('assignment');
    $draftId = prepareCourseLifecycleDraft($fixture, withVideo: true);
    $path = sys_get_temp_dir().'/course-retirement-upload-'.bin2hex(random_bytes(6)).'.png';
    file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true));

    try {
        [$retirement, $upload] = runOrderedCourseLifecycleRace(
            $fixture,
            'retire',
            $fixture['platformId'],
            UserRole::SuperAdmin->value,
            [],
            'media-upload',
            $fixture['platformId'],
            UserRole::SuperAdmin->value,
            ['version_id' => $draftId, 'kind' => 'image', 'path' => $path, 'original_name' => 'race.png', 'mime_type' => 'image/png'],
        );

        expect($retirement['status'])->toBe('ok')
            ->and($upload['status'])->toBe('conflict')
            ->and(DB::connection('pgsql_owner')->table('media_assets')->where('course_version_id', $draftId)->exists())->toBeFalse()
            ->and(Storage::disk('private')->allFiles('course-media/'.$draftId))->toBe([]);
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
        cleanupCommittedCourseConcurrencyFixture($fixture);
    }
});

test('Course lifecycle locks on different Courses proceed independently', function () {
    $first = seedCommittedCourseConcurrencyFixture('assignment');
    $second = seedCommittedCourseConcurrencyFixture('assignment');
    $firstWorker = null;
    $secondWorker = null;

    try {
        $firstWorker = startCourseLifecycleWorker(
            $first,
            'hold-lock',
            $first['platformId'],
            UserRole::SuperAdmin->value,
            ['connection' => 'owner'],
        );
        waitForCourseLifecycleReady($firstWorker);

        $secondWorker = startCourseLifecycleWorker(
            $second,
            'lock-once',
            $second['platformId'],
            UserRole::SuperAdmin->value,
            ['connection' => 'owner'],
        );
        $deadline = microtime(true) + 2;
        while ($secondWorker['process']->isRunning() && microtime(true) < $deadline) {
            usleep(20_000);
        }
        expect($secondWorker['process']->isRunning())->toBeFalse();
        $secondWorker['process']->wait();
        expect($secondWorker['process']->isSuccessful())->toBeTrue($secondWorker['process']->getErrorOutput())
            ->and(json_decode($secondWorker['process']->getOutput(), true, flags: JSON_THROW_ON_ERROR)['status'])->toBe('ok');
    } finally {
        if ($firstWorker !== null) {
            file_put_contents($firstWorker['releasePath'], 'release');
            stopCourseLifecycleWorker($firstWorker);
        }
        if ($secondWorker !== null) {
            stopCourseLifecycleWorker($secondWorker);
        }
        cleanupCommittedCourseConcurrencyFixture($second);
        cleanupCommittedCourseConcurrencyFixture($first);
    }
});

test('Course transaction advisory lock is released automatically after rollback', function () {
    $fixture = seedCommittedCourseConcurrencyFixture('assignment');
    $worker = null;

    try {
        $worker = startCourseLifecycleWorker(
            $fixture,
            'rollback-lock',
            $fixture['adminId'],
            UserRole::TenantAdmin->value,
        );
        $worker['process']->wait();
        expect($worker['process']->isSuccessful())->toBeTrue($worker['process']->getErrorOutput())
            ->and(json_decode($worker['process']->getOutput(), true, flags: JSON_THROW_ON_ERROR)['status'])->toBe('rolled_back');

        $observer = courseLifecycleObserver();
        $observer->beginTransaction();
        $tryLock = $observer->prepare('SELECT pg_try_advisory_xact_lock(?, ?)');
        $tryLock->execute([CourseLifecycleLock::ADVISORY_LOCK_NAMESPACE, $fixture['courseId']]);
        expect($tryLock->fetchColumn())->toBeTrue();
        $observer->rollBack();
    } finally {
        if ($worker !== null) {
            stopCourseLifecycleWorker($worker);
        }
        cleanupCommittedCourseConcurrencyFixture($fixture);
    }
});

test('Course lifecycle locks do not bypass tenant RLS or expand Course update policies', function () {
    $fixture = seedCommittedCourseConcurrencyFixture('certificate');
    $foreign = seedCommittedCourseConcurrencyFixture('assignment');
    $tenantAdminWorker = null;
    $learnerWorker = null;

    try {
        $tenantAdminWorker = startCourseLifecycleWorker(
            $fixture,
            'security-probe',
            $fixture['adminId'],
            UserRole::TenantAdmin->value,
            ['foreign_course_id' => $foreign['courseId']],
        );
        $tenantAdminWorker['process']->wait();
        expect($tenantAdminWorker['process']->isSuccessful())->toBeTrue($tenantAdminWorker['process']->getErrorOutput());
        $tenantAdmin = json_decode($tenantAdminWorker['process']->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        expect($tenantAdmin)->toMatchArray([
            'status' => 'ok',
            'visible_own_course' => true,
            'visible_foreign_course' => false,
            'updated_rows' => 0,
            'table_update_privilege' => true,
            'advisory_execute_privilege' => true,
        ]);

        $learnerWorker = startCourseLifecycleWorker(
            $fixture,
            'security-probe',
            $fixture['learnerId'],
            UserRole::User->value,
            ['foreign_course_id' => $foreign['courseId'], 'lock_course_id' => $foreign['courseId']],
        );
        $learnerWorker['process']->wait();
        expect($learnerWorker['process']->isSuccessful())->toBeTrue($learnerWorker['process']->getErrorOutput());
        $learner = json_decode($learnerWorker['process']->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        expect($learner)->toMatchArray([
            'status' => 'ok',
            'visible_own_course' => true,
            'visible_foreign_course' => false,
            'updated_rows' => 0,
            'locked_course_id' => $foreign['courseId'],
            'table_update_privilege' => true,
            'advisory_execute_privilege' => true,
        ]);

        $policies = DB::connection('pgsql_owner')->select(
            "SELECT policyname, cmd FROM pg_policies WHERE schemaname = 'public' AND tablename = 'courses' ORDER BY policyname",
        );
        expect(array_map(fn (object $policy): array => [$policy->policyname, $policy->cmd], $policies))->toBe([
            ['courses_assigned_learner_select', 'SELECT'],
            ['courses_platform_authoring', 'ALL'],
            ['courses_tenant_assignment_select', 'SELECT'],
        ]);
        $updatePrivilege = DB::connection('pgsql_owner')->selectOne(
            "SELECT has_table_privilege('awareness_app', 'public.courses', 'UPDATE') AS allowed",
        );
        expect($updatePrivilege->allowed)->toBeTrue();
    } finally {
        foreach ([$tenantAdminWorker, $learnerWorker] as $worker) {
            if ($worker !== null) {
                stopCourseLifecycleWorker($worker);
            }
        }
        cleanupCommittedCourseConcurrencyFixture($foreign);
        cleanupCommittedCourseConcurrencyFixture($fixture);
    }
});
