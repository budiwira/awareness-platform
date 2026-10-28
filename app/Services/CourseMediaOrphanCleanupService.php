<?php

namespace App\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class CourseMediaOrphanCleanupService
{
    /**
     * @return array{dry_run: bool, grace_hours: int, candidate_count: int, candidate_bytes: int, deleted_count: int, deleted_bytes: int, failed_count: int, candidate_ids: list<int>, failed: list<array{id: int, reason: string}>}
     */
    public function cleanup(bool $delete = false, ?int $graceHours = null): array
    {
        $graceHours ??= (int) config('course_media.orphan_grace_hours', 24);
        if ($graceHours < 1) {
            throw new \InvalidArgumentException('Course media orphan grace period must be at least one hour.');
        }

        $candidates = $this->candidates($graceHours);
        $report = [
            'dry_run' => ! $delete,
            'grace_hours' => $graceHours,
            'candidate_count' => $candidates->count(),
            'candidate_bytes' => (int) $candidates->sum('byte_size'),
            'deleted_count' => 0,
            'deleted_bytes' => 0,
            'failed_count' => 0,
            'candidate_ids' => $candidates->pluck('id')->map(fn ($id): int => (int) $id)->all(),
            'failed' => [],
        ];

        if ($delete) {
            foreach ($this->cleanupCandidateIds($report['candidate_ids'], $graceHours) as $assetId => $result) {
                if ($result['deleted']) {
                    $report['deleted_count']++;
                    $report['deleted_bytes'] += $result['bytes'];
                } elseif ($result['reason'] !== 'no_longer_candidate') {
                    $report['failed'][] = ['id' => $assetId, 'reason' => $result['reason']];
                }
            }
            $report['failed_count'] = count($report['failed']);
        }

        Log::info('Course media orphan cleanup completed.', $report);

        return $report;
    }

    /** @return Collection<int, \stdClass> */
    public function candidates(int $graceHours): Collection
    {
        return $this->candidateQuery($this->ownerConnection(), $graceHours)
            ->orderBy('media_assets.id')
            ->get(['media_assets.id', 'media_assets.byte_size']);
    }

    /**
     * Delete a previously discovered bounded candidate set after rechecking every row under lock.
     *
     * @param  list<int>  $assetIds
     * @return array<int, array{deleted: bool, bytes: int, reason: string}>
     */
    public function cleanupCandidateIds(array $assetIds, int $graceHours): array
    {
        $results = [];
        foreach (array_values(array_unique(array_map('intval', $assetIds))) as $assetId) {
            $results[$assetId] = $this->deleteCandidate($assetId, $graceHours);
        }

        return $results;
    }

    /** @return array{deleted: bool, bytes: int, reason: string} */
    private function deleteCandidate(int $assetId, int $graceHours): array
    {
        $connection = $this->ownerConnection();

        try {
            return $connection->transaction(function () use ($connection, $assetId, $graceHours): array {
                $scope = $connection->table('media_assets')
                    ->join('course_versions', 'course_versions.id', '=', 'media_assets.course_version_id')
                    ->where('media_assets.id', $assetId)
                    ->first(['media_assets.course_version_id', 'course_versions.course_id']);
                if ($scope === null) {
                    return ['deleted' => false, 'bytes' => 0, 'reason' => 'no_longer_candidate'];
                }

                app(CourseLifecycleLock::class)->lock((int) $scope->course_id, $connection);
                $connection->table('courses')->where('id', $scope->course_id)->lockForUpdate()->first();
                $connection->table('course_versions')->where('id', $scope->course_version_id)->lockForUpdate()->first();
                $asset = $this->candidateQuery($connection, $graceHours)
                    ->where('media_assets.id', $assetId)
                    ->lock('for update of media_assets')
                    ->first(['media_assets.id', 'media_assets.storage_disk', 'media_assets.storage_key', 'media_assets.byte_size']);

                if ($asset === null) {
                    return ['deleted' => false, 'bytes' => 0, 'reason' => 'no_longer_candidate'];
                }
                if ($asset->storage_disk !== 'private') {
                    return ['deleted' => false, 'bytes' => 0, 'reason' => 'unapproved_storage_disk'];
                }

                $disk = Storage::disk('private');
                if (! $disk->exists($asset->storage_key)) {
                    return ['deleted' => false, 'bytes' => 0, 'reason' => 'storage_object_missing'];
                }
                if (! $disk->delete($asset->storage_key)) {
                    return ['deleted' => false, 'bytes' => 0, 'reason' => 'storage_delete_failed'];
                }

                $deleted = $connection->table('media_assets')->where('id', $asset->id)->delete();
                if ($deleted !== 1) {
                    throw new \RuntimeException('Course media row deletion failed after storage deletion.');
                }

                return ['deleted' => true, 'bytes' => (int) $asset->byte_size, 'reason' => 'deleted'];
            });
        } catch (Throwable $exception) {
            report($exception);

            return ['deleted' => false, 'bytes' => 0, 'reason' => 'cleanup_exception'];
        }
    }

    private function candidateQuery(Connection $connection, int $graceHours): Builder
    {
        return $connection->table('media_assets')
            ->join('course_versions', 'course_versions.id', '=', 'media_assets.course_version_id')
            ->join('courses', 'courses.id', '=', 'course_versions.course_id')
            ->where('course_versions.state', 'draft')
            ->whereNull('courses.retired_at')
            ->where('media_assets.created_at', '<=', now()->subHours($graceHours))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('video_contents')->whereColumn('video_contents.media_asset_id', 'media_assets.id'))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('video_contents')->whereColumn('video_contents.poster_media_asset_id', 'media_assets.id'))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('video_caption_tracks')->whereColumn('video_caption_tracks.media_asset_id', 'media_assets.id'))
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('article_contents')
                    ->join('learning_items', 'learning_items.id', '=', 'article_contents.learning_item_id')
                    ->join('course_modules', 'course_modules.id', '=', 'learning_items.course_module_id')
                    ->whereColumn('course_modules.course_version_id', 'media_assets.course_version_id')
                    ->whereRaw("article_contents.content_html ~ ('/course-media/' || media_assets.id || '([^0-9]|$)')");
            });
    }

    private function ownerConnection(): Connection
    {
        $default = DB::connection();
        $owner = DB::connection('pgsql_owner');
        $defaultIdentity = $default->selectOne('select current_database() as database, current_user as username');
        $ownerIdentity = $owner->selectOne('select current_database() as database, current_user as username');

        if ($defaultIdentity->database === $ownerIdentity->database && $defaultIdentity->username === $ownerIdentity->username) {
            return $default;
        }

        return $owner;
    }
}
