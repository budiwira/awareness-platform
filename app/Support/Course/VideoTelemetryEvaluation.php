<?php

namespace App\Support\Course;

final class VideoTelemetryEvaluation
{
    public static function mayCredit(
        string $playerState,
        int $clientElapsedMs,
        int $fromMs,
        int $toMs,
        ?int $lastPositionMs,
        ?int $lastClientElapsedMs,
        ?int $lastServerAtMs,
        int $receivedAtMs,
    ): bool {
        if (! in_array($playerState, ['playing', 'ended'], true)
            || $lastPositionMs === null
            || $lastClientElapsedMs === null
            || $lastServerAtMs === null
            || $clientElapsedMs <= $lastClientElapsedMs
            || $toMs <= $fromMs) {
            return false;
        }

        $spanMs = $toMs - $fromMs;
        $clientDeltaMs = $clientElapsedMs - $lastClientElapsedMs;
        $serverDeltaMs = max(0, $receivedAtMs - $lastServerAtMs);
        $rate = (float) config('course_video.max_playback_rate');
        $timingTolerance = (int) config('course_video.timing_tolerance_ms');

        return abs($fromMs - $lastPositionMs) <= (int) config('course_video.position_tolerance_ms')
            && $spanMs <= (int) config('course_video.max_event_span_ms')
            && $spanMs <= (int) floor($clientDeltaMs * $rate) + $timingTolerance
            && $spanMs <= (int) floor($serverDeltaMs * $rate) + $timingTolerance;
    }
}
