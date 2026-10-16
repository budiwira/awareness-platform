<?php

use App\Enums\UserRole;
use App\Services\CtfLegacyVerifierRekeyService;
use App\Support\Scoring\AwarenessScore;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** @return array<string, mixed> */
function seedCtfLegacyBackfillFixture(): array
{
    $owner = DB::connection('pgsql_owner');
    $tenantId = (string) Str::uuid();
    $owner->table('tenants')->insert([
        'id' => $tenantId,
        'name' => 'CTF Legacy Backfill',
        'slug' => 'ctf-legacy-'.uniqid(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $userIds = collect([1, 2])->map(fn (int $sequence): int => $owner->table('users')->insertGetId([
        'name' => "Legacy Learner {$sequence}",
        'email' => uniqid("legacy-{$sequence}-").'@ctf.test',
        'password' => 'password',
        'role' => UserRole::User->value,
        'tenant_id' => $tenantId,
        'is_active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]))->all();

    $definitions = [
        ['title' => 'Published legacy', 'status' => 'published', 'lifecycle_state' => 'active', 'is_active' => true, 'points' => 100, 'hint' => 'Published hint'],
        ['title' => 'Archived legacy', 'status' => 'archived', 'lifecycle_state' => 'archived', 'is_active' => true, 'points' => 200, 'hint' => 'Archived hint'],
        ['title' => 'Draft legacy', 'status' => 'draft', 'lifecycle_state' => 'active', 'is_active' => true, 'points' => 300, 'hint' => 'Draft hint'],
    ];
    $challengeIds = [];
    foreach ($definitions as $index => $definition) {
        $challengeIds[] = $owner->table('ctf_challenges')->insertGetId([
            ...$definition,
            'description' => "Migration-time definition {$index}",
            'category' => 'general',
            'difficulty' => 'beginner',
            'flag_hash' => Hash::make("flag{legacy_{$index}}"),
            'awareness_score_weight' => $definition['points'],
            'awareness_score_enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    $resultIds = [
        $owner->table('ctf_solves')->insertGetId([
            'tenant_id' => $tenantId, 'user_id' => $userIds[0], 'challenge_id' => $challengeIds[0],
            'points' => 90, 'awarded_points_snapshot' => 90, 'solved_at' => now(),
            'provenance' => 'legacy_unversioned', 'created_at' => now(), 'updated_at' => now(),
        ]),
        $owner->table('ctf_solves')->insertGetId([
            'tenant_id' => $tenantId, 'user_id' => $userIds[1], 'challenge_id' => $challengeIds[1],
            'points' => 175, 'awarded_points_snapshot' => 175, 'solved_at' => now(),
            'provenance' => 'legacy_unversioned', 'created_at' => now(), 'updated_at' => now(),
        ]),
    ];

    return compact('tenantId', 'userIds', 'challengeIds', 'resultIds');
}

/** @param array<string, mixed> $fixture */
function cleanupCtfLegacyBackfillFixture(array $fixture): void
{
    while (DB::connection()->transactionLevel() > 0) {
        DB::connection()->rollBack();
    }

    $owner = DB::connection('pgsql_owner');
    $owner->statement('ALTER TABLE ctf_solves DISABLE TRIGGER ctf_solves_immutable');
    $owner->statement('ALTER TABLE ctf_challenge_versions DISABLE TRIGGER ctf_challenge_versions_immutable');
    try {
        $owner->table('ctf_solves')->whereIn('id', $fixture['resultIds'])->delete();
        $versionIds = $owner->table('ctf_challenge_versions')->whereIn('challenge_id', $fixture['challengeIds'])->pluck('id');
        $owner->table('ctf_challenge_version_verifiers')->whereIn('challenge_version_id', $versionIds)->delete();
        $owner->table('ctf_challenges')->whereIn('id', $fixture['challengeIds'])->update(['current_published_version_id' => null]);
        $owner->table('ctf_challenge_versions')->whereIn('id', $versionIds)->delete();
        $owner->table('ctf_challenges')->whereIn('id', $fixture['challengeIds'])->delete();
    } finally {
        $owner->statement('ALTER TABLE ctf_challenge_versions ENABLE TRIGGER ctf_challenge_versions_immutable');
        $owner->statement('ALTER TABLE ctf_solves ENABLE TRIGGER ctf_solves_immutable');
    }
    $owner->table('users')->whereIn('id', $fixture['userIds'])->delete();
    $owner->table('tenants')->where('id', $fixture['tenantId'])->delete();
}

function runCtfLegacySnapshotBackfill(): void
{
    $defaultConnection = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_owner');
    try {
        $migration = require database_path('migrations/2026_10_16_010000_backfill_ctf_legacy_snapshots.php');
        $migration->up();
    } finally {
        DB::setDefaultConnection($defaultConnection);
    }
}

test('legacy snapshot backfill maps states links Results preserves points and is idempotent', function () {
    $fixture = seedCtfLegacyBackfillFixture();
    $owner = DB::connection('pgsql_owner');
    $beforeResults = $owner->table('ctf_solves')->whereIn('id', $fixture['resultIds'])->orderBy('id')->get();
    $beforeCtfScore = (new AwarenessScore)->compute(
        collect(), collect(), collect(), $beforeResults, collect(),
        (int) $owner->table('ctf_challenges')->whereIn('id', $fixture['challengeIds'])->where('is_active', true)->sum('points'),
    );

    try {
        runCtfLegacySnapshotBackfill();
        runCtfLegacySnapshotBackfill();

        $versions = $owner->table('ctf_challenge_versions')
            ->whereIn('challenge_id', $fixture['challengeIds'])
            ->orderBy('challenge_id')
            ->get();
        expect($versions)->toHaveCount(3)
            ->and($versions->pluck('version_number')->all())->toBe([1, 1, 1])
            ->and($versions->pluck('state')->all())->toBe(['published', 'retired', 'draft'])
            ->and($versions->pluck('provenance')->unique()->all())->toBe(['legacy_snapshot'])
            ->and($versions->pluck('hint')->all())->toBe(['Published hint', 'Archived hint', 'Draft hint']);

        $published = $versions->firstWhere('state', 'published');
        expect((int) $owner->table('ctf_challenges')->where('id', $fixture['challengeIds'][0])->value('current_published_version_id'))->toBe($published->id)
            ->and($owner->table('ctf_challenges')->whereIn('id', [$fixture['challengeIds'][1], $fixture['challengeIds'][2]])->whereNotNull('current_published_version_id')->count())->toBe(0);

        $verifiers = $owner->table('ctf_challenge_version_verifiers')->whereIn('challenge_version_id', $versions->pluck('id'))->get();
        expect($verifiers)->toHaveCount(3)
            ->and($verifiers->pluck('verifier_algorithm')->unique()->all())->toBe(['legacy-bcrypt'])
            ->and($verifiers->pluck('normalization_version')->unique()->all())->toBe(['legacy-trim-casefold-v1'])
            ->and($verifiers->every(fn (object $verifier): bool => $verifier->requires_rekey && $verifier->verification_key_version === null))->toBeTrue();

        $afterResults = $owner->table('ctf_solves')->whereIn('id', $fixture['resultIds'])->orderBy('id')->get();
        expect($afterResults->pluck('id')->all())->toBe($beforeResults->pluck('id')->all())
            ->and($afterResults->pluck('points')->all())->toBe($beforeResults->pluck('points')->all())
            ->and($afterResults->pluck('awarded_points_snapshot')->all())->toBe($beforeResults->pluck('awarded_points_snapshot')->all())
            ->and($afterResults->every(fn (object $result): bool => $result->challenge_version_id !== null))->toBeTrue()
            ->and($afterResults->pluck('provenance')->unique()->all())->toBe(['legacy_snapshot_unknown_definition']);

        $afterCtfScore = (new AwarenessScore)->compute(
            collect(), collect(), collect(), $afterResults, collect(),
            (int) $owner->table('ctf_challenges')->whereIn('id', $fixture['challengeIds'])->where('is_active', true)->sum('points'),
        );
        expect($afterCtfScore)->toBe($beforeCtfScore);

        expect(fn () => $owner->table('ctf_challenges')->where('id', $fixture['challengeIds'][0])->delete())->toThrow(QueryException::class)
            ->and(fn () => $owner->table('ctf_challenge_versions')->where('id', $published->id)->delete())->toThrow(QueryException::class)
            ->and(fn () => $owner->table('users')->where('id', $fixture['userIds'][0])->delete())->toThrow(QueryException::class);
    } finally {
        cleanupCtfLegacyBackfillFixture($fixture);
    }
});

test('legacy verifier re-key rejects a wrong flag without mutation or secret leakage', function () {
    $fixture = seedCtfLegacyBackfillFixture();
    $owner = DB::connection('pgsql_owner');
    $marker = 'FLAG{wrong-secret-marker-9f7c}';

    try {
        runCtfLegacySnapshotBackfill();
        $versionId = (int) $owner->table('ctf_challenge_versions')->where('challenge_id', $fixture['challengeIds'][0])->value('id');
        $before = $owner->selectOne('SELECT encode(verifier, \'hex\') AS verifier, requires_rekey FROM ctf_challenge_version_verifiers WHERE challenge_version_id = ?', [$versionId]);

        $this->artisan('ctf:rekey-legacy-verifier', ['challenge_version_id' => $versionId])
            ->expectsQuestion('Enter the existing raw flag for verification', $marker)
            ->expectsOutput('Legacy verifier mismatch; no changes were made.')
            ->doesntExpectOutputToContain($marker)
            ->assertFailed();

        $after = $owner->selectOne('SELECT encode(verifier, \'hex\') AS verifier, verifier_algorithm, requires_rekey FROM ctf_challenge_version_verifiers WHERE challenge_version_id = ?', [$versionId]);
        expect($after->verifier)->toBe($before->verifier)
            ->and($after->verifier_algorithm)->toBe('legacy-bcrypt')
            ->and($after->requires_rekey)->toBeTrue();

        foreach (['ctf_attempts', 'ctf_solves', 'audit_logs'] as $table) {
            expect((int) $owner->selectOne("SELECT count(*) AS matches FROM {$table} row_data WHERE row_to_json(row_data)::text LIKE ?", ['%'.$marker.'%'])->matches)->toBe(0);
        }
        foreach (glob(storage_path('logs/*.log')) ?: [] as $log) {
            expect(file_get_contents($log))->not->toContain($marker);
        }
    } finally {
        cleanupCtfLegacyBackfillFixture($fixture);
    }
});

test('verified legacy flag becomes canonical HMAC exactly once', function () {
    $fixture = seedCtfLegacyBackfillFixture();
    $owner = DB::connection('pgsql_owner');
    $rawFlag = '  FLAG{LEGACY_0}  ';

    try {
        runCtfLegacySnapshotBackfill();
        $versionId = (int) $owner->table('ctf_challenge_versions')->where('challenge_id', $fixture['challengeIds'][0])->value('id');
        $service = app(CtfLegacyVerifierRekeyService::class);

        expect($service->rekey($versionId, $rawFlag))->toBe(CtfLegacyVerifierRekeyService::REKEYED);
        $canonical = $owner->selectOne('SELECT encode(verifier, \'hex\') AS verifier, verifier_algorithm, normalization_version, verification_key_version, requires_rekey FROM ctf_challenge_version_verifiers WHERE challenge_version_id = ?', [$versionId]);
        $expected = hash_hmac('sha256', 'flag{legacy_0}', (string) config('ctf.verification.keys.1'));
        expect($canonical->verifier_algorithm)->toBe('hmac-sha256')
            ->and($canonical->normalization_version)->toBe('ascii-trim-casefold-v1')
            ->and($canonical->verification_key_version)->toBe(1)
            ->and($canonical->requires_rekey)->toBeFalse()
            ->and($canonical->verifier)->toBe($expected)
            ->and(hash_equals($canonical->verifier, hash_hmac('sha256', strtolower(trim($rawFlag)), (string) config('ctf.verification.keys.1'))))->toBeTrue();

        expect($service->rekey($versionId, $rawFlag))->toBe(CtfLegacyVerifierRekeyService::ALREADY_REKEYED);
        $after = $owner->selectOne('SELECT encode(verifier, \'hex\') AS verifier FROM ctf_challenge_version_verifiers WHERE challenge_version_id = ?', [$versionId]);
        expect($after->verifier)->toBe($canonical->verifier);
    } finally {
        cleanupCtfLegacyBackfillFixture($fixture);
    }
});

test('legacy bcrypt verifier is rejected for non legacy provenance', function () {
    $owner = DB::connection('pgsql_owner');
    $fixture = seedCtfLegacyBackfillFixture();

    try {
        $versionId = $owner->table('ctf_challenge_versions')->insertGetId([
            'challenge_id' => $fixture['challengeIds'][0], 'version_number' => 2, 'state' => 'draft',
            'title' => 'Authored draft', 'category' => 'general', 'difficulty' => 'beginner', 'points' => 100,
            'provenance' => 'authored', 'created_at' => now(), 'updated_at' => now(),
        ]);

        expect(fn () => $owner->statement(<<<'SQL'
            INSERT INTO ctf_challenge_version_verifiers
                (challenge_version_id, verifier_algorithm, normalization_version, verification_key_version, verifier, requires_rekey, created_at, updated_at)
            VALUES (?, 'legacy-bcrypt', 'legacy-trim-casefold-v1', NULL, convert_to(?, 'UTF8'), true, now(), now())
            SQL, [$versionId, Hash::make('flag{invalid}')]))->toThrow(QueryException::class);
    } finally {
        cleanupCtfLegacyBackfillFixture($fixture);
    }
});
