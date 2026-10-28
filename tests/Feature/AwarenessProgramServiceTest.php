<?php

use App\Enums\AwarenessProgramStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\AwarenessProgram;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AwarenessProgramService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

function awarenessProgramFixture(bool $entitled = true, bool $published = true): array
{
    $tenant = Tenant::factory()->create();
    $platform = User::factory()->superAdmin()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::User]);
    $package = Package::create([
        'name' => 'Program Package', 'slug' => 'program-package-'.uniqid(), 'price_monthly' => 100,
        'max_users' => 100, 'features' => ['training'], 'includes_all_modules' => false,
        'is_active' => true, 'is_free' => false,
    ]);
    Subscription::create([
        'tenant_id' => $tenant->id, 'package_id' => $package->id, 'kind' => 'standard',
        'status' => 'active', 'started_at' => now()->subMinute(), 'ends_at' => now()->addDay(),
    ]);
    $course = Course::forceCreate(['code' => 'program-'.uniqid(), 'created_by' => $platform->id]);
    $version = CourseVersion::forceCreate([
        'course_id' => $course->id, 'version_number' => 1, 'state' => $published ? 'published' : 'draft',
        'title' => 'Kesadaran Phishing', 'learning_objectives' => [], 'created_by' => $platform->id,
        'published_by' => $published ? $platform->id : null, 'published_at' => $published ? now() : null,
    ]);
    if ($published) {
        $course->forceFill(['current_published_version_id' => $version->id])->save();
    }
    if ($entitled) {
        $package->courses()->attach($course->id, ['created_by' => $platform->id, 'created_at' => now()]);
    }

    return compact('tenant', 'platform', 'admin', 'learner', 'package', 'course', 'version');
}

function createAwarenessProgram(array $fixture, array $courseIds = []): AwarenessProgram
{
    $serverNow = CarbonImmutable::parse(DB::scalar('SELECT CURRENT_TIMESTAMP'));

    return app(AwarenessProgramService::class)->create($fixture['admin'], [
        'name' => 'Program Aman Q4',
        'description' => 'Program inti untuk seluruh staf.',
        'start_at' => $serverNow->addHour(),
        'due_at' => $serverNow->addWeek(),
    ], $courseIds ?: [$fixture['course']->id]);
}

test('tenant admin creates and updates a draft with ordered stable Course identities', function () {
    $fixture = awarenessProgramFixture();
    $second = Course::forceCreate(['code' => 'program-second-'.uniqid(), 'created_by' => $fixture['platform']->id]);
    $program = createAwarenessProgram($fixture);

    $updated = app(AwarenessProgramService::class)->updateDraft($fixture['admin'], $program, [
        'name' => 'Program Aman Prioritas', 'description' => null,
        'start_at' => CarbonImmutable::parse(DB::scalar('SELECT CURRENT_TIMESTAMP'))->addHours(2),
        'due_at' => CarbonImmutable::parse(DB::scalar('SELECT CURRENT_TIMESTAMP'))->addWeeks(2),
    ], [$second->id, $fixture['course']->id]);

    expect($updated->tenant_id)->toBe($fixture['tenant']->id)
        ->and($updated->status)->toBe(AwarenessProgramStatus::Draft)
        ->and($updated->programCourses->pluck('course_id')->all())->toBe([$second->id, $fixture['course']->id])
        ->and($updated->programCourses->pluck('course_version_id')->all())->toBe([null, null])
        ->and(AuditLog::whereIn('action', ['awareness_program.created', 'awareness_program.updated'])->count())->toBe(2);
});

test('scheduling pins the exact eligible published version and later publication does not drift it', function () {
    $fixture = awarenessProgramFixture();
    $program = createAwarenessProgram($fixture);
    $scheduled = app(AwarenessProgramService::class)->schedule($fixture['admin'], $program);

    $next = CourseVersion::forceCreate([
        'course_id' => $fixture['course']->id, 'version_number' => 2, 'state' => 'published',
        'title' => 'Kesadaran Phishing V2', 'learning_objectives' => [], 'created_by' => $fixture['platform']->id,
        'published_by' => $fixture['platform']->id, 'published_at' => now(),
    ]);
    $fixture['course']->forceFill(['current_published_version_id' => $next->id])->save();

    expect($scheduled->status)->toBe(AwarenessProgramStatus::Scheduled)
        ->and($scheduled->programCourses->first()->course_version_id)->toBe($fixture['version']->id)
        ->and($scheduled->refresh()->programCourses()->first()->course_version_id)->toBe($fixture['version']->id)
        ->and(AuditLog::where('action', 'awareness_program.scheduled')->where('subject_id', (string) $program->id)->count())->toBe(1);
});

test('scheduling rejects missing Courses invalid dates entitlement unpublished and retired Courses', function (string $scenario) {
    $fixture = awarenessProgramFixture(entitled: $scenario !== 'entitlement', published: $scenario !== 'published');
    if ($scenario === 'retired') {
        $fixture['course']->forceFill(['retired_at' => now(), 'retired_by' => $fixture['platform']->id, 'retirement_reason' => 'Diganti.'])->save();
    }
    $program = app(AwarenessProgramService::class)->create($fixture['admin'], [
        'name' => 'Program Validasi',
        'start_at' => $scenario === 'date'
            ? CarbonImmutable::parse(DB::scalar('SELECT CURRENT_TIMESTAMP'))->subMinute()
            : CarbonImmutable::parse(DB::scalar('SELECT CURRENT_TIMESTAMP'))->addHour(),
        'due_at' => CarbonImmutable::parse(DB::scalar('SELECT CURRENT_TIMESTAMP'))->addDay(),
    ], $scenario === 'empty' ? [] : [$fixture['course']->id]);

    expect(fn () => app(AwarenessProgramService::class)->schedule($fixture['admin'], $program))
        ->toThrow(ValidationException::class);
})->with(['empty', 'date', 'entitlement', 'published', 'retired']);

test('scheduled configuration is immutable and cancellation is terminal while preserving Courses', function () {
    $fixture = awarenessProgramFixture();
    $service = app(AwarenessProgramService::class);
    $program = $service->schedule($fixture['admin'], createAwarenessProgram($fixture));

    expect(fn () => $service->updateDraft($fixture['admin'], $program, [
        'name' => 'Tidak boleh berubah', 'start_at' => now()->addDay(), 'due_at' => now()->addDays(2),
    ], []))->toThrow(ValidationException::class);
    expect(fn () => $service->cancel($fixture['admin'], $program, '  '))->toThrow(ValidationException::class);

    $cancelled = $service->cancel($fixture['admin'], $program, 'Prioritas organisasi berubah.');
    expect($cancelled->status)->toBe(AwarenessProgramStatus::Cancelled)
        ->and($cancelled->programCourses()->count())->toBe(1)
        ->and($cancelled->cancellation_reason)->toBe('Prioritas organisasi berubah.');
    expect(fn () => $service->cancel($fixture['admin'], $cancelled, 'Lagi'))->toThrow(ValidationException::class);
});

test('wrong role inactive actor and foreign tenant admin are denied', function () {
    $fixture = awarenessProgramFixture();
    $program = createAwarenessProgram($fixture);
    $learner = User::factory()->create(['tenant_id' => $fixture['tenant']->id, 'role' => UserRole::User]);
    $inactive = User::factory()->tenantAdmin()->create(['tenant_id' => $fixture['tenant']->id, 'is_active' => false]);
    $foreign = User::factory()->tenantAdmin()->create();

    expect(fn () => app(AwarenessProgramService::class)->create($learner, ['name' => 'No'], []))->toThrow(HttpException::class)
        ->and(fn () => app(AwarenessProgramService::class)->create($inactive, ['name' => 'No'], []))->toThrow(HttpException::class)
        ->and(fn () => app(AwarenessProgramService::class)->updateDraft($foreign, $program, ['name' => 'No'], []))->toThrow(HttpException::class);
});

test('Tenant Admin explicitly completes an Active Program without changing assignment evidence', function () {
    $fixture = awarenessProgramFixture();
    $service = app(AwarenessProgramService::class);
    $program = createAwarenessProgram($fixture);
    $program->forceFill([
        'start_at' => CarbonImmutable::parse(DB::scalar('SELECT CURRENT_TIMESTAMP'))->addSeconds(3),
        'due_at' => CarbonImmutable::parse(DB::scalar('SELECT CURRENT_TIMESTAMP'))->addDay(),
    ])->save();
    $scheduled = $service->schedule($fixture['admin'], $program);
    usleep(3_100_000);
    $active = $service->reconcile($fixture['admin'], $scheduled->refresh());
    $assignment = $active->assignmentResolutions()->sole()->assignment;

    $summary = $service->completionSummary($active);
    $completed = $service->complete($fixture['admin'], $active);

    expect($summary)->toBe([
        'participant_count' => 1,
        'fully_completed' => 0,
        'incomplete' => 1,
        'needs_attention' => 0,
    ])->and($completed->status)->toBe(AwarenessProgramStatus::Completed)
        ->and($completed->completed_by)->toBe($fixture['admin']->id)
        ->and($completed->completed_at)->not->toBeNull()
        ->and($assignment->fresh()->status->value)->toBe('assigned')
        ->and($completed->participants()->count())->toBe(1)
        ->and($completed->assignmentResolutions()->count())->toBe(1)
        ->and(AuditLog::where('action', 'awareness_program.completed')->where('subject_id', (string) $completed->id)->exists())->toBeTrue();

    $learner = $fixture['learner'];
    $foreign = User::factory()->tenantAdmin()->create();
    expect(fn () => $service->complete($learner, $completed))->toThrow(HttpException::class)
        ->and(fn () => $service->complete($foreign, $completed))->toThrow(HttpException::class)
        ->and(fn () => $service->complete($fixture['admin'], $completed))->toThrow(ValidationException::class);
});
