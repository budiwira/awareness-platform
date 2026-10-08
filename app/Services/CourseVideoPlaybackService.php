<?php

namespace App\Services;

use App\Models\CourseAssignment;
use App\Models\CourseVideoPlaybackSession;
use App\Models\CourseVideoProgress;
use App\Models\User;
use App\Models\VideoContent;
use App\Support\Course\WatchedRangeSet;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class CourseVideoPlaybackService
{
    public function __construct(
        private readonly CourseRuntimeAccessService $runtime,
        private readonly CourseSequentialAccessService $sequential,
        private readonly CourseAssignmentLifecycleService $lifecycle,
        private readonly CourseCompletionService $completion,
    ) {}

    public function createSession(User $learner, CourseAssignment $assignment, int $itemId): CourseVideoPlaybackSession
    {
        return DB::transaction(function () use ($learner, $assignment, $itemId): CourseVideoPlaybackSession {
            $locked = CourseAssignment::query()->whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            $video = $this->assertPrivateVideoAccessible($learner, $locked, $itemId, true);
            abort_if($video->duration_seconds <= 0, 422, 'Durasi Video tidak valid.');

            return CourseVideoPlaybackSession::query()->forceCreate([
                'tenant_id' => $locked->tenant_id,
                'course_assignment_id' => $locked->id,
                'learning_item_id' => $itemId,
                'last_sequence' => 0,
                'expires_at' => $this->databaseNow()->addSeconds((int) config('course_video.session_idle_seconds')),
            ]);
        }, 3);
    }

    /**
     * @param  array{sequence: int, from_seconds: float|int, to_seconds: float|int, client_elapsed_ms: int, player_state: string}  $event
     * @return array{accepted: bool, credited: bool, covered_duration_ms: int, coverage_percent: float, completed: bool}
     */
    public function recordEvent(User $learner, CourseAssignment $assignment, int $itemId, string $sessionId, array $event): array
    {
        return DB::transaction(function () use ($learner, $assignment, $itemId, $sessionId, $event): array {
            $lockedAssignment = CourseAssignment::query()->whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            $video = $this->assertPrivateVideoAccessible($learner, $lockedAssignment, $itemId, false);
            $durationMs = $video->duration_seconds * 1000;
            abort_if($durationMs <= 0, 422, 'Durasi Video tidak valid.');

            $session = CourseVideoPlaybackSession::query()
                ->whereKey($sessionId)
                ->where('tenant_id', $lockedAssignment->tenant_id)
                ->where('course_assignment_id', $lockedAssignment->id)
                ->where('learning_item_id', $itemId)
                ->lockForUpdate()
                ->firstOrFail();
            abort_if($session->expires_at->isPast(), 410, 'Sesi pemutaran Video telah kedaluwarsa.');

            $progress = CourseVideoProgress::query()
                ->where('course_assignment_id', $lockedAssignment->id)
                ->where('learning_item_id', $itemId)
                ->lockForUpdate()
                ->first();
            if ($event['sequence'] <= $session->last_sequence) {
                return $this->projection($progress, $durationMs, false, false);
            }
            $this->runtime->assertMutable($learner, $lockedAssignment);

            $fromMs = $this->secondsToMilliseconds($event['from_seconds'], $durationMs);
            $toMs = $this->secondsToMilliseconds($event['to_seconds'], $durationMs);
            $now = $this->databaseNow();
            $credited = $this->mayCredit($session, $event, $fromMs, $toMs, $now);

            $session->forceFill([
                'last_sequence' => $event['sequence'],
                'last_position_ms' => $toMs,
                'last_client_elapsed_ms' => $event['client_elapsed_ms'],
                'last_server_received_at' => $now,
                'expires_at' => $now->copy()->addSeconds((int) config('course_video.session_idle_seconds')),
            ])->save();

            if (! $credited) {
                return $this->projection($progress, $durationMs, true, false);
            }

            $ranges = WatchedRangeSet::add($progress === null ? [] : $progress->watched_ranges, $fromMs, $toMs, $durationMs);
            $coveredDurationMs = WatchedRangeSet::coverage($ranges);
            $completed = $coveredDurationMs * 100 >= $durationMs * (int) config('course_video.completion_percent');
            if ($progress === null) {
                $progress = CourseVideoProgress::query()->forceCreate([
                    'tenant_id' => $lockedAssignment->tenant_id,
                    'course_assignment_id' => $lockedAssignment->id,
                    'learning_item_id' => $itemId,
                    'watched_ranges' => $ranges,
                    'covered_duration_ms' => $coveredDurationMs,
                    'completed_at' => $completed ? $now : null,
                ]);
            } else {
                $progress->forceFill([
                    'watched_ranges' => $ranges,
                    'covered_duration_ms' => $coveredDurationMs,
                    'completed_at' => $progress->completed_at ?? ($completed ? $now : null),
                ])->save();
            }

            $this->lifecycle->start($lockedAssignment);
            if ($completed) {
                $this->completion->completeVideo($learner, $lockedAssignment, $itemId);
            }

            return $this->projection($progress->fresh(), $durationMs, true, true);
        }, 3);
    }

    private function assertPrivateVideoAccessible(User $learner, CourseAssignment $assignment, int $itemId, bool $mutable): VideoContent
    {
        if ($mutable) {
            $this->runtime->assertMutable($learner, $assignment);
        } else {
            $this->runtime->assertReadable($learner, $assignment);
        }
        $itemState = $this->sequential->itemState($assignment, $itemId);
        abort_if($itemState === null, 404);
        abort_unless($itemState['accessible'], 403, 'Item Course masih terkunci.');
        abort_unless($itemState['item']->type === 'video', 422, 'Item bukan Video.');
        $video = VideoContent::query()->whereKey($itemId)->firstOrFail();
        abort_unless($video->source_type === 'private', 422, 'Telemetry otoritatif hanya tersedia untuk Video privat.');

        return $video;
    }

    /** @param array{sequence: int, from_seconds: float|int, to_seconds: float|int, client_elapsed_ms: int, player_state: string} $event */
    private function mayCredit(CourseVideoPlaybackSession $session, array $event, int $fromMs, int $toMs, \DateTimeInterface $receivedAt): bool
    {
        if (! in_array($event['player_state'], ['playing', 'ended'], true)
            || $session->last_position_ms === null
            || $session->last_client_elapsed_ms === null
            || $session->last_server_received_at === null
            || $event['client_elapsed_ms'] <= $session->last_client_elapsed_ms
            || $toMs <= $fromMs) {
            return false;
        }

        $spanMs = $toMs - $fromMs;
        $clientDeltaMs = $event['client_elapsed_ms'] - $session->last_client_elapsed_ms;
        $serverDeltaMs = (int) $session->last_server_received_at->diffInMilliseconds($receivedAt);
        $rate = (float) config('course_video.max_playback_rate');
        $timingTolerance = (int) config('course_video.timing_tolerance_ms');

        return abs($fromMs - $session->last_position_ms) <= (int) config('course_video.position_tolerance_ms')
            && $spanMs <= (int) config('course_video.max_event_span_ms')
            && $spanMs <= (int) floor($clientDeltaMs * $rate) + $timingTolerance
            && $spanMs <= (int) floor($serverDeltaMs * $rate) + $timingTolerance;
    }

    private function secondsToMilliseconds(float|int $seconds, int $durationMs): int
    {
        return max(0, min($durationMs, (int) round($seconds * 1000)));
    }

    private function databaseNow(): Carbon
    {
        $timezoneRow = (array) DB::selectOne('SHOW timezone');
        $timezone = (string) reset($timezoneRow);

        return now()->setTimezone($timezone);
    }

    /** @return array{accepted: bool, credited: bool, covered_duration_ms: int, coverage_percent: float, completed: bool} */
    private function projection(?CourseVideoProgress $progress, int $durationMs, bool $accepted, bool $credited): array
    {
        $covered = $progress === null ? 0 : $progress->covered_duration_ms;

        return [
            'accepted' => $accepted,
            'credited' => $credited,
            'covered_duration_ms' => $covered,
            'coverage_percent' => $durationMs > 0 ? round(($covered / $durationMs) * 100, 2) : 0.0,
            'completed' => $progress?->completed_at !== null,
        ];
    }
}
