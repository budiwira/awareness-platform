\set ON_ERROR_STOP on

-- Run in a controlled maintenance window as a PostgreSQL administrator.
-- The role receives read-only access to every application row because a
-- complete logical backup must include all tenants. It receives no DDL rights.
BEGIN;

ALTER ROLE awareness_backup NOSUPERUSER NOCREATEDB NOCREATEROLE NOBYPASSRLS;
DO $grant_database$
BEGIN
    EXECUTE format('GRANT CONNECT ON DATABASE %I TO awareness_backup', current_database());
END
$grant_database$;
GRANT USAGE ON SCHEMA public TO awareness_backup;
REVOKE CREATE ON SCHEMA public FROM awareness_backup;
GRANT SELECT ON ALL TABLES IN SCHEMA public TO awareness_backup;
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO awareness_backup;

ALTER DEFAULT PRIVILEGES FOR ROLE awareness_dev IN SCHEMA public
    GRANT SELECT ON TABLES TO awareness_backup;
ALTER DEFAULT PRIVILEGES FOR ROLE awareness_dev IN SCHEMA public
    GRANT USAGE, SELECT ON SEQUENCES TO awareness_backup;

DO $backup_policies$
DECLARE
    target record;
BEGIN
    FOR target IN
        SELECT n.nspname AS schema_name, c.relname AS table_name
        FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace
        WHERE n.nspname = 'public'
          AND c.relkind IN ('r', 'p')
          AND c.relrowsecurity
    LOOP
        EXECUTE format(
            'DROP POLICY IF EXISTS securaware_backup_select ON %I.%I',
            target.schema_name,
            target.table_name
        );
        EXECUTE format(
            'CREATE POLICY securaware_backup_select ON %I.%I FOR SELECT TO awareness_backup USING (true)',
            target.schema_name,
            target.table_name
        );
    END LOOP;
END
$backup_policies$;

COMMIT;

-- Re-run after deployments that add RLS tables and verify pg_dump before
-- enabling the scheduled task. This file does not run automatically.
