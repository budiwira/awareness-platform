<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\Course\UploadCourseMediaRequest;
use App\Http\Requests\Platform\Course\UpsertVideoCaptionRequest;
use App\Models\Course;
use App\Models\MediaAsset;
use App\Services\CourseMediaService;
use App\Services\CourseRuntimeMediaAccess;
use App\Services\PrivateCourseMediaResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

class CourseMediaController extends Controller
{
    public function __construct(
        private readonly CourseMediaService $media,
        private readonly PrivateCourseMediaResponse $privateMedia,
    ) {}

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

    public function show(Request $request, MediaAsset $asset): Response
    {
        if ($request->user()->isUser()) {
            app(CourseRuntimeMediaAccess::class)->authorize($request->user(), $asset);
        } else {
            Gate::forUser($request->user())->authorize('view', $asset->courseVersion);
        }

        return $this->privateMedia->respond($request, $asset);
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
