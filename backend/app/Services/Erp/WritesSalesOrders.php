<?php

namespace App\Services\Erp;

use App\Models\Order;
use App\Models\Store;

/**
 * An ERP Hubby writes channel sales into, so its stock goes down and its team carries on
 * (delivery, invoice) there. Odoo is the first; others implement the same two calls.
 */
interface WritesSalesOrders
{
    /**
     * Create and confirm a sale order for a channel order, or find the one already made for it.
     *
     * @param  array<int, array{erp_product_id: string, quantity: int, price: float, name: string}>  $lines
     * @param  string|null  $warehouseId  the ERP's own id of the warehouse it ships from, or null for its default
     * @return string the ERP's reference for the sale order
     */
    public function writeSaleOrder(Store $erp, Order $order, string $customerName, array $lines, ?string $warehouseId = null): string;

    /** Cancel a sale order written earlier (the channel cancelled the order). */
    public function cancelSaleOrder(Store $erp, string $reference): void;
}
