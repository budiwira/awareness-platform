<?php

use Symfony\Component\Process\Process;

function databaseConfigurationFor(string $runtimeDatabase, ?string $ownerDatabase): array
{
    $root = dirname(__DIR__, 2);
    $script = <<<'PHP'
require 'vendor/autoload.php';
require 'bootstrap/app.php';
echo json_encode(require 'config/database.php', JSON_THROW_ON_ERROR);
PHP;
    $process = new Process(
        [PHP_BINARY, '-r', $script],
        $root,
        [
            'DB_DATABASE' => $runtimeDatabase,
            'DB_OWNER_DATABASE' => $ownerDatabase ?? false,
        ],
    );
    $process->mustRun();

    return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
}

it('resolves runtime and owner connections independently', function () {
    $testing = databaseConfigurationFor('awareness_testing', 'awareness_testing');
    $split = databaseConfigurationFor('awareness_dev', 'awareness_testing');

    expect($testing['connections']['pgsql']['database'])->toBe('awareness_testing')
        ->and($testing['connections']['pgsql_owner']['database'])->toBe('awareness_testing')
        ->and($split['connections']['pgsql']['database'])->toBe('awareness_dev')
        ->and($split['connections']['pgsql_owner']['database'])->toBe('awareness_testing');
});

it('keeps the runtime database as a backwards-compatible owner fallback', function () {
    $configuration = databaseConfigurationFor('tenant_database', null);

    expect($configuration['connections']['pgsql_owner']['database'])->toBe('tenant_database');
});
