# HIS production DBA evidence package

Read-only collection sheet for Section 1 of [`HIS-PRODUCTION-ROLLOUT-RUNBOOK.md`](HIS-PRODUCTION-ROLLOUT-RUNBOOK.md).

This package does not authorize production initialization. Approval of PR #23, a review of this file, or a PASS result on the change ticket does not authorize creating `admin_his`, running migrations, bootstrap, grants, or any other production database step. Those steps require a later, separate initialization approval. The runbook assigns production steps to named roles on a change ticket. This package does not authorize a waiver of any remaining mandatory preflight requirement.

Approved rollout decision recorded for this preflight:

- The release owner has confirmed that `admin_his` is empty. That confirmation is not production evidence. Do not assume `admin_his` is empty.
- Before initialization, a read-only production check must prove that `admin_his` is absent, or that it exists with zero tables and no data.
- If `admin_his` contains any tables or data, stop and record FAIL.
- No backup or restore test is required for `admin_his` only when that production check confirms the database is absent, or has zero tables and no data.
- The backup and successful restore test of the existing `admin_rateb-erp` database remain mandatory.

Do not run `INSERT`, `UPDATE`, `DELETE`, `CREATE`, `ALTER`, `DROP`, `GRANT`, `SET GLOBAL`, migrations, bootstrap, or account changes. Paste each SQL block into phpMyAdmin SQL and record the raw result on the change ticket.

Schema names below were confirmed from the repository before this package was updated:

- ERP ledger: `rateb_migrations.filename` (`rateb-erp/migrations/013_p0_hardening.sql`)
- ERP RBAC: `rateb_permissions.slug`, `rateb_permissions.module`, `rateb_roles.slug`, `rateb_role_permissions.role_id`, `rateb_role_permissions.permission_id`, `rateb_permissions.id` (`rateb-erp/migrations/001_initial_schema.sql`)
- HIS ledger: `his_schema_migrations` with columns `version`, `checksum`, `description`, `applied_at` (`rateb-erp/app/His/HisMigrationRunner.php`)
- HIS migration file present in the repository: `0001_his_foundation_schema.php`
- MariaDB catalog used by the HIS runner: `information_schema.TABLES` columns `TABLE_SCHEMA` and `TABLE_NAME`
- MariaDB catalog for database names: `information_schema.SCHEMATA` column `SCHEMA_NAME`

Merged and deployed code, for the ticket header only:

- Merge commit: `3f8adb7bda18336a3a7615591a19bb958c3da046`
- Deployment run: `51679518634`

## How to run in phpMyAdmin

1. Use a DBA account that can see every database on the server. Do not use the ERP application account or a future HIS application account. `information_schema` shows only databases the current account can access, so a limited account can return 0 rows for a database that exists.
2. For ERP queries, select database `admin_rateb-erp` first.
3. Run one block at a time. Copy the result grid into the ticket. Do not edit rows from the phpMyAdmin table view.
4. If a statement errors, record the exact error text and stop that item. Do not retry with a rewritten query.
5. Every SQL statement in this package is a `SELECT` or `SHOW`. None of them changes data or server settings.

## Queries that need DBA privileges

| Item | Why DBA |
|---|---|
| `SELECT user, host FROM mysql.user WHERE user = '';` | Reads `mysql.user`. |
| `information_schema.SCHEMATA` and `information_schema.TABLES` queries for `admin_his` | The result is complete only when the account can see `admin_his`. |
| `SHOW TABLES FROM admin_his;` | Requires visibility of `admin_his`. |
| `SELECT version, checksum, description, applied_at FROM admin_his.his_schema_migrations ...` | Requires `SELECT` on that table, and only after the existence checks below show the table is present. |
| phpMyAdmin **Variables** tab, or `SELECT @@GLOBAL.log_bin ...` | phpMyAdmin shows "Not enough privilege to view server variables and settings" when the account cannot read them. |
| `admin_rateb-erp` backup listing and restore test | Not SQL in this package. The DBA provides the backup and the restore proof. |

## 1. Database version

Database: any. Record the full string.

```sql
SELECT VERSION();
```

Expected interpretation, from the runbook: the value should be `10.11.18-MariaDB…`. Record the exact returned string. If it is not MariaDB 10.11.18, stop and do not continue the HIS rollout on this evidence alone.

The statements in this package use `SELECT`, `SHOW`, and `information_schema` forms documented for MariaDB and used by MariaDB 10.11. They do not use MySQL 8-only syntax.

## 2. Binary logging settings

Section 1 says to record `@@log_bin` and `@@log_bin_trust_function_creators`. The HIS migration runner reads the same values with:

```sql
SELECT @@GLOBAL.log_bin AS log_bin, @@GLOBAL.log_bin_trust_function_creators AS trust;
```

That statement is read-only. Record both returned values.

phpMyAdmin instructions, read-only:

1. Log in to phpMyAdmin as the DBA.
2. Click the server name, or the phpMyAdmin logo, so the page is the server view and not a database view.
3. Open the **Variables** tab. phpMyAdmin loads this page with `SHOW GLOBAL VARIABLES`.
4. In the filter box, type `log_bin`. Do not click **Edit** or **Save**.
5. Record the **Value** of the row whose variable name is `log_bin`. phpMyAdmin may display the name with spaces, as `log bin`. Ignore other rows such as `log_bin_basename` or `log_bin_index`.
6. Change the filter to `log_bin_trust_function_creators`. Record the **Value** of that row only. Do not click **Edit** or **Save**.
7. If the page says there is not enough privilege to view server variables, record that message and use the `SELECT @@GLOBAL...` statement above instead. If that statement also fails, mark this item **NOT VERIFIED**. Recording the values is a mandatory Section 1 requirement. **NOT VERIFIED** is not a pass.

Expected interpretation, from Section 5: these values are needed before the HIS migration. If `@@log_bin = 1` and `@@log_bin_trust_function_creators = 0`, `CREATE TRIGGER` fails for a non-SUPER account with error 1419, and the HIS migration runner stops with `his_migration_binlog_trigger_privilege` before any DDL. Recording the current values does not authorize changing them.

## 3. Anonymous accounts

```sql
SELECT user, host FROM mysql.user WHERE user = '';
```

Expected interpretation: 0 rows. The runbook says an anonymous `''@'localhost'` account is matched before `'user'@'%'` for local logins, so HIS accounts would be refused with error 1045. This package only records the rows. It does not remove accounts and does not create HIS accounts.

If any row is returned, record `user` and `host`. Do not delete the account as part of this evidence collection.

## 3a. HIS database accounts (read-only)

This check does not assume a migrator account exists. Record the raw rows. Do not create, lock, or grant anything from this package.

```sql
SELECT user, host, account_locked FROM mysql.user
 WHERE user LIKE '%his%' OR user LIKE '%migrat%'
 ORDER BY user, host;
```

Also record grants for the application account named on the change ticket, without printing passwords:

```sql
SHOW GRANTS FOR 'admin_rateb_his_app'@'<HIS_APP_HOST>';
```

Expected interpretation:
- The application account may exist. Its grants must not include `CREATE`, `ALTER`, `DROP`, `INDEX`, `REFERENCES`, or `TRIGGER` on `admin_his`.
- A second account is the migrator only if the DBA identifies it as the schema owner created for `bin/his-migrate.php`. Absence of that second account is a recorded gap. It is not permission to reuse `admin_rateb_his_app` for migrations.
- If `mysql.user` cannot be read, mark this item **NOT VERIFIED**.

## 4. ERP migrations 291 through 299

Select database `admin_rateb-erp`.

```sql
SELECT filename FROM rateb_migrations WHERE filename LIKE '29%' ORDER BY filename;
```

Expected interpretation for this preflight, from Section 1: the result should show `291_…` through `298_…`. The repository files for that range are:

- `291_auto_ref_foundation.sql`
- `292_auto_ref_catalog.sql`
- `293_auto_ref_permissions.sql`
- `294_auto_ref_open_models.sql`
- `295_auto_ref_open_search_indexes.sql`
- `296_auto_ref_us_sources.sql`
- `297_auto_ref_gulf_foundation.sql`
- `298_auto_ref_rights_conflicts.sql`

If `291_auto_ref_foundation.sql` is missing on a MySQL 8 server, stop and read runbook Section 10. Production is documented as MariaDB; still record whether `291_auto_ref_foundation.sql` is present.

Migration 299 must not be treated as applied during this preflight. Use the list above:

- If `299_his_rbac_permissions.sql` is not returned, 299 is not recorded as applied.
- If that filename is returned, record it and stop. Do not re-run migrations from this package.

Section 3 contains this later verification query. Its runbook expectation is **after** 299 is applied (`-- 1 row`). It is not the preflight pass condition.

```sql
SELECT filename FROM rateb_migrations WHERE filename = '299_his_rbac_permissions.sql';
```

Preflight interpretation of that Section 3 query: 0 rows means 299 is not recorded. 1 row means 299 is already recorded; stop and report it. Do not apply 299 from this package.

## 5. HIS permissions and HIS roles

Select database `admin_rateb-erp`. Both queries must return 0.

```sql
SELECT COUNT(*) FROM rateb_permissions WHERE slug LIKE 'his.%';
SELECT COUNT(*) FROM rateb_roles WHERE slug LIKE 'his-%';
```

Expected interpretation: 0 and 0. Any non-zero count means HIS RBAC data already exists. Record the counts and stop. Do not delete permissions or roles.

Section 3 also contains these queries. Their runbook expectations apply only after migration 299 (`14` permission rows, and `0` role grants). They are not Section 1 pass conditions.

```sql
SELECT COUNT(*) FROM rateb_permissions WHERE slug LIKE 'his.%' AND module = 'his_foundation';
SELECT COUNT(*) FROM rateb_role_permissions rp JOIN rateb_permissions p ON p.id = rp.permission_id
 WHERE p.slug LIKE 'his.%';
```

## 6. `admin_his` existence, table count, and migration state

The release owner has confirmed that `admin_his` is empty. Record that statement on the change ticket. It does not replace the read-only production checks below. Do not assume the database is empty.

Run these in order. Do not interpret a later query until the earlier result is recorded. A fresh initialization requires proof that `admin_his` is absent, or that it exists with zero tables and no data. If the checks show any table or data, stop and record FAIL.

### 6.1 Does `admin_his` exist?

```sql
SELECT SCHEMA_NAME
FROM information_schema.SCHEMATA
WHERE SCHEMA_NAME = 'admin_his';
```

| Result | Meaning |
|---|---|
| 0 rows | `admin_his` does not exist, provided the DBA account can see every database. Do not run the table-count or migration-state queries. Record the Section 6.4 classification "FRESH — database does not exist". |
| 1 row, `SCHEMA_NAME` = `admin_his` | `admin_his` exists. Continue to 6.2. |
| More than 1 row, or an error | Record the raw result and stop. |

A table count of 0 is not proof that the database is missing. Run 6.1 first.

### 6.2 Table count, only when 6.1 returned `admin_his`

```sql
SELECT COUNT(*) AS table_count
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = 'admin_his';
```

```sql
SELECT TABLE_NAME, TABLE_TYPE
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = 'admin_his'
ORDER BY TABLE_NAME;
```

```sql
SHOW TABLES FROM admin_his;
```

| Result | Meaning |
|---|---|
| `table_count` = 0, and both listings return no rows | Database exists and contains zero tables and no data. Continue to 6.3 only to confirm the ledger table is absent. Do not run the ledger `SELECT`. |
| `table_count` > 0 | Database exists and contains tables or data. Record every `TABLE_NAME` and `TABLE_TYPE`. Continue to 6.3 only to record the ledger state, then stop. This is FAIL. |
| The three results disagree, or any statement errors | Record the raw results and stop. Do not treat the database as empty. |

### 6.3 HIS migration state, only when 6.1 returned `admin_his`

`HisMigrationRunner` connects to the already selected HIS database. It does not create `admin_his`. If the ledger table is absent, `appliedChecksums()` returns no rows. If the ledger table exists, the runner reads `version` and `checksum`. It stores the migration file name in `version` and the file SHA-256 in `checksum` when a migration is applied. The only migration file in `rateb-erp/migrations-his/` is `0001_his_foundation_schema.php`.

When the ledger has no rows, the runner counts tables other than `his_schema_migrations`. A count above zero stops the run with `his_migration_target_not_empty`. When the ledger has at least one row, that unmanaged-table check is skipped. The runner then compares the recorded `checksum` only for migration files present in `rateb-erp/migrations-his/`. A difference stops the run with `his_migration_checksum_mismatch`. A ledger `version` that is not one of those files is not compared. A recorded migration whose checksum matches is left applied. If every repository migration is already recorded, the runner reports `Nothing to apply.`

First confirm whether the ledger table is present:

```sql
SELECT TABLE_NAME
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = 'admin_his'
  AND TABLE_NAME = 'his_schema_migrations';
```

| Result | Meaning |
|---|---|
| 0 rows | The ledger table is absent. Do not run the ledger `SELECT`. |
| 1 row | The ledger table exists. Run the ledger query below. |

```sql
SELECT version, checksum, description, applied_at
FROM admin_his.his_schema_migrations
ORDER BY version;
```

Record every returned row. This package does not invent an expected checksum.

Checksum comparison, without SQL: the runner stores `hash_file('sha256', ...)` of each migration file in `checksum`. For each ledger row whose `version` is `0001_his_foundation_schema.php`, compute the SHA-256 of that file from the deployed tree `rateb-erp/migrations-his/0001_his_foundation_schema.php` and compare it with the recorded `checksum`. Record both values. A difference is a checksum mismatch. Do not write an expected checksum into this package.

Do not run the ledger `SELECT` when 6.1 returned 0 rows, or when the ledger-table check returned 0 rows. That `SELECT` would fail because the database or table is absent, and that error is not a substitute for the checks above.

### 6.4 State classifications

Use the results from 6.1 through 6.3. Record exactly one classification. The release owner's confirmation that `admin_his` is empty is not one of these results.

For this rollout, initialization may be considered only when production evidence shows that `admin_his` is absent, or that it exists with zero tables and no data. Any table or data is FAIL. Do not initialize a database that already contains tables. A matching migration ledger does not make an existing table list acceptable for this preflight.

The ledger checks remain in the package so a non-empty database can be described accurately before the stop. They are not a pass condition when tables are present.

| Classification | Evidence | `HisMigrationRunner` behavior | Preflight record |
|---|---|---|---|
| FRESH — database does not exist | 6.1 returns 0 rows | The migrator connection uses `dbname=admin_his`. The runner never starts and does not create the database. | Production evidence shows the database is absent. This is not approval to create it. |
| FRESH — database exists with zero tables | 6.1 returns `admin_his`, 6.2 `table_count` = 0, both listings return no rows, and the ledger table is absent | No ledger rows. No tables other than the ledger. The runner may proceed. A dry run creates nothing. | Production evidence shows zero tables and no data. This is a pass for the `admin_his` item only if every other mandatory item is also PASS. |
| FAIL — `admin_his` contains tables or data | 6.2 `table_count` > 0, or either table listing returns any name | If the ledger has no rows and any other table exists, the runner stops with `his_migration_target_not_empty`. If the ledger has rows, the runner skips that unmanaged-table check and may report `Nothing to apply.` when the recorded checksum matches. | FAIL and stop. Record every table name and any ledger rows. Do not initialize. Do not treat a matching ledger as a pass. |
| NOT VERIFIED — production emptiness not proved | The existence, count, and listing results disagree, a required query errors, or the release-owner statement is the only evidence | The runner is not a substitute for the missing production result. | NOT VERIFIED and stop. If the available production evidence already shows tables or data, use `FAIL — admin_his contains tables or data` instead. Do not assume the database is empty. |

A fresh initialization may be considered only when the classification is one of the two FRESH states and every mandatory preflight item is PASS. FAIL stops the preflight.

## 7. Evidence this package still does not collect with SQL

Record these on the change ticket from the non-SQL checklist. Do not invent a lookup query. A missing record is **NOT VERIFIED**, and **NOT VERIFIED** is not a pass.

| Evidence | What the runbook actually says |
|---|---|
| Approved tenant list | Section 1 requires company IDs on the change ticket. It gives no SQL to discover or approve tenants. |
| `admin_rateb-erp` backup location, timestamp, and restore proof | The backup and restore confirmation are mandatory. This package gives no SQL and no backup path. |

## 8. Non-SQL checklist

Complete these outside phpMyAdmin. A missing record is **NOT VERIFIED**. Do not treat **NOT VERIFIED** as a pass.

### Backups and restore

- [ ] A full logical backup of `admin_rateb-erp` exists. Record path or backup job name, timestamp, and who took it.
- [ ] That backup covers at least `rateb_permissions`, `rateb_roles`, `rateb_role_permissions`, `rateb_user_roles`, and `rateb_migrations`. Record how this was confirmed.
- [ ] Restoration of the `admin_rateb-erp` backup has actually been tested. Record the restore target, date, and result. A backup file's existence is not restore proof. If restoration was not tested, mark this item **NOT VERIFIED**. This restore confirmation is mandatory. **NOT VERIFIED** is not a pass.
- [ ] The read-only production check in Section 6 proved that `admin_his` is absent, or exists with zero tables and no data. The release owner's confirmation is recorded separately and does not satisfy this item.
- [ ] No `admin_his` backup or restore test is required only when that production check confirms the database is absent, or has zero tables and no data. Record that production evidence. Do not mark this item complete from the release owner's statement alone.

### Tenant approvals and first administrators

- [ ] The change ticket lists every company ID approved for HIS initialization. This package does not choose tenants.
- [ ] For each approved company ID, the ticket names the proposed first HIS administrator: an active tenant user, not a super admin, with e-mail.
- [ ] No role was assigned and bootstrap was not run while collecting this evidence.

### Authenticated access checks

Use existing authorized accounts only. Do not change permissions or accounts.

The runbook path is `/admin/ops/his`. It does not state the full production URL. Record the exact URL that was requested.

- [ ] An ERP page, for example `/admin`, loads normally.
- [ ] Signed in as a super admin, `/admin/ops/his` returns 404 and the HIS sidebar group is absent.
- [ ] Signed in as an ordinary tenant user without a HIS role, `/admin/ops/his` returns 404 and the HIS sidebar group is absent.
- [ ] An unauthenticated redirect to the login page is not a substitute for these signed-in checks.

### User notice

- [ ] Users have been told that, after the PR #22 deploy, the HIS menu and pages stay hidden for every user, including super admins, until the later tenant setup steps are done.

## 9. Ticket result

Record one line per mandatory item: PASS, FAIL, or NOT VERIFIED, plus the raw evidence.

Mandatory Section 1 requirements for this preflight are:

- Database version recorded, and the recorded value is MariaDB 10.11.18.
- Anonymous-account query recorded, with 0 rows.
- `log_bin` and `log_bin_trust_function_creators` recorded.
- ERP migrations `291` through `298` recorded as applied, and `299_his_rbac_permissions.sql` not recorded as applied.
- HIS permission count and HIS role count both recorded as 0.
- `admin_his` classification recorded from Section 6.4. PASS only when the read-only production check proves the database is absent, or exists with zero tables and no data. Any table or data is FAIL. The release owner's confirmation is not a substitute.
- Full logical backup of `admin_rateb-erp` recorded, covering at least `rateb_permissions`, `rateb_roles`, `rateb_role_permissions`, `rateb_user_roles`, and `rateb_migrations`.
- Successful restore test of that `admin_rateb-erp` backup recorded.
- No `admin_his` backup or restore test is required only when production evidence confirms the database is absent, or has zero tables and no data.
- Approved company IDs recorded on the change ticket.
- For each approved company ID, the named first HIS administrator recorded: an active tenant user, not a super admin, with e-mail.
- User notice recorded.

No remaining mandatory requirement is waived. This package does not name a waiver approver. A mandatory item that is FAIL or NOT VERIFIED stays unresolved. It must not be accepted as NOT VERIFIED in order to continue. The release owner's statement that `admin_his` is empty does not waive the production check.

The authenticated access checks and the "no role assigned" checklist item are collection records in this package. They also require PASS. They are not a substitute for the Section 1 records above.

For `admin_his`, the ticket line must use one classification from Section 6.4.

A fresh initialization requires every mandatory item above to be PASS, and the `admin_his` classification to be `FRESH — database does not exist` or `FRESH — database exists with zero tables`.

If `admin_his` contains any tables or data, the classification is FAIL. Stop. Do not initialize that database, even if a migration ledger is present.

Any other `FAIL` classification also stops the preflight.

A completed evidence ticket is not initialization approval. Approval of PR #23 is not initialization approval. This package does not initialize `admin_his`. Production initialization stays blocked until a later, separate approval is given.
