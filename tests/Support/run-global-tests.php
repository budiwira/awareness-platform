<?php

use Symfony\Component\Process\Process;
use Tests\Support\GlobalTestDatabaseIdentity;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$arguments = array_slice($argv, 1);

if (in_array('--help', $arguments, true) || in_array('-h', $arguments, true)) {
    echo "Canonical whole-application isolated test runner\n";
    echo "Usage: composer test -- [test paths and PHPUnit/Pest options]\n";
    echo "With no paths, runs the complete Unit and Feature suites on awareness_testing.\n";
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

$requiredCredentials = [
    'DB_USERNAME',
    'DB_PASSWORD',
    'DB_APP_USERNAME',
    'DB_APP_PASSWORD',
    'DB_OWNER_USERNAME',
    'DB_OWNER_PASSWORD',
    'DB_CTF_AUTHORING_USERNAME',
    'DB_CTF_AUTHORING_PASSWORD',
    'DB_CTF_GRADER_USERNAME',
    'DB_CTF_GRADER_PASSWORD',
];
foreach ($requiredCredentials as $name) {
    if (($testEnvironment[$name] ?? '') === '') {
        fwrite(STDERR, "The shared PHPUnit configuration is missing required isolated-test credential [{$name}].\n");
        exit(1);
    }
}

$testEnvironment = array_replace($testEnvironment, [
    'APP_ENV' => 'testing',
    'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
    'DB_CONNECTION' => 'pgsql',
    'DB_DATABASE' => GlobalTestDatabaseIdentity::DATABASE,
    'DB_OWNER_DATABASE' => GlobalTestDatabaseIdentity::DATABASE,
    'DB_ADMIN_USERNAME' => $testEnvironment['DB_OWNER_USERNAME'],
    'DB_ADMIN_PASSWORD' => $testEnvironment['DB_OWNER_PASSWORD'],
    'DB_URL' => '',
    'COURSE_TEST_DATABASE' => GlobalTestDatabaseIdentity::DATABASE,
    'GLOBAL_TEST_DATABASE' => GlobalTestDatabaseIdentity::DATABASE,
]);

$identityProcess = new Process(
    [PHP_BINARY, 'tests/Support/assert-global-test-database.php'],
    $root,
    timeout: 30,
    env: $testEnvironment,
);
$identityProcess->run();
if (! $identityProcess->isSuccessful()) {
    fwrite(STDERR, "Global database preflight failed before test setup:\n");
    fwrite(STDERR, $identityProcess->getErrorOutput().$identityProcess->getOutput());
    exit($identityProcess->getExitCode() ?: 1);
}
fwrite(STDOUT, 'Verified global test database identities: '.$identityProcess->getOutput());

$testingEnvironmentFile = $root.'/.env.testing';
$globalEnvironmentMarker = "# Temporary global test environment; values come from phpunit.xml.\n";
$knownTemporaryMarkers = [
    $globalEnvironmentMarker,
    "# Temporary Course test environment; values come from phpunit.xml.\n",
];
$managedTestingEnvironmentFile = false;
if (is_file($testingEnvironmentFile)) {
    $contents = file_get_contents($testingEnvironmentFile);
    if (! is_string($contents) || ! in_array($contents, $knownTemporaryMarkers, true)) {
        fwrite(STDERR, "Refusing to use an unmanaged .env.testing file. The canonical global runner must be self-contained.\n");
        exit(1);
    }
    $managedTestingEnvironmentFile = true;
} else {
    if (file_put_contents($testingEnvironmentFile, $globalEnvironmentMarker) === false) {
        fwrite(STDERR, "Unable to create the temporary global test environment file.\n");
        exit(1);
    }
    $managedTestingEnvironmentFile = true;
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
    if ($managedTestingEnvironmentFile && is_file($testingEnvironmentFile)) {
        unlink($testingEnvironmentFile);
    }
}

exit($testProcess->getExitCode() ?? 1);
