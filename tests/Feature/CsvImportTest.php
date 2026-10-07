<?php

use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\UploadedFile;

function giveCsvImportSubscription(Tenant $tenant): void
{
    $package = Package::create([
        'name' => 'CSV Import '.uniqid(),
        'slug' => 'csv-import-'.uniqid(),
        'price_monthly' => 100,
        'max_users' => 20,
        'features' => [],
        'includes_all_modules' => false,
        'is_active' => true,
        'is_free' => false,
    ]);
    Subscription::create([
        'tenant_id' => $tenant->id,
        'package_id' => $package->id,
        'status' => 'active',
        'started_at' => now()->subMinute(),
    ]);
}

test('tenant admin can import users via CSV', function () {
    $tenant = Tenant::factory()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    giveCsvImportSubscription($tenant);

    $csvContent = "name,email,role\nBudi,budi@test.local,user\nSiti,siti@test.local,user\n";
    $file = UploadedFile::fake()->createWithContent('users.csv', $csvContent);

    $this->actingAs($admin)
        ->post(route('tenant.users.import'), ['file' => $file])
        ->assertRedirect(route('tenant.users.index'));

    $this->assertDatabaseHas('users', ['email' => 'budi@test.local', 'tenant_id' => $tenant->id, 'role' => 'user']);
    $this->assertDatabaseHas('users', ['email' => 'siti@test.local', 'tenant_id' => $tenant->id, 'role' => 'user']);
    $this->assertDatabaseHas('audit_logs', ['action' => 'user.bulk_imported']);
});

test('CSV injection is sanitized', function () {
    $tenant = Tenant::factory()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    giveCsvImportSubscription($tenant);

    // Payload berbahaya Excel Formula Injection
    $csvContent = "name,email,role\n=cmd|' /C calc'!A0,evil@test.local,user\n";
    $file = UploadedFile::fake()->createWithContent('evil.csv', $csvContent);

    $this->actingAs($admin)
        ->post(route('tenant.users.import'), ['file' => $file])
        ->assertRedirect();

    // Nama harus diawali tanda kutip satu
    $user = User::where('email', 'evil@test.local')->first();
    expect($user->name)->toStartWith("'");
});

test('privileged role in CSV rejects entire import', function (string $role) {
    $tenant = Tenant::factory()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    giveCsvImportSubscription($tenant);

    $csvContent = "name,email,role\nBudi,budi@test.local,{$role}\n";
    $file = UploadedFile::fake()->createWithContent('bad.csv', $csvContent);

    $this->actingAs($admin)
        ->post(route('tenant.users.import'), ['file' => $file])
        ->assertSessionHasErrors('file');

    $this->assertDatabaseMissing('users', ['email' => 'budi@test.local']);
})->with(['tenant_admin', 'super_admin']);

test('CSV without legacy role column imports learners', function () {
    $tenant = Tenant::factory()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    giveCsvImportSubscription($tenant);
    $file = UploadedFile::fake()->createWithContent(
        'learners.csv', "name,email\nLearner Baru,learner@test.local\n"
    );

    $this->actingAs($admin)
        ->post(route('tenant.users.import'), ['file' => $file])
        ->assertRedirect(route('tenant.users.index'))
        ->assertSessionHas('success');

    $this->assertDatabaseHas('users', [
        'email' => 'learner@test.local',
        'tenant_id' => $tenant->id,
        'role' => 'user',
    ]);
});

test('CSV import cannot exceed the current subscription user limit', function () {
    $tenant = Tenant::factory()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $package = Package::create([
        'name' => 'CSV Limit',
        'slug' => 'csv-limit',
        'price_monthly' => 100,
        'max_users' => 2,
        'features' => [],
        'includes_all_modules' => false,
        'is_active' => true,
        'is_free' => false,
    ]);
    Subscription::create([
        'tenant_id' => $tenant->id,
        'package_id' => $package->id,
        'status' => 'active',
        'started_at' => now()->subMinute(),
    ]);
    $file = UploadedFile::fake()->createWithContent(
        'over-limit.csv', "name,email\nLearner Satu,one@example.test\nLearner Dua,two@example.test\n"
    );

    $this->actingAs($admin)->post(route('tenant.users.import'), ['file' => $file])
        ->assertSessionHasErrors('file');

    $this->assertDatabaseMissing('users', ['email' => 'one@example.test']);
    $this->assertDatabaseMissing('users', ['email' => 'two@example.test']);
    $this->assertDatabaseMissing('audit_logs', ['action' => 'user.bulk_imported']);
});
