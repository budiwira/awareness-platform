<?php

use App\Models\TtxSession;
use App\Models\User;
use App\Services\TtxSessionService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$operation, $tenantId, $actorId, $sessionId, $readyPath, $applicationName] = array_slice($argv, 1);
$targetUserId = isset($argv[7]) ? (int) $argv[7] : null;

try {
    DB::statement("SELECT set_config('application_name', ?, false), set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'tenant_admin', false)", [
        $applicationName,
        $tenantId,
        $actorId,
    ]);
    $actor = User::query()->findOrFail((int) $actorId);
    $session = TtxSession::query()->findOrFail((int) $sessionId);
    Auth::login($actor);
    request()->setUserResolver(fn (): User => $actor);
    file_put_contents($readyPath, 'ready');

    $service = app(TtxSessionService::class);
    match ($operation) {
        'pause' => $service->pause($actor, $session, 'Concurrency proof'),
        'advance' => $service->advanceInject($session, $actor, true),
        'cancel' => $service->cancel($actor, $session, 'Concurrency cancellation'),
        'complete' => $service->complete($actor, $session),
        'add-cofacilitator' => $service->addCoFacilitator($actor, $session, $targetUserId ?? throw new InvalidArgumentException('Missing target user.')),
        'remove-cofacilitator' => $service->removeCoFacilitator($actor, $session, $targetUserId ?? throw new InvalidArgumentException('Missing target user.')),
        'start' => $service->start($actor, $session),
        default => throw new InvalidArgumentException("Unknown operation [{$operation}]."),
    };

    echo json_encode(['operation' => $operation, 'status' => 'ok'], JSON_THROW_ON_ERROR);
} catch (ValidationException $exception) {
    echo json_encode([
        'operation' => $operation,
        'status' => 'validation',
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR);
} catch (HttpException $exception) {
    echo json_encode([
        'operation' => $operation,
        'status' => $exception->getStatusCode() === 409 ? 'conflict' : 'forbidden',
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR);
} catch (ModelNotFoundException $exception) {
    echo json_encode([
        'operation' => $operation,
        'status' => 'not_found',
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
