<?php

use App\Enums\TtxSessionInjectStatus;
use App\Enums\TtxSessionStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\TtxExercise;
use App\Models\TtxInject;
use App\Models\TtxSession;
use App\Models\TtxSessionInject;
use App\Models\TtxSessionParticipant;
use App\Models\TtxSessionResponse;
use App\Models\TtxSessionTeam;
use App\Models\User;
use App\Services\TtxSessionService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

function cancellationFixture(TtxSessionStatus $status = TtxSessionStatus::InProgress): array
{
    $tenant = Tenant::factory()->create(['onboarding_completed_at' => now()]);
    $subscription = grantTtxTestEntitlement($tenant);
    $facilitator = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $exercise = attachTtxTestPlaybook(TtxExercise::create([
        'tenant_id' => $tenant->id,
        'title' => 'Cancellation Exercise',
        'scenario' => 'Operational cancellation',
    ]));
    $template = TtxInject::create([
        'tenant_id' => $tenant->id,
        'exercise_id' => $exercise->id,
        'order' => 1,
        'title' => 'Cancellation Inject',
        'description' => 'Evidence that must remain intact',
    ]);
    $session = TtxSession::forceCreate([
        'tenant_id' => $tenant->id,
        'exercise_id' => $exercise->id,
        'playbook_id' => $exercise->playbook_id,
        'title' => 'Cancellation Session',
        'status' => $status,
        'exercise_snapshot' => ['title' => $exercise->title, 'scenario' => $exercise->scenario],
        'playbook_snapshot' => ['title' => 'Cancellation Playbook', 'content' => 'Preserved'],
        'created_by' => $facilitator->id,
        'started_at' => in_array($status, [TtxSessionStatus::InProgress, TtxSessionStatus::Paused, TtxSessionStatus::Debrief, TtxSessionStatus::Completed], true) ? now()->subMinutes(30) : null,
        'debrief_started_at' => in_array($status, [TtxSessionStatus::Debrief, TtxSessionStatus::Completed], true) ? now()->subMinutes(10) : null,
        'completed_at' => $status === TtxSessionStatus::Completed ? now() : null,
    ]);
    $team = TtxSessionTeam::forceCreate([
        'tenant_id' => $tenant->id,
        'session_id' => $session->id,
        'name' => 'Blue Team',
    ]);
    $inject = TtxSessionInject::forceCreate([
        'tenant_id' => $tenant->id,
        'session_id' => $session->id,
        'inject_id' => $template->id,
        'order' => 1,
        'status' => TtxSessionInjectStatus::Active,
        'inject_snapshot' => ['title' => $template->title, 'situation' => $template->description],
        'released_at' => now()->subMinutes(20),
        'released_by' => $facilitator->id,
    ]);
    $response = TtxSessionResponse::forceCreate([
        'tenant_id' => $tenant->id,
        'session_id' => $session->id,
        'session_inject_id' => $inject->id,
        'session_team_id' => $team->id,
        'decision' => 'Preserve this response',
        'revision' => 2,
        'submitted_by' => $facilitator->id,
        'submitted_at' => now()->subMinutes(15),
    ]);

    return compact('tenant', 'subscription', 'facilitator', 'exercise', 'session', 'team', 'inject', 'response');
}

test('creator can cancel every allowed source state with durable normalized metadata', function (TtxSessionStatus $status) {
    $fixture = cancellationFixture($status);
    $beforeInject = (array) DB::table('ttx_session_injects')->where('id', $fixture['inject']->id)->first();
    $beforeResponse = (array) DB::table('ttx_session_responses')->where('id', $fixture['response']->id)->first();
    $beforeExerciseSnapshot = $fixture['session']->exercise_snapshot;
    $beforePlaybookSnapshot = $fixture['session']->playbook_snapshot;

    $this->actingAs($fixture['facilitator'])
        ->postJson(route('tenant.ttx.sessions.cancel', $fixture['session']), [
            'cancellation_reason' => '  Risiko operasional terkonfirmasi  ',
        ])
        ->assertOk()
        ->assertJsonPath('status', 'cancelled')
        ->assertJsonPath('cancellation_reason', 'Risiko operasional terkonfirmasi')
        ->assertJsonPath('cancelled_by', $fixture['facilitator']->id)
        ->assertJsonPath('completed_at', null);

    $cancelled = $fixture['session']->fresh();
    expect($cancelled->status)->toBe(TtxSessionStatus::Cancelled)
        ->and($cancelled->cancelled_at)->not->toBeNull()
        ->and($cancelled->cancelled_by)->toBe($fixture['facilitator']->id)
        ->and($cancelled->cancellation_reason)->toBe('Risiko operasional terkonfirmasi')
        ->and($cancelled->completed_at)->toBeNull()
        ->and($cancelled->exercise_snapshot)->toBe($beforeExerciseSnapshot)
        ->and($cancelled->playbook_snapshot)->toBe($beforePlaybookSnapshot)
        ->and((array) DB::table('ttx_session_injects')->where('id', $fixture['inject']->id)->first())->toBe($beforeInject)
        ->and((array) DB::table('ttx_session_responses')->where('id', $fixture['response']->id)->first())->toBe($beforeResponse);

    $audit = AuditLog::query()->where('action', 'ttx.session_cancelled')->where('subject_id', (string) $cancelled->id)->sole();
    expect($audit->properties)->toMatchArray([
        'old_status' => $status->value,
        'new_status' => 'cancelled',
        'reason' => 'Risiko operasional terkonfirmasi',
        'cancelled_by' => $fixture['facilitator']->id,
    ]);
})->with([
    'draft' => TtxSessionStatus::Draft,
    'ready' => TtxSessionStatus::Ready,
    'in progress' => TtxSessionStatus::InProgress,
    'paused' => TtxSessionStatus::Paused,
    'debrief' => TtxSessionStatus::Debrief,
]);

test('completed and already cancelled sessions reject cancellation without a success audit', function () {
    $completed = cancellationFixture(TtxSessionStatus::Completed);
    $this->actingAs($completed['facilitator'])
        ->postJson(route('tenant.ttx.sessions.cancel', $completed['session']), ['cancellation_reason' => 'Tidak boleh'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('session');

    $active = cancellationFixture();
    $this->actingAs($active['facilitator']);
    $this->postJson(route('tenant.ttx.sessions.cancel', $active['session']), ['cancellation_reason' => 'Pembatalan pertama'])->assertOk();
    $this->postJson(route('tenant.ttx.sessions.cancel', $active['session']), ['cancellation_reason' => 'Pembatalan kedua'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('session');

    expect(AuditLog::query()->where('action', 'ttx.session_cancelled')->count())->toBe(1);
});

test('cancellation reason validation is strict and rejects authority fields', function () {
    foreach ([[], ['cancellation_reason' => ''], ['cancellation_reason' => '   '], ['cancellation_reason' => str_repeat('x', 2001)]] as $payload) {
        $fixture = cancellationFixture();
        $this->actingAs($fixture['facilitator'])
            ->postJson(route('tenant.ttx.sessions.cancel', $fixture['session']), $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('cancellation_reason');
        expect($fixture['session']->fresh()->status)->toBe(TtxSessionStatus::InProgress);
    }

    $fixture = cancellationFixture();
    $this->actingAs($fixture['facilitator'])
        ->postJson(route('tenant.ttx.sessions.cancel', $fixture['session']), [
            'cancellation_reason' => str_repeat('x', 2000),
            'status' => 'cancelled',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('status');
});

test('maximum length reason is accepted and duration freezes at cancellation time', function () {
    $fixture = cancellationFixture();

    $response = $this->actingAs($fixture['facilitator'])
        ->postJson(route('tenant.ttx.sessions.cancel', $fixture['session']), [
            'cancellation_reason' => str_repeat('x', 2000),
        ])
        ->assertOk();

    $cancelledAt = $fixture['session']->fresh()->cancelled_at?->toISOString();
    $this->travel(2)->hours();
    $this->getJson(route('tenant.ttx.sessions.show', $fixture['session']))
        ->assertOk()
        ->assertJsonPath('cancelled_at', $cancelledAt)
        ->assertJsonPath('duration_minutes', $response->json('duration_minutes'));
});

test('only active creator tenant admin can cancel and cross tenant ids stay denied', function () {
    $fixture = cancellationFixture();
    $sameTenantAdmin = User::factory()->tenantAdmin()->create(['tenant_id' => $fixture['tenant']->id]);
    $participant = User::factory()->create(['tenant_id' => $fixture['tenant']->id]);
    $platform = User::factory()->create(['tenant_id' => null, 'role' => UserRole::SuperAdmin]);
    $foreignTenant = Tenant::factory()->create(['onboarding_completed_at' => now()]);
    $foreignAdmin = User::factory()->tenantAdmin()->create(['tenant_id' => $foreignTenant->id]);

    foreach ([$sameTenantAdmin, $participant, $platform, $foreignAdmin] as $actor) {
        $response = $this->actingAs($actor)->postJson(
            route('tenant.ttx.sessions.cancel', $fixture['session']),
            ['cancellation_reason' => 'Unauthorized'],
        );
        expect($response->status())->toBeIn([403, 404]);
    }

    $fixture['facilitator']->update(['is_active' => false]);
    $this->actingAs($fixture['facilitator']->fresh())
        ->postJson(route('tenant.ttx.sessions.cancel', $fixture['session']), ['cancellation_reason' => 'Inactive'])
        ->assertForbidden();
    expect($fixture['session']->fresh()->status)->toBe(TtxSessionStatus::InProgress);
});

test('cancellation requires current entitlement but cancelled history remains readable after loss', function () {
    $fixture = cancellationFixture();
    $fixture['subscription']->update(['status' => 'cancelled']);

    $this->actingAs($fixture['facilitator'])
        ->postJson(route('tenant.ttx.sessions.cancel', $fixture['session']), ['cancellation_reason' => 'No entitlement'])
        ->assertForbidden();
    expect($fixture['session']->fresh()->status)->toBe(TtxSessionStatus::InProgress);

    $fixture['subscription']->update(['status' => 'active']);
    $this->postJson(route('tenant.ttx.sessions.cancel', $fixture['session']), ['cancellation_reason' => 'Entitlement restored'])
        ->assertOk();
    $fixture['subscription']->update(['status' => 'cancelled']);
    $this->getJson(route('tenant.ttx.sessions.show', $fixture['session']))
        ->assertOk()
        ->assertJsonPath('status', 'cancelled');
});

test('cancelled session rejects every later lifecycle command', function () {
    $fixture = cancellationFixture();
    $this->actingAs($fixture['facilitator']);
    $this->postJson(route('tenant.ttx.sessions.cancel', $fixture['session']), ['cancellation_reason' => 'Terminal'])->assertOk();
    $cancelled = $fixture['session']->fresh();
    $service = app(TtxSessionService::class);

    foreach ([
        fn () => $service->markReady($fixture['facilitator'], $cancelled),
        fn () => $service->start($fixture['facilitator'], $cancelled),
        fn () => $service->pause($fixture['facilitator'], $cancelled),
        fn () => $service->resume($fixture['facilitator'], $cancelled),
        fn () => $service->advanceInject($cancelled, $fixture['facilitator'], true),
        fn () => $service->complete($fixture['facilitator'], $cancelled),
    ] as $command) {
        expect($command)->toThrow(ValidationException::class);
    }

    expect($cancelled->fresh()->status)->toBe(TtxSessionStatus::Cancelled)
        ->and(AuditLog::query()->where('action', 'ttx.session_cancelled')->count())->toBe(1);
});

test('database constraints reject incomplete contradictory and oversized cancellation metadata', function () {
    $cases = [
        ['status' => 'cancelled'],
        ['cancelled_at' => now(), 'cancelled_by' => null, 'cancellation_reason' => 'Incomplete'],
        ['status' => 'cancelled', 'cancelled_at' => now(), 'cancellation_reason' => 'Has completion', 'completed_at' => now()],
        ['status' => 'cancelled', 'cancelled_at' => now(), 'cancellation_reason' => str_repeat('x', 2001)],
    ];

    foreach ($cases as $attributes) {
        $fixture = cancellationFixture();
        $attributes['cancelled_by'] ??= $fixture['facilitator']->id;

        DB::statement('SAVEPOINT cancellation_constraint_case');
        $rejected = false;
        try {
            DB::table('ttx_sessions')->where('id', $fixture['session']->id)->update($attributes);
        } catch (QueryException) {
            $rejected = true;
            DB::statement('ROLLBACK TO SAVEPOINT cancellation_constraint_case');
        }
        DB::statement('RELEASE SAVEPOINT cancellation_constraint_case');

        expect($rejected)->toBeTrue();
        expect($fixture['session']->fresh()->status)->toBe(TtxSessionStatus::InProgress);
    }
});

test('migration rollback refuses before changing schema when cancelled rows exist', function () {
    $fixture = cancellationFixture();
    $this->actingAs($fixture['facilitator'])
        ->postJson(route('tenant.ttx.sessions.cancel', $fixture['session']), ['cancellation_reason' => 'Preserve evidence'])
        ->assertOk();
    $migration = require database_path('migrations/2026_10_11_020000_add_cancelled_status_to_ttx_sessions.php');

    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'Cancellation evidence must not be discarded');
    expect($fixture['session']->fresh()->cancellation_reason)->toBe('Preserve evidence');
});

test('cancelled participant projection exposes released team evidence but never the raw reason or outcome', function () {
    $fixture = cancellationFixture();
    $participant = User::factory()->create(['tenant_id' => $fixture['tenant']->id]);
    TtxSessionParticipant::forceCreate([
        'tenant_id' => $fixture['tenant']->id,
        'session_id' => $fixture['session']->id,
        'user_id' => $participant->id,
        'team_id' => $fixture['team']->id,
        'session_role' => 'security',
    ]);
    $futureTemplate = TtxInject::create([
        'tenant_id' => $fixture['tenant']->id,
        'exercise_id' => $fixture['exercise']->id,
        'order' => 2,
        'title' => 'Future secret',
        'description' => 'Must remain hidden',
    ]);
    TtxSessionInject::forceCreate([
        'tenant_id' => $fixture['tenant']->id,
        'session_id' => $fixture['session']->id,
        'inject_id' => $futureTemplate->id,
        'order' => 2,
        'status' => TtxSessionInjectStatus::Pending,
        'inject_snapshot' => ['title' => 'Future secret'],
    ]);

    $this->actingAs($fixture['facilitator'])
        ->postJson(route('tenant.ttx.sessions.cancel', $fixture['session']), ['cancellation_reason' => 'Konteks keamanan internal'])
        ->assertOk();
    $fixture['subscription']->update(['status' => 'cancelled']);

    $this->actingAs($participant)
        ->getJson(route('tenant.ttx.sessions.show', $fixture['session']))
        ->assertOk()
        ->assertJsonPath('status', 'cancelled')
        ->assertJsonCount(1, 'injects')
        ->assertJsonPath('injects.0.id', $fixture['inject']->id)
        ->assertJsonPath('injects.0.response.decision', 'Preserve this response')
        ->assertJsonMissingPath('cancellation_reason')
        ->assertJsonMissingPath('cancelled_by')
        ->assertJsonMissingPath('cancelled_by_name')
        ->assertJsonMissingPath('outcome');
});
