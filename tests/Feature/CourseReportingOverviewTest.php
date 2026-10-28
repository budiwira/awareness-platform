<?php

use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseVersion;
use App\Models\Package;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Reporting\Course\CoursePerformanceReadModel;
use App\Services\Reporting\Course\CourseReportRange;
use App\Services\Reporting\Course\OrganizationOverviewReadModel;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** @return array{tenant: Tenant, foreignTenant: Tenant, platform: User, admin: User, learners: list<User>, course: Course, version: CourseVersion} */
function courseReportingOverviewFixture(): array
{
    $tenant = Tenant::factory()->create();
    $foreignTenant = Tenant::factory()->create();
    $platform = User::factory()->superAdmin()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learners = collect(range(1, 5))->map(fn (int $index): User => User::factory()->create([
        'tenant_id' => $tenant->id,
        'name' => "Learner {$index}",
    ]))->all();
    User::factory()->create(['tenant_id' => $tenant->id, 'is_active' => false]);
    User::factory()->create(['tenant_id' => $foreignTenant->id]);

    $course = Course::forceCreate([
        'code' => 'reporting-overview-'.uniqid(),
        'created_by' => $platform->id,
    ]);
    $version = CourseVersion::forceCreate([
        'course_id' => $course->id,
        'version_number' => 1,
        'state' => 'published',
        'title' => 'Kesadaran Phishing',
        'learning_objectives' => [],
        'created_by' => $platform->id,
        'published_by' => $platform->id,
        'published_at' => CarbonImmutable::parse('2025-12-01 00:00:00 UTC'),
    ]);
    $course->forceFill(['current_published_version_id' => $version->id])->save();

    return compact('tenant', 'foreignTenant', 'platform', 'admin', 'learners', 'course', 'version');
}

/** @param array{tenant: Tenant, admin: User, learners: list<User>, course: Course, version: CourseVersion} $fixture */
function createReportingAssignment(array $fixture, int $learnerIndex, string $status, string $assignedAt, ?string $completedAt = null, ?string $cancelledAt = null): CourseAssignment
{
    $startedAt = $status === 'assigned' ? null : CarbonImmutable::parse($assignedAt)->addHour();

    return CourseAssignment::forceCreate([
        'tenant_id' => $fixture['tenant']->id,
        'learner_id' => $fixture['learners'][$learnerIndex]->id,
        'course_id' => $fixture['course']->id,
        'course_version_id' => $fixture['version']->id,
        'assigned_by' => $fixture['admin']->id,
        'status' => $status,
        'assigned_at' => CarbonImmutable::parse($assignedAt),
        'started_at' => $startedAt,
        'completed_at' => $completedAt === null ? null : CarbonImmutable::parse($completedAt),
        'cancelled_at' => $cancelledAt === null ? null : CarbonImmutable::parse($cancelledAt),
        'cancelled_by' => $cancelledAt === null ? null : $fixture['admin']->id,
        'cancellation_reason' => $cancelledAt === null ? null : 'Siklus dibatalkan.',
    ]);
}

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-02-15 12:34:56 UTC');
    DB::statement("SELECT set_config('app.role', 'super_admin', false)");
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

test('organization overview locks cohort completion cancellation and event-volume contracts', function () {
    $fixture = courseReportingOverviewFixture();
    createReportingAssignment($fixture, 0, 'completed', '2026-01-01 00:00:00 UTC', '2026-01-05 10:00:00 UTC');
    createReportingAssignment($fixture, 0, 'completed', '2026-01-20 09:00:00 UTC', '2026-01-25 10:00:00 UTC');
    createReportingAssignment($fixture, 1, 'in_progress', '2026-01-10 09:00:00 UTC');
    createReportingAssignment($fixture, 2, 'needs_attention', '2026-01-12 09:00:00 UTC');
    createReportingAssignment($fixture, 3, 'cancelled', '2026-01-15 09:00:00 UTC', cancelledAt: '2026-01-16 09:00:00 UTC');
    createReportingAssignment($fixture, 4, 'completed', '2026-01-10 09:00:00 UTC', '2026-02-05 09:00:00 UTC');

    $range = CourseReportRange::make('2026-01-01', '2026-01-31');
    $overview = app(OrganizationOverviewReadModel::class)->forTenant($fixture['tenant']->id, $range);

    expect($overview)->toMatchArray([
        'active_learners' => 5,
        'assignment_cycles' => 6,
        'unique_learners' => 5,
        'cohort_completion' => [
            'numerator' => 2,
            'denominator' => 5,
            'percentage' => 40.0,
        ],
        'completions' => 2,
        'needs_attention' => 1,
        'cancelled' => 1,
    ]);
});

test('organization overview uses half-open UTC boundaries and null for an empty denominator', function () {
    $fixture = courseReportingOverviewFixture();
    createReportingAssignment($fixture, 0, 'completed', '2025-12-31 23:59:59 UTC', '2026-01-01 00:00:00 UTC');
    createReportingAssignment($fixture, 1, 'completed', '2026-02-01 00:00:00 UTC', '2026-02-01 00:00:00 UTC');

    $readModel = app(OrganizationOverviewReadModel::class);
    $january = $readModel->forTenant($fixture['tenant']->id, CourseReportRange::make('2026-01-01', '2026-01-31'));
    $empty = $readModel->forTenant($fixture['tenant']->id, CourseReportRange::make('2026-03-01', '2026-03-31'));

    expect($january['assignment_cycles'])->toBe(0)
        ->and($january['completions'])->toBe(1)
        ->and($january['cohort_completion'])->toBe([
            'numerator' => 0,
            'denominator' => 0,
            'percentage' => null,
        ])
        ->and($empty['cohort_completion']['percentage'])->toBeNull();
});

test('organization overview keeps recurring cycles distinct and tenant scoped', function () {
    $fixture = courseReportingOverviewFixture();
    createReportingAssignment($fixture, 0, 'completed', '2026-01-02 09:00:00 UTC', '2026-01-03 09:00:00 UTC');
    createReportingAssignment($fixture, 0, 'completed', '2026-01-20 09:00:00 UTC', '2026-01-21 09:00:00 UTC');

    $foreignAdmin = User::factory()->tenantAdmin()->create(['tenant_id' => $fixture['foreignTenant']->id]);
    $foreignLearner = User::factory()->create(['tenant_id' => $fixture['foreignTenant']->id]);
    CourseAssignment::forceCreate([
        'tenant_id' => $fixture['foreignTenant']->id,
        'learner_id' => $foreignLearner->id,
        'course_id' => $fixture['course']->id,
        'course_version_id' => $fixture['version']->id,
        'assigned_by' => $foreignAdmin->id,
        'status' => 'completed',
        'assigned_at' => CarbonImmutable::parse('2026-01-05 09:00:00 UTC'),
        'started_at' => CarbonImmutable::parse('2026-01-05 10:00:00 UTC'),
        'completed_at' => CarbonImmutable::parse('2026-01-06 09:00:00 UTC'),
    ]);

    $range = CourseReportRange::make('2026-01-01', '2026-01-31');
    $overview = app(OrganizationOverviewReadModel::class)->forTenant($fixture['tenant']->id, $range);
    $trend = app(OrganizationOverviewReadModel::class)->activityTrend($fixture['tenant']->id, $range);

    expect($overview['assignment_cycles'])->toBe(2)
        ->and($overview['unique_learners'])->toBe(1)
        ->and($overview['completions'])->toBe(2)
        ->and($trend)->toBe([
            ['month' => '2026-01', 'assignments' => 2, 'completions' => 2],
        ]);
});

test('course performance preserves recurring pinned and retired historical evidence', function () {
    $fixture = courseReportingOverviewFixture();
    $package = Package::create([
        'name' => 'Reporting History',
        'slug' => 'reporting-history-'.uniqid(),
        'price_monthly' => 0,
        'max_users' => 10,
        'features' => ['training'],
        'includes_all_modules' => false,
        'is_active' => true,
        'is_free' => false,
    ]);
    $package->courses()->attach($fixture['course']->id, [
        'created_by' => $fixture['platform']->id,
        'created_at' => now(),
    ]);
    createReportingAssignment($fixture, 0, 'completed', '2026-01-02 09:00:00 UTC', '2026-01-03 09:00:00 UTC');
    createReportingAssignment($fixture, 0, 'completed', '2026-01-20 09:00:00 UTC', '2026-01-21 09:00:00 UTC');
    createReportingAssignment($fixture, 1, 'in_progress', '2026-01-10 09:00:00 UTC');
    createReportingAssignment($fixture, 2, 'cancelled', '2026-01-15 09:00:00 UTC', cancelledAt: '2026-01-16 09:00:00 UTC');
    $fixture['course']->forceFill([
        'retired_at' => CarbonImmutable::parse('2026-02-10 09:00:00 UTC'),
        'retired_by' => $fixture['platform']->id,
        'retirement_reason' => 'Diganti materi baru.',
    ])->save();
    $package->courses()->detach($fixture['course']->id);

    $range = CourseReportRange::make('2026-01-01', '2026-01-31');
    $readModel = app(CoursePerformanceReadModel::class);
    $performance = $readModel->courses($fixture['tenant']->id, $range);
    $drilldown = $readModel->drilldown($fixture['tenant']->id, $range, $fixture['course']->id, 'completed');

    expect($performance['data'])->toHaveCount(1)
        ->and($performance['data'][0])->toMatchArray([
            'course_id' => $fixture['course']->id,
            'course_title' => 'Kesadaran Phishing',
            'pinned_versions' => 1,
            'assignment_cycles' => 4,
            'unique_learners' => 3,
            'completed' => 2,
            'denominator' => 3,
            'completion_rate' => 66.7,
            'needs_attention' => 0,
            'cancelled' => 1,
        ])
        ->and($drilldown['course'])->toBe(['id' => $fixture['course']->id, 'title' => 'Kesadaran Phishing'])
        ->and($drilldown['assignments']['total'])->toBe(2)
        ->and($drilldown['assignments']['data'][0]['version'])->toBe('Kesadaran Phishing · v1');
});

test('Course drilldown keeps operational rows paginated', function () {
    $fixture = courseReportingOverviewFixture();
    foreach (range(1, 16) as $cycle) {
        createReportingAssignment(
            $fixture,
            0,
            'completed',
            sprintf('2026-01-%02d 09:00:00 UTC', $cycle),
            sprintf('2026-01-%02d 10:00:00 UTC', $cycle),
        );
    }

    $drilldown = app(CoursePerformanceReadModel::class)->drilldown(
        $fixture['tenant']->id,
        CourseReportRange::make('2026-01-01', '2026-01-31'),
        $fixture['course']->id,
        null,
    );

    expect($drilldown['assignments']['total'])->toBe(16)
        ->and($drilldown['assignments']['per_page'])->toBe(15)
        ->and($drilldown['assignments']['last_page'])->toBe(2)
        ->and($drilldown['assignments']['data'])->toHaveCount(15);
});

test('Course report endpoint validates range and denies learner and platform roles', function () {
    $fixture = courseReportingOverviewFixture();

    $this->actingAs($fixture['admin'])
        ->get(route('tenant.reports', ['from' => '2026-02-01', 'to' => '2026-01-01']))
        ->assertSessionHasErrors('from');

    $this->actingAs($fixture['admin'])
        ->get(route('tenant.reports', ['from' => '2024-01-01', 'to' => '2026-01-01']))
        ->assertSessionHasErrors('to');

    $this->actingAs($fixture['learners'][0])->get(route('tenant.reports'))->assertForbidden();
    $this->actingAs($fixture['platform'])->get(route('tenant.reports'))->assertForbidden();
});

test('Course report rejects a foreign tenant Course filter without leaking data', function () {
    $fixture = courseReportingOverviewFixture();
    $foreignAdmin = User::factory()->tenantAdmin()->create(['tenant_id' => $fixture['foreignTenant']->id]);
    $foreignLearner = User::factory()->create(['tenant_id' => $fixture['foreignTenant']->id]);
    $foreignCourse = Course::forceCreate(['code' => 'foreign-report-'.uniqid(), 'created_by' => $fixture['platform']->id]);
    $foreignVersion = CourseVersion::forceCreate([
        'course_id' => $foreignCourse->id,
        'version_number' => 1,
        'state' => 'published',
        'title' => 'Foreign Course',
        'learning_objectives' => [],
        'created_by' => $fixture['platform']->id,
        'published_by' => $fixture['platform']->id,
        'published_at' => now(),
    ]);
    $foreignCourse->forceFill(['current_published_version_id' => $foreignVersion->id])->save();
    CourseAssignment::forceCreate([
        'tenant_id' => $fixture['foreignTenant']->id,
        'learner_id' => $foreignLearner->id,
        'course_id' => $foreignCourse->id,
        'course_version_id' => $foreignVersion->id,
        'assigned_by' => $foreignAdmin->id,
        'status' => 'assigned',
        'assigned_at' => now(),
    ]);

    $this->actingAs($fixture['admin'])
        ->get(route('tenant.reports', ['course' => $foreignCourse->id]))
        ->assertNotFound();
});
