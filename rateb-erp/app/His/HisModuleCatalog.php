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
            ['id' => 5, 'code' => 'healthcare-erp', 'title_ar' => 'تطوير ERP الصحي', 'title_en' => 'Healthcare ERP Development', 'status' => 'in_progress'],
            ['id' => 6, 'code' => 'core-his', 'title_ar' => 'تطوير نظام المعلومات الصحية الأساسي', 'title_en' => 'Core HIS Development', 'status' => 'in_progress'],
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
            ['slug' => 'foundation', 'phase' => 4, 'icon' => 'fa-sitemap', 'title_ar' => 'الأساس المشترك', 'title_en' => 'Shared foundation', 'reuses' => 'companies, branches, users, roles', 'reuses_ar' => 'الشركات، الفروع، المستخدمون، الأدوار', 'clinical' => false],
            ['slug' => 'facility', 'phase' => 4, 'icon' => 'fa-hospital', 'title_ar' => 'المنشآت والأقسام', 'title_en' => 'Facilities and departments', 'reuses' => 'companies, branches', 'reuses_ar' => 'الشركات، الفروع', 'clinical' => false],
            ['slug' => 'documents', 'phase' => 4, 'icon' => 'fa-folder-open', 'title_ar' => 'الملفات والمستندات', 'title_en' => 'Files and documents', 'reuses' => 'documents, storage', 'reuses_ar' => 'المستندات والتخزين', 'clinical' => false],
            ['slug' => 'notifications', 'phase' => 4, 'icon' => 'fa-bell', 'title_ar' => 'الإشعارات والتنبيهات', 'title_en' => 'Notifications and alerts', 'reuses' => 'notifications', 'reuses_ar' => 'الإشعارات', 'clinical' => false],
            ['slug' => 'approvals', 'phase' => 4, 'icon' => 'fa-check-double', 'title_ar' => 'الموافقات وسير العمل', 'title_en' => 'Approvals and workflow', 'reuses' => 'approvals', 'reuses_ar' => 'الموافقات', 'clinical' => false],
            ['slug' => 'master-data', 'phase' => 4, 'icon' => 'fa-list', 'title_ar' => 'البيانات الرئيسية', 'title_en' => 'Master data', 'reuses' => 'companies, branches', 'reuses_ar' => 'الشركات، الفروع', 'clinical' => false],
            ['slug' => 'cost-center-mapping', 'phase' => 5, 'icon' => 'fa-diagram-project', 'title_ar' => 'ربط مراكز التكلفة', 'title_en' => 'Cost center mapping', 'reuses' => 'cost centers, branches', 'reuses_ar' => 'مراكز التكلفة، الفروع', 'clinical' => false],
            ['slug' => 'service-catalog', 'phase' => 5, 'icon' => 'fa-list', 'title_ar' => 'دليل الخدمات', 'title_en' => 'Service catalog', 'reuses' => 'companies', 'reuses_ar' => 'الشركات', 'clinical' => false],
            ['slug' => 'price-list', 'phase' => 5, 'icon' => 'fa-tags', 'title_ar' => 'قائمة الأسعار', 'title_en' => 'Price list', 'reuses' => 'branches', 'reuses_ar' => 'الفروع', 'clinical' => false],
            ['slug' => 'charge-capture', 'phase' => 5, 'icon' => 'fa-file-invoice', 'title_ar' => 'تسجيل الرسوم', 'title_en' => 'Charge capture', 'reuses' => 'branches', 'reuses_ar' => 'الفروع', 'clinical' => false],
            ['slug' => 'patients', 'phase' => 6, 'icon' => 'fa-id-card', 'title_ar' => 'سجل المرضى', 'title_en' => 'Patient registry', 'reuses' => 'companies', 'reuses_ar' => 'الشركات', 'clinical' => true],
            ['slug' => 'appointments', 'phase' => 6, 'icon' => 'fa-calendar-check', 'title_ar' => 'المواعيد', 'title_en' => 'Appointments', 'reuses' => 'branches, users', 'reuses_ar' => 'الفروع، المستخدمون', 'clinical' => true],
            ['slug' => 'encounters', 'phase' => 6, 'icon' => 'fa-notes-medical', 'title_ar' => 'الزيارات', 'title_en' => 'Encounters', 'reuses' => 'users, branches', 'reuses_ar' => 'المستخدمون، الفروع', 'clinical' => true],
            ['slug' => 'orders', 'phase' => 6, 'icon' => 'fa-file-medical', 'title_ar' => 'الأوامر الطبية', 'title_en' => 'Clinical orders', 'reuses' => 'users', 'reuses_ar' => 'المستخدمون', 'clinical' => true],
            ['slug' => 'pharmacy', 'phase' => 6, 'icon' => 'fa-pills', 'title_ar' => 'الصيدلية', 'title_en' => 'Pharmacy', 'reuses' => 'inventory, warehouses', 'reuses_ar' => 'المخزون، المستودعات', 'clinical' => true],
            ['slug' => 'laboratory', 'phase' => 6, 'icon' => 'fa-flask', 'title_ar' => 'المختبر', 'title_en' => 'Laboratory', 'reuses' => 'users', 'reuses_ar' => 'المستخدمون', 'clinical' => true],
            ['slug' => 'radiology', 'phase' => 6, 'icon' => 'fa-x-ray', 'title_ar' => 'الأشعة', 'title_en' => 'Radiology', 'reuses' => 'users', 'reuses_ar' => 'المستخدمون', 'clinical' => true],
            ['slug' => 'billing', 'phase' => 5, 'icon' => 'fa-file-invoice-dollar', 'title_ar' => 'الفوترة الطبية', 'title_en' => 'Medical billing', 'reuses' => 'accounting, invoices', 'reuses_ar' => 'المحاسبة، الفواتير', 'clinical' => false],
            ['slug' => 'inventory', 'phase' => 5, 'icon' => 'fa-boxes-stacked', 'title_ar' => 'مخزون المستلزمات', 'title_en' => 'Clinical inventory', 'reuses' => 'inventory, batches', 'reuses_ar' => 'المخزون، الدفعات', 'clinical' => false],
            ['slug' => 'workforce', 'phase' => 5, 'icon' => 'fa-user-doctor', 'title_ar' => 'الكادر الطبي', 'title_en' => 'Clinical workforce', 'reuses' => 'employees, users, roles', 'reuses_ar' => 'الموظفون، المستخدمون، الأدوار', 'clinical' => false],
            ['slug' => 'practitioners', 'phase' => 5, 'icon' => 'fa-user-doctor', 'title_ar' => 'الممارسون', 'title_en' => 'Practitioners', 'reuses' => 'employees, users', 'reuses_ar' => 'الموظفون، المستخدمون', 'clinical' => false],
            ['slug' => 'inpatient', 'phase' => 6, 'icon' => 'fa-bed', 'title_ar' => 'التنويم والأسرة', 'title_en' => 'Inpatient and beds', 'reuses' => 'branches', 'reuses_ar' => 'الفروع', 'clinical' => true],
            ['slug' => 'specialty', 'phase' => 7, 'icon' => 'fa-heart-pulse', 'title_ar' => 'التخصصات', 'title_en' => 'Specialty modules', 'reuses' => 'branches, users', 'reuses_ar' => 'الفروع، المستخدمون', 'clinical' => true],
            ['slug' => 'integrations', 'phase' => 8, 'icon' => 'fa-plug', 'title_ar' => 'التكاملات', 'title_en' => 'Integrations', 'reuses' => 'accounting', 'reuses_ar' => 'المحاسبة', 'clinical' => false],
            ['slug' => 'audit', 'phase' => 4, 'icon' => 'fa-shield-halved', 'title_ar' => 'التدقيق والصلاحيات', 'title_en' => 'Audit and permissions', 'reuses' => 'users, roles', 'reuses_ar' => 'المستخدمون، الأدوار', 'clinical' => false],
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

    /** HIS permission required to open each module page. Unknown modules have none and are denied. */
    public static function permissionFor(string $slug): ?string
    {
        $map = [
            'foundation' => 'his.foundation.admin',
            'facility' => 'his.foundation.admin',
            'documents' => 'his.foundation.admin',
            'approvals' => 'his.foundation.admin',
            'master-data' => 'his.foundation.admin',
            'integrations' => 'his.foundation.admin',
            'inventory' => 'his.foundation.admin',
            'workforce' => 'his.foundation.admin',
            'practitioners' => 'his.foundation.admin',
            'audit' => 'his.audit.view',
            'patients' => 'his.patient.read',
            'appointments' => 'his.appointment.manage',
            'encounters' => 'his.encounter.manage',
            'inpatient' => 'his.encounter.manage',
            'specialty' => 'his.encounter.manage',
            'orders' => 'his.order.write',
            'pharmacy' => 'his.pharmacy.dispense',
            'laboratory' => 'his.lab.verify',
            'radiology' => 'his.radiology.report',
            'billing' => 'his.billing.finalize',
            'cost-center-mapping' => 'his.billing.finalize',
            'service-catalog' => 'his.foundation.admin',
            'price-list' => 'his.foundation.admin',
            'charge-capture' => 'his.billing.finalize',
        ];

        return self::module($slug) !== null ? ($map[$slug] ?? null) : null;
    }

    /** @return list<array{erp:string,his_use:string}> */
    public static function erpReuse(): array
    {
        return [
            ['erp' => 'rateb_companies', 'his_use' => 'tenant / organization', 'erp_ar' => 'الشركات', 'erp_en' => 'Companies', 'use_ar' => 'المستأجر والمنشأة', 'use_en' => 'Tenant and organization'],
            ['erp' => 'rateb_branches', 'his_use' => 'facility', 'erp_ar' => 'الفروع', 'erp_en' => 'Branches', 'use_ar' => 'المنشأة الطبية', 'use_en' => 'Medical facility'],
            ['erp' => 'rateb_users', 'his_use' => 'login identity', 'erp_ar' => 'المستخدمون', 'erp_en' => 'Users', 'use_ar' => 'هوية الدخول', 'use_en' => 'Login identity'],
            ['erp' => 'rateb_roles / permissions', 'his_use' => 'authorization', 'erp_ar' => 'الأدوار والصلاحيات', 'erp_en' => 'Roles and permissions', 'use_ar' => 'التفويض', 'use_en' => 'Authorization'],
            ['erp' => 'inventory / warehouses / batches', 'his_use' => 'pharmacy and supplies', 'erp_ar' => 'المخزون والمستودعات والدفعات', 'erp_en' => 'Inventory, warehouses, and batches', 'use_ar' => 'الصيدلية والمستلزمات', 'use_en' => 'Pharmacy and supplies'],
            ['erp' => 'accounting / invoices', 'his_use' => 'medical billing postings', 'erp_ar' => 'المحاسبة والفواتير', 'erp_en' => 'Accounting and invoices', 'use_ar' => 'ترحيل الفوترة الطبية', 'use_en' => 'Medical billing postings'],
            ['erp' => 'HR employees', 'his_use' => 'practitioners linked to users', 'erp_ar' => 'موظفو الموارد البشرية', 'erp_en' => 'HR employees', 'use_ar' => 'الممارسون المرتبطون بالمستخدمين', 'use_en' => 'Practitioners linked to users'],
        ];
    }
}
