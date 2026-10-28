<?php

use Illuminate\Contracts\Console\Kernel;
use Tests\Support\GlobalTestDatabaseIdentity;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$environmentFile = tempnam(sys_get_temp_dir(), 'global-db-identity-');
if ($environmentFile === false) {
    throw new RuntimeException('Unable to create an isolated environment file for the global database identity check.');
}

$app->useEnvironmentPath(dirname($environmentFile));
$app->loadEnvironmentFrom(basename($environmentFile));

try {
    $app->make(Kernel::class)->bootstrap();
    echo json_encode(GlobalTestDatabaseIdentity::assert(), JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    unlink($environmentFile);
}
