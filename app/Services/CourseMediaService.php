<?php

namespace App\Services;

use App\Models\Course;
use App\Models\CourseModule;
use App\Models\CourseVersion;
use App\Models\LearningItem;
use App\Models\MediaAsset;
use App\Models\User;
use App\Models\VideoCaptionTrack;
use App\Models\VideoContent;
use App\Support\Audit\Audit;
use App\Support\CourseMediaRules;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class CourseMediaService
{
    public function __construct(private readonly CourseAuthoringService $authoring) {}

    public function upload(User $actor, Course $course, int $versionId, string $kind, UploadedFile $file): MediaAsset
    {
        Gate::forUser($actor)->authorize('update', $course);
        $storageKey = null;
        try {
            return DB::transaction(function () use ($actor, $course, $versionId, $kind, $file, &$storageKey): MediaAsset {
                $courseId = CourseVersion::query()->whereKey($versionId)->value('course_id');
                if ($courseId === null) {
                    throw (new ModelNotFoundException)->setModel(CourseVersion::class, [$versionId]);
                }

                app(CourseLifecycleLock::class)->lock((int) $courseId);

                $lockedCourse = Course::query()->lockForUpdate()->findOrFail($courseId);
                if ($lockedCourse->id !== $course->id) {
                    throw (new ModelNotFoundException)->setModel(Course::class, [$course->id]);
                }
                if ($lockedCourse->retired_at !== null) {
                    throw ValidationException::withMessages([
                        'course_id' => 'Course telah ditutup dan tidak dapat diubah kembali.',
                    ]);
                }

                $version = CourseVersion::query()
                    ->whereKey($versionId)
                    ->where('course_id', $lockedCourse->id)
                    ->where('state', 'draft')
                    ->whereKey($lockedCourse->current_draft_version_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $detectedMime = $this->validateUpload($kind, $file);
                $storedMime = $kind === 'caption' ? 'text/vtt' : $detectedMime;
                $extension = CourseMediaRules::extension($kind, $detectedMime);
                if ($extension === null) {
                    throw new RuntimeException('Course media extension could not be derived from trusted metadata.');
                }
                $filename = Str::uuid()->toString().'.'.$extension;
                $directory = 'course-media/'.$version->id;
                $storageKey = $directory.'/'.$filename;
                $originalFilename = $this->safeOriginalFilename($file->getClientOriginalName());
                $sha256 = hash_file('sha256', $file->getRealPath());
                if ($sha256 === false) {
                    throw ValidationException::withMessages(['file' => 'File media tidak dapat diperiksa.']);
                }

                $stored = Storage::disk('private')->putFileAs($directory, $file, $filename);
                if ($stored !== $storageKey) {
                    if (is_string($stored) && $stored !== '') {
                        Storage::disk('private')->delete($stored);
                    }

                    throw new RuntimeException('Course media could not be stored on the private disk.');
                }

                $asset = MediaAsset::query()->forceCreate([
                    'course_version_id' => $version->id,
                    'kind' => $kind,
                    'storage_disk' => 'private',
                    'storage_key' => $storageKey,
                    'mime_type' => $storedMime,
                    'byte_size' => $file->getSize(),
                    'sha256' => $sha256,
                    'original_filename' => $originalFilename,
                    'created_by' => $actor->id,
                ]);
                Audit::logAs($actor, 'course.media_uploaded', $asset, [
                    'course_id' => $version->course_id,
                    'course_version_id' => $version->id,
                    'media_asset_id' => $asset->id,
                    'kind' => $asset->kind,
                    'mime_type' => $asset->mime_type,
                    'byte_size' => $asset->byte_size,
                ]);

                return $asset;
            });
        } catch (\Throwable $exception) {
            if ($storageKey !== null) {
                Storage::disk('private')->delete($storageKey);
            }

            throw $exception;
        }
    }

    /** @return list<array<string, mixed>> */
    public function captions(User $actor, Course $course, int $versionId, int $moduleId, int $itemId): array
    {
        [, , $video] = $this->videoForRead($actor, $course, $versionId, $moduleId, $itemId);

        return $video->captionTracks()->with('mediaAsset')->orderBy('id')->get()
            ->map(fn (VideoCaptionTrack $caption): array => $this->captionProjection($caption))
            ->all();
    }

    /** @param array<string, mixed> $attributes */
    public function createCaption(User $actor, Course $course, int $versionId, int $moduleId, int $itemId, array $attributes): VideoCaptionTrack
    {
        return DB::transaction(function () use ($actor, $course, $versionId, $moduleId, $itemId, $attributes): VideoCaptionTrack {
            [$version, $video] = $this->draftVideo($actor, $course, $versionId, $moduleId, $itemId);
            $asset = $this->captionAsset($version, (int) $attributes['media_asset_id']);
            $this->clearDefaultCaption($video, (bool) $attributes['is_default']);
            $caption = VideoCaptionTrack::query()->forceCreate([
                'video_learning_item_id' => $video->learning_item_id,
                'language_code' => $attributes['language_code'],
                'label' => trim($attributes['label']),
                'source_type' => 'uploaded',
                'media_asset_id' => $asset->id,
                'provider_track_id' => null,
                'is_default' => (bool) $attributes['is_default'],
            ]);
            $this->auditCaption($actor, 'course.video_caption_created', $course, $version, $caption);

            return $caption->load('mediaAsset');
        });
    }

    /** @param array<string, mixed> $attributes */
    public function updateCaption(User $actor, Course $course, int $versionId, int $moduleId, int $itemId, int $captionId, array $attributes): VideoCaptionTrack
    {
        return DB::transaction(function () use ($actor, $course, $versionId, $moduleId, $itemId, $captionId, $attributes): VideoCaptionTrack {
            [$version, $video] = $this->draftVideo($actor, $course, $versionId, $moduleId, $itemId);
            $caption = $video->captionTracks()->whereKey($captionId)->lockForUpdate()->firstOrFail();
            $asset = $this->captionAsset($version, (int) $attributes['media_asset_id']);
            $this->clearDefaultCaption($video, (bool) $attributes['is_default'], $caption->id);
            $caption->forceFill([
                'language_code' => $attributes['language_code'],
                'label' => trim($attributes['label']),
                'source_type' => 'uploaded',
                'media_asset_id' => $asset->id,
                'provider_track_id' => null,
                'is_default' => (bool) $attributes['is_default'],
            ])->save();
            $this->auditCaption($actor, 'course.video_caption_updated', $course, $version, $caption);

            return $caption->fresh()->load('mediaAsset');
        });
    }

    public function deleteCaption(User $actor, Course $course, int $versionId, int $moduleId, int $itemId, int $captionId): void
    {
        DB::transaction(function () use ($actor, $course, $versionId, $moduleId, $itemId, $captionId): void {
            [$version, $video] = $this->draftVideo($actor, $course, $versionId, $moduleId, $itemId);
            $caption = $video->captionTracks()->whereKey($captionId)->lockForUpdate()->firstOrFail();
            $caption->delete();
            $this->auditCaption($actor, 'course.video_caption_deleted', $course, $version, $caption);
        });
    }

    /** @return array<string, mixed> */
    public function assetProjection(MediaAsset $asset): array
    {
        return [
            'id' => $asset->id,
            'kind' => $asset->kind,
            'original_filename' => $asset->original_filename,
            'mime_type' => $asset->mime_type,
            'byte_size' => $asset->byte_size,
            'url' => route('course-media.show', $asset, false),
        ];
    }

    /** @return array<string, mixed> */
    public function captionProjection(VideoCaptionTrack $caption): array
    {
        return [
            'id' => $caption->id,
            'language_code' => $caption->language_code,
            'label' => $caption->label,
            'source_type' => $caption->source_type,
            'provider_track_id' => $caption->provider_track_id,
            'is_default' => $caption->is_default,
            'media' => $caption->mediaAsset === null ? null : $this->assetProjection($caption->mediaAsset),
        ];
    }

    /** @return array{0: CourseVersion, 1: VideoContent} */
    private function draftVideo(User $actor, Course $course, int $versionId, int $moduleId, int $itemId): array
    {
        [$version, , $item] = $this->authoring->draftItem($actor, $course, $moduleId, $itemId, 'video');
        abort_unless($version->id === $versionId, 404);

        return [$version, VideoContent::query()->whereKey($item->id)->lockForUpdate()->firstOrFail()];
    }

    /** @return array{0: CourseVersion, 1: LearningItem, 2: VideoContent} */
    private function videoForRead(User $actor, Course $course, int $versionId, int $moduleId, int $itemId): array
    {
        Gate::forUser($actor)->authorize('view', $course);
        $version = CourseVersion::query()->whereKey($versionId)->where('course_id', $course->id)->firstOrFail();
        Gate::forUser($actor)->authorize('view', $version);
        $module = CourseModule::query()->whereKey($moduleId)->where('course_version_id', $version->id)->firstOrFail();
        $item = LearningItem::query()->whereKey($itemId)->where('course_module_id', $module->id)->where('type', 'video')->firstOrFail();
        $video = VideoContent::query()->whereKey($item->id)->firstOrFail();

        return [$version, $item, $video];
    }

    private function captionAsset(CourseVersion $version, int $assetId): MediaAsset
    {
        $asset = MediaAsset::query()
            ->whereKey($assetId)
            ->where('course_version_id', $version->id)
            ->where('kind', 'caption')
            ->first();
        if ($asset === null) {
            throw ValidationException::withMessages([
                'media_asset_id' => 'Caption harus memakai aset caption dari versi Course yang sama.',
            ]);
        }

        return $asset;
    }

    private function clearDefaultCaption(VideoContent $video, bool $makeDefault, ?int $exceptId = null): void
    {
        if (! $makeDefault) {
            return;
        }

        $query = $video->captionTracks()->where('is_default', true);
        if ($exceptId !== null) {
            $query->whereKeyNot($exceptId);
        }
        $query->update(['is_default' => false]);
    }

    private function validateUpload(string $kind, UploadedFile $file): string
    {
        if (! array_key_exists($kind, CourseMediaRules::MIME_EXTENSIONS)) {
            throw ValidationException::withMessages(['kind' => 'Jenis media Course tidak didukung.']);
        }
        if (! $file->isValid() || $file->getSize() <= 0) {
            throw ValidationException::withMessages(['file' => 'File media harus valid dan tidak kosong.']);
        }
        if ($file->getSize() > CourseMediaRules::MAX_BYTES[$kind]) {
            throw ValidationException::withMessages(['file' => 'Ukuran file media melebihi batas untuk jenis ini.']);
        }

        $detectedMime = $this->detectMime($kind, $file->getRealPath());
        if (! array_key_exists($detectedMime, CourseMediaRules::MIME_EXTENSIONS[$kind])) {
            throw ValidationException::withMessages(['file' => 'Isi file tidak cocok dengan format media yang diizinkan.']);
        }

        return $detectedMime;
    }

    private function detectMime(string $kind, string $path): string
    {
        if (in_array($kind, ['image', 'poster'], true)) {
            $image = @getimagesize($path);

            return is_array($image) ? $image['mime'] : '';
        }

        if ($kind === 'caption') {
            return $this->isWebVtt($path) ? 'text/vtt' : '';
        }

        $header = file_get_contents($path, false, null, 0, 64);
        if ($header === false) {
            return '';
        }
        if (strlen($header) >= 12 && substr($header, 4, 4) === 'ftyp') {
            return 'video/mp4';
        }
        if (str_starts_with($header, "\x1A\x45\xDF\xA3")) {
            return 'video/webm';
        }

        return '';
    }

    private function isWebVtt(string $path): bool
    {
        $contents = file_get_contents($path, false, null, 0, 4096);
        if ($contents === false || str_contains($contents, "\0")) {
            return false;
        }

        return preg_match('/^(?:\xEF\xBB\xBF)?WEBVTT(?:[ \t].*)?(?:\r?\n|$)/', $contents) === 1;
    }

    private function safeOriginalFilename(string $filename): ?string
    {
        $safe = basename(str_replace('\\', '/', $filename));
        $safe = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $safe));

        return $safe === '' ? null : mb_substr($safe, 0, 255);
    }

    private function auditCaption(User $actor, string $action, Course $course, CourseVersion $version, VideoCaptionTrack $caption): void
    {
        Audit::logAs($actor, $action, $caption, [
            'course_id' => $course->id,
            'course_version_id' => $version->id,
            'learning_item_id' => $caption->video_learning_item_id,
            'caption_track_id' => $caption->id,
        ]);
    }
}
