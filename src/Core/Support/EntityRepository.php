<?php
declare(strict_types=1);

namespace App\Core\Support;

use PDO;
use PDOStatement;
use RuntimeException;

/** Technical persistence primitives restricted to a module's declared catalog. */
readonly class EntityRepository
{
    public function __construct(protected PDO $connection, protected EntityCatalog $catalog)
    {
    }

    public function page(string $entity, array $query, ?int $tenantCompanyId = null, ?int $tenantUserId = null): array
    {
        $definition = $this->catalog->get($entity);
        foreach ($query as $value) {
            if (!is_scalar($value) && $value !== null) {
                throw new ValidationException('Uno de los parámetros de consulta no es válido.');
            }
        }
        $table = $this->identifier((string) $definition['table']);
        $where = [];
        $parameters = [];
        $needle = trim((string) ($query['q'] ?? ''));
        if ($needle !== '' && ($definition['search'] ?? []) !== []) {
            $search = [];
            foreach ($definition['search'] as $column) {
                $search[] = $this->identifier((string) $column) . ' LIKE :search';
            }
            $where[] = '(' . implode(' OR ', $search) . ')';
            $parameters[':search'] = '%' . $needle . '%';
        }
        foreach (($definition['filters'] ?? []) as $column => $allowed) {
            $value = (string) ($query[$column] ?? '');
            if ($value !== '' && in_array($value, $allowed, true)) {
                $where[] = $this->identifier((string) $column) . ' = :filter_' . $column;
                $parameters[':filter_' . $column] = $value;
            }
        }
        foreach (($definition['referenceFilters'] ?? []) as $column => $_) {
            $value = (string) ($query[$column] ?? '');
            if ($value !== '' && ctype_digit($value)) {
                $where[] = $this->identifier((string) $column) . ' = :ref_' . $column;
                $parameters[':ref_' . $column] = (int) $value;
            }
        }
        if (isset($definition['parentFilter'])) {
            $column = $this->identifier((string) $definition['parentFilter']);
            $value = (string) ($query[$definition['parentFilter']] ?? '');
            if ($value !== '' && ctype_digit($value)) {
                $where[] = $column . ' = :parent_id';
                $parameters[':parent_id'] = (int) $value;
            }
        }
        if ($tenantCompanyId !== null && $this->hasColumn($entity, 'company_id')) {
            $where[] = ($definition['includeGlobal'] ?? false) ? '(company_id = :tenant_company_id OR company_id IS NULL)' : 'company_id = :tenant_company_id';
            $parameters[':tenant_company_id'] = $tenantCompanyId;
        } elseif ($tenantCompanyId !== null && isset($definition['tenantParent'])) {
            [$parent,$foreignKey]=$definition['tenantParent'];
            $where[]='EXISTS (SELECT 1 FROM '.$this->identifier($parent).' tenant_parent WHERE tenant_parent.id='.$table.'.'.$this->identifier($foreignKey).' AND tenant_parent.company_id=:tenant_company_id)';
            $parameters[':tenant_company_id']=$tenantCompanyId;
        }
        if($tenantCompanyId!==null&&$tenantUserId!==null&&$this->hasColumn($entity,'branch_id')){$branchAccess='branch_id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:tenant_user_id AND company_id=:tenant_company_id AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))';$where[]=($definition['includeCompanyWideBranch']??false)?'(branch_id IS NULL OR '.$branchAccess.')':$branchAccess;$parameters[':tenant_user_id']=$tenantUserId;$parameters[':tenant_company_id']=$tenantCompanyId;}
        if($tenantCompanyId!==null&&$tenantUserId!==null&&isset($definition['tenantBranchParent'])){[$parent,$foreignKey]=$definition['tenantBranchParent'];$branchAccess='tenant_branch_parent.branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:tenant_user_id AND company_id=:tenant_company_id AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))';if($definition['includeCompanyWideBranch']??false)$branchAccess='(tenant_branch_parent.branch_id IS NULL OR '.$branchAccess.')';$where[]='EXISTS(SELECT 1 FROM '.$this->identifier($parent).' tenant_branch_parent WHERE tenant_branch_parent.id='.$table.'.'.$this->identifier($foreignKey).' AND '.$branchAccess.')';$parameters[':tenant_user_id']=$tenantUserId;$parameters[':tenant_company_id']=$tenantCompanyId;}
        foreach (($definition['dateFilter'] ?? []) as $key => [$column, $operator]) {
            $value = trim((string) ($query[$key] ?? ''));
            if ($value !== '') {
                $value = str_replace('T', ' ', $value);
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
                    $value .= $key === 'to' ? ' 23:59:59' : ' 00:00:00';
                }
                $where[] = $this->identifier((string) $column) . ' ' . $operator . ' :' . $key;
                $parameters[':' . $key] = $value;
            }
        }
        $condition = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $count = $this->connection->prepare('SELECT COUNT(*) FROM ' . $table . $condition);
        $count->execute($parameters);
        $total = (int) $count->fetchColumn();
        $order = $this->order((string) ($definition['order'] ?? 'id DESC'));
        $page = max(1, min(100000, (int) ($query['page'] ?? 1)));
        $limit = 25;
        $statement = $this->connection->prepare(
            'SELECT * FROM ' . $table . $condition . ' ORDER BY ' . $order . ' LIMIT :limit OFFSET :offset',
        );
        foreach ($parameters as $key => $value) {
            $statement->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->bindValue(':offset', ($page - 1) * $limit, PDO::PARAM_INT);
        $statement->execute();
        return ['rows' => $statement->fetchAll(), 'total' => $total, 'page' => $page, 'pages' => max(1, (int) ceil($total / $limit))];
    }

    public function find(string $entity, int $id, ?int $tenantCompanyId = null,?int $tenantUserId=null): ?array
    {
        $definition=$this->catalog->get($entity);$table = $this->identifier((string) $definition['table']);
        $sql = 'SELECT * FROM ' . $table . ' WHERE id = :id';
        $parameters = [':id' => $id];
        if ($tenantCompanyId !== null && $this->hasColumn($entity, 'company_id')) {
            $sql .= (($definition['includeGlobal'] ?? false) ? ' AND (company_id = :tenant_company_id OR company_id IS NULL)' : ' AND company_id = :tenant_company_id');
            $parameters[':tenant_company_id'] = $tenantCompanyId;
        } elseif($tenantCompanyId!==null&&isset($this->catalog->get($entity)['tenantParent'])) {
            $definition=$this->catalog->get($entity);[$parent,$foreignKey]=$definition['tenantParent'];
            $sql.=' AND EXISTS (SELECT 1 FROM '.$this->identifier($parent).' tenant_parent WHERE tenant_parent.id='.$table.'.'.$this->identifier($foreignKey).' AND tenant_parent.company_id=:tenant_company_id)';$parameters[':tenant_company_id']=$tenantCompanyId;
        }
        if($tenantCompanyId!==null&&$tenantUserId!==null&&isset($definition['tenantBranchParent'])){[$parent,$foreignKey]=$definition['tenantBranchParent'];$branchAccess='tenant_branch_parent.branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:tenant_user_id AND company_id=:tenant_company_id AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))';if($definition['includeCompanyWideBranch']??false)$branchAccess='(tenant_branch_parent.branch_id IS NULL OR '.$branchAccess.')';$sql.=' AND EXISTS(SELECT 1 FROM '.$this->identifier($parent).' tenant_branch_parent WHERE tenant_branch_parent.id='.$table.'.'.$this->identifier($foreignKey).' AND '.$branchAccess.')';$parameters[':tenant_user_id']=$tenantUserId;$parameters[':tenant_company_id']=$tenantCompanyId;}
        elseif($tenantCompanyId!==null&&$tenantUserId!==null&&$this->hasColumn($entity,'branch_id')){$branchAccess='branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:tenant_user_id AND company_id=:tenant_company_id AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))';if($definition['includeCompanyWideBranch']??false)$branchAccess='(branch_id IS NULL OR '.$branchAccess.')';$sql.=' AND '.$branchAccess;$parameters[':tenant_user_id']=$tenantUserId;$parameters[':tenant_company_id']=$tenantCompanyId;}
        $statement = $this->connection->prepare($sql);
        $statement->execute($parameters);
        $row = $statement->fetch();
        return is_array($row) ? $row : null;
    }

    public function insert(string $entity, array $values): int
    {
        $table = $this->identifier((string) $this->catalog->get($entity)['table']);
        $columns = array_map(fn (string $column): string => $this->identifier($column), array_keys($values));
        $statement = $this->connection->prepare('INSERT INTO ' . $table . ' (' . implode(', ', $columns) . ') VALUES ('
            . implode(', ', array_map(static fn (string $column): string => ':' . $column, array_keys($values))) . ')');
        $this->executeValues($statement, $values);
        return (int) $this->connection->lastInsertId();
    }

    public function update(string $entity, array $values, int $id, ?int $tenantCompanyId = null,?int $tenantUserId=null): void
    {
        $definition = $this->catalog->get($entity);
        $table = $this->identifier((string) $definition['table']);
        $assignments = [];
        foreach (array_keys($values) as $column) {
            $assignments[] = $this->identifier($column) . ' = :' . $column;
        }
        if (in_array('updated_at', $this->columns($entity), true) && !array_key_exists('updated_at', $values)) {
            $assignments[] = 'updated_at = CURRENT_TIMESTAMP';
        }
        $values['id'] = $id;
        $sql = 'UPDATE ' . $table . ' SET ' . implode(', ', $assignments) . ' WHERE id = :id';
        if ($tenantCompanyId !== null && $this->hasColumn($entity, 'company_id')) {
            $sql .= (($definition['includeGlobal'] ?? false) ? ' AND (company_id = :tenant_company_id OR company_id IS NULL)' : ' AND company_id = :tenant_company_id');
            $values['tenant_company_id'] = $tenantCompanyId;
        } elseif($tenantCompanyId!==null&&isset($this->catalog->get($entity)['tenantParent'])) {
            [$parent,$foreignKey]=$this->catalog->get($entity)['tenantParent'];$sql.=' AND EXISTS (SELECT 1 FROM '.$this->identifier($parent).' tenant_parent WHERE tenant_parent.id='.$table.'.'.$this->identifier($foreignKey).' AND tenant_parent.company_id=:tenant_company_id)';$values['tenant_company_id']=$tenantCompanyId;
        }
        if($tenantCompanyId!==null&&$tenantUserId!==null&&isset($definition['tenantBranchParent'])){[$parent,$foreignKey]=$definition['tenantBranchParent'];$branchAccess='tenant_branch_parent.branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:tenant_user_id AND company_id=:tenant_company_id AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))';if($definition['includeCompanyWideBranch']??false)$branchAccess='(tenant_branch_parent.branch_id IS NULL OR '.$branchAccess.')';$sql.=' AND EXISTS(SELECT 1 FROM '.$this->identifier($parent).' tenant_branch_parent WHERE tenant_branch_parent.id='.$table.'.'.$this->identifier($foreignKey).' AND '.$branchAccess.')';$values['tenant_user_id']=$tenantUserId;$values['tenant_company_id']=$tenantCompanyId;}elseif($tenantCompanyId!==null&&$tenantUserId!==null&&$this->hasColumn($entity,'branch_id')){$branchAccess='branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:tenant_user_id AND company_id=:tenant_company_id AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))';if($definition['includeCompanyWideBranch']??false)$branchAccess='(branch_id IS NULL OR '.$branchAccess.')';$sql.=' AND '.$branchAccess;$values['tenant_user_id']=$tenantUserId;$values['tenant_company_id']=$tenantCompanyId;}
        $statement = $this->connection->prepare($sql);
        $this->executeValues($statement, $values);
    }

    public function archive(string $entity, string $column, int|string $value, int $id, ?int $tenantCompanyId = null,?int $tenantUserId=null): void
    {
        $definition = $this->catalog->get($entity);
        if (($definition['archive'][0] ?? null) !== $column) {
            throw new ValidationException('La entidad no permite esta operación.');
        }
        $table = $this->identifier((string) $definition['table']);
        $sql = 'UPDATE ' . $table . ' SET ' . $this->identifier($column) . ' = :value WHERE id = :id';
        if (in_array('updated_at', $this->columns($entity), true)) {
            $sql = 'UPDATE ' . $table . ' SET ' . $this->identifier($column) . ' = :value, updated_at = CURRENT_TIMESTAMP WHERE id = :id';
        }
        $parameters = [':value' => $value, ':id' => $id];
        if ($tenantCompanyId !== null && $this->hasColumn($entity, 'company_id')) {
            $sql .= (($definition['includeGlobal'] ?? false) ? ' AND (company_id = :tenant_company_id OR company_id IS NULL)' : ' AND company_id = :tenant_company_id');
            $parameters[':tenant_company_id'] = $tenantCompanyId;
        } elseif($tenantCompanyId!==null&&isset($definition['tenantParent'])) {
            [$parent,$foreignKey]=$definition['tenantParent'];$sql.=' AND EXISTS (SELECT 1 FROM '.$this->identifier($parent).' tenant_parent WHERE tenant_parent.id='.$table.'.'.$this->identifier($foreignKey).' AND tenant_parent.company_id=:tenant_company_id)';$parameters[':tenant_company_id']=$tenantCompanyId;
        }
        if($tenantCompanyId!==null&&$tenantUserId!==null&&isset($definition['tenantBranchParent'])){[$parent,$foreignKey]=$definition['tenantBranchParent'];$branchAccess='tenant_branch_parent.branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:tenant_user_id AND company_id=:tenant_company_id AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))';if($definition['includeCompanyWideBranch']??false)$branchAccess='(tenant_branch_parent.branch_id IS NULL OR '.$branchAccess.')';$sql.=' AND EXISTS(SELECT 1 FROM '.$this->identifier($parent).' tenant_branch_parent WHERE tenant_branch_parent.id='.$table.'.'.$this->identifier($foreignKey).' AND '.$branchAccess.')';$parameters[':tenant_user_id']=$tenantUserId;$parameters[':tenant_company_id']=$tenantCompanyId;}elseif($tenantCompanyId!==null&&$tenantUserId!==null&&$this->hasColumn($entity,'branch_id')){$branchAccess='branch_id IN(SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:tenant_user_id AND company_id=:tenant_company_id AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))';if($definition['includeCompanyWideBranch']??false)$branchAccess='(branch_id IS NULL OR '.$branchAccess.')';$sql.=' AND '.$branchAccess;$parameters[':tenant_user_id']=$tenantUserId;$parameters[':tenant_company_id']=$tenantCompanyId;}
        $statement = $this->connection->prepare($sql);
        $statement->execute($parameters);
    }

    public function count(string $entity, string $column, string $operator, string|int $value): int
    {
        $definition = $this->catalog->get($entity);
        if (!in_array($column, array_merge(array_keys($definition['fields'] ?? []), array_keys($definition['columns'] ?? [])), true)
            || !in_array($operator, ['=', '>=', '<=', 'IN'], true)) {
            throw new RuntimeException('Consulta de conteo no permitida.');
        }
        $table = $this->identifier((string) $definition['table']);
        if ($operator === 'IN') {
            $parts = explode('|', (string) $value);
            $params = array_fill(0, count($parts), '?');
            $statement = $this->connection->prepare('SELECT COUNT(*) FROM ' . $table . ' WHERE ' . $this->identifier($column) . ' IN (' . implode(',', $params) . ')');
            $statement->execute($parts);
        } else {
            $statement = $this->connection->prepare('SELECT COUNT(*) FROM ' . $table . ' WHERE ' . $this->identifier($column) . ' ' . $operator . ' :value');
            $statement->execute([':value' => $value]);
        }
        return (int) $statement->fetchColumn();
    }

    public function options(string $entity, array $context = []): array
    {
        $lookups = [
            'm1_companies'=>['tbl_16_m1_companies',"company_code || ' - ' || legal_name",'active_company'],
            'm1_branches'=>['tbl_16_m1_branches',"branch_code || ' - ' || branch_name",'company_id'],
            'm4_products'=>['tbl_16_m4_products',"sku || ' - ' || product_name",'company_id'],
            'm4_units_of_measure'=>['tbl_16_m4_units_of_measure',"unit_code || ' - ' || unit_name",null],
            'm4_warehouses'=>['tbl_16_m4_warehouses',"warehouse_code || ' - ' || warehouse_name",'company_id'],
            'm4_warehouse_locations'=>['tbl_16_m4_warehouse_locations',"location_code || ' - ' || COALESCE(location_name,'')",'warehouse_id'],
            'm5_users'=>['tbl_16_m5_users',"username || ' - ' || display_name",'company_id'],
            'm8_assets'=>['tbl_16_m8_assets',"asset_code || ' - ' || asset_name",'company_id'],
            'm8_maintenance_plans'=>['tbl_16_m8_maintenance_plans',"plan_code || ' - ' || plan_name",'company_id'],
            'm8_work_orders'=>['tbl_16_m8_work_orders',"work_order_number || ' - ' || status",'company_id'],
            'm9_hseq_checklist_templates'=>['tbl_16_m9_hseq_checklist_templates',"template_code || ' - ' || template_name",'company_id'],
            'm9_hseq_incidents'=>['tbl_16_m9_hseq_incidents',"incident_code || ' - ' || incident_type",'company_id'],
            'm10_cost_centers'=>['tbl_16_m10_cost_centers',"cost_center_code || ' - ' || cost_center_name",'company_id'],
            'm10_expense_categories'=>['tbl_16_m10_expense_categories',"category_code || ' - ' || category_name",'company_id'],
            'm10_financial_documents'=>['tbl_16_m10_financial_documents',"document_number || ' - ' || status",'company_id'],
            'm10_financial_document_lines'=>['tbl_16_m10_financial_document_lines',"description || ' - ' || amount_minor",'company_id'],
            'm11_suppliers'=>['tbl_16_m11_suppliers',"supplier_code || ' - ' || supplier_name",'company_id'],
            'm11_purchase_requests'=>['tbl_16_m11_purchase_requests',"request_number || ' - ' || status",'company_id'],
            'm11_purchase_orders'=>['tbl_16_m11_purchase_orders',"order_number || ' - ' || status",'company_id'],
            'm11_goods_receipts'=>['tbl_16_m11_goods_receipts',"receipt_number || ' - ' || status",'company_id'],
            'm12_customers'=>['tbl_16_m12_customers',"customer_code || ' - ' || display_name",'company_id'],
            'm12_sales'=>['tbl_16_m12_sales',"sale_number || ' - ' || status",'company_id'],
            'm12_sales_channels'=>['tbl_16_m12_sales_channels',"channel_code || ' - ' || channel_name",'company_id'],
            'm12_pos_terminals'=>['tbl_16_m12_pos_terminals',"terminal_code || ' - ' || terminal_name",'company_id'],
            'm13_iot_devices'=>['tbl_16_m13_iot_devices',"device_code || ' - ' || device_name",'company_id'],
            'm13_iot_sensors'=>['tbl_16_m13_iot_sensors',"sensor_code || ' - ' || measurement_code",'company_id'],
            'm14_documents'=>['tbl_16_m14_documents',"document_code || ' - ' || title",'company_id'],
            'm15_workflow_definitions'=>['tbl_16_m15_workflow_definitions',"workflow_code || ' - ' || workflow_name",'company_id'],
        ];
        if(!isset($lookups[$entity])&&preg_match('/^m(?:0?[1-9]|1[0-9]|20)_[a-z0-9_]+$/',$entity)===1){$table='tbl_16_'.$entity;$exists=$this->connection->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=:name");$exists->execute([':name'=>$table]);if($exists->fetchColumn()!==false){$cols=$this->connection->query('PRAGMA table_info('.$this->identifier($table).')')->fetchAll(PDO::FETCH_ASSOC);$names=array_column($cols,'name');$display=null;foreach(['code','name','title','number','display_name','username','description'] as $candidate){foreach($names as $name){if($name===$candidate||str_ends_with((string)$name,'_'.$candidate)){$display=(string)$name;break 2;}}}$display??='id';$scope=in_array('company_id',$names,true)?'company_id':null;$lookups[$entity]=[$table,'CAST('.$this->identifier($display).' AS TEXT)',$scope];}}
        if(!isset($lookups[$entity]))throw new ValidationException('La referencia seleccionada no está disponible.');
        [$table,$label,$scope]=$lookups[$entity];$keyColumn=$table==='tbl_16_m1_module_registry'?'module_code':'id';$sql='SELECT '.$this->identifier($keyColumn).' AS id, '.$label.' AS label FROM '.$table;$params=[];
        if($scope==='active_company'){$sql.=' WHERE id=:company';if(!isset($context['company_id']))throw new ValidationException('Se requiere el tenant para consultar referencias.');$params[':company']=(int)$context['company_id'];}
        elseif($scope==='company_id'){$nullableCompany=false;$meta=$this->connection->query('PRAGMA table_info('.$this->identifier($table).')')->fetchAll(PDO::FETCH_ASSOC);foreach($meta as $column){if($column['name']==='company_id'){$nullableCompany=(int)$column['notnull']===0;break;}}$sql.=$nullableCompany?' WHERE (company_id=:company OR company_id IS NULL)':' WHERE company_id=:company';if(!isset($context['company_id']))throw new ValidationException('Se requiere el tenant para consultar referencias.');$params[':company']=(int)$context['company_id'];if($entity==='m1_branches'&&isset($context['user_id'])){$sql.=' AND id IN (SELECT branch_id FROM rel_16_m5_user_branch_access WHERE user_id=:user AND company_id=:company AND (valid_until IS NULL OR valid_until>CURRENT_TIMESTAMP))';$params[':user']=(int)$context['user_id'];}}
        elseif($scope==='warehouse_id'){$sql.=' WHERE warehouse_id IN (SELECT id FROM tbl_16_m4_warehouses WHERE company_id=:company)';if(!isset($context['company_id']))throw new ValidationException('Se requiere el tenant para consultar referencias.');$params[':company']=(int)$context['company_id'];}
        $statement=$this->connection->prepare($sql.' ORDER BY label LIMIT 500');$statement->execute($params);return $statement->fetchAll();
    }

    public function columns(string $entity): array
    {
        $definition = $this->catalog->get($entity);
        return array_values(array_unique(array_merge(array_keys($definition['fields'] ?? []), array_keys($definition['columns'] ?? []), ['id', 'updated_at'])));
    }

    private function executeValues(PDOStatement $statement, array $values): void
    {
        foreach ($values as $key => $value) {
            $statement->bindValue(':' . $key, $value, is_int($value) ? PDO::PARAM_INT : ($value === null ? PDO::PARAM_NULL : PDO::PARAM_STR));
        }
        $statement->execute();
    }

    private function hasColumn(string $entity, string $column): bool
    {
        $table = $this->identifier((string) $this->catalog->get($entity)['table']);
        $statement = $this->connection->prepare('PRAGMA table_info(' . $table . ')');
        $statement->execute();
        foreach ($statement->fetchAll() as $row) {
            if (($row['name'] ?? null) === $column) {
                return true;
            }
        }
        return false;
    }

    private function identifier(string $name): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
            throw new RuntimeException('Identificador SQL no permitido.');
        }
        return $name;
    }

    private function order(string $order): string
    {
        $parts = [];
        foreach (explode(',', $order) as $part) {
            if (preg_match('/^\s*([A-Za-z_][A-Za-z0-9_]*)(?:\s+(ASC|DESC))?\s*$/i', $part, $matches) !== 1) {
                throw new RuntimeException('Orden SQL no permitido.');
            }
            $parts[] = $matches[1] . ' ' . strtoupper($matches[2] ?? 'ASC');
        }
        return implode(', ', $parts);
    }
}
