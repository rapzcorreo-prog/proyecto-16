<?php
declare(strict_types=1);
namespace App\Modules\M12_CRM_Sales\Models;
use App\Core\Support\EntityCatalog;
final class ModuleCatalog
{
    public static function navigationGroups(): array
    {
        return [
            'customers' => [
                'title' => 'Clientes',
                'defaultEntity' => 'm12_customers',
                'entities' => ['m12_customers', 'm12_customer_addresses', 'm12_customer_interactions', 'm12_customer_claims'],
            ],
            'sales' => [
                'title' => 'Ventas',
                'defaultEntity' => 'm12_sales',
                'entities' => ['m12_sales', 'm12_sale_lines', 'm12_sale_payments', 'm12_sales_returns', 'm12_sales_return_lines'],
            ],
            'point_of_sale' => [
                'title' => 'Punto de venta',
                'defaultEntity' => 'm12_pos_terminals',
                'entities' => ['m12_pos_terminals', 'm12_sales_channels'],
            ],
            'cash' => [
                'title' => 'Caja',
                'defaultEntity' => 'm12_cash_register_sessions',
                'entities' => ['m12_cash_register_sessions', 'm12_cash_register_movements'],
            ],
        ];
    }

    public static function load(): EntityCatalog
    {
        return EntityCatalog::fromFile(__DIR__ . DIRECTORY_SEPARATOR . 'EntityCatalog.json');
    }
}
