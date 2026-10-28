<?php

use Symfony\Component\Process\Process;
use Tests\Support\CourseTestDatabaseIdentity;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$arguments = array_slice($argv, 1);

if (in_array('--help', $arguments, true) || in_array('-h', $arguments, true)) {
    echo "Course-only isolated test runner\n";
    echo "Usage: composer test:course -- [test paths and PHPUnit/Pest options]\n";
    echo "With no paths, runs tests/Feature/Course*.php, tests/Unit/Course*.php, and the destructive database guard.\n";
    exit(0);
}

$configuration = simplexml_load_file($root.'/phpunit.xml', SimpleXMLElement::class, LIBXML_NONET);
if ($configuration === false) {
    fwrite(STDERR, "Unable to read the shared PHPUnit test configuration.\n");
    exit(1);
}

$testEnvironment = [];
foreach ($configuration->php->env as $entry) {
    $name = (string) $entry['name'];
    if ($name !== '') {
        $testEnvironment[$name] = (string) $entry['value'];
    }
}

$runtimeUsername = $testEnvironment['DB_USERNAME'] ?? '';
$runtimePassword = $testEnvironment['DB_PASSWORD'] ?? '';
$applicationUsername = $testEnvironment['DB_APP_USERNAME'] ?? '';
$applicationPassword = $testEnvironment['DB_APP_PASSWORD'] ?? '';
$ownerUsername = $testEnvironment['DB_OWNER_USERNAME'] ?? '';
$ownerPassword = $testEnvironment['DB_OWNER_PASSWORD'] ?? '';
if ($runtimeUsername === ''
    || $runtimePassword === ''
    || $applicationUsername !== 'awareness_app'
    || $applicationPassword === ''
    || $ownerUsername === ''
    || $ownerPassword === '') {
    fwrite(STDERR, "The shared PHPUnit configuration is missing the configured Course app or owner test credentials.\n");
    exit(1);
}

$testEnvironment = array_replace($testEnvironment, [
    'APP_ENV' => 'testing',
    'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
    'DB_CONNECTION' => 'pgsql',
    'DB_DATABASE' => CourseTestDatabaseIdentity::DATABASE,
    'DB_OWNER_DATABASE' => CourseTestDatabaseIdentity::DATABASE,
    'DB_URL' => '',
    'DB_USERNAME' => $runtimeUsername,
    'DB_PASSWORD' => $runtimePassword,
    'DB_APP_USERNAME' => $applicationUsername,
    'DB_APP_PASSWORD' => $applicationPassword,
    'DB_OWNER_USERNAME' => $ownerUsername,
    'DB_OWNER_PASSWORD' => $ownerPassword,
    'COURSE_TEST_DATABASE' => CourseTestDatabaseIdentity::DATABASE,
]);

$identityProcess = new Process(
    [PHP_BINARY, 'tests/Support/assert-course-test-database.php'],
    $root,
    timeout: 30,
    env: $testEnvironment,
);
$identityProcess->run();
if (! $identityProcess->isSuccessful()) {
    fwrite(STDERR, "Course database preflight failed before test setup:\n");
    fwrite(STDERR, $identityProcess->getErrorOutput().$identityProcess->getOutput());
    exit($identityProcess->getExitCode() ?: 1);
}
fwrite(STDOUT, 'Verified Course test database identities: '.$identityProcess->getOutput());

if ($arguments === []) {
    $arguments = array_merge(
        glob('tests/Feature/Course*.php') ?: [],
        glob('tests/Unit/Course*.php') ?: [],
        ['tests/Unit/DestructiveDatabaseGuardTest.php'],
    );
}

$testingEnvironmentFile = $root.'/.env.testing';
$createdTestingEnvironmentFile = false;
if (! is_file($testingEnvironmentFile)) {
    if (file_put_contents($testingEnvironmentFile, "# Temporary Course test environment; values come from phpunit.xml.\n") === false) {
        fwrite(STDERR, "Unable to create the temporary Course test environment file.\n");
        exit(1);
    }
    $createdTestingEnvironmentFile = true;
}

$testProcess = new Process(
    [PHP_BINARY, 'vendor/bin/pest', '--configuration=phpunit.xml', ...$arguments],
    $root,
    env: $testEnvironment,
);
$testProcess->setTimeout(null);
try {
    $testProcess->run(static function (string $type, string $buffer): void {
        fwrite($type === Process::ERR ? STDERR : STDOUT, $buffer);
    });
} finally {
    if ($createdTestingEnvironmentFile && is_file($testingEnvironmentFile)) {
        unlink($testingEnvironmentFile);
    }
}

exit($testProcess->getExitCode() ?? 1);
