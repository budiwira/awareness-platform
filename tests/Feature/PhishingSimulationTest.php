<?php

use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\Package;
use App\Models\PhishingCampaign;
use App\Models\PhishingTarget;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    DB::statement("SELECT set_config('app.role', 'super_admin', false)");
    Mail::fake();
});

function simulationRemediationCourse(Package $package): Course
{
    $platform = User::factory()->superAdmin()->create();
    $course = Course::forceCreate(['code' => 'phishing-simulation-'.uniqid(), 'created_by' => $platform->id]);
    $version = CourseVersion::forceCreate([
        'course_id' => $course->id, 'version_number' => 1, 'state' => 'published', 'title' => 'Course Phishing',
        'learning_objectives' => [], 'created_by' => $platform->id, 'published_by' => $platform->id, 'published_at' => now(),
    ]);
    $course->forceFill(['current_published_version_id' => $version->id])->save();
    $package->courses()->attach($course->id, ['created_by' => $platform->id, 'created_at' => now()]);

    return $course;
}

test('tenant without phishing feature gets 403 on index', function () {
    $tenant = Tenant::factory()->create();

    // Starter Package (no phishing)
    $starter = Package::firstOrCreate(['slug' => 'starter'], [
        'name' => 'Starter',
        'price_monthly' => 500,
        'max_users' => 25,
        'features' => ['training'],
        'includes_all_modules' => false,
        'is_active' => true,
    ]);

    Subscription::create([
        'tenant_id' => $tenant->id,
        'package_id' => $starter->id,
        'status' => 'active',
        'started_at' => now(),
    ]);

    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $campaign = PhishingCampaign::create([
        'tenant_id' => $tenant->id,
        'title' => 'Unentitled History',
        'sender_name' => 'IT',
        'subject' => 'History',
        'body_template' => 'Historical content',
        'status' => 'draft',
        'created_by' => $admin->id,
    ]);

    $response = $this->actingAs($admin)->get(route('tenant.phishing.index'));
    $response->assertStatus(403);
    $response->assertInertia(fn ($page) => $page
        ->component('Shared/FeatureLocked')
        ->has('title')
        ->where('message', 'Organisasi Anda belum mengaktifkan fitur Simulasi Phishing.')
    );
    $this->get(route('tenant.phishing.create'))->assertForbidden();
    $this->post(route('tenant.phishing.store'), ['title' => 'Blocked'])->assertForbidden();
    $this->post(route('tenant.phishing.send', $campaign))->assertForbidden();
    expect($campaign->fresh()->status)->toBe('draft');
    Mail::assertNothingSent();
});

test('tenant with phishing feature can access index', function () {
    $tenant = Tenant::factory()->create();

    $pro = Package::firstOrCreate(['slug' => 'pro'], [
        'name' => 'Pro',
        'price_monthly' => 1500,
        'max_users' => 100,
        'features' => ['training', 'phishing'],
        'includes_all_modules' => true,
        'is_active' => true,
    ]);

    Subscription::create([
        'tenant_id' => $tenant->id,
        'package_id' => $pro->id,
        'status' => 'active',
        'started_at' => now(),
    ]);

    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);

    $response = $this->actingAs($admin)->get(route('tenant.phishing.index'));
    $response->assertOk();
    $response->assertInertia(fn ($page) => $page
        ->component('Tenant/Phishing/Index')
        ->has('campaigns')
    );
});

test('learner role cannot access historical campaign administration or frozen mutations', function () {
    $tenant = Tenant::factory()->create();
    $package = Package::create([
        'name' => 'Phishing Role '.uniqid(), 'slug' => 'phishing-role-'.uniqid(), 'price_monthly' => 100,
        'max_users' => 100, 'features' => ['phishing'], 'includes_all_modules' => false, 'is_active' => true,
    ]);
    Subscription::create(['tenant_id' => $tenant->id, 'package_id' => $package->id, 'status' => 'active', 'started_at' => now()]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id]);

    $this->actingAs($learner)->get(route('tenant.phishing.index'))->assertForbidden();
    $this->get(route('tenant.phishing.create'))->assertForbidden();
    $this->post(route('tenant.phishing.store'), ['title' => 'Forbidden'])->assertForbidden();

    expect(PhishingCampaign::query()->count())->toBe(0)
        ->and(PhishingTarget::query()->count())->toBe(0);
    Mail::assertNothingSent();
});

test('authorized tenant admin cannot open or submit campaign creation', function () {
    $tenant = Tenant::factory()->create();

    $pro = Package::firstOrCreate(['slug' => 'pro'], [
        'name' => 'Pro',
        'price_monthly' => 1500,
        'max_users' => 100,
        'features' => ['training', 'phishing'],
        'includes_all_modules' => true,
        'is_active' => true,
    ]);

    Subscription::create([
        'tenant_id' => $tenant->id,
        'package_id' => $pro->id,
        'status' => 'active',
        'started_at' => now(),
    ]);

    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $user1 = User::factory()->create(['tenant_id' => $tenant->id]);
    $user2 = User::factory()->create(['tenant_id' => $tenant->id]);
    $course = simulationRemediationCourse($pro);

    $this->actingAs($admin)->get(route('tenant.phishing.create'))
        ->assertForbidden()
        ->assertInertia(fn ($page) => $page
            ->component('Tenant/Phishing/Create')
            ->where('readOnlyMessage', 'Pembuatan dan pengiriman kampanye phishing telah dinonaktifkan. Kampanye yang sudah ada tetap tersedia sebagai catatan historis.'));

    $response = $this->actingAs($admin)->post(route('tenant.phishing.store'), [
        'title' => 'Test Campaign',
        'sender_name' => 'IT Support',
        'subject' => 'Urgent: Verify Account',
        'body_template' => 'Click here: {{link}}',
        'remediation_course_id' => $course->id,
        'target_user_ids' => [$user1->id, $user2->id],
    ]);

    $response->assertForbidden();

    expect(PhishingCampaign::query()->where('tenant_id', $tenant->id)->count())->toBe(0)
        ->and(PhishingTarget::query()->count())->toBe(0);
    Mail::assertNothingSent();
});

test('campaign creation freeze cannot be bypassed with foreign learner or Course input', function (string $attack) {
    $tenant = Tenant::factory()->create();
    $foreignTenant = Tenant::factory()->create();
    $package = Package::create([
        'name' => 'Phishing Isolated '.uniqid(), 'slug' => 'phishing-isolated-'.uniqid(), 'price_monthly' => 100,
        'max_users' => 100, 'features' => ['phishing'], 'includes_all_modules' => false, 'is_active' => true,
    ]);
    Subscription::create(['tenant_id' => $tenant->id, 'package_id' => $package->id, 'status' => 'active', 'started_at' => now()]);
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id]);
    $foreignLearner = User::factory()->create(['tenant_id' => $foreignTenant->id]);
    $entitledCourse = simulationRemediationCourse($package);
    $unentitledPackage = Package::create([
        'name' => 'Foreign Course '.uniqid(), 'slug' => 'foreign-course-'.uniqid(), 'price_monthly' => 100,
        'max_users' => 100, 'features' => ['training'], 'includes_all_modules' => false, 'is_active' => true,
    ]);
    $unentitledCourse = simulationRemediationCourse($unentitledPackage);

    $payload = [
        'title' => 'Crafted Campaign', 'sender_name' => 'IT', 'subject' => 'Test', 'body_template' => '{{link}}',
        'target_user_ids' => [$attack === 'foreign learner' ? $foreignLearner->id : $learner->id],
        'remediation_course_id' => $attack === 'unentitled course' ? $unentitledCourse->id : $entitledCourse->id,
        'remediation_course_version_id' => 999999,
    ];

    $this->actingAs($admin)->post(route('tenant.phishing.store'), $payload)->assertForbidden();

    expect(PhishingCampaign::query()->where('tenant_id', $tenant->id)->count())->toBe(0)
        ->and(PhishingTarget::query()->count())->toBe(0);
    Mail::assertNothingSent();
})->with(['foreign learner', 'unentitled course']);

test('campaign enforces RLS tenant isolation', function () {
    $tenant1 = Tenant::factory()->create();
    $tenant2 = Tenant::factory()->create();

    $pro = Package::firstOrCreate(['slug' => 'pro'], [
        'name' => 'Pro',
        'price_monthly' => 1500,
        'max_users' => 100,
        'features' => ['training', 'phishing'],
        'includes_all_modules' => true,
        'is_active' => true,
    ]);

    Subscription::create(['tenant_id' => $tenant1->id, 'package_id' => $pro->id, 'status' => 'active', 'started_at' => now()]);
    Subscription::create(['tenant_id' => $tenant2->id, 'package_id' => $pro->id, 'status' => 'active', 'started_at' => now()]);

    $admin1 = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant1->id]);
    $admin2 = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant2->id]);

    DB::statement("SELECT set_config('app.role', 'super_admin', false)");
    DB::statement("SELECT set_config('app.tenant_id', '', false)");

    $campaign1 = PhishingCampaign::create([
        'tenant_id' => $tenant1->id,
        'title' => 'T1 Campaign',
        'sender_name' => 'IT',
        'subject' => 'Test',
        'body_template' => 'Link: {{link}}',
        'status' => 'draft',
        'created_by' => $admin1->id,
    ]);

    $campaign2 = PhishingCampaign::create([
        'tenant_id' => $tenant2->id,
        'title' => 'T2 Campaign',
        'sender_name' => 'IT',
        'subject' => 'Test',
        'body_template' => 'Link: {{link}}',
        'status' => 'draft',
        'created_by' => $admin2->id,
    ]);

    // Test via HTTP: admin1 cannot access campaign2
    $response = $this->actingAs($admin1)->get(route('tenant.phishing.show', $campaign2->id));
    $response->assertStatus(403);

    // Test via HTTP: admin1 can access campaign1
    $response = $this->actingAs($admin1)->get(route('tenant.phishing.show', $campaign1->id));
    $response->assertOk()->assertInertia(fn ($page) => $page
        ->component('Tenant/Phishing/Show')
        ->where('campaign.id', $campaign1->id)
        ->where('campaign.status', 'draft'));
});

test('send campaign is frozen without email snapshot target or mail mutation', function () {
    $tenant = Tenant::factory()->create();

    $pro = Package::firstOrCreate(['slug' => 'pro'], [
        'name' => 'Pro',
        'price_monthly' => 1500,
        'max_users' => 100,
        'features' => ['training', 'phishing'],
        'includes_all_modules' => true,
        'is_active' => true,
    ]);

    Subscription::create([
        'tenant_id' => $tenant->id,
        'package_id' => $pro->id,
        'status' => 'active',
        'started_at' => now(),
    ]);

    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $user = User::factory()->create(['tenant_id' => $tenant->id]);
    $course = simulationRemediationCourse($pro);

    DB::statement("SELECT set_config('app.role', 'super_admin', false)");
    $campaign = PhishingCampaign::create([
        'tenant_id' => $tenant->id,
        'title' => 'Send Test',
        'sender_name' => 'Security Team',
        'subject' => 'Action Required',
        'body_template' => 'Please verify: {{link}}',
        'status' => 'draft',
        'created_by' => $admin->id,
        'remediation_course_id' => $course->id,
    ]);

    PhishingTarget::create([
        'campaign_id' => $campaign->id,
        'user_id' => $user->id,
        'token' => str_repeat('a', 64),
        'status' => 'sent',
    ]);
    DB::statement("SELECT set_config('app.role', '', false)");

    $target = PhishingTarget::query()->where('campaign_id', $campaign->id)->firstOrFail();
    $beforeCampaign = [
        'status' => $campaign->status,
        'email_snapshot' => $campaign->email_snapshot,
        'updated_at' => $campaign->updated_at?->toIso8601String(),
    ];
    $beforeTarget = [
        'status' => $target->status,
        'token' => $target->token,
        'clicked_at' => $target->clicked_at?->toIso8601String(),
        'updated_at' => $target->updated_at?->toIso8601String(),
    ];

    $response = $this->actingAs($admin)->post(route('tenant.phishing.send', $campaign->id));
    $response->assertForbidden();

    $campaign->refresh();
    $target->refresh();
    expect([
        'status' => $campaign->status,
        'email_snapshot' => $campaign->email_snapshot,
        'updated_at' => $campaign->updated_at?->toIso8601String(),
    ])->toBe($beforeCampaign)
        ->and([
            'status' => $target->status,
            'token' => $target->token,
            'clicked_at' => $target->clicked_at?->toIso8601String(),
            'updated_at' => $target->updated_at?->toIso8601String(),
        ])->toBe($beforeTarget);
    Mail::assertNothingSent();
});

test('clicking valid token marks target as clicked and shows teaching page', function () {
    $tenant = Tenant::factory()->create();
    $user = User::factory()->create(['tenant_id' => $tenant->id]);
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);

    DB::statement("SELECT set_config('app.role', 'super_admin', false)");
    $campaign = PhishingCampaign::create([
        'tenant_id' => $tenant->id,
        'title' => 'Click Test',
        'sender_name' => 'IT',
        'subject' => 'Test',
        'body_template' => 'Link: {{link}}',
        'status' => 'running',
        'created_by' => $admin->id,
    ]);

    $target = PhishingTarget::create([
        'campaign_id' => $campaign->id,
        'user_id' => $user->id,
        'token' => str_repeat('b', 64),
        'status' => 'sent',
    ]);
    DB::statement("SELECT set_config('app.role', '', false)");

    $response = $this->get(route('phishing.trap', str_repeat('b', 64)));

    $response->assertOk();
    $response->assertInertia(fn ($page) => $page
        ->component('Public/PhishingTeaching')
        ->where('campaignTitle', 'Click Test')
    );

    $target->refresh();
    expect($target->status)->toBe('clicked');
    expect($target->clicked_at)->not->toBeNull();
});

test('clicking invalid token returns 404', function () {
    $response = $this->get(route('phishing.trap', 'invalid-token-123'));
    $response->assertStatus(404);
});

test('clicking already clicked token returns 404', function () {
    $tenant = Tenant::factory()->create();
    $user = User::factory()->create(['tenant_id' => $tenant->id]);
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);

    DB::statement("SELECT set_config('app.role', 'super_admin', false)");
    $campaign = PhishingCampaign::create([
        'tenant_id' => $tenant->id,
        'title' => 'Already Clicked',
        'sender_name' => 'IT',
        'subject' => 'Test',
        'body_template' => 'Link: {{link}}',
        'status' => 'running',
        'created_by' => $admin->id,
    ]);

    PhishingTarget::create([
        'campaign_id' => $campaign->id,
        'user_id' => $user->id,
        'token' => str_repeat('c', 64),
        'status' => 'clicked',
        'clicked_at' => now()->subHour(),
    ]);
    DB::statement("SELECT set_config('app.role', '', false)");

    $response = $this->get(route('phishing.trap', str_repeat('c', 64)));
    $response->assertStatus(404);
});

test('tenant cannot access another tenant campaign', function () {
    $tenant1 = Tenant::factory()->create();
    $tenant2 = Tenant::factory()->create();

    $pro = Package::firstOrCreate(['slug' => 'pro'], [
        'name' => 'Pro',
        'price_monthly' => 1500,
        'max_users' => 100,
        'features' => ['training', 'phishing'],
        'includes_all_modules' => true,
        'is_active' => true,
    ]);

    Subscription::create(['tenant_id' => $tenant1->id, 'package_id' => $pro->id, 'status' => 'active', 'started_at' => now()]);
    Subscription::create(['tenant_id' => $tenant2->id, 'package_id' => $pro->id, 'status' => 'active', 'started_at' => now()]);

    $admin1 = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant1->id]);
    $admin2 = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant2->id]);

    DB::statement("SELECT set_config('app.role', 'super_admin', false)");
    $campaign = PhishingCampaign::create([
        'tenant_id' => $tenant2->id,
        'title' => 'T2 Private',
        'sender_name' => 'IT',
        'subject' => 'Test',
        'body_template' => 'Link: {{link}}',
        'status' => 'draft',
        'created_by' => $admin2->id,
    ]);
    DB::statement("SELECT set_config('app.role', '', false)");

    $response = $this->actingAs($admin1)->get(route('tenant.phishing.show', $campaign->id));
    $response->assertStatus(403);
    $this->post(route('tenant.phishing.send', $campaign->id))->assertForbidden();

    expect($campaign->fresh()->status)->toBe('draft')
        ->and($campaign->fresh()->email_snapshot)->toBeNull();
    Mail::assertNothingSent();
});

test('teaching page shows no credential form', function () {
    $tenant = Tenant::factory()->create();
    $user = User::factory()->create(['tenant_id' => $tenant->id]);
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);

    DB::statement("SELECT set_config('app.role', 'super_admin', false)");
    $campaign = PhishingCampaign::create([
        'tenant_id' => $tenant->id,
        'title' => 'No Form Test',
        'sender_name' => 'IT',
        'subject' => 'Test',
        'body_template' => 'Link: {{link}}',
        'status' => 'running',
        'created_by' => $admin->id,
    ]);

    PhishingTarget::create([
        'campaign_id' => $campaign->id,
        'user_id' => $user->id,
        'token' => str_repeat('d', 64),
        'status' => 'sent',
    ]);
    DB::statement("SELECT set_config('app.role', '', false)");

    $response = $this->get(route('phishing.trap', str_repeat('d', 64)));

    $response->assertOk();
    $response->assertInertia(fn ($page) => $page
        ->component('Public/PhishingTeaching')
        ->where('campaignTitle', 'No Form Test')
    );
});

test('tenant dashboard historical campaign total includes drafts and excludes foreign tenants', function () {
    $tenant = Tenant::factory()->create();
    $foreignTenant = Tenant::factory()->create();
    $package = Package::create([
        'name' => 'Phishing Dashboard '.uniqid(),
        'slug' => 'phishing-dashboard-'.uniqid(),
        'price_monthly' => 100,
        'max_users' => 100,
        'features' => ['phishing'],
        'includes_all_modules' => false,
        'is_active' => true,
    ]);
    Subscription::create([
        'tenant_id' => $tenant->id,
        'package_id' => $package->id,
        'status' => 'active',
        'started_at' => now(),
    ]);

    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $foreignAdmin = User::factory()->tenantAdmin()->create(['tenant_id' => $foreignTenant->id]);

    foreach ([
        [$tenant->id, $admin->id, 'draft'],
        [$tenant->id, $admin->id, 'running'],
        [$foreignTenant->id, $foreignAdmin->id, 'running'],
    ] as [$tenantId, $creatorId, $status]) {
        PhishingCampaign::create([
            'tenant_id' => $tenantId,
            'title' => 'Historical '.$status,
            'sender_name' => 'Security Team',
            'subject' => 'Training',
            'body_template' => 'Historical campaign',
            'status' => $status,
            'created_by' => $creatorId,
        ]);
    }

    $this->actingAs($admin)->get(route('tenant.dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Tenant/Dashboard')
            ->where('phishingStats.campaigns_total', 2)
            ->where('phishingStats.recorded_clicks', 0)
            ->where('phishingStats.users_with_recorded_clicks', 0)
            ->missing('phishingStats.campaigns_sent')
            ->missing('phishingStats.avg_click_rate')
            ->missing('phishingStats.users_at_risk'));
});

test('tenant dashboard exposes zero evidence when no campaigns exist', function () {
    $tenant = Tenant::factory()->create();
    $package = Package::create([
        'name' => 'Phishing Empty '.uniqid(), 'slug' => 'phishing-empty-'.uniqid(),
        'price_monthly' => 100, 'max_users' => 100, 'features' => ['phishing'],
        'includes_all_modules' => false, 'is_active' => true,
    ]);
    Subscription::create([
        'tenant_id' => $tenant->id, 'package_id' => $package->id,
        'status' => 'active', 'started_at' => now(),
    ]);
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);

    $this->actingAs($admin)->get(route('tenant.dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Tenant/Dashboard')
            ->where('phishingStats.campaigns_total', 0)
            ->where('phishingStats.recorded_clicks', 0)
            ->where('phishingStats.users_with_recorded_clicks', 0));
});

test('tenant dashboard reports only tenant matched non draft click evidence', function () {
    $tenant = Tenant::factory()->create();
    $foreignTenant = Tenant::factory()->create();
    $package = Package::create([
        'name' => 'Phishing Evidence '.uniqid(), 'slug' => 'phishing-evidence-'.uniqid(),
        'price_monthly' => 100, 'max_users' => 100, 'features' => ['phishing'],
        'includes_all_modules' => false, 'is_active' => true,
    ]);
    Subscription::create([
        'tenant_id' => $tenant->id, 'package_id' => $package->id,
        'status' => 'active', 'started_at' => now(),
    ]);

    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learnerOne = User::factory()->create(['tenant_id' => $tenant->id]);
    $learnerTwo = User::factory()->create(['tenant_id' => $tenant->id]);
    $foreignLearner = User::factory()->create(['tenant_id' => $foreignTenant->id]);
    $foreignAdmin = User::factory()->tenantAdmin()->create(['tenant_id' => $foreignTenant->id]);

    $campaign = function (Tenant $owner, User $creator, string $status, string $title): PhishingCampaign {
        return PhishingCampaign::create([
            'tenant_id' => $owner->id,
            'title' => $title,
            'sender_name' => 'Security Team',
            'subject' => 'Historical evidence',
            'body_template' => 'Historical campaign',
            'status' => $status,
            'created_by' => $creator->id,
        ]);
    };

    $draft = $campaign($tenant, $admin, 'draft', 'Draft click is not evidence');
    $running = $campaign($tenant, $admin, 'running', 'Running evidence');
    $completed = $campaign($tenant, $admin, 'completed', 'Completed evidence');
    $foreign = $campaign($foreignTenant, $foreignAdmin, 'running', 'Foreign evidence');

    $target = function (PhishingCampaign $owner, User $learner, string $status, ?string $clickedAt, string $token): PhishingTarget {
        return PhishingTarget::create([
            'campaign_id' => $owner->id,
            'user_id' => $learner->id,
            'token' => hash('sha256', $token),
            'status' => $status,
            'clicked_at' => $clickedAt,
        ]);
    };

    $draftTarget = $target($draft, $learnerOne, 'clicked', now()->toDateTimeString(), 'draft-click');
    $validOne = $target($running, $learnerOne, 'clicked', now()->toDateTimeString(), 'valid-one');
    $validOneAgain = $target($running, $learnerOne, 'clicked', now()->toDateTimeString(), 'valid-one-again');
    $missingTimestamp = $target($running, $learnerTwo, 'clicked', null, 'missing-timestamp');
    $sentWithTimestamp = $target($running, $learnerTwo, 'sent', now()->toDateTimeString(), 'sent-with-timestamp');
    $tenantMismatch = $target($running, $foreignLearner, 'clicked', now()->toDateTimeString(), 'tenant-mismatch');
    $validTwo = $target($completed, $learnerTwo, 'clicked', now()->toDateTimeString(), 'valid-two');
    $target($foreign, $foreignLearner, 'clicked', now()->toDateTimeString(), 'foreign-click');

    $this->actingAs($admin)->get(route('tenant.dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Tenant/Dashboard')
            ->where('phishingStats.campaigns_total', 3)
            ->where('phishingStats.recorded_clicks', 3)
            ->where('phishingStats.users_with_recorded_clicks', 2)
            ->missing('phishingStats.avg_click_rate')
            ->missing('phishingStats.users_at_risk'));

    expect($draftTarget->fresh()->status)->toBe('clicked')
        ->and($validOne->fresh()->status)->toBe('clicked')
        ->and($validOneAgain->fresh()->status)->toBe('clicked')
        ->and($missingTimestamp->fresh()->clicked_at)->toBeNull()
        ->and($sentWithTimestamp->fresh()->status)->toBe('sent')
        ->and($tenantMismatch->fresh()->status)->toBe('clicked')
        ->and($validTwo->fresh()->status)->toBe('clicked');
});

test('campaign detail reports recorded click events without an unsupported rate', function () {
    $tenant = Tenant::factory()->create();
    $package = Package::create([
        'name' => 'Phishing Detail '.uniqid(), 'slug' => 'phishing-detail-'.uniqid(),
        'price_monthly' => 100, 'max_users' => 100, 'features' => ['phishing'],
        'includes_all_modules' => false, 'is_active' => true,
    ]);
    Subscription::create([
        'tenant_id' => $tenant->id, 'package_id' => $package->id,
        'status' => 'active', 'started_at' => now(),
    ]);
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id]);

    $draft = PhishingCampaign::create([
        'tenant_id' => $tenant->id, 'title' => 'Historical Draft', 'sender_name' => 'Security',
        'subject' => 'Draft', 'body_template' => 'Draft', 'status' => 'draft', 'created_by' => $admin->id,
    ]);
    $running = PhishingCampaign::create([
        'tenant_id' => $tenant->id, 'title' => 'Historical Running', 'sender_name' => 'Security',
        'subject' => 'Running', 'body_template' => 'Running', 'status' => 'running', 'created_by' => $admin->id,
    ]);
    $draftTarget = PhishingTarget::create([
        'campaign_id' => $draft->id, 'user_id' => $learner->id,
        'token' => hash('sha256', 'detail-draft'), 'status' => 'clicked', 'clicked_at' => now(),
    ]);
    $runningTarget = PhishingTarget::create([
        'campaign_id' => $running->id, 'user_id' => $learner->id,
        'token' => hash('sha256', 'detail-running'), 'status' => 'clicked', 'clicked_at' => now(),
    ]);

    $this->actingAs($admin)->get(route('tenant.phishing.show', $draft))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Tenant/Phishing/Show')
            ->where('stats.total', 1)
            ->where('stats.recorded_clicks', 0)
            ->missing('stats.clicked')
            ->missing('stats.click_rate'));

    $this->get(route('tenant.phishing.show', $running))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Tenant/Phishing/Show')
            ->where('stats.total', 1)
            ->where('stats.recorded_clicks', 1)
            ->missing('stats.clicked')
            ->missing('stats.click_rate'));

    expect($draftTarget->fresh()->status)->toBe('clicked')
        ->and($draftTarget->fresh()->clicked_at)->not->toBeNull()
        ->and($runningTarget->fresh()->status)->toBe('clicked')
        ->and($runningTarget->fresh()->clicked_at)->not->toBeNull();
});
