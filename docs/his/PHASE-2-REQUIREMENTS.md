# RATEB ERP + HIS — Phase 2 Healthcare Requirements (BRD/SRS)

| Field | Value |
|---|---|
| Document | `docs/his/PHASE-2-REQUIREMENTS.md` |
| Phase | 2 — Healthcare requirements analysis |
| Status | Draft for business review |
| Date | 2026-12-24 |
| Technology constraint | PHP + MySQL/MariaDB with PDO. phpMyAdmin for administration and SQL inspection. |
| Source of technical baseline | Phase 1 read-only audit of RATEB ERP (`rateb-erp/`) |
| Implementation in this phase | None. No code, schema, SQL, or production change. |

This document is the implementation contract for HIS. Coding starts only after the open questions in Section 16 are decided and this document is accepted.

---

## 1. Executive summary

RATEB ERP is the hospital back-office system. It already provides companies, branches, RBAC, accounting, procurement, inventory, HR, payroll, and operational reporting. Clinical HIS does not exist and must be built as new functionality on the approved PHP + MySQL/MariaDB stack.

HIS will own the patient journey: identity, appointments, encounters, clinical documentation, orders, pharmacy, laboratory, radiology, admission, billing events, insurance, discharge, consent, and clinical audit. ERP will remain the system of record for finance posting, procurement, warehouses, staff master, payroll, and statutory accounting.

Reuse is mandatory where the ERP capability already matches the workflow. Enhancements are required for pharmacy inventory, facility/department mapping, clinical roles, scoped APIs, and healthcare security. Clinical modules are new development.

Saudi dependencies (PDPL, ZATCA, NPHIES, Ministry of Health, HESN, Wasfaty, HL7 FHIR, DICOM) are identified as requirements and integration targets. This document does not claim that any integration, certification, or regulatory compliance has been achieved.

**MVP (P0 + selected P1)** covers a single-facility ambulatory and basic inpatient path: MPI, appointments, encounters, notes, diagnoses, orders, pharmacy dispense, lab/radiology order-result, cash billing through ERP, consent, and clinical audit. NPHIES, PACS/DICOM, surgery, HESN, and Wasfaty are later phases unless a go-live facility contract requires them.

---

## 2. Project scope

### 2.1 In scope

Healthcare facilities:

- Hospitals
- Medical complexes
- Clinics
- Laboratories
- Radiology centers

Patient journey:

Registration, patient identity, appointments, reception, consultation, diagnosis, treatment plans, orders, pharmacy, laboratory, radiology, admission, beds, surgery, discharge, billing, insurance, and follow-up.

Clinical modules listed in Section 4.

ERP reuse mapping in Section 9.

Roles in Section 6.

Database design requirements in Section 8. Schema creation is out of this phase.

### 2.2 Out of scope for Phase 2

- Application code
- Database tables, migrations, seeds, or phpMyAdmin changes
- Production access
- Package installation
- HIS implementation
- Claims of live NPHIES, ZATCA healthcare, HESN, Wasfaty, FHIR, or DICOM connectivity

### 2.3 Facility applicability

| Capability | Hospital | Medical complex | Clinic | Laboratory | Radiology center |
|---|---|---|---|---|---|
| MPI / registration | Required | Required | Required | Required | Required |
| Appointments / reception | Required | Required | Required | Optional | Optional |
| EMR / encounters / notes | Required | Required | Required | Limited (referral context) | Limited (referral context) |
| Pharmacy | Required | Required | Required if dispensing | Out of scope unless co-located | Out of scope unless co-located |
| LIS | Required | Required | Order + result view | Core | Out of scope unless co-located |
| RIS | Required | Required | Order + result view | Out of scope unless co-located | Core |
| PACS / DICOM | P2 | P2 | P3 | Out of scope | P2 |
| Inpatient / beds / surgery | Required | Optional | Out of scope | Out of scope | Out of scope |
| Emergency / triage | Required | Optional | Optional | Out of scope | Out of scope |
| Billing / insurance | Required | Required | Required | Required | Required |

### 2.4 Approved architecture constraints

- Keep PHP and MySQL/MariaDB with PDO.
- Do not introduce PostgreSQL or another database without documented justification and written approval.
- HIS clinical records use the MySQL/MariaDB ERP tenant database. The hybrid SQLite branch appliance is out of scope for PHI until a separate sync validation is approved.
- HIS is a new module set inside the RATEB ERP application boundary, sharing `company_id` tenancy and `branch_id` facility mapping.
- phpMyAdmin is for inspection and administration. Application schema changes go through controlled migrations after this phase. Manual table edits in phpMyAdmin are not an accepted HIS change process.

---

## 3. Patient journey workflows

Each step lists the actor, HIS responsibility, ERP responsibility, and priority.

### 3.1 Registration and patient identity (P0)

1. Reception searches by National ID, Iqama, passport, mobile, or MRN.
2. HIS runs duplicate detection before create.
3. If a match is confirmed, the existing MPI record is reused.
4. If no match, HIS creates the patient, identifiers, contacts, next of kin, and coverage flags.
5. HIS issues a facility MRN unique within the tenant.
6. Consent for treatment and privacy notice is captured.

ERP: none for identity. Company and branch context come from the signed-in user.

### 3.2 Appointments (P0)

1. Scheduler books a slot against practitioner, department, and branch.
2. HIS checks practitioner availability and double-booking rules.
3. Patient receives confirmation in Arabic or English.
4. No-show and cancellation update the slot.

ERP: practitioner must exist as an HR employee or contracted clinician linked to a user account.

### 3.3 Reception and check-in (P0)

1. Reception confirms identity, demographics, and coverage.
2. HIS opens or links an encounter.
3. Queue token is issued.
4. Eligibility check is recorded. Live NPHIES eligibility is P2 unless contracted for MVP.

ERP: visit deposit or co-pay can create a cashier receipt that posts to accounting.

### 3.4 Consultation, diagnosis, treatment plan (P0 / P1)

1. Nurse records vitals (P1).
2. Physician opens the encounter chart.
3. Physician records complaint, history, examination, diagnosis, and plan.
4. Physician places orders.
5. Encounter is signed. Signed notes are immutable except by addendum.

ERP: none for clinical content.

### 3.5 Orders, laboratory, radiology (P1)

1. Physician orders lab or imaging.
2. HIS creates an order with patient, encounter, priority, and requesting clinician.
3. Department accepts, collects or performs, and returns a result.
4. Critical results notify the requesting clinician.
5. Result is visible on the chart after verification.

ERP: reagent and film consumption can issue inventory after dispense/perform is confirmed (P1 enhancement).

### 3.6 Pharmacy (P1)

1. Physician orders medication.
2. Pharmacist verifies allergy, interaction, dose, and coverage.
3. Pharmacist dispenses against batch and expiry.
4. HIS records dispense, partial fill, or reject.
5. Inventory quantity decreases in ERP.

ERP: item master, warehouse, batch/expiry, stock movement. Pharmacy clinical verification is HIS.

### 3.7 Admission, beds, inpatient stay (P1)

1. Physician requests admission.
2. Bed manager assigns ward, room, and bed.
3. Nursing documents vitals, notes, and medication administration.
4. Transfer and discharge orders update bed status.

ERP: room/bed is a HIS location. Ward cost centers map to ERP accounting dimensions.

### 3.8 Surgery and anesthesia (P2)

1. Surgeon books theatre.
2. Pre-op checklist and consent are completed.
3. Anesthesia record and operative note are signed.
4. Implants and consumables are issued from inventory.
5. Post-op orders continue on the inpatient encounter.

### 3.9 Emergency and triage (P1 for hospitals)

1. Unidentified or emergency patient can be registered with a temporary identity.
2. Triage nurse assigns acuity.
3. Temporary identity is merged to a full MPI record when identity is confirmed.
4. Emergency encounter follows the same order and billing rules, with downtime registration allowed.

### 3.10 Billing and insurance (P1 cash; P2 insurance)

1. HIS collects chargeable events: consult, procedure, bed-day, drug, lab, imaging.
2. Cashier prices the encounter from the facility price list.
3. HIS sends a billing document to ERP accounting.
4. ERP issues the invoice and, where the legal entity is in ZATCA scope, uses the existing ZATCA path.
5. Insurance staff record payer, policy, and claim status. Live NPHIES claim submission is P2.

### 3.11 Discharge and follow-up (P1)

1. Physician writes discharge summary.
2. Pharmacy reconciles discharge medications.
3. Billing clears outstanding charges or records approved credit.
4. Bed is released.
5. Follow-up appointment is booked.
6. Chart is closed. Later access is read-only except addendum and follow-up encounter.

---

## 4. Functional requirements by module

Priority key: **P0** architecture and MVP foundation. **P1** initial hospital operations. **P2** advanced/specialized. **P3** future.

### 4.1 Patient Master / MPI — P0

| ID | Requirement | Priority |
|---|---|---|
| MPI-01 | Create, search, update, and deactivate a patient within one tenant (`company_id`). | P0 |
| MPI-02 | Store Arabic and English names, sex, date of birth, nationality, National ID / Iqama / passport, mobile, address, and preferred language. | P0 |
| MPI-03 | Issue a tenant-unique MRN. MRN never reuses a retired number. | P0 |
| MPI-04 | Detect duplicates on National ID/Iqama, and on name + date of birth + mobile. Block silent create when a hard match exists. | P0 |
| MPI-05 | Support merge of duplicate records with surviving MRN, alias MRNs, and full audit. | P1 |
| MPI-06 | Support temporary emergency identity and later merge. | P1 |
| MPI-07 | Record next of kin, guardian for minors, and communication consent. | P0 |
| MPI-08 | Prevent cross-tenant patient search and display. | P0 |

### 4.2 Appointments and encounters — P0

| ID | Requirement | Priority |
|---|---|---|
| ENC-01 | Maintain schedules by branch, department, practitioner, and slot duration. | P0 |
| ENC-02 | Book, reschedule, cancel, check in, and mark no-show. | P0 |
| ENC-03 | Open encounters of type outpatient, emergency, inpatient, and diagnostic-only. | P0 |
| ENC-04 | Every clinical document, order, and charge belongs to one encounter. | P0 |
| ENC-05 | Encounter status: planned, arrived, in-progress, finished, cancelled. | P0 |
| ENC-06 | Queue display for reception and clinics. | P1 |
| ENC-07 | Recurring follow-up appointments. | P1 |

### 4.3 EMR / EHR, clinical notes, diagnoses, treatment plans — P0 / P1

| ID | Requirement | Priority |
|---|---|---|
| EMR-01 | Longitudinal chart: demographics, allergies, problems, medications, encounters, results, documents. | P0 |
| EMR-02 | Structured clinical note with complaint, history, examination, assessment, and plan. | P0 |
| EMR-03 | Diagnosis coding with ICD-10 as the default code set; free text allowed until coding is confirmed. | P0 |
| EMR-04 | Allergy and adverse-reaction list with severity. | P0 |
| EMR-05 | Treatment plan with goals, orders, and review date. | P1 |
| EMR-06 | Sign, lock, and addendum. Unsigned notes remain draft. | P0 |
| EMR-07 | Attach scanned documents to the chart with access control. | P1 |
| EMR-08 | Problem list distinct from encounter diagnoses. | P1 |

### 4.4 Nursing and vital signs — P1

| ID | Requirement | Priority |
|---|---|---|
| NUR-01 | Record vital signs: temperature, pulse, respiratory rate, blood pressure, SpO2, pain, height, weight, BMI. | P1 |
| NUR-02 | Nursing notes and shift handover. | P1 |
| NUR-03 | Medication administration record for inpatients. | P1 |
| NUR-04 | Intake/output and basic nursing assessments. | P2 |
| NUR-05 | Abnormal vital alerts to the responsible clinician. | P1 |

### 4.5 Medication orders and pharmacy dispensing — P1

| ID | Requirement | Priority |
|---|---|---|
| PHR-01 | Medication order: drug, dose, route, frequency, duration, indication, prescriber. | P1 |
| PHR-02 | Pharmacist verify, reject, or request clarification. | P1 |
| PHR-03 | Dispense against ERP item, batch, and expiry. Block expired stock. | P1 |
| PHR-04 | Partial dispense and remaining quantity. | P1 |
| PHR-05 | Allergy and duplicate-therapy warning at prescribe and dispense. | P1 |
| PHR-06 | Controlled-drug register with witness and running balance. | P2 |
| PHR-07 | Wasfaty e-prescription submission when the facility is in Wasfaty scope. | P2 |
| PHR-08 | Outpatient and inpatient pharmacy workflows. | P1 |

### 4.6 Laboratory Information System (LIS) — P1

| ID | Requirement | Priority |
|---|---|---|
| LIS-01 | Lab catalog: test, specimen, container, turnaround. | P1 |
| LIS-02 | Order, collect, receive, result, verify, and release. | P1 |
| LIS-03 | Numeric and text results with reference ranges by age and sex. | P1 |
| LIS-04 | Critical-result notification and acknowledgement. | P1 |
| LIS-05 | Corrected report with reason; original result retained. | P1 |
| LIS-06 | Analyzer interface. | P2 |
| LIS-07 | Send-out tests to external laboratories. | P2 |

### 4.7 Radiology Information System (RIS) — P1

| ID | Requirement | Priority |
|---|---|---|
| RIS-01 | Imaging catalog: modality, body part, contrast, preparation. | P1 |
| RIS-02 | Order, schedule, perform, report, verify, and release. | P1 |
| RIS-03 | Radiologist report with findings and impression. | P1 |
| RIS-04 | Critical-finding notification. | P1 |
| RIS-05 | Worklist by modality and priority. | P1 |

### 4.8 PACS and DICOM — P2

| ID | Requirement | Priority |
|---|---|---|
| PAC-01 | Store DICOM study identifiers linked to the RIS order and patient. | P2 |
| PAC-02 | Launch or embed a DICOM viewer for authorized clinicians. | P2 |
| PAC-03 | Receive studies from modalities via DICOM or a PACS broker. | P2 |
| PAC-04 | Do not store diagnostic image binaries in MySQL row data. Store metadata in MySQL and objects in approved file/PACS storage. | P2 |
| PAC-05 | Access to images is audited. | P2 |

### 4.9 Inpatient and bed management — P1

| ID | Requirement | Priority |
|---|---|---|
| BED-01 | Ward, room, and bed master per branch. | P1 |
| BED-02 | Bed status: available, occupied, reserved, cleaning, blocked. | P1 |
| BED-03 | Admit, transfer, and discharge with timestamps. | P1 |
| BED-04 | Bed occupancy and pending-admission worklists. | P1 |
| BED-05 | Isolation and gender rules as configurable constraints. | P2 |

### 4.10 Emergency and triage — P1

| ID | Requirement | Priority |
|---|---|---|
| ED-01 | Emergency registration with temporary identity. | P1 |
| ED-02 | Triage acuity and waiting-time clock. | P1 |
| ED-03 | ED tracking board. | P1 |
| ED-04 | Disposition: discharge, admit, transfer, deceased. | P1 |

### 4.11 Surgery and anesthesia — P2

| ID | Requirement | Priority |
|---|---|---|
| OR-01 | Theatre schedule and case booking. | P2 |
| OR-02 | Pre-operative checklist and surgical consent. | P2 |
| OR-03 | Operative note and anesthesia record. | P2 |
| OR-04 | Implant and consumable issue linked to inventory. | P2 |
| OR-05 | WHO-style surgical safety checklist. | P2 |

### 4.12 Medical billing and insurance claims — P1 / P2

| ID | Requirement | Priority |
|---|---|---|
| BIL-01 | Facility price list by service, payer class, and branch. | P1 |
| BIL-02 | Charge capture from encounter events. | P1 |
| BIL-03 | Cash invoice, receipt, refund, and credit note through ERP accounting. | P1 |
| BIL-04 | Patient statement and outstanding balance. | P1 |
| BIL-05 | Insurance policy, eligibility snapshot, co-pay, and coverage limits. | P1 |
| BIL-06 | Claim draft, submission status, remittance, and denial. | P2 |
| BIL-07 | NPHIES eligibility, pre-authorization, claim, and remittance. | P2 |
| BIL-08 | Package and DRG-style billing. | P3 |

### 4.13 Discharge and follow-up — P1

| ID | Requirement | Priority |
|---|---|---|
| DIS-01 | Discharge summary: diagnoses, procedures, medications, follow-up. | P1 |
| DIS-02 | Discharge medication reconciliation. | P1 |
| DIS-03 | Financial clearance or approved exception before bed release, configurable by facility. | P1 |
| DIS-04 | Follow-up appointment booking from discharge. | P1 |
| DIS-05 | Death registration fields when disposition is deceased. | P1 |

### 4.14 Consent and clinical audit — P0

| ID | Requirement | Priority |
|---|---|---|
| CON-01 | Capture privacy notice acknowledgement and treatment consent. | P0 |
| CON-02 | Procedure-specific consent with signer, witness, and timestamp. | P1 |
| CON-03 | Record consent withdrawal where legally applicable. | P1 |
| AUD-01 | Log every clinical chart view, print, export, create, update, sign, and merge. | P0 |
| AUD-02 | Audit record includes user, role, tenant, branch, patient, encounter, action, timestamp, and source IP. | P0 |
| AUD-03 | Break-glass access requires reason and produces a high-priority audit event. | P1 |
| AUD-04 | Audit logs are append-only for application users. | P0 |

### 4.15 Facility, department, and practitioner setup — P0

| ID | Requirement | Priority |
|---|---|---|
| FAC-01 | Map ERP company to healthcare tenant and ERP branch to facility/site. | P0 |
| FAC-02 | Department master: clinic, ward, lab, radiology, pharmacy, theatre, ED. | P0 |
| FAC-03 | Practitioner profile linked to ERP HR employee and ERP user, with license number and specialty. | P0 |
| FAC-04 | Service catalog shared by scheduling, ordering, and billing. | P1 |

---

## 5. Business rules

| ID | Rule | Priority |
|---|---|---|
| BR-01 | A patient belongs to exactly one tenant. Cross-tenant identity sharing is forbidden unless a later approved MPI federation design exists. | P0 |
| BR-02 | National ID or Iqama, when present, is unique per tenant. | P0 |
| BR-03 | Clinical data is written only against an open or explicitly amended encounter. | P0 |
| BR-04 | A signed clinical note cannot be edited. Correction is an addendum. | P0 |
| BR-05 | Orders require a licensed requesting practitioner. | P0 |
| BR-06 | Pharmacy cannot dispense an unverified order. | P1 |
| BR-07 | Expired or quarantined stock cannot be dispensed. | P1 |
| BR-08 | Lab and radiology results are visible to clinicians only after verification, except preliminary critical alerts. | P1 |
| BR-09 | A bed has at most one occupying patient at a time. | P1 |
| BR-10 | Discharge cannot complete while required unsigned documents remain, unless a documented override is recorded. | P1 |
| BR-11 | Charges post to ERP only after the HIS billing document is finalized. | P1 |
| BR-12 | ERP remains the ledger. HIS does not keep a second general ledger. | P0 |
| BR-13 | Soft delete is used for clinical records. Physical delete of PHI is forbidden in the application. | P0 |
| BR-14 | Minors require a guardian contact. | P0 |
| BR-15 | Break-glass access is time-limited and reviewed. | P1 |
| BR-16 | Insurance claim submission is blocked until required clinical and coding fields are present. | P2 |
| BR-17 | Temporary emergency identities cannot receive a final insurance claim until merged or fully identified. | P1 |
| BR-18 | Arabic is the default clinical and UI language. English is fully supported. | P0 |
| BR-19 | Dates are stored in Gregorian. Hijri display is a presentation option. | P1 |
| BR-20 | HIS users inherit ERP company and branch scope. A user cannot open a chart outside assigned facilities. | P0 |

---

## 6. User roles and permissions

Roles below are HIS clinical roles. They sit on top of existing ERP RBAC. Super Admin platform bypass is not acceptable for routine clinical chart access.

Least privilege: each role receives only the permissions required for its duties. Department managers receive operational reports for their department, not unrestricted chart export.

| Role | Responsibilities | Allowed | Denied by default |
|---|---|---|---|
| Physician | Diagnose, order, prescribe, sign notes, discharge | Own and covering encounters; chart read for patients under care; orders; prescriptions; results | User admin; price-list edit; stock adjustment; claim submission unless also privileged |
| Nurse | Vitals, nursing notes, MAR, triage support | Assigned ward/clinic patients; vitals; nursing notes; MAR | Diagnosis signing; prescription; result verification; billing finalize |
| Pharmacist | Verify and dispense | Pharmacy queue; medication orders; dispense; batch selection | Chart notes edit; lab result verify; user admin |
| Laboratory staff | Collect, result, verify per grade | Lab orders and results for assigned lab | Prescription; imaging report sign; billing |
| Radiologist | Report and verify imaging | RIS worklist; reports; image view | Pharmacy dispense; bed assignment |
| Receptionist | Register, book, check in, collect demographics | MPI demographics; appointments; encounter open; consent capture | Clinical notes; results; dispense; GL posting |
| Insurance staff | Coverage, eligibility snapshot, claim follow-up | Policy, claim status, remittance view | Clinical note edit; pharmacy; unrestricted chart export |
| Accountant | Invoices, receipts, refunds, ledger | ERP finance screens; HIS charge review | Clinical chart content beyond billing identifiers |
| Department manager | Workload, occupancy, TAT, exceptions | Department dashboards; staff roster view | Unrestricted PHI export; security admin |
| System administrator | Users, roles, facility setup, audit review | IAM, configuration, audit search | Silent chart browsing without break-glass; alteration of signed notes |

Permission groups to implement:

- `his.patient.*`
- `his.appointment.*`
- `his.encounter.*`
- `his.chart.view` / `his.chart.sign`
- `his.order.*`
- `his.pharmacy.*`
- `his.lab.*`
- `his.radiology.*`
- `his.bed.*`
- `his.billing.*`
- `his.insurance.*`
- `his.consent.*`
- `his.audit.view`
- `his.admin.*`

P0: role catalog, permission checks on every HIS route, facility scope.  
P1: break-glass, covering-physician assignment, department-scoped worklists.  
P2: specialty privileges (surgeon, anesthetist, pathologist).

---

## 7. ERP/HIS responsibility matrix

Legend: **Reuse** = use existing ERP as-is. **Enhance** = ERP change required. **New** = HIS development. **Boundary** = HIS event, ERP posting.

| Workflow | Existing ERP capability | HIS need | Decision |
|---|---|---|---|
| Tenant isolation | `company_id` + `TenantContext` | Same tenant on every PHI row | Reuse + HIS enforcement |
| Facility / site | `rateb_branches` / `branch_id` | Facility, department, ward, bed | Enhance mapping; New department/bed |
| Staff identity | HR employees, users, roles | Practitioner license and specialty | Enhance HR/user link |
| Authentication | Session login, optional 2FA, RBAC | Mandatory 2FA, clinical roles, no login bypass | Enhance ERP security before PHI go-live |
| Patient identity | None | MPI | New |
| Appointments / encounters | Marketing portal appointments only; not clinical | Clinical scheduling and encounters | New |
| EMR / notes / diagnoses | None | Chart | New |
| Nursing / vitals | None | Nursing | New |
| Medication clinical | None | Orders, verify, MAR | New |
| Drug stock | Inventory, warehouses, expiry, POS batches | Dispense against batch | Enhance inventory for pharmacy lots; New dispense |
| Laboratory | None | LIS | New |
| Radiology | None | RIS | New |
| PACS / DICOM | None | Image metadata and viewer launch | New |
| Medical devices | Asset calibration register | Biomedical device link to procedures | Enhance later; not an EMR |
| Recruitment medicals | Pre-employment fit/unfit | Not a patient chart | Keep separate |
| Procurement of drugs/reagents | PR, PO, RFQ, suppliers | Reorder from pharmacy/lab consumption | Reuse |
| Inpatient beds | None | ADT and beds | New |
| Clinical billing events | None | Charge capture | New |
| Invoices, receipts, GL, VAT | Accounting module | Post finalized HIS bills | Reuse + Boundary API |
| ZATCA e-invoicing | Existing ERP ZATCA services | Healthcare invoices through ERP | Reuse; compliance not claimed for HIS |
| Insurance / NPHIES | None | Coverage and claims | New |
| HR attendance / payroll | HR and payroll | Clinical staff remain ERP employees | Reuse |
| Operational reports | ERP reports / BI | Clinical KPIs | Enhance reporting; New clinical reports |
| Audit | ERP audit logs | Chart-access audit | Enhance + New clinical audit |
| API | API v1: token, HR ESS, suppliers, PR/PO, inventory | Scoped HIS APIs | Enhance API auth; New HIS endpoints |
| Hybrid SQLite branch runtime | Exists for ERP branch appliances | PHI | Do not use for HIS MVP |

### 7.1 Integration contracts (logical, not implemented)

1. **Charge posting:** HIS billing document → ERP invoice/receipt. ERP returns invoice number and posting status.
2. **Stock issue:** HIS dispense/perform → ERP stock movement with batch. ERP returns movement id or rejection.
3. **Practitioner lookup:** HIS reads ERP HR/user records for active clinicians.
4. **Facility context:** HIS uses ERP company and branch of the session.
5. **No dual ledger:** payments and tax documents live in ERP.

---

## 8. Data requirements

No tables are created in this phase. The future schema must satisfy the following.

### 8.1 Design principles

- Engine: InnoDB, utf8mb4, PDO prepared statements.
- Every PHI table includes `company_id`. Facility-scoped rows also include `branch_id`.
- Surrogate integer primary keys plus stable public UUIDs for external references.
- Soft delete (`deleted_at`) for clinical entities. No application hard delete of PHI.
- Created/updated actor and timestamps on every clinical row.
- Signed clinical content stored with signer, signed_at, and content hash.
- phpMyAdmin may inspect data. Application users never receive direct database credentials.

### 8.2 Main entities and relationships

| Entity | Key relationships | Notes |
|---|---|---|
| Tenant / company | Existing ERP `rateb_companies` | Owner of all HIS rows |
| Facility / branch | Existing ERP `rateb_branches` | Site of care |
| Department | Facility | Clinic, ward, lab, RIS, pharmacy, OR, ED |
| Location / bed | Department | Occupancy |
| User / practitioner | ERP user + HR employee | License, specialty |
| Patient | Tenant | MPI root |
| Patient identifier | Patient | National ID, Iqama, passport, MRN, temporary ID |
| Patient contact / guardian | Patient | Next of kin |
| Coverage | Patient, payer | Policy snapshot |
| Appointment | Patient, practitioner, facility, department | Slot |
| Encounter | Patient, facility, department, appointment optional | Clinical container |
| Clinical note | Encounter, author | Versioned; signed |
| Diagnosis | Encounter and/or problem list | ICD-10 |
| Allergy | Patient | Active/inactive |
| Vital sign | Encounter, recorder | Time series |
| Order | Encounter, requester | Lab, imaging, medication, procedure |
| Lab specimen / result | Order | Verify/release |
| Imaging study / report | Order | RIS; DICOM UIDs at P2 |
| Medication order / dispense | Order, ERP item, batch | Stock boundary |
| Admission / transfer / discharge | Encounter, bed | ADT |
| Procedure / surgery case | Encounter | P2 |
| Charge item | Encounter, service catalog | Billing source |
| Billing document | Encounter, ERP invoice reference | Boundary |
| Claim | Billing document, payer | P2 |
| Consent | Patient, encounter optional | Type, signer |
| Clinical audit event | User, patient, encounter | Append-only |
| Document attachment | Patient or encounter | Access-controlled files |

### 8.3 Patient identity and duplicate prevention

- Required search keys: MRN, National ID, Iqama, passport, mobile, name + date of birth.
- Hard match: same tenant + same National ID or Iqama → reuse, do not create.
- Soft match: similar name + same date of birth, or same mobile + same date of birth → warning and supervisor confirmation.
- Store normalized identifier values (digits only for National ID/Iqama).
- Merge writes an alias table so old MRNs still resolve.
- Unknown emergency patients receive a temporary identifier that cannot collide with MRN format.

### 8.4 Clinical records and encounters

- Encounter is the legal container for a visit or stay.
- Notes, diagnoses, orders, vitals, and charges reference `encounter_id`.
- Chart view assembles patient-level data (allergies, problems, identifiers) plus encounter history.
- Addenda reference the original signed note.

### 8.5 Orders and results

- One order header, one or more order items.
- Status: draft, placed, accepted, in-progress, completed, cancelled.
- Results reference order item, performer, verifier, and release time.
- Corrected results keep prior versions.

### 8.6 Medication and pharmacy records

- Medication order is a clinical order.
- Dispense references ERP inventory id, warehouse, batch, quantity, and pharmacist.
- MAR references inpatient encounter and dispense or ward stock issue.
- Controlled-drug ledger is separate and append-only (P2).

### 8.7 Facility, branch, and department

- `company_id` = healthcare organization tenant.
- `branch_id` = hospital, clinic, lab, or radiology site.
- Department belongs to one branch.
- User access is a list of allowed branches plus department assignments.

### 8.8 Data ownership and tenant isolation

- HIS queries always apply tenant filter from session context, never from an untrusted client-supplied company id alone.
- Super Admin clinical access, if ever allowed, is break-glass and audited.
- Agency dedicated databases, if used, contain only that agency’s PHI.
- Reports that cross facilities require an explicit multi-branch permission.

### 8.9 Sensitive health information protection

- Classify fields: identity, clinical, financial, credential.
- National ID, clinical notes, results, and attachments are sensitive.
- Display masking for identifiers on non-clinical screens where full value is not required.
- Attachments stored outside the web root, served through authorized download.
- Backups encrypted. Retention rules in Section 10.

---

## 9. Security and privacy requirements

These are mandatory before any healthcare production use. Phase 1 found ERP controls that are insufficient for PHI until hardened.

| ID | Requirement | Priority |
|---|---|---|
| SEC-01 | Unique named user accounts. Shared clinical logins are forbidden. | P0 |
| SEC-02 | Password policy: minimum length, complexity, no default seed password in any healthcare environment. | P0 |
| SEC-03 | Disable any login-bypass flag in healthcare environments. | P0 |
| SEC-04 | Mandatory TOTP 2FA for system administrators, department managers, physicians, pharmacists, and any user with chart access. | P0 |
| SEC-05 | Account lockout and login rate limiting remain enabled. | P0 |
| SEC-06 | RBAC with least privilege. Empty permission checks must deny, not allow. | P0 |
| SEC-07 | Super Admin does not receive silent unrestricted chart access. | P0 |
| SEC-08 | Session cookies: Secure, HttpOnly, SameSite. Idle timeout for clinical sessions. Re-authentication for sign and break-glass. | P0 |
| SEC-09 | CSRF protection bound to the server session. Cookie-only CSRF acceptance is not sufficient for HIS forms. | P0 |
| SEC-10 | API tokens are hashed at rest, scoped to HIS abilities, short-lived, and issued only after password + 2FA. | P0 |
| SEC-11 | API token issue must accept the same password columns as web login and must enforce 2FA. | P0 |
| SEC-12 | Clinical record access auditing as in AUD-01 to AUD-04. | P0 |
| SEC-13 | TLS for all browser and API traffic. | P0 |
| SEC-14 | Encryption at rest for database volumes, backups, and attachment storage. | P1 |
| SEC-15 | Secrets kept out of source control. phpMyAdmin access limited to named DBAs. | P0 |
| SEC-16 | Tenant and facility isolation tests before go-live. | P0 |
| SEC-17 | Export and print of charts require permission and audit. | P1 |
| SEC-18 | Retention and disposal policy approved by the facility. Default clinical retention is a business decision (see Q-12). | P1 |
| SEC-19 | Security headers suitable for PHI screens; reduce inline script exposure. | P1 |
| SEC-20 | Vulnerability review of HIS routes before production. | P1 |

Privacy:

- Collect only data required for care, billing, and legal reporting.
- Privacy notice in Arabic and English.
- Patient access, correction, and disclosure requests follow PDPL processes once legal counsel confirms the operating procedure.
- Workforce confidentiality acknowledgement is recorded for HIS users.

---

## 10. Saudi regulatory and integration requirements

None of the items below are implemented or certified in RATEB HIS today. Each is a dependency to plan, contract, and later verify.

### 10.1 PDPL — P0 policy, P1 operating controls

Personal Data Protection Law applies to patient identity and health data.

Requirements:

- Lawful basis and purpose for processing PHI.
- Privacy notice and consent records.
- Access control, audit, and breach handling procedure.
- Data-subject request handling.
- Cross-border transfer only with approved safeguards.
- Processor agreements for hosting and support.

Open legal confirmation is required before go-live (Q-10).

### 10.2 ZATCA — P1 for taxable invoices

ERP already contains ZATCA services. HIS must not create a second e-invoicing channel.

Requirements:

- Identify the legal entity that issues patient and insurer invoices.
- Finalize HIS charges into ERP invoices.
- Use the existing ERP ZATCA path where the entity is in scope.
- Credit notes and refunds follow the same path.

This document does not claim ZATCA healthcare invoicing is already certified for HIS.

### 10.3 NPHIES — P2 unless a contract requires earlier

NPHIES is the national health-insurance exchange. Typical transactions: eligibility, pre-authorization, claim, remittance.

Requirements:

- Facility and practitioner identifiers as required by NPHIES onboarding.
- FHIR-based message mapping.
- Eligibility snapshot stored on the encounter.
- Claim lifecycle and denial handling.
- Certificates, endpoints, and payer testing in a non-production NPHIES environment.

RATEB has no NPHIES integration today.

### 10.4 Ministry of Health — P1 operational, P2 reporting

Dependencies:

- Facility license and activity type (hospital, clinic, lab, radiology).
- Practitioner license (SCFHS) stored on the practitioner profile.
- Clinical documentation sufficient for inspection.
- CBAHI or other accreditation evidence is a facility quality program, not a current RATEB certification.

### 10.5 HESN — P2

HESN is the health electronic surveillance network for notifiable conditions.

Requirements:

- Flag notifiable diagnoses.
- Capture required surveillance fields.
- Export or transmit according to the then-current MOH interface specification.
- Manual reporting remains available until electronic submission is approved.

### 10.6 Wasfaty — P2

Wasfaty is the national e-prescription service.

Requirements:

- Determine whether the go-live facility must submit outpatient prescriptions to Wasfaty.
- Map medication orders to the Wasfaty drug catalog.
- Store submission status and errors.
- Local pharmacy dispense remains available for inpatient and non-Wasfaty paths.

### 10.7 HL7 FHIR — P2

Requirements:

- Internal HIS may keep a relational model.
- External exchange (NPHIES and future HIE) uses FHIR resources such as Patient, Encounter, Coverage, Claim, Observation, DiagnosticReport, and MedicationRequest.
- FHIR endpoints are authenticated, authorized, and audited.
- No FHIR server exists in RATEB today.

### 10.8 DICOM — P2

Requirements:

- RIS stores Study Instance UID, accession number, and modality.
- PACS or modality integration uses DICOM or an approved broker.
- Image access is authorized and audited.
- No DICOM/PACS implementation exists in RATEB today.

---

## 11. Non-functional requirements

| ID | Area | Requirement | Priority |
|---|---|---|---|
| NFR-01 | Performance | Patient search returns in ≤ 2 seconds for 100,000 patients per tenant under normal load. | P1 |
| NFR-02 | Performance | Chart open ≤ 3 seconds for a typical outpatient record. | P1 |
| NFR-03 | Performance | Appointment book/check-in ≤ 2 seconds. | P1 |
| NFR-04 | Availability | Clinical MVP target 99.5% monthly, excluding planned maintenance. Hospitals with ED target 99.9% after P1 hardening. | P1 |
| NFR-05 | Scalability | Design for multiple branches per tenant and at least 200 concurrent clinical users per hospital tenant without architecture change. | P1 |
| NFR-06 | Backup | Daily full backup plus more frequent binlog/incremental backup. Restore test at least quarterly. | P0 |
| NFR-07 | Disaster recovery | Documented RPO ≤ 15 minutes and RTO ≤ 4 hours for HIS MVP; hospital ED RTO ≤ 1 hour after P1. | P1 |
| NFR-08 | Language | Full Arabic and English UI, including clinical labels and printouts. | P0 |
| NFR-09 | Direction | RTL for Arabic, LTR for English, including forms, tables, and print. | P0 |
| NFR-10 | Usability | Reception registration of a known patient ≤ 8 fields on the primary path. Keyboard-friendly search. | P1 |
| NFR-11 | Usability | Critical alerts visible without opening a nested menu. | P1 |
| NFR-12 | Maintainability | HIS code lives in a distinct module namespace, with migrations, automated tests, and no request-time schema mutation. | P0 |
| NFR-13 | Maintainability | phpMyAdmin used for inspection. Schema changes only through reviewed migrations. | P0 |
| NFR-14 | Auditability | Clock source consistent; timestamps stored in UTC or a documented facility timezone with offset. | P0 |
| NFR-15 | Print | Arabic/English encounter summary, prescription, lab report, and invoice print layouts. | P1 |
| NFR-16 | Accessibility | Readable contrast, labeled fields, and error messages in the active language. | P1 |
| NFR-17 | Downtime | Paper downtime forms and later back-entry with audit. | P1 |
| NFR-18 | Observability | Application logs without writing full clinical notes or National IDs to unprotected log files. | P0 |

---

## 12. MVP versus future scope

### 12.1 MVP — required to start a controlled pilot

P0 plus the P1 items needed for one clinic or one hospital outpatient department, with optional basic inpatient if the pilot site is a hospital.

Included:

- Security hardening required for PHI (Section 9 P0)
- Facility, department, practitioner setup
- MPI, duplicate prevention, consent, clinical audit
- Appointments, reception, encounters
- EMR notes, diagnoses, allergies, sign/addendum
- Vital signs
- Medication order and pharmacy dispense against ERP stock
- Lab and radiology order/result without analyzer or PACS
- Cash billing through ERP
- Arabic/English and RTL/LTR
- Backup and restore procedure

Hospital pilot also includes:

- Admission, beds, discharge summary
- Emergency temporary identity and triage

### 12.2 Initial hospital operations — after MVP

- Nursing MAR and ward workflows
- Insurance policy and co-pay
- Inventory consumption for lab and radiology
- Department dashboards
- Follow-up scheduling
- Downtime back-entry

### 12.3 Advanced / specialized — P2

- NPHIES
- Wasfaty
- HESN
- PACS / DICOM
- Surgery and anesthesia
- Analyzer interfaces
- Controlled drugs
- FHIR APIs
- Claim remittance

### 12.4 Future — P3

- Patient portal
- Teleconsultation
- Advanced packages / DRG
- Multi-tenant MPI federation
- Clinical decision support beyond basic allergy/duplicate warnings
- Hybrid offline PHI (only after a dedicated validation)

---

## 13. Dependencies and acceptance criteria

### 13.1 Dependencies

| ID | Dependency | Needed for |
|---|---|---|
| D-01 | Phase 1 audit accepted | Baseline reuse decisions |
| D-02 | This Phase 2 document accepted | HIS design and coding |
| D-03 | Open questions in Section 16 answered | Scope freeze |
| D-04 | ERP security hardening plan approved | PHI go-live |
| D-05 | PHP + MySQL/MariaDB environments for dev/test | Implementation |
| D-06 | Named DBA process for phpMyAdmin inspection | Operations |
| D-07 | Facility license, practitioner list, service catalog, price list | Configuration |
| D-08 | Legal review of PDPL notices and retention | Go-live |
| D-09 | ZATCA taxpayer status of the billing entity | Invoicing |
| D-10 | NPHIES / Wasfaty / HESN onboarding, if in contracted scope | P2 integrations |
| D-11 | PACS/vendor decision, if imaging storage is in scope | P2 |
| D-12 | ERP charge-posting and stock-issue interface design | Billing and pharmacy |

### 13.2 Phase 2 acceptance criteria

This phase is complete when:

1. `docs/his/PHASE-2-REQUIREMENTS.md` exists and contains every section required by the Phase 2 brief.
2. Each module has prioritized requirements.
3. ERP reuse, enhancement, and new development are distinguished.
4. No application code, schema, SQL, package, or production change was made.
5. Open questions are listed for business decision.

### 13.3 MVP acceptance criteria (for later implementation phases)

1. A receptionist can register a patient, detect a duplicate National ID, book, and check in.
2. A physician can open the encounter, record a signed note and diagnosis, and place lab, imaging, and medication orders.
3. A pharmacist can dispense against a non-expired batch and ERP stock decreases once.
4. Lab and radiology can release a verified result to the chart.
5. A cashier can finalize charges and ERP holds the invoice.
6. A user without chart permission cannot open the record.
7. Every chart view is present in the clinical audit log.
8. Arabic RTL and English LTR both complete the registration-to-invoice path.
9. Tenant A cannot read Tenant B patients.
10. Restore from backup recovers MPI and encounter data in a test environment.

---

## 14. Functional requirements summary by priority

| Priority | Meaning | Contents |
|---|---|---|
| P0 | Essential architecture and MVP foundation | MPI, tenant/facility isolation, encounters, EMR sign/lock, consent, clinical audit, roles, security hardening, Arabic/English, ERP ledger boundary, backup |
| P1 | Initial hospital operations | Appointments operations, vitals, nursing, pharmacy, LIS, RIS, beds, ED, cash billing, insurance snapshot, discharge, follow-up, printouts |
| P2 | Advanced and specialized | NPHIES, Wasfaty, HESN, PACS/DICOM, surgery, analyzers, controlled drugs, FHIR |
| P3 | Future | Patient portal, telehealth, DRG, MPI federation, offline PHI |

---

## 15. Implementation sequencing (documentation only)

No coding in this phase. After acceptance, a later phase should follow this order:

1. Security hardening of ERP authentication, sessions, CSRF, API tokens, and RBAC deny-by-default.
2. Facility, department, practitioner, and HIS permission catalog.
3. MPI, consent, clinical audit.
4. Appointments, encounters, EMR.
5. Orders, pharmacy, LIS, RIS.
6. Charge capture and ERP invoice posting.
7. Inpatient/ED if the pilot facility requires them.
8. P2 integrations only after MVP acceptance.

---

## 16. Open questions requiring business decisions

| ID | Question | Why it matters |
|---|---|---|
| Q-01 | Which facility type is the first pilot: clinic, hospital, lab, or radiology center? | Determines whether beds, ED, LIS-core, or RIS-core are in MVP. |
| Q-02 | Is the pilot one branch or several branches of one company? | Affects scheduling, stock, and reporting scope. |
| Q-03 | Will HIS live inside `rateb-erp` as a module, which is the recommended default? | Confirms deployment and session model. |
| Q-04 | Shared SaaS ERP database or dedicated agency database for the first healthcare tenant? | Isolation and backup design. |
| Q-05 | Cash-only MVP, or insurance co-pay from day one? | Billing complexity. |
| Q-06 | Is NPHIES mandatory for the first go-live contract? | If yes, P2 moves into the go-live critical path. |
| Q-07 | Is Wasfaty mandatory for outpatient pharmacy at go-live? | Pharmacy interface scope. |
| Q-08 | Is HESN electronic reporting required at go-live? | Diagnosis workflow and reporting fields. |
| Q-09 | Which identifier is primary for Saudi patients: National ID, Iqama, or both with passport fallback? | MPI matching rules. |
| Q-10 | Has legal counsel confirmed PDPL notices, consent wording, and retention? | Go-live blocker. |
| Q-11 | Which legal entity issues invoices, and is that entity already on ZATCA e-invoicing? | Billing path. |
| Q-12 | What is the clinical record retention period for the pilot facility? | Storage, backup, and disposal. |
| Q-13 | Who may use break-glass access, and who reviews it? | Security operations. |
| Q-14 | Are practitioners employees only, or also visiting doctors without HR records? | Practitioner master design. |
| Q-15 | Will laboratory and radiology be in-house, referred out, or both? | LIS/RIS MVP depth. |
| Q-16 | Is an existing PACS already installed at the pilot site? | DICOM scope and vendor. |
| Q-17 | Should Hijri dates appear on clinical printouts? | UI and print design. |
| Q-18 | What downtime procedure does the facility already use? | NFR-17. |
| Q-19 | Are recruitment medicals and patient EMR to remain strictly separate, which is the recommended default? | Prevents mixing occupational health with patient charts. |
| Q-20 | Who accepts this document, and who owns subsequent change control? | Phase 3 start gate. |

---

## 17. Document control

| Version | Date | Author | Change |
|---|---|---|---|
| 0.1 | 2026-12-24 | Phase 2 analysis | Initial BRD/SRS for RATEB ERP + HIS |

Next allowed work after acceptance: Phase 3 design (data model and interface contracts). Schema creation and coding remain forbidden until that later phase is explicitly authorized.
