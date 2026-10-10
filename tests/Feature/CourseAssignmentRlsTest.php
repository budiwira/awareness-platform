<?php

use App\Enums\UserRole;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;

function courseAssignmentAppPdo(): PDO
{
    return new PDO(
        sprintf('pgsql:host=%s;port=%s;dbname=%s', config('database.connections.pgsql.host'), config('database.connections.pgsql.port'), config('database.connections.pgsql.database')),
        env('DB_APP_USERNAME'),
        env('DB_APP_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

test('course assignment persistence has explicit RLS without runtime delete policies', function () {
    foreach (['course_assignments', 'course_item_completions'] as $table) {
        $relation = DB::selectOne('SELECT relrowsecurity FROM pg_class WHERE oid = ?::regclass', [$table]);
        $commands = collect(DB::select("SELECT cmd FROM pg_policies WHERE schemaname = 'public' AND tablename = ?", [$table]))->pluck('cmd');

        expect($relation->relrowsecurity)->toBeTrue()
            ->and($commands)->toContain('SELECT')
            ->and($commands)->not->toContain('DELETE');
    }
});

test('runtime role isolates course assignments progress and published content by tenant and learner', function () {
    $owner = DB::connection('pgsql_owner');
    $tenant = Tenant::on('pgsql_owner')->create(['name' => 'Assignment RLS', 'slug' => 'assignment-rls-'.uniqid()]);
    $foreignTenant = Tenant::on('pgsql_owner')->create(['name' => 'Foreign Assignment RLS', 'slug' => 'foreign-assignment-rls-'.uniqid()]);
    $platform = User::on('pgsql_owner')->create(['name' => 'Platform', 'email' => uniqid().'@example.test', 'password' => 'password', 'role' => UserRole::SuperAdmin, 'is_active' => true]);
    $admin = User::on('pgsql_owner')->create(['name' => 'Admin', 'email' => uniqid().'@example.test', 'password' => 'password', 'tenant_id' => $tenant->id, 'role' => UserRole::TenantAdmin, 'is_active' => true]);
    $learner = User::on('pgsql_owner')->create(['name' => 'Learner', 'email' => uniqid().'@example.test', 'password' => 'password', 'tenant_id' => $tenant->id, 'role' => UserRole::User, 'is_active' => true]);
    $otherLearner = User::on('pgsql_owner')->create(['name' => 'Other', 'email' => uniqid().'@example.test', 'password' => 'password', 'tenant_id' => $tenant->id, 'role' => UserRole::User, 'is_active' => true]);
    $foreignAdmin = User::on('pgsql_owner')->create(['name' => 'Foreign Admin', 'email' => uniqid().'@example.test', 'password' => 'password', 'tenant_id' => $foreignTenant->id, 'role' => UserRole::TenantAdmin, 'is_active' => true]);
    $package = Package::on('pgsql_owner')->create(['name' => 'Assignment RLS', 'slug' => 'assignment-rls-'.uniqid(), 'price_monthly' => 0, 'max_users' => 10, 'features' => [], 'includes_all_modules' => false, 'is_active' => true, 'is_free' => false]);
    $subscription = Subscription::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'package_id' => $package->id, 'kind' => 'standard', 'status' => 'active', 'started_at' => now()->subMinute()]);

    $pdo = courseAssignmentAppPdo();
    $setContext = function (User $actor) use ($pdo): void {
        $statement = $pdo->prepare("SELECT set_config('app.user_id', ?, false), set_config('app.role', ?, false), set_config('app.tenant_id', ?, false)");
        $statement->execute([(string) $actor->id, $actor->role->value, $actor->tenant_id ?? '']);
    };

    try {
        $pdo->beginTransaction();
        $setContext($platform);
        $courseId = (int) $pdo->query("INSERT INTO courses (code, created_by, created_at, updated_at) VALUES ('rls-course-".uniqid()."', {$platform->id}, now(), now()) RETURNING id")->fetchColumn();
        $versionId = (int) $pdo->query("INSERT INTO course_versions (course_id, version_number, state, title, learning_objectives, created_by, created_at, updated_at) VALUES ({$courseId}, 1, 'draft', 'Published Assignment', '[]', {$platform->id}, now(), now()) RETURNING id")->fetchColumn();
        $moduleId = (int) $pdo->query("INSERT INTO course_modules (course_version_id, title, position, created_at, updated_at) VALUES ({$versionId}, 'Module', 1, now(), now()) RETURNING id")->fetchColumn();
        $itemId = (int) $pdo->query("INSERT INTO learning_items (course_module_id, type, title, position, is_required, created_at, updated_at) VALUES ({$moduleId}, 'article', 'Article Aman', 1, true, now(), now()) RETURNING id")->fetchColumn();
        $pdo->exec("INSERT INTO article_contents (learning_item_id, content_html, created_at, updated_at) VALUES ({$itemId}, '<p>Aman</p>', now(), now())");
        $pdo->exec("UPDATE course_versions SET state='published', published_by={$platform->id}, published_at=now() WHERE id={$versionId}");
        $pdo->exec("UPDATE courses SET current_published_version_id={$versionId} WHERE id={$courseId}");
        $pdo->exec("INSERT INTO package_course (package_id, course_id, created_by, created_at) VALUES ({$package->id}, {$courseId}, {$platform->id}, now())");

        $setContext($admin);
        expect((int) $pdo->query("SELECT count(*) FROM courses WHERE id={$courseId}")->fetchColumn())->toBe(1)
            ->and((int) $pdo->query("SELECT count(*) FROM course_versions WHERE id={$versionId}")->fetchColumn())->toBe(1);
        expect($pdo->query("SELECT id FROM courses WHERE id={$courseId} FOR UPDATE")->fetchColumn())->toBeFalse()
            ->and($pdo->query("SELECT id FROM course_versions WHERE id={$versionId} FOR UPDATE")->fetchColumn())->toBeFalse();
        $assignmentId = (int) $pdo->query("INSERT INTO course_assignments (tenant_id, learner_id, course_id, course_version_id, assigned_by, status, assigned_at, created_at, updated_at) VALUES ('{$tenant->id}', {$learner->id}, {$courseId}, {$versionId}, {$admin->id}, 'assigned', now(), now(), now()) RETURNING id")->fetchColumn();
        expect((int) $pdo->query('SELECT count(*) FROM course_assignments')->fetchColumn())->toBe(1);

        $setContext($otherLearner);
        expect((int) $pdo->query('SELECT count(*) FROM course_assignments')->fetchColumn())->toBe(0)
            ->and((int) $pdo->query('SELECT count(*) FROM learning_items')->fetchColumn())->toBe(0);

        $setContext($foreignAdmin);
        expect((int) $pdo->query('SELECT count(*) FROM course_assignments')->fetchColumn())->toBe(0);

        $setContext($platform);
        expect((int) $pdo->query('SELECT count(*) FROM course_assignments')->fetchColumn())->toBe(0);

        $setContext($learner);
        expect((int) $pdo->query('SELECT count(*) FROM course_assignments')->fetchColumn())->toBe(1)
            ->and((int) $pdo->query("SELECT count(*) FROM learning_items WHERE id={$itemId}")->fetchColumn())->toBe(1)
            ->and((int) $pdo->query("SELECT count(*) FROM article_contents WHERE learning_item_id={$itemId}")->fetchColumn())->toBe(1);
        $pdo->exec("INSERT INTO course_item_completions (course_assignment_id, tenant_id, learning_item_id, completion_method, completed_at, created_at, updated_at) VALUES ({$assignmentId}, '{$tenant->id}', {$itemId}, 'article', now(), now(), now())");
        expect((int) $pdo->query('SELECT count(*) FROM course_item_completions')->fetchColumn())->toBe(1)
            ->and($pdo->exec("DELETE FROM course_item_completions WHERE course_assignment_id={$assignmentId}"))->toBe(0)
            ->and($pdo->exec("DELETE FROM course_assignments WHERE id={$assignmentId}"))->toBe(0);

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
