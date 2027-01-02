# Phase 5 — Cash charge capture

| Field | Value |
|---|---|
| Phase | 5 — Healthcare ERP |
| Requirement | BIL-02 Charge capture from encounter events |
| Migration | `rateb-erp/migrations-his/0008_his_charge_capture.php` |
| Production | Not applied. Do not run this migration until an explicit production approval. |

## Scope

Cash charge capture is the first incomplete Phase 5 billing slice after the service catalog, the facility price list, cost centers, and clinical inventory readiness.

The screen records a cash charge for one encounter. The encounter must be arrived, in progress, or finished. The unit price is copied from the active facility cash price. Quantity is 1 to 20. The stored amount does not change if the price list changes later.

The screen shows the encounter number, medical record number, and patient name. It does not open a chart, diagnosis, prescription, or clinical order. It does not create an ERP invoice, receipt, refund, or ZATCA document.

## Access

- Capture and view require `his.billing.finalize`.
- Accountant and insurance templates already hold that permission.
- Platform Super Admin selects one company first. The Super Admin flag does not grant clinical chart access.
- After that selection, Platform Super Admin sees and charges only active facilities of that company.
- A missing or invalid company or facility selection grants no charge access.
- A facility-limited user sees and charges only that facility.
- Company users stay inside their own company.

## Out of this slice

- ERP cash invoice posting (BIL-03)
- Patient statements
- Insurance prices on the charge
- Pharmacy stock issue
- ZATCA healthcare invoicing
