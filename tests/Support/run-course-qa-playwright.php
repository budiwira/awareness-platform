<?php

use Symfony\Component\Process\Process;
use Tests\Support\CourseTestDatabaseIdentity;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$arguments = array_slice($argv, 1);

$configuration = simplexml_load_file($root.'/phpunit.xml', SimpleXMLElement::class, LIBXML_NONET);
if ($configuration === false) {
    fwrite(STDERR, "Unable to read the Course test credentials from PHPUnit configuration.\n");
    exit(1);
}

$testEnvironment = [];
foreach ($configuration->php->env as $entry) {
    $name = (string) $entry['name'];
    if ($name !== '') {
        $testEnvironment[$name] = (string) $entry['value'];
    }
}

$applicationUsername = $testEnvironment['DB_APP_USERNAME'] ?? '';
$applicationPassword = $testEnvironment['DB_APP_PASSWORD'] ?? '';
$ownerUsername = $testEnvironment['DB_OWNER_USERNAME'] ?? '';
$ownerPassword = $testEnvironment['DB_OWNER_PASSWORD'] ?? '';
if ($applicationUsername !== 'awareness_app' || $applicationPassword === '' || $ownerUsername === '' || $ownerPassword === '') {
    fwrite(STDERR, "Course QA browser tests require the configured Course application and owner credentials.\n");
    exit(1);
}

$testEnvironment = array_replace($testEnvironment, [
    'APP_ENV' => 'testing',
    'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
    'DB_CONNECTION' => 'pgsql',
    'DB_DATABASE' => CourseTestDatabaseIdentity::DATABASE,
    'DB_OWNER_DATABASE' => CourseTestDatabaseIdentity::DATABASE,
    'DB_URL' => '',
    'DB_USERNAME' => $applicationUsername,
    'DB_PASSWORD' => $applicationPassword,
    'DB_OWNER_USERNAME' => $ownerUsername,
    'DB_OWNER_PASSWORD' => $ownerPassword,
    'COURSE_TEST_DATABASE' => CourseTestDatabaseIdentity::DATABASE,
    'COURSE_QA' => '1',
    'SESSION_DRIVER' => 'file',
]);
if (getenv('COURSE_FIX_C_SCREENSHOTS_ONLY') === '1') {
    $testEnvironment['COURSE_FIX_C_SCREENSHOTS_ONLY'] = '1';
}

$identityProcess = new Process([PHP_BINARY, 'tests/Support/assert-course-test-database.php'], $root, timeout: 30, env: $testEnvironment);
$identityProcess->run();
if (! $identityProcess->isSuccessful()) {
    fwrite(STDERR, "Course QA browser database preflight failed before fixture setup:\n");
    fwrite(STDERR, $identityProcess->getErrorOutput().$identityProcess->getOutput());
    exit($identityProcess->getExitCode() ?: 1);
}
fwrite(STDOUT, 'Verified Course QA database identities: '.$identityProcess->getOutput());

$playwright = new Process(
    ['node', 'node_modules/playwright/cli.js', 'test', '--config=playwright.course-qa.config.ts', ...$arguments],
    $root,
    timeout: null,
    env: $testEnvironment,
);
$playwright->run(static function (string $type, string $buffer): void {
    fwrite($type === Process::ERR ? STDERR : STDOUT, $buffer);
});

exit($playwright->getExitCode() ?? 1);
