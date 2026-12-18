<?php

namespace App\Jobs;

use App\Models\Category;
use App\Models\PlatformProduct;
use App\Models\Product;
use App\Models\ProductCost;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\SyncLog;
use App\Services\Catalogue\ChannelListings;
use App\Services\Catalogue\OdooExtrasSync;
use App\Services\Integrations\IntegrationFactory;
use App\Services\Integrations\OdooService;
use App\Services\Inventory\StockReservations;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SyncProductsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $store;

    /** Odoo category id => Hubby category id, for this run. */
    private array $categories = [];

    /**
     * Create a new job instance.
     */
    public function __construct(?Store $store = null, public ?int $syncLogId = null)
    {
        $this->store = $store;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        if (! $this->store) {
            Store::all()->each(fn ($store) => self::dispatch($store));

            return;
        }
        $log = $this->syncLogId ? SyncLog::findOrFail($this->syncLogId) : SyncLog::create([
            'store_id' => $this->store->id,
            'type' => 'products',
            'status' => 'in_progress',
        ]);
        $log->update(['status' => 'in_progress']);

        try {
            $this->store->refresh();
            $canUpdateStock = $this->store->is_master || ! Store::where('organization_id', $this->store->organization_id)->where('is_master', true)->exists();
            $readStartedAt = now();
            $service = $this->getService();
            $products = $service->fetchProducts($this->store);
            $this->categories = $service instanceof OdooService ? $this->syncOdooCategories($service) : [];

            // One product the platform sends badly must not stop the rest: it is skipped and named.
            $skipped = [];
            // Beside an ERP the channel only links: it never renames, reprices or creates.
            $erpLeads = $this->store->hasErpMaster();
            foreach ($products as $productData) {
                try {
                    $erpLeads ? $this->seeChannelProduct($productData) : $this->saveProduct($productData, $canUpdateStock);
                } catch (\Throwable $e) {
                    $skipped[] = ($productData['default_code'] ?? $productData['sku'] ?? $productData['id'] ?? '?').': '.$e->getMessage();
                    Log::warning("SyncProductsJob skipped a product for store {$this->store->id}: ".$e->getMessage());
                }
            }

            if ($service instanceof OdooService) {
                // Stock per warehouse and price lists, for merchants who use them in Odoo.
                $extras = new OdooExtrasSync($service);
                $extras->warehouses($this->store);
                $extras->priceLists($this->store);
            }
            if ($service instanceof OdooService) {
                // Pictures are big, so they come over in their own job, in small batches.
                SyncOdooImagesJob::dispatch($this->store);
            }

            $total = is_countable($products) ? count($products) : count($skipped);
            if ($skipped !== [] && count($skipped) >= $total) {
                throw new \RuntimeException('No product could be saved. First problem: '.$skipped[0]);
            }
            $notes = array_filter([
                $service instanceof OdooService ? $service->syncNotes() : null,
                $skipped === [] ? null : count($skipped).' product(s) skipped. First: '.$skipped[0],
            ]);
            $log->update(['status' => 'success', 'message' => $notes === [] ? null : implode(' ', $notes)]);
            $this->store->update(['status' => 'connected', 'last_synced_at' => now()]);
            if ($this->store->is_master) {
                // Sales the ERP had confirmed before this read are in its numbers now.
                app(StockReservations::class)->settle($this->store->organization_id, $readStartedAt);
            }
        } catch (\Throwable $e) {
            Log::error("SyncProductsJob failed for store {$this->store->id}: ".$e->getMessage());
            $log->update(['status' => 'failed', 'message' => $e->getMessage() ?: get_class($e)]);
            $this->store->update(['status' => 'error']);
        }
    }

    private function seeChannelProduct(array $productData): void
    {
        $mapped = $this->mapProductData($productData);
        $variants = $mapped['variants'] ?? [];
        if ($variants === []) {
            $variants = [[
                'external_id' => (string) ($productData['id'] ?? $mapped['sku']),
                'name' => $mapped['name'], 'sku' => $mapped['sku'], 'price' => $mapped['price'], 'stock' => $mapped['stock'],
            ]];
        }
        foreach ($variants as $variant) {
            app(ChannelListings::class)->see($this->store, [
                'external_id' => (string) ($variant['external_id'] ?? $variant['sku']),
                'sku' => $variant['sku'] ?? null,
                // A variant named only by its option ("Red") is listed with its product's name.
                'name' => count($variants) > 1 ? trim($mapped['name'].' '.($variant['name'] ?? '')) : $mapped['name'],
                'price' => $variant['price'] ?? $mapped['price'],
                'stock' => $variant['stock'] ?? 0,
                'image_url' => $mapped['image_url'] ?? null,
            ]);
        }
    }

    private function saveProduct(array $productData, bool $canUpdateStock): void
    {
        $mappedData = $this->mapProductData($productData);
        // Stock is pushed per variant, so a product without options is its own single variant.
        if (($mappedData['variants'] ?? []) === []) {
            $mappedData['variants'] = [[
                'external_id' => (string) ($productData['id'] ?? $mappedData['sku']),
                'name' => $mappedData['name'],
                'sku' => $mappedData['sku'],
                'price' => $mappedData['price'],
                'stock' => $mappedData['stock'],
            ]];
        }

        $product = Product::firstOrNew(['organization_id' => $this->store->organization_id, 'sku' => $mappedData['sku']]);
        $product->fill([
            // Platforms allow longer names than the column holds (an Odoo name can run past 255).
            'name' => mb_substr((string) $mappedData['name'], 0, 255), 'description' => $mappedData['description'],
            'price' => $mappedData['price'],
        ]);
        // A platform that sends no picture (Odoo: see SyncOdooImagesJob) must not wipe the one we have.
        if (! empty($mappedData['image_url'])) {
            $product->image_url = $mappedData['image_url'];
        }
        if (! $product->exists || $canUpdateStock) {
            $product->stock = $mappedData['stock'];
        }
        if (isset($mappedData['odoo_category'], $this->categories[$mappedData['odoo_category']])) {
            $product->category_id = $this->categories[$mappedData['odoo_category']];
        }
        $product->save();

        foreach ($mappedData['variants'] as $variantData) {
            $variant = ProductVariant::firstOrNew(['product_id' => $product->id, 'sku' => $variantData['sku']]);
            $variant->fill(['price' => $variantData['price']]);
            if (! $variant->exists || $canUpdateStock) {
                $variant->stock = $variantData['stock'];
            }
            $variant->save();
            $this->recordCost($variant, $variantData['cost'] ?? null);

            PlatformProduct::updateOrCreate(
                [
                    'product_variant_id' => $variant->id,
                    'store_id' => $this->store->id,
                ],
                [
                    'external_id' => $variantData['external_id'],
                ]
            );
        }
    }

    /**
     * Keep the cost a source system reports (Odoo's cost price) as the SKU's cost, so profit is
     * right without typing costs in twice. A cost somebody entered by hand is never replaced.
     */
    protected function recordCost(ProductVariant $variant, mixed $cost): void
    {
        if (! is_numeric($cost) || (float) $cost <= 0) {
            return;
        }
        $organizationId = $this->store->organization_id;
        $current = ProductCost::where('organization_id', $organizationId)
            ->where('sku', $variant->sku)
            ->whereNull('store_id')
            ->whereNull('valid_to')
            ->orderByDesc('valid_from')
            ->orderByDesc('id')
            ->first();

        if ($current && $current->source !== 'api') {
            return;
        }
        if ($current && abs((float) $current->unit_cost - (float) $cost) < 0.00005) {
            return;
        }

        $attributes = [
            'organization_id' => $organizationId,
            'product_variant_id' => $variant->id,
            'product_id' => $variant->product_id,
            'sku' => $variant->sku,
            'method' => ProductCost::METHOD_FIXED,
            'unit_cost' => $cost,
            'currency' => $this->store->organization?->base_currency ?? 'SAR',
            'fx_rate_to_base' => 1,
            'source' => 'api',
            'note' => 'Cost price from '.ucfirst($this->store->platform),
        ];
        // Same day: correct today's figure. Later day: a new row, so past orders keep the cost they had.
        if ($current && $current->valid_from->isToday()) {
            $current->update($attributes);
        } else {
            ProductCost::create($attributes + ['valid_from' => now()->toDateString()]);
        }
    }

    /**
     * Bring Odoo's product categories in, keyed by a slug made of the store and Odoo id so a
     * rename in Odoo updates the same category. A failure here leaves products uncategorised
     * rather than stopping the sync.
     *
     * @return array<int, int> Odoo category id => Hubby category id
     */
    protected function syncOdooCategories(OdooService $service): array
    {
        try {
            $rows = $service->fetchCategories($this->store);
        } catch (\Throwable $e) {
            Log::warning("SyncProductsJob could not read Odoo categories for store {$this->store->id}: ".$e->getMessage());

            return [];
        }

        $map = [];
        foreach ($rows as $row) {
            $category = Category::firstOrNew([
                'organization_id' => $this->store->organization_id,
                'slug' => "odoo-{$this->store->id}-{$row['id']}",
            ]);
            $category->name = $row['name'] !== '' ? $row['name'] : 'Odoo category '.$row['id'];
            $category->save();
            $map[$row['id']] = $category->id;
        }
        foreach ($rows as $row) {
            $parent = $row['parent_id'] !== null ? ($map[$row['parent_id']] ?? null) : null;
            Category::whereKey($map[$row['id']])->update(['parent_id' => $parent]);
        }

        return $map;
    }

    protected function getService()
    {
        return IntegrationFactory::make($this->store->platform);
    }

    protected function mapProductData(array $data): array
    {
        if ($this->store->platform === 'shopify') {
            $mainVariant = $data['variants'][0] ?? null;

            return [
                'name' => $data['title'],
                'sku' => $mainVariant['sku'] ?? 'SHP-'.$data['id'],
                'description' => $data['body_html'],
                'price' => $mainVariant['price'] ?? 0,
                'stock' => array_sum(array_column($data['variants'], 'inventory_quantity')),
                'image_url' => $data['image']['src'] ?? null,
                'variants' => array_map(fn ($v) => [
                    'external_id' => (string) $v['id'],
                    'name' => $v['title'],
                    'sku' => $v['sku'] ?? 'SHP-VAR-'.$v['id'],
                    'price' => $v['price'],
                    'stock' => $v['inventory_quantity'] ?? 0,
                ], $data['variants']),
            ];
        }

        if ($this->store->platform === 'salla') {
            return [
                'name' => $data['name'],
                'sku' => ($data['sku'] ?? null) ?: 'SAL-'.$data['id'],
                'description' => $data['description'] ?? null,
                'price' => $data['price']['amount'] ?? 0,
                'stock' => $data['quantity'] ?? 0,
                'image_url' => $data['main_image'] ?? $data['thumbnail'] ?? null,
                'variants' => array_map(fn ($v) => [
                    'external_id' => (string) $v['id'],
                    'name' => $v['name'] ?? $data['name'],
                    'sku' => ($v['sku'] ?? null) ?: 'SAL-VAR-'.$v['id'],
                    'price' => $v['price']['amount'] ?? 0,
                    'stock' => $v['stock_quantity'] ?? $v['quantity'] ?? 0,
                ], $data['skus'] ?? []), // Salla calls variants 'skus'
            ];
        }

        if ($this->store->platform === 'trendyol') {
            return [
                'name' => $data['title'] ?? $data['productName'] ?? '',
                'sku' => $data['stockCode'] ?? $data['barcode'] ?? 'TRD-'.($data['id'] ?? ''),
                'description' => $data['description'] ?? null,
                'price' => $data['salePrice'] ?? $data['listPrice'] ?? $data['price'] ?? 0,
                'stock' => $data['quantity'] ?? $data['stock'] ?? 0,
                'image_url' => $data['images'][0]['url'] ?? $data['imageUrl'] ?? null,
                'variants' => array_map(fn ($v) => [
                    'external_id' => (string) ($v['id'] ?? $v['barcode'] ?? ''),
                    'name' => $v['name'] ?? $v['attributeValue'] ?? '',
                    'sku' => $v['stockCode'] ?? $v['barcode'] ?? 'TRD-VAR-'.($v['id'] ?? ''),
                    'price' => $v['salePrice'] ?? $v['price'] ?? 0,
                    'stock' => $v['quantity'] ?? 0,
                ], $data['variants'] ?? []),
            ];
        }

        // Odoo's connector returns products already in this shape.
        return $data;
    }
}
