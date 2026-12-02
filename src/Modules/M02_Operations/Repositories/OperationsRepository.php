<?php
declare(strict_types=1);
namespace App\Modules\M02_Operations\Repositories;
use App\Core\Support\EntityRepository;
use App\Modules\M02_Operations\Models\ModuleCatalog;
use PDO;
final readonly class OperationsRepository extends EntityRepository
{
    public function __construct(PDO $connection)
    {
        parent::__construct($connection, ModuleCatalog::load());
    }

    public function options(string $entity, array $context = []): array
    {
        $lookups = [
            'process_definitions' => ['tbl_16_m2_process_definitions', "process_code || ' — ' || process_name", 'company_id'],
            'active_process_definitions' => ['tbl_16_m2_process_definitions', "process_code || ' — ' || process_name", 'company_id'],
            'process_instances' => ['tbl_16_m2_process_instances', "instance_code || ' — ' || COALESCE(instance_name, '')", 'company_id'],
            'process_steps' => ['tbl_16_m2_process_steps', "step_code || ' — ' || step_name", 'process_definition_id'],
            'active_process_steps' => ['tbl_16_m2_process_steps', "step_code || ' — ' || step_name", 'process_definition_id'],
            'process_tasks' => ['tbl_16_m2_process_tasks', "task_code || ' — ' || title", 'instance_id'],
        ];
        if (!isset($lookups[$entity])) return parent::options($entity, $context);
        [$table, $label, $scope] = $lookups[$entity];
        $sql = 'SELECT id, ' . $label . ' AS label FROM ' . $table;
        $parameters = [];
        if (isset($context['company_id']) && in_array($entity, ['process_definitions', 'active_process_definitions'], true)) {
            $sql .= " WHERE company_id=:company AND (branch_id IS NULL OR branch_id IN
                (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company
                 AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)))";
            $parameters[':company'] = (int) $context['company_id'];
            if (isset($context['user_id'])) $parameters[':user'] = (int) $context['user_id'];
        } elseif (isset($context['company_id']) && $entity === 'process_instances') {
            $sql .= " WHERE company_id=:company
                AND (branch_id IS NULL OR branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access
                  WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)))
                AND process_definition_id IN (SELECT id FROM tbl_16_m2_process_definitions d WHERE d.company_id=:company
                  AND (d.branch_id IS NULL OR d.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access
                    WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))))";
            $parameters[':company'] = (int) $context['company_id'];
            if (isset($context['user_id'])) $parameters[':user'] = (int) $context['user_id'];
        }
        if (in_array($entity, ['process_steps', 'active_process_steps'], true) && isset($context['process_definition_id']) && $context['process_definition_id'] !== '') {
            $sql .= ' WHERE ' . $scope . ' = :scope';
            $parameters[':scope'] = (int) $context['process_definition_id'];
            if (isset($context['company_id'])) {
                $sql .= " AND process_definition_id IN (SELECT id FROM tbl_16_m2_process_definitions WHERE company_id = :company
                    AND (branch_id IS NULL OR branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access
                      WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))))";
                $parameters[':company'] = (int) $context['company_id'];
                if (isset($context['user_id'])) $parameters[':user'] = (int) $context['user_id'];
            }
        } elseif (in_array($entity, ['process_steps', 'active_process_steps'], true) && !empty($context['instance_id'])) {
            $sql .= ' WHERE process_definition_id = (SELECT process_definition_id FROM tbl_16_m2_process_instances WHERE id = :instance_id)';
            $parameters[':instance_id'] = (int) $context['instance_id'];
            if (isset($context['company_id'])) {
                $sql .= " AND process_definition_id IN (SELECT id FROM tbl_16_m2_process_definitions WHERE company_id = :company
                    AND (branch_id IS NULL OR branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access
                      WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))))";
                $parameters[':company'] = (int) $context['company_id'];
                if (isset($context['user_id'])) $parameters[':user'] = (int) $context['user_id'];
            }
        } elseif (in_array($entity, ['process_steps', 'active_process_steps'], true) && isset($context['company_id'])) {
            $sql .= " WHERE process_definition_id IN (SELECT id FROM tbl_16_m2_process_definitions WHERE company_id = :company
                AND (branch_id IS NULL OR branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access
                  WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))))";
            $parameters[':company'] = (int) $context['company_id'];
            if (isset($context['user_id'])) $parameters[':user'] = (int) $context['user_id'];
        } elseif ($entity === 'process_tasks' && isset($context['instance_id'])) {
            $sql .= ' WHERE instance_id = :scope';
            $parameters[':scope'] = (int) $context['instance_id'];
            if (isset($context['company_id'])) {
                $sql .= " AND company_id=:company AND EXISTS (SELECT 1 FROM tbl_16_m2_process_instances i
                    JOIN tbl_16_m2_process_definitions d ON d.id=i.process_definition_id AND d.company_id=i.company_id
                    WHERE i.id=tbl_16_m2_process_tasks.instance_id AND i.company_id=:company
                      AND (i.branch_id IS NULL OR i.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access
                        WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)))
                      AND (d.branch_id IS NULL OR d.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access
                        WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))))";
                $parameters[':company'] = (int) $context['company_id'];
                if (isset($context['user_id'])) $parameters[':user'] = (int) $context['user_id'];
            }
        } elseif ($entity === 'process_tasks' && isset($context['company_id'])) {
            $sql .= " WHERE company_id=:company AND EXISTS (SELECT 1 FROM tbl_16_m2_process_instances i
                JOIN tbl_16_m2_process_definitions d ON d.id=i.process_definition_id AND d.company_id=i.company_id
                WHERE i.id=tbl_16_m2_process_tasks.instance_id AND i.company_id=:company
                  AND (i.branch_id IS NULL OR i.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access
                    WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP)))
                  AND (d.branch_id IS NULL OR d.branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access
                    WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))))";
            $parameters[':company'] = (int) $context['company_id'];
            if (isset($context['user_id'])) $parameters[':user'] = (int) $context['user_id'];
        } elseif (!in_array($entity, ['process_definitions', 'active_process_definitions', 'process_instances'], true)
            && isset($context[$scope]) && $context[$scope] !== '') {
            $sql .= ' WHERE ' . $scope . ' = :scope';
            $parameters[':scope'] = (int) $context[$scope];
        }
        if (in_array($entity, ['active_process_definitions', 'active_process_steps'], true)) {
            $sql .= str_contains($sql, ' WHERE ') ? " AND status = 'ACTIVE'" : " WHERE status = 'ACTIVE'";
        }
        $statement = $this->connection->prepare($sql . ' ORDER BY label LIMIT 500');
        $statement->execute($parameters);
        return $statement->fetchAll();
    }
}
