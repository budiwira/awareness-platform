<?php

namespace App\Services;

use App\Models\CaseStudy;
use App\Models\Course;
use App\Models\CourseContentImport;
use App\Models\CourseModule;
use App\Models\LearningItem;
use App\Models\User;
use App\Support\Audit\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class LegacyCaseStudyCloneService
{
    public function __construct(
        private readonly CourseAuthoringService $authoring,
        private readonly CourseCaseStudyAuthoringService $caseStudies,
    ) {}

    public function clone(User $actor, CaseStudy $source, Course $targetCourse, int $targetModuleId): LearningItem
    {
        Gate::forUser($actor)->authorize('update', $targetCourse);

        return DB::transaction(function () use ($actor, $source, $targetCourse, $targetModuleId): LearningItem {
            $lockedCourse = Course::query()->lockForUpdate()->findOrFail($targetCourse->id);
            $version = $this->authoring->currentDraft($actor, $lockedCourse, null, true);
            $module = CourseModule::query()
                ->whereKey($targetModuleId)
                ->where('course_version_id', $version->id)
                ->lockForUpdate()
                ->firstOrFail();
            $source = CaseStudy::query()->whereKey($source->id)->sharedLock()->firstOrFail();
            $source->load(['scenes' => fn ($query) => $query->orderBy('order')]);
            $definition = $this->validatedDefinition($source);

            if (CourseContentImport::query()
                ->where('source_type', 'legacy_case_study')
                ->where('source_id', $source->id)
                ->where('target_course_version_id', $version->id)
                ->exists()) {
                throw ValidationException::withMessages([
                    'source_case_study_id' => 'Case Study legacy ini sudah pernah di-clone ke versi Course target.',
                ]);
            }

            $position = ((int) LearningItem::query()->where('course_module_id', $module->id)->max('position')) + 1;
            $item = LearningItem::query()->forceCreate([
                'course_module_id' => $module->id,
                'type' => 'case_study',
                'title' => $definition['title'],
                'position' => $position,
                'is_required' => true,
                'estimated_duration_seconds' => $definition['duration_minutes'] * 60,
            ]);
            $this->caseStudies->createSubtype($version, $item, [
                'instructions' => $definition['description'],
                'scenes' => $definition['scenes'],
            ]);

            $checksum = hash('sha256', json_encode($definition, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            CourseContentImport::query()->forceCreate([
                'source_type' => 'legacy_case_study',
                'source_id' => $source->id,
                'target_course_version_id' => $version->id,
                'target_learning_item_id' => $item->id,
                'imported_by' => $actor->id,
                'imported_at' => now(),
                'source_checksum' => $checksum,
            ]);

            Audit::logAs($actor, 'legacy.case_study_cloned', $item, [
                'legacy_case_study_id' => $source->id,
                'target_course_id' => $lockedCourse->id,
                'target_course_version_id' => $version->id,
                'target_learning_item_id' => $item->id,
                'actor_user_id' => $actor->id,
                'source_checksum' => $checksum,
            ]);

            return $item->fresh('caseStudyContent.scenes.options');
        });
    }

    /** @return array{title: string, description: ?string, duration_minutes: int, scenes: list<array{situation: string, options: list<array{option_text: string, quality: string, feedback: string}>}>} */
    private function validatedDefinition(CaseStudy $source): array
    {
        $errors = [];
        $title = trim((string) $source->title);
        $description = $source->description === null ? null : trim((string) $source->description);
        if ($title === '') {
            $errors['source_case_study_id'][] = 'Judul Case Study legacy kosong.';
        }
        if ($source->description !== null && $description === '') {
            $errors['source_case_study_id'][] = 'Deskripsi Case Study legacy harus null atau berisi teks.';
        }
        if ((int) $source->duration_minutes <= 0) {
            $errors['source_case_study_id'][] = 'Durasi Case Study legacy wajib lebih dari nol.';
        }
        if ($source->scenes->isEmpty()) {
            $errors['source_case_study_id'][] = 'Case Study legacy tidak memiliki adegan.';
        }
        if ($source->scenes->isNotEmpty() && $source->scenes->pluck('order')->map(fn ($value): int => (int) $value)->all() !== range(1, $source->scenes->count())) {
            $errors['source_case_study_id'][] = 'Urutan adegan Case Study legacy tidak berurutan mulai dari 1.';
        }

        $scenes = [];
        foreach ($source->scenes as $scene) {
            $situation = trim((string) $scene->situation);
            $options = is_array($scene->options) ? $scene->options : [];
            if ($situation === '') {
                $errors['source_case_study_id'][] = "Situasi adegan {$scene->id} kosong.";
            }
            if (count($options) < 2 || count($options) > 4) {
                $errors['source_case_study_id'][] = "Adegan {$scene->id} harus memiliki 2 sampai 4 opsi.";
            }

            $mappedOptions = [];
            $bestCount = 0;
            $nonBestCount = 0;
            foreach ($options as $index => $option) {
                $text = trim((string) ($option['text'] ?? ''));
                $quality = (string) ($option['quality'] ?? '');
                $feedback = trim((string) ($option['feedback'] ?? ''));
                if ($text === '' || mb_strlen($text) > 255) {
                    $errors['source_case_study_id'][] = 'Teks opsi '.($index + 1)." pada adegan {$scene->id} kosong atau terlalu panjang.";
                }
                if (! in_array($quality, ['best', 'acceptable', 'poor'], true)) {
                    $errors['source_case_study_id'][] = 'Kualitas opsi '.($index + 1)." pada adegan {$scene->id} tidak valid.";
                }
                if ($feedback === '' || mb_strlen($feedback) > 1000) {
                    $errors['source_case_study_id'][] = 'Umpan balik opsi '.($index + 1)." pada adegan {$scene->id} kosong atau terlalu panjang.";
                }
                $bestCount += $quality === 'best' ? 1 : 0;
                $nonBestCount += in_array($quality, ['acceptable', 'poor'], true) ? 1 : 0;
                $mappedOptions[] = ['option_text' => $text, 'quality' => $quality, 'feedback' => $feedback];
            }
            if ($bestCount !== 1 || $nonBestCount < 1) {
                $errors['source_case_study_id'][] = "Adegan {$scene->id} wajib memiliki tepat satu best dan sedikitnya satu non-best.";
            }
            $scenes[] = ['situation' => $situation, 'options' => $mappedOptions];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'title' => $title,
            'description' => $description,
            'duration_minutes' => (int) $source->duration_minutes,
            'scenes' => $scenes,
        ];
    }
}
