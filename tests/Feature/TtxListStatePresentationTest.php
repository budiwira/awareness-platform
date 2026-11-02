<?php

test('tabletop list surfaces distinguish loading empty error retry and filtered states', function () {
    $learner = file_get_contents(resource_path('js/Pages/User/Ttx/Index.vue'));
    $sessions = file_get_contents(resource_path('js/Pages/Tenant/Ttx/Sessions/Index.vue'));
    $exercises = file_get_contents(resource_path('js/Pages/Tenant/Ttx/Exercises/Index.vue'));

    expect($learner)
        ->toContain('Memuat daftar Session Tabletop')
        ->toContain('Belum ada sesi Tabletop')
        ->toContain('Daftar Session tidak dapat dimuat. Coba lagi.')
        ->toContain('Coba Lagi')
        ->toContain('Akses Tabletop dijeda')
        ->and($sessions)
        ->toContain('Memuat daftar Session')
        ->toContain('Belum ada Session')
        ->toContain('Tidak ada Session yang cocok')
        ->toContain('Daftar Session tidak dapat dimuat. Coba lagi.')
        ->toContain('Semua status', 'Semua fasilitator', 'Hapus filter')
        ->toContain('Jadwal informatif', 'Fasilitator')
        ->and($exercises)
        ->toContain('Memuat daftar Exercise')
        ->toContain('Belum ada Exercise')
        ->toContain('Daftar Exercise tidak dapat dimuat. Coba lagi.')
        ->toContain('Coba Lagi');
});

test('learner tabletop actions remain lifecycle specific without fabricated progress', function () {
    $controller = file_get_contents(app_path('Http/Controllers/User/TtxSessionController.php'));
    $learner = file_get_contents(resource_path('js/Pages/User/Ttx/Index.vue'));

    expect($controller)
        ->toContain("'ready' => 'Lihat Sesi & Bersiap'")
        ->toContain("'in_progress' => 'Lanjutkan Session'")
        ->toContain("'paused' => 'Lihat Status Session'")
        ->toContain("'debrief' => 'Lihat Status Debrief'")
        ->toContain("'completed' => 'Lihat Hasil'")
        ->toContain("'cancelled' => 'Lihat Status Dihentikan'")
        ->and($learner)
        ->not->toContain('progress', 'persen', 'percentage');
});
