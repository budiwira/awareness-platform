<?php

use App\Models\Course;
use App\Models\CourseModule;
use App\Models\CourseVersion;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function courseFoundationCourse(User $creator, ?string $code = null): Course
{
    return Course::forceCreate([
        'code' => $code ?? 'course-'.uniqid(),
        'created_by' => $creator->id,
    ]);
}

function courseFoundationVersion(
    Course $course,
    User $creator,
    int $number = 1,
    string $state = 'draft',
    ?CourseVersion $basedOn = null,
): CourseVersion {
    return CourseVersion::forceCreate([
        'course_id' => $course->id,
        'version_number' => $number,
        'based_on_version_id' => $basedOn?->id,
        'state' => $state,
        'title' => 'Dasar Keamanan Siber',
        'description' => 'Fondasi pembelajaran keamanan.',
        'learning_objectives' => ['Mengenali risiko', 'Melaporkan insiden'],
        'estimated_duration_minutes' => 30,
        'created_by' => $creator->id,
        'published_by' => $state === 'published' ? $creator->id : null,
        'published_at' => $state === 'published' ? now() : null,
    ]);
}

function courseFoundationRejects(Closure $operation): void
{
    expect(fn () => DB::transaction($operation))->toThrow(QueryException::class);
}

test('course identity constraints enforce normalized uniqueness and retirement evidence', function () {
    $creator = User::factory()->superAdmin()->create();
    $course = courseFoundationCourse($creator, 'security-basics');

    courseFoundationRejects(fn () => courseFoundationCourse($creator, 'security-basics'));
    courseFoundationRejects(fn () => courseFoundationCourse($creator, '   '));
    courseFoundationRejects(fn () => courseFoundationCourse($creator, 'Security-Basics'));
    courseFoundationRejects(fn () => $course->forceFill(['retired_at' => now()])->save());

    $course->forceFill([
        'retired_at' => now(),
        'retired_by' => $creator->id,
        'retirement_reason' => 'Digantikan kurikulum baru.',
    ])->save();

    expect($course->fresh()->retirement_reason)->toBe('Digantikan kurikulum baru.');
    courseFoundationRejects(fn () => $course->forceFill(['retirement_reason' => '  '])->save());
});

test('course version constraints enforce identity state publication and objective invariants', function () {
    $creator = User::factory()->superAdmin()->create();
    $course = courseFoundationCourse($creator);
    courseFoundationVersion($course, $creator);
    $timestamps = ['created_at' => now(), 'updated_at' => now()];
    $base = [
        'course_id' => $course->id,
        'version_number' => 2,
        'state' => 'published',
        'title' => 'Versi Terbit',
        'description' => null,
        'learning_objectives' => '[]',
        'estimated_duration_minutes' => 30,
        'created_by' => $creator->id,
        'published_by' => $creator->id,
        'published_at' => now(),
        ...$timestamps,
    ];

    DB::table('course_versions')->insert($base);
    courseFoundationRejects(fn () => DB::table('course_versions')->insert([...$base, 'title' => 'Duplikat']));
    courseFoundationRejects(fn () => DB::table('course_versions')->insert([...$base, 'version_number' => 0]));
    courseFoundationRejects(fn () => DB::table('course_versions')->insert([...$base, 'version_number' => 3, 'state' => 'archived']));
    courseFoundationRejects(fn () => DB::table('course_versions')->insert([...$base, 'version_number' => 3, 'title' => '  ']));
    courseFoundationRejects(fn () => DB::table('course_versions')->insert([...$base, 'version_number' => 3, 'estimated_duration_minutes' => 0]));
    courseFoundationRejects(fn () => DB::table('course_versions')->insert([...$base, 'version_number' => 3, 'published_by' => null]));
    courseFoundationRejects(fn () => DB::table('course_versions')->insert([...$base, 'version_number' => 3, 'published_at' => null]));
    courseFoundationRejects(fn () => DB::table('course_versions')->insert([
        ...$base,
        'version_number' => 3,
        'state' => 'draft',
        'published_by' => null,
        'published_at' => null,
    ]));
});

test('learning objectives require a JSON array', function () {
    $creator = User::factory()->superAdmin()->create();

    foreach (['{}', '"objective"'] as $invalidObjectives) {
        $course = courseFoundationCourse($creator);
        courseFoundationRejects(fn () => DB::table('course_versions')->insert([
            'course_id' => $course->id,
            'version_number' => 1,
            'state' => 'draft',
            'title' => 'Tujuan Invalid',
            'learning_objectives' => $invalidObjectives,
            'created_by' => $creator->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }

    $validCourse = courseFoundationCourse($creator);
    $version = courseFoundationVersion($validCourse, $creator);

    expect($version->learning_objectives)->toBe(['Mengenali risiko', 'Melaporkan insiden']);
});

test('based-on versions and current pointers remain within the same course and required state', function () {
    $creator = User::factory()->superAdmin()->create();
    $courseA = courseFoundationCourse($creator);
    $publishedA = courseFoundationVersion($courseA, $creator, state: 'published');
    $draftA = courseFoundationVersion($courseA, $creator, 2, basedOn: $publishedA);
    $courseB = courseFoundationCourse($creator);
    $draftB = courseFoundationVersion($courseB, $creator);

    $courseA->forceFill([
        'current_draft_version_id' => $draftA->id,
        'current_published_version_id' => $publishedA->id,
    ])->save();
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    expect($courseA->fresh()->currentDraftVersion->is($draftA))->toBeTrue()
        ->and($courseA->fresh()->currentPublishedVersion->is($publishedA))->toBeTrue()
        ->and($courseA->versions()->count())->toBe(2)
        ->and($draftA->basedOnVersion->is($publishedA))->toBeTrue();

    courseFoundationRejects(function () use ($courseA, $publishedA): void {
        $courseA->forceFill(['current_draft_version_id' => $publishedA->id])->save();
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    });
    courseFoundationRejects(function () use ($courseA, $draftA): void {
        $courseA->forceFill(['current_published_version_id' => $draftA->id])->save();
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    });
    courseFoundationRejects(function () use ($courseA, $draftB): void {
        $courseA->forceFill(['current_draft_version_id' => $draftB->id])->save();
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    });

    $courseC = courseFoundationCourse($creator);
    courseFoundationRejects(fn () => CourseVersion::forceCreate([
        'course_id' => $courseC->id,
        'version_number' => 1,
        'based_on_version_id' => $publishedA->id,
        'state' => 'draft',
        'title' => 'Clone lintas course',
        'learning_objectives' => [],
        'created_by' => $creator->id,
    ]));
});

test('changing a pointed draft state without moving pointers is rejected at the transaction boundary', function () {
    $creator = User::factory()->superAdmin()->create();
    $course = courseFoundationCourse($creator);
    $draft = courseFoundationVersion($course, $creator);
    $course->forceFill(['current_draft_version_id' => $draft->id])->save();
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    courseFoundationRejects(function () use ($draft, $creator): void {
        $draft->forceFill([
            'state' => 'published',
            'published_by' => $creator->id,
            'published_at' => now(),
        ])->save();
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    });
});

test('course modules enforce deterministic flat positive ordering', function () {
    $creator = User::factory()->superAdmin()->create();
    $courseA = courseFoundationCourse($creator);
    $versionA = courseFoundationVersion($courseA, $creator);
    $courseB = courseFoundationCourse($creator);
    $versionB = courseFoundationVersion($courseB, $creator);

    $first = CourseModule::forceCreate([
        'course_version_id' => $versionA->id,
        'title' => 'Modul Pertama',
        'position' => 1,
    ]);
    CourseModule::forceCreate([
        'course_version_id' => $versionB->id,
        'title' => 'Posisi Sama di Versi Lain',
        'position' => 1,
    ]);

    courseFoundationRejects(fn () => CourseModule::forceCreate([
        'course_version_id' => $versionA->id,
        'title' => 'Posisi Duplikat',
        'position' => 1,
    ]));
    courseFoundationRejects(fn () => CourseModule::forceCreate([
        'course_version_id' => $versionA->id,
        'title' => 'Posisi Nol',
        'position' => 0,
    ]));
    courseFoundationRejects(fn () => CourseModule::forceCreate([
        'course_version_id' => $versionA->id,
        'title' => '  ',
        'position' => 2,
    ]));
    courseFoundationRejects(fn () => CourseModule::forceCreate([
        'course_version_id' => PHP_INT_MAX,
        'title' => 'Versi Tidak Ada',
        'position' => 2,
    ]));

    expect($first->courseVersion->is($versionA))->toBeTrue()
        ->and($versionA->modules->pluck('id')->all())->toBe([$first->id])
        ->and(Schema::hasColumn('course_modules', 'parent_module_id'))->toBeFalse()
        ->and((new Course)->getFillable())->toBe(['code']);
    expect((new CourseVersion)->getFillable())->not->toContain('course_id')
        ->not->toContain('state')
        ->not->toContain('published_by');
    expect((new CourseModule)->getFillable())->not->toContain('course_version_id');
});

test('published versions and their modules are immutable while drafts remain mutable and disposable', function () {
    $creator = User::factory()->superAdmin()->create();
    $course = courseFoundationCourse($creator);
    $draft = courseFoundationVersion($course, $creator);
    $module = CourseModule::forceCreate([
        'course_version_id' => $draft->id,
        'title' => 'Modul Draft',
        'position' => 1,
    ]);

    $draft->update(['title' => 'Draft Diperbarui']);
    $module->update(['position' => 2]);
    expect($draft->fresh()->title)->toBe('Draft Diperbarui')
        ->and($module->fresh()->position)->toBe(2);

    $draft->forceFill([
        'state' => 'published',
        'published_by' => $creator->id,
        'published_at' => now(),
    ])->save();

    courseFoundationRejects(fn () => $draft->update(['title' => 'Tidak Boleh']));
    courseFoundationRejects(fn () => $draft->delete());
    courseFoundationRejects(fn () => $module->update(['position' => 3]));
    courseFoundationRejects(fn () => $module->delete());
    courseFoundationRejects(fn () => CourseModule::forceCreate([
        'course_version_id' => $draft->id,
        'title' => 'Modul Terlambat',
        'position' => 3,
    ]));

    $disposableCourse = courseFoundationCourse($creator);
    $disposableDraft = courseFoundationVersion($disposableCourse, $creator);
    $disposableModule = CourseModule::forceCreate([
        'course_version_id' => $disposableDraft->id,
        'title' => 'Draft Sementara',
        'position' => 1,
    ]);
    $disposableDraft->delete();

    expect(CourseModule::find($disposableModule->id))->toBeNull();
});
