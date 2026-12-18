<?php

namespace App\Jobs;

use App\Models\ChannelListing;
use App\Models\PlatformProduct;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\SyncLog;
use App\Services\Erp\WritesProducts;
use App\Services\Integrations\IntegrationFactory;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Add a product a sales channel had to the organization's ERP, then link it, so its stock and
 * price come from the ERP from then on. A failure is kept on the listing and retried.
 */
class WriteErpProductJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public int $variantId, public ?int $listingId = null) {}

    public function handle(): void
    {
        $variant = ProductVariant::with('product')->find($this->variantId);
        if (! $variant || ! $variant->product) {
            return;
        }
        $erp = Store::where('organization_id', $variant->product->organization_id)->where('is_master', true)->first();
        $service = $erp ? $this->service($erp) : null;
        if (! $service instanceof WritesProducts) {
            return;
        }
        if (PlatformProduct::where('store_id', $erp->id)->where('product_variant_id', $variant->id)->where('external_id', '!=', '')->exists()) {
            return; // Already in the ERP.
        }
        $listing = $this->listingId ? ChannelListing::find($this->listingId) : null;

        try {
            $id = $service->createProduct($erp, (string) $variant->sku, (string) $variant->product->name, (float) $variant->price);
            PlatformProduct::updateOrCreate(['product_variant_id' => $variant->id, 'store_id' => $erp->id], ['external_id' => $id]);
            $listing?->update(['erp_error' => null]);
            SyncLog::create(['store_id' => $erp->id, 'type' => 'erp_product', 'status' => 'success',
                'message' => "Product {$variant->sku} added to {$erp->name}."]);
        } catch (\Throwable $e) {
            $listing?->update(['erp_error' => mb_substr($e->getMessage(), 0, 1000)]);
            Log::warning("WriteErpProductJob failed for variant {$variant->id}: ".$e->getMessage());
            SyncLog::create(['store_id' => $erp->id, 'type' => 'erp_product', 'status' => 'failed',
                'message' => "Product {$variant->sku} was not added to {$erp->name}."]);
        }
    }

    protected function service(Store $erp): mixed
    {
        return IntegrationFactory::make($erp->platform);
    }
}
