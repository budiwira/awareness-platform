<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use LogicException;

class AwarenessProgramLifecycleLock
{
    public const ADVISORY_LOCK_NAMESPACE = 0x41575047;

    public function lock(int $programId): void
    {
        $connection = DB::connection();

        if ($connection->getDriverName() !== 'pgsql') {
            throw new LogicException('Awareness Program lifecycle locks require PostgreSQL.');
        }

        if ($connection->transactionLevel() < 1) {
            throw new LogicException('Awareness Program lifecycle locks require an active database transaction.');
        }

        if ($programId < 1 || $programId > 2_147_483_647) {
            throw new LogicException('Awareness Program ID is outside the supported advisory-lock key range.');
        }

        $connection->selectOne(
            'SELECT pg_catalog.pg_advisory_xact_lock(?, ?)',
            [self::ADVISORY_LOCK_NAMESPACE, $programId],
        );
    }
}
