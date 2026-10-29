<?php

use App\Models\AuditLog;
use App\Models\ModuleAssignment;
use App\Models\Package;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TrainingModule;
use App\Models\User;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia as Assert;

function createAssignmentSubscription(Tenant $tenant, bool $includesAll = true, array $moduleIds = []): Package
{
    $package = Package::create([
        'name' => 'Assignment '.uniqid(),
        'slug' => 'assignment-'.uniqid(),
        'price_monthly' => 100,
        'max_users' => 100,
        'features' => ['training'],
        'includes_all_modules' => $includesAll,
        'is_active' => true,
    ]);

    if (! $includesAll) {
        $package->modules()->attach($moduleIds);
    }

    Subscription::create([
        'tenant_id' => $tenant->id,
        'package_id' => $package->id,
        'status' => 'active',
        'started_at' => now(),
    ]);

    return $package;
}

test('tenant admin can view assignments for their users', function () {
    $tenant = Tenant::factory()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $user = User::factory()->create(['tenant_id' => $tenant->id]);
    $module = TrainingModule::create(['title' => 'Test', 'content' => '...', 'duration_minutes' => 10]);

    ModuleAssignment::create([
        'user_id' => $user->id,
        'tenant_id' => $tenant->id,
        'training_module_id' => $module->id,
        'status' => 'assigned',
    ]);

    $this->actingAs($admin)
        ->get(route('tenant.assignments.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('Tenant/Assignments/Index'));
});

test('tenant admin cannot create a new legacy module assignment after cutover', function () {
    $tenant = Tenant::factory()->create();
    $Package = Package::create(['name' => 'Ass-'.uniqid(), 'slug' => 'ass-'.uniqid(), 'price_monthly' => 100, 'max_users' => 100, 'features' => ['training'], 'includes_all_modules' => true, 'is_active' => true]);
    Subscription::create(['tenant_id' => $tenant->id, 'package_id' => $Package->id, 'status' => 'active', 'started_at' => now()]);
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $user = User::factory()->create(['tenant_id' => $tenant->id]);
    $module = TrainingModule::create(['title' => 'Test', 'content' => '...', 'duration_minutes' => 10, 'is_active' => true, 'status' => 'published']);

    $this->actingAs($admin)
        ->post(route('tenant.assignments.store'), [
            'user_id' => $user->id,
            'training_module_id' => $module->id,
        ])
        ->assertStatus(409);

    $this->assertDatabaseMissing('module_assignments', [
        'user_id' => $user->id,
        'training_module_id' => $module->id,
        'tenant_id' => $tenant->id,
    ]);
    $this->assertDatabaseHas('audit_logs', [
        'actor_user_id' => $admin->id,
        'action' => 'module.assignment_creation_blocked',
    ]);
});

test('legacy assignment cutover rejects crafted and mass-assignment payloads before validation', function () {
    $tenant = Tenant::factory()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);

    $this->actingAs($admin)->post(route('tenant.assignments.store'), [
        'user_id' => 999999,
        'training_module_id' => 999999,
        'tenant_id' => $tenant->id,
        'status' => 'completed',
        'score' => 100,
        'completed_at' => now()->toIso8601String(),
    ])->assertStatus(409);

    expect(ModuleAssignment::query()->count())->toBe(0);
});

test('learner and platform admin cannot invoke legacy assignment creation', function (string $role) {
    $tenant = Tenant::factory()->create();
    $actor = $role === 'learner'
        ? User::factory()->create(['tenant_id' => $tenant->id])
        : User::factory()->superAdmin()->create();

    $this->actingAs($actor)->post(route('tenant.assignments.store'), [
        'user_id' => 1,
        'training_module_id' => 1,
    ])->assertForbidden();

    expect(ModuleAssignment::query()->count())->toBe(0);
})->with(['learner', 'platform admin']);

test('tenant admin cannot assign module to user from another tenant', function () {
    $tenantA = Tenant::factory()->create();
    $tenantB = Tenant::factory()->create();

    $adminA = User::factory()->tenantAdmin()->create(['tenant_id' => $tenantA->id]);
    $userB = User::factory()->create(['tenant_id' => $tenantB->id]);
    $module = TrainingModule::create(['title' => 'Test', 'content' => '...', 'duration_minutes' => 10, 'is_active' => true]);

    $this->actingAs($adminA)
        ->post(route('tenant.assignments.store'), [
            'user_id' => $userB->id,
            'training_module_id' => $module->id,
        ])
        ->assertStatus(409);

    $this->assertDatabaseMissing('module_assignments', ['user_id' => $userB->id]);
});

test('legacy history page does not expose assignment creation options', function () {
    $tenant = Tenant::factory()->create();
    createAssignmentSubscription($tenant);
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $this->actingAs($admin)->get(route('tenant.assignments.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('assignments')
            ->missing('users')
            ->missing('modules')
        );
});

test('privileged and inactive users cannot be assignment targets', function (string $targetType) {
    $tenant = Tenant::factory()->create();
    createAssignmentSubscription($tenant);
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $target = match ($targetType) {
        'tenant admin' => User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]),
        default => User::factory()->create(['tenant_id' => $tenant->id, 'is_active' => false]),
    };
    $module = TrainingModule::create([
        'title' => 'Eligible Module', 'content' => '...', 'duration_minutes' => 10,
        'is_active' => true, 'status' => 'published',
    ]);

    $this->actingAs($admin)->post(route('tenant.assignments.store'), [
        'user_id' => $target->id,
        'training_module_id' => $module->id,
    ])->assertStatus(409);

    $this->assertDatabaseMissing('module_assignments', ['user_id' => $target->id]);
})->with(['tenant admin', 'inactive learner']);

test('super admin cannot be an assignment target', function () {
    $tenant = Tenant::factory()->create();
    createAssignmentSubscription($tenant);
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $superAdmin = User::factory()->superAdmin()->create();
    $module = TrainingModule::create([
        'title' => 'Eligible Module', 'content' => '...', 'duration_minutes' => 10,
        'is_active' => true, 'status' => 'published',
    ]);

    $this->actingAs($admin)->post(route('tenant.assignments.store'), [
        'user_id' => $superAdmin->id,
        'training_module_id' => $module->id,
    ])->assertStatus(409);

    $this->assertDatabaseMissing('module_assignments', ['user_id' => $superAdmin->id]);
});

test('legacy history does not calculate assignable module ids', function () {
    $tenant = Tenant::factory()->create();
    createAssignmentSubscription($tenant);
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id]);
    $assignedModule = TrainingModule::create([
        'title' => 'Assigned', 'content' => '...', 'duration_minutes' => 10,
        'is_active' => true, 'status' => 'published',
    ]);
    ModuleAssignment::create([
        'tenant_id' => $tenant->id,
        'user_id' => $learner->id,
        'training_module_id' => $assignedModule->id,
        'status' => 'assigned',
    ]);

    $this->actingAs($admin)->get(route('tenant.assignments.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('assignments', 1)
            ->missing('users')
            ->missing('modules')
        );
});

test('duplicate assignment is rejected by the backend', function () {
    $tenant = Tenant::factory()->create();
    createAssignmentSubscription($tenant);
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id]);
    $module = TrainingModule::create([
        'title' => 'Duplicate Guard', 'content' => '...', 'duration_minutes' => 10,
        'is_active' => true, 'status' => 'published',
    ]);
    ModuleAssignment::create([
        'tenant_id' => $tenant->id,
        'user_id' => $learner->id,
        'training_module_id' => $module->id,
        'status' => 'assigned',
    ]);

    $this->actingAs($admin)->post(route('tenant.assignments.store'), [
        'user_id' => $learner->id,
        'training_module_id' => $module->id,
    ])->assertStatus(409);

    expect(ModuleAssignment::where('user_id', $learner->id)
        ->where('training_module_id', $module->id)->count())->toBe(1);
});

test('unentitled module is rejected', function () {
    $tenant = Tenant::factory()->create();
    $entitledModule = TrainingModule::create([
        'title' => 'Entitled', 'content' => '...', 'duration_minutes' => 10,
        'is_active' => true, 'status' => 'published',
    ]);
    $unentitledModule = TrainingModule::create([
        'title' => 'Not Entitled', 'content' => '...', 'duration_minutes' => 10,
        'is_active' => true, 'status' => 'published',
    ]);
    createAssignmentSubscription($tenant, false, [$entitledModule->id]);
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id]);

    $this->actingAs($admin)->post(route('tenant.assignments.store'), [
        'user_id' => $learner->id,
        'training_module_id' => $unentitledModule->id,
    ])->assertStatus(409);
});

test('inactive and unpublished modules are rejected', function (bool $isActive, string $status) {
    $tenant = Tenant::factory()->create();
    $module = TrainingModule::create([
        'title' => 'Unavailable', 'content' => '...', 'duration_minutes' => 10,
        'is_active' => $isActive, 'status' => $status,
    ]);
    createAssignmentSubscription($tenant, false, [$module->id]);
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id]);

    $this->actingAs($admin)->post(route('tenant.assignments.store'), [
        'user_id' => $learner->id,
        'training_module_id' => $module->id,
    ])->assertStatus(409);

    $this->assertDatabaseMissing('module_assignments', [
        'user_id' => $learner->id,
        'training_module_id' => $module->id,
    ]);
})->with([
    'inactive' => [false, 'published'],
    'unpublished' => [true, 'draft'],
]);

test('historical assignment remains visible after learner and module become unavailable', function () {
    $tenant = Tenant::factory()->create();
    createAssignmentSubscription($tenant);
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id]);
    $module = TrainingModule::create([
        'title' => 'Historical', 'content' => '...', 'duration_minutes' => 10,
        'is_active' => true, 'status' => 'published',
    ]);
    $assignment = ModuleAssignment::create([
        'tenant_id' => $tenant->id,
        'user_id' => $learner->id,
        'training_module_id' => $module->id,
        'status' => 'assigned',
    ]);
    $learner->update(['is_active' => false]);
    $module->update(['is_active' => false, 'status' => 'archived']);

    $this->actingAs($admin)->get(route('tenant.assignments.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('assignments', 1)
            ->where('assignments.0.id', $assignment->id)
            ->where('assignments.0.user.name', $learner->name)
            ->where('assignments.0.module.title', 'Historical')
        );
});

test('tenant admin cannot manufacture learner completion', function () {
    $tenant = Tenant::factory()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id]);
    $module = TrainingModule::create([
        'title' => 'Scored Module', 'content' => '...', 'duration_minutes' => 10,
        'is_active' => true, 'status' => 'published',
    ]);
    $assignment = ModuleAssignment::create([
        'tenant_id' => $tenant->id,
        'user_id' => $learner->id,
        'training_module_id' => $module->id,
        'status' => 'in_progress',
        'score' => 37,
    ]);

    $this->actingAs($admin)->patchJson(route('tenant.assignments.update', $assignment), [
        'status' => 'completed',
        'score' => 100,
        'completed_at' => now()->toIso8601String(),
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['status', 'score', 'completed_at']);

    $assignment->refresh();
    expect($assignment->status)->toBe('in_progress')
        ->and($assignment->score)->toBe(37)
        ->and($assignment->completed_at)->toBeNull();
});

test('tenant admin can cancel an active assignment with immutable evidence', function (string $initialStatus) {
    $tenant = Tenant::factory()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id]);
    $module = TrainingModule::create(['title' => 'Cancelable', 'content' => '...', 'duration_minutes' => 10]);
    $assignment = ModuleAssignment::create([
        'tenant_id' => $tenant->id,
        'user_id' => $learner->id,
        'training_module_id' => $module->id,
        'status' => $initialStatus,
        'score' => 37,
    ]);

    $this->actingAs($admin)->patch(route('tenant.assignments.update', $assignment), [
        'status' => 'cancelled',
        'cancellation_reason' => 'Learner berpindah tanggung jawab.',
    ])->assertRedirect(route('tenant.assignments.index'));

    $assignment->refresh();
    expect($assignment->status)->toBe('cancelled')
        ->and($assignment->score)->toBe(37)
        ->and($assignment->completed_at)->toBeNull()
        ->and($assignment->cancelled_at)->not->toBeNull()
        ->and($assignment->cancelled_by)->toBe($admin->id)
        ->and($assignment->cancellation_reason)->toBe('Learner berpindah tanggung jawab.');
    $this->assertDatabaseHas('audit_logs', [
        'action' => 'assignment.cancelled',
        'actor_user_id' => $admin->id,
        'subject_id' => (string) $assignment->id,
    ]);
})->with(['assigned', 'in_progress']);

test('assignment cancellation requires a reason', function () {
    $tenant = Tenant::factory()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id]);
    $module = TrainingModule::create(['title' => 'Reason', 'content' => '...', 'duration_minutes' => 10]);
    $assignment = ModuleAssignment::create([
        'tenant_id' => $tenant->id, 'user_id' => $learner->id,
        'training_module_id' => $module->id, 'status' => 'assigned',
    ]);

    $this->actingAs($admin)->patchJson(route('tenant.assignments.update', $assignment), [
        'status' => 'cancelled',
    ])->assertUnprocessable()->assertJsonValidationErrors('cancellation_reason');

    expect($assignment->fresh()->status)->toBe('assigned');
});

test('tenant admin cannot inject assignment ownership or result fields during cancellation', function (string $field, mixed $value) {
    $tenant = Tenant::factory()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id]);
    $module = TrainingModule::create(['title' => 'Protected', 'content' => '...', 'duration_minutes' => 10]);
    $assignment = ModuleAssignment::create([
        'tenant_id' => $tenant->id, 'user_id' => $learner->id,
        'training_module_id' => $module->id, 'status' => 'assigned',
    ]);

    $this->actingAs($admin)->patchJson(route('tenant.assignments.update', $assignment), [
        'status' => 'cancelled',
        'cancellation_reason' => 'Permintaan sah.',
        $field => $value,
    ])->assertUnprocessable()->assertJsonValidationErrors($field);

    expect($assignment->fresh()->status)->toBe('assigned');
})->with([
    'score' => ['score', 100],
    'pretest score' => ['pretest_score', 100],
    'completion time' => ['completed_at', '2026-10-07T10:00:00+07:00'],
    'tenant' => ['tenant_id', '00000000-0000-0000-0000-000000000000'],
    'learner' => ['user_id', 999999],
    'learner alias' => ['learner_id', 999999],
    'module' => ['training_module_id', 999999],
]);

test('completed and already cancelled assignments cannot be cancelled', function (string $status) {
    $tenant = Tenant::factory()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id]);
    $module = TrainingModule::create(['title' => 'Terminal', 'content' => '...', 'duration_minutes' => 10]);
    $attributes = [
        'tenant_id' => $tenant->id, 'user_id' => $learner->id,
        'training_module_id' => $module->id, 'status' => $status,
    ];
    if ($status === 'completed') {
        $attributes['completed_at'] = now();
    } else {
        $attributes += [
            'cancelled_at' => now(),
            'cancelled_by' => $admin->id,
            'cancellation_reason' => 'Sudah dibatalkan.',
        ];
    }
    $assignment = ModuleAssignment::forceCreate($attributes);

    $this->actingAs($admin)->patchJson(route('tenant.assignments.update', $assignment), [
        'status' => 'cancelled', 'cancellation_reason' => 'Coba lagi.',
    ])->assertUnprocessable();
})->with(['completed', 'cancelled']);

test('cross tenant and wrong role cannot cancel an assignment', function (string $actorType) {
    $tenant = Tenant::factory()->create();
    $otherTenant = Tenant::factory()->create();
    $learner = User::factory()->create(['tenant_id' => $tenant->id]);
    $module = TrainingModule::create(['title' => 'Protected tenant', 'content' => '...', 'duration_minutes' => 10]);
    $assignment = ModuleAssignment::create([
        'tenant_id' => $tenant->id, 'user_id' => $learner->id,
        'training_module_id' => $module->id, 'status' => 'assigned',
    ]);
    $actor = $actorType === 'other tenant'
        ? User::factory()->tenantAdmin()->create(['tenant_id' => $otherTenant->id])
        : User::factory()->create(['tenant_id' => $tenant->id]);

    $this->actingAs($actor)->patchJson(route('tenant.assignments.update', $assignment), [
        'status' => 'cancelled', 'cancellation_reason' => 'Tidak berwenang.',
    ])->assertForbidden();

    expect($assignment->fresh()->status)->toBe('assigned');
})->with(['other tenant', 'wrong role']);

test('cancellation preserves quiz history and blocks further learner mutation', function () {
    $tenant = Tenant::factory()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id]);
    $module = TrainingModule::create(['title' => 'History', 'content' => '...', 'duration_minutes' => 10]);
    $quiz = Quiz::create([
        'training_module_id' => $module->id,
        'title' => 'Historical result',
        'purpose' => 'posttest',
        'passing_score' => 70,
    ]);
    $assignment = ModuleAssignment::create([
        'tenant_id' => $tenant->id, 'user_id' => $learner->id,
        'training_module_id' => $module->id, 'status' => 'in_progress', 'score' => 25,
    ]);
    $attempt = QuizAttempt::create([
        'quiz_id' => $quiz->id,
        'user_id' => $learner->id,
        'tenant_id' => $tenant->id,
        'status' => 'submitted',
        'started_at' => now()->subMinute(),
        'submitted_at' => now(),
        'score' => 25,
        'passed' => false,
        'answers' => [],
    ]);

    $this->actingAs($admin)->patch(route('tenant.assignments.update', $assignment), [
        'status' => 'cancelled', 'cancellation_reason' => 'Program dihentikan.',
    ])->assertRedirect();

    $this->assertDatabaseHas('quiz_attempts', [
        'id' => $attempt->id, 'score' => 25, 'passed' => false,
    ]);
    $this->actingAs($learner)
        ->patchJson(route('user.training.complete', $assignment))
        ->assertUnprocessable();
    $this->postJson(route('user.training.quiz.start', $assignment))
        ->assertUnprocessable();
    expect($assignment->fresh()->status)->toBe('cancelled');
});

test('assignment history loads soft deleted learners without exposing them as eligible', function () {
    $tenant = Tenant::factory()->create();
    createAssignmentSubscription($tenant);
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id]);
    $module = TrainingModule::create([
        'title' => 'Historical Module', 'content' => '...', 'duration_minutes' => 10,
        'is_active' => true, 'status' => 'published',
    ]);
    ModuleAssignment::create([
        'tenant_id' => $tenant->id,
        'user_id' => $learner->id,
        'training_module_id' => $module->id,
        'status' => 'assigned',
    ]);
    $learner->delete();

    $this->actingAs($admin)->get(route('tenant.assignments.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->missing('users')
            ->missing('modules')
            ->where('assignments.0.user.name', $learner->name)
            ->where('assignments.0.module.title', $module->title)
        );
});

test('legacy history remains available when there are no active learners', function () {
    $tenant = Tenant::factory()->create();
    createAssignmentSubscription($tenant);
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    User::factory()->create(['tenant_id' => $tenant->id, 'is_active' => false]);
    User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);

    $this->actingAs($admin)->get(route('tenant.assignments.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('assignments', 0)
            ->missing('users')
            ->missing('modules'));
});

test('blocked legacy creation does not attempt a training notification', function () {
    $tenant = Tenant::factory()->create();
    createAssignmentSubscription($tenant);
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id]);
    $module = TrainingModule::create([
        'title' => 'Notification Failure', 'content' => '...', 'duration_minutes' => 10,
        'is_active' => true, 'status' => 'published',
    ]);
    Event::fake([NotificationSending::class]);
    Log::spy();

    $this->actingAs($admin)->post(route('tenant.assignments.store'), [
        'user_id' => $learner->id,
        'training_module_id' => $module->id,
    ])->assertStatus(409);

    $this->assertDatabaseMissing('module_assignments', [
        'user_id' => $learner->id,
        'training_module_id' => $module->id,
        'tenant_id' => $tenant->id,
    ]);
    expect(AuditLog::where('action', 'module.assignment_creation_blocked')->exists())->toBeTrue();
    Event::assertNotDispatched(NotificationSending::class);
    Log::shouldNotHaveReceived('warning');
});
