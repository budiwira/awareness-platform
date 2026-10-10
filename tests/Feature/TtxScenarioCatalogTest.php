<?php

use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TtxExercise;
use App\Models\TtxScenarioRevision;
use App\Models\TtxScenarioTemplate;
use App\Models\User;
use App\Services\TtxScenarioCatalogService;
use App\Services\TtxSessionService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\HttpException;

function revisionPlatformAdmin(): User
{
    return User::factory()->superAdmin()->create();
}

function revisionTenantAdmin(): array
{
    $tenant = Tenant::factory()->create();
    $package = Package::create([
        'name' => 'Tabletop Revision', 'slug' => 'ttx-revision-'.uniqid(),
        'price_monthly' => 100, 'features' => ['ttx'], 'is_active' => true,
    ]);
    Subscription::create([
        'tenant_id' => $tenant->id, 'package_id' => $package->id,
        'status' => 'active', 'started_at' => now()->subDay(),
    ]);

    return [$tenant, User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id])];
}

function revisionDraft(User $admin, array $overrides = []): array
{
    $template = app(TtxScenarioCatalogService::class)->createScenario($admin, array_merge([
        'title' => 'Insiden Akun',
        'scenario' => 'Aktivitas akun yang tidak biasa perlu ditangani.',
        'objectives' => 'Latih koordinasi tim.',
        'scope' => 'Respons insiden',
        'capability_codes' => ['EX-1', 'EX-2'],
    ], $overrides));

    return [$template, $template->currentDraftRevision];
}

function revisionPublish(User $admin, TtxScenarioTemplate $template): TtxScenarioRevision
{
    $draft = $template->fresh()->currentDraftRevision;
    app(TtxScenarioCatalogService::class)->addInject($admin, $template, [
        'title' => 'Sinyal awal', 'description' => '<p>Ada login asing.</p>',
        'capability_codes' => ['EX-1'],
    ]);

    return app(TtxScenarioCatalogService::class)->publish($admin, $template, $draft->id);
}

function expectDatabaseRejection(Closure $operation): void
{
    DB::statement('SAVEPOINT ttx_revision_rejection');
    try {
        $operation();
        test()->fail('PostgreSQL seharusnya menolak operasi ini.');
    } catch (QueryException) {
        DB::statement('ROLLBACK TO SAVEPOINT ttx_revision_rejection');
    }
}

test('new scenario creates stable identity and server allocated draft revision one', function () {
    $admin = revisionPlatformAdmin();
    $this->actingAs($admin)->post(route('platform.ttx.scenarios.store'), [
        'title' => 'Latihan Akun', 'scenario' => 'Akun dicurigai disalahgunakan.',
        'capability_codes' => ['EX-1'], 'revision_number' => 77,
    ])->assertSessionHasErrors('revision_number');
    $this->post(route('platform.ttx.scenarios.store'), [
        'title' => 'Latihan Akun', 'scenario' => 'Akun dicurigai disalahgunakan.',
        'capability_codes' => ['EX-1', 'EX-1'],
    ])->assertRedirect();

    $template = TtxScenarioTemplate::sole();
    $draft = TtxScenarioRevision::sole();
    expect($template->current_draft_revision_id)->toBe($draft->id)
        ->and($template->current_published_revision_id)->toBeNull()
        ->and($template->next_revision_number)->toBe(2)
        ->and($draft->scenario_template_id)->toBe($template->id)
        ->and($draft->revision_number)->toBe(1)
        ->and($draft->status)->toBe('draft')
        ->and($draft->capability_codes)->toBe(['EX-1']);
    $this->assertDatabaseHas('audit_logs', ['action' => 'ttx.scenario.created']);
});

test('create draft clones published state and returns the only draft', function () {
    $admin = revisionPlatformAdmin();
    [$template] = revisionDraft($admin);
    $published = revisionPublish($admin, $template);
    $first = app(TtxScenarioCatalogService::class)->createDraft($admin, $template);
    $again = app(TtxScenarioCatalogService::class)->createDraft($admin, $template);

    expect($first->id)->toBe($again->id)
        ->and($first->revision_number)->toBe(2)
        ->and($first->scenario)->toBe($published->scenario)
        ->and($first->capability_codes)->toBe($published->capability_codes)
        ->and($first->injects)->toHaveCount(1)
        ->and($first->injects->first()->description)->toBe($published->injects->first()->description)
        ->and(TtxScenarioRevision::where('status', 'draft')->count())->toBe(1)
        ->and($template->fresh()->next_revision_number)->toBe(3);
});

test('discard only removes current draft and never reuses its revision number', function () {
    $admin = revisionPlatformAdmin();
    [$template] = revisionDraft($admin);
    revisionPublish($admin, $template);
    $second = app(TtxScenarioCatalogService::class)->createDraft($admin, $template);
    app(TtxScenarioCatalogService::class)->discardDraft($admin, $template, $second->id);
    $third = app(TtxScenarioCatalogService::class)->createDraft($admin, $template);

    expect($third->revision_number)->toBe(3)
        ->and(TtxScenarioRevision::whereKey($second->id)->exists())->toBeFalse()
        ->and($template->fresh()->current_draft_revision_id)->toBe($third->id);
    $this->assertDatabaseHas('audit_logs', ['action' => 'ttx.scenario.draft_discarded']);
});

test('publish readiness updates pointers and retry audits exactly once', function () {
    $admin = revisionPlatformAdmin();
    [$template, $draft] = revisionDraft($admin, ['capability_codes' => []]);
    expect(fn () => app(TtxScenarioCatalogService::class)->publish($admin, $template, $draft->id))
        ->toThrow(ValidationException::class);
    expect($template->fresh()->current_published_revision_id)->toBeNull();

    app(TtxScenarioCatalogService::class)->updateDraft($admin, $template, [
        'title' => 'Insiden Akun', 'scenario' => 'Narasi lengkap.',
        'objectives' => null, 'scope' => null, 'capability_codes' => ['EX-1'],
    ]);
    app(TtxScenarioCatalogService::class)->addInject($admin, $template, [
        'title' => 'Inject', 'description' => '<p>Isi</p>', 'capability_codes' => ['EX-1'],
    ]);
    $published = app(TtxScenarioCatalogService::class)->publish($admin, $template, $draft->id);
    $retry = app(TtxScenarioCatalogService::class)->publish($admin, $template, $draft->id);

    expect($published->id)->toBe($retry->id)
        ->and($published->status)->toBe('published')
        ->and($template->fresh()->current_published_revision_id)->toBe($published->id)
        ->and($template->fresh()->current_draft_revision_id)->toBeNull()
        ->and(DB::table('audit_logs')->where('action', 'ttx.scenario.published')->count())->toBe(1);
});

test('published revision and injects are immutable in application and database', function () {
    $admin = revisionPlatformAdmin();
    [$template] = revisionDraft($admin);
    $published = revisionPublish($admin, $template);
    $inject = $published->injects->first();

    expect(fn () => app(TtxScenarioCatalogService::class)->updateDraft($admin, $template, [
        'title' => 'Diubah', 'scenario' => 'Diubah', 'capability_codes' => ['EX-1'],
    ]))->toThrow(HttpException::class);
    expect(fn () => app(TtxScenarioCatalogService::class)->addInject($admin, $template, [
        'title' => 'Baru', 'description' => 'Isi', 'capability_codes' => ['EX-1'],
    ]))->toThrow(HttpException::class);

    expectDatabaseRejection(fn () => DB::table('ttx_scenario_revisions')->where('id', $published->id)->update(['title' => 'Bypass']));
    expectDatabaseRejection(fn () => DB::table('ttx_scenario_revisions')->where('id', $published->id)->delete());
    expectDatabaseRejection(fn () => DB::table('ttx_scenario_revision_injects')->where('id', $inject->id)->update(['title' => 'Bypass']));
    expectDatabaseRejection(fn () => DB::table('ttx_scenario_revision_injects')->where('id', $inject->id)->delete());
    expectDatabaseRejection(fn () => DB::table('ttx_scenario_revision_injects')->insert([
        'revision_id' => $published->id, 'order' => 2, 'title' => 'Bypass', 'status' => 'active',
        'created_at' => now(), 'updated_at' => now(),
    ]));
});

test('postgres enforces revision uniqueness single draft pointers and lineage identity', function () {
    $admin = revisionPlatformAdmin();
    [$firstTemplate, $firstDraft] = revisionDraft($admin);
    [$secondTemplate, $secondDraft] = revisionDraft($admin, ['title' => 'Skenario lain']);

    expectDatabaseRejection(fn () => TtxScenarioRevision::create([
        'scenario_template_id' => $firstTemplate->id, 'revision_number' => 1,
        'status' => 'draft', 'title' => 'Duplikat',
    ]));
    expectDatabaseRejection(fn () => TtxScenarioRevision::create([
        'scenario_template_id' => $firstTemplate->id, 'revision_number' => 2,
        'status' => 'draft', 'title' => 'Draft kedua',
    ]));
    expectDatabaseRejection(fn () => DB::table('ttx_scenario_templates')->where('id', $firstTemplate->id)
        ->update(['current_draft_revision_id' => $secondDraft->id]));
    $tenant = Tenant::factory()->create();
    expectDatabaseRejection(function () use ($tenant, $secondTemplate, $firstDraft): void {
        (new TtxExercise)->forceFill([
            'tenant_id' => $tenant->id, 'title' => 'Lineage palsu',
            'source_scenario_template_id' => $secondTemplate->id,
            'source_scenario_revision_id' => $firstDraft->id,
        ])->save();
    });
    expect(true)->toBeTrue();
});

test('runtime RLS gives platform authoring tenant current-published reads and participant denial', function () {
    $owner = DB::connection('pgsql_owner');
    $tenant = Tenant::factory()->make();
    $tenant->setConnection('pgsql_owner');
    $tenant->save();
    $makeUser = function (string $role) use ($tenant): User {
        $user = User::factory()->make([
            'tenant_id' => $role === 'super_admin' ? null : $tenant->id,
            'role' => $role,
            'is_active' => true,
        ]);
        $user->setConnection('pgsql_owner');
        $user->save();

        return $user;
    };
    $platform = $makeUser('super_admin');
    $tenantAdmin = $makeUser('tenant_admin');
    $participant = $makeUser('user');
    $template = TtxScenarioTemplate::on('pgsql_owner')->create([
        'title' => 'RLS Revision', 'scenario' => 'Published', 'capability_codes' => ['EX-1'],
        'status' => 'published', 'next_revision_number' => 3,
    ]);
    $published = TtxScenarioRevision::on('pgsql_owner')->create([
        'scenario_template_id' => $template->id, 'revision_number' => 1,
        'status' => 'published', 'title' => 'RLS Published', 'scenario' => 'Published',
        'capability_codes' => ['EX-1'], 'published_at' => now(), 'created_by' => $platform->id,
    ]);
    $draft = TtxScenarioRevision::on('pgsql_owner')->create([
        'scenario_template_id' => $template->id, 'revision_number' => 2,
        'status' => 'draft', 'title' => 'RLS Secret Draft', 'scenario' => 'Secret',
        'capability_codes' => ['EX-1'], 'created_by' => $platform->id,
    ]);
    $owner->table('ttx_scenario_templates')->where('id', $template->id)->update([
        'current_published_revision_id' => $published->id,
        'current_draft_revision_id' => $draft->id,
    ]);

    $pdo = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s',
        config('database.connections.pgsql.host'),
        config('database.connections.pgsql.port'),
        config('database.connections.pgsql.database')),
        env('DB_APP_USERNAME'), env('DB_APP_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $selectFor = function (User $actor, string $role) use ($pdo, $tenant): array {
        $pdo->exec("SELECT set_config('app.role', ".$pdo->quote($role).', false)');
        $pdo->exec("SELECT set_config('app.user_id', ".$pdo->quote((string) $actor->id).', false)');
        $pdo->exec("SELECT set_config('app.tenant_id', ".$pdo->quote((string) $tenant->id).', false)');

        return $pdo->query('SELECT id, status FROM ttx_scenario_revisions ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    };

    try {
        expect($selectFor($platform, 'super_admin'))->toHaveCount(2)
            ->and($selectFor($tenantAdmin, 'tenant_admin'))->toBe([['id' => $published->id, 'status' => 'published']])
            ->and($selectFor($participant, 'user'))->toBe([]);
        $pdo->beginTransaction();
        $pdo->exec("SELECT set_config('app.role', 'tenant_admin', true)");
        $pdo->exec("SELECT set_config('app.user_id', ".$pdo->quote((string) $tenantAdmin->id).', true)');
        $pdo->exec("SELECT set_config('app.tenant_id', ".$pdo->quote((string) $tenant->id).', true)');
        expect(fn () => $pdo->exec("INSERT INTO ttx_scenario_revisions (scenario_template_id, revision_number, status, title, created_at, updated_at) VALUES ({$template->id}, 99, 'draft', 'Bypass', now(), now())"))
            ->toThrow(PDOException::class);
        $pdo->rollBack();
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $owner->statement('ALTER TABLE ttx_scenario_revisions DISABLE TRIGGER ttx_scenario_revisions_immutable');
        $owner->table('ttx_scenario_templates')->where('id', $template->id)->update([
            'current_published_revision_id' => null, 'current_draft_revision_id' => null,
        ]);
        $owner->table('ttx_scenario_revisions')->whereIn('id', [$published->id, $draft->id])->delete();
        $owner->statement('ALTER TABLE ttx_scenario_revisions ENABLE TRIGGER ttx_scenario_revisions_immutable');
        $owner->table('ttx_scenario_templates')->where('id', $template->id)->delete();
        User::on('pgsql_owner')->whereIn('id', [$platform->id, $tenantAdmin->id, $participant->id])->forceDelete();
        Tenant::on('pgsql_owner')->where('id', $tenant->id)->delete();
    }
});

test('rich content is sanitized and remains safe when cloned', function () {
    $admin = revisionPlatformAdmin();
    [$template] = revisionDraft($admin, [
        'scenario' => '<h3 class="hero">Keputusan</h3><script>alert(1)</script>',
    ]);
    app(TtxScenarioCatalogService::class)->addInject($admin, $template, [
        'title' => 'Konten aman',
        'description' => '<p><strong>Runbook</strong></p><img src=x onerror=alert(1)>',
        'capability_codes' => ['EX-1'],
    ]);
    $draft = $template->fresh()->currentDraftRevision;
    app(TtxScenarioCatalogService::class)->publish($admin, $template, $draft->id);
    $clone = app(TtxScenarioCatalogService::class)->createDraft($admin, $template);

    expect($clone->scenario)->toContain('<h3>Keputusan</h3>')->not->toContain('class=')->not->toContain('<script')
        ->and($clone->injects->first()->description)->toContain('<strong>Runbook</strong>')->not->toContain('<img');
});

test('tenant sees only published identity and cannot choose a revision', function () {
    [$tenant, $tenantAdmin] = revisionTenantAdmin();
    $admin = revisionPlatformAdmin();
    [$publishedTemplate] = revisionDraft($admin);
    revisionPublish($admin, $publishedTemplate);
    $draft = app(TtxScenarioCatalogService::class)->createDraft($admin, $publishedTemplate);
    app(TtxScenarioCatalogService::class)->updateDraft($admin, $publishedTemplate, [
        'title' => 'Judul rahasia draft', 'scenario' => 'Rahasia', 'objectives' => null,
        'scope' => null, 'capability_codes' => ['EX-1'],
    ]);
    [$draftOnly] = revisionDraft($admin, ['title' => 'Belum terbit']);

    $response = $this->actingAs($tenantAdmin)->get(route('tenant.ttx.scenarios.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Tenant/Ttx/Scenarios/Index')
            ->has('scenarios', 1)->where('scenarios.0.title', 'Insiden Akun')
            ->missing('scenarios.0.revision_number'));
    expect($response->getContent())->not->toContain('Judul rahasia draft')->not->toContain('Belum terbit');

    $this->post(route('tenant.ttx.scenarios.instantiate', $publishedTemplate), [
        'revision_id' => $draft->id, 'tenant_id' => Tenant::factory()->create()->id,
    ])->assertRedirect();
    $exercise = TtxExercise::sole();
    expect($exercise->tenant_id)->toBe($tenant->id)
        ->and($exercise->source_scenario_revision_id)->toBe($publishedTemplate->fresh()->current_published_revision_id)
        ->and($exercise->source_scenario_revision_id)->not->toBe($draft->id);
    $this->post(route('tenant.ttx.scenarios.instantiate', $draftOnly))->assertNotFound();
});

test('new publication preserves old exercise inject and session snapshots', function () {
    [, $tenantAdmin] = revisionTenantAdmin();
    $admin = revisionPlatformAdmin();
    [$template] = revisionDraft($admin);
    $revisionOne = revisionPublish($admin, $template);
    $firstExercise = app(TtxScenarioCatalogService::class)->instantiate($tenantAdmin, $template);
    attachTtxTestPlaybook($firstExercise);
    $session = app(TtxSessionService::class)->create($tenantAdmin, $firstExercise->fresh(), 'Sesi historis');
    $beforeExercise = $firstExercise->fresh()->scenario;
    $beforeInject = $firstExercise->injects()->first()->description;
    $beforeSession = $session->fresh()->exercise_snapshot;

    $draftTwo = app(TtxScenarioCatalogService::class)->createDraft($admin, $template);
    app(TtxScenarioCatalogService::class)->updateDraft($admin, $template, [
        'title' => 'Insiden Akun Revisi', 'scenario' => 'Narasi revisi dua.',
        'objectives' => 'Tujuan revisi.', 'scope' => 'Scope revisi',
        'capability_codes' => ['EX-1', 'EX-2'],
    ]);
    app(TtxScenarioCatalogService::class)->updateInject($admin, $template, $draftTwo->injects->first(), [
        'title' => 'Inject revisi', 'description' => '<p>Isi revisi.</p>', 'capability_codes' => ['EX-1'],
    ]);
    $revisionTwo = app(TtxScenarioCatalogService::class)->publish($admin, $template, $draftTwo->id);
    $secondExercise = app(TtxScenarioCatalogService::class)->instantiate($tenantAdmin, $template);

    expect($revisionOne->fresh()->title)->toBe('Insiden Akun')
        ->and($firstExercise->fresh()->scenario)->toBe($beforeExercise)
        ->and($firstExercise->injects()->first()->description)->toBe($beforeInject)
        ->and($session->fresh()->exercise_snapshot)->toBe($beforeSession)
        ->and($secondExercise->source_scenario_revision_id)->toBe($revisionTwo->id)
        ->and($secondExercise->title)->toBe('Insiden Akun Revisi');
});

test('archive preserves history but blocks catalog and instantiation', function () {
    [, $tenantAdmin] = revisionTenantAdmin();
    $admin = revisionPlatformAdmin();
    [$template] = revisionDraft($admin);
    $published = revisionPublish($admin, $template);
    $exercise = app(TtxScenarioCatalogService::class)->instantiate($tenantAdmin, $template);
    app(TtxScenarioCatalogService::class)->archive($admin, $template);

    expect($template->fresh()->status)->toBe('archived')
        ->and($template->fresh()->current_published_revision_id)->toBe($published->id)
        ->and($published->fresh()->status)->toBe('published')
        ->and($exercise->fresh())->not->toBeNull();
    $this->actingAs($tenantAdmin)->get(route('tenant.ttx.scenarios.index'))
        ->assertInertia(fn (Assert $page) => $page->has('scenarios', 0));
    $this->post(route('tenant.ttx.scenarios.instantiate', $template))->assertNotFound();
    $this->assertDatabaseHas('audit_logs', ['action' => 'ttx.scenario.archived']);
});

test('archive wins a stale publish race without moving revision pointers', function () {
    $admin = revisionPlatformAdmin();
    [$template] = revisionDraft($admin);
    $published = revisionPublish($admin, $template);
    $draft = app(TtxScenarioCatalogService::class)->createDraft($admin, $template);

    app(TtxScenarioCatalogService::class)->archive($admin, $template);

    expect(fn () => app(TtxScenarioCatalogService::class)->publish($admin, $template, $draft->id))
        ->toThrow(HttpException::class);
    expect($template->fresh()->current_published_revision_id)->toBe($published->id)
        ->and($template->fresh()->current_draft_revision_id)->toBe($draft->id)
        ->and($published->fresh()->status)->toBe('published')
        ->and($draft->fresh()->status)->toBe('draft')
        ->and(DB::table('audit_logs')->where('action', 'ttx.scenario.published')->count())->toBe(1);
});

test('wrong roles cannot author and participant cannot browse catalog', function () {
    [$tenant, $tenantAdmin] = revisionTenantAdmin();
    $learner = User::factory()->create(['tenant_id' => $tenant->id]);
    $inactive = User::factory()->superAdmin()->create(['is_active' => false]);
    foreach ([$tenantAdmin, $learner, $inactive] as $actor) {
        $this->actingAs($actor)->post(route('platform.ttx.scenarios.store'), [
            'title' => 'Ditolak', 'scenario' => 'Ditolak', 'capability_codes' => ['EX-1'],
        ])->assertForbidden();
        $this->get(route('platform.ttx.scenarios.index'))->assertForbidden();
    }
    $this->actingAs($learner)->get(route('tenant.ttx.scenarios.index'))->assertForbidden();
    expect(TtxScenarioTemplate::count())->toBe(0);
});

test('platform list exposes revision state without tenant exercises', function () {
    $admin = revisionPlatformAdmin();
    [$template] = revisionDraft($admin);
    revisionPublish($admin, $template);
    app(TtxScenarioCatalogService::class)->createDraft($admin, $template);
    TtxExercise::create(['tenant_id' => Tenant::factory()->create()->id, 'title' => 'Exercise privat']);

    $response = $this->actingAs($admin)->get(route('platform.ttx.scenarios.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Platform/Ttx/Scenarios/Index')
            ->where('scenarios.0.published_revision_number', 1)
            ->where('scenarios.0.draft_revision_number', 2));
    expect($response->getContent())->not->toContain('Exercise privat');
});
