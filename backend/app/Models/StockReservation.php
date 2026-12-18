<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Units a channel sale holds until the ERP's stock reflects it. */
class StockReservation extends Model
{
    protected $fillable = ['organization_id', 'product_variant_id', 'order_id', 'quantity', 'erp_confirmed_at', 'released_at'];

    protected $casts = [
        'erp_confirmed_at' => 'datetime',
        'released_at' => 'datetime',
    ];

    public function productVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
