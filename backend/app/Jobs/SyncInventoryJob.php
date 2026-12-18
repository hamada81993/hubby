<?php

namespace App\Jobs;

use App\Models\InventoryLog;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\SyncLog;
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

class SyncInventoryJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public ?Store $store;

    /**
     * Create a new job instance.
     *
     * Inventory reconciles by SKU across a store's whole catalog, so there is
     * no single-item variant of this job — callers pass the affected store.
     * With no store the job fans out to one instance per store (scheduler path).
     */
    public function __construct(?Store $store = null)
    {
        $this->store = $store;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        if (! $this->store) {
            Store::where('is_master', true)->each(fn ($store) => self::dispatch($store));

            return;
        }
        // Re-read authority at execution time: a queued former master cannot overwrite stock.
        $this->store->refresh();
        if (! $this->store->is_master) {
            return;
        }
        // This job usually runs via webhook or frequently via cron for the master store.
        // If it's the master store, we sync its stock to our central DB,
        // and then PushInventoryJob will push to other stores.

        $log = SyncLog::create([
            'store_id' => $this->store->id,
            'type' => 'inventory',
            'status' => 'in_progress',
        ]);

        try {
            $readStartedAt = now();
            $service = $this->getService();
            $inventory = $service->fetchInventory($this->store);

            foreach ($inventory as $item) {
                $variant = ProductVariant::where('organization_id', $this->store->organization_id)
                    ->where('sku', $item['sku'])->first();
                if ($variant) {
                    $oldStock = $variant->stock;
                    $newStock = $item['quantity'];

                    if ($oldStock != $newStock) {
                        $variant->update(['stock' => $newStock]);

                        InventoryLog::create([
                            'product_variant_id' => $variant->id,
                            'change' => $newStock - $oldStock,
                            'source' => $this->store->platform,
                            'reason' => 'Sync from platform',
                        ]);

                        // Trigger push to other stores if this is the master store
                        if ($this->store->is_master) {
                            PushInventoryJob::dispatch($variant, $this->store);
                        }
                    }
                }
            }

            // Sales the ERP had confirmed before this read are in its numbers now.
            app(StockReservations::class)->settle($this->store->organization_id, $readStartedAt);

            if ($service instanceof OdooService) {
                (new OdooExtrasSync($service))->warehouses($this->store);
            }

            $log->update(['status' => 'success']);
        } catch (\Exception $e) {
            Log::error("SyncInventoryJob failed for store {$this->store->id}: ".$e->getMessage());
            $log->update(['status' => 'failed', 'message' => $e->getMessage()]);
        }
    }

    protected function getService()
    {
        return IntegrationFactory::make($this->store->platform);
    }
}
