<?php

use App\Models\Tenant;
use App\Models\User;
use App\Services\CtfAuthoringService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\Process\Process;

$GLOBALS['platform_ctf_user_ids'] = [];
$GLOBALS['platform_ctf_tenant_ids'] = [];

afterEach(function (): void {
    while (DB::connection()->transactionLevel() > 0) {
        DB::connection()->rollBack();
    }
    $owner = DB::connection('pgsql_owner');
    $challengeIds = $owner->table('ctf_challenges')->whereIn('created_by', $GLOBALS['platform_ctf_user_ids'])->pluck('id');
    $versionIds = $owner->table('ctf_challenge_versions')->whereIn('challenge_id', $challengeIds)->pluck('id');
    $owner->statement('ALTER TABLE ctf_challenge_versions DISABLE TRIGGER ctf_challenge_versions_immutable');
    $owner->statement('ALTER TABLE ctf_attempts DISABLE TRIGGER ctf_attempts_immutable');
    $owner->statement('ALTER TABLE ctf_solves DISABLE TRIGGER ctf_solves_immutable');
    try {
        $owner->table('ctf_solves')->whereIn('challenge_id', $challengeIds)->delete();
        $owner->table('ctf_attempts')->whereIn('challenge_version_id', $versionIds)->delete();
        $owner->table('ctf_challenge_version_verifiers')->whereIn('challenge_version_id', $versionIds)->delete();
        $owner->table('ctf_challenges')->whereIn('id', $challengeIds)->update(['current_published_version_id' => null]);
        $owner->table('ctf_challenge_versions')->whereIn('id', $versionIds)->delete();
        $owner->table('audit_logs')->whereIn('subject_id', $challengeIds->map(fn ($id) => (string) $id))->delete();
        $owner->table('ctf_challenges')->whereIn('id', $challengeIds)->delete();
    } finally {
        $owner->statement('ALTER TABLE ctf_solves ENABLE TRIGGER ctf_solves_immutable');
        $owner->statement('ALTER TABLE ctf_attempts ENABLE TRIGGER ctf_attempts_immutable');
        $owner->statement('ALTER TABLE ctf_challenge_versions ENABLE TRIGGER ctf_challenge_versions_immutable');
    }
    User::on('pgsql_owner')->whereIn('id', $GLOBALS['platform_ctf_user_ids'])->forceDelete();
    Tenant::on('pgsql_owner')->whereIn('id', $GLOBALS['platform_ctf_tenant_ids'])->delete();
    $GLOBALS['platform_ctf_user_ids'] = [];
    $GLOBALS['platform_ctf_tenant_ids'] = [];
});

function committedCtfUser(string $role): User
{
    if ($role === 'super_admin') {
        $user = User::factory()->superAdmin()->make();
    } else {
        $tenant = Tenant::factory()->make();
        $tenant->setConnection('pgsql_owner');
        $tenant->save();
        $GLOBALS['platform_ctf_tenant_ids'][] = $tenant->id;
        $user = User::factory()->make(['role' => $role, 'tenant_id' => $tenant->id]);
    }
    $user->setConnection('pgsql_owner');
    $user->save();
    $GLOBALS['platform_ctf_user_ids'][] = $user->id;

    return $user;
}

function ctfContent(array $overrides = []): array
{
    return [...[
        'title' => 'Jejak Phishing',
        'description' => 'Temukan indikator phishing pada artefak yang diberikan.',
        'category' => 'phishing',
        'difficulty' => 'beginner',
        'points' => 100,
        'hint' => 'Periksa domain pengirim.',
    ], ...$overrides];
}

test('platform admin creates stable challenge and authored draft v1 with canonical verifier', function () {
    $admin = committedCtfUser('super_admin');
    $rawFlag = 'FLAG{CTF-1D-CREATE-MARKER}';
    $response = $this->actingAs($admin)->post(route('platform.ctf.store'), ctfContent(['flag' => $rawFlag]));
    $owner = DB::connection('pgsql_owner');
    $challenge = $owner->table('ctf_challenges')->where('title', 'Jejak Phishing')->first();
    $version = $owner->table('ctf_challenge_versions')->where('challenge_id', $challenge->id)->first();
    $verifier = $owner->table('ctf_challenge_version_verifiers')->where('challenge_version_id', $version->id)->first();

    $response->assertRedirect(route('platform.ctf.edit', $challenge->id));
    expect($challenge->current_published_version_id)->toBeNull()
        ->and($challenge->lifecycle_state)->toBe('active')
        ->and($challenge->flag_hash)->toBeNull()
        ->and($version->version_number)->toBe(1)
        ->and($version->state)->toBe('draft')
        ->and($version->provenance)->toBe('authored')
        ->and($verifier->verifier_algorithm)->toBe('hmac-sha256')
        ->and($verifier->normalization_version)->toBe('ascii-trim-casefold-v1')
        ->and($verifier->verification_key_version)->toBe(1)
        ->and($verifier->requires_rekey)->toBeFalse()
        ->and($owner->table('audit_logs')->where('properties', 'like', "%{$rawFlag}%")->exists())->toBeFalse();
});

test('raw flag is never flashed or returned and invalid input does not leak it', function () {
    $admin = committedCtfUser('super_admin');
    $marker = 'FLAG{CTF-1D-SECRET-LEAK-MARKER}';
    Log::spy();
    $response = $this->from(route('platform.ctf.create'))->actingAs($admin)->post(route('platform.ctf.store'), ctfContent([
        'title' => '',
        'flag' => $marker,
    ]));

    $response->assertRedirect(route('platform.ctf.create'))->assertSessionHasErrors('title');
    expect(session()->getOldInput('flag'))->toBeNull()
        ->and(json_encode(session()->all(), JSON_THROW_ON_ERROR))->not->toContain($marker);
    Log::shouldNotHaveReceived('error');
});

test('draft editing replaces verifier without exposing verifier material', function () {
    $admin = committedCtfUser('super_admin');
    $authoring = app(CtfAuthoringService::class);
    $challenge = $authoring->create($admin, ctfContent(['flag' => 'FLAG{old}']));
    $owner = DB::connection('pgsql_owner');
    $draft = $owner->table('ctf_challenge_versions')->where('challenge_id', $challenge->id)->first();
    $before = $owner->table('ctf_challenge_version_verifiers')->where('challenge_version_id', $draft->id)->value('verifier');

    $this->actingAs($admin)->patch(route('platform.ctf.versions.update', [$challenge->id, $draft->id]), ctfContent([
        'title' => 'Jejak Phishing Diperbarui',
        'flag' => 'FLAG{new}',
    ]))->assertRedirect();

    $after = $owner->table('ctf_challenge_version_verifiers')->where('challenge_version_id', $draft->id)->value('verifier');
    expect($after)->not->toBe($before);
    $this->actingAs($admin)->get(route('platform.ctf.edit', $challenge->id))
        ->assertInertia(fn (Assert $page) => $page
            ->component('Platform/Ctf/Editor')
            ->where('challenge.draft.flag_configured', true)
            ->missing('challenge.draft.verifier')
            ->missing('challenge.draft.verification_key_version'));
});

test('publishing enforces readiness and atomically replaces current version', function () {
    $admin = committedCtfUser('super_admin');
    $authoring = app(CtfAuthoringService::class);
    $challenge = $authoring->create($admin, ctfContent());
    $owner = DB::connection('pgsql_owner');
    $v1 = $owner->table('ctf_challenge_versions')->where('challenge_id', $challenge->id)->first();

    expect(fn () => $authoring->publish($admin, $challenge->id, $v1->id))->toThrow(ValidationException::class);
    $authoring->updateDraft($admin, $challenge->id, $v1->id, ctfContent(['flag' => 'FLAG{v1}']));
    $authoring->publish($admin, $challenge->id, $v1->id);
    $v2 = $authoring->createDraft($admin, $challenge->id);
    $authoring->updateDraft($admin, $challenge->id, $v2->id, ctfContent(['title' => 'Versi Dua', 'points' => 225]));

    expect(fn () => $authoring->publish($admin, $challenge->id, $v2->id, fn () => throw new RuntimeException('injected')))
        ->toThrow(RuntimeException::class, 'injected');
    expect($owner->table('ctf_challenge_versions')->where('id', $v1->id)->value('state'))->toBe('published')
        ->and($owner->table('ctf_challenge_versions')->where('id', $v2->id)->value('state'))->toBe('draft')
        ->and((int) $owner->table('ctf_challenges')->where('id', $challenge->id)->value('current_published_version_id'))->toBe($v1->id);

    $authoring->publish($admin, $challenge->id, $v2->id);
    expect($owner->table('ctf_challenge_versions')->where('id', $v1->id)->value('state'))->toBe('retired')
        ->and($owner->table('ctf_challenge_versions')->where('id', $v2->id)->value('state'))->toBe('published')
        ->and((int) $owner->table('ctf_challenges')->where('id', $challenge->id)->value('current_published_version_id'))->toBe($v2->id);
});

test('one open draft and published definitions are database enforced', function () {
    $admin = committedCtfUser('super_admin');
    $authoring = app(CtfAuthoringService::class);
    $challenge = $authoring->create($admin, ctfContent(['flag' => 'FLAG{one}']));
    $owner = DB::connection('pgsql_owner');
    $v1 = $owner->table('ctf_challenge_versions')->where('challenge_id', $challenge->id)->first();
    $authoring->publish($admin, $challenge->id, $v1->id);
    $v2 = $authoring->createDraft($admin, $challenge->id);
    expect($authoring->createDraft($admin, $challenge->id)->id)->toBe($v2->id);

    expect(fn () => $owner->table('ctf_challenge_versions')->insert([
        ...ctfContent(['title' => 'Competing Draft']),
        'challenge_id' => $challenge->id,
        'version_number' => 3,
        'state' => 'draft',
        'provenance' => 'authored',
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);

    expect(fn () => DB::connection('pgsql_ctf_authoring')->table('ctf_challenge_versions')->where('id', $v1->id)->update(['title' => 'Mutated']))
        ->toThrow(QueryException::class);
});

test('archive retires discovery pointer and preserves verifier evidence', function () {
    $admin = committedCtfUser('super_admin');
    $authoring = app(CtfAuthoringService::class);
    $challenge = $authoring->create($admin, ctfContent(['flag' => 'FLAG{archive}']));
    $owner = DB::connection('pgsql_owner');
    $version = $owner->table('ctf_challenge_versions')->where('challenge_id', $challenge->id)->first();
    $authoring->publish($admin, $challenge->id, $version->id);
    $authoring->archive($admin, $challenge->id);
    $identity = $owner->table('ctf_challenges')->where('id', $challenge->id)->first();

    expect($identity->lifecycle_state)->toBe('archived')
        ->and($identity->current_published_version_id)->toBeNull()
        ->and($owner->table('ctf_challenge_versions')->where('id', $version->id)->value('state'))->toBe('retired')
        ->and($owner->table('ctf_challenge_version_verifiers')->where('challenge_version_id', $version->id)->exists())->toBeTrue();
});

test('tenant admin learner and guest cannot access authoring routes', function () {
    foreach ([committedCtfUser('tenant_admin'), committedCtfUser('user')] as $actor) {
        $this->actingAs($actor)->get(route('platform.ctf.index'))->assertForbidden();
        $this->actingAs($actor)->post(route('platform.ctf.store'), ctfContent())->assertForbidden();
    }
    auth()->logout();
    $this->get(route('platform.ctf.index'))->assertRedirect(route('login'));
});

test('authoring role cannot read tenant attempts or results', function () {
    foreach (['ctf_attempts', 'ctf_solves'] as $table) {
        expect(fn () => DB::connection('pgsql_ctf_authoring')->table($table)->count())->toThrow(QueryException::class);
    }
});

test('missing HMAC key fails closed without bcrypt fallback', function () {
    $admin = committedCtfUser('super_admin');
    config()->set('ctf.verification.keys.1', null);

    expect(fn () => app(CtfAuthoringService::class)->create($admin, ctfContent(['flag' => 'FLAG{closed}'])))
        ->toThrow(ValidationException::class, 'Kunci verifikasi CTF belum dikonfigurasi dengan aman.');
    expect(DB::connection('pgsql_owner')->table('ctf_challenges')->where('title', 'Jejak Phishing')->exists())->toBeFalse();
});

test('legacy published clone requires canonical flag before publication', function () {
    $admin = committedCtfUser('super_admin');
    $owner = DB::connection('pgsql_owner');
    $challengeId = $owner->table('ctf_challenges')->insertGetId([
        ...ctfContent(), 'flag_hash' => password_hash('flag{legacy}', PASSWORD_BCRYPT), 'is_active' => true,
        'status' => 'published', 'lifecycle_state' => 'active', 'awareness_score_weight' => 100,
        'awareness_score_enabled' => true, 'created_by' => $admin->id, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $versionId = $owner->table('ctf_challenge_versions')->insertGetId([
        ...ctfContent(), 'challenge_id' => $challengeId, 'version_number' => 1, 'state' => 'published',
        'provenance' => 'legacy_snapshot', 'created_by' => $admin->id, 'published_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $owner->statement("INSERT INTO ctf_challenge_version_verifiers (challenge_version_id, verifier_algorithm, normalization_version, verification_key_version, verifier, requires_rekey, created_at, updated_at) VALUES (?, 'legacy-bcrypt', 'legacy-trim-casefold-v1', NULL, convert_to(?, 'UTF8'), true, now(), now())", [$versionId, password_hash('flag{legacy}', PASSWORD_BCRYPT)]);
    $owner->table('ctf_challenges')->where('id', $challengeId)->update(['current_published_version_id' => $versionId]);

    $draft = app(CtfAuthoringService::class)->createDraft($admin, $challengeId);
    expect($owner->table('ctf_challenge_version_verifiers')->where('challenge_version_id', $draft->id)->exists())->toBeFalse()
        ->and(fn () => app(CtfAuthoringService::class)->publish($admin, $challengeId, $draft->id))->toThrow(ValidationException::class);
});

test('separate workers serialize draft creation without duplicate number', function () {
    $admin = committedCtfUser('super_admin');
    $authoring = app(CtfAuthoringService::class);
    $challenge = $authoring->create($admin, ctfContent(['flag' => 'FLAG{race}']));
    $owner = DB::connection('pgsql_owner');
    $v1 = $owner->table('ctf_challenge_versions')->where('challenge_id', $challenge->id)->first();
    $authoring->publish($admin, $challenge->id, $v1->id);

    $payload = json_encode(['operation' => 'draft', 'actor_id' => $admin->id, 'challenge_id' => $challenge->id], JSON_THROW_ON_ERROR);
    $environment = [
        'APP_ENV' => 'testing', 'DB_DATABASE' => 'awareness_testing', 'DB_OWNER_DATABASE' => 'awareness_testing',
        'CTF_FLAG_VERIFICATION_KEY_V1' => 'ctf-test-verification-key-v1-only-32-bytes',
    ];
    $processes = [
        new Process([PHP_BINARY, base_path('tests/Support/ctf-authoring-worker.php'), $payload], base_path(), $environment),
        new Process([PHP_BINARY, base_path('tests/Support/ctf-authoring-worker.php'), $payload], base_path(), $environment),
    ];
    foreach ($processes as $process) {
        $process->start();
    }
    foreach ($processes as $process) {
        $process->wait();
    }
    $outcomes = array_map(fn (Process $process) => json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR), $processes);

    expect(array_column($outcomes, 'status'))->toBe(['ok', 'ok'])
        ->and(array_unique(array_column($outcomes, 'version_id')))->toHaveCount(1)
        ->and($owner->table('ctf_challenge_versions')->where('challenge_id', $challenge->id)->where('state', 'draft')->count())->toBe(1)
        ->and($owner->table('ctf_challenge_versions')->where('challenge_id', $challenge->id)->where('version_number', 2)->count())->toBe(1);
});

test('separate workers serialize publication with one current published version', function () {
    $admin = committedCtfUser('super_admin');
    $authoring = app(CtfAuthoringService::class);
    $challenge = $authoring->create($admin, ctfContent(['flag' => 'FLAG{publish-race}']));
    $owner = DB::connection('pgsql_owner');
    $draft = $owner->table('ctf_challenge_versions')->where('challenge_id', $challenge->id)->first();
    $payload = json_encode(['operation' => 'publish', 'actor_id' => $admin->id, 'challenge_id' => $challenge->id, 'version_id' => $draft->id], JSON_THROW_ON_ERROR);
    $environment = [
        'APP_ENV' => 'testing', 'DB_DATABASE' => 'awareness_testing', 'DB_OWNER_DATABASE' => 'awareness_testing',
        'CTF_FLAG_VERIFICATION_KEY_V1' => 'ctf-test-verification-key-v1-only-32-bytes',
    ];
    $processes = [
        new Process([PHP_BINARY, base_path('tests/Support/ctf-authoring-worker.php'), $payload], base_path(), $environment),
        new Process([PHP_BINARY, base_path('tests/Support/ctf-authoring-worker.php'), $payload], base_path(), $environment),
    ];
    foreach ($processes as $process) {
        $process->start();
    }
    foreach ($processes as $process) {
        $process->wait();
    }
    $outcomes = array_map(fn (Process $process) => json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR), $processes);

    expect(collect($outcomes)->where('status', 'ok'))->toHaveCount(1)
        ->and(collect($outcomes)->where('status', 'controlled'))->toHaveCount(1)
        ->and($owner->table('ctf_challenge_versions')->where('challenge_id', $challenge->id)->where('state', 'published')->count())->toBe(1)
        ->and((int) $owner->table('ctf_challenges')->where('id', $challenge->id)->value('current_published_version_id'))->toBe($draft->id);
});
