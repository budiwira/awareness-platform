<?php

use App\Models\User;
use App\Services\OrganizationalUnitService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$tenantId, $actorId, $userId, $unitId, $readyPath, $startPath, $applicationName] = array_slice($argv, 1);

try {
    DB::statement("SELECT set_config('application_name', ?, false), set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'tenant_admin', false)", [
        $applicationName, $tenantId, $actorId,
    ]);
    $actor = User::query()->findOrFail((int) $actorId);
    file_put_contents($readyPath, 'ready');
    $deadline = microtime(true) + 10;
    while (! is_file($startPath)) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Membership race start barrier timed out.');
        }
        usleep(20000);
    }
    $membership = app(OrganizationalUnitService::class)->assign($actor, (int) $userId, (int) $unitId);
    echo json_encode(['status' => 'ok', 'membership_id' => $membership->id, 'unit_id' => $membership->organizational_unit_id], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    fwrite(STDERR, json_encode(['status' => 'error', 'type' => $exception::class, 'message' => $exception->getMessage()], JSON_THROW_ON_ERROR));
    exit(1);
}
