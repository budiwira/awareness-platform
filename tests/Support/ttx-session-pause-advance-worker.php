<?php

use App\Models\TtxSession;
use App\Models\User;
use App\Services\TtxSessionService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$operation, $tenantId, $actorId, $sessionId, $readyPath, $applicationName] = array_slice($argv, 1);

try {
    DB::statement("SELECT set_config('application_name', ?, false), set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'tenant_admin', false)", [
        $applicationName,
        $tenantId,
        $actorId,
    ]);
    $actor = User::query()->findOrFail((int) $actorId);
    $session = TtxSession::query()->findOrFail((int) $sessionId);
    Auth::login($actor);
    file_put_contents($readyPath, 'ready');

    $service = app(TtxSessionService::class);
    match ($operation) {
        'pause' => $service->pause($actor, $session, 'Concurrency proof'),
        'advance' => $service->advanceInject($session, $actor, true),
        'cancel' => $service->cancel($actor, $session, 'Concurrency cancellation'),
        'complete' => $service->complete($actor, $session),
        default => throw new InvalidArgumentException("Unknown operation [{$operation}]."),
    };

    echo json_encode(['operation' => $operation, 'status' => 'ok'], JSON_THROW_ON_ERROR);
} catch (ValidationException $exception) {
    echo json_encode([
        'operation' => $operation,
        'status' => 'validation',
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    fwrite(STDERR, json_encode([
        'operation' => $operation,
        'status' => 'error',
        'type' => $exception::class,
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR));
    exit(1);
}
