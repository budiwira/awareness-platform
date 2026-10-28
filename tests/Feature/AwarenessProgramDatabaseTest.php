<?php

use App\Enums\AwarenessProgramCompletionPolicy;
use App\Enums\AwarenessProgramStatus;
use App\Models\AwarenessProgramCourse;
use App\Services\AwarenessProgramService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function awarenessProgramDatabaseRejects(Closure $operation): void
{
    expect(fn () => DB::transaction($operation))->toThrow(QueryException::class);
}

test('database enforces Course uniqueness positive ordering tenant ancestry and Draft null pins', function () {
    $fixture = awarenessProgramFixture();
    $program = createAwarenessProgram($fixture);
    $item = $program->programCourses()->firstOrFail();

    awarenessProgramDatabaseRejects(fn () => AwarenessProgramCourse::forceCreate([
        'tenant_id' => $program->tenant_id, 'awareness_program_id' => $program->id,
        'course_id' => $fixture['course']->id, 'course_version_id' => null, 'position' => 2,
    ]));
    awarenessProgramDatabaseRejects(fn () => $item->forceFill(['position' => 0])->save());
    awarenessProgramDatabaseRejects(fn () => $item->forceFill(['course_version_id' => $fixture['version']->id])->save());

    $foreign = awarenessProgramFixture();
    awarenessProgramDatabaseRejects(fn () => AwarenessProgramCourse::forceCreate([
        'tenant_id' => $foreign['tenant']->id, 'awareness_program_id' => $program->id,
        'course_id' => $foreign['course']->id, 'course_version_id' => null, 'position' => 2,
    ]));
});

test('database rejects pinned Course ancestry changes scheduled mutation and terminal transitions', function () {
    $fixture = awarenessProgramFixture();
    $service = app(AwarenessProgramService::class);
    $program = $service->schedule($fixture['admin'], createAwarenessProgram($fixture));
    $item = $program->programCourses()->firstOrFail();

    awarenessProgramDatabaseRejects(fn () => $item->forceFill(['position' => 2])->save());
    awarenessProgramDatabaseRejects(fn () => $item->forceFill(['course_version_id' => $fixture['version']->id + 999])->save());
    $cancelled = $service->cancel($fixture['admin'], $program, 'Dibatalkan dengan bukti tetap tersimpan.');
    awarenessProgramDatabaseRejects(fn () => $cancelled->forceFill(['status' => AwarenessProgramStatus::Active, 'cancelled_at' => null, 'cancelled_by' => null, 'cancellation_reason' => null])->save());
});

test('server-time reconciliation activates a Scheduled Program but due date alone never completes it', function () {
    $fixture = awarenessProgramFixture();
    $service = app(AwarenessProgramService::class);
    $program = createAwarenessProgram($fixture);
    $serverNow = CarbonImmutable::parse(DB::scalar('SELECT CURRENT_TIMESTAMP'));
    $program->forceFill(['start_at' => $serverNow->addSeconds(2), 'due_at' => $serverNow->addSeconds(3)])->save();
    $scheduled = $service->schedule($fixture['admin'], $program);
    usleep(3_100_000);
    $active = $service->reconcile($fixture['admin'], $scheduled->refresh());

    expect($active->status)->toBe(AwarenessProgramStatus::Active)
        ->and($active->completed_at)->toBeNull();
});

test('completion policy defaults compatibly validates allowed values and becomes immutable after Draft', function () {
    $fixture = awarenessProgramFixture();
    $service = app(AwarenessProgramService::class);
    $program = createAwarenessProgram($fixture);

    expect($program->completion_policy)->toBe(AwarenessProgramCompletionPolicy::AcceptExistingCompletion);

    $updated = $service->updateDraft($fixture['admin'], $program, [
        'name' => $program->name,
        'description' => $program->description,
        'target_type' => $program->target_type->value,
        'completion_policy' => AwarenessProgramCompletionPolicy::RequireFreshCompletion->value,
        'start_at' => $program->start_at,
        'due_at' => $program->due_at,
    ], [$fixture['course']->id]);
    expect($updated->completion_policy)->toBe(AwarenessProgramCompletionPolicy::RequireFreshCompletion);

    awarenessProgramDatabaseRejects(fn () => DB::table('awareness_programs')->where('id', $program->id)->update(['completion_policy' => 'unsupported']));
    $scheduled = $service->schedule($fixture['admin'], $updated);
    awarenessProgramDatabaseRejects(fn () => DB::table('awareness_programs')->where('id', $scheduled->id)->update([
        'completion_policy' => AwarenessProgramCompletionPolicy::AcceptExistingCompletion->value,
    ]));
});
