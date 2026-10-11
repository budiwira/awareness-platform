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
use App\Models\TtxSessionResponse;
use App\Models\TtxSessionTeam;
use App\Models\User;
use App\Services\TtxSessionService;
use Illuminate\Validation\ValidationException;

function pauseResumeFixture(): array
{
    $tenant = Tenant::factory()->create(['onboarding_completed_at' => now()]);
    grantTtxTestEntitlement($tenant);
    $facilitator = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $exercise = attachTtxTestPlaybook(TtxExercise::create([
        'tenant_id' => $tenant->id,
        'title' => 'Pause Resume Exercise',
        'scenario' => 'Operational interruption',
    ]));
    $sourceInjects = collect([1, 2])->map(fn (int $order) => TtxInject::create([
        'tenant_id' => $tenant->id,
        'exercise_id' => $exercise->id,
        'order' => $order,
        'title' => "Inject {$order}",
        'description' => "Situation {$order}",
    ]));
    $session = TtxSession::forceCreate([
        'tenant_id' => $tenant->id,
        'exercise_id' => $exercise->id,
        'playbook_id' => $exercise->playbook_id,
        'title' => 'Pause Resume Session',
        'status' => TtxSessionStatus::InProgress,
        'exercise_snapshot' => ['title' => $exercise->title, 'scenario' => $exercise->scenario],
        'playbook_snapshot' => ['title' => 'Playbook', 'content' => 'Response plan'],
        'created_by' => $facilitator->id,
        'started_at' => now()->subMinutes(5),
    ]);
    $team = TtxSessionTeam::forceCreate([
        'tenant_id' => $tenant->id,
        'session_id' => $session->id,
        'name' => 'Blue Team',
    ]);
    $injects = $sourceInjects->map(fn (TtxInject $inject, int $index) => TtxSessionInject::forceCreate([
        'tenant_id' => $tenant->id,
        'session_id' => $session->id,
        'inject_id' => $inject->id,
        'order' => $inject->order,
        'status' => $index === 0 ? TtxSessionInjectStatus::Active : TtxSessionInjectStatus::Pending,
        'inject_snapshot' => ['title' => $inject->title, 'situation' => $inject->description],
        'released_at' => $index === 0 ? now()->subMinutes(4) : null,
        'released_by' => $index === 0 ? $facilitator->id : null,
    ]));
    $response = TtxSessionResponse::forceCreate([
        'tenant_id' => $tenant->id,
        'session_id' => $session->id,
        'session_inject_id' => $injects->first()->id,
        'session_team_id' => $team->id,
        'decision' => 'Preserve this evidence',
        'revision' => 3,
        'submitted_by' => $facilitator->id,
        'submitted_at' => now()->subMinute(),
    ]);

    return compact('tenant', 'facilitator', 'exercise', 'session', 'team', 'injects', 'response');
}

test('creator pauses and resumes while preserving all runtime evidence and timestamps', function () {
    $fixture = pauseResumeFixture();
    $session = $fixture['session'];
    $before = [
        'injects' => $session->injects()->orderBy('id')->get()->map->getAttributes()->all(),
        'response' => collect(['decision', 'revision', 'submitted_by', 'submitted_at', 'updated_at'])
            ->mapWithKeys(fn (string $field) => [$field => $fixture['response']->getRawOriginal($field)])->all(),
        'exercise_snapshot' => $session->exercise_snapshot,
        'playbook_snapshot' => $session->playbook_snapshot,
        'started_at' => $session->started_at?->toISOString(),
        'debrief_started_at' => $session->debrief_started_at,
        'completed_at' => $session->completed_at,
    ];

    $this->actingAs($fixture['facilitator'])
        ->postJson(route('tenant.ttx.sessions.pause', $session), ['reason' => '  Koordinasi vendor  '])
        ->assertOk()
        ->assertJsonPath('status', 'paused');

    expect($session->fresh()->status)->toBe(TtxSessionStatus::Paused)
        ->and($session->injects()->orderBy('id')->get()->map->getAttributes()->all())->toBe($before['injects'])
        ->and(collect(['decision', 'revision', 'submitted_by', 'submitted_at', 'updated_at'])
            ->mapWithKeys(fn (string $field) => [$field => $fixture['response']->fresh()->getRawOriginal($field)])->all())->toBe($before['response'])
        ->and($session->fresh()->exercise_snapshot)->toBe($before['exercise_snapshot'])
        ->and($session->fresh()->playbook_snapshot)->toBe($before['playbook_snapshot'])
        ->and($session->fresh()->started_at?->toISOString())->toBe($before['started_at'])
        ->and($session->fresh()->debrief_started_at)->toBe($before['debrief_started_at'])
        ->and($session->fresh()->completed_at)->toBe($before['completed_at']);

    $pauseAudit = AuditLog::query()->where('action', 'ttx.session_paused')->where('subject_id', (string) $session->id)->sole();
    expect($pauseAudit->properties)->toMatchArray([
        'old_status' => 'in_progress',
        'new_status' => 'paused',
        'reason' => 'Koordinasi vendor',
    ]);

    $this->postJson(route('tenant.ttx.sessions.resume', $session))->assertOk()->assertJsonPath('status', 'in_progress');
    expect($session->fresh()->status)->toBe(TtxSessionStatus::InProgress)
        ->and(AuditLog::query()->where('action', 'ttx.session_resumed')->where('subject_id', (string) $session->id)->count())->toBe(1)
        ->and($session->injects()->where('status', TtxSessionInjectStatus::Active)->sole()->id)->toBe($fixture['injects']->first()->id)
        ->and($fixture['response']->fresh()->revision)->toBe(3);
});

test('invalid pause and resume sources return controlled validation failures without audits', function (string $command, TtxSessionStatus $status) {
    $fixture = pauseResumeFixture();
    $fixture['session']->forceFill(['status' => $status])->save();

    $this->actingAs($fixture['facilitator'])
        ->postJson(route("tenant.ttx.sessions.{$command}", $fixture['session']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('session');

    expect(AuditLog::query()->where('action', "ttx.session_{$command}d")->count())->toBe(0);
})->with([
    'pause draft' => ['pause', TtxSessionStatus::Draft],
    'pause ready' => ['pause', TtxSessionStatus::Ready],
    'pause debrief' => ['pause', TtxSessionStatus::Debrief],
    'pause completed' => ['pause', TtxSessionStatus::Completed],
    'resume draft' => ['resume', TtxSessionStatus::Draft],
    'resume ready' => ['resume', TtxSessionStatus::Ready],
    'resume in progress' => ['resume', TtxSessionStatus::InProgress],
    'resume debrief' => ['resume', TtxSessionStatus::Debrief],
    'resume completed' => ['resume', TtxSessionStatus::Completed],
]);

test('double pause and double resume are controlled and audit only the successful transition', function () {
    $fixture = pauseResumeFixture();
    $this->actingAs($fixture['facilitator']);

    $this->postJson(route('tenant.ttx.sessions.pause', $fixture['session']))->assertOk();
    $this->postJson(route('tenant.ttx.sessions.pause', $fixture['session']))->assertUnprocessable();
    $this->postJson(route('tenant.ttx.sessions.resume', $fixture['session']))->assertOk();
    $this->postJson(route('tenant.ttx.sessions.resume', $fixture['session']))->assertUnprocessable();

    expect(AuditLog::query()->where('action', 'ttx.session_paused')->count())->toBe(1)
        ->and(AuditLog::query()->where('action', 'ttx.session_resumed')->count())->toBe(1);
});

test('paused sessions reject advance and direct debrief or completion paths', function () {
    $fixture = pauseResumeFixture();
    $service = app(TtxSessionService::class);
    $this->actingAs($fixture['facilitator']);
    $paused = $service->pause($fixture['facilitator'], $fixture['session']);

    expect(fn () => $service->advanceInject($paused, $fixture['facilitator'], true))->toThrow(ValidationException::class)
        ->and(fn () => $service->complete($fixture['facilitator'], $paused))->toThrow(ValidationException::class);
    $this->getJson(route('tenant.ttx.sessions.debrief', $paused))->assertStatus(409);
    expect($paused->fresh()->status)->toBe(TtxSessionStatus::Paused)
        ->and($fixture['injects']->first()->fresh()->status)->toBe(TtxSessionInjectStatus::Active);
});

test('pause reason is optional and rejects values longer than one thousand characters', function () {
    $fixture = pauseResumeFixture();
    $this->actingAs($fixture['facilitator']);

    $this->postJson(route('tenant.ttx.sessions.pause', $fixture['session']), ['reason' => '   '])->assertOk();
    expect(AuditLog::query()->where('action', 'ttx.session_paused')->sole()->properties['reason'])->toBeNull();
    app(TtxSessionService::class)->resume($fixture['facilitator'], $fixture['session']->fresh());

    $this->postJson(route('tenant.ttx.sessions.pause', $fixture['session']), ['reason' => str_repeat('a', 1001)])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('reason');
    expect($fixture['session']->fresh()->status)->toBe(TtxSessionStatus::InProgress);
});

test('migration rollback fails safely while paused rows exist', function () {
    $fixture = pauseResumeFixture();
    $fixture['session']->forceFill(['status' => TtxSessionStatus::Paused])->save();
    $migration = require database_path('migrations/2026_10_11_010000_add_paused_status_to_ttx_sessions.php');

    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'Cannot rollback paused session status');
    expect($fixture['session']->fresh()->status)->toBe(TtxSessionStatus::Paused);
});

test('only the active creator tenant admin may pause and resume', function () {
    $fixture = pauseResumeFixture();
    $sameTenantAdmin = User::factory()->tenantAdmin()->create(['tenant_id' => $fixture['tenant']->id]);
    $participant = User::factory()->create(['tenant_id' => $fixture['tenant']->id]);
    $unrelated = User::factory()->create(['tenant_id' => $fixture['tenant']->id]);
    $foreignTenant = Tenant::factory()->create(['onboarding_completed_at' => now()]);
    $foreignAdmin = User::factory()->tenantAdmin()->create(['tenant_id' => $foreignTenant->id]);
    $foreignUser = User::factory()->create(['tenant_id' => $foreignTenant->id]);
    $platform = User::factory()->create(['tenant_id' => null, 'role' => UserRole::SuperAdmin]);
    $inactiveCreator = clone $fixture['facilitator'];
    $inactiveCreator->is_active = false;

    foreach ([$sameTenantAdmin, $participant, $unrelated, $foreignAdmin, $foreignUser, $platform, $inactiveCreator] as $actor) {
        $this->actingAs($actor)
            ->postJson(route('tenant.ttx.sessions.pause', $fixture['session']))
            ->assertStatus(403);
    }

    $this->actingAs($fixture['facilitator'])
        ->postJson(route('tenant.ttx.sessions.pause', $fixture['session']))
        ->assertOk();
    foreach ([$sameTenantAdmin, $participant, $unrelated, $foreignAdmin, $foreignUser, $platform, $inactiveCreator] as $actor) {
        $this->actingAs($actor)
            ->postJson(route('tenant.ttx.sessions.resume', $fixture['session']))
            ->assertStatus(403);
    }
    $this->actingAs($fixture['facilitator'])
        ->postJson(route('tenant.ttx.sessions.resume', $fixture['session']))
        ->assertOk();
});
