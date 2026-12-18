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
        'erp_warehouse_id',
        'prices_include_vat',
        'new_products',
        'products_compare',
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
        'prices_include_vat' => 'boolean',
    ];

    public const NEW_PRODUCTS_MODES = ['off', 'review', 'auto'];

    public const PRODUCTS_COMPARE = ['daily', 'manual'];

    /** Seconds before "Compare now" may run again for the same store. */
    public const COMPARE_THROTTLE = 600;

    /**
     * What happens to a product this store has and Hubby does not. Beside an ERP master the
     * merchant reviews it by default; a store that is the source of products creates it.
     */
    public function newProductsMode(): string
    {
        if ($this->new_products !== null) {
            return $this->new_products;
        }

        return ! $this->is_master && $this->hasErpMaster() ? 'review' : 'auto';
    }

    /** Another store of this organization (an ERP) owns names, prices and stock. */
    public function hasErpMaster(): bool
    {
        return ! $this->is_master && self::where('organization_id', $this->organization_id)->where('is_master', true)->exists();
    }

    /** Products chosen for this store, or taken out of a chosen category (excluded). */
    public function pushVariants(): BelongsToMany
    {
        return $this->belongsToMany(ProductVariant::class, 'store_push_items')->withPivot('excluded')->withTimestamps();
    }

    /** Whole categories chosen for this store. */
    public function pushCategories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'store_push_categories')->withTimestamps();
    }

    /** Variant ids this store is sent, worked out once per loaded store. */
    private ?array $pushSet = null;

    /**
     * The variants Hubby sends stock and prices to on this store, or null for every variant.
     * A variant is sent when it was chosen itself or its product's category (or a category
     * above it) was chosen, unless it was taken out.
     *
     * @return array<int, true>|null variant id => true
     */
    public function pushVariantIds(): ?array
    {
        if ($this->is_master || $this->push_scope !== self::PUSH_SELECTED) {
            return null;
        }
        if ($this->pushSet !== null) {
            return $this->pushSet;
        }

        $categoryIds = $this->pushCategories()->pluck('categories.id')->all();
        if ($categoryIds !== []) {
            // Add every category under a chosen one.
            $children = Category::where('organization_id', $this->organization_id)->whereNotNull('parent_id')
                ->pluck('parent_id', 'id')->groupBy(fn ($parent) => $parent, preserveKeys: true)
                ->map(fn ($group) => array_keys($group->all()));
            for ($i = 0; $i < count($categoryIds); $i++) {
                foreach ($children[$categoryIds[$i]] ?? [] as $child) {
                    if (! in_array($child, $categoryIds, true)) {
                        $categoryIds[] = $child;
                    }
                }
            }
        }

        $rows = $this->pushVariants()->get(['product_variants.id']);
        $excluded = $rows->filter(fn ($v) => $v->pivot->excluded)->pluck('id')->flip();
        $ids = $rows->reject(fn ($v) => $v->pivot->excluded)->pluck('id')->all();
        if ($categoryIds !== []) {
            $ids = array_merge($ids, ProductVariant::whereHas('product', fn ($q) => $q
                ->where('organization_id', $this->organization_id)->whereIn('category_id', $categoryIds))->pluck('id')->all());
        }

        return $this->pushSet = collect($ids)->reject(fn ($id) => isset($excluded[$id]))->flip()->map(fn () => true)->all();
    }

    /**
     * Whether Hubby may send this variant's stock or price to this store. The master store is
     * where stock comes from, so it is never held back here.
     */
    public function pushes(ProductVariant $variant): bool
    {
        $ids = $this->pushVariantIds();

        return $ids === null || isset($ids[$variant->id]);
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
