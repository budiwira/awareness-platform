<?php

use App\Enums\TtxSessionStatus;
use App\Enums\UserRole;
use App\Models\Tenant;
use App\Models\TtxExercise;
use App\Models\TtxSession;
use App\Models\TtxSessionFacilitator;
use App\Models\User;
use Illuminate\Support\Facades\DB;

function coFacilitatorRlsPdo(): PDO
{
    return new PDO(
        sprintf('pgsql:host=%s;port=%s;dbname=%s', config('database.connections.pgsql.host'), config('database.connections.pgsql.port'), config('database.connections.pgsql.database')),
        env('DB_APP_USERNAME'),
        env('DB_APP_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

function setCoFacilitatorRlsContext(PDO $pdo, ?Tenant $tenant, User $actor): void
{
    $statement = $pdo->prepare("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', ?, false)");
    $statement->execute([$tenant?->id ?? '', (string) $actor->id, $actor->role->value]);
}

test('awareness_app isolates cofacilitator membership and enforces creator-only mutation and cancellation', function () {
    $owner = DB::connection('pgsql_owner');
    $tenant = Tenant::on('pgsql_owner')->create(['name' => 'Co-facilitator RLS', 'slug' => 'cofac-rls-'.uniqid()]);
    $foreignTenant = Tenant::on('pgsql_owner')->create(['name' => 'Foreign RLS', 'slug' => 'cofac-foreign-'.uniqid()]);
    $subscription = grantOwnerTtxTestEntitlement($tenant);
    $creator = User::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'name' => 'Creator', 'email' => uniqid().'@test.local', 'password' => 'password', 'role' => UserRole::TenantAdmin, 'is_active' => true]);
    $coFacilitator = User::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'name' => 'Co facilitator', 'email' => uniqid().'@test.local', 'password' => 'password', 'role' => UserRole::TenantAdmin, 'is_active' => true]);
    $unmapped = User::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'name' => 'Unmapped', 'email' => uniqid().'@test.local', 'password' => 'password', 'role' => UserRole::TenantAdmin, 'is_active' => true]);
    $participant = User::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'name' => 'Learner', 'email' => uniqid().'@test.local', 'password' => 'password', 'role' => UserRole::User, 'is_active' => true]);
    $platform = User::on('pgsql_owner')->create(['tenant_id' => null, 'name' => 'Platform', 'email' => uniqid().'@test.local', 'password' => 'password', 'role' => UserRole::SuperAdmin, 'is_active' => true]);
    $foreign = User::on('pgsql_owner')->create(['tenant_id' => $foreignTenant->id, 'name' => 'Foreign', 'email' => uniqid().'@test.local', 'password' => 'password', 'role' => UserRole::TenantAdmin, 'is_active' => true]);
    $exercise = TtxExercise::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'title' => 'RLS exercise', 'scenario' => 'Secret']);
    $session = TtxSession::on('pgsql_owner')->forceCreate(['tenant_id' => $tenant->id, 'exercise_id' => $exercise->id, 'title' => 'RLS session', 'created_by' => $creator->id, 'status' => TtxSessionStatus::InProgress, 'exercise_snapshot' => ['title' => 'RLS']]);
    TtxSessionFacilitator::on('pgsql_owner')->forceCreate(['tenant_id' => $tenant->id, 'ttx_session_id' => $session->id, 'user_id' => $coFacilitator->id, 'assigned_by' => $creator->id, 'assigned_at' => now()]);

    try {
        $pdo = coFacilitatorRlsPdo();
        setCoFacilitatorRlsContext($pdo, $tenant, $coFacilitator);
        expect((int) $pdo->query('SELECT count(*) FROM ttx_sessions')->fetchColumn())->toBe(1)
            ->and((int) $pdo->query('SELECT count(*) FROM ttx_session_facilitators')->fetchColumn())->toBe(1);

        $cancel = $pdo->prepare("UPDATE ttx_sessions SET status = 'cancelled', cancelled_at = now(), cancelled_by = ?, cancellation_reason = 'forged' WHERE id = ?");
        expect(fn () => $cancel->execute([$coFacilitator->id, $session->id]))->toThrow(PDOException::class);
        expect(fn () => $pdo->exec("UPDATE ttx_sessions SET created_by = {$coFacilitator->id} WHERE id = {$session->id}"))->toThrow(PDOException::class);
        expect($pdo->exec("UPDATE ttx_session_facilitators SET assigned_by = {$coFacilitator->id} WHERE ttx_session_id = {$session->id}"))->toBe(0);

        foreach ([$unmapped, $participant, $foreign, $platform] as $denied) {
            setCoFacilitatorRlsContext($pdo, $denied->tenant_id ? ($denied->tenant_id === $tenant->id ? $tenant : $foreignTenant) : null, $denied);
            expect((int) $pdo->query('SELECT count(*) FROM ttx_session_facilitators')->fetchColumn())->toBe(0);
        }
    } finally {
        $owner->table('ttx_session_facilitators')->where('ttx_session_id', $session->id)->delete();
        $owner->table('ttx_sessions')->where('id', $session->id)->delete();
        $owner->table('ttx_exercises')->where('id', $exercise->id)->delete();
        $owner->table('subscriptions')->where('id', $subscription->id)->delete();
        User::on('pgsql_owner')->whereIn('id', [$creator->id, $coFacilitator->id, $unmapped->id, $participant->id, $platform->id, $foreign->id])->forceDelete();
        Tenant::on('pgsql_owner')->whereIn('id', [$tenant->id, $foreignTenant->id])->delete();
    }
});
