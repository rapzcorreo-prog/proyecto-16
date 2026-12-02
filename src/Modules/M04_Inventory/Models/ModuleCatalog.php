<?php
declare(strict_types=1);

namespace App\Modules\M04_Inventory\Models;

use App\Core\Support\EntityCatalog;

final class ModuleCatalog
{
    public static function navigationGroups(): array
    {
        return [
            'catalog' => ['title' => 'Catálogo', 'defaultEntity' => 'products', 'entities' => ['products', 'product_categories', 'units_of_measure'], 'relatedEntities' => ['product_barcodes']],
            'warehouses' => ['title' => 'Almacenes', 'defaultEntity' => 'warehouses', 'entities' => ['warehouses'], 'relatedEntities' => ['warehouse_locations']],
            'prices' => ['title' => 'Precios', 'defaultEntity' => 'price_lists', 'entities' => ['price_lists'], 'relatedEntities' => ['product_prices']],
            'stock' => ['title' => 'Existencias', 'defaultEntity' => 'inventory_balances', 'entities' => ['inventory_balances']],
            'movements' => ['title' => 'Movimientos', 'defaultEntity' => 'inventory_documents', 'entities' => ['inventory_documents', 'inventory_movements'], 'relatedEntities' => ['inventory_document_lines', 'inventory_lots']],
            'counts' => ['title' => 'Conteos', 'defaultEntity' => 'inventory_count_sessions', 'entities' => ['inventory_count_sessions'], 'relatedEntities' => ['inventory_count_lines']],
        ];
    }

    public static function load(): EntityCatalog
    {
        $entity = static function (string $table, string $title, array $fields, array $columns, array $search = [], array $filters = [], bool $readOnly = false, ?array $archive = null, array $metadata = []): array {
            return array_filter([
                'table' => $table, 'title' => $title, 'fields' => $fields, 'columns' => $columns,
                'search' => $search, 'filters' => $filters, 'readOnly' => $readOnly, 'archive' => $archive,
            ] + $metadata, static fn (mixed $value): bool => $value !== null);
        };
        return new EntityCatalog([
            'product_categories' => $entity('tbl_16_m4_product_categories','Categorías',[
                'company_id'=>['Empresa','ref:companies',true], 'parent_category_id'=>['Categoría superior','ref:product_categories',false],
                'category_code'=>['Código','text',true], 'category_name'=>['Nombre','text',true], 'description'=>['Descripción de la categoría','text',false], 'status'=>['Estado','enum:ACTIVE|INACTIVE',true,'ACTIVE'],
            ],['company_id'=>'Empresa','category_code'=>'Código','category_name'=>'Categoría','parent_category_id'=>'Superior','status'=>'Estado'],['category_code','category_name','description'],['status'=>['ACTIVE','INACTIVE']],false,['status','INACTIVE'],[
                'createLabel'=>'Nueva categoría',
                'hiddenFields'=>['company_id','category_code','parent_category_id'],
                'hiddenDetailFields'=>['company_id'],
                'advancedFields'=>['status'],
                'fieldHelp'=>['description'=>'Indica brevemente qué productos pertenecen a esta categoría.','category_code'=>'Se genera automáticamente.'],
            ]),
            'units_of_measure' => $entity('tbl_16_m4_units_of_measure','Unidades de medida',[
                'unit_code'=>['Código','text',true], 'unit_name'=>['Nombre','text',true], 'symbol'=>['Símbolo','text',true], 'dimension_code'=>['Dimensión','text',true], 'decimal_places'=>['Decimales','integer',true,'3'], 'is_active'=>['Activa','bool',true,'1'],
            ],['unit_code'=>'Código','unit_name'=>'Unidad','symbol'=>'Símbolo','dimension_code'=>'Dimensión','is_active'=>'Activa'],['unit_code','unit_name','symbol'],['is_active'=>['0','1']],false,['is_active',0],[
                'createLabel'=>'Nueva unidad',
                'hiddenFields'=>['unit_code'],
                'advancedFields'=>['decimal_places','is_active'],
                'fieldHelp'=>['unit_code'=>'Se genera automáticamente.','dimension_code'=>'Permite agrupar unidades compatibles.'],
            ]),
            'products' => $entity('tbl_16_m4_products','Productos',[
                'company_id'=>['Empresa','ref:companies',true], 'category_id'=>['Categoría','ref:product_categories',false], 'sku'=>['SKU','text',true], 'product_name'=>['Nombre','text',true], 'base_unit_id'=>['Unidad base','ref:units_of_measure',true], 'tracks_lot'=>['Controla lotes','bool',true,'0'], 'description'=>['Descripción','text',false], 'status'=>['Estado','enum:ACTIVE|INACTIVE',true,'ACTIVE'],
            ],['company_id'=>'Empresa','sku'=>'SKU','product_name'=>'Producto','category_id'=>'Categoría','base_unit_id'=>'Unidad','tracks_lot'=>'Lotes','status'=>'Estado'],['sku','product_name','description'],['status'=>['ACTIVE','INACTIVE']],false,['status','INACTIVE'],[
                'createLabel'=>'Nuevo producto',
                'hiddenFields'=>['company_id'],
                'hiddenDetailFields'=>['company_id'],
                'advancedFields'=>['description','status'],
                'fieldHelp'=>['sku'=>'Identificador comercial del producto.','base_unit_id'=>'Las líneas de inventario usan esta unidad; no hay conversiones configuradas.','tracks_lot'=>'Actívelo si cada recepción y conteo debe identificar el lote.'],
                'relatedViews'=>[['entity'=>'product_barcodes','filter'=>'id','label'=>'Administrar códigos de barras','filterColumn'=>'product_id'],['entity'=>'inventory_lots','filter'=>'id','label'=>'Consultar lotes','filterColumn'=>'product_id'],['entity'=>'inventory_movements','filter'=>'id','label'=>'Consultar Kardex','filterColumn'=>'product_id']],
            ]),
            'product_barcodes' => $entity('tbl_16_m4_product_barcodes','Códigos de barras',[
                'product_id'=>['Producto','ref:products',true], 'company_id'=>['Empresa','ref:companies',true], 'barcode'=>['Código','text',true], 'barcode_type'=>['Tipo','text',true,'EAN13'], 'presentation_label'=>['Presentación','text',false], 'quantity_in_base_unit'=>['Cantidad en unidad base','decimal',true,'1'], 'is_primary'=>['Principal','bool',true,'0'],
            ],['barcode'=>'Código','product_id'=>'Producto','barcode_type'=>'Tipo','quantity_in_base_unit'=>'Unidades base','is_primary'=>'Principal'],['barcode','presentation_label'],[],false,null,[
                'createLabel'=>'Nuevo código de barras',
                'hiddenFields'=>['company_id'],
                'advancedFields'=>['barcode_type','presentation_label','quantity_in_base_unit','is_primary'],
                'fieldHelp'=>['product_id'=>'El código queda vinculado al producto seleccionado.'],
                'parentFilter'=>'product_id',
                'referenceFilters'=>['product_id'=>['products','Producto']],
            ]),
            'warehouses' => $entity('tbl_16_m4_warehouses','Almacenes',[
                'company_id'=>['Empresa','ref:companies',true], 'branch_id'=>['Sucursal','ref:branches',true], 'warehouse_code'=>['Código','text',true], 'warehouse_name'=>['Nombre','text',true], 'warehouse_type'=>['Tipo','enum:STORE|DISTRIBUTION|TRANSIT|OTHER',true,'STORE'], 'status'=>['Estado','enum:ACTIVE|INACTIVE',true,'ACTIVE'],
            ],['company_id'=>'Empresa','branch_id'=>'Sucursal','warehouse_code'=>'Código','warehouse_name'=>'Almacén','warehouse_type'=>'Tipo','status'=>'Estado'],['warehouse_code','warehouse_name'],['status'=>['ACTIVE','INACTIVE']],false,['status','INACTIVE'],[
                'createLabel'=>'Nuevo almacén',
                'hiddenFields'=>['company_id','warehouse_code'],
                'hiddenDetailFields'=>['company_id'],
                'advancedFields'=>['warehouse_type','status'],
                'fieldHelp'=>['warehouse_code'=>'Se genera automáticamente.','branch_id'=>'El almacén pertenece a una sola sucursal.'],
                'relatedViews'=>[['entity'=>'warehouse_locations','filter'=>'id','label'=>'Administrar ubicaciones','filterColumn'=>'warehouse_id']],
            ]),
            'warehouse_locations' => $entity('tbl_16_m4_warehouse_locations','Ubicaciones',[
                'warehouse_id'=>['Almacén','ref:warehouses',true], 'location_code'=>['Código','text',true], 'location_name'=>['Nombre','text',false], 'parent_location_id'=>['Ubicación superior','ref:warehouse_locations',false], 'location_type'=>['Tipo','text',true,'BIN'], 'is_pickable'=>['Preparación permitida','bool',true,'1'], 'status'=>['Estado','enum:ACTIVE|INACTIVE',true,'ACTIVE'],
            ],['warehouse_id'=>'Almacén','parent_location_id'=>'Superior','location_code'=>'Código','location_name'=>'Ubicación','location_type'=>'Tipo','is_pickable'=>'Preparación','status'=>'Estado'],['location_code','location_name'],['status'=>['ACTIVE','INACTIVE']],false,['status','INACTIVE'],[
                'createLabel'=>'Nueva ubicación',
                'hiddenFields'=>['location_code'],
                'advancedFields'=>['parent_location_id','location_type','is_pickable','status'],
                'fieldHelp'=>['location_code'=>'Se genera automáticamente dentro del almacén seleccionado.','parent_location_id'=>'Opcional: la ubicación superior debe ser del mismo almacén.'],
                'parentFilter'=>'warehouse_id',
                'tenantParent'=>['tbl_16_m4_warehouses','warehouse_id'],
                'referenceFilters'=>['warehouse_id'=>['warehouses','Almacén']],
            ]),
            'price_lists' => $entity('tbl_16_m4_price_lists','Listas de precios',[
                'company_id'=>['Empresa','ref:companies',true], 'price_list_code'=>['Código','text',true], 'price_list_name'=>['Nombre','text',true], 'currency_code'=>['Moneda','text',true,'PEN'], 'valid_from'=>['Vigente desde','date',true], 'channel_code'=>['Canal','text',false], 'valid_to'=>['Vigente hasta','date',false], 'status'=>['Estado','enum:ACTIVE|INACTIVE',true,'ACTIVE'],
            ],['company_id'=>'Empresa','price_list_code'=>'Código','price_list_name'=>'Lista','currency_code'=>'Moneda','valid_from'=>'Desde','valid_to'=>'Hasta','status'=>'Estado'],['price_list_code','price_list_name'],['status'=>['ACTIVE','INACTIVE']],false,['status','INACTIVE'],[
                'createLabel'=>'Nueva lista de precios',
                'hiddenFields'=>['company_id','price_list_code'],
                'hiddenDetailFields'=>['company_id'],
                'advancedFields'=>['channel_code','valid_to','status'],
                'fieldHelp'=>['price_list_code'=>'Se genera automáticamente.','valid_from'=>'La fecha inicial es obligatoria.'],
                'relatedViews'=>[['entity'=>'product_prices','filter'=>'id','label'=>'Administrar precios por producto','filterColumn'=>'price_list_id']],
            ]),
            'product_prices' => $entity('tbl_16_m4_product_prices','Precios por producto',[
                'price_list_id'=>['Lista','ref:price_lists',true], 'product_id'=>['Producto','ref:products',true], 'company_id'=>['Empresa','ref:companies',true], 'amount_minor'=>['Importe en céntimos','integer',true], 'valid_from'=>['Vigente desde','date',true], 'valid_to'=>['Vigente hasta','date',false],
            ],['company_id'=>'Empresa','price_list_id'=>'Lista','product_id'=>'Producto','amount_minor'=>'Importe (céntimos)','valid_from'=>'Desde','valid_to'=>'Hasta'],[],[],false,null,[
                'createLabel'=>'Agregar precio de producto',
                'hiddenFields'=>['company_id'],
                'hiddenDetailFields'=>['company_id'],
                'advancedFields'=>['valid_to'],
                'fieldHelp'=>['price_list_id'=>'Solo se ofrecen listas de precios de la empresa activa.','product_id'=>'Solo se ofrecen productos de la empresa activa.'],
                'parentFilter'=>'price_list_id',
                'referenceFilters'=>['price_list_id'=>['price_lists','Lista'],'product_id'=>['products','Producto']],
            ]),
            'inventory_balances' => $entity('tbl_16_m4_inventory_balances','Existencias',[],['company_id'=>'Empresa','product_id'=>'Producto','warehouse_id'=>'Almacén','warehouse_location_id'=>'Ubicación','lot_id'=>'Lote','quantity_on_hand'=>'Disponible','updated_at'=>'Actualizado'],[],[],true,null,['referenceFilters'=>['product_id'=>['products','Producto'],'warehouse_id'=>['warehouses','Almacén'],'warehouse_location_id'=>['warehouse_locations','Ubicación']]]),
            'inventory_documents' => $entity('tbl_16_m4_inventory_documents','Documentos de inventario',[
                'company_id'=>['Empresa','ref:companies',true], 'branch_id'=>['Sucursal','ref:branches',true], 'document_type'=>['Operación','enum:RECEIPT|ISSUE|TRANSFER|ADJUSTMENT_IN|ADJUSTMENT_OUT',true], 'document_number'=>['Número','text',true], 'document_date'=>['Fecha','date',true], 'source_warehouse_id'=>['Almacén origen','ref:warehouses',false], 'destination_warehouse_id'=>['Almacén destino','ref:warehouses',false], 'external_reference'=>['Referencia externa','text',false], 'notes'=>['Notas','text',false],
            ],['company_id'=>'Empresa','branch_id'=>'Sucursal','document_type'=>'Operación','document_number'=>'Número','document_date'=>'Fecha','source_warehouse_id'=>'Origen','destination_warehouse_id'=>'Destino','status'=>'Estado','posted_at'=>'Contabilizado'],['document_number','external_reference','notes'],['status'=>['DRAFT','POSTED','CANCELLED']],false,null,[
                'createLabel'=>'Nuevo documento de inventario',
                'hiddenFields'=>['company_id','document_number'],
                'hiddenDetailFields'=>['company_id'],
                'advancedFields'=>['external_reference','notes'],
                'fieldHelp'=>['document_number'=>'Se genera automáticamente.','source_warehouse_id'=>'Obligatorio para salidas y transferencias.','destination_warehouse_id'=>'Obligatorio para recepciones y transferencias.'],
                'relatedViews'=>[['entity'=>'inventory_document_lines','filter'=>'id','label'=>'Administrar líneas del documento','filterColumn'=>'document_id']],
            ]),
            'inventory_document_lines' => $entity('tbl_16_m4_inventory_document_lines','Líneas de inventario',[
                'document_id'=>['Documento','ref:inventory_documents',true], 'company_id'=>['Empresa','ref:companies',true], 'line_number'=>['Línea','integer',true], 'product_id'=>['Producto','ref:products',true], 'unit_id'=>['Unidad','ref:units_of_measure',true], 'quantity'=>['Cantidad','decimal',true], 'unit_cost_minor'=>['Costo unitario en céntimos','integer',false], 'lot_id'=>['Lote','ref:inventory_lots',false], 'notes'=>['Notas','text',false],
            ],['document_id'=>'Documento','line_number'=>'Línea','product_id'=>'Producto','unit_id'=>'Unidad','quantity'=>'Cantidad','lot_id'=>'Lote'],['notes'],[],false,null,[
                'createLabel'=>'Agregar línea al documento',
                'hiddenFields'=>['company_id','line_number','unit_id'],
                'hiddenDetailFields'=>['company_id'],
                'advancedFields'=>['unit_cost_minor','lot_id','notes','new_lot_code'],
                'fieldHelp'=>['line_number'=>'Se asigna automáticamente.','unit_id'=>'Se toma de la unidad base del producto.','lot_id'=>'Necesario para productos con control de lotes.'],
                'parentFilter'=>'document_id',
                'referenceFilters'=>['document_id'=>['inventory_documents','Documento']],
                'relatedViews'=>[['entity'=>'inventory_lots','filter'=>'product_id','label'=>'Consultar lotes del producto']],
            ]),
            'inventory_movements' => $entity('tbl_16_m4_inventory_movements','Kardex',[],['occurred_at'=>'Fecha','company_id'=>'Empresa','document_id'=>'Documento','document_line_id'=>'Línea','movement_type'=>'Movimiento','product_id'=>'Producto','warehouse_id'=>'Almacén','warehouse_location_id'=>'Ubicación','lot_id'=>'Lote','quantity_delta'=>'Variación','performed_by_user_id'=>'Operador'],['movement_type'],[],true,null,['referenceFilters'=>['product_id'=>['products','Producto'],'warehouse_id'=>['warehouses','Almacén']],'relatedViews'=>[['entity'=>'inventory_lots','filter'=>'product_id','label'=>'Consultar lotes del producto']]]),
            'inventory_lots' => $entity('tbl_16_m4_inventory_lots','Lotes',[
                'product_id'=>['Producto','ref:products',true], 'company_id'=>['Empresa','ref:companies',true], 'warehouse_id'=>['Almacén','ref:warehouses',false], 'lot_code'=>['Código de lote','text',true], 'manufactured_at'=>['Fabricado el','text',false], 'expires_at'=>['Vence el','text',false], 'status'=>['Estado','enum:ACTIVE|EXPIRED|BLOCKED',true,'ACTIVE'],
            ],['company_id'=>'Empresa','product_id'=>'Producto','warehouse_id'=>'Almacén','lot_code'=>'Lote','manufactured_at'=>'Fabricación','expires_at'=>'Vencimiento','status'=>'Estado'],['lot_code'],['status'=>['ACTIVE','EXPIRED','BLOCKED']],true,null,['hiddenFields'=>['company_id'],'parentFilter'=>'product_id','referenceFilters'=>['product_id'=>['products','Producto']]]),
            'inventory_count_sessions' => $entity('tbl_16_m4_inventory_count_sessions','Sesiones de conteo',[
                'company_id'=>['Empresa','ref:companies',true], 'warehouse_id'=>['Almacén','ref:warehouses',true], 'session_code'=>['Código','text',true], 'notes'=>['Notas','text',false],
            ],['company_id'=>'Empresa','warehouse_id'=>'Almacén','session_code'=>'Código','status'=>'Estado','started_at'=>'Inicio','completed_at'=>'Cierre','created_by_user_id'=>'Responsable'],['session_code','notes'],['status'=>['PLANNED','IN_PROGRESS','RECONCILED','CANCELLED']],false,null,[
                'createLabel'=>'Nueva sesión de conteo',
                'hiddenFields'=>['company_id','session_code'],
                'hiddenDetailFields'=>['company_id'],
                'advancedFields'=>['notes'],
                'fieldHelp'=>['session_code'=>'Se genera automáticamente.','warehouse_id'=>'El conteo queda vinculado a un solo almacén.'],
                'relatedViews'=>[['entity'=>'inventory_count_lines','filter'=>'id','label'=>'Administrar líneas del conteo','filterColumn'=>'count_session_id']],
            ]),
            'inventory_count_lines' => $entity('tbl_16_m4_inventory_count_lines','Líneas de conteo',[
                'count_session_id'=>['Sesión','ref:inventory_count_sessions',true], 'product_id'=>['Producto','ref:products',true], 'company_id'=>['Empresa','ref:companies',true], 'lot_id'=>['Lote','ref:inventory_lots',false], 'counted_quantity'=>['Contado','decimal',false], 'warehouse_location_id'=>['Ubicación','ref:warehouse_locations',false], 'expected_quantity'=>['Esperado','decimal',true,'0'], 'notes'=>['Notas','text',false],
            ],['count_session_id'=>'Sesión','product_id'=>'Producto','warehouse_location_id'=>'Ubicación','lot_id'=>'Lote','expected_quantity'=>'Esperado','counted_quantity'=>'Contado','counted_at'=>'Contado el'],['notes'],[],false,null,[
                'createLabel'=>'Agregar producto al conteo',
                'hiddenFields'=>['company_id','expected_quantity'],
                'hiddenDetailFields'=>['company_id'],
                'advancedFields'=>['warehouse_location_id','notes'],
                'fieldHelp'=>['count_session_id'=>'Solo admite sesiones de conteo en curso.','lot_id'=>'Obligatorio si el producto controla lotes.','expected_quantity'=>'Se calcula con las existencias del almacén de la sesión.'],
                'parentFilter'=>'count_session_id',
                'referenceFilters'=>['count_session_id'=>['inventory_count_sessions','Sesión']],
            ]),
        ]);
    }
}
