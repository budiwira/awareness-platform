# Database Safety and Verified Backup Contract

## Database targets

Runtime and owner connections are independent. Set both values explicitly:

| Environment | `DB_DATABASE` | `DB_OWNER_DATABASE` | Disposable |
|---|---|---|---|
| Development | `awareness_dev` | `awareness_dev` | No |
| Pest | `awareness_testing` | `awareness_testing` | Yes, only in `testing` |
| Playwright | `awareness_e2e` | `awareness_e2e` | Yes, only in `e2e` |

Never run `migrate:fresh`, `db:wipe`, `migrate:refresh`, `migrate:reset`, or
`migrate:rollback` against `awareness_dev`. The application command hook checks
the server-reported database for both `pgsql` and `pgsql_owner` before those
commands start. `php artisan db:safety-check` reports connection name, database,
database user, and Laravel environment without printing credentials.

Application runtime credentials remain DML-only. Migrations use
`php artisan migrate --database=pgsql_owner --force`; `scripts/migrate.ps1`
does not rewrite `.env`.

### Testing migration invocation

Do not rely on `php artisan migrate --env=testing` by itself. Laravel only loads
an environment-specific dotenv file when that file exists, so the flag does not
prove either resolved database target. Use `scripts/migrate-testing.ps1`; it
sets `APP_ENV`, `DB_DATABASE`, and `DB_OWNER_DATABASE` for the child process,
runs `db:safety-check --expected=awareness_testing`, and migrates only after the
server-reported runtime and owner identities both match `awareness_testing`.

On 2026-10-15, a manual `php artisan migrate --env=testing` invocation ran
without `.env.testing` and therefore resolved both connections to
`awareness_dev`. It applied
`2026_10_15_020000_add_ttx_participant_response_lock` as batch 42. The migration
is additive function/grant DDL and was not rolled back. The unrelated Course
migration `2026_10_15_010000_contain_legacy_case_studies` remained pending at
the time of the incident. Never use `fresh`, `wipe`, `reset`, or an indiscriminate
rollback to remediate this history.

### Legacy Case containment rollback

Migration `2026_10_15_000000_contain_legacy_case_studies` membekukan definition write,
menolak participation baru, membatasi completion update, dan mengganti foreign key legacy
menjadi `RESTRICT`. Implementasi `down()` sengaja merekonstruksi posture lama yang lebih
permisif agar rollback historis tetap eksplisit. Karena itu, rollback migration ini membuka
kembali privilege/policy mutation dan perilaku delete legacy: perlakukan sebagai **security
downgrade** yang memerlukan persetujuan operasional, bukan prosedur troubleshooting rutin.

## Verified backup

Task execution is not backup success. `scripts/backup.ps1` emits
`VERIFIED BACKUP SUCCESS` only after all of these checks pass:

1. `pg_dump` exits zero and creates a non-empty custom-format dump.
2. `pg_restore --list` exits zero.
3. AES encryption succeeds and creates a sane non-empty artifact.
4. `manifest.json` records timestamp, database, dump name/size/SHA-256,
   encrypted name/size, and `VERIFIED` status.
5. The manifest and encrypted artifact validate together.

A failed run exits non-zero, records `VERIFIED BACKUP FAILURE` in `ALERTS.log`,
and removes its incomplete run folder. Retention runs only after the current
manifest validates and always preserves the newest prior verified database
backup. Legacy folders without valid manifests are never deleted automatically.

Recovery artifacts belong under the configured backup root (normally
`C:\backups\awareness`), never in Git. Keep the encryption key in a separate
password manager. Do not store dumps, `.env`, keys, or decrypted artifacts in
the repository.

## Backup role finding

The incident log shows two missing grants: `USAGE/SELECT` on
`audit_logs_id_seq`, then `SELECT` on `ttx_sessions` (required by `pg_dump` to
take its access-share lock). The inspected local role also had `CREATEDB` and
`BYPASSRLS`; those privileges are broader than this contract permits.

`scripts/sql/repair-backup-role.sql` is a source-only, administrator-reviewed
remediation. It removes `CREATEDB`/`BYPASSRLS`, grants read-only table and
sequence access, and creates explicit SELECT-only backup policies on RLS tables.
The policy intentionally exposes all tenant rows to this one backup role because
a complete logical backup requires them. Protect its login credentials as a
full-data recovery secret and rerun/review the script after adding RLS tables.
The script is not applied automatically by migrations or this task.

## Restore drill

`scripts/restore-drill.ps1` accepts only `awareness_restore_test` or an
`awareness_restore_drill_*` target. It refuses `awareness_dev`, selects only a
manifest-backed verified artifact, decrypts to a temporary path, validates size
and SHA-256, runs `pg_restore --list`, restores into the isolated database,
checks migrations and application tables, then removes plaintext and the drill
database. It never compares against or writes to the development database.
