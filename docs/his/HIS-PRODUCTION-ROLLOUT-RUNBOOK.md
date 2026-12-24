# HIS Phase 4 — Production Rollout and Rollback Runbook

| Field | Value |
|---|---|
| Scope | PR #22 (HIS P0 foundation) and its rollout follow-up |
| Databases | ERP `admin_rateb-erp` (unchanged schema, data-only seed 299) · HIS `admin_his` (HIS-owned schema) |
| Clinical functionality | Stays closed. Nothing in this runbook opens charts, patients, encounters or orders. |
| Rule | Every step is run by a named person against a change ticket. No step is automated by deploy or CI. |

Placeholders such as `<HIS_APP_USER>` are filled in at run time. Passwords are typed interactively
(`read -s`) or come from the secrets store. They are never written into this file, a ticket, shell
history or Git.

## Roles

| Role | Does |
|---|---|
| Release owner | Approves the change, merges PR #22, watches the deploy job |
| DBA | Creates `admin_his` and its two accounts, applies grants, takes backups |
| Platform operator | Runs the CLI steps on the server (`rateb-erp/bin/*`) |
| Tenant ERP access administrator | A tenant user holding ERP `access.manage`; assigns HIS roles to tenant users after bootstrap |

---

## 1. Pre-deployment checks (read-only)

1. PR #22 CI: **HIS Foundation Tests** green. **POS V2 Tests** fails on migration 291 under MySQL 8; this
   failure predates the PR and is described in section 10.
2. Database engine on the production ERP server: `SELECT VERSION();`. Record MariaDB or MySQL and the version.
3. ERP migrations up to 298 are applied:
   ```sql
   SELECT filename FROM rateb_migrations WHERE filename LIKE '29%' ORDER BY filename;
   ```
   You should see `291_…` through `298_…`. If 291 is missing on a MySQL 8 server, stop and read section 10.
4. No HIS RBAC data exists yet. Both queries must return 0:
   ```sql
   SELECT COUNT(*) FROM rateb_permissions WHERE slug LIKE 'his.%';
   SELECT COUNT(*) FROM rateb_roles WHERE slug LIKE 'his-%';
   ```
5. `admin_his`: if it exists, `SHOW TABLES FROM admin_his;` must be empty, or contain only tables
   recorded in `his_schema_migrations`. The runner refuses a database holding unmanaged tables
   (`his_migration_target_not_empty`).
6. Backups (DBA):
   - A full logical backup of `admin_rateb-erp`. At minimum it must cover `rateb_permissions`,
     `rateb_roles`, `rateb_role_permissions`, `rateb_user_roles` and `rateb_migrations`.
   - A backup of `admin_his`, if it exists.
   - Confirm both backups can be restored.
7. Tenants approved for HIS: the list of company IDs, plus, for each one, the named first HIS administrator
   (an active tenant user, not a super admin) with their e-mail. Record these in the change ticket.
8. Tell users: once PR #22 is deployed, the HIS menu and pages are hidden for **every** user, including
   super admins, until steps 7–8 are done for their tenant.

## 2. Deploy code (before any database change)

1. The release owner merges PR #22. The GitHub Actions fast deploy ships `rateb-erp/**`.
2. Wait for the deploy job and `deploy_integrity.py` to finish green. Confirm on the server that
   `rateb-erp/app/Foundation/HisBootstrapService.php` and `rateb-erp/migrations-his/0001_his_foundation_schema.php` exist.
3. Check: an ERP page (for example `/admin`) loads normally, and `/admin/ops/his` returns 404 for every account.

**Order matters.** The code must be live before migration 299 runs. In the old code, "Company Full
Access" role seeding grants every catalog permission. Running 299 under the old code would give
`his.*` to any tenant whose full-access role is created in that window. The new code excludes `his.*`
from every bulk grant.

## 3. ERP permission migration 299

Target: the ERP database only (`admin_rateb-erp`). Data only: it inserts the 14 `his.*` rows into
`rateb_permissions` and creates no tables.

Preferred method, used when everything up to 298 is already recorded so only 299 is pending:

```bash
cd <deploy_root>/rateb-erp
php migrations/run.php          # applies pending ERP migrations; expect only 299_his_rbac_permissions.sql
```

Verify:

```sql
SELECT COUNT(*) FROM rateb_permissions WHERE slug LIKE 'his.%' AND module = 'his_foundation';  -- 14
SELECT filename FROM rateb_migrations WHERE filename = '299_his_rbac_permissions.sql';         -- 1 row
SELECT COUNT(*) FROM rateb_role_permissions rp JOIN rateb_permissions p ON p.id = rp.permission_id
 WHERE p.slug LIKE 'his.%';                                                                    -- 0
```

Re-running 299 is harmless: it is idempotent and never grants anything.

## 4. `admin_his` and its two accounts (DBA)

1. Create the database:
   `CREATE DATABASE admin_his CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;`
2. Create two accounts **interactively**, so their passwords are never stored in files:
   - `<HIS_APP_USER>`: used by the web application (`RATEB_HIS_DB_USER` / `RATEB_HIS_DB_PASS`).
   - `<HIS_MIGRATOR>`: schema owner, used only by `bin/his-migrate.php` (`RATEB_HIS_MIGRATOR_USER` / `RATEB_HIS_MIGRATOR_PASS`).
   - Both use the web/CLI server as `<HIS_APP_HOST>`. Neither account gets any privilege on `admin_rateb-erp`
     or any global (`*.*`) privilege.
3. Open `rateb-erp/migrations-his/grants/his_app_append_only_grants.example.sql`, substitute the
   placeholders in a scratch copy, and run **phase 1** only (the migrator grant).

## 5. HIS migration targeting `admin_his`

Target: `admin_his` only. The runner refuses:
- any ERP or forbidden database name;
- a `--target` that differs from the configured `RATEB_HIS_DB_NAME`;
- a connection whose `SELECT DATABASE()` is anything else;
- a non-empty unmanaged database;
- edited migrations (checksum check);
- statements that reference `rateb_*` tables or another database.

```bash
cd <deploy_root>/rateb-erp
read -r  RATEB_HIS_MIGRATOR_USER && export RATEB_HIS_MIGRATOR_USER
read -rs RATEB_HIS_MIGRATOR_PASS && export RATEB_HIS_MIGRATOR_PASS
export RATEB_HIS_MIGRATE_ALLOW_PRODUCTION=1
php bin/his-migrate.php --target=admin_his --dry-run   # expect: Pending: 0001_his_foundation_schema.php
php bin/his-migrate.php --target=admin_his             # expect: Applied: 0001_his_foundation_schema.php
unset RATEB_HIS_MIGRATOR_USER RATEB_HIS_MIGRATOR_PASS RATEB_HIS_MIGRATE_ALLOW_PRODUCTION
```

- **Binary logging.** If `@@log_bin = 1` and `@@log_bin_trust_function_creators = 0`, `CREATE TRIGGER`
  fails for a non-SUPER account. The DBA sets `SET GLOBAL log_bin_trust_function_creators = 1` for the
  duration of this step only, then restores the previous value.
- **Verify:**
  - `SHOW TABLES FROM admin_his;` lists exactly `his_audit_chain_heads`, `his_foundation_files`,
    `his_org_units`, `his_schema_migrations`, `his_sensitive_audit_log` and `his_user_unit_assignments`.
  - `SHOW TRIGGERS FROM admin_his;` lists `his_sensitive_audit_no_update`,
    `his_sensitive_audit_no_delete`, `his_audit_chain_heads_no_delete` and
    `his_audit_chain_heads_forward_only`.

## 6. Append-only application account

1. The DBA runs **phase 2** of the grant template:

   | Table | Application account privileges |
   |---|---|
   | `his_sensitive_audit_log` | SELECT, INSERT |
   | `his_audit_chain_heads` | SELECT, INSERT, UPDATE |
   | `his_org_units` | SELECT, INSERT, UPDATE |
   | `his_user_unit_assignments` | SELECT, INSERT, DELETE |
   | `his_foundation_files` | SELECT, INSERT |
   | `his_schema_migrations` | SELECT |

   The application account has nothing else: no UPDATE or DELETE on the audit log, and no ALTER, DROP,
   TRIGGER or CREATE. It therefore cannot rewrite audit history or remove the append-only triggers.
2. `SHOW GRANTS FOR '<HIS_APP_USER>'@'<HIS_APP_HOST>';` must list only those table grants (plus `USAGE`).
3. Set `RATEB_HIS_DB_NAME=admin_his`, `RATEB_HIS_DB_USER` and `RATEB_HIS_DB_PASS` in the production
   secrets file read by the dotenv bridge (project-root `.env`, never committed). Never set the
   migrator account there. The dotenv bridge overwrites process environment values for these keys, so
   the secrets file is the single place they are set.
4. Privilege smoke test as the application account. `WHERE 1=0` changes nothing; the privilege check
   runs first:
   ```sql
   UPDATE his_sensitive_audit_log SET action = action WHERE 1=0;   -- ERROR 1142 (command denied)
   DELETE FROM his_sensitive_audit_log WHERE 1=0;                  -- ERROR 1142 (command denied)
   ```

How the application uses the account:
- **Reads** go to the HIS pages, audit verification and org-unit scope.
- **Appends** happen in two places. `SensitiveAuditService::append` locks the tenant's chain head
  (`SELECT … FOR UPDATE`), inserts one log row and advances the head by +1 in one transaction.
  `HisController` writes an entry before the audit module page renders.
- **If an audit write fails**, the page is refused with HTTP 503.

The automated proof is `tests/foundation/run-phase4-foundation-tests.php`. It applies this exact
template to a throwaway database with throwaway accounts, then checks that:
- the migrator can build the schema;
- the application account can append and verify;
- the application account is refused UPDATE, DELETE, TRUNCATE, DROP TRIGGER, ALTER, CREATE and
  access to the ERP database.

## 7. Per-tenant role templates

Run for each **approved** HIS tenant only:

```bash
cd <deploy_root>/rateb-erp
RATEB_HIS_MIGRATE_ALLOW_PRODUCTION=1 php bin/his-role-templates.php --company=<COMPANY_ID>
```

- This creates or syncs 10 tenant roles (`his-physician` … `his-system-administrator`). It touches only
  their `his.*` grants and assigns them to nobody.
- Verify:
  ```sql
  SELECT COUNT(*) FROM rateb_roles WHERE company_id = <COMPANY_ID> AND slug LIKE 'his-%';  -- 10
  ```
- Re-running the command restores template grants. A `his.*` permission that someone added by hand to a
  template role is removed. Non-HIS permissions are kept.

## 8. Initial role assignment (first-user bootstrap)

Rules enforced in code:

**Who can create the first HIS assignment**
- **Recommended:** the platform operator, from the server shell, using the one-time bootstrap below.
  It runs on a written request recorded in the change ticket.
- **Also allowed by ERP RBAC:** the tenant's ERP access administrator (a tenant user holding
  `access.manage`), through the normal users screen. HIS roles are ordinary tenant roles.

**Who can hold a HIS role:** only an active, non-super-admin user of the same tenant.
- `AuthorizationService::roleAssignableToUser` applies this rule to every ERP assignment path.
- `DatabaseHisScopeSource` applies it again at runtime. A super admin is denied even if a role row is
  forced into the database.

**What never grants HIS access:**
- global roles;
- the super-admin flag;
- platform-staff roles;
- "Company Full Access" and any other bulk seeding.

There is no bypass flag and no built-in privileged account.

Bootstrap command (once per tenant):

```bash
cd <deploy_root>/rateb-erp
RATEB_HIS_MIGRATE_ALLOW_PRODUCTION=1 php bin/his-bootstrap-admin.php \
  --company=<COMPANY_ID> --user=<USER_ID> --confirm-email=<USER_EMAIL> --operator="<name> / <ticket>"
```

The command refuses to run (and changes nothing) when:
- the tenant is not active;
- the 10 templates are missing, or the administrator template's grants were altered;
- the user is a super admin, platform staff, inactive, or belongs to another tenant;
- the e-mail does not match the user;
- the operator is not named;
- anyone in the tenant already holds a HIS grant.

On success, it assigns `his-system-administrator` (`his.foundation.admin` and `his.audit.view` only) and
records `his_bootstrap_role_assigned` in the tenant's HIS audit chain. The output includes the audit
sequence number. If the audit write fails, the assignment is rolled back.

After bootstrap, the tenant's ERP access administrator assigns further HIS roles in
**Users → edit → roles** and edits HIS permissions in the role matrix, where they appear under
"Hospital Information System (HIS)". Global roles cannot receive `his.*`, and such POST fields are dropped.

## 9. Post-deployment verification

Authorization (HTTP, per tenant):

| Account | Expected |
|---|---|
| Super admin | `/admin/ops/his` → 404, no HIS sidebar group |
| Tenant user without a HIS role | `/admin/ops/his` → 404, no HIS sidebar group |
| Bootstrapped HIS administrator | `/admin/ops/his` → 200. Sidebar links only Foundation, Facility, Integrations, Inventory, Workforce and Audit. `/admin/ops/his/patients` → 404 |
| Same administrator, `/admin/ops/his/audit` | 200, and one new `his_module_view` row in `admin_his.his_sensitive_audit_log` |

RBAC integrity (ERP database). Each query must return 0 rows:

```sql
-- HIS grants on anything other than tenant HIS roles (review any custom tenant role found here)
SELECT r.id, r.company_id, r.slug FROM rateb_roles r
 JOIN rateb_role_permissions rp ON rp.role_id = r.id JOIN rateb_permissions p ON p.id = rp.permission_id
 WHERE p.slug LIKE 'his.%' AND (r.company_id IS NULL OR r.slug NOT LIKE 'his-%') GROUP BY r.id;
-- HIS role holders who are super admins or members of another tenant
SELECT ur.user_id, r.company_id, r.slug FROM rateb_user_roles ur
 JOIN rateb_roles r ON r.id = ur.role_id JOIN rateb_users u ON u.id = ur.user_id
 WHERE r.slug LIKE 'his-%' AND (u.is_super_admin = 1 OR u.company_id IS NULL OR u.company_id <> r.company_id);
-- company-full-access must carry no HIS permission
SELECT r.company_id FROM rateb_roles r JOIN rateb_role_permissions rp ON rp.role_id = r.id
 JOIN rateb_permissions p ON p.id = rp.permission_id
 WHERE r.slug = 'company-full-access' AND p.slug LIKE 'his.%';
```

Audit:

```bash
php bin/his-audit-verify.php --all        # read-only; every line "ok=yes", exit code 0
```

Re-run the application account smoke test (section 6, step 4).

## 10. Known issue — ERP migration 291 on MySQL 8

- **Cause.** `migrations/291_auto_ref_foundation.sql` uses `ALTER TABLE … DROP CONSTRAINT IF EXISTS`.
  MariaDB accepts this. MySQL 8 does not support `IF EXISTS` there.
- **CI impact.** The POS V2 workflow (MySQL 8 container) stops at 291 with error 1064. It has failed
  on `main` since 2026-11-13, before PR #22. PR #22 does not modify 291. The HIS Foundation workflow is
  unaffected because it does not run the ERP migration chain.
- **Production impact.**
  - *MariaDB:* none; 291 applies normally. This is the engine of the local and dev environments.
  - *MySQL 8:* the ERP runner stops at 291, so 292–299 (including the HIS permission seed) never
    apply. Pre-check 3 detects this. Do not continue the HIS rollout until 291 is fixed in its own
    change: replace the two `DROP CONSTRAINT IF EXISTS` statements with an engine-neutral check.
- **This PR's decision.** 291 is left unchanged. The fix is unrelated to HIS. 291 is already
  recorded as applied on MariaDB databases. A combined change would mix an automotive schema fix into
  a security rollout.

## 11. Rollback (no HIS data deleted, no ERP data damaged)

Use the least invasive level that solves the problem. Do **not**:
- drop `admin_his`;
- delete rows from `his_sensitive_audit_log` or `his_audit_chain_heads`;
- delete the 14 `his.*` permission rows;
- delete the template roles;
- run any DROP, DELETE or UPDATE against ERP tables other than the HIS role links in level R2.

| Level | When | Action | Data effect |
|---|---|---|---|
| R1 — kill switch | HIS must disappear now | `define('RATEB_HIS_ACCESS_DISABLED', true);` in the production `config/env/*` file (or `RATEB_HIS_ACCESS_DISABLED=1` in the PHP-FPM environment). Every HIS route returns 404 and the sidebar hides; ERP is untouched | None |
| R2 — revoke assignments | Wrong people got HIS roles | First export the links: `CREATE TABLE rateb_his_role_links_backup_<date> AS SELECT ur.* FROM rateb_user_roles ur JOIN rateb_roles r ON r.id = ur.role_id WHERE r.slug LIKE 'his-%' [AND r.company_id = <ID>];`. Then delete those same links from `rateb_user_roles` | HIS role links only; restorable from the backup table. Audit history kept |
| R3 — cut application DB access | Suspected misuse of the HIS DB account | DBA: `REVOKE` the phase-2 grants, or lock `<HIS_APP_USER>`. HIS pages that need the HIS DB fail closed (403/404/503) | None; `admin_his` intact |
| R4 — code rollback | Defect in the deployed code | Turn on R1 first, then redeploy the previous `main` commit. Leave 299, the templates and `admin_his` in place; the old code ignores them | None. The pre-P0 code shows the HIS navigation shell to any logged-in ERP user (no clinical data). Keep R1 in place, or roll forward instead |

Restoring after R2:
```sql
INSERT IGNORE INTO rateb_user_roles SELECT * FROM rateb_his_role_links_backup_<date>;
```

Restoring after R1: remove the flag.

## 12. Production prerequisites checklist

- [ ] Section 1 checks recorded in the change ticket (engine and version, 291–298 applied, backups verified)
- [ ] PR #22 merged and deploy green (section 2), before any database step
- [ ] 299 applied and verified (section 3)
- [ ] `admin_his` created; migrator and application accounts created interactively (section 4)
- [ ] HIS migration applied as the migrator; tables and triggers verified (section 5)
- [ ] Phase-2 grants applied; application credentials set in the secrets file; smoke test denied UPDATE/DELETE (section 6)
- [ ] Templates applied for each approved tenant only (section 7)
- [ ] First HIS administrator bootstrapped per tenant; audit sequence recorded (section 8)
- [ ] Section 9 HTTP, RBAC-integrity and audit-verify checks pass
