<?php

use Illuminate\Support\Facades\Route;

test('primary authenticated navigation uses the consolidated learner information architecture', function () {
    $layout = file_get_contents(resource_path('js/Layouts/AppLayout.vue'));

    expect($layout)
        ->toContain("{ label: 'Courses', route: 'platform.courses.index', icon: 'courses' }")
        ->not->toContain("label: 'Training Modules', route: 'platform.modules.index'")
        ->not->toContain("label: 'Quizzes', route: 'platform.quizzes.index'")
        ->toContain("{ label: 'Penugasan Course', route: 'tenant.course-assignments.index', icon: 'courses' }")
        ->toContain("{ label: 'Penugasan Learning Path', route: 'tenant.learning-path-assignments.index'")
        ->toContain("{ label: 'Pembelajaran Saya', route: 'user.courses.index', icon: 'courses' }")
        ->toContain("{ section: 'Riwayat', subdued: true, items: [")
        ->toContain("{ label: 'Training Legacy', route: 'tenant.assignments.index', icon: 'legacy', secondary: true }")
        ->toContain("{ section: 'Beranda', items: [")
        ->toContain("{ label: 'Security Labs (CTF)', route: 'user.ctf.index', activePrefixes: ['/me/ctf']")
        ->toContain("{ label: 'Hasil & Progres', route: 'user.learning-history.index', icon: 'history' }")
        ->toContain("{ label: 'Badge', route: 'user.badges.index', icon: 'badge', secondary: true }")
        ->toContain("{ section: 'Riwayat', subdued: true, items: [")
        ->toContain("{ label: 'Riwayat Training Legacy', route: 'user.training.index'")
        ->toContain('page.props.legacy_learning?.has_active || page.props.legacy_learning?.has_history')
        ->toContain(':href="route(dashboardRoute)"')
        ->toContain(':href="route(\'profile.edit\')"')
        ->toContain('aria-label="Buka menu navigasi"')
        ->not->toContain('Sidebar desktop')
        ->not->toContain("isLearner ? '' : 'lg:hidden'")
        ->not->toContain("{ label: 'Program Saya', route: 'user.programs.index'")
        ->not->toContain("{ label: 'Studi Kasus', route: 'user.cases.index'")
        ->not->toContain("{ label: 'CTF Events Saya', route: 'user.ctf.events.index'")
        ->not->toContain("{ label: 'Skor Saya', route: 'user.score'")
        ->not->toContain("{ label: 'Leaderboard', route: 'user.leaderboard.index'")
        ->not->toContain("{ label: 'Penugasan Pelatihan'")
        ->not->toContain("{ label: 'Training', route: 'user.training.index' }");
});

test('legacy learning pages present Course as primary and terminal evidence as read only', function () {
    $learnerIndex = file_get_contents(resource_path('js/Pages/User/MyTraining/Index.vue'));
    $learnerShow = file_get_contents(resource_path('js/Pages/User/MyTraining/Show.vue'));
    $platformModules = file_get_contents(resource_path('js/Pages/Platform/TrainingModules/Index.vue'));

    expect($learnerIndex)
        ->toContain('Course adalah alur utama')
        ->toContain('Riwayat training legacy')
        ->toContain('Catatan selesai atau dibatalkan tidak dapat diubah maupun dibuka kembali.')
        ->and($learnerShow)
        ->toContain('Riwayat training legacy')
        ->toContain('tidak diubah menjadi Learning Gain Course')
        ->and($platformModules)
        ->toContain('Authoring legacy dihentikan')
        ->toContain('Buka Course Builder')
        ->not->toContain("route('platform.modules.create')");
});

test('current dashboards and user management lead to Course workflows without legacy KPI overload', function () {
    $tenantDashboard = file_get_contents(resource_path('js/Pages/Tenant/Dashboard.vue'));
    $learnerDashboard = file_get_contents(resource_path('js/Pages/User/Dashboard.vue'));
    $tenantUsers = file_get_contents(resource_path('js/Pages/Tenant/Users/Index.vue'));

    expect($tenantDashboard)
        ->toContain("route('tenant.course-assignments.index')")
        ->toContain('Tugaskan Course terbit ke learner.')
        ->not->toContain("route('tenant.assignments.index')")
        ->and($learnerDashboard)
        ->toContain(':href="dashboard.primary_action.action_url"')
        ->toContain('dashboard.needs_attention.visible')
        ->toContain('props.dashboard?.learning_outcome?.learning_gain')
        ->toContain("route('user.learning-history.index')")
        ->toContain('legacyLearning.has_active || legacyLearning.has_history')
        ->not->toContain('dashboard.action_required')
        ->not->toContain('dashboard.awareness_score')
        ->not->toContain('dashboard.learning_summary')
        ->not->toContain('dashboard.recent_achievement')
        ->and($tenantUsers)
        ->toContain('Course diberikan melalui halaman Penugasan Course.');
});

test('learner Dashboard presentation keeps the locked action first hierarchy and accessible semantics', function () {
    $dashboard = file_get_contents(resource_path('js/Pages/User/Dashboard.vue'));

    expect(substr_count($dashboard, '<h1'))->toBe(1)
        ->and(strpos($dashboard, 'data-testid="primary-action"'))->toBeLessThan(strpos($dashboard, 'data-testid="needs-attention"'))
        ->and(strpos($dashboard, 'data-testid="needs-attention"'))->toBeLessThan(strpos($dashboard, 'data-testid="learning-outcome"'))
        ->and(strpos($dashboard, 'data-testid="learning-outcome"'))->toBeLessThan(strpos($dashboard, 'data-testid="security-activities"'))
        ->and($dashboard)
        ->toContain('role="progressbar"')
        ->toContain(':aria-valuetext=')
        ->toContain('gain > 0 ? `+${gain}`')
        ->toContain("return 'Tidak berubah dari baseline.'")
        ->toContain('Menurun ${Math.abs(gain)} poin persentase.')
        ->toContain("return 'Belum tersedia'")
        ->toContain("entitledFeatures.value.includes('ctf')")
        ->toContain("entitledFeatures.value.includes('ttx')")
        ->toContain("route('user.certificates.index')")
        ->toContain("route('user.badges.index')")
        ->not->toContain('Phishing')
        ->not->toContain('Leaderboard')
        ->not->toContain('Human Risk')
        ->not->toContain('Awareness Score');
});

test('Manage Access keeps feature controls primary and marks module overrides as legacy compatibility', function () {
    $access = file_get_contents(resource_path('js/Pages/Platform/Tenants/UserAccess.vue'));

    expect($access)
        ->toContain('Akses fitur pengguna')
        ->toContain('Kontrol Course tidak tersedia di halaman ini.')
        ->toContain('Kontrol Training legacy')
        ->toContain('Ini tidak memberikan akses Course.')
        ->not->toContain('>Akses modul<');
});

test('legacy Training routes remain registered for compatibility', function () {
    expect(Route::has('platform.modules.index'))->toBeTrue()
        ->and(Route::has('platform.quizzes.index'))->toBeTrue()
        ->and(Route::has('tenant.assignments.index'))->toBeTrue()
        ->and(Route::has('user.training.index'))->toBeTrue()
        ->and(Route::has('user.training.quiz'))->toBeTrue();
});

test('destinations removed from primary navigation retain their contextual routes', function () {
    $ctfIndex = file_get_contents(resource_path('js/Pages/User/Ctf/Index.vue'));

    expect(Route::has('user.programs.index'))->toBeTrue()
        ->and(Route::has('user.cases.index'))->toBeTrue()
        ->and(Route::has('user.score'))->toBeTrue()
        ->and(Route::has('user.leaderboard.index'))->toBeTrue()
        ->and(Route::has('user.ctf.events.index'))->toBeTrue()
        ->and(Route::has('user.ctf.leaderboard'))->toBeTrue()
        ->and(Route::has('user.badges.index'))->toBeTrue()
        ->and($ctfIndex)->toContain("route('user.ctf.events.index')")
        ->toContain("route('user.ctf.leaderboard')");
});

test('Course assignment UI has deterministic success and failure feedback contracts', function () {
    $assignment = file_get_contents(resource_path('js/Pages/Tenant/CourseAssignments/Index.vue'));
    $layout = file_get_contents(resource_path('js/Layouts/AppLayout.vue'));

    expect($assignment)
        ->toContain('preserveState: page => Object.keys(page.props.errors ?? {}).length > 0')
        ->toContain("requestError.value = 'Periksa kembali learner dan Course yang dipilih.'")
        ->toContain('toast.error(requestError.value)')
        ->toContain('aria-live="assertive"')
        ->and($layout)
        ->toContain('watch(() => page.props.flash?.success')
        ->toContain('toast.success(message)');
});
