<?php

use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TtxExercise;
use App\Models\TtxScore;
use App\Models\TtxTeam;
use App\Models\TtxTeamMember;
use App\Models\User;
use Inertia\Testing\AssertableInertia;

function makeTtxLifecycleFixture(): array
{
    $tenant = Tenant::factory()->create();
    $package = Package::create([
        'name' => 'Lif-'.uniqid(),
        'slug' => 'lif-'.uniqid(),
        'price_monthly' => 100,
        'max_users' => 100,
        'features' => ['ttx'],
        'includes_all_modules' => false,
        'is_active' => true,
    ]);
    Subscription::create([
        'tenant_id' => $tenant->id,
        'package_id' => $package->id,
        'status' => 'active',
        'started_at' => now(),
    ]);

    return [
        $tenant,
        User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]),
        User::factory()->create(['tenant_id' => $tenant->id]),
    ];
}

test('legacy lifecycle mutations are read only and preserve historical exercise data', function () {
    $tenant = Tenant::factory()->create();
    $Package = Package::create(['name' => 'Lif-'.uniqid(), 'slug' => 'lif-'.uniqid(), 'price_monthly' => 100, 'max_users' => 100, 'features' => ['ttx'], 'includes_all_modules' => false, 'is_active' => true]);
    Subscription::create(['tenant_id' => $tenant->id, 'package_id' => $Package->id, 'status' => 'active', 'started_at' => now()]);
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $member = User::factory()->create(['tenant_id' => $tenant->id]);

    // 1. Create exercise (planning)
    $this->actingAs($admin)
        ->post(route('tenant.ttx.exercises.store'), ['title' => 'TTX Lifecycle'])
        ->assertRedirect();
    $ex = TtxExercise::first();
    expect($ex->phase)->toBe('planning');

    // 2. Team + member
    $this->actingAs($admin)
        ->post(route('tenant.ttx.teams.store', $ex), ['name' => 'Tim Incident Response'])
        ->assertRedirect();
    $team = TtxTeam::first();

    $this->actingAs($admin)
        ->post(route('tenant.ttx.teams.members.store', $team), ['user_id' => $member->id, 'role_in_team' => 'lead'])
        ->assertRedirect();

    $this->actingAs($admin)->postJson(route('tenant.ttx.exercises.advance', $ex))
        ->assertStatus(409)
        ->assertJsonPath('code', 'legacy_ttx_runtime_read_only');

    $this->actingAs($admin)->postJson(route('tenant.ttx.exercises.evaluate.store', $ex), [
        'aar_notes' => 'Tidak boleh mengganti histori.',
        'corrective_actions' => "Perbarui SOP eskalasi\nLatihan komunikasi rutin",
        'scores' => [$member->id => 90],
    ])->assertStatus(409)->assertJson([
        'code' => 'legacy_ttx_runtime_read_only',
        'message' => 'Runtime Tabletop lama bersifat hanya-baca. Gunakan Tabletop Sessions untuk menjalankan latihan.',
    ]);

    expect($ex->fresh()->phase)->toBe('planning')
        ->and($ex->fresh()->aar_notes)->toBeNull();
    $this->assertDatabaseCount('ttx_scores', 0);
    $this->assertDatabaseMissing('audit_logs', ['action' => 'ttx.phase_advanced']);
    $this->assertDatabaseMissing('audit_logs', ['action' => 'ttx.evaluated']);
});

test('legacy evaluation reads historical scores while writes remain rejected', function () {
    [$tenant, $admin, $member] = makeTtxLifecycleFixture();
    $exercise = TtxExercise::create([
        'tenant_id' => $tenant->id,
        'title' => 'Historical evaluation',
        'phase' => 'completed',
        'aar_notes' => 'Catatan historis',
        'corrective_actions' => ['Tindakan historis'],
    ]);
    $team = TtxTeam::create(['tenant_id' => $tenant->id, 'exercise_id' => $exercise->id, 'name' => 'Team']);
    TtxTeamMember::create(['tenant_id' => $tenant->id, 'team_id' => $team->id, 'user_id' => $member->id, 'role_in_team' => 'member']);
    TtxScore::create([
        'tenant_id' => $tenant->id,
        'exercise_id' => $exercise->id,
        'user_id' => $member->id,
        'score' => 88,
    ]);

    $this->actingAs($admin)->get(route('tenant.ttx.exercises.evaluate', $exercise))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Tenant/Ttx/Exercises/Evaluate')
            ->where('exercise.aar_notes', 'Catatan historis')
            ->where("scores.{$member->id}", 88));

    $this->actingAs($admin)->postJson(route('tenant.ttx.exercises.evaluate.store', $exercise), [
        'aar_notes' => 'Percobaan perubahan',
        'scores' => [$member->id => 10],
    ])->assertStatus(409)->assertJsonPath('code', 'legacy_ttx_runtime_read_only');

    expect($exercise->fresh()->aar_notes)->toBe('Catatan historis');
    $this->assertDatabaseHas('ttx_scores', [
        'tenant_id' => $tenant->id,
        'exercise_id' => $exercise->id,
        'user_id' => $member->id,
        'score' => 88,
    ]);
    $this->assertDatabaseCount('ttx_scores', 1);
});
