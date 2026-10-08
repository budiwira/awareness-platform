<?php

use App\Enums\UserRole;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;

function courseQuizRuntimeAppPdo(): PDO
{
    return new PDO(
        sprintf('pgsql:host=%s;port=%s;dbname=%s', config('database.connections.pgsql.host'), config('database.connections.pgsql.port'), config('database.connections.pgsql.database')),
        env('DB_APP_USERNAME'),
        env('DB_APP_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

test('Course Quiz persistence is additive and keeps legacy ownership nullable-compatible', function () {
    $columns = collect(DB::select(<<<'SQL'
        SELECT column_name, is_nullable
        FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name = 'quiz_attempts'
          AND column_name IN ('course_assignment_id', 'learning_item_id', 'attempt_number')
    SQL))->keyBy('column_name');
    $constraints = collect(DB::select("SELECT conname FROM pg_constraint WHERE conrelid = 'quiz_attempts'::regclass"))->pluck('conname');
    $indexes = collect(DB::select("SELECT indexname FROM pg_indexes WHERE schemaname = 'public' AND tablename = 'quiz_attempts'"))->pluck('indexname');

    expect($columns)->toHaveCount(3)
        ->and($columns->pluck('is_nullable')->unique()->all())->toBe(['YES'])
        ->and($constraints)->toContain('quiz_attempts_owner_check', 'quiz_attempts_attempt_number_check', 'quiz_attempts_course_assignment_tenant_fk')
        ->and($indexes)->toContain('quiz_attempts_course_attempt_number_unique', 'quiz_attempts_one_active_course_item');
});

test('Course Quiz grants are append-only and both runtime tables have scoped RLS', function () {
    foreach (['quiz_attempts', 'course_quiz_attempt_grants'] as $table) {
        $relation = DB::selectOne('SELECT relrowsecurity FROM pg_class WHERE oid = ?::regclass', [$table]);
        expect($relation->relrowsecurity)->toBeTrue();
    }

    $grantCommands = collect(DB::select("SELECT cmd FROM pg_policies WHERE schemaname = 'public' AND tablename = 'course_quiz_attempt_grants'"))->pluck('cmd');
    $attemptPolicies = collect(DB::select("SELECT policyname, qual, with_check FROM pg_policies WHERE schemaname = 'public' AND tablename = 'quiz_attempts'"));

    expect($grantCommands)->toContain('SELECT', 'INSERT')
        ->not->toContain('UPDATE', 'DELETE', 'ALL')
        ->and($attemptPolicies->pluck('policyname'))->toContain(
            'quiz_attempts_legacy_runtime',
            'quiz_attempts_course_select',
            'quiz_attempts_course_insert',
            'quiz_attempts_course_update',
        )
        ->and($attemptPolicies->where('policyname', 'quiz_attempts_course_select')->pluck('qual')->implode(' '))->not->toContain('super_admin');
});

test('Course Quiz learner content policies retain an allowlisted assignment predicate', function () {
    foreach (['quiz_placements', 'quizzes', 'quiz_questions'] as $table) {
        $policies = collect(DB::select("SELECT policyname, cmd, qual FROM pg_policies WHERE schemaname = 'public' AND tablename = ?", [$table]));
        $runtimePolicy = $policies->firstWhere('policyname', $table.'_course_learner_select');

        expect($runtimePolicy)->not->toBeNull()
            ->and($runtimePolicy->cmd)->toBe('SELECT')
            ->and($runtimePolicy->qual)->toContain('course_quiz_runtime_allows_item');
    }
});

test('runtime role isolates Course Quiz attempts by learner tenant and platform boundary', function () {
    $tenant = Tenant::on('pgsql_owner')->create(['name' => 'Quiz RLS', 'slug' => 'quiz-rls-'.uniqid()]);
    $foreignTenant = Tenant::on('pgsql_owner')->create(['name' => 'Quiz RLS Foreign', 'slug' => 'quiz-rls-foreign-'.uniqid()]);
    $platform = User::on('pgsql_owner')->create(['name' => 'Platform', 'email' => uniqid().'@example.test', 'password' => 'password', 'role' => UserRole::SuperAdmin, 'is_active' => true]);
    $admin = User::on('pgsql_owner')->create(['name' => 'Admin', 'email' => uniqid().'@example.test', 'password' => 'password', 'tenant_id' => $tenant->id, 'role' => UserRole::TenantAdmin, 'is_active' => true]);
    $learner = User::on('pgsql_owner')->create(['name' => 'Learner', 'email' => uniqid().'@example.test', 'password' => 'password', 'tenant_id' => $tenant->id, 'role' => UserRole::User, 'is_active' => true]);
    $otherLearner = User::on('pgsql_owner')->create(['name' => 'Other', 'email' => uniqid().'@example.test', 'password' => 'password', 'tenant_id' => $tenant->id, 'role' => UserRole::User, 'is_active' => true]);
    $foreignAdmin = User::on('pgsql_owner')->create(['name' => 'Foreign', 'email' => uniqid().'@example.test', 'password' => 'password', 'tenant_id' => $foreignTenant->id, 'role' => UserRole::TenantAdmin, 'is_active' => true]);
    $package = Package::on('pgsql_owner')->create(['name' => 'Quiz RLS', 'slug' => 'quiz-rls-'.uniqid(), 'price_monthly' => 0, 'max_users' => 10, 'features' => [], 'includes_all_modules' => false, 'is_active' => true, 'is_free' => false]);
    $subscription = Subscription::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'package_id' => $package->id, 'kind' => 'standard', 'status' => 'active', 'started_at' => now()->subMinute()]);
    $pdo = courseQuizRuntimeAppPdo();
    $setContext = function (User $actor) use ($pdo): void {
        $statement = $pdo->prepare("SELECT set_config('app.user_id', ?, false), set_config('app.role', ?, false), set_config('app.tenant_id', ?, false)");
        $statement->execute([(string) $actor->id, $actor->role->value, $actor->tenant_id ?? '']);
    };

    try {
        $pdo->beginTransaction();
        $pdo->exec('SET CONSTRAINTS ALL DEFERRED');
        $setContext($platform);
        $courseId = (int) $pdo->query("INSERT INTO courses (code, created_by, created_at, updated_at) VALUES ('quiz-rls-".uniqid()."', {$platform->id}, now(), now()) RETURNING id")->fetchColumn();
        $versionId = (int) $pdo->query("INSERT INTO course_versions (course_id, version_number, state, title, learning_objectives, created_by, created_at, updated_at) VALUES ({$courseId}, 1, 'draft', 'Quiz RLS', '[]', {$platform->id}, now(), now()) RETURNING id")->fetchColumn();
        $moduleId = (int) $pdo->query("INSERT INTO course_modules (course_version_id, title, position, created_at, updated_at) VALUES ({$versionId}, 'Module', 1, now(), now()) RETURNING id")->fetchColumn();
        $itemId = (int) $pdo->query("INSERT INTO learning_items (course_module_id, type, title, position, is_required, created_at, updated_at) VALUES ({$moduleId}, 'quiz', 'Quiz', 1, true, now(), now()) RETURNING id")->fetchColumn();
        $quizId = (int) $pdo->query("INSERT INTO quizzes (training_module_id, course_version_id, purpose, title, passing_score, duration_minutes, is_active, created_at, updated_at) VALUES (NULL, {$versionId}, NULL, 'Quiz', 100, 15, true, now(), now()) RETURNING id")->fetchColumn();
        $questionId = (int) $pdo->query("INSERT INTO quiz_questions (quiz_id, position, question, options, correct_index, created_at, updated_at) VALUES ({$quizId}, 1, 'A?', '[\"A\",\"B\"]', 0, now(), now()) RETURNING id")->fetchColumn();
        $pdo->exec("INSERT INTO quiz_placements (learning_item_id, quiz_id, purpose, base_attempt_limit, created_at, updated_at) VALUES ({$itemId}, {$quizId}, 'knowledge_check', 1, now(), now())");
        $pdo->exec("UPDATE course_versions SET state='published', published_by={$platform->id}, published_at=now() WHERE id={$versionId}");
        $pdo->exec("UPDATE courses SET current_published_version_id={$versionId} WHERE id={$courseId}");

        $setContext($admin);
        $assignmentId = (int) $pdo->query("INSERT INTO course_assignments (tenant_id, learner_id, course_id, course_version_id, assigned_by, status, assigned_at, created_at, updated_at) VALUES ('{$tenant->id}', {$learner->id}, {$courseId}, {$versionId}, {$admin->id}, 'assigned', now(), now(), now()) RETURNING id")->fetchColumn();
        $setContext($learner);
        $attemptId = (int) $pdo->query("INSERT INTO quiz_attempts (quiz_id, user_id, tenant_id, course_assignment_id, learning_item_id, attempt_number, status, started_at, question_order, option_orders, created_at, updated_at) VALUES ({$quizId}, {$learner->id}, '{$tenant->id}', {$assignmentId}, {$itemId}, 1, 'in_progress', now(), '[{$questionId}]', '{\"{$questionId}\":[0,1]}', now(), now()) RETURNING id")->fetchColumn();
        expect((int) $pdo->query("SELECT count(*) FROM quiz_attempts WHERE id={$attemptId}")->fetchColumn())->toBe(1);
        $setContext($otherLearner);
        expect((int) $pdo->query("SELECT count(*) FROM quiz_attempts WHERE id={$attemptId}")->fetchColumn())->toBe(0);
        $setContext($admin);
        expect((int) $pdo->query("SELECT count(*) FROM quiz_attempts WHERE id={$attemptId}")->fetchColumn())->toBe(1);
        $setContext($foreignAdmin);
        expect((int) $pdo->query("SELECT count(*) FROM quiz_attempts WHERE id={$attemptId}")->fetchColumn())->toBe(0);
        $setContext($platform);
        expect((int) $pdo->query("SELECT count(*) FROM quiz_attempts WHERE id={$attemptId}")->fetchColumn())->toBe(0);
        $pdo->rollBack();
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        Subscription::on('pgsql_owner')->whereKey($subscription->id)->delete();
        Package::on('pgsql_owner')->whereKey($package->id)->delete();
        User::on('pgsql_owner')->whereIn('id', [$platform->id, $admin->id, $learner->id, $otherLearner->id, $foreignAdmin->id])->forceDelete();
        Tenant::on('pgsql_owner')->whereIn('id', [$tenant->id, $foreignTenant->id])->delete();
    }
});
