<?php

use App\Enums\UserRole;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;

function learningEvidenceAppPdo(): PDO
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

test('assessment placement reporting policy is select only and changes no table structure', function (): void {
    $policy = DB::selectOne(<<<'SQL'
        SELECT cmd, qual, with_check
        FROM pg_policies
        WHERE schemaname = 'public'
          AND tablename = 'quiz_placements'
          AND policyname = 'quiz_placements_tenant_reporting_select'
    SQL);
    $columns = collect(DB::select(<<<'SQL'
        SELECT column_name
        FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name = 'quiz_placements'
        ORDER BY ordinal_position
    SQL))->pluck('column_name')->all();

    expect($policy)->not->toBeNull()
        ->and($policy->cmd)->toBe('SELECT')
        ->and($policy->with_check)->toBeNull()
        ->and($policy->qual)->toContain('actor.role')
        ->and($policy->qual)->toContain("'tenant_admin'")
        ->and($policy->qual)->toContain('actor.is_active')
        ->and($policy->qual)->toContain('actor.deleted_at IS NULL')
        ->and($columns)->toBe([
            'learning_item_id', 'quiz_id', 'purpose', 'base_attempt_limit', 'learner_instructions', 'created_at', 'updated_at',
        ]);
});

test('awareness_app exposes assigned placement metadata only to a valid same tenant admin', function (): void {
    $owner = DB::connection('pgsql_owner');
    $tenant = Tenant::on('pgsql_owner')->create(['name' => 'Evidence RLS', 'slug' => 'evidence-rls-'.uniqid()]);
    $foreignTenant = Tenant::on('pgsql_owner')->create(['name' => 'Foreign Evidence RLS', 'slug' => 'foreign-evidence-rls-'.uniqid()]);
    $platform = User::on('pgsql_owner')->create([
        'name' => 'Platform Evidence', 'email' => uniqid().'@example.test', 'password' => 'password',
        'role' => UserRole::SuperAdmin, 'is_active' => true,
    ]);
    $admin = User::on('pgsql_owner')->create([
        'name' => 'Evidence Admin', 'email' => uniqid().'@example.test', 'password' => 'password',
        'tenant_id' => $tenant->id, 'role' => UserRole::TenantAdmin, 'is_active' => true,
    ]);
    $inactiveAdmin = User::on('pgsql_owner')->create([
        'name' => 'Inactive Evidence Admin', 'email' => uniqid().'@example.test', 'password' => 'password',
        'tenant_id' => $tenant->id, 'role' => UserRole::TenantAdmin, 'is_active' => false,
    ]);
    $deletedAdmin = User::on('pgsql_owner')->create([
        'name' => 'Deleted Evidence Admin', 'email' => uniqid().'@example.test', 'password' => 'password',
        'tenant_id' => $tenant->id, 'role' => UserRole::TenantAdmin, 'is_active' => true,
    ]);
    $deletedAdmin->delete();
    $learner = User::on('pgsql_owner')->create([
        'name' => 'Evidence Learner', 'email' => uniqid().'@example.test', 'password' => 'password',
        'tenant_id' => $tenant->id, 'role' => UserRole::User, 'is_active' => true,
    ]);
    $foreignAdmin = User::on('pgsql_owner')->create([
        'name' => 'Foreign Evidence Admin', 'email' => uniqid().'@example.test', 'password' => 'password',
        'tenant_id' => $foreignTenant->id, 'role' => UserRole::TenantAdmin, 'is_active' => true,
    ]);
    $pdo = learningEvidenceAppPdo();
    $setContext = function (string $userId, string $role, string $tenantId) use ($pdo): void {
        $statement = $pdo->prepare("SELECT set_config('app.user_id', ?, false), set_config('app.role', ?, false), set_config('app.tenant_id', ?, false)");
        $statement->execute([$userId, $role, $tenantId]);
    };

    $courseId = null;
    $versionId = null;
    $moduleId = null;
    $itemId = null;
    $quizId = null;
    $questionId = null;
    $assignmentId = null;

    try {
        $owner->beginTransaction();
        $owner->statement('SET CONSTRAINTS ALL DEFERRED');

        $now = now();
        $courseId = $owner->table('courses')->insertGetId([
            'code' => 'evidence-rls-'.uniqid(), 'created_by' => $platform->id, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $versionId = $owner->table('course_versions')->insertGetId([
            'course_id' => $courseId, 'version_number' => 1, 'state' => 'draft', 'title' => 'Evidence RLS Course',
            'learning_objectives' => '[]', 'created_by' => $platform->id, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $moduleId = $owner->table('course_modules')->insertGetId([
            'course_version_id' => $versionId, 'title' => 'Evidence Module', 'position' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $itemId = $owner->table('learning_items')->insertGetId([
            'course_module_id' => $moduleId, 'type' => 'quiz', 'title' => 'Evidence Posttest', 'position' => 1,
            'is_required' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $quizId = $owner->table('quizzes')->insertGetId([
            'training_module_id' => null, 'course_version_id' => $versionId, 'purpose' => null,
            'title' => 'Evidence Quiz', 'passing_score' => 80, 'is_active' => true,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $questionId = $owner->table('quiz_questions')->insertGetId([
            'quiz_id' => $quizId, 'position' => 1, 'question' => 'Secret reporting question?',
            'options' => '["A","B"]', 'correct_index' => 1, 'explanation' => 'Secret explanation',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $owner->table('quiz_placements')->insert([
            'learning_item_id' => $itemId, 'quiz_id' => $quizId, 'purpose' => 'posttest',
            'base_attempt_limit' => 3, 'learner_instructions' => 'Internal learner instruction',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $assignmentId = $owner->table('course_assignments')->insertGetId([
            'tenant_id' => $tenant->id, 'learner_id' => $learner->id, 'course_id' => $courseId,
            'course_version_id' => $versionId, 'assigned_by' => $admin->id, 'status' => 'assigned',
            'assigned_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $owner->statement('SET CONSTRAINTS ALL IMMEDIATE');
        $owner->commit();

        expect($pdo->query('SELECT current_user')->fetchColumn())->toBe('awareness_app');

        $setContext((string) $admin->id, 'tenant_admin', (string) $tenant->id);
        expect((int) $pdo->query("SELECT count(*) FROM quiz_placements WHERE learning_item_id = {$itemId}")->fetchColumn())->toBe(1)
            ->and((int) $pdo->query("SELECT count(*) FROM quiz_questions WHERE id = {$questionId}")->fetchColumn())->toBe(0)
            ->and($pdo->exec("UPDATE quiz_placements SET purpose = 'pretest' WHERE learning_item_id = {$itemId}"))->toBe(0);

        $setContext((string) $foreignAdmin->id, 'tenant_admin', (string) $foreignTenant->id);
        expect((int) $pdo->query("SELECT count(*) FROM quiz_placements WHERE learning_item_id = {$itemId}")->fetchColumn())->toBe(0);

        $setContext((string) $learner->id, 'user', (string) $tenant->id);
        expect((int) $pdo->query("SELECT count(*) FROM quiz_placements WHERE learning_item_id = {$itemId}")->fetchColumn())->toBe(0);

        foreach ([$inactiveAdmin, $deletedAdmin] as $invalidAdmin) {
            $setContext((string) $invalidAdmin->id, 'tenant_admin', (string) $tenant->id);
            expect((int) $pdo->query("SELECT count(*) FROM quiz_placements WHERE learning_item_id = {$itemId}")->fetchColumn())->toBe(0);
        }

        $setContext('999999999', 'tenant_admin', (string) $tenant->id);
        expect((int) $pdo->query("SELECT count(*) FROM quiz_placements WHERE learning_item_id = {$itemId}")->fetchColumn())->toBe(0);

        $setContext((string) $learner->id, 'tenant_admin', (string) $tenant->id);
        expect((int) $pdo->query("SELECT count(*) FROM quiz_placements WHERE learning_item_id = {$itemId}")->fetchColumn())->toBe(0);

        $setContext((string) $admin->id, 'tenant_admin', (string) $foreignTenant->id);
        expect((int) $pdo->query("SELECT count(*) FROM quiz_placements WHERE learning_item_id = {$itemId}")->fetchColumn())->toBe(0);

        $setContext('', '', '');
        expect((int) $pdo->query("SELECT count(*) FROM quiz_placements WHERE learning_item_id = {$itemId}")->fetchColumn())->toBe(0);

        expect($assignmentId)->toBeGreaterThan(0);
    } finally {
        if ($owner->transactionLevel() > 0) {
            $owner->rollBack();
        }
        $owner->beginTransaction();
        $owner->statement('SET CONSTRAINTS ALL DEFERRED');
        if ($assignmentId !== null) {
            $owner->table('course_assignments')->where('id', $assignmentId)->delete();
        }
        if ($itemId !== null) {
            $owner->table('quiz_placements')->where('learning_item_id', $itemId)->delete();
        }
        if ($questionId !== null) {
            $owner->table('quiz_questions')->where('id', $questionId)->delete();
        }
        if ($quizId !== null) {
            $owner->table('quizzes')->where('id', $quizId)->delete();
        }
        if ($itemId !== null) {
            $owner->table('learning_items')->where('id', $itemId)->delete();
        }
        if ($moduleId !== null) {
            $owner->table('course_modules')->where('id', $moduleId)->delete();
        }
        if ($versionId !== null) {
            $owner->table('course_versions')->where('id', $versionId)->delete();
        }
        if ($courseId !== null) {
            $owner->table('courses')->where('id', $courseId)->delete();
        }
        User::on('pgsql_owner')->withTrashed()->whereIn('id', [
            $platform->id, $admin->id, $inactiveAdmin->id, $deletedAdmin->id, $learner->id, $foreignAdmin->id,
        ])->forceDelete();
        Tenant::on('pgsql_owner')->whereIn('id', [$tenant->id, $foreignTenant->id])->delete();
        $owner->statement('SET CONSTRAINTS ALL IMMEDIATE');
        $owner->commit();
    }
});
