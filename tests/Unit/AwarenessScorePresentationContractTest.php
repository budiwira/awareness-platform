<?php

test('My Score distinguishes unassessed evidence from evaluated zero', function () {
    $page = file_get_contents(dirname(__DIR__, 2).'/resources/js/Pages/User/MyScore/Index.vue');

    expect($page)
        ->toContain('v-if="score.assessed"')
        ->toContain('Belum Dinilai')
        ->toContain("item.evaluated ? item.score : 'Belum Dinilai'")
        ->toContain('item.evaluated ? progressBarColor(item.score)')
        ->toContain('role="status"');
});

test('Awareness leaderboard has loading error empty unassessed and assessed presentation states', function () {
    $page = file_get_contents(dirname(__DIR__, 2).'/resources/js/Pages/User/Leaderboard.vue');

    expect($page)
        ->toContain('aria-label="Memuat leaderboard"')
        ->toContain('role="alert"')
        ->toContain('Belum ada peserta yang dinilai')
        ->toContain("currentUserData.status === 'assessed'")
        ->toContain('currentUserPosition ? `#${currentUserPosition}` : \'—\'')
        ->toContain('totalEligibleRankedParticipants')
        ->toContain('totalOptedInPopulation')
        ->not->toContain('getTierLabel')
        ->not->toContain('getTierColor')
        ->not->toContain('entry.avatar_path')
        ->not->toContain('Perlu Perbaikan')
        ->not->toContain("return 'Cukup'")
        ->not->toContain("return 'Baik'");
});

test('Course first Dashboard remains free of an Awareness Score presentation card', function () {
    $dashboard = file_get_contents(dirname(__DIR__, 2).'/resources/js/Pages/User/Dashboard.vue');

    expect($dashboard)
        ->not->toContain('dashboard.awareness_score')
        ->not->toContain('Awareness Score');
});
