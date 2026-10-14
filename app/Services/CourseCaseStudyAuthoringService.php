<?php

namespace App\Services;

use App\Models\Course;
use App\Models\CourseCaseStudyContent;
use App\Models\CourseCaseStudyOption;
use App\Models\CourseCaseStudyScene;
use App\Models\CourseModule;
use App\Models\CourseVersion;
use App\Models\LearningItem;
use App\Models\User;
use App\Support\Audit\Audit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CourseCaseStudyAuthoringService
{
    public function __construct(private readonly CourseAuthoringService $authoring) {}

    /**
     * Called only by CourseAuthoringService inside its locked draft transaction.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function createSubtype(CourseVersion $version, LearningItem $item, array $attributes): CourseCaseStudyContent
    {
        if ($version->state !== 'draft' || $item->type !== 'case_study') {
            throw ValidationException::withMessages(['version_id' => 'Case Study hanya dapat dibuat pada versi Course draf.']);
        }

        $validated = Validator::make($attributes, [
            'instructions' => ['nullable', 'string', 'max:10000', function (string $attribute, mixed $value, \Closure $fail): void {
                if ($value !== null && trim((string) $value) === '') {
                    $fail('Instruksi harus null atau berisi teks.');
                }
            }],
            'scenes' => ['sometimes', 'array', 'min:1'],
        ])->validate();
        $instructions = $this->nullableTrimmed($validated['instructions'] ?? null);
        $content = CourseCaseStudyContent::query()->forceCreate([
            'learning_item_id' => $item->id,
            'instructions' => $instructions,
        ]);

        $scenes = $validated['scenes'] ?? [];
        foreach ($scenes as $index => $scene) {
            $this->createSceneGraph($item->id, $index + 1, $scene);
        }

        return $content;
    }

    /** @param array<string, mixed> $attributes */
    public function updateContent(User $actor, Course $course, int $moduleId, int $itemId, array $attributes): LearningItem
    {
        return DB::transaction(function () use ($actor, $course, $moduleId, $itemId, $attributes): LearningItem {
            [$version, $module, $item] = $this->authoring->draftItem($actor, $course, $moduleId, $itemId, 'case_study');
            $validated = Validator::make($attributes, $this->commonRules())->validate();
            $item->fill([
                'title' => trim($validated['title']),
                'is_required' => (bool) $validated['is_required'],
                'estimated_duration_seconds' => $validated['estimated_duration_seconds'],
            ])->save();
            CourseCaseStudyContent::query()->whereKey($item->id)->firstOrFail()->update([
                'instructions' => $this->nullableTrimmed($validated['instructions'] ?? null),
            ]);
            $this->audit($actor, 'course.case_study_updated', $course, $version, $item, ['course_module_id' => $module->id]);

            return $item->fresh();
        });
    }

    /** @param array<string, mixed> $attributes */
    public function createScene(User $actor, Course $course, int $moduleId, int $itemId, array $attributes): CourseCaseStudyScene
    {
        return DB::transaction(function () use ($actor, $course, $moduleId, $itemId, $attributes): CourseCaseStudyScene {
            [$version, , $item] = $this->authoring->draftItem($actor, $course, $moduleId, $itemId, 'case_study');
            $validated = Validator::make($attributes, $this->sceneGraphRules())->validate();
            $position = ((int) CourseCaseStudyScene::query()->where('learning_item_id', $item->id)->max('position')) + 1;
            $scene = $this->createSceneGraph($item->id, $position, $validated);
            $this->audit($actor, 'course.case_study_scene_created', $course, $version, $item, ['scene_id' => $scene->id]);

            return $scene->load('options');
        });
    }

    /** @param array{situation: string} $attributes */
    public function updateScene(User $actor, Course $course, int $moduleId, int $itemId, int $sceneId, array $attributes): CourseCaseStudyScene
    {
        return DB::transaction(function () use ($actor, $course, $moduleId, $itemId, $sceneId, $attributes): CourseCaseStudyScene {
            [$version, , $item, $scene] = $this->draftScene($actor, $course, $moduleId, $itemId, $sceneId);
            $validated = Validator::make($attributes, ['situation' => ['required', 'string', 'max:5000']])->validate();
            $scene->update(['situation' => trim($validated['situation'])]);
            $this->audit($actor, 'course.case_study_scene_updated', $course, $version, $item, ['scene_id' => $scene->id]);

            return $scene->fresh('options');
        });
    }

    public function deleteScene(User $actor, Course $course, int $moduleId, int $itemId, int $sceneId): void
    {
        DB::transaction(function () use ($actor, $course, $moduleId, $itemId, $sceneId): void {
            [$version, , $item, $scene] = $this->draftScene($actor, $course, $moduleId, $itemId, $sceneId);
            $position = $scene->position;
            $scene->delete();
            CourseCaseStudyScene::query()->where('learning_item_id', $item->id)->where('position', '>', $position)->orderBy('position')->decrement('position');
            $this->audit($actor, 'course.case_study_scene_deleted', $course, $version, $item, ['scene_id' => $sceneId]);
        });
    }

    /** @param list<int> $sceneIds */
    public function reorderScenes(User $actor, Course $course, int $moduleId, int $itemId, array $sceneIds): void
    {
        DB::transaction(function () use ($actor, $course, $moduleId, $itemId, $sceneIds): void {
            [$version, , $item] = $this->authoring->draftItem($actor, $course, $moduleId, $itemId, 'case_study');
            $scenes = CourseCaseStudyScene::query()->where('learning_item_id', $item->id)->orderBy('position')->lockForUpdate()->get();
            $this->assertCompleteMembership($sceneIds, $scenes->modelKeys(), 'scene_ids');
            $this->applyPositions(CourseCaseStudyScene::class, $sceneIds, (int) $scenes->max('position'));
            $this->audit($actor, 'course.case_study_reordered', $course, $version, $item, ['scene_ids' => $sceneIds]);
        });
    }

    /** @param array<string, mixed> $attributes */
    public function createOption(User $actor, Course $course, int $moduleId, int $itemId, int $sceneId, array $attributes): CourseCaseStudyOption
    {
        return DB::transaction(function () use ($actor, $course, $moduleId, $itemId, $sceneId, $attributes): CourseCaseStudyOption {
            [$version, , $item, $scene] = $this->draftScene($actor, $course, $moduleId, $itemId, $sceneId);
            $validated = Validator::make($attributes, $this->optionRules())->validate();
            $options = $scene->options()->lockForUpdate()->get();
            if ($options->count() >= 4) {
                throw ValidationException::withMessages(['option' => 'Satu adegan hanya boleh memiliki 2 sampai 4 opsi.']);
            }
            $this->assertGraphQualities([...$options->pluck('quality')->all(), $validated['quality']]);
            $option = CourseCaseStudyOption::query()->forceCreate([
                'scene_id' => $scene->id,
                'position' => $options->count() + 1,
                'option_text' => trim($validated['option_text']),
                'quality' => $validated['quality'],
                'feedback' => trim($validated['feedback']),
            ]);
            $this->audit($actor, 'course.case_study_scene_updated', $course, $version, $item, ['scene_id' => $scene->id]);

            return $option;
        });
    }

    /** @param array<string, mixed> $attributes */
    public function updateOption(User $actor, Course $course, int $moduleId, int $itemId, int $sceneId, int $optionId, array $attributes): CourseCaseStudyOption
    {
        return DB::transaction(function () use ($actor, $course, $moduleId, $itemId, $sceneId, $optionId, $attributes): CourseCaseStudyOption {
            [$version, , $item, $scene] = $this->draftScene($actor, $course, $moduleId, $itemId, $sceneId);
            $validated = Validator::make($attributes, $this->optionRules())->validate();
            $options = $scene->options()->lockForUpdate()->get();
            $option = $options->firstWhere('id', $optionId);
            abort_unless($option instanceof CourseCaseStudyOption, 404);
            $qualities = $options->map(fn (CourseCaseStudyOption $candidate): string => $candidate->id === $optionId ? $validated['quality'] : $candidate->quality)->all();
            $this->assertGraphQualities($qualities);
            $option->update([
                'option_text' => trim($validated['option_text']),
                'quality' => $validated['quality'],
                'feedback' => trim($validated['feedback']),
            ]);
            $this->audit($actor, 'course.case_study_scene_updated', $course, $version, $item, ['scene_id' => $scene->id]);

            return $option->fresh();
        });
    }

    public function deleteOption(User $actor, Course $course, int $moduleId, int $itemId, int $sceneId, int $optionId): void
    {
        DB::transaction(function () use ($actor, $course, $moduleId, $itemId, $sceneId, $optionId): void {
            [$version, , $item, $scene] = $this->draftScene($actor, $course, $moduleId, $itemId, $sceneId);
            $options = $scene->options()->lockForUpdate()->get();
            $option = $options->firstWhere('id', $optionId);
            abort_unless($option instanceof CourseCaseStudyOption, 404);
            $remaining = $options->reject(fn (CourseCaseStudyOption $candidate): bool => $candidate->id === $optionId);
            if ($remaining->count() < 2) {
                throw ValidationException::withMessages(['option' => 'Adegan wajib menyisakan sedikitnya 2 opsi.']);
            }
            $this->assertGraphQualities($remaining->pluck('quality')->all());
            $position = $option->position;
            $option->delete();
            CourseCaseStudyOption::query()->where('scene_id', $scene->id)->where('position', '>', $position)->orderBy('position')->decrement('position');
            $this->audit($actor, 'course.case_study_scene_updated', $course, $version, $item, ['scene_id' => $scene->id]);
        });
    }

    /** @param list<int> $optionIds */
    public function reorderOptions(User $actor, Course $course, int $moduleId, int $itemId, int $sceneId, array $optionIds): void
    {
        DB::transaction(function () use ($actor, $course, $moduleId, $itemId, $sceneId, $optionIds): void {
            [$version, , $item, $scene] = $this->draftScene($actor, $course, $moduleId, $itemId, $sceneId);
            $options = $scene->options()->lockForUpdate()->get();
            $this->assertCompleteMembership($optionIds, $options->modelKeys(), 'option_ids');
            $this->applyPositions(CourseCaseStudyOption::class, $optionIds, (int) $options->max('position'));
            $this->audit($actor, 'course.case_study_reordered', $course, $version, $item, ['scene_id' => $scene->id, 'option_ids' => $optionIds]);
        });
    }

    /** @param array<int, string> $qualities */
    public function changeOptionQualities(User $actor, Course $course, int $moduleId, int $itemId, int $sceneId, array $qualities): void
    {
        DB::transaction(function () use ($actor, $course, $moduleId, $itemId, $sceneId, $qualities): void {
            [$version, , $item, $scene] = $this->draftScene($actor, $course, $moduleId, $itemId, $sceneId);
            $options = $scene->options()->lockForUpdate()->get();
            $ids = array_map('intval', array_keys($qualities));
            $this->assertCompleteMembership($ids, $options->modelKeys(), 'qualities');
            foreach ($qualities as $quality) {
                if (! in_array($quality, ['best', 'acceptable', 'poor'], true)) {
                    throw ValidationException::withMessages(['qualities' => 'Kualitas opsi tidak valid.']);
                }
            }
            $this->assertGraphQualities(array_values($qualities));
            foreach ($qualities as $optionId => $quality) {
                CourseCaseStudyOption::query()->whereKey((int) $optionId)->where('scene_id', $scene->id)->update(['quality' => $quality]);
            }
            $this->audit($actor, 'course.case_study_scene_updated', $course, $version, $item, ['scene_id' => $scene->id]);
        });
    }

    /** @return array{0: CourseVersion, 1: CourseModule, 2: LearningItem, 3: CourseCaseStudyScene} */
    private function draftScene(User $actor, Course $course, int $moduleId, int $itemId, int $sceneId): array
    {
        [$version, $module, $item] = $this->authoring->draftItem($actor, $course, $moduleId, $itemId, 'case_study');
        $scene = CourseCaseStudyScene::query()->whereKey($sceneId)->where('learning_item_id', $item->id)->lockForUpdate()->firstOrFail();

        return [$version, $module, $item, $scene];
    }

    /** @param array<string, mixed> $scene */
    private function createSceneGraph(int $itemId, int $position, array $scene): CourseCaseStudyScene
    {
        $validated = Validator::make($scene, $this->sceneGraphRules())->validate();
        $this->assertGraphQualities(array_column($validated['options'], 'quality'));
        $created = CourseCaseStudyScene::query()->forceCreate([
            'learning_item_id' => $itemId,
            'position' => $position,
            'situation' => trim($validated['situation']),
        ]);
        foreach ($validated['options'] as $index => $option) {
            CourseCaseStudyOption::query()->forceCreate([
                'scene_id' => $created->id,
                'position' => $index + 1,
                'option_text' => trim($option['option_text']),
                'quality' => $option['quality'],
                'feedback' => trim($option['feedback']),
            ]);
        }

        return $created;
    }

    /** @return array<string, mixed> */
    private function commonRules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'is_required' => ['required', 'boolean'],
            'estimated_duration_seconds' => ['required', 'integer', 'min:1'],
            'instructions' => ['nullable', 'string', 'max:10000', function (string $attribute, mixed $value, \Closure $fail): void {
                if ($value !== null && trim((string) $value) === '') {
                    $fail('Instruksi harus null atau berisi teks.');
                }
            }],
        ];
    }

    /** @return array<string, mixed> */
    private function sceneGraphRules(): array
    {
        return [
            'situation' => ['required', 'string', 'max:5000'],
            'options' => ['required', 'array', 'between:2,4'],
            'options.*.option_text' => ['required', 'string', 'max:255'],
            'options.*.quality' => ['required', Rule::in(['best', 'acceptable', 'poor'])],
            'options.*.feedback' => ['required', 'string', 'max:1000'],
        ];
    }

    /** @return array<string, mixed> */
    private function optionRules(): array
    {
        return [
            'option_text' => ['required', 'string', 'max:255'],
            'quality' => ['required', Rule::in(['best', 'acceptable', 'poor'])],
            'feedback' => ['required', 'string', 'max:1000'],
        ];
    }

    /** @param list<string> $qualities */
    private function assertGraphQualities(array $qualities): void
    {
        if (count($qualities) < 2 || count($qualities) > 4 || count(array_filter($qualities, fn (string $quality): bool => $quality === 'best')) !== 1 || count(array_filter($qualities, fn (string $quality): bool => $quality !== 'best')) < 1) {
            throw ValidationException::withMessages(['options' => 'Setiap adegan wajib memiliki 2 sampai 4 opsi, tepat satu best, dan sedikitnya satu non-best.']);
        }
    }

    /** @param list<int> $supplied @param list<int> $expected */
    private function assertCompleteMembership(array $supplied, array $expected, string $field): void
    {
        sort($supplied);
        sort($expected);
        if ($supplied !== $expected || count($supplied) !== count(array_unique($supplied))) {
            throw ValidationException::withMessages([$field => 'Urutan harus memuat setiap ID milik induk tepat satu kali.']);
        }
    }

    /** @param class-string<Model> $model @param list<int> $ids */
    private function applyPositions(string $model, array $ids, int $maximum): void
    {
        $temporary = $maximum + count($ids) + 1;
        foreach ($ids as $index => $id) {
            $model::query()->whereKey($id)->update(['position' => $temporary + $index]);
        }
        foreach ($ids as $index => $id) {
            $model::query()->whereKey($id)->update(['position' => $index + 1]);
        }
    }

    private function nullableTrimmed(mixed $value): ?string
    {
        return $value === null ? null : trim((string) $value);
    }

    /** @param array<string, mixed> $metadata */
    private function audit(User $actor, string $action, Course $course, CourseVersion $version, LearningItem $item, array $metadata = []): void
    {
        Audit::logAs($actor, $action, $item, [
            'course_id' => $course->id,
            'course_version_id' => $version->id,
            'learning_item_id' => $item->id,
            ...$metadata,
        ]);
    }
}
