<?php

namespace App\Support\Database;

use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;

class DestructiveDatabaseGuard
{
    public function __construct(
        private readonly Application $app,
        private readonly DatabaseManager $database,
    ) {}

    /** @return array{environment: string, runtime: array{connection: string, database: string, user: string}, owner: array{connection: string, database: string, user: string}} */
    public function identities(): array
    {
        return [
            'environment' => $this->app->environment(),
            'runtime' => $this->connectionIdentity((string) config('database_safety.connections.runtime')),
            'owner' => $this->connectionIdentity((string) config('database_safety.connections.owner')),
        ];
    }

    /** @return array{connection: string, database: string, user: string} */
    public function connectionIdentity(string $connection): array
    {
        if ($connection === '') {
            throw new DatabaseSafetyException('Database safety connection name is empty.');
        }

        try {
            $identity = $this->database->connection($connection)->selectOne(
                'select current_database() as database, current_user as username',
            );
        } catch (\Throwable $exception) {
            throw new DatabaseSafetyException(
                "Unable to prove database identity for connection [{$connection}]: {$exception->getMessage()}",
                previous: $exception,
            );
        }

        $database = trim((string) ($identity->database ?? ''));
        $user = trim((string) ($identity->username ?? ''));

        if ($database === '' || $user === '') {
            throw new DatabaseSafetyException("Database identity for connection [{$connection}] is incomplete.");
        }

        return compact('connection', 'database', 'user');
    }

    /**
     * @param  array{environment: string, runtime: array{database: string}, owner: array{database: string}}|null  $identities
     * @return array{environment: string, expected: string, runtime: string, owner: string}
     */
    public function assertApproved(?string $expected = null, ?array $identities = null): array
    {
        $identities ??= $this->identities();
        $environment = trim($identities['environment']);
        $runtime = trim($identities['runtime']['database']);
        $owner = trim($identities['owner']['database']);
        $approvedTargets = config('database_safety.approved_targets', []);
        $environmentTargets = is_array($approvedTargets) ? ($approvedTargets[$environment] ?? null) : null;
        $environmentTargets = is_string($environmentTargets)
            ? [$environmentTargets]
            : (is_array($environmentTargets) ? $environmentTargets : []);
        $environmentTargets = array_values(array_filter(
            $environmentTargets,
            fn (mixed $target): bool => is_string($target) && trim($target) !== '',
        ));
        $expected = trim((string) ($expected ?? (count($environmentTargets) === 1 ? $environmentTargets[0] : $runtime)));

        $failure = match (true) {
            $environment === '' => 'Laravel environment is empty.',
            $environmentTargets === [] => "Environment [{$environment}] is not approved for destructive database operations.",
            $expected === '' => 'Expected disposable database is empty.',
            ! in_array($expected, $environmentTargets, true) => "Expected database [{$expected}] is not approved for environment [{$environment}].",
            $runtime === '' => 'Resolved runtime database is empty.',
            $owner === '' => 'Resolved owner database is empty.',
            $runtime !== $expected => "Runtime database [{$runtime}] does not match expected [{$expected}].",
            $owner !== $expected => "Owner database [{$owner}] does not match expected [{$expected}].",
            default => null,
        };

        if ($failure !== null) {
            throw new DatabaseSafetyException($failure);
        }

        return compact('environment', 'expected', 'runtime', 'owner');
    }

    public function assertCommandIsSafe(CommandStarting $event): void
    {
        if (! in_array($event->command, config('database_safety.destructive_commands', []), true)) {
            return;
        }

        $selectedConnection = $event->input->getParameterOption('--database', null, true)
            ?: config('database.default');
        $projectConnections = array_values(config('database_safety.connections', []));

        if (! is_string($selectedConnection) || ! in_array($selectedConnection, $projectConnections, true)) {
            throw new DatabaseSafetyException(
                "Destructive command [{$event->command}] selected unapproved connection [".(string) $selectedConnection.']',
            );
        }

        $approved = $this->assertApproved();
        $event->output->writeln([
            '<info>DB SAFETY CHECK</info>',
            "Environment: {$approved['environment']}",
            "Runtime DB: {$approved['runtime']}",
            "Owner DB: {$approved['owner']}",
            'Proceeding with disposable database operation.',
        ]);
    }
}
