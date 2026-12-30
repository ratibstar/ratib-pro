<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

/**
 * Clinical permission catalog and approved least-privilege role templates.
 * Permission rows live in the ERP RBAC tables (shared IAM). Chart permissions are
 * registered now and must not open clinical routes in Phase 4.
 */
final class HisPermissionCatalog
{
    public const MODULE = 'his_foundation';

    /** @return array<string, array{name:string, description:string}> */
    public static function definitions(): array
    {
        return [
            'his.foundation.admin' => ['name' => 'HIS Foundation Admin', 'description' => 'Manage HIS shared foundation setup'],
            'his.audit.view' => ['name' => 'HIS Audit View', 'description' => 'View sensitive and clinical audit events'],
            'his.chart.view' => ['name' => 'HIS Chart View', 'description' => 'View clinical chart - unused until Phase 6'],
            'his.chart.sign' => ['name' => 'HIS Chart Sign', 'description' => 'Sign clinical notes - unused until Phase 6'],
            'his.patient.read' => ['name' => 'HIS Patient Read', 'description' => 'Read patient identity in the master patient index'],
            'his.patient.write' => ['name' => 'HIS Patient Write', 'description' => 'Create and update patient identity in the master patient index'],
            'his.appointment.manage' => ['name' => 'HIS Appointment Manage', 'description' => 'Manage appointments - unused until Phase 6'],
            'his.encounter.manage' => ['name' => 'HIS Encounter Manage', 'description' => 'Create encounters and change encounter status'],
            'his.order.write' => ['name' => 'HIS Order Write', 'description' => 'Write clinical orders - unused until Phase 6'],
            'his.pharmacy.dispense' => ['name' => 'HIS Pharmacy Dispense', 'description' => 'Dispense medication - unused until Phase 6'],
            'his.lab.verify' => ['name' => 'HIS Lab Verify', 'description' => 'Verify laboratory results - unused until Phase 6'],
            'his.radiology.report' => ['name' => 'HIS Radiology Report', 'description' => 'Report imaging studies - unused until Phase 6'],
            'his.billing.finalize' => ['name' => 'HIS Billing Finalize', 'description' => 'Capture cash charges for an encounter. ERP invoice posting stays closed'],
            'his.consent.manage' => ['name' => 'HIS Consent Manage', 'description' => 'Manage patient consent - unused until Phase 6'],
        ];
    }

    /** @return list<string> */
    public static function slugs(): array
    {
        return array_keys(self::definitions());
    }

    /** @return array<string, list<string>> */
    public static function roleHooks(): array
    {
        return [
            'physician' => ['his.chart.view', 'his.chart.sign', 'his.patient.read', 'his.encounter.manage', 'his.order.write'],
            'nurse' => ['his.chart.view', 'his.patient.read', 'his.encounter.manage'],
            'pharmacist' => ['his.patient.read', 'his.pharmacy.dispense'],
            'laboratory' => ['his.patient.read', 'his.lab.verify'],
            'radiologist' => ['his.patient.read', 'his.radiology.report'],
            'receptionist' => ['his.patient.read', 'his.patient.write', 'his.appointment.manage', 'his.consent.manage'],
            'insurance' => ['his.patient.read', 'his.billing.finalize'],
            'accountant' => ['his.billing.finalize'],
            'department_manager' => ['his.audit.view', 'his.patient.read'],
            'system_administrator' => ['his.foundation.admin', 'his.audit.view'],
        ];
    }

    public static function roleSlug(string $templateKey): string
    {
        return 'his-' . str_replace('_', '-', $templateKey);
    }

    public static function roleName(string $templateKey): string
    {
        return 'HIS ' . ucwords(str_replace('_', ' ', $templateKey));
    }

    /** Only slugs registered in this catalog are HIS permissions. */
    public static function isHisPermission(string $slug): bool
    {
        return $slug !== '' && array_key_exists($slug, self::definitions());
    }

    public static function isClinicalChartPermission(string $slug): bool
    {
        return in_array($slug, ['his.chart.view', 'his.chart.sign', 'his.patient.read', 'his.patient.write'], true);
    }
}
