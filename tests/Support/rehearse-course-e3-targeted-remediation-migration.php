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
    throw new RuntimeException('Unable to establish isolated E3 rehearsal baseline: '.Artisan::output());
}

$path = 'database/migrations/2026_10_23_020000_create_course_targeted_remediations.php';
$verifyForward = static function (): array {
    $table = 'course_targeted_remediations';
    if (! Schema::hasTable($table)) {
        throw new RuntimeException('Targeted remediation table is missing.');
    }
    if (! DB::selectOne('SELECT relrowsecurity FROM pg_class WHERE oid = ?::regclass', [$table])->relrowsecurity) {
        throw new RuntimeException('RLS is disabled for targeted remediation.');
    }
    if (! DB::table('pg_indexes')->where('schemaname', 'public')->where('indexname', 'course_targeted_remediations_one_non_cancelled_source')->exists()) {
        throw new RuntimeException('Non-cancelled source uniqueness index is missing.');
    }
    $policies = DB::table('pg_policies')->where('schemaname', 'public')->where('tablename', $table)->pluck('policyname')->sort()->values()->all();
    if (count($policies) !== 3) {
        throw new RuntimeException('Expected three explicit targeted remediation RLS policies.');
    }
    $securityDefiner = (int) DB::selectOne("SELECT count(*) AS aggregate FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = 'public' AND p.proname = 'enforce_course_targeted_remediation_integrity' AND p.prosecdef")->aggregate;
    if ($securityDefiner !== 0) {
        throw new RuntimeException('Targeted remediation migration added SECURITY DEFINER.');
    }

    return ['table' => $table, 'rls_policy_count' => count($policies), 'non_cancelled_unique' => true, 'security_definer_added' => false];
};

$initialForward = $verifyForward();
if (Artisan::call('migrate:rollback', ['--path' => $path, '--force' => true]) !== 0) {
    throw new RuntimeException('Targeted rollback failed: '.Artisan::output());
}
$rollback = ['table_removed' => ! Schema::hasTable('course_targeted_remediations')];
if (! $rollback['table_removed']) {
    throw new RuntimeException('Targeted rollback retained the remediation table.');
}
if (Artisan::call('migrate', ['--path' => $path, '--force' => true]) !== 0) {
    throw new RuntimeException('Targeted forward migration failed: '.Artisan::output());
}
$restoredForward = $verifyForward();

fwrite(STDOUT, json_encode(['identity' => $identity, 'initial_forward' => $initialForward, 'targeted_rollback' => $rollback, 'forward_again' => $restoredForward], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL);
