# RATEB HIS — Phase 6 MPI and encounter foundation

| Field | Value |
|---|---|
| Scope | Minimum Phase 6 foundation only |
| Database | `admin_his` |
| Migration | `rateb-erp/migrations-his/0007_his_mpi_encounters.php` |
| Production apply | Not authorized by this change |

This slice opens master patient identity and encounter lifecycle so a later Phase 5 charge can belong to one encounter. Clinical charts, diagnoses, prescriptions, orders, billing, pharmacy dispensing, and ZATCA invoicing stay closed.

## What this migration creates

All objects are created only in the HIS database.

| Object | Purpose |
|---|---|
| `his_mrn_sequences` | Per-company MRN counter in `last_issued`. A retired number is never reused. |
| `his_patients` | Tenant patient identity: names, sex, date of birth, nationality, National ID, Iqama, passport, mobile, address, preferred language, status. |
| `his_encounters` | Encounter owned by one company, one facility, and one patient. Status is planned, arrived, in progress, finished, or cancelled. |

`company_id`, `branch_id`, and user ids are scalar ERP references. There are no cross-database foreign keys. ERP tables are unchanged.

## Application grants after apply

The HIS application account needs `SELECT`, `INSERT`, and `UPDATE` on `his_mrn_sequences`, `his_patients`, and `his_encounters`. The grant template is `rateb-erp/migrations-his/grants/his_app_append_only_grants.example.sql`. This change does not apply those grants.

## Access

- Patient viewing needs `his.patient.read`. Registering and updating need `his.patient.write`.
- Encounter management needs `his.encounter.manage`.
- Platform Super Admin chooses one company first. That shell is not a tenant HIS grant.
- Company users stay in their company. Encounter lists follow the user’s allowed facilities.
- Foundation administration does not open patient records.

## Out of scope

Appointments, merge, temporary emergency identity, next of kin, consent, charts, notes, diagnoses, orders, charges, invoices, pharmacy, and ZATCA.

## Tests

These checks use throwaway `rateb_test_*` databases only:

```bash
php rateb-erp/tests/foundation/run-his-mpi-encounter-tests.php
php rateb-erp/tests/foundation/run-his-mpi-encounter-http-tests.php
php rateb-erp/tests/foundation/run-his-mpi-encounter-route-tests.php
php rateb-erp/tests/foundation/run-his-selected-migration-tests.php
php rateb-erp/tests/foundation/run-his-phase4-help-tests.php
```
