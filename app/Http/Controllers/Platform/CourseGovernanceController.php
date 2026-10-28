<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\Course\UpdateCourseGovernanceRequest;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\CourseVersionReference;
use App\Models\User;
use App\Services\CourseAuthoringReadModel;
use App\Services\CourseGovernanceService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class CourseGovernanceController extends Controller
{
    public function __construct(
        private readonly CourseGovernanceService $governance,
        private readonly CourseAuthoringReadModel $readModels,
    ) {}

    public function show(Request $request, Course $course): Response
    {
        Gate::forUser($request->user())->authorize('view', $course);
        $course->load(['currentDraftVersion', 'currentPublishedVersion']);
        $version = $course->currentDraftVersion ?? $course->currentPublishedVersion;
        abort_unless($version instanceof CourseVersion, 404);
        $editable = $course->currentDraftVersion?->id === $version->id && $course->retired_at === null;

        return Inertia::render('Platform/Courses/Governance', [
            'course' => $this->readModels->overview($request->user(), $course),
            'governance' => $this->projection($version),
            'published_governance' => $course->currentPublishedVersion === null ? null : $this->projection($course->currentPublishedVersion),
            'eligible_owners' => $editable
                ? collect($this->governance->eligibleOwners($request->user()))->map(fn (User $owner): array => [
                    'id' => $owner->id, 'name' => $owner->name, 'email' => $owner->email,
                ])->all()
                : [],
            'editable' => $editable,
        ]);
    }

    public function update(UpdateCourseGovernanceRequest $request, Course $course): RedirectResponse
    {
        $validated = $request->validated();
        $versionId = (int) $validated['version_id'];
        unset($validated['version_id']);
        $this->governance->update($request->user(), $course, $versionId, $validated);

        return back()->with('success', 'Governance Course berhasil diperbarui.');
    }

    /** @return array<string, mixed> */
    private function projection(CourseVersion $version): array
    {
        $version->load(['contentOwner', 'governanceReferences']);

        return [
            'version_id' => $version->id,
            'version_number' => $version->version_number,
            'state' => $version->state,
            'content_owner' => $version->contentOwner === null ? null : [
                'id' => $version->contentOwner->id,
                'name' => $version->contentOwner->name,
                'email' => $version->contentOwner->email,
                'eligible' => $version->contentOwner->is_active && $version->contentOwner->deleted_at === null,
            ],
            'last_reviewed_on' => $version->last_reviewed_on?->toDateString(),
            'review_due_on' => $version->review_due_on?->toDateString(),
            'review_status' => $this->governance->reviewStatus($version),
            'references' => $version->governanceReferences->map(fn (CourseVersionReference $reference): array => [
                'id' => $reference->id,
                'label' => $reference->label,
                'url' => $reference->url,
                'position' => $reference->position,
            ])->all(),
            'has_metadata' => $version->content_owner_id !== null
                || $version->last_reviewed_on !== null
                || $version->review_due_on !== null
                || $version->governanceReferences->isNotEmpty(),
        ];
    }
}
