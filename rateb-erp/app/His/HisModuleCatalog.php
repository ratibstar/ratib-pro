<?php
declare(strict_types=1);

namespace Rateb\App\His;

/**
 * HIS module map for the approved 13-phase plan.
 * Clinical writes stay closed until later phases. ERP master data is reused.
 */
final class HisModuleCatalog
{
    /** @return list<array{id:int,code:string,title_ar:string,title_en:string,status:string}> */
    public static function phases(): array
    {
        return [
            ['id' => 1, 'code' => 'erp-audit', 'title_ar' => 'تدقيق نظام رتب ERP الحالي', 'title_en' => 'Existing RATEB ERP Audit', 'status' => 'complete'],
            ['id' => 2, 'code' => 'requirements', 'title_ar' => 'تحليل متطلبات الرعاية الصحية', 'title_en' => 'Healthcare Requirements Analysis', 'status' => 'complete'],
            ['id' => 3, 'code' => 'architecture', 'title_ar' => 'تصميم المعمارية الموحدة', 'title_en' => 'Unified Architecture Design', 'status' => 'complete'],
            ['id' => 4, 'code' => 'foundation', 'title_ar' => 'تطوير الأساس المشترك', 'title_en' => 'Shared Foundation Development', 'status' => 'in_progress'],
            ['id' => 5, 'code' => 'healthcare-erp', 'title_ar' => 'تطوير ERP الصحي', 'title_en' => 'Healthcare ERP Development', 'status' => 'planned'],
            ['id' => 6, 'code' => 'core-his', 'title_ar' => 'تطوير نظام المعلومات الصحية الأساسي', 'title_en' => 'Core HIS Development', 'status' => 'planned'],
            ['id' => 7, 'code' => 'specialty', 'title_ar' => 'الوحدات الطبية المتقدمة والتخصصية', 'title_en' => 'Advanced and Specialized Medical Modules', 'status' => 'planned'],
            ['id' => 8, 'code' => 'integrations', 'title_ar' => 'التكاملات الوطنية والصحية', 'title_en' => 'National and Healthcare Integrations', 'status' => 'planned'],
            ['id' => 9, 'code' => 'security', 'title_ar' => 'الأمن والبنية التحتية والامتثال', 'title_en' => 'Security, Infrastructure, and Compliance', 'status' => 'planned'],
            ['id' => 10, 'code' => 'ui', 'title_ar' => 'التطبيقات وواجهات المستخدم', 'title_en' => 'Applications and User Interfaces', 'status' => 'planned'],
            ['id' => 11, 'code' => 'analytics', 'title_ar' => 'التحليلات والذكاء الاصطناعي', 'title_en' => 'Analytics and Artificial Intelligence', 'status' => 'planned'],
            ['id' => 12, 'code' => 'testing', 'title_ar' => 'الاختبار والقبول', 'title_en' => 'Testing and Acceptance', 'status' => 'planned'],
            ['id' => 13, 'code' => 'go-live', 'title_ar' => 'ترحيل البيانات والإطلاق', 'title_en' => 'Data Migration and Go-Live', 'status' => 'planned'],
        ];
    }

    /**
     * @return list<array{
     *   slug:string,
     *   phase:int,
     *   icon:string,
     *   title_ar:string,
     *   title_en:string,
     *   reuses:string,
     *   clinical:bool
     * }>
     */
    public static function modules(): array
    {
        return [
            ['slug' => 'foundation', 'phase' => 4, 'icon' => 'fa-sitemap', 'title_ar' => 'الأساس المشترك', 'title_en' => 'Shared foundation', 'reuses' => 'companies, branches, users, roles', 'clinical' => false],
            ['slug' => 'facility', 'phase' => 4, 'icon' => 'fa-hospital', 'title_ar' => 'المنشآت والأقسام', 'title_en' => 'Facilities and departments', 'reuses' => 'companies, branches', 'clinical' => false],
            ['slug' => 'patients', 'phase' => 6, 'icon' => 'fa-id-card', 'title_ar' => 'سجل المرضى', 'title_en' => 'Patient registry', 'reuses' => 'companies', 'clinical' => true],
            ['slug' => 'appointments', 'phase' => 6, 'icon' => 'fa-calendar-check', 'title_ar' => 'المواعيد', 'title_en' => 'Appointments', 'reuses' => 'branches, users', 'clinical' => true],
            ['slug' => 'encounters', 'phase' => 6, 'icon' => 'fa-notes-medical', 'title_ar' => 'الزيارات والملف الطبي', 'title_en' => 'Encounters and EMR', 'reuses' => 'users, branches', 'clinical' => true],
            ['slug' => 'orders', 'phase' => 6, 'icon' => 'fa-file-medical', 'title_ar' => 'الأوامر الطبية', 'title_en' => 'Clinical orders', 'reuses' => 'users', 'clinical' => true],
            ['slug' => 'pharmacy', 'phase' => 6, 'icon' => 'fa-pills', 'title_ar' => 'الصيدلية', 'title_en' => 'Pharmacy', 'reuses' => 'inventory, warehouses', 'clinical' => true],
            ['slug' => 'laboratory', 'phase' => 6, 'icon' => 'fa-flask', 'title_ar' => 'المختبر', 'title_en' => 'Laboratory', 'reuses' => 'users', 'clinical' => true],
            ['slug' => 'radiology', 'phase' => 6, 'icon' => 'fa-x-ray', 'title_ar' => 'الأشعة', 'title_en' => 'Radiology', 'reuses' => 'users', 'clinical' => true],
            ['slug' => 'billing', 'phase' => 5, 'icon' => 'fa-file-invoice-dollar', 'title_ar' => 'الفوترة الطبية', 'title_en' => 'Medical billing', 'reuses' => 'accounting, invoices', 'clinical' => false],
            ['slug' => 'inventory', 'phase' => 5, 'icon' => 'fa-boxes-stacked', 'title_ar' => 'مخزون المستلزمات', 'title_en' => 'Clinical inventory', 'reuses' => 'inventory, batches', 'clinical' => false],
            ['slug' => 'workforce', 'phase' => 5, 'icon' => 'fa-user-doctor', 'title_ar' => 'الكادر الطبي', 'title_en' => 'Clinical workforce', 'reuses' => 'employees, users, roles', 'clinical' => false],
            ['slug' => 'inpatient', 'phase' => 6, 'icon' => 'fa-bed', 'title_ar' => 'التنويم والأسرة', 'title_en' => 'Inpatient and beds', 'reuses' => 'branches', 'clinical' => true],
            ['slug' => 'specialty', 'phase' => 7, 'icon' => 'fa-heart-pulse', 'title_ar' => 'التخصصات', 'title_en' => 'Specialty modules', 'reuses' => 'branches, users', 'clinical' => true],
            ['slug' => 'integrations', 'phase' => 8, 'icon' => 'fa-plug', 'title_ar' => 'التكاملات', 'title_en' => 'Integrations', 'reuses' => 'accounting', 'clinical' => false],
            ['slug' => 'audit', 'phase' => 4, 'icon' => 'fa-shield-halved', 'title_ar' => 'التدقيق والصلاحيات', 'title_en' => 'Audit and permissions', 'reuses' => 'users, roles', 'clinical' => false],
        ];
    }

    /** @return array<string, mixed>|null */
    public static function module(string $slug): ?array
    {
        foreach (self::modules() as $module) {
            if ($module['slug'] === $slug) {
                return $module;
            }
        }

        return null;
    }

    /** @return list<array{erp:string,his_use:string}> */
    public static function erpReuse(): array
    {
        return [
            ['erp' => 'rateb_companies', 'his_use' => 'tenant / organization'],
            ['erp' => 'rateb_branches', 'his_use' => 'facility'],
            ['erp' => 'rateb_users', 'his_use' => 'login identity'],
            ['erp' => 'rateb_roles / permissions', 'his_use' => 'authorization'],
            ['erp' => 'inventory / warehouses / batches', 'his_use' => 'pharmacy and supplies'],
            ['erp' => 'accounting / invoices', 'his_use' => 'medical billing postings'],
            ['erp' => 'HR employees', 'his_use' => 'practitioners linked to users'],
        ];
    }
}
