<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Store extends Model
{
    protected $fillable = [
        'organization_id',
        'name',
        'domain',
        'platform',
        'status',
        'is_master',
        'last_synced_at',
        'default_ship_from_address_id',
        'shipping_settings',
        'safety_stock',
        'allocation_percent',
        'allocation_units',
        'orders_in',
        'stock_out',
        'prices_out',
        'market',
        'channel_warehouse',
        'price_list_id',
    ];

    protected $casts = [
        'is_master' => 'boolean',
        'last_synced_at' => 'datetime',
        'shipping_settings' => 'array',
        'safety_stock' => 'integer',
        'orders_in' => 'boolean',
        'stock_out' => 'boolean',
        'prices_out' => 'boolean',
    ];

    /** Warehouses whose stock this store sells. None chosen means the whole stock. */
    public function warehouses(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Warehouse::class, 'store_warehouse');
    }

    public function priceList(): BelongsTo
    {
        return $this->belongsTo(PriceList::class);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function integration(): HasOne
    {
        return $this->hasOne(Integration::class);
    }

    public function defaultShipFromAddress(): BelongsTo
    {
        return $this->belongsTo(OrderAddress::class, 'default_ship_from_address_id');
    }

    public function shipments(): HasMany
    {
        return $this->hasMany(Shipment::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }
}
