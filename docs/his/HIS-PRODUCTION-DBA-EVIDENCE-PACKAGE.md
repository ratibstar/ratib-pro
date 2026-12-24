# HIS production DBA evidence package

Read-only collection sheet for Section 1 of [`HIS-PRODUCTION-ROLLOUT-RUNBOOK.md`](HIS-PRODUCTION-ROLLOUT-RUNBOOK.md).

This package does not authorize initialization. Do not run `INSERT`, `UPDATE`, `DELETE`, `CREATE`, `ALTER`, `DROP`, `GRANT`, migrations, bootstrap, or account changes. Paste each SQL block into phpMyAdmin SQL and record the raw result on the change ticket.

Merged and deployed code, for the ticket header only:

- Merge commit: `3f8adb7bda18336a3a7615591a19bb958c3da046`
- Deployment run: `51679518634`

## How to run in phpMyAdmin

1. Use a DBA account. Do not use the ERP application account or a future HIS application account.
2. For ERP queries, select database `admin_rateb-erp` first. The runbook names that database and the tables below; it does not name any other ERP database.
3. Run one block at a time. Copy the result grid into the ticket. Do not edit rows from the phpMyAdmin table view.
4. If a statement errors, record the exact error text and stop that item. Do not retry with a rewritten query.

## Queries that need DBA privileges

| Item | Why DBA |
|---|---|
| `SELECT user, host FROM mysql.user WHERE user = '';` | Reads `mysql.user`. An ordinary application account is not expected to have this privilege. The runbook assigns this check to the pre-deployment review and does not name a lesser account. |
| `SHOW TABLES FROM admin_his;` | Requires visibility of `admin_his`. The runbook does not name the account that may run it. Use the DBA account. |
| Backup listing and restore test | Not SQL in this package. The runbook assigns backups to the DBA. |

`SELECT VERSION();` and the ERP `SELECT` statements below read server or ERP data. The runbook does not say they require DBA privileges. Run them as the DBA anyway so the ticket has one collector.

## 1. Database version

Database: any. Record the full string.

```sql
SELECT VERSION();
```

Expected interpretation, from the runbook: the value should be `10.11.18-MariaDB…`. Record the exact returned string. If it is not MariaDB 10.11.18, stop and do not continue the HIS rollout on this evidence alone.

## 2. Binary logging settings

Section 1 says to record `@@log_bin` and `@@log_bin_trust_function_creators`. It does not print a `SELECT` statement for either variable.

Do not invent a query here. In phpMyAdmin, open **Variables** (or the server status/variables screen the DBA already uses) and record the displayed values of:

- `log_bin`
- `log_bin_trust_function_creators`

Expected interpretation, from Section 5, not from a Section 1 query: these values are needed before the HIS migration. If `@@log_bin = 1` and `@@log_bin_trust_function_creators = 0`, `CREATE TRIGGER` fails for a non-SUPER account with error 1419, and the HIS migration runner stops with `his_migration_binlog_trigger_privilege` before any DDL. Recording the current values does not authorize changing them. Any later `SET GLOBAL` belongs to the migration step, not this preflight.

## 3. Anonymous accounts

```sql
SELECT user, host FROM mysql.user WHERE user = '';
```

Expected interpretation: 0 rows. The runbook says an anonymous `''@'localhost'` account is matched before `'user'@'%'` for local logins, so HIS accounts would be refused with error 1045. This package only records the rows. It does not remove accounts and does not create HIS accounts.

If any row is returned, record `user` and `host`. Do not delete the account as part of this evidence collection.

## 4. ERP migrations 291 through 299

Select database `admin_rateb-erp`.

```sql
SELECT filename FROM rateb_migrations WHERE filename LIKE '29%' ORDER BY filename;
```

Expected interpretation for this preflight, from Section 1: the result should show `291_…` through `298_…`. If `291` is missing on a MySQL 8 server, stop and read runbook Section 10. Production is documented as MariaDB, where 291 is expected to apply; still record whether `291` is present.

Migration 299 must not be treated as applied during this preflight. Section 1 does not give a separate "299 is absent" query. Use the list above:

- If no filename equal to `299_his_rbac_permissions.sql` is returned, 299 is not recorded as applied.
- If that filename is returned, record it and stop. Do not re-run migrations from this package.

Section 3 contains this later verification query. Its runbook expectation is **after** 299 is applied (`-- 1 row`). It is included only so the DBA can see the runbook text. It is not the preflight pass condition.

```sql
SELECT filename FROM rateb_migrations WHERE filename = '299_his_rbac_permissions.sql';
```

Preflight interpretation of that Section 3 query: 0 rows means 299 is not recorded. 1 row means 299 is already recorded; stop and report it. Do not apply 299 from this package.

The runbook does not give a query that lists migration files 001 through 290. Do not invent one.

## 5. HIS permissions and HIS roles

Select database `admin_rateb-erp`. Both queries must return 0.

```sql
SELECT COUNT(*) FROM rateb_permissions WHERE slug LIKE 'his.%';
SELECT COUNT(*) FROM rateb_roles WHERE slug LIKE 'his-%';
```

Expected interpretation: 0 and 0. Any non-zero count means HIS RBAC data already exists. Record the counts and stop. Do not delete permissions or roles.

Section 3 also contains these queries. Their runbook expectations apply only after migration 299 (`14` permission rows, and `0` role grants). They are not Section 1 pass conditions. They are listed so the DBA does not confuse them with the preflight counts:

```sql
SELECT COUNT(*) FROM rateb_permissions WHERE slug LIKE 'his.%' AND module = 'his_foundation';
SELECT COUNT(*) FROM rateb_role_permissions rp JOIN rateb_permissions p ON p.id = rp.permission_id
 WHERE p.slug LIKE 'his.%';
```

Before initialization, the Section 1 counts are the required evidence. If those counts are 0, these Section 3 queries are unnecessary for the preflight.

## 6. `admin_his` existence and tables

Section 1 does not provide a query that tests whether `admin_his` exists. Do not invent `SHOW DATABASES`, `information_schema` lookups, or any other existence query.

The only runbook statement is:

```sql
SHOW TABLES FROM admin_his;
```

Expected interpretation:

- If phpMyAdmin reports that the database does not exist, record that exact error. Section 1 treats a missing database as acceptable before initialization. This package does not create it.
- If the statement succeeds and returns no tables, record table count 0.
- If it returns tables, record every table name. Section 1 allows tables only when they are recorded in `his_schema_migrations`. The runbook does not provide the query that compares those tables with `his_schema_migrations`. Do not invent that query. Record the table list and stop.
- The runner refuses a database holding unmanaged tables (`his_migration_target_not_empty`).

## 7. Queries the runbook does not provide

Do not guess these. Mark the matching ticket item **NOT VERIFIED** until the owner supplies an approved query or a non-SQL record.

| Missing evidence | What the runbook actually says |
|---|---|
| Exact SQL for `@@log_bin` and `@@log_bin_trust_function_creators` | Section 1 says to record the two variables. It does not print the `SELECT` statements. |
| Whether `admin_his` exists | Section 1 says "if it exists" and then gives only `SHOW TABLES FROM admin_his;`. |
| Table count as a `COUNT(*)` | Section 1 says `SHOW TABLES FROM admin_his;` must be empty, or contain only tables recorded in `his_schema_migrations`. It does not give a count query. |
| Ledger comparison for existing `admin_his` tables | No `SELECT` from `his_schema_migrations` is provided in Section 1. |
| Approved tenant list | Section 1 requires company IDs on the change ticket. It gives no SQL to discover or approve tenants. |
| Named first HIS administrator | Section 1 requires an active tenant user, not a super admin, with e-mail. It gives no SQL to look up that user. Later bootstrap rules are refusal conditions, not a preflight lookup query. |
| Backup location, timestamp, or restore proof | Section 1 requires backups and restore confirmation. It gives no SQL and no backup path. |

## 8. Non-SQL checklist

Complete these outside phpMyAdmin. Do not treat a missing record as a pass.

### Backups and restore

- [ ] A full logical backup of `admin_rateb-erp` exists. Record path or backup job name, timestamp, and who took it.
- [ ] That backup covers at least `rateb_permissions`, `rateb_roles`, `rateb_role_permissions`, `rateb_user_roles`, and `rateb_migrations`. Record how this was confirmed.
- [ ] If `admin_his` exists, a backup of `admin_his` exists. Record path, timestamp, and owner. If `admin_his` does not exist, record that and mark this item not applicable.
- [ ] Restoration has actually been tested. Record the restore target, date, and result. A backup file's existence is not restore proof. If restoration was not tested, mark this item **NOT VERIFIED**.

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

Record one line per item: PASS, FAIL, or NOT VERIFIED, plus the raw evidence.

Initialization approval may be considered only when every Section 1 item above is PASS and every missing-query item is either resolved by the owner or explicitly accepted as NOT VERIFIED. This package itself is not that approval, and it does not initialize `admin_his`.
