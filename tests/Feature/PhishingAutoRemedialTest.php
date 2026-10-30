<?php

use App\Enums\CourseAssignmentStatus;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseVersion;
use App\Models\ModuleAssignment;
use App\Models\Package;
use App\Models\PhishingCampaign;
use App\Models\PhishingTarget;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PhishingCourseRemediationService;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    DB::statement("SELECT set_config('app.role', 'super_admin', false)");
});

function phishingRemediationFixture(bool $entitled = true, bool $published = true): array
{
    $tenant = Tenant::factory()->create();
    $platform = User::factory()->superAdmin()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id]);
    $package = Package::create([
        'name' => 'Phishing Course '.uniqid(), 'slug' => 'phishing-course-'.uniqid(), 'price_monthly' => 100,
        'max_users' => 100, 'features' => ['training', 'phishing'], 'includes_all_modules' => false, 'is_active' => true,
    ]);
    Subscription::create(['tenant_id' => $tenant->id, 'package_id' => $package->id, 'status' => 'active', 'started_at' => now()]);
    $course = Course::forceCreate(['code' => 'phishing-remediation-'.uniqid(), 'created_by' => $platform->id]);
    $version = CourseVersion::forceCreate([
        'course_id' => $course->id, 'version_number' => 1, 'state' => $published ? 'published' : 'draft',
        'title' => 'Course Remediasi Phishing', 'learning_objectives' => [], 'created_by' => $platform->id,
        'published_by' => $published ? $platform->id : null, 'published_at' => $published ? now() : null,
    ]);
    if ($published) {
        $course->forceFill(['current_published_version_id' => $version->id])->save();
    }
    if ($entitled) {
        $package->courses()->attach($course->id, ['created_by' => $platform->id, 'created_at' => now()]);
    }
    $campaign = PhishingCampaign::create([
        'tenant_id' => $tenant->id, 'title' => 'Kampanye Phishing', 'sender_name' => 'IT', 'subject' => 'Test',
        'body_template' => 'Link: {{link}}', 'status' => 'running', 'created_by' => $admin->id,
        'remediation_course_id' => $course->id,
    ]);
    $target = PhishingTarget::create([
        'campaign_id' => $campaign->id, 'user_id' => $learner->id,
        'token' => bin2hex(random_bytes(32)), 'status' => 'sent',
    ]);

    return compact('tenant', 'platform', 'admin', 'learner', 'package', 'course', 'version', 'campaign', 'target');
}

test('klik phishing trap membuat CourseAssignment yang dipin ke versi terbit server', function () {
    $fixture = phishingRemediationFixture();

    $this->get(route('phishing.trap', $fixture['target']->token))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('Public/PhishingTeaching')->where('remedialAssigned', true));

    $context = DB::selectOne("SELECT current_setting('app.user_id', true) AS user_id, current_setting('app.role', true) AS role, current_setting('app.tenant_id', true) AS tenant_id");
    expect($context->user_id)->toBe('')
        ->and($context->role)->toBe('')
        ->and($context->tenant_id)->toBe('');
    DB::statement("SELECT set_config('app.role', 'super_admin', false)");

    $assignment = CourseAssignment::query()->sole();
    expect($assignment->tenant_id)->toBe($fixture['tenant']->id)
        ->and($assignment->learner_id)->toBe($fixture['learner']->id)
        ->and($assignment->course_id)->toBe($fixture['course']->id)
        ->and($assignment->course_version_id)->toBe($fixture['version']->id)
        ->and($assignment->assigned_by)->toBe($fixture['admin']->id)
        ->and($assignment->status)->toBe(CourseAssignmentStatus::Assigned)
        ->and(ModuleAssignment::query()->count())->toBe(0);
});

test('remediasi phishing menggunakan ulang assignment Course terbuka tanpa duplikasi', function () {
    $fixture = phishingRemediationFixture();
    $service = app(PhishingCourseRemediationService::class);

    expect($service->assign($fixture['target']))->toBeTrue()
        ->and($service->assign($fixture['target']))->toBeTrue()
        ->and(CourseAssignment::query()->count())->toBe(1);
});

test('kampanye lama tanpa mapping Course tetap menampilkan teaching page tanpa membuat legacy assignment', function () {
    $fixture = phishingRemediationFixture();
    $fixture['campaign']->forceFill(['remediation_course_id' => null])->save();

    $this->get(route('phishing.trap', $fixture['target']->token))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('remedialAssigned', false));

    expect(CourseAssignment::query()->count())->toBe(0)
        ->and(ModuleAssignment::query()->count())->toBe(0);
});

test('Course tanpa entitlement atau versi terbit ditolak tanpa mengekspos error pada teaching page', function (bool $entitled, bool $published) {
    $fixture = phishingRemediationFixture($entitled, $published);

    $this->get(route('phishing.trap', $fixture['target']->token))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('remedialAssigned', false));

    expect(CourseAssignment::query()->count())->toBe(0)
        ->and(ModuleAssignment::query()->count())->toBe(0);
})->with([
    'unentitled' => [false, true],
    'unpublished' => [true, false],
]);

test('target lintas tenant tidak dapat menghasilkan CourseAssignment', function () {
    $fixture = phishingRemediationFixture();
    $foreignTenant = Tenant::factory()->create();
    $foreignLearner = User::factory()->create(['tenant_id' => $foreignTenant->id]);
    $fixture['target']->forceFill(['user_id' => $foreignLearner->id])->save();

    expect(app(PhishingCourseRemediationService::class)->assign($fixture['target']->fresh()))->toBeFalse()
        ->and(CourseAssignment::query()->count())->toBe(0)
        ->and(ModuleAssignment::query()->count())->toBe(0);
});

test('versi Course baru yang diterbitkan dipilih server dan payload versi palsu tidak menjadi input runtime', function () {
    $fixture = phishingRemediationFixture();
    $next = CourseVersion::forceCreate([
        'course_id' => $fixture['course']->id, 'version_number' => 2, 'state' => 'published', 'title' => 'Course Remediasi V2',
        'learning_objectives' => [], 'created_by' => $fixture['platform']->id, 'published_by' => $fixture['platform']->id, 'published_at' => now(),
    ]);
    $fixture['course']->forceFill(['current_published_version_id' => $next->id])->save();

    expect(app(PhishingCourseRemediationService::class)->assign($fixture['target']))->toBeTrue()
        ->and(CourseAssignment::query()->sole()->course_version_id)->toBe($next->id);
});

test('public redemption function is narrow hardened and executable by the runtime role', function () {
    $function = DB::selectOne(<<<'SQL'
        SELECT procedure.prosecdef,
               procedure.provolatile,
               procedure.proconfig,
               procedure.proacl::text AS acl,
               has_function_privilege('awareness_app', procedure.oid, 'EXECUTE') AS runtime_execute
        FROM pg_proc AS procedure
        JOIN pg_namespace AS namespace ON namespace.oid = procedure.pronamespace
        WHERE namespace.nspname = 'public'
          AND procedure.proname = 'redeem_phishing_target'
    SQL);

    expect($function)->not->toBeNull()
        ->and((bool) $function->prosecdef)->toBeTrue()
        ->and($function->provolatile)->toBe('v')
        ->and($function->proconfig)->toContain('search_path=pg_catalog, public', 'row_security=off')
        ->and((bool) $function->runtime_execute)->toBeTrue()
        ->and($function->acl)->not->toContain('{=X/', ',=X/');
});

test('inactive campaign creator cannot redeem a public token or create remediation', function () {
    $fixture = phishingRemediationFixture();
    $fixture['admin']->update(['is_active' => false]);

    $this->get(route('phishing.trap', $fixture['target']->token))->assertNotFound();

    expect($fixture['target']->fresh()->status)->toBe('sent')
        ->and(CourseAssignment::query()->count())->toBe(0);
});
