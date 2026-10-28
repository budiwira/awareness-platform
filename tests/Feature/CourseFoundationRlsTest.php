<?php

use App\Enums\UserRole;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;

function courseFoundationAppPdo(): PDO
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

test('course foundation RLS keeps platform authoring and only adds narrow runtime reads', function () {
    $expected = [
        'courses' => ['courses_assigned_learner_select', 'courses_platform_authoring', 'courses_tenant_assignment_select'],
        'course_versions' => ['course_versions_assigned_learner_select', 'course_versions_assigned_tenant_admin_select', 'course_versions_platform_authoring', 'course_versions_program_tenant_admin_select', 'course_versions_targeted_remediation_learner_select', 'course_versions_tenant_assignment_select'],
        'course_modules' => ['course_modules_assigned_learner_select', 'course_modules_assigned_tenant_admin_select', 'course_modules_platform_authoring'],
    ];

    foreach ($expected as $table => $expectedPolicies) {
        $relation = DB::selectOne(
            'SELECT relrowsecurity FROM pg_class WHERE oid = ?::regclass',
            [$table],
        );
        $policies = DB::select(
            "SELECT policyname FROM pg_policies WHERE schemaname = 'public' AND tablename = ? ORDER BY policyname",
            [$table],
        );

        expect($relation->relrowsecurity)->toBeTrue()
            ->and(collect($policies)->pluck('policyname')->all())->toBe($expectedPolicies);
    }
});

test('runtime role cannot bypass course RLS and only active platform context can access foundation rows', function () {
    $owner = DB::connection('pgsql_owner');
    $tenant = Tenant::on('pgsql_owner')->create(['name' => 'Course RLS', 'slug' => 'course-rls-'.uniqid()]);
    $platform = User::on('pgsql_owner')->create([
        'name' => 'Platform Course Author',
        'email' => 'course-platform-'.uniqid().'@example.test',
        'password' => 'password',
        'role' => UserRole::SuperAdmin,
        'is_active' => true,
    ]);
    $inactivePlatform = User::on('pgsql_owner')->create([
        'name' => 'Inactive Platform Author',
        'email' => 'course-inactive-'.uniqid().'@example.test',
        'password' => 'password',
        'role' => UserRole::SuperAdmin,
        'is_active' => false,
    ]);
    $tenantAdmin = User::on('pgsql_owner')->create([
        'name' => 'Tenant Course Admin',
        'email' => 'course-tenant-'.uniqid().'@example.test',
        'password' => 'password',
        'role' => UserRole::TenantAdmin,
        'tenant_id' => $tenant->id,
        'is_active' => true,
    ]);
    $learner = User::on('pgsql_owner')->create([
        'name' => 'Course Learner',
        'email' => 'course-learner-'.uniqid().'@example.test',
        'password' => 'password',
        'role' => UserRole::User,
        'tenant_id' => $tenant->id,
        'is_active' => true,
    ]);
    $courseId = $owner->table('courses')->insertGetId([
        'code' => 'rls-foundation-'.uniqid(),
        'created_by' => $platform->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $versionId = $owner->table('course_versions')->insertGetId([
        'course_id' => $courseId,
        'version_number' => 1,
        'state' => 'draft',
        'title' => 'Draft Rahasia',
        'learning_objectives' => '[]',
        'created_by' => $platform->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $owner->table('course_modules')->insert([
        'course_version_id' => $versionId,
        'title' => 'Modul Rahasia',
        'position' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    try {
        $pdo = courseFoundationAppPdo();
        $role = $pdo->query('SELECT rolsuper, rolbypassrls FROM pg_roles WHERE rolname = current_user')->fetch(PDO::FETCH_ASSOC);
        $owners = $pdo->query("SELECT DISTINCT tableowner FROM pg_tables WHERE schemaname = 'public' AND tablename IN ('courses', 'course_versions', 'course_modules')")
            ->fetchAll(PDO::FETCH_COLUMN);

        expect($role['rolsuper'])->toBeFalse()
            ->and($role['rolbypassrls'])->toBeFalse()
            ->and($owners)->not->toContain((string) $pdo->query('SELECT current_user')->fetchColumn())
            ->and((int) $pdo->query('SELECT count(*) FROM courses')->fetchColumn())->toBe(0);

        $setContext = function (User $actor) use ($pdo): void {
            $statement = $pdo->prepare("SELECT set_config('app.user_id', ?, false), set_config('app.role', ?, false), set_config('app.tenant_id', ?, false)");
            $statement->execute([(string) $actor->id, $actor->role->value, $actor->tenant_id ?? '']);
        };

        $setContext($tenantAdmin);
        expect((int) $pdo->query('SELECT count(*) FROM courses')->fetchColumn())->toBe(0)
            ->and((int) $pdo->query('SELECT count(*) FROM course_versions')->fetchColumn())->toBe(0)
            ->and((int) $pdo->query('SELECT count(*) FROM course_modules')->fetchColumn())->toBe(0);
        expect(fn () => $pdo->exec("INSERT INTO courses (code, created_by, created_at, updated_at) VALUES ('tenant-spoof', {$tenantAdmin->id}, now(), now())"))
            ->toThrow(PDOException::class);

        $setContext($learner);
        expect((int) $pdo->query('SELECT count(*) FROM courses')->fetchColumn())->toBe(0);

        $setContext($inactivePlatform);
        expect((int) $pdo->query('SELECT count(*) FROM courses')->fetchColumn())->toBe(0);

        $setContext($platform);
        expect((int) $pdo->query('SELECT count(*) FROM courses')->fetchColumn())->toBe(1)
            ->and((int) $pdo->query('SELECT count(*) FROM course_versions')->fetchColumn())->toBe(1)
            ->and((int) $pdo->query('SELECT count(*) FROM course_modules')->fetchColumn())->toBe(1);
        $insert = $pdo->prepare('INSERT INTO courses (code, created_by, created_at, updated_at) VALUES (?, ?, now(), now()) RETURNING id');
        $insert->execute(['platform-created-'.uniqid(), $platform->id]);
        $platformCourseId = (int) $insert->fetchColumn();
        expect($platformCourseId)->toBeGreaterThan(0);
    } finally {
        $owner->table('course_modules')->where('course_version_id', $versionId)->delete();
        $owner->table('course_versions')->where('id', $versionId)->delete();
        $owner->table('courses')->whereIn('created_by', [$platform->id, $tenantAdmin->id])->delete();
        User::on('pgsql_owner')->whereIn('id', [$platform->id, $inactivePlatform->id, $tenantAdmin->id, $learner->id])->forceDelete();
        Tenant::on('pgsql_owner')->whereKey($tenant->id)->delete();
    }
});
