<?php
declare(strict_types=1);

namespace Rateb\App\His;

/**
 * Approved HIS navigation map: 21 groups and their submodules.
 * Existing routes are reused. Planned items have no href.
 * Clinical chart access stays closed.
 */
final class HisNavigationCatalog
{
    public const EXISTING = 'existing';
    public const PARTIAL = 'partial';
    public const PLANNED = 'planned';

    /**
     * @return list<array{
     *   id:string,
     *   label:string,
     *   icon:string,
     *   facilities:list<string>,
     *   items:list<array<string, mixed>>
     * }>
     */
    public static function groups(): array
    {
        $all = ['*'];
        $hospital = ['platform', 'organization', 'hospital'];
        $clinicCare = ['platform', 'organization', 'hospital', 'clinic'];
        $labCare = ['platform', 'organization', 'hospital', 'clinic', 'laboratory'];
        $imaging = ['platform', 'organization', 'hospital', 'clinic'];
        $pharmacy = ['platform', 'organization', 'hospital', 'clinic', 'pharmacy'];
        $inpatient = ['platform', 'organization', 'hospital'];
        $billing = ['*'];

        return [
            self::group('overview', 'his_nav_group_overview', 'layout-dashboard', $all, [
                self::item('his-home', 'his_nav_home', 'house', self::EXISTING, 'his'),
                self::item('clinical-dashboard', 'his_nav_clinical_dashboard', 'activity', self::PLANNED),
                self::item('operations-dashboard', 'his_nav_operations_dashboard', 'gauge', self::PLANNED),
                self::item('executive-dashboard', 'his_nav_executive_dashboard', 'chart-column', self::PLANNED),
            ]),
            self::group('facilities', 'his_nav_group_facilities', 'building-2', $all, [
                self::erp('companies', 'his_nav_companies', 'building', 'companies', 'companies', 'companies.view', true),
                self::erp('branches', 'his_nav_branches', 'git-branch', 'branch-dashboard', 'branches', 'branch.dashboard.view', false, 'companies/branches'),
                self::item('facility', 'his_nav_facility', 'hospital', self::EXISTING, 'his/facility'),
                self::item('documents', 'his_nav_documents', 'folder-open', self::EXISTING, 'his/documents'),
                self::item('notifications', 'his_nav_notifications', 'bell', self::EXISTING, 'his/notifications'),
                self::item('approvals', 'his_nav_approvals', 'clipboard-check', self::EXISTING, 'his/approvals'),
                self::item('master-data', 'his_nav_master_data', 'clipboard-list', self::EXISTING, 'his/master-data'),
                self::item('foundation', 'his_nav_foundation', 'network', self::EXISTING, 'his/foundation'),
                self::item('clinics-units', 'his_nav_clinics_units', 'door-open', self::EXISTING, 'his/facility'),
                self::item('wards-rooms', 'his_nav_wards_rooms', 'bed-double', self::EXISTING, 'his/facility', $inpatient),
                self::item('service-catalog', 'his_nav_service_catalog', 'clipboard-list', self::EXISTING, 'his/service-catalog'),
            ]),
            self::group('patients', 'his_nav_group_patients', 'users', $all, [
                self::item('patients', 'his_nav_patients', 'id-card', self::EXISTING, 'his/patients'),
                self::item('patient-search', 'his_nav_patient_search', 'search', self::PLANNED),
                self::item('duplicate-detection', 'his_nav_duplicate_detection', 'copy', self::PLANNED),
                self::item('patient-merge', 'his_nav_patient_merge', 'merge', self::PLANNED),
                self::item('guardians', 'his_nav_guardians', 'contact', self::PLANNED),
                self::item('consent', 'his_nav_consent', 'file-check', self::PLANNED),
                self::item('chart-documents', 'his_nav_chart_documents', 'folder-open', self::PLANNED),
            ]),
            self::group('appointments', 'his_nav_group_appointments', 'calendar-days', $labCare, [
                self::item('appointments', 'his_nav_appointments', 'calendar-days', self::PARTIAL, 'his/appointments'),
                self::item('schedules', 'his_nav_schedules', 'calendar-clock', self::PLANNED),
                self::item('reception', 'his_nav_reception', 'user-check', self::PLANNED),
                self::item('queue', 'his_nav_queue', 'list-ordered', self::PLANNED),
                self::item('follow-up-booking', 'his_nav_follow_up_booking', 'rotate-ccw', self::PLANNED),
            ]),
            self::group('outpatient', 'his_nav_group_outpatient', 'stethoscope', $labCare, [
                self::item('encounters', 'his_nav_encounters', 'notebook-pen', self::EXISTING, 'his/encounters'),
                self::item('clinical-notes', 'his_nav_clinical_notes', 'file-text', self::PLANNED),
                self::item('diagnoses', 'his_nav_diagnoses', 'clipboard-plus', self::PLANNED),
                self::item('allergies', 'his_nav_allergies', 'shield-alert', self::PLANNED),
                self::item('treatment-plans', 'his_nav_treatment_plans', 'target', self::PLANNED),
                self::item('orders', 'his_nav_orders', 'file-plus', self::PARTIAL, 'his/orders'),
                self::item('follow-up', 'his_nav_follow_up', 'rotate-ccw', self::PLANNED),
            ]),
            self::group('emergency', 'his_nav_group_emergency', 'siren', $clinicCare, [
                self::item('ed-registration', 'his_nav_ed_registration', 'user-plus', self::PLANNED),
                self::item('triage', 'his_nav_triage', 'activity', self::PLANNED),
                self::item('ed-board', 'his_nav_ed_board', 'monitor', self::PLANNED),
                self::item('ed-disposition', 'his_nav_ed_disposition', 'log-out', self::PLANNED),
            ]),
            self::group('inpatient', 'his_nav_group_inpatient', 'bed', $inpatient, [
                self::item('inpatient', 'his_nav_inpatient', 'bed', self::PARTIAL, 'his/inpatient'),
                self::item('bed-management', 'his_nav_bed_management', 'bed-double', self::PLANNED),
                self::item('transfers', 'his_nav_transfers', 'arrow-left-right', self::PLANNED),
                self::item('discharge', 'his_nav_discharge', 'log-out', self::PLANNED),
                self::item('icu-nicu', 'his_nav_icu_nicu', 'heart-pulse', self::PLANNED),
            ]),
            self::group('surgery', 'his_nav_group_surgery', 'scissors', $inpatient, [
                self::item('theatre-schedule', 'his_nav_theatre_schedule', 'calendar-clock', self::PLANNED),
                self::item('case-booking', 'his_nav_case_booking', 'clipboard-plus', self::PLANNED),
                self::item('preop-checklist', 'his_nav_preop_checklist', 'clipboard-check', self::PLANNED),
                self::item('operative-note', 'his_nav_operative_note', 'file-pen', self::PLANNED),
                self::item('anesthesia', 'his_nav_anesthesia', 'syringe', self::PLANNED),
                self::item('surgical-safety', 'his_nav_surgical_safety', 'shield-check', self::PLANNED),
                self::item('implants', 'his_nav_implants', 'package', self::PLANNED),
            ]),
            self::group('laboratory', 'his_nav_group_laboratory', 'flask-conical', $labCare, [
                self::item('laboratory', 'his_nav_laboratory', 'flask-conical', self::PARTIAL, 'his/laboratory'),
                self::item('specimen-collection', 'his_nav_specimen_collection', 'test-tube', self::PLANNED),
                self::item('lab-results', 'his_nav_lab_results', 'clipboard-check', self::PLANNED),
                self::item('critical-results', 'his_nav_critical_results', 'bell', self::PLANNED),
                self::item('send-out', 'his_nav_send_out', 'send', self::PLANNED),
                self::item('blood-bank', 'his_nav_blood_bank', 'droplet', self::PLANNED, null, $hospital),
                self::item('analyzer-interface', 'his_nav_analyzer_interface', 'cpu', self::PLANNED),
            ]),
            self::group('radiology', 'his_nav_group_radiology', 'scan', $imaging, [
                self::item('radiology', 'his_nav_radiology', 'scan', self::PARTIAL, 'his/radiology'),
                self::item('imaging-worklist', 'his_nav_imaging_worklist', 'scan-line', self::PLANNED),
                self::item('radiology-reports', 'his_nav_radiology_reports', 'file-text', self::PLANNED),
                self::item('critical-findings', 'his_nav_critical_findings', 'bell', self::PLANNED),
                self::item('pacs', 'his_nav_pacs', 'image', self::PLANNED),
            ]),
            self::group('pharmacy', 'his_nav_group_pharmacy', 'pill', $pharmacy, [
                self::item('pharmacy', 'his_nav_pharmacy', 'pill', self::PARTIAL, 'his/pharmacy'),
                self::item('medication-orders', 'his_nav_medication_orders', 'clipboard-pen', self::PLANNED),
                self::item('pharmacist-verify', 'his_nav_pharmacist_verify', 'badge-check', self::PLANNED),
                self::item('dispensing', 'his_nav_dispensing', 'package-check', self::PLANNED),
                self::item('controlled-drugs', 'his_nav_controlled_drugs', 'lock', self::PLANNED),
                self::item('wasfaty', 'his_nav_wasfaty', 'send', self::PLANNED),
                self::erp('medicine-inventory', 'his_nav_medicine_inventory', 'warehouse', 'inventory', 'inventory'),
            ]),
            self::group('nursing', 'his_nav_group_nursing', 'heart-pulse', $clinicCare, [
                self::item('vital-signs', 'his_nav_vital_signs', 'thermometer', self::PLANNED),
                self::item('nursing-notes', 'his_nav_nursing_notes', 'notebook', self::PLANNED),
                self::item('mar', 'his_nav_mar', 'pill', self::PLANNED),
                self::item('shift-handover', 'his_nav_shift_handover', 'arrow-left-right', self::PLANNED),
                self::item('intake-output', 'his_nav_intake_output', 'activity', self::PLANNED),
            ]),
            self::group('maternal', 'his_nav_group_maternal', 'baby', $hospital, [
                self::item('antenatal', 'his_nav_antenatal', 'heart', self::PLANNED),
                self::item('labor-delivery', 'his_nav_labor_delivery', 'baby', self::PLANNED),
                self::item('postnatal', 'his_nav_postnatal', 'heart-handshake', self::PLANNED),
                self::item('newborn', 'his_nav_newborn', 'baby', self::PLANNED),
                self::item('immunization', 'his_nav_immunization', 'syringe', self::PLANNED),
                self::item('pediatrics', 'his_nav_pediatrics', 'users', self::PLANNED),
            ]),
            self::group('revenue', 'his_nav_group_revenue', 'receipt', $billing, [
                self::item('cost-center-mapping', 'his_nav_cost_center_mapping', 'network', self::EXISTING, 'his/cost-center-mapping'),
                self::item('billing', 'his_nav_billing', 'receipt', self::PARTIAL, 'his/billing'),
                self::item('price-list', 'his_nav_price_list', 'clipboard-list', self::EXISTING, 'his/price-list'),
                self::item('charge-capture', 'his_nav_charge_capture', 'file-spreadsheet', self::EXISTING, 'his/charge-capture'),
                self::erp('cash-invoices', 'his_nav_cash_invoices', 'banknote', 'accounting', 'accounting'),
                self::erp('payments', 'his_nav_payments', 'wallet', 'cash-vouchers', 'accounting'),
                self::item('patient-statements', 'his_nav_patient_statements', 'file-text', self::PLANNED),
                self::item('insurance-policies', 'his_nav_insurance_policies', 'shield', self::PLANNED),
                self::item('claims', 'his_nav_claims', 'file-warning', self::PLANNED),
                self::item('nphies-billing', 'his_nav_nphies_billing', 'plug', self::PLANNED),
            ]),
            self::group('supply', 'his_nav_group_supply', 'package', $all, [
                self::item('inventory', 'his_nav_inventory', 'boxes', self::EXISTING, 'his/inventory'),
                self::erp('erp-inventory', 'his_nav_erp_inventory', 'boxes', 'inventory', 'inventory'),
                self::erp('warehouses', 'his_nav_warehouses', 'warehouse', 'warehouses', 'inventory'),
                self::erp('batches', 'his_nav_batches', 'layers', 'inventory-batches', 'inventory'),
                self::erp('procurement', 'his_nav_procurement', 'shopping-cart', 'purchase-orders', 'procurement'),
                self::erp('suppliers', 'his_nav_suppliers', 'truck', 'suppliers', 'suppliers'),
                self::erp('assets', 'his_nav_assets', 'briefcase', 'assets', 'assets'),
                self::erp('medical-devices', 'his_nav_medical_devices', 'stethoscope', 'medical-devices', 'medical_devices'),
            ]),
            self::group('workforce', 'his_nav_group_workforce', 'user-round-cog', $all, [
                self::item('workforce', 'his_nav_workforce', 'user-round', self::EXISTING, 'his/workforce'),
                self::erp('employees', 'his_nav_employees', 'users', 'hr/employees', 'hr'),
                self::erp('users', 'his_nav_users', 'user-check', 'users', 'access_control', 'access.manage', false, 'users'),
                self::erp('hr', 'his_nav_hr', 'briefcase', 'hr', 'hr'),
                self::erp('payroll', 'his_nav_payroll', 'wallet', 'payroll', 'payroll'),
                self::item('practitioners', 'his_nav_practitioners', 'stethoscope', self::EXISTING, 'his/practitioners'),
                self::item('rosters', 'his_nav_rosters', 'calendar-range', self::PLANNED),
            ]),
            self::group('quality', 'his_nav_group_quality', 'shield-plus', $all, [
                self::erp('qms', 'his_nav_qms', 'award', 'qms', 'quality'),
                self::item('incidents', 'his_nav_incidents', 'triangle-alert', self::PLANNED),
                self::item('infection-control', 'his_nav_infection_control', 'bug', self::PLANNED),
                self::item('patient-safety', 'his_nav_patient_safety', 'heart-handshake', self::PLANNED),
                self::item('quality-measures', 'his_nav_quality_measures', 'chart-column', self::PLANNED),
            ]),
            self::group('governance', 'his_nav_group_governance', 'landmark', $all, [
                self::item('policies', 'his_nav_policies', 'scroll-text', self::PLANNED),
                self::item('privileges', 'his_nav_privileges', 'badge', self::PLANNED),
                self::item('committees', 'his_nav_committees', 'users-round', self::PLANNED),
                self::item('consent-governance', 'his_nav_consent_governance', 'file-check', self::PLANNED),
                self::item('documentation-standards', 'his_nav_documentation_standards', 'book-open', self::PLANNED),
                self::item('specialty', 'his_nav_specialty', 'heart-pulse', self::PARTIAL, 'his/specialty', $clinicCare),
            ]),
            self::group('reports', 'his_nav_group_reports', 'chart-column', $all, [
                self::erp('erp-reports', 'his_nav_erp_reports', 'chart-pie', 'reports', 'reports'),
                self::erp('bi', 'his_nav_bi', 'chart-column', 'bi', 'bi'),
                self::item('clinical-kpis', 'his_nav_clinical_kpis', 'gauge', self::PLANNED),
                self::item('occupancy-reports', 'his_nav_occupancy_reports', 'bed', self::PLANNED, null, $inpatient),
                self::item('revenue-reports', 'his_nav_revenue_reports', 'receipt', self::PLANNED),
                self::item('tat-reports', 'his_nav_tat_reports', 'activity', self::PLANNED),
            ]),
            self::group('integrations', 'his_nav_group_integrations', 'plug', $all, [
                self::item('integrations', 'his_nav_integrations', 'plug', self::PARTIAL, 'his/integrations'),
                self::item('nphies', 'his_nav_nphies', 'shield', self::PLANNED),
                self::item('wasfaty-integration', 'his_nav_wasfaty_integration', 'pill', self::PLANNED),
                self::item('hesn', 'his_nav_hesn', 'activity', self::PLANNED),
                self::item('fhir', 'his_nav_fhir', 'link', self::PLANNED),
                self::item('dicom', 'his_nav_dicom', 'image', self::PLANNED),
                self::erp('zatca', 'his_nav_zatca', 'file-badge', 'accounting/zatca-settings', 'accounting', 'accounting.view'),
            ]),
            self::group('security', 'his_nav_group_security', 'lock-keyhole', $all, [
                self::item('audit', 'his_nav_audit', 'shield-check', self::EXISTING, 'his/audit'),
                self::erp('security-users', 'his_nav_users', 'users', 'users', 'access_control', 'access.manage'),
                self::erp('roles', 'his_nav_roles', 'user-shield', 'roles', 'access_control', 'access.manage'),
                self::erp('access-control', 'his_nav_access_control', 'key-round', 'access-control', 'access_control', 'access.manage'),
                self::erp('erp-audit', 'his_nav_erp_audit', 'clipboard-list', 'audit-logs', 'access_control', 'settings.manage'),
                self::item('clinical-audit', 'his_nav_clinical_audit', 'eye', self::PLANNED),
                self::item('break-glass', 'his_nav_break_glass', 'shield-alert', self::PLANNED),
                self::erp('permissions', 'his_nav_permissions', 'lock', 'permissions', 'access_control', 'access.manage'),
            ]),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function visibleGroups(string $facilityType): array
    {
        $facilityType = FacilityWorkspaceCatalog::normalizeType($facilityType);
        if ($facilityType === FacilityWorkspaceCatalog::PLATFORM) {
            $facilityType = 'platform';
        }

        $groups = [];
        foreach (self::groups() as $group) {
            if (!self::visibleFor($group['facilities'], $facilityType)) {
                continue;
            }
            $items = [];
            foreach ($group['items'] as $item) {
                $itemFacilities = is_array($item['facilities'] ?? null) ? $item['facilities'] : ['*'];
                if (!self::visibleFor($itemFacilities, $facilityType)) {
                    continue;
                }
                $items[] = $item;
            }
            if ($items === []) {
                continue;
            }
            $group['items'] = $items;
            $groups[] = $group;
        }

        return $groups;
    }

    /** @return array{groups:int,items:int,existing:int,partial:int,planned:int} */
    public static function counts(): array
    {
        $counts = ['groups' => 0, 'items' => 0, 'existing' => 0, 'partial' => 0, 'planned' => 0];
        foreach (self::groups() as $group) {
            $counts['groups']++;
            foreach ($group['items'] as $item) {
                $counts['items']++;
                $status = (string) ($item['status'] ?? self::PLANNED);
                if (isset($counts[$status])) {
                    $counts[$status]++;
                }
            }
        }

        return $counts;
    }

    /** @return list<string> */
    public static function labelKeys(): array
    {
        $keys = [
            'his_nav_status_partial',
            'his_nav_status_planned',
            'his_nav_planned_hint',
        ];
        foreach (self::groups() as $group) {
            $keys[] = (string) $group['label'];
            foreach ($group['items'] as $item) {
                $keys[] = (string) $item['label'];
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * Facility type used by HIS navigation.
     * Company users keep their tenant facility type. A workspace preview query
     * cannot widen the sidebar for a tenant user.
     */
    public static function facilityTypeForNav(): string
    {
        $superAdmin = function_exists('rateb_is_super_admin') && rateb_is_super_admin();
        $workspace = $superAdmin
            ? FacilityWorkspaceCatalog::resolve()
            : FacilityWorkspaceCatalog::resolve(null, false, '');

        return (string) ($workspace['type'] ?? FacilityWorkspaceCatalog::ORGANIZATION);
    }

    /** @return list<string> */
    public static function linkedHrefs(bool $superAdmin = false): array
    {
        $hrefs = [];
        foreach (self::groups() as $group) {
            foreach ($group['items'] as $item) {
                $href = self::hrefFor($item, $superAdmin);
                if ($href !== null) {
                    $hrefs[] = $href;
                }
                if ($superAdmin && !empty($item['href']) && ($item['status'] ?? '') !== self::PLANNED) {
                    $hrefs[] = (string) $item['href'];
                }
            }
        }

        return array_values(array_unique($hrefs));
    }

    public static function hrefFor(array $item, bool $superAdmin): ?string
    {
        if (($item['status'] ?? '') === self::PLANNED) {
            return null;
        }
        if ($superAdmin && !empty($item['super_href'])) {
            return (string) $item['super_href'];
        }
        $href = $item['href'] ?? null;

        return is_string($href) && $href !== '' ? $href : null;
    }

    /**
     * @param list<string> $facilities
     */
    private static function visibleFor(array $facilities, string $facilityType): bool
    {
        return in_array('*', $facilities, true) || in_array($facilityType, $facilities, true);
    }

    /**
     * @param list<string> $facilities
     * @param list<array<string, mixed>> $items
     * @return array{id:string,label:string,icon:string,facilities:list<string>,items:list<array<string, mixed>>}
     */
    private static function group(string $id, string $label, string $icon, array $facilities, array $items): array
    {
        return [
            'id' => $id,
            'label' => $label,
            'icon' => $icon,
            'facilities' => $facilities,
            'items' => $items,
        ];
    }

    /**
     * @param list<string>|null $facilities
     * @return array<string, mixed>
     */
    private static function item(
        string $id,
        string $label,
        string $icon,
        string $status,
        ?string $href = null,
        ?array $facilities = null
    ): array {
        return [
            'id' => $id,
            'label' => $label,
            'icon' => $icon,
            'status' => $status,
            'href' => $href,
            'erp' => false,
            'module' => '',
            'perm' => '',
            'super_only' => false,
            'super_href' => null,
            'facilities' => $facilities ?? ['*'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function erp(
        string $id,
        string $label,
        string $icon,
        string $href,
        string $module,
        string $perm = '',
        bool $superOnly = false,
        ?string $superHref = null
    ): array {
        return [
            'id' => $id,
            'label' => $label,
            'icon' => $icon,
            'status' => self::EXISTING,
            'href' => $href,
            'erp' => true,
            'module' => $module,
            'perm' => $perm,
            'super_only' => $superOnly,
            'super_href' => $superHref,
            'facilities' => ['*'],
        ];
    }
}
