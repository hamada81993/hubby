<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    protected $fillable = [
        'organization_id',
        'name',
        'sku',
        'price',
        'description',
        'stock',
        'image_url',
        'status',
        'category_id',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }

    public function platformProducts()
    {
        return $this->hasManyThrough(PlatformProduct::class, ProductVariant::class);
    }

    /**
     * Load, for each product, the stores it is listed on, as a `stores` relation.
     *
     * The path is product → its variants → their listings (platform_products) → the store, and
     * only stores of the product's own organization count. Eloquent has no relation for a
     * two-step path like this, so it is loaded here instead of with ->with('stores').
     *
     * @param  iterable<Product>  $products
     */
    public static function loadStores(iterable $products): void
    {
        $products = collect($products instanceof \Illuminate\Contracts\Pagination\Paginator ? $products->items() : $products);
        if ($products->isEmpty()) {
            return;
        }

        $rows = PlatformProduct::query()
            ->join('product_variants', 'product_variants.id', '=', 'platform_products.product_variant_id')
            ->join('stores', 'stores.id', '=', 'platform_products.store_id')
            ->whereIn('product_variants.product_id', $products->pluck('id'))
            // The listing, the variant and the store must all belong to the same organization.
            ->whereColumn('stores.organization_id', 'product_variants.organization_id')
            ->get(['product_variants.product_id', 'platform_products.store_id'])
            ->groupBy('product_id');

        $stores = Store::whereIn('id', $rows->flatten(1)->pluck('store_id')->unique())->get()->keyBy('id');

        foreach ($products as $product) {
            $product->setRelation('stores', ($rows[$product->id] ?? collect())
                ->pluck('store_id')->unique()
                ->map(fn ($id) => $stores[$id] ?? null)
                ->filter(fn ($store) => $store && (int) $store->organization_id === (int) $product->organization_id)
                ->values());
        }
    }
}
