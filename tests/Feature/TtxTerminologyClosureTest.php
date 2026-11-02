<?php

use App\Enums\UserRole;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('product role labels stay distinct from internal authorization identifiers', function () {
    expect(UserRole::SuperAdmin->value)->toBe('super_admin')
        ->and(UserRole::SuperAdmin->label())->toBe('Platform Admin')
        ->and(UserRole::TenantAdmin->value)->toBe('tenant_admin')
        ->and(UserRole::TenantAdmin->label())->toBe('Tenant Admin')
        ->and(UserRole::User->value)->toBe('user')
        ->and(UserRole::User->label())->toBe('Learner');
});

test('platform header receives the product label while authorization keeps super admin', function () {
    $platformAdmin = User::factory()->superAdmin()->create();

    $this->actingAs($platformAdmin)
        ->get(route('platform.dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('auth.user.role', 'super_admin')
            ->where('auth.user.role_label', 'Platform Admin'));
});

test('active TTX product copy explains publication and canonical entity boundaries', function () {
    $platformIndex = file_get_contents(resource_path('js/Pages/Platform/Ttx/Scenarios/Index.vue'));
    $platformEditor = file_get_contents(resource_path('js/Pages/Platform/Ttx/Scenarios/Editor.vue'));
    $playbook = file_get_contents(resource_path('js/Pages/Tenant/Ttx/PlaybookShow.vue'));
    $playbookIndex = file_get_contents(resource_path('js/Pages/Tenant/Ttx/Index.vue'));
    $exerciseIndex = file_get_contents(resource_path('js/Pages/Tenant/Ttx/Exercises/Index.vue'));
    $exercise = file_get_contents(resource_path('js/Pages/Tenant/Ttx/Exercises/Show.vue'));
    $legacyEvaluation = file_get_contents(resource_path('js/Pages/Tenant/Ttx/Exercises/Evaluate.vue'));
    $sessions = file_get_contents(resource_path('js/Pages/Tenant/Ttx/Sessions/Index.vue'));
    $learnerSessions = file_get_contents(resource_path('js/Pages/User/Ttx/Index.vue'));

    expect($platformIndex)->toContain('Katalog Skenario Tenant Admin')
        ->not->toContain('admin tenant')
        ->and($platformEditor)->toContain('dapat digunakan untuk membuat Exercise organisasi')
        ->and($playbook)->toContain('Session yang sudah ada tetap menggunakan snapshotnya')
        ->not->toContain('Session existing')
        ->and($playbookIndex)->toContain('Runbook lama tersedia hanya untuk membaca bukti historis.')
        ->not->toContain('Tambah Runbook legacy')
        ->and($exerciseIndex)->toContain('Exercise adalah konteks persiapan organisasi yang dibuat dari skenario terbit.')
        ->toContain('Pilih dari Katalog Skenario')
        ->not->toContain('Buat Exercise Kustom')
        ->and($exercise)->toContain('Pilih Learner')
        ->and($legacyEvaluation)->toContain('Evaluasi historis hanya-baca')
        ->toContain('Skor dan AAR lama dipertahankan.')
        ->and($sessions)->toContain('Buat Session')
        ->not->toContain('Buat session')
        ->and($learnerSessions)->toContain('Session Tabletop Saya')
        ->toContain('Jadwal informatif:')
        ->not->toContain('Exercise Room');
});
