<?php

use App\Enums\UserRole;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;

function courseEntitlementAppPdo(): PDO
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

test('package Course RLS permits Platform writes and tenant-admin subscription reads only', function () {
    $owner = DB::connection('pgsql_owner');
    $tenant = Tenant::on('pgsql_owner')->create(['name' => 'Course Entitlement RLS', 'slug' => 'course-entitlement-rls-'.uniqid()]);
    $otherTenant = Tenant::on('pgsql_owner')->create(['name' => 'Other Entitlement RLS', 'slug' => 'other-entitlement-rls-'.uniqid()]);
    $platform = User::on('pgsql_owner')->create([
        'name' => 'Entitlement Platform',
        'email' => 'entitlement-platform-'.uniqid().'@example.test',
        'password' => 'password',
        'role' => UserRole::SuperAdmin,
        'is_active' => true,
    ]);
    $tenantAdmin = User::on('pgsql_owner')->create([
        'name' => 'Entitlement Tenant Admin',
        'email' => 'entitlement-tenant-'.uniqid().'@example.test',
        'password' => 'password',
        'role' => UserRole::TenantAdmin,
        'tenant_id' => $tenant->id,
        'is_active' => true,
    ]);
    $otherAdmin = User::on('pgsql_owner')->create([
        'name' => 'Other Entitlement Admin',
        'email' => 'entitlement-other-'.uniqid().'@example.test',
        'password' => 'password',
        'role' => UserRole::TenantAdmin,
        'tenant_id' => $otherTenant->id,
        'is_active' => true,
    ]);
    $learner = User::on('pgsql_owner')->create([
        'name' => 'Entitlement Learner',
        'email' => 'entitlement-learner-'.uniqid().'@example.test',
        'password' => 'password',
        'role' => UserRole::User,
        'tenant_id' => $tenant->id,
        'is_active' => true,
    ]);

    $now = now();
    $packageId = $owner->table('packages')->insertGetId([
        'name' => 'RLS Course Package',
        'slug' => 'rls-course-package-'.uniqid(),
        'price_monthly' => 100,
        'max_users' => 100,
        'features' => '[]',
        'includes_all_modules' => false,
        'is_active' => true,
        'is_free' => false,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $courseId = $owner->table('courses')->insertGetId([
        'code' => 'entitlement-rls-'.uniqid(),
        'created_by' => $platform->id,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $subscriptionId = $owner->table('subscriptions')->insertGetId([
        'tenant_id' => $tenant->id,
        'package_id' => $packageId,
        'status' => 'active',
        'started_at' => $now,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $owner->table('package_course')->insert([
        'package_id' => $packageId,
        'course_id' => $courseId,
        'created_by' => $platform->id,
        'created_at' => $now,
    ]);

    try {
        $pdo = courseEntitlementAppPdo();
        $setContext = function (User $actor) use ($pdo): void {
            $statement = $pdo->prepare("SELECT set_config('app.user_id', ?, false), set_config('app.role', ?, false), set_config('app.tenant_id', ?, false)");
            $statement->execute([(string) $actor->id, $actor->role->value, $actor->tenant_id ?? '']);
        };

        expect((int) $pdo->query('SELECT count(*) FROM package_course')->fetchColumn())->toBe(0);

        $setContext($tenantAdmin);
        expect((int) $pdo->query('SELECT count(*) FROM package_course')->fetchColumn())->toBe(1)
            ->and((int) $pdo->query('SELECT count(*) FROM courses')->fetchColumn())->toBe(0);
        expect($pdo->exec("DELETE FROM package_course WHERE package_id = {$packageId} AND course_id = {$courseId}"))->toBe(0);

        $setContext($otherAdmin);
        expect((int) $pdo->query('SELECT count(*) FROM package_course')->fetchColumn())->toBe(0);

        $setContext($learner);
        expect((int) $pdo->query('SELECT count(*) FROM package_course')->fetchColumn())->toBe(0);

        $setContext($platform);
        expect((int) $pdo->query('SELECT count(*) FROM package_course')->fetchColumn())->toBe(1);
    } finally {
        $owner->table('package_course')->where('package_id', $packageId)->where('course_id', $courseId)->delete();
        $owner->table('subscriptions')->where('id', $subscriptionId)->delete();
        $owner->table('courses')->where('id', $courseId)->delete();
        $owner->table('packages')->where('id', $packageId)->delete();
        User::on('pgsql_owner')->whereIn('id', [$platform->id, $tenantAdmin->id, $otherAdmin->id, $learner->id])->forceDelete();
        Tenant::on('pgsql_owner')->whereIn('id', [$tenant->id, $otherTenant->id])->delete();
    }
});
