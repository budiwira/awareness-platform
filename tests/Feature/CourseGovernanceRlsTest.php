<?php

use App\Enums\UserRole;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;

test('runtime RLS permits active Platform Admin governance and denies other roles and Published mutation', function () {
    $owner = DB::connection('pgsql_owner');
    $platform = User::on('pgsql_owner')->create(['name' => 'Platform', 'email' => uniqid().'@test.local', 'password' => 'password', 'role' => UserRole::SuperAdmin, 'is_active' => true]);
    $inactive = User::on('pgsql_owner')->create(['name' => 'Inactive', 'email' => uniqid().'@test.local', 'password' => 'password', 'role' => UserRole::SuperAdmin, 'is_active' => false]);
    $tenant = Tenant::on('pgsql_owner')->create(['name' => 'Governance Tenant', 'slug' => 'gov-'.uniqid()]);
    $admin = User::on('pgsql_owner')->create(['name' => 'Tenant Admin', 'email' => uniqid().'@test.local', 'password' => 'password', 'tenant_id' => $tenant->id, 'role' => UserRole::TenantAdmin, 'is_active' => true]);
    $learner = User::on('pgsql_owner')->create(['name' => 'Learner', 'email' => uniqid().'@test.local', 'password' => 'password', 'tenant_id' => $tenant->id, 'role' => UserRole::User, 'is_active' => true]);
    $course = Course::on('pgsql_owner')->forceCreate(['code' => 'governance-rls-'.uniqid(), 'created_by' => $platform->id]);
    $draft = CourseVersion::on('pgsql_owner')->forceCreate(['course_id' => $course->id, 'version_number' => 1, 'state' => 'draft', 'title' => 'Draft', 'learning_objectives' => [], 'created_by' => $platform->id]);

    try {
        $pdo = new PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s', config('database.connections.pgsql.host'), config('database.connections.pgsql.port'), config('database.connections.pgsql.database')),
            env('DB_APP_USERNAME'), env('DB_APP_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $context = function (User $actor) use ($pdo): void {
            $statement = $pdo->prepare("SELECT set_config('app.user_id', ?, false), set_config('app.role', ?, false), set_config('app.tenant_id', ?, false)");
            $statement->execute([(string) $actor->id, $actor->role->value, $actor->tenant_id ?? '']);
        };

        foreach ([$admin, $learner, $inactive] as $denied) {
            $context($denied);
            expect(fn () => $pdo->exec("INSERT INTO course_version_references (course_version_id, label, position, created_at, updated_at) VALUES ({$draft->id}, 'Denied', 1, now(), now())"))->toThrow(PDOException::class);
        }

        $context($platform);
        expect($pdo->exec("INSERT INTO course_version_references (course_version_id, label, position, created_at, updated_at) VALUES ({$draft->id}, 'Allowed', 1, now(), now())"))->toBe(1);

        $pdo->beginTransaction();
        try {
            $pdo->exec("UPDATE course_versions SET state = 'published', published_by = {$platform->id}, published_at = now() WHERE id = {$draft->id}");
            expect(fn () => $pdo->exec("UPDATE course_version_references SET label = 'Changed' WHERE course_version_id = {$draft->id}"))->toThrow(PDOException::class);
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    } finally {
        $owner->table('course_version_references')->where('course_version_id', $draft->id)->delete();
        $owner->table('course_versions')->where('id', $draft->id)->delete();
        $owner->table('courses')->where('id', $course->id)->delete();
        User::on('pgsql_owner')->whereIn('id', [$platform->id, $inactive->id, $admin->id, $learner->id])->forceDelete();
        Tenant::on('pgsql_owner')->whereKey($tenant->id)->delete();
    }
});
