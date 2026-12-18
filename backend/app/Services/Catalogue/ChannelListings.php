<?php

namespace App\Services\Catalogue;

use App\Jobs\WriteErpProductJob;
use App\Models\ChannelListing;
use App\Models\PlatformProduct;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Support\VatConvention;
use Illuminate\Support\Facades\DB;

/**
 * Products a sales channel has, seen from a Hubby whose catalogue belongs to an ERP. A
 * channel never renames, reprices or creates anything by itself here: a product Hubby knows
 * is only linked; one it does not know is ignored, listed for the merchant or created,
 * as the store's new_products setting says.
 */
class ChannelListings
{
    /** Our variant for this channel product: by its id there, its code there, or our SKU. */
    public function match(Store $store, string $externalId, ?string $sku): ?ProductVariant
    {
        $linked = PlatformProduct::where('store_id', $store->id)
            ->where(fn ($q) => $q->where('external_id', $externalId)
                ->when(filled($sku), fn ($q) => $q->orWhere('external_sku', $sku)))
            ->first()?->productVariant;
        if ($linked) {
            return $linked;
        }

        return filled($sku)
            ? ProductVariant::where('sku', $sku)->whereHas('product', fn ($q) => $q->where('organization_id', $store->organization_id))->first()
            : null;
    }

    /** One product as the channel sent it: link it, or deal with it as the store is set to. */
    public function see(Store $store, array $item): void
    {
        $externalId = (string) $item['external_id'];
        $variant = $this->match($store, $externalId, $item['sku'] ?? null);
        if ($variant) {
            $this->linkChannel($store, $variant, $externalId, $item['sku'] ?? null);
            ChannelListing::where('store_id', $store->id)->where('external_id', $externalId)->where('status', 'new')
                ->update(['status' => 'linked', 'product_variant_id' => $variant->id]);

            return;
        }

        $mode = $store->newProductsMode();
        if ($mode === 'off') {
            return;
        }
        $listing = ChannelListing::firstOrNew(['store_id' => $store->id, 'external_id' => $externalId]);
        // What the merchant already decided stays decided; the details are kept fresh.
        $listing->fill([
            'organization_id' => $store->organization_id,
            'sku' => $item['sku'] ?? null,
            'name' => mb_substr((string) ($item['name'] ?: ($item['sku'] ?? $externalId)), 0, 255),
            'price' => (float) ($item['price'] ?? 0),
            'stock' => (int) ($item['stock'] ?? 0),
            'image_url' => $item['image_url'] ?? null,
            'seen_at' => now(),
        ]);
        $listing->status ??= 'new';
        $listing->save();

        if ($mode === 'auto' && $listing->status === 'new') {
            $this->create($listing);
        }
    }

    /** The merchant says this channel product is one we already have. */
    public function link(ChannelListing $listing, ProductVariant $variant): void
    {
        $this->linkChannel($listing->store, $variant, $listing->external_id, $listing->sku);
        $listing->update(['status' => 'linked', 'product_variant_id' => $variant->id]);
    }

    /** Make it a product in Hubby, then in the ERP; the ERP takes over its stock and price. */
    public function create(ChannelListing $listing): ProductVariant
    {
        $store = $listing->store;
        $sku = filled($listing->sku) ? (string) $listing->sku : strtoupper($store->platform).'-'.$listing->external_id;
        $price = VatConvention::toOrganization((float) $listing->price, $store);

        $variant = DB::transaction(function () use ($listing, $store, $sku, $price) {
            $product = Product::firstOrCreate(
                ['organization_id' => $store->organization_id, 'sku' => $sku],
                ['name' => $listing->name, 'price' => $price, 'stock' => 0, 'image_url' => $listing->image_url],
            );
            // The ERP's stock is the truth: until it has the product, it has none to offer.
            $variant = ProductVariant::firstOrCreate(['product_id' => $product->id, 'sku' => $sku], ['price' => $price, 'stock' => 0]);
            $this->linkChannel($store, $variant, $listing->external_id, $listing->sku);
            $listing->update(['status' => 'created', 'product_variant_id' => $variant->id, 'erp_error' => null]);

            return $variant;
        });

        if ($store->hasErpMaster()) {
            WriteErpProductJob::dispatch($variant->id, $listing->id);
        }

        return $variant;
    }

    private function linkChannel(Store $store, ProductVariant $variant, string $externalId, ?string $channelSku): void
    {
        PlatformProduct::updateOrCreate(
            ['product_variant_id' => $variant->id, 'store_id' => $store->id],
            array_filter([
                'external_id' => $externalId,
                // Their code differs from our SKU: keep it, so orders and stock find each other.
                'external_sku' => filled($channelSku) && $channelSku !== $variant->sku ? $channelSku : null,
            ], fn ($v) => $v !== null),
        );
    }
}
