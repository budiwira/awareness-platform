<?php

use App\Enums\UserRole;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;

function organizationSetContext(PDO $pdo, User $actor): void
{
    $statement = $pdo->prepare("SELECT set_config('app.user_id', ?, false), set_config('app.role', ?, false), set_config('app.tenant_id', ?, false)");
    $statement->execute([(string) $actor->id, $actor->role->value, $actor->tenant_id ?? '']);
}

test('awareness app restricts Organization reads and mutations to active same tenant admin', function () {
    $tenant = Tenant::on('pgsql_owner')->create(['name' => 'Organization A', 'slug' => 'organization-a-'.uniqid()]);
    $foreign = Tenant::on('pgsql_owner')->create(['name' => 'Organization B', 'slug' => 'organization-b-'.uniqid()]);
    $admin = User::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'name' => 'Admin A', 'email' => uniqid().'@test.local', 'password' => 'password', 'role' => UserRole::TenantAdmin, 'is_active' => true]);
    $foreignAdmin = User::on('pgsql_owner')->create(['tenant_id' => $foreign->id, 'name' => 'Admin B', 'email' => uniqid().'@test.local', 'password' => 'password', 'role' => UserRole::TenantAdmin, 'is_active' => true]);
    $learner = User::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'name' => 'Learner', 'email' => uniqid().'@test.local', 'password' => 'password', 'role' => UserRole::User, 'is_active' => true]);
    $inactive = User::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'name' => 'Inactive', 'email' => uniqid().'@test.local', 'password' => 'password', 'role' => UserRole::TenantAdmin, 'is_active' => false]);
    $owner = DB::connection('pgsql_owner');
    $owner->table('organizational_units')->insert([
        ['tenant_id' => $tenant->id, 'code' => 'finance', 'name' => 'Finance', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ['tenant_id' => $foreign->id, 'code' => 'finance', 'name' => 'Foreign Finance', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);

    $pdo = new PDO(
        sprintf('pgsql:host=%s;port=%s;dbname=%s', config('database.connections.pgsql.host'), config('database.connections.pgsql.port'), config('database.connections.pgsql.database')),
        env('DB_APP_USERNAME'),
        env('DB_APP_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );

    try {
        organizationSetContext($pdo, $admin);
        expect((int) $pdo->query('SELECT count(*) FROM organizational_units')->fetchColumn())->toBe(1)
            ->and($pdo->exec("INSERT INTO organizational_units (tenant_id, code, name, is_active, created_at, updated_at) VALUES ('{$tenant->id}', 'operations', 'Operations', true, now(), now())"))->toBe(1);

        organizationSetContext($pdo, $foreignAdmin);
        expect((int) $pdo->query('SELECT count(*) FROM organizational_units')->fetchColumn())->toBe(1)
            ->and($pdo->exec("UPDATE organizational_units SET name = 'Hidden' WHERE tenant_id = '{$tenant->id}'"))->toBe(0);

        foreach ([$learner, $inactive] as $denied) {
            organizationSetContext($pdo, $denied);
            expect((int) $pdo->query('SELECT count(*) FROM organizational_units')->fetchColumn())->toBe(0)
                ->and(fn () => $pdo->exec("INSERT INTO organizational_units (tenant_id, code, name, is_active, created_at, updated_at) VALUES ('{$tenant->id}', 'denied-{$denied->id}', 'Denied', true, now(), now())"))->toThrow(PDOException::class);
        }
    } finally {
        $owner->table('organizational_units')->whereIn('tenant_id', [$tenant->id, $foreign->id])->delete();
        User::on('pgsql_owner')->whereIn('id', [$admin->id, $foreignAdmin->id, $learner->id, $inactive->id])->forceDelete();
        Tenant::on('pgsql_owner')->whereIn('id', [$tenant->id, $foreign->id])->delete();
    }
});
