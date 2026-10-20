<?php

use App\Models\CtfEvent;
use App\Models\CtfEventParticipant;
use App\Models\CtfEventTeam;
use App\Models\User;
use App\Services\CtfEventService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$operation, $tenantId, $actorId, $eventId, $readyPath, $applicationName] = array_slice($argv, 1);
$firstId = isset($argv[7]) ? (int) $argv[7] : null;
$secondId = isset($argv[8]) ? (int) $argv[8] : null;

try {
    DB::statement("SELECT set_config('application_name', ?, false), set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'tenant_admin', false)", [
        $applicationName,
        $tenantId,
        $actorId,
    ]);
    $actor = User::query()->findOrFail((int) $actorId);
    $event = CtfEvent::query()->findOrFail((int) $eventId);
    file_put_contents($readyPath, 'ready');
    $service = app(CtfEventService::class);

    match ($operation) {
        'schedule' => $service->schedule($actor, $event),
        'activate' => $service->reconcileTimeState($actor, $event, $event->starts_at),
        'add-participant' => $service->addParticipant(
            $actor,
            $event,
            User::query()->findOrFail($firstId ?? throw new InvalidArgumentException('Missing learner.')),
            CtfEventTeam::query()->findOrFail($secondId ?? throw new InvalidArgumentException('Missing Team.')),
        ),
        'move-member' => $service->moveParticipantToTeam(
            $actor,
            $event,
            CtfEventParticipant::query()->findOrFail($firstId ?? throw new InvalidArgumentException('Missing Participant.')),
            CtfEventTeam::query()->findOrFail($secondId ?? throw new InvalidArgumentException('Missing Team.')),
        ),
        'remove-participant' => $service->removeParticipant(
            $actor,
            $event,
            CtfEventParticipant::query()->findOrFail($firstId ?? throw new InvalidArgumentException('Missing Participant.')),
        ),
        default => throw new InvalidArgumentException("Unknown operation [{$operation}]."),
    };

    echo json_encode(['operation' => $operation, 'status' => 'ok'], JSON_THROW_ON_ERROR);
} catch (ValidationException $exception) {
    echo json_encode(['operation' => $operation, 'status' => 'validation', 'message' => $exception->getMessage()], JSON_THROW_ON_ERROR);
} catch (HttpException $exception) {
    echo json_encode([
        'operation' => $operation,
        'status' => $exception->getStatusCode() === 409 ? 'conflict' : 'forbidden',
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR);
} catch (ModelNotFoundException $exception) {
    echo json_encode(['operation' => $operation, 'status' => 'not_found', 'message' => $exception->getMessage()], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    fwrite(STDERR, json_encode([
        'operation' => $operation,
        'status' => 'error',
        'type' => $exception::class,
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR));
    exit(1);
}
