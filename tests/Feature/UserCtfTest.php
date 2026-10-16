<?php

use App\Models\CtfChallenge;
use App\Models\CtfSolve;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

$GLOBALS['ctf_committed_fixtures'] = [];

afterEach(function (): void {
    $runtime = DB::connection();
    while ($runtime->transactionLevel() > 0) {
        $runtime->rollBack();
    }

    $owner = DB::connection('pgsql_owner');

    foreach (array_reverse($GLOBALS['ctf_committed_fixtures']) as $fixture) {
        [$tenant, $user, $challenge, $package, $subscription] = $fixture;
        $owner->statement('ALTER TABLE ctf_solves DISABLE TRIGGER ctf_solves_immutable');
        $owner->statement('ALTER TABLE ctf_challenge_versions DISABLE TRIGGER ctf_challenge_versions_immutable');
        try {
            $owner->table('ctf_solves')->where('user_id', $user->id)->delete();
            $versionIds = $owner->table('ctf_challenge_versions')->where('challenge_id', $challenge->id)->pluck('id');
            $owner->table('ctf_challenge_version_verifiers')->whereIn('challenge_version_id', $versionIds)->delete();
            $owner->table('ctf_challenges')->where('id', $challenge->id)->update(['current_published_version_id' => null]);
            $owner->table('ctf_challenge_versions')->whereIn('id', $versionIds)->delete();
        } finally {
            $owner->statement('ALTER TABLE ctf_challenge_versions ENABLE TRIGGER ctf_challenge_versions_immutable');
            $owner->statement('ALTER TABLE ctf_solves ENABLE TRIGGER ctf_solves_immutable');
        }
        CtfChallenge::on('pgsql_owner')->whereKey($challenge->id)->delete();
        Subscription::on('pgsql_owner')->whereKey($subscription->id)->delete();
        Package::on('pgsql_owner')->whereKey($package->id)->delete();
        User::on('pgsql_owner')->whereKey($user->id)->forceDelete();
        Tenant::on('pgsql_owner')->whereKey($tenant->id)->delete();
    }

    $GLOBALS['ctf_committed_fixtures'] = [];
});

function makeCtfFixture(): array
{
    $tenant = Tenant::factory()->make();
    $tenant->setConnection('pgsql_owner');
    $tenant->save();
    $Package = Package::on('pgsql_owner')->create([
        'name' => 'Ent-'.uniqid(),
        'slug' => 'ent-'.uniqid(),
        'price_monthly' => 100,
        'max_users' => 100,
        'features' => ['ctf'],
        'includes_all_modules' => false,
        'is_active' => true,
    ]);
    $subscription = Subscription::on('pgsql_owner')->create([
        'tenant_id' => $tenant->id,
        'package_id' => $Package->id,
        'status' => 'active',
        'started_at' => now(),
    ]);
    $user = User::factory()->make(['tenant_id' => $tenant->id]);
    $user->setConnection('pgsql_owner');
    $user->save();

    $challenge = CtfChallenge::on('pgsql_owner')->create([
        'title' => 'Email Misterius',
        'category' => 'phishing',
        'difficulty' => 'beginner',
        'points' => 100,
        'flag' => 'FLAG{jangan_klik_link}',
        'is_active' => true,
    ]);
    $versionId = DB::connection('pgsql_owner')->table('ctf_challenge_versions')->insertGetId([
        'challenge_id' => $challenge->id,
        'version_number' => 1,
        'state' => 'published',
        'title' => $challenge->title,
        'description' => $challenge->description,
        'category' => $challenge->category,
        'difficulty' => $challenge->difficulty,
        'points' => $challenge->points,
        'hint' => $challenge->hint,
        'provenance' => 'legacy_snapshot',
        'published_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::connection('pgsql_owner')->statement(<<<'SQL'
        INSERT INTO ctf_challenge_version_verifiers
            (challenge_version_id, verifier_algorithm, normalization_version, verification_key_version, verifier, requires_rekey, created_at, updated_at)
        VALUES (?, 'legacy-bcrypt', 'legacy-trim-casefold-v1', NULL, convert_to(?, 'UTF8'), true, now(), now())
        SQL, [$versionId, $challenge->flag_hash]);
    DB::connection('pgsql_owner')->table('ctf_challenges')->where('id', $challenge->id)->update([
        'current_published_version_id' => $versionId,
    ]);
    $challenge->refresh();

    $GLOBALS['ctf_committed_fixtures'][] = [$tenant, $user, $challenge, $Package, $subscription];

    return [$user, $challenge];
}

test('challenge payload never contains flag', function () {
    [$user, $challenge] = makeCtfFixture();

    $this->actingAs($user)
        ->get(route('user.ctf.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('User/Ctf/Index')
            ->has('challenges', 1, fn (Assert $c) => $c->missing('flag')->missing('flag_hash')->etc())
        );
});

test('correct flag creates solve with points and audit', function () {
    [$user, $challenge] = makeCtfFixture();

    $this->actingAs($user)
        ->post(route('user.ctf.submit', $challenge), ['flag' => 'FLAG{jangan_klik_link}'])
        ->assertRedirect(route('user.ctf.index'));

    $this->assertDatabaseHas('ctf_solves', [
        'user_id' => $user->id,
        'challenge_id' => $challenge->id,
        'points' => 100,
        'tenant_id' => $user->tenant_id,
    ]);
    $this->assertDatabaseHas('audit_logs', ['action' => 'ctf.solved']);
});

test('flag comparison is trimmed and case-insensitive', function () {
    [$user, $challenge] = makeCtfFixture();

    $this->actingAs($user)
        ->post(route('user.ctf.submit', $challenge), ['flag' => '  flag{JANGAN_KLIK_LINK} '])
        ->assertRedirect(route('user.ctf.index'));

    $this->assertDatabaseHas('ctf_solves', ['user_id' => $user->id]);
});

test('wrong flag creates no solve and logs failed attempt', function () {
    [$user, $challenge] = makeCtfFixture();

    $this->actingAs($user)
        ->post(route('user.ctf.submit', $challenge), ['flag' => 'FLAG{salah}'])
        ->assertSessionHasErrors('flag');

    $this->assertDatabaseMissing('ctf_solves', ['user_id' => $user->id]);
    $this->assertDatabaseHas('audit_logs', ['action' => 'ctf.failed_attempt']);
});

test('duplicate solve is prevented', function () {
    [$user, $challenge] = makeCtfFixture();

    CtfSolve::on('pgsql_owner')->create([
        'user_id' => $user->id,
        'tenant_id' => $user->tenant_id,
        'challenge_id' => $challenge->id,
        'points' => 100,
        'solved_at' => now(),
    ]);

    $this->actingAs($user)
        ->post(route('user.ctf.submit', $challenge), ['flag' => 'FLAG{jangan_klik_link}'])
        ->assertRedirect(route('user.ctf.index'));

    $this->assertEquals(1, CtfSolve::where('user_id', $user->id)->count());
});
