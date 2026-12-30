<?php
declare(strict_types=1);

namespace Rateb\App\Controllers\Company;

use Rateb\App\Core\Controller;
use Rateb\App\Core\Csrf;
use Rateb\App\Foundation\HisAuditFailure;
use Rateb\App\Foundation\HisAuditedMutation;
use Rateb\App\Foundation\HisAuthorizationService;
use Rateb\App\Foundation\HisFoundationHttpTestSeam;
use Rateb\App\Foundation\HisPatientService;
use Rateb\App\Foundation\HisPlatformCompanyScope;
use Rateb\App\Foundation\SensitiveAuditService;
use Throwable;

/**
 * Master patient index. Platform Super Admin selects one company.
 * This screen stores identity only. It does not open a clinical chart or capture charges.
 */
final class HisPatientController extends Controller
{
    use HisFoundationHttpTestSeam;

    private ?HisPlatformCompanyScope $scope = null;

    public function show(): void
    {
        $gate = $this->scope()->gate(false);
        if ($gate === null) {
            $this->notFound();
            return;
        }
        $this->scope()->remember($gate);
        if (!empty($gate['needs_company'])) {
            $this->view('his/patients', [
                'title' => __('his_nav_patients'),
                'platform' => true,
                'needsCompany' => true,
                'companies' => $this->scope()->companies(),
                'selectedCompanyId' => 0,
                'canManage' => false,
                'csrf' => Csrf::token(),
            ], $this->pageLayout());
            return;
        }

        $ctx = $this->contextFromGate($gate);
        if (empty($gate['platform']) && !$this->canRead($ctx)) {
            $this->notFound();
            return;
        }
        if (!$this->audit($ctx, 'his_patient_listed', 'list', $ctx['branch_id'])) {
            $this->unavailable();
            return;
        }

        $filters = [
            'q' => trim((string) ($_GET['q'] ?? '')),
            'status' => trim((string) ($_GET['status'] ?? '')),
        ];
        $rows = [];
        $detail = null;
        $duplicates = [];
        $blocked = null;
        try {
            $service = $this->service();
            $rows = $service->search($ctx['company_id'], $filters);
            $detailId = (int) ($_GET['id'] ?? 0);
            if ($detailId > 0) {
                $detail = $service->find($ctx['company_id'], $detailId);
                if ($detail === null) {
                    $this->notFound();
                    return;
                }
                if (!$this->audit($ctx, 'his_patient_viewed', (string) $detailId, $ctx['branch_id'])) {
                    $this->unavailable();
                    return;
                }
            }
            if (isset($_GET['dup']) && (string) $_GET['dup'] === '1') {
                $duplicates = $service->duplicates($ctx['company_id'], [
                    'name_en' => (string) ($_GET['name_en'] ?? ''),
                    'date_of_birth' => (string) ($_GET['date_of_birth'] ?? ''),
                    'mobile' => (string) ($_GET['mobile'] ?? ''),
                    'national_id' => (string) ($_GET['national_id'] ?? ''),
                    'iqama' => (string) ($_GET['iqama'] ?? ''),
                    'passport' => (string) ($_GET['passport'] ?? ''),
                ]);
            }
        } catch (Throwable) {
            $blocked = 'unavailable';
        }

        $this->view('his/patients', [
            'title' => __('his_nav_patients'),
            'platform' => !empty($gate['platform']),
            'needsCompany' => false,
            'companies' => !empty($gate['platform']) ? $this->scope()->companies() : [],
            'selectedCompanyId' => $ctx['company_id'],
            'filters' => $filters,
            'rows' => $rows,
            'detail' => $detail,
            'duplicates' => $duplicates,
            'canManage' => !empty($gate['platform']) || $this->canWrite($ctx),
            'blocked' => $blocked,
            'saved' => isset($_GET['saved']) && (string) $_GET['saved'] === '1',
            'error' => self::noticeCode($_GET['error'] ?? null),
            'csrf' => Csrf::token(),
        ], $this->pageLayout());
    }

    public function save(): void
    {
        $this->write(function (array $ctx, HisPatientService $service): array {
            $id = (int) $this->input('id', 0);
            $input = $this->identityInput();
            if ($id > 0) {
                return ['his_patient_updated', $service->update($ctx['company_id'], $ctx['user_id'], $id, $input)];
            }

            return ['his_patient_created', $service->create($ctx['company_id'], $ctx['user_id'], $input)];
        });
    }

    public function status(): void
    {
        $this->write(function (array $ctx, HisPatientService $service): array {
            $status = trim((string) $this->input('status', ''));
            $row = $service->setStatus($ctx['company_id'], $ctx['user_id'], (int) $this->input('id', 0), $status);
            $action = $status === 'inactive' ? 'his_patient_deactivated' : 'his_patient_activated';

            return [$action, $row];
        });
    }

    /** @param callable(array{user_id:int, company_id:int, branch_id:?int, platform?:bool}, HisPatientService): array{0:string,1:array<string,mixed>} $work */
    private function write(callable $work): void
    {
        $gate = $this->scope()->gate(true);
        if ($gate === null || !empty($gate['needs_company'])) {
            $this->notFound();
            return;
        }
        $this->scope()->remember($gate);
        if (!$this->validateCsrf()) {
            $this->back('csrf_invalid');
            return;
        }
        $ctx = $this->contextFromGate($gate);
        if (empty($gate['platform']) && !$this->canWrite($ctx)) {
            $this->notFound();
            return;
        }
        try {
            HisAuditedMutation::run(
                $this->his(),
                function () use ($work, $ctx): array {
                    return $work($ctx, $this->service());
                },
                function (array $result) use ($ctx): void {
                    [$action, $row] = $result;
                    $this->appendAudit($ctx, $action, (string) $row['id'], $ctx['branch_id'], [
                        'mrn' => $row['mrn'],
                        'status' => $row['status'],
                    ]);
                }
            );
        } catch (HisAuditFailure) {
            $this->unavailable();
            return;
        } catch (Throwable $e) {
            $code = $e->getMessage();
            $allowed = [
                'invalid_name', 'invalid_sex', 'invalid_dob', 'invalid_mobile', 'invalid_language',
                'invalid_identifier', 'invalid_text', 'invalid_status', 'duplicate_patient',
                'patient_denied', 'company_denied',
            ];
            $this->back(in_array($code, $allowed, true) ? $code : 'unavailable');
            return;
        }
        $this->back(null, true);
    }

    /** @return array<string, string> */
    private function identityInput(): array
    {
        return [
            'name_en' => (string) $this->input('name_en', ''),
            'name_ar' => (string) $this->input('name_ar', ''),
            'sex' => (string) $this->input('sex', ''),
            'date_of_birth' => (string) $this->input('date_of_birth', ''),
            'nationality' => (string) $this->input('nationality', ''),
            'national_id' => (string) $this->input('national_id', ''),
            'iqama' => (string) $this->input('iqama', ''),
            'passport' => (string) $this->input('passport', ''),
            'mobile' => (string) $this->input('mobile', ''),
            'address' => (string) $this->input('address', ''),
            'preferred_language' => (string) $this->input('preferred_language', 'ar'),
        ];
    }

    private function service(): HisPatientService
    {
        return new HisPatientService($this->erp(), $this->his());
    }

    private function scope(): HisPlatformCompanyScope
    {
        return $this->scope ??= new HisPlatformCompanyScope($this->erp(), 'patients');
    }

    /**
     * @param array{user_id:int, company_id:int, branch_id:?int, platform:bool} $gate
     * @return array{user_id:int, company_id:int, branch_id:?int, platform:bool}
     */
    private function contextFromGate(array $gate): array
    {
        return [
            'user_id' => (int) $gate['user_id'],
            'company_id' => (int) $gate['company_id'],
            'branch_id' => $gate['branch_id'],
            'platform' => !empty($gate['platform']),
        ];
    }

    /** @param array{user_id:int, company_id:int, branch_id:?int} $ctx */
    private function canRead(array $ctx): bool
    {
        return $this->can($ctx, 'his.patient.read');
    }

    /** @param array{user_id:int, company_id:int, branch_id:?int} $ctx */
    private function canWrite(array $ctx): bool
    {
        return $this->can($ctx, 'his.patient.write');
    }

    /** @param array{user_id:int, company_id:int, branch_id:?int} $ctx */
    private function can(array $ctx, string $permission): bool
    {
        try {
            return HisAuthorizationService::forRuntime()->can(
                $ctx['user_id'],
                $ctx['company_id'],
                $permission,
                $ctx['branch_id']
            );
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param array{user_id:int, company_id:int, branch_id:?int} $ctx
     * @param array<string, mixed>|null $payload
     */
    private function audit(array $ctx, string $action, string $resourceId, ?int $branchId, ?array $payload = null): bool
    {
        try {
            $this->appendAudit($ctx, $action, $resourceId, $branchId, $payload);
        } catch (HisAuditFailure) {
            return false;
        }

        return true;
    }

    /**
     * @param array{user_id:int, company_id:int, branch_id:?int} $ctx
     * @param array<string, mixed>|null $payload
     */
    private function appendAudit(array $ctx, string $action, string $resourceId, ?int $branchId, ?array $payload = null): void
    {
        (new SensitiveAuditService($this->his()))->append(
            $ctx['company_id'],
            $ctx['user_id'],
            $action,
            'his_patient',
            $resourceId,
            $branchId,
            'clinical',
            $payload,
            isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : null,
            isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : null
        );
    }

    private function back(?string $error, bool $saved = false): void
    {
        $query = $this->scope()->query([]);
        if ($saved) {
            $query['saved'] = '1';
        }
        if ($error !== null) {
            $query['error'] = $error;
        }
        $url = function_exists('rateb_app_url') ? rateb_app_url('his/patients') : '/admin/his/patients';
        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
        }
        $this->redirect($url);
    }

    private function unavailable(): void
    {
        http_response_code(503);
        header('Content-Type: text/plain; charset=UTF-8');
        echo __('his_audit_unavailable');
    }

    private static function noticeCode(mixed $value): ?string
    {
        $code = is_string($value) ? $value : '';
        $allowed = [
            'csrf_invalid', 'unavailable', 'invalid_name', 'invalid_sex', 'invalid_dob',
            'invalid_mobile', 'invalid_language', 'invalid_identifier', 'invalid_text',
            'invalid_status', 'duplicate_patient', 'patient_denied', 'company_denied',
        ];

        return in_array($code, $allowed, true) ? $code : null;
    }
}
