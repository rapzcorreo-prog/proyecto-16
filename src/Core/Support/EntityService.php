<?php
declare(strict_types=1);

namespace App\Core\Support;

use DateTimeImmutable;
use PDO;
use PDOException;

/** Shared technical CRUD mechanics; domain transitions stay in module services. */
abstract class EntityService
{
    private static int $savepointSequence = 0;

    protected ?\App\Core\Security\CompanyContext $tenantContext = null;

    public function __construct(
        protected readonly PDO $connection,
        protected readonly EntityCatalog $catalog,
        protected readonly EntityRepository $repository,
    ) {
    }

    public function setTenantContext(?\App\Core\Security\CompanyContext $tenantContext): void
    {
        $this->tenantContext = $tenantContext;
    }

    public function entities(): array
    {
        return $this->catalog->all();
    }

    public function entity(string $key): array
    {
        return $this->catalog->get($key);
    }

    public function entityExists(string $key): bool
    {
        return $this->catalog->has($key);
    }

    public function list(string $entity, array $query): array
    {
        $this->catalog->get($entity);
        return $this->repository->page($entity, $query, $this->tenantContext?->companyId, $this->tenantContext?->userId);
    }

    public function find(string $entity, int $id): ?array
    {
        $this->catalog->get($entity);
        return $this->repository->find($entity, $id, $this->tenantContext?->companyId, $this->tenantContext?->userId);
    }

    public function options(string $entity, array $context = []): array
    {
        return $this->repository->options($entity, $context);
    }

    public function save(string $entity, array $input, ?int $id = null): int
    {
        $definition = $this->catalog->get($entity);
        if (($definition['readOnly'] ?? false) || ($definition['fields'] ?? []) === []) {
            throw new ValidationException('Esta sección es de solo lectura.');
        }
        foreach (array_keys($definition['fields']) as $fieldName) {
            if (array_key_exists($fieldName, $input) && !is_scalar($input[$fieldName]) && $input[$fieldName] !== null) {
                throw new ValidationException('Uno de los campos enviados no es válido.');
            }
        }
        $values = [];
        foreach ($definition['fields'] as $name => $field) {
            [$label, $type, $required] = $field;
            $default = $field[3] ?? null;
            if (in_array($name, $definition['hiddenFields'] ?? [], true)
                && !array_key_exists($name, $input)
                && !($name === 'company_id' && $this->tenantContext !== null)) {
                $required = false;
            }
            $raw = $name === 'company_id' && $this->tenantContext !== null
                ? (string) $this->tenantContext->companyId
                : ($input[$name] ?? ($type === 'bool' ? '0' : ($default ?? '')));
            $values[$name] = $this->normalize((string) $name, (string) $label, (string) $type, (bool) $required, $raw);
        }
        if ($this->tenantContext !== null && array_key_exists('company_id', $values)) {
            $values['company_id'] = $this->tenantContext->companyId;
        }
        $this->validateDomainValues($entity, $values, $id);
        $ownsTransaction = !$this->connection->inTransaction();
        $savepoint = 'entity_service_' . (++self::$savepointSequence);
        if ($ownsTransaction) {
            $this->connection->beginTransaction();
        } else {
            $this->connection->exec('SAVEPOINT ' . $savepoint);
        }
        try {
            $this->prepareDomainValues($entity, $values, $id);
            if ($id === null) {
                $this->prepareInsertValues($entity, $values);
                $savedId = $this->repository->insert($entity, $values);
                $this->afterInsert($entity, $savedId, $values);
            } else {
                if ($this->repository->find($entity, $id, $this->tenantContext?->companyId,$this->tenantContext?->userId) === null) {
                    throw new ValidationException('El registro solicitado ya no existe.');
                }
                $this->repository->update($entity, $values, $id, $this->tenantContext?->companyId,$this->tenantContext?->userId);
                $savedId = $id;
            }
            $this->afterSave($entity, $savedId, $values, $id === null);
            if ($ownsTransaction) {
                $this->connection->commit();
            } else {
                $this->connection->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
            return $savedId;
        } catch (PDOException $exception) {
            if ($ownsTransaction && $this->connection->inTransaction()) {
                $this->connection->rollBack();
            } elseif (!$ownsTransaction) {
                $this->connection->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                $this->connection->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
            $message = strtolower($exception->getMessage());
            if (str_contains($message, 'unique')) {
                throw new ValidationException('Ya existe un registro con ese código o ámbito único.');
            }
            if (str_contains($message, 'foreign key')) {
                throw new ValidationException('La relación indicada no existe o no pertenece al mismo ámbito.');
            }
            if (str_contains($message, 'check constraint')) {
                throw new ValidationException('Uno de los valores no cumple las restricciones del esquema.');
            }
            throw $exception;
        } catch (\Throwable $exception) {
            if ($ownsTransaction && $this->connection->inTransaction()) {
                $this->connection->rollBack();
            } elseif (!$ownsTransaction) {
                $this->connection->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                $this->connection->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
            throw $exception;
        }
    }

    public function archive(string $entity, int $id): void
    {
        $definition = $this->catalog->get($entity);
        if (!isset($definition['archive'])) {
            throw new ValidationException('Esta sección no admite desactivación.');
        }
        if ($this->repository->find($entity, $id, $this->tenantContext?->companyId,$this->tenantContext?->userId) === null) {
            throw new ValidationException('El registro solicitado no existe.');
        }
        [$column, $value] = $definition['archive'];
        $this->repository->archive($entity, (string) $column, $value, $id, $this->tenantContext?->companyId,$this->tenantContext?->userId);
    }

    protected function validateDomainValues(string $entity, array $values, ?int $id): void
    {
    }

    protected function prepareDomainValues(string $entity, array &$values, ?int $id): void
    {
    }

    protected function prepareInsertValues(string $entity, array &$values): void
    {
    }

    protected function afterInsert(string $entity, int $id, array $values): void
    {
    }

    protected function afterSave(string $entity, int $id, array $values, bool $created): void
    {
    }

    protected function normalize(string $name, string $label, string $type, bool $required, mixed $raw): mixed
    {
        $value = is_string($raw) ? trim($raw) : $raw;
        if ($required && ($value === '' || $value === null)) {
            throw new ValidationException($label . ' es obligatorio.');
        }
        if (!$required && ($value === '' || $value === null)) {
            return null;
        }
        if (str_starts_with($type, 'enum:')) {
            $options = explode('|', substr($type, 5));
            if (!in_array((string) $value, $options, true)) {
                throw new ValidationException($label . ' contiene un valor no permitido.');
            }
            return (string) $value;
        }
        if ($type === 'bool') {
            $normalized = strtolower((string) $value);
            if (!in_array($normalized, ['1', '0', 'true', 'false', 'on', 'off'], true)) {
                throw new ValidationException($label . ' debe ser verdadero o falso.');
            }
            return in_array($normalized, ['1', 'true', 'on'], true) ? 1 : 0;
        }
        if ($type === 'integer') {
            if (filter_var($value, FILTER_VALIDATE_INT) === false) {
                throw new ValidationException($label . ' debe ser un entero.');
            }
            return (int) $value;
        }
        if (str_starts_with($type, 'ref:')) {
            if (filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value < 1) {
                throw new ValidationException($label . ' debe ser una referencia positiva.');
            }
            return (int) $value;
        }
        if ($type === 'decimal') {
            if (!is_numeric($value)) {
                throw new ValidationException($label . ' debe ser numérico.');
            }
            return (string) $value;
        }
        if ($type === 'json') {
            json_decode((string) $value, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new ValidationException($label . ' debe contener JSON válido.');
            }
            return (string) $value;
        }
        if ($type === 'email' && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            throw new ValidationException($label . ' no tiene formato de correo válido.');
        }
        if ($type === 'datetime') {
            try {
                return (new DateTimeImmutable((string) $value))->format('Y-m-d H:i:s');
            } catch (\Throwable) {
                throw new ValidationException($label . ' debe ser una fecha y hora válida.');
            }
        }
        if (is_string($value) && strlen($value) > 5000) {
            throw new ValidationException($label . ' excede el límite permitido.');
        }
        return $value;
    }
}
