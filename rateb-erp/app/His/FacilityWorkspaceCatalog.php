<?php
declare(strict_types=1);

namespace Rateb\App\His;

use Rateb\App\Core\Database;
use Throwable;

/**
 * One-application facility workspace layouts.
 * Clinical charts stay closed. ERP company/branch master data is reused.
 */
final class FacilityWorkspaceCatalog
{
    public const PLATFORM = 'platform';
    public const ORGANIZATION = 'organization';
    public const HOSPITAL = 'hospital';
    public const CLINIC = 'clinic';
    public const LABORATORY = 'laboratory';
    public const PHARMACY = 'pharmacy';

    /** @return list<string> */
    public static function facilityTypes(): array
    {
        return [
            self::HOSPITAL,
            self::CLINIC,
            self::LABORATORY,
            self::PHARMACY,
            self::ORGANIZATION,
        ];
    }

    public static function normalizeType(string $type): string
    {
        $type = strtolower(trim($type));
        $aliases = [
            'hospital' => self::HOSPITAL,
            'مستشفى' => self::HOSPITAL,
            'clinic' => self::CLINIC,
            'عيادة' => self::CLINIC,
            'laboratory' => self::LABORATORY,
            'lab' => self::LABORATORY,
            'مختبر' => self::LABORATORY,
            'pharmacy' => self::PHARMACY,
            'صيدلية' => self::PHARMACY,
            'organization' => self::ORGANIZATION,
            'healthcare' => self::ORGANIZATION,
            'platform' => self::PLATFORM,
        ];

        return $aliases[$type] ?? self::ORGANIZATION;
    }

    /**
     * @return array{
     *   type:string,
     *   company_id:int,
     *   title_ar:string,
     *   title_en:string,
     *   intro_ar:string,
     *   intro_en:string,
     *   clinical_open:bool,
     *   cards:list<array{slug:string,icon:string,title_ar:string,title_en:string,href:string}>
     * }
     */
    public static function resolve(?int $companyId = null, ?bool $superAdmin = null, ?string $previewType = null): array
    {
        $companyId = $companyId ?? self::currentCompanyId();
        $superAdmin = $superAdmin ?? (function_exists('rateb_is_super_admin') && rateb_is_super_admin());
        $previewType = $previewType ?? self::requestedPreviewType();

        if ($previewType !== '') {
            return self::workspace($previewType, $companyId);
        }

        if ($superAdmin && $companyId < 1) {
            return self::workspace(self::PLATFORM, 0);
        }

        $type = self::ORGANIZATION;
        if ($companyId > 0) {
            $type = self::typeFromCompanySettings($companyId);
        }

        return self::workspace($type, $companyId);
    }

    /**
     * @return array{
     *   type:string,
     *   company_id:int,
     *   title_ar:string,
     *   title_en:string,
     *   intro_ar:string,
     *   intro_en:string,
     *   clinical_open:bool,
     *   cards:list<array{slug:string,icon:string,title_ar:string,title_en:string,href:string}>
     * }
     */
    public static function workspace(string $type, int $companyId = 0): array
    {
        $type = $type === self::PLATFORM ? self::PLATFORM : self::normalizeType($type);
        $meta = self::meta($type);

        return [
            'type' => $type,
            'company_id' => $companyId,
            'title_ar' => $meta['title_ar'],
            'title_en' => $meta['title_en'],
            'intro_ar' => $meta['intro_ar'],
            'intro_en' => $meta['intro_en'],
            'clinical_open' => false,
            'cards' => self::cards($type),
        ];
    }

    /** @return list<array{type:string,title_ar:string,title_en:string}> */
    public static function layoutIndex(): array
    {
        $out = [];
        foreach ([self::HOSPITAL, self::CLINIC, self::LABORATORY, self::PHARMACY] as $type) {
            $meta = self::meta($type);
            $out[] = [
                'type' => $type,
                'title_ar' => $meta['title_ar'],
                'title_en' => $meta['title_en'],
            ];
        }

        return $out;
    }

    public static function currentCompanyId(): int
    {
        if (function_exists('rateb_resolve_ops_company_id')) {
            return max(0, (int) rateb_resolve_ops_company_id());
        }

        if (function_exists('rateb_is_super_admin') && rateb_is_super_admin()) {
            return 0;
        }

        $sessionCompany = (int) ($_SESSION['rateb_company_id'] ?? 0);
        if ($sessionCompany > 0 && function_exists('rateb_adopt_ops_company_id')) {
            return max(0, (int) rateb_adopt_ops_company_id($sessionCompany));
        }

        return max(0, $sessionCompany);
    }

    /**
     * Layout preview only. Unknown values are ignored so they cannot change tenant context.
     */
    public static function requestedPreviewType(): string
    {
        $raw = strtolower(trim((string) ($_GET['workspace'] ?? '')));
        if ($raw === '') {
            return '';
        }

        $aliases = [
            'hospital' => self::HOSPITAL,
            'clinic' => self::CLINIC,
            'laboratory' => self::LABORATORY,
            'lab' => self::LABORATORY,
            'pharmacy' => self::PHARMACY,
            'organization' => self::ORGANIZATION,
        ];

        return $aliases[$raw] ?? '';
    }

    private static function typeFromCompanySettings(int $companyId): string
    {
        try {
            $pdo = Database::connection();
            $stmt = $pdo->prepare('SELECT settings FROM rateb_companies WHERE id = :id LIMIT 1');
            $stmt->execute(['id' => $companyId]);
            $raw = $stmt->fetchColumn();
            if (!is_string($raw) || trim($raw) === '') {
                return self::ORGANIZATION;
            }
            $settings = json_decode($raw, true);
            if (!is_array($settings)) {
                return self::ORGANIZATION;
            }
            $candidate = (string) ($settings['facility_type'] ?? $settings['healthcare_facility_type'] ?? '');

            return $candidate !== '' ? self::normalizeType($candidate) : self::ORGANIZATION;
        } catch (Throwable) {
            return self::ORGANIZATION;
        }
    }

    /**
     * @return array{title_ar:string,title_en:string,intro_ar:string,intro_en:string}
     */
    private static function meta(string $type): array
    {
        return match ($type) {
            self::PLATFORM => [
                'title_ar' => 'مساحة إدارة المنصة',
                'title_en' => 'Platform administration workspace',
                'intro_ar' => 'مدير المنصة يدير الشركات والمنشآت والفروع والمستخدمين والاشتراكات. السجلات السريرية تبقى مغلقة افتراضياً.',
                'intro_en' => 'The platform administrator manages companies, facilities, branches, users, and subscriptions. Clinical records stay closed by default.',
            ],
            self::HOSPITAL => [
                'title_ar' => 'مساحة المستشفى',
                'title_en' => 'Hospital workspace',
                'intro_ar' => 'تخطيط تشغيلي للمستشفى: العمليات السريرية والطوارئ والتنويم والتمريض والمختبر والأشعة. الوصول السريري غير مفعّل في هذه المرحلة.',
                'intro_en' => 'Hospital operations layout for clinical operations, emergency, admissions, nursing, laboratory, and radiology. Clinical access is not enabled in this phase.',
            ],
            self::CLINIC => [
                'title_ar' => 'مساحة العيادة',
                'title_en' => 'Clinic workspace',
                'intro_ar' => 'تخطيط العيادة: لوحة الطبيب والمواعيد والمرضى والاستشارات والوصفات. الوصول السريري غير مفعّل في هذه المرحلة.',
                'intro_en' => 'Clinic layout for the doctor dashboard, appointments, patients, consultations, and prescriptions. Clinical access is not enabled in this phase.',
            ],
            self::LABORATORY => [
                'title_ar' => 'مساحة المختبر',
                'title_en' => 'Laboratory workspace',
                'intro_ar' => 'تخطيط المختبر لاستقبال العينات وقوائم العمل والنتائج. الوصول السريري غير مفعّل في هذه المرحلة.',
                'intro_en' => 'Laboratory layout for specimen intake, worklists, and results. Clinical access is not enabled in this phase.',
            ],
            self::PHARMACY => [
                'title_ar' => 'مساحة الصيدلية',
                'title_en' => 'Pharmacy workspace',
                'intro_ar' => 'تخطيط الصيدلية للوصفات والصرف ومخزون الأدوية مع إعادة استخدام مخزون النظام. الوصول السريري غير مفعّل في هذه المرحلة.',
                'intro_en' => 'Pharmacy layout for prescriptions, dispensing, and medicine stock, reusing ERP inventory. Clinical access is not enabled in this phase.',
            ],
            default => [
                'title_ar' => 'مساحة المنشأة الصحية',
                'title_en' => 'Healthcare facility workspace',
                'intro_ar' => 'تطبيق واحد بتخطيط قابل للضبط حسب نوع المنشأة والصلاحيات. لا تُنشأ تطبيقات منفصلة لكل منشأة.',
                'intro_en' => 'One application with layouts configured by facility type and permissions. Facilities do not get duplicated applications.',
            ],
        };
    }

    /**
     * @return list<array{slug:string,icon:string,title_ar:string,title_en:string,href:string}>
     */
    private static function cards(string $type): array
    {
        $map = [
            self::PLATFORM => [
                ['companies', 'fa-building', 'الشركات والمنشآت', 'Companies and facilities', 'admin/companies'],
                ['branches', 'fa-code-branch', 'الفروع', 'Branches', 'admin/companies/branches'],
                ['users', 'fa-users', 'المستخدمون والصلاحيات', 'Users and permissions', 'admin/users'],
                ['plans', 'fa-id-card', 'الاشتراكات والوحدات', 'Subscriptions and modules', 'admin/plans'],
            ],
            self::HOSPITAL => [
                ['encounters', 'fa-stethoscope', 'العمليات السريرية', 'Clinical operations', 'his/encounters'],
                ['specialty', 'fa-truck-medical', 'الطوارئ', 'Emergency', 'his/specialty'],
                ['inpatient', 'fa-bed', 'التنويم والأسرة', 'Admissions and beds', 'his/inpatient'],
                ['workforce', 'fa-user-nurse', 'التمريض والكادر', 'Nursing and workforce', 'his/workforce'],
                ['laboratory', 'fa-flask', 'المختبر', 'Laboratory', 'his/laboratory'],
                ['radiology', 'fa-x-ray', 'الأشعة', 'Radiology', 'his/radiology'],
            ],
            self::CLINIC => [
                ['workforce', 'fa-user-doctor', 'لوحة الطبيب', 'Doctor dashboard', 'his/workforce'],
                ['appointments', 'fa-calendar-check', 'المواعيد', 'Appointments', 'his/appointments'],
                ['patients', 'fa-id-card', 'إدارة المرضى', 'Patient management', 'his/patients'],
                ['encounters', 'fa-notes-medical', 'الاستشارات', 'Consultations', 'his/encounters'],
                ['orders', 'fa-prescription', 'الوصفات', 'Prescriptions', 'his/orders'],
            ],
            self::LABORATORY => [
                ['laboratory', 'fa-flask', 'قوائم عمل المختبر', 'Laboratory worklists', 'his/laboratory'],
                ['orders', 'fa-vial', 'طلبات الفحص', 'Test orders', 'his/orders'],
                ['inventory', 'fa-boxes-stacked', 'مستلزمات المختبر', 'Laboratory supplies', 'his/inventory'],
                ['audit', 'fa-shield-halved', 'التدقيق والصلاحيات', 'Audit and permissions', 'his/audit'],
            ],
            self::PHARMACY => [
                ['pharmacy', 'fa-pills', 'الصرف الدوائي', 'Dispensing', 'his/pharmacy'],
                ['orders', 'fa-prescription', 'الوصفات', 'Prescriptions', 'his/orders'],
                ['inventory', 'fa-warehouse', 'مخزون الأدوية', 'Medicine inventory', 'his/inventory'],
                ['billing', 'fa-file-invoice-dollar', 'الفوترة', 'Billing', 'his/billing'],
            ],
            self::ORGANIZATION => [
                ['foundation', 'fa-sitemap', 'الأساس المشترك', 'Shared foundation', 'his/foundation'],
                ['facility', 'fa-hospital', 'المنشآت والأقسام', 'Facilities and departments', 'his/facility'],
                ['workforce', 'fa-user-doctor', 'الكادر', 'Workforce', 'his/workforce'],
                ['audit', 'fa-shield-halved', 'التدقيق والصلاحيات', 'Audit and permissions', 'his/audit'],
            ],
        ];

        $rows = $map[$type] ?? $map[self::ORGANIZATION];
        $cards = [];
        foreach ($rows as $row) {
            $cards[] = [
                'slug' => $row[0],
                'icon' => $row[1],
                'title_ar' => $row[2],
                'title_en' => $row[3],
                'href' => $row[4],
            ];
        }

        return $cards;
    }
}
