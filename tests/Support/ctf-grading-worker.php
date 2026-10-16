<?php

use App\Models\CtfChallenge;
use App\Models\User;
use App\Services\CtfGradingService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$payload = json_decode((string) stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$runtime = DB::connection();
$runtime->statement("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'user', false)", [
    $payload['tenant_id'],
    (string) $payload['user_id'],
]);
DB::connection('pgsql_ctf_grader')->statement("SELECT set_config('application_name', ?, false)", [$payload['application_name']]);

$user = User::query()->findOrFail($payload['user_id']);
$challenge = CtfChallenge::query()->findOrFail($payload['challenge_id']);
$outcome = $app->make(CtfGradingService::class)->grade($user, $challenge, $payload['candidate']);

fwrite(STDOUT, json_encode([
    'status' => $outcome->status,
    'attempt_id' => $outcome->attemptId,
    'result_id' => $outcome->resultId,
], JSON_THROW_ON_ERROR));
