<?php

use App\Models\Package;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TrainingModule;
use App\Models\User;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    DB::statement("SELECT set_config('app.role', 'super_admin', false)");

    $this->tenant = Tenant::factory()->create();
    $package = Package::create([
        'name' => 'Leaderboard Training '.uniqid(),
        'slug' => 'leaderboard-training-'.uniqid(),
        'price_monthly' => 0,
        'max_users' => 100,
        'features' => ['training'],
        'includes_all_modules' => false,
        'is_active' => true,
        'is_free' => false,
    ]);
    Subscription::create([
        'tenant_id' => $this->tenant->id,
        'package_id' => $package->id,
        'kind' => 'standard',
        'status' => 'active',
        'started_at' => now()->subMinute(),
    ]);

    // Create multiple users
    $this->user1 = User::factory()->create([
        'tenant_id' => $this->tenant->id,
        'role' => 'user',
        'name' => 'User One',
        'show_on_leaderboard' => true,
    ]);

    $this->user2 = User::factory()->create([
        'tenant_id' => $this->tenant->id,
        'role' => 'user',
        'name' => 'User Two',
        'show_on_leaderboard' => true,
    ]);

    $this->user3 = User::factory()->create([
        'tenant_id' => $this->tenant->id,
        'role' => 'user',
        'name' => 'User Three',
        'show_on_leaderboard' => false, // Opted out
    ]);
});

function awarenessLeaderboardQuizAttempt(Tenant $tenant, User $user, int $score): void
{
    $module = TrainingModule::create([
        'title' => 'Leaderboard Module '.uniqid(),
        'content' => 'Content',
        'duration_minutes' => 10,
        'status' => 'published',
        'is_active' => true,
    ]);
    $quiz = Quiz::create([
        'training_module_id' => $module->id,
        'title' => 'Leaderboard Quiz '.uniqid(),
        'passing_score' => 70,
        'duration_minutes' => 30,
        'is_active' => true,
    ]);
    QuizAttempt::create([
        'quiz_id' => $quiz->id,
        'user_id' => $user->id,
        'tenant_id' => $tenant->id,
        'status' => 'submitted',
        'score' => $score,
        'passed' => $score >= 70,
        'started_at' => now(),
        'submitted_at' => now(),
        'answers' => [],
    ]);
}

test('leaderboard shows only users from same tenant', function () {
    $otherTenant = Tenant::factory()->create();
    $otherUser = User::factory()->create([
        'tenant_id' => $otherTenant->id,
        'role' => 'user',
    ]);

    // Login as user1
    $response = $this->actingAs($this->user1)->get(route('user.leaderboard.index'));

    $response->assertOk();
    $response->assertInertia(fn ($page) => $page
        ->component('User/Leaderboard')
        ->has('leaderboard')
    );

    // Leaderboard seharusnya tidak include otherUser
    $leaderboard = $response->viewData('page')['props']['leaderboard'];
    expect(collect($leaderboard)->pluck('name')->all())->not->toContain($otherUser->name);
});

test('leaderboard excludes users who opted out', function () {
    // user3 opted out
    $response = $this->actingAs($this->user1)->get(route('user.leaderboard.index'));

    $response->assertOk();

    $leaderboard = $response->viewData('page')['props']['leaderboard'];
    // user3 tidak muncul di leaderboard
    expect(collect($leaderboard)->pluck('name')->all())->not->toContain($this->user3->name);
});

test('leaderboard shows current user position', function () {
    $response = $this->actingAs($this->user1)->get(route('user.leaderboard.index'));

    $response->assertOk();
    $response->assertInertia(fn ($page) => $page
        ->has('currentUserPosition')
        ->has('currentUserData')
    );

    $currentUserData = $response->viewData('page')['props']['currentUserData'];
    expect(array_keys($currentUserData))->toBe(['name', 'score', 'status', 'display'])
        ->and($currentUserData['name'])->toBe($this->user1->name)
        ->and($currentUserData['status'])->toBe('unassessed')
        ->and($currentUserData['display'])->toBe('Belum Dinilai')
        ->and($response->viewData('page')['props']['currentUserPosition'])->toBeNull();
});

test('leaderboard sorts by awareness score descending', function () {
    // Create quiz attempts with different scores
    DB::statement("SELECT set_config('app.tenant_id', '{$this->tenant->id}', false)");

    // Create training module first
    $module = TrainingModule::create([
        'title' => 'Test Module',
        'content' => 'Content',
        'duration_minutes' => 10,
        'status' => 'published',
        'is_active' => true,
    ]);

    $quiz = Quiz::create([
        'training_module_id' => $module->id,
        'title' => 'Test Quiz',
        'passing_score' => 70,
        'duration_minutes' => 30,
        'is_active' => true,
    ]);

    // user1: score 50
    QuizAttempt::create([
        'quiz_id' => $quiz->id,
        'user_id' => $this->user1->id,
        'tenant_id' => $this->tenant->id,
        'status' => 'submitted',
        'score' => 50,
        'passed' => false,
        'started_at' => now(),
        'submitted_at' => now(),
        'answers' => [],
    ]);

    // user2: score 90
    QuizAttempt::create([
        'quiz_id' => $quiz->id,
        'user_id' => $this->user2->id,
        'tenant_id' => $this->tenant->id,
        'status' => 'submitted',
        'score' => 90,
        'passed' => true,
        'started_at' => now(),
        'submitted_at' => now(),
        'answers' => [],
    ]);

    $response = $this->actingAs($this->user1)->get(route('user.leaderboard.index'));

    $response->assertOk();

    $leaderboard = $response->viewData('page')['props']['leaderboard'];

    expect($leaderboard)->toHaveCount(2)
        ->and($leaderboard[0])->toBe(['rank' => 1, 'name' => $this->user2->name, 'score' => 45])
        ->and($leaderboard[0]['score'])->toBe(45)
        ->and($leaderboard[1])->toBe(['rank' => 2, 'name' => $this->user1->name, 'score' => 25])
        ->and($leaderboard[1]['score'])->toBe(25);
});

test('leaderboard excludes unassessed entries and reports ranked versus opted in populations', function () {
    awarenessLeaderboardQuizAttempt($this->tenant, $this->user2, 80);

    $response = $this->actingAs($this->user1)->get(route('user.leaderboard.index'))->assertOk();
    $props = $response->viewData('page')['props'];

    expect(collect($props['leaderboard'])->pluck('name')->all())->toBe([$this->user2->name])
        ->and($props['totalParticipants'])->toBe(1)
        ->and($props['totalEligibleRankedParticipants'])->toBe(1)
        ->and($props['totalOptedInPopulation'])->toBe(2)
        ->and($props['currentUserData']['status'])->toBe('unassessed')
        ->and($props['currentUserPosition'])->toBeNull();
});

test('leaderboard applies deterministic name then id tie breaking', function () {
    awarenessLeaderboardQuizAttempt($this->tenant, $this->user1, 80);
    awarenessLeaderboardQuizAttempt($this->tenant, $this->user2, 80);

    $leaderboard = $this->actingAs($this->user1)
        ->get(route('user.leaderboard.index'))
        ->assertOk()
        ->viewData('page')['props']['leaderboard'];

    expect(collect($leaderboard)->pluck('name')->all())->toBe(['User One', 'User Two']);
});

test('user can toggle leaderboard visibility in profile', function () {
    $response = $this->actingAs($this->user1)->patch(route('profile.update'), [
        'name' => $this->user1->name,
        'email' => $this->user1->email,
        'show_on_leaderboard' => false,
    ]);

    $response->assertRedirect(route('profile.edit'));

    $this->user1->refresh();
    expect($this->user1->show_on_leaderboard)->toBeFalse();
});

test('opted out user does not appear in leaderboard', function () {
    // Opt out user1
    $this->user1->show_on_leaderboard = false;
    $this->user1->save();

    // Login as user2 dan lihat leaderboard
    $response = $this->actingAs($this->user2)->get(route('user.leaderboard.index'));

    $response->assertOk();

    $leaderboard = $response->viewData('page')['props']['leaderboard'];
    expect(collect($leaderboard)->pluck('name')->all())->not->toContain($this->user1->name);

    $optedOutProps = $this->actingAs($this->user1)
        ->get(route('user.leaderboard.index'))
        ->assertOk()
        ->viewData('page')['props'];

    expect($optedOutProps['currentUserData'])->toBeNull()
        ->and($optedOutProps['currentUserPosition'])->toBeNull();
});

test('ranked entries expose only approved public leaderboard fields', function () {
    awarenessLeaderboardQuizAttempt($this->tenant, $this->user1, 80);

    $entry = $this->actingAs($this->user2)
        ->get(route('user.leaderboard.index'))
        ->assertOk()
        ->viewData('page')['props']['leaderboard'][0];

    expect(array_keys($entry))->toBe(['rank', 'name', 'score'])
        ->and($entry)->toBe(['rank' => 1, 'name' => $this->user1->name, 'score' => 40]);
});

test('authenticated actor sees only same tenant leaderboard through http and rls context', function () {
    awarenessLeaderboardQuizAttempt($this->tenant, $this->user1, 80);

    $foreignTenant = Tenant::factory()->create();
    $foreignPackage = Package::create([
        'name' => 'Foreign Leaderboard '.uniqid(),
        'slug' => 'foreign-leaderboard-'.uniqid(),
        'price_monthly' => 0,
        'max_users' => 100,
        'features' => ['training'],
        'includes_all_modules' => false,
        'is_active' => true,
        'is_free' => false,
    ]);
    Subscription::create([
        'tenant_id' => $foreignTenant->id,
        'package_id' => $foreignPackage->id,
        'kind' => 'standard',
        'status' => 'active',
        'started_at' => now()->subMinute(),
    ]);
    $foreignUser = User::factory()->create([
        'tenant_id' => $foreignTenant->id,
        'role' => 'user',
        'name' => 'Foreign Learner',
        'show_on_leaderboard' => true,
    ]);
    awarenessLeaderboardQuizAttempt($foreignTenant, $foreignUser, 100);

    $localNames = collect($this->actingAs($this->user2)
        ->get(route('user.leaderboard.index'))
        ->assertOk()
        ->viewData('page')['props']['leaderboard'])->pluck('name')->all();
    $foreignNames = collect($this->actingAs($foreignUser)
        ->get(route('user.leaderboard.index'))
        ->assertOk()
        ->viewData('page')['props']['leaderboard'])->pluck('name')->all();

    expect($localNames)->toContain($this->user1->name)->not->toContain($foreignUser->name)
        ->and($foreignNames)->toContain($foreignUser->name)->not->toContain($this->user1->name);
});
