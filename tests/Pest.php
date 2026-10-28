<?php

use App\Models\AwarenessAudience;
use App\Models\AwarenessTopic;
use App\Models\CourseVersion;
use App\Models\CourseVersionReference;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TtxExercise;
use App\Models\TtxPlaybook;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshDatabaseSafely;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabaseSafely::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

function attachCourseTestAwareness(CourseVersion $version, bool $withGovernance = true): void
{
    $topic = AwarenessTopic::query()->firstOrCreate(
        ['code' => 'test-security-awareness'],
        ['name' => 'Test Security Awareness', 'description' => 'Klasifikasi deterministik untuk test Course.', 'is_active' => true],
    );
    $audience = AwarenessAudience::query()->firstOrCreate(
        ['code' => 'test-general-workforce'],
        ['name' => 'Test General Workforce', 'description' => 'Audience deterministik untuk test Course.', 'is_active' => true],
    );
    $version->awarenessTopics()->syncWithoutDetaching([$topic->id]);
    $version->awarenessAudiences()->syncWithoutDetaching([$audience->id]);
    if ($withGovernance) {
        $owner = User::query()->findOrFail($version->created_by);
        attachCourseTestGovernance($version, $owner);
    }
}

function attachCourseTestGovernance(CourseVersion $version, User $owner): void
{
    $version->forceFill([
        'content_owner_id' => $owner->id,
        'last_reviewed_on' => today()->subDay(),
        'review_due_on' => today()->addYear(),
    ])->save();
    CourseVersionReference::query()->create([
        'course_version_id' => $version->id,
        'label' => 'Internal Information Security Policy',
        'url' => null,
        'position' => 1,
    ]);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
}

function attachTtxTestPlaybook(TtxExercise $exercise): TtxExercise
{
    $playbook = TtxPlaybook::create([
        'tenant_id' => $exercise->tenant_id,
        'title' => 'Test Playbook '.$exercise->id,
        'description' => 'Panduan respons organisasi untuk pengujian.',
        'content' => "1. Detection & Validation\n2. Escalation & Ownership\n3. Recovery",
        'is_active' => true,
    ]);
    $exercise->update(['playbook_id' => $playbook->id]);

    return $exercise->fresh();
}

function grantTtxTestEntitlement(Tenant $tenant): Subscription
{
    $package = Package::firstOrCreate(
        ['slug' => 'test-ttx-package'],
        [
            'name' => 'Test TTX Package',
            'price_monthly' => 0,
            'max_users' => 100,
            'features' => ['ttx'],
            'includes_all_modules' => false,
            'is_active' => true,
            'is_free' => false,
        ]
    );

    return Subscription::create([
        'tenant_id' => $tenant->id,
        'package_id' => $package->id,
        'kind' => 'standard',
        'status' => 'active',
        'started_at' => now()->subMinute(),
    ]);
}

function grantOwnerTtxTestEntitlement(Tenant $tenant): Subscription
{
    $package = Package::on('pgsql_owner')->firstOrCreate(
        ['slug' => 'test-ttx-package'],
        [
            'name' => 'Test TTX Package',
            'price_monthly' => 0,
            'max_users' => 100,
            'features' => ['ttx'],
            'includes_all_modules' => false,
            'is_active' => true,
            'is_free' => false,
        ]
    );

    return Subscription::on('pgsql_owner')->create([
        'tenant_id' => $tenant->id,
        'package_id' => $package->id,
        'kind' => 'standard',
        'status' => 'active',
        'started_at' => now()->subMinute(),
    ]);
}
