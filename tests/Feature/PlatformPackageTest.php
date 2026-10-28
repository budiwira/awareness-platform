<?php

use App\Models\Package;
use App\Models\TrainingModule;
use App\Models\User;
use App\Services\CoursePublicationService;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../Support/CourseCurriculum.php';

test('super admin can create Package', function () {
    $super = User::factory()->superAdmin()->create();

    $this->actingAs($super)
        ->post(route('platform.packages.store'), [
            'name' => 'Business',
            'price_monthly' => 2000,
            'max_users' => 50,
            'features' => ['training', 'ttx'],
        ])
        ->assertRedirect(route('platform.packages.index'));

    $this->assertDatabaseHas('packages', ['slug' => 'business', 'max_users' => 50]);
});

test('tenant admin cannot access packages', function () {
    $admin = User::factory()->tenantAdmin()->create();

    $this->actingAs($admin)->get(route('platform.packages.index'))->assertForbidden();
});

test('Package management projects published Course entitlements while preserving legacy modules', function () {
    $super = User::factory()->superAdmin()->create();
    [$course, $version, $module] = curriculumDraft($super, 'package-course-ui');
    $course->forceFill(['current_draft_version_id' => $version->id])->save();
    attachCourseTestAwareness($version);
    curriculumArticle($module);
    app(CoursePublicationService::class)->publish($super, $course, $version);
    $legacyModule = TrainingModule::create([
        'title' => 'Legacy Compatibility Module',
        'content' => 'Legacy content',
        'duration_minutes' => 10,
        'is_active' => true,
        'status' => 'published',
    ]);
    $package = Package::create([
        'name' => 'Course First',
        'slug' => 'course-first-'.uniqid(),
        'price_monthly' => 100,
        'max_users' => 10,
        'features' => ['training'],
        'includes_all_modules' => false,
        'is_active' => true,
    ]);
    $package->modules()->attach($legacyModule);
    $package->courses()->attach($course, ['created_by' => $super->id, 'created_at' => now()]);

    $this->actingAs($super)
        ->get(route('platform.packages.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Platform/Packages/Index')
            ->where('packages.0.id', $package->id)
            ->where('packages.0.courses.0.id', $course->id)
            ->where('packages.0.modules.0.id', $legacyModule->id)
            ->where('courses.0.id', $course->id)
        );

    $this->assertDatabaseHas('package_module', [
        'package_id' => $package->id,
        'training_module_id' => $legacyModule->id,
    ]);
});
