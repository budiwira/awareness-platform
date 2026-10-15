<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ProvisionCtfDatabaseRoles extends Command
{
    protected $signature = 'ctf:provision-db-roles';

    protected $description = 'Provision the narrowly privileged CTF authoring and grader login roles';

    public function handle(): int
    {
        $admin = DB::connection('pgsql_admin');
        $runtime = DB::connection('pgsql');
        $owner = DB::connection('pgsql_owner');

        $adminIdentity = $admin->selectOne('SELECT current_database() AS database, current_user AS username');
        $runtimeIdentity = $runtime->selectOne('SELECT current_database() AS database');
        $ownerIdentity = $owner->selectOne('SELECT current_database() AS database');
        $database = (string) $adminIdentity->database;

        if (! in_array($database, ['awareness_testing', 'awareness_e2e', 'awareness_dev'], true)
            || $runtimeIdentity->database !== $database
            || $ownerIdentity->database !== $database) {
            $this->error('CTF role provisioning refused: runtime, owner, and admin database identities must match an approved SecurAware database.');

            return self::FAILURE;
        }

        $capability = $admin->selectOne(
            'SELECT rolsuper, rolcreaterole FROM pg_roles WHERE rolname = current_user',
        );
        if (! $capability || (! $capability->rolsuper && ! $capability->rolcreaterole)) {
            $this->error('CTF role provisioning refused: configured admin cannot create roles.');

            return self::FAILURE;
        }

        try {
            $this->provisionRole($admin, 'awareness_ctf_authoring', (string) config('database.connections.pgsql_ctf_authoring.password'));
            $this->provisionRole($admin, 'awareness_ctf_grader', (string) config('database.connections.pgsql_ctf_grader.password'));
            $admin->unprepared("GRANT CONNECT ON DATABASE {$this->quoteIdentifier($database)} TO awareness_ctf_authoring, awareness_ctf_grader");
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("CTF database roles provisioned for {$database}; no credentials were printed.");

        return self::SUCCESS;
    }

    private function provisionRole(Connection $admin, string $role, string $password): void
    {
        if ($password === '') {
            throw new RuntimeException("CTF role provisioning refused: password for {$role} is empty.");
        }

        $quotedPassword = $admin->getPdo()->quote($password);
        $exists = (bool) $admin->selectOne('SELECT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = ?) AS present', [$role])->present;

        if (! $exists) {
            $admin->unprepared("CREATE ROLE {$role} LOGIN PASSWORD {$quotedPassword}");
        }

        $admin->unprepared("ALTER ROLE {$role} WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOBYPASSRLS NOREPLICATION PASSWORD {$quotedPassword}");
    }

    private function quoteIdentifier(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }
}
