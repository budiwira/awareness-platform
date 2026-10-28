<?php

use App\Models\AwarenessTopic;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseVersion;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CourseAssignmentService;
use App\Services\Reporting\Course\CourseReportRange;
use App\Services\Reporting\Course\OrganizationalUnitReportReadModel;
use App\Services\Reporting\Course\ProgramPerformanceReadModel;
use App\Services\Reporting\Course\TopicPerformanceReadModel;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

beforeEach(function () {
    DB::statement("SELECT set_config('app.role', 'super_admin', false)");
});

function courseProgramReportFixture(): array
{
    $tenant = Tenant::factory()->create();
    $platform = User::factory()->superAdmin()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learners = collect([
        ['name' => 'Ayu Lengkap', 'email' => 'ayu-program@example.test'],
        ['name' => 'Bima Parsial', 'email' => 'bima-program@example.test'],
        ['name' => 'Citra Terblokir', 'email' => 'citra-program@example.test'],
    ])->map(fn (array $attributes) => User::factory()->create([
        ...$attributes,
        'tenant_id' => $tenant->id,
    ]));
    $package = Package::create([
        'name' => 'Program Reporting', 'slug' => 'program-reporting-'.uniqid(),
        'price_monthly' => 100, 'max_users' => 100, 'features' => ['training'],
        'includes_all_modules' => false, 'is_active' => true, 'is_free' => false,
    ]);
    Subscription::create([
        'tenant_id' => $tenant->id, 'package_id' => $package->id, 'kind' => 'standard',
        'status' => 'active', 'started_at' => now()->subDay(), 'ends_at' => now()->addMonth(),
    ]);

    $topics = collect([
        ['code' => 'security-basics', 'name' => 'Security Basics'],
        ['code' => 'phishing', 'name' => 'Phishing'],
        ['code' => 'data-handling', 'name' => 'Data Handling'],
    ])->map(fn (array $attributes) => AwarenessTopic::create([...$attributes, 'is_active' => true]));

    $courses = collect(['Dasar Keamanan', 'Phishing Praktis'])->map(function (string $title, int $index) use ($platform, $package, $topics): array {
        $course = Course::forceCreate(['code' => 'report-program-'.uniqid(), 'created_by' => $platform->id]);
        $version = CourseVersion::forceCreate([
            'course_id' => $course->id, 'version_number' => $index + 1, 'state' => 'draft',
            'title' => $title, 'learning_objectives' => [], 'created_by' => $platform->id,
        ]);
        $version->awarenessTopics()->attach(
            $index === 0 ? [$topics[0]->id, $topics[1]->id] : [$topics[2]->id],
        );
        $version->forceFill([
            'state' => 'published', 'published_by' => $platform->id, 'published_at' => now()->subDay(),
        ])->save();
        $course->forceFill(['current_published_version_id' => $version->id])->save();
        $package->courses()->attach($course->id, ['created_by' => $platform->id, 'created_at' => now()]);

        return compact('course', 'version');
    });

    DB::statement("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'tenant_admin', false)", [$tenant->id, $admin->id]);
    $owner = DB::connection();
    $serverNow = CarbonImmutable::parse($owner->scalar('SELECT CURRENT_TIMESTAMP'));
    $financeId = $owner->table('organizational_units')->insertGetId([
        'tenant_id' => $tenant->id, 'code' => 'fin', 'name' => 'Finance', 'is_active' => true,
        'created_at' => $serverNow, 'updated_at' => $serverNow,
    ]);
    $operationsId = $owner->table('organizational_units')->insertGetId([
        'tenant_id' => $tenant->id, 'code' => 'ops', 'name' => 'Operations', 'is_active' => true,
        'created_at' => $serverNow, 'updated_at' => $serverNow,
    ]);
    foreach ($learners as $learner) {
        $owner->table('organizational_unit_memberships')->insert([
            'tenant_id' => $tenant->id, 'organizational_unit_id' => $financeId, 'user_id' => $learner->id,
            'created_at' => $serverNow, 'updated_at' => $serverNow,
        ]);
    }
    $programId = $owner->table('awareness_programs')->insertGetId([
        'tenant_id' => $tenant->id, 'name' => 'Program Ketahanan Q4', 'description' => 'Golden Program F2',
        'status' => 'draft', 'target_type' => 'organizational_units', 'completion_policy' => 'accept_existing_completion',
        'start_at' => $serverNow->addHour(), 'due_at' => $serverNow->addDay(), 'created_by' => $admin->id,
        'created_at' => $serverNow, 'updated_at' => $serverNow,
    ]);
    $owner->table('awareness_program_organizational_units')->insert([
        'tenant_id' => $tenant->id, 'awareness_program_id' => $programId, 'organizational_unit_id' => $financeId,
        'created_at' => $serverNow, 'updated_at' => $serverNow,
    ]);
    foreach ($courses as $position => $item) {
        $owner->table('awareness_program_courses')->insert([
            'tenant_id' => $tenant->id, 'awareness_program_id' => $programId,
            'course_id' => $item['course']->id, 'course_version_id' => null, 'position' => $position + 1,
            'created_at' => $serverNow, 'updated_at' => $serverNow,
        ]);
    }
    $participantIds = [];
    foreach ($learners as $learner) {
        $participantIds[$learner->id] = $owner->table('awareness_program_participants')->insertGetId([
            'tenant_id' => $tenant->id, 'awareness_program_id' => $programId, 'learner_id' => $learner->id,
            'organizational_unit_id' => $financeId, 'organizational_unit_code_snapshot' => 'fin',
            'organizational_unit_name_snapshot' => 'Finance',
            'created_at' => $serverNow, 'updated_at' => $serverNow,
        ]);
    }
    $owner->table('awareness_programs')->where('id', $programId)->update([
        'status' => 'scheduled', 'scheduled_at' => $serverNow, 'scheduled_by' => $admin->id,
        'updated_at' => $serverNow,
    ]);
    $owner->table('awareness_programs')->where('id', $programId)->update([
        'status' => 'active', 'activated_at' => $serverNow, 'updated_at' => $serverNow,
    ]);

    $programCourses = $owner->table('awareness_program_courses')->where('awareness_program_id', $programId)->orderBy('position')->get();
    foreach ($learners as $learnerIndex => $learner) {
        foreach ($programCourses as $courseIndex => $programCourse) {
            $blocked = $learnerIndex === 2 && $courseIndex === 1;
            $completed = $learnerIndex === 0 || ($learnerIndex === 1 && $courseIndex === 0);
            $assignmentId = null;
            if (! $blocked) {
                $assignmentId = $owner->table('course_assignments')->insertGetId([
                    'tenant_id' => $tenant->id, 'learner_id' => $learner->id,
                    'course_id' => $programCourse->course_id, 'course_version_id' => $programCourse->course_version_id,
                    'assigned_by' => $admin->id, 'status' => $completed ? 'completed' : 'in_progress',
                    'assigned_at' => $serverNow, 'started_at' => $serverNow,
                    'completed_at' => $completed ? $serverNow->addMinute() : null,
                    'created_at' => $serverNow, 'updated_at' => $serverNow,
                ]);
            }
            $owner->table('awareness_program_assignment_resolutions')->insert([
                'tenant_id' => $tenant->id, 'awareness_program_id' => $programId,
                'awareness_program_participant_id' => $participantIds[$learner->id],
                'awareness_program_course_id' => $programCourse->id, 'learner_id' => $learner->id,
                'course_id' => $programCourse->course_id, 'course_version_id' => $programCourse->course_version_id,
                'course_assignment_id' => $assignmentId,
                'outcome' => $blocked ? 'blocked' : ($learnerIndex === 1 && $courseIndex === 0 ? 'reused' : 'created'),
                'blocked_reason' => $blocked ? 'version_conflict' : null,
                'resolved_at' => $serverNow, 'created_at' => $serverNow, 'updated_at' => $serverNow,
            ]);
        }
    }

    $cancelledId = $owner->table('awareness_programs')->insertGetId([
        'tenant_id' => $tenant->id, 'name' => 'Program Dibatalkan', 'status' => 'draft',
        'target_type' => 'all_learners', 'completion_policy' => 'accept_existing_completion',
        'start_at' => $serverNow->addDay(), 'due_at' => $serverNow->addDays(2), 'created_by' => $admin->id,
        'created_at' => $serverNow, 'updated_at' => $serverNow,
    ]);
    $owner->table('awareness_programs')->where('id', $cancelledId)->update([
        'status' => 'cancelled', 'scheduled_at' => $serverNow, 'scheduled_by' => $admin->id,
        'cancelled_at' => $serverNow, 'cancelled_by' => $admin->id,
        'cancellation_reason' => 'Prioritas berubah.', 'updated_at' => $serverNow,
    ]);

    $owner->table('organizational_units')->where('id', $financeId)->update([
        'name' => 'Keuangan Saat Ini', 'updated_at' => $serverNow->addMinute(),
    ]);
    $owner->table('organizational_unit_memberships')->where('tenant_id', $tenant->id)->update([
        'organizational_unit_id' => $operationsId, 'updated_at' => $serverNow->addMinute(),
    ]);

    return compact('tenant', 'platform', 'admin', 'learners', 'courses', 'programId', 'cancelledId', 'serverNow', 'financeId', 'operationsId', 'topics');
}

test('Program performance keeps participant and cell denominators distinct', function () {
    $fixture = courseProgramReportFixture();
    $range = new CourseReportRange(
        $fixture['serverNow']->subDay(),
        $fixture['serverNow']->addDay(),
        $fixture['serverNow']->addDays(2),
        $fixture['serverNow']->addDays(2),
    );

    $report = app(ProgramPerformanceReadModel::class)->forTenant(
        $fixture['tenant']->id,
        $range,
        $fixture['programId'],
    );
    $row = $report['programs']['data'][0];

    expect($row['targeted_learners'])->toBe(3)
        ->and($row['course_count'])->toBe(2)
        ->and($row['expected_cells'])->toBe(6)
        ->and($row['resolved_cells'])->toBe(6)
        ->and($row['successful_cells'])->toBe(5)
        ->and($row['blocked_resolutions'])->toBe(1)
        ->and($row['blocked_participants'])->toBe(1)
        ->and($row['participant_completion'])->toBe(['numerator' => 1, 'denominator' => 3, 'percentage' => 33.3])
        ->and($row['cell_completion'])->toBe(['numerator' => 3, 'denominator' => 6, 'percentage' => 50.0])
        ->and($row['overdue_participants'])->toBe(2)
        ->and($row['status'])->toBe('active')
        ->and($row['completion_policy'])->toBe('accept_existing_completion');

    expect($report['detail']['participants']['data'])->toHaveCount(3)
        ->and($report['detail']['participants']['data'][0]['fully_completed'])->toBeTrue()
        ->and(collect($report['detail']['participants']['data'])->firstWhere('learner', 'Citra Terblokir')['state'])->toBe('blocked')
        ->and($report['detail']['pinned_courses'])->toHaveCount(2)
        ->and($report['detail']['pinned_courses'][0])->toHaveKeys(['course_version_id', 'title', 'version_number']);
});

test('Program reporting excludes cancelled history by default and supports explicit status view', function () {
    $fixture = courseProgramReportFixture();
    $range = CourseReportRange::make(
        $fixture['serverNow']->subDay()->toDateString(),
        $fixture['serverNow']->addDay()->toDateString(),
    );
    $service = app(ProgramPerformanceReadModel::class);

    $active = $service->forTenant($fixture['tenant']->id, $range);
    $cancelled = $service->forTenant($fixture['tenant']->id, $range, $fixture['cancelledId'], 'cancelled');

    expect(collect($active['programs']['data'])->pluck('id')->all())->toBe([$fixture['programId']])
        ->and($cancelled['programs']['data'])->toHaveCount(1)
        ->and($cancelled['programs']['data'][0]['status'])->toBe('cancelled')
        ->and($active['definitions']['range_basis'])->toBe('scheduled_at');
});

test('Program reporting returns not found for a foreign tenant Program', function () {
    $fixture = courseProgramReportFixture();
    $foreignTenant = Tenant::factory()->create();

    expect(fn () => app(ProgramPerformanceReadModel::class)->forTenant(
        $foreignTenant->id,
        CourseReportRange::make(),
        $fixture['programId'],
    ))->toThrow(NotFoundHttpException::class);
});

test('administrative Program completion does not manufacture learner completion', function () {
    $fixture = courseProgramReportFixture();
    DB::table('awareness_programs')->where('id', $fixture['programId'])->update([
        'status' => 'completed', 'completed_at' => now(), 'completed_by' => $fixture['admin']->id,
        'updated_at' => now(),
    ]);
    $range = CourseReportRange::make(
        $fixture['serverNow']->subDay()->toDateString(),
        $fixture['serverNow']->addDay()->toDateString(),
    );

    $row = app(ProgramPerformanceReadModel::class)
        ->forTenant($fixture['tenant']->id, $range, $fixture['programId'])['programs']['data'][0];

    expect($row['status'])->toBe('completed')
        ->and($row['participant_completion'])->toBe(['numerator' => 1, 'denominator' => 3, 'percentage' => 33.3])
        ->and($row['cell_completion'])->toBe(['numerator' => 3, 'denominator' => 6, 'percentage' => 50.0]);
});

test('historical unit reporting remains anchored to immutable Program snapshots', function () {
    $fixture = courseProgramReportFixture();
    $report = app(OrganizationalUnitReportReadModel::class)->forTenant(
        $fixture['tenant']->id,
        CourseReportRange::make(
            $fixture['serverNow']->subDay()->toDateString(),
            $fixture['serverNow']->addDay()->toDateString(),
        ),
        'historical',
        $fixture['programId'],
        $fixture['financeId'],
    );

    expect($report['available'])->toBeTrue()
        ->and($report['program']['id'])->toBe($fixture['programId'])
        ->and($report['units']['data'])->toHaveCount(1)
        ->and($report['units']['data'][0]['unit_code_snapshot'])->toBe('fin')
        ->and($report['units']['data'][0]['unit_name_snapshot'])->toBe('Finance')
        ->and($report['units']['data'][0]['targeted_learners'])->toBe(3)
        ->and($report['units']['data'][0]['fully_completed'])->toBe(1)
        ->and($report['units']['data'][0]['blocked_participants'])->toBe(1)
        ->and($report['units']['data'][0]['completion'])->toBe(['numerator' => 1, 'denominator' => 3, 'percentage' => 33.3])
        ->and($report['learners']['data'])->toHaveCount(3);
});

test('current unit reporting follows current membership without rewriting history', function () {
    $fixture = courseProgramReportFixture();
    $range = CourseReportRange::make(
        $fixture['serverNow']->subDay()->toDateString(),
        $fixture['serverNow']->addDay()->toDateString(),
    );
    $service = app(OrganizationalUnitReportReadModel::class);

    $current = $service->forTenant($fixture['tenant']->id, $range, 'current', null, $fixture['operationsId']);
    $historical = $service->forTenant($fixture['tenant']->id, $range, 'historical', $fixture['programId']);
    $row = $current['units']['data'][0];

    expect($row['unit_code'])->toBe('ops')
        ->and($row['unit_name'])->toBe('Operations')
        ->and($row['active_learners'])->toBe(3)
        ->and($row['assignment_cycles'])->toBe(5)
        ->and($row['completed'])->toBe(3)
        ->and($row['denominator'])->toBe(5)
        ->and($row['completion_rate'])->toBe(60.0)
        ->and($current['learners']['data'])->toHaveCount(3)
        ->and($historical['units']['data'][0]['unit_name_snapshot'])->toBe('Finance');
});

test('historical unit survives deactivation while current empty unit keeps a null rate', function () {
    $fixture = courseProgramReportFixture();
    DB::table('organizational_units')->where('id', $fixture['financeId'])->update([
        'is_active' => false, 'updated_at' => now(),
    ]);
    $emptyUnitId = DB::table('organizational_units')->insertGetId([
        'tenant_id' => $fixture['tenant']->id, 'code' => 'empty-f2', 'name' => 'Tanpa Anggota F2',
        'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $range = CourseReportRange::make();
    $service = app(OrganizationalUnitReportReadModel::class);
    $historical = $service->forTenant(
        $fixture['tenant']->id, $range, 'historical', $fixture['programId'], $fixture['financeId'],
    );
    $currentEmpty = $service->forTenant($fixture['tenant']->id, $range, 'current', null, $emptyUnitId);

    expect($historical['units']['data'][0]['unit_name_snapshot'])->toBe('Finance')
        ->and($historical['units']['data'][0]['targeted_learners'])->toBe(3)
        ->and($currentEmpty['units']['data'][0]['active_learners'])->toBe(0)
        ->and($currentEmpty['units']['data'][0]['denominator'])->toBe(0)
        ->and($currentEmpty['units']['data'][0]['completion_rate'])->toBeNull();
});

test('unit reporting rejects foreign or mismatched filters and explains missing snapshots', function () {
    $foreignTenant = Tenant::factory()->create();
    $foreignUnitId = DB::table('organizational_units')->insertGetId([
        'tenant_id' => $foreignTenant->id, 'code' => 'foreign-f2', 'name' => 'Foreign F2',
        'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $fixture = courseProgramReportFixture();
    $range = CourseReportRange::make();
    $service = app(OrganizationalUnitReportReadModel::class);

    expect($service->forTenant($fixture['tenant']->id, $range, 'historical')['available'])->toBeFalse()
        ->and(fn () => $service->forTenant($fixture['tenant']->id, $range, 'current', null, 999999))->toThrow(NotFoundHttpException::class)
        ->and(fn () => $service->forTenant($fixture['tenant']->id, $range, 'current', null, $foreignUnitId))->toThrow(NotFoundHttpException::class)
        ->and(fn () => $service->forTenant($foreignTenant->id, $range, 'historical', $fixture['programId']))->toThrow(NotFoundHttpException::class);
});

test('topic reporting follows pinned CourseVersion taxonomy and preserves multi-label semantics', function () {
    $fixture = courseProgramReportFixture();
    $range = CourseReportRange::make(
        $fixture['serverNow']->subDay()->toDateString(),
        $fixture['serverNow']->addDay()->toDateString(),
    );
    $report = app(TopicPerformanceReadModel::class)->forTenant($fixture['tenant']->id, $range);
    $rows = collect($report['topics']['data'])->keyBy('code');

    expect($rows)->toHaveCount(3)
        ->and($rows['security-basics']['assignment_cycles'])->toBe(3)
        ->and($rows['security-basics']['completed'])->toBe(2)
        ->and($rows['security-basics']['denominator'])->toBe(3)
        ->and($rows['security-basics']['completion_rate'])->toBe(66.7)
        ->and($rows['phishing']['assignment_cycles'])->toBe(3)
        ->and($rows['data-handling']['assignment_cycles'])->toBe(2)
        ->and($rows['data-handling']['completed'])->toBe(1)
        ->and($rows['data-handling']['denominator'])->toBe(2)
        ->and($report['definitions']['multi_label'])->toBeTrue()
        ->and($report['definitions']['taxonomy_source'])->toBe('course_assignment_pinned_course_version');
});

test('topic filter uses stable code with paginated pinned assignment drilldown', function () {
    $fixture = courseProgramReportFixture();
    $range = CourseReportRange::make(
        $fixture['serverNow']->subDay()->toDateString(),
        $fixture['serverNow']->addDay()->toDateString(),
    );
    $service = app(TopicPerformanceReadModel::class);
    $report = $service->forTenant($fixture['tenant']->id, $range, 'security-basics');

    expect($report['topics']['data'])->toHaveCount(1)
        ->and($report['topics']['data'][0]['code'])->toBe('security-basics')
        ->and($report['detail']['code'])->toBe('security-basics')
        ->and($report['detail']['assignments']['data'])->toHaveCount(3)
        ->and($report['detail']['assignments']['data'][0])->toHaveKeys(['learner', 'version', 'status']);

    expect(fn () => $service->forTenant($fixture['tenant']->id, $range, 'foreign-topic'))
        ->toThrow(NotFoundHttpException::class);
});

test('topic reporting keeps recurring pinned and retired cycles while excluding cancellation from denominator', function () {
    $fixture = courseProgramReportFixture();
    $course = $fixture['courses'][0]['course'];
    $version = $fixture['courses'][0]['version'];
    $assignments = app(CourseAssignmentService::class);
    $recurring = $assignments->create($fixture['admin'], $fixture['learners'][0]->id, $course->id);
    DB::statement("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'user', false)", [$fixture['tenant']->id, $fixture['learners'][0]->id]);
    $recurring->forceFill(['status' => 'in_progress', 'started_at' => now()])->save();
    $recurring->forceFill(['status' => 'completed', 'completed_at' => now()])->save();
    DB::statement("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'tenant_admin', false)", [$fixture['tenant']->id, $fixture['admin']->id]);

    $cancelled = CourseAssignment::query()
        ->where('tenant_id', $fixture['tenant']->id)
        ->where('learner_id', $fixture['learners'][2]->id)
        ->where('course_id', $course->id)
        ->where('status', 'in_progress')
        ->sole();
    $assignments->cancel($fixture['admin'], $cancelled, 'Dibatalkan untuk kontrak denominator F2.');

    DB::statement("SELECT set_config('app.tenant_id', '', false), set_config('app.user_id', ?, false), set_config('app.role', 'super_admin', false)", [$fixture['platform']->id]);
    $replacementTopic = AwarenessTopic::create([
        'code' => 'replacement-f2', 'name' => 'Replacement F2', 'is_active' => true,
    ]);
    $replacement = CourseVersion::forceCreate([
        'course_id' => $course->id, 'version_number' => 99, 'state' => 'draft',
        'title' => 'Fondasi Keamanan Pengganti', 'learning_objectives' => [],
        'created_by' => $fixture['platform']->id,
    ]);
    $replacement->awarenessTopics()->attach([$replacementTopic->id]);
    $replacement->forceFill([
        'state' => 'published', 'published_by' => $fixture['platform']->id, 'published_at' => now(),
    ])->save();
    $course->forceFill([
        'current_published_version_id' => $replacement->id,
        'retired_at' => now(), 'retired_by' => $fixture['platform']->id, 'retirement_reason' => 'Diganti setelah assignment historis.',
    ])->save();
    $fixture['topics'][0]->update(['name' => 'Security Fundamentals F2']);
    DB::statement("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'tenant_admin', false)", [$fixture['tenant']->id, $fixture['admin']->id]);

    $range = CourseReportRange::make(
        $fixture['serverNow']->subDay()->toDateString(),
        $fixture['serverNow']->addDay()->toDateString(),
    );
    $report = app(TopicPerformanceReadModel::class)->forTenant($fixture['tenant']->id, $range);
    $security = collect($report['topics']['data'])->firstWhere('code', 'security-basics');
    $phishing = collect($report['topics']['data'])->firstWhere('code', 'phishing');

    expect($security['name'])->toBe('Security Fundamentals F2')
        ->and($security['assignment_cycles'])->toBe(4)
        ->and($security['completed'])->toBe(3)
        ->and($security['denominator'])->toBe(3)
        ->and($security['completion_rate'])->toBe(100.0)
        ->and($phishing['assignment_cycles'])->toBe(4)
        ->and($version->id)->not->toBe($course->fresh()->current_published_version_id);
});

test('Tenant Admin receives the integrated F2 report payload through the runtime route', function () {
    $fixture = courseProgramReportFixture();
    $response = $this->actingAs($fixture['admin'])->get(route('tenant.reports', [
        'from' => $fixture['serverNow']->subDay()->toDateString(),
        'to' => $fixture['serverNow']->addDay()->toDateString(),
        'view' => 'organization',
        'program' => $fixture['programId'],
        'organization_mode' => 'historical',
        'unit' => $fixture['financeId'],
        'topic' => 'security-basics',
    ]));

    $response->assertOk()->assertInertia(fn ($page) => $page
        ->component('Tenant/Reports/Index')
        ->where('report.filters.view', 'organization')
        ->where('report.program_performance.programs.data.0.expected_cells', 6)
        ->where('report.organizational_units.units.data.0.unit_name_snapshot', 'Finance')
        ->where('report.topic_performance.topics.data.0.code', 'security-basics')
        ->has('report.topic_performance.detail.assignments.data', 3)
    );
});

test('F2 report route rejects wrong role invalid filters and foreign identifiers', function () {
    $fixture = courseProgramReportFixture();
    $learner = $fixture['learners'][0];

    $this->actingAs($learner)->get(route('tenant.reports'))->assertForbidden();
    $this->actingAs($fixture['admin'])->get(route('tenant.reports', ['organization_mode' => 'blended']))
        ->assertSessionHasErrors('organization_mode');
    $this->actingAs($fixture['admin'])->get(route('tenant.reports', ['program' => 999999]))
        ->assertNotFound();
    $this->actingAs($fixture['admin'])->get(route('tenant.reports', ['topic' => 'FOREIGN']))
        ->assertSessionHasErrors('topic');
});
