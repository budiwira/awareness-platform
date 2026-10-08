<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\Course\UploadCourseMediaRequest;
use App\Http\Requests\Platform\Course\UpsertVideoCaptionRequest;
use App\Models\Course;
use App\Models\MediaAsset;
use App\Services\CourseMediaService;
use App\Services\CourseRuntimeMediaAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CourseMediaController extends Controller
{
    public function __construct(private readonly CourseMediaService $media) {}

    public function store(UploadCourseMediaRequest $request, Course $course, int $version): JsonResponse
    {
        $asset = $this->media->upload(
            $request->user(),
            $course,
            $version,
            $request->string('kind')->toString(),
            $request->file('file'),
        );

        return response()->json($this->media->assetProjection($asset), 201);
    }

    public function show(Request $request, MediaAsset $asset): StreamedResponse
    {
        if ($request->user()->isUser()) {
            app(CourseRuntimeMediaAccess::class)->authorize($request->user(), $asset);
        } else {
            Gate::forUser($request->user())->authorize('view', $asset->courseVersion);
        }
        abort_unless($asset->storage_disk === 'private', 404);
        abort_unless(preg_match('#\Acourse-media/'.$asset->course_version_id.'/[0-9a-f-]{36}\.(?:jpg|png|webp|mp4|webm|vtt)\z#', $asset->storage_key) === 1, 404);
        abort_unless(Storage::disk('private')->exists($asset->storage_key), 404);

        return Storage::disk('private')->response($asset->storage_key, $asset->original_filename, [
            'Content-Type' => $asset->mime_type,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline',
        ]);
    }

    public function captions(Request $request, Course $course, int $version, int $module, int $item): JsonResponse
    {
        return response()->json([
            'captions' => $this->media->captions($request->user(), $course, $version, $module, $item),
        ]);
    }

    public function storeCaption(UpsertVideoCaptionRequest $request, Course $course, int $version, int $module, int $item): JsonResponse
    {
        $caption = $this->media->createCaption($request->user(), $course, $version, $module, $item, $request->validated());

        return response()->json($this->media->captionProjection($caption), 201);
    }

    public function updateCaption(UpsertVideoCaptionRequest $request, Course $course, int $version, int $module, int $item, int $caption): JsonResponse
    {
        $track = $this->media->updateCaption($request->user(), $course, $version, $module, $item, $caption, $request->validated());

        return response()->json($this->media->captionProjection($track));
    }

    public function destroyCaption(Request $request, Course $course, int $version, int $module, int $item, int $caption): JsonResponse
    {
        $this->media->deleteCaption($request->user(), $course, $version, $module, $item, $caption);

        return response()->json(status: 204);
    }
}
