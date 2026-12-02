<?php
declare(strict_types=1);

namespace App\Modules\M01_CoreConfig\Services;

use App\Core\Support\EntityService;
use App\Core\Support\ValidationException;
use App\Modules\M01_CoreConfig\Models\ModuleCatalog;
use App\Modules\M01_CoreConfig\Repositories\CoreConfigRepository;
use App\Modules\M05_UserAccess\Services\AuthService;
use PDO;
use PDOException;

final class CoreConfigService extends EntityService
{
    public function __construct(PDO $connection, private readonly ?AuthService $auth = null)
    {
        $catalog = ModuleCatalog::load();
        parent::__construct($connection, $catalog, new CoreConfigRepository($connection));
    }

    public function save(string $entity, array $input, ?int $id = null): int
    {
        if ($entity === 'companies' && $this->tenantContext !== null
            && ($id !== $this->tenantContext->companyId)) {
            throw new ValidationException('No puede modificar otra empresa desde su contexto actual.');
        }
        if ($entity === 'settings' && $id !== null && trim((string) ($input['value_text'] ?? '')) === ''
            && in_array(strtolower((string) ($input['is_secret'] ?? '0')), ['1', 'true', 'on'], true)) {
            $existing = $this->find('settings', $id);
            if ($existing !== null) {
                $input['value_text'] = $existing['value_text'];
            }
        }
        return parent::save($entity, $input, $id);
    }

    public function find(string $entity, int $id): ?array
    {
        if ($entity === 'companies' && $this->tenantContext !== null && $id !== $this->tenantContext->companyId) {
            return null;
        }
        return parent::find($entity, $id);
    }

    public function options(string $entity, array $context = []): array
    {
        if ($this->tenantContext !== null && $entity === 'companies') {
            $statement = $this->connection->prepare(
                'SELECT id, company_code || \' — \' || legal_name AS label
                 FROM tbl_16_m1_companies WHERE id = :company_id',
            );
            $statement->execute([':company_id' => $this->tenantContext->companyId]);
            return $statement->fetchAll();
        }
        if ($this->tenantContext !== null && $entity === 'branches') {
            $context['company_id'] = $this->tenantContext->companyId;
        }
        return parent::options($entity, $context);
    }

    public function archive(string $entity, int $id): void
    {
        if ($entity === 'companies' && $this->tenantContext !== null && $id !== $this->tenantContext->companyId) {
            throw new ValidationException('No puede modificar otra empresa desde su contexto actual.');
        }
        parent::archive($entity, $id);
    }

    public function list(string $entity, array $query): array
    {
        if ($entity === 'companies' && $this->tenantContext !== null) {
            return $this->companiesWithBranches($query);
        }
        if ($entity === 'settings' && $this->tenantContext !== null) {
            $query['company_id'] = $this->tenantContext->companyId;
        }
        $listing = parent::list($entity, $query);
        if ($entity !== 'settings' || $listing['rows'] === []) {
            return $listing;
        }

        $ids = array_map(static fn (array $row): int => (int) $row['id'], $listing['rows']);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $statement = $this->connection->prepare(
            'SELECT s.id,
                    CASE WHEN s.company_id IS NULL THEN \'Global\'
                         ELSE c.company_code || \' — \' || c.legal_name END AS company_scope,
                    CASE WHEN s.branch_id IS NULL THEN \'Todas las sucursales\'
                         ELSE b.branch_code || \' — \' || b.branch_name END AS branch_scope
             FROM tbl_16_m1_settings s
             LEFT JOIN tbl_16_m1_companies c ON c.id = s.company_id
             LEFT JOIN tbl_16_m1_branches b ON b.id = s.branch_id AND b.company_id = s.company_id
             WHERE s.id IN (' . $placeholders . ')',
        );
        $statement->execute($ids);
        $scopes = [];
        foreach ($statement->fetchAll() as $scope) {
            $scopes[(int) $scope['id']] = $scope;
        }
        foreach ($listing['rows'] as &$row) {
            $scope = $scopes[(int) $row['id']] ?? null;
            $row['company_scope'] = is_array($scope) ? $scope['company_scope'] : '';
            $row['branch_scope'] = is_array($scope) ? $scope['branch_scope'] : '';
        }
        unset($row);
        return $listing;
    }

    public function companiesWithBranches(array $query): array
    {
        foreach ($query as $value) {
            if (!is_scalar($value) && $value !== null) {
                throw new ValidationException('Uno de los filtros de empresas no es válido.');
            }
        }
        $where = [];
        $parameters = [];
        $search = trim((string) ($query['q'] ?? ''));
        if ($search !== '') {
            $where[] = '(company_code LIKE :search OR legal_name LIKE :search OR trade_name LIKE :search)';
            $parameters[':search'] = '%' . $search . '%';
        }
        $status = (string) ($query['status'] ?? '');
        if (in_array($status, ['ACTIVE', 'INACTIVE'], true)) {
            $where[] = 'status = :status';
            $parameters[':status'] = $status;
        }
        if ($this->tenantContext !== null) {
            $where[] = 'id = :tenant_company_id';
            $parameters[':tenant_company_id'] = $this->tenantContext->companyId;
        }
        $condition = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $count = $this->connection->prepare('SELECT COUNT(*) FROM tbl_16_m1_companies' . $condition);
        $count->execute($parameters);
        $total = (int) $count->fetchColumn();
        $page = max(1, min(100000, (int) ($query['page'] ?? 1)));
        $limit = 25;
        $companies = $this->connection->prepare(
            'SELECT id, company_code, legal_name, trade_name, tax_identifier, country_code,
                    default_currency_code, default_timezone, status
             FROM tbl_16_m1_companies' . $condition . '
             ORDER BY legal_name COLLATE NOCASE, id
             LIMIT :limit OFFSET :offset',
        );
        foreach ($parameters as $key => $value) {
            $companies->bindValue($key, $value, PDO::PARAM_STR);
        }
        $companies->bindValue(':limit', $limit, PDO::PARAM_INT);
        $companies->bindValue(':offset', ($page - 1) * $limit, PDO::PARAM_INT);
        $companies->execute();
        $rows = $companies->fetchAll();
        if ($rows === []) {
            return ['rows' => [], 'total' => $total, 'page' => $page, 'pages' => max(1, (int) ceil($total / $limit))];
        }

        $ids = array_map(static fn (array $company): int => (int) $company['id'], $rows);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $branches = $this->connection->prepare(
            'SELECT id, company_id, branch_code, branch_name, branch_type, city, status
             FROM tbl_16_m1_branches
             WHERE company_id IN (' . $placeholders . ')
             ORDER BY company_id, branch_name COLLATE NOCASE, id',
        );
        $branches->execute($ids);
        $branchesByCompany = [];
        foreach ($branches->fetchAll() as $branch) {
            $branchesByCompany[(int) $branch['company_id']][] = $branch;
        }
        foreach ($rows as &$company) {
            $company['branches'] = $branchesByCompany[(int) $company['id']] ?? [];
        }
        unset($company);

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => max(1, (int) ceil($total / $limit))];
    }

    public function registerBranch(int $companyId, array $branch): int
    {
        if ($companyId < 1) {
            throw new ValidationException('Seleccione una empresa existente.');
        }
        if ($this->tenantContext !== null && $companyId !== $this->tenantContext->companyId) {
            throw new ValidationException('La empresa no pertenece a su contexto actual.');
        }
        $company = $this->connection->prepare('SELECT 1 FROM tbl_16_m1_companies WHERE id = :id');
        $company->execute([':id' => $companyId]);
        if ($company->fetchColumn() === false) {
            throw new ValidationException('La empresa seleccionada no existe.');
        }

        return $this->save('branches', [
            'company_id' => $companyId,
            'branch_code' => $branch['branch_code'] ?? '',
            'branch_name' => $branch['branch_name'] ?? '',
            'branch_type' => $branch['branch_type'] ?? 'STORE',
            'address_line' => $branch['address_line'] ?? '',
            'district' => $branch['district'] ?? '',
            'city' => $branch['city'] ?? '',
            'region' => $branch['region'] ?? '',
            'postal_code' => $branch['postal_code'] ?? '',
            'country_code' => $branch['country_code'] ?? '',
            'phone' => $branch['phone'] ?? '',
            'email' => $branch['email'] ?? '',
            'timezone' => $branch['timezone'] ?? 'UTC',
            'status' => $branch['status'] ?? 'ACTIVE',
        ]);
    }

    public function registerCompany(array $input, array $branches, ?array $administrator = null): array
    {
        $companyCode = strtoupper(trim((string) ($input['company_code'] ?? '')));
        $legalName = trim((string) ($input['legal_name'] ?? ''));
        $tradeName = trim((string) ($input['trade_name'] ?? ''));
        $taxIdentifier = trim((string) ($input['tax_identifier'] ?? ''));
        $countryCode = strtoupper(trim((string) ($input['country_code'] ?? '')));
        $currencyCode = strtoupper(trim((string) ($input['default_currency_code'] ?? '')));
        $timezone = trim((string) ($input['default_timezone'] ?? 'UTC'));
        $status = $administrator !== null ? 'ACTIVE' : (string) ($input['status'] ?? 'ACTIVE');

        if (!preg_match('/^[A-Z0-9._-]{2,50}$/', $companyCode)) throw new ValidationException('El código de empresa no es válido.');
        if ($legalName === '' || strlen($legalName) > 255) throw new ValidationException('La razón social es obligatoria y no debe superar 255 caracteres.');
        if (strlen($tradeName) > 255) throw new ValidationException('El nombre comercial no debe superar 255 caracteres.');
        if ($taxIdentifier !== '' && preg_match('/^[\p{L}\p{N}][\p{L}\p{N} .\/-]{1,98}[\p{L}\p{N}]$/u', $taxIdentifier) !== 1) {
            throw new ValidationException('El identificador fiscal no es válido.');
        }
        if ($administrator !== null && $taxIdentifier === '') throw new ValidationException('El identificador fiscal es obligatorio.');
        if (strlen($taxIdentifier) > 100) throw new ValidationException('El identificador fiscal no debe superar 100 caracteres.');
        if ($countryCode !== '' && preg_match('/^[A-Z]{2}$/', $countryCode) !== 1) throw new ValidationException('El país debe usar código ISO-2.');
        if ($currencyCode !== '' && preg_match('/^[A-Z]{3}$/', $currencyCode) !== 1) throw new ValidationException('La moneda debe usar código ISO-3.');
        if (strlen($timezone) > 64 || !in_array($timezone, timezone_identifiers_list(), true)) {
            throw new ValidationException('La zona horaria no es válida.');
        }
        if (!in_array($status, ['ACTIVE', 'INACTIVE'], true)) throw new ValidationException('El estado de la empresa no es válido.');
        if (count($branches) < 1) throw new ValidationException('Debe registrar al menos una sucursal.');
        if ($administrator !== null && $this->auth === null) {
            throw new \LogicException('El registro con administrador requiere el servicio de autenticación.');
        }

        if ($this->connection->inTransaction()) throw new \LogicException('No se puede registrar una empresa dentro de otra transacción.');
        $this->connection->beginTransaction();
        try {
            if ($taxIdentifier !== '') {
                $duplicate = $this->connection->prepare(
                    "SELECT 1 FROM tbl_16_m1_companies
                     WHERE upper(trim(tax_identifier)) = upper(trim(:tax_identifier)) LIMIT 1",
                );
                $duplicate->execute([':tax_identifier' => $taxIdentifier]);
                if ($duplicate->fetchColumn() !== false) {
                    throw new ValidationException('Ya existe una empresa con ese identificador fiscal.');
                }
            }
            $insertCompany = $this->connection->prepare(
                'INSERT INTO tbl_16_m1_companies(company_code,legal_name,trade_name,tax_identifier,country_code,default_currency_code,default_timezone,status) '
                . 'VALUES(:code,:legal,:trade,:tax,:country,:currency,:timezone,:status)'
            );
            $insertCompany->execute([
                ':code' => $companyCode,
                ':legal' => $legalName,
                ':trade' => $tradeName !== '' ? $tradeName : null,
                ':tax' => $taxIdentifier !== '' ? $taxIdentifier : null,
                ':country' => $countryCode !== '' ? $countryCode : null,
                ':currency' => $currencyCode !== '' ? $currencyCode : null,
                ':timezone' => $timezone !== '' ? $timezone : 'UTC',
                ':status' => $status,
            ]);
            $companyId = (int) $this->connection->lastInsertId();
            $createdBranches = [];

            $insertBranch = $this->connection->prepare(
                'INSERT INTO tbl_16_m1_branches(company_id,branch_code,branch_name,branch_type,address_line,district,city,region,postal_code,country_code,phone,email,timezone,status) '
                . 'VALUES(:company,:code,:name,:type,:address,:district,:city,:region,:postal,:country,:phone,:email,:timezone,:status)'
            );
            foreach ($branches as $branch) {
                $branchCode = strtoupper(trim((string) ($branch['branch_code'] ?? '')));
                $branchName = trim((string) ($branch['branch_name'] ?? ''));
                $branchType = (string) ($branch['branch_type'] ?? 'STORE');
                $branchStatus = $administrator !== null ? 'ACTIVE' : (string) ($branch['status'] ?? 'ACTIVE');
                $branchCountry = strtoupper(trim((string) ($branch['country_code'] ?? '')));
                if (!preg_match('/^[A-Z0-9._-]{1,50}$/', $branchCode) || $branchName === '') {
                    throw new ValidationException('Cada sucursal requiere código y nombre válidos.');
                }
                if (strlen($branchName) > 255) throw new ValidationException('El nombre de sucursal no debe superar 255 caracteres.');
                if (!in_array($branchType, ['HEAD_OFFICE','STORE','WAREHOUSE','DISTRIBUTION_CENTER','OTHER'], true)) {
                    throw new ValidationException('El tipo de sucursal no es válido.');
                }
                if (!in_array($branchStatus, ['ACTIVE','INACTIVE'], true)) {
                    throw new ValidationException('El estado de sucursal no es válido.');
                }
                if ($branchCountry !== '' && preg_match('/^[A-Z]{2}$/', $branchCountry) !== 1) {
                    throw new ValidationException('El país de la sucursal debe usar código ISO-2.');
                }
                $branchEmail = trim((string) ($branch['email'] ?? ''));
                if ($branchEmail !== '' && (filter_var($branchEmail, FILTER_VALIDATE_EMAIL) === false || strlen($branchEmail) > 255)) {
                    throw new ValidationException('El correo de la sucursal no es válido.');
                }
                $insertBranch->execute([
                    ':company' => $companyId,
                    ':code' => $branchCode,
                    ':name' => $branchName,
                    ':type' => $branchType,
                    ':address' => trim((string) ($branch['address_line'] ?? '')) ?: null,
                    ':district' => trim((string) ($branch['district'] ?? '')) ?: null,
                    ':city' => trim((string) ($branch['city'] ?? '')) ?: null,
                    ':region' => trim((string) ($branch['region'] ?? '')) ?: null,
                    ':postal' => trim((string) ($branch['postal_code'] ?? '')) ?: null,
                    ':country' => $branchCountry !== '' ? $branchCountry : null,
                    ':phone' => trim((string) ($branch['phone'] ?? '')) ?: null,
                    ':email' => $branchEmail !== '' ? $branchEmail : null,
                    ':timezone' => trim((string) ($branch['timezone'] ?? 'UTC')) ?: 'UTC',
                    ':status' => $branchStatus,
                ]);
                $createdBranches[] = [
                    'id' => (int) $this->connection->lastInsertId(),
                    'code' => $branchCode,
                    'name' => $branchName,
                ];
            }
            $adminId = null;
            if ($administrator !== null) {
                $primaryBranch = (int) $createdBranches[0]['id'];
                $adminId = $this->auth->createInitialAdminInTransaction(
                    $companyId,
                    $primaryBranch,
                    (string) ($administrator['username'] ?? ''),
                    (string) ($administrator['email'] ?? ''),
                    (string) ($administrator['display_name'] ?? ''),
                    (string) ($administrator['password'] ?? ''),
                );
            }
            $this->connection->commit();
            return [
                'company_id' => $companyId,
                'company_code' => $companyCode,
                'legal_name' => $legalName,
                'trade_name' => $tradeName,
                'branches' => $createdBranches,
                'admin_user_id' => $adminId,
                'admin_username' => $administrator !== null ? (string) $administrator['username'] : null,
            ];
        } catch (\Throwable $exception) {
            if ($this->connection->inTransaction()) $this->connection->rollBack();
            if ($exception instanceof ValidationException) throw $exception;
            if ($exception instanceof PDOException) {
                $message = strtolower($exception->getMessage());
                if (str_contains($message, 'unique')) {
                    throw new ValidationException('El código de empresa, identificador fiscal, usuario, correo o sucursal ya está registrado.');
                }
                if (str_contains($message, 'foreign key')) {
                    throw new ValidationException('No se pudo validar la relación de la sucursal con la empresa.');
                }
            }
            throw $exception;
        }
    }

    protected function validateDomainValues(string $entity, array $values, ?int $id): void
    {
        if ($entity === 'settings') {
            $value = (string) ($values['value_text'] ?? '');
            $valid = match ($values['value_type'] ?? 'STRING') {
                'STRING' => true,
                'INTEGER' => filter_var($value, FILTER_VALIDATE_INT) !== false,
                'DECIMAL' => is_numeric($value),
                'BOOLEAN' => in_array(strtolower($value), ['1', '0', 'true', 'false', 'yes', 'no'], true),
                'JSON' => $this->isJson($value),
                default => false,
            };
            if (!$valid) {
                throw new ValidationException('El valor del parámetro no coincide con el tipo declarado.');
            }
        }
        if (isset($values['company_id'], $values['branch_id']) && $values['branch_id'] !== null) {
            $statement = $this->connection->prepare('SELECT COUNT(*) FROM tbl_16_m1_branches WHERE id = :branch AND company_id = :company');
            $statement->execute([':branch' => (int) $values['branch_id'], ':company' => (int) $values['company_id']]);
            if ((int) $statement->fetchColumn() !== 1) {
                throw new ValidationException('La sucursal no pertenece a la empresa seleccionada.');
            }
        }
    }

    public function setModuleStatus(string $moduleCode, string $status): void
    {
        if (preg_match('/^M(?:0[1-9]|1[0-9]|20)$/', $moduleCode) !== 1
            || !in_array($status, ['PLANNED', 'IN_PROGRESS', 'BLOCKED', 'DISABLED'], true)) {
            throw new ValidationException('El código o estado del módulo no es válido.');
        }
        $statement = $this->connection->prepare('UPDATE tbl_16_m1_module_registry SET implementation_status = :status, is_enabled = 0, updated_at = CURRENT_TIMESTAMP WHERE module_code = :module_code');
        $statement->execute([':status' => $status, ':module_code' => $moduleCode]);
        if ($statement->rowCount() !== 1) {
            throw new ValidationException('El módulo indicado no existe en el registro.');
        }
    }

    public function issueDocumentNumber(int $sequenceId): string
    {
        $this->connection->beginTransaction();
        try {
            $statement = $this->connection->prepare('SELECT series, next_number, number_width, reset_period, last_reset_key, is_active FROM tbl_16_m1_document_sequences WHERE id = :id');
            $statement->execute([':id' => $sequenceId]);
            $sequence = $statement->fetch();
            if (!is_array($sequence) || (int) $sequence['is_active'] !== 1) {
                throw new ValidationException('La secuencia no existe o está inactiva.');
            }
            $resetKey = match ($sequence['reset_period']) {
                'YEARLY' => gmdate('Y'),
                'MONTHLY' => gmdate('Y-m'),
                default => null,
            };
            $number = $resetKey !== null && $sequence['last_reset_key'] !== $resetKey ? 1 : (int) $sequence['next_number'];
            $value = (string) $sequence['series'] . '-' . str_pad((string) $number, (int) $sequence['number_width'], '0', STR_PAD_LEFT);
            $update = $this->connection->prepare('UPDATE tbl_16_m1_document_sequences SET next_number = :next_number, last_reset_key = :reset_key, updated_at = CURRENT_TIMESTAMP WHERE id = :id AND is_active = 1');
            $update->execute([':next_number' => $number + 1, ':reset_key' => $resetKey ?? $sequence['last_reset_key'], ':id' => $sequenceId]);
            if ($update->rowCount() !== 1) {
                throw new ValidationException('No se pudo reservar el siguiente número documental.');
            }
            $this->connection->commit();
            return $value;
        } catch (\Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }
    }

    public function dashboardSummary(): array
    {
        return [
            'Empresas activas' => $this->countWhere('tbl_16_m1_companies', "status = 'ACTIVE'"),
            'Sucursales activas' => $this->countWhere('tbl_16_m1_branches', "status = 'ACTIVE'"),
            'Parámetros activos' => $this->countWhere('tbl_16_m1_settings', 'is_active = 1'),
            'Módulos habilitados' => $this->countWhere('tbl_16_m1_module_registry', 'is_enabled = 1'),
        ];
    }

    private function countWhere(string $table, string $condition): int
    {
        $statement = $this->connection->query('SELECT COUNT(*) FROM ' . $table . ' WHERE ' . $condition);
        return (int) $statement->fetchColumn();
    }

    private function isJson(string $value): bool
    {
        json_decode($value, true);
        return json_last_error() === JSON_ERROR_NONE;
    }
}
