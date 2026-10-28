<?php

use App\Enums\CourseAssignmentStatus;
use App\Enums\UserRole;
use App\Models\ArticleContent;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseItemCompletion;
use App\Models\CourseModule;
use App\Models\CourseVersion;
use App\Models\LearningItem;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function assignmentDatabaseFixture(): array
{
    $platform = User::factory()->superAdmin()->create();
    $tenant = Tenant::factory()->create();
    $admin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::TenantAdmin]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::User]);
    $course = Course::forceCreate(['code' => 'assignment-'.uniqid(), 'created_by' => $platform->id]);
    $version = CourseVersion::forceCreate([
        'course_id' => $course->id,
        'version_number' => 1,
        'state' => 'draft',
        'title' => 'Course Assignment',
        'learning_objectives' => [],
        'created_by' => $platform->id,
    ]);
    $module = CourseModule::forceCreate(['course_version_id' => $version->id, 'title' => 'Dasar', 'position' => 1]);
    $item = LearningItem::forceCreate([
        'course_module_id' => $module->id,
        'type' => 'article',
        'title' => 'Artikel',
        'position' => 1,
        'is_required' => true,
    ]);
    ArticleContent::forceCreate(['learning_item_id' => $item->id, 'content_html' => '<p>Aman</p>']);
    $version->forceFill(['state' => 'published', 'published_by' => $platform->id, 'published_at' => now()])->save();
    $course->forceFill(['current_published_version_id' => $version->id])->save();
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');

    return compact('tenant', 'admin', 'learner', 'course', 'version', 'item');
}

function databaseAssignment(array $fixture, array $overrides = []): CourseAssignment
{
    return CourseAssignment::forceCreate([...[
        'tenant_id' => $fixture['tenant']->id,
        'learner_id' => $fixture['learner']->id,
        'course_id' => $fixture['course']->id,
        'course_version_id' => $fixture['version']->id,
        'assigned_by' => $fixture['admin']->id,
        'status' => CourseAssignmentStatus::Assigned,
        'assigned_at' => now(),
    ], ...$overrides]);
}

function assignmentDatabaseRejects(Closure $operation): void
{
    expect(fn () => DB::transaction($operation))->toThrow(QueryException::class);
}

test('course assignment database invariants pin identity and allow only legal lifecycle evidence', function () {
    $fixture = assignmentDatabaseFixture();
    $assignment = databaseAssignment($fixture);

    expect($assignment->status)->toBe(CourseAssignmentStatus::Assigned);
    assignmentDatabaseRejects(fn () => $assignment->forceFill(['course_version_id' => $fixture['version']->id + 999])->save());

    $assignment->refresh()->forceFill(['status' => 'in_progress', 'started_at' => now()])->save();
    $assignment->refresh()->forceFill(['status' => 'completed', 'completed_at' => now()])->save();
    expect($assignment->refresh()->status)->toBe(CourseAssignmentStatus::Completed);
    assignmentDatabaseRejects(fn () => $assignment->forceFill(['status' => 'cancelled', 'completed_at' => null, 'cancelled_at' => now(), 'cancelled_by' => $fixture['admin']->id, 'cancellation_reason' => 'Tidak sah'])->save());
});

test('one open assignment is enforced while completed and cancelled history permit a fresh pin', function () {
    $fixture = assignmentDatabaseFixture();
    $first = databaseAssignment($fixture);

    assignmentDatabaseRejects(fn () => databaseAssignment($fixture));

    $first->forceFill(['status' => 'in_progress', 'started_at' => now()])->save();
    $first->forceFill(['status' => 'completed', 'completed_at' => now()])->save();
    $second = databaseAssignment($fixture);
    expect($second->id)->not->toBe($first->id);
    assignmentDatabaseRejects(fn () => databaseAssignment($fixture));

    $second->forceFill([
        'status' => 'cancelled',
        'cancelled_at' => now(),
        'cancelled_by' => $fixture['admin']->id,
        'cancellation_reason' => 'Dialihkan ke program lain.',
    ])->save();

    expect(databaseAssignment($fixture)->id)->not->toBe($second->id);
});

test('course item completion belongs to the pinned version and remains unique and immutable', function () {
    $fixture = assignmentDatabaseFixture();
    $assignment = databaseAssignment($fixture);
    $completion = CourseItemCompletion::forceCreate([
        'course_assignment_id' => $assignment->id,
        'tenant_id' => $fixture['tenant']->id,
        'learning_item_id' => $fixture['item']->id,
        'completion_method' => 'article',
        'completed_at' => now(),
    ]);

    expect($completion->assignment->is($assignment))->toBeTrue();
    assignmentDatabaseRejects(fn () => CourseItemCompletion::forceCreate([
        'course_assignment_id' => $assignment->id,
        'tenant_id' => $fixture['tenant']->id,
        'learning_item_id' => $fixture['item']->id,
        'completion_method' => 'article',
        'completed_at' => now(),
    ]));
    assignmentDatabaseRejects(fn () => $completion->forceFill(['completion_method' => 'video'])->save());

    $other = assignmentDatabaseFixture();
    assignmentDatabaseRejects(fn () => CourseItemCompletion::forceCreate([
        'course_assignment_id' => $assignment->id,
        'tenant_id' => $fixture['tenant']->id,
        'learning_item_id' => $other['item']->id,
        'completion_method' => 'article',
        'completed_at' => now(),
    ]));
});

test('assignment actors must belong to the assignment tenant', function () {
    $fixture = assignmentDatabaseFixture();
    $foreignTenant = Tenant::factory()->create();
    $foreignAdmin = User::factory()->create(['tenant_id' => $foreignTenant->id, 'role' => UserRole::TenantAdmin]);

    assignmentDatabaseRejects(fn () => databaseAssignment($fixture, ['assigned_by' => $foreignAdmin->id]));
});
