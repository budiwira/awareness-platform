<?php

namespace App\Support\Database;

final class FlagshipDemoSafety
{
    public const DATABASE = 'awareness_flagship_demo';

    public const ENVIRONMENT = 'flagship-demo';

    public static function prepareProcessEnvironment(): void
    {
        foreach ([
            'APP_ENV' => self::ENVIRONMENT,
            'DB_CONNECTION' => 'pgsql',
            'DB_DATABASE' => self::DATABASE,
            'DB_OWNER_DATABASE' => self::DATABASE,
            'DB_URL' => '',
        ] as $name => $value) {
            putenv("{$name}={$value}");
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
        }
    }

    public static function assertBootstrapInputs(string|false|null $environment, string|false|null $marker): void
    {
        if ($environment === 'production') {
            throw new DatabaseSafetyException('Flagship demo refuses APP_ENV=production.');
        }

        if ($marker !== '1') {
            throw new DatabaseSafetyException('Flagship demo requires FLAGSHIP_DEMO=1.');
        }
    }

    /** @return array{environment: string, expected: string, runtime: string, owner: string} */
    public static function assertReady(DestructiveDatabaseGuard $guard): array
    {
        if (! app()->environment(self::ENVIRONMENT)) {
            throw new DatabaseSafetyException('Flagship demo requires APP_ENV=flagship-demo.');
        }

        if (config('database_safety.flagship_demo_marker') !== '1') {
            throw new DatabaseSafetyException('Flagship demo requires FLAGSHIP_DEMO=1.');
        }

        if (! in_array(config('database.connections.pgsql.url'), [null, ''], true)) {
            throw new DatabaseSafetyException('Flagship demo requires DB_URL to be explicitly disabled.');
        }

        return $guard->assertApproved(self::DATABASE);
    }
}
