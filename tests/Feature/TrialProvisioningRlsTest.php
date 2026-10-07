<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function trialRuntimePdo(): PDO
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

test('runtime provisioning boundary requires generated tenant context and remains tenant isolated', function () {
    $owner = DB::connection('pgsql_owner');
    $tenantId = (string) Str::uuid();
    $otherTenantId = (string) Str::uuid();
    $email = 'runtime-trial-'.Str::lower(Str::random(12)).'@example.test';
    $packageId = $owner->table('packages')->where('slug', 'trial')->value('id');

    $guest = trialRuntimePdo();
    expect(fn () => $guest->exec("INSERT INTO tenants (id, name, slug, status, created_at, updated_at) VALUES ('{$tenantId}', 'Arbitrary', 'arbitrary-{$tenantId}', 'active', now(), now())"))
        ->toThrow(PDOException::class);

    $runtime = trialRuntimePdo();
    $runtime->beginTransaction();

    try {
        $context = $runtime->prepare("SELECT set_config('app.tenant_id', ?, true)");
        $context->execute([$tenantId]);

        $tenant = $runtime->prepare("INSERT INTO tenants (id, name, slug, status, created_at, updated_at) VALUES (?, 'SecurAware Workspace', ?, 'active', now(), now())");
        $tenant->execute([$tenantId, 'workspace-'.str_replace('-', '', $tenantId)]);

        $user = $runtime->prepare("INSERT INTO users (tenant_id, name, email, password, role, is_active, created_at, updated_at) VALUES (?, 'Runtime Trial', ?, 'hashed-test-value', 'tenant_admin', true, now(), now()) RETURNING id");
        $user->execute([$tenantId, $email]);
        $userId = (int) $user->fetchColumn();

        $subscription = $runtime->prepare("INSERT INTO subscriptions (tenant_id, package_id, kind, status, started_at, ends_at, created_at, updated_at) VALUES (?, ?, 'trial', 'pending_verification', NULL, NULL, now(), now())");
        $subscription->execute([$tenantId, $packageId]);

        $audit = $runtime->prepare("INSERT INTO audit_logs (tenant_id, actor_user_id, action, created_at) VALUES (?, NULL, 'trial.provisioned', now())");
        $audit->execute([$tenantId]);
        $runtime->commit();

        $withoutContext = trialRuntimePdo();
        expect((int) $withoutContext->query("SELECT count(*) FROM tenants WHERE id = '{$tenantId}'")->fetchColumn())->toBe(0)
            ->and((int) $withoutContext->query("SELECT count(*) FROM users WHERE id = {$userId}")->fetchColumn())->toBe(0)
            ->and((int) $withoutContext->query("SELECT count(*) FROM subscriptions WHERE tenant_id = '{$tenantId}'")->fetchColumn())->toBe(0);

        expect(fn () => $withoutContext->exec("INSERT INTO users (tenant_id, name, email, password, role, is_active, created_at, updated_at) VALUES ('{$tenantId}', 'Arbitrary', 'arbitrary-user@example.test', 'x', 'tenant_admin', true, now(), now())"))
            ->toThrow(PDOException::class);

        $crossTenant = trialRuntimePdo();
        $setOther = $crossTenant->prepare("SELECT set_config('app.tenant_id', ?, false)");
        $setOther->execute([$otherTenantId]);
        expect((int) $crossTenant->query("SELECT count(*) FROM users WHERE id = {$userId}")->fetchColumn())->toBe(0)
            ->and((int) $crossTenant->query("SELECT count(*) FROM subscriptions WHERE tenant_id = '{$tenantId}'")->fetchColumn())->toBe(0);

        $sameTenant = trialRuntimePdo();
        $setSame = $sameTenant->prepare("SELECT set_config('app.tenant_id', ?, false)");
        $setSame->execute([$tenantId]);
        expect((int) $sameTenant->query("SELECT count(*) FROM tenants WHERE id = '{$tenantId}'")->fetchColumn())->toBe(1)
            ->and((int) $sameTenant->query("SELECT count(*) FROM users WHERE id = {$userId}")->fetchColumn())->toBe(1)
            ->and((int) $sameTenant->query("SELECT count(*) FROM subscriptions WHERE tenant_id = '{$tenantId}'")->fetchColumn())->toBe(1)
            ->and((int) $sameTenant->query("SELECT count(*) FROM audit_logs WHERE tenant_id = '{$tenantId}' AND action = 'trial.provisioned' AND actor_user_id IS NULL")->fetchColumn())->toBe(1);
    } finally {
        if ($runtime->inTransaction()) {
            $runtime->rollBack();
        }
        $owner->table('audit_logs')->where('tenant_id', $tenantId)->delete();
        $owner->table('subscriptions')->where('tenant_id', $tenantId)->delete();
        $owner->table('users')->where('tenant_id', $tenantId)->delete();
        $owner->table('tenants')->where('id', $tenantId)->delete();
    }
});
