<?php

use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TrainingModule;
use App\Models\TtxExercise;
use App\Models\TtxTeam;
use App\Models\User;
use App\Notifications\TrainingAssigned;

test('blocked legacy training assignment creates no notification for the user', function () {
    $tenant = Tenant::factory()->create();
    $Package = Package::create(['name' => 'N-'.uniqid(), 'slug' => 'n-'.uniqid(), 'price_monthly' => 100, 'max_users' => 100, 'features' => ['training'], 'includes_all_modules' => true, 'is_active' => true]);
    Subscription::create(['tenant_id' => $tenant->id, 'package_id' => $Package->id, 'status' => 'active', 'started_at' => now()]);
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $user = User::factory()->create(['tenant_id' => $tenant->id]);
    $module = TrainingModule::create(['title' => 'Phishing 101', 'content' => 'x', 'duration_minutes' => 10, 'status' => 'published', 'is_active' => true]);

    $this->actingAs($admin)->post(route('tenant.assignments.store'), [
        'user_id' => $user->id,
        'training_module_id' => $module->id,
    ])->assertStatus(409);

    // Assert sebagai user target (RLS: user hanya melihat miliknya)
    $this->actingAs($user)
        ->get(route('notifications.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('User/Notifications/Index')
            ->has('notifications', 0)
        );
});

test('adding ttx member creates notification', function () {
    $tenant = Tenant::factory()->create();
    $Package = Package::create(['name' => 'Nttx-'.uniqid(), 'slug' => 'nttx-'.uniqid(), 'price_monthly' => 100, 'max_users' => 100, 'features' => ['ttx'], 'includes_all_modules' => false, 'is_active' => true]);
    Subscription::create(['tenant_id' => $tenant->id, 'package_id' => $Package->id, 'status' => 'active', 'started_at' => now()]);
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $user = User::factory()->create(['tenant_id' => $tenant->id]);
    $ex = TtxExercise::create(['tenant_id' => $tenant->id, 'title' => 'TTX Ransomware']);
    $team = TtxTeam::create(['tenant_id' => $tenant->id, 'exercise_id' => $ex->id, 'name' => 'Tim Recovery']);

    $this->actingAs($admin)->post(route('tenant.ttx.teams.members.store', $team), [
        'user_id' => $user->id,
        'role_in_team' => 'member',
    ])->assertRedirect();

    $this->actingAs($user)
        ->get(route('notifications.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('notifications', 1));
});

test('user sees own notifications and can mark all read', function () {
    $tenant = Tenant::factory()->create();
    $user = User::factory()->create(['tenant_id' => $tenant->id]);
    $module = TrainingModule::create(['title' => 'M', 'content' => 'x', 'duration_minutes' => 5]);

    $user->notify(new TrainingAssigned($module));

    $this->actingAs($user)->get(route('notifications.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('User/Notifications/Index')->has('notifications', 1));

    $this->actingAs($user)->post(route('notifications.readAll'))->assertRedirect();

    $this->actingAs($user)
        ->get(route('notifications.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('notifications', 1));

    // Setelah read-all, unread count (bell) harus 0
    $this->actingAs($user)
        ->get(route('user.dashboard'))
        ->assertOk();

    expect(User::find($user->id)->unreadNotifications()->count())->toBe(0);
});

test('user cannot see another user notification', function () {
    $tenant = Tenant::factory()->create();
    $userA = User::factory()->create(['tenant_id' => $tenant->id]);
    $userB = User::factory()->create(['tenant_id' => $tenant->id]);
    $module = TrainingModule::create(['title' => 'M', 'content' => 'x', 'duration_minutes' => 5]);

    $userB->notify(new TrainingAssigned($module));

    $this->actingAs($userA)->get(route('notifications.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('notifications', 0));
});
