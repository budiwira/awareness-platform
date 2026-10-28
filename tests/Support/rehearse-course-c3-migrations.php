<?php

use App\Enums\UserRole;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\CourseTestDatabaseIdentity;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$configuration = simplexml_load_file($root.'/phpunit.xml', SimpleXMLElement::class, LIBXML_NONET);
if ($configuration === false) {
    throw new RuntimeException('Unable to read phpunit.xml.');
}
foreach ($configuration->php->env as $entry) {
    $name = (string) $entry['name'];
    if ($name !== '') {
        putenv($name.'='.(string) $entry['value']);
    }
}
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => CourseTestDatabaseIdentity::DATABASE, 'DB_OWNER_DATABASE' => CourseTestDatabaseIdentity::DATABASE, 'DB_URL' => '', 'COURSE_TEST_DATABASE' => CourseTestDatabaseIdentity::DATABASE] as $name => $value) {
    putenv($name.'='.$value);
}
putenv('DB_USERNAME='.getenv('DB_APP_USERNAME'));
putenv('DB_PASSWORD='.getenv('DB_APP_PASSWORD'));

$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$identity = CourseTestDatabaseIdentity::assert(requireApplicationRole: true);
DB::setDefaultConnection('pgsql_owner');
$freshExitCode = Artisan::call('migrate:fresh', ['--force' => true]);
if ($freshExitCode !== 0) {
    throw new RuntimeException('Unable to establish the isolated C3 rehearsal baseline: '.Artisan::output());
}

$paths = [
    'recurring' => 'database/migrations/2026_10_22_050000_allow_recurring_course_assignments.php',
    'policy' => 'database/migrations/2026_10_22_060000_add_awareness_program_completion_policy.php',
    'learner_rls' => 'database/migrations/2026_10_22_070000_add_awareness_program_learner_select_policies.php',
    'pinned_version_rls' => 'database/migrations/2026_10_22_080000_allow_program_pinned_course_version_tenant_admin_read.php',
];

$indexExists = static fn (string $name): bool => DB::table('pg_indexes')
    ->where('schemaname', 'public')->where('indexname', $name)->exists();

$verifyForward = static function () use ($indexExists): array {
    if (! $indexExists('course_assignments_one_open') || $indexExists('course_assignments_one_non_cancelled')) {
        throw new RuntimeException('CourseAssignment indexes are not in the C3 forward state.');
    }
    $definition = (string) DB::table('pg_indexes')->where('schemaname', 'public')
        ->where('indexname', 'course_assignments_one_open')->value('indexdef');
    foreach (['tenant_id', 'learner_id', 'course_id', 'assigned', 'in_progress', 'needs_attention'] as $fragment) {
        if (! str_contains($definition, $fragment)) {
            throw new RuntimeException("The one-open index is missing {$fragment}.");
        }
    }
    if (! Schema::hasColumn('awareness_programs', 'completion_policy')) {
        throw new RuntimeException('The completion_policy column is missing.');
    }
    $default = (string) DB::table('information_schema.columns')
        ->where('table_schema', 'public')->where('table_name', 'awareness_programs')
        ->where('column_name', 'completion_policy')->value('column_default');
    if (! str_contains($default, 'accept_existing_completion')) {
        throw new RuntimeException('The completion_policy default is not backward compatible.');
    }
    $requiredPolicies = [
        'awareness_programs_learner_select',
        'awareness_program_courses_learner_select',
        'awareness_program_participants_learner_select',
        'awareness_program_resolutions_learner_select',
        'course_versions_program_tenant_admin_select',
    ];
    $policies = DB::table('pg_policies')->where('schemaname', 'public')
        ->whereIn('policyname', $requiredPolicies)->pluck('policyname');
    if ($policies->count() !== count($requiredPolicies)) {
        throw new RuntimeException('One or more C3 RLS policies are missing.');
    }
    $securityDefiner = (int) DB::selectOne(<<<'SQL'
        SELECT count(*) AS aggregate
        FROM pg_proc function
        JOIN pg_namespace namespace ON namespace.oid = function.pronamespace
        WHERE namespace.nspname = 'public'
          AND function.prosecdef
          AND function.proname IN ('enforce_awareness_program_completion_policy')
    SQL)->aggregate;
    if ($securityDefiner !== 0) {
        throw new RuntimeException('A C3 function unexpectedly uses SECURITY DEFINER.');
    }

    return [
        'one_open_index' => true,
        'legacy_index_removed' => true,
        'completion_policy_default' => 'accept_existing_completion',
        'rls_policies' => $requiredPolicies,
        'security_definer_added' => false,
    ];
};

$forward = $verifyForward();

foreach (array_reverse($paths) as $path) {
    $exitCode = Artisan::call('migrate:rollback', ['--path' => $path, '--force' => true]);
    if ($exitCode !== 0) {
        throw new RuntimeException("Compatible targeted rollback failed for {$path}: ".Artisan::output());
    }
}
if (! $indexExists('course_assignments_one_non_cancelled') || $indexExists('course_assignments_one_open')) {
    throw new RuntimeException('Compatible rollback did not restore legacy CourseAssignment uniqueness.');
}
if (Schema::hasColumn('awareness_programs', 'completion_policy')) {
    throw new RuntimeException('Compatible rollback retained completion_policy.');
}
foreach (['awareness_programs_learner_select', 'awareness_program_courses_learner_select', 'awareness_program_participants_learner_select', 'awareness_program_resolutions_learner_select', 'course_versions_program_tenant_admin_select'] as $policy) {
    if (DB::table('pg_policies')->where('schemaname', 'public')->where('policyname', $policy)->exists()) {
        throw new RuntimeException("Compatible rollback retained {$policy}.");
    }
}
$compatibleRollback = ['legacy_index_restored' => true, 'completion_policy_removed' => true, 'c3_rls_removed' => true];

foreach ($paths as $path) {
    $exitCode = Artisan::call('migrate', ['--path' => $path, '--force' => true]);
    if ($exitCode !== 0) {
        throw new RuntimeException("Targeted forward migration failed for {$path}: ".Artisan::output());
    }
}
$restored = $verifyForward();

$db = DB::connection('pgsql_owner');
$tenantId = (string) Str::uuid();
$slug = 'c3-rehearsal-'.Str::lower(Str::random(8));
$db->table('tenants')->insert(['id' => $tenantId, 'name' => $slug, 'slug' => $slug, 'created_at' => now(), 'updated_at' => now()]);
$platformId = $db->table('users')->insertGetId(['name' => 'C3 Rehearsal Platform', 'email' => $slug.'-platform@test.dev', 'password' => 'password', 'role' => UserRole::SuperAdmin->value, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
$adminId = $db->table('users')->insertGetId(['name' => 'C3 Rehearsal Admin', 'email' => $slug.'-admin@test.dev', 'password' => 'password', 'tenant_id' => $tenantId, 'role' => UserRole::TenantAdmin->value, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
$learnerId = $db->table('users')->insertGetId(['name' => 'C3 Rehearsal Learner', 'email' => $slug.'-learner@test.dev', 'password' => 'password', 'tenant_id' => $tenantId, 'role' => UserRole::User->value, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
$programId = $db->table('awareness_programs')->insertGetId(['tenant_id' => $tenantId, 'name' => 'Existing C2 Program', 'status' => 'draft', 'created_by' => $adminId, 'created_at' => now(), 'updated_at' => now()]);
if ($db->table('awareness_programs')->where('id', $programId)->value('completion_policy') !== 'accept_existing_completion') {
    throw new RuntimeException('Existing-style Program did not receive the backward-compatible default.');
}
$courseId = $db->table('courses')->insertGetId(['code' => $slug, 'created_by' => $platformId, 'next_version_number' => 2, 'created_at' => now(), 'updated_at' => now()]);
$versionId = $db->table('course_versions')->insertGetId(['course_id' => $courseId, 'version_number' => 1, 'state' => 'published', 'title' => 'C3 Rehearsal Course', 'learning_objectives' => '[]', 'created_by' => $platformId, 'published_by' => $platformId, 'published_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
$db->table('courses')->where('id', $courseId)->update(['current_published_version_id' => $versionId]);
foreach ([now()->subYear(), now()] as $completedAt) {
    $db->table('course_assignments')->insert([
        'tenant_id' => $tenantId, 'learner_id' => $learnerId, 'course_id' => $courseId,
        'course_version_id' => $versionId, 'assigned_by' => $adminId, 'status' => 'completed',
        'assigned_at' => $completedAt->copy()->subDay(), 'started_at' => $completedAt->copy()->subHour(),
        'completed_at' => $completedAt, 'created_at' => $completedAt, 'updated_at' => $completedAt,
    ]);
}

$guardMessage = 'Cannot restore legacy CourseAssignment uniqueness because recurring completion data already exists.';
$rollbackFailure = null;
$recurringMigration = require $root.'/'.$paths['recurring'];
try {
    $recurringMigration->down();
} catch (Throwable $exception) {
    $rollbackFailure = $exception->getMessage();
}
if ($rollbackFailure === null) {
    throw new RuntimeException('Recurring-data rollback unexpectedly succeeded.');
}
if (! str_contains((string) $rollbackFailure, $guardMessage)) {
    throw new RuntimeException('Recurring-data rollback failed without the explicit safety message: '.(string) $rollbackFailure);
}
if (! $indexExists('course_assignments_one_open') || $indexExists('course_assignments_one_non_cancelled')) {
    throw new RuntimeException('Rejected rollback changed the forward index state.');
}
if ($db->table('course_assignments')->where('tenant_id', $tenantId)->where('learner_id', $learnerId)->where('course_id', $courseId)->where('status', 'completed')->count() !== 2) {
    throw new RuntimeException('Rejected rollback changed recurring completion evidence.');
}
$final = $verifyForward();

fwrite(STDOUT, json_encode([
    'identity' => $identity,
    'initial_forward' => $forward,
    'compatible_rollback' => $compatibleRollback,
    'forward_again' => $restored,
    'existing_program_default' => 'accept_existing_completion',
    'incompatible_rollback' => ['rejected' => true, 'message' => $guardMessage, 'completed_rows_preserved' => 2],
    'final_forward' => $final,
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL);
