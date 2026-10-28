<?php

use App\Enums\UserRole;
use App\Models\AwarenessProgramOrganizationalUnit;
use App\Models\AwarenessProgramParticipant;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\OrganizationalUnit;
use App\Models\OrganizationalUnitMembership;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AwarenessProgramService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

function programTargetFixture(): array
{
    $tenant = Tenant::factory()->create();
    $platform = User::factory()->superAdmin()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $finance = OrganizationalUnit::create(['tenant_id' => $tenant->id, 'code' => 'finance', 'name' => 'Finance', 'is_active' => true]);
    $hr = OrganizationalUnit::create(['tenant_id' => $tenant->id, 'code' => 'hr', 'name' => 'HR', 'is_active' => true]);
    $financeLearner = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::User]);
    $unassignedLearner = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::User]);
    OrganizationalUnitMembership::create(['tenant_id' => $tenant->id, 'organizational_unit_id' => $finance->id, 'user_id' => $financeLearner->id]);
    $package = Package::create(['name' => 'Target Package', 'slug' => 'target-'.uniqid(), 'price_monthly' => 100, 'max_users' => 100, 'features' => ['training'], 'includes_all_modules' => false, 'is_active' => true, 'is_free' => false]);
    Subscription::create(['tenant_id' => $tenant->id, 'package_id' => $package->id, 'kind' => 'standard', 'status' => 'active', 'started_at' => now()->subMinute(), 'ends_at' => now()->addDay()]);
    $course = Course::forceCreate(['code' => 'target-'.uniqid(), 'created_by' => $platform->id]);
    $version = CourseVersion::forceCreate(['course_id' => $course->id, 'version_number' => 1, 'state' => 'published', 'title' => 'Target Course', 'learning_objectives' => [], 'created_by' => $platform->id, 'published_by' => $platform->id, 'published_at' => now()]);
    $course->forceFill(['current_published_version_id' => $version->id])->save();
    $package->courses()->attach($course->id, ['created_by' => $platform->id, 'created_at' => now()]);

    return compact('tenant', 'platform', 'admin', 'finance', 'hr', 'financeLearner', 'unassignedLearner', 'course', 'version');
}

function targetProgram(array $fixture, string $targetType, array $unitIds = [])
{
    $serverNow = CarbonImmutable::parse(DB::scalar('SELECT CURRENT_TIMESTAMP'));

    return app(AwarenessProgramService::class)->create($fixture['admin'], [
        'name' => 'Program Target', 'target_type' => $targetType, 'organizational_unit_ids' => $unitIds,
        'start_at' => $serverNow->addHour(), 'due_at' => $serverNow->addWeek(),
    ], [$fixture['course']->id]);
}

test('all learners scheduling freezes deterministic participants and historical Unit metadata', function () {
    $fixture = programTargetFixture();
    $program = targetProgram($fixture, 'all_learners');
    app(AwarenessProgramService::class)->schedule($fixture['admin'], $program);

    $participants = AwarenessProgramParticipant::where('awareness_program_id', $program->id)->orderBy('learner_id')->get();
    expect($participants->pluck('learner_id')->all())->toBe(collect([$fixture['financeLearner']->id, $fixture['unassignedLearner']->id])->sort()->values()->all())
        ->and($participants->firstWhere('learner_id', $fixture['financeLearner']->id)->organizational_unit_name_snapshot)->toBe('Finance')
        ->and($participants->firstWhere('learner_id', $fixture['unassignedLearner']->id)->organizational_unit_id)->toBeNull();

    $fixture['finance']->update(['name' => 'Finance & Accounting']);
    expect($participants->firstWhere('learner_id', $fixture['financeLearner']->id)->fresh()->organizational_unit_name_snapshot)->toBe('Finance');
    expect(fn () => DB::table('awareness_program_participants')->where('id', $participants->first()->id)->update(['organizational_unit_name_snapshot' => 'Drift']))->toThrow(QueryException::class);
});

test('Unit targeting snapshots only eligible selected members and becomes immutable', function () {
    $fixture = programTargetFixture();
    $program = targetProgram($fixture, 'organizational_units', [$fixture['finance']->id]);
    app(AwarenessProgramService::class)->schedule($fixture['admin'], $program);

    expect($program->participants()->pluck('learner_id')->all())->toBe([$fixture['financeLearner']->id])
        ->and($program->targetUnits()->count())->toBe(1);
    expect(fn () => AwarenessProgramOrganizationalUnit::where('awareness_program_id', $program->id)->delete())->toThrow(QueryException::class);
});

test('foreign inactive duplicate and empty Unit targets are rejected without partial snapshots', function () {
    $fixture = programTargetFixture();
    $foreign = programTargetFixture();
    expect(fn () => targetProgram($fixture, 'organizational_units', [$foreign['finance']->id]))->toThrow(ValidationException::class);
    $fixture['finance']->update(['is_active' => false]);
    expect(fn () => targetProgram($fixture, 'organizational_units', [$fixture['finance']->id]))->toThrow(ValidationException::class);

    $empty = targetProgram($fixture, 'organizational_units', [$fixture['hr']->id]);
    expect(fn () => app(AwarenessProgramService::class)->schedule($fixture['admin'], $empty))->toThrow(ValidationException::class);
    expect($empty->fresh()->status->value)->toBe('draft')->and($empty->participants()->count())->toBe(0);
});

test('participant ancestry rejects foreign learner and forged tenant', function () {
    $fixture = programTargetFixture();
    $foreign = programTargetFixture();
    $program = targetProgram($fixture, 'all_learners');
    expect(fn () => AwarenessProgramParticipant::forceCreate([
        'tenant_id' => $fixture['tenant']->id, 'awareness_program_id' => $program->id, 'learner_id' => $foreign['financeLearner']->id,
    ]))->toThrow(QueryException::class);
    expect(fn () => AwarenessProgramParticipant::forceCreate([
        'tenant_id' => $foreign['tenant']->id, 'awareness_program_id' => $program->id, 'learner_id' => $fixture['financeLearner']->id,
    ]))->toThrow(QueryException::class);
});

test('target ancestry rejects a foreign Organizational Unit at the database boundary', function () {
    $fixture = programTargetFixture();
    $foreign = programTargetFixture();
    $program = targetProgram($fixture, 'organizational_units', [$fixture['finance']->id]);

    expect(fn () => AwarenessProgramOrganizationalUnit::forceCreate([
        'tenant_id' => $fixture['tenant']->id,
        'awareness_program_id' => $program->id,
        'organizational_unit_id' => $foreign['finance']->id,
    ]))->toThrow(QueryException::class);
});
