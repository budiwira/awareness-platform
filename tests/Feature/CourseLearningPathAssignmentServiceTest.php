<?php

use App\Enums\AwarenessProgramCompletionPolicy;
use App\Enums\CourseAssignmentStatus;
use App\Enums\LearningPathAssignmentStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseVersion;
use App\Models\LearningPathAssignment;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\LearningPathAssignmentService;
use App\Services\LearningPathService;
use App\Services\Reporting\Course\CourseReportRange;
use App\Services\Reporting\Course\PathPerformanceReadModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

function pathAssignmentFixture(int $courseCount = 2): array
{
    $tenant = Tenant::factory()->create();
    $platform = User::factory()->superAdmin()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::User]);
    $package = Package::create(['name' => 'Path Package', 'slug' => 'path-package-'.uniqid(), 'price_monthly' => 100, 'max_users' => 100, 'features' => ['training'], 'includes_all_modules' => false, 'is_active' => true, 'is_free' => false]);
    Subscription::create(['tenant_id' => $tenant->id, 'package_id' => $package->id, 'kind' => 'standard', 'status' => 'active', 'started_at' => now()->subMinute(), 'ends_at' => now()->addDay()]);
    $courses = collect();
    for ($index = 1; $index <= $courseCount; $index++) {
        $course = Course::forceCreate(['code' => 'path-course-'.$index.'-'.uniqid(), 'created_by' => $platform->id, 'next_version_number' => 2]);
        $version = CourseVersion::forceCreate(['course_id' => $course->id, 'version_number' => 1, 'state' => 'published', 'title' => "Path Course {$index}", 'learning_objectives' => [], 'created_by' => $platform->id, 'published_by' => $platform->id, 'published_at' => now()]);
        $course->forceFill(['current_published_version_id' => $version->id])->save();
        $package->courses()->attach($course->id, ['created_by' => $platform->id, 'created_at' => now()]);
        $courses->push($course->fresh('currentPublishedVersion'));
    }
    $catalogue = app(LearningPathService::class)->create($platform, ['code' => 'assigned-path-'.uniqid(), 'name' => 'Path Snapshot', 'description' => 'Deskripsi awal.']);
    app(LearningPathService::class)->syncCourses($platform, $catalogue, $courses->values()->map(fn ($course, $index) => ['course_id' => $course->id, 'is_required' => $index === 0])->all());
    $catalogue = app(LearningPathService::class)->activate($platform, $catalogue);

    return compact('tenant', 'platform', 'admin', 'learner', 'package', 'courses', 'catalogue');
}

function completedCourseAssignment(array $fixture, Course $course, ?CourseVersion $version = null): CourseAssignment
{
    $version ??= $course->currentPublishedVersion;

    return CourseAssignment::forceCreate(['tenant_id' => $fixture['tenant']->id, 'learner_id' => $fixture['learner']->id, 'course_id' => $course->id, 'course_version_id' => $version->id, 'assigned_by' => $fixture['admin']->id, 'status' => CourseAssignmentStatus::Completed, 'assigned_at' => now()->subDays(2), 'started_at' => now()->subDays(2), 'completed_at' => now()->subDay()]);
}

test('Path assignment atomically snapshots metadata order requirements exact versions and child provenance', function () {
    $fixture = pathAssignmentFixture();
    $assignment = app(LearningPathAssignmentService::class)->assign($fixture['admin'], $fixture['learner']->id, $fixture['catalogue']->id, AwarenessProgramCompletionPolicy::AcceptExistingCompletion);

    expect($assignment->status)->toBe(LearningPathAssignmentStatus::Active)
        ->and($assignment->path_name_snapshot)->toBe('Path Snapshot')
        ->and($assignment->courseSnapshots)->toHaveCount(2)
        ->and($assignment->courseSnapshots->pluck('position')->all())->toBe([1, 2])
        ->and($assignment->courseSnapshots->pluck('is_required')->all())->toBe([true, false])
        ->and($assignment->courseSnapshots->pluck('course_version_id')->all())->toBe($fixture['courses']->pluck('current_published_version_id')->all())
        ->and($assignment->courseSnapshots->every(fn ($row) => $row->course_assignment_id !== null))->toBeTrue()
        ->and(AuditLog::where('action', 'learning_path_assignment.created')->where('subject_id', (string) $assignment->id)->count())->toBe(1);
});

test('Path reporting uses immutable cohorts cutoff evidence required rows and blocked children', function () {
    $fixture = pathAssignmentFixture();
    $owner = DB::connection();
    $serverNow = CarbonImmutable::parse($owner->scalar('SELECT CURRENT_TIMESTAMP'));
    $learners = collect([
        $fixture['learner'],
        User::factory()->create(['tenant_id' => $fixture['tenant']->id, 'name' => 'Bima Path']),
        User::factory()->create(['tenant_id' => $fixture['tenant']->id, 'name' => 'Citra Path']),
    ]);
    $states = ['active', 'completed', 'cancelled'];

    foreach ($learners as $index => $learner) {
        $status = $states[$index];
        $pathAssignmentId = $owner->table('learning_path_assignments')->insertGetId([
            'tenant_id' => $fixture['tenant']->id,
            'learner_id' => $learner->id,
            'learning_path_id' => $fixture['catalogue']->id,
            'path_code_snapshot' => $fixture['catalogue']->code,
            'path_name_snapshot' => 'Path Snapshot Historis',
            'path_description_snapshot' => 'Snapshot tidak mengikuti katalog.',
            'completion_policy' => 'accept_existing_completion',
            'status' => $status,
            'assigned_by' => $fixture['admin']->id,
            'assigned_at' => $serverNow,
            'completed_at' => $status === 'completed' ? $serverNow->addHour() : null,
            'cancelled_at' => $status === 'cancelled' ? $serverNow->addHour() : null,
            'cancelled_by' => $status === 'cancelled' ? $fixture['admin']->id : null,
            'cancellation_reason' => $status === 'cancelled' ? 'Tidak lagi diperlukan.' : null,
            'created_at' => $serverNow,
            'updated_at' => $serverNow,
        ]);

        foreach ($fixture['courses'] as $courseIndex => $course) {
            $required = $courseIndex === 0;
            $childStatus = $required && $status === 'completed'
                ? 'completed'
                : ($required && $status === 'active' ? 'needs_attention' : 'assigned');
            $courseAssignmentId = $owner->table('course_assignments')->insertGetId([
                'tenant_id' => $fixture['tenant']->id,
                'learner_id' => $learner->id,
                'course_id' => $course->id,
                'course_version_id' => $course->current_published_version_id,
                'assigned_by' => $fixture['admin']->id,
                'status' => $childStatus,
                'assigned_at' => $serverNow,
                'started_at' => in_array($childStatus, ['completed', 'needs_attention'], true) ? $serverNow : null,
                'completed_at' => $childStatus === 'completed' ? $serverNow->addMinutes(30) : null,
                'created_at' => $serverNow,
                'updated_at' => $serverNow,
            ]);
            $owner->table('learning_path_assignment_courses')->insert([
                'learning_path_assignment_id' => $pathAssignmentId,
                'tenant_id' => $fixture['tenant']->id,
                'learner_id' => $learner->id,
                'course_id' => $course->id,
                'course_version_id' => $course->current_published_version_id,
                'position' => $courseIndex + 1,
                'is_required' => $required,
                'course_assignment_id' => $courseAssignmentId,
                'created_at' => $serverNow,
                'updated_at' => $serverNow,
            ]);
        }
    }

    $owner->table('learning_paths')->where('id', $fixture['catalogue']->id)->update([
        'name' => 'Nama Katalog Saat Ini',
        'updated_at' => $serverNow->addHours(2),
    ]);
    DB::statement("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'tenant_admin', false)", [$fixture['tenant']->id, $fixture['admin']->id]);

    $range = new CourseReportRange(
        $serverNow->subDay(),
        $serverNow->addDay(),
        $serverNow->addDays(2),
        $serverNow->addDays(2),
    );
    $report = app(PathPerformanceReadModel::class)->forTenant($fixture['tenant']->id, $range, $fixture['catalogue']->id);
    $row = $report['paths']['data'][0];

    expect($row)->toMatchArray([
        'name_snapshot' => 'Path Snapshot Historis',
        'issued' => 3,
        'active' => 1,
        'completed' => 1,
        'cancelled' => 1,
        'blocked_active' => 1,
    ])->and($row['completion'])->toBe(['numerator' => 1, 'denominator' => 2, 'percentage' => 50.0])
        ->and($row['required_progress'])->toBe(['numerator' => 1, 'denominator' => 2, 'percentage' => 50.0])
        ->and($report['detail']['assignments']['data'])->toHaveCount(3)
        ->and($report['detail']['assignments']['data'][0]['courses'])->toHaveCount(2)
        ->and($report['detail']['assignments']['data'][0]['courses'][0])->toHaveKeys(['position', 'required', 'title', 'version_number', 'assignment_status'])
        ->and($report['definitions']['optional_rows'])->toBe('excluded_from_required_progress');
});

test('catalogue edits and later publication never rewrite an immutable Path assignment snapshot', function () {
    $fixture = pathAssignmentFixture();
    $assignment = app(LearningPathAssignmentService::class)->assign($fixture['admin'], $fixture['learner']->id, $fixture['catalogue']->id, AwarenessProgramCompletionPolicy::AcceptExistingCompletion);
    $pins = $assignment->courseSnapshots->pluck('course_version_id')->all();
    app(LearningPathService::class)->updateMetadata($fixture['platform'], $fixture['catalogue'], ['name' => 'Nama Baru', 'description' => null]);
    app(LearningPathService::class)->syncCourses($fixture['platform'], $fixture['catalogue'], [['course_id' => $fixture['courses'][1]->id, 'is_required' => true]]);
    $next = CourseVersion::forceCreate(['course_id' => $fixture['courses'][0]->id, 'version_number' => 2, 'state' => 'published', 'title' => 'Versi Dua', 'learning_objectives' => [], 'created_by' => $fixture['platform']->id, 'published_by' => $fixture['platform']->id, 'published_at' => now()]);
    $fixture['courses'][0]->forceFill(['current_published_version_id' => $next->id])->save();

    expect($assignment->fresh()->path_name_snapshot)->toBe('Path Snapshot')
        ->and($assignment->courseSnapshots()->orderBy('position')->pluck('course_version_id')->all())->toBe($pins)
        ->and($assignment->courseSnapshots()->orderBy('position')->pluck('is_required')->all())->toBe([true, false]);
});

test('collision matrix reuses or creates canonical exact CourseAssignments', function (string $scenario, AwarenessProgramCompletionPolicy $policy, string $expected) {
    $fixture = pathAssignmentFixture(1);
    $course = $fixture['courses'][0];
    if ($scenario === 'open exact') {
        CourseAssignment::forceCreate(['tenant_id' => $fixture['tenant']->id, 'learner_id' => $fixture['learner']->id, 'course_id' => $course->id, 'course_version_id' => $course->current_published_version_id, 'assigned_by' => $fixture['admin']->id, 'status' => 'assigned', 'assigned_at' => now()]);
    } elseif (in_array($scenario, ['completed exact', 'completed fresh', 'multiple completed'], true)) {
        completedCourseAssignment($fixture, $course);
        if ($scenario === 'multiple completed') {
            completedCourseAssignment($fixture, $course);
        }
    } elseif ($scenario === 'cancelled only') {
        CourseAssignment::forceCreate(['tenant_id' => $fixture['tenant']->id, 'learner_id' => $fixture['learner']->id, 'course_id' => $course->id, 'course_version_id' => $course->current_published_version_id, 'assigned_by' => $fixture['admin']->id, 'status' => 'cancelled', 'assigned_at' => now()->subDay(), 'cancelled_at' => now(), 'cancelled_by' => $fixture['admin']->id, 'cancellation_reason' => 'Diganti.']);
    } elseif ($scenario === 'completed older') {
        completedCourseAssignment($fixture, $course);
        $next = CourseVersion::forceCreate(['course_id' => $course->id, 'version_number' => 2, 'state' => 'published', 'title' => 'Current Exact Version', 'learning_objectives' => [], 'created_by' => $fixture['platform']->id, 'published_by' => $fixture['platform']->id, 'published_at' => now()]);
        $course->forceFill(['current_published_version_id' => $next->id])->save();
    }
    $before = CourseAssignment::count();
    $assignment = app(LearningPathAssignmentService::class)->assign($fixture['admin'], $fixture['learner']->id, $fixture['catalogue']->id, $policy);
    $linked = $assignment->courseSnapshots->first()->courseAssignment;
    expect(CourseAssignment::count() - $before)->toBe($expected === 'created' ? 1 : 0)
        ->and($linked->course_version_id)->toBe($course->current_published_version_id);
})->with([
    'no assignment' => ['none', AwarenessProgramCompletionPolicy::AcceptExistingCompletion, 'created'],
    'open exact' => ['open exact', AwarenessProgramCompletionPolicy::AcceptExistingCompletion, 'reused'],
    'completed exact accept' => ['completed exact', AwarenessProgramCompletionPolicy::AcceptExistingCompletion, 'reused'],
    'completed exact fresh' => ['completed fresh', AwarenessProgramCompletionPolicy::RequireFreshCompletion, 'created'],
    'multiple completed exact' => ['multiple completed', AwarenessProgramCompletionPolicy::AcceptExistingCompletion, 'reused'],
    'completed older version' => ['completed older', AwarenessProgramCompletionPolicy::AcceptExistingCompletion, 'created'],
    'cancelled-only history' => ['cancelled only', AwarenessProgramCompletionPolicy::AcceptExistingCompletion, 'created'],
]);

test('open different version blocks and rolls back every Path row and newly created CourseAssignment', function () {
    $fixture = pathAssignmentFixture(1);
    $course = $fixture['courses'][0];
    $old = CourseVersion::forceCreate(['course_id' => $course->id, 'version_number' => 2, 'state' => 'published', 'title' => 'Different', 'learning_objectives' => [], 'created_by' => $fixture['platform']->id, 'published_by' => $fixture['platform']->id, 'published_at' => now()]);
    CourseAssignment::forceCreate(['tenant_id' => $fixture['tenant']->id, 'learner_id' => $fixture['learner']->id, 'course_id' => $course->id, 'course_version_id' => $old->id, 'assigned_by' => $fixture['admin']->id, 'status' => 'assigned', 'assigned_at' => now()]);
    expect(fn () => app(LearningPathAssignmentService::class)->assign($fixture['admin'], $fixture['learner']->id, $fixture['catalogue']->id, AwarenessProgramCompletionPolicy::AcceptExistingCompletion))->toThrow(ValidationException::class)
        ->and(LearningPathAssignment::count())->toBe(0)
        ->and(CourseAssignment::count())->toBe(1);
});

test('one active Path assignment is enforced while completed and cancelled history may coexist', function () {
    $fixture = pathAssignmentFixture(1);
    $service = app(LearningPathAssignmentService::class);
    $first = $service->assign($fixture['admin'], $fixture['learner']->id, $fixture['catalogue']->id, AwarenessProgramCompletionPolicy::RequireFreshCompletion);
    expect(fn () => $service->assign($fixture['admin'], $fixture['learner']->id, $fixture['catalogue']->id, AwarenessProgramCompletionPolicy::RequireFreshCompletion))->toThrow(ValidationException::class);
    $service->cancel($fixture['admin'], $first, 'Siklus pertama ditutup.');
    $second = $service->assign($fixture['admin'], $fixture['learner']->id, $fixture['catalogue']->id, AwarenessProgramCompletionPolicy::RequireFreshCompletion);
    $service->cancel($fixture['admin'], $second, 'Siklus kedua ditutup.');
    $third = $service->assign($fixture['admin'], $fixture['learner']->id, $fixture['catalogue']->id, AwarenessProgramCompletionPolicy::RequireFreshCompletion);
    expect(LearningPathAssignment::where('status', 'active')->count())->toBe(1)
        ->and(LearningPathAssignment::where('status', 'cancelled')->count())->toBe(2)
        ->and($third->id)->not->toBe($first->id);
});

test('existing exact completion can complete immediately while optional incomplete never blocks', function () {
    $fixture = pathAssignmentFixture();
    completedCourseAssignment($fixture, $fixture['courses'][0]);
    $assignment = app(LearningPathAssignmentService::class)->assign($fixture['admin'], $fixture['learner']->id, $fixture['catalogue']->id, AwarenessProgramCompletionPolicy::AcceptExistingCompletion);
    expect($assignment->status)->toBe(LearningPathAssignmentStatus::Completed)
        ->and($assignment->completed_at)->not->toBeNull()
        ->and($assignment->courseSnapshots->last()->courseAssignment->status)->toBe(CourseAssignmentStatus::Assigned)
        ->and(AuditLog::where('action', 'learning_path_assignment.completed')->count())->toBe(1);
});

test('required progress stays partial until every required Course completes and terminal reconciliation is idempotent', function () {
    $fixture = pathAssignmentFixture(3);
    app(LearningPathService::class)->syncCourses($fixture['platform'], $fixture['catalogue'], [
        ['course_id' => $fixture['courses'][0]->id, 'is_required' => true],
        ['course_id' => $fixture['courses'][1]->id, 'is_required' => true],
        ['course_id' => $fixture['courses'][2]->id, 'is_required' => false],
    ]);
    $service = app(LearningPathAssignmentService::class);
    $assignment = $service->assign($fixture['admin'], $fixture['learner']->id, $fixture['catalogue']->id, AwarenessProgramCompletionPolicy::RequireFreshCompletion);
    $snapshots = $assignment->courseSnapshots()->orderBy('position')->get();

    foreach ([$snapshots[0], $snapshots[2]] as $snapshot) {
        $child = $snapshot->courseAssignment;
        $child->forceFill(['status' => CourseAssignmentStatus::InProgress, 'started_at' => now()])->save();
        $child->forceFill(['status' => CourseAssignmentStatus::Completed, 'completed_at' => now()])->save();
    }
    expect($service->reconcile($assignment)->status)->toBe(LearningPathAssignmentStatus::Active);

    $lastRequired = $snapshots[1]->courseAssignment;
    $lastRequired->forceFill(['status' => CourseAssignmentStatus::InProgress, 'started_at' => now()])->save();
    $lastRequired->forceFill(['status' => CourseAssignmentStatus::Completed, 'completed_at' => now()])->save();
    $completed = $service->reconcile($assignment);
    $completedAt = $completed->completed_at;
    $reconciledAgain = $service->reconcile($completed);

    expect($reconciledAgain->status)->toBe(LearningPathAssignmentStatus::Completed)
        ->and($reconciledAgain->completed_at?->equalTo($completedAt))->toBeTrue()
        ->and(AuditLog::where('action', 'learning_path_assignment.completed')->where('subject_id', (string) $assignment->id)->count())->toBe(1)
        ->and(fn () => DB::transaction(fn () => $reconciledAgain->newQuery()->whereKey($reconciledAgain->id)->update(['status' => 'active', 'completed_at' => null])))->toThrow(QueryException::class);
});

test('Tenant Admin cancellation preserves immutable snapshot and child assignments', function () {
    $fixture = pathAssignmentFixture();
    $assignment = app(LearningPathAssignmentService::class)->assign($fixture['admin'], $fixture['learner']->id, $fixture['catalogue']->id, AwarenessProgramCompletionPolicy::AcceptExistingCompletion);
    $childIds = $assignment->courseSnapshots->pluck('course_assignment_id')->all();
    $cancelled = app(LearningPathAssignmentService::class)->cancel($fixture['admin'], $assignment, 'Penugasan organisasi berubah.');
    expect($cancelled->status)->toBe(LearningPathAssignmentStatus::Cancelled)
        ->and($cancelled->courseSnapshots()->count())->toBe(2)
        ->and(CourseAssignment::whereIn('id', $childIds)->where('status', CourseAssignmentStatus::Assigned)->count())->toBe(2)
        ->and(AuditLog::where('action', 'learning_path_assignment.cancelled')->count())->toBe(1)
        ->and(fn () => app(LearningPathAssignmentService::class)->cancel($fixture['admin'], $cancelled, 'Ulangi.'))->toThrow(ValidationException::class);
});

test('database constraints reject snapshot mutation deletion and mismatched CourseAssignment provenance', function () {
    $fixture = pathAssignmentFixture();
    $assignment = app(LearningPathAssignmentService::class)->assign($fixture['admin'], $fixture['learner']->id, $fixture['catalogue']->id, AwarenessProgramCompletionPolicy::AcceptExistingCompletion);
    $snapshot = $assignment->courseSnapshots->first();
    $otherSnapshot = $assignment->courseSnapshots->last();

    expect(fn () => DB::transaction(fn () => $snapshot->newQuery()->whereKey($snapshot->id)->update(['position' => 99])))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => $snapshot->newQuery()->whereKey($snapshot->id)->delete()))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => $snapshot->newQuery()->forceCreate([
            'learning_path_assignment_id' => $assignment->id,
            'tenant_id' => $assignment->tenant_id,
            'learner_id' => $assignment->learner_id,
            'course_id' => $snapshot->course_id,
            'course_version_id' => $snapshot->course_version_id,
            'position' => 3,
            'is_required' => true,
            'course_assignment_id' => $otherSnapshot->course_assignment_id,
        ])))->toThrow(QueryException::class);
});

test('database lifecycle prevents premature completion and every mutation after a terminal state', function () {
    $fixture = pathAssignmentFixture(1);
    $service = app(LearningPathAssignmentService::class);
    $assignment = $service->assign($fixture['admin'], $fixture['learner']->id, $fixture['catalogue']->id, AwarenessProgramCompletionPolicy::RequireFreshCompletion);

    expect(fn () => DB::transaction(fn () => $assignment->newQuery()->whereKey($assignment->id)->update(['status' => 'completed', 'completed_at' => now()])))->toThrow(QueryException::class);

    $cancelled = $service->cancel($fixture['admin'], $assignment->fresh(), 'Siklus ditutup secara final.');
    expect(fn () => DB::transaction(fn () => $cancelled->newQuery()->whereKey($cancelled->id)->update(['status' => 'active', 'cancelled_at' => null, 'cancelled_by' => null, 'cancellation_reason' => null])))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => $cancelled->newQuery()->whereKey($cancelled->id)->update(['cancellation_reason' => 'Diubah.'])))->toThrow(QueryException::class);
});
