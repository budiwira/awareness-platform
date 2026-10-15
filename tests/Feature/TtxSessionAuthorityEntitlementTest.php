<?php

use App\Enums\TtxSessionInjectStatus;
use App\Enums\TtxSessionStatus;
use App\Enums\UserRole;
use App\Models\Tenant;
use App\Models\TtxAfterActionSummary;
use App\Models\TtxExercise;
use App\Models\TtxInject;
use App\Models\TtxSession;
use App\Models\TtxSessionInject;
use App\Models\TtxSessionParticipant;
use App\Models\TtxSessionTeam;
use App\Models\User;
use App\Services\TtxSessionAccessService;
use Inertia\Testing\AssertableInertia as Assert;

function ttxAuthorityEntitlementFixture(): array
{
    $tenant = Tenant::factory()->create(['onboarding_completed_at' => now()]);
    $subscription = grantTtxTestEntitlement($tenant);
    $facilitator = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $otherAdmin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $participant = User::factory()->create(['tenant_id' => $tenant->id]);
    $unrelated = User::factory()->create(['tenant_id' => $tenant->id]);
    $exercise = TtxExercise::create([
        'tenant_id' => $tenant->id,
        'title' => 'Authority Exercise',
        'scenario' => 'Skenario privat',
    ]);
    $inject = TtxInject::create([
        'tenant_id' => $tenant->id,
        'exercise_id' => $exercise->id,
        'order' => 1,
        'title' => 'Inject aktif',
        'description' => 'Konten inject rahasia',
    ]);
    $session = TtxSession::forceCreate([
        'tenant_id' => $tenant->id,
        'exercise_id' => $exercise->id,
        'title' => 'Session Authority',
        'status' => TtxSessionStatus::InProgress,
        'exercise_snapshot' => ['title' => $exercise->title, 'scenario' => $exercise->scenario],
        'created_by' => $facilitator->id,
        'started_at' => now(),
    ]);
    $team = TtxSessionTeam::forceCreate([
        'tenant_id' => $tenant->id,
        'session_id' => $session->id,
        'name' => 'Blue Team',
    ]);
    TtxSessionParticipant::forceCreate([
        'tenant_id' => $tenant->id,
        'session_id' => $session->id,
        'user_id' => $participant->id,
        'team_id' => $team->id,
        'session_role' => 'security',
    ]);
    $sessionInject = TtxSessionInject::forceCreate([
        'tenant_id' => $tenant->id,
        'session_id' => $session->id,
        'inject_id' => $inject->id,
        'order' => 1,
        'status' => TtxSessionInjectStatus::Active,
        'inject_snapshot' => ['title' => $inject->title, 'situation' => 'Situasi aman', 'known_facts' => [], 'discussion_prompt' => 'Apa keputusan tim?'],
        'released_at' => now(),
        'released_by' => $facilitator->id,
    ]);

    return compact('tenant', 'subscription', 'facilitator', 'otherAdmin', 'participant', 'unrelated', 'session', 'team', 'sessionInject');
}

test('active entitlement permits only the creator and assigned participant runtime reads', function () {
    $fixture = ttxAuthorityEntitlementFixture();

    $this->actingAs($fixture['facilitator'])
        ->get(route('tenant.ttx.sessions.console', $fixture['session']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Tenant/Ttx/Sessions/FacilitatorConsole'));

    $this->actingAs($fixture['participant'])
        ->get(route('tenant.ttx.sessions.workspace', $fixture['session']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Tenant/Ttx/Sessions/ParticipantWorkspace'));

    foreach ([$fixture['otherAdmin'], $fixture['unrelated']] as $actor) {
        $this->actingAs($actor)->get(route('tenant.ttx.sessions.show', $fixture['session']))->assertForbidden();
    }

    $foreignTenant = Tenant::factory()->create(['onboarding_completed_at' => now()]);
    $foreignAdmin = User::factory()->tenantAdmin()->create(['tenant_id' => $foreignTenant->id]);
    $foreignLearner = User::factory()->create(['tenant_id' => $foreignTenant->id]);
    $platform = User::factory()->create(['tenant_id' => null, 'role' => UserRole::SuperAdmin]);
    foreach ([$foreignAdmin, $foreignLearner, $platform] as $actor) {
        $this->actingAs($actor)->get(route('tenant.ttx.sessions.show', $fixture['session']))->assertForbidden();
    }
});

test('entitlement removal preserves nonterminal discovery and state while runtime detail is unavailable', function () {
    $fixture = ttxAuthorityEntitlementFixture();
    $originalStatus = $fixture['session']->status;
    $originalStartedAt = $fixture['session']->started_at?->toISOString();
    $fixture['subscription']->update(['status' => 'cancelled']);

    $this->actingAs($fixture['facilitator'])
        ->get(route('tenant.ttx.sessions.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('ttx_available', false)
            ->where('sessions.0.id', $fixture['session']->id)
            ->where('sessions.0.access_available', false)
            ->where('access_message', TtxSessionAccessService::UNAVAILABLE_MESSAGE));

    $this->get(route('tenant.ttx.sessions.console', $fixture['session']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Tenant/Ttx/Sessions/Unavailable')
            ->where('session.id', $fixture['session']->id)
            ->missing('session.exercise_snapshot')
            ->missing('session.injects'));

    $this->getJson(route('tenant.ttx.sessions.show', $fixture['session']))
        ->assertForbidden()
        ->assertJsonPath('message', TtxSessionAccessService::UNAVAILABLE_MESSAGE);

    $this->actingAs($fixture['participant'])
        ->get(route('user.ttx.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('ttx_available', false)
            ->where('sessions.0.id', $fixture['session']->id)
            ->where('sessions.0.access_available', false)
            ->where('sessions.0.team_name', null)
            ->where('sessions.0.facilitator_name', null));

    $this->get(route('tenant.ttx.sessions.workspace', $fixture['session']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Tenant/Ttx/Sessions/Unavailable')
            ->where('session.id', $fixture['session']->id)
            ->missing('session.exercise_snapshot')
            ->missing('session.injects'));

    foreach ([$fixture['otherAdmin'], $fixture['unrelated']] as $actor) {
        $this->actingAs($actor)
            ->get(route('tenant.ttx.sessions.workspace', $fixture['session']))
            ->assertForbidden();
    }

    expect($fixture['session']->fresh()->status)->toBe($originalStatus)
        ->and($fixture['session']->fresh()->started_at?->toISOString())->toBe($originalStartedAt)
        ->and($fixture['sessionInject']->fresh()->status)->toBe(TtxSessionInjectStatus::Active);
});

test('expired subscription denies nonterminal runtime and restoration resumes the same session', function () {
    $fixture = ttxAuthorityEntitlementFixture();
    $fixture['subscription']->update(['ends_at' => now()->subSecond()]);

    $this->actingAs($fixture['participant'])
        ->getJson(route('tenant.ttx.sessions.show', $fixture['session']))
        ->assertForbidden();
    $this->actingAs($fixture['facilitator'])
        ->postJson(route('tenant.ttx.sessions.advance', $fixture['session']), ['confirm_incomplete' => true])
        ->assertForbidden();

    $fixture['subscription']->update(['ends_at' => now()->addDay()]);

    $this->actingAs($fixture['participant'])
        ->getJson(route('tenant.ttx.sessions.show', $fixture['session']))
        ->assertOk()
        ->assertJsonPath('id', $fixture['session']->id)
        ->assertJsonPath('injects.0.id', $fixture['sessionInject']->id);
});

test('completed history remains authority scoped and participant projection stays safe without entitlement', function () {
    $fixture = ttxAuthorityEntitlementFixture();
    $fixture['session']->forceFill(['status' => TtxSessionStatus::Completed, 'completed_at' => now()])->save();
    TtxAfterActionSummary::forceCreate([
        'tenant_id' => $fixture['tenant']->id,
        'session_id' => $fixture['session']->id,
        'overall_summary' => 'Ringkasan aman',
        'strengths' => 'Koordinasi',
        'improvement_areas' => 'Eskalasi',
        'key_lessons' => 'Latihan berkala',
        'updated_by' => $fixture['facilitator']->id,
    ]);
    $fixture['subscription']->update(['status' => 'cancelled']);

    $this->actingAs($fixture['facilitator'])
        ->get(route('tenant.ttx.sessions.result', $fixture['session']))
        ->assertOk();
    $this->getJson(route('tenant.ttx.sessions.debrief', $fixture['session']))
        ->assertOk()
        ->assertJsonPath('after_action_summary.overall_summary', 'Ringkasan aman');

    $this->actingAs($fixture['participant'])
        ->get(route('tenant.ttx.sessions.participant-result', $fixture['session']))
        ->assertOk();
    $participantPayload = $this->getJson(route('tenant.ttx.sessions.show', $fixture['session']))
        ->assertOk()
        ->json();

    expect($participantPayload['outcome']['overall_summary'])->toBe('Ringkasan aman')
        ->and($participantPayload)->not->toHaveKeys(['dimensions', 'action_items', 'after_action_summary'])
        ->and(json_encode($participantPayload))->not->toContain('finding', 'evidence');

    foreach ([$fixture['otherAdmin'], $fixture['unrelated']] as $actor) {
        $this->actingAs($actor)->get(route('tenant.ttx.sessions.result', $fixture['session']))->assertForbidden();
    }
});

test('pause and resume require entitlement while removal preserves the manual paused state', function () {
    $fixture = ttxAuthorityEntitlementFixture();
    $this->actingAs($fixture['facilitator'])
        ->postJson(route('tenant.ttx.sessions.pause', $fixture['session']))
        ->assertOk();
    expect($fixture['session']->fresh()->status)->toBe(TtxSessionStatus::Paused);

    $fixture['subscription']->update(['status' => 'cancelled']);
    $this->postJson(route('tenant.ttx.sessions.resume', $fixture['session']))->assertForbidden();
    expect($fixture['session']->fresh()->status)->toBe(TtxSessionStatus::Paused);

    $fixture['subscription']->update(['status' => 'active']);
    $this->postJson(route('tenant.ttx.sessions.resume', $fixture['session']))
        ->assertOk()
        ->assertJsonPath('status', 'in_progress');

    $fixture['subscription']->update(['status' => 'cancelled']);
    $this->postJson(route('tenant.ttx.sessions.pause', $fixture['session']))->assertForbidden();
    expect($fixture['session']->fresh()->status)->toBe(TtxSessionStatus::InProgress);
});
