<?php

use App\Models\Package;
use App\Models\Tenant;
use App\Models\User;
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
]);

test('testing DatabaseSeeder preserves the current demo flow', function () {
    $this->artisan('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true])
        ->assertSuccessful();

    expect(Package::query()->whereIn('slug', ['free', 'pro', 'enterprise'])->count())->toBe(3)
        ->and(User::query()->where('email', 'superadmin@platform.local')->exists())->toBeTrue()
        ->and(Tenant::query()->where('slug', 'acme')->exists())->toBeTrue();
});
