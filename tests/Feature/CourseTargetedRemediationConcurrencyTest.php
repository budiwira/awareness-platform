<?php

use App\Enums\UserRole;
use App\Services\CourseLifecycleLock;
use App\Support\Database\DestructiveDatabaseGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

function seedCommittedRemediationRaceFixture(): array
{
    $database = config('database.connections.pgsql.database');
    expect($database)->toBeIn(['awareness_testing', 'awareness_course_testing']);
    app(DestructiveDatabaseGuard::class)->assertApproved($database);
    $owner = DB::connection('pgsql_owner');

    return $owner->transaction(function () use ($owner): array {
        $owner->statement('SET CONSTRAINTS ALL DEFERRED');
        $tenantId = (string) Str::uuid();
        $slug = 'remediation-race-'.Str::lower(Str::random(10));
        $owner->table('tenants')->insert(['id' => $tenantId, 'name' => $slug, 'slug' => $slug, 'created_at' => now(), 'updated_at' => now()]);
        $platformId = $owner->table('users')->insertGetId(['name' => 'Platform', 'email' => "{$slug}-platform@example.test", 'password' => 'password', 'role' => UserRole::SuperAdmin->value, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $adminId = $owner->table('users')->insertGetId(['name' => 'Admin', 'email' => "{$slug}-admin@example.test", 'password' => 'password', 'tenant_id' => $tenantId, 'role' => UserRole::TenantAdmin->value, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $learnerId = $owner->table('users')->insertGetId(['name' => 'Learner', 'email' => "{$slug}-learner@example.test", 'password' => 'password', 'tenant_id' => $tenantId, 'role' => UserRole::User->value, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $packageId = $owner->table('packages')->insertGetId(['name' => $slug, 'slug' => $slug, 'price_monthly' => 0, 'max_users' => 10, 'features' => '[]', 'includes_all_modules' => false, 'is_active' => true, 'is_free' => false, 'created_at' => now(), 'updated_at' => now()]);
        $subscriptionId = $owner->table('subscriptions')->insertGetId(['tenant_id' => $tenantId, 'package_id' => $packageId, 'kind' => 'standard', 'status' => 'active', 'started_at' => now()->subMinute(), 'ends_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);

        $sourceCourseId = $owner->table('courses')->insertGetId(['code' => "{$slug}-source", 'created_by' => $platformId, 'next_version_number' => 2, 'created_at' => now(), 'updated_at' => now()]);
        $sourceVersionId = $owner->table('course_versions')->insertGetId(['course_id' => $sourceCourseId, 'version_number' => 1, 'state' => 'draft', 'title' => 'Race Source', 'learning_objectives' => '[]', 'created_by' => $platformId, 'created_at' => now(), 'updated_at' => now()]);
        $moduleId = $owner->table('course_modules')->insertGetId(['course_version_id' => $sourceVersionId, 'title' => 'Race Quiz', 'position' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $itemId = $owner->table('learning_items')->insertGetId(['course_module_id' => $moduleId, 'type' => 'quiz', 'title' => 'Race Required Quiz', 'position' => 1, 'is_required' => true, 'created_at' => now(), 'updated_at' => now()]);
        $quizId = $owner->table('quizzes')->insertGetId(['training_module_id' => null, 'course_version_id' => $sourceVersionId, 'purpose' => null, 'title' => 'Race Required Quiz', 'passing_score' => 100, 'duration_minutes' => 5, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $owner->table('quiz_placements')->insert(['learning_item_id' => $itemId, 'quiz_id' => $quizId, 'purpose' => 'knowledge_check', 'base_attempt_limit' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $owner->statement('SET CONSTRAINTS ALL IMMEDIATE');
        $owner->statement('SET CONSTRAINTS ALL DEFERRED');
        $owner->table('course_versions')->where('id', $sourceVersionId)->update(['state' => 'published', 'published_by' => $platformId, 'published_at' => now()]);
        $owner->table('courses')->where('id', $sourceCourseId)->update(['current_published_version_id' => $sourceVersionId]);

        $targetCourseId = $owner->table('courses')->insertGetId(['code' => "{$slug}-target", 'created_by' => $platformId, 'next_version_number' => 2, 'created_at' => now(), 'updated_at' => now()]);
        $targetVersionId = $owner->table('course_versions')->insertGetId(['course_id' => $targetCourseId, 'version_number' => 1, 'state' => 'published', 'title' => 'Race Target', 'learning_objectives' => '[]', 'created_by' => $platformId, 'published_by' => $platformId, 'published_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $owner->table('courses')->where('id', $targetCourseId)->update(['current_published_version_id' => $targetVersionId]);
        foreach ([$sourceCourseId, $targetCourseId] as $courseId) {
            $owner->table('package_course')->insert(['package_id' => $packageId, 'course_id' => $courseId, 'created_by' => $platformId, 'created_at' => now()]);
        }
        $sourceAssignmentId = $owner->table('course_assignments')->insertGetId(['tenant_id' => $tenantId, 'learner_id' => $learnerId, 'course_id' => $sourceCourseId, 'course_version_id' => $sourceVersionId, 'assigned_by' => $adminId, 'status' => 'needs_attention', 'assigned_at' => now()->subMinute(), 'started_at' => now()->subMinute(), 'created_at' => now(), 'updated_at' => now()]);
        $attemptId = $owner->table('quiz_attempts')->insertGetId(['quiz_id' => $quizId, 'user_id' => $learnerId, 'tenant_id' => $tenantId, 'course_assignment_id' => $sourceAssignmentId, 'learning_item_id' => $itemId, 'attempt_number' => 1, 'status' => 'submitted', 'started_at' => now()->subMinute(), 'submitted_at' => now(), 'score' => 0, 'passed' => false, 'answers' => '[]', 'question_order' => '[]', 'option_orders' => '[]', 'created_at' => now(), 'updated_at' => now()]);
        $owner->table('audit_logs')->insert(['tenant_id' => $tenantId, 'actor_user_id' => $learnerId, 'action' => 'course.quiz_needs_attention', 'subject_type' => 'App\\Models\\CourseAssignment', 'subject_id' => (string) $sourceAssignmentId, 'properties' => json_encode(['learning_item_id' => $itemId], JSON_THROW_ON_ERROR), 'created_at' => now()]);

        $pathId = $owner->table('learning_paths')->insertGetId(['code' => $slug, 'name' => 'Race Target Path', 'status' => 'draft', 'created_by' => $platformId, 'updated_by' => $platformId, 'created_at' => now(), 'updated_at' => now()]);
        $owner->table('learning_path_courses')->insert(['learning_path_id' => $pathId, 'course_id' => $targetCourseId, 'position' => 1, 'is_required' => true, 'created_at' => now(), 'updated_at' => now()]);
        $owner->table('learning_paths')->where('id', $pathId)->update(['status' => 'active']);

        return compact('tenantId', 'platformId', 'adminId', 'learnerId', 'packageId', 'subscriptionId', 'sourceCourseId', 'sourceVersionId', 'moduleId', 'itemId', 'quizId', 'sourceAssignmentId', 'attemptId', 'targetCourseId', 'targetVersionId', 'pathId');
    });
}

function runRemediationRaceWorkers(array $fixture, array $specs): array
{
    $database = config('database.connections.pgsql.database');
    $prefix = 'targeted-remediation-race-'.bin2hex(random_bytes(5));
    $processes = [];
    $readyPaths = [];
    foreach ($specs as $index => $spec) {
        $readyPath = sys_get_temp_dir()."/{$prefix}-{$index}.ready";
        $readyPaths[] = $readyPath;
        $process = new Process([
            PHP_BINARY, base_path('tests/Support/targeted-remediation-concurrency-worker.php'),
            $spec['operation'], (string) ($spec['tenant_id'] ?? $fixture['tenantId']), (string) $spec['actor_id'], $spec['role'],
            json_encode($fixture, JSON_THROW_ON_ERROR), $readyPath, "{$prefix}-{$index}",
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

function cleanupCommittedRemediationRaceFixture(array $fixture): void
{
    $owner = DB::connection('pgsql_owner');
    $tables = ['course_targeted_remediations', 'learning_path_assignment_courses', 'learning_path_assignments', 'awareness_program_assignment_resolutions', 'awareness_program_participants', 'awareness_program_courses', 'awareness_programs', 'course_quiz_attempt_grants', 'quiz_attempts', 'quiz_placements', 'quizzes', 'learning_path_courses', 'course_assignments', 'learning_items', 'course_modules', 'course_versions'];
    $owner->transaction(function () use ($owner, $fixture, $tables): void {
        foreach ($tables as $table) {
            $owner->statement("ALTER TABLE {$table} DISABLE TRIGGER USER");
        }
        $owner->table('audit_logs')->where('tenant_id', $fixture['tenantId'])->orWhereIn('actor_user_id', [$fixture['platformId'], $fixture['adminId'], $fixture['learnerId']])->delete();
        $owner->table('course_targeted_remediations')->where('tenant_id', $fixture['tenantId'])->delete();
        $pathAssignments = $owner->table('learning_path_assignments')->where('learning_path_id', $fixture['pathId'])->pluck('id');
        $owner->table('learning_path_assignment_courses')->whereIn('learning_path_assignment_id', $pathAssignments)->delete();
        $owner->table('learning_path_assignments')->whereIn('id', $pathAssignments)->delete();
        $programIds = $owner->table('awareness_programs')->where('tenant_id', $fixture['tenantId'])->pluck('id');
        $owner->table('awareness_program_assignment_resolutions')->whereIn('awareness_program_id', $programIds)->delete();
        $owner->table('awareness_program_participants')->whereIn('awareness_program_id', $programIds)->delete();
        $owner->table('awareness_program_courses')->whereIn('awareness_program_id', $programIds)->delete();
        $owner->table('awareness_programs')->whereIn('id', $programIds)->delete();
        $owner->table('course_quiz_attempt_grants')->where('tenant_id', $fixture['tenantId'])->delete();
        $owner->table('quiz_attempts')->where('tenant_id', $fixture['tenantId'])->delete();
        $owner->table('quiz_placements')->where('learning_item_id', $fixture['itemId'])->delete();
        $owner->table('quizzes')->where('id', $fixture['quizId'])->delete();
        $owner->table('learning_path_courses')->where('learning_path_id', $fixture['pathId'])->delete();
        $owner->table('learning_paths')->where('id', $fixture['pathId'])->delete();
        $owner->table('course_assignments')->where('tenant_id', $fixture['tenantId'])->delete();
        $owner->table('learning_items')->where('id', $fixture['itemId'])->delete();
        $owner->table('course_modules')->where('id', $fixture['moduleId'])->delete();
        $owner->table('package_course')->where('package_id', $fixture['packageId'])->delete();
        $owner->table('courses')->whereIn('id', [$fixture['sourceCourseId'], $fixture['targetCourseId']])->update(['current_published_version_id' => null]);
        $owner->table('course_versions')->whereIn('id', [$fixture['sourceVersionId'], $fixture['targetVersionId']])->delete();
        $owner->table('courses')->whereIn('id', [$fixture['sourceCourseId'], $fixture['targetCourseId']])->delete();
        $owner->table('subscriptions')->where('id', $fixture['subscriptionId'])->delete();
        $owner->table('packages')->where('id', $fixture['packageId'])->delete();
        $owner->table('users')->whereIn('id', [$fixture['platformId'], $fixture['adminId'], $fixture['learnerId']])->delete();
        $owner->table('tenants')->where('id', $fixture['tenantId'])->delete();
        $owner->statement('SET CONSTRAINTS ALL IMMEDIATE');
        foreach (array_reverse($tables) as $table) {
            $owner->statement("ALTER TABLE {$table} ENABLE TRIGGER USER");
        }
    });
}

test('race A duplicate remediation requests converge on one non-cancelled record', function () {
    $fixture = seedCommittedRemediationRaceFixture();
    try {
        $spec = ['operation' => 'remediate', 'actor_id' => $fixture['adminId'], 'role' => 'tenant_admin'];
        $results = runRemediationRaceWorkers($fixture, [$spec, $spec]);
        expect(collect($results)->where('status', 'ok'))->toHaveCount(2, json_encode($results))
            ->and(collect($results)->pluck('remediation_id')->unique())->toHaveCount(1)
            ->and(DB::connection('pgsql_owner')->table('course_targeted_remediations')->where('status', '!=', 'cancelled')->count())->toBe(1);
    } finally {
        cleanupCommittedRemediationRaceFixture($fixture);
    }
});

test('race B source recovery serializes against remediation evidence revalidation', function () {
    $fixture = seedCommittedRemediationRaceFixture();
    try {
        $results = runRemediationRaceWorkers($fixture, [
            ['operation' => 'remediate', 'actor_id' => $fixture['adminId'], 'role' => 'tenant_admin'],
            ['operation' => 'grant', 'actor_id' => $fixture['adminId'], 'role' => 'tenant_admin'],
        ]);
        expect(collect($results)->whereIn('status', ['ok', 'conflict']))->toHaveCount(2)
            ->and(DB::connection('pgsql_owner')->table('course_quiz_attempt_grants')->count())->toBe(1)
            ->and(DB::connection('pgsql_owner')->table('course_targeted_remediations')->count())->toBeIn([0, 1])
            ->and(DB::connection('pgsql_owner')->table('course_assignments')->where('id', $fixture['sourceAssignmentId'])->value('status'))->toBe('in_progress');
    } finally {
        cleanupCommittedRemediationRaceFixture($fixture);
    }
});

test('race C direct assignment and remediation share one canonical open target assignment', function () {
    $fixture = seedCommittedRemediationRaceFixture();
    try {
        $results = runRemediationRaceWorkers($fixture, [
            ['operation' => 'remediate', 'actor_id' => $fixture['adminId'], 'role' => 'tenant_admin'],
            ['operation' => 'direct-assign', 'actor_id' => $fixture['adminId'], 'role' => 'tenant_admin'],
        ]);
        expect(collect($results)->where('status', 'ok')->count())->toBeGreaterThanOrEqual(1)
            ->and(DB::connection('pgsql_owner')->table('course_assignments')->where(['tenant_id' => $fixture['tenantId'], 'learner_id' => $fixture['learnerId'], 'course_id' => $fixture['targetCourseId']])->whereIn('status', ['assigned', 'in_progress', 'needs_attention'])->count())->toBe(1);
    } finally {
        cleanupCommittedRemediationRaceFixture($fixture);
    }
});

test('race D Learning Path and remediation share canonical target assignment without deadlock', function () {
    $fixture = seedCommittedRemediationRaceFixture();
    try {
        $results = runRemediationRaceWorkers($fixture, [
            ['operation' => 'remediate', 'actor_id' => $fixture['adminId'], 'role' => 'tenant_admin'],
            ['operation' => 'path-assign', 'actor_id' => $fixture['adminId'], 'role' => 'tenant_admin'],
        ]);
        expect(collect($results)->where('status', 'ok'))->toHaveCount(2, json_encode($results))
            ->and(DB::connection('pgsql_owner')->table('course_assignments')->where(['tenant_id' => $fixture['tenantId'], 'learner_id' => $fixture['learnerId'], 'course_id' => $fixture['targetCourseId']])->whereIn('status', ['assigned', 'in_progress', 'needs_attention'])->count())->toBe(1);
    } finally {
        cleanupCommittedRemediationRaceFixture($fixture);
    }
});

test('race G Awareness Program and remediation share canonical target assignment without deadlock', function () {
    $fixture = seedCommittedRemediationRaceFixture();
    $owner = DB::connection('pgsql_owner');
    try {
        $programId = $owner->table('awareness_programs')->insertGetId([
            'tenant_id' => $fixture['tenantId'],
            'name' => 'Remediation Target Race Program',
            'target_type' => 'all_learners',
            'completion_policy' => 'require_fresh_completion',
            'status' => 'draft',
            'start_at' => DB::raw("CURRENT_TIMESTAMP + INTERVAL '5 minutes'"),
            'due_at' => DB::raw("CURRENT_TIMESTAMP + INTERVAL '1 day'"),
            'created_by' => $fixture['adminId'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $owner->table('awareness_program_courses')->insert(['tenant_id' => $fixture['tenantId'], 'awareness_program_id' => $programId, 'course_id' => $fixture['targetCourseId'], 'position' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $owner->table('awareness_program_participants')->insert(['tenant_id' => $fixture['tenantId'], 'awareness_program_id' => $programId, 'learner_id' => $fixture['learnerId'], 'created_at' => now(), 'updated_at' => now()]);
        $owner->table('awareness_programs')->where('id', $programId)->update(['status' => 'scheduled', 'scheduled_at' => now(), 'scheduled_by' => $fixture['adminId']]);
        $owner->statement('ALTER TABLE awareness_programs DISABLE TRIGGER USER');
        $owner->table('awareness_programs')->where('id', $programId)->update(['start_at' => DB::raw("CURRENT_TIMESTAMP - INTERVAL '1 second'")]);
        $owner->statement('ALTER TABLE awareness_programs ENABLE TRIGGER USER');
        $fixture['programId'] = $programId;

        $results = runRemediationRaceWorkers($fixture, [
            ['operation' => 'remediate', 'actor_id' => $fixture['adminId'], 'role' => 'tenant_admin'],
            ['operation' => 'program-reconcile', 'actor_id' => $fixture['adminId'], 'role' => 'tenant_admin'],
        ]);

        expect(collect($results)->where('status', 'ok'))->toHaveCount(2, json_encode($results))
            ->and($owner->table('course_assignments')->where(['tenant_id' => $fixture['tenantId'], 'learner_id' => $fixture['learnerId'], 'course_id' => $fixture['targetCourseId']])->whereIn('status', ['assigned', 'in_progress', 'needs_attention'])->count())->toBe(1)
            ->and($owner->table('awareness_programs')->where('id', $programId)->value('status'))->toBe('active');
    } finally {
        cleanupCommittedRemediationRaceFixture($fixture);
    }
});

test('race E target retirement and remediation produce one coherent historical outcome', function () {
    $fixture = seedCommittedRemediationRaceFixture();
    try {
        $results = runRemediationRaceWorkers($fixture, [
            ['operation' => 'remediate', 'actor_id' => $fixture['adminId'], 'role' => 'tenant_admin'],
            ['operation' => 'retire', 'actor_id' => $fixture['platformId'], 'role' => 'super_admin', 'tenant_id' => ''],
        ]);
        expect(collect($results)->whereIn('status', ['ok', 'conflict']))->toHaveCount(2)
            ->and(DB::connection('pgsql_owner')->table('course_targeted_remediations')->count())->toBeIn([0, 1]);
        if (DB::connection('pgsql_owner')->table('course_targeted_remediations')->exists()) {
            expect((int) DB::connection('pgsql_owner')->table('course_targeted_remediations')->value('target_course_version_id'))->toBe($fixture['targetVersionId']);
        }
    } finally {
        cleanupCommittedRemediationRaceFixture($fixture);
    }
});

test('race F entitlement revocation is revalidated before remediation commits', function () {
    $fixture = seedCommittedRemediationRaceFixture();
    $connection = config('database.connections.pgsql_owner');
    $pdo = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $connection['host'], $connection['port'], $connection['database']), $connection['username'], $connection['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $ready = sys_get_temp_dir().'/remediation-entitlement-'.bin2hex(random_bytes(5)).'.ready';
    try {
        $pdo->beginTransaction();
        $pdo->query('SELECT pg_catalog.pg_advisory_xact_lock('.CourseLifecycleLock::ADVISORY_LOCK_NAMESPACE.", {$fixture['targetCourseId']})");
        $pdo->exec("DELETE FROM package_course WHERE package_id={$fixture['packageId']} AND course_id={$fixture['targetCourseId']}");
        $database = config('database.connections.pgsql.database');
        $process = new Process([PHP_BINARY, base_path('tests/Support/targeted-remediation-concurrency-worker.php'), 'remediate', $fixture['tenantId'], (string) $fixture['adminId'], 'tenant_admin', json_encode($fixture, JSON_THROW_ON_ERROR), $ready, 'remediation-entitlement'], base_path(), timeout: 30, env: ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => $database, 'DB_OWNER_DATABASE' => $database, 'DB_URL' => '', 'COURSE_TEST_DATABASE' => $database, 'GLOBAL_TEST_DATABASE' => getenv('GLOBAL_TEST_DATABASE'), 'DB_USERNAME' => getenv('DB_APP_USERNAME'), 'DB_PASSWORD' => getenv('DB_APP_PASSWORD'), 'DB_OWNER_USERNAME' => $connection['username'], 'DB_OWNER_PASSWORD' => $connection['password']]);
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
            ->and(DB::connection('pgsql_owner')->table('course_targeted_remediations')->count())->toBe(0)
            ->and(DB::connection('pgsql_owner')->table('course_assignments')->where('course_id', $fixture['targetCourseId'])->count())->toBe(0);
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (is_file($ready)) {
            unlink($ready);
        }
        cleanupCommittedRemediationRaceFixture($fixture);
    }
});
