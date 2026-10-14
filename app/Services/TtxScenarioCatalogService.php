<?php

namespace App\Services;

use App\Domain\Tabletop\ExerciseCapabilityCatalog;
use App\Models\TtxExercise;
use App\Models\TtxScenarioRevision;
use App\Models\TtxScenarioRevisionInject;
use App\Models\TtxScenarioTemplate;
use App\Models\User;
use App\Support\Audit\Audit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TtxScenarioCatalogService
{
    /** @param array<string, mixed> $data */
    public function createScenario(User $actor, array $data): TtxScenarioTemplate
    {
        $this->authorizePlatformAuthor($actor);

        return DB::transaction(function () use ($actor, $data): TtxScenarioTemplate {
            $template = TtxScenarioTemplate::create([...$data, 'status' => 'draft', 'next_revision_number' => 2]);
            $revision = $template->revisions()->create([
                ...$data,
                'revision_number' => 1,
                'status' => 'draft',
                'created_by' => $actor->id,
            ]);
            $template->update(['current_draft_revision_id' => $revision->id]);
            Audit::log('ttx.scenario.created', $template, $this->auditIdentifiers($template, $revision));

            return $template->fresh(['currentDraftRevision.injects', 'currentPublishedRevision']);
        });
    }

    /** @param array<string, mixed> $data */
    public function updateDraft(User $actor, TtxScenarioTemplate $template, array $data): TtxScenarioRevision
    {
        $this->authorizePlatformAuthor($actor);

        return DB::transaction(function () use ($actor, $template, $data): TtxScenarioRevision {
            $locked = TtxScenarioTemplate::query()->lockForUpdate()->findOrFail($template->id);
            abort_if($locked->status === 'archived', 422, 'Skenario arsip tidak dapat diubah.');
            $draft = $this->lockedCurrentDraft($locked);
            $draft->fill($data);
            $changedFields = array_keys($draft->getDirty());
            if ($changedFields === []) {
                return $draft->fresh();
            }
            $draft->save();
            $this->syncTemplateMirror($locked, $draft);
            Audit::logAs($actor, 'ttx.scenario.updated', $locked, [
                ...$this->auditIdentifiers($locked, $draft),
                'changed_fields' => $changedFields,
            ]);

            return $draft->fresh();
        });
    }

    public function createDraft(User $actor, TtxScenarioTemplate $template): TtxScenarioRevision
    {
        $this->authorizePlatformAuthor($actor);

        return DB::transaction(function () use ($actor, $template): TtxScenarioRevision {
            $locked = TtxScenarioTemplate::query()->lockForUpdate()->findOrFail($template->id);
            abort_if($locked->status === 'archived', 422, 'Skenario arsip tidak dapat memiliki draft baru.');
            if ($locked->current_draft_revision_id !== null) {
                return $this->lockedCurrentDraft($locked);
            }

            $source = null;
            if ($locked->current_published_revision_id !== null) {
                $source = TtxScenarioRevision::query()->with('injects')->findOrFail($locked->current_published_revision_id);
            }
            $number = $locked->next_revision_number;
            $content = [
                'title' => $locked->title,
                'scenario' => null,
                'objectives' => null,
                'scope' => null,
                'capability_codes' => [],
            ];
            if ($source !== null) {
                $content = [
                    'title' => $source->title,
                    'scenario' => $source->scenario,
                    'objectives' => $source->objectives,
                    'scope' => $source->scope,
                    'capability_codes' => ExerciseCapabilityCatalog::normalize($source->capability_codes),
                ];
            }
            $revision = $locked->revisions()->create([
                ...$content,
                'revision_number' => $number,
                'status' => 'draft',
                'created_by' => $actor->id,
            ]);
            if ($source !== null) {
                foreach ($source->injects as $inject) {
                    $revision->injects()->create([
                        'order' => $inject->order,
                        'title' => $inject->title,
                        'description' => $inject->description,
                        'capability_codes' => ExerciseCapabilityCatalog::normalize($inject->capability_codes),
                        'status' => $inject->status,
                    ]);
                }
            }
            $locked->update(['next_revision_number' => $number + 1, 'current_draft_revision_id' => $revision->id]);
            $this->syncTemplateMirror($locked, $revision);
            Audit::log('ttx.scenario.draft_created', $locked, $this->auditIdentifiers($locked, $revision));

            return $revision->fresh('injects');
        });
    }

    public function discardDraft(User $actor, TtxScenarioTemplate $template, int $revisionId): void
    {
        $this->authorizePlatformAuthor($actor);
        DB::transaction(function () use ($template, $revisionId): void {
            $locked = TtxScenarioTemplate::query()->lockForUpdate()->findOrFail($template->id);
            abort_if($locked->status === 'archived', 422, 'Skenario arsip tidak dapat diubah.');
            abort_unless($locked->current_draft_revision_id === $revisionId, 409, 'Draft ini tidak lagi menjadi draft aktif.');
            $draft = $this->lockedCurrentDraft($locked);
            $identifiers = $this->auditIdentifiers($locked, $draft);
            $published = $locked->current_published_revision_id === null
                ? null
                : TtxScenarioRevision::query()->findOrFail($locked->current_published_revision_id);
            $locked->update(['current_draft_revision_id' => null]);
            $draft->delete();
            if ($published) {
                $this->syncTemplateMirror($locked, $published);
            } else {
                $locked->update(['scenario' => null, 'objectives' => null, 'scope' => null, 'capability_codes' => []]);
            }
            Audit::log('ttx.scenario.draft_discarded', $locked, $identifiers);
        });
    }

    public function publish(User $actor, TtxScenarioTemplate $template, int $revisionId): TtxScenarioRevision
    {
        $this->authorizePlatformAuthor($actor);

        return DB::transaction(function () use ($template, $revisionId): TtxScenarioRevision {
            $locked = TtxScenarioTemplate::query()->lockForUpdate()->findOrFail($template->id);
            abort_if($locked->status === 'archived', 422, 'Skenario arsip tidak dapat diterbitkan.');
            if ($locked->current_published_revision_id === $revisionId && $locked->current_draft_revision_id === null) {
                return TtxScenarioRevision::query()->findOrFail($revisionId);
            }
            abort_unless($locked->current_draft_revision_id === $revisionId, 409, 'Draft berubah atau sudah diterbitkan. Muat ulang halaman.');
            $draft = $this->lockedCurrentDraft($locked)->load('injects');
            $this->assertPublishable($draft);
            $draft->update(['status' => 'published', 'published_at' => now()]);
            $locked->update([
                'status' => 'published',
                'current_published_revision_id' => $draft->id,
                'current_draft_revision_id' => null,
            ]);
            $this->syncTemplateMirror($locked, $draft);
            Audit::log('ttx.scenario.published', $locked, $this->auditIdentifiers($locked, $draft));

            return $draft->fresh('injects');
        });
    }

    public function archive(User $actor, TtxScenarioTemplate $template): void
    {
        $this->authorizePlatformAuthor($actor);
        DB::transaction(function () use ($template): void {
            $locked = TtxScenarioTemplate::query()->lockForUpdate()->findOrFail($template->id);
            abort_if($locked->status === 'archived', 422, 'Skenario sudah diarsipkan.');
            $locked->update(['status' => 'archived']);
            $revision = $locked->currentPublishedRevision ?? $locked->currentDraftRevision;
            Audit::log('ttx.scenario.archived', $locked, $revision
                ? $this->auditIdentifiers($locked, $revision)
                : ['scenario_id' => $locked->id]);
        });
    }

    /** @param array<string, mixed> $data */
    public function addInject(User $actor, TtxScenarioTemplate $template, array $data): TtxScenarioRevisionInject
    {
        $this->authorizePlatformAuthor($actor);

        return DB::transaction(function () use ($actor, $template, $data): TtxScenarioRevisionInject {
            $locked = TtxScenarioTemplate::query()->lockForUpdate()->findOrFail($template->id);
            abort_if($locked->status === 'archived', 422, 'Skenario arsip tidak dapat diubah.');
            $draft = $this->lockedCurrentDraft($locked);
            $order = (int) $draft->injects()->where('status', 'active')->max('order') + 1;
            $inject = $draft->injects()->create([...$data, 'order' => $order, 'status' => 'active']);
            Audit::logAs($actor, 'ttx.scenario_inject_created', $inject, [
                ...$this->auditIdentifiers($locked, $draft),
                'inject_id' => $inject->id,
                'position' => $inject->order,
            ]);

            return $inject;
        });
    }

    /** @param array<string, mixed> $data */
    public function updateInject(User $actor, TtxScenarioTemplate $template, TtxScenarioRevisionInject $inject, array $data): void
    {
        $this->authorizePlatformAuthor($actor);
        DB::transaction(function () use ($actor, $template, $inject, $data): void {
            $locked = TtxScenarioTemplate::query()->lockForUpdate()->findOrFail($template->id);
            abort_if($locked->status === 'archived', 422, 'Skenario arsip tidak dapat diubah.');
            $draft = $this->lockedCurrentDraft($locked);
            $child = $draft->injects()->whereKey($inject->id)->where('status', 'active')->lockForUpdate()->firstOrFail();
            $child->fill($data);
            $changedFields = array_keys($child->getDirty());
            if ($changedFields === []) {
                return;
            }
            $child->save();
            Audit::logAs($actor, 'ttx.scenario_inject_updated', $child, [
                ...$this->auditIdentifiers($locked, $draft),
                'inject_id' => $child->id,
                'changed_fields' => $changedFields,
            ]);
        });
    }

    public function archiveInject(User $actor, TtxScenarioTemplate $template, TtxScenarioRevisionInject $inject): void
    {
        $this->authorizePlatformAuthor($actor);
        DB::transaction(function () use ($actor, $template, $inject): void {
            $locked = TtxScenarioTemplate::query()->lockForUpdate()->findOrFail($template->id);
            abort_if($locked->status === 'archived', 422, 'Skenario arsip tidak dapat diubah.');
            $draft = $this->lockedCurrentDraft($locked);
            $child = $draft->injects()->whereKey($inject->id)->where('status', 'active')->lockForUpdate()->firstOrFail();
            $child->update(['status' => 'archived']);
            $this->normalizeActiveOrders($draft);
            Audit::logAs($actor, 'ttx.scenario_inject_archived', $child, [
                ...$this->auditIdentifiers($locked, $draft),
                'inject_id' => $child->id,
                'previous_position' => $child->order,
            ]);
        });
    }

    /** @param list<int> $ids */
    public function reorder(User $actor, TtxScenarioTemplate $template, array $ids): void
    {
        $this->authorizePlatformAuthor($actor);
        DB::transaction(function () use ($actor, $template, $ids): void {
            $locked = TtxScenarioTemplate::query()->lockForUpdate()->findOrFail($template->id);
            abort_if($locked->status === 'archived', 422, 'Skenario arsip tidak dapat diubah.');
            $draft = $this->lockedCurrentDraft($locked);
            $injects = $draft->injects()->where('status', 'active')->lockForUpdate()->get()->keyBy('id');
            if (count($ids) !== $injects->count() || count(array_unique($ids)) !== count($ids)
                || array_diff($ids, $injects->keys()->all()) !== []) {
                throw ValidationException::withMessages(['inject_ids' => 'Daftar urutan harus memuat semua inject aktif milik draft ini tepat satu kali.']);
            }
            $currentIds = $injects->sortBy('order')->keys()->values()->all();
            if ($ids === $currentIds) {
                return;
            }
            $temporary = (int) $injects->max('order') + 1;
            foreach ($ids as $id) {
                $injects[$id]->update(['order' => $temporary++]);
            }
            foreach ($ids as $index => $id) {
                $injects[$id]->update(['order' => $index + 1]);
            }
            Audit::logAs($actor, 'ttx.scenario_inject_reordered', $draft, [
                ...$this->auditIdentifiers($locked, $draft),
                'inject_ids' => $ids,
            ]);
        });
    }

    /** @param Collection<int, TtxScenarioRevisionInject>|null $injects */
    public function assertPublishable(TtxScenarioRevision $revision, ?Collection $injects = null): void
    {
        $codes = ExerciseCapabilityCatalog::normalize($revision->capability_codes, 'capability_codes') ?? [];
        if (trim($revision->title) === '' || trim((string) $revision->scenario) === '' || $codes === []) {
            throw ValidationException::withMessages(['scenario' => 'Judul, narasi, dan sedikitnya satu capability wajib diisi sebelum terbit.']);
        }
        $injects ??= $revision->injects()->where('status', 'active')->orderBy('order')->get();
        if ($injects->isEmpty()) {
            throw ValidationException::withMessages(['injects' => 'Tambahkan sedikitnya satu inject aktif sebelum terbit.']);
        }
        foreach ($injects->values() as $index => $inject) {
            if ($inject->order !== $index + 1 || trim($inject->title) === '') {
                throw ValidationException::withMessages(['injects' => 'Urutan atau judul inject aktif tidak valid.']);
            }
            $injectCodes = ExerciseCapabilityCatalog::normalize($inject->capability_codes, 'injects') ?? [];
            if ($injectCodes === [] || array_diff($injectCodes, $codes) !== []) {
                throw ValidationException::withMessages(['injects' => 'Capability setiap inject aktif wajib terisi dan termasuk capability scenario.']);
            }
        }
    }

    public function instantiate(User $actor, TtxScenarioTemplate $template): TtxExercise
    {
        abort_unless($actor->is_active && $actor->isTenantAdmin() && $actor->tenant_id !== null, 403);
        $startsTransaction = DB::transactionLevel() === 0;

        return DB::transaction(function () use ($actor, $template, $startsTransaction): TtxExercise {
            if ($startsTransaction && DB::connection()->getDriverName() === 'pgsql') {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }
            $source = DB::selectOne(<<<'SQL'
                SELECT template.id AS scenario_template_id,
                       revision.id AS revision_id,
                       revision.revision_number,
                       revision.title,
                       revision.scenario,
                       revision.objectives,
                       revision.scope,
                       revision.capability_codes,
                       (SELECT COALESCE(jsonb_agg(to_jsonb(inject) ORDER BY inject."order"), '[]'::jsonb)
                        FROM ttx_scenario_revision_injects inject
                        WHERE inject.revision_id = revision.id AND inject.status = 'active') AS active_inject_snapshot
                FROM ttx_scenario_templates template
                JOIN ttx_scenario_revisions revision ON revision.id = template.current_published_revision_id
                WHERE template.id = ? AND template.status = 'published' AND revision.status = 'published'
            SQL, [$template->id]);
            abort_unless($source, 404);
            $revision = (new TtxScenarioRevision)->forceFill([
                'id' => $source->revision_id,
                'scenario_template_id' => $source->scenario_template_id,
                'revision_number' => $source->revision_number,
                'status' => 'published',
                'title' => $source->title,
                'scenario' => $source->scenario,
                'objectives' => $source->objectives,
                'scope' => $source->scope,
                'capability_codes' => json_decode((string) $source->capability_codes, true, 512, JSON_THROW_ON_ERROR),
            ]);
            $injects = collect(json_decode((string) $source->active_inject_snapshot, true, 512, JSON_THROW_ON_ERROR))
                ->map(fn (array $attributes): TtxScenarioRevisionInject => (new TtxScenarioRevisionInject)->forceFill($attributes));
            $this->assertPublishable($revision, $injects);
            $exercise = TtxExercise::create([
                'tenant_id' => $actor->tenant_id,
                'title' => $revision->title,
                'scenario' => $revision->scenario,
                'objectives' => $revision->objectives,
                'scope' => $revision->scope,
                'phase' => 'planning',
            ]);
            $exercise->source_scenario_template_id = $source->scenario_template_id;
            $exercise->source_scenario_revision_id = $source->revision_id;
            $exercise->capability_codes = ExerciseCapabilityCatalog::normalize($revision->capability_codes);
            $exercise->save();
            foreach ($injects as $inject) {
                $copy = $exercise->injects()->create([
                    'tenant_id' => $actor->tenant_id,
                    'order' => $inject->order,
                    'title' => $inject->title,
                    'description' => $inject->description,
                ]);
                $copy->capability_codes = ExerciseCapabilityCatalog::normalize($inject->capability_codes);
                $copy->save();
            }
            Audit::log('ttx.scenario.instantiated', $exercise, [
                'scenario_id' => $source->scenario_template_id,
                'revision_id' => $source->revision_id,
                'revision_number' => $source->revision_number,
                'exercise_id' => $exercise->id,
            ]);

            return $exercise;
        });
    }

    private function lockedCurrentDraft(TtxScenarioTemplate $template): TtxScenarioRevision
    {
        abort_unless($template->current_draft_revision_id !== null, 409, 'Tidak ada draft aktif. Buat draft untuk mulai mengedit.');

        return TtxScenarioRevision::query()
            ->where('scenario_template_id', $template->id)
            ->where('status', 'draft')
            ->lockForUpdate()
            ->findOrFail($template->current_draft_revision_id);
    }

    private function normalizeActiveOrders(TtxScenarioRevision $revision): void
    {
        $injects = $revision->injects()->where('status', 'active')->lockForUpdate()->get();
        $temporary = (int) $injects->max('order') + 1;
        foreach ($injects as $inject) {
            $inject->update(['order' => $temporary++]);
        }
        foreach ($injects->values() as $index => $inject) {
            $inject->update(['order' => $index + 1]);
        }
    }

    private function syncTemplateMirror(TtxScenarioTemplate $template, TtxScenarioRevision $revision): void
    {
        $template->update([
            'title' => $revision->title,
            'scenario' => $revision->scenario,
            'objectives' => $revision->objectives,
            'scope' => $revision->scope,
            'capability_codes' => ExerciseCapabilityCatalog::normalize($revision->capability_codes),
        ]);
    }

    /** @return array{scenario_id: int, revision_id: int, revision_number: int} */
    private function auditIdentifiers(TtxScenarioTemplate $template, TtxScenarioRevision $revision): array
    {
        return ['scenario_id' => $template->id, 'revision_id' => $revision->id, 'revision_number' => $revision->revision_number];
    }

    private function authorizePlatformAuthor(User $actor): void
    {
        abort_unless($actor->is_active && $actor->isSuperAdmin(), 403);
    }
}
