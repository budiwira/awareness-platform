<?php

use Illuminate\Support\Facades\Route;

test('primary authenticated navigation is Course first with explicit legacy compatibility paths', function () {
    $layout = file_get_contents(resource_path('js/Layouts/AppLayout.vue'));

    expect($layout)
        ->toContain("{ label: 'Courses', route: 'platform.courses.index', icon: 'courses' }")
        ->not->toContain("label: 'Training Modules', route: 'platform.modules.index'")
        ->not->toContain("label: 'Quizzes', route: 'platform.quizzes.index'")
        ->toContain("{ label: 'Penugasan Course', route: 'tenant.course-assignments.index' }")
        ->toContain("{ label: 'Pembelajaran Saya', route: 'user.courses.index', icon: 'courses' }")
        ->toContain("{ label: 'Program Saya', route: 'user.programs.index', icon: 'paths' }")
        ->toContain("{ section: 'Kompatibilitas', items: [")
        ->toContain("{ label: 'Training Legacy', route: 'tenant.assignments.index' }")
        ->toContain("{ label: 'Training Legacy', route: 'user.training.index', icon: 'legacy' }")
        ->toContain('page.props.legacy_learning?.has_records')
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

test('current dashboards and user management lead to Course workflows without relabeling score history', function () {
    $tenantDashboard = file_get_contents(resource_path('js/Pages/Tenant/Dashboard.vue'));
    $learnerDashboard = file_get_contents(resource_path('js/Pages/User/Dashboard.vue'));
    $tenantUsers = file_get_contents(resource_path('js/Pages/Tenant/Users/Index.vue'));

    expect($tenantDashboard)
        ->toContain("route('tenant.course-assignments.index')")
        ->toContain('Tugaskan Course terbit ke learner.')
        ->not->toContain("route('tenant.assignments.index')")
        ->and($learnerDashboard)
        ->toContain("route('user.courses.index')")
        ->toContain('Lanjutkan pembelajaran')
        ->not->toContain("route('user.training.index')")
        ->and($tenantUsers)
        ->toContain('Course diberikan melalui halaman Penugasan Course.');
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
