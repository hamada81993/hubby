<?php

namespace App\Http\Controllers;

use App\Http\Middleware\EnsureCostAccess;
use App\Jobs\SyncProductsJob;
use App\Models\Organization;
use App\Models\PlatformProduct;
use App\Models\Product;
use App\Models\ProductCost;
use App\Models\ProductVariant;
use App\Models\Store;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class ProductController extends Controller
{
    /** Below this many units a product counts as running low, as the table colours it. */
    public const LOW_STOCK = 15;

    /** SKUs Hubby makes up when a platform sends none (see SyncProductsJob::mapProductData). */
    private const MADE_UP_SKU = ['ODOO-%', 'SHP-%', 'SAL-%', 'TRD-%'];

    public function index(Request $request)
    {
        $request->validate([
            'filter' => 'nullable|in:out_of_stock,low_stock,no_price,no_sku,unlinked',
            'per_page' => 'nullable|integer|min:1|max:200',
            'sort' => 'nullable|in:sku,name,price,stock',
            'direction' => 'nullable|in:asc,desc',
        ]);
        $organizationId = $request->header('X-Organization-Id');

        $query = Product::where('organization_id', $organizationId);

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%$search%")
                    ->orWhere('sku', 'like', "%$search%");
            });
        }
        if ($request->filled('filter')) {
            $this->applyFilter($query, $request->filter);
        }

        if ($request->filled('sort')) {
            $query->orderBy($request->sort, $request->get('direction', 'asc'));
        }
        $products = $query->with(['variants'])
            ->orderBy('id')
            ->paginate($request->get('per_page', 20));
        Product::loadStores($products);

        return response()->json($products);
    }

    /**
     * Counts for the cards above the products table, each matching one table filter, and what
     * the stock is worth at cost for those allowed to see costs.
     */
    public function summary(Request $request)
    {
        $organizationId = $request->header('X-Organization-Id');
        $count = function (?string $filter) use ($organizationId) {
            $query = Product::where('organization_id', $organizationId);
            if ($filter) {
                $this->applyFilter($query, $filter);
            }

            return $query->count();
        };

        $organization = Organization::find($organizationId);
        $seesCost = $organization && EnsureCostAccess::allows($organization, $request->user());

        return response()->json([
            'total' => $count(null),
            'out_of_stock' => $count('out_of_stock'),
            'low_stock' => $count('low_stock'),
            'no_price' => $count('no_price'),
            'no_sku' => $count('no_sku'),
            'unlinked' => $count('unlinked'),
            'low_stock_below' => self::LOW_STOCK,
            'stock_value' => $seesCost ? $this->stockValue((int) $organizationId) : null,
        ]);
    }

    private function applyFilter(Builder $query, string $filter): void
    {
        match ($filter) {
            'out_of_stock' => $query->where('stock', '<=', 0),
            'low_stock' => $query->whereBetween('stock', [1, self::LOW_STOCK]),
            'no_price' => $query->where(fn ($q) => $q->whereNull('price')->orWhere('price', '<=', 0)),
            // Not listed on any store this organization has now: left over from a store that was
            // removed, an import, or test data. Shown so the merchant can review and delete them.
            'unlinked' => $query->whereDoesntHave('variants.platformProducts', fn ($q) => $q->whereHas(
                'store', fn ($s) => $s->whereColumn('stores.organization_id', 'products.organization_id')
            )),
            'no_sku' => $query->where(function ($q) {
                $q->whereNull('sku')->orWhere('sku', '');
                foreach (self::MADE_UP_SKU as $pattern) {
                    $q->orWhere('sku', 'like', $pattern);
                }
            }),
        };
    }

    /**
     * Units in stock times each SKU's current cost, in the base currency. Variants carry the
     * stock of synced products; a product without variants counts as one. SKUs with no cost are
     * left out and counted, so the card can say how much of the stock the figure covers.
     *
     * @return array{value: float, priced_units: int, unpriced_units: int}
     */
    private function stockValue(int $organizationId): array
    {
        $today = now()->toDateString();
        $costs = ProductCost::where('organization_id', $organizationId)
            ->whereNull('store_id')
            ->whereDate('valid_from', '<=', $today)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>', $today))
            ->orderBy('valid_from')->orderBy('id')
            ->get(['sku', 'landed_unit_cost_base'])
            // Later rows overwrite earlier ones: the newest cost in force wins, as in CostResolver.
            ->mapWithKeys(fn ($c) => [$c->sku => (float) $c->landed_unit_cost_base]);

        $lines = ProductVariant::query()
            ->whereHas('product', fn ($q) => $q->where('organization_id', $organizationId))
            ->where('stock', '>', 0)
            ->get(['sku', 'stock'])
            ->concat(Product::where('organization_id', $organizationId)->doesntHave('variants')
                ->where('stock', '>', 0)->get(['sku', 'stock']));

        $value = 0.0;
        $priced = 0;
        $unpriced = 0;
        foreach ($lines as $line) {
            $cost = $costs[$line->sku] ?? 0.0;
            if ($cost > 0) {
                $value += $cost * $line->stock;
                $priced += $line->stock;
            } else {
                $unpriced += $line->stock;
            }
        }

        return ['value' => round($value, 2), 'priced_units' => $priced, 'unpriced_units' => $unpriced];
    }

    public function show(Request $request, $id)
    {
        $organizationId = $request->header('X-Organization-Id');
        $product = Product::where('organization_id', $organizationId)
            ->with(['variants', 'platformProducts' => fn ($q) => $q->whereHas('store', fn ($s) => $s->where('organization_id', $organizationId)), 'platformProducts.store', 'category'])
            ->findOrFail($id);

        return response()->json($product);
    }

    public function update(Request $request, $id)
    {
        $request->validate([
            'name' => 'string',
            'price' => 'numeric',
            'sku' => 'string',
            'description' => 'string|nullable',
            'stock' => 'integer',
            'category_id' => 'nullable|exists:categories,id',
            'variants' => 'array',
            'store_ids' => 'array',
            'store_ids.*' => 'exists:stores,id',
        ]);

        $organizationId = $request->header('X-Organization-Id');
        $product = Product::where('organization_id', $organizationId)->findOrFail($id);

        return \DB::transaction(function () use ($request, $product) {
            $product->update($request->only([
                'name', 'price', 'sku', 'description', 'stock', 'image_url', 'category_id',
            ]));

            if ($request->has('variants')) {
                // Simple approach: remove old variants and create new ones
                // Or better: update existing ones if ID is provided
                $existingVariantIds = [];
                foreach ($request->variants as $variantData) {
                    if (isset($variantData['id'])) {
                        $variant = $product->variants()->findOrFail($variantData['id']);
                        $variant->update($variantData);
                        $existingVariantIds[] = $variant->id;
                    } else {
                        $variant = $product->variants()->create($variantData);
                        $existingVariantIds[] = $variant->id;
                    }
                }
                // Optional: $product->variants()->whereNotIn('id', $existingVariantIds)->delete();
            }

            // Sync which stores this product is linked to (platform_products).
            if ($request->has('store_ids')) {
                $storeIds = $request->store_ids;
                foreach ($product->variants()->get() as $variant) {
                    foreach ($storeIds as $storeId) {
                        PlatformProduct::firstOrCreate(
                            ['store_id' => $storeId, 'product_variant_id' => $variant->id],
                            ['external_id' => 'pending']
                        );
                    }
                    PlatformProduct::where('product_variant_id', $variant->id)
                        ->whereNotIn('store_id', count($storeIds) ? $storeIds : [0])
                        ->delete();
                }
            }

            return response()->json([
                'message' => 'Product updated successfully',
                'product' => $product->load('variants'),
            ]);
        });
    }

    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string',
            'price' => 'required|numeric',
            'sku' => 'required|string',
            'description' => 'string|nullable',
            'stock' => 'integer',
            'variants' => 'array',
            'variants.*.name' => 'required|string',
            'variants.*.sku' => 'required|string',
            'variants.*.price' => 'required|numeric',
            'variants.*.stock' => 'integer',
        ]);

        $organizationId = $request->header('X-Organization-Id');

        return \DB::transaction(function () use ($request, $organizationId) {
            $product = Product::create([
                'organization_id' => $organizationId,
                'name' => $request->name,
                'sku' => $request->sku,
                'price' => $request->price,
                'stock' => $request->stock,
                'description' => $request->description,
                'image_url' => $request->image_url,
                'category_id' => $request->category_id,
            ]);

            if ($request->has('variants')) {
                foreach ($request->variants as $variantData) {
                    $variant = $product->variants()->create($variantData);

                    // Link to selected stores
                    if ($request->has('store_ids')) {
                        foreach ($request->store_ids as $storeId) {
                            PlatformProduct::create([
                                'product_variant_id' => $variant->id,
                                'store_id' => $storeId,
                                'external_id' => 'pending', // Will be updated on actual sync
                                'sync_enabled' => true,
                            ]);
                        }
                    }
                }
            }

            return response()->json(['message' => 'Product created successfully', 'product' => $product->load('variants')]);
        });
    }

    public function destroy(Request $request, $id)
    {
        $organizationId = $request->header('X-Organization-Id');
        $product = Product::where('organization_id', $organizationId)->findOrFail($id);
        $product->delete();

        return response()->json(['message' => 'Product deleted successfully']);
    }

    public function sync(Request $request)
    {
        $request->validate(['product_ids' => 'array']);

        $organizationId = $request->header('X-Organization-Id');

        $stores = Store::where('organization_id', $organizationId)->get();

        foreach ($stores as $store) {
            SyncProductsJob::dispatch($store);
        }

        $scope = $request->filled('product_ids')
            ? count($request->product_ids).' selected product(s)'
            : 'all products';

        return response()->json([
            'message' => "Sync triggered for {$scope} across ".$stores->count().' store(s)',
        ]);
    }

    public function uploadImage(Request $request)
    {
        $request->validate([
            // Up to 8 MB — phone photos routinely exceed the old 2 MB cap.
            'image' => 'required|image|mimes:jpeg,png,jpg,gif,webp|max:8192',
        ]);

        if (! $request->hasFile('image')) {
            return response()->json(['message' => 'No image uploaded'], 400);
        }

        try {
            $path = $request->file('image')->store('products', 'public');

            return response()->json([
                'url' => rtrim(config('app.url'), '/').'/storage/'.$path,
                'path' => $path,
            ]);
        } catch (\Throwable $e) {
            \Log::error('Product image upload failed', ['error' => $e->getMessage()]);

            return response()->json([
                'message' => 'Could not save the image. Please try again.',
            ], 500);
        }
    }

    public function togglePlatformSync(Request $request, $id)
    {
        // Only a listing on one of this organization's own stores.
        $platformProduct = PlatformProduct::whereHas('store', fn ($q) => $q->where('organization_id', $request->header('X-Organization-Id')))
            ->findOrFail($id);
        $platformProduct->update([
            'sync_enabled' => ! $platformProduct->sync_enabled,
        ]);

        return response()->json([
            'message' => 'Sync status updated',
            'sync_enabled' => $platformProduct->sync_enabled,
        ]);
    }
}
