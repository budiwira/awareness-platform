<?php

use App\Enums\UserRole;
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

function awarenessProgramHttpFixture(): array
{
    $tenant = Tenant::factory()->create();
    $platform = User::factory()->superAdmin()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learner = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::User]);
    $package = Package::create([
        'name' => 'HTTP Program', 'slug' => 'http-program-'.uniqid(), 'price_monthly' => 100,
        'max_users' => 100, 'features' => ['training'], 'includes_all_modules' => false,
        'is_active' => true, 'is_free' => false,
    ]);
    Subscription::create([
        'tenant_id' => $tenant->id, 'package_id' => $package->id, 'kind' => 'standard',
        'status' => 'active', 'started_at' => now()->subMinute(), 'ends_at' => now()->addDay(),
    ]);
    $course = Course::forceCreate(['code' => 'http-program-'.uniqid(), 'created_by' => $platform->id]);
    $version = CourseVersion::forceCreate([
        'course_id' => $course->id, 'version_number' => 1, 'state' => 'published',
        'title' => 'Phishing untuk Tim', 'description' => 'Kenali pesan mencurigakan.',
        'learning_objectives' => [], 'created_by' => $platform->id,
        'published_by' => $platform->id, 'published_at' => now(),
    ]);
    $course->forceFill(['current_published_version_id' => $version->id])->save();
    $package->courses()->attach($course->id, ['created_by' => $platform->id, 'created_at' => now()]);

    return compact('tenant', 'platform', 'admin', 'learner', 'course', 'version');
}

function awarenessProgramHttpPayload(array $fixture): array
{
    $serverNow = CarbonImmutable::parse(DB::scalar('SELECT CURRENT_TIMESTAMP'));

    return [
        'name' => 'Program Kesadaran Q4', 'description' => 'Program terarah untuk kuartal empat.',
        'target_type' => 'all_learners', 'organizational_unit_ids' => [],
        'completion_policy' => 'accept_existing_completion',
        'course_ids' => [$fixture['course']->id],
        'start_at' => $serverNow->addHour()->format('Y-m-d\TH:i'),
        'due_at' => $serverNow->addWeek()->format('Y-m-d\TH:i'),
    ];
}

test('Tenant Admin completes Draft authoring Schedule read-only and cancellation HTTP flow', function () {
    $fixture = awarenessProgramHttpFixture();
    $payload = awarenessProgramHttpPayload($fixture);

    $this->actingAs($fixture['admin'])->get(route('tenant.awareness-programs.index'))->assertOk()
        ->assertInertia(fn ($page) => $page->component('Tenant/AwarenessPrograms/Index'));
    $this->actingAs($fixture['admin'])->get(route('tenant.awareness-programs.create'))->assertOk()
        ->assertInertia(fn ($page) => $page->component('Tenant/AwarenessPrograms/Create')->where('options.courses.0.id', $fixture['course']->id));
    $this->actingAs($fixture['admin'])->post(route('tenant.awareness-programs.store'), $payload)->assertRedirect();

    $program = AwarenessProgram::where('tenant_id', $fixture['tenant']->id)->sole();
    $this->actingAs($fixture['admin'])->put(route('tenant.awareness-programs.update', $program), [...$payload, 'name' => 'Program Kesadaran Prioritas'])->assertRedirect();
    $this->actingAs($fixture['admin'])->post(route('tenant.awareness-programs.schedule', $program))->assertRedirect();

    $this->actingAs($fixture['admin'])->get(route('tenant.awareness-programs.show', $program))->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Tenant/AwarenessPrograms/Show')
            ->where('program.status', 'scheduled')
            ->where('program.can_edit', false)
            ->where('program.courses.0.version_number', 1));
    $this->actingAs($fixture['admin'])->post(route('tenant.awareness-programs.cancel', $program), ['cancellation_reason' => 'Prioritas risiko berubah.'])->assertRedirect();

    expect($program->fresh()->status->value)->toBe('cancelled')
        ->and($program->programCourses()->count())->toBe(1);
});

test('completion policy input is allowlisted and only Tenant Admin can complete an Active Program', function () {
    $fixture = awarenessProgramHttpFixture();
    $payload = awarenessProgramHttpPayload($fixture);

    $this->actingAs($fixture['admin'])->post(route('tenant.awareness-programs.store'), [
        ...$payload,
        'completion_policy' => 'arbitrary_policy',
    ])->assertSessionHasErrors(['completion_policy']);

    $service = app(AwarenessProgramService::class);
    $serverNow = CarbonImmutable::parse(DB::scalar('SELECT CURRENT_TIMESTAMP'));
    $program = $service->create($fixture['admin'], [
        ...$payload,
        'completion_policy' => 'require_fresh_completion',
        'start_at' => $serverNow->addSeconds(3),
        'due_at' => $serverNow->addDay(),
    ], [$fixture['course']->id]);
    $scheduled = $service->schedule($fixture['admin'], $program);
    usleep(3_100_000);
    $active = $service->reconcile($fixture['admin'], $scheduled->refresh());

    $foreignAdmin = User::factory()->tenantAdmin()->create();
    $this->actingAs($fixture['learner'])->post(route('tenant.awareness-programs.complete', $active))->assertForbidden();
    $this->actingAs($foreignAdmin)->post(route('tenant.awareness-programs.complete', $active))->assertNotFound();
    $this->actingAs($fixture['admin'])->post(route('tenant.awareness-programs.complete', $active), [
        'completed_by' => $foreignAdmin->id,
    ])->assertSessionHasErrors(['completed_by']);
    $this->actingAs($fixture['admin'])->post(route('tenant.awareness-programs.complete', $active))->assertRedirect();

    expect($active->fresh()->status->value)->toBe('completed')
        ->and($active->fresh()->completion_policy->value)->toBe('require_fresh_completion');
});

test('Program endpoints reject mass assignment wrong roles inactive actors and foreign tenant access', function () {
    $fixture = awarenessProgramHttpFixture();
    $payload = awarenessProgramHttpPayload($fixture);
    $spoofed = [...$payload, 'tenant_id' => Tenant::factory()->create()->id, 'course_version_id' => $fixture['version']->id, 'status' => 'active'];
    $this->actingAs($fixture['admin'])->post(route('tenant.awareness-programs.store'), $spoofed)
        ->assertSessionHasErrors(['tenant_id', 'course_version_id', 'status']);

    $this->actingAs($fixture['admin'])->post(route('tenant.awareness-programs.store'), $payload)->assertRedirect();
    $program = AwarenessProgram::where('tenant_id', $fixture['tenant']->id)->sole();
    $foreignAdmin = User::factory()->tenantAdmin()->create();
    $inactive = User::factory()->tenantAdmin()->create(['tenant_id' => $fixture['tenant']->id, 'is_active' => false]);

    $this->actingAs($fixture['learner'])->get(route('tenant.awareness-programs.index'))->assertForbidden();
    $this->actingAs($fixture['platform'])->get(route('tenant.awareness-programs.index'))->assertForbidden();
    $this->actingAs($inactive)->get(route('tenant.awareness-programs.index'))->assertForbidden();
    $this->actingAs($foreignAdmin)->get(route('tenant.awareness-programs.show', $program))->assertNotFound();
    $this->actingAs($foreignAdmin)->post(route('tenant.awareness-programs.cancel', $program), ['cancellation_reason' => 'Tidak sah'])->assertNotFound();
});

test('Schedule validation returns safe Indonesian errors without accepting authoritative version input', function () {
    $fixture = awarenessProgramHttpFixture();
    $payload = awarenessProgramHttpPayload($fixture);
    $this->actingAs($fixture['admin'])->post(route('tenant.awareness-programs.store'), [...$payload, 'course_ids' => []])->assertRedirect();
    $program = AwarenessProgram::where('tenant_id', $fixture['tenant']->id)->sole();

    $this->actingAs($fixture['admin'])->post(route('tenant.awareness-programs.schedule', $program), ['course_version_id' => $fixture['version']->id])
        ->assertSessionHasErrors(['course_version_id']);
    $this->actingAs($fixture['admin'])->post(route('tenant.awareness-programs.schedule', $program))
        ->assertSessionHasErrors(['course_ids']);
});

test('Program authoring UI contract includes wizard states accessibility and no participant assignment claim', function () {
    $form = file_get_contents(resource_path('js/Components/AwarenessProgramForm.vue'));
    $index = file_get_contents(resource_path('js/Pages/Tenant/AwarenessPrograms/Index.vue'));
    $show = file_get_contents(resource_path('js/Pages/Tenant/AwarenessPrograms/Show.vue'));

    expect($form)->toContain("['Detail', 'Target', 'Course', 'Jadwal', 'Tinjau']", 'Siapa yang harus mengikuti pelatihan ini?', 'require_fresh_completion', 'Kebijakan penyelesaian', 'focus-visible', 'prefers-reduced-motion', 'form.processing')
        ->and($index)->toContain('skeleton', 'EmptyState', 'loadError', 'font-display')
        ->and($show)->toContain('Konfigurasi dan cohort terkunci', 'Participant, resolusi assignment, konfigurasi, dan riwayat tetap dipertahankan', 'Ringkasan aktivasi', 'Selesaikan Awareness Program?', 'completion_summary', 'ConfirmationDialog')
        ->and($form.$index.$show)->not->toContain('participant_ids', 'course_version_id');
});
