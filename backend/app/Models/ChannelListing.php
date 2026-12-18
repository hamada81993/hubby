<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A product a store has that Hubby did not, and what the merchant decided about it. */
class ChannelListing extends Model
{
    protected $fillable = [
        'organization_id', 'store_id', 'external_id', 'sku', 'name', 'price', 'stock', 'image_url',
        'status', 'product_variant_id', 'erp_error', 'seen_at',
    ];

    protected $casts = [
        'price' => 'float',
        'stock' => 'integer',
        'seen_at' => 'datetime',
    ];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function productVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class);
    }
}
