<?php

use App\Support\AuthoritativeClock;
use Illuminate\Contracts\Console\Kernel;
use Tests\Support\CourseTestDatabaseIdentity;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';

$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! app()->environment(['testing', 'e2e']) || getenv('COURSE_QA') !== '1') {
    fwrite(STDERR, "Course E2E clock control is disabled outside an explicit Course QA environment.\n");
    exit(1);
}

CourseTestDatabaseIdentity::assert(requireApplicationRole: true);

$mode = $argv[1] ?? '';
$path = AuthoritativeClock::controlFilePath();

if ($mode === '--reset') {
    if (is_file($path) && ! unlink($path)) {
        throw new RuntimeException('Unable to reset the Course E2E clock control.');
    }

    fwrite(STDOUT, "Course E2E clock reset.\n");
    exit(0);
}

if (preg_match('/^--advance-seconds=(\d+)$/', $mode, $matches) !== 1) {
    throw new InvalidArgumentException('Use --reset or --advance-seconds=<1..86400>.');
}

$seconds = (int) $matches[1];
if ($seconds < 1 || $seconds > 86400) {
    throw new InvalidArgumentException('Course E2E clock advancement must be between 1 and 86400 seconds.');
}

$directory = dirname($path);
if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
    throw new RuntimeException('Unable to create the Course E2E clock control directory.');
}

$temporaryPath = $path.'.tmp-'.bin2hex(random_bytes(6));
$payload = json_encode(['offset_seconds' => $seconds], JSON_THROW_ON_ERROR).PHP_EOL;
if (file_put_contents($temporaryPath, $payload, LOCK_EX) === false || ! rename($temporaryPath, $path)) {
    @unlink($temporaryPath);
    throw new RuntimeException('Unable to write the Course E2E clock control atomically.');
}

fwrite(STDOUT, "Course E2E clock advanced by {$seconds} seconds.\n");
