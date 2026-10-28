<?php

use App\Enums\UserRole;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseVersion;
use App\Models\LearningPath;
use App\Models\LearningPathAssignment;
use App\Models\LearningPathAssignmentCourse;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;

function learningPathAssignmentAppPdo(): PDO
{
    return new PDO(
        sprintf('pgsql:host=%s;port=%s;dbname=%s', config('database.connections.pgsql.host'), config('database.connections.pgsql.port'), config('database.connections.pgsql.database')),
        env('DB_APP_USERNAME'), env('DB_APP_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

test('Path assignment tables enforce RLS narrow grants and invoker-only functions', function () {
    $owner = DB::connection('pgsql_owner');

    foreach (['learning_path_assignments', 'learning_path_assignment_courses'] as $table) {
        expect($owner->selectOne('SELECT relrowsecurity FROM pg_class WHERE oid = ?::regclass', [$table])->relrowsecurity)->toBeTrue()
            ->and((bool) $owner->selectOne("SELECT has_table_privilege('awareness_app', ?, 'DELETE') AS allowed", [$table])->allowed)->toBeFalse();
    }

    $definitions = collect($owner->select("SELECT pg_get_functiondef(p.oid) AS definition FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = 'public' AND p.proname IN ('enforce_learning_path_assignment_immutability', 'enforce_learning_path_assignment_course_immutability')"))->pluck('definition')->implode("\n");
    expect($definitions)->not->toContain('SECURITY DEFINER');
});

test('awareness_app isolates Path assignments and snapshots by tenant learner and role', function () {
    $owner = DB::connection('pgsql_owner');
    $tenant = Tenant::on('pgsql_owner')->create(['name' => 'Path Assignment RLS', 'slug' => 'path-assignment-rls-'.uniqid()]);
    $foreignTenant = Tenant::on('pgsql_owner')->create(['name' => 'Foreign Path Assignment RLS', 'slug' => 'foreign-path-assignment-rls-'.uniqid()]);
    $platform = User::on('pgsql_owner')->create(['name' => 'Platform', 'email' => uniqid().'@example.test', 'password' => 'password', 'role' => UserRole::SuperAdmin, 'is_active' => true]);
    $admin = User::on('pgsql_owner')->create(['name' => 'Admin', 'email' => uniqid().'@example.test', 'password' => 'password', 'tenant_id' => $tenant->id, 'role' => UserRole::TenantAdmin, 'is_active' => true]);
    $learner = User::on('pgsql_owner')->create(['name' => 'Learner', 'email' => uniqid().'@example.test', 'password' => 'password', 'tenant_id' => $tenant->id, 'role' => UserRole::User, 'is_active' => true]);
    $otherLearner = User::on('pgsql_owner')->create(['name' => 'Other learner', 'email' => uniqid().'@example.test', 'password' => 'password', 'tenant_id' => $tenant->id, 'role' => UserRole::User, 'is_active' => true]);
    $foreignAdmin = User::on('pgsql_owner')->create(['name' => 'Foreign admin', 'email' => uniqid().'@example.test', 'password' => 'password', 'tenant_id' => $foreignTenant->id, 'role' => UserRole::TenantAdmin, 'is_active' => true]);
    $course = Course::on('pgsql_owner')->forceCreate(['code' => 'path-assignment-rls-'.uniqid(), 'created_by' => $platform->id, 'next_version_number' => 2]);
    $version = CourseVersion::on('pgsql_owner')->forceCreate(['course_id' => $course->id, 'version_number' => 1, 'state' => 'published', 'title' => 'Pinned Course', 'learning_objectives' => [], 'created_by' => $platform->id, 'published_by' => $platform->id, 'published_at' => now()]);
    $course->setConnection('pgsql_owner')->forceFill(['current_published_version_id' => $version->id])->save();
    $path = LearningPath::on('pgsql_owner')->create(['code' => 'path-assignment-rls-'.uniqid(), 'name' => 'RLS Path', 'status' => 'active', 'created_by' => $platform->id, 'updated_by' => $platform->id]);
    $courseAssignment = CourseAssignment::on('pgsql_owner')->forceCreate(['tenant_id' => $tenant->id, 'learner_id' => $learner->id, 'course_id' => $course->id, 'course_version_id' => $version->id, 'assigned_by' => $admin->id, 'status' => 'assigned', 'assigned_at' => now()]);
    $assignment = LearningPathAssignment::on('pgsql_owner')->forceCreate(['tenant_id' => $tenant->id, 'learner_id' => $learner->id, 'learning_path_id' => $path->id, 'path_code_snapshot' => $path->code, 'path_name_snapshot' => $path->name, 'completion_policy' => 'accept_existing_completion', 'status' => 'active', 'assigned_by' => $admin->id, 'assigned_at' => now()]);
    LearningPathAssignmentCourse::on('pgsql_owner')->forceCreate(['learning_path_assignment_id' => $assignment->id, 'tenant_id' => $tenant->id, 'learner_id' => $learner->id, 'course_id' => $course->id, 'course_version_id' => $version->id, 'position' => 1, 'is_required' => true, 'course_assignment_id' => $courseAssignment->id]);
    $pdo = learningPathAssignmentAppPdo();
    $setContext = function (User $actor) use ($pdo): void {
        $statement = $pdo->prepare("SELECT set_config('app.user_id', ?, false), set_config('app.role', ?, false), set_config('app.tenant_id', ?, false)");
        $statement->execute([(string) $actor->id, $actor->role->value, $actor->tenant_id ?? '']);
    };

    try {
        expect($pdo->query('SELECT current_database()')->fetchColumn())->toBe(config('database.connections.pgsql.database'))
            ->and($pdo->query('SELECT current_user')->fetchColumn())->toBe('awareness_app');

        foreach ([$admin, $learner] as $allowed) {
            $setContext($allowed);
            expect((int) $pdo->query('SELECT count(*) FROM learning_path_assignments')->fetchColumn())->toBe(1)
                ->and((int) $pdo->query('SELECT count(*) FROM learning_path_assignment_courses')->fetchColumn())->toBe(1);
        }

        foreach ([$otherLearner, $foreignAdmin, $platform] as $denied) {
            $setContext($denied);
            expect((int) $pdo->query('SELECT count(*) FROM learning_path_assignments')->fetchColumn())->toBe(0)
                ->and((int) $pdo->query('SELECT count(*) FROM learning_path_assignment_courses')->fetchColumn())->toBe(0);
        }

        $setContext($learner);
        expect(fn () => $pdo->exec("DELETE FROM learning_path_assignments WHERE id = {$assignment->id}"))->toThrow(PDOException::class)
            ->and(fn () => $pdo->exec("INSERT INTO learning_path_assignment_courses (learning_path_assignment_id, tenant_id, learner_id, course_id, course_version_id, position, is_required, course_assignment_id, created_at, updated_at) VALUES ({$assignment->id}, '{$tenant->id}', {$learner->id}, {$course->id}, {$version->id}, 2, true, {$courseAssignment->id}, now(), now())"))->toThrow(PDOException::class);
    } finally {
        $owner->statement('ALTER TABLE learning_path_assignment_courses DISABLE TRIGGER USER');
        $owner->table('learning_path_assignment_courses')->where('learning_path_assignment_id', $assignment->id)->delete();
        $owner->statement('ALTER TABLE learning_path_assignment_courses ENABLE TRIGGER USER');
        $owner->table('learning_path_assignments')->where('id', $assignment->id)->delete();
        $owner->table('course_assignments')->where('id', $courseAssignment->id)->delete();
        $owner->table('learning_paths')->where('id', $path->id)->delete();
        $owner->table('courses')->where('id', $course->id)->update(['current_published_version_id' => null]);
        $owner->statement('ALTER TABLE course_versions DISABLE TRIGGER USER');
        $owner->table('course_versions')->where('id', $version->id)->delete();
        $owner->statement('ALTER TABLE course_versions ENABLE TRIGGER USER');
        $owner->table('courses')->where('id', $course->id)->delete();
        User::on('pgsql_owner')->whereIn('id', [$platform->id, $admin->id, $learner->id, $otherLearner->id, $foreignAdmin->id])->forceDelete();
        Tenant::on('pgsql_owner')->whereIn('id', [$tenant->id, $foreignTenant->id])->delete();
    }
});
