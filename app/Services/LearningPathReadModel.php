<?php

namespace App\Services;

use App\Enums\LearningPathStatus;
use App\Enums\UserRole;
use App\Models\Course;
use App\Models\LearningPath;
use App\Models\User;

class LearningPathReadModel
{
    public function __construct(private readonly LearningPathService $service) {}

    /** @return list<array<string, mixed>> */
    public function platformIndex(User $actor): array
    {
        $this->platform($actor);

        return LearningPath::query()->withCount([
            'courseEntries as course_count',
            'courseEntries as required_course_count' => fn ($query) => $query->where('is_required', true),
        ])->orderBy('name')->get()->map(fn (LearningPath $path): array => [
            'id' => $path->id, 'code' => $path->code, 'name' => $path->name, 'description' => $path->description,
            'status' => $path->status->value, 'course_count' => $path->course_count,
            'required_course_count' => $path->required_course_count, 'updated_at' => $path->updated_at?->toIso8601String(),
        ])->all();
    }

    /** @return array<string, mixed> */
    public function platformDetail(User $actor, LearningPath $path): array
    {
        $this->platform($actor);
        $path->load('courseEntries.course.currentPublishedVersion');

        return [
            'path' => $this->projection($path, true),
            'course_options' => Course::query()->with(['currentPublishedVersion:id,title', 'currentDraftVersion:id,title'])->orderBy('code')->get()->map(fn (Course $course): array => [
                'id' => $course->id, 'code' => $course->code,
                'title' => $course->currentPublishedVersion()->value('title') ?? $course->currentDraftVersion()->value('title') ?? $course->code,
                'retired' => $course->retired_at !== null, 'published' => $course->current_published_version_id !== null,
            ])->all(),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function activeForTenant(User $actor): array
    {
        abort_unless($actor->is_active && ! $actor->trashed() && $actor->role === UserRole::TenantAdmin, 403);

        return LearningPath::query()->where('status', LearningPathStatus::Active)->with('courseEntries.course.currentPublishedVersion')->orderBy('name')->get()
            ->filter(fn (LearningPath $path): bool => $path->courseEntries->isNotEmpty()
                && $path->courseEntries->every(fn ($entry): bool => $entry->course?->currentPublishedVersion !== null))
            ->map(fn (LearningPath $path): array => $this->projection($path, false))->values()->all();
    }

    /** @return array<string, mixed> */
    private function projection(LearningPath $path, bool $includeReadiness): array
    {
        $courses = $path->courseEntries->map(fn ($entry): array => [
            'course_id' => $entry->course_id, 'position' => $entry->position, 'is_required' => $entry->is_required,
            'code' => $entry->course->code, 'title' => $entry->course->currentPublishedVersion()->value('title') ?? $entry->course->code,
            'retired' => $entry->course->retired_at !== null, 'published' => $entry->course->current_published_version_id !== null,
        ])->all();

        return [
            'id' => $path->id, 'code' => $path->code, 'name' => $path->name, 'description' => $path->description,
            'status' => $path->status->value, 'courses' => $courses,
            ...($includeReadiness ? ['readiness_blockers' => $this->service->readinessBlockers($path)] : []),
        ];
    }

    private function platform(User $actor): void
    {
        abort_unless($actor->is_active && ! $actor->trashed() && $actor->role === UserRole::SuperAdmin, 403);
    }
}
