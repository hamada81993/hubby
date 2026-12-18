<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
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
        'market',
        'channel_warehouse',
        'price_list_id',
        'push_scope',
    ];

    /** Hubby sends stock and prices for every product, or only for those chosen for this store. */
    public const PUSH_ALL = 'all';

    public const PUSH_SELECTED = 'selected';

    /** A new store sends nothing until products are chosen for it (matches the column default). */
    protected $attributes = [
        'push_scope' => self::PUSH_SELECTED,
    ];

    protected $casts = [
        'is_master' => 'boolean',
        'last_synced_at' => 'datetime',
        'shipping_settings' => 'array',
        'safety_stock' => 'integer',
    ];

    /** Products chosen to be sent to this store when push_scope is "selected". */
    public function pushVariants(): BelongsToMany
    {
        return $this->belongsToMany(ProductVariant::class, 'store_push_items')->withTimestamps();
    }

    /**
     * Whether Hubby may send this variant's stock or price to this store. The master store is
     * where stock comes from, so it is never held back here.
     */
    public function pushes(ProductVariant $variant): bool
    {
        if ($this->is_master || $this->push_scope !== self::PUSH_SELECTED) {
            return true;
        }

        return $this->pushVariants()->where('product_variants.id', $variant->id)->exists();
    }

    /** Warehouses whose stock this store sells. None chosen means the whole stock. */
    public function warehouses(): BelongsToMany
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
