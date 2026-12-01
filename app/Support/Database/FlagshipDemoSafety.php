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

    /**
     * @return array{
     *     password: string,
     *     ctf_flags: array{idor: string, spraying: string, bec: string}
     * }
     */
    public static function runtimeSecrets(): array
    {
        $password = config('flagship_demo.password');
        $flags = config('flagship_demo.ctf_flags');

        if (! is_string($password) || strlen($password) < 24) {
            throw new DatabaseSafetyException('Flagship demo requires a runtime password of at least 24 characters.');
        }

        if (! is_array($flags)
            || array_keys($flags) !== ['idor', 'spraying', 'bec']
            || collect($flags)->contains(fn (mixed $flag): bool => ! is_string($flag)
                || preg_match('/\ASECURAWARE\{[A-Za-z0-9._-]{3,100}\}\z/', $flag) !== 1)
            || count(array_unique($flags)) !== 3) {
            throw new DatabaseSafetyException('Flagship demo requires three unique, valid CTF flags from runtime configuration.');
        }

        return [
            'password' => $password,
            'ctf_flags' => [
                'idor' => $flags['idor'],
                'spraying' => $flags['spraying'],
                'bec' => $flags['bec'],
            ],
        ];
    }

    public static function passwordForEmail(string $email, string $seed): string
    {
        $normalizedEmail = mb_strtolower(trim($email));
        if (strlen($seed) < 24 || filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new DatabaseSafetyException('Flagship demo account password derivation inputs are invalid.');
        }

        return 'SecurAware-'.hash_hmac('sha256', $normalizedEmail, $seed);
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

        self::runtimeSecrets();

        return $guard->assertApproved(self::DATABASE);
    }
}
