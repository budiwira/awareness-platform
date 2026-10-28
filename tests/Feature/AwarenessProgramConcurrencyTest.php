<?php

use App\Enums\UserRole;
use App\Services\AwarenessProgramLifecycleLock;
use App\Support\Database\DestructiveDatabaseGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

function committedAwarenessProgramRaceFixture(): array
{
    $database = config('database.connections.pgsql.database');
    expect($database)->toBeIn(['awareness_testing', 'awareness_course_testing']);
    app(DestructiveDatabaseGuard::class)->assertApproved($database);
    $db = DB::connection('pgsql_owner');
    $tenantId = (string) Str::uuid();
    $slug = 'program-race-'.Str::lower(Str::random(10));
    $db->table('tenants')->insert(['id' => $tenantId, 'name' => $slug, 'slug' => $slug, 'created_at' => now(), 'updated_at' => now()]);
    $platformId = $db->table('users')->insertGetId(['name' => 'Platform', 'email' => $slug.'-platform@test.dev', 'password' => 'password', 'role' => UserRole::SuperAdmin->value, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    $adminId = $db->table('users')->insertGetId(['name' => 'Admin', 'email' => $slug.'-admin@test.dev', 'password' => 'password', 'tenant_id' => $tenantId, 'role' => UserRole::TenantAdmin->value, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    $learnerId = $db->table('users')->insertGetId(['name' => 'Learner', 'email' => $slug.'-learner@test.dev', 'password' => 'password', 'tenant_id' => $tenantId, 'role' => UserRole::User->value, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    $unitIds = [];
    foreach (['Finance', 'HR'] as $name) {
        $unitIds[] = $db->table('organizational_units')->insertGetId(['tenant_id' => $tenantId, 'code' => strtolower($name), 'name' => $name, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }
    $db->table('organizational_unit_memberships')->insert(['tenant_id' => $tenantId, 'organizational_unit_id' => $unitIds[0], 'user_id' => $learnerId, 'created_at' => now(), 'updated_at' => now()]);
    $packageId = $db->table('packages')->insertGetId(['name' => $slug, 'slug' => $slug, 'price_monthly' => 0, 'max_users' => 10, 'features' => '[]', 'includes_all_modules' => false, 'is_active' => true, 'is_free' => false, 'created_at' => now(), 'updated_at' => now()]);
    $db->table('subscriptions')->insert(['tenant_id' => $tenantId, 'package_id' => $packageId, 'kind' => 'standard', 'status' => 'active', 'started_at' => now()->subMinute(), 'created_at' => now(), 'updated_at' => now()]);
    $courseIds = [];
    foreach ([1, 2] as $number) {
        $courseId = $db->table('courses')->insertGetId(['code' => $slug.'-'.$number, 'created_by' => $platformId, 'created_at' => now(), 'updated_at' => now()]);
        $versionId = $db->table('course_versions')->insertGetId(['course_id' => $courseId, 'version_number' => 1, 'state' => 'published', 'title' => 'Race Course '.$number, 'learning_objectives' => '[]', 'created_by' => $platformId, 'published_by' => $platformId, 'published_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $db->table('courses')->where('id', $courseId)->update(['current_published_version_id' => $versionId]);
        $db->table('package_course')->insert(['package_id' => $packageId, 'course_id' => $courseId, 'created_by' => $platformId, 'created_at' => now()]);
        $courseIds[] = $courseId;
    }
    $programId = $db->table('awareness_programs')->insertGetId(['tenant_id' => $tenantId, 'name' => 'Program Race', 'status' => 'draft', 'target_type' => 'organizational_units', 'start_at' => DB::raw("CURRENT_TIMESTAMP + INTERVAL '1 day'"), 'due_at' => DB::raw("CURRENT_TIMESTAMP + INTERVAL '8 days'"), 'created_by' => $adminId, 'created_at' => now(), 'updated_at' => now()]);
    foreach ($unitIds as $unitId) {
        $db->table('awareness_program_organizational_units')->insert(['tenant_id' => $tenantId, 'awareness_program_id' => $programId, 'organizational_unit_id' => $unitId, 'created_at' => now(), 'updated_at' => now()]);
    }
    foreach ($courseIds as $index => $courseId) {
        $db->table('awareness_program_courses')->insert(['tenant_id' => $tenantId, 'awareness_program_id' => $programId, 'course_id' => $courseId, 'position' => $index + 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    return compact('tenantId', 'platformId', 'adminId', 'learnerId', 'unitIds', 'packageId', 'courseIds', 'programId');
}

function runAwarenessProgramRace(array $fixture, string $first, string $second): array
{
    $connection = config('database.connections.pgsql_owner');
    $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', $connection['host'], $connection['port'], $connection['database']);
    $locker = new PDO($dsn, $connection['username'], $connection['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $locker->beginTransaction();
    $statement = $locker->prepare('SELECT pg_advisory_xact_lock(?, ?)');
    $statement->execute([AwarenessProgramLifecycleLock::ADVISORY_LOCK_NAMESPACE, $fixture['programId']]);
    $workers = [];
    foreach ([$first, $second] as $index => $operation) {
        $ready = sys_get_temp_dir().'/program-race-'.bin2hex(random_bytes(6)).'.ready';
        $workers[] = ['ready' => $ready, 'process' => new Process([
            PHP_BINARY, 'tests/Support/awareness-program-concurrency-worker.php', $operation,
            $fixture['tenantId'], (string) $fixture['adminId'], (string) $fixture['programId'], json_encode($fixture['courseIds']), $ready,
            (string) $fixture['learnerId'], (string) $fixture['unitIds'][1],
        ], dirname(__DIR__, 2), env: array_merge($_ENV, [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => config('database.connections.pgsql.database'),
            'DB_OWNER_DATABASE' => config('database.connections.pgsql_owner.database'), 'DB_URL' => '', 'COURSE_TEST_DATABASE' => getenv('COURSE_TEST_DATABASE'),
            'GLOBAL_TEST_DATABASE' => getenv('GLOBAL_TEST_DATABASE'),
            'DB_USERNAME' => getenv('DB_APP_USERNAME'), 'DB_PASSWORD' => getenv('DB_APP_PASSWORD'),
            'DB_APP_USERNAME' => getenv('DB_APP_USERNAME'), 'DB_APP_PASSWORD' => getenv('DB_APP_PASSWORD'),
            'DB_OWNER_USERNAME' => $connection['username'], 'DB_OWNER_PASSWORD' => $connection['password'],
            'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
        ]))];
        $workers[$index]['process']->start();
        $deadline = microtime(true) + 5;
        while (! is_file($ready) && microtime(true) < $deadline) {
            usleep(20_000);
        }
        expect(is_file($ready))->toBeTrue();
        usleep(80_000);
    }
    $locker->rollBack();
    $results = [];
    foreach ($workers as $worker) {
        $worker['process']->wait();
        expect($worker['process']->isSuccessful())->toBeTrue($worker['process']->getErrorOutput());
        $results[] = json_decode($worker['process']->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        @unlink($worker['ready']);
    }

    return $results;
}

function cleanupAwarenessProgramRace(array $fixture): void
{
    $db = DB::connection('pgsql_owner');
    $db->statement('ALTER TABLE awareness_program_courses DISABLE TRIGGER USER');
    $db->statement('ALTER TABLE awareness_program_organizational_units DISABLE TRIGGER USER');
    $db->statement('ALTER TABLE awareness_program_participants DISABLE TRIGGER USER');
    $db->statement('ALTER TABLE awareness_programs DISABLE TRIGGER USER');
    $db->statement('ALTER TABLE course_versions DISABLE TRIGGER USER');
    $db->table('audit_logs')->where('tenant_id', $fixture['tenantId'])->delete();
    $db->table('awareness_program_organizational_units')->where('awareness_program_id', $fixture['programId'])->delete();
    $db->table('awareness_program_courses')->where('awareness_program_id', $fixture['programId'])->delete();
    $db->table('awareness_program_participants')->where('awareness_program_id', $fixture['programId'])->delete();
    $db->table('awareness_programs')->where('id', $fixture['programId'])->delete();
    $db->statement('ALTER TABLE awareness_programs ENABLE TRIGGER USER');
    $db->statement('ALTER TABLE awareness_program_courses ENABLE TRIGGER USER');
    $db->statement('ALTER TABLE awareness_program_organizational_units ENABLE TRIGGER USER');
    $db->statement('ALTER TABLE awareness_program_participants ENABLE TRIGGER USER');
    $db->table('package_course')->whereIn('course_id', $fixture['courseIds'])->delete();
    $db->table('courses')->whereIn('id', $fixture['courseIds'])->update(['current_published_version_id' => null]);
    $db->table('course_versions')->whereIn('course_id', $fixture['courseIds'])->delete();
    $db->table('courses')->whereIn('id', $fixture['courseIds'])->delete();
    $db->statement('ALTER TABLE course_versions ENABLE TRIGGER USER');
    $db->table('subscriptions')->where('tenant_id', $fixture['tenantId'])->delete();
    $db->table('packages')->where('id', $fixture['packageId'])->delete();
    $db->table('organizational_unit_memberships')->where('tenant_id', $fixture['tenantId'])->delete();
    $db->table('organizational_units')->whereIn('id', $fixture['unitIds'])->delete();
    $db->table('users')->whereIn('id', [$fixture['learnerId'], $fixture['adminId'], $fixture['platformId']])->delete();
    $db->table('tenants')->where('id', $fixture['tenantId'])->delete();
}

test('concurrent Schedule attempts serialize to one success and one conflict', function () {
    $fixture = committedAwarenessProgramRaceFixture();
    try {
        $results = runAwarenessProgramRace($fixture, 'schedule', 'schedule');
        expect(collect($results)->pluck('status')->sort()->values()->all())->toBe(['conflict', 'ok'], json_encode($results, JSON_THROW_ON_ERROR))
            ->and(DB::connection('pgsql_owner')->table('awareness_program_courses')->where('awareness_program_id', $fixture['programId'])->whereNull('course_version_id')->count())->toBe(0);
    } finally {
        cleanupAwarenessProgramRace($fixture);
    }
});

test('Draft edit versus Schedule serializes without partial configuration', function () {
    $fixture = committedAwarenessProgramRaceFixture();
    try {
        $results = runAwarenessProgramRace($fixture, 'schedule', 'edit');
        $program = DB::connection('pgsql_owner')->table('awareness_programs')->find($fixture['programId']);
        expect($results[0]['status'])->toBe('ok', json_encode($results, JSON_THROW_ON_ERROR))->and($results[1]['status'])->toBe('conflict')
            ->and($program->status)->toBe('scheduled')->and($program->name)->toBe('Program Race');
    } finally {
        cleanupAwarenessProgramRace($fixture);
    }
});

test('Course mutation versus Schedule serializes and never leaves partial pins', function () {
    $fixture = committedAwarenessProgramRaceFixture();
    try {
        $results = runAwarenessProgramRace($fixture, 'schedule', 'courses');
        $items = DB::connection('pgsql_owner')->table('awareness_program_courses')->where('awareness_program_id', $fixture['programId'])->orderBy('position')->get();
        expect($results[0]['status'])->toBe('ok', json_encode($results, JSON_THROW_ON_ERROR))->and($results[1]['status'])->toBe('conflict')
            ->and($items)->toHaveCount(2)->and($items->every(fn ($item) => $item->course_version_id !== null))->toBeTrue();
    } finally {
        cleanupAwarenessProgramRace($fixture);
    }
});

test('Organizational Unit move versus Schedule serializes to one coherent participant snapshot', function () {
    $fixture = committedAwarenessProgramRaceFixture();
    try {
        $results = runAwarenessProgramRace($fixture, 'schedule', 'move_unit');
        $participant = DB::connection('pgsql_owner')->table('awareness_program_participants')->where('awareness_program_id', $fixture['programId'])->sole();
        expect(collect($results)->pluck('status')->all())->toBe(['ok', 'ok'], json_encode($results, JSON_THROW_ON_ERROR))
            ->and($participant->organizational_unit_id)->toBe($fixture['unitIds'][1])
            ->and($participant->organizational_unit_code_snapshot)->toBe('hr')
            ->and($participant->organizational_unit_name_snapshot)->toBe('HR');
    } finally {
        cleanupAwarenessProgramRace($fixture);
    }
});
