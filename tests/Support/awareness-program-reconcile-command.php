<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\CourseTestDatabaseIdentity;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$environmentFile = tempnam(sys_get_temp_dir(), 'program-command-env-');
if ($environmentFile === false) {
    throw new RuntimeException('Unable to create command environment file.');
}
$app->useEnvironmentPath(dirname($environmentFile));
$app->loadEnvironmentFrom(basename($environmentFile));
try {
    $app->make(Kernel::class)->bootstrap();
} finally {
    unlink($environmentFile);
}
CourseTestDatabaseIdentity::assert(requireApplicationRole: true);
$readyPath = $argv[1] ?? null;
$releasePath = $argv[2] ?? null;
if ($readyPath !== null) {
    file_put_contents($readyPath, 'ready');
}
if ($releasePath !== null) {
    $deadline = microtime(true) + 10;
    while (! is_file($releasePath) && microtime(true) < $deadline) {
        usleep(10_000);
    }
    if (! is_file($releasePath)) {
        throw new RuntimeException('Scheduler worker release timed out.');
    }
}
$status = Artisan::call('awareness-programs:reconcile');
echo Artisan::output();
exit($status);
