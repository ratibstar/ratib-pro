-- HIS application account grants for admin_his. TEMPLATE ONLY: never applied by any runner or CI job.
-- A DBA replaces the placeholders and runs this with an administrative account.
-- The application account must not own the schema, so it cannot drop the append-only triggers.
--
--   {HIS_DB}       HIS database name (default admin_his)
--   {HIS_APP_USER} application account used by RATEB ERP for HIS
--   {HIS_APP_HOST} host for that account
--   {HIS_MIGRATOR} separate migration account used only by bin/his-migrate.php

REVOKE ALL PRIVILEGES, GRANT OPTION FROM '{HIS_APP_USER}'@'{HIS_APP_HOST}';

-- Sensitive audit: insert and read only. No UPDATE, DELETE, ALTER, DROP, or TRIGGER.
GRANT SELECT, INSERT ON `{HIS_DB}`.`his_sensitive_audit_log` TO '{HIS_APP_USER}'@'{HIS_APP_HOST}';
-- Chain head: insert the first row, advance it under lock. Deletes are blocked by grant and trigger.
GRANT SELECT, INSERT, UPDATE ON `{HIS_DB}`.`his_audit_chain_heads` TO '{HIS_APP_USER}'@'{HIS_APP_HOST}';

-- Foundation data managed by the application.
GRANT SELECT, INSERT, UPDATE ON `{HIS_DB}`.`his_org_units` TO '{HIS_APP_USER}'@'{HIS_APP_HOST}';
GRANT SELECT, INSERT, DELETE ON `{HIS_DB}`.`his_user_unit_assignments` TO '{HIS_APP_USER}'@'{HIS_APP_HOST}';
GRANT SELECT, INSERT ON `{HIS_DB}`.`his_foundation_files` TO '{HIS_APP_USER}'@'{HIS_APP_HOST}';
GRANT SELECT ON `{HIS_DB}`.`his_schema_migrations` TO '{HIS_APP_USER}'@'{HIS_APP_HOST}';

-- Schema changes only through the migration account.
GRANT CREATE, ALTER, INDEX, DROP, REFERENCES, TRIGGER, SELECT, INSERT, UPDATE ON `{HIS_DB}`.* TO '{HIS_MIGRATOR}'@'{HIS_APP_HOST}';
