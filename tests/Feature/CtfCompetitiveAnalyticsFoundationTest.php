<?php

use App\Enums\UserRole;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CtfCompetitionProjection;
use App\Services\Reporting\CtfTenantAnalyticsService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/** @return array<string, mixed> */
function seedCtfCompetitiveAnalyticsFixture(): array
{
    $owner = DB::connection('pgsql_owner');
    $now = now()->startOfSecond();
    $tenantId = (string) Str::uuid();
    $foreignTenantId = (string) Str::uuid();

    $owner->table('tenants')->insert([
        ['id' => $tenantId, 'name' => 'CTF Analytics', 'slug' => 'ctf-analytics-'.uniqid(), 'created_at' => $now, 'updated_at' => $now],
        ['id' => $foreignTenantId, 'name' => 'CTF Analytics Foreign', 'slug' => 'ctf-analytics-foreign-'.uniqid(), 'created_at' => $now, 'updated_at' => $now],
    ]);
    $packageId = $owner->table('packages')->insertGetId([
        'name' => 'CTF Analytics', 'slug' => 'ctf-analytics-'.uniqid(), 'price_monthly' => 0,
        'max_users' => 100, 'features' => json_encode(['ctf']), 'includes_all_modules' => false,
        'is_active' => true, 'is_free' => false, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $subscriptionIds = [
        $owner->table('subscriptions')->insertGetId(['tenant_id' => $tenantId, 'package_id' => $packageId, 'kind' => 'standard', 'status' => 'active', 'started_at' => $now->copy()->subDay(), 'created_at' => $now, 'updated_at' => $now]),
        $owner->table('subscriptions')->insertGetId(['tenant_id' => $foreignTenantId, 'package_id' => $packageId, 'kind' => 'standard', 'status' => 'active', 'started_at' => $now->copy()->subDay(), 'created_at' => $now, 'updated_at' => $now]),
    ];

    $users = [];
    $userSpecs = [
        'admin' => [$tenantId, UserRole::TenantAdmin->value, true, true],
        'learner_a' => [$tenantId, UserRole::User->value, true, true],
        'learner_b' => [$tenantId, UserRole::User->value, true, true],
        'opted_out' => [$tenantId, UserRole::User->value, true, false],
        'inactive' => [$tenantId, UserRole::User->value, false, true],
        'denied' => [$tenantId, UserRole::User->value, true, true],
        'no_result' => [$tenantId, UserRole::User->value, true, true],
        'tie_early' => [$tenantId, UserRole::User->value, true, true],
        'tie_same_a' => [$tenantId, UserRole::User->value, true, true],
        'tie_same_b' => [$tenantId, UserRole::User->value, true, true],
        'points_leader' => [$tenantId, UserRole::User->value, true, true],
        'foreign_admin' => [$foreignTenantId, UserRole::TenantAdmin->value, true, true],
        'foreign_learner' => [$foreignTenantId, UserRole::User->value, true, true],
    ];
    foreach ($userSpecs as $key => [$userTenantId, $role, $active, $visible]) {
        $users[$key] = $owner->table('users')->insertGetId([
            'tenant_id' => $userTenantId, 'name' => str_replace('_', ' ', ucfirst($key)),
            'email' => $key.'-'.uniqid().'@test.local', 'email_verified_at' => $now,
            'password' => Hash::make('password'), 'role' => $role, 'is_active' => $active,
            'show_on_leaderboard' => $visible, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
    $featureAccessId = $owner->table('user_feature_access')->insertGetId([
        'tenant_id' => $tenantId, 'user_id' => $users['denied'], 'feature_key' => 'ctf',
        'is_allowed' => false, 'granted_by' => $users['admin'], 'granted_at' => $now,
        'created_at' => $now, 'updated_at' => $now,
    ]);

    $challenges = [];
    $versions = [];
    foreach (range(1, 9) as $number) {
        $challengeId = $owner->table('ctf_challenges')->insertGetId([
            'title' => "Analytics challenge {$number}", 'description' => 'Safe analytics label',
            'category' => $number === 3 ? 'network' : 'phishing',
            'difficulty' => $number === 3 ? 'intermediate' : 'beginner',
            'is_active' => true, 'status' => 'published', 'lifecycle_state' => 'active',
            'awareness_score_weight' => 10, 'awareness_score_enabled' => true,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $versionId = $owner->table('ctf_challenge_versions')->insertGetId([
            'challenge_id' => $challengeId, 'version_number' => 1, 'state' => 'published',
            'title' => "Analytics challenge {$number} v1", 'description' => 'Historical definition',
            'category' => $number === 3 ? 'network' : 'phishing',
            'difficulty' => $number === 3 ? 'intermediate' : 'beginner',
            'points' => 100, 'provenance' => 'authored', 'published_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $owner->table('ctf_challenges')->where('id', $challengeId)->update(['current_published_version_id' => $versionId]);
        $challenges[$number] = $challengeId;
        $versions[$number] = $versionId;
    }
    $oldVersionId = $owner->table('ctf_challenge_versions')->insertGetId([
        'challenge_id' => $challenges[3], 'version_number' => 0, 'state' => 'retired',
        'title' => 'Analytics challenge 3 legacy', 'description' => 'Historical definition',
        'category' => 'legacy-category', 'difficulty' => 'beginner', 'points' => 75,
        'provenance' => 'authored', 'published_at' => $now->copy()->subMonth(), 'retired_at' => $now->copy()->subDay(),
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $versions['old_3'] = $oldVersionId;

    $resultIds = [];
    $resultRows = [
        [$users['learner_a'], $challenges[1], $versions[1], 100, $now->copy()->subDays(5)],
        [$users['learner_a'], $challenges[2], $versions[2], 100, $now->copy()->subDays(2)],
        [$users['learner_b'], $challenges[3], $versions[3], 200, $now->copy()->subDay()],
        [$users['tie_early'], $challenges[4], $versions[4], 200, $now->copy()->subDays(4)],
        [$users['tie_same_a'], $challenges[5], $versions[5], 200, $now->copy()->subDays(3)],
        [$users['tie_same_b'], $challenges[6], $versions[6], 200, $now->copy()->subDays(3)],
        [$users['points_leader'], $challenges[7], null, 300, $now->copy()->subDays(6)],
        [$users['opted_out'], $challenges[8], $versions[8], 1000, $now->copy()->subDay()],
        [$users['inactive'], $challenges[8], $versions[8], 400, $now->copy()->subDay()],
        [$users['denied'], $challenges[9], $versions[9], 500, $now->copy()->subDay()],
    ];
    foreach ($resultRows as [$userId, $challengeId, $versionId, $points, $solvedAt]) {
        $resultIds[] = $owner->table('ctf_solves')->insertGetId([
            'tenant_id' => $tenantId, 'user_id' => $userId, 'challenge_id' => $challengeId,
            'challenge_version_id' => $versionId, 'awarded_points_snapshot' => $points,
            'grading_version' => 'test', 'provenance' => 'authoritative_runtime',
            'solved_at' => $solvedAt, 'created_at' => $solvedAt, 'updated_at' => $solvedAt,
        ]);
    }
    $resultIds[] = $owner->table('ctf_solves')->insertGetId([
        'tenant_id' => $foreignTenantId, 'user_id' => $users['foreign_learner'],
        'challenge_id' => $challenges[9], 'challenge_version_id' => $versions[9],
        'awarded_points_snapshot' => 9999, 'grading_version' => 'test', 'provenance' => 'authoritative_runtime',
        'solved_at' => $now, 'created_at' => $now, 'updated_at' => $now,
    ]);

    $attemptIds = [];
    $attemptRows = [
        [$tenantId, $users['learner_a'], $versions[1], $now->copy()->subDays(8), 'incorrect'],
        [$tenantId, $users['learner_a'], $versions[1], $now->copy()->subDays(7), 'incorrect'],
        [$tenantId, $users['learner_a'], $versions[1], $now->copy()->subDays(6), 'correct'],
        [$tenantId, $users['learner_b'], $oldVersionId, $now->copy()->subDays(6), 'incorrect'],
        [$tenantId, $users['learner_b'], $versions[3], $now->copy()->subDays(2), 'correct'],
        [$tenantId, $users['learner_b'], $versions[3], $now->copy(), 'incorrect'],
        [$tenantId, $users['tie_early'], $versions[4], $now->copy()->subDays(5), 'correct'],
        [$tenantId, $users['no_result'], $versions[9], $now->copy()->subDay(), 'incorrect'],
        [$tenantId, $users['inactive'], $versions[8], $now->copy()->subDays(2), 'correct'],
        [$tenantId, $users['denied'], $versions[9], $now->copy()->subDays(2), 'correct'],
        [$foreignTenantId, $users['foreign_learner'], $versions[9], $now->copy()->subDay(), 'correct'],
    ];
    foreach ($attemptRows as [$attemptTenantId, $userId, $versionId, $submittedAt, $outcome]) {
        $attemptIds[] = $owner->table('ctf_attempts')->insertGetId([
            'tenant_id' => $attemptTenantId, 'user_id' => $userId, 'challenge_version_id' => $versionId,
            'outcome' => $outcome, 'submitted_at' => $submittedAt, 'grading_version' => 'test',
            'created_at' => $submittedAt, 'updated_at' => $submittedAt,
        ]);
    }

    return compact(
        'tenantId', 'foreignTenantId', 'packageId', 'subscriptionIds', 'users',
        'featureAccessId', 'challenges', 'versions', 'resultIds', 'attemptIds'
    );
}

/** @param array<string, mixed> $fixture */
function cleanupCtfCompetitiveAnalyticsFixture(array $fixture): void
{
    $owner = DB::connection('pgsql_owner');
    foreach (['ctf_solves', 'ctf_attempts', 'ctf_challenge_versions'] as $table) {
        $owner->statement("ALTER TABLE {$table} DISABLE TRIGGER USER");
    }
    try {
        $owner->table('ctf_solves')->whereIn('id', $fixture['resultIds'])->delete();
        $owner->table('ctf_attempts')->whereIn('id', $fixture['attemptIds'])->delete();
        $owner->table('ctf_challenges')->whereIn('id', array_values($fixture['challenges']))->update(['current_published_version_id' => null]);
        $owner->table('ctf_challenge_versions')->whereIn('id', array_values($fixture['versions']))->delete();
        $owner->table('ctf_challenges')->whereIn('id', array_values($fixture['challenges']))->delete();
    } finally {
        foreach (array_reverse(['ctf_solves', 'ctf_attempts', 'ctf_challenge_versions']) as $table) {
            $owner->statement("ALTER TABLE {$table} ENABLE TRIGGER USER");
        }
    }
    $owner->table('user_feature_access')->where('id', $fixture['featureAccessId'])->delete();
    $owner->table('subscriptions')->whereIn('id', $fixture['subscriptionIds'])->delete();
    $owner->table('users')->whereIn('id', array_values($fixture['users']))->delete();
    $owner->table('packages')->where('id', $fixture['packageId'])->delete();
    $owner->table('tenants')->whereIn('id', [$fixture['tenantId'], $fixture['foreignTenantId']])->delete();
}

/** @param array<string, mixed> $fixture */
function setCtfAnalyticsContext(array $fixture, string $actor, string $role): void
{
    DB::statement("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', ?, false)", [
        $fixture['tenantId'], (string) $fixture['users'][$actor], $role,
    ]);
}

function ctfAnalyticsPdo(string $connection): PDO
{
    $config = config("database.connections.{$connection}");
    $username = $connection === 'pgsql' ? env('DB_APP_USERNAME') : $config['username'];
    $password = $connection === 'pgsql' ? env('DB_APP_PASSWORD') : $config['password'];

    return new PDO(
        sprintf('pgsql:host=%s;port=%s;dbname=%s', $config['host'], $config['port'], $config['database']),
        $username,
        $password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
}

function setCtfAnalyticsPdoContext(PDO $pdo, string $tenantId, int $userId, string $role): void
{
    $statement = $pdo->prepare("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', ?, false)");
    $statement->execute([$tenantId, (string) $userId, $role]);
}

test('competitive leaderboard uses immutable snapshot totals and deterministic privacy-safe ranking', function () {
    $fixture = seedCtfCompetitiveAnalyticsFixture();

    try {
        setCtfAnalyticsContext($fixture, 'learner_a', 'user');
        $tenant = Tenant::on('pgsql_owner')->findOrFail($fixture['tenantId']);
        $projection = app(CtfCompetitionProjection::class)->leaderboard($tenant, $fixture['users']['learner_b'], 2);

        expect($projection['total_participants'])->toBe(6)
            ->and(array_column($projection['entries'], 'user_id'))->toBe([
                $fixture['users']['points_leader'],
                $fixture['users']['learner_a'],
            ])
            ->and($projection['entries'][0]['total_points'])->toBe(300)
            ->and($projection['entries'][0]['challenges_solved'])->toBe(1)
            ->and($projection['entries'][1]['total_points'])->toBe(200)
            ->and($projection['entries'][1]['challenges_solved'])->toBe(2)
            ->and($projection['own']['user_id'])->toBe($fixture['users']['learner_b'])
            ->and($projection['own']['rank'])->toBe(6)
            ->and(array_keys($projection['own']))->toBe([
                'user_id', 'display_name', 'avatar_path', 'total_points',
                'challenges_solved', 'last_solved_at', 'rank',
            ]);

        $all = app(CtfCompetitionProjection::class)->leaderboard($tenant, null, 20);
        expect(array_column($all['entries'], 'user_id'))->toBe([
            $fixture['users']['points_leader'],
            $fixture['users']['learner_a'],
            $fixture['users']['tie_early'],
            $fixture['users']['tie_same_a'],
            $fixture['users']['tie_same_b'],
            $fixture['users']['learner_b'],
        ])->not->toContain(
            $fixture['users']['opted_out'],
            $fixture['users']['inactive'],
            $fixture['users']['denied'],
            $fixture['users']['foreign_learner'],
            $fixture['users']['no_result'],
        );

        $unranked = app(CtfCompetitionProjection::class)->leaderboard($tenant, $fixture['users']['no_result'], 2);
        expect($unranked['own'])->toBeNull();
    } finally {
        cleanupCtfCompetitiveAnalyticsFixture($fixture);
    }
});

test('tenant analytics separates current cohort from historical evidence and preserves exact provenance', function () {
    $fixture = seedCtfCompetitiveAnalyticsFixture();

    try {
        setCtfAnalyticsContext($fixture, 'admin', 'tenant_admin');
        $analytics = app(CtfTenantAnalyticsService::class)->allTime();

        expect($analytics['status'])->toBe('available')
            ->and($analytics['scope'])->toBe('all_time')
            ->and($analytics['current_cohort'])->toMatchArray([
                'eligible_learners' => 8,
                'participants' => 4,
            ])
            ->and((float) $analytics['current_cohort']['participation_rate'])->toBe(50.0)
            ->and($analytics['historical_totals'])->toMatchArray([
                'learners_solved' => 9,
                'challenges_solved' => 10,
                'competitive_points_awarded' => 3200,
                'missing_version_provenance' => 1,
            ])
            ->and($analytics['solve_rate'])->toMatchArray([
                'attempted_pairs' => 6,
                'solved_attempted_pairs' => 5,
                'legacy_result_without_attempt_evidence' => 5,
            ])
            ->and((float) $analytics['solve_rate']['rate'])->toBe(83.33)
            ->and($analytics['average_attempts_to_solve'])->toMatchArray([
                'results_included' => 5,
                'results_missing_attempt_evidence' => 4,
                'results_missing_version_provenance' => 1,
            ])
            ->and((float) $analytics['average_attempts_to_solve']['value'])->toBe(1.4);

        $network = collect($analytics['category_performance'])->firstWhere('category', 'network');
        $legacy = collect($analytics['category_performance'])->firstWhere('category', 'legacy-category');
        expect($network)->toMatchArray([
            'unique_attempted_learners' => 1,
            'attempted_learner_versions' => 1,
            'solved_attempted_pairs' => 1,
            'attempt_evidence_coverage' => [
                'results_total' => 1,
                'results_included' => 1,
                'results_missing_attempt_evidence' => 0,
            ],
        ])->and($legacy)->toMatchArray([
            'unique_attempted_learners' => 1,
            'attempted_learner_versions' => 1,
            'solved_attempted_pairs' => 0,
            'solve_rate' => 0,
            'average_attempts_to_solve' => null,
            'attempt_evidence_coverage' => [
                'results_total' => 0,
                'results_included' => 0,
                'results_missing_attempt_evidence' => 0,
            ],
        ])->and((float) $network['solve_rate'])->toBe(100.0)
            ->and((float) $network['average_attempts_to_solve'])->toBe(1.0)
            ->and($analytics['category_evidence_coverage'])->toBe([
                'results_missing_version_provenance' => 1,
            ])
            ->and($network)->not->toHaveKeys(['difficulty', 'results', 'results_with_attempt_evidence']);

        $hardest = collect($analytics['hardest_challenges'])->firstWhere('challenge_id', $fixture['challenges'][1]);
        expect($hardest)->toMatchArray([
            'unique_attempted_learners' => 1,
            'solved_attempted_pairs' => 1,
            'sample_sufficient' => false,
        ])->and((float) $hardest['average_attempts_to_solve'])->toBe(3.0);
    } finally {
        cleanupCtfCompetitiveAnalyticsFixture($fixture);
    }
});

test('category analytics groups by exact historical category and reports null zero and coverage honestly', function () {
    $fixture = seedCtfCompetitiveAnalyticsFixture();
    $owner = DB::connection('pgsql_owner');
    $now = now()->startOfSecond();

    try {
        $alternateVersionId = $owner->table('ctf_challenge_versions')->insertGetId([
            'challenge_id' => $fixture['challenges'][1], 'version_number' => 2, 'state' => 'retired',
            'title' => 'Analytics challenge 1 advanced history', 'description' => 'Historical definition',
            'category' => 'phishing', 'difficulty' => 'advanced', 'points' => 125,
            'provenance' => 'authored', 'published_at' => $now->copy()->subMonth(),
            'retired_at' => $now->copy()->subDay(), 'created_at' => $now, 'updated_at' => $now,
        ]);
        $fixture['versions']['alternate_1'] = $alternateVersionId;
        $fixture['attemptIds'][] = $owner->table('ctf_attempts')->insertGetId([
            'tenant_id' => $fixture['tenantId'], 'user_id' => $fixture['users']['no_result'],
            'challenge_version_id' => $alternateVersionId, 'outcome' => 'incorrect',
            'submitted_at' => $now->copy()->subHours(2), 'grading_version' => 'test',
            'created_at' => $now, 'updated_at' => $now,
        ]);

        $evidenceOnlyChallengeId = $owner->table('ctf_challenges')->insertGetId([
            'title' => 'Evidence only category', 'description' => 'Safe analytics label',
            'category' => 'evidence-only', 'difficulty' => 'beginner', 'is_active' => true,
            'status' => 'published', 'lifecycle_state' => 'active', 'awareness_score_weight' => 10,
            'awareness_score_enabled' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $fixture['challenges']['evidence_only'] = $evidenceOnlyChallengeId;
        $evidenceOnlyVersionId = $owner->table('ctf_challenge_versions')->insertGetId([
            'challenge_id' => $evidenceOnlyChallengeId, 'version_number' => 1, 'state' => 'published',
            'title' => 'Evidence only category v1', 'description' => 'Historical definition',
            'category' => 'evidence-only', 'difficulty' => 'beginner', 'points' => 50,
            'provenance' => 'authored', 'published_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $fixture['versions']['evidence_only'] = $evidenceOnlyVersionId;
        $owner->table('ctf_challenges')->where('id', $evidenceOnlyChallengeId)->update([
            'current_published_version_id' => $evidenceOnlyVersionId,
        ]);
        $fixture['resultIds'][] = $owner->table('ctf_solves')->insertGetId([
            'tenant_id' => $fixture['tenantId'], 'user_id' => $fixture['users']['no_result'],
            'challenge_id' => $evidenceOnlyChallengeId, 'challenge_version_id' => $evidenceOnlyVersionId,
            'awarded_points_snapshot' => 50, 'grading_version' => 'test',
            'provenance' => 'authoritative_runtime', 'solved_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        $provenanceChallengeId = $owner->table('ctf_challenges')->insertGetId([
            'title' => 'Version category provenance', 'description' => 'Safe analytics label',
            'category' => 'Investigation', 'difficulty' => 'advanced', 'is_active' => true,
            'status' => 'published', 'lifecycle_state' => 'active', 'awareness_score_weight' => 10,
            'awareness_score_enabled' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $fixture['challenges']['provenance'] = $provenanceChallengeId;
        $provenanceV1Id = $owner->table('ctf_challenge_versions')->insertGetId([
            'challenge_id' => $provenanceChallengeId, 'version_number' => 1, 'state' => 'retired',
            'title' => 'Version category provenance v1', 'description' => 'Historical definition',
            'category' => 'Phishing', 'difficulty' => 'beginner', 'points' => 50,
            'provenance' => 'authored', 'published_at' => $now->copy()->subMonth(),
            'retired_at' => $now->copy()->subDay(), 'created_at' => $now, 'updated_at' => $now,
        ]);
        $provenanceV2Id = $owner->table('ctf_challenge_versions')->insertGetId([
            'challenge_id' => $provenanceChallengeId, 'version_number' => 2, 'state' => 'published',
            'title' => 'Version category provenance v2', 'description' => 'Replacement definition',
            'category' => 'Investigation', 'difficulty' => 'advanced', 'points' => 75,
            'provenance' => 'authored', 'published_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $fixture['versions']['provenance_v1'] = $provenanceV1Id;
        $fixture['versions']['provenance_v2'] = $provenanceV2Id;
        $owner->table('ctf_challenges')->where('id', $provenanceChallengeId)->update([
            'current_published_version_id' => $provenanceV2Id,
        ]);
        foreach ([
            [$fixture['users']['learner_a'], $provenanceV1Id, $now->copy()->subHours(3), 'incorrect'],
            [$fixture['users']['learner_a'], $provenanceV1Id, $now->copy()->subHours(2), 'correct'],
            [$fixture['users']['learner_a'], $provenanceV1Id, $now, 'incorrect'],
            [$fixture['users']['learner_b'], $provenanceV2Id, $now->copy()->subHours(2), 'correct'],
        ] as [$userId, $challengeVersionId, $submittedAt, $outcome]) {
            $fixture['attemptIds'][] = $owner->table('ctf_attempts')->insertGetId([
                'tenant_id' => $fixture['tenantId'], 'user_id' => $userId,
                'challenge_version_id' => $challengeVersionId, 'outcome' => $outcome,
                'submitted_at' => $submittedAt, 'grading_version' => 'test',
                'created_at' => $submittedAt, 'updated_at' => $submittedAt,
            ]);
        }
        foreach ([
            [$fixture['users']['learner_a'], $provenanceV1Id, 50],
            [$fixture['users']['learner_b'], $provenanceV2Id, 75],
        ] as [$userId, $challengeVersionId, $points]) {
            $fixture['resultIds'][] = $owner->table('ctf_solves')->insertGetId([
                'tenant_id' => $fixture['tenantId'], 'user_id' => $userId,
                'challenge_id' => $provenanceChallengeId, 'challenge_version_id' => $challengeVersionId,
                'awarded_points_snapshot' => $points, 'grading_version' => 'test',
                'provenance' => 'authoritative_runtime', 'solved_at' => $now->copy()->subHour(),
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        setCtfAnalyticsContext($fixture, 'admin', 'tenant_admin');
        $analytics = app(CtfTenantAnalyticsService::class)->allTime();
        $categories = collect($analytics['category_performance']);
        $phishing = $categories->firstWhere('category', 'phishing');
        $legacy = $categories->firstWhere('category', 'legacy-category');
        $evidenceOnly = $categories->firstWhere('category', 'evidence-only');
        $historicalPhishing = $categories->firstWhere('category', 'Phishing');
        $replacementInvestigation = $categories->firstWhere('category', 'Investigation');
        $provenanceHardest = collect($analytics['hardest_challenges'])->firstWhere('challenge_id', $provenanceChallengeId);

        expect($categories->where('category', 'phishing'))->toHaveCount(1)
            ->and($phishing)->toMatchArray([
                'unique_attempted_learners' => 5,
                'attempted_learner_versions' => 6,
                'solved_attempted_pairs' => 4,
                'attempt_evidence_coverage' => [
                    'results_total' => 8,
                    'results_included' => 4,
                    'results_missing_attempt_evidence' => 4,
                ],
            ])
            ->and((float) $phishing['solve_rate'])->toBe(66.67)
            ->and((float) $phishing['average_attempts_to_solve'])->toBe(1.5)
            ->and((float) $legacy['solve_rate'])->toBe(0.0)
            ->and($evidenceOnly)->toMatchArray([
                'unique_attempted_learners' => 0,
                'attempted_learner_versions' => 0,
                'solved_attempted_pairs' => 0,
                'solve_rate' => null,
                'average_attempts_to_solve' => null,
                'attempt_evidence_coverage' => [
                    'results_total' => 1,
                    'results_included' => 0,
                    'results_missing_attempt_evidence' => 1,
                ],
            ])
            ->and($analytics['historical_totals']['missing_version_provenance'])->toBe(1)
            ->and($analytics['category_evidence_coverage']['results_missing_version_provenance'])->toBe(1)
            ->and($historicalPhishing)->toMatchArray([
                'attempted_learner_versions' => 1,
                'solved_attempted_pairs' => 1,
                'solve_rate' => 100,
                'attempt_evidence_coverage' => [
                    'results_total' => 1,
                    'results_included' => 1,
                    'results_missing_attempt_evidence' => 0,
                ],
            ])->and((float) $historicalPhishing['average_attempts_to_solve'])->toBe(2.0)
            ->and($replacementInvestigation)->toMatchArray([
                'attempted_learner_versions' => 1,
                'solved_attempted_pairs' => 1,
                'solve_rate' => 100,
            ])->and((float) $replacementInvestigation['average_attempts_to_solve'])->toBe(1.0)
            ->and($provenanceHardest)->toMatchArray([
                'unique_attempted_learners' => 2,
                'solved_attempted_pairs' => 2,
                'sample_sufficient' => false,
            ]);
    } finally {
        cleanupCtfCompetitiveAnalyticsFixture($fixture);
    }
});

test('hardest challenge threshold and ordering remain stable across Version evidence', function () {
    $fixture = seedCtfCompetitiveAnalyticsFixture();
    $owner = DB::connection('pgsql_owner');
    $submittedAt = now()->startOfSecond()->subDays(10);

    try {
        $addAttempt = function (int $userId, int $versionId) use (&$fixture, $owner, $submittedAt): void {
            $fixture['attemptIds'][] = $owner->table('ctf_attempts')->insertGetId([
                'tenant_id' => $fixture['tenantId'], 'user_id' => $userId,
                'challenge_version_id' => $versionId, 'outcome' => 'incorrect',
                'submitted_at' => $submittedAt, 'grading_version' => 'test',
                'created_at' => $submittedAt, 'updated_at' => $submittedAt,
            ]);
        };

        foreach (['learner_b', 'opted_out', 'no_result', 'tie_same_a'] as $actor) {
            $addAttempt($fixture['users'][$actor], $fixture['versions'][1]);
        }
        foreach (['learner_a', 'learner_b', 'opted_out', 'no_result', 'tie_same_a'] as $actor) {
            $addAttempt($fixture['users'][$actor], $fixture['versions'][2]);
        }
        foreach (['learner_a', 'learner_b', 'opted_out', 'no_result'] as $actor) {
            $addAttempt($fixture['users'][$actor], $fixture['versions'][4]);
        }
        foreach (['tie_same_a', 'learner_b', 'opted_out', 'no_result'] as $actor) {
            $addAttempt($fixture['users'][$actor], $fixture['versions'][5]);
        }

        setCtfAnalyticsContext($fixture, 'admin', 'tenant_admin');
        $hardest = collect(app(CtfTenantAnalyticsService::class)->allTime()['hardest_challenges']);
        $sufficient = $hardest->where('sample_sufficient', true)->values();
        $insufficient = $hardest->firstWhere('challenge_id', $fixture['challenges'][5]);

        expect($sufficient->pluck('challenge_id')->all())->toBe([
            $fixture['challenges'][1],
            $fixture['challenges'][2],
            $fixture['challenges'][4],
        ])->and($sufficient[0])->toMatchArray([
            'unique_attempted_learners' => 5,
            'solved_attempted_pairs' => 1,
            'sample_sufficient' => true,
        ])->and((float) $sufficient[0]['solve_rate'])->toBe(20.0)
            ->and((float) $sufficient[0]['average_attempts_to_solve'])->toBe(3.0)
            ->and($insufficient)->toMatchArray([
                'unique_attempted_learners' => 4,
                'sample_sufficient' => false,
            ]);
    } finally {
        cleanupCtfCompetitiveAnalyticsFixture($fixture);
    }
});

test('zero current cohort and legacy-only evidence return null rates instead of fabricated zeroes', function () {
    $fixture = seedCtfCompetitiveAnalyticsFixture();
    $owner = DB::connection('pgsql_owner');

    try {
        $owner->table('subscriptions')->where('tenant_id', $fixture['tenantId'])->update(['status' => 'cancelled']);
        $owner->statement('ALTER TABLE ctf_attempts DISABLE TRIGGER USER');
        try {
            $owner->table('ctf_attempts')->whereIn('id', array_slice($fixture['attemptIds'], 0, -1))->delete();
        } finally {
            $owner->statement('ALTER TABLE ctf_attempts ENABLE TRIGGER USER');
        }
        setCtfAnalyticsContext($fixture, 'admin', 'tenant_admin');
        $analytics = app(CtfTenantAnalyticsService::class)->allTime();

        expect($analytics['current_cohort'])->toMatchArray([
            'eligible_learners' => 0,
            'participants' => 0,
            'participation_rate' => null,
        ])->and($analytics['solve_rate'])->toMatchArray([
            'attempted_pairs' => 0,
            'solved_attempted_pairs' => 0,
            'rate' => null,
            'legacy_result_without_attempt_evidence' => 10,
        ])->and($analytics['average_attempts_to_solve'])->toMatchArray([
            'value' => null,
            'results_included' => 0,
            'results_missing_attempt_evidence' => 9,
            'results_missing_version_provenance' => 1,
        ]);
    } finally {
        cleanupCtfCompetitiveAnalyticsFixture($fixture);
    }
});

test('analytics function enforces least privilege and cannot be steered to another tenant', function () {
    $fixture = seedCtfCompetitiveAnalyticsFixture();
    $owner = DB::connection('pgsql_owner');
    $app = ctfAnalyticsPdo('pgsql');
    $authoring = ctfAnalyticsPdo('pgsql_ctf_authoring');
    $grader = ctfAnalyticsPdo('pgsql_ctf_grader');

    try {
        setCtfAnalyticsPdoContext($app, $fixture['tenantId'], $fixture['users']['admin'], 'tenant_admin');
        $projection = json_decode((string) $app->query('SELECT public.ctf_tenant_analytics_projection()')->fetchColumn(), true, flags: JSON_THROW_ON_ERROR);
        expect($projection['status'])->toBe('available')
            ->and($projection['historical_totals']['competitive_points_awarded'])->toBe(3200)
            ->and((int) $app->query('SELECT COALESCE(sum(awarded_points_snapshot), 0) FROM public.ctf_solves')->fetchColumn())->toBe(3200);

        expect(fn () => $app->query('SELECT * FROM public.ctf_attempts')->fetchAll())->toThrow(PDOException::class);

        setCtfAnalyticsPdoContext($app, $fixture['tenantId'], $fixture['users']['learner_a'], 'user');
        $learnerProjection = json_decode((string) $app->query('SELECT public.ctf_tenant_analytics_projection()')->fetchColumn(), true, flags: JSON_THROW_ON_ERROR);
        expect($learnerProjection)->toBe(['status' => 'access_denied']);

        setCtfAnalyticsPdoContext($app, $fixture['foreignTenantId'], $fixture['users']['admin'], 'tenant_admin');
        $forgedProjection = json_decode((string) $app->query('SELECT public.ctf_tenant_analytics_projection()')->fetchColumn(), true, flags: JSON_THROW_ON_ERROR);
        expect($forgedProjection)->toBe(['status' => 'access_denied'])
            ->and(fn () => $authoring->query('SELECT public.ctf_tenant_analytics_projection()'))->toThrow(PDOException::class)
            ->and(fn () => $grader->query('SELECT public.ctf_tenant_analytics_projection()'))->toThrow(PDOException::class);

        $audit = $owner->selectOne(<<<'SQL'
            SELECT procedure.prosecdef,
                   procedure.provolatile,
                   procedure.proconfig,
                   pg_get_userbyid(procedure.proowner) AS owner_name,
                   has_function_privilege('awareness_app', procedure.oid, 'EXECUTE') AS app_execute,
                   has_function_privilege('awareness_ctf_authoring', procedure.oid, 'EXECUTE') AS authoring_execute,
                   has_function_privilege('awareness_ctf_grader', procedure.oid, 'EXECUTE') AS grader_execute
            FROM pg_proc procedure
            JOIN pg_namespace namespace ON namespace.oid = procedure.pronamespace
            WHERE namespace.nspname = 'public'
              AND procedure.proname = 'ctf_tenant_analytics_projection'
            SQL);
        $publicExecute = (bool) $owner->scalar("SELECT has_function_privilege('public', 'public.ctf_tenant_analytics_projection()', 'EXECUTE')");
        $definition = (string) $owner->scalar("SELECT pg_get_functiondef('public.ctf_tenant_analytics_projection()'::regprocedure)");

        expect((bool) $audit->prosecdef)->toBeTrue()
            ->and((string) $audit->provolatile)->toBe('s')
            ->and((string) $audit->owner_name)->toBe((string) config('database.connections.pgsql_owner.username'))
            ->and((string) $audit->proconfig)->toContain('search_path=pg_catalog, public')
            ->and((string) $audit->proconfig)->toContain('row_security=off')
            ->and((bool) $audit->app_execute)->toBeTrue()
            ->and((bool) $audit->authoring_execute)->toBeFalse()
            ->and((bool) $audit->grader_execute)->toBeFalse()
            ->and($publicExecute)->toBeFalse()
            ->and($definition)->not->toContain('EXECUTE ')
            ->and($definition)->not->toContain('candidate')
            ->and($definition)->not->toContain('verifier')
            ->and($definition)->not->toContain('hint');
    } finally {
        cleanupCtfCompetitiveAnalyticsFixture($fixture);
    }
});

test('tenant CTF analytics report is aggregate only and bound to the authenticated tenant context', function () {
    $fixture = seedCtfCompetitiveAnalyticsFixture();
    $owner = DB::connection('pgsql_owner');

    try {
        $platformAdminId = $owner->table('users')->insertGetId([
            'tenant_id' => null, 'name' => 'Platform analytics admin',
            'email' => 'platform-analytics-'.uniqid().'@test.local', 'email_verified_at' => now(),
            'password' => Hash::make('password'), 'role' => UserRole::SuperAdmin->value,
            'is_active' => true, 'show_on_leaderboard' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $fixture['users']['platform_analytics_admin'] = $platformAdminId;

        $admin = User::on('pgsql_owner')->findOrFail($fixture['users']['admin']);
        $foreignAdmin = User::on('pgsql_owner')->findOrFail($fixture['users']['foreign_admin']);
        $learner = User::on('pgsql_owner')->findOrFail($fixture['users']['learner_a']);
        $platformAdmin = User::on('pgsql_owner')->findOrFail($platformAdminId);

        $this->get(route('tenant.reports.ctf'))->assertRedirect(route('login'));
        $this->actingAs($learner)->get(route('tenant.reports.ctf'))->assertForbidden();
        $this->actingAs($platformAdmin)->get(route('tenant.reports.ctf'))->assertForbidden();

        $response = $this->actingAs($admin)->get(route('tenant.reports.ctf', [
            'tenant_id' => $fixture['foreignTenantId'],
            'user_id' => $fixture['users']['foreign_admin'],
        ]));

        $response->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Tenant/Reports/Ctf')
            ->where('analytics.scope', 'all_time')
            ->where('analytics.current_cohort.eligible_learners', 8)
            ->where('analytics.current_cohort.participants', 4)
            ->where('analytics.current_cohort.participation_rate', 50)
            ->where('analytics.historical_totals.learners_solved', 9)
            ->where('analytics.historical_totals.challenges_solved', 10)
            ->where('analytics.historical_totals.competitive_points_awarded', 3200)
            ->where('analytics.solve_rate.attempted_pairs', 6)
            ->where('analytics.solve_rate.solved_attempted_pairs', 5)
            ->where('analytics.solve_rate.rate', 83.33)
            ->where('analytics.average_attempts_to_solve.value', 1.4)
            ->where('analytics.average_attempts_to_solve.results_included', 5)
            ->where('analytics.average_attempts_to_solve.results_missing_attempt_evidence', 4)
            ->where('analytics.average_attempts_to_solve.results_missing_version_provenance', 1)
            ->has('analytics.category_performance', 3)
            ->where('analytics.category_performance.0.category', 'legacy-category')
            ->where('analytics.category_performance.0.solve_rate', 0)
            ->where('analytics.category_performance.1.category', 'network')
            ->where('analytics.category_performance.1.solve_rate', 100)
            ->where('analytics.category_performance.1.average_attempts_to_solve', 1)
            ->where('analytics.category_evidence_coverage.results_missing_version_provenance', 1)
            ->has('analytics.hardest_challenges', 0)
            ->where('analytics.hardest_evidence.sample_threshold', 5)
            ->where('analytics.hardest_evidence.insufficient_sample_count', 9)
            ->missing('analytics.attempts')
            ->missing('analytics.learners')
            ->missing('analytics.emails')
            ->missing('analytics.candidates')
            ->missing('analytics.verifiers')
            ->missing('analytics.hint_usage')
            ->missing('analytics.category_performance.0.difficulty')
            ->missing('analytics.category_performance.0.competitive_points_awarded'));

        $this->actingAs($foreignAdmin)->get(route('tenant.reports.ctf', [
            'tenant_id' => $fixture['tenantId'],
        ]))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('analytics.historical_totals.learners_solved', 1)
            ->where('analytics.historical_totals.challenges_solved', 1)
            ->where('analytics.historical_totals.competitive_points_awarded', 9999));
    } finally {
        cleanupCtfCompetitiveAnalyticsFixture($fixture);
    }
});

test('result identity uniqueness remains unchanged', function () {
    $fixture = seedCtfCompetitiveAnalyticsFixture();
    $owner = DB::connection('pgsql_owner');

    try {
        expect(fn () => $owner->table('ctf_solves')->insert([
            'tenant_id' => $fixture['tenantId'], 'user_id' => $fixture['users']['learner_a'],
            'challenge_id' => $fixture['challenges'][1], 'challenge_version_id' => $fixture['versions'][1],
            'awarded_points_snapshot' => 999, 'grading_version' => 'forged', 'provenance' => 'test',
            'solved_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]))->toThrow(QueryException::class);
    } finally {
        cleanupCtfCompetitiveAnalyticsFixture($fixture);
    }
});

test('learner CTF leaderboard route is static, role protected, and preserves runtime access rules', function () {
    expect(route('user.ctf.leaderboard'))->toEndWith('/me/ctf/leaderboard');
    $this->get(route('user.ctf.leaderboard'))->assertRedirect(route('login'));

    $fixture = seedCtfCompetitiveAnalyticsFixture();
    $owner = DB::connection('pgsql_owner');

    try {
        $platformAdminId = $owner->table('users')->insertGetId([
            'tenant_id' => null, 'name' => 'Platform admin', 'email' => 'platform-'.uniqid().'@test.local',
            'email_verified_at' => now(), 'password' => Hash::make('password'),
            'role' => UserRole::SuperAdmin->value, 'is_active' => true,
            'show_on_leaderboard' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $fixture['users']['platform_admin'] = $platformAdminId;

        $admin = User::on('pgsql_owner')->findOrFail($fixture['users']['admin']);
        $platformAdmin = User::on('pgsql_owner')->findOrFail($platformAdminId);
        $inactive = User::on('pgsql_owner')->findOrFail($fixture['users']['inactive']);
        $denied = User::on('pgsql_owner')->findOrFail($fixture['users']['denied']);
        $learner = User::on('pgsql_owner')->findOrFail($fixture['users']['learner_a']);

        $this->actingAs($admin)->get(route('user.ctf.leaderboard'))->assertForbidden();
        $this->actingAs($platformAdmin)->get(route('user.ctf.leaderboard'))->assertForbidden();
        $this->actingAs($inactive)->get(route('user.ctf.leaderboard'))->assertForbidden();
        $this->actingAs($denied)->get(route('user.ctf.leaderboard'))
            ->assertForbidden()
            ->assertInertia(fn (Assert $page) => $page->component('Shared/FeatureLocked'));

        $this->actingAs($learner)->get('/me/ctf/leaderboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('User/Ctf/Leaderboard'));
        $this->actingAs($learner)->get('/me/ctf/not-a-challenge')->assertNotFound();
    } finally {
        cleanupCtfCompetitiveAnalyticsFixture($fixture);
    }
});

test('learner leaderboard exposes only safe competitive snapshot fields and ignores client steering', function () {
    $fixture = seedCtfCompetitiveAnalyticsFixture();

    try {
        $learner = User::on('pgsql_owner')->findOrFail($fixture['users']['learner_a']);
        $response = $this->actingAs($learner)->get(route('user.ctf.leaderboard', [
            'user_id' => $fixture['users']['foreign_learner'],
            'rank' => 1,
            'points' => 999999,
        ]));

        $response->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('User/Ctf/Leaderboard')
            ->where('optedOut', false)
            ->where('own.user_id', $fixture['users']['learner_a'])
            ->where('own.total_points', 200)
            ->where('own.challenges_solved', 2)
            ->where('own.rank', 2)
            ->missing('own.email')
            ->missing('own.tenant_id')
            ->missing('own.attempts')
            ->missing('own.awareness_score')
            ->has('entries', 6, fn (Assert $entry) => $entry
                ->hasAll(['user_id', 'display_name', 'total_points', 'challenges_solved', 'last_solved_at', 'rank'])
                ->missing('email')
                ->missing('tenant_id')
                ->missing('avatar_path')
                ->missing('attempts')
                ->missing('candidate')
                ->missing('verifier')
                ->missing('awareness_score')
                ->etc())
        );

        $payload = $response->viewData('page')['props'];
        expect(collect($payload['entries'])->pluck('user_id')->all())
            ->not->toContain($fixture['users']['foreign_learner'])
            ->and(collect($payload['entries'])->sum('total_points'))->toBe(1300);
    } finally {
        cleanupCtfCompetitiveAnalyticsFixture($fixture);
    }
});

test('learner leaderboard distinguishes unranked and opted out privacy states', function () {
    $fixture = seedCtfCompetitiveAnalyticsFixture();

    try {
        $noResult = User::on('pgsql_owner')->findOrFail($fixture['users']['no_result']);
        $optedOut = User::on('pgsql_owner')->findOrFail($fixture['users']['opted_out']);

        $this->actingAs($noResult)->get(route('user.ctf.leaderboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('optedOut', false)
                ->where('own', null)
                ->where('totalParticipants', 6));

        $this->actingAs($optedOut)->get(route('user.ctf.leaderboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('optedOut', true)
                ->where('own', null)
                ->where('totalParticipants', 6));
    } finally {
        cleanupCtfCompetitiveAnalyticsFixture($fixture);
    }
});

test('learner outside Top 20 receives one separate own rank without duplication', function () {
    $fixture = seedCtfCompetitiveAnalyticsFixture();
    $owner = DB::connection('pgsql_owner');

    try {
        foreach (range(1, 20) as $number) {
            $userId = $owner->table('users')->insertGetId([
                'tenant_id' => $fixture['tenantId'], 'name' => "Top learner {$number}",
                'email' => "top-{$number}-".uniqid().'@test.local', 'email_verified_at' => now(),
                'password' => Hash::make('password'), 'role' => UserRole::User->value,
                'is_active' => true, 'show_on_leaderboard' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $fixture['users']["top_{$number}"] = $userId;
            $fixture['resultIds'][] = $owner->table('ctf_solves')->insertGetId([
                'tenant_id' => $fixture['tenantId'], 'user_id' => $userId,
                'challenge_id' => $fixture['challenges'][9], 'challenge_version_id' => $fixture['versions'][9],
                'awarded_points_snapshot' => 1000 + $number, 'grading_version' => 'test',
                'provenance' => 'authoritative_runtime', 'solved_at' => now()->subMinutes($number),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $learner = User::on('pgsql_owner')->findOrFail($fixture['users']['learner_b']);
        $response = $this->actingAs($learner)->get(route('user.ctf.leaderboard'))->assertOk();
        $payload = $response->viewData('page')['props'];

        expect($payload['entries'])->toHaveCount(20)
            ->and($payload['own']['user_id'])->toBe($fixture['users']['learner_b'])
            ->and($payload['own']['rank'])->toBeGreaterThan(20)
            ->and(collect($payload['entries'])->pluck('user_id')->all())
            ->not->toContain($fixture['users']['learner_b'])
            ->and($payload['totalParticipants'])->toBe(26);
    } finally {
        cleanupCtfCompetitiveAnalyticsFixture($fixture);
    }
});
