<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$db = DB::connection();
$result = $db->transaction(function () use ($db, $input): object {
    $db->select(
        "SELECT set_config('app.tenant_id', ?, true), set_config('app.user_id', ?, true), set_config('app.role', 'user', true)",
        [(string) $input['tenant_id'], (string) $input['user_id']],
    );

    return $db->selectOne(
        'SELECT public.reveal_ctf_hint(?, ?, ?) AS payload',
        [(int) $input['challenge_id'], (int) $input['version_id'], (int) $input['hint_id']],
    );
});

echo $result->payload;
