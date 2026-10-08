<?php

namespace App\Support\Course;

final class WatchedRangeSet
{
    /**
     * @param  array<int, array{0: int, 1: int}>  $ranges
     * @return array<int, array{0: int, 1: int}>
     */
    public static function add(array $ranges, int $startMs, int $endMs, int $durationMs): array
    {
        $ranges[] = [$startMs, $endMs];

        return self::normalize($ranges, $durationMs);
    }

    /**
     * @param  array<int, array{0: int, 1: int}>  $ranges
     * @return array<int, array{0: int, 1: int}>
     */
    public static function normalize(array $ranges, int $durationMs): array
    {
        $bounded = [];
        foreach ($ranges as $range) {
            $start = max(0, min($durationMs, (int) $range[0]));
            $end = max(0, min($durationMs, (int) $range[1]));
            if ($start < $end) {
                $bounded[] = [$start, $end];
            }
        }
        usort($bounded, fn (array $left, array $right): int => $left[0] <=> $right[0] ?: $left[1] <=> $right[1]);

        $merged = [];
        foreach ($bounded as $range) {
            $lastIndex = count($merged) - 1;
            if ($lastIndex < 0 || $range[0] > $merged[$lastIndex][1]) {
                $merged[] = $range;

                continue;
            }
            $merged[$lastIndex][1] = max($merged[$lastIndex][1], $range[1]);
        }

        return $merged;
    }

    /** @param array<int, array{0: int, 1: int}> $ranges */
    public static function coverage(array $ranges): int
    {
        return array_sum(array_map(fn (array $range): int => $range[1] - $range[0], $ranges));
    }
}
