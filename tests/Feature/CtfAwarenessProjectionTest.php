<?php

use App\Enums\UserRole;
use App\Models\User;
use App\Support\Scoring\CtfAwarenessProjection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** @return array<string, mixed> */
function seedCtfAwarenessProjectionFixture(): array
{
    $owner = DB::connection('pgsql_owner');
    $tenantId = (string) Str::uuid();
    $foreignTenantId = (string) Str::uuid();
    $now = now();

    $owner->table('tenants')->insert([
        ['id' => $tenantId, 'name' => 'CTF projection', 'slug' => 'ctf-projection-'.uniqid(), 'created_at' => $now, 'updated_at' => $now],
        ['id' => $foreignTenantId, 'name' => 'CTF projection foreign', 'slug' => 'ctf-projection-foreign-'.uniqid(), 'created_at' => $now, 'updated_at' => $now],
    ]);

    $packageId = $owner->table('packages')->insertGetId([
        'name' => 'CTF projection', 'slug' => 'ctf-projection-'.uniqid(), 'price_monthly' => 0,
        'max_users' => 10, 'features' => json_encode(['ctf']), 'includes_all_modules' => false,
        'is_active' => true, 'is_free' => false, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $subscriptionIds = [
        $owner->table('subscriptions')->insertGetId(['tenant_id' => $tenantId, 'package_id' => $packageId, 'kind' => 'standard', 'status' => 'active', 'started_at' => $now, 'created_at' => $now, 'updated_at' => $now]),
        $owner->table('subscriptions')->insertGetId(['tenant_id' => $foreignTenantId, 'package_id' => $packageId, 'kind' => 'standard', 'status' => 'active', 'started_at' => $now, 'created_at' => $now, 'updated_at' => $now]),
    ];

    $userIds = [];
    foreach ([
        [$tenantId, 'projection-learner'],
        [$tenantId, 'projection-new-learner'],
        [$foreignTenantId, 'projection-foreign-learner'],
    ] as [$userTenantId, $emailPrefix]) {
        $userIds[] = $owner->table('users')->insertGetId([
            'tenant_id' => $userTenantId, 'name' => 'CTF Projection Learner',
            'email' => $emailPrefix.'-'.uniqid().'@test.local', 'email_verified_at' => $now,
            'password' => Hash::make('password'), 'role' => UserRole::User->value,
            'is_active' => true, 'show_on_leaderboard' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    $challengeSpecs = [
        'replacement' => ['weight' => 100, 'points' => 250, 'state' => 'retired', 'lifecycle' => 'active', 'enabled' => true, 'active' => true],
        'second' => ['weight' => 200, 'points' => 1000, 'state' => 'published', 'lifecycle' => 'active', 'enabled' => true, 'active' => true],
        'draft' => ['weight' => 400, 'points' => 400, 'state' => 'draft', 'lifecycle' => 'active', 'enabled' => true, 'active' => true],
        'archived' => ['weight' => 300, 'points' => 300, 'state' => 'retired', 'lifecycle' => 'archived', 'enabled' => true, 'active' => false],
        'retired' => ['weight' => 500, 'points' => 500, 'state' => 'retired', 'lifecycle' => 'active', 'enabled' => true, 'active' => true],
        'disabled' => ['weight' => 600, 'points' => 600, 'state' => 'published', 'lifecycle' => 'active', 'enabled' => false, 'active' => true],
    ];
    $challengeIds = [];
    $versionIds = [];

    foreach ($challengeSpecs as $key => $spec) {
        $challengeId = $owner->table('ctf_challenges')->insertGetId([
            'title' => "Projection {$key}", 'category' => 'general', 'difficulty' => 'beginner',
            'points' => $spec['points'], 'flag_hash' => Hash::make("flag-{$key}"), 'is_active' => $spec['active'],
            'status' => $spec['lifecycle'] === 'archived' ? 'archived' : $spec['state'],
            'lifecycle_state' => $spec['lifecycle'], 'awareness_score_weight' => $spec['weight'],
            'awareness_score_enabled' => $spec['enabled'], 'created_at' => $now, 'updated_at' => $now,
        ]);
        $versionId = $owner->table('ctf_challenge_versions')->insertGetId([
            'challenge_id' => $challengeId, 'version_number' => 1, 'state' => $spec['state'],
            'title' => "Projection {$key} v1", 'category' => 'general', 'difficulty' => 'beginner',
            'points' => $spec['points'], 'provenance' => 'authored',
            'published_at' => $spec['state'] === 'published' ? $now : null,
            'retired_at' => $spec['state'] === 'retired' ? $now : null,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        if ($spec['state'] === 'published') {
            $owner->table('ctf_challenges')->where('id', $challengeId)->update(['current_published_version_id' => $versionId]);
        }
        $challengeIds[$key] = $challengeId;
        $versionIds[$key] = $versionId;
    }

    $replacementV1 = $versionIds['replacement'];
    $replacementV2 = $owner->table('ctf_challenge_versions')->insertGetId([
        'challenge_id' => $challengeIds['replacement'], 'version_number' => 2, 'state' => 'published',
        'title' => 'Projection replacement v2', 'category' => 'general', 'difficulty' => 'beginner',
        'points' => 500, 'provenance' => 'authored', 'published_at' => $now,
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $versionIds['replacement_v1'] = $replacementV1;
    $versionIds['replacement'] = $replacementV2;
    $owner->table('ctf_challenges')->where('id', $challengeIds['replacement'])->update([
        'current_published_version_id' => $replacementV2, 'points' => 500,
        'status' => 'published', 'updated_at' => $now,
    ]);

    $resultRows = [
        ['tenant_id' => $tenantId, 'user_id' => $userIds[0], 'challenge_id' => $challengeIds['replacement'], 'challenge_version_id' => $replacementV1, 'points' => 250, 'awarded_points_snapshot' => 250],
        ['tenant_id' => $tenantId, 'user_id' => $userIds[0], 'challenge_id' => $challengeIds['archived'], 'challenge_version_id' => $versionIds['archived'], 'points' => 300, 'awarded_points_snapshot' => 300],
        ['tenant_id' => $tenantId, 'user_id' => $userIds[0], 'challenge_id' => $challengeIds['retired'], 'challenge_version_id' => $versionIds['retired'], 'points' => 500, 'awarded_points_snapshot' => 500],
        ['tenant_id' => $tenantId, 'user_id' => $userIds[0], 'challenge_id' => $challengeIds['disabled'], 'challenge_version_id' => $versionIds['disabled'], 'points' => 600, 'awarded_points_snapshot' => 600],
        ['tenant_id' => $tenantId, 'user_id' => $userIds[1], 'challenge_id' => $challengeIds['replacement'], 'challenge_version_id' => $versionIds['replacement'], 'points' => 500, 'awarded_points_snapshot' => 500],
        ['tenant_id' => $foreignTenantId, 'user_id' => $userIds[2], 'challenge_id' => $challengeIds['second'], 'challenge_version_id' => $versionIds['second'], 'points' => 1000, 'awarded_points_snapshot' => 1000],
    ];
    $resultIds = [];
    foreach ($resultRows as $row) {
        $resultIds[] = $owner->table('ctf_solves')->insertGetId($row + [
            'grading_version' => 'hmac-v1', 'provenance' => 'authored', 'solved_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }
    $attemptId = $owner->table('ctf_attempts')->insertGetId([
        'tenant_id' => $tenantId, 'user_id' => $userIds[0], 'challenge_version_id' => $replacementV1,
        'outcome' => 'correct', 'submitted_at' => $now, 'grading_version' => 'hmac-v1',
        'created_at' => $now, 'updated_at' => $now,
    ]);

    return compact('tenantId', 'foreignTenantId', 'packageId', 'subscriptionIds', 'userIds', 'challengeIds', 'versionIds', 'resultIds', 'attemptId');
}

/** @param array<string, mixed> $fixture */
function cleanupCtfAwarenessProjectionFixture(array $fixture): void
{
    $owner = DB::connection('pgsql_owner');
    foreach (['ctf_solves', 'ctf_attempts', 'ctf_challenge_versions'] as $table) {
        $owner->statement("ALTER TABLE {$table} DISABLE TRIGGER USER");
    }
    try {
        $owner->table('ctf_solves')->whereIn('id', $fixture['resultIds'])->delete();
        $owner->table('ctf_attempts')->where('id', $fixture['attemptId'])->delete();
        $owner->table('ctf_challenges')->whereIn('id', array_values($fixture['challengeIds']))->update(['current_published_version_id' => null]);
        $owner->table('ctf_challenge_versions')->whereIn('id', array_values($fixture['versionIds']))->delete();
        $owner->table('ctf_challenges')->whereIn('id', array_values($fixture['challengeIds']))->delete();
    } finally {
        foreach (array_reverse(['ctf_solves', 'ctf_attempts', 'ctf_challenge_versions']) as $table) {
            $owner->statement("ALTER TABLE {$table} ENABLE TRIGGER USER");
        }
    }
    $owner->table('subscriptions')->whereIn('id', $fixture['subscriptionIds'])->delete();
    $owner->table('users')->whereIn('id', $fixture['userIds'])->delete();
    $owner->table('packages')->where('id', $fixture['packageId'])->delete();
    $owner->table('tenants')->whereIn('id', [$fixture['tenantId'], $fixture['foreignTenantId']])->delete();
}

/** @param array<string, mixed> $fixture */
function setCtfAwarenessRuntimeContext(array $fixture, int $userIndex = 0): void
{
    DB::statement("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'user', false)", [
        $fixture['tenantId'],
        (string) $fixture['userIds'][$userIndex],
    ]);
}

test('canonical CTF projection separates awareness weights from version and Result points', function () {
    $fixture = seedCtfAwarenessProjectionFixture();
    $owner = DB::connection('pgsql_owner');

    try {
        setCtfAwarenessRuntimeContext($fixture);
        $beforeResults = $owner->table('ctf_solves')->whereIn('id', $fixture['resultIds'])->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
        $beforeAttempt = $owner->table('ctf_attempts')->where('id', $fixture['attemptId'])->first();
        $projection = app(CtfAwarenessProjection::class);

        $contributions = $projection->contributionsForUser($fixture['tenantId'], $fixture['userIds'][0]);
        $newLearnerContributions = $projection->contributionsForUser($fixture['tenantId'], $fixture['userIds'][1]);

        expect($projection->eligibleWeight())->toBe(300)
            ->and($contributions)->toHaveCount(1)
            ->and((int) $contributions->sum('awareness_score_weight'))->toBe(100)
            ->and((int) $contributions->first()->challenge_id)->toBe($fixture['challengeIds']['replacement'])
            ->and($newLearnerContributions)->toHaveCount(1)
            ->and((int) $newLearnerContributions->sum('awareness_score_weight'))->toBe(100)
            ->and((int) $owner->table('ctf_solves')->where('user_id', $fixture['userIds'][0])->where('challenge_id', $fixture['challengeIds']['replacement'])->value('challenge_version_id'))->toBe($fixture['versionIds']['replacement_v1'])
            ->and((int) $owner->table('ctf_solves')->where('user_id', $fixture['userIds'][0])->where('challenge_id', $fixture['challengeIds']['replacement'])->value('awarded_points_snapshot'))->toBe(250)
            ->and((int) $owner->table('ctf_solves')->where('user_id', $fixture['userIds'][1])->value('awarded_points_snapshot'))->toBe(500)
            ->and($owner->table('ctf_solves')->whereIn('id', $fixture['resultIds'])->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all())->toBe($beforeResults)
            ->and($owner->table('ctf_attempts')->where('id', $fixture['attemptId'])->first())->toEqual($beforeAttempt);

        expect(fn () => $owner->table('ctf_solves')->insert([
            'tenant_id' => $fixture['tenantId'], 'user_id' => $fixture['userIds'][0],
            'challenge_id' => $fixture['challengeIds']['replacement'],
            'challenge_version_id' => $fixture['versionIds']['replacement'],
            'points' => 500, 'awarded_points_snapshot' => 500, 'grading_version' => 'hmac-v1',
            'provenance' => 'authored', 'solved_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]))->toThrow(QueryException::class);
    } finally {
        cleanupCtfAwarenessProjectionFixture($fixture);
    }
});

test('canonical CTF projection excludes cross-tenant Results and remains consistent on score surfaces', function () {
    $fixture = seedCtfAwarenessProjectionFixture();

    try {
        setCtfAwarenessRuntimeContext($fixture);
        $projection = app(CtfAwarenessProjection::class);
        $contributions = $projection->contributionsForUsers($fixture['tenantId'], [$fixture['userIds'][0], $fixture['userIds'][2]]);

        expect($contributions->pluck('user_id')->unique()->values()->all())->toBe([$fixture['userIds'][0]]);

        $learner = User::on('pgsql_owner')->findOrFail($fixture['userIds'][0]);
        $this->actingAs($learner)->get(route('user.score'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('User/MyScore/Index')
                ->where('score.breakdown.3.key', 'ctf')
                ->where('score.breakdown.3.score', 33));

        $this->actingAs($learner)->get(route('user.leaderboard.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('User/Leaderboard')
                ->where('currentUserData.score', 33));
    } finally {
        cleanupCtfAwarenessProjectionFixture($fixture);
    }
});

test('archiving removes current CTF numerator and denominator without changing evidence', function () {
    $fixture = seedCtfAwarenessProjectionFixture();
    $owner = DB::connection('pgsql_owner');

    try {
        setCtfAwarenessRuntimeContext($fixture);
        $projection = app(CtfAwarenessProjection::class);
        $beforeResults = $owner->table('ctf_solves')->whereIn('id', $fixture['resultIds'])->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
        $beforeAttempt = $owner->table('ctf_attempts')->where('id', $fixture['attemptId'])->first();

        expect($projection->eligibleWeight())->toBe(300)
            ->and((int) $projection->contributionsForUser($fixture['tenantId'], $fixture['userIds'][0])->sum('awareness_score_weight'))->toBe(100);

        $owner->statement('ALTER TABLE ctf_challenge_versions DISABLE TRIGGER USER');
        try {
            $owner->table('ctf_challenge_versions')->where('id', $fixture['versionIds']['replacement'])->update([
                'state' => 'retired', 'retired_at' => now(), 'updated_at' => now(),
            ]);
        } finally {
            $owner->statement('ALTER TABLE ctf_challenge_versions ENABLE TRIGGER USER');
        }
        $owner->table('ctf_challenges')->where('id', $fixture['challengeIds']['replacement'])->update([
            'lifecycle_state' => 'archived', 'status' => 'archived', 'is_active' => false,
            'current_published_version_id' => null, 'archived_at' => now(), 'updated_at' => now(),
        ]);

        expect($projection->eligibleWeight())->toBe(200)
            ->and($projection->contributionsForUser($fixture['tenantId'], $fixture['userIds'][0]))->toBeEmpty()
            ->and($owner->table('ctf_solves')->whereIn('id', $fixture['resultIds'])->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all())->toBe($beforeResults)
            ->and($owner->table('ctf_attempts')->where('id', $fixture['attemptId'])->first())->toEqual($beforeAttempt);
    } finally {
        cleanupCtfAwarenessProjectionFixture($fixture);
    }
});
