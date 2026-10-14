<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\TtxExercise;
use App\Models\TtxInject;
use App\Models\TtxPlaybook;
use App\Models\User;
use App\Services\TtxSessionService;
use Illuminate\Support\Facades\DB;

function ttxPlaybookLifecycleFixture(): array
{
    $tenant = Tenant::factory()->create();
    $foreignTenant = Tenant::factory()->create();
    grantTtxTestEntitlement($tenant);
    grantTtxTestEntitlement($foreignTenant);

    return [
        'tenant' => $tenant,
        'foreignTenant' => $foreignTenant,
        'admin' => User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]),
        'foreignAdmin' => User::factory()->tenantAdmin()->create(['tenant_id' => $foreignTenant->id]),
        'learner' => User::factory()->create(['tenant_id' => $tenant->id]),
        'platformAdmin' => User::factory()->superAdmin()->create(),
    ];
}

test('tenant admin creates once for a repeated request and receives field validation', function () {
    extract(ttxPlaybookLifecycleFixture());
    $payload = [
        'request_id' => (string) str()->uuid(),
        'title' => 'Playbook Respons Ransomware',
        'description' => 'Panduan koordinasi organisasi.',
        'content' => 'Validasi dan containment.',
    ];

    $this->actingAs($admin)->post(route('tenant.ttx.playbooks.store'), $payload)->assertRedirect(route('tenant.ttx.index'));
    $this->actingAs($admin)->post(route('tenant.ttx.playbooks.store'), $payload)->assertRedirect(route('tenant.ttx.index'));

    expect(TtxPlaybook::where('tenant_id', $tenant->id)->where('title', $payload['title'])->count())->toBe(1)
        ->and(AuditLog::where('action', 'ttx.playbook_created')->where('properties->request_id', $payload['request_id'])->count())->toBe(1);

    $this->actingAs($admin)
        ->post(route('tenant.ttx.playbooks.store'), ['request_id' => (string) str()->uuid(), 'title' => ' '])
        ->assertSessionHasErrors('title');
});

test('playbook lifecycle changes status once and records one truthful audit per mutation', function () {
    extract(ttxPlaybookLifecycleFixture());
    $playbook = TtxPlaybook::create([
        'tenant_id' => $tenant->id,
        'title' => 'Initial Playbook',
        'description' => 'Initial description',
        'content' => 'Content A',
        'is_active' => true,
    ]);

    $update = ['title' => 'Updated Playbook', 'description' => 'Updated description', 'content' => 'Content B'];
    $this->actingAs($admin)->patch(route('tenant.ttx.playbooks.update', $playbook), $update)->assertRedirect(route('tenant.ttx.playbooks.show', $playbook));
    $this->actingAs($admin)->patch(route('tenant.ttx.playbooks.update', $playbook), $update)->assertRedirect();
    expect($playbook->fresh()->only(['title', 'description', 'content']))->toMatchArray($update)
        ->and(AuditLog::where('action', 'ttx.playbook_updated')->where('subject_id', (string) $playbook->id)->count())->toBe(1);

    $this->actingAs($admin)->patch(route('tenant.ttx.playbooks.deactivate', $playbook))->assertRedirect();
    $this->actingAs($admin)->patch(route('tenant.ttx.playbooks.deactivate', $playbook))->assertRedirect();
    expect($playbook->fresh()->is_active)->toBeFalse()
        ->and(AuditLog::where('action', 'ttx.playbook_deactivated')->where('subject_id', (string) $playbook->id)->count())->toBe(1);

    $this->actingAs($admin)->patch(route('tenant.ttx.playbooks.reactivate', $playbook))->assertRedirect();
    $this->actingAs($admin)->patch(route('tenant.ttx.playbooks.reactivate', $playbook))->assertRedirect();
    expect($playbook->fresh()->is_active)->toBeTrue()
        ->and(AuditLog::where('action', 'ttx.playbook_reactivated')->where('subject_id', (string) $playbook->id)->count())->toBe(1);
});

test('playbook mutations deny wrong roles foreign tenants and inactive tenant admins', function () {
    extract(ttxPlaybookLifecycleFixture());
    $inactiveAdmin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id, 'is_active' => false]);
    $playbook = TtxPlaybook::create(['tenant_id' => $tenant->id, 'title' => 'Protected Playbook', 'is_active' => true]);
    $payload = ['title' => 'Tampered', 'description' => null, 'content' => null];

    foreach ([$learner, $platformAdmin, $inactiveAdmin] as $denied) {
        $this->actingAs($denied)->patch(route('tenant.ttx.playbooks.update', $playbook), $payload)->assertForbidden();
    }

    $this->actingAs($foreignAdmin)
        ->patch(route('tenant.ttx.playbooks.update', $playbook->id), $payload)
        ->assertForbidden();

    expect($playbook->fresh()->title)->toBe('Protected Playbook')
        ->and(AuditLog::where('action', 'ttx.playbook_updated')->where('subject_id', (string) $playbook->id)->exists())->toBeFalse();
});

test('source edits and deactivation preserve existing session snapshots while future sessions use updated content', function () {
    extract(ttxPlaybookLifecycleFixture());
    $playbook = TtxPlaybook::create(['tenant_id' => $tenant->id, 'title' => 'Snapshot Playbook', 'content' => 'Content A', 'is_active' => true]);
    $exercise = TtxExercise::create(['tenant_id' => $tenant->id, 'title' => 'Snapshot Exercise', 'scenario' => 'Scenario']);
    TtxInject::create(['tenant_id' => $tenant->id, 'exercise_id' => $exercise->id, 'order' => 1, 'title' => 'Inject', 'description' => 'Description']);
    $service = app(TtxSessionService::class);

    $this->actingAs($admin);
    $sessionA = $service->create($admin, $exercise, 'Session A', null, $playbook);
    $this->patch(route('tenant.ttx.playbooks.update', $playbook), [
        'title' => 'Snapshot Playbook', 'description' => null, 'content' => 'Content B',
    ])->assertRedirect();
    $sessionB = $service->create($admin, $exercise, 'Session B', null, $playbook->fresh());

    expect($sessionA->fresh()->playbook_snapshot['content'])->toBe('Content A')
        ->and($sessionB->fresh()->playbook_snapshot['content'])->toBe('Content B');

    $this->patch(route('tenant.ttx.playbooks.deactivate', $playbook))->assertRedirect();
    $this->get(route('tenant.ttx.sessions.index'))->assertInertia(fn ($page) => $page
        ->where('playbooks', [])
        ->has('sessions', 2));
    expect($sessionA->fresh()->playbook_snapshot['content'])->toBe('Content A')
        ->and($sessionB->fresh()->playbook_snapshot['content'])->toBe('Content B');

    $this->patch(route('tenant.ttx.playbooks.reactivate', $playbook))->assertRedirect();
    $this->get(route('tenant.ttx.sessions.index'))->assertInertia(fn ($page) => $page
        ->has('playbooks', 1)
        ->where('playbooks.0.id', $playbook->id));
});

test('awareness_app playbook policy permits owning tenant updates and isolates foreign tenant rows', function () {
    $owner = DB::connection('pgsql_owner');
    $tenant = Tenant::on('pgsql_owner')->create(['name' => 'Playbook RLS', 'slug' => 'playbook-rls-'.uniqid()]);
    $foreignTenant = Tenant::on('pgsql_owner')->create(['name' => 'Foreign Playbook RLS', 'slug' => 'foreign-playbook-rls-'.uniqid()]);
    $admin = User::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'name' => 'RLS Admin', 'email' => uniqid().'@rls.test', 'password' => 'password', 'role' => UserRole::TenantAdmin, 'is_active' => true]);
    $foreignAdmin = User::on('pgsql_owner')->create(['tenant_id' => $foreignTenant->id, 'name' => 'Foreign RLS Admin', 'email' => uniqid().'@rls.test', 'password' => 'password', 'role' => UserRole::TenantAdmin, 'is_active' => true]);
    $playbook = TtxPlaybook::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'title' => 'RLS Playbook', 'is_active' => true]);

    try {
        $pdo = new PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s', config('database.connections.pgsql.host'), config('database.connections.pgsql.port'), config('database.connections.pgsql.database')),
            env('DB_APP_USERNAME'),
            env('DB_APP_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $setContext = $pdo->prepare("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'tenant_admin', false)");
        $setContext->execute([$tenant->id, (string) $admin->id]);
        expect((int) $pdo->query("SELECT count(*) FROM ttx_playbooks WHERE id = {$playbook->id}")->fetchColumn())->toBe(1)
            ->and($pdo->exec("UPDATE ttx_playbooks SET is_active = false WHERE id = {$playbook->id}"))->toBe(1);

        $setContext->execute([$foreignTenant->id, (string) $foreignAdmin->id]);
        expect((int) $pdo->query("SELECT count(*) FROM ttx_playbooks WHERE id = {$playbook->id}")->fetchColumn())->toBe(0)
            ->and($pdo->exec("UPDATE ttx_playbooks SET title = 'Tampered' WHERE id = {$playbook->id}"))->toBe(0);
    } finally {
        $owner->table('ttx_playbooks')->where('id', $playbook->id)->delete();
        User::on('pgsql_owner')->whereIn('id', [$admin->id, $foreignAdmin->id])->forceDelete();
        Tenant::on('pgsql_owner')->whereIn('id', [$tenant->id, $foreignTenant->id])->delete();
    }
});
