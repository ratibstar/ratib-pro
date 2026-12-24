<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

/**
 * Clinical permission catalog and least-privilege role hooks.
 * Chart permissions are registered now and must not open clinical routes in Phase 4.
 */
final class HisPermissionCatalog
{
    /** @return list<string> */
    public static function slugs(): array
    {
        return [
            'his.foundation.admin',
            'his.audit.view',
            'his.chart.view',
            'his.chart.sign',
            'his.patient.read',
            'his.patient.write',
            'his.appointment.manage',
            'his.encounter.manage',
            'his.order.write',
            'his.pharmacy.dispense',
            'his.lab.verify',
            'his.radiology.report',
            'his.billing.finalize',
            'his.consent.manage',
        ];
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

    public static function isHisPermission(string $slug): bool
    {
        return str_starts_with($slug, 'his.');
    }

    public static function isClinicalChartPermission(string $slug): bool
    {
        return in_array($slug, ['his.chart.view', 'his.chart.sign', 'his.patient.read', 'his.patient.write'], true);
    }
}
