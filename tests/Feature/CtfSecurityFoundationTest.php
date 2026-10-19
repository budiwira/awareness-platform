<?php

use App\Enums\UserRole;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function ctfFoundationPdo(string $connection): PDO
{
    $config = config("database.connections.{$connection}");
    $username = $connection === 'pgsql' ? env('DB_APP_USERNAME') : $config['username'];
    $password = $connection === 'pgsql' ? env('DB_APP_PASSWORD') : $config['password'];

    return new PDO(
        sprintf('pgsql:host=%s;port=%s;dbname=%s', $config['host'], $config['port'], $config['database']),
        $username,
        $password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

function setCtfFoundationContext(PDO $pdo, string $tenantId, int $userId): void
{
    $statement = $pdo->prepare("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false)");
    $statement->execute([$tenantId, (string) $userId]);
}

function expectCtfFoundationDenied(PDO $pdo, string $sql, array $bindings = []): void
{
    $pdo->beginTransaction();
    try {
        $statement = $pdo->prepare($sql);
        expect(fn () => $statement->execute($bindings))->toThrow(PDOException::class);
    } finally {
        $pdo->rollBack();
    }
}

/** @return array<string, int|string> */
function seedCtfFoundationFixture(): array
{
    $owner = DB::connection('pgsql_owner');
    $tenantId = (string) Str::uuid();
    $foreignTenantId = (string) Str::uuid();

    $owner->table('tenants')->insert([
        ['id' => $tenantId, 'name' => 'CTF Foundation', 'slug' => 'ctf-foundation-'.uniqid(), 'created_at' => now(), 'updated_at' => now()],
        ['id' => $foreignTenantId, 'name' => 'CTF Foundation Foreign', 'slug' => 'ctf-foundation-foreign-'.uniqid(), 'created_at' => now(), 'updated_at' => now()],
    ]);
    $learnerId = $owner->table('users')->insertGetId(['name' => 'CTF Learner', 'email' => uniqid().'@ctf.test', 'password' => 'password', 'role' => UserRole::User->value, 'tenant_id' => $tenantId, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    $otherLearnerId = $owner->table('users')->insertGetId(['name' => 'CTF Other', 'email' => uniqid().'@ctf.test', 'password' => 'password', 'role' => UserRole::User->value, 'tenant_id' => $tenantId, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    $foreignLearnerId = $owner->table('users')->insertGetId(['name' => 'CTF Foreign', 'email' => uniqid().'@ctf.test', 'password' => 'password', 'role' => UserRole::User->value, 'tenant_id' => $foreignTenantId, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

    $challengeId = $owner->table('ctf_challenges')->insertGetId([
        'title' => 'Foundation challenge', 'category' => 'general', 'difficulty' => 'beginner',
        'is_active' => true, 'status' => 'published',
        'lifecycle_state' => 'active', 'awareness_score_weight' => 100, 'awareness_score_enabled' => true,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $publishedVersionId = $owner->table('ctf_challenge_versions')->insertGetId([
        'challenge_id' => $challengeId, 'version_number' => 1, 'state' => 'published', 'title' => 'Published',
        'description' => 'Published definition', 'category' => 'general', 'difficulty' => 'beginner', 'points' => 100,
        'provenance' => 'authored', 'published_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $draftVersionId = $owner->table('ctf_challenge_versions')->insertGetId([
        'challenge_id' => $challengeId, 'version_number' => 2, 'state' => 'draft', 'title' => 'Draft',
        'description' => 'Draft definition', 'category' => 'general', 'difficulty' => 'beginner', 'points' => 120,
        'provenance' => 'authored', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $owner->table('ctf_challenges')->where('id', $challengeId)->update(['current_published_version_id' => $publishedVersionId]);
    foreach ([$publishedVersionId, $draftVersionId] as $versionId) {
        $owner->insert(<<<'SQL'
            INSERT INTO ctf_challenge_version_verifiers
                (challenge_version_id, verifier_algorithm, normalization_version, verification_key_version, verifier, created_at, updated_at)
            VALUES (?, 'hmac-sha256', 'ascii-trim-casefold-v1', 1, decode(?, 'hex'), now(), now())
            SQL, [$versionId, bin2hex(random_bytes(32))]);
    }
    $resultId = $owner->table('ctf_solves')->insertGetId([
        'tenant_id' => $tenantId, 'user_id' => $learnerId, 'challenge_id' => $challengeId,
        'challenge_version_id' => $publishedVersionId, 'awarded_points_snapshot' => 100,
        'grading_version' => 'hmac-v1', 'provenance' => 'authored', 'solved_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $attemptId = $owner->table('ctf_attempts')->insertGetId([
        'tenant_id' => $tenantId, 'user_id' => $learnerId, 'challenge_version_id' => $draftVersionId,
        'outcome' => 'incorrect', 'submitted_at' => now(), 'grading_version' => 'hmac-v1', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return compact('tenantId', 'foreignTenantId', 'learnerId', 'otherLearnerId', 'foreignLearnerId', 'challengeId', 'publishedVersionId', 'draftVersionId', 'resultId', 'attemptId');
}

function cleanupCtfFoundationFixture(array $fixture): void
{
    while (DB::connection()->transactionLevel() > 0) {
        DB::connection()->rollBack();
    }

    $owner = DB::connection('pgsql_owner');
    foreach (['ctf_solves', 'ctf_attempts', 'ctf_challenge_versions'] as $table) {
        $owner->statement("ALTER TABLE {$table} DISABLE TRIGGER USER");
    }
    try {
        $owner->table('ctf_solves')->where('challenge_id', $fixture['challengeId'])->delete();
        $owner->table('ctf_attempts')->whereIn('challenge_version_id', [$fixture['publishedVersionId'], $fixture['draftVersionId']])->delete();
        $owner->table('ctf_challenge_version_verifiers')->whereIn('challenge_version_id', [$fixture['publishedVersionId'], $fixture['draftVersionId']])->delete();
        $owner->table('ctf_challenges')->where('id', $fixture['challengeId'])->update(['current_published_version_id' => null]);
        $owner->table('ctf_challenge_versions')->where('challenge_id', $fixture['challengeId'])->delete();
        $owner->table('ctf_challenges')->where('id', $fixture['challengeId'])->delete();
    } finally {
        foreach (array_reverse(['ctf_solves', 'ctf_attempts', 'ctf_challenge_versions']) as $table) {
            $owner->statement("ALTER TABLE {$table} ENABLE TRIGGER USER");
        }
    }
    $owner->table('users')->whereIn('id', [$fixture['learnerId'], $fixture['otherLearnerId'], $fixture['foreignLearnerId']])->delete();
    $owner->table('tenants')->whereIn('id', [$fixture['tenantId'], $fixture['foreignTenantId']])->delete();
}

test('CTF database roles enforce least privilege boundaries', function () {
    $fixture = seedCtfFoundationFixture();
    $app = ctfFoundationPdo('pgsql');
    $authoring = ctfFoundationPdo('pgsql_ctf_authoring');
    $grader = ctfFoundationPdo('pgsql_ctf_grader');

    try {
        setCtfFoundationContext($app, $fixture['tenantId'], $fixture['learnerId']);
        expectCtfFoundationDenied($app, 'SELECT verifier FROM ctf_challenge_version_verifiers');
        expectCtfFoundationDenied($app, 'DELETE FROM ctf_challenges WHERE id = ?', [$fixture['challengeId']]);
        expectCtfFoundationDenied($app, 'UPDATE ctf_challenge_versions SET title = title WHERE id = ?', [$fixture['publishedVersionId']]);
        expectCtfFoundationDenied($app, 'INSERT INTO ctf_solves (tenant_id,user_id,challenge_id,awarded_points_snapshot,solved_at,provenance) VALUES (?,?,?,?,now(),?)', [$fixture['tenantId'], $fixture['learnerId'], $fixture['challengeId'], 100, 'forged']);
        expectCtfFoundationDenied($app, "INSERT INTO ctf_attempts (tenant_id,user_id,challenge_version_id,outcome,submitted_at,grading_version,created_at,updated_at) VALUES (?,?,?,'incorrect',now(),'forged',now(),now())", [$fixture['tenantId'], $fixture['learnerId'], $fixture['publishedVersionId']]);
        expectCtfFoundationDenied($app, 'UPDATE ctf_solves SET awarded_points_snapshot = 999 WHERE id = ?', [$fixture['resultId']]);
        expectCtfFoundationDenied($app, 'DELETE FROM ctf_solves WHERE id = ?', [$fixture['resultId']]);
        expectCtfFoundationDenied($app, 'UPDATE ctf_attempts SET outcome = ? WHERE id = ?', ['correct', $fixture['attemptId']]);
        expectCtfFoundationDenied($app, 'DELETE FROM ctf_attempts WHERE id = ?', [$fixture['attemptId']]);
        expectCtfFoundationDenied($authoring, 'UPDATE ctf_challenges SET awareness_score_weight = ? WHERE id = ?', [999, $fixture['challengeId']]);
        expectCtfFoundationDenied($authoring, 'UPDATE ctf_challenges SET awareness_score_enabled = ? WHERE id = ?', [false, $fixture['challengeId']]);

        $authoring->beginTransaction();
        expect($authoring->exec("UPDATE ctf_challenges SET title = 'Foundation challenge updated' WHERE id = {$fixture['challengeId']}"))->toBe(1);
        expect($authoring->exec("UPDATE ctf_challenge_versions SET title = 'Draft updated' WHERE id = {$fixture['draftVersionId']}"))->toBe(1);
        $authoring->rollBack();
        expectCtfFoundationDenied($authoring, 'UPDATE ctf_challenge_versions SET title = ? WHERE id = ?', ['Published changed', $fixture['publishedVersionId']]);
        expectCtfFoundationDenied($authoring, 'SELECT * FROM ctf_solves');

        expect((int) $grader->query('SELECT count(*) FROM ctf_challenge_version_verifiers')->fetchColumn())->toBe(2);
        setCtfFoundationContext($grader, $fixture['tenantId'], $fixture['otherLearnerId']);
        $grader->beginTransaction();
        $attempt = $grader->prepare("INSERT INTO ctf_attempts (tenant_id,user_id,challenge_version_id,outcome,submitted_at,grading_version,created_at,updated_at) VALUES (?,?,?,'correct',now(),'hmac-v1',now(),now())");
        expect($attempt->execute([$fixture['tenantId'], $fixture['otherLearnerId'], $fixture['publishedVersionId']]))->toBeTrue();
        $result = $grader->prepare("INSERT INTO ctf_solves (tenant_id,user_id,challenge_id,challenge_version_id,awarded_points_snapshot,grading_version,provenance,solved_at,created_at,updated_at) VALUES (?,?,?,?,100,'hmac-v1','authored',now(),now(),now())");
        expect($result->execute([$fixture['tenantId'], $fixture['otherLearnerId'], $fixture['challengeId'], $fixture['publishedVersionId']]))->toBeTrue();
        expect((int) $grader->query('SELECT count(*) FROM ctf_solves')->fetchColumn())->toBe(1);
        $audit = $grader->prepare("INSERT INTO audit_logs (tenant_id,actor_user_id,action,subject_type,subject_id,properties,created_at) VALUES (?,?, 'ctf.result.created','App\\Models\\CtfSolve','1','{}',now())");
        expect($audit->execute([$fixture['tenantId'], $fixture['otherLearnerId']]))->toBeTrue();
        $grader->rollBack();
        expectCtfFoundationDenied($grader, 'UPDATE ctf_solves SET awarded_points_snapshot = 999 WHERE id = ?', [$fixture['resultId']]);
        expectCtfFoundationDenied($grader, 'DELETE FROM ctf_solves WHERE id = ?', [$fixture['resultId']]);
        expectCtfFoundationDenied($grader, "INSERT INTO ctf_solves (tenant_id,user_id,challenge_id,challenge_version_id,awarded_points_snapshot,grading_version,provenance,solved_at,created_at,updated_at) VALUES (?,?,?,?,999,'hmac-v1','forged',now(),now(),now())", [$fixture['tenantId'], $fixture['otherLearnerId'], $fixture['challengeId'], $fixture['publishedVersionId']]);
        expectCtfFoundationDenied($grader, "INSERT INTO ctf_attempts (tenant_id,user_id,challenge_version_id,outcome,submitted_at,grading_version,created_at,updated_at) VALUES (?,? ,?,'incorrect',now(),'hmac-v1',now(),now())", [$fixture['foreignTenantId'], $fixture['foreignLearnerId'], $fixture['publishedVersionId']]);
        expectCtfFoundationDenied($grader, "INSERT INTO ctf_solves (tenant_id,user_id,challenge_id,challenge_version_id,awarded_points_snapshot,grading_version,provenance,solved_at,created_at,updated_at) VALUES (?,?,?,?,100,'hmac-v1','forged',now(),now(),now())", [$fixture['foreignTenantId'], $fixture['foreignLearnerId'], $fixture['challengeId'], $fixture['publishedVersionId']]);
        expectCtfFoundationDenied($grader, "INSERT INTO audit_logs (tenant_id,actor_user_id,action,subject_type,subject_id,properties,created_at) VALUES (?,?, 'ctf.result.created','App\\Models\\CtfSolve','1','{}',now())", [$fixture['foreignTenantId'], $fixture['foreignLearnerId']]);
        expectCtfFoundationDenied($grader, 'SELECT * FROM audit_logs');
        expectCtfFoundationDenied($grader, 'UPDATE ctf_challenges SET title = title WHERE id = ?', [$fixture['challengeId']]);
    } finally {
        cleanupCtfFoundationFixture($fixture);
    }
});

test('CTF schema enforces version states points uniqueness and evidence-safe foreign keys', function () {
    $fixture = seedCtfFoundationFixture();
    $owner = DB::connection('pgsql_owner');

    try {
        $legacyColumns = $owner->table('information_schema.columns')
            ->where('table_schema', 'public')
            ->where(function ($query): void {
                $query->where(fn ($nested) => $nested->where('table_name', 'ctf_solves')->where('column_name', 'points'))
                    ->orWhere(fn ($nested) => $nested->where('table_name', 'ctf_challenges')->whereIn('column_name', ['points', 'flag_hash']));
            })
            ->count();
        expect($legacyColumns)->toBe(0);

        $publicPrivileges = $owner->table('information_schema.table_privileges')
            ->where('grantee', 'PUBLIC')
            ->whereIn('table_name', ['ctf_challenge_version_verifiers', 'ctf_solves', 'ctf_attempts'])
            ->count();
        expect($publicPrivileges)->toBe(0);

        expect(fn () => $owner->table('ctf_challenge_versions')->insert([
            'challenge_id' => $fixture['challengeId'], 'version_number' => 3, 'state' => 'published', 'title' => 'Second published',
            'category' => 'general', 'difficulty' => 'beginner', 'points' => 100, 'provenance' => 'authored', 'created_at' => now(), 'updated_at' => now(),
        ]))->toThrow(QueryException::class);
        expect(fn () => $owner->table('ctf_challenge_versions')->insert([
            'challenge_id' => $fixture['challengeId'], 'version_number' => 3, 'state' => 'invalid', 'title' => 'Invalid',
            'category' => 'general', 'difficulty' => 'beginner', 'points' => 100, 'provenance' => 'authored', 'created_at' => now(), 'updated_at' => now(),
        ]))->toThrow(QueryException::class);
        expect(fn () => $owner->table('ctf_challenge_versions')->insert([
            'challenge_id' => $fixture['challengeId'], 'version_number' => 3, 'state' => 'draft', 'title' => 'Invalid points',
            'category' => 'general', 'difficulty' => 'beginner', 'points' => 0, 'provenance' => 'authored', 'created_at' => now(), 'updated_at' => now(),
        ]))->toThrow(QueryException::class);
        expect(fn () => $owner->table('ctf_solves')->insert([
            'tenant_id' => $fixture['tenantId'], 'user_id' => $fixture['learnerId'], 'challenge_id' => $fixture['challengeId'],
            'challenge_version_id' => $fixture['draftVersionId'], 'awarded_points_snapshot' => 120,
            'provenance' => 'authored', 'solved_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]))->toThrow(QueryException::class);
        expect(fn () => $owner->table('ctf_challenges')->where('id', $fixture['challengeId'])->delete())->toThrow(QueryException::class);
        expect(fn () => $owner->table('ctf_challenge_versions')->where('id', $fixture['draftVersionId'])->delete())->toThrow(QueryException::class);

        $foreignKeys = collect($owner->select("SELECT conname, pg_get_constraintdef(oid) definition FROM pg_constraint WHERE conrelid IN ('ctf_solves'::regclass, 'ctf_attempts'::regclass) AND contype = 'f'"));
        expect($foreignKeys->pluck('definition')->every(fn (string $definition): bool => str_contains($definition, 'ON DELETE RESTRICT')))->toBeTrue();
    } finally {
        cleanupCtfFoundationFixture($fixture);
    }
});
