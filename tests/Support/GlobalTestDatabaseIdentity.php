<?php

namespace Tests\Support;

use App\Support\Database\DatabaseSafetyException;
use App\Support\Database\DestructiveDatabaseGuard;
use PDO;

final class GlobalTestDatabaseIdentity
{
    public const DATABASE = 'awareness_testing';

    /**
     * @return array{
     *   runtime: array{connection: string, database: string, user: string},
     *   owner: array{connection: string, database: string, user: string},
     *   application: array{database: string, user: string},
     *   authoring: array{database: string, user: string},
     *   grader: array{database: string, user: string}
     * }
     */
    public static function assert(): array
    {
        $runtime = config('database.connections.pgsql');
        $owner = config('database.connections.pgsql_owner');

        if (app()->environment() !== 'testing'
            || getenv('DB_CONNECTION') !== 'pgsql'
            || getenv('GLOBAL_TEST_DATABASE') !== self::DATABASE
            || getenv('DB_URL') !== ''
            || ! is_array($runtime)
            || ! is_array($owner)
            || ($runtime['database'] ?? null) !== self::DATABASE
            || ($owner['database'] ?? null) !== self::DATABASE
            || ($runtime['url'] ?? null) !== '') {
            throw new DatabaseSafetyException('Global tests require explicit testing connections to awareness_testing with DB_URL disabled.');
        }

        $guard = app(DestructiveDatabaseGuard::class);
        $identities = $guard->identities();
        $guard->assertApproved(self::DATABASE, [
            'environment' => $identities['environment'],
            'runtime' => ['database' => $identities['runtime']['database']],
            'owner' => ['database' => $identities['owner']['database']],
        ]);

        if ($identities['runtime']['user'] !== ($runtime['username'] ?? null)
            || $identities['owner']['user'] !== ($owner['username'] ?? null)) {
            throw new DatabaseSafetyException('Global tests require the configured setup and owner roles on awareness_testing.');
        }

        return [
            'runtime' => $identities['runtime'],
            'owner' => $identities['owner'],
            'application' => self::roleIdentity('DB_APP_USERNAME', 'DB_APP_PASSWORD', 'awareness_app'),
            'authoring' => self::roleIdentity('DB_CTF_AUTHORING_USERNAME', 'DB_CTF_AUTHORING_PASSWORD', 'awareness_ctf_authoring'),
            'grader' => self::roleIdentity('DB_CTF_GRADER_USERNAME', 'DB_CTF_GRADER_PASSWORD', 'awareness_ctf_grader'),
        ];
    }

    /** @return array{database: string, user: string} */
    private static function roleIdentity(string $usernameVariable, string $passwordVariable, string $expectedUser): array
    {
        $connection = config('database.connections.pgsql');
        $username = getenv($usernameVariable);
        $password = getenv($passwordVariable);

        if (! is_array($connection) || ! is_string($username) || $username !== $expectedUser || ! is_string($password) || $password === '') {
            throw new DatabaseSafetyException("Global tests require configured credentials for role [{$expectedUser}].");
        }

        try {
            $pdo = new PDO(
                sprintf(
                    'pgsql:host=%s;port=%s;dbname=%s',
                    $connection['host'] ?? '',
                    $connection['port'] ?? '',
                    self::DATABASE,
                ),
                $username,
                $password,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
            );
            $identity = $pdo->query('select current_database() as database, current_user as username')->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable $exception) {
            throw new DatabaseSafetyException(
                "Unable to prove isolated database identity for role [{$expectedUser}]: {$exception->getMessage()}",
                previous: $exception,
            );
        }

        $database = trim((string) ($identity['database'] ?? ''));
        $user = trim((string) ($identity['username'] ?? ''));

        if ($database !== self::DATABASE || $user !== $expectedUser) {
            throw new DatabaseSafetyException("Role [{$expectedUser}] is not connected to the approved global test database.");
        }

        return compact('database', 'user');
    }
}
