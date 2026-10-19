<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$db = DB::connection();
$result = $db->transaction(function () use ($db, $input): object {
    if (isset($input['application_name'])) {
        $db->statement("SELECT set_config('application_name', ?, true)", [$input['application_name']]);
    }
    $db->select(
        "SELECT set_config('app.tenant_id', ?, true), set_config('app.user_id', ?, true), set_config('app.role', 'user', true)",
        [(string) $input['tenant_id'], (string) $input['user_id']],
    );

    $result = $db->selectOne(
        'SELECT public.reveal_ctf_hint(?, ?, ?) AS payload',
        [(int) $input['challenge_id'], (int) $input['version_id'], (int) $input['hint_id']],
    );

    if (isset($input['barrier_lock_key'])) {
        $db->select('SELECT pg_advisory_xact_lock(?)', [(int) $input['barrier_lock_key']]);
    }

    return $result;
});

echo $result->payload;
