<?php

use App\Support\Database\DatabaseSafetyException;
use App\Support\Database\FlagshipDemoSafety;
use Dotenv\Dotenv;
use Symfony\Component\Process\Process;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
Dotenv::createImmutable($root)->safeLoad();

try {
    FlagshipDemoSafety::assertBootstrapInputs($_ENV['APP_ENV'] ?? getenv('APP_ENV'), $_ENV['FLAGSHIP_DEMO'] ?? getenv('FLAGSHIP_DEMO'));
    ensureFlagshipDatabaseExists();
    FlagshipDemoSafety::prepareProcessEnvironment();
} catch (DatabaseSafetyException|Throwable $exception) {
    fwrite(STDERR, 'SAFETY REFUSAL: '.$exception->getMessage().PHP_EOL);
    exit(1);
}

$process = new Process([PHP_BINARY, 'artisan', 'flagship-demo:setup'], $root);
$process->setTimeout(null);
$exit = $process->run(static function (string $type, string $buffer): void {
    fwrite($type === Process::ERR ? STDERR : STDOUT, $buffer);
});
exit($exit);

function ensureFlagshipDatabaseExists(): void
{
    $readEnvironment = static function (string $name, string $default = ''): string {
        foreach ([$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)] as $value) {
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return $default;
    };

    $host = $readEnvironment('DB_HOST', '127.0.0.1');
    $port = $readEnvironment('DB_PORT', '5432');
    $admin = $readEnvironment('DB_ADMIN_USERNAME');
    $password = $readEnvironment('DB_ADMIN_PASSWORD');
    $owner = $readEnvironment('DB_OWNER_USERNAME');
    if ($admin === '' || $password === '' || preg_match('/^[a-z_][a-z0-9_]*$/', $owner) !== 1) {
        throw new DatabaseSafetyException('Valid database admin and owner credentials are required.');
    }

    $pdo = new PDO("pgsql:host={$host};port={$port};dbname=postgres", $admin, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $statement = $pdo->prepare('SELECT 1 FROM pg_database WHERE datname = ?');
    $statement->execute([FlagshipDemoSafety::DATABASE]);
    if ($statement->fetchColumn() !== false) {
        return;
    }

    $database = FlagshipDemoSafety::DATABASE;
    $pdo->exec(sprintf('CREATE DATABASE "%s" OWNER "%s"', $database, $owner));
}
