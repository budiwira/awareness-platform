<?php

use App\Enums\UserRole;
use App\Services\CourseLifecycleLock;
use App\Support\Database\DestructiveDatabaseGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

function seedCommittedPathRaceFixture(): array
{
    $database = config('database.connections.pgsql.database');
    expect($database)->toBeIn(['awareness_testing', 'awareness_course_testing']);
    app(DestructiveDatabaseGuard::class)->assertApproved($database);
    $owner = DB::connection('pgsql_owner');

    return $owner->transaction(function () use ($owner): array {
        $tenantId = (string) Str::uuid();
        $slug = 'path-race-'.Str::lower(Str::random(10));
        $owner->table('tenants')->insert(['id' => $tenantId, 'name' => $slug, 'slug' => $slug, 'created_at' => now(), 'updated_at' => now()]);
        $platformId = $owner->table('users')->insertGetId(['name' => 'Platform', 'email' => "{$slug}-platform@example.test", 'password' => 'password', 'role' => UserRole::SuperAdmin->value, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $adminId = $owner->table('users')->insertGetId(['name' => 'Admin', 'email' => "{$slug}-admin@example.test", 'password' => 'password', 'tenant_id' => $tenantId, 'role' => UserRole::TenantAdmin->value, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $learnerId = $owner->table('users')->insertGetId(['name' => 'Learner', 'email' => "{$slug}-learner@example.test", 'password' => 'password', 'tenant_id' => $tenantId, 'role' => UserRole::User->value, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $packageId = $owner->table('packages')->insertGetId(['name' => $slug, 'slug' => $slug, 'price_monthly' => 0, 'max_users' => 10, 'features' => '[]', 'includes_all_modules' => false, 'is_active' => true, 'is_free' => false, 'created_at' => now(), 'updated_at' => now()]);
        $subscriptionId = $owner->table('subscriptions')->insertGetId(['tenant_id' => $tenantId, 'package_id' => $packageId, 'kind' => 'standard', 'status' => 'active', 'started_at' => now()->subMinute(), 'ends_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);
        $courseIds = [];
        $versionIds = [];
        foreach ([1, 2] as $number) {
            $courseId = $owner->table('courses')->insertGetId(['code' => "{$slug}-{$number}", 'created_by' => $platformId, 'next_version_number' => 2, 'created_at' => now(), 'updated_at' => now()]);
            $versionId = $owner->table('course_versions')->insertGetId(['course_id' => $courseId, 'version_number' => 1, 'state' => 'published', 'title' => "Race Course {$number}", 'learning_objectives' => '[]', 'created_by' => $platformId, 'published_by' => $platformId, 'published_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            $owner->table('courses')->where('id', $courseId)->update(['current_published_version_id' => $versionId]);
            $owner->table('package_course')->insert(['package_id' => $packageId, 'course_id' => $courseId, 'created_by' => $platformId, 'created_at' => now()]);
            $courseIds[] = $courseId;
            $versionIds[] = $versionId;
        }
        $pathId = $owner->table('learning_paths')->insertGetId(['code' => $slug, 'name' => 'Path Race', 'description' => 'Immutable definition.', 'status' => 'active', 'created_by' => $platformId, 'updated_by' => $platformId, 'created_at' => now(), 'updated_at' => now()]);
        foreach ($courseIds as $index => $courseId) {
            $owner->table('learning_path_courses')->insert(['learning_path_id' => $pathId, 'course_id' => $courseId, 'position' => $index + 1, 'is_required' => $index === 0, 'created_at' => now(), 'updated_at' => now()]);
        }

        return compact('tenantId', 'platformId', 'adminId', 'learnerId', 'packageId', 'subscriptionId', 'courseIds', 'versionIds', 'pathId') + ['courseId' => $courseIds[0]];
    });
}

function runPathRaceWorkers(array $fixture, array $specs): array
{
    $database = config('database.connections.pgsql.database');
    $prefix = 'path-race-'.bin2hex(random_bytes(5));
    $processes = [];
    $readyPaths = [];
    foreach ($specs as $index => $spec) {
        $readyPath = sys_get_temp_dir()."/{$prefix}-{$index}.ready";
        $readyPaths[] = $readyPath;
        $process = new Process([
            PHP_BINARY, base_path('tests/Support/learning-path-assignment-concurrency-worker.php'),
            $spec['operation'], (string) ($spec['tenant_id'] ?? $fixture['tenantId']), (string) $spec['actor_id'], $spec['role'],
            json_encode($fixture, JSON_THROW_ON_ERROR), json_encode($spec['arguments'] ?? [], JSON_THROW_ON_ERROR), $readyPath, "{$prefix}-{$index}",
        ], base_path(), timeout: 30, env: [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => $database, 'DB_OWNER_DATABASE' => $database,
            'DB_URL' => '', 'COURSE_TEST_DATABASE' => $database, 'GLOBAL_TEST_DATABASE' => getenv('GLOBAL_TEST_DATABASE'), 'DB_USERNAME' => getenv('DB_APP_USERNAME'), 'DB_PASSWORD' => getenv('DB_APP_PASSWORD'),
            'DB_OWNER_USERNAME' => config('database.connections.pgsql_owner.username'), 'DB_OWNER_PASSWORD' => config('database.connections.pgsql_owner.password'),
        ]);
        $process->start();
        $processes[] = $process;
    }

    try {
        $deadline = microtime(true) + 12;
        while (! collect($readyPaths)->every(fn (string $path): bool => is_file($path)) && microtime(true) < $deadline) {
            usleep(20_000);
        }
        expect(collect($readyPaths)->every(fn (string $path): bool => is_file($path)))->toBeTrue();
        $results = [];
        foreach ($processes as $process) {
            $process->wait();
            expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
            $results[] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        }

        return $results;
    } finally {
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

function cleanupCommittedPathRaceFixture(array $fixture): void
{
    $owner = DB::connection('pgsql_owner');
    $tables = ['learning_path_assignment_courses', 'learning_path_assignments', 'awareness_program_assignment_resolutions', 'awareness_program_participants', 'awareness_program_courses', 'awareness_programs', 'learning_path_courses', 'course_assignments', 'course_versions'];
    $owner->transaction(function () use ($owner, $fixture, $tables): void {
        foreach ($tables as $table) {
            $owner->statement("ALTER TABLE {$table} DISABLE TRIGGER USER");
        }
        $owner->table('audit_logs')->where('tenant_id', $fixture['tenantId'])->orWhere('actor_user_id', $fixture['platformId'])->delete();
        $pathAssignments = $owner->table('learning_path_assignments')->where('learning_path_id', $fixture['pathId'])->pluck('id');
        $owner->table('learning_path_assignment_courses')->whereIn('learning_path_assignment_id', $pathAssignments)->delete();
        $owner->table('learning_path_assignments')->whereIn('id', $pathAssignments)->delete();
        $programIds = $owner->table('awareness_programs')->where('tenant_id', $fixture['tenantId'])->pluck('id');
        $owner->table('awareness_program_assignment_resolutions')->whereIn('awareness_program_id', $programIds)->delete();
        $owner->table('awareness_program_participants')->whereIn('awareness_program_id', $programIds)->delete();
        $owner->table('awareness_program_courses')->whereIn('awareness_program_id', $programIds)->delete();
        $owner->table('awareness_programs')->whereIn('id', $programIds)->delete();
        $owner->table('learning_path_courses')->where('learning_path_id', $fixture['pathId'])->delete();
        $owner->table('learning_paths')->where('id', $fixture['pathId'])->delete();
        $owner->table('course_assignments')->whereIn('course_id', $fixture['courseIds'])->delete();
        $owner->table('package_course')->where('package_id', $fixture['packageId'])->delete();
        $owner->table('courses')->whereIn('id', $fixture['courseIds'])->update(['current_published_version_id' => null]);
        $owner->table('course_versions')->whereIn('id', $fixture['versionIds'])->delete();
        $owner->table('courses')->whereIn('id', $fixture['courseIds'])->delete();
        $owner->table('subscriptions')->where('tenant_id', $fixture['tenantId'])->delete();
        $owner->table('packages')->where('id', $fixture['packageId'])->delete();
        $owner->table('users')->whereIn('id', [$fixture['platformId'], $fixture['adminId'], $fixture['learnerId']])->delete();
        $owner->table('tenants')->where('id', $fixture['tenantId'])->delete();
        $owner->statement('SET CONSTRAINTS ALL IMMEDIATE');
        foreach (array_reverse($tables) as $table) {
            $owner->statement("ALTER TABLE {$table} ENABLE TRIGGER USER");
        }
    });
}

test('race A duplicate Path assignment converges on one Active assignment', function () {
    $fixture = seedCommittedPathRaceFixture();
    try {
        $spec = ['operation' => 'path-assign', 'actor_id' => $fixture['adminId'], 'role' => 'tenant_admin'];
        $results = runPathRaceWorkers($fixture, [$spec, $spec]);
        expect(collect($results)->where('status', 'ok'))->toHaveCount(1, json_encode($results))
            ->and(collect($results)->where('status', 'conflict'))->toHaveCount(1)
            ->and(DB::connection('pgsql_owner')->table('learning_path_assignments')->where('status', 'active')->count())->toBe(1);
    } finally {
        cleanupCommittedPathRaceFixture($fixture);
    }
});

test('race B Path and direct assignment share one canonical open CourseAssignment', function () {
    $fixture = seedCommittedPathRaceFixture();
    try {
        $results = runPathRaceWorkers($fixture, [
            ['operation' => 'path-assign', 'actor_id' => $fixture['adminId'], 'role' => 'tenant_admin'],
            ['operation' => 'direct-assign', 'actor_id' => $fixture['adminId'], 'role' => 'tenant_admin'],
        ]);
        expect(collect($results)->where('status', 'ok')->count())->toBeIn([1, 2])
            ->and(collect($results)->whereIn('status', ['ok', 'conflict']))->toHaveCount(2)
            ->and(DB::connection('pgsql_owner')->table('course_assignments')->where(['tenant_id' => $fixture['tenantId'], 'learner_id' => $fixture['learnerId'], 'course_id' => $fixture['courseId']])->whereIn('status', ['assigned', 'in_progress', 'needs_attention'])->count())->toBe(1);
    } finally {
        cleanupCommittedPathRaceFixture($fixture);
    }
});

test('race C Path assignment and Program activation reuse one canonical open CourseAssignment without deadlock', function () {
    $fixture = seedCommittedPathRaceFixture();
    $owner = DB::connection('pgsql_owner');
    try {
        $programId = $owner->table('awareness_programs')->insertGetId(['tenant_id' => $fixture['tenantId'], 'name' => 'Race Program', 'target_type' => 'all_learners', 'completion_policy' => 'require_fresh_completion', 'status' => 'draft', 'start_at' => DB::raw("CURRENT_TIMESTAMP + INTERVAL '5 minutes'"), 'due_at' => DB::raw("CURRENT_TIMESTAMP + INTERVAL '1 day'"), 'created_by' => $fixture['adminId'], 'created_at' => now(), 'updated_at' => now()]);
        $owner->table('awareness_program_courses')->insert(['tenant_id' => $fixture['tenantId'], 'awareness_program_id' => $programId, 'course_id' => $fixture['courseId'], 'position' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $owner->table('awareness_program_participants')->insert(['tenant_id' => $fixture['tenantId'], 'awareness_program_id' => $programId, 'learner_id' => $fixture['learnerId'], 'created_at' => now(), 'updated_at' => now()]);
        $owner->table('awareness_programs')->where('id', $programId)->update(['status' => 'scheduled', 'scheduled_at' => now(), 'scheduled_by' => $fixture['adminId']]);
        $owner->statement('ALTER TABLE awareness_programs DISABLE TRIGGER USER');
        $owner->table('awareness_programs')->where('id', $programId)->update(['start_at' => DB::raw("CURRENT_TIMESTAMP - INTERVAL '1 second'")]);
        $owner->statement('ALTER TABLE awareness_programs ENABLE TRIGGER USER');
        $fixture['programId'] = $programId;
        $results = runPathRaceWorkers($fixture, [
            ['operation' => 'path-assign', 'actor_id' => $fixture['adminId'], 'role' => 'tenant_admin'],
            ['operation' => 'program-reconcile', 'actor_id' => $fixture['adminId'], 'role' => 'tenant_admin'],
        ]);
        expect(collect($results)->where('status', 'ok'))->toHaveCount(2)
            ->and($owner->table('course_assignments')->where(['tenant_id' => $fixture['tenantId'], 'learner_id' => $fixture['learnerId'], 'course_id' => $fixture['courseId']])->whereIn('status', ['assigned', 'in_progress', 'needs_attention'])->count())->toBe(1)
            ->and($owner->table('awareness_programs')->where('id', $programId)->value('status'))->toBe('active');
    } finally {
        cleanupCommittedPathRaceFixture($fixture);
    }
});

test('race D catalogue edit yields one coherent immutable Path definition', function () {
    $fixture = seedCommittedPathRaceFixture();
    try {
        $results = runPathRaceWorkers($fixture, [
            ['operation' => 'path-assign', 'actor_id' => $fixture['adminId'], 'role' => 'tenant_admin'],
            ['operation' => 'path-edit', 'actor_id' => $fixture['platformId'], 'role' => 'super_admin', 'tenant_id' => '', 'arguments' => [
                'name' => 'Race Path Setelah Edit',
                'description' => 'Definisi atomik setelah edit katalog.',
                'entries' => [
                    ['course_id' => $fixture['courseIds'][1], 'is_required' => true],
                    ['course_id' => $fixture['courseIds'][0], 'is_required' => false],
                ],
            ]],
        ]);
        expect(collect($results)->where('status', 'ok'))->toHaveCount(2, json_encode($results));
        $pathAssignment = DB::connection('pgsql_owner')->table('learning_path_assignments')->sole();
        $snapshot = DB::connection('pgsql_owner')->table('learning_path_assignment_courses')->orderBy('position')->get(['course_id', 'is_required'])->map(fn ($row): array => [(int) $row->course_id, (bool) $row->is_required])->all();
        expect([$pathAssignment->path_name_snapshot, $snapshot])->toBeIn([
            ['Path Race', [[$fixture['courseIds'][0], true], [$fixture['courseIds'][1], false]]],
            ['Race Path Setelah Edit', [[$fixture['courseIds'][1], true], [$fixture['courseIds'][0], false]]],
        ]);
    } finally {
        cleanupCommittedPathRaceFixture($fixture);
    }
});

test('race E Course retirement and Path assignment remain atomic and historically correct', function () {
    $fixture = seedCommittedPathRaceFixture();
    try {
        $results = runPathRaceWorkers($fixture, [
            ['operation' => 'path-assign', 'actor_id' => $fixture['adminId'], 'role' => 'tenant_admin'],
            ['operation' => 'course-retire', 'actor_id' => $fixture['platformId'], 'role' => 'super_admin', 'tenant_id' => ''],
        ]);
        expect(collect($results)->where('status', 'ok')->count())->toBeGreaterThanOrEqual(1)
            ->and(DB::connection('pgsql_owner')->table('learning_path_assignments')->count())->toBeIn([0, 1])
            ->and(DB::connection('pgsql_owner')->table('learning_path_assignment_courses')->count())->toBe(DB::connection('pgsql_owner')->table('learning_path_assignments')->count() * 2);
    } finally {
        cleanupCommittedPathRaceFixture($fixture);
    }
});

test('race F entitlement removal is revalidated before any Path row is committed', function () {
    $fixture = seedCommittedPathRaceFixture();
    $connection = config('database.connections.pgsql_owner');
    $pdo = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $connection['host'], $connection['port'], $connection['database']), $connection['username'], $connection['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    try {
        $pdo->beginTransaction();
        $pdo->query('SELECT pg_catalog.pg_advisory_xact_lock('.CourseLifecycleLock::ADVISORY_LOCK_NAMESPACE.", {$fixture['courseId']})");
        $pdo->exec("DELETE FROM package_course WHERE package_id = {$fixture['packageId']} AND course_id = {$fixture['courseId']}");
        $prefix = 'path-entitlement-'.bin2hex(random_bytes(5));
        $ready = sys_get_temp_dir()."/{$prefix}.ready";
        $database = config('database.connections.pgsql.database');
        $process = new Process([PHP_BINARY, base_path('tests/Support/learning-path-assignment-concurrency-worker.php'), 'path-assign', $fixture['tenantId'], (string) $fixture['adminId'], 'tenant_admin', json_encode($fixture, JSON_THROW_ON_ERROR), '{}', $ready, $prefix], base_path(), timeout: 30, env: ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => $database, 'DB_OWNER_DATABASE' => $database, 'DB_URL' => '', 'COURSE_TEST_DATABASE' => $database, 'GLOBAL_TEST_DATABASE' => getenv('GLOBAL_TEST_DATABASE'), 'DB_USERNAME' => getenv('DB_APP_USERNAME'), 'DB_PASSWORD' => getenv('DB_APP_PASSWORD'), 'DB_OWNER_USERNAME' => $connection['username'], 'DB_OWNER_PASSWORD' => $connection['password']]);
        $process->start();
        $deadline = microtime(true) + 12;
        while (! is_file($ready) && microtime(true) < $deadline) {
            usleep(20_000);
        }
        expect(is_file($ready))->toBeTrue();
        usleep(200_000);
        $pdo->commit();
        $process->wait();
        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        expect($result['status'])->toBe('conflict')
            ->and(DB::connection('pgsql_owner')->table('learning_path_assignments')->count())->toBe(0)
            ->and(DB::connection('pgsql_owner')->table('learning_path_assignment_courses')->count())->toBe(0)
            ->and(DB::connection('pgsql_owner')->table('course_assignments')->count())->toBe(0);
        if (is_file($ready)) {
            unlink($ready);
        }
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        cleanupCommittedPathRaceFixture($fixture);
    }
});
