<?php

use App\Models\Package;
use App\Models\PhishingCampaign;
use App\Models\PhishingTarget;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Scoring\AwarenessScore;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    DB::statement("SELECT set_config('app.role', 'super_admin', false)");
});

test('user tanpa kampanye phishing tidak mendapat readiness credit', function () {
    $tenant = Tenant::factory()->create();
    $user = User::factory()->create(['tenant_id' => $tenant->id]);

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

    $scorer = new AwarenessScore;
    $result = $scorer->compute(
        collect(),
        collect(),
        collect(),
        collect(),
        collect(),
        0,
        ['training', 'phishing'],
        collect() // No phishing targets
    );

    $phishingBreakdown = collect($result['breakdown'])->firstWhere('key', 'phishing_awareness');
    expect($phishingBreakdown)->not->toBeNull();
    expect($phishingBreakdown['score'])->toBe(0);
    expect($phishingBreakdown['locked'])->toBe(false);
    expect($phishingBreakdown['evaluated'])->toBe(false);
    expect($result['status'])->toBe('unassessed');
});

test('user dengan validated click mendapat assessed negative evidence tanpa readiness credit', function () {
    $tenant = Tenant::factory()->create();
    $user = User::factory()->create(['tenant_id' => $tenant->id]);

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

    $campaign = PhishingCampaign::create([
        'tenant_id' => $tenant->id,
        'title' => 'Test Campaign',
        'sender_name' => 'IT',
        'subject' => 'Test',
        'body_template' => 'Link: {{link}}',
        'status' => 'sent',
        'created_by' => $user->id,
    ]);

    PhishingTarget::create([
        'campaign_id' => $campaign->id,
        'user_id' => $user->id,
        'token' => bin2hex(random_bytes(32)),
        'status' => 'clicked',
        'clicked_at' => now(),
    ]);

    $targets = PhishingTarget::where('user_id', $user->id)->get();

    $scorer = new AwarenessScore;
    $result = $scorer->compute(
        collect(),
        collect(),
        collect(),
        collect(),
        collect(),
        0,
        ['training', 'phishing'],
        $targets
    );

    $phishingBreakdown = collect($result['breakdown'])->firstWhere('key', 'phishing_awareness');
    expect($phishingBreakdown['score'])->toBe(0);
    expect($phishingBreakdown['evaluated'])->toBe(true);
    expect($result['status'])->toBe('assessed');
    expect($result['overall'])->toBe(0);
});

test('tenant tanpa fitur phishing tidak punya sinyal phishing dan bobot renormalisasi', function () {
    $tenant = Tenant::factory()->create();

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

    $scorer = new AwarenessScore;
    $result = $scorer->compute(
        collect(),
        collect(),
        collect(),
        collect(),
        collect(),
        0,
        ['training'], // No phishing
        collect()
    );

    $phishingBreakdown = collect($result['breakdown'])->firstWhere('key', 'phishing_awareness');
    expect($phishingBreakdown['locked'])->toBe(true);
    expect($phishingBreakdown['note'])->toBe('Tidak termasuk dalam Package');

    // Bobot training sinyal harus naik karena renormalisasi
    $completionBreakdown = collect($result['breakdown'])->firstWhere('key', 'completion');
    expect($completionBreakdown['weight'])->toBeGreaterThan(20); // Original 20%, now renormalized
});

test('sent targets do not dilute validated phishing click evidence into positive credit', function () {
    $tenant = Tenant::factory()->create();
    $user = User::factory()->create(['tenant_id' => $tenant->id]);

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

    $campaign = PhishingCampaign::create([
        'tenant_id' => $tenant->id,
        'title' => 'Test Campaign',
        'sender_name' => 'IT',
        'subject' => 'Test',
        'body_template' => 'Link: {{link}}',
        'status' => 'sent',
        'created_by' => $user->id,
    ]);

    // 2 clicked, 2 sent
    PhishingTarget::create(['campaign_id' => $campaign->id, 'user_id' => $user->id, 'token' => bin2hex(random_bytes(32)), 'status' => 'clicked', 'clicked_at' => now()]);
    PhishingTarget::create(['campaign_id' => $campaign->id, 'user_id' => $user->id, 'token' => bin2hex(random_bytes(32)), 'status' => 'clicked', 'clicked_at' => now()]);
    PhishingTarget::create(['campaign_id' => $campaign->id, 'user_id' => $user->id, 'token' => bin2hex(random_bytes(32)), 'status' => 'sent']);
    PhishingTarget::create(['campaign_id' => $campaign->id, 'user_id' => $user->id, 'token' => bin2hex(random_bytes(32)), 'status' => 'sent']);

    $targets = PhishingTarget::where('user_id', $user->id)->get();

    $scorer = new AwarenessScore;
    $result = $scorer->compute(
        collect(),
        collect(),
        collect(),
        collect(),
        collect(),
        0,
        ['training', 'phishing'],
        $targets
    );

    $phishingBreakdown = collect($result['breakdown'])->firstWhere('key', 'phishing_awareness');
    expect($phishingBreakdown['score'])->toBe(0);
    expect($phishingBreakdown['evaluated'])->toBe(true);
    expect($result['status'])->toBe('assessed');
});
