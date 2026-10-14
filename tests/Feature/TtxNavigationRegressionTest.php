<?php

use App\Models\Tenant;
use App\Models\User;

test('tenant tabletop navigation exposes the approved discovery journey', function () {
    $layout = file_get_contents(resource_path('js/Layouts/AppLayout.vue'));
    $tabletopNav = file_get_contents(resource_path('js/Components/TabletopNav.vue'));

    expect($layout)
        ->toContain("label: 'Tabletop Scenarios', route: 'platform.ttx.scenarios.index'")
        ->toContain("{ label: 'Tabletop', route: 'tenant.ttx.sessions.index', activePrefix: '/tenant/ttx'")
        ->toContain("{ label: 'Tabletop — My Exercises', route: 'user.ttx.index'")
        ->not->toContain("label: 'Katalog Skenario', route: 'tenant.ttx.scenarios.index'");

    expect($tabletopNav)
        ->toContain("label: 'Katalog Skenario', route: 'tenant.ttx.scenarios.index'")
        ->toContain("label: 'Exercise', route: 'tenant.ttx.exercises.index'")
        ->toContain("label: 'Playbook', route: 'tenant.ttx.index'")
        ->toContain("label: 'Sessions', route: 'tenant.ttx.sessions.index'")
        ->toContain('currentPath.value.startsWith(`${item.prefix}/`)')
        ->toContain(":aria-current=\"activeKey === item.key ? 'page' : undefined\"")
        ->not->toContain('runbook');
});

test('tenant tabletop destinations use the single contextual navigation', function (string $page) {
    expect(file_get_contents(resource_path($page)))->toContain("import TabletopNav from '@/Components/TabletopNav.vue'")
        ->toContain('<TabletopNav />');
})->with([
    'scenario catalog' => 'js/Pages/Tenant/Ttx/Scenarios/Index.vue',
    'exercise index' => 'js/Pages/Tenant/Ttx/Exercises/Index.vue',
    'exercise detail' => 'js/Pages/Tenant/Ttx/Exercises/Show.vue',
    'playbook index' => 'js/Pages/Tenant/Ttx/Index.vue',
    'playbook detail' => 'js/Pages/Tenant/Ttx/PlaybookShow.vue',
    'sessions' => 'js/Pages/Tenant/Ttx/Sessions/Index.vue',
]);

test('learner and platform admin cannot access tenant tabletop management destinations', function (string $routeName) {
    $tenant = Tenant::factory()->create();
    grantTtxTestEntitlement($tenant);
    $learner = User::factory()->create(['tenant_id' => $tenant->id]);
    $platformAdmin = User::factory()->superAdmin()->create();

    $this->actingAs($learner)->get(route($routeName))->assertForbidden();
    $this->actingAs($platformAdmin)->get(route($routeName))->assertForbidden();
})->with([
    'scenario catalog' => 'tenant.ttx.scenarios.index',
    'exercise management' => 'tenant.ttx.exercises.index',
    'playbook management' => 'tenant.ttx.index',
]);
