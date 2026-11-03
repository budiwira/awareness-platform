<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Tenant;
use App\Models\User;
use Tests\Concerns\RefreshDatabaseSafely;
use Tests\TestCase;

class PublicLandingTest extends TestCase
{
    use RefreshDatabaseSafely;

    public function test_guest_can_access_landing_page(): void
    {
        $response = $this->get('/');

        $response->assertStatus(200);
        $response->assertInertia(fn ($page) => $page
            ->component('Public/Landing')
            ->has('auth')
            ->where('auth.user', null)
        );
    }

    public function test_landing_page_renders_for_guest(): void
    {
        $response = $this->get('/');

        $response->assertStatus(200);
        $response->assertInertia(fn ($page) => $page
            ->component('Public/Landing')
        );
    }

    public function test_authenticated_user_can_access_landing_page(): void
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => UserRole::User,
        ]);

        $response = $this->actingAs($user)->get('/');

        $response->assertStatus(200);
        $response->assertInertia(fn ($page) => $page
            ->component('Public/Landing')
            ->has('auth')
            ->where('auth.user.id', $user->id)
            ->missing('auth.user.password')
            ->missing('auth.user.remember_token')
        );
    }

    public function test_login_route_still_accessible(): void
    {
        $response = $this->get('/login');

        $response->assertStatus(200);
    }

    public function test_free_trial_query_and_registration_use_the_existing_auth_page(): void
    {
        $this->get('/login?view=signup')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Auth/Login')
                ->where('canResetPassword', true)
            );

        $this->get('/register')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Auth/Login')
                ->where('initialView', 'signup')
            );
    }

    public function test_dashboard_route_redirects_by_role(): void
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => UserRole::User,
        ]);

        $response = $this->actingAs($user)->get('/dashboard');

        $response->assertStatus(302);
        $response->assertRedirect(route('user.dashboard'));
    }

    public function test_public_and_phishing_ui_contracts_keep_truthful_semantic_affordances(): void
    {
        $landing = file_get_contents(resource_path('js/Pages/Public/Landing.vue'));
        $styles = file_get_contents(resource_path('css/app.css'));
        $teaching = file_get_contents(resource_path('js/Pages/Public/PhishingTeaching.vue'));
        $locked = file_get_contents(resource_path('js/Pages/Shared/FeatureLocked.vue'));

        $this->assertStringContainsString('{{ primaryLabel }}', $landing);
        $this->assertStringContainsString("'/login?view=signup'", $landing);
        $this->assertStringContainsString('Cybersecurity Awareness &amp; Readiness Platform', $landing);
        $this->assertStringContainsString('Security by Design', $landing);
        $this->assertStringContainsString('Private Media Authorization', $landing);
        $this->assertStringContainsString('Assessment & CTF Integrity', $landing);
        $this->assertStringNotContainsString('Contact Admin', $landing);
        $this->assertStringNotContainsString('Start Free Trial', $landing);
        $this->assertStringNotContainsString('Training Module', $landing);
        $this->assertStringNotContainsString('Learning Gain', $landing);
        $this->assertStringNotContainsString('Security Labs', $landing);
        $this->assertStringNotContainsString('without overstating product maturity', $landing);
        $this->assertStringNotContainsString('without unapproved public prices', $landing);
        $this->assertStringContainsString('Deliver structured learning, practical readiness, and measurable evidence through one secure platform.', $landing);
        $this->assertStringContainsString("Choose the capability focus that best supports your organization's security awareness and readiness goals.", $landing);
        $this->assertStringNotContainsString('class="socials"', $landing);
        $this->assertStringContainsString('Platform Admin, Tenant Admin, and Learner', $landing);
        $this->assertStringContainsString('PostgreSQL Row-Level Security', $landing);
        $this->assertStringContainsString('<header class="section-heading centered"><span class="section-kicker">Process</span><h2>How It Works</h2><p>Build awareness and readiness in four clear steps.</p></header><ol class="process-grid">', $landing);
        $this->assertStringContainsString('--public-button-primary: var(--action-primary);', $styles);
        $this->assertStringContainsString('--public-button-primary-text: var(--action-primary-text);', $styles);

        $this->assertStringContainsString('background:var(--danger-bg)', $teaching);
        $this->assertStringContainsString('color:var(--ok)', $teaching);
        $this->assertStringNotContainsString('bg-red-', $teaching);
        $this->assertStringNotContainsString('text-green-', $teaching);

        $this->assertStringContainsString("title || feature || 'Fitur Tidak Tersedia'", $locked);
        $this->assertStringContainsString('class="btn btn-primary min-w-56"', $locked);
        $this->assertStringNotContainsString('bg-blue-', $locked);
    }

    public function test_official_brand_asset_is_shared_across_public_auth_and_authenticated_shells(): void
    {
        $logo = file_get_contents(resource_path('js/Components/ApplicationLogo.vue'));
        $landing = file_get_contents(resource_path('js/Pages/Public/Landing.vue'));
        $login = file_get_contents(resource_path('js/Pages/Auth/Login.vue'));
        $guestLayout = file_get_contents(resource_path('js/Layouts/GuestLayout.vue'));
        $appLayout = file_get_contents(resource_path('js/Layouts/AppLayout.vue'));

        $this->assertFileExists(resource_path('images/brand/securaware-official-logo.png'));
        $this->assertStringContainsString('securaware-official-logo.png', $logo);
        $this->assertStringContainsString('width="1112"', $logo);
        $this->assertStringContainsString('height="162"', $logo);

        foreach ([$landing, $login, $guestLayout, $appLayout] as $surface) {
            $this->assertStringContainsString('ApplicationLogo', $surface);
        }

        $retiredRepresentations = $landing.$login.$guestLayout.$appLayout;
        $this->assertStringNotContainsString('imgSixtyFastTechLogo.svg', $retiredRepresentations);
        $this->assertStringNotContainsString('imgUimand.svg', $retiredRepresentations);
        $this->assertStringNotContainsString('>SA<', $retiredRepresentations);
    }

    public function test_browser_branding_uses_securaware_title_and_official_asset(): void
    {
        $blade = file_get_contents(resource_path('views/app.blade.php'));
        $bootstrap = file_get_contents(resource_path('js/app.js'));

        $this->assertStringContainsString('<title inertia>SecurAware</title>', $blade);
        $this->assertStringContainsString('securaware-official-logo.png', $blade);
        $this->assertStringContainsString("const appName = 'SecurAware'", $bootstrap);
        $this->assertStringNotContainsString("'Laravel'", $bootstrap);
    }
}
