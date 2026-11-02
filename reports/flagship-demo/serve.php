<?php

use App\Support\Database\DatabaseSafetyException;
use App\Support\Database\DestructiveDatabaseGuard;
use App\Support\Database\FlagshipDemoSafety;
use Dotenv\Dotenv;
use Illuminate\Contracts\Console\Kernel;
use Symfony\Component\Process\Process;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
Dotenv::createImmutable($root)->safeLoad();

try {
    FlagshipDemoSafety::assertBootstrapInputs($_ENV['APP_ENV'] ?? getenv('APP_ENV'), $_ENV['FLAGSHIP_DEMO'] ?? getenv('FLAGSHIP_DEMO'));
    FlagshipDemoSafety::prepareProcessEnvironment();
    $app = require $root.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    FlagshipDemoSafety::assertReady($app->make(DestructiveDatabaseGuard::class));
} catch (DatabaseSafetyException|Throwable $exception) {
    fwrite(STDERR, 'SAFETY REFUSAL: '.$exception->getMessage().PHP_EOL);
    exit(1);
}

fwrite(STDOUT, 'Serving isolated flagship demo at http://127.0.0.1:8012'.PHP_EOL);
$process = new Process([PHP_BINARY, 'artisan', 'serve', '--host=127.0.0.1', '--port=8012'], $root);
$process->setTimeout(null);
$exit = $process->run(static function (string $type, string $buffer): void {
    fwrite($type === Process::ERR ? STDERR : STDOUT, $buffer);
});
exit($exit);
