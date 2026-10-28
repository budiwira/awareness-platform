<?php

namespace App\Services;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use LogicException;

class CourseLifecycleLock
{
    public const ADVISORY_LOCK_NAMESPACE = 0x43525345;

    public function lock(int $courseId, ?Connection $connection = null): void
    {
        $connection ??= DB::connection();

        if ($connection->getDriverName() !== 'pgsql') {
            throw new LogicException('Course lifecycle locks require PostgreSQL.');
        }

        if ($connection->transactionLevel() < 1) {
            throw new LogicException('Course lifecycle locks require an active database transaction.');
        }

        if ($courseId < 1 || $courseId > 2_147_483_647) {
            throw new LogicException('Course ID is outside the supported advisory-lock key range.');
        }

        $connection->selectOne(
            'SELECT pg_catalog.pg_advisory_xact_lock(?, ?)',
            [self::ADVISORY_LOCK_NAMESPACE, $courseId],
        );
    }
}
