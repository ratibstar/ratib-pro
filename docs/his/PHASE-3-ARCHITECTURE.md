# RATEB ERP + HIS — Phase 3 Unified System Architecture

| Field | Value |
|---|---|
| Document | `docs/his/PHASE-3-ARCHITECTURE.md` |
| Phase | 3 — Unified system architecture design |
| Status | Draft for owner review |
| Date | 2026-12-24 |
| Stack | PHP + MySQL/MariaDB + PDO. phpMyAdmin for inspection and administration. |
| Inputs used | Phase 1 audit findings; `docs/his/PHASE-2-REQUIREMENTS.md`; approved 13-phase implementation roadmap |
| Implementation in this phase | None. No code, schema, SQL, or production change. |

This document designs how RATEB ERP and the new HIS operate as one expandable platform. It does not repeat the Phase 1 audit or the Phase 2 requirements catalog. It does not create tables or write application code.

**Roadmap verification note.** OA-00 is resolved. The approved roadmap is the 13 phases listed in Section 17. Phase order is unchanged. Architecture components are mapped to those phases in Section 17. Security and testing remain continuous through every phase.

---

## 1. Executive architecture overview

RATEB ERP remains the hospital back office. HIS is new clinical development inside the same PHP application and the same MySQL/MariaDB tenant database. Users share one identity, one session, one company, and one branch context. Clinical modules own patient care records. ERP modules own ledger, stock, procurement, HR, and payroll.

The recommended shape is a **modular monolith**:

- Existing ERP front controller, router, middleware, PDO, tenancy, and RBAC stay in place.
- HIS is a new module set with its own routes, controllers, services, models, and views.
- ERP and HIS talk through in-process PHP service contracts, not a second runtime.
- External systems later attach through versioned adapters (FHIR, NPHIES, Wasfaty, HESN, DICOM).
- Clinical data lives only on MySQL/MariaDB. Unverified SQLite branch sync is excluded from HIS.

Security hardening is a prerequisite for healthcare access. HIS routes must not go live on the current optional-2FA, login-bypass, Super-Admin-bypass, and weak API-token path.

```mermaid
flowchart LR
  subgraph Clients
    Browser[Browser AR/EN]
    Mobile[Future mobile / devices]
    Ext[NPHIES / Wasfaty / HESN / PACS]
  end

  subgraph App["RATEB PHP application"]
    GW[Front controller + middleware]
    IAM[Identity, session, 2FA, RBAC]
    ERP[ERP modules]
    HIS[HIS clinical modules]
    ADP[Integration adapters]
    JOB[CLI jobs / outbox]
  end

  subgraph Data
    DB[(MySQL / MariaDB tenant DB)]
    FS[Private file store]
    PACS[(Future PACS object store)]
  end

  Browser --> GW
  Mobile --> GW
  Ext --> ADP
  GW --> IAM
  IAM --> ERP
  IAM --> HIS
  HIS --> ERP
  HIS --> ADP
  ERP --> DB
  HIS --> DB
  HIS --> FS
  ADP --> PACS
  JOB --> DB
```

---

## 2. Architecture diagrams

### 2.1 Request path

```mermaid
sequenceDiagram
  participant U as User
  participant MW as Middleware
  participant HIS as HIS controller/service
  participant ERP as ERP service
  participant DB as MySQL

  U->>MW: HTTPS request
  MW->>MW: Session, CSRF, 2FA gate, tenant, branch, permission
  alt denied
    MW-->>U: 401/403 + audit
  else allowed
    MW->>HIS: Authorized clinical action
    HIS->>DB: Tenant-scoped PHI read/write
    HIS->>HIS: Clinical audit event
    opt charge or stock boundary
      HIS->>ERP: In-process posting contract
      ERP->>DB: Invoice or stock movement
    end
    HIS-->>U: View or JSON
  end
```

### 2.2 Data ownership

```mermaid
flowchart TB
  Company[ERP company / tenant]
  Branch[ERP branch / facility]
  Dept[HIS department / unit]
  Patient[HIS patient MPI]
  Enc[HIS encounter]
  Order[HIS order]
  Charge[HIS charge]
  Invoice[ERP invoice / GL]
  Item[ERP inventory item]
  Move[ERP stock movement]

  Company --> Branch
  Branch --> Dept
  Company --> Patient
  Patient --> Enc
  Dept --> Enc
  Enc --> Order
  Enc --> Charge
  Charge --> Invoice
  Order --> Move
  Item --> Move
```

### 2.3 Facility hierarchy

```mermaid
flowchart TB
  T[Tenant = ERP company]
  F1[Facility = ERP branch]
  F2[Facility = ERP branch]
  D1[Department]
  D2[Department]
  C1[Clinic / unit]
  W1[Ward]
  B1[Bed]
  T --> F1
  T --> F2
  F1 --> D1
  F1 --> D2
  D1 --> C1
  D2 --> W1
  W1 --> B1
```

---

## 3. Component and module architecture

### 3.1 ERP and HIS boundaries

| Concern | Owner | Notes |
|---|---|---|
| Companies, plans, subscriptions | ERP | Unchanged system of record |
| Branches / facilities | ERP master, HIS consumer | HIS adds department, clinic, ward, bed under a branch |
| Users, passwords, sessions | Shared IAM on ERP core | HIS does not keep a second user table |
| Roles and permissions | Shared RBAC | HIS adds clinical permission slugs |
| HR employee and payroll | ERP | Practitioner profile links to HR/user |
| Procurement and suppliers | ERP | HIS consumption may trigger reorder later |
| Inventory, warehouses, batches | ERP | HIS dispense/perform requests a stock movement |
| Accounting, VAT, ZATCA | ERP | HIS emits finalized charges; ERP invoices |
| Patient identity and chart | HIS | New |
| Appointments, encounters, notes | HIS | New |
| Orders, LIS, RIS, pharmacy clinical | HIS | New; stock remains ERP |
| ADT, beds, ED, surgery | HIS | New. Core ADT/ED in Phase 6 where applicable; surgery and ICU/NICU in Phase 7 |
| Clinical audit and consent | HIS | New; ERP audit remains for back-office actions. Foundation in Phase 4; clinical use from Phase 6 |
| FHIR / NPHIES / Wasfaty / HESN / DICOM | HIS adapters | New. Phase 8, according to applicability |

### 3.2 Shared services

Reuse these existing ERP core capabilities after the security prerequisites in Section 6:

- Front controller and router
- PDO `Database` connection
- `TenantContext` and `BranchContext`
- Session manager, CSRF, security headers
- RBAC and plan/module gates
- Notifications
- Approval module, for administrative HIS exceptions
- Audit logger pattern, extended for clinical access
- i18n Arabic/English and RTL layouts
- CLI migration runner

HIS must not call request-time schema repair. HIS migrations run through the CLI runner only.

### 3.3 Independent clinical modules

Each HIS module is independently enableable by facility type, matching Phase 2 applicability:

| Module | Responsibility | Depends on |
|---|---|---|
| Facility setup | Departments, clinics, units, practitioner profiles | ERP company, branch, HR, users |
| MPI | Patient identity, duplicates, merge | Tenant, consent |
| Scheduling | Appointments, queues, reception | MPI, practitioners, departments |
| Encounter / EMR | Chart, notes, diagnoses, allergies, plans | MPI, encounter |
| Nursing | Vitals, nursing notes, MAR | Encounter |
| Orders | Lab, imaging, medication, procedure orders | Encounter, catalog |
| Pharmacy | Verify, dispense, MAR linkage | Orders, ERP inventory |
| LIS | Collect, result, verify | Orders |
| RIS | Schedule, report, verify | Orders |
| ADT / beds | Admit, transfer, discharge | Encounter, beds |
| ED | Temporary identity, triage | MPI, encounter |
| Surgery | Theatre, anesthesia | ADT, consent, inventory |
| Clinical billing | Charge capture, price list | Encounter, ERP accounting |
| Insurance | Coverage snapshot, later claims | MPI, billing |
| Consent / clinical audit | Legal and access records | IAM, MPI |
| Integration adapters | FHIR, NPHIES, Wasfaty, HESN, DICOM | Stable internal APIs |

ICU/NICU is an ADT/nursing specialization: same encounter and bed model, extra observation and device-charting in Phase 7. It is not a separate identity or billing system.

### 3.4 Module communication

Inside the monolith, modules call PHP service interfaces. They do not share controllers. Cross-module writes that affect ERP use a boundary service with an idempotency key.

Recommended HIS layout, following the existing ERP MVC pattern rather than a new framework:

- `rateb-erp/routes/modules/his.php` and `his-api.php`
- `rateb-erp/app/Controllers/His/`
- `rateb-erp/app/Services/His/`
- `rateb-erp/app/Models/His/`
- `rateb-erp/views/his/`
- `rateb-erp/modules/his/` only if the owner later wants HIS packaged like POS; default is core `app/` because HIS is not an optional commercial add-on

This layout is a design recommendation. Placement remains Phase 2 question Q-03 and owner decision OA-01.

### 3.5 Dependency rules

1. HIS modules may read ERP masters: company, branch, user, employee, item, warehouse, tax code.
2. HIS modules may not write ERP ledger or stock tables directly. They call posting services.
3. ERP modules may not write clinical tables.
4. Adapters may not bypass HIS authorization or clinical audit.
5. Reports may join HIS and ERP data only inside the same tenant and allowed branches.

---

## 4. ERP/HIS responsibility boundaries

| Workflow | HIS | ERP |
|---|---|---|
| Login and 2FA | Consumes | Owns IAM after hardening |
| Register patient | Owns | None |
| Book appointment | Owns | Practitioner must be an active user/employee or approved visiting clinician |
| Clinical note | Owns | None |
| Dispense drug | Owns clinical verify/dispense | Owns quantity, batch, warehouse movement |
| Lab/radiology result | Owns | Optional later consumption posting |
| Capture charge | Owns | None until finalize |
| Issue invoice / ZATCA | Requests posting | Owns invoice, tax, ZATCA path |
| Purchase reagents/drugs | Requests reorder | Owns PR/PO/supplier |
| Staff roster / payroll | Reads | Owns |
| Chart access audit | Owns | ERP audit remains for finance/HR |
| Backup of clinical DB | Shared operations | Same MySQL instance/database strategy as the tenant |

Boundary contracts, logical only:

1. **ChargePosting:** HIS billing document id → ERP invoice id, status, error.
2. **StockIssue:** HIS dispense/perform id → ERP movement id, status, error.
3. **PractitionerLookup:** user/employee id → license, specialty, active flag.
4. **FacilityContext:** session company and branch → HIS department scope.

Each contract is idempotent. A retry must not create a second invoice or a second stock issue.

---

## 5. Database architecture and data ownership

No tables are created in this phase. The future schema must follow this design.

### 5.1 Database strategy

- One MySQL/MariaDB database per ERP tenant deployment, matching the current ERP model: shared SaaS database with `company_id`, or a dedicated agency database when that host is already configured that way.
- HIS tables live in that same database so charge and stock posting can use local transactions where both sides are in-process.
- Table prefix recommendation: `rateb_his_*` for clinical tables. Existing `rateb_*` ERP tables stay ERP-owned.
- Engine: InnoDB, utf8mb4, foreign keys, PDO prepared statements.
- phpMyAdmin is for inspection. Schema change is migration-only.
- SQLite hybrid runtime is out of scope for HIS. Clinical reads and writes require MySQL/MariaDB.

Shared versus dedicated database for the first healthcare tenant remains Phase 2 Q-04 / OA-02. The architecture supports both existing ERP modes.

### 5.2 Data ownership

| Data class | Owner | Isolation keys |
|---|---|---|
| Company, branch, user, role | ERP | `company_id`, user id |
| Item, warehouse, batch, movement | ERP | `company_id`, `branch_id` |
| Invoice, payment, journal, ZATCA | ERP | `company_id` |
| Patient, identifier, consent | HIS | `company_id` |
| Encounter, note, diagnosis, order, result | HIS | `company_id`, `branch_id`, `encounter_id` |
| Department, bed, practitioner profile | HIS | `company_id`, `branch_id` |
| Charge document | HIS | `company_id`, `encounter_id` |
| Clinical audit | HIS | `company_id`, user, patient |
| Attachments metadata | HIS | `company_id`, patient/encounter |
| Attachment binaries | Private file store | Path not web-accessible |

### 5.3 Patient identity and clinical relationships

- Patient is tenant-scoped. MRN is unique per tenant.
- Identifiers (National ID, Iqama, passport, temporary ED id) hang off the patient.
- Encounter belongs to one patient, one facility, one department.
- Notes, diagnoses, orders, vitals, charges, and consents for a visit belong to the encounter.
- Allergies and problem list belong to the patient and appear on every encounter.
- Merge keeps a surviving patient id and alias MRNs.

Primary identifier policy remains Phase 2 Q-09 / OA-03. The data model stores multiple identifier types so the owner can choose matching rules without a redesign.

### 5.4 ERP financial and inventory relationships

- HIS charge lines reference the HIS service catalog and, after posting, the ERP invoice id.
- HIS dispense lines reference ERP inventory id, warehouse id, and batch id.
- ERP remains the only general ledger.
- Price list may live in HIS for clinical services, with tax treatment resolved at ERP posting. Exact tax mapping is confirmed with the billing entity (Phase 2 Q-11 / OA-04).

### 5.5 Tenant, company, facility, branch, department

| Logical term | Physical mapping |
|---|---|
| Tenant | ERP `company_id` |
| Organization | ERP company |
| Facility / hospital / clinic / lab / radiology center | ERP `branch_id` |
| Department | New HIS department under a branch |
| Clinic / unit / ward | New HIS location under a department |
| Bed | New HIS bed under a ward |

A medical complex is one company with multiple branches, or one branch with multiple departments. The owner chooses the operating model (OA-05). The hierarchy above supports both.

### 5.6 Transaction consistency and integrity

- Clinical write + clinical audit commit in one MySQL transaction.
- HIS finalize + ERP posting: same database, one transaction when both services share the connection; otherwise outbox row in the same transaction as the HIS finalize, then a job posts to ERP.
- Stock issue fails closed: if ERP rejects expired or insufficient stock, HIS dispense does not complete.
- Signed notes are immutable; addendum is a new row.
- Soft delete only for clinical records.
- Unique constraints: tenant+MRN, tenant+National ID/Iqama when present, one occupying patient per bed.
- Foreign keys from HIS rows to ERP company, branch, user, inventory, and invoice ids.

### 5.7 Indexing, backup, migration

Indexing priorities:

- Patient search: `(company_id, mrn)`, `(company_id, identifier_type, identifier_norm)`, `(company_id, mobile)`, `(company_id, dob, name_norm)`
- Chart: `(company_id, patient_id, started_at)` on encounters
- Worklists: `(company_id, branch_id, department_id, status)`
- Audit: `(company_id, patient_id, created_at)`, `(company_id, user_id, created_at)`

Backup:

- Daily full backup of the tenant MySQL database plus binlogs for point-in-time recovery
- Attachment store backed up with the database
- Quarterly restore test, including MPI and encounters
- phpMyAdmin is not a backup tool

Migration:

- Versioned SQL/PHP migrations in the existing ERP migration stream or a HIS-numbered stream owned by the same CLI runner
- No `ALTER` during web requests
- Expand/contract for breaking changes
- Rollback plan documented per migration

---

## 6. Security architecture

Authentication, authorization, session security, and API security are prerequisites for healthcare access. HIS production use is blocked until the Phase 1 findings below are closed.

### 6.1 Unified identity and authentication

- One ERP user account per person. No shared clinical logins.
- Web login remains session-based.
- Password verification uses the same hasher path as ERP web login, including both password columns if both exist.
- Login bypass is disabled in every healthcare environment.
- Default seed passwords are rotated and forbidden in healthcare environments.
- Visiting clinicians, if approved (Q-14 / OA-06), still receive named user accounts.

### 6.2 Mandatory 2FA

- TOTP 2FA is mandatory for system administrators, department managers, and every user with any `his.chart.*` or clinical write permission.
- Users without 2FA enrolled cannot open HIS routes.
- API token issue requires password + 2FA.
- Recovery codes are hashed, single-use, and audited.
- 2FA secrets are encrypted at rest.

### 6.3 RBAC and clinical permissions

- Deny by default. Empty permission or missing permission catalog denies access.
- Super Admin does not receive silent chart access.
- Clinical roles from Phase 2 map to permission groups `his.*`.
- Facility scope: user may access only assigned branches and departments.
- Chart open requires `his.chart.view` plus a care relationship or department assignment, except break-glass.

### 6.4 Tenant and facility isolation

- Tenant id comes from the authenticated session or token, never from an untrusted client field alone.
- Every HIS query includes `company_id`.
- Branch filters apply to worklists and encounters.
- Cross-tenant tests are a release gate.
- Dedicated agency databases, when used, contain only that agency’s PHI.

### 6.5 Session and CSRF

- Cookies: Secure, HttpOnly, SameSite.
- Clinical idle timeout, shorter than ordinary ERP browsing if the owner sets one (OA-07). Until then, use a conservative clinical timeout and re-auth for sign and break-glass.
- CSRF tokens bind to the server session. Cookie-only CSRF acceptance is not used for HIS forms.
- Session id regenerates at login and at 2FA success.

### 6.6 API authentication, scopes, rate limits

- Bearer tokens hashed at rest.
- Tokens carry explicit scopes such as `his.patient.read`, `his.order.write`, `erp.invoice.post`. Plan-module slugs alone are not sufficient for HIS.
- Token lifetime is short for interactive clients; integration tokens are named, scoped, and revocable.
- Rate limits per token, user, and IP on auth and clinical search.
- Failed auth is locked out consistently with web login.

### 6.7 Clinical record access auditing

- Every chart view, search that returns a patient identity, print, export, create, update, sign, merge, and break-glass event is written to the clinical audit store.
- Audit rows include user, role, tenant, branch, patient, encounter, action, timestamp, IP, and user agent.
- Application users cannot update or delete audit rows.
- Logs must not store full clinical notes or raw National IDs in unprotected application logs.

### 6.8 Break-glass

- Available only to named clinical roles approved by the owner (Q-13 / OA-08).
- Requires reason, patient, and re-authentication.
- Grants time-limited chart access.
- Writes a high-priority audit event and notifies the reviewer.
- Reviewer identity is an owner decision; the architecture provides the queue and audit trail.

### 6.9 Phase 1 findings addressed by this design

| Phase 1 finding | Architecture response |
|---|---|
| Default Super Admin password in seed/docs | Forbidden in healthcare environments; rotate before any PHI |
| Optional login bypass | Hard-disabled for healthcare hosts |
| Optional 2FA | Mandatory for privileged and clinical access |
| Super Admin RBAC bypass | Removed for HIS routes; break-glass only |
| Entity permission allow-if-empty | HIS middleware denies when permission is missing |
| API token skips 2FA and checks only one password column | Token issue uses full password verify + 2FA + scopes |
| CSRF cookie fallback | HIS forms require session-bound CSRF |
| PDO multi-statements | HIS data access uses single prepared statements; disable multi-statements for HIS connections if ERP-wide change is approved |
| Request-time schema ensure | HIS never mutates schema on request |
| Hybrid SQLite | Clinical data stays on MySQL/MariaDB |
| CSP unsafe-inline | Reduce inline script on HIS screens; track as hardening work |
| Committed Chrome profile data | Exclude from healthcare builds; treat as a source-control hygiene item |
| Narrow API v1 | New versioned HIS API; ERP v1 remains for existing ERP clients |

---

## 7. API architecture

### 7.1 Versioned structure

| Surface | Path | Audience |
|---|---|---|
| Existing ERP API | `/api/v1/...` | Current ERP/mobile clients |
| HIS REST API | `/api/his/v1/...` | HIS UI, future mobile, internal integrations |
| Future FHIR | `/fhir/r4/...` | NPHIES and external HIE |

HIS UI may use server-rendered PHP for MVP. The HIS REST API is still designed now so mobile and adapters do not scrape HTML.

### 7.2 ERP-to-HIS communication

Because both run in one PHP application, the primary integration is in-process service calls. HTTP between ERP and HIS is unnecessary for MVP.

External clients use `/api/his/v1`. ERP posting services remain callable from HIS PHP code and, later, from scoped integration tokens.

### 7.3 Authentication and authorization

- Browser: session + CSRF + 2FA gate.
- API: Bearer token + scope + tenant + branch + resource permission.
- FHIR in Phase 8: same token/scopes, mapped to FHIR resources.
- No anonymous clinical endpoints.

### 7.4 Scopes and resource permissions

Examples:

- `his.patient.read` / `his.patient.write`
- `his.encounter.read` / `his.encounter.write`
- `his.chart.read` / `his.chart.sign`
- `his.order.write`
- `his.pharmacy.dispense`
- `his.lab.verify`
- `his.radiology.report`
- `his.billing.finalize`
- `erp.invoice.read`

A token with `his.patient.read` still cannot read another tenant’s patients. Resource checks run after scope checks.

### 7.5 Error handling and audit

Standard JSON error body: `code`, `message`, `request_id`. No stack traces to clients. No PHI in error messages beyond what the caller is already authorized to see.

Every HIS API write and every chart read through API is audited with `request_id`.

Idempotency-Key header on posting and dispense endpoints.

### 7.6 Future HL7 FHIR

- Internal model stays relational.
- FHIR facade translates Patient, Encounter, Observation, DiagnosticReport, MedicationRequest, Coverage, and Claim.
- FHIR server is an adapter, not a second system of record.
- NPHIES uses this facade in Phase 8 when that integration is applicable.
- No FHIR endpoint is implemented in this phase.

```mermaid
flowchart LR
  UI[HIS PHP UI]
  API["/api/his/v1"]
  FHIR["/fhir/r4 adapter"]
  SVC[HIS services]
  ERP[ERP posting services]
  NPHIES[NPHIES]
  UI --> SVC
  API --> SVC
  FHIR --> SVC
  SVC --> ERP
  FHIR --> NPHIES
```

---

## 8. Workflow architecture

### 8.1 Clinical workflows

Clinical state lives on the encounter and order status machines defined in Phase 2. Architecture rule: status changes are service methods, not ad-hoc SQL from controllers.

Core flows: register → book → check-in → encounter → note/sign → order → fulfill → charge → discharge/follow-up.

Hospital flows add triage, admit, bed assign, MAR, and discharge summary.

### 8.2 Administrative workflows

- Facility and department setup
- User, role, and 2FA enrollment
- Price list and service catalog
- Practitioner activation
- Invoice review and refund through ERP
- Audit review and break-glass review

### 8.3 Approval engine

Reuse the existing ERP approval module for administrative exceptions:

- Duplicate-patient override
- Discharge with outstanding balance
- Break-glass review
- Claim write-off later

Clinical signing is not an approval-engine document. A physician signs in the EMR. Approval is for policy exceptions.

### 8.4 Notifications

Reuse ERP notifications for:

- Appointment reminders
- Critical lab/radiology results
- Break-glass alerts
- Failed ERP posting

SMS/email gateways remain ERP-owned. Message text must avoid unnecessary clinical detail.

### 8.5 Background jobs and events

Use PHP CLI jobs, consistent with the current stack. Do not introduce a new language or broker unless later justified and approved.

Job types:

- Outbox posting to ERP if a posting cannot complete inline
- Notification dispatch
- Later: NPHIES/Wasfaty/HESN retries
- Audit archive according to retention policy

Domain events stay internal: `EncounterSigned`, `OrderPlaced`, `ResultReleased`, `ChargeFinalized`, `PatientMerged`. Adapters subscribe later. MVP can handle events synchronously plus a small outbox table for ERP posting.

---

## 9. Facility and multi-tenancy

### 9.1 Hospitals and medical complexes

- Hospital: one or more branches, departments including ED, wards, theatre, lab, RIS, pharmacy.
- Medical complex: multiple clinics/departments, shared MPI within the tenant, optional shared lab/RIS.
- Clinic, laboratory, and radiology center: same MPI and encounter core; unused modules stay disabled.

### 9.2 Shared resources

Within one tenant:

- MPI is shared across facilities.
- Practitioners may be assigned to multiple branches.
- Inventory remains ERP warehouse/branch scoped.
- Price lists may be tenant-wide or facility-specific.

Across tenants: no shared patients, charts, or tokens.

### 9.3 Multi-facility expansion

Adding a facility means adding an ERP branch, HIS departments, users, and catalogs. No new database technology. Cross-facility reporting requires an explicit permission.

Pilot facility type and branch count remain Q-01 and Q-02 / OA-09 and OA-10.

---

## 10. Infrastructure architecture

### 10.1 Environments

| Environment | Purpose | Data |
|---|---|---|
| Development | Feature work | Synthetic patients only |
| Testing | Automated and integration tests | Synthetic, resettable |
| Staging | UAT, restore drills, adapter sandbox | De-identified or synthetic |
| Production | Live care | Real PHI, hardened IAM |

Production is not accessed in this phase. Healthcare production requires the Section 6 prerequisites.

### 10.2 File and medical document storage

- Clinical attachments stored outside the web root.
- Download through authorized PHP handlers with audit.
- Virus scanning recommended before go-live (OA-11).
- DICOM objects, when in scope, live in PACS or approved object storage. MySQL stores UIDs and metadata only.
- phpMyAdmin does not manage attachment binaries.

### 10.3 Backup and disaster recovery

- Encrypted MySQL backups and attachment backups
- Documented restore procedure
- Phase 2 targets: RPO ≤ 15 minutes, RTO ≤ 4 hours for MVP; ED RTO ≤ 1 hour after hospital hardening
- Restore test is an acceptance gate

### 10.4 Monitoring and logging

- Application health, DB connectivity, job failures, posting failures
- Auth failure and lockout metrics
- Clinical audit volume and break-glass alerts
- No PHI in unprotected logs
- phpMyAdmin access limited to named DBAs and itself audited at the host level

### 10.5 Scalability and availability

- Stateless PHP app servers behind TLS termination
- MySQL primary with backups; replica optional later for reporting
- Target from Phase 2: 200 concurrent clinical users per hospital tenant without architecture change
- Availability 99.5% MVP; 99.9% for ED hospitals after hardening

---

## 11. Future expansion

The modular monolith and adapter pattern leave room for later modules without changing the stack:

| Expansion | Architectural slot |
|---|---|
| LIS | HIS LIS module in Phase 6; analyzer adapter in Phase 7 or 8 as applicable |
| RIS / PACS / DICOM | HIS RIS module in Phase 6; PACS/DICOM in Phase 7; metadata in MySQL |
| Pharmacy | HIS pharmacy module in Phase 6; ERP stock boundary; Wasfaty adapter in Phase 8 |
| ICU / NICU | Phase 7 ADT + nursing specialization; same encounter/bed model |
| Surgery | Phase 7 HIS surgery module; consent; inventory issue |
| Emergency | Phase 6 HIS ED module where the facility type requires it; temporary identity; merge |
| NPHIES | Phase 8 FHIR adapter + claim workflow, according to applicability |
| ZATCA | Remains ERP invoice path; healthcare invoice posting in Phase 5, compliance evidence in Phase 9 |
| HESN / Wasfaty / MOH reporting | Phase 8 outbound adapters after clinical core is stable |

Disabled modules do not load routes. Facility type controls the enabled set.

---

## 12. Technology decisions and justifications

| Decision | Choice | Justification |
|---|---|---|
| Language | PHP | Approved stack; existing ERP |
| Database | MySQL/MariaDB + PDO | Approved stack; existing ERP; phpMyAdmin operations |
| Application shape | Modular monolith | Matches current ERP; avoids a second runtime |
| HIS placement | New module set in the ERP app | Shared IAM, tenant, and transactions; pending OA-01 |
| Clinical store | MySQL/MariaDB only | SQLite sync is unverified for PHI |
| ERP-HIS integration | In-process services + idempotent posting | Same process and database; simpler than HTTP |
| External healthcare exchange | Adapters, FHIR later | Keeps internal model stable |
| Jobs | PHP CLI + outbox | No new language or broker |
| Files | Private filesystem or approved object store | Attachments are not DB blobs |
| Admin SQL | phpMyAdmin inspect; migrations change schema | Matches current operations |
| New language or DB | Not introduced | Requires documented justification and approval |

---

## 13. Implementation dependencies

| ID | Dependency | Blocks |
|---|---|---|
| DEP-01 | Phase 2 requirements accepted | Detailed design freeze |
| DEP-02 | This architecture accepted | Schema design and coding |
| DEP-03 | OA-00 resolved against the approved 13-phase roadmap | Claiming roadmap compliance |
| DEP-04 | Security prerequisite design approved | Any HIS login with PHI; Phase 4 implements the foundation |
| DEP-05 | Owner answers to Phase 2 Q-01–Q-20 | Pilot scope in Phases 5–7 and 13; not a Phase 4 blocker |
| DEP-06 | Dev/test MySQL environments | Phase 4 and later implementation |
| DEP-07 | DBA phpMyAdmin procedure | Operations |
| DEP-08 | Billing entity and ZATCA status | Phase 5 invoice posting design freeze |
| DEP-09 | PACS/NPHIES/Wasfaty/HESN only if contracted | Phase 7–8 adapter work |

Build order follows the approved 13-phase roadmap in Section 17. Phase 2 Section 15 remains the clinical build sequence inside Phases 4–8; it does not add or reorder roadmap phases.

---

## 14. Risks and mitigation

| Risk | Impact | Mitigation |
|---|---|---|
| HIS launched on current ERP auth | PHI exposure | Security prerequisites as a release gate |
| Dual ledger or dual stock | Financial/stock errors | ERP remains system of record; idempotent posting |
| SQLite used for clinic offline | Divergent charts | HIS MySQL-only until a separate validation |
| Super Admin chart browsing | Uncontrolled PHI access | Deny silent access; break-glass with review |
| Request-time DDL | Uncontrolled schema | CLI migrations only |
| Roadmap drift | Sequence mismatch | Follow the 13 approved phases in Section 17; do not add or reorder phases |
| Unanswered pilot questions | Wrong MVP cut | Keep OA items open; architecture stays facility-configurable |
| Adapter scope creep | Delayed clinical core | Adapters after MPI/EMR/orders |
| PHI in logs or phpMyAdmin exports | Privacy incident | Log redaction; DBA procedure; PDPL review |
| Posting retry duplicates | Double invoice or stock issue | Idempotency keys |

---

## 15. Decisions requiring owner approval

Unresolved items are recorded, not decided.

| ID | Decision | Source | Architecture default until decided |
|---|---|---|---|
| OA-00 | **Resolved.** Approved 13-phase roadmap recorded in Section 17 | Phase 3 final alignment | Roadmap supplied by owner; order unchanged |
| OA-01 | HIS inside `rateb-erp` as a module | Phase 2 Q-03 | Recommended default: yes, modular monolith |
| OA-02 | Shared SaaS DB vs dedicated agency DB for first tenant | Phase 2 Q-04 | Support both existing ERP modes |
| OA-03 | Primary patient identifier policy | Phase 2 Q-09 | Store National ID, Iqama, passport; matching rules pending |
| OA-04 | Invoice legal entity and ZATCA status | Phase 2 Q-11 | HIS posts to ERP; ERP owns ZATCA |
| OA-05 | Complex as multi-branch vs multi-department | Phase 2 scope | Hierarchy supports both |
| OA-06 | Visiting clinicians without HR records | Phase 2 Q-14 | Named user account required either way |
| OA-07 | Clinical session idle timeout | Phase 2 security | Conservative timeout + re-auth for sign/break-glass |
| OA-08 | Break-glass roles and reviewer | Phase 2 Q-13 | Architecture provides controls; names pending |
| OA-09 | First pilot facility type | Phase 2 Q-01 | Modules enableable by facility type |
| OA-10 | One branch vs several in pilot | Phase 2 Q-02 | Branch scope always enforced |
| OA-11 | Attachment malware scanning before go-live | Operations | Recommended |
| OA-12 | Cash-only vs insurance co-pay at MVP | Phase 2 Q-05 | Cash posting path first |
| OA-13 | NPHIES / Wasfaty / HESN at first go-live | Phase 2 Q-06–Q-08 | Later adapters unless contract requires |
| OA-14 | PDPL notices, consent wording, retention | Phase 2 Q-10, Q-12 | Controls designed; legal text pending |
| OA-15 | In-house vs referred lab/RIS | Phase 2 Q-15 | Order/result core works for both |
| OA-16 | Existing PACS at pilot site | Phase 2 Q-16 | RIS without PACS for MVP |
| OA-17 | Hijri on printouts | Phase 2 Q-17 | Gregorian storage; display option later |
| OA-18 | Downtime procedure | Phase 2 Q-18 | Back-entry with audit |
| OA-19 | Keep recruitment medicals separate from EMR | Phase 2 Q-19 | Recommended default: separate |
| OA-20 | Document acceptor and change control | Phase 2 Q-20 | Required before later phases |
| OA-21 | Disable PDO multi-statements ERP-wide | Phase 1 finding | HIS uses single statements; ERP-wide change needs approval |
| OA-22 | Clinical data retention and backup encryption standard | Phase 2 SEC-14/18 | Encrypted backups required; retention period pending |

---

## 16. Architecture acceptance criteria

This phase is complete when:

1. `docs/his/PHASE-3-ARCHITECTURE.md` exists and contains the sections required by the Phase 3 brief.
2. ERP and HIS boundaries, shared services, and clinical modules are defined.
3. Database ownership, tenancy, integrity, indexing, backup, and migration strategy are defined without creating tables.
4. Security architecture addresses Phase 1 findings and makes IAM a prerequisite.
5. API, workflow, facility, infrastructure, and expansion designs are present.
6. Unresolved business decisions are listed, not invented.
7. Roadmap verification status is explicit: OA-00 is resolved against the approved 13-phase roadmap in Section 17.
8. Phase 4 prerequisites are listed, and remaining OA items are preserved.
9. No application code, ERP file change, schema, SQL, package, deployment, commit, push, or production access occurred.

Architecture is acceptable for later phases when the owner:

1. Accepts or amends this document.
2. Confirms the Section 17 mapping to the approved 13-phase roadmap.
3. Answers the OA items that affect MVP cut before the phases that need them.
4. Approves security prerequisites as a gate before PHI.

---

## 17. Roadmap alignment

### 17.1 Approved 13 phases

The approved implementation roadmap consists of these 13 phases, in this order:

1. Existing RATEB ERP Audit.
2. Healthcare Requirements Analysis.
3. Unified Architecture Design.
4. Shared Foundation Development.
5. Healthcare ERP Development.
6. Core HIS Development.
7. Advanced and Specialized Medical Modules.
8. National and Healthcare Integrations.
9. Security, Infrastructure, and Compliance.
10. Applications and User Interfaces.
11. Analytics and Artificial Intelligence.
12. Testing and Acceptance.
13. Data Migration and Go-Live.

Priority structure:

- P0: Phases 1–4.
- P1: Phases 5–6.
- P1 according to applicability: Phases 8–9.
- P1 for launch: Phases 10, 12, and 13.
- P2: Phase 7.
- P3: Phase 11.

Security and testing remain continuous activities throughout the project. No phase is added, removed, or reordered.

### 17.2 Architecture-to-phase mapping

| Architecture component | Primary phase | Also continues in |
|---|---|---|
| Phase 1 ERP audit baseline | 1 | Referenced by later phases |
| Phase 2 requirements baseline | 2 | Referenced by later phases |
| This architecture, boundaries, stack, MySQL-only PHI | 3 | All later phases |
| Shared IAM, session, CSRF, 2FA gate, deny-by-default RBAC | 4 | 9, and continuous security |
| Tenant, company, branch context; facility/department foundation | 4 | 5, 6 |
| HIS permission catalog and clinical role hooks | 4 | 6, 10 |
| API auth, token scopes, rate limits | 4 | 8, 9 |
| Clinical audit store and break-glass controls | 4 foundation | 6, 9 |
| Migration runner discipline; no request-time DDL; MySQL-only HIS | 4 | 9, 13 |
| In-process ERP/HIS posting contracts | 4 contracts | 5, 6 |
| ERP finance, inventory, procurement, HR reuse and healthcare enhancements | 5 | 6, 13 |
| ZATCA invoice path through ERP | 5 | 9 |
| MPI, appointments, encounters, EMR, consent | 6 | 10, 12 |
| Orders, pharmacy, LIS, RIS without PACS | 6 | 7, 8 |
| Cash charge capture and ERP invoice posting | 6 | 5, 12 |
| ADT, beds, ED where facility type requires them | 6 | 7, 10 |
| Surgery, ICU/NICU, PACS/DICOM, analyzers, controlled drugs | 7 | 8, 10 |
| NPHIES, Wasfaty, HESN, FHIR, MOH reporting adapters | 8 | 9, 12 |
| Environments, backup/DR, monitoring, PDPL operating controls, hardening evidence | 9 | Continuous security |
| Arabic/English UI, RTL/LTR, clinical screens, printouts | 10 | 12 |
| Analytics and AI | 11 | After core operations exist |
| Functional, security, isolation, restore, and UAT | 12 | Continuous testing |
| Data migration, cutover, hypercare | 13 | After Phase 12 acceptance |

Phase 2 Section 15 sequencing maps onto this roadmap as follows: IAM and facility foundation → Phase 4; ERP healthcare enhancements and posting → Phase 5; MPI/EMR/orders/pharmacy/LIS/RIS and applicable ADT/ED → Phase 6; specialized modules → Phase 7; external integrations → Phase 8.

### 17.3 Phase 4 dependencies and prerequisites

Phase 4 is Shared Foundation Development. It may start when the items below are true. It must not wait for pilot-facility, NPHIES, PACS, or other later-phase business answers.

**Required to start Phase 4**

| ID | Prerequisite | Status |
|---|---|---|
| P4-01 | Phase 1 audit findings available | Met |
| P4-02 | Phase 2 requirements document available | Met: `docs/his/PHASE-2-REQUIREMENTS.md` |
| P4-03 | Phase 3 architecture available and roadmap-aligned | Met by this document |
| P4-04 | OA-00 resolved | Met |
| P4-05 | Approved stack remains PHP + MySQL/MariaDB + PDO | Met |
| P4-06 | Clinical data remains MySQL/MariaDB only | Met |
| P4-07 | Phase 4 scope limited to shared foundation, not Phase 5–8 feature delivery | Required during Phase 4 |

**Phase 4 foundation scope**

- Harden shared authentication, sessions, CSRF, 2FA gates, and deny-by-default authorization.
- Establish tenant and branch enforcement for future HIS routes.
- Add the HIS permission catalog and clinical role hooks without opening clinical charts on unhardened IAM.
- Define posting-contract interfaces and clinical-audit plumbing.
- Keep schema changes on the CLI migration path. This alignment task itself creates no schema.
- Use synthetic data only. No production access.

**Unresolved decisions that do not block Phase 4**

OA-01 through OA-22 remain open. Phase 4 uses the architecture defaults already recorded:

- OA-01: modular monolith inside the ERP application, pending confirmation.
- OA-02: support both shared and dedicated ERP database modes.
- OA-03: store multiple identifier types; matching policy can wait for Phase 6.
- OA-04, OA-12: ERP remains the ledger; cash posting design can wait for Phase 5–6.
- OA-05, OA-09, OA-10: facility hierarchy is configurable; pilot cut waits for Phases 5–6 and 13.
- OA-06, OA-07, OA-08: named accounts, conservative timeout, and break-glass controls can be built before reviewer names are chosen.
- OA-11, OA-14, OA-22: scanning, PDPL text, and retention are Phase 9 / go-live gates.
- OA-13, OA-15, OA-16: integration and PACS choices belong to Phases 7–8.
- OA-17, OA-18: print and downtime details belong to Phases 10 and 12.
- OA-19: keep recruitment medicals separate, the recorded default.
- OA-20: owner acceptance remains the change-control gate; it does not change the technical foundation design.
- OA-21: HIS uses single prepared statements even if ERP-wide multi-statement disable is still pending.

**Phase 4 confirmation**

Phase 4 can begin without violating any unresolved architectural prerequisite. Remaining OA items are business, pilot, legal, or later-phase integration decisions. They do not require a different stack, a second database, SQLite clinical storage, or a change to ERP/HIS boundaries. Phase 4 must still treat security as continuous work and must not place real PHI into production.

### 17.4 Verification result

| Check | Result |
|---|---|
| Phase 1 audit used as technical baseline | Yes |
| Phase 2 requirements used as functional baseline | Yes |
| Approved 13-phase roadmap followed | Yes. OA-00 resolved. Order unchanged. |
| Stack remains PHP + MySQL/MariaDB + PDO | Yes |
| Clinical data independent of unverified SQLite sync | Yes |
| Security designed as prerequisite and continuous | Yes |
| No invented or reordered phases | Yes |
| Phase 4 can start without unresolved architectural blockers | Yes |

---

## 18. Document control

| Version | Date | Change |
|---|---|---|
| 0.1 | 2026-12-24 | Initial unified architecture for RATEB ERP + HIS |
| 0.2 | 2026-12-24 | OA-00 resolved. Mapped architecture to the approved 13-phase roadmap. Added Phase 4 prerequisites. |

Next allowed work after acceptance: Phase 4 Shared Foundation Development, when explicitly authorized. Schema creation and coding remain forbidden in this Phase 3 alignment task.
