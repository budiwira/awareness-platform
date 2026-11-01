<?php

use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\ModuleAssignment;
use App\Models\Package;
use App\Models\QuizPlacement;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\CtfDemoSeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoAccessSeeder;
use Database\Seeders\DemoSeeder;

test('production DatabaseSeeder preserves reference data without creating demo identities', function () {
    $originalEnvironment = app()->environment();
    app()->detectEnvironment(fn () => 'production');

    try {
        $this->artisan('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true])
            ->assertSuccessful();

        expect(Package::query()->whereIn('slug', ['enterprise', 'free', 'pro'])->count())
            ->toBe(3)
            ->and(User::query()->exists())->toBeFalse()
            ->and(Tenant::query()->whereIn('slug', ['acme', 'beta', 'pt-demo'])->exists())->toBeFalse();
    } finally {
        app()->detectEnvironment(fn () => $originalEnvironment);
    }
});

test('demo seeders fail closed outside local and testing without creating data', function (string $seeder) {
    $originalEnvironment = app()->environment();
    app()->detectEnvironment(fn () => 'production');

    try {
        expect(fn () => (new $seeder)->run())->toThrow(LogicException::class)
            ->and(User::query()->exists())->toBeFalse()
            ->and(Tenant::query()->exists())->toBeFalse();
    } finally {
        app()->detectEnvironment(fn () => $originalEnvironment);
    }
})->with([
    'primary demo seeder' => DemoSeeder::class,
    'demo access seeder' => DemoAccessSeeder::class,
    'CTF demo seeder' => CtfDemoSeeder::class,
]);

test('testing DatabaseSeeder preserves the current demo flow', function () {
    $this->artisan('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true])
        ->assertSuccessful();

    expect(Package::query()->whereIn('slug', ['free', 'pro', 'enterprise'])->count())->toBe(3)
        ->and(User::query()->where('email', 'superadmin@platform.local')->exists())->toBeTrue()
        ->and(Tenant::query()->where('slug', 'acme')->exists())->toBeTrue()
        ->and(ModuleAssignment::query()->count())->toBe(0)
        ->and(CourseAssignment::query()->count())->toBeGreaterThan(0);

    $course = Course::query()->where('code', 'demo-phishing-awareness')->firstOrFail();
    expect($course->current_published_version_id)->not->toBeNull()
        ->and(QuizPlacement::query()
            ->whereIn('purpose', ['pretest', 'posttest'])
            ->whereHas('learningItem.courseModule', fn ($query) => $query->where('course_version_id', $course->current_published_version_id))
            ->count())->toBe(2);

    $assignmentCount = CourseAssignment::query()->count();
    $this->artisan('db:seed', ['--class' => DemoSeeder::class, '--force' => true])->assertSuccessful();
    expect(CourseAssignment::query()->count())->toBe($assignmentCount)
        ->and(ModuleAssignment::query()->count())->toBe(0);
});
