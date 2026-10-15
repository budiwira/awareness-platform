<?php

use App\Models\CaseScene;
use App\Models\CaseStudy;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('super admin can inspect legacy case studies in read only mode', function () {
    $super = User::factory()->superAdmin()->create();
    $case = CaseStudy::create(['title' => 'Arsip Ransomware', 'difficulty' => 'beginner', 'duration_minutes' => 10]);

    $this->actingAs($super)->get(route('platform.cases.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Platform/CaseStudies/Index')
            ->where('cases.0.id', $case->id));
    $this->actingAs($super)->get(route('platform.cases.show', $case))->assertOk();
});

test('standalone case study creation is retired without mutation or audit', function () {
    $super = User::factory()->superAdmin()->create();

    $this->actingAs($super)->post(route('platform.cases.store'), [
        'title' => 'Insiden Ransomware',
        'difficulty' => 'intermediate',
        'duration_minutes' => 20,
    ])->assertStatus(409);

    $this->assertDatabaseMissing('case_studies', ['title' => 'Insiden Ransomware']);
    $this->assertDatabaseMissing('audit_logs', ['action' => 'case.created']);
});

test('standalone scene creation is retired without mutation', function () {
    $super = User::factory()->superAdmin()->create();
    $case = CaseStudy::create(['title' => 'C', 'difficulty' => 'beginner', 'duration_minutes' => 10]);

    $this->actingAs($super)->post(route('platform.cases.scenes.store', $case), [
        'situation' => 'Karyawan menerima email mencurigakan.',
        'options' => [
            ['text' => 'Lapor ke tim IT', 'quality' => 'best', 'feedback' => 'Benar.'],
            ['text' => 'Klik link', 'quality' => 'poor', 'feedback' => 'Berbahaya.'],
        ],
    ])->assertStatus(409);

    expect(CaseScene::where('case_study_id', $case->id)->exists())->toBeFalse();
});

test('legacy publish and archive actions are retired without changing status', function (string $action) {
    $super = User::factory()->superAdmin()->create();
    $case = CaseStudy::create([
        'title' => 'C', 'difficulty' => 'beginner', 'duration_minutes' => 10, 'status' => 'draft',
    ]);

    $this->actingAs($super)->post(route("platform.cases.{$action}", $case))->assertStatus(409);

    expect($case->fresh()->status)->toBe('draft');
})->with(['publish', 'archive']);

test('tenant admin cannot access or mutate legacy case study management', function () {
    $admin = User::factory()->tenantAdmin()->create();

    $this->actingAs($admin)->get(route('platform.cases.index'))->assertForbidden();
    $this->actingAs($admin)->post(route('platform.cases.store'), [])->assertForbidden();
});
