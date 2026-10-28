<?php

namespace App\Services;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use LogicException;

class LearningPathLifecycleLock
{
    public const ADVISORY_LOCK_NAMESPACE = 0x4C505448;

    public function lock(int $learningPathId, ?Connection $connection = null): void
    {
        $connection ??= DB::connection();

        if ($connection->getDriverName() !== 'pgsql') {
            throw new LogicException('Learning Path lifecycle locks require PostgreSQL.');
        }

        if ($connection->transactionLevel() < 1) {
            throw new LogicException('Learning Path lifecycle locks require an active database transaction.');
        }

        if ($learningPathId < 1 || $learningPathId > 2_147_483_647) {
            throw new LogicException('Learning Path ID is outside the supported advisory-lock key range.');
        }

        $connection->selectOne(
            'SELECT pg_catalog.pg_advisory_xact_lock(?, ?)',
            [self::ADVISORY_LOCK_NAMESPACE, $learningPathId],
        );
    }
}
