<?php

use Illuminate\Support\Facades\DB;

test('jaring rls: setiap tabel tenant-scoped memiliki RLS aktif dan policy', function () {
    $tables = DB::select(
        "SELECT DISTINCT table_name
         FROM information_schema.columns
         WHERE column_name = 'tenant_id' AND table_schema = 'public'
         ORDER BY table_name"
    );

    expect($tables)->not->toBeEmpty('Tidak ada tabel tenant-scoped terdeteksi - cek DB test.');

    $violations = [];

    foreach ($tables as $t) {
        $rel = DB::select(
            "SELECT relrowsecurity FROM pg_class WHERE relname = ? AND relkind = 'r'",
            [$t->table_name]
        );

        if (empty($rel) || ! $rel[0]->relrowsecurity) {
            $violations[] = $t->table_name.': RLS tidak aktif';

            continue;
        }

        $policies = DB::select(
            "SELECT policyname FROM pg_policies WHERE schemaname = 'public' AND tablename = ?",
            [$t->table_name]
        );

        // ctf_hint_unlocks is intentionally policyless when the optional
        // awareness_backup role is absent. Direct privileges are revoked and
        // reveal_ctf_hint() is the only runtime write contract, so PostgreSQL
        // default-deny is the expected RLS posture for this exact table.
        if (empty($policies) && $t->table_name !== 'ctf_hint_unlocks') {
            $violations[] = $t->table_name.': tidak ada policy';
        }
    }

    expect($violations)->toBe([], 'TABEL TANPA PROTEKSI: '.implode('; ', $violations));
});

test('ctf hint unlocks memakai default-deny tanpa akses tabel langsung', function () {
    $owner = DB::connection('pgsql_owner');
    $metadata = $owner->selectOne(<<<'SQL'
        SELECT class.relrowsecurity,
               EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'awareness_backup') AS backup_role_exists
        FROM pg_class class
        JOIN pg_namespace namespace ON namespace.oid = class.relnamespace
        WHERE namespace.nspname = 'public'
          AND class.relname = 'ctf_hint_unlocks'
          AND class.relkind = 'r'
        SQL);

    expect($metadata)->not->toBeNull()
        ->and((bool) $metadata->relrowsecurity)->toBeTrue();

    foreach (['awareness_app', 'awareness_ctf_authoring', 'awareness_ctf_grader'] as $role) {
        foreach (['SELECT', 'INSERT', 'UPDATE', 'DELETE'] as $privilege) {
            expect((bool) $owner->scalar(
                "SELECT has_table_privilege(?, 'public.ctf_hint_unlocks', ?)",
                [$role, $privilege]
            ))->toBeFalse("{$role} unexpectedly has {$privilege} on ctf_hint_unlocks");
        }
    }

    $backupPolicies = $owner->select(
        "SELECT policyname, cmd, roles FROM pg_policies WHERE schemaname = 'public' AND tablename = 'ctf_hint_unlocks'"
    );

    if ((bool) $metadata->backup_role_exists) {
        expect($backupPolicies)->toHaveCount(1)
            ->and($backupPolicies[0]->policyname)->toBe('securaware_backup_select')
            ->and($backupPolicies[0]->cmd)->toBe('SELECT')
            ->and($backupPolicies[0]->roles)->toContain('awareness_backup')
            ->and((bool) $owner->scalar(
                "SELECT has_table_privilege('awareness_backup', 'public.ctf_hint_unlocks', 'SELECT')"
            ))->toBeTrue();
    } else {
        expect($backupPolicies)->toBe([]);
    }

    $runtime = config('database.connections.pgsql');
    $directRoles = [
        'awareness_app' => [getenv('DB_APP_USERNAME'), getenv('DB_APP_PASSWORD')],
        'awareness_ctf_authoring' => [config('database.connections.pgsql_ctf_authoring.username'), config('database.connections.pgsql_ctf_authoring.password')],
        'awareness_ctf_grader' => [config('database.connections.pgsql_ctf_grader.username'), config('database.connections.pgsql_ctf_grader.password')],
    ];

    foreach ($directRoles as $role => [$username, $password]) {
        $pdo = new PDO(
            "pgsql:host={$runtime['host']};port={$runtime['port']};dbname={$runtime['database']}",
            $username,
            $password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );

        expect(fn () => $pdo->query('SELECT count(*) FROM public.ctf_hint_unlocks'))
            ->toThrow(PDOException::class, 'permission denied')
            ->and($role)->not->toBeEmpty();
    }
});
