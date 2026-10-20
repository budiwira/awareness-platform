<?php

use App\Models\CtfEvent;
use App\Models\CtfEventChallenge;
use App\Models\User;
use App\Services\CtfEventGradingService;
use App\Services\CtfEventService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$payload = json_decode((string) stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$operation = (string) $payload['operation'];
$applicationName = (string) $payload['application_name'];

try {
    $actor = User::on('pgsql_owner')->withTrashed()->findOrFail((int) $payload['actor_id']);
    if ($operation === 'grade') {
        DB::connection('pgsql_ctf_grader')->statement("SELECT set_config('application_name', ?, false)", [$applicationName]);
        $challenge = CtfEventChallenge::on('pgsql_owner')->findOrFail((int) $payload['event_challenge_id']);
        $outcome = app(CtfEventGradingService::class)->grade($actor, $challenge, (string) $payload['candidate']);
        echo json_encode([
            'operation' => $operation,
            'status' => $outcome->status,
            'attempt_id' => $outcome->attemptId,
            'solve_id' => $outcome->solveId,
        ], JSON_THROW_ON_ERROR);
        exit(0);
    }

    DB::statement("SELECT set_config('application_name', ?, false)", [$applicationName]);
    $event = CtfEvent::on('pgsql_owner')->findOrFail((int) $payload['event_id']);
    $service = app(CtfEventService::class);
    $result = match ($operation) {
        'cancel' => $service->cancel($actor, $event, 'Concurrent cancellation'),
        'complete' => $service->reconcileTimeState($actor, $event, $event->ends_at),
        default => throw new InvalidArgumentException("Unknown operation [{$operation}]."),
    };
    echo json_encode(['operation' => $operation, 'status' => $result->status->value], JSON_THROW_ON_ERROR);
} catch (HttpException $exception) {
    echo json_encode([
        'operation' => $operation,
        'status' => $exception->getStatusCode() === 409 ? 'conflict' : 'forbidden',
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
