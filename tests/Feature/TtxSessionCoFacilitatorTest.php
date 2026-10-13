<?php

use App\Enums\TtxSessionStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TtxExercise;
use App\Models\TtxInject;
use App\Models\TtxSessionFacilitator;
use App\Models\User;
use App\Services\TtxSessionService;

function coFacilitatorFixture(): array
{
    $tenant = Tenant::factory()->create(['onboarding_completed_at' => now()]);
    grantTtxTestEntitlement($tenant);
    $creator = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $coFacilitator = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $otherAdmin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id]);
    $exercise = attachTtxTestPlaybook(TtxExercise::create([
        'tenant_id' => $tenant->id,
        'title' => 'Co-facilitator exercise',
        'scenario' => 'Private scenario',
        'objectives' => 'Coordinate response',
        'scope' => 'Tenant only',
    ]));
    TtxInject::create([
        'tenant_id' => $tenant->id,
        'exercise_id' => $exercise->id,
        'order' => 1,
        'title' => 'Initial inject',
        'description' => 'Initial details',
    ]);
    $session = app(TtxSessionService::class)->create($creator, $exercise, 'Scoped facilitator session');

    return compact('tenant', 'creator', 'coFacilitator', 'otherAdmin', 'learner', 'exercise', 'session');
}

test('creator adds and removes an eligible cofacilitator with atomic audit evidence', function () {
    $fixture = coFacilitatorFixture();

    $this->actingAs($fixture['creator'])
        ->postJson(route('tenant.ttx.sessions.facilitators.store', $fixture['session']), ['user_id' => $fixture['coFacilitator']->id])
        ->assertCreated()
        ->assertJsonPath('co_facilitators.0.id', $fixture['coFacilitator']->id)
        ->assertJsonPath('permissions.can_manage_facilitators', true);

    $membership = TtxSessionFacilitator::query()->sole();
    expect($membership->tenant_id)->toBe($fixture['tenant']->id)
        ->and($membership->assigned_by)->toBe($fixture['creator']->id)
        ->and(AuditLog::query()->where('action', 'ttx.cofacilitator_added')->where('subject_id', (string) $membership->id)->count())->toBe(1);

    $fixture['session']->update(['status' => TtxSessionStatus::Ready]);
    $this->deleteJson(route('tenant.ttx.sessions.facilitators.destroy', [$fixture['session'], $fixture['coFacilitator']->id]))
        ->assertOk()
        ->assertJsonCount(0, 'co_facilitators');

    expect(TtxSessionFacilitator::query()->count())->toBe(0)
        ->and(AuditLog::query()->where('action', 'ttx.cofacilitator_removed')->where('subject_id', (string) $membership->id)->count())->toBe(1);
});

test('candidate validation rejects creator learner foreign inactive deleted and duplicate users', function () {
    $fixture = coFacilitatorFixture();
    $foreign = User::factory()->tenantAdmin()->create(['tenant_id' => Tenant::factory()->create()->id]);
    $platformAdmin = User::factory()->superAdmin()->create(['tenant_id' => null]);
    $inactive = User::factory()->tenantAdmin()->create(['tenant_id' => $fixture['tenant']->id, 'is_active' => false]);
    $deleted = User::factory()->tenantAdmin()->create(['tenant_id' => $fixture['tenant']->id]);
    $deleted->delete();

    foreach ([$fixture['creator'], $fixture['learner'], $platformAdmin, $foreign, $inactive, $deleted] as $candidate) {
        $this->actingAs($fixture['creator'])
            ->postJson(route('tenant.ttx.sessions.facilitators.store', $fixture['session']), ['user_id' => $candidate->id])
            ->assertUnprocessable();
    }

    $this->postJson(route('tenant.ttx.sessions.facilitators.store', $fixture['session']), ['user_id' => $fixture['coFacilitator']->id])->assertCreated();
    $this->postJson(route('tenant.ttx.sessions.facilitators.store', $fixture['session']), ['user_id' => $fixture['coFacilitator']->id])->assertUnprocessable();
    expect(TtxSessionFacilitator::query()->count())->toBe(1);
});

test('only creator manages membership while cofacilitator receives operational access but cannot cancel', function () {
    $fixture = coFacilitatorFixture();
    app(TtxSessionService::class)->addCoFacilitator($fixture['creator'], $fixture['session'], $fixture['coFacilitator']->id);

    $this->actingAs($fixture['coFacilitator'])
        ->get(route('tenant.ttx.sessions.index'))->assertOk()->assertSee('Scoped facilitator session');
    $this->getJson(route('tenant.ttx.sessions.show', $fixture['session']))
        ->assertOk()
        ->assertJsonPath('permissions.can_cancel', false);
    $this->get(route('tenant.ttx.sessions.prepare', $fixture['session']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('permissions.can_manage_facilitators', false)
            ->where('permissions.can_cancel', false)
            ->where('facilitator_candidates', []));

    $this->postJson(route('tenant.ttx.sessions.facilitators.store', $fixture['session']), ['user_id' => $fixture['otherAdmin']->id])->assertForbidden();
    $this->postJson(route('tenant.ttx.sessions.cancel', $fixture['session']), ['cancellation_reason' => 'Forged terminal action'])->assertForbidden();

    $this->actingAs($fixture['creator'])
        ->getJson(route('tenant.ttx.sessions.show', $fixture['session']))
        ->assertOk()
        ->assertJsonPath('permissions.can_cancel', true);

    foreach ([$fixture['otherAdmin'], $fixture['learner']] as $actor) {
        $this->actingAs($actor)
            ->postJson(route('tenant.ttx.sessions.facilitators.store', $fixture['session']), ['user_id' => $fixture['otherAdmin']->id])
            ->assertForbidden();
        $this->actingAs($actor)->getJson(route('tenant.ttx.sessions.show', $fixture['session']))->assertForbidden();
    }
});

test('membership is mutable in draft and ready then frozen in every runtime and terminal state', function (TtxSessionStatus $status, bool $allowed) {
    $fixture = coFacilitatorFixture();
    $fixture['session']->forceFill([
        'status' => $status,
        ...($status === TtxSessionStatus::Cancelled ? [
            'cancelled_at' => now(),
            'cancelled_by' => $fixture['creator']->id,
            'cancellation_reason' => 'Cancelled fixture',
        ] : []),
    ])->save();

    $response = $this->actingAs($fixture['creator'])
        ->postJson(route('tenant.ttx.sessions.facilitators.store', $fixture['session']), ['user_id' => $fixture['coFacilitator']->id]);

    $allowed ? $response->assertCreated() : $response->assertUnprocessable();
})->with([
    'draft' => [TtxSessionStatus::Draft, true],
    'ready' => [TtxSessionStatus::Ready, true],
    'in progress' => [TtxSessionStatus::InProgress, false],
    'paused' => [TtxSessionStatus::Paused, false],
    'debrief' => [TtxSessionStatus::Debrief, false],
    'completed' => [TtxSessionStatus::Completed, false],
    'cancelled' => [TtxSessionStatus::Cancelled, false],
]);

test('inactive deleted and role changed cofacilitator loses authority while membership remains and restoration returns it', function () {
    $fixture = coFacilitatorFixture();
    app(TtxSessionService::class)->addCoFacilitator($fixture['creator'], $fixture['session'], $fixture['coFacilitator']->id);

    $fixture['coFacilitator']->forceFill(['is_active' => false])->save();
    $this->actingAs($fixture['coFacilitator']->fresh())->getJson(route('tenant.ttx.sessions.show', $fixture['session']))->assertForbidden();
    expect(TtxSessionFacilitator::query()->count())->toBe(1);

    $fixture['coFacilitator']->forceFill(['is_active' => true])->save();
    $this->actingAs($fixture['coFacilitator']->fresh())->getJson(route('tenant.ttx.sessions.show', $fixture['session']))->assertOk();

    $fixture['coFacilitator']->forceFill(['role' => UserRole::User])->save();
    $this->actingAs($fixture['coFacilitator']->fresh())->getJson(route('tenant.ttx.sessions.show', $fixture['session']))->assertForbidden();
    expect(TtxSessionFacilitator::query()->count())->toBe(1);

    $fixture['coFacilitator']->forceFill(['role' => UserRole::TenantAdmin])->save();
    $this->actingAs($fixture['coFacilitator']->fresh())->getJson(route('tenant.ttx.sessions.show', $fixture['session']))->assertOk();

    $fixture['coFacilitator']->delete();
    $deletedActor = User::withTrashed()->findOrFail($fixture['coFacilitator']->id);
    $this->actingAs($deletedActor)->getJson(route('tenant.ttx.sessions.show', $fixture['session']))->assertForbidden();
    expect(TtxSessionFacilitator::query()->count())->toBe(1);
});

test('cofacilitator needs entitlement for nonterminal runtime and retains terminal history without it', function () {
    $fixture = coFacilitatorFixture();
    app(TtxSessionService::class)->addCoFacilitator($fixture['creator'], $fixture['session'], $fixture['coFacilitator']->id);
    Subscription::query()->where('tenant_id', $fixture['tenant']->id)->delete();

    $this->actingAs($fixture['coFacilitator'])->getJson(route('tenant.ttx.sessions.show', $fixture['session']))->assertForbidden();
    $fixture['session']->forceFill(['status' => TtxSessionStatus::Completed, 'completed_at' => now()])->save();
    $this->getJson(route('tenant.ttx.sessions.show', $fixture['session']))->assertOk();
    expect(TtxSessionFacilitator::query()->count())->toBe(1);
});

test('entitlement restoration returns mapped authority but cannot resurrect authority after membership removal', function () {
    $fixture = coFacilitatorFixture();
    $service = app(TtxSessionService::class);
    $service->addCoFacilitator($fixture['creator'], $fixture['session'], $fixture['coFacilitator']->id);

    $this->actingAs($fixture['coFacilitator'])
        ->getJson(route('tenant.ttx.sessions.show', $fixture['session']))
        ->assertOk();

    Subscription::query()->where('tenant_id', $fixture['tenant']->id)->delete();
    $this->getJson(route('tenant.ttx.sessions.show', $fixture['session']))->assertForbidden();
    expect(TtxSessionFacilitator::query()->where('user_id', $fixture['coFacilitator']->id)->exists())->toBeTrue();

    grantTtxTestEntitlement($fixture['tenant']);
    $this->getJson(route('tenant.ttx.sessions.show', $fixture['session']))->assertOk();

    $service->removeCoFacilitator($fixture['creator'], $fixture['session']->fresh(), $fixture['coFacilitator']->id);
    $this->get(route('tenant.ttx.sessions.index'))->assertOk()->assertDontSee('Scoped facilitator session');
    $this->getJson(route('tenant.ttx.sessions.show', $fixture['session']))->assertForbidden();

    Subscription::query()->where('tenant_id', $fixture['tenant']->id)->delete();
    grantTtxTestEntitlement($fixture['tenant']);
    $this->getJson(route('tenant.ttx.sessions.show', $fixture['session']))->assertForbidden();
    expect(TtxSessionFacilitator::query()->where('user_id', $fixture['coFacilitator']->id)->exists())->toBeFalse();
});

test('retained cofacilitator roster and terminal history survive entitlement loss while removed actor remains denied', function (TtxSessionStatus $terminalStatus) {
    $fixture = coFacilitatorFixture();
    $service = app(TtxSessionService::class);
    $service->addCoFacilitator($fixture['creator'], $fixture['session'], $fixture['coFacilitator']->id);
    $service->addCoFacilitator($fixture['creator'], $fixture['session'], $fixture['otherAdmin']->id);
    $service->removeCoFacilitator($fixture['creator'], $fixture['session'], $fixture['otherAdmin']->id);
    $fixture['session']->forceFill([
        'status' => $terminalStatus,
        ...($terminalStatus === TtxSessionStatus::Completed ? ['completed_at' => now()] : [
            'cancelled_at' => now(),
            'cancelled_by' => $fixture['creator']->id,
            'cancellation_reason' => 'Terminal history fixture',
        ]),
    ])->save();
    Subscription::query()->where('tenant_id', $fixture['tenant']->id)->delete();

    $payload = $service->preparationReadModel($fixture['coFacilitator'], $fixture['session']->fresh());
    expect($payload['co_facilitators'])->toHaveCount(1)
        ->and($payload['co_facilitators'][0]['id'])->toBe($fixture['coFacilitator']->id)
        ->and(collect($payload['co_facilitators'])->pluck('id'))->not->toContain($fixture['otherAdmin']->id);

    $this->actingAs($fixture['coFacilitator'])
        ->getJson(route('tenant.ttx.sessions.show', $fixture['session']))
        ->assertOk();
    $this->actingAs($fixture['otherAdmin'])
        ->getJson(route('tenant.ttx.sessions.show', $fixture['session']))
        ->assertForbidden();
})->with([
    'completed history' => [TtxSessionStatus::Completed],
    'cancelled history' => [TtxSessionStatus::Cancelled],
]);

test('mapped cofacilitator can prepare start pause resume and advance the runtime', function () {
    $fixture = coFacilitatorFixture();
    $service = app(TtxSessionService::class);
    $service->addCoFacilitator($fixture['creator'], $fixture['session'], $fixture['coFacilitator']->id);
    $this->actingAs($fixture['coFacilitator']);

    $team = $service->createTeam($fixture['coFacilitator'], $fixture['session'], 'Co-facilitated team');
    $service->updateTeamResponsibilities($fixture['coFacilitator'], $fixture['session'], $team->id, 'Koordinasikan respons dan dokumentasikan keputusan.');
    $service->assignParticipant($fixture['coFacilitator'], $fixture['session'], $fixture['learner'], $team);
    $ready = $service->markReady($fixture['coFacilitator'], $fixture['session']->fresh());
    $started = $service->start($fixture['coFacilitator'], $ready);
    $paused = $service->pause($fixture['coFacilitator'], $started, 'Koordinasi singkat');
    $resumed = $service->resume($fixture['coFacilitator'], $paused);
    $service->advanceInject($resumed, $fixture['coFacilitator'], true);

    expect($ready->status)->toBe(TtxSessionStatus::Ready)
        ->and($started->status)->toBe(TtxSessionStatus::InProgress)
        ->and($paused->status)->toBe(TtxSessionStatus::Paused)
        ->and($resumed->status)->toBe(TtxSessionStatus::InProgress)
        ->and($fixture['session']->fresh()->status)->toBe(TtxSessionStatus::Debrief);
});

test('cofacilitator can own debrief evidence and complete the session without receiving creator-only authority', function () {
    $fixture = coFacilitatorFixture();
    $service = app(TtxSessionService::class);
    $service->addCoFacilitator($fixture['creator'], $fixture['session'], $fixture['coFacilitator']->id);
    $this->actingAs($fixture['coFacilitator']);
    $fixture['session']->forceFill([
        'status' => TtxSessionStatus::Debrief,
        'started_at' => now()->subHour(),
        'debrief_started_at' => now(),
    ])->save();

    $service->updateEvaluation(
        $fixture['coFacilitator'],
        $fixture['session']->fresh(),
        collect(array_keys(TtxSessionService::EVALUATION_DIMENSIONS))->map(fn (string $dimension) => [
            'dimension' => $dimension,
            'rating' => 'effective',
            'evidence' => "Bukti {$dimension}",
            'finding' => "Temuan {$dimension}",
        ])->all(),
    );
    $service->updateAfterActionSummary($fixture['coFacilitator'], $fixture['session']->fresh(), [
        'overall_summary' => 'Respons terkoordinasi.',
        'strengths' => 'Eskalasi jelas.',
        'improvement_areas' => 'Dokumentasi perlu ditingkatkan.',
        'key_lessons' => 'Tetapkan kanal koordinasi sejak awal.',
    ]);
    $completed = $service->complete($fixture['coFacilitator'], $fixture['session']->fresh());

    expect($completed->status)->toBe(TtxSessionStatus::Completed)
        ->and($completed->completed_at)->not->toBeNull()
        ->and(AuditLog::query()->where('action', 'ttx.session_completed')->count())->toBe(1);

    $this->actingAs($fixture['coFacilitator'])
        ->postJson(route('tenant.ttx.sessions.cancel', $completed), ['cancellation_reason' => 'Tetap tidak boleh'])
        ->assertForbidden();
});
