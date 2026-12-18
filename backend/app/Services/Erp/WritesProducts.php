<?php

namespace App\Services\Erp;

use App\Models\Store;

/** An ERP Hubby can add a product to (one a sales channel had and the ERP did not). */
interface WritesProducts
{
    /**
     * Create the product, or find it by its code when it is already there, so a retry never
     * makes it twice.
     *
     * @return string the ERP's id for the sellable product (the variant)
     */
    public function createProduct(Store $erp, string $sku, string $name, float $price): string;
}
