<?php

namespace Tests\Support;

use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class CoursePosttestTestClock
{
    private const COOLDOWN_SECONDS = 2 * 60 * 60;

    /**
     * @template TResult
     *
     * @param  Closure(Carbon): TResult  $scenario
     * @return TResult
     */
    public static function run(int $attempts, Closure $scenario, int $boundaryBufferSeconds = 1): mixed
    {
        $baseline = self::freeze($attempts, $boundaryBufferSeconds);

        try {
            return $scenario($baseline->copy());
        } finally {
            Carbon::setTestNow();
        }
    }

    public static function freeze(int $attempts, int $boundaryBufferSeconds = 1): Carbon
    {
        if ($attempts < 2 || $boundaryBufferSeconds < 0) {
            throw new \InvalidArgumentException('Posttest clock requires at least two attempts and a non-negative boundary buffer.');
        }

        $databaseNow = Carbon::parse((string) DB::scalar('SELECT CURRENT_TIMESTAMP'));
        $intervals = $attempts - 1;
        $baseline = $databaseNow->copy()->subSeconds(
            $intervals * (self::COOLDOWN_SECONDS + $boundaryBufferSeconds)
        );
        Carbon::setTestNow($baseline);

        return $baseline;
    }
}
