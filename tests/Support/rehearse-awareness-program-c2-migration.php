<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CourseTestDatabaseIdentity;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$configuration = simplexml_load_file($root.'/phpunit.xml', SimpleXMLElement::class, LIBXML_NONET);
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
$migration = 'database/migrations/2026_10_22_040000_add_awareness_program_targeting_and_activation.php';
$tables = ['awareness_program_organizational_units', 'awareness_program_participants', 'awareness_program_assignment_resolutions'];

if (Artisan::call('migrate:fresh', ['--force' => true]) !== 0) {
    throw new RuntimeException('Unable to establish the isolated C2 rehearsal baseline: '.Artisan::output());
}

$laterMigrations = [
    'database/migrations/2026_10_23_020000_create_course_targeted_remediations.php',
    'database/migrations/2026_10_23_010000_create_learning_path_assignments.php',
    'database/migrations/2026_10_23_000000_create_learning_path_catalogue.php',
    'database/migrations/2026_10_22_090000_add_credit_authority_to_course_video_playback_sessions.php',
    'database/migrations/2026_10_22_080000_allow_program_pinned_course_version_tenant_admin_read.php',
    'database/migrations/2026_10_22_070000_add_awareness_program_learner_select_policies.php',
    'database/migrations/2026_10_22_060000_add_awareness_program_completion_policy.php',
    'database/migrations/2026_10_22_050000_allow_recurring_course_assignments.php',
];
foreach ($laterMigrations as $laterMigration) {
    if (Artisan::call('migrate:rollback', ['--path' => $laterMigration, '--force' => true]) !== 0) {
        throw new RuntimeException("Unable to remove later migration {$laterMigration}: ".Artisan::output());
    }
}

$verifyForward = static function () use ($tables): array {
    foreach ($tables as $table) {
        if (! Schema::hasTable($table)) {
            throw new RuntimeException("Missing C2 table {$table}.");
        }
        $security = DB::selectOne('SELECT relrowsecurity FROM pg_class WHERE oid = ?::regclass', [$table]);
        if (! $security?->relrowsecurity) {
            throw new RuntimeException("RLS is disabled on {$table}.");
        }
        if (DB::table('information_schema.role_table_grants')->where('grantee', 'PUBLIC')->where('table_name', $table)->whereIn('privilege_type', ['INSERT', 'UPDATE', 'DELETE'])->exists()) {
            throw new RuntimeException("PUBLIC mutation grant found on {$table}.");
        }
    }
    if (! Schema::hasColumn('awareness_programs', 'target_type')) {
        throw new RuntimeException('The Program target_type column is missing.');
    }
    $constraints = DB::table('information_schema.table_constraints')->where('table_name', 'awareness_program_assignment_resolutions')->pluck('constraint_name');
    foreach (['awareness_program_resolutions_program_tenant_fk', 'awareness_program_resolutions_participant_fk', 'awareness_program_resolutions_course_fk', 'awareness_program_resolutions_assignment_fk'] as $constraint) {
        if (! $constraints->contains($constraint)) {
            throw new RuntimeException("Missing provenance constraint {$constraint}.");
        }
    }
    foreach (['course_assignments_one_non_cancelled', 'course_assignments_resolution_provenance_unique', 'awareness_program_courses_resolution_ancestry_unique'] as $index) {
        if (! DB::table('pg_indexes')->where('indexname', $index)->exists()) {
            throw new RuntimeException("Missing expected index {$index}.");
        }
    }
    $securityDefiner = DB::selectOne("SELECT count(*) AS aggregate FROM pg_proc WHERE proname LIKE 'enforce_awareness_program_%' AND prosecdef")->aggregate;
    if ((int) $securityDefiner !== 0) {
        throw new RuntimeException('A C2 invariant function unexpectedly uses SECURITY DEFINER.');
    }

    return ['tables' => count($tables), 'provenance_fks' => 4, 'rls' => true, 'security_definer' => false];
};

$forward = $verifyForward();
Artisan::call('migrate:rollback', ['--path' => $migration, '--force' => true]);
foreach ($tables as $table) {
    if (Schema::hasTable($table)) {
        throw new RuntimeException("Targeted rollback retained {$table}.");
    }
}
if (! Schema::hasTable('awareness_programs') || Schema::hasColumn('awareness_programs', 'target_type')) {
    throw new RuntimeException('Targeted rollback removed C1 state or retained the C2 column.');
}
if (! DB::table('pg_indexes')->where('indexname', 'course_assignments_one_non_cancelled')->exists()) {
    throw new RuntimeException('Targeted rollback changed CourseAssignment business uniqueness.');
}
$rollback = ['c2_removed' => true, 'c1_preserved' => true, 'assignment_uniqueness_preserved' => true];

Artisan::call('migrate', ['--path' => $migration, '--force' => true]);
$restored = $verifyForward();
fwrite(STDOUT, json_encode(['identity' => $identity, 'forward' => $forward, 'rollback' => $rollback, 'restored' => $restored], JSON_THROW_ON_ERROR).PHP_EOL);
