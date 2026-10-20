<?php

use App\Enums\CtfEventMode;
use App\Enums\CtfEventStatus;
use App\Enums\UserRole;
use App\Models\CtfChallenge;
use App\Models\CtfEvent;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CtfEventService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

$GLOBALS['ctf_event_management_http_fixtures'] = [];

/** @return array<string, mixed> */
function makeCtfEventManagementHttpFixture(): array
{
    $owner = DB::connection('pgsql_owner');
    $now = CarbonImmutable::parse((string) $owner->scalar('SELECT CURRENT_TIMESTAMP'))->utc();
    $tenant = Tenant::factory()->make();
    $tenant->setConnection('pgsql_owner');
    $tenant->save();
    $foreignTenant = Tenant::factory()->make();
    $foreignTenant->setConnection('pgsql_owner');
    $foreignTenant->save();
    $package = Package::on('pgsql_owner')->create([
        'name' => 'Event HTTP '.uniqid(), 'slug' => 'event-http-'.uniqid(), 'price_monthly' => 0,
        'max_users' => 100, 'features' => ['ctf'], 'includes_all_modules' => false, 'is_active' => true,
    ]);
    foreach ([$tenant, $foreignTenant] as $entitledTenant) {
        Subscription::on('pgsql_owner')->create([
            'tenant_id' => $entitledTenant->id, 'package_id' => $package->id, 'status' => 'active', 'started_at' => $now->subMinute(),
        ]);
    }

    $makeUser = function (?Tenant $forTenant, UserRole $role, string $label, bool $active = true): User {
        $user = User::factory()->make([
            'tenant_id' => $forTenant?->id, 'role' => $role, 'is_active' => $active,
            'name' => $label, 'email' => strtolower(str_replace(' ', '-', $label)).'-'.uniqid().'@example.test',
        ]);
        $user->setConnection('pgsql_owner');
        $user->save();

        return User::query()->findOrFail($user->id);
    };
    $admin = $makeUser($tenant, UserRole::TenantAdmin, 'Event Admin');
    $foreignAdmin = $makeUser($foreignTenant, UserRole::TenantAdmin, 'Foreign Admin');
    $learner = $makeUser($tenant, UserRole::User, 'Eligible Learner');
    $platformAdmin = $makeUser(null, UserRole::SuperAdmin, 'Platform Admin');
    $inactiveAdmin = $makeUser($tenant, UserRole::TenantAdmin, 'Inactive Admin', false);

    $challengeId = $owner->table('ctf_challenges')->insertGetId([
        'title' => 'Stable HTTP Challenge', 'description' => 'Safe metadata.', 'category' => 'web', 'difficulty' => 'beginner',
        'is_active' => true, 'status' => 'published', 'lifecycle_state' => 'active', 'awareness_score_weight' => 100,
        'awareness_score_enabled' => true, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $versionId = $owner->table('ctf_challenge_versions')->insertGetId([
        'challenge_id' => $challengeId, 'version_number' => 1, 'state' => 'published', 'title' => 'Safe Published Challenge',
        'description' => 'Version metadata.', 'category' => 'web', 'difficulty' => 'beginner', 'points' => 175,
        'hint' => 'HIDDEN REVIEW CONTENT', 'provenance' => 'authored', 'published_at' => $now, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $owner->insert("INSERT INTO ctf_challenge_version_verifiers (challenge_version_id, verifier_algorithm, normalization_version, verification_key_version, verifier, created_at, updated_at) VALUES (?, 'hmac-sha256', 'ascii-trim-casefold-v1', 1, decode(?, 'hex'), ?, ?)", [$versionId, bin2hex(random_bytes(32)), $now, $now]);
    $owner->table('ctf_challenges')->where('id', $challengeId)->update(['current_published_version_id' => $versionId]);

    $fixture = compact('tenant', 'foreignTenant', 'package', 'admin', 'foreignAdmin', 'learner', 'platformAdmin', 'inactiveAdmin', 'challengeId', 'versionId', 'now');
    $GLOBALS['ctf_event_management_http_fixtures'][] = $fixture;

    return $fixture;
}

function createCtfEventManagementHttpEvent(array $fixture, CtfEventMode $mode = CtfEventMode::Individual): CtfEvent
{
    return app(CtfEventService::class)->createDraft(
        $fixture['admin'], $mode, 'HTTP Event', 'Safe description.', $fixture['now']->addHour(), $fixture['now']->addHours(2),
    );
}

function setCtfEventManagementHttpContext(User $actor): void
{
    DB::statement("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', ?, false)", [
        (string) $actor->tenant_id, (string) $actor->id, $actor->role->value,
    ]);
}

afterEach(function (): void {
    $runtime = DB::connection();
    while ($runtime->transactionLevel() > 0) {
        $runtime->rollBack();
    }
    $owner = DB::connection('pgsql_owner');
    foreach (array_reverse($GLOBALS['ctf_event_management_http_fixtures']) as $fixture) {
        $eventIds = $owner->table('ctf_events')->whereIn('tenant_id', [$fixture['tenant']->id, $fixture['foreignTenant']->id])->pluck('id');
        $owner->statement('ALTER TABLE ctf_event_challenges DISABLE TRIGGER ctf_event_challenges_draft_only');
        $owner->statement('ALTER TABLE ctf_events DISABLE TRIGGER ctf_events_lifecycle_guard');
        try {
            foreach (['ctf_event_solves', 'ctf_event_attempts', 'ctf_event_team_members', 'ctf_event_teams', 'ctf_event_participants', 'ctf_event_challenges'] as $table) {
                $owner->table($table)->whereIn('event_id', $eventIds)->delete();
            }
            $owner->table('ctf_events')->whereIn('id', $eventIds)->delete();
        } finally {
            $owner->statement('ALTER TABLE ctf_events ENABLE TRIGGER ctf_events_lifecycle_guard');
            $owner->statement('ALTER TABLE ctf_event_challenges ENABLE TRIGGER ctf_event_challenges_draft_only');
        }
        $owner->table('ctf_challenge_version_verifiers')->where('challenge_version_id', $fixture['versionId'])->delete();
        $owner->table('ctf_challenges')->where('id', $fixture['challengeId'])->update(['current_published_version_id' => null]);
        $owner->statement('ALTER TABLE ctf_challenge_versions DISABLE TRIGGER ctf_challenge_versions_immutable');
        try {
            $owner->table('ctf_challenge_versions')->where('id', $fixture['versionId'])->delete();
        } finally {
            $owner->statement('ALTER TABLE ctf_challenge_versions ENABLE TRIGGER ctf_challenge_versions_immutable');
        }
        $owner->table('ctf_challenges')->where('id', $fixture['challengeId'])->delete();
        $userIds = collect([$fixture['admin'], $fixture['foreignAdmin'], $fixture['learner'], $fixture['platformAdmin'], $fixture['inactiveAdmin']])->pluck('id');
        $owner->table('audit_logs')->whereIn('actor_user_id', $userIds)->delete();
        $owner->table('subscriptions')->whereIn('tenant_id', [$fixture['tenant']->id, $fixture['foreignTenant']->id])->delete();
        $owner->table('users')->whereIn('id', $userIds)->delete();
        $owner->table('packages')->where('id', $fixture['package']->id)->delete();
        $owner->table('tenants')->whereIn('id', [$fixture['tenant']->id, $fixture['foreignTenant']->id])->delete();
    }
    $GLOBALS['ctf_event_management_http_fixtures'] = [];
});

test('Tenant Admin can list an empty Event collection and create a server-owned Draft', function () {
    $fixture = makeCtfEventManagementHttpFixture();
    $this->actingAs($fixture['admin'])->get(route('tenant.ctf.events.index'))
        ->assertOk()->assertInertia(fn (Assert $page) => $page->component('Tenant/Ctf/Events/Index')->where('events', []));

    $response = $this->actingAs($fixture['admin'])->post(route('tenant.ctf.events.store'), [
        'title' => 'Flagship Individual', 'description' => 'HTTP creation.', 'mode' => 'individual',
        'starts_at' => $fixture['now']->addHour()->toIso8601String(), 'ends_at' => $fixture['now']->addHours(2)->toIso8601String(),
    ]);
    setCtfEventManagementHttpContext($fixture['admin']);
    $event = DB::table('ctf_events')->where('tenant_id', $fixture['tenant']->id)->first();
    expect($event)->not->toBeNull();
    $response->assertRedirect(route('tenant.ctf.events.show', $event->id));
    expect($event->status)->toBe(CtfEventStatus::Draft->value)->and($event->created_by)->toBe($fixture['admin']->id);
});

test('Event creation validates dates and rejects server-owned mass assignment fields', function () {
    $fixture = makeCtfEventManagementHttpFixture();
    $payload = [
        'title' => 'Unsafe Event', 'mode' => 'team', 'starts_at' => $fixture['now']->addHours(2)->toIso8601String(),
        'ends_at' => $fixture['now']->addHour()->toIso8601String(), 'tenant_id' => $fixture['foreignTenant']->id,
        'status' => 'active', 'created_by' => $fixture['learner']->id,
    ];
    $this->actingAs($fixture['admin'])->from(route('tenant.ctf.events.create'))->post(route('tenant.ctf.events.store'), $payload)
        ->assertRedirect(route('tenant.ctf.events.create'))->assertSessionHasErrors(['ends_at', 'tenant_id', 'status', 'created_by']);
    setCtfEventManagementHttpContext($fixture['admin']);
    expect(DB::table('ctf_events')->where('tenant_id', $fixture['tenant']->id)->count())->toBe(0);
});

test('direct management routes reject guest wrong roles inactive admins and foreign Event IDOR', function () {
    $fixture = makeCtfEventManagementHttpFixture();
    $event = createCtfEventManagementHttpEvent($fixture);
    $this->get(route('tenant.ctf.events.index'))->assertRedirect();
    $this->actingAs($fixture['learner'])->get(route('tenant.ctf.events.index'))->assertForbidden();
    $this->actingAs($fixture['platformAdmin'])->get(route('tenant.ctf.events.index'))->assertForbidden();
    $this->actingAs($fixture['inactiveAdmin'])->get(route('tenant.ctf.events.index'))->assertForbidden();
    $this->actingAs($fixture['foreignAdmin'])->get(route('tenant.ctf.events.show', $event))->assertNotFound();
    $this->actingAs($fixture['foreignAdmin'])->post(route('tenant.ctf.events.schedule', $event))->assertNotFound();
});

test('Challenge selection derives Version and points and Event props exclude secrets', function () {
    $fixture = makeCtfEventManagementHttpFixture();
    $event = createCtfEventManagementHttpEvent($fixture);
    $this->actingAs($fixture['admin'])->post(route('tenant.ctf.events.challenges.store', $event), [
        'challenge_id' => $fixture['challengeId'],
    ])->assertRedirect();
    setCtfEventManagementHttpContext($fixture['admin']);
    $item = DB::table('ctf_event_challenges')->where('event_id', $event->id)->first();
    expect($item->challenge_version_id)->toBe($fixture['versionId'])->and($item->points_snapshot)->toBe(175);

    $response = $this->actingAs($fixture['admin'])->get(route('tenant.ctf.events.show', $event));
    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Tenant/Ctf/Events/Show')
        ->where('event.challenges.0.title', 'Safe Published Challenge')
        ->missing('event.challenges.0.challenge_version_id')
        ->missing('event.challenges.0.verifier')
        ->missing('event.challenges.0.hint'));
    expect($response->getContent())->not->toContain('HIDDEN REVIEW CONTENT')->not->toContain('verifier_algorithm');
});

test('Draft edit delegates allowed fields and Scheduled configuration mutations are rejected', function () {
    $fixture = makeCtfEventManagementHttpFixture();
    $event = createCtfEventManagementHttpEvent($fixture);
    $this->actingAs($fixture['admin'])->put(route('tenant.ctf.events.update', $event), [
        'title' => 'Updated HTTP Event', 'description' => null, 'mode' => 'individual',
        'starts_at' => $fixture['now']->addHours(3)->toIso8601String(), 'ends_at' => $fixture['now']->addHours(5)->toIso8601String(),
    ])->assertRedirect(route('tenant.ctf.events.show', $event));
    setCtfEventManagementHttpContext($fixture['admin']);
    expect(DB::table('ctf_events')->where('id', $event->id)->value('title'))->toBe('Updated HTTP Event');
    app(CtfEventService::class)->addChallenge($fixture['admin'], $event, CtfChallenge::query()->findOrFail($fixture['challengeId']));
    app(CtfEventService::class)->addParticipant($fixture['admin'], $event, $fixture['learner']);
    app(CtfEventService::class)->schedule($fixture['admin'], $event);
    $this->actingAs($fixture['admin'])->from(route('tenant.ctf.events.show', $event))->post(route('tenant.ctf.events.challenges.store', $event), ['challenge_id' => $fixture['challengeId']])
        ->assertRedirect(route('tenant.ctf.events.show', $event))->assertSessionHasErrors('event');
});

test('scheduling validation and cancellation reason remain actionable and audited', function () {
    $fixture = makeCtfEventManagementHttpFixture();
    $event = createCtfEventManagementHttpEvent($fixture);
    $this->actingAs($fixture['admin'])->from(route('tenant.ctf.events.show', $event))->post(route('tenant.ctf.events.schedule', $event))
        ->assertRedirect(route('tenant.ctf.events.show', $event))->assertSessionHasErrors('challenges');
    $this->actingAs($fixture['admin'])->from(route('tenant.ctf.events.show', $event))->post(route('tenant.ctf.events.cancel', $event), ['reason' => ''])
        ->assertSessionHasErrors('reason');
    $this->actingAs($fixture['admin'])->post(route('tenant.ctf.events.cancel', $event), ['reason' => 'Scope berubah.'])->assertRedirect();
    setCtfEventManagementHttpContext($fixture['admin']);
    $stored = DB::table('ctf_events')->where('id', $event->id)->first();
    expect($stored->status)->toBe(CtfEventStatus::Cancelled->value)->and($stored->cancellation_reason)->toBe('Scope berubah.');
    expect(DB::table('audit_logs')->where('action', 'ctf.event.cancelled')->where('actor_user_id', $fixture['admin']->id)->exists())->toBeTrue();
});
