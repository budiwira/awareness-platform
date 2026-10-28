<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CourseTestDatabaseIdentity;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$configuration = simplexml_load_file($root.'/phpunit.xml', SimpleXMLElement::class, LIBXML_NONET);
if ($configuration === false) {
    throw new RuntimeException('Unable to read phpunit.xml.');
}
foreach ($configuration->php->env as $entry) {
    if ((string) $entry['name'] !== '') {
        putenv((string) $entry['name'].'='.(string) $entry['value']);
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
if (Artisan::call('migrate:fresh', ['--force' => true]) !== 0) {
    throw new RuntimeException('Unable to establish isolated E2 rehearsal baseline: '.Artisan::output());
}

$laterMigration = 'database/migrations/2026_10_23_020000_create_course_targeted_remediations.php';
if (Artisan::call('migrate:rollback', ['--path' => $laterMigration, '--force' => true]) !== 0) {
    throw new RuntimeException("Unable to remove later migration {$laterMigration}: ".Artisan::output());
}

$path = 'database/migrations/2026_10_23_010000_create_learning_path_assignments.php';
$verifyForward = static function (): array {
    $tables = ['learning_path_assignments', 'learning_path_assignment_courses'];
    foreach ($tables as $table) {
        if (! Schema::hasTable($table)) {
            throw new RuntimeException("Missing {$table} after forward migration.");
        }
        if (! DB::selectOne('SELECT relrowsecurity FROM pg_class WHERE oid = ?::regclass', [$table])->relrowsecurity) {
            throw new RuntimeException("RLS is not enabled for {$table}.");
        }
    }
    foreach (['learning_path_assignments_one_active', 'learning_path_assignment_courses_course_unique', 'learning_path_assignment_courses_position_unique'] as $index) {
        if (! DB::table('pg_indexes')->where('schemaname', 'public')->where('indexname', $index)->exists()) {
            throw new RuntimeException("Missing integrity index {$index}.");
        }
    }
    $policies = DB::table('pg_policies')->where('schemaname', 'public')->whereIn('tablename', $tables)->pluck('policyname')->sort()->values()->all();
    if (count($policies) !== 6) {
        throw new RuntimeException('Expected six explicit Learning Path assignment RLS policies.');
    }
    $securityDefiner = (int) DB::selectOne("SELECT count(*) AS aggregate FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = 'public' AND p.proname IN ('enforce_learning_path_assignment_immutability', 'enforce_learning_path_assignment_course_immutability') AND p.prosecdef")->aggregate;
    if ($securityDefiner !== 0) {
        throw new RuntimeException('Learning Path assignment migration added SECURITY DEFINER.');
    }

    return ['tables' => $tables, 'rls_policy_count' => count($policies), 'security_definer_added' => false];
};

$initialForward = $verifyForward();
if (Artisan::call('migrate:rollback', ['--path' => $path, '--force' => true]) !== 0) {
    throw new RuntimeException('Targeted rollback failed: '.Artisan::output());
}
$rollback = ['assignments_removed' => ! Schema::hasTable('learning_path_assignments'), 'snapshots_removed' => ! Schema::hasTable('learning_path_assignment_courses')];
if (in_array(false, $rollback, true)) {
    throw new RuntimeException('Targeted rollback retained Learning Path assignment tables.');
}
if (Artisan::call('migrate', ['--path' => $path, '--force' => true]) !== 0) {
    throw new RuntimeException('Targeted forward migration failed: '.Artisan::output());
}
$restoredForward = $verifyForward();

fwrite(STDOUT, json_encode(['identity' => $identity, 'initial_forward' => $initialForward, 'targeted_rollback' => $rollback, 'forward_again' => $restoredForward], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL);
