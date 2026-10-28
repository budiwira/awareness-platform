<?php

use App\Enums\UserRole;
use App\Models\ArticleContent;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\CourseCertificate;
use App\Models\CourseModule;
use App\Models\CourseVersion;
use App\Models\LearningItem;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CourseAssignmentService;
use App\Services\CourseCompletionService;
use App\Services\CourseRetirementService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function courseCertificateFixture(): array
{
    $tenant = Tenant::factory()->create();
    $platform = User::factory()->superAdmin()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::User, 'name' => 'Learner Sertifikat']);
    $package = Package::create([
        'name' => 'Certificate Package', 'slug' => 'certificate-'.uniqid(), 'price_monthly' => 0,
        'max_users' => 20, 'features' => ['training'], 'includes_all_modules' => false,
        'is_active' => true, 'is_free' => false,
    ]);
    Subscription::create([
        'tenant_id' => $tenant->id, 'package_id' => $package->id, 'kind' => 'standard',
        'status' => 'active', 'started_at' => now()->subMinute(), 'ends_at' => now()->addDay(),
    ]);
    $course = Course::forceCreate(['code' => 'certificate-'.uniqid(), 'created_by' => $platform->id]);
    $version = CourseVersion::forceCreate([
        'course_id' => $course->id, 'version_number' => 3, 'state' => 'draft',
        'title' => 'Course Kesadaran Aman', 'learning_objectives' => [], 'created_by' => $platform->id,
    ]);
    $module = CourseModule::forceCreate(['course_version_id' => $version->id, 'title' => 'Modul', 'position' => 1]);
    $item = LearningItem::forceCreate([
        'course_module_id' => $module->id, 'type' => 'article', 'title' => 'Artikel Wajib',
        'position' => 1, 'is_required' => true,
    ]);
    ArticleContent::forceCreate(['learning_item_id' => $item->id, 'content_html' => '<p>Konten aman.</p>']);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
    $version->forceFill(['state' => 'published', 'published_by' => $platform->id, 'published_at' => now()])->save();
    $course->forceFill(['current_published_version_id' => $version->id])->save();
    $package->courses()->attach($course->id, ['created_by' => $platform->id, 'created_at' => now()]);
    $assignment = app(CourseAssignmentService::class)->create($admin, $learner->id, $course->id);

    return compact('tenant', 'platform', 'admin', 'learner', 'package', 'course', 'version', 'item', 'assignment');
}

test('authoritative Course completion issues one immutable snapshot certificate and audit', function () {
    $fixture = courseCertificateFixture();
    $completion = app(CourseCompletionService::class);

    $completion->completeArticle($fixture['learner'], $fixture['assignment'], $fixture['item']->id);
    $certificate = CourseCertificate::where('course_assignment_id', $fixture['assignment']->id)->firstOrFail();

    expect($fixture['assignment']->fresh()->status->value)->toBe('completed')
        ->and(CourseCertificate::where('course_assignment_id', $fixture['assignment']->id)->count())->toBe(1)
        ->and(Str::isUuid($certificate->verification_code))->toBeTrue()
        ->and($certificate->learner_name_snapshot)->toBe('Learner Sertifikat')
        ->and($certificate->course_title_snapshot)->toBe('Course Kesadaran Aman')
        ->and($certificate->course_version_snapshot)->toBe('v3')
        ->and(AuditLog::where('action', 'course.completed')->where('subject_id', (string) $fixture['assignment']->id)->count())->toBe(1)
        ->and(AuditLog::where('action', 'course.certificate_issued')->where('subject_id', (string) $certificate->id)->count())->toBe(1);

    $completion->completeArticle($fixture['learner'], $fixture['assignment']->fresh(), $fixture['item']->id);
    $fixture['learner']->update(['name' => 'Nama Baru']);

    expect(CourseCertificate::where('course_assignment_id', $fixture['assignment']->id)->count())->toBe(1)
        ->and(AuditLog::where('action', 'course.certificate_issued')->where('subject_id', (string) $certificate->id)->count())->toBe(1)
        ->and($certificate->fresh()->learner_name_snapshot)->toBe('Learner Sertifikat')
        ->and($certificate->fresh()->course_title_snapshot)->toBe('Course Kesadaran Aman');
});

test('certificate issues once when an existing learner completes a retired Course', function () {
    $fixture = courseCertificateFixture();
    app(CourseRetirementService::class)->retire($fixture['platform'], $fixture['course'], 'Materi digantikan.');

    $completion = app(CourseCompletionService::class);
    $completion->completeArticle($fixture['learner'], $fixture['assignment'], $fixture['item']->id);
    $certificate = CourseCertificate::where('course_assignment_id', $fixture['assignment']->id)->firstOrFail();
    $completion->completeArticle($fixture['learner'], $fixture['assignment']->fresh(), $fixture['item']->id);

    expect($fixture['assignment']->fresh()->status->value)->toBe('completed')
        ->and(CourseCertificate::where('course_assignment_id', $fixture['assignment']->id)->count())->toBe(1)
        ->and(Str::isUuid($certificate->verification_code))->toBeTrue()
        ->and($certificate->learner_id)->toBe($fixture['learner']->id)
        ->and($certificate->course_id)->toBe($fixture['course']->id)
        ->and($certificate->course_version_id)->toBe($fixture['version']->id)
        ->and($fixture['course']->packages()->whereKey($fixture['package']->id)->exists())->toBeTrue()
        ->and($fixture['version']->fresh()->exists)->toBeTrue()
        ->and($fixture['item']->fresh()->articleContent->exists)->toBeTrue();
});

test('certificate database requires completed matching assignment and forbids mutation', function () {
    $fixture = courseCertificateFixture();

    expect(fn () => DB::transaction(fn () => CourseCertificate::forceCreate([
        'verification_code' => (string) Str::uuid(),
        'tenant_id' => $fixture['tenant']->id,
        'course_assignment_id' => $fixture['assignment']->id,
        'learner_id' => $fixture['learner']->id,
        'course_id' => $fixture['course']->id,
        'course_version_id' => $fixture['version']->id,
        'learner_name_snapshot' => $fixture['learner']->name,
        'course_title_snapshot' => $fixture['version']->title,
        'course_version_snapshot' => 'v3',
        'issued_at' => now(),
    ])))->toThrow(QueryException::class);

    app(CourseCompletionService::class)->completeArticle($fixture['learner'], $fixture['assignment'], $fixture['item']->id);
    $certificate = CourseCertificate::where('course_assignment_id', $fixture['assignment']->id)->firstOrFail();

    expect(fn () => DB::transaction(fn () => DB::table('course_certificates')->where('id', $certificate->id)->update(['course_title_snapshot' => 'Diubah'])))
        ->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::table('course_certificates')->where('id', $certificate->id)->delete()))
        ->toThrow(QueryException::class);
});

test('certificate persistence has scoped read and insert policies without update or delete', function () {
    $relation = DB::selectOne("SELECT relrowsecurity FROM pg_class WHERE oid = 'course_certificates'::regclass");
    $commands = collect(DB::select("SELECT cmd FROM pg_policies WHERE schemaname = 'public' AND tablename = 'course_certificates'"))->pluck('cmd');

    expect($relation->relrowsecurity)->toBeTrue()
        ->and($commands)->toContain('SELECT', 'INSERT')
        ->and($commands)->not->toContain('UPDATE', 'DELETE');
});
