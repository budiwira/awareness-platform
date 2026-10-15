<?php

use App\Enums\UserRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function legacyContainmentAppPdo(): PDO
{
    return new PDO(
        sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            config('database.connections.pgsql.host'),
            config('database.connections.pgsql.port'),
            config('database.connections.pgsql.database'),
        ),
        env('DB_APP_USERNAME'),
        env('DB_APP_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

function setLegacyContainmentContext(PDO $pdo, int $userId, string $role, ?string $tenantId): void
{
    $statement = $pdo->prepare("SELECT set_config('app.user_id', ?, false), set_config('app.role', ?, false), set_config('app.tenant_id', ?, false)");
    $statement->execute([(string) $userId, $role, $tenantId ?? '']);
}

/** @return array<string, int|string> */
function seedLegacyContainmentFixture(): array
{
    $owner = DB::connection('pgsql_owner');

    return $owner->transaction(function () use ($owner): array {
        $tenantId = (string) Str::uuid();
        $foreignTenantId = (string) Str::uuid();
        $owner->table('tenants')->insert(['id' => $tenantId, 'name' => 'Legacy Tenant', 'slug' => 'legacy-'.uniqid(), 'created_at' => now(), 'updated_at' => now()]);
        $owner->table('tenants')->insert(['id' => $foreignTenantId, 'name' => 'Foreign Legacy Tenant', 'slug' => 'foreign-legacy-'.uniqid(), 'created_at' => now(), 'updated_at' => now()]);
        $platformId = $owner->table('users')->insertGetId(['name' => 'Legacy Platform', 'email' => uniqid().'@example.test', 'password' => 'password', 'role' => UserRole::SuperAdmin->value, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $learnerId = $owner->table('users')->insertGetId(['name' => 'Legacy Learner', 'email' => uniqid().'@example.test', 'password' => 'password', 'tenant_id' => $tenantId, 'role' => UserRole::User->value, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $otherLearnerId = $owner->table('users')->insertGetId(['name' => 'Other Legacy Learner', 'email' => uniqid().'@example.test', 'password' => 'password', 'tenant_id' => $tenantId, 'role' => UserRole::User->value, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $foreignLearnerId = $owner->table('users')->insertGetId(['name' => 'Foreign Legacy Learner', 'email' => uniqid().'@example.test', 'password' => 'password', 'tenant_id' => $foreignTenantId, 'role' => UserRole::User->value, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $tenantAdminId = $owner->table('users')->insertGetId(['name' => 'Legacy Admin', 'email' => uniqid().'@example.test', 'password' => 'password', 'tenant_id' => $tenantId, 'role' => UserRole::TenantAdmin->value, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $caseId = $owner->table('case_studies')->insertGetId(['title' => 'Frozen Legacy Case', 'difficulty' => 'beginner', 'duration_minutes' => 10, 'is_active' => true, 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        $sceneId = $owner->table('case_scenes')->insertGetId(['case_study_id' => $caseId, 'order' => 1, 'situation' => 'Legacy situation', 'options' => json_encode([
            ['text' => 'Safe', 'quality' => 'best', 'feedback' => 'Correct'],
            ['text' => 'Unsafe', 'quality' => 'poor', 'feedback' => 'Incorrect'],
        ], JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
        $inProgressId = $owner->table('case_participations')->insertGetId(['user_id' => $learnerId, 'tenant_id' => $tenantId, 'case_study_id' => $caseId, 'status' => 'in_progress', 'created_at' => now(), 'updated_at' => now()]);
        $completedId = $owner->table('case_participations')->insertGetId(['user_id' => $otherLearnerId, 'tenant_id' => $tenantId, 'case_study_id' => $caseId, 'status' => 'completed', 'score' => 0, 'decisions' => json_encode([$sceneId => 1], JSON_THROW_ON_ERROR), 'completed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $foreignCompletedId = $owner->table('case_participations')->insertGetId(['user_id' => $foreignLearnerId, 'tenant_id' => $foreignTenantId, 'case_study_id' => $caseId, 'status' => 'completed', 'score' => 100, 'decisions' => json_encode([$sceneId => 0], JSON_THROW_ON_ERROR), 'completed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return compact('tenantId', 'foreignTenantId', 'platformId', 'learnerId', 'otherLearnerId', 'foreignLearnerId', 'tenantAdminId', 'caseId', 'sceneId', 'inProgressId', 'completedId', 'foreignCompletedId');
    });
}

/** @param array<string, int|string> $fixture */
function cleanupLegacyContainmentFixture(array $fixture): void
{
    $owner = DB::connection('pgsql_owner');
    $owner->table('case_participations')->whereIn('id', [$fixture['inProgressId'], $fixture['completedId'], $fixture['foreignCompletedId']])->delete();
    $owner->table('case_scenes')->where('id', $fixture['sceneId'])->delete();
    $owner->table('case_studies')->where('id', $fixture['caseId'])->delete();
    $owner->table('users')->whereIn('id', [$fixture['platformId'], $fixture['learnerId'], $fixture['otherLearnerId'], $fixture['foreignLearnerId'], $fixture['tenantAdminId']])->delete();
    $owner->table('tenants')->whereIn('id', [$fixture['tenantId'], $fixture['foreignTenantId']])->delete();
}

test('legacy case containment uses command specific policies least privilege grants and restrict foreign keys', function () {
    $owner = DB::connection('pgsql_owner');

    foreach (['case_studies', 'case_scenes', 'case_participations'] as $table) {
        $commands = collect($owner->select("SELECT cmd FROM pg_policies WHERE schemaname = 'public' AND tablename = ? AND roles = '{public}'", [$table]))->pluck('cmd');
        expect($commands)->not->toContain('ALL');
    }

    foreach (['case_studies', 'case_scenes'] as $table) {
        expect((bool) $owner->selectOne("SELECT has_table_privilege('awareness_app', ?, 'SELECT') AS allowed", [$table])->allowed)->toBeTrue()
            ->and((bool) $owner->selectOne("SELECT has_table_privilege('awareness_app', ?, 'INSERT') AS allowed", [$table])->allowed)->toBeFalse()
            ->and((bool) $owner->selectOne("SELECT has_table_privilege('awareness_app', ?, 'UPDATE') AS allowed", [$table])->allowed)->toBeFalse()
            ->and((bool) $owner->selectOne("SELECT has_table_privilege('awareness_app', ?, 'DELETE') AS allowed", [$table])->allowed)->toBeFalse();
    }

    expect((bool) $owner->selectOne("SELECT has_table_privilege('awareness_app', 'case_participations', 'INSERT') AS allowed")->allowed)->toBeFalse()
        ->and((bool) $owner->selectOne("SELECT has_table_privilege('awareness_app', 'case_participations', 'DELETE') AS allowed")->allowed)->toBeFalse()
        ->and((bool) $owner->selectOne("SELECT has_column_privilege('awareness_app', 'case_participations', 'status', 'UPDATE') AS allowed")->allowed)->toBeTrue()
        ->and((bool) $owner->selectOne("SELECT has_column_privilege('awareness_app', 'case_participations', 'user_id', 'UPDATE') AS allowed")->allowed)->toBeFalse();

    $foreignKeys = collect($owner->select(<<<'SQL'
        SELECT conname, confdeltype
        FROM pg_constraint
        WHERE conname IN (
            'case_participations_case_study_id_foreign',
            'case_participations_user_id_foreign',
            'case_scenes_case_study_id_foreign'
        )
    SQL));
    expect($foreignKeys)->toHaveCount(3)
        ->and($foreignKeys->pluck('confdeltype')->unique()->all())->toBe(['r']);
});

test('awareness app cannot mutate legacy definitions or expose scenes without an owned participation', function () {
    $fixture = seedLegacyContainmentFixture();
    $pdo = legacyContainmentAppPdo();

    try {
        setLegacyContainmentContext($pdo, (int) $fixture['platformId'], UserRole::SuperAdmin->value, null);
        expect((int) $pdo->query('SELECT count(*) FROM case_studies')->fetchColumn())->toBe(1)
            ->and((int) $pdo->query('SELECT count(*) FROM case_scenes')->fetchColumn())->toBe(1);
        expect(fn () => $pdo->exec("INSERT INTO case_studies (title, difficulty, duration_minutes, is_active, status, created_at, updated_at) VALUES ('Denied', 'beginner', 10, true, 'draft', now(), now())"))->toThrow(PDOException::class)
            ->and(fn () => $pdo->exec("UPDATE case_studies SET title='Denied' WHERE id={$fixture['caseId']}"))->toThrow(PDOException::class)
            ->and(fn () => $pdo->exec("DELETE FROM case_studies WHERE id={$fixture['caseId']}"))->toThrow(PDOException::class)
            ->and(fn () => $pdo->exec("INSERT INTO case_scenes (case_study_id, \"order\", situation, options, created_at, updated_at) VALUES ({$fixture['caseId']}, 2, 'Denied', '[]', now(), now())"))->toThrow(PDOException::class)
            ->and(fn () => $pdo->exec("UPDATE case_scenes SET situation='Denied' WHERE id={$fixture['sceneId']}"))->toThrow(PDOException::class)
            ->and(fn () => $pdo->exec("DELETE FROM case_scenes WHERE id={$fixture['sceneId']}"))->toThrow(PDOException::class);

        setLegacyContainmentContext($pdo, (int) $fixture['learnerId'], UserRole::User->value, (string) $fixture['tenantId']);
        expect((int) $pdo->query('SELECT count(*) FROM case_studies')->fetchColumn())->toBe(1)
            ->and((int) $pdo->query('SELECT count(*) FROM case_scenes')->fetchColumn())->toBe(1);

        setLegacyContainmentContext($pdo, (int) $fixture['otherLearnerId'], UserRole::User->value, (string) $fixture['foreignTenantId']);
        expect((int) $pdo->query('SELECT count(*) FROM case_studies')->fetchColumn())->toBe(0)
            ->and((int) $pdo->query('SELECT count(*) FROM case_scenes')->fetchColumn())->toBe(0);
    } finally {
        cleanupLegacyContainmentFixture($fixture);
    }
});

test('awareness app permits only owner in progress completion and keeps completed evidence immutable', function () {
    $fixture = seedLegacyContainmentFixture();
    $pdo = legacyContainmentAppPdo();

    try {
        setLegacyContainmentContext($pdo, (int) $fixture['learnerId'], UserRole::User->value, (string) $fixture['tenantId']);
        expect((int) $pdo->query('SELECT count(*) FROM case_participations')->fetchColumn())->toBe(1);
        expect(fn () => $pdo->exec("INSERT INTO case_participations (user_id, tenant_id, case_study_id, status, created_at, updated_at) VALUES ({$fixture['learnerId']}, '{$fixture['tenantId']}', {$fixture['caseId']}, 'in_progress', now(), now())"))->toThrow(PDOException::class)
            ->and(fn () => $pdo->exec("UPDATE case_participations SET user_id={$fixture['otherLearnerId']} WHERE id={$fixture['inProgressId']}"))->toThrow(PDOException::class)
            ->and(fn () => $pdo->exec("DELETE FROM case_participations WHERE id={$fixture['inProgressId']}"))->toThrow(PDOException::class);

        $decisions = json_encode([$fixture['sceneId'] => 0], JSON_THROW_ON_ERROR);
        expect($pdo->exec("UPDATE case_participations SET status='completed', score=100, decisions='{$decisions}'::jsonb, completed_at=now(), updated_at=now() WHERE id={$fixture['inProgressId']}"))->toBe(1);
        expect($pdo->exec("UPDATE case_participations SET score=0 WHERE id={$fixture['inProgressId']}"))->toBe(0);

        setLegacyContainmentContext($pdo, (int) $fixture['otherLearnerId'], UserRole::User->value, (string) $fixture['tenantId']);
        expect((int) $pdo->query("SELECT count(*) FROM case_participations WHERE id={$fixture['inProgressId']}")->fetchColumn())->toBe(0)
            ->and((int) $pdo->query("SELECT count(*) FROM case_participations WHERE id={$fixture['completedId']}")->fetchColumn())->toBe(1);
        expect($pdo->exec("UPDATE case_participations SET score=100 WHERE id={$fixture['completedId']}"))->toBe(0);

        setLegacyContainmentContext($pdo, (int) $fixture['foreignLearnerId'], UserRole::User->value, (string) $fixture['foreignTenantId']);
        expect((int) $pdo->query("SELECT count(*) FROM case_participations WHERE id={$fixture['completedId']}")->fetchColumn())->toBe(0)
            ->and((int) $pdo->query("SELECT count(*) FROM case_participations WHERE id={$fixture['foreignCompletedId']}")->fetchColumn())->toBe(1);

        setLegacyContainmentContext($pdo, (int) $fixture['platformId'], UserRole::SuperAdmin->value, null);
        expect((int) $pdo->query('SELECT count(*) FROM case_participations')->fetchColumn())->toBe(0);
    } finally {
        cleanupLegacyContainmentFixture($fixture);
    }
});
