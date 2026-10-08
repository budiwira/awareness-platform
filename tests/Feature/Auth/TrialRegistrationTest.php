<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TrialAuditLogger;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;

function trialRegistrationPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Rina Admin',
        'email' => 'RINA@EXAMPLE.TEST',
        'password' => 'Secure-password-123',
        'password_confirmation' => 'Secure-password-123',
    ], $overrides);
}

test('guest can open the trial registration form', function () {
    $this->get('/register')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Auth/Login')
            ->where('initialView', 'signup')
        );
});

test('valid signup atomically provisions a dedicated pending trial and authenticates its admin', function () {
    Notification::fake();
    Event::fake([Registered::class]);

    $response = $this->post('/register', trialRegistrationPayload([
        'tenant_id' => (string) str()->uuid(),
        'role' => 'super_admin',
        'package_id' => 999999,
        'kind' => 'standard',
        'status' => 'active',
        'duration' => 999,
        'features' => ['platform_admin'],
        'slug' => 'request-controlled',
        'ends_at' => now()->addYears(5),
    ]));

    $response->assertRedirect(route('verification.notice'));

    $user = User::where('email', 'rina@example.test')->sole();
    $tenant = Tenant::findOrFail($user->tenant_id);
    $subscription = Subscription::where('tenant_id', $tenant->id)->sole();
    $audit = AuditLog::where('tenant_id', $tenant->id)->where('action', 'trial.provisioned')->sole();

    $this->assertAuthenticatedAs($user);
    Event::assertDispatched(Registered::class, fn (Registered $event) => $event->user->is($user));
    expect($user->role)->toBe(UserRole::TenantAdmin)
        ->and($user->is_active)->toBeTrue()
        ->and($user->email_verified_at)->toBeNull()
        ->and(Hash::check('Secure-password-123', $user->password))->toBeTrue()
        ->and($tenant->name)->toBe('SecurAware Workspace')
        ->and($tenant->slug)->toStartWith('workspace-')
        ->and($tenant->onboarding_completed_at)->toBeNull()
        ->and($tenant->slug)->not->toBe('request-controlled')
        ->and($subscription->package->slug)->toBe('trial')
        ->and($subscription->kind)->toBe('trial')
        ->and($subscription->status)->toBe('pending_verification')
        ->and($subscription->started_at)->toBeNull()
        ->and($subscription->ends_at)->toBeNull()
        ->and($audit->actor_user_id)->toBeNull();
});

test('duplicate email is normalized and leaves no orphan workspace', function () {
    User::factory()->create(['email' => 'taken@example.test']);
    $tenantCount = Tenant::count();

    $this->from('/register')->post('/register', trialRegistrationPayload([
        'email' => '  TAKEN@EXAMPLE.TEST ',
    ]))->assertRedirect('/register')->assertSessionHasErrors('email');

    expect(Tenant::count())->toBe($tenantCount)
        ->and(Subscription::where('kind', 'trial')->count())->toBe(0)
        ->and(AuditLog::where('action', 'trial.provisioned')->count())->toBe(0);
});

test('missing or inactive trial package and invalid duration fail without partial rows', function (string $mode) {
    $trial = Package::where('slug', 'trial')->sole();

    match ($mode) {
        'missing' => $trial->delete(),
        'inactive' => $trial->update(['is_active' => false]),
        'duration' => config(['securaware.trial.duration_days' => 0]),
    };

    $this->post('/register', trialRegistrationPayload(['email' => $mode.'@example.test']))
        ->assertSessionHasErrors('email');

    expect(User::where('email', $mode.'@example.test')->exists())->toBeFalse()
        ->and(Subscription::where('kind', 'trial')->exists())->toBeFalse()
        ->and(AuditLog::where('action', 'trial.provisioned')->exists())->toBeFalse();
})->with(['missing', 'inactive', 'duration']);

test('audit failure rolls back workspace user and subscription together', function () {
    $this->withoutExceptionHandling();
    $logger = Mockery::mock(TrialAuditLogger::class);
    $logger->shouldReceive('provisioned')->once()->andThrow(new RuntimeException('audit unavailable'));
    $this->app->instance(TrialAuditLogger::class, $logger);

    expect(fn () => $this->post('/register', trialRegistrationPayload(['email' => 'audit-failure@example.test'])))
        ->toThrow(RuntimeException::class, 'audit unavailable');

    expect(User::where('email', 'audit-failure@example.test')->exists())->toBeFalse()
        ->and(Subscription::where('kind', 'trial')->exists())->toBeFalse()
        ->and(Tenant::where('name', 'SecurAware Workspace')->exists())->toBeFalse();
});

test('unverified trial registrant is restricted while historical unverified users remain unchanged', function () {
    Notification::fake();
    $this->post('/register', trialRegistrationPayload());
    $trialUser = User::where('email', 'rina@example.test')->sole();

    $this->actingAs($trialUser)->get('/dashboard')->assertRedirect(route('verification.notice'));
    $this->actingAs($trialUser)->get('/tenant/billing')->assertRedirect(route('verification.notice'));
    $this->actingAs($trialUser)->get('/verify-email')->assertOk();

    $historical = User::factory()->tenantAdmin()->unverified()->create();
    $this->actingAs($historical)->get('/dashboard')->assertRedirect(route('tenant.dashboard'));
});

test('valid email verification activates trial once at the configured duration', function () {
    Notification::fake();
    Carbon::setTestNow('2026-10-08 09:00:00');
    config(['securaware.trial.duration_days' => 14]);
    $this->post('/register', trialRegistrationPayload());
    $user = User::where('email', 'rina@example.test')->sole();

    $verificationUrl = URL::temporarySignedRoute(
        'verification.verify',
        now()->addHour(),
        ['id' => $user->id, 'hash' => sha1($user->email)],
    );

    $this->actingAs($user)->get($verificationUrl)->assertRedirect(route('trial.onboarding.show'));
    $subscription = Subscription::where('tenant_id', $user->tenant_id)->sole();
    $originalEnd = $subscription->ends_at;

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue()
        ->and($subscription->status)->toBe('active')
        ->and($subscription->started_at?->equalTo(now()))->toBeTrue()
        ->and($subscription->ends_at?->equalTo(now()->addDays(14)))->toBeTrue()
        ->and(AuditLog::where('tenant_id', $user->tenant_id)->where('action', 'trial.activated')->count())->toBe(1);

    $this->actingAs($user)->get(route('trial.onboarding.show'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Tenant/TrialOnboarding')
            ->where('organizationName', '')
        );

    Carbon::setTestNow('2026-10-09 09:00:00');
    $this->actingAs($user)->get($verificationUrl);

    expect($subscription->fresh()->ends_at?->equalTo($originalEnd))->toBeTrue()
        ->and(AuditLog::where('tenant_id', $user->tenant_id)->where('action', 'trial.activated')->count())->toBe(1);
});

test('invalid verification link does not activate trial and resend remains available', function () {
    Notification::fake();
    $this->post('/register', trialRegistrationPayload());
    $user = User::where('email', 'rina@example.test')->sole();

    $invalidUrl = URL::temporarySignedRoute(
        'verification.verify',
        now()->addHour(),
        ['id' => $user->id, 'hash' => sha1('wrong@example.test')],
    );

    $this->actingAs($user)->get($invalidUrl)->assertForbidden();
    expect(Subscription::where('tenant_id', $user->tenant_id)->value('status'))->toBe('pending_verification');

    $this->actingAs($user)->post('/email/verification-notification')
        ->assertSessionHas('status', 'verification-link-sent');
});

test('registration throttle shares a configurable normalized email key', function () {
    config([
        'securaware.trial.registration_limits.email_per_hour' => 3,
        'securaware.trial.registration_limits.ip_per_hour' => 20,
    ]);

    foreach (['LIMIT@EXAMPLE.TEST', 'limit@example.test', ' Limit@Example.Test '] as $email) {
        $this->from('/register')->post('/register', ['email' => $email])
            ->assertRedirect('/register');
    }

    $this->from('/register')->post('/register', ['email' => 'limit@example.test'])
        ->assertRedirect('/register')
        ->assertSessionHasErrors([
            'email' => 'Terlalu banyak percobaan pendaftaran. Silakan coba lagi nanti.',
        ]);
});
