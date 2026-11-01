<?php

use App\Enums\CtfEventMode;
use App\Enums\CtfEventStatus;
use App\Enums\UserRole;
use App\Models\CtfEvent;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\CtfDemoSeeder;
use Illuminate\Support\Facades\DB;

test('demo seeder publishes a curated CTF catalog and one pinned individual Event idempotently', function () {
    $owner = DB::connection('pgsql_owner');
    $tenant = Tenant::factory()->make(['name' => 'Acme Corporation', 'slug' => 'acme']);
    $tenant->setConnection('pgsql_owner');
    $tenant->save();
    $package = Package::on('pgsql_owner')->create([
        'name' => 'CTF Demo Enterprise',
        'slug' => 'ctf-demo-enterprise-'.uniqid(),
        'price_monthly' => 0,
        'max_users' => 20,
        'features' => ['ctf'],
        'includes_all_modules' => true,
        'is_active' => true,
    ]);
    $platform = User::factory()->superAdmin()->make(['email' => 'superadmin@platform.local']);
    $platform->setConnection('pgsql_owner');
    $platform->save();
    $admin = User::factory()->make([
        'tenant_id' => $tenant->id,
        'role' => UserRole::TenantAdmin,
        'email' => 'admin@acme.local',
        'is_active' => true,
    ]);
    $admin->setConnection('pgsql_owner');
    $admin->save();
    $learners = collect(range(1, 3))->map(function (int $number) use ($tenant): User {
        $learner = User::factory()->make([
            'tenant_id' => $tenant->id,
            'role' => UserRole::User,
            'email' => "ctf-demo-learner-{$number}@acme.local",
            'is_active' => true,
        ]);
        $learner->setConnection('pgsql_owner');
        $learner->save();

        return $learner;
    });
    $subscription = Subscription::on('pgsql_owner')->create([
        'tenant_id' => $tenant->id,
        'package_id' => $package->id,
        'kind' => 'standard',
        'status' => 'active',
        'started_at' => now()->subDay(),
    ]);

    try {
        DB::statement("SELECT set_config('app.role', 'super_admin', false)");
        app(CtfDemoSeeder::class)->run();

        $challenges = $owner->table('ctf_challenges')
            ->where('title', 'like', 'SecurAware Demo — %')
            ->orderBy('title')
            ->get(['id', 'title', 'category', 'current_published_version_id']);
        $challengeIds = $challenges->pluck('id');
        $versionIds = $challenges->pluck('current_published_version_id');
        $event = CtfEvent::query()->where('title', 'SecurAware Security Challenge')->firstOrFail();
        $bindings = DB::table('ctf_event_challenges')
            ->where('event_id', $event->id)
            ->orderBy('position')
            ->get(['challenge_id', 'challenge_version_id', 'points_snapshot']);

        expect($challenges)->toHaveCount(5)
            ->and($challenges->pluck('category')->sort()->values()->all())->toBe([
                'basic_cryptography', 'forensics', 'log_analysis', 'osint', 'web_security',
            ])->and($owner->table('ctf_challenge_versions')->whereIn('id', $versionIds)->where('state', 'published')->count())->toBe(5)
            ->and($owner->table('ctf_challenge_version_verifiers')->whereIn('challenge_version_id', $versionIds)->where('verifier_algorithm', 'hmac-sha256')->count())->toBe(5)
            ->and($event->mode)->toBe(CtfEventMode::Individual)
            ->and($event->status)->toBe(CtfEventStatus::Scheduled)
            ->and($bindings)->toHaveCount(3)
            ->and(DB::table('ctf_event_participants')->where('event_id', $event->id)->count())->toBe(3);

        foreach ($bindings as $binding) {
            $challenge = $challenges->firstWhere('id', $binding->challenge_id);
            $version = $owner->table('ctf_challenge_versions')->where('id', $binding->challenge_version_id)->firstOrFail();
            expect((int) $binding->challenge_version_id)->toBe((int) $challenge->current_published_version_id)
                ->and((int) $binding->points_snapshot)->toBe((int) $version->points);
        }

        $encodedContent = json_encode([
            $owner->table('ctf_challenge_versions')->whereIn('id', $versionIds)->get(['title', 'description', 'category']),
            $owner->table('ctf_challenge_version_hints')->whereIn('challenge_version_id', $versionIds)->get(['title', 'body_html']),
            $owner->table('ctf_challenge_version_reviews')->whereIn('challenge_version_id', $versionIds)->get([
                'solution_explanation_html', 'security_concept_html', 'common_mistakes_html', 'remediation_html',
            ]),
        ], JSON_THROW_ON_ERROR);
        expect($encodedContent)->not->toContain('SECURAWARE{');

        $before = [
            'challenge_ids' => $challengeIds->all(),
            'version_ids' => $versionIds->all(),
            'event_id' => $event->id,
            'binding_count' => $bindings->count(),
            'participant_count' => DB::table('ctf_event_participants')->where('event_id', $event->id)->count(),
        ];

        app(CtfDemoSeeder::class)->run();

        expect($owner->table('ctf_challenges')->where('title', 'like', 'SecurAware Demo — %')->orderBy('title')->pluck('id')->all())
            ->toBe($before['challenge_ids'])
            ->and($owner->table('ctf_challenges')->whereIn('id', $before['challenge_ids'])->orderBy('title')->pluck('current_published_version_id')->all())
            ->toBe($before['version_ids'])
            ->and((int) CtfEvent::query()->where('title', 'SecurAware Security Challenge')->value('id'))->toBe($before['event_id'])
            ->and(DB::table('ctf_event_challenges')->where('event_id', $event->id)->count())->toBe($before['binding_count'])
            ->and(DB::table('ctf_event_participants')->where('event_id', $event->id)->count())->toBe($before['participant_count']);
    } finally {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        $challengeIds = $owner->table('ctf_challenges')->where('title', 'like', 'SecurAware Demo — %')->pluck('id');
        $versionIds = $owner->table('ctf_challenge_versions')->whereIn('challenge_id', $challengeIds)->pluck('id');
        $owner->statement('ALTER TABLE ctf_challenge_versions DISABLE TRIGGER ctf_challenge_versions_immutable');
        $owner->statement('ALTER TABLE ctf_challenge_version_hints DISABLE TRIGGER ctf_version_hints_draft_only');
        $owner->statement('ALTER TABLE ctf_challenge_version_reviews DISABLE TRIGGER ctf_version_reviews_draft_only');
        try {
            $owner->table('ctf_challenge_version_reviews')->whereIn('challenge_version_id', $versionIds)->delete();
            $owner->table('ctf_challenge_version_hints')->whereIn('challenge_version_id', $versionIds)->delete();
            $owner->table('ctf_challenge_version_verifiers')->whereIn('challenge_version_id', $versionIds)->delete();
            $owner->table('ctf_challenges')->whereIn('id', $challengeIds)->update(['current_published_version_id' => null]);
            $owner->table('ctf_challenge_versions')->whereIn('id', $versionIds)->delete();
            $owner->table('audit_logs')->whereIn('subject_id', $challengeIds->map(fn ($id): string => (string) $id))->delete();
            $owner->table('ctf_challenges')->whereIn('id', $challengeIds)->delete();
        } finally {
            $owner->statement('ALTER TABLE ctf_challenge_version_reviews ENABLE TRIGGER ctf_version_reviews_draft_only');
            $owner->statement('ALTER TABLE ctf_challenge_version_hints ENABLE TRIGGER ctf_version_hints_draft_only');
            $owner->statement('ALTER TABLE ctf_challenge_versions ENABLE TRIGGER ctf_challenge_versions_immutable');
        }
        Subscription::on('pgsql_owner')->whereKey($subscription->id)->delete();
        User::on('pgsql_owner')->whereIn('id', [$platform->id, $admin->id, ...$learners->pluck('id')])->forceDelete();
        Package::on('pgsql_owner')->whereKey($package->id)->delete();
        Tenant::on('pgsql_owner')->whereKey($tenant->id)->delete();
    }
});
