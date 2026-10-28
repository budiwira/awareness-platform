<?php

use App\Enums\UserRole;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;

function awarenessProgramAppPdo(): PDO
{
    return new PDO(
        sprintf('pgsql:host=%s;port=%s;dbname=%s', config('database.connections.pgsql.host'), config('database.connections.pgsql.port'), config('database.connections.pgsql.database')),
        env('DB_APP_USERNAME'), env('DB_APP_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

test('Awareness Program tables enable RLS with narrow runtime grants and no delete grant on Programs', function () {
    foreach (['awareness_programs', 'awareness_program_courses', 'awareness_program_organizational_units', 'awareness_program_participants', 'awareness_program_assignment_resolutions'] as $table) {
        expect(DB::selectOne('SELECT relrowsecurity FROM pg_class WHERE oid = ?::regclass', [$table])->relrowsecurity)->toBeTrue();
        expect(DB::select("SELECT 1 FROM information_schema.role_table_grants WHERE grantee = 'PUBLIC' AND table_name = ? AND privilege_type IN ('INSERT','UPDATE','DELETE')", [$table]))->toBe([]);
    }
    $programPrivileges = collect(DB::select("SELECT privilege_type FROM information_schema.role_table_grants WHERE grantee = 'awareness_app' AND table_name = 'awareness_programs'"))->pluck('privilege_type');
    expect($programPrivileges)->toContain('SELECT', 'INSERT', 'UPDATE')->not->toContain('DELETE');
});

test('awareness_app permits Tenant Admin mutations while limiting learner reads to own participation', function () {
    $tenant = Tenant::on('pgsql_owner')->create(['name' => 'Program RLS', 'slug' => 'program-rls-'.uniqid()]);
    $foreignTenant = Tenant::on('pgsql_owner')->create(['name' => 'Foreign Program RLS', 'slug' => 'foreign-program-rls-'.uniqid()]);
    $admin = User::on('pgsql_owner')->create(['name' => 'Admin', 'email' => uniqid().'@test.dev', 'password' => 'password', 'tenant_id' => $tenant->id, 'role' => UserRole::TenantAdmin, 'is_active' => true]);
    $inactive = User::on('pgsql_owner')->create(['name' => 'Inactive', 'email' => uniqid().'@test.dev', 'password' => 'password', 'tenant_id' => $tenant->id, 'role' => UserRole::TenantAdmin, 'is_active' => false]);
    $learner = User::on('pgsql_owner')->create(['name' => 'Learner', 'email' => uniqid().'@test.dev', 'password' => 'password', 'tenant_id' => $tenant->id, 'role' => UserRole::User, 'is_active' => true]);
    $foreign = User::on('pgsql_owner')->create(['name' => 'Foreign', 'email' => uniqid().'@test.dev', 'password' => 'password', 'tenant_id' => $foreignTenant->id, 'role' => UserRole::TenantAdmin, 'is_active' => true]);
    $pdo = awarenessProgramAppPdo();
    $setContext = function (User $actor) use ($pdo): void {
        $statement = $pdo->prepare("SELECT set_config('app.user_id', ?, false), set_config('app.role', ?, false), set_config('app.tenant_id', ?, false)");
        $statement->execute([(string) $actor->id, $actor->role->value, $actor->tenant_id ?? '']);
    };

    try {
        $pdo->beginTransaction();
        expect($pdo->query('SELECT current_database()')->fetchColumn())->toBe(config('database.connections.pgsql.database'))
            ->and($pdo->query('SELECT current_user')->fetchColumn())->toBe('awareness_app');
        $setContext($admin);
        $programId = (int) $pdo->query("INSERT INTO awareness_programs (tenant_id, name, status, created_by, created_at, updated_at) VALUES ('{$tenant->id}', 'Program RLS', 'draft', {$admin->id}, now(), now()) RETURNING id")->fetchColumn();
        $pdo->exec("INSERT INTO awareness_program_participants (tenant_id, awareness_program_id, learner_id, created_at, updated_at) VALUES ('{$tenant->id}', {$programId}, {$learner->id}, now(), now())");
        expect((int) $pdo->query('SELECT count(*) FROM awareness_programs')->fetchColumn())->toBe(1);

        $setContext($learner);
        expect((int) $pdo->query('SELECT count(*) FROM awareness_programs')->fetchColumn())->toBe(1)
            ->and((int) $pdo->query('SELECT count(*) FROM awareness_program_participants')->fetchColumn())->toBe(1);
        $statement = $pdo->prepare('UPDATE awareness_programs SET name = ? WHERE id = ?');
        $statement->execute(['Spoofed', $programId]);
        expect($statement->rowCount())->toBe(0);

        foreach ([$foreign, $inactive] as $denied) {
            $setContext($denied);
            expect((int) $pdo->query('SELECT count(*) FROM awareness_programs')->fetchColumn())->toBe(0);
            expect((int) $pdo->query('SELECT count(*) FROM awareness_program_participants')->fetchColumn())->toBe(0);
            $statement = $pdo->prepare('UPDATE awareness_programs SET name = ? WHERE id = ?');
            $statement->execute(['Spoofed', $programId]);
            expect($statement->rowCount())->toBe(0);
        }

        $setContext($admin);
        expect($pdo->exec("UPDATE awareness_programs SET name = 'Program Aman' WHERE id = {$programId}"))->toBe(1);
        expect(fn () => $pdo->exec("DELETE FROM awareness_programs WHERE id = {$programId}"))->toThrow(PDOException::class);
        $pdo->rollBack();
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        User::on('pgsql_owner')->whereIn('id', [$admin->id, $inactive->id, $learner->id, $foreign->id])->forceDelete();
        Tenant::on('pgsql_owner')->whereIn('id', [$tenant->id, $foreignTenant->id])->delete();
    }
});
