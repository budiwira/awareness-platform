<?php

use Illuminate\Contracts\Console\Kernel;
use Tests\Support\CourseTestDatabaseIdentity;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$environmentFile = tempnam(sys_get_temp_dir(), 'course-db-identity-');
if ($environmentFile === false) {
    throw new RuntimeException('Unable to create an isolated environment file for the Course database identity check.');
}
$app->useEnvironmentPath(dirname($environmentFile));
$app->loadEnvironmentFrom(basename($environmentFile));
try {
    $app->make(Kernel::class)->bootstrap();
    $identity = CourseTestDatabaseIdentity::assert();
    echo json_encode($identity, JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    unlink($environmentFile);
}
