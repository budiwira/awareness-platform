<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\AwarenessAudience;
use App\Models\AwarenessTopic;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\User;
use App\Support\Audit\Audit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AwarenessTaxonomyService
{
    /** @return array<string, mixed> */
    public function catalog(User $actor, ?string $search = null, ?string $status = null): array
    {
        Gate::forUser($actor)->authorize('viewAny', Course::class);

        return [
            'topics' => $this->catalogRows(AwarenessTopic::query(), $search, $status),
            'audiences' => $this->catalogRows(AwarenessAudience::query(), $search, $status),
        ];
    }

    /** @return array<string, mixed> */
    public function choices(User $actor, Course $course, CourseVersion $version): array
    {
        Gate::forUser($actor)->authorize('view', $course);
        abort_unless($version->course_id === $course->id, 404);

        $version->loadMissing(['awarenessTopics:id,code,name,description,is_active', 'awarenessAudiences:id,code,name,description,is_active']);

        return [
            'topics' => AwarenessTopic::query()->where(fn ($query) => $query->where('is_active', true)->orWhereIn('id', $version->awarenessTopics->pluck('id')))->orderBy('name')->get(['id', 'code', 'name', 'description', 'is_active'])->all(),
            'audiences' => AwarenessAudience::query()->where(fn ($query) => $query->where('is_active', true)->orWhereIn('id', $version->awarenessAudiences->pluck('id')))->orderBy('name')->get(['id', 'code', 'name', 'description', 'is_active'])->all(),
            'selected_topic_ids' => $version->awarenessTopics->pluck('id')->all(),
            'selected_audience_ids' => $version->awarenessAudiences->pluck('id')->all(),
            'selected_topics' => $version->awarenessTopics->map(fn (AwarenessTopic $topic): array => $this->projection($topic))->all(),
            'selected_audiences' => $version->awarenessAudiences->map(fn (AwarenessAudience $audience): array => $this->projection($audience))->all(),
        ];
    }

    /** @param array{code: string, name: string, description?: ?string} $attributes */
    public function createTopic(User $actor, array $attributes): AwarenessTopic
    {
        return $this->create($actor, new AwarenessTopic, 'awareness_topic', $attributes);
    }

    /** @param array{code: string, name: string, description?: ?string} $attributes */
    public function createAudience(User $actor, array $attributes): AwarenessAudience
    {
        return $this->create($actor, new AwarenessAudience, 'awareness_audience', $attributes);
    }

    /** @param array{name: string, description?: ?string} $attributes */
    public function updateTopic(User $actor, AwarenessTopic $topic, array $attributes): AwarenessTopic
    {
        return $this->update($actor, $topic, 'awareness_topic', $attributes);
    }

    /** @param array{name: string, description?: ?string} $attributes */
    public function updateAudience(User $actor, AwarenessAudience $audience, array $attributes): AwarenessAudience
    {
        return $this->update($actor, $audience, 'awareness_audience', $attributes);
    }

    public function setTopicActive(User $actor, AwarenessTopic $topic, bool $active): AwarenessTopic
    {
        return $this->setActive($actor, $topic, 'awareness_topic', $active);
    }

    public function setAudienceActive(User $actor, AwarenessAudience $audience, bool $active): AwarenessAudience
    {
        return $this->setActive($actor, $audience, 'awareness_audience', $active);
    }

    /** @param list<int> $topicIds @param list<int> $audienceIds */
    public function syncVersion(User $actor, Course $course, int $versionId, array $topicIds, array $audienceIds): CourseVersion
    {
        $this->authorize($actor);

        return DB::transaction(function () use ($actor, $course, $versionId, $topicIds, $audienceIds): CourseVersion {
            app(CourseLifecycleLock::class)->lock((int) $course->id);
            $lockedCourse = Course::query()->whereKey($course->id)->lockForUpdate()->firstOrFail();
            abort_if($lockedCourse->retired_at !== null, 422, 'Course retired tidak dapat diubah.');
            $version = CourseVersion::query()
                ->whereKey($versionId)
                ->where('course_id', $lockedCourse->id)
                ->where('state', 'draft')
                ->whereKey($lockedCourse->current_draft_version_id)
                ->lockForUpdate()
                ->firstOrFail();

            $topicIds = $this->activeIds(AwarenessTopic::class, $topicIds, 'topic_ids');
            $audienceIds = $this->activeIds(AwarenessAudience::class, $audienceIds, 'audience_ids');
            $before = [
                'topic_ids' => $version->awarenessTopics()->orderBy('awareness_topics.id')->pluck('awareness_topics.id')->all(),
                'audience_ids' => $version->awarenessAudiences()->orderBy('awareness_audiences.id')->pluck('awareness_audiences.id')->all(),
            ];
            $version->awarenessTopics()->sync($topicIds);
            $version->awarenessAudiences()->sync($audienceIds);
            $after = ['topic_ids' => $topicIds, 'audience_ids' => $audienceIds];

            if ($before !== $after) {
                Audit::logAs($actor, 'course.awareness_taxonomy_updated', $version, [
                    'course_id' => $lockedCourse->id,
                    'course_version_id' => $version->id,
                    'before' => $before,
                    'after' => $after,
                ]);
            }

            return $version->fresh(['awarenessTopics', 'awarenessAudiences']);
        }, 3);
    }

    /**
     * @param  class-string<AwarenessTopic|AwarenessAudience>  $modelClass
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function activeIds(string $modelClass, array $ids, string $field): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $found = $modelClass::query()->whereIn('id', $ids)->where('is_active', true)->orderBy('id')->pluck('id')->all();
        sort($ids);
        if ($found !== $ids) {
            throw ValidationException::withMessages([$field => 'Pilihan hanya boleh menggunakan katalog aktif yang tersedia.']);
        }

        return $ids;
    }

    /** @param array<string, mixed> $attributes */
    private function create(User $actor, AwarenessTopic|AwarenessAudience $model, string $prefix, array $attributes): AwarenessTopic|AwarenessAudience
    {
        $this->authorize($actor);
        $table = $model->getTable();
        $validated = Validator::make($attributes, [
            'code' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique($table, 'code')],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
        ])->validate();
        $entry = $model->newQuery()->create([...$validated, 'is_active' => true]);
        Audit::logAs($actor, $prefix.'.created', $entry, ['code' => $entry->code, 'name' => $entry->name]);

        return $entry;
    }

    /** @param array<string, mixed> $attributes */
    private function update(User $actor, AwarenessTopic|AwarenessAudience $entry, string $prefix, array $attributes): AwarenessTopic|AwarenessAudience
    {
        $this->authorize($actor);
        $validated = Validator::make($attributes, ['name' => ['required', 'string', 'max:255'], 'description' => ['nullable', 'string']])->validate();
        $before = $entry->only(['name', 'description']);
        $entry->update($validated);
        Audit::logAs($actor, $prefix.'.updated', $entry, ['code' => $entry->code, 'before' => $before, 'after' => $entry->only(['name', 'description'])]);

        return $entry->fresh();
    }

    private function setActive(User $actor, AwarenessTopic|AwarenessAudience $entry, string $prefix, bool $active): AwarenessTopic|AwarenessAudience
    {
        $this->authorize($actor);
        if ((bool) $entry->is_active === $active) {
            return $entry;
        }
        $entry->update(['is_active' => $active]);
        Audit::logAs($actor, $prefix.'.'.($active ? 'reactivated' : 'deactivated'), $entry, ['code' => $entry->code]);

        return $entry->fresh();
    }

    private function authorize(User $actor): void
    {
        abort_unless($actor->is_active && ! $actor->trashed() && $actor->role === UserRole::SuperAdmin, 403);
    }

    /**
     * @param  Builder<AwarenessTopic>|Builder<AwarenessAudience>  $query
     * @return list<array<string, mixed>>
     */
    private function catalogRows(Builder $query, ?string $search, ?string $status): array
    {
        if ($search !== null && trim($search) !== '') {
            $term = trim($search);
            $query->where(fn ($builder) => $builder->where('name', 'ilike', '%'.$term.'%')->orWhere('code', 'ilike', '%'.$term.'%'));
        }
        if ($status === 'active') {
            $query->where('is_active', true);
        } elseif ($status === 'inactive') {
            $query->where('is_active', false);
        }

        return $query->orderByDesc('is_active')->orderBy('name')->get()->map(fn (AwarenessTopic|AwarenessAudience $entry): array => $this->projection($entry))->all();
    }

    /** @return array<string, mixed> */
    private function projection(AwarenessTopic|AwarenessAudience $entry): array
    {
        return ['id' => $entry->id, 'code' => $entry->code, 'name' => $entry->name, 'description' => $entry->description, 'is_active' => (bool) $entry->is_active];
    }
}
