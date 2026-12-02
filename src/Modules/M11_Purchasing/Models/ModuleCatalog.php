<?php
declare(strict_types=1);
namespace App\Modules\M11_Purchasing\Models;
use App\Core\Support\EntityCatalog;
final class ModuleCatalog
{
    public static function load():EntityCatalog
    {
        return EntityCatalog::fromFile(__DIR__.DIRECTORY_SEPARATOR.'EntityCatalog.json');
    }

    public static function navigationGroups():array
    {
        return [
            'suppliers'=>['title'=>'Proveedores','defaultEntity'=>'m11_suppliers','entities'=>['m11_suppliers','m11_supplier_contacts'],'relatedEntities'=>['m11_supplier_products']],
            'requests'=>['title'=>'Solicitudes','defaultEntity'=>'m11_purchase_requests','entities'=>['m11_purchase_requests'],'relatedEntities'=>['m11_purchase_request_lines']],
            'orders'=>['title'=>'Órdenes','defaultEntity'=>'m11_purchase_orders','entities'=>['m11_purchase_orders'],'relatedEntities'=>['m11_purchase_order_lines']],
            'receipts'=>['title'=>'Recepciones','defaultEntity'=>'m11_goods_receipts','entities'=>['m11_goods_receipts'],'relatedEntities'=>['m11_goods_receipt_lines']],
        ];
    }
}
