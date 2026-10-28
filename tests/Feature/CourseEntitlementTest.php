<?php

use App\Models\CourseVersion;
use App\Models\Package;
use App\Models\TrainingModule;
use App\Models\User;
use App\Services\CourseEntitlementService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../Support/CourseCurriculum.php';

function courseEntitlementPackage(): Package
{
    return Package::create([
        'name' => 'Course Package '.uniqid(),
        'slug' => 'course-package-'.uniqid(),
        'price_monthly' => 100,
        'max_users' => 100,
        'features' => ['training'],
        'includes_all_modules' => false,
        'is_active' => true,
    ]);
}

function publishEntitlementCourse(User $platform, CourseVersion $draft): CourseVersion
{
    $draft->forceFill([
        'state' => 'published',
        'published_by' => $platform->id,
        'published_at' => now(),
    ])->save();
    $draft->course->forceFill([
        'current_draft_version_id' => null,
        'current_published_version_id' => $draft->id,
    ])->save();

    return $draft->fresh();
}

test('platform admin manages unique Package Course entitlement with audit and reverse relations', function () {
    $platform = User::factory()->superAdmin()->create();
    [$course, $draft] = curriculumDraft($platform);
    publishEntitlementCourse($platform, $draft);
    $package = courseEntitlementPackage();
    $service = app(CourseEntitlementService::class);

    $this->actingAs($platform);

    expect($service->grant($platform, $package, $course))->toBeTrue()
        ->and($service->grant($platform, $package, $course))->toBeFalse()
        ->and($package->fresh()->courses->modelKeys())->toBe([$course->id])
        ->and($course->fresh()->packages->modelKeys())->toBe([$package->id]);

    $this->assertDatabaseHas('package_course', [
        'package_id' => $package->id,
        'course_id' => $course->id,
        'created_by' => $platform->id,
    ]);
    $this->assertDatabaseHas('audit_logs', [
        'actor_user_id' => $platform->id,
        'action' => 'course.entitlement_created',
        'subject_id' => (string) $course->id,
    ]);
    expect(DB::table('audit_logs')->where('action', 'course.entitlement_created')->count())->toBe(1);

    expect(fn () => DB::table('package_course')->insert([
        'package_id' => $package->id,
        'course_id' => $course->id,
        'created_by' => $platform->id,
        'created_at' => now(),
    ]))->toThrow(QueryException::class);
});

test('entitlement identity survives Course version changes and removal preserves Course data and legacy modules', function () {
    $platform = User::factory()->superAdmin()->create();
    [$course, $draft] = curriculumDraft($platform);
    $package = courseEntitlementPackage();
    $legacyModule = TrainingModule::create([
        'title' => 'Legacy Entitlement',
        'content' => 'Legacy',
        'duration_minutes' => 10,
    ]);
    DB::table('package_module')->insert([
        'package_id' => $package->id,
        'training_module_id' => $legacyModule->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $published = publishEntitlementCourse($platform, $draft);

    $this->actingAs($platform);
    $service = app(CourseEntitlementService::class);
    $service->grant($platform, $package, $course);

    expect(DB::table('package_course')->where('course_id', $course->id)->count())->toBe(1)
        ->and($service->revoke($platform, $package, $course))->toBeTrue()
        ->and($service->revoke($platform, $package, $course))->toBeFalse()
        ->and($course->fresh())->not->toBeNull()
        ->and($published->fresh())->not->toBeNull()
        ->and(DB::table('package_module')->where('package_id', $package->id)->where('training_module_id', $legacyModule->id)->exists())->toBeTrue();

    $this->assertDatabaseHas('audit_logs', [
        'actor_user_id' => $platform->id,
        'action' => 'course.entitlement_removed',
        'subject_id' => (string) $course->id,
    ]);
});

test('tenant admin learner and inactive Platform Admin cannot manage Course entitlement', function (string $actorType) {
    $platform = User::factory()->superAdmin()->create();
    [$course] = curriculumDraft($platform);
    $package = courseEntitlementPackage();
    $actor = match ($actorType) {
        'tenant_admin' => User::factory()->tenantAdmin()->create(),
        'learner' => User::factory()->create(),
        'inactive_platform' => User::factory()->superAdmin()->create(['is_active' => false]),
    };

    expect(fn () => app(CourseEntitlementService::class)->grant($actor, $package, $course))
        ->toThrow(AuthorizationException::class);

    $this->assertDatabaseMissing('package_course', [
        'package_id' => $package->id,
        'course_id' => $course->id,
    ]);
})->with(['tenant_admin', 'learner', 'inactive_platform']);

test('new entitlement requires any published Course version and permits a newer draft', function () {
    $platform = User::factory()->superAdmin()->create();
    [$course, $draft] = curriculumDraft($platform);
    $package = courseEntitlementPackage();
    $service = app(CourseEntitlementService::class);

    expect(fn () => $service->grant($platform, $package, $course))
        ->toThrow(ValidationException::class);
    $this->assertDatabaseMissing('package_course', [
        'package_id' => $package->id,
        'course_id' => $course->id,
    ]);

    publishEntitlementCourse($platform, $draft);
    $newerDraft = CourseVersion::forceCreate([
        'course_id' => $course->id,
        'version_number' => 2,
        'based_on_version_id' => $draft->id,
        'state' => 'draft',
        'title' => 'Versi Draft Baru',
        'learning_objectives' => [],
        'created_by' => $platform->id,
    ]);
    $course->forceFill(['current_draft_version_id' => $newerDraft->id])->save();

    expect($service->grant($platform, $package, $course->fresh()))->toBeTrue()
        ->and($service->grant($platform, $package, $course->fresh()))->toBeFalse();
});

test('retired Course cannot be newly added to Package while historical package relations stay intact', function () {
    $platform = User::factory()->superAdmin()->create();
    [$course, $draft] = curriculumDraft($platform);
    $package = courseEntitlementPackage();
    $service = app(CourseEntitlementService::class);

    publishEntitlementCourse($platform, $draft);
    $course->forceFill([
        'retired_at' => now(),
        'retired_by' => $platform->id,
        'retirement_reason' => 'Digantikan kurikulum baru.',
    ])->save();

    expect(fn () => $service->grant($platform, $package, $course->fresh()))
        ->toThrow(ValidationException::class, 'ditutup');

    $this->assertDatabaseMissing('package_course', [
        'package_id' => $package->id,
        'course_id' => $course->id,
    ]);

    DB::table('package_course')->insert([
        'package_id' => $package->id,
        'course_id' => $course->id,
        'created_by' => $platform->id,
        'created_at' => now(),
    ]);

    expect(DB::table('package_course')->where('package_id', $package->id)->where('course_id', $course->id)->count())->toBe(1);
});
