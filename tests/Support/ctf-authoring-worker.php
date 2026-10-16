<?php

use App\Models\User;
use App\Services\CtfAuthoringService;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$payload = json_decode((string) ($argv[1] ?? ''), true, 512, JSON_THROW_ON_ERROR);
$admin = User::on('pgsql_owner')->findOrFail($payload['actor_id']);
$service = app(CtfAuthoringService::class);

try {
    $version = $payload['operation'] === 'publish'
        ? $service->publish($admin, $payload['challenge_id'], $payload['version_id'])
        : $service->createDraft($admin, $payload['challenge_id']);
    fwrite(STDOUT, json_encode(['status' => 'ok', 'version_id' => $version->id], JSON_THROW_ON_ERROR));
} catch (Throwable $exception) {
    fwrite(STDOUT, json_encode(['status' => 'controlled', 'exception' => $exception::class], JSON_THROW_ON_ERROR));
}
