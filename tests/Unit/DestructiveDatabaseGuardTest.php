<?php

use App\Support\Database\DatabaseSafetyException;
use App\Support\Database\DestructiveDatabaseGuard;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(TestCase::class);

function databaseGuard(): DestructiveDatabaseGuard
{
    return app(DestructiveDatabaseGuard::class);
}

function databaseIdentities(string $environment, ?string $runtime, ?string $owner): array
{
    return [
        'environment' => $environment,
        'runtime' => ['database' => $runtime ?? ''],
        'owner' => ['database' => $owner ?? ''],
    ];
}

it('allows only the exact configured disposable targets', function (string $environment, string $database) {
    $approved = databaseGuard()->assertApproved($database, databaseIdentities($environment, $database, $database));

    expect($approved)->toMatchArray([
        'environment' => $environment,
        'expected' => $database,
        'runtime' => $database,
        'owner' => $database,
    ]);
})->with([
    'testing' => ['testing', 'awareness_testing'],
    'isolated Course testing database' => ['testing', 'awareness_course_testing'],
    'e2e' => ['e2e', 'awareness_e2e'],
]);

it('denies every unsafe or mismatched destructive target', function (string $environment, string $expected, ?string $runtime, ?string $owner) {
    expect(fn () => databaseGuard()->assertApproved($expected, databaseIdentities($environment, $runtime, $owner)))
        ->toThrow(DatabaseSafetyException::class);
})->with([
    'testing expected with dev owner' => ['testing', 'awareness_testing', 'awareness_testing', 'awareness_dev'],
    'development is never disposable' => ['local', 'awareness_dev', 'awareness_dev', 'awareness_dev'],
    'test runtime with dev owner' => ['testing', 'awareness_testing', 'awareness_testing', 'awareness_dev'],
    'dev runtime with test owner' => ['testing', 'awareness_testing', 'awareness_dev', 'awareness_testing'],
    'course test refuses shared test database' => ['testing', 'awareness_course_testing', 'awareness_testing', 'awareness_testing'],
    'course test refuses development database' => ['testing', 'awareness_course_testing', 'awareness_dev', 'awareness_course_testing'],
    'course test refuses framework default database' => ['testing', 'awareness_course_testing', 'laravel', 'laravel'],
    'unknown database' => ['testing', 'unknown_database', 'unknown_database', 'unknown_database'],
    'empty runtime database' => ['testing', 'awareness_testing', null, 'awareness_testing'],
    'empty owner database' => ['testing', 'awareness_testing', 'awareness_testing', null],
]);

it('rejects an unapproved connection before resolving any database identity', function () {
    $guard = new DestructiveDatabaseGuard(app(), app(DatabaseManager::class));
    $event = new CommandStarting(
        'migrate:fresh',
        new ArrayInput(['--database' => 'sqlite']),
        new BufferedOutput,
    );

    expect(fn () => $guard->assertCommandIsSafe($event))
        ->toThrow(DatabaseSafetyException::class, 'selected unapproved connection');
});

it('checks server-reported identities before allowing a direct destructive artisan command', function () {
    $application = $this->createMock(Application::class);
    $application->expects($this->once())->method('environment')->willReturn('testing');
    $manager = $this->createMock(DatabaseManager::class);

    $connections = [];
    foreach (['pgsql' => 'awareness_app', 'pgsql_owner' => 'awareness_owner'] as $name => $user) {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('selectOne')->willReturn((object) [
            'database' => 'awareness_course_testing',
            'username' => $user,
        ]);
        $connections[] = [$name, $connection];
    }
    $manager->expects($this->exactly(2))->method('connection')->willReturnMap($connections);

    $output = new BufferedOutput;
    $event = new CommandStarting(
        'migrate:fresh',
        new ArrayInput(['--database' => 'pgsql_owner']),
        $output,
    );

    (new DestructiveDatabaseGuard($application, $manager))->assertCommandIsSafe($event);

    expect($output->fetch())
        ->toContain('DB SAFETY CHECK')
        ->toContain('Runtime DB: awareness_course_testing')
        ->toContain('Owner DB: awareness_course_testing');
});

it('refuses a top-level destructive artisan command before Laravel command execution', function () {
    $process = new Process(
        [PHP_BINARY, 'artisan', 'migrate:fresh', '--database=pgsql_owner', '--force'],
        dirname(__DIR__, 2),
        [
            'APP_ENV' => 'testing',
            'DB_DATABASE' => 'awareness_testing',
            'DB_OWNER_DATABASE' => 'awareness_guard_subprocess_mismatch',
        ],
    );
    $process->setTimeout(15);
    $process->run();

    expect($process->getExitCode())->toBe(1)
        ->and($process->getOutput().$process->getErrorOutput())->toContain('DB SAFETY REFUSAL');
});
