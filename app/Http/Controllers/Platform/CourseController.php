<?php

namespace App\Http\Controllers\Platform;

use App\Exceptions\CoursePublicationBlocked;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\Course\PublishCourseRequest;
use App\Http\Requests\Platform\Course\StoreCourseRequest;
use App\Http\Requests\Platform\Course\UpdateCourseDraftRequest;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Services\CourseAuthoringReadModel;
use App\Services\CourseAuthoringService;
use App\Services\CourseDraftService;
use App\Services\CoursePublicationService;
use App\Services\CourseReadinessService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class CourseController extends Controller
{
    public function __construct(
        private readonly CourseDraftService $drafts,
        private readonly CourseAuthoringService $authoring,
        private readonly CourseAuthoringReadModel $readModels,
        private readonly CourseReadinessService $readiness,
        private readonly CoursePublicationService $publication,
    ) {}

    public function index(Request $request): Response
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'in:draft,published,retired'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        return Inertia::render('Platform/Courses/Index', [
            ...$this->readModels->index(
                $request->user(),
                $validated['search'] ?? null,
                $validated['status'] ?? null,
                (int) ($validated['page'] ?? 1),
            ),
            'filters' => [
                'search' => $validated['search'] ?? null,
                'status' => $validated['status'] ?? null,
            ],
        ]);
    }

    public function store(StoreCourseRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $course = $this->drafts->createCourse(
            $request->user(),
            $validated['code'],
            $validated['title'],
            $validated['description'] ?? null,
            $validated['learning_objectives'] ?? [],
            $validated['estimated_duration_minutes'] ?? null,
        );

        return redirect()->route('platform.courses.show', $course)
            ->with('success', 'Course berhasil dibuat.');
    }

    public function show(Request $request, Course $course): Response
    {
        return Inertia::render('Platform/Courses/Overview', [
            'course' => $this->readModels->overview($request->user(), $course),
        ]);
    }

    public function createDraft(Request $request, Course $course): RedirectResponse
    {
        Gate::forUser($request->user())->authorize('update', $course);
        $this->drafts->getOrCreateDraft($request->user(), $course);

        return redirect()->route('platform.courses.show', $course)
            ->with('success', 'Draf Course siap diedit.');
    }

    public function updateDraft(UpdateCourseDraftRequest $request, Course $course): RedirectResponse
    {
        $validated = $request->validated();
        $versionId = (int) $validated['version_id'];
        unset($validated['version_id']);
        $this->authoring->updateOverview($request->user(), $course, $versionId, $validated);

        return redirect()->route('platform.courses.show', $course)
            ->with('success', 'Overview draf Course berhasil diperbarui.');
    }

    public function readiness(Request $request, Course $course): Response
    {
        Gate::forUser($request->user())->authorize('view', $course);
        $course->load(['currentDraftVersion', 'currentPublishedVersion']);
        $version = $course->currentDraftVersion;

        return Inertia::render('Platform/Courses/Readiness', [
            'course' => [
                ...$this->readModels->overview($request->user(), $course),
                'draft_version_id' => $version?->id,
            ],
            'readiness' => $version === null ? null : $this->readiness->assess($request->user(), $version),
        ]);
    }

    public function settings(Request $request, Course $course): Response
    {
        return Inertia::render('Platform/Courses/Settings', [
            'course' => $this->readModels->overview($request->user(), $course),
        ]);
    }

    public function publish(PublishCourseRequest $request, Course $course): RedirectResponse
    {
        $version = CourseVersion::query()
            ->whereKey((int) $request->validated('version_id'))
            ->where('course_id', $course->id)
            ->first();

        if ($version === null) {
            throw ValidationException::withMessages(['version_id' => 'Versi Course tidak sesuai dengan Course.']);
        }

        try {
            $published = $this->publication->publish($request->user(), $course, $version);
        } catch (CoursePublicationBlocked $exception) {
            throw ValidationException::withMessages([
                'readiness' => collect($exception->readiness['blocking_errors'])->pluck('message')->all(),
            ]);
        }

        return redirect()->route('platform.courses.show', $course)
            ->with('success', "Course versi {$published->version_number} berhasil diterbitkan.");
    }
}
