<?php

use App\Enums\UserRole;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\CourseVersionReference;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function governanceDatabaseFixture(): array
{
    $platform = User::factory()->superAdmin()->create();
    $course = Course::query()->forceCreate(['code' => 'governance-'.uniqid(), 'created_by' => $platform->id]);
    $version = CourseVersion::query()->forceCreate([
        'course_id' => $course->id, 'version_number' => 1, 'state' => 'draft',
        'title' => 'Governed Course', 'learning_objectives' => [], 'created_by' => $platform->id,
    ]);
    $course->forceFill(['current_draft_version_id' => $version->id])->save();

    return compact('platform', 'course', 'version');
}

function governanceDatabaseRejects(Closure $operation): void
{
    expect(fn () => DB::transaction($operation))->toThrow(QueryException::class);
}

test('governance schema enforces owner identity review dates and reference integrity', function () {
    $fixture = governanceDatabaseFixture();
    $tenant = Tenant::factory()->create();
    $tenantAdmin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::TenantAdmin]);

    governanceDatabaseRejects(fn () => $fixture['version']->forceFill(['content_owner_id' => $tenantAdmin->id])->save());
    governanceDatabaseRejects(fn () => $fixture['version']->forceFill(['last_reviewed_on' => today()->addDay()])->save());
    governanceDatabaseRejects(fn () => $fixture['version']->forceFill([
        'last_reviewed_on' => today(), 'review_due_on' => today(),
    ])->save());

    $fixture['version']->forceFill([
        'content_owner_id' => $fixture['platform']->id,
        'last_reviewed_on' => today()->subDay(),
        'review_due_on' => today()->addYear(),
    ])->save();
    CourseVersionReference::query()->create([
        'course_version_id' => $fixture['version']->id, 'label' => 'NIST SP 800-50 Rev.1',
        'url' => 'https://csrc.nist.gov/publications/detail/sp/800-50/rev-1/final', 'position' => 1,
    ]);

    governanceDatabaseRejects(fn () => CourseVersionReference::query()->create([
        'course_version_id' => $fixture['version']->id, 'label' => 'Unsafe', 'url' => 'javascript:alert(1)', 'position' => 2,
    ]));
    governanceDatabaseRejects(fn () => CourseVersionReference::query()->create([
        'course_version_id' => $fixture['version']->id, 'label' => 'Duplicate', 'position' => 1,
    ]));
    governanceDatabaseRejects(fn () => CourseVersionReference::query()->create([
        'course_version_id' => PHP_INT_MAX, 'label' => 'Missing version', 'position' => 2,
    ]));

    expect($fixture['version']->fresh()->content_owner_id)->toBe($fixture['platform']->id)
        ->and($fixture['version']->governanceReferences()->count())->toBe(1);
});

test('published governance and references are immutable while historical null governance remains valid', function () {
    $fixture = governanceDatabaseFixture();
    attachCourseTestGovernance($fixture['version'], $fixture['platform']);
    $fixture['version']->forceFill(['state' => 'published', 'published_by' => $fixture['platform']->id, 'published_at' => now()])->save();
    $fixture['course']->forceFill(['current_draft_version_id' => null, 'current_published_version_id' => $fixture['version']->id])->save();

    governanceDatabaseRejects(fn () => $fixture['version']->fresh()->forceFill(['review_due_on' => today()->addYears(2)])->save());
    governanceDatabaseRejects(fn () => $fixture['version']->governanceReferences()->firstOrFail()->update(['label' => 'Changed']));
    governanceDatabaseRejects(fn () => $fixture['version']->governanceReferences()->create(['label' => 'Added', 'position' => 2]));

    $fixture['course']->forceFill([
        'retired_at' => now(), 'retired_by' => $fixture['platform']->id, 'retirement_reason' => 'Superseded content.',
    ])->save();
    $fixture['platform']->update(['is_active' => false]);
    expect($fixture['version']->fresh()->contentOwner)->not->toBeNull()
        ->and($fixture['version']->governanceReferences()->count())->toBe(1);

    $historical = CourseVersion::query()->forceCreate([
        'course_id' => Course::query()->forceCreate(['code' => 'historical-'.uniqid(), 'created_by' => $fixture['platform']->id])->id,
        'version_number' => 1, 'state' => 'published', 'title' => 'Historical', 'learning_objectives' => [],
        'created_by' => $fixture['platform']->id, 'published_by' => $fixture['platform']->id, 'published_at' => now(),
    ]);

    expect($historical->content_owner_id)->toBeNull()
        ->and($historical->governanceReferences()->count())->toBe(0);
});

test('governance table has RLS and narrow runtime grants', function () {
    $row = DB::connection('pgsql_owner')->selectOne("SELECT relrowsecurity FROM pg_class WHERE oid = 'course_version_references'::regclass");
    $public = DB::connection('pgsql_owner')->selectOne("SELECT EXISTS (SELECT 1 FROM information_schema.role_table_grants WHERE grantee = 'PUBLIC' AND table_name = 'course_version_references' AND privilege_type IN ('INSERT', 'UPDATE', 'DELETE')) AS allowed");
    $runtime = DB::connection('pgsql_owner')->selectOne("SELECT has_table_privilege('awareness_app', 'course_version_references', 'SELECT,INSERT,UPDATE,DELETE') AS allowed");
    $definitions = collect(DB::connection('pgsql_owner')->select("SELECT pg_get_functiondef(oid) AS definition FROM pg_proc WHERE proname IN ('enforce_course_governance_metadata', 'protect_course_version_reference_mutation')"))->pluck('definition')->implode("\n");

    expect((bool) $row->relrowsecurity)->toBeTrue()
        ->and((bool) $public->allowed)->toBeFalse()
        ->and((bool) $runtime->allowed)->toBeTrue()
        ->and($definitions)->not->toContain('SECURITY DEFINER');
});
