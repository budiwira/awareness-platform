<?php

namespace App\Services;

use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\User;
use App\Support\Audit\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class CourseAuthoringService
{
    /**
     * @param  array{title: string, description?: ?string, learning_objectives?: list<string>, estimated_duration_minutes?: ?int}  $attributes
     */
    public function updateOverview(User $actor, Course $course, int $versionId, array $attributes): CourseVersion
    {
        Gate::forUser($actor)->authorize('update', $course);

        return DB::transaction(function () use ($actor, $course, $versionId, $attributes): CourseVersion {
            $lockedCourse = Course::query()->lockForUpdate()->findOrFail($course->id);
            $version = $this->currentDraft($actor, $lockedCourse, $versionId, true);

            $version->fill($attributes);
            $version->save();

            Audit::logAs($actor, 'course.draft_overview_updated', $version, [
                'course_id' => $lockedCourse->id,
                'course_version_id' => $version->id,
            ]);

            return $version->fresh();
        });
    }

    public function currentDraft(User $actor, Course $course, ?int $expectedVersionId = null, bool $lock = false): CourseVersion
    {
        Gate::forUser($actor)->authorize('update', $course);

        if ($course->current_draft_version_id === null
            || ($expectedVersionId !== null && $course->current_draft_version_id !== $expectedVersionId)) {
            throw ValidationException::withMessages([
                'version_id' => 'Versi Course bukan draf aktif saat ini.',
            ]);
        }

        $query = CourseVersion::query()
            ->whereKey($course->current_draft_version_id)
            ->where('course_id', $course->id)
            ->where('state', 'draft');

        if ($lock) {
            $query->lockForUpdate();
        }

        $version = $query->first();
        if ($version === null) {
            throw ValidationException::withMessages([
                'version_id' => 'Versi Course bukan draf aktif saat ini.',
            ]);
        }

        Gate::forUser($actor)->authorize('update', $version);

        return $version;
    }
}
