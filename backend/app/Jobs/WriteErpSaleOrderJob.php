<?php

namespace App\Jobs;

use App\Models\Notification;
use App\Models\Order;
use App\Models\PlatformProduct;
use App\Models\StockReservation;
use App\Models\Store;
use App\Models\SyncLog;
use App\Models\Warehouse;
use App\Services\Erp\WritesSalesOrders;
use App\Services\Integrations\IntegrationFactory;
use App\Services\Inventory\StockReservations;
use App\Support\ErpErrorKind;
use App\Support\VatConvention;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Write a channel order into the organization's ERP (its master store) as a confirmed sale
 * order, or cancel it there when the channel cancelled it. On success the stock hold ends at
 * the next stock read; on failure the hold stays, the reason is kept on the order, and the
 * scheduler tries again (up to MAX_ATTEMPTS).
 */
class WriteErpSaleOrderJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Retries every 10 minutes up to this many, then hourly; the merchant is told at this one. */
    public const MAX_ATTEMPTS = 5;

    /** A run that started writing and never finished (the worker died) may be taken over after this. */
    public const STALE_MINUTES = 15;

    public $tries = 1;

    public function __construct(public int $orderId, public bool $cancel = false) {}

    public function handle(StockReservations $reservations): void
    {
        $order = Order::with('store', 'items')->find($this->orderId);
        if (! $order || ! $order->store) {
            return;
        }
        $erp = Store::where('organization_id', $order->store->organization_id)->where('is_master', true)->first();
        $service = $erp ? $this->service($erp) : null;

        if (! $service instanceof WritesSalesOrders) {
            // No ERP to write to: the master's own stock read is what counts the sale.
            $order->update(['erp_status' => 'skipped']);
            $reservations->confirmed($order);

            return;
        }

        if ($this->cancel) {
            if ($order->erp_ref) {
                try {
                    $service->cancelSaleOrder($erp, $order->erp_ref);
                    $order->update(['erp_status' => 'cancelled', 'erp_error' => null]);
                } catch (\Throwable $e) {
                    $order->update(['erp_error' => 'Could not cancel the sale order: '.$e->getMessage()]);
                    Log::warning("WriteErpSaleOrderJob could not cancel order {$order->id}: ".$e->getMessage());
                }
            }

            return;
        }

        // Cancelled on the channel before it reached the ERP: nothing to write.
        if ($order->erp_status === 'cancelled' || $this->channelCancelled($order)) {
            return;
        }

        // Claim the order, so two runs at the same time (a retry and a queued job) can never
        // both write it. Only one of them changes the row; the other stops here.
        $claimed = Order::whereKey($order->id)
            ->where(fn ($q) => $q->whereIn('erp_status', ['pending', 'failed'])
                ->orWhere(fn ($q) => $q->where('erp_status', 'writing')->where('updated_at', '<', now()->subMinutes(self::STALE_MINUTES))))
            ->update(['erp_status' => 'writing', 'updated_at' => now()]);
        if ($claimed !== 1) {
            return;
        }
        // The row says writing now; reload so later updates are compared against that.
        $order->refresh();

        try {
            $lines = $this->lines($order, $erp);
            $reference = $service->writeSaleOrder($erp, $order, ucfirst((string) $order->store->platform), $lines, $this->erpWarehouse($order->store, $erp));
            $order->refresh();
            if ($order->erp_status === 'cancelled' || $this->channelCancelled($order)) {
                // The channel cancelled it while this was being written: undo it in the ERP too.
                $service->cancelSaleOrder($erp, $reference);
                $order->update(['erp_ref' => $reference, 'erp_status' => 'cancelled', 'erp_error' => null]);

                return;
            }
            $order->update(['erp_ref' => $reference, 'erp_status' => 'written', 'erp_error' => null]);
            $reservations->confirmed($order);
            SyncLog::create(['store_id' => $erp->id, 'type' => 'erp_sale_order', 'status' => 'success',
                'message' => "Sale order {$reference} for {$order->store->name} order {$order->external_id}."]);
        } catch (\Throwable $e) {
            $attempts = min(255, $order->erp_attempts + 1);
            $order->update([
                'erp_status' => 'failed',
                'erp_error' => mb_substr($e->getMessage(), 0, 1000),
                'erp_attempts' => $attempts,
            ]);
            if ($attempts === self::MAX_ATTEMPTS) {
                // Still retried hourly after this, but the merchant is told now, with the reason.
                Notification::create([
                    'organization_id' => $order->store->organization_id,
                    'title' => "{$order->store->name} order {$order->external_id} is not in {$erp->name}",
                    'message' => ErpErrorKind::explain($e->getMessage()).' Its stock stays held. Fix it, then press Resend on Operations.',
                    'type' => 'error',
                ]);
            }
            Log::warning("WriteErpSaleOrderJob failed for order {$order->id}: ".$e->getMessage());
            // Shown on Operations, under the ERP store, so the team sees which order is waiting.
            SyncLog::create(['store_id' => $erp->id, 'type' => 'erp_sale_order', 'status' => 'failed',
                'message' => "{$order->store->name} order {$order->external_id} was not written: ".$e->getMessage()]);
        }
    }

    /**
     * The ERP warehouse this store's orders go out from: the one chosen in its setup, or the
     * only warehouse it sells from. Null lets the ERP use its default.
     */
    private function erpWarehouse(Store $channel, Store $erp): ?string
    {
        $warehouse = $channel->erp_warehouse_id
            ? Warehouse::find($channel->erp_warehouse_id)
            : ($channel->warehouses()->count() === 1 ? $channel->warehouses()->first() : null);
        $meta = $warehouse?->meta ?? [];

        return isset($meta['odoo_id']) && (int) ($meta['odoo_store_id'] ?? 0) === $erp->id ? (string) $meta['odoo_id'] : null;
    }

    private function channelCancelled(Order $order): bool
    {
        return in_array(strtolower((string) $order->status), ['cancelled', 'canceled', 'unsupplied'], true);
    }

    protected function service(Store $erp): mixed
    {
        return IntegrationFactory::make($erp->platform);
    }

    /**
     * The order's held lines, each with the ERP's own product id (the listing the ERP's product
     * sync made). A product the ERP does not know stops the write, so nothing is half-written.
     */
    private function lines(Order $order, Store $erp): array
    {
        $held = StockReservation::where('order_id', $order->id)->with('productVariant')->get();
        if ($held->isEmpty()) {
            throw new \RuntimeException('None of this order\'s products are in Hubby, so there is nothing to write.');
        }
        $prices = $order->items->groupBy('sku')->map(fn ($items) => (float) $items->first()->price);

        return $held->map(function (StockReservation $reservation) use ($erp, $prices, $order) {
            $variant = $reservation->productVariant;
            $erpId = PlatformProduct::where('store_id', $erp->id)->where('product_variant_id', $variant->id)->value('external_id');
            if (! filled($erpId)) {
                throw new \RuntimeException("{$variant->sku} is not linked to a product in {$erp->name}.");
            }

            return [
                'erp_product_id' => (string) $erpId,
                'quantity' => (int) $reservation->quantity,
                'price' => VatConvention::toOrganization($prices[$variant->sku] ?? 0.0, $order->store),
                'name' => (string) $variant->sku,
            ];
        })->values()->all();
    }
}
