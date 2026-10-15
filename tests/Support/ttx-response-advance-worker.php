<?php

use App\Models\TtxSession;
use App\Models\User;
use App\Services\TtxSessionService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$operation, $tenantId, $actorId, $sessionId, $targetId, $readyPath, $applicationName] = array_slice($argv, 1);
$role = in_array($operation, ['response', 'update'], true) ? 'user' : 'tenant_admin';

try {
    config()->set('database.connections.pgsql.username', env('DB_APP_USERNAME'));
    config()->set('database.connections.pgsql.password', env('DB_APP_PASSWORD'));
    DB::purge('pgsql');
    DB::setDefaultConnection('pgsql');
    DB::statement('SELECT set_config(\'application_name\', ?, false), set_config(\'app.tenant_id\', ?, false), set_config(\'app.user_id\', ?, false), set_config(\'app.role\', ?, false)', [
        $applicationName,
        $tenantId,
        $actorId,
        $role,
    ]);

    $actor = User::query()->findOrFail((int) $actorId);
    $session = TtxSession::query()->findOrFail((int) $sessionId);
    Auth::login($actor);
    request()->setUserResolver(fn (): User => $actor);
    file_put_contents($readyPath, 'ready');

    $service = app(TtxSessionService::class);
    $result = match ($operation) {
        'response' => $service->storeResponse($actor, $session, (int) $targetId, [
            'decision' => 'Isolasi akses yang terindikasi disalahgunakan.',
            'rationale' => 'Pembatasan segera menjaga dampak tetap terkendali.',
            'immediate_actions' => 'Cabut sesi aktif dan validasi log autentikasi.',
            'coordination_handoff' => 'Security menyerahkan verifikasi layanan kepada Operations.',
        ]),
        'update' => $service->updateResponse($actor, $session, (int) $targetId, 1, [
            'decision' => 'Isolasi akses dan rotasi kredensial terdampak.',
            'rationale' => 'Bukti tambahan mengharuskan containment diperluas.',
            'immediate_actions' => 'Cabut sesi aktif, rotasi kredensial, dan validasi log.',
            'coordination_handoff' => 'Security menyerahkan validasi pemulihan kepada Operations.',
        ]),
        'advance' => $service->advanceInject($session, $actor, true, (int) $targetId),
        default => throw new InvalidArgumentException("Unknown operation [{$operation}]."),
    };

    echo json_encode([
        'operation' => $operation,
        'status' => 'ok',
        'id' => $result->id,
    ], JSON_THROW_ON_ERROR);
} catch (ValidationException $exception) {
    echo json_encode(['operation' => $operation, 'status' => 'validation', 'message' => $exception->getMessage()], JSON_THROW_ON_ERROR);
} catch (HttpException $exception) {
    echo json_encode([
        'operation' => $operation,
        'status' => $exception->getStatusCode() === 409 ? 'conflict' : 'forbidden',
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
