<?php

use App\Models\AuditLog;
use App\Models\TtxScenarioTemplate;
use App\Models\User;
use App\Services\TtxScenarioCatalogService;
use Illuminate\Validation\ValidationException;

function authoringAuditFixture(): array
{
    $actor = User::factory()->superAdmin()->create();
    $template = app(TtxScenarioCatalogService::class)->createScenario($actor, [
        'title' => 'Scenario audit',
        'scenario' => 'Narasi rahasia awal.',
        'objectives' => 'Tujuan awal.',
        'scope' => 'Ruang lingkup awal.',
        'capability_codes' => ['EX-1'],
    ]);
    AuditLog::query()->delete();

    return [$actor, $template->fresh(), app(TtxScenarioCatalogService::class)];
}

test('scenario metadata and inject lifecycle mutations write minimal platform audit records', function () {
    [$actor, $template, $catalog] = authoringAuditFixture();

    $catalog->updateDraft($actor, $template, ['title' => 'Scenario audit diperbarui']);
    $first = $catalog->addInject($actor, $template, [
        'title' => 'Inject pertama',
        'description' => 'Isi inject sangat rahasia pertama.',
        'capability_codes' => ['EX-1'],
    ]);
    $second = $catalog->addInject($actor, $template, [
        'title' => 'Inject kedua',
        'description' => 'Isi inject sangat rahasia kedua.',
        'capability_codes' => ['EX-1'],
    ]);
    $catalog->updateInject($actor, $template, $first, ['title' => 'Inject pertama diperbarui']);
    $catalog->reorder($actor, $template, [$second->id, $first->id]);
    $catalog->archiveInject($actor, $template, $first);

    $events = AuditLog::query()->orderBy('id')->get()->groupBy('action');
    expect($events['ttx.scenario.updated'])->toHaveCount(1)
        ->and($events['ttx.scenario_inject_created'])->toHaveCount(2)
        ->and($events['ttx.scenario_inject_updated'])->toHaveCount(1)
        ->and($events['ttx.scenario_inject_reordered'])->toHaveCount(1)
        ->and($events['ttx.scenario_inject_archived'])->toHaveCount(1);

    foreach ($events->flatten() as $event) {
        expect($event->actor_user_id)->toBe($actor->id)
            ->and($event->tenant_id)->toBeNull()
            ->and($event->properties['scenario_id'])->toBe($template->id)
            ->and($event->properties['revision_id'])->toBe($template->current_draft_revision_id)
            ->and(json_encode($event->properties))->not->toContain('rahasia');
    }

    $scenarioUpdate = $events['ttx.scenario.updated']->sole();
    expect($scenarioUpdate->subject_type)->toBe(TtxScenarioTemplate::class)
        ->and($scenarioUpdate->subject_id)->toBe((string) $template->id)
        ->and($scenarioUpdate->properties['changed_fields'])->toBe(['title']);

    $injectUpdate = $events['ttx.scenario_inject_updated']->sole();
    expect($injectUpdate->subject_id)->toBe((string) $first->id)
        ->and($injectUpdate->properties['inject_id'])->toBe($first->id)
        ->and($injectUpdate->properties['changed_fields'])->toBe(['title'])
        ->and($events['ttx.scenario_inject_reordered']->sole()->properties['inject_ids'])->toBe([$second->id, $first->id]);
});

test('no-op updates and reorder previews do not create audit spam', function () {
    [$actor, $template, $catalog] = authoringAuditFixture();
    $inject = $catalog->addInject($actor, $template, [
        'title' => 'Inject tetap', 'description' => null, 'capability_codes' => ['EX-1'],
    ]);
    AuditLog::query()->delete();

    $catalog->updateDraft($actor, $template, ['title' => $template->currentDraftRevision->title]);
    $catalog->updateInject($actor, $template, $inject, ['title' => $inject->title]);
    $catalog->reorder($actor, $template, [$inject->id]);

    expect(AuditLog::count())->toBe(0);
});

test('invalid reorder rolls back without a false success audit', function () {
    [$actor, $template, $catalog] = authoringAuditFixture();
    $first = $catalog->addInject($actor, $template, [
        'title' => 'Satu', 'description' => null, 'capability_codes' => ['EX-1'],
    ]);
    $second = $catalog->addInject($actor, $template, [
        'title' => 'Dua', 'description' => null, 'capability_codes' => ['EX-1'],
    ]);
    AuditLog::query()->delete();

    expect(fn () => $catalog->reorder($actor, $template, [$second->id]))
        ->toThrow(ValidationException::class);

    expect(AuditLog::where('action', 'ttx.scenario_inject_reordered')->exists())->toBeFalse()
        ->and($first->fresh()->order)->toBe(1)
        ->and($second->fresh()->order)->toBe(2);
});
