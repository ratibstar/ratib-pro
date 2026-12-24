# RATEB ERP + HIS — Phase 4 Implementation Report

| Field | Value |
|---|---|
| Document | `docs/his/PHASE-4-IMPLEMENTATION-REPORT.md` |
| Phase | 4 — Shared Foundation Development |
| Date | 2026-12-24 |
| Environment | Local development only |
| Clinical access | Not opened |
| Phase 5 / Phase 6 | Not started |

This report covers the shared foundation that will serve RATEB ERP and later HIS work. Existing ERP modules were reused. No clinical chart, patient master, encounter, or order screens were added.

## P0 remediation (supersedes the database and authorization notes below)

| Area | Current design |
|---|---|
| Databases | `admin_rateb-erp` stays the ERP database. HIS-owned tables live only in `admin_his`, created by `rateb-erp/bin/his-migrate.php` from `rateb-erp/migrations-his/` (ledger `his_schema_migrations`, checksums, target must equal the configured HIS database and never an ERP name). HIS rows hold ERP company, branch, user and HR department IDs as plain scalars; there are no cross-database foreign keys. |
| ERP migration 299 | `migrations/299_his_rbac_permissions.sql` only seeds the 14 `his.*` permissions into the ERP RBAC catalog. It creates no tables. |
| Departments | A HIS department is a placement of an ERP `rateb_hr_departments` row in a facility (branch). Its name is read from ERP; clinics, units and wards hang under it in the same facility. |
| Authorization | HIS routes, the HIS home module list and the HIS sidebar all go through `HisAccess` → `HisAuthorizationService`: authenticated user + resolved tenant + active membership in an active company + an explicit `his.*` grant from a role owned by that tenant + facility (ERP branch) access, and unit scope where a unit is given. Global roles and the super-admin flag grant nothing. Any lookup failure denies. |
| Role templates | `bin/his-role-templates.php --company=ID` creates or syncs the 10 tenant roles (`his-physician` … `his-system-administrator`), touching only their `his.*` grants. |
| Audit | `his_sensitive_audit_log` in `admin_his`; the hash covers every stored field; appends lock the tenant chain head (`FOR UPDATE`) with unique `(company_id, chain_seq)` and `(company_id, prev_hash)`; triggers block UPDATE/DELETE; `migrations-his/grants/*.example.sql` is the DBA template for an append-only app account. Audit write failure raises `HisAuditFailure` and the audited page returns 503 instead of rendering. |
| Role assignment | HIS roles are ordinary tenant roles in the ERP users screen and role matrix ("Hospital Information System (HIS)" group, Arabic and English labels). `AuthorizationService::roleAssignableToUser` lets a HIS-carrying role go only to a non-super-admin member of the role's tenant; global roles cannot receive `his.*`; "Company Full Access" and the branch seed never include `his.*`. `DatabaseHisScopeSource` denies super admins again at runtime. |
| First-user bootstrap | `bin/his-bootstrap-admin.php` (CLI, platform operator): once per tenant, `his-system-administrator` only, to an e-mail-confirmed active tenant member, recorded in the HIS audit chain, refused if any HIS holder exists or the audit write fails. Later assignments go through the tenant's ERP access administrator. |
| Role-change audit | `HisRoleChangeAudit` wraps every ERP path that grants, changes or revokes a HIS role (users screen, company admin linking, role create/edit/matrix/delete, access matrix, user and company deletes, dedicated-tenant reseeding, production reset, templates, `bin/his-revoke-roles.php` revoke/restore). It diffs HIS holdings and permission sets before and after the change inside the ERP transaction and appends `his_role_granted` / `his_role_revoked` / `his_role_permissions_changed` / `his_role_grant_denied` to the role tenant's chain before the ERP commit (actor, target, company, role, permissions, operation, outcome, source, UTC time). Audit failure rolls the ERP change back; a failed ERP commit after the append is recorded as `his_role_change_aborted`. ERP-only changes never open the HIS database. |
| DB accounts | Separate schema-owner (`RATEB_HIS_MIGRATOR_*`, used only by `his-migrate.php`) and append-only app account (`RATEB_HIS_DB_*`); two-phase grant template tested end-to-end in CI. |
| Rollback | `RATEB_HIS_ACCESS_DISABLED` kill switch (deny-only); audited `bin/his-revoke-roles.php` for role links (with restore); no HIS data or ERP data is deleted. `bin/his-audit-verify.php` is the read-only chain check. |
| Production engine | MariaDB 10.11.18, verified by `tests/foundation/run-his-mariadb-compat-tests.php` (migration 299, HIS schema, triggers and definer rules, append-only grants, binlog preflight, bootstrap, role audit, audit-verify CLI, R2/R3) and the full ERP chain 001–299. |
| Tests | `tests/foundation/run-phase4-foundation-tests.php`, `run-his-rollout-tests.php`, `run-his-role-audit-tests.php`, `run-his-mariadb-compat-tests.php` (isolated `rateb_test_*` databases only) and `tests/his/run-his-authorization-tests.php`; CI workflow `.github/workflows/his-foundation-tests.yml` runs them in a disposable MySQL 8 container and a disposable MariaDB 10.11.18 container with binary logging on. |

Rollout (owner-run, not performed by the agent): follow [`HIS-PRODUCTION-ROLLOUT-RUNBOOK.md`](HIS-PRODUCTION-ROLLOUT-RUNBOOK.md) — code deploy first, then ERP migration 299 → `admin_his` accounts and `his-migrate.php --target=admin_his` → app grants → `his-role-templates.php --company=ID` per approved tenant → `his-bootstrap-admin.php`. Until then the HIS shell and sidebar stay hidden for every user, including the super admin.

---

## 1. Components implemented

| Component | What was built | Reuse |
|---|---|---|
| Organizational structure | Company = organization/tenant, branch = facility, new org units for department/clinic/unit/ward, user-to-unit assignment, tenant/facility ownership checks | Existing `rateb_companies` and `rateb_branches` |
| Identity and access | HIS permission catalog, clinical role hooks, deny-by-default HIS authorization, Super Admin silent HIS access denied | Existing users, roles, ERP `AuthorizationService` unchanged for ERP routes |
| Healthcare security gates | `RATEB_HEALTHCARE_MODE` flag, login-bypass disabled when healthcare mode is on, API token password check accepts both password columns, healthcare-mode API tokens require 2FA, session-only CSRF helper for future HIS forms | Existing Auth, CSRF, API token issue |
| Audit foundation | Append-only sensitive audit table with SHA-256 hash chain, sensitive-access recorder, chain verification | Existing ERP `AuditService` left in place for back-office actions |
| Shared services | File foundation outside the web root; facades over existing Document, Notification, and Approval services; posting-contract interfaces only | `DocumentService`, `NotificationService`, `ApprovalService` |
| Clinical access block | Clinical chart permission checks and clinical file classification fail closed while healthcare mode is off | No HIS routes registered |

Healthcare mode defaults to off so current ERP login, CSRF cookie fallback, and API token issue continue to work.

---

## 2. Files created or modified

### Created

- `docs/his/PHASE-2-REQUIREMENTS.md` (copied into the repository)
- `docs/his/PHASE-3-ARCHITECTURE.md` (copied into the repository)
- `docs/his/PHASE-4-IMPLEMENTATION-REPORT.md`
- `rateb-erp/migrations/299_his_shared_foundation.sql`
- `rateb-erp/app/Foundation/HealthcareMode.php`
- `rateb-erp/app/Foundation/HisPermissionCatalog.php`
- `rateb-erp/app/Foundation/HisAuthorizationService.php`
- `rateb-erp/app/Foundation/OrganizationStructureService.php`
- `rateb-erp/app/Foundation/SensitiveAuditService.php`
- `rateb-erp/app/Foundation/FoundationFileService.php`
- `rateb-erp/app/Foundation/SharedFoundationServices.php`
- `rateb-erp/app/Foundation/PostingContracts.php`
- `rateb-erp/app/Foundation/HealthcareCsrf.php`
- `rateb-erp/app/Foundation/ApiCredentialVerifier.php`
- `rateb-erp/tests/foundation/run-phase4-foundation-tests.php`

### Modified

- `rateb-erp/config/app.php` — login bypass returns false when healthcare mode is enabled
- `rateb-erp/app/controllers/Api/ApiController.php` — token password check uses both password columns; healthcare mode requires 2FA before token issue

No existing ERP module was deleted or replaced. No clinical routes were added.

---

## 3. Tests performed and results

Command:

```bash
php rateb-erp/tests/foundation/run-phase4-foundation-tests.php
```

Database: local MariaDB database `rateb_phase4_foundation` only. Synthetic organizations, facilities, users, and files. No real patient data.

| Result | Count |
|---|---|
| Passed | 29 |
| Failed | 0 |

Covered:

- Healthcare mode default and enablement
- Deny-by-default HIS permissions
- Super Admin flag does not grant HIS chart access
- Clinical access blocked while healthcare mode is off
- API password verification on `password` and `password_hash`
- Healthcare-mode API token 2FA gate
- Reuse of ERP document, notification, and approval services
- Organization/facility/unit creation and tenant isolation
- Sensitive audit hash chain and tamper detection
- Synthetic file storage and clinical-file block
- HIS permission seed

PHP syntax checks on new and modified PHP files passed.

The foundation migration was applied only inside the isolated local test database by the test runner. It was not applied to production. It was not applied to a live ERP database.

---

## 4. Existing ERP compatibility findings

- ERP authorization still grants Super Admin the existing ERP bypass. HIS authorization does not use that bypass.
- Login bypass remains available for non-healthcare ERP hosts. Healthcare mode disables it.
- CSRF cookie fallback remains for existing ERP forms. `HealthcareCsrf` requires a session token when healthcare mode is on.
- API token issue still works without 2FA while healthcare mode is off. Password verification is stricter only in that it also accepts `password_hash`, matching web login.
- Document, notification, approval, company, branch, and ERP audit modules were reused, not duplicated.
- No change was made to accounting, inventory, HR, payroll, POS, or hybrid SQLite runtime.

---

## 5. Security findings addressed

| Phase 1 finding | Phase 4 action |
|---|---|
| Login bypass | Disabled when `RATEB_HEALTHCARE_MODE` is on |
| Optional 2FA for API tokens | Required for token issue when healthcare mode is on |
| API token checked only `password` | Verifier accepts `password` and `password_hash` |
| Super Admin RBAC bypass | Not used for HIS permissions |
| Empty permission allow | HIS authorization denies empty or non-`his.*` slugs |
| CSRF cookie fallback | HIS helper requires session token in healthcare mode |
| Missing clinical audit | Hash-chained sensitive audit foundation added |
| Clinical access before hardening | No clinical routes; clinical file class blocked while mode is off |

Not fully closed in Phase 4, and left for continuous security / Phase 9:

- Mandatory 2FA enrollment UI for all clinical users
- ERP-wide CSRF cookie-fallback removal
- ERP-wide Super Admin bypass removal
- PDO multi-statement disable (OA-21)
- Default seed password rotation in deployed environments
- Break-glass reviewer assignment (OA-08)

---

## 6. Remaining blockers and owner decisions

OA-01 through OA-22 remain open. Phase 4 used only the architecture defaults already recorded. No unresolved business answer was invented.

| ID | Status | Phase 4 handling |
|---|---|---|
| OA-01 | Open | Foundation classes live under `app/Foundation` inside the ERP app; HIS module layout still pending confirmation |
| OA-02 | Open | Uses existing company/branch tenant keys; supports both DB modes |
| OA-03 | Open | No patient identifier matching implemented |
| OA-04 | Open | Posting contracts defined; no invoice posting |
| OA-05 | Open | Org units support both multi-branch and multi-department models |
| OA-06 | Open | Named user accounts assumed; visiting-clinician policy not decided |
| OA-07 | Open | No new clinical session timeout invented |
| OA-08 | Open | Break-glass review queue not assigned to named reviewers |
| OA-09 / OA-10 | Open | Facility type and pilot branch count not chosen |
| OA-11 | Open | Malware scanning not implemented |
| OA-12 | Open | No billing |
| OA-13 | Open | No NPHIES/Wasfaty/HESN |
| OA-14 | Open | No PDPL legal text |
| OA-15 / OA-16 | Open | No LIS/RIS/PACS implementation |
| OA-17 / OA-18 | Open | No print or downtime UI |
| OA-19 | Open | Recruitment medicals left separate |
| OA-20 | Open | Owner acceptance still required for later change control |
| OA-21 | Open | HIS foundation uses single prepared statements; ERP-wide PDO change not made |
| OA-22 | Open | Retention period not chosen |

Blockers for later phases, not for this foundation drop:

- Healthcare mode must be enabled and 2FA enrolled before any clinical route is added.
- Migration `299_his_shared_foundation.sql` must be applied through the CLI migration runner on a development ERP database before organization/audit persistence is used by the running app.
- Phase 5 and Phase 6 remain unauthorized in this task.

---

## 7. Components not yet implemented

- Healthcare ERP enhancements (Phase 5): charge posting, pharmacy stock issue, ZATCA healthcare invoicing
- Core HIS (Phase 6): MPI, appointments, encounters, EMR, orders, pharmacy, LIS, RIS, ADT/ED
- Clinical UI and chart screens
- Break-glass runtime workflow with named reviewers
- Mandatory 2FA enrollment enforcement for interactive HIS login
- Notification templates for clinical events
- Approval flows for duplicate-patient override and discharge exceptions
- Production migration, deployment, and go-live

---

## 8. Owner-facing demonstration screens

Local demonstration only. Route: `/rateb-erp/public/foundation-preview`.

The preview uses synthetic in-memory data. It does not run migrations, does not open a clinical chart, and fails closed on production hosts and `RATEB_ENV=production`.

### Screens

| Screen | Local path |
|---|---|
| Overview | `/foundation-preview/overview` |
| Organization | `/foundation-preview/organization` |
| Roles and permissions | `/foundation-preview/roles` |
| Access denial | `/foundation-preview/access` |
| Audit | `/foundation-preview/audit` |
| Shared services | `/foundation-preview/services` |

Arabic: add `?lang=ar`. English: `?lang=en`.

Local server used for verification: `http://127.0.0.1:8080/foundation-preview`

### Screenshots

- `docs/his/screenshots/phase4-overview-en.png`
- `docs/his/screenshots/phase4-overview-ar.png`
- `docs/his/screenshots/phase4-overview-tablet.png`
- `docs/his/screenshots/phase4-organization-en.png`
- `docs/his/screenshots/phase4-organization-ar.png`
- `docs/his/screenshots/phase4-roles-en.png`
- `docs/his/screenshots/phase4-access-en.png`
- `docs/his/screenshots/phase4-access-ar.png`
- `docs/his/screenshots/phase4-audit-en.png`
- `docs/his/screenshots/phase4-services-en.png`

### Files created for the demonstration

- `rateb-erp/app/Foundation/Preview/FoundationPreviewGate.php`
- `rateb-erp/app/Foundation/Preview/FoundationPreviewCatalog.php`
- `rateb-erp/app/Foundation/Preview/FoundationPreviewI18n.php`
- `rateb-erp/app/Foundation/Preview/FoundationPreviewApp.php`
- `rateb-erp/views/foundation-preview/layout.php`
- `rateb-erp/views/foundation-preview/overview.php`
- `rateb-erp/views/foundation-preview/organization.php`
- `rateb-erp/views/foundation-preview/roles.php`
- `rateb-erp/views/foundation-preview/access.php`
- `rateb-erp/views/foundation-preview/audit.php`
- `rateb-erp/views/foundation-preview/services.php`
- `rateb-erp/public/foundation-preview/index.php`
- `rateb-erp/public/foundation-preview.php`
- `rateb-erp/public/assets/css/foundation-preview.css`
- `rateb-erp/tests/foundation/run-phase4-preview-tests.php`

### Files modified for the demonstration

- `rateb-erp/public/.htaccess` — local rewrite to the gated preview entry only
- `docs/his/PHASE-4-IMPLEMENTATION-REPORT.md`

### Demonstration test results

```bash
php rateb-erp/tests/foundation/run-phase4-preview-tests.php
php rateb-erp/tests/foundation/run-phase4-foundation-tests.php
```

| Suite | Result |
|---|---|
| Preview tests | 20 passed, 0 failed |
| Foundation tests | 29 passed, 0 failed |

HTTP checks on the local preview server:

- All six screens returned HTTP 200 in English and Arabic
- Arabic pages used `dir="rtl"`; English pages used `dir="ltr"`
- Access-denial page showed denied clinical and Super Admin cases
- Audit page showed synthetic resources and verified hash chain
- `Host: rateb.sa` returned HTTP 404

Existing full ERP suites such as POS V2 were not re-run. This environment has no loaded `admin_rateb-erp` database, and this task forbade SQL execution and migrations. Phase 4 foundation tests, which cover ERP reuse contracts, passed.

---

## 9. Compatibility and safety confirmation

- Development environment only.
- Production was not accessed or modified.
- Nothing was deployed, committed, or pushed.
- No SQL was executed. No migration was run in this demonstration task.
- No SQL was executed against a live database.
- Synthetic test data only. No real patient information or PHI.
- Existing ERP functionality was not deleted or replaced.
- Phase 5 and Phase 6 were not started.
