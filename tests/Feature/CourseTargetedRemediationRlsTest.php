<?php

use App\Enums\UserRole;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseModule;
use App\Models\CourseTargetedRemediation;
use App\Models\CourseVersion;
use App\Models\LearningItem;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\QuizPlacement;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;

function targetedRemediationAppPdo(): PDO
{
    return new PDO(
        sprintf('pgsql:host=%s;port=%s;dbname=%s', config('database.connections.pgsql.host'), config('database.connections.pgsql.port'), config('database.connections.pgsql.database')),
        env('DB_APP_USERNAME'), env('DB_APP_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

test('targeted remediation table has initial RLS narrow grants and no security definer', function () {
    $owner = DB::connection('pgsql_owner');
    expect($owner->selectOne("SELECT relrowsecurity FROM pg_class WHERE oid = 'course_targeted_remediations'::regclass")->relrowsecurity)->toBeTrue()
        ->and((bool) $owner->selectOne("SELECT has_table_privilege('awareness_app', 'course_targeted_remediations', 'DELETE') AS allowed")->allowed)->toBeFalse();
    $definition = $owner->selectOne("SELECT pg_get_functiondef(p.oid) AS definition FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = 'public' AND p.proname = 'enforce_course_targeted_remediation_integrity'")->definition;
    expect($definition)->not->toContain('SECURITY DEFINER');
});

test('awareness_app isolates remediation reads and allows only Tenant Admin lifecycle writes', function () {
    $owner = DB::connection('pgsql_owner');
    $tenant = Tenant::on('pgsql_owner')->create(['name' => 'Remediation RLS', 'slug' => 'remediation-rls-'.uniqid()]);
    $foreignTenant = Tenant::on('pgsql_owner')->create(['name' => 'Foreign Remediation RLS', 'slug' => 'foreign-remediation-rls-'.uniqid()]);
    $platform = User::on('pgsql_owner')->create(['name' => 'Platform', 'email' => uniqid().'@example.test', 'password' => 'password', 'role' => UserRole::SuperAdmin, 'is_active' => true]);
    $admin = User::on('pgsql_owner')->create(['name' => 'Admin', 'email' => uniqid().'@example.test', 'password' => 'password', 'tenant_id' => $tenant->id, 'role' => UserRole::TenantAdmin, 'is_active' => true]);
    $learner = User::on('pgsql_owner')->create(['name' => 'Learner', 'email' => uniqid().'@example.test', 'password' => 'password', 'tenant_id' => $tenant->id, 'role' => UserRole::User, 'is_active' => true]);
    $otherLearner = User::on('pgsql_owner')->create(['name' => 'Other', 'email' => uniqid().'@example.test', 'password' => 'password', 'tenant_id' => $tenant->id, 'role' => UserRole::User, 'is_active' => true]);
    $foreignAdmin = User::on('pgsql_owner')->create(['name' => 'Foreign', 'email' => uniqid().'@example.test', 'password' => 'password', 'tenant_id' => $foreignTenant->id, 'role' => UserRole::TenantAdmin, 'is_active' => true]);

    $sourceCourse = Course::on('pgsql_owner')->forceCreate(['code' => 'rls-source-'.uniqid(), 'created_by' => $platform->id]);
    $sourceVersion = CourseVersion::on('pgsql_owner')->forceCreate(['course_id' => $sourceCourse->id, 'version_number' => 1, 'state' => 'draft', 'title' => 'RLS Source', 'learning_objectives' => [], 'created_by' => $platform->id]);
    $module = CourseModule::on('pgsql_owner')->forceCreate(['course_version_id' => $sourceVersion->id, 'title' => 'RLS Module', 'position' => 1]);
    [$item, $quiz] = $owner->transaction(function () use ($owner, $module, $sourceVersion): array {
        $item = LearningItem::on('pgsql_owner')->forceCreate(['course_module_id' => $module->id, 'type' => 'quiz', 'title' => 'RLS Quiz', 'position' => 1, 'is_required' => true]);
        $quiz = Quiz::on('pgsql_owner')->forceCreate(['training_module_id' => null, 'course_version_id' => $sourceVersion->id, 'purpose' => null, 'title' => 'RLS Quiz', 'passing_score' => 100, 'duration_minutes' => 5, 'is_active' => true]);
        QuizPlacement::on('pgsql_owner')->forceCreate(['learning_item_id' => $item->id, 'quiz_id' => $quiz->id, 'purpose' => 'posttest', 'base_attempt_limit' => 1]);
        $owner->statement('SET CONSTRAINTS ALL IMMEDIATE');
        $owner->statement('SET CONSTRAINTS ALL DEFERRED');

        return [$item, $quiz];
    });
    $sourceVersion->setConnection('pgsql_owner')->forceFill(['state' => 'published', 'published_by' => $platform->id, 'published_at' => now()])->save();
    $sourceCourse->setConnection('pgsql_owner')->forceFill(['current_published_version_id' => $sourceVersion->id])->save();

    $targetCourse = Course::on('pgsql_owner')->forceCreate(['code' => 'rls-target-'.uniqid(), 'created_by' => $platform->id]);
    $targetVersion = CourseVersion::on('pgsql_owner')->forceCreate(['course_id' => $targetCourse->id, 'version_number' => 1, 'state' => 'published', 'title' => 'RLS Target', 'learning_objectives' => [], 'created_by' => $platform->id, 'published_by' => $platform->id, 'published_at' => now()]);
    $targetCourse->setConnection('pgsql_owner')->forceFill(['current_published_version_id' => $targetVersion->id])->save();
    $sourceAssignment = CourseAssignment::on('pgsql_owner')->forceCreate(['tenant_id' => $tenant->id, 'learner_id' => $learner->id, 'course_id' => $sourceCourse->id, 'course_version_id' => $sourceVersion->id, 'assigned_by' => $admin->id, 'status' => 'needs_attention', 'assigned_at' => now()->subMinute(), 'started_at' => now()->subMinute()]);
    $targetAssignment = CourseAssignment::on('pgsql_owner')->forceCreate(['tenant_id' => $tenant->id, 'learner_id' => $learner->id, 'course_id' => $targetCourse->id, 'course_version_id' => $targetVersion->id, 'assigned_by' => $admin->id, 'status' => 'cancelled', 'assigned_at' => now()->subMinute(), 'cancelled_at' => now(), 'cancelled_by' => $admin->id, 'cancellation_reason' => 'Target tidak lagi tersedia.']);
    $attempt = QuizAttempt::on('pgsql_owner')->forceCreate(['quiz_id' => $quiz->id, 'user_id' => $learner->id, 'tenant_id' => $tenant->id, 'course_assignment_id' => $sourceAssignment->id, 'learning_item_id' => $item->id, 'attempt_number' => 1, 'status' => 'submitted', 'started_at' => now()->subMinute(), 'submitted_at' => now(), 'score' => 0, 'passed' => false, 'answers' => [], 'question_order' => [], 'option_orders' => []]);
    $remediation = CourseTargetedRemediation::on('pgsql_owner')->forceCreate(['tenant_id' => $tenant->id, 'learner_id' => $learner->id, 'source_course_assignment_id' => $sourceAssignment->id, 'source_learning_item_id' => $item->id, 'source_quiz_attempt_id' => $attempt->id, 'source_course_id' => $sourceCourse->id, 'source_course_version_id' => $sourceVersion->id, 'target_course_id' => $targetCourse->id, 'target_course_version_id' => $targetVersion->id, 'target_course_assignment_id' => $targetAssignment->id, 'reason' => 'RLS internal reason.', 'status' => 'active', 'assigned_by' => $admin->id, 'assigned_at' => now()]);

    $pdo = targetedRemediationAppPdo();
    $setContext = function (User $actor) use ($pdo): void {
        $statement = $pdo->prepare("SELECT set_config('app.user_id', ?, false), set_config('app.role', ?, false), set_config('app.tenant_id', ?, false)");
        $statement->execute([(string) $actor->id, $actor->role->value, $actor->tenant_id ?? '']);
    };

    try {
        expect($pdo->query('SELECT current_database()')->fetchColumn())->toBe(config('database.connections.pgsql.database'))
            ->and($pdo->query('SELECT current_user')->fetchColumn())->toBe('awareness_app');
        foreach ([$admin, $learner] as $allowed) {
            $setContext($allowed);
            expect((int) $pdo->query('SELECT count(*) FROM course_targeted_remediations')->fetchColumn())->toBe(1);
        }
        foreach ([$otherLearner, $foreignAdmin, $platform] as $denied) {
            $setContext($denied);
            expect((int) $pdo->query('SELECT count(*) FROM course_targeted_remediations')->fetchColumn())->toBe(0);
        }

        $setContext($learner);
        expect((int) $pdo->query("SELECT count(*) FROM course_versions WHERE id = {$targetVersion->id}")->fetchColumn())->toBe(1)
            ->and($pdo->exec("UPDATE course_targeted_remediations SET reason = 'learner write' WHERE id = {$remediation->id}"))->toBe(0)
            ->and(fn () => $pdo->exec("DELETE FROM course_targeted_remediations WHERE id = {$remediation->id}"))->toThrow(PDOException::class);

        $setContext($otherLearner);
        expect((int) $pdo->query("SELECT count(*) FROM course_versions WHERE id = {$targetVersion->id}")->fetchColumn())->toBe(0);

        $setContext($admin);
        expect($pdo->exec("UPDATE course_targeted_remediations SET status='cancelled', cancelled_at=CURRENT_TIMESTAMP, cancelled_by={$admin->id}, cancellation_reason='RLS cancellation.', updated_at=CURRENT_TIMESTAMP WHERE id={$remediation->id}"))->toBe(1);
        $insert = $pdo->prepare('INSERT INTO course_targeted_remediations (tenant_id, learner_id, source_course_assignment_id, source_learning_item_id, source_quiz_attempt_id, source_course_id, source_course_version_id, target_course_id, target_course_version_id, target_course_assignment_id, reason, status, assigned_by, assigned_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)');
        expect($insert->execute([$tenant->id, $learner->id, $sourceAssignment->id, $item->id, $attempt->id, $sourceCourse->id, $sourceVersion->id, $targetCourse->id, $targetVersion->id, $targetAssignment->id, 'RLS replacement.', 'active', $admin->id]))->toBeTrue();
    } finally {
        $triggerTables = ['course_targeted_remediations', 'quiz_attempts', 'quiz_placements', 'quizzes', 'course_assignments', 'learning_items', 'course_modules', 'course_versions'];
        foreach ($triggerTables as $table) {
            $owner->statement("ALTER TABLE {$table} DISABLE TRIGGER USER");
        }
        $owner->table('course_targeted_remediations')->where('tenant_id', $tenant->id)->delete();
        $owner->table('quiz_attempts')->where('id', $attempt->id)->delete();
        $owner->table('quiz_placements')->where('learning_item_id', $item->id)->delete();
        $owner->table('quizzes')->where('id', $quiz->id)->delete();
        $owner->table('course_assignments')->whereIn('id', [$sourceAssignment->id, $targetAssignment->id])->delete();
        $owner->table('learning_items')->where('id', $item->id)->delete();
        $owner->table('course_modules')->where('id', $module->id)->delete();
        $owner->table('courses')->whereIn('id', [$sourceCourse->id, $targetCourse->id])->update(['current_published_version_id' => null]);
        $owner->table('course_versions')->whereIn('id', [$sourceVersion->id, $targetVersion->id])->delete();
        $owner->table('courses')->whereIn('id', [$sourceCourse->id, $targetCourse->id])->delete();
        User::on('pgsql_owner')->whereIn('id', [$platform->id, $admin->id, $learner->id, $otherLearner->id, $foreignAdmin->id])->forceDelete();
        Tenant::on('pgsql_owner')->whereIn('id', [$tenant->id, $foreignTenant->id])->delete();
        foreach (array_reverse($triggerTables) as $table) {
            $owner->statement("ALTER TABLE {$table} ENABLE TRIGGER USER");
        }
    }
});
