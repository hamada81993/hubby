<?php

namespace App\Jobs;

use App\Models\PlatformProduct;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\SyncLog;
use App\Services\Catalogue\ChannelCatalogue;
use App\Services\Integrations\IntegrationFactory;
use App\Services\Inventory\StockAllocator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class PushInventoryJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $variant;

    protected $sourceStore;

    protected $onlyStore;

    /**
     * @param  Store|null  $sourceStore  the store the change came from, which is not sent to
     * @param  Store|null  $onlyStore  send to this store alone (after its settings or product choice changed)
     */
    public function __construct(ProductVariant $variant, ?Store $sourceStore = null, ?Store $onlyStore = null)
    {
        $this->variant = $variant;
        $this->sourceStore = $sourceStore;
        $this->onlyStore = $onlyStore;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $this->variant->refresh();
        $organization = $this->variant->product->organization;
        $stores = $organization->stores()
            ->where('status', 'connected')
            ->when($this->sourceStore, function ($query) {
                return $query->where('id', '!=', $this->sourceStore->id);
            })
            ->when($this->onlyStore, fn ($query) => $query->where('id', $this->onlyStore->id))
            ->get();

        // Every connected channel, including the one the change came from: shares are worked out across all of them.
        $channels = $organization->stores()->where('status', 'connected')->get();
        $allocator = app(StockAllocator::class);

        foreach ($stores as $store) {
            // Only products the merchant chose for this channel (when it sends selected products).
            if (! $store->pushes($this->variant)) {
                continue;
            }
            // A disabled mapping must never be bypassed by a stock adjustment or receipt.
            if (PlatformProduct::where('store_id', $store->id)->where('product_variant_id', $this->variant->id)->where('sync_enabled', false)->exists()) {
                continue;
            }
            $log = SyncLog::create(['store_id' => $store->id, 'type' => 'inventory_push', 'status' => 'in_progress']);
            try {
                $service = $this->getService($store);
                // The master retains its authoritative quantity; buffering it would compound
                // deductions on every inbound sync. Only downstream channels get a cushion.
                $quantity = $allocator->quantityFor($this->variant, $store, $organization, $channels);
                if ($service->updateInventory($store, app(ChannelCatalogue::class)->channelSku($this->variant, $store), $quantity) === false) {
                    throw new \RuntimeException('Inventory update was not accepted by the channel.');
                }
                $log->update(['status' => 'success']);
            } catch (\Exception $e) {
                $log->update(['status' => 'failed']);
                Log::error("PushInventoryJob failed for store {$store->id}: ".$e->getMessage());
            }
        }
    }

    protected function getService(Store $store)
    {
        return IntegrationFactory::make($store->platform);
    }
}
