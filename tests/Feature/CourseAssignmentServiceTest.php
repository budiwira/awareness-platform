<?php

use App\Enums\CourseAssignmentStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseVersion;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CourseAssignmentService;
use App\Services\CourseRetirementService;
use App\Services\TenantEntitlement;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

function assignmentServiceFixture(bool $entitled = true, bool $published = true, bool $subscribed = true): array
{
    $tenant = Tenant::factory()->create();
    $platform = User::factory()->superAdmin()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::User]);
    $package = Package::create([
        'name' => 'Course Package', 'slug' => 'course-package-'.uniqid(), 'price_monthly' => 100,
        'max_users' => 100, 'features' => ['training'], 'includes_all_modules' => false,
        'is_active' => true, 'is_free' => false,
    ]);
    $subscription = null;
    if ($subscribed) {
        $subscription = Subscription::create([
            'tenant_id' => $tenant->id, 'package_id' => $package->id, 'kind' => 'standard',
            'status' => 'active', 'started_at' => now()->subMinute(), 'ends_at' => now()->addDay(),
        ]);
    }
    $course = Course::forceCreate(['code' => 'service-'.uniqid(), 'created_by' => $platform->id]);
    $version = CourseVersion::forceCreate([
        'course_id' => $course->id, 'version_number' => 1, 'state' => $published ? 'published' : 'draft',
        'title' => 'Course Aman', 'learning_objectives' => [], 'created_by' => $platform->id,
        'published_by' => $published ? $platform->id : null, 'published_at' => $published ? now() : null,
    ]);
    if ($published) {
        $course->forceFill(['current_published_version_id' => $version->id])->save();
    }
    if ($entitled) {
        $package->courses()->attach($course->id, ['created_by' => $platform->id, 'created_at' => now()]);
    }

    return compact('tenant', 'platform', 'admin', 'learner', 'package', 'subscription', 'course', 'version');
}

function expectCourseAssignmentValidation(Closure $operation, string $field): void
{
    try {
        $operation();
        test()->fail('Expected Course assignment validation failure.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey($field);
    }
}

test('tenant admin creates an assignment pinned to the current published version with one audit event', function () {
    $fixture = assignmentServiceFixture();
    $assignment = app(CourseAssignmentService::class)->create($fixture['admin'], $fixture['learner']->id, $fixture['course']->id);

    expect($assignment->tenant_id)->toBe($fixture['tenant']->id)
        ->and($assignment->learner_id)->toBe($fixture['learner']->id)
        ->and($assignment->course_version_id)->toBe($fixture['version']->id)
        ->and($assignment->assigned_by)->toBe($fixture['admin']->id)
        ->and($assignment->status)->toBe(CourseAssignmentStatus::Assigned)
        ->and(AuditLog::where('action', 'course.assignment_created')->where('subject_id', (string) $assignment->id)->count())->toBe(1);
});

test('later Course publication never moves an existing assignment pin', function () {
    $fixture = assignmentServiceFixture();
    $assignment = app(CourseAssignmentService::class)->create($fixture['admin'], $fixture['learner']->id, $fixture['course']->id);
    $next = CourseVersion::forceCreate([
        'course_id' => $fixture['course']->id, 'version_number' => 2, 'state' => 'published',
        'title' => 'Course Aman V2', 'learning_objectives' => [], 'created_by' => $fixture['platform']->id,
        'published_by' => $fixture['platform']->id, 'published_at' => now(),
    ]);
    $fixture['course']->forceFill(['current_published_version_id' => $next->id])->save();

    expect($assignment->fresh()->course_version_id)->toBe($fixture['version']->id);
});

test('Tenant Admin assignment history reads its pinned Version after entitlement removal and Course retirement', function () {
    $fixture = assignmentServiceFixture();
    $assignment = app(CourseAssignmentService::class)->create($fixture['admin'], $fixture['learner']->id, $fixture['course']->id);
    $next = CourseVersion::forceCreate([
        'course_id' => $fixture['course']->id, 'version_number' => 2, 'state' => 'published',
        'title' => 'Course Aman V2', 'learning_objectives' => [], 'created_by' => $fixture['platform']->id,
        'published_by' => $fixture['platform']->id, 'published_at' => now(),
    ]);
    $fixture['course']->forceFill(['current_published_version_id' => $next->id])->save();
    $fixture['package']->courses()->detach($fixture['course']->id);
    app(CourseRetirementService::class)->retire($fixture['platform'], $fixture['course'], 'Course ditutup.');

    $this->actingAs($fixture['admin'])
        ->get(route('tenant.course-assignments.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('assignments.0.id', $assignment->id)
            ->where('assignments.0.course_title', $fixture['version']->title)
            ->where('assignments.0.version_number', 1));

    $this->actingAs($fixture['admin'])
        ->get(route('tenant.course-assignments.show', $assignment))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('assignment.id', $assignment->id)
            ->where('assignment.course_title', $fixture['version']->title)
            ->where('assignment.version_number', 1));
});

test('assignment rejects foreign inactive and wrong-role learners', function (string $scenario) {
    $fixture = assignmentServiceFixture();
    $learner = match ($scenario) {
        'foreign' => User::factory()->create(),
        'inactive' => tap($fixture['learner'])->update(['is_active' => false]),
        'wrong role' => User::factory()->tenantAdmin()->create(['tenant_id' => $fixture['tenant']->id]),
    };

    expectCourseAssignmentValidation(
        fn () => app(CourseAssignmentService::class)->create($fixture['admin'], $learner->id, $fixture['course']->id),
        'learner_id',
    );
})->with(['foreign', 'inactive', 'wrong role']);

test('assignment requires an active subscription entitlement published version and non-retired Course', function (string $scenario) {
    $fixture = match ($scenario) {
        'subscription' => assignmentServiceFixture(subscribed: false),
        'entitlement' => assignmentServiceFixture(entitled: false),
        'published' => assignmentServiceFixture(published: false),
        'retired' => assignmentServiceFixture(),
    };
    if ($scenario === 'retired') {
        $fixture['course']->forceFill([
            'retired_at' => now(), 'retired_by' => $fixture['platform']->id, 'retirement_reason' => 'Digantikan Course baru.',
        ])->save();
    }

    expectCourseAssignmentValidation(
        fn () => app(CourseAssignmentService::class)->create($fixture['admin'], $fixture['learner']->id, $fixture['course']->id),
        'course_id',
    );
})->with(['subscription', 'entitlement', 'published', 'retired']);

test('wrong actors cannot create or cancel Course assignments', function () {
    $fixture = assignmentServiceFixture();
    $assignment = app(CourseAssignmentService::class)->create($fixture['admin'], $fixture['learner']->id, $fixture['course']->id);

    expect(fn () => app(CourseAssignmentService::class)->create($fixture['learner'], $fixture['learner']->id, $fixture['course']->id))->toThrow(HttpException::class);
    expect(fn () => app(CourseAssignmentService::class)->cancel($fixture['learner'], $assignment, 'Tidak berwenang'))->toThrow(HttpException::class);
});

test('open assignment blocks reassignment while completed and cancelled history allow fresh assignment', function () {
    $fixture = assignmentServiceFixture();
    $service = app(CourseAssignmentService::class);
    $first = $service->create($fixture['admin'], $fixture['learner']->id, $fixture['course']->id);
    expectCourseAssignmentValidation(fn () => $service->create($fixture['admin'], $fixture['learner']->id, $fixture['course']->id), 'course_id');

    $service->cancel($fixture['admin'], $first, '  Dipindahkan ke jadwal baru.  ');
    $fresh = $service->create($fixture['admin'], $fixture['learner']->id, $fixture['course']->id);
    expect($fresh->id)->not->toBe($first->id)
        ->and($fresh->completions()->count())->toBe(0)
        ->and($first->fresh()->cancellation_reason)->toBe('Dipindahkan ke jadwal baru.');

    $fresh->forceFill(['status' => 'in_progress', 'started_at' => now()])->save();
    $fresh->forceFill(['status' => 'completed', 'completed_at' => now()])->save();
    $recurrent = $service->create($fixture['admin'], $fixture['learner']->id, $fixture['course']->id);
    expect($recurrent->id)->not->toBe($fresh->id)
        ->and($recurrent->status)->toBe(CourseAssignmentStatus::Assigned)
        ->and($recurrent->completions()->count())->toBe(0);
    expectCourseAssignmentValidation(fn () => $service->create($fixture['admin'], $fixture['learner']->id, $fixture['course']->id), 'course_id');
});

test('cancellation requires a reason preserves rows and audits the transition once', function () {
    $fixture = assignmentServiceFixture();
    $service = app(CourseAssignmentService::class);
    $assignment = $service->create($fixture['admin'], $fixture['learner']->id, $fixture['course']->id);

    expectCourseAssignmentValidation(fn () => $service->cancel($fixture['admin'], $assignment, '   '), 'cancellation_reason');
    $cancelled = $service->cancel($fixture['admin'], $assignment, 'Kebutuhan organisasi berubah.');

    expect($cancelled->status)->toBe(CourseAssignmentStatus::Cancelled)
        ->and($cancelled->cancelled_by)->toBe($fixture['admin']->id)
        ->and(CourseAssignment::find($assignment->id))->not->toBeNull()
        ->and(AuditLog::where('action', 'course.assignment_cancelled')->where('subject_id', (string) $assignment->id)->count())->toBe(1);
    expectCourseAssignmentValidation(fn () => $service->cancel($fixture['admin'], $cancelled, 'Sekali lagi'), 'status');
});

test('foreign tenant admin cannot cancel and completed assignment is terminal', function () {
    $fixture = assignmentServiceFixture();
    $assignment = app(CourseAssignmentService::class)->create($fixture['admin'], $fixture['learner']->id, $fixture['course']->id);
    $foreign = User::factory()->tenantAdmin()->create();

    expect(fn () => app(CourseAssignmentService::class)->cancel($foreign, $assignment, 'Lintas tenant'))->toThrow(HttpException::class);

    $assignment->forceFill(['status' => 'in_progress', 'started_at' => now()])->save();
    $assignment->forceFill(['status' => 'completed', 'completed_at' => now()])->save();
    expectCourseAssignmentValidation(fn () => app(CourseAssignmentService::class)->cancel($fixture['admin'], $assignment, 'Terlambat'), 'status');
});

test('Course entitlement helpers honor subscription lifecycle and current package membership', function () {
    $fixture = assignmentServiceFixture();
    $entitlement = app(TenantEntitlement::class);

    expect($entitlement->hasCourse($fixture['tenant'], $fixture['course']->id))->toBeTrue()
        ->and($entitlement->getEntitledCourseIds($fixture['tenant']))->toBe([$fixture['course']->id]);

    $fixture['package']->courses()->detach($fixture['course']->id);
    expect(app(TenantEntitlement::class)->hasCourse($fixture['tenant'], $fixture['course']->id))->toBeFalse();

    $fixture['package']->courses()->attach($fixture['course']->id, ['created_by' => $fixture['platform']->id, 'created_at' => now()]);
    $fixture['subscription']->update(['ends_at' => now()]);
    expect(app(TenantEntitlement::class)->getEntitledCourseIds($fixture['tenant']))->toBe([]);
});

test('entitlement removal keeps an existing assignment but blocks new assignment creation', function () {
    $fixture = assignmentServiceFixture();
    $service = app(CourseAssignmentService::class);
    $assignment = $service->create($fixture['admin'], $fixture['learner']->id, $fixture['course']->id);
    $otherLearner = User::factory()->create(['tenant_id' => $fixture['tenant']->id]);
    $fixture['package']->courses()->detach($fixture['course']->id);

    expect($assignment->fresh())->not->toBeNull();
    expectCourseAssignmentValidation(fn () => $service->create($fixture['admin'], $otherLearner->id, $fixture['course']->id), 'course_id');
});

test('Course assignment HTTP boundary rejects server-owned fields and enforces tenant-admin role', function () {
    $fixture = assignmentServiceFixture();

    $this->actingAs($fixture['admin'])->post(route('tenant.course-assignments.store'), [
        'learner_id' => $fixture['learner']->id,
        'course_id' => $fixture['course']->id,
        'course_version_id' => $fixture['version']->id,
    ])->assertSessionHasErrors('course_version_id');
    expect(CourseAssignment::count())->toBe(0);

    $this->actingAs($fixture['admin'])->post(route('tenant.course-assignments.store'), [
        'learner_id' => $fixture['learner']->id,
        'course_id' => $fixture['course']->id,
    ])->assertRedirect()
        ->assertSessionHas('success', 'Course berhasil ditugaskan.');

    $this->actingAs($fixture['admin'])
        ->get(route('tenant.course-assignments.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('assignments.0.learner.id', $fixture['learner']->id)
            ->where('assignments.0.course_title', $fixture['version']->title)
        );

    $other = assignmentServiceFixture();
    $this->actingAs($fixture['learner'])->post(route('tenant.course-assignments.store'), [
        'learner_id' => $other['learner']->id,
        'course_id' => $other['course']->id,
    ])->assertForbidden();
});

test('Course assignment cancellation HTTP boundary enforces reason and own tenant', function () {
    $fixture = assignmentServiceFixture();
    $assignment = app(CourseAssignmentService::class)->create($fixture['admin'], $fixture['learner']->id, $fixture['course']->id);
    $foreign = assignmentServiceFixture();

    $this->actingAs($fixture['admin'])->patch(route('tenant.course-assignments.cancel', $assignment), [])
        ->assertSessionHasErrors('cancellation_reason');
    $this->actingAs($foreign['admin'])->patch(route('tenant.course-assignments.cancel', $assignment), [
        'cancellation_reason' => 'Lintas tenant',
    ])->assertForbidden();
    $this->actingAs($fixture['admin'])->patch(route('tenant.course-assignments.cancel', $assignment), [
        'cancellation_reason' => 'Dibatalkan admin.',
    ])->assertRedirect();

    expect($assignment->fresh()->status)->toBe(CourseAssignmentStatus::Cancelled);
});
