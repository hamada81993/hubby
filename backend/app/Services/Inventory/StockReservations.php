<?php

namespace App\Services\Inventory;

use App\Jobs\PushInventoryJob;
use App\Models\Order;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\StockReservation;
use App\Models\Store;
use Carbon\CarbonInterface;

/**
 * Holds stock for channel sales between the sale and the moment the ERP's stock counts it.
 *
 * Without the hold, a Trendyol sale would not lower the number Hubby sends: the ERP has not
 * recorded it yet, and the next stock read would bring the old number back. So a sale holds
 * its units at once and every channel is sent the lower number. Once the sale order is
 * confirmed in the ERP, the first stock read after that already counts the sale, and the hold
 * ends then.
 */
class StockReservations
{
    /**
     * Units held for this variant, as offered to $channel. With the stores linked (the
     * default) every sale counts on every store; unlinked, a store only feels its own sales
     * until the ERP's stock comes back lower.
     */
    public function held(ProductVariant $variant, ?Store $channel = null): int
    {
        $query = StockReservation::where('product_variant_id', $variant->id)->whereNull('released_at');
        if ($channel && ! $this->linked($channel->organization_id)) {
            $query->whereHas('order', fn ($q) => $q->where('store_id', $channel->id));
        }

        return (int) $query->sum('quantity');
    }

    public function linked(int $organizationId): bool
    {
        return (bool) (Organization::whereKey($organizationId)->value('sale_reduces_all_channels') ?? true);
    }

    /** Send the variant's new number to every store, or only to the store that sold it. */
    private function push(ProductVariant $variant, Order $order): void
    {
        $this->linked($order->store->organization_id)
            ? PushInventoryJob::dispatch($variant)
            : PushInventoryJob::dispatch($variant, null, $order->store);
    }

    /**
     * Hold the units of a new channel order and send every channel the lower numbers.
     *
     * @return array<int, array{variant: ProductVariant, quantity: int, price: float, name: string}> the lines held
     */
    public function hold(Order $order): array
    {
        $organizationId = $order->store->organization_id;
        $lines = [];
        foreach ($order->items as $item) {
            if (! $item->sku || (int) $item->quantity <= 0) {
                continue;
            }
            $variant = ProductVariant::where('organization_id', $organizationId)->where('sku', $item->sku)->first();
            if (! $variant) {
                continue;
            }
            $key = $variant->id;
            $lines[$key] ??= ['variant' => $variant, 'quantity' => 0, 'price' => (float) $item->price, 'name' => (string) $item->name];
            $lines[$key]['quantity'] += (int) $item->quantity;
        }

        foreach ($lines as $line) {
            $reservation = StockReservation::firstOrCreate(
                ['order_id' => $order->id, 'product_variant_id' => $line['variant']->id],
                ['organization_id' => $organizationId, 'quantity' => $line['quantity']],
            );
            if ($reservation->wasRecentlyCreated) {
                $this->push($line['variant'], $order);
            }
        }

        return array_values($lines);
    }

    /** The ERP confirmed the sale: the hold ends at the next stock read. */
    public function confirmed(Order $order): void
    {
        StockReservation::where('order_id', $order->id)->whereNull('erp_confirmed_at')->update(['erp_confirmed_at' => now()]);
    }

    /** The order was cancelled before the ERP counted it: give the units back now. */
    public function release(Order $order): void
    {
        $order->loadMissing('store');
        StockReservation::where('order_id', $order->id)->whereNull('released_at')->with('productVariant')->get()
            ->each(function (StockReservation $reservation) use ($order) {
                $reservation->update(['released_at' => now()]);
                if ($reservation->productVariant) {
                    $this->push($reservation->productVariant, $order);
                }
            });
    }

    /**
     * The ERP's stock was read, starting at $readStartedAt: holds for sales it had confirmed
     * before then are now counted in that stock, so they end.
     */
    public function settle(int $organizationId, CarbonInterface $readStartedAt): void
    {
        $settled = StockReservation::where('organization_id', $organizationId)
            ->whereNull('released_at')
            ->whereNotNull('erp_confirmed_at')
            ->where('erp_confirmed_at', '<', $readStartedAt)
            ->get();
        if ($settled->isEmpty()) {
            return;
        }
        StockReservation::whereIn('id', $settled->pluck('id'))->update(['released_at' => now()]);
        // The ERP's number now carries the sale; send it without the hold on top.
        ProductVariant::whereIn('id', $settled->pluck('product_variant_id')->unique())->get()
            ->each(fn (ProductVariant $variant) => PushInventoryJob::dispatch($variant));
    }
}
