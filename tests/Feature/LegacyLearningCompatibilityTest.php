<?php

use App\Models\ModuleAssignment;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TrainingModule;
use App\Models\User;
use App\Models\UserModuleAccess;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    config()->set('securaware.legacy_learning.cutover_at', now()->toIso8601String());

    $this->tenant = Tenant::factory()->create();
    $this->admin = User::factory()->tenantAdmin()->create(['tenant_id' => $this->tenant->id]);
    $this->learner = User::factory()->create(['tenant_id' => $this->tenant->id]);
    $this->module = TrainingModule::create([
        'title' => 'Legacy compatibility',
        'content_html' => '<p>Materi historis</p>',
        'duration_minutes' => 10,
        'status' => 'published',
        'is_active' => true,
    ]);
    $package = Package::create([
        'name' => 'Legacy compatibility '.uniqid(),
        'slug' => 'legacy-compatibility-'.uniqid(),
        'price_monthly' => 100,
        'max_users' => 100,
        'features' => ['training'],
        'includes_all_modules' => true,
        'is_active' => true,
    ]);
    $this->subscription = Subscription::create([
        'tenant_id' => $this->tenant->id,
        'package_id' => $package->id,
        'status' => 'active',
        'started_at' => now()->subDay(),
    ]);
});

test('a pre-cutover active assignment can finish through the compatibility runtime', function () {
    $assignment = ModuleAssignment::create([
        'tenant_id' => $this->tenant->id,
        'user_id' => $this->learner->id,
        'training_module_id' => $this->module->id,
        'status' => 'assigned',
    ]);
    $assignment->forceFill(['created_at' => now()->subHour(), 'updated_at' => now()->subHour()])->save();

    $this->actingAs($this->learner)->get(route('user.training.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('legacy_learning.has_active', true)
            ->where('legacy_learning.has_history', false));
    $this->actingAs($this->learner)->get(route('user.training.show', $assignment))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('User/MyTraining/Show')
            ->where('compatibility.read_only', false));

    $this->patch(route('user.training.complete', $assignment))->assertRedirect(route('user.training.index'));

    $assignment->refresh();
    expect($assignment->status)->toBe('completed')
        ->and($assignment->completed_at)->not->toBeNull();

    $this->get(route('user.training.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('legacy_learning.has_active', false)
            ->where('legacy_learning.has_history', true));
});

test('a manufactured post-cutover assignment is hidden and every runtime mutation is blocked', function () {
    $assignment = ModuleAssignment::create([
        'tenant_id' => $this->tenant->id,
        'user_id' => $this->learner->id,
        'training_module_id' => $this->module->id,
        'status' => 'assigned',
    ]);
    $assignment->forceFill(['created_at' => now()->addMinute(), 'updated_at' => now()->addMinute()])->save();

    $this->actingAs($this->learner)->get(route('user.training.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('assignments', 0)
            ->where('legacy_learning.has_active', false)
            ->where('legacy_learning.has_history', false));
    $this->get(route('user.training.show', $assignment))->assertNotFound();
    $this->patchJson(route('user.training.complete', $assignment))->assertNotFound();
    $this->postJson(route('user.training.quiz.start', $assignment))->assertNotFound();

    $this->actingAs($this->admin)->patchJson(route('tenant.assignments.update', $assignment), [
        'status' => 'cancelled',
        'cancellation_reason' => 'Forged post-cutover assignment.',
    ])->assertNotFound();

    expect($assignment->fresh()->status)->toBe('assigned');
});

test('completed and cancelled legacy history remains readable but cannot be reopened or changed', function (string $status) {
    $assignment = ModuleAssignment::forceCreate([
        'tenant_id' => $this->tenant->id,
        'user_id' => $this->learner->id,
        'training_module_id' => $this->module->id,
        'status' => $status,
        'completed_at' => $status === 'completed' ? now()->subMinutes(30) : null,
        'cancelled_at' => $status === 'cancelled' ? now()->subMinutes(30) : null,
        'cancelled_by' => $status === 'cancelled' ? $this->admin->id : null,
        'cancellation_reason' => $status === 'cancelled' ? 'Riwayat pembatalan.' : null,
        'created_at' => now()->subHour(),
        'updated_at' => now()->subMinutes(30),
    ]);
    $originalUpdatedAt = $assignment->updated_at?->toISOString();
    $this->subscription->delete();

    $this->actingAs($this->learner)->get(route('user.training.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('assignments', 1)
            ->where('assignments.0.id', $assignment->id)
            ->where('legacy_learning.has_active', false)
            ->where('legacy_learning.has_history', true));
    $this->get(route('user.training.show', $assignment))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('compatibility.read_only', true));

    $this->patchJson(route('user.training.complete', $assignment))->assertUnprocessable();
    $this->postJson(route('user.training.quiz.start', $assignment))->assertUnprocessable();
    $this->actingAs($this->admin)->patchJson(route('tenant.assignments.update', $assignment), [
        'status' => 'cancelled',
        'cancellation_reason' => 'Mencoba mengubah bukti terminal.',
    ])->assertUnprocessable();

    expect($assignment->fresh()->status)->toBe($status)
        ->and($assignment->updated_at?->toISOString())->toBe($originalUpdatedAt);
})->with(['completed', 'cancelled']);

test('another learner and another tenant cannot read legacy history', function () {
    $assignment = ModuleAssignment::forceCreate([
        'tenant_id' => $this->tenant->id,
        'user_id' => $this->learner->id,
        'training_module_id' => $this->module->id,
        'status' => 'completed',
        'completed_at' => now()->subMinutes(30),
        'created_at' => now()->subHour(),
        'updated_at' => now()->subMinutes(30),
    ]);
    $otherLearner = User::factory()->create(['tenant_id' => $this->tenant->id]);
    $foreignLearner = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);

    $this->actingAs($otherLearner)->get(route('user.training.show', $assignment))->assertForbidden();
    $this->actingAs($foreignLearner)->get(route('user.training.show', $assignment))->assertForbidden();
});

test('legacy navigation projection distinguishes active and historical records without cross tenant leakage', function () {
    $activeModule = TrainingModule::create([
        'title' => 'Legacy active compatibility',
        'content_html' => '<p>Materi aktif</p>',
        'duration_minutes' => 10,
        'status' => 'published',
        'is_active' => true,
    ]);
    $active = ModuleAssignment::forceCreate([
        'tenant_id' => $this->tenant->id,
        'user_id' => $this->learner->id,
        'training_module_id' => $activeModule->id,
        'status' => 'in_progress',
        'created_at' => now()->subHours(2),
        'updated_at' => now()->subHour(),
    ]);
    ModuleAssignment::forceCreate([
        'tenant_id' => $this->tenant->id,
        'user_id' => $this->learner->id,
        'training_module_id' => $this->module->id,
        'status' => 'completed',
        'completed_at' => now()->subMinutes(30),
        'created_at' => now()->subHours(3),
        'updated_at' => now()->subMinutes(30),
    ]);

    $this->actingAs($this->learner)->get(route('user.dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('legacy_learning.has_active', true)
            ->where('legacy_learning.has_history', true));

    UserModuleAccess::create([
        'tenant_id' => $this->tenant->id,
        'user_id' => $this->learner->id,
        'training_module_id' => $active->training_module_id,
        'is_allowed' => false,
        'granted_by' => $this->admin->id,
        'granted_at' => now(),
    ]);

    $this->get(route('user.dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('legacy_learning.has_active', false)
            ->where('legacy_learning.has_history', true));

    $foreignTenant = Tenant::factory()->create();
    $foreignLearner = User::factory()->create(['tenant_id' => $foreignTenant->id]);

    $this->actingAs($foreignLearner)->get(route('user.dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('legacy_learning.has_active', false)
            ->where('legacy_learning.has_history', false));
});

test('wrong learner role receives no legacy navigation projection', function () {
    ModuleAssignment::forceCreate([
        'tenant_id' => $this->tenant->id,
        'user_id' => $this->learner->id,
        'training_module_id' => $this->module->id,
        'status' => 'completed',
        'completed_at' => now()->subMinute(),
        'created_at' => now()->subHour(),
        'updated_at' => now()->subMinute(),
    ]);

    $this->actingAs($this->admin)->get(route('tenant.dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('legacy_learning.has_active', false)
            ->where('legacy_learning.has_history', false));
});
