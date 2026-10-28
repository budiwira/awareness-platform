<?php

namespace Tests\Support;

use App\Support\Database\DatabaseSafetyException;
use App\Support\Database\DestructiveDatabaseGuard;

final class CourseTestDatabaseIdentity
{
    public const DATABASE = 'awareness_course_testing';

    /** @return array{runtime: array{connection: string, database: string, user: string}, owner: array{connection: string, database: string, user: string}} */
    public static function assert(bool $requireApplicationRole = false): array
    {
        $runtime = config('database.connections.pgsql');
        $owner = config('database.connections.pgsql_owner');
        $expectedDatabase = getenv('COURSE_TEST_DATABASE');
        $isDedicatedCourseRun = $expectedDatabase === self::DATABASE;
        $isGlobalRun = $expectedDatabase === GlobalTestDatabaseIdentity::DATABASE
            && getenv('GLOBAL_TEST_DATABASE') === GlobalTestDatabaseIdentity::DATABASE;

        if (app()->environment() !== 'testing'
            || getenv('DB_CONNECTION') !== 'pgsql'
            || (! $isDedicatedCourseRun && ! $isGlobalRun)
            || ! is_array($runtime)
            || ! is_array($owner)
            || ($runtime['database'] ?? null) !== $expectedDatabase
            || ($owner['database'] ?? null) !== $expectedDatabase
            || ($runtime['url'] ?? null) !== ''
            || getenv('DB_URL') !== '') {
            throw new DatabaseSafetyException('Course tests require an explicitly marked isolated Course or global test database with DB_URL disabled.');
        }

        $guard = app(DestructiveDatabaseGuard::class);
        $identities = $guard->identities();
        $guard->assertApproved($expectedDatabase, [
            'environment' => $identities['environment'],
            'runtime' => ['database' => $identities['runtime']['database']],
            'owner' => ['database' => $identities['owner']['database']],
        ]);

        $expectedRuntimeUser = $requireApplicationRole ? 'awareness_app' : ($runtime['username'] ?? null);

        if ($identities['runtime']['user'] !== $expectedRuntimeUser
            || $identities['owner']['user'] !== ($owner['username'] ?? null)
        ) {
            throw new DatabaseSafetyException('Course tests require the configured runtime and owner roles on the isolated database.');
        }

        return [
            'runtime' => $identities['runtime'],
            'owner' => $identities['owner'],
        ];
    }
}
