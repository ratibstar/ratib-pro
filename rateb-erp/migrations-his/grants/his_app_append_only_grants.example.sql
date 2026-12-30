-- HIS database account grants for admin_his. TEMPLATE ONLY: never applied by any runner, deploy or CI job
-- against a real server. tests/foundation/run-phase4-foundation-tests.php applies it to a throwaway
-- rateb_test_* database to prove the resulting privileges. Procedure: docs/his/HIS-PRODUCTION-ROLLOUT-RUNBOOK.md.
--
-- Placeholders (replace before running; never write passwords into this file):
--   {HIS_DB}        HIS database name (admin_his)
--   {HIS_APP_USER}  application account (RATEB_HIS_DB_USER), used by the web app for HIS reads/appends
--   {HIS_MIGRATOR}  schema-owner account (RATEB_HIS_MIGRATOR_USER), used only by bin/his-migrate.php
--   {HIS_APP_HOST}  host part for both accounts (web/CLI server address)
--
-- Both accounts must already exist (CREATE USER ... IDENTIFIED BY entered interactively by the DBA)
-- and hold no other grants. Neither account receives any privilege on the ERP database.

-- PHASE 1 — before bin/his-migrate.php.
-- Migrator: owns the schema on the HIS database only. CREATE TRIGGER on a server with binary
-- logging also needs log_bin_trust_function_creators=1 (or SUPER) for the migration run.
GRANT CREATE, ALTER, INDEX, DROP, REFERENCES, TRIGGER, SELECT, INSERT, UPDATE ON `{HIS_DB}`.* TO '{HIS_MIGRATOR}'@'{HIS_APP_HOST}';

-- PHASE 2 — after bin/his-migrate.php has created the tables (table-level grants need the tables).
-- Sensitive audit log: append and read only. No UPDATE, DELETE, ALTER, DROP or TRIGGER,
-- so the application cannot rewrite history or remove the append-only triggers.
GRANT SELECT, INSERT ON `{HIS_DB}`.`his_sensitive_audit_log` TO '{HIS_APP_USER}'@'{HIS_APP_HOST}';
-- Chain head: create the tenant row once, then advance it under lock (a trigger allows +1 only).
GRANT SELECT, INSERT, UPDATE ON `{HIS_DB}`.`his_audit_chain_heads` TO '{HIS_APP_USER}'@'{HIS_APP_HOST}';
-- Foundation data managed by the application.
GRANT SELECT, INSERT, UPDATE ON `{HIS_DB}`.`his_org_units` TO '{HIS_APP_USER}'@'{HIS_APP_HOST}';
GRANT SELECT, INSERT, UPDATE ON `{HIS_DB}`.`his_master_data` TO '{HIS_APP_USER}'@'{HIS_APP_HOST}';
GRANT SELECT, INSERT, UPDATE ON `{HIS_DB}`.`his_service_catalog` TO '{HIS_APP_USER}'@'{HIS_APP_HOST}';
GRANT SELECT, INSERT, UPDATE ON `{HIS_DB}`.`his_price_list` TO '{HIS_APP_USER}'@'{HIS_APP_HOST}';
GRANT SELECT, INSERT, UPDATE ON `{HIS_DB}`.`his_mrn_sequences` TO '{HIS_APP_USER}'@'{HIS_APP_HOST}';
GRANT SELECT, INSERT, UPDATE ON `{HIS_DB}`.`his_patients` TO '{HIS_APP_USER}'@'{HIS_APP_HOST}';
GRANT SELECT, INSERT, UPDATE ON `{HIS_DB}`.`his_encounters` TO '{HIS_APP_USER}'@'{HIS_APP_HOST}';
GRANT SELECT, INSERT ON `{HIS_DB}`.`his_charges` TO '{HIS_APP_USER}'@'{HIS_APP_HOST}';
GRANT SELECT, INSERT, UPDATE ON `{HIS_DB}`.`his_practitioners` TO '{HIS_APP_USER}'@'{HIS_APP_HOST}';
GRANT SELECT, INSERT, DELETE ON `{HIS_DB}`.`his_practitioner_facilities` TO '{HIS_APP_USER}'@'{HIS_APP_HOST}';
GRANT SELECT, INSERT, DELETE ON `{HIS_DB}`.`his_practitioner_units` TO '{HIS_APP_USER}'@'{HIS_APP_HOST}';
GRANT SELECT, INSERT, DELETE ON `{HIS_DB}`.`his_user_unit_assignments` TO '{HIS_APP_USER}'@'{HIS_APP_HOST}';
GRANT SELECT, INSERT ON `{HIS_DB}`.`his_foundation_files` TO '{HIS_APP_USER}'@'{HIS_APP_HOST}';
GRANT SELECT ON `{HIS_DB}`.`his_schema_migrations` TO '{HIS_APP_USER}'@'{HIS_APP_HOST}';
