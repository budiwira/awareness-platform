<?php

use App\Models\Tenant;
use App\Models\TtxExercise;
use App\Models\TtxInject;
use App\Models\TtxPlaybook;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('sessions index reports each prerequisite state without changing its queries', function (bool $withExercise, bool $withPlaybook) {
    $tenant = Tenant::factory()->create();
    grantTtxTestEntitlement($tenant);
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);

    if ($withExercise) {
        $exercise = TtxExercise::create(['tenant_id' => $tenant->id, 'title' => 'Ransomware Internal']);
        TtxInject::create([
            'tenant_id' => $tenant->id,
            'exercise_id' => $exercise->id,
            'order' => 1,
            'title' => 'Deteksi awal',
            'description' => 'Tim menerima peringatan ransomware.',
        ]);
    }

    if ($withPlaybook) {
        TtxPlaybook::create([
            'tenant_id' => $tenant->id,
            'title' => 'Respons Ransomware',
            'is_active' => true,
        ]);
    }

    $this->actingAs($admin)->get(route('tenant.ttx.sessions.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Tenant/Ttx/Sessions/Index')
            ->has('scenarios', $withExercise ? 1 : 0)
            ->has('playbooks', $withPlaybook ? 1 : 0));
})->with([
    'neither exists' => [false, false],
    'only Playbook exists' => [false, true],
    'only Exercise exists' => [true, false],
    'both exist' => [true, true],
]);

test('session creation surface explains missing prerequisites and truthful terminology', function () {
    $page = file_get_contents(resource_path('js/Pages/Tenant/Ttx/Sessions/Index.vue'));

    expect($page)
        ->toContain('Belum ada Exercise yang dapat digunakan.')
        ->toContain('Lihat Katalog Skenario')
        ->toContain('Belum ada Playbook aktif.')
        ->toContain('Buat Playbook')
        ->toContain('Sebelum membuat Session')
        ->toContain('Exercise dibuat dari skenario yang dipilih melalui Katalog Skenario.')
        ->toContain('Jadwal bersifat informasi. Session dimulai secara manual oleh fasilitator.')
        ->toContain('v-if="!prerequisitesReady"')
        ->toContain('<template v-else>')
        ->not->toContain('class="text-sm font-medium t-ink">Skenario');
});
