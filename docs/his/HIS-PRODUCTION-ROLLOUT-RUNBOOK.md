# HIS Phase 4 — Production Rollout and Rollback Runbook

| Field | Value |
|---|---|
| Scope | PR #22 (HIS P0 foundation) and its rollout follow-up |
| Databases | ERP `admin_rateb-erp` (unchanged schema, data-only seed 299) · HIS `admin_his` (HIS-owned schema) |
| Production engine | MariaDB 10.11.18. Every step below is verified on that exact version by `tests/foundation/run-his-mariadb-compat-tests.php` and the `his-mariadb-10-11-18` CI job |
| Clinical functionality | Stays closed. Nothing in this runbook opens charts, patients, encounters or orders. |
| Rule | Every database step is approved by a named person against a change ticket. Application deploy never applies HIS migrations. The manual **HIS Production Migrations** workflow may run the existing runner after dry-run and environment approval. |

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

1. PR #22 CI: **HIS Foundation Tests** green, both jobs (MySQL 8 and MariaDB 10.11.18). **POS V2 Tests**
   fails on migration 291 under MySQL 8; this failure predates the PR, does not affect MariaDB and is
   described in section 10.
2. Database engine on the production ERP server: `SELECT VERSION();`. Expect `10.11.18-MariaDB…`. Record it.
   - Anonymous accounts must not exist: `SELECT user, host FROM mysql.user WHERE user = '';` returns 0 rows.
     An anonymous `''@'localhost'` account is matched before `'user'@'%'` for local logins, so the HIS
     accounts would be refused (error 1045). Remove anonymous accounts, or create the HIS accounts for
     the exact host the application connects from.
   - Record `@@log_bin` and `@@log_bin_trust_function_creators` (needed in section 5).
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
4. **The migrator is the definer of the four append-only triggers.** MariaDB runs each trigger with its
   definer's rights, and the triggers run on every audit append. Therefore:
   - never `DROP USER <HIS_MIGRATOR>`: every append then fails with error 1449 (definer does not exist);
   - never revoke its `TRIGGER` privilege: every append then fails with error 1142;
   - after section 5, lock it instead: `ALTER USER '<HIS_MIGRATOR>'@'<HIS_APP_HOST>' ACCOUNT LOCK;`.
     Appends keep working, and the account cannot log in. Unlock it only for a future HIS migration.

   Both failure modes fail closed (the HIS audit page returns 503 and HIS role changes are refused), so
   neither loses audit history, but both stop HIS until the account is restored.

## 5. HIS migration targeting `admin_his`

Target: `admin_his` only. The runner refuses:
- any ERP or forbidden database name;
- a `--target` that differs from the configured `RATEB_HIS_DB_NAME`;
- a connection whose `SELECT DATABASE()` is anything else;
- a non-empty unmanaged database;
- edited migrations (checksum check);
- statements that reference `rateb_*` tables or another database.

The login SSH environment is not expected to contain `RATEB_HIS_MIGRATOR_USER` or
`RATEB_HIS_MIGRATOR_PASS`. Deploy does not set them. The dotenv bridge loads
`RATEB_HIS_DB_*` from project-root `.env` and deliberately ignores the migrator keys.
`php bin/his-migrate.php` then fails with `his_migrator_user_required` until the
operator exports the migrator account in that same shell. That failure does not by
itself prove the migrator account is missing. Confirm the account with the DBA
query in the evidence package before creating anything.

```bash
cd <deploy_root>/rateb-erp
read -r  RATEB_HIS_MIGRATOR_USER && export RATEB_HIS_MIGRATOR_USER
read -rs RATEB_HIS_MIGRATOR_PASS && export RATEB_HIS_MIGRATOR_PASS
php bin/his-migrate-preflight.php   # presence only; prints no credential values
export RATEB_HIS_MIGRATE_ALLOW_PRODUCTION=1
php bin/his-migrate.php --target=admin_his --dry-run   # expect: Pending: 0001_his_foundation_schema.php
php bin/his-migrate.php --target=admin_his             # expect: Applied: 0001_his_foundation_schema.php
unset RATEB_HIS_MIGRATOR_USER RATEB_HIS_MIGRATOR_PASS RATEB_HIS_MIGRATE_ALLOW_PRODUCTION
```

- Do not put the migrator variables in `.env`, Git, a ticket, or shell history.
- Do not set `RATEB_HIS_MIGRATOR_USER` to the application account (`RATEB_HIS_DB_USER`).
  The runner refuses that with `his_migrator_matches_application_user`.
- Do not grant schema or migration privileges to the application account.
- Apply one pending migration at a time with `--only=<file>`. The selected file must be the next pending migration.
- `--identity` and `--verify` are read-only. Production dry-run is read-only and does not need `RATEB_HIS_MIGRATE_ALLOW_PRODUCTION`. Production apply still requires that flag.
- The dedicated production migrator account is `admin_rateb_his_mig`. Do not use `root`, a DBA account, or `admin_rateb_his_app`.

### 5a. GitHub Actions workflow (manual, approved)

Workflow file: `.github/workflows/his-production-migrations.yml`. Cursor or an operator may prepare and trigger it. It does not deploy application code and it does not create a second migration mechanism. It SSHs to the documented production host and runs `rateb-erp/bin/his-migrate.php`.

**Environment secrets** (Settings → Environments → `his-production-migrations` → Environment secrets). Never commit these values. Do not store them as repository Actions secrets. A job receives them only after that environment's protection rules pass.

| Secret | Purpose |
|---|---|
| `HIS_MIGRATE_SSH_PRIVATE_KEY` | Dedicated production SSH private key |
| `HIS_MIGRATE_SSH_HOST` | Documented production host `167.233.71.107` or `rateb.sa` |
| `HIS_MIGRATE_SSH_USER` | Documented production SSH user `admin` |
| `HIS_MIGRATE_SSH_KNOWN_HOSTS` | Pinned production SSH host public key, one OpenSSH known_hosts line |
| `RATEB_HIS_MIGRATOR_USER` | Must be `admin_rateb_his_mig` |
| `RATEB_HIS_MIGRATOR_PASS` | Migrator password |

SSH port stays `22`. The remote deploy root stays `/home/admin/domains/rateb.sa/public_html`.

**Pinned SSH host key**

The workflow refuses to open SSH until `HIS_MIGRATE_SSH_KNOWN_HOSTS` is present, well formed, and names the same host as `HIS_MIGRATE_SSH_HOST`. It then connects with `StrictHostKeyChecking=yes`. A missing or malformed pin stops the run before SSH starts. A key that does not match the pin fails during the SSH handshake, before client authentication and before migrator credentials are sent. The workflow never runs `ssh-keyscan`, never uses `StrictHostKeyChecking=accept-new`, and never trusts a host key learned from the migration connection.

Leave `HIS_MIGRATE_SSH_KNOWN_HOSTS` unset until an administrator has verified the fingerprint through a channel that is independent of that migration SSH session. Do not copy a fingerprint from a GitHub Actions log, from `ssh-keyscan`, or from the first workflow connection.

Obtain and verify the key once:

1. Open the hosting provider console, or another administrative path that does not use the migration SSH key.
2. On the production server, print the host key fingerprint and the public key:
   ```bash
   ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub
   cat /etc/ssh/ssh_host_ed25519_key.pub
   ```
3. Compare that fingerprint with a fingerprint already recorded from the console or from the provider. If the two fingerprints differ, stop. Do not store the key.
4. Build one known_hosts line. The host field must be exactly the value stored in `HIS_MIGRATE_SSH_HOST`:
   - `167.233.71.107 ssh-ed25519 AAAA...` when the host secret is the IP address
   - `rateb.sa ssh-ed25519 AAAA...` when the host secret is `rateb.sa`
   Use the public key from step 2. Do not include a private key.
5. Store that line as the environment secret `HIS_MIGRATE_SSH_KNOWN_HOSTS`.
6. Record the verified fingerprint in the change ticket. Do not record the private key or the migrator password.

**Environment protection**

1. Create GitHub Environment `his-production-migrations`.
2. Enable **Required reviewers**.
3. Restrict deployment branches to `main`. The workflow jobs also refuse any ref other than `main`.
4. Store the six environment secrets listed above on `his-production-migrations`.
5. If any of `HIS_MIGRATE_SSH_PRIVATE_KEY`, `HIS_MIGRATE_SSH_HOST`, `HIS_MIGRATE_SSH_USER`, `RATEB_HIS_MIGRATOR_USER`, or `RATEB_HIS_MIGRATOR_PASS` still exists as a repository Actions secret, delete that repository copy after the environment copy is saved. GitHub falls back to a repository secret when the environment secret is absent, and a repository secret is readable by workflows that do not use this environment.
6. Do not put migrator passwords in the repository, workflow file, tickets, or chat.

**Usage**

1. Deploy the runner changes first. The workflow uses the copy of `bin/his-migrate.php` already on the server.
2. Confirm `HIS_MIGRATE_SSH_KNOWN_HOSTS` is stored on the environment and that the repository-level migration secrets have been removed.
3. Unlock `admin_rateb_his_mig` for the approved window.
4. Actions → **HIS Production Migrations** → Run workflow.
5. Set `target=admin_his`, `migration=0005_his_specialized_unit_types.php` (or another next pending file), and `mode=dry-run` or `mode=apply`.
6. Approve the `his-production-migrations` environment for the dry-run job. Dry-run checks identity, privileges, target, checksums, and that only the selected next migration is pending.
7. Apply runs only after a successful dry-run and a second required review on `his-production-migrations`. The apply step is the only place that sets `RATEB_HIS_MIGRATE_ALLOW_PRODUCTION=1`.
8. The workflow summary records target, selected migration, dry-run, apply, and verification. It never prints credentials.
9. Lock the migrator again after the run.

**Rollback**

HIS migrations have no down command. `0005` only expands `his_org_units.unit_type`. Leave the expanded ENUM in place and roll application code forward or back as needed. Do not drop `admin_his` or rewrite the ledger to undo a migration.

**Emergency stop**

1. Cancel the in-progress **HIS Production Migrations** run.
2. Disable the workflow if further runs must be blocked.
3. Lock `admin_rateb_his_mig` (`ACCOUNT LOCK`). Do not drop the account; HIS audit triggers depend on that definer.
4. If a run failed mid-apply, stop and inspect `admin_his.his_schema_migrations` and the selected table definition before any retry. Do not apply a second migration until the ledger and schema match.

- **Binary logging.** If `@@log_bin = 1` and `@@log_bin_trust_function_creators = 0`, `CREATE TRIGGER`
  fails for a non-SUPER account (error 1419). The runner checks this **before any DDL** and stops with
  `his_migration_binlog_trigger_privilege`, leaving `admin_his` untouched (not even the ledger table is
  created). The DBA sets `SET GLOBAL log_bin_trust_function_creators = 1` for the duration of this step
  only, then restores the previous value. Restoring it does not affect the triggers already created.
- Then lock the migrator (section 4, step 4).
- **Verify:**
  - `SHOW TABLES FROM admin_his;` lists exactly `his_audit_chain_heads`, `his_foundation_files`,
    `his_master_data`, `his_org_units`, `his_practitioner_facilities`, `his_practitioner_units`, `his_practitioners`,
    `his_schema_migrations`, `his_sensitive_audit_log` and `his_user_unit_assignments`.
    Practitioner tables come from `0003_his_practitioners.php` and `0004_his_practitioner_units.php` and are not applied until those migrations are approved.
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
   | `his_master_data` | SELECT, INSERT, UPDATE |
   | `his_practitioners` | SELECT, INSERT, UPDATE |
   | `his_practitioner_facilities` | SELECT, INSERT, DELETE |
   | `his_practitioner_units` | SELECT, INSERT, DELETE |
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

**Prerequisite:** section 6 is complete and `RATEB_HIS_DB_*` is set. Every change to HIS roles,
including this one, is written to the tenant's HIS audit chain in the same operation (section 8a). If
the HIS database is unreachable or the grants are missing, the command changes nothing and exits non-zero.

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
- The first run records one `his_role_permissions_changed` event per template in the tenant's audit
  chain (10 events). A rerun that changes nothing records nothing.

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

## 8a. Role assignment and revocation audit (automatic)

Every ERP code path that can grant, change or revoke a HIS role writes to the tenant's append-only HIS
audit chain (`admin_his.his_sensitive_audit_log`) before the ERP change commits:

| Path | Source recorded |
|---|---|
| Users → create / edit roles | `erp:user_roles` |
| Company admin creation / linking | `erp:assign_role` |
| Roles → create / edit / permission matrix / delete / bulk delete | `erp:role_permissions`, `erp:roles.update`, `erp:roles.delete`, `erp:roles.bulk_delete` |
| Access matrix (platform and tenant) | `erp:access_matrix` |
| User delete / bulk delete (role links cascade) | `erp:users.delete`, `erp:users.bulk_delete` |
| Company removal, dedicated-tenant reseeding | `erp:companies.delete`, `erp:dedicated_admin_*`, `erp:company_tenant_remove` |
| Role templates, revocation and restore CLIs, production reset | `cli:his-role-templates`, `cli:his-revoke-roles …`, `cli:his-restore-roles …`, `cli:production_reset` |
| First-user bootstrap | `his_bootstrap_role_assigned` (section 8) |

Actions: `his_role_granted`, `his_role_revoked`, `his_role_permissions_changed`, `his_role_grant_denied`,
and `his_role_change_aborted` (written only if the ERP commit fails after the audit was appended). Each
payload records the operation, actor user ID, target user ID, company ID, role ID and slug, the HIS
permissions affected, outcome, source, channel (web or cli) and a UTC timestamp; web requests also
record IP and user agent.

**Fail closed.** If the audit write fails, the ERP change is rolled back and the screen shows
"The HIS role change was not saved because its audit record could not be written.". ERP-only role edits never touch the
HIS database and keep working when it is unavailable.

**Guards.** `his.*` can never be attached to a global role or to `company-full-access`; such matrix
ticks are dropped, and a forced row makes the next change on that scope fail
(`his_permissions_on_global_role` / `his_permissions_on_bulk_role`).

Review query (HIS database, read-only):
```sql
SELECT seq, action, user_id AS actor, resource_id, created_at FROM his_sensitive_audit_log
 WHERE company_id = <COMPANY_ID> AND action LIKE 'his_role_%' ORDER BY seq DESC LIMIT 50;
```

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
  - *MariaDB (production, 10.11.18):* none. The full ERP chain (001–299, including 291) was applied to
    an empty test database on MariaDB 10.11.18 without errors; 299 seeded 14 `his.*` permissions and
    no role received any of them.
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
| R2 — revoke assignments | Wrong people got HIS roles | `RATEB_HIS_MIGRATE_ALLOW_PRODUCTION=1 php bin/his-revoke-roles.php --company=<ID> [--user=<USER_ID>] --operator="<name> / <ticket>" > his-links-<date>.json`. Removes only that tenant's HIS role links, writes one `his_role_revoked` audit event per link, and prints the removed links as JSON. No raw SQL | HIS role links only; restorable from the JSON file. Audit history kept |
| R3 — cut application DB access | Suspected misuse of the HIS DB account | DBA: `REVOKE` the phase-2 grants, or lock `<HIS_APP_USER>`. HIS pages that need the HIS DB fail closed (403/404/503), and every HIS role change is refused until access is restored | None; `admin_his` intact |
| R4 — code rollback | Defect in the deployed code | Turn on R1 first, then redeploy the previous `main` commit. Leave 299, the templates and `admin_his` in place; the old code ignores them | None. The pre-P0 code shows the HIS navigation shell to any logged-in ERP user (no clinical data), and it does not audit HIS role changes. Keep R1 in place and freeze HIS role edits, or roll forward instead |

Restoring after R2 (audited; re-checks every link against the assignment policy):
```bash
RATEB_HIS_MIGRATE_ALLOW_PRODUCTION=1 php bin/his-revoke-roles.php --restore-from=his-links-<date>.json --operator="<name> / <ticket>"
```

Restoring after R1: remove the flag.

## 12. Production prerequisites checklist

- [ ] Section 1 checks recorded in the change ticket (engine and version, 291–298 applied, backups verified)
- [ ] PR #22 merged and deploy green (section 2), before any database step
- [ ] 299 applied and verified (section 3)
- [ ] `admin_his` created; migrator and application accounts created interactively (section 4)
- [ ] HIS migration applied as the migrator; tables and triggers verified; migrator locked, not dropped (sections 4–5)
- [ ] Phase-2 grants applied; application credentials set in the secrets file; smoke test denied UPDATE/DELETE (section 6)
- [ ] Templates applied for each approved tenant only (section 7)
- [ ] First HIS administrator bootstrapped per tenant; audit sequence recorded (section 8)
- [ ] Section 9 HTTP, RBAC-integrity and audit-verify checks pass; template events visible in the section 8a review query
