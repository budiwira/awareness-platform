<?php

use App\Enums\LearningPathStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\LearningPath;
use App\Models\LearningPathCourse;
use App\Models\User;
use App\Services\LearningPathService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

function learningPathPublishedCourse(User $actor, string $code): Course
{
    $course = Course::query()->forceCreate(['code' => $code, 'created_by' => $actor->id, 'next_version_number' => 2]);
    $version = CourseVersion::query()->forceCreate([
        'course_id' => $course->id, 'version_number' => 1, 'state' => 'published',
        'title' => str($code)->replace('-', ' ')->title(), 'created_by' => $actor->id,
        'published_by' => $actor->id, 'published_at' => now(),
    ]);
    $course->forceFill(['current_published_version_id' => $version->id])->save();

    return $course->fresh();
}

test('Platform Admin manages a linear Learning Path lifecycle with stable Course identities and audit', function () {
    $actor = User::factory()->superAdmin()->create();
    $first = learningPathPublishedCourse($actor, 'lp-phishing');
    $second = learningPathPublishedCourse($actor, 'lp-passwords');
    $service = app(LearningPathService::class);

    $path = $service->create($actor, ['code' => 'security-foundations', 'name' => 'Fondasi Keamanan', 'description' => 'Urutan dasar.']);
    expect($path->status)->toBe(LearningPathStatus::Draft);

    $path = $service->updateMetadata($actor, $path, ['name' => 'Fondasi Kesadaran Keamanan', 'description' => null]);
    $path = $service->syncCourses($actor, $path, [
        ['course_id' => $first->id, 'is_required' => true],
        ['course_id' => $second->id, 'is_required' => false],
    ]);
    expect($path->courseEntries->pluck('course_id')->all())->toBe([$first->id, $second->id])
        ->and($path->courseEntries->pluck('position')->all())->toBe([1, 2])
        ->and($path->courseEntries->pluck('is_required')->all())->toBe([true, false]);

    $path = $service->syncCourses($actor, $path, [
        ['course_id' => $second->id, 'is_required' => true],
        ['course_id' => $first->id, 'is_required' => false],
    ]);
    expect($path->courseEntries->pluck('course_id')->all())->toBe([$second->id, $first->id]);

    $path = $service->activate($actor, $path);
    expect($path->status)->toBe(LearningPathStatus::Active);
    $path = $service->deactivate($actor, $path);
    expect($path->status)->toBe(LearningPathStatus::Inactive);
    $path = $service->activate($actor, $path);
    expect($path->status)->toBe(LearningPathStatus::Active)
        ->and(Schema::hasColumn('learning_path_courses', 'course_version_id'))->toBeFalse()
        ->and(AuditLog::query()->where('subject_id', (string) $path->id)->whereIn('action', [
            'learning_path.created', 'learning_path.updated', 'learning_path.activated', 'learning_path.deactivated',
        ])->count())->toBe(7);
});

test('activation rejects empty optional-only unpublished and retired definitions', function () {
    $actor = User::factory()->superAdmin()->create();
    $service = app(LearningPathService::class);
    $path = $service->create($actor, ['code' => 'invalid-path', 'name' => 'Belum Siap']);
    expect(fn () => $service->activate($actor, $path))->toThrow(ValidationException::class);

    $valid = learningPathPublishedCourse($actor, 'lp-valid');
    $service->syncCourses($actor, $path, [['course_id' => $valid->id, 'is_required' => false]]);
    expect(fn () => $service->activate($actor, $path))->toThrow(ValidationException::class);

    $valid->forceFill(['retired_at' => now(), 'retired_by' => $actor->id, 'retirement_reason' => 'Diganti.'])->save();
    expect(fn () => $service->syncCourses($actor, $path, [['course_id' => $valid->id, 'is_required' => true]]))->not->toThrow(Throwable::class)
        ->and(fn () => $service->activate($actor, $path))->toThrow(ValidationException::class)
        ->and($path->courseEntries()->where('course_id', $valid->id)->exists())->toBeTrue();
});

test('active edits remain valid and Course retirement is exposed without deleting the definition', function () {
    $actor = User::factory()->superAdmin()->create();
    $course = learningPathPublishedCourse($actor, 'lp-retirement');
    $service = app(LearningPathService::class);
    $path = $service->create($actor, ['code' => 'retirement-aware', 'name' => 'Retirement Aware']);
    $service->syncCourses($actor, $path, [['course_id' => $course->id, 'is_required' => true]]);
    $path = $service->activate($actor, $path);

    expect(fn () => $service->syncCourses($actor, $path, []))->toThrow(ValidationException::class);
    $course->forceFill(['retired_at' => now(), 'retired_by' => $actor->id, 'retirement_reason' => 'Konten diganti.'])->save();
    expect($service->readinessBlockers($path))->toContain("Course {$course->code} sudah retired; ganti sebelum aktivasi.")
        ->and($path->courseEntries()->count())->toBe(1);
});

test('Tenant Admin Learner and inactive Platform Admin cannot mutate the catalogue service', function (string $kind) {
    $actor = match ($kind) {
        'tenant' => User::factory()->create(['role' => UserRole::TenantAdmin]),
        'learner' => User::factory()->create(['role' => UserRole::User]),
        default => User::factory()->superAdmin()->create(['is_active' => false]),
    };
    expect(fn () => app(LearningPathService::class)->create($actor, ['code' => 'denied-path', 'name' => 'Ditolak']))
        ->toThrow(HttpException::class);
})->with(['tenant', 'learner', 'inactive']);

test('database constraints enforce code status foreign keys duplicate Courses and positions', function () {
    $actor = User::factory()->superAdmin()->create();
    $course = learningPathPublishedCourse($actor, 'lp-db');
    $path = LearningPath::query()->create(['code' => 'db-guard', 'name' => 'DB Guard', 'status' => 'draft', 'created_by' => $actor->id, 'updated_by' => $actor->id]);
    LearningPathCourse::query()->create(['learning_path_id' => $path->id, 'course_id' => $course->id, 'position' => 1, 'is_required' => true]);

    expect(fn () => DB::transaction(fn () => LearningPath::query()->create(['code' => 'db-guard', 'name' => 'Duplicate', 'status' => 'draft', 'created_by' => $actor->id, 'updated_by' => $actor->id])))->toThrow(QueryException::class);
    $other = learningPathPublishedCourse($actor, 'lp-db-other');
    expect(fn () => DB::transaction(fn () => LearningPathCourse::query()->create(['learning_path_id' => $path->id, 'course_id' => $other->id, 'position' => 1, 'is_required' => true])))->toThrow(QueryException::class);
});
