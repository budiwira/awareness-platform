<?php

use App\Models\TtxScenarioTemplate;
use App\Models\User;
use App\Services\TtxScenarioCatalogService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$operation, $actorId, $templateId, $revisionId, $readyPath, $applicationName] = array_slice($argv, 1);

try {
    DB::statement("SELECT set_config('application_name', ?, false)", [$applicationName]);
    $actor = User::query()->findOrFail((int) $actorId);
    $template = TtxScenarioTemplate::query()->findOrFail((int) $templateId);
    file_put_contents($readyPath, 'ready');

    $service = app(TtxScenarioCatalogService::class);
    $revision = match ($operation) {
        'create-draft' => $service->createDraft($actor, $template),
        'publish' => $service->publish($actor, $template, (int) $revisionId),
        default => throw new InvalidArgumentException("Unknown operation [{$operation}]."),
    };

    echo json_encode([
        'status' => 'ok',
        'revision_id' => $revision->id,
        'revision_number' => $revision->revision_number,
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    fwrite(STDERR, json_encode([
        'status' => 'error',
        'type' => $exception::class,
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR));
    exit(1);
}
