<?php

use App\Enums\UserRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

function makeCommittedProgramDue($db, int $programId): void
{
    $db->statement('ALTER TABLE awareness_programs DISABLE TRIGGER awareness_programs_invariants');
    try {
        $db->table('awareness_programs')->where('id', $programId)->update([
            'start_at' => DB::raw("CURRENT_TIMESTAMP - INTERVAL '1 second'"),
            'updated_at' => now(),
        ]);
    } finally {
        $db->statement('ALTER TABLE awareness_programs ENABLE TRIGGER awareness_programs_invariants');
    }
}

function committedScheduledProgram(string $completionPolicy = 'require_fresh_completion'): array
{
    $db = DB::connection('pgsql_owner');
    $tenantId = (string) Str::uuid();
    $slug = 'scheduler-'.Str::lower(Str::random(8));
    $db->table('tenants')->insert(['id' => $tenantId, 'name' => $slug, 'slug' => $slug, 'created_at' => now(), 'updated_at' => now()]);
    $platformId = $db->table('users')->insertGetId(['name' => 'Platform', 'email' => $slug.'-platform@test.dev', 'password' => 'password', 'role' => UserRole::SuperAdmin->value, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    $adminId = $db->table('users')->insertGetId(['name' => 'Admin', 'email' => $slug.'-admin@test.dev', 'password' => 'password', 'tenant_id' => $tenantId, 'role' => UserRole::TenantAdmin->value, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    $learnerId = $db->table('users')->insertGetId(['name' => 'Learner', 'email' => $slug.'-learner@test.dev', 'password' => 'password', 'tenant_id' => $tenantId, 'role' => UserRole::User->value, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    $packageId = $db->table('packages')->insertGetId(['name' => $slug, 'slug' => $slug, 'price_monthly' => 0, 'max_users' => 10, 'features' => '[]', 'includes_all_modules' => false, 'is_active' => true, 'is_free' => false, 'created_at' => now(), 'updated_at' => now()]);
    $db->table('subscriptions')->insert(['tenant_id' => $tenantId, 'package_id' => $packageId, 'kind' => 'standard', 'status' => 'active', 'started_at' => now()->subMinute(), 'created_at' => now(), 'updated_at' => now()]);
    $courseId = $db->table('courses')->insertGetId(['code' => $slug, 'created_by' => $platformId, 'next_version_number' => 2, 'created_at' => now(), 'updated_at' => now()]);
    $versionId = $db->table('course_versions')->insertGetId(['course_id' => $courseId, 'version_number' => 1, 'state' => 'draft', 'title' => 'Scheduler Course', 'learning_objectives' => '[]', 'created_by' => $platformId, 'created_at' => now(), 'updated_at' => now()]);
    $moduleId = $db->table('course_modules')->insertGetId(['course_version_id' => $versionId, 'title' => 'Modul Race', 'position' => 1, 'created_at' => now(), 'updated_at' => now()]);
    $itemIds = $db->transaction(function () use ($db, $moduleId): array {
        $ids = [];
        foreach ([1, 2] as $position) {
            $itemId = $db->table('learning_items')->insertGetId(['course_module_id' => $moduleId, 'type' => 'article', 'title' => 'Artikel '.$position, 'position' => $position, 'is_required' => true, 'created_at' => now(), 'updated_at' => now()]);
            $db->table('article_contents')->insert(['learning_item_id' => $itemId, 'content_html' => '<p>Konten race.</p>', 'created_at' => now(), 'updated_at' => now()]);
            $ids[] = $itemId;
        }

        return $ids;
    });
    $db->table('course_versions')->where('id', $versionId)->update(['state' => 'published', 'published_by' => $platformId, 'published_at' => now(), 'updated_at' => now()]);
    $db->table('courses')->where('id', $courseId)->update(['current_published_version_id' => $versionId]);
    $db->table('package_course')->insert(['package_id' => $packageId, 'course_id' => $courseId, 'created_by' => $platformId, 'created_at' => now()]);
    $programId = $db->table('awareness_programs')->insertGetId(['tenant_id' => $tenantId, 'name' => 'Scheduler Program', 'status' => 'draft', 'target_type' => 'all_learners', 'completion_policy' => $completionPolicy, 'start_at' => DB::raw("CURRENT_TIMESTAMP + INTERVAL '1 second'"), 'due_at' => DB::raw("CURRENT_TIMESTAMP + INTERVAL '1 day'"), 'created_by' => $adminId, 'created_at' => now(), 'updated_at' => now()]);
    $db->table('awareness_program_courses')->insert(['tenant_id' => $tenantId, 'awareness_program_id' => $programId, 'course_id' => $courseId, 'position' => 1, 'created_at' => now(), 'updated_at' => now()]);
    $db->table('awareness_program_participants')->insert(['tenant_id' => $tenantId, 'awareness_program_id' => $programId, 'learner_id' => $learnerId, 'created_at' => now(), 'updated_at' => now()]);
    $db->table('awareness_programs')->where('id', $programId)->update(['status' => 'scheduled', 'scheduled_at' => now(), 'scheduled_by' => $adminId, 'updated_at' => now()]);
    makeCommittedProgramDue($db, $programId);

    return compact('tenantId', 'platformId', 'adminId', 'learnerId', 'packageId', 'courseId', 'versionId', 'moduleId', 'itemIds', 'programId');
}

function addCommittedScheduledProgram(array $fixture, string $completionPolicy, int $versionId, string $suffix): int
{
    $db = DB::connection('pgsql_owner');
    $db->table('courses')->where('id', $fixture['courseId'])->update(['current_published_version_id' => $versionId, 'updated_at' => now()]);
    $programId = $db->table('awareness_programs')->insertGetId([
        'tenant_id' => $fixture['tenantId'], 'name' => 'Scheduler Program '.$suffix,
        'status' => 'draft', 'target_type' => 'all_learners', 'completion_policy' => $completionPolicy,
        'start_at' => DB::raw("CURRENT_TIMESTAMP + INTERVAL '1 second'"),
        'due_at' => DB::raw("CURRENT_TIMESTAMP + INTERVAL '1 day'"),
        'created_by' => $fixture['adminId'], 'created_at' => now(), 'updated_at' => now(),
    ]);
    $db->table('awareness_program_courses')->insert([
        'tenant_id' => $fixture['tenantId'], 'awareness_program_id' => $programId,
        'course_id' => $fixture['courseId'], 'position' => 1, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $db->table('awareness_program_participants')->insert([
        'tenant_id' => $fixture['tenantId'], 'awareness_program_id' => $programId,
        'learner_id' => $fixture['learnerId'], 'created_at' => now(), 'updated_at' => now(),
    ]);
    $db->table('awareness_programs')->where('id', $programId)->update([
        'status' => 'scheduled', 'scheduled_at' => now(), 'scheduled_by' => $fixture['adminId'], 'updated_at' => now(),
    ]);
    makeCommittedProgramDue($db, $programId);

    return $programId;
}

function addCommittedAssignment(array $fixture, string $status = 'assigned'): int
{
    $db = DB::connection('pgsql_owner');
    $assignmentId = $db->table('course_assignments')->insertGetId([
        'tenant_id' => $fixture['tenantId'], 'learner_id' => $fixture['learnerId'],
        'course_id' => $fixture['courseId'], 'course_version_id' => $fixture['versionId'],
        'assigned_by' => $fixture['adminId'], 'status' => $status, 'assigned_at' => now(),
        'started_at' => $status === 'completed' ? now()->subMinute() : null,
        'completed_at' => $status === 'completed' ? now() : null,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    if ($status !== 'completed') {
        $db->table('course_item_completions')->insert([
            'course_assignment_id' => $assignmentId, 'tenant_id' => $fixture['tenantId'],
            'learning_item_id' => $fixture['itemIds'][0], 'completion_method' => 'article',
            'completed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    return $assignmentId;
}

function addCommittedPublishedVersion(array $fixture, int $number): int
{
    return DB::connection('pgsql_owner')->table('course_versions')->insertGetId([
        'course_id' => $fixture['courseId'], 'version_number' => $number, 'state' => 'published',
        'title' => 'Scheduler Course V'.$number, 'learning_objectives' => '[]',
        'created_by' => $fixture['platformId'], 'published_by' => $fixture['platformId'],
        'published_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
}

function cleanupScheduledProgram(array $fixture): void
{
    $db = DB::connection('pgsql_owner');
    $programIds = $db->table('awareness_programs')->where('tenant_id', $fixture['tenantId'])->pluck('id');
    $assignmentIds = $db->table('course_assignments')->where('tenant_id', $fixture['tenantId'])->pluck('id');
    $versionIds = $db->table('course_versions')->where('course_id', $fixture['courseId'])->pluck('id');
    $moduleIds = $db->table('course_modules')->whereIn('course_version_id', $versionIds)->pluck('id');
    $itemIds = $db->table('learning_items')->whereIn('course_module_id', $moduleIds)->pluck('id');
    $tables = [
        'awareness_program_assignment_resolutions', 'awareness_program_participants', 'awareness_program_courses', 'awareness_programs',
        'course_certificates', 'course_item_completions', 'course_assignments', 'article_contents', 'learning_items', 'course_modules', 'course_versions',
    ];
    foreach ($tables as $table) {
        $db->statement("ALTER TABLE {$table} DISABLE TRIGGER USER");
    }
    $db->table('audit_logs')->where('tenant_id', $fixture['tenantId'])->delete();
    $db->table('awareness_program_assignment_resolutions')->whereIn('awareness_program_id', $programIds)->delete();
    $db->table('awareness_program_participants')->whereIn('awareness_program_id', $programIds)->delete();
    $db->table('awareness_program_courses')->whereIn('awareness_program_id', $programIds)->delete();
    $db->table('awareness_programs')->whereIn('id', $programIds)->delete();
    $db->table('course_certificates')->whereIn('course_assignment_id', $assignmentIds)->delete();
    $db->table('course_item_completions')->whereIn('course_assignment_id', $assignmentIds)->delete();
    $db->table('course_assignments')->whereIn('id', $assignmentIds)->delete();
    $db->table('package_course')->where('course_id', $fixture['courseId'])->delete();
    $db->table('courses')->where('id', $fixture['courseId'])->update(['current_published_version_id' => null]);
    $db->table('article_contents')->whereIn('learning_item_id', $itemIds)->delete();
    $db->table('learning_items')->whereIn('id', $itemIds)->delete();
    $db->table('course_modules')->whereIn('id', $moduleIds)->delete();
    $db->table('course_versions')->whereIn('id', $versionIds)->delete();
    $db->table('courses')->where('id', $fixture['courseId'])->delete();
    foreach (array_reverse($tables) as $table) {
        $db->statement("ALTER TABLE {$table} ENABLE TRIGGER USER");
    }
    $db->table('subscriptions')->where('tenant_id', $fixture['tenantId'])->delete();
    $db->table('packages')->where('id', $fixture['packageId'])->delete();
    $db->table('users')->whereIn('id', [$fixture['learnerId'], $fixture['adminId'], $fixture['platformId']])->delete();
    $db->table('tenants')->where('id', $fixture['tenantId'])->delete();
}

/** @return array<int, array{operation: string, successful: bool, output: string}> */
function runDueProgramRace(array $fixture, array $operations): array
{
    $connection = config('database.connections.pgsql_owner');
    $environment = array_merge($_ENV, [
        'APP_ENV' => 'testing', 'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
        'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => config('database.connections.pgsql.database'),
        'DB_OWNER_DATABASE' => config('database.connections.pgsql_owner.database'), 'DB_URL' => '', 'COURSE_TEST_DATABASE' => getenv('COURSE_TEST_DATABASE'),
        'GLOBAL_TEST_DATABASE' => getenv('GLOBAL_TEST_DATABASE'),
        'DB_USERNAME' => getenv('DB_APP_USERNAME'), 'DB_PASSWORD' => getenv('DB_APP_PASSWORD'),
        'DB_APP_USERNAME' => getenv('DB_APP_USERNAME'), 'DB_APP_PASSWORD' => getenv('DB_APP_PASSWORD'),
        'DB_OWNER_USERNAME' => $connection['username'], 'DB_OWNER_PASSWORD' => $connection['password'],
    ]);
    $release = sys_get_temp_dir().'/program-activation-release-'.bin2hex(random_bytes(6));
    $workers = [];

    foreach ($operations as $operationSpec) {
        $operation = is_array($operationSpec) ? $operationSpec['operation'] : $operationSpec;
        $programId = is_array($operationSpec) ? $operationSpec['program_id'] : $fixture['programId'];
        $ready = sys_get_temp_dir().'/program-activation-ready-'.bin2hex(random_bytes(6));
        $command = $operation === 'command'
            ? [PHP_BINARY, 'tests/Support/awareness-program-reconcile-command.php', $ready, $release]
            : [PHP_BINARY, 'tests/Support/awareness-program-concurrency-worker.php', $operation,
                $fixture['tenantId'], (string) $fixture['adminId'], (string) $programId, json_encode([$fixture['courseId']]), $ready,
                (string) $fixture['learnerId'], '0', $release];
        $process = new Process($command, dirname(__DIR__, 2), env: $environment, timeout: 30);
        $process->start();
        $workers[] = compact('operation', 'programId', 'ready', 'process');
    }
    foreach ($workers as $worker) {
        $deadline = microtime(true) + 10;
        while (! is_file($worker['ready']) && microtime(true) < $deadline) {
            usleep(20_000);
        }
        expect(is_file($worker['ready']))->toBeTrue($worker['process']->getErrorOutput());
    }
    file_put_contents($release, 'go');

    $results = [];
    foreach ($workers as $worker) {
        $worker['process']->wait();
        $results[] = [
            'operation' => $worker['operation'],
            'successful' => $worker['process']->isSuccessful(),
            'output' => $worker['process']->getErrorOutput().$worker['process']->getOutput(),
        ];
        @unlink($worker['ready']);
    }
    @unlink($release);

    return $results;
}

test('scheduled command activates through canonical service with system audit and is idempotent', function () {
    $fixture = committedScheduledProgram();
    try {
        $connection = config('database.connections.pgsql_owner');
        $environment = [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => config('database.connections.pgsql.database'),
            'DB_OWNER_DATABASE' => config('database.connections.pgsql_owner.database'), 'DB_URL' => '', 'COURSE_TEST_DATABASE' => getenv('COURSE_TEST_DATABASE'),
            'GLOBAL_TEST_DATABASE' => getenv('GLOBAL_TEST_DATABASE'),
            'DB_USERNAME' => env('DB_APP_USERNAME'), 'DB_PASSWORD' => env('DB_APP_PASSWORD'),
            'DB_APP_USERNAME' => env('DB_APP_USERNAME'), 'DB_APP_PASSWORD' => env('DB_APP_PASSWORD'),
            'DB_OWNER_USERNAME' => $connection['username'], 'DB_OWNER_PASSWORD' => $connection['password'],
        ];
        foreach ([1, 2] as $_) {
            $process = new Process([PHP_BINARY, base_path('tests/Support/awareness-program-reconcile-command.php')], base_path(), env: $environment, timeout: 30);
            $process->run();
            expect($process->isSuccessful())->toBeTrue($process->getErrorOutput().$process->getOutput());
        }
        $db = DB::connection('pgsql_owner');
        expect($db->table('awareness_programs')->where('id', $fixture['programId'])->value('status'))->toBe('active')
            ->and($db->table('awareness_program_assignment_resolutions')->where('awareness_program_id', $fixture['programId'])->count())->toBe(1)
            ->and($db->table('audit_logs')->where('action', 'awareness_program.activated')->where('subject_id', (string) $fixture['programId'])->whereNull('actor_user_id')->count())->toBe(1);
    } finally {
        cleanupScheduledProgram($fixture);
    }
});

test('scheduler registration uses the canonical reconciliation command every minute', function () {
    expect(file_get_contents(base_path('routes/console.php')))->toContain("Schedule::command('awareness-programs:reconcile')->everyMinute()->withoutOverlapping()");
});

test('direct assignment versus require-fresh activation converges to one open assignment', function () {
    $fixture = committedScheduledProgram();
    try {
        $results = runDueProgramRace($fixture, ['direct_assign', 'reconcile']);
        $db = DB::connection('pgsql_owner');
        $resolution = $db->table('awareness_program_assignment_resolutions')->where('awareness_program_id', $fixture['programId'])->sole();
        expect(collect($results)->where('successful', true)->count())->toBeGreaterThanOrEqual(1, json_encode($results, JSON_THROW_ON_ERROR))
            ->and($db->table('course_assignments')->where('tenant_id', $fixture['tenantId'])->where('learner_id', $fixture['learnerId'])->where('course_id', $fixture['courseId'])->whereIn('status', ['assigned', 'in_progress', 'needs_attention'])->count())->toBe(1)
            ->and($resolution->outcome)->toBeIn(['created', 'reused']);
    } finally {
        cleanupScheduledProgram($fixture);
    }
});

test('assignment completion and certificate issuance versus fresh activation preserve independent cycles', function () {
    $fixture = committedScheduledProgram();
    $oldAssignmentId = addCommittedAssignment($fixture);
    try {
        $results = runDueProgramRace($fixture, ['complete_assignment', 'reconcile']);
        $db = DB::connection('pgsql_owner');
        $resolution = $db->table('awareness_program_assignment_resolutions')->where('awareness_program_id', $fixture['programId'])->sole();
        $openAssignments = $db->table('course_assignments')
            ->where('tenant_id', $fixture['tenantId'])
            ->where('learner_id', $fixture['learnerId'])
            ->where('course_id', $fixture['courseId'])
            ->whereIn('status', ['assigned', 'in_progress', 'needs_attention'])
            ->get();

        expect(collect($results)->every(fn (array $result): bool => $result['successful']))->toBeTrue(json_encode($results, JSON_THROW_ON_ERROR))
            ->and($db->table('course_assignments')->where('id', $oldAssignmentId)->value('status'))->toBe('completed')
            ->and($db->table('course_certificates')->where('course_assignment_id', $oldAssignmentId)->count())->toBe(1)
            ->and($openAssignments->count())->toBeLessThanOrEqual(1)
            ->and($resolution->outcome)->toBeIn(['created', 'reused']);

        if ($resolution->course_assignment_id !== $oldAssignmentId) {
            expect($db->table('course_certificates')->where('course_assignment_id', $resolution->course_assignment_id)->count())->toBe(0);
        }
    } finally {
        cleanupScheduledProgram($fixture);
    }
});

test('two simultaneous require-fresh Programs reuse one exact open assignment', function () {
    $fixture = committedScheduledProgram();
    $secondProgramId = addCommittedScheduledProgram($fixture, 'require_fresh_completion', $fixture['versionId'], 'Kedua');
    try {
        $results = runDueProgramRace($fixture, [
            ['operation' => 'reconcile', 'program_id' => $fixture['programId']],
            ['operation' => 'reconcile', 'program_id' => $secondProgramId],
        ]);
        $db = DB::connection('pgsql_owner');
        $resolutions = $db->table('awareness_program_assignment_resolutions')->whereIn('awareness_program_id', [$fixture['programId'], $secondProgramId])->get();
        expect(collect($results)->every(fn (array $result): bool => $result['successful']))->toBeTrue(json_encode($results, JSON_THROW_ON_ERROR))
            ->and($resolutions->pluck('outcome')->sort()->values()->all())->toBe(['created', 'reused'])
            ->and($resolutions->pluck('course_assignment_id')->unique())->toHaveCount(1)
            ->and($db->table('course_assignments')->where('tenant_id', $fixture['tenantId'])->whereIn('status', ['assigned', 'in_progress', 'needs_attention'])->count())->toBe(1);
    } finally {
        cleanupScheduledProgram($fixture);
    }
});

test('two simultaneous require-fresh Programs with different pins create once and block the conflict', function () {
    $fixture = committedScheduledProgram();
    $versionTwoId = addCommittedPublishedVersion($fixture, 2);
    $secondProgramId = addCommittedScheduledProgram($fixture, 'require_fresh_completion', $versionTwoId, 'Versi Dua');
    try {
        $results = runDueProgramRace($fixture, [
            ['operation' => 'reconcile', 'program_id' => $fixture['programId']],
            ['operation' => 'reconcile', 'program_id' => $secondProgramId],
        ]);
        $db = DB::connection('pgsql_owner');
        $resolutions = $db->table('awareness_program_assignment_resolutions')->whereIn('awareness_program_id', [$fixture['programId'], $secondProgramId])->get();
        expect(collect($results)->every(fn (array $result): bool => $result['successful']))->toBeTrue(json_encode($results, JSON_THROW_ON_ERROR))
            ->and($resolutions->pluck('outcome')->sort()->values()->all())->toBe(['blocked', 'created'], json_encode([
                'workers' => $results,
                'programs' => $db->table('awareness_programs')->whereIn('id', [$fixture['programId'], $secondProgramId])->get(),
                'courses' => $db->table('awareness_program_courses')->whereIn('awareness_program_id', [$fixture['programId'], $secondProgramId])->get(),
                'resolutions' => $resolutions,
            ], JSON_THROW_ON_ERROR))
            ->and($resolutions->where('outcome', 'blocked')->sole()->blocked_reason)->toBe('version_conflict')
            ->and($db->table('course_assignments')->where('tenant_id', $fixture['tenantId'])->whereIn('status', ['assigned', 'in_progress', 'needs_attention'])->count())->toBe(1);
    } finally {
        cleanupScheduledProgram($fixture);
    }
});

test('accept-existing and require-fresh Programs retain policy-specific concurrent outcomes', function () {
    $fixture = committedScheduledProgram('accept_existing_completion');
    $freshProgramId = addCommittedScheduledProgram($fixture, 'require_fresh_completion', $fixture['versionId'], 'Fresh');
    $completedAssignmentId = addCommittedAssignment($fixture, 'completed');
    try {
        $results = runDueProgramRace($fixture, [
            ['operation' => 'reconcile', 'program_id' => $fixture['programId']],
            ['operation' => 'reconcile', 'program_id' => $freshProgramId],
        ]);
        $db = DB::connection('pgsql_owner');
        $acceptResolution = $db->table('awareness_program_assignment_resolutions')->where('awareness_program_id', $fixture['programId'])->sole();
        $freshResolution = $db->table('awareness_program_assignment_resolutions')->where('awareness_program_id', $freshProgramId)->sole();
        expect(collect($results)->every(fn (array $result): bool => $result['successful']))->toBeTrue(json_encode($results, JSON_THROW_ON_ERROR))
            ->and($acceptResolution->outcome)->toBe('reused')
            ->and($acceptResolution->course_assignment_id)->toBe($completedAssignmentId)
            ->and($freshResolution->outcome)->toBe('created')
            ->and($freshResolution->course_assignment_id)->not->toBe($completedAssignmentId)
            ->and($db->table('course_assignments')->where('tenant_id', $fixture['tenantId'])->whereIn('status', ['assigned', 'in_progress', 'needs_attention'])->count())->toBe(1);
    } finally {
        cleanupScheduledProgram($fixture);
    }
});

test('scheduler command versus request reconciliation creates one authoritative outcome', function () {
    $fixture = committedScheduledProgram();
    try {
        $results = runDueProgramRace($fixture, ['command', 'reconcile']);
        $db = DB::connection('pgsql_owner');
        expect(collect($results)->every(fn (array $result): bool => $result['successful']))->toBeTrue(json_encode($results, JSON_THROW_ON_ERROR))
            ->and($db->table('awareness_program_assignment_resolutions')->where('awareness_program_id', $fixture['programId'])->count())->toBe(1)
            ->and($db->table('course_assignments')->where('tenant_id', $fixture['tenantId'])->where('status', '<>', 'cancelled')->count())->toBe(1);
    } finally {
        cleanupScheduledProgram($fixture);
    }
});

test('activation versus cancellation produces one legal serialized lifecycle result', function () {
    $fixture = committedScheduledProgram();
    try {
        $results = runDueProgramRace($fixture, ['reconcile', 'cancel']);
        $db = DB::connection('pgsql_owner');
        $resolutionCount = $db->table('awareness_program_assignment_resolutions')->where('awareness_program_id', $fixture['programId'])->count();
        expect(collect($results)->every(fn (array $result): bool => $result['successful']))->toBeTrue(json_encode($results, JSON_THROW_ON_ERROR))
            ->and($db->table('awareness_programs')->where('id', $fixture['programId'])->value('status'))->toBe('cancelled')
            ->and($resolutionCount)->toBeIn([0, 1]);
        if ($resolutionCount === 0) {
            expect($db->table('course_assignments')->where('tenant_id', $fixture['tenantId'])->count())->toBe(0);
        }
    } finally {
        cleanupScheduledProgram($fixture);
    }
});

test('double scheduled activation remains idempotent', function () {
    $fixture = committedScheduledProgram();
    try {
        $results = runDueProgramRace($fixture, ['command', 'command']);
        $db = DB::connection('pgsql_owner');
        expect(collect($results)->every(fn (array $result): bool => $result['successful']))->toBeTrue(json_encode($results, JSON_THROW_ON_ERROR))
            ->and($db->table('awareness_program_assignment_resolutions')->where('awareness_program_id', $fixture['programId'])->count())->toBe(1)
            ->and($db->table('course_assignments')->where('tenant_id', $fixture['tenantId'])->where('status', '<>', 'cancelled')->count())->toBe(1);
    } finally {
        cleanupScheduledProgram($fixture);
    }
});
