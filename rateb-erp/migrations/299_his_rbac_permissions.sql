-- RATEB ERP + HIS Phase 4: register the 14 HIS permissions in the shared ERP RBAC catalog.
-- Target: ERP database (admin_rateb-erp). Data only: no tables are created here.
-- HIS-owned tables live in admin_his and are created by rateb-erp/bin/his-migrate.php.
SET NAMES utf8mb4;

INSERT INTO rateb_permissions (name, slug, module, description) VALUES
('HIS Foundation Admin', 'his.foundation.admin', 'his_foundation', 'Manage HIS shared foundation setup'),
('HIS Audit View', 'his.audit.view', 'his_foundation', 'View sensitive and clinical audit events'),
('HIS Chart View', 'his.chart.view', 'his_foundation', 'View clinical chart - unused until Phase 6'),
('HIS Chart Sign', 'his.chart.sign', 'his_foundation', 'Sign clinical notes - unused until Phase 6'),
('HIS Patient Read', 'his.patient.read', 'his_foundation', 'Read patient identity - unused until Phase 6'),
('HIS Patient Write', 'his.patient.write', 'his_foundation', 'Write patient identity - unused until Phase 6'),
('HIS Appointment Manage', 'his.appointment.manage', 'his_foundation', 'Manage appointments - unused until Phase 6'),
('HIS Encounter Manage', 'his.encounter.manage', 'his_foundation', 'Manage encounters - unused until Phase 6'),
('HIS Order Write', 'his.order.write', 'his_foundation', 'Write clinical orders - unused until Phase 6'),
('HIS Pharmacy Dispense', 'his.pharmacy.dispense', 'his_foundation', 'Dispense medication - unused until Phase 6'),
('HIS Lab Verify', 'his.lab.verify', 'his_foundation', 'Verify laboratory results - unused until Phase 6'),
('HIS Radiology Report', 'his.radiology.report', 'his_foundation', 'Report imaging studies - unused until Phase 6'),
('HIS Billing Finalize', 'his.billing.finalize', 'his_foundation', 'Finalize HIS charges for ERP posting - unused until Phase 5'),
('HIS Consent Manage', 'his.consent.manage', 'his_foundation', 'Manage patient consent - unused until Phase 6')
ON DUPLICATE KEY UPDATE name = VALUES(name), module = VALUES(module), description = VALUES(description);
