<?php

namespace Tests\Feature;

use App\Jobs\PushInventoryJob;
use App\Jobs\SyncOrdersJob;
use App\Jobs\WriteErpSaleOrderJob;
use App\Models\Notification;
use App\Models\Order;
use App\Models\PlatformProduct;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockReservation;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Erp\WritesSalesOrders;
use App\Services\Inventory\StockAllocator;
use App\Services\Inventory\StockReservations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * A Trendyol sale lowers the stock every channel is sent at once, is written to the ERP as a
 * confirmed sale order, and the hold ends at the first ERP stock read after that.
 */
class ChannelSaleHoldTest extends TestCase
{
    use RefreshDatabase;

    private Store $odoo;

    private Store $trendyol;

    private ProductVariant $variant;

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::factory()->create();
        $org = $this->makeOrganization($user);
        $this->odoo = Store::create(['organization_id' => $org->id, 'name' => 'SPL Odoo', 'platform' => 'odoo', 'status' => 'connected', 'is_master' => true]);
        $this->trendyol = Store::create(['organization_id' => $org->id, 'name' => 'Trendyol', 'platform' => 'trendyol', 'status' => 'connected', 'push_scope' => 'all']);
        $this->trendyol->forceFill(['created_at' => now()->subDay()])->save();
        $product = Product::create(['organization_id' => $org->id, 'name' => 'Laptop', 'sku' => 'LT', 'price' => 2880]);
        $this->variant = $product->variants()->create(['sku' => 'LT-1', 'price' => 2880, 'stock' => 10]);
        PlatformProduct::create(['product_variant_id' => $this->variant->id, 'store_id' => $this->odoo->id, 'external_id' => '501']);
    }

    /** Pull these Trendyol orders through the real order sync. */
    private function pull(array $orders): void
    {
        $job = new class($this->trendyol, $orders) extends SyncOrdersJob
        {
            public function __construct(Store $store, private array $orders)
            {
                parent::__construct($store);
            }

            protected function getService()
            {
                return new class($this->orders)
                {
                    public function __construct(private array $orders) {}

                    public function fetchOrders($store, $params = [])
                    {
                        return $this->orders;
                    }
                };
            }
        };
        $job->handle();
    }

    private function trendyolOrder(string $number, string $status, int $quantity, ?int $placedMs = null): array
    {
        return [
            'orderNumber' => $number, 'status' => $status, 'totalPrice' => 2880 * $quantity, 'currencyCode' => 'SAR',
            'orderDate' => $placedMs ?? now()->getTimestampMs(),
            'lines' => [['id' => $number.'-1', 'productName' => 'Laptop', 'merchantSku' => 'LT-1', 'quantity' => $quantity, 'price' => 2880]],
        ];
    }

    private function offeredToTrendyol(): int
    {
        $org = $this->trendyol->organization;

        return app(StockAllocator::class)->quantityFor($this->variant->fresh(), $this->trendyol, $org, $org->stores()->get());
    }

    /** An ERP that records what it is asked to write. */
    private function fakeErp(bool|string $fail = false): object
    {
        return new class($fail) implements WritesSalesOrders
        {
            public array $written = [];

            public array $cancelled = [];

            public function __construct(private bool|string $fail) {}

            public ?string $warehouse = null;

            public function writeSaleOrder(Store $erp, Order $order, string $customerName, array $lines, ?string $warehouseId = null): string
            {
                if ($this->fail) {
                    throw new \RuntimeException(is_string($this->fail) ? $this->fail : 'Odoo is down');
                }
                $this->warehouse = $warehouseId;
                $this->written[] = compact('customerName', 'lines') + ['order' => $order->external_id];

                return '77';
            }

            public function cancelSaleOrder(Store $erp, string $reference): void
            {
                $this->cancelled[] = $reference;
            }
        };
    }

    private function writeJob(int $orderId, object $erp, bool $cancel = false): void
    {
        $job = new class($orderId, $cancel) extends WriteErpSaleOrderJob
        {
            public object $erp;

            protected function service(Store $store): mixed
            {
                return $this->erp;
            }
        };
        $job->erp = $erp;
        $job->handle(app(StockReservations::class));
    }

    public function test_a_sale_is_held_everywhere_written_to_the_erp_and_released_after_the_next_read(): void
    {
        Queue::fake();
        $this->pull([$this->trendyolOrder('TY-1', 'Created', 2)]);

        $order = Order::where('external_id', 'TY-1')->firstOrFail();
        $this->assertSame('pending', $order->erp_status);
        $this->assertSame(8, $this->offeredToTrendyol(), 'The two units are held before Odoo knows.');
        Queue::assertPushed(PushInventoryJob::class, fn ($job) => true);
        Queue::assertPushed(WriteErpSaleOrderJob::class);

        $erp = $this->fakeErp();
        $this->writeJob($order->id, $erp);
        $this->assertSame([['customerName' => 'Trendyol', 'lines' => [['erp_product_id' => '501', 'quantity' => 2, 'price' => 2880.0, 'name' => 'LT-1']], 'order' => 'TY-1']], $erp->written);
        $this->assertSame(['written', '77'], [$order->fresh()->erp_status, $order->fresh()->erp_ref]);
        $this->assertSame(8, $this->offeredToTrendyol(), 'Still held until Odoo\'s stock is read again.');

        // The next Odoo read already counts the sale (stock 8): the hold ends then, not before.
        $this->travel(1)->minutes();
        $this->variant->update(['stock' => 8]);
        app(StockReservations::class)->settle($this->trendyol->organization_id, now());
        $this->assertSame(8, $this->offeredToTrendyol());
        $this->assertNotNull(StockReservation::first()->released_at);

        // Seeing the same order again does nothing more.
        $this->pull([$this->trendyolOrder('TY-1', 'Created', 2)]);
        $this->assertSame(1, StockReservation::count());
    }

    public function test_a_failed_write_keeps_the_hold_and_says_why(): void
    {
        Queue::fake();
        $this->pull([$this->trendyolOrder('TY-2', 'Created', 1)]);
        $order = Order::where('external_id', 'TY-2')->firstOrFail();

        $this->writeJob($order->id, $this->fakeErp(fail: true));

        $order->refresh();
        $this->assertSame(['failed', 1], [$order->erp_status, $order->erp_attempts]);
        $this->assertStringContainsString('Odoo is down', $order->erp_error);
        app(StockReservations::class)->settle($this->trendyol->organization_id, now()->addHour());
        $this->assertSame(9, $this->offeredToTrendyol(), 'Not confirmed by Odoo, so still held.');
    }

    public function test_a_cancelled_sale_gives_the_units_back_and_cancels_the_sale_order(): void
    {
        Queue::fake();
        $this->pull([$this->trendyolOrder('TY-3', 'Created', 3)]);
        $order = Order::where('external_id', 'TY-3')->firstOrFail();
        $this->writeJob($order->id, $this->fakeErp());
        $this->assertSame(7, $this->offeredToTrendyol());

        $this->pull([$this->trendyolOrder('TY-3', 'Cancelled', 3)]);
        $this->assertSame(10, $this->offeredToTrendyol());
        Queue::assertPushed(WriteErpSaleOrderJob::class, fn ($job) => $job->cancel);

        $erp = $this->fakeErp();
        $this->writeJob($order->id, $erp, cancel: true);
        $this->assertSame(['77'], $erp->cancelled);
        $this->assertSame('cancelled', $order->fresh()->erp_status);
    }

    public function test_a_sale_cancelled_before_it_reached_the_erp_is_never_written(): void
    {
        Queue::fake();
        $this->pull([$this->trendyolOrder('TY-5', 'Created', 1)]);
        $order = Order::where('external_id', 'TY-5')->firstOrFail();
        $this->writeJob($order->id, $this->fakeErp(fail: true));

        $this->pull([$this->trendyolOrder('TY-5', 'Cancelled', 1)]);
        $this->assertSame('cancelled', $order->fresh()->erp_status);

        // The retry (or a write job already queued) finds nothing to do.
        $erp = $this->fakeErp();
        $this->writeJob($order->id, $erp);
        $this->assertSame([], $erp->written);
        $this->assertSame(10, $this->offeredToTrendyol());
    }

    public function test_unlinked_stores_only_lower_the_store_that_sold(): void
    {
        Queue::fake();
        $this->trendyol->organization->update(['sale_reduces_all_channels' => false]);
        $noon = Store::create(['organization_id' => $this->trendyol->organization_id, 'name' => 'Noon', 'platform' => 'noon', 'status' => 'connected', 'push_scope' => 'all']);
        $this->pull([$this->trendyolOrder('TY-6', 'Created', 2)]);

        $org = $this->trendyol->organization;
        $allocator = app(StockAllocator::class);
        $this->assertSame(8, $allocator->quantityFor($this->variant->fresh(), $this->trendyol, $org, $org->stores()->get()));
        $this->assertSame(10, $allocator->quantityFor($this->variant->fresh(), $noon, $org, $org->stores()->get()));
        Queue::assertPushed(PushInventoryJob::class, fn ($job) => true);
    }

    public function test_two_runs_at_once_write_the_order_only_once(): void
    {
        Queue::fake();
        $this->pull([$this->trendyolOrder('TY-7', 'Created', 1)]);
        $order = Order::where('external_id', 'TY-7')->firstOrFail();
        // Another run has claimed it and is writing right now.
        $order->update(['erp_status' => 'writing']);

        $erp = $this->fakeErp();
        $this->writeJob($order->id, $erp);
        $this->assertSame([], $erp->written);

        // A run that died half way is taken over after a while.
        $this->travel(WriteErpSaleOrderJob::STALE_MINUTES + 1)->minutes();
        $this->writeJob($order->id, $erp);
        $this->assertCount(1, $erp->written);
        $this->writeJob($order->id, $erp);
        $this->assertCount(1, $erp->written, 'Written orders are never written again.');
    }

    public function test_prices_and_warehouse_follow_the_store_setup(): void
    {
        Queue::fake();
        // Hubby states prices with VAT (15%); Trendyol states them without.
        $this->trendyol->organization->forceFill(['prices_include_vat' => false, 'default_vat_rate' => 0.15])->save();
        $this->trendyol->update(['prices_include_vat' => true]);
        $warehouse = Warehouse::create(['organization_id' => $this->trendyol->organization_id, 'name' => 'Riyadh', 'code' => 'RYD',
            'meta' => ['odoo_store_id' => $this->odoo->id, 'odoo_id' => 3]]);
        $this->trendyol->update(['erp_warehouse_id' => $warehouse->id]);

        $this->pull([$this->trendyolOrder('TY-8', 'Created', 1)]);
        $erp = $this->fakeErp();
        $this->writeJob(Order::where('external_id', 'TY-8')->value('id'), $erp);

        $this->assertSame('3', $erp->warehouse);
        $this->assertEqualsWithDelta(2880 / 1.15, $erp->written[0]['lines'][0]['price'], 0.001);
    }

    public function test_an_order_that_keeps_failing_is_listed_with_its_reason_told_and_can_be_resent(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $user->organizations()->attach($this->trendyol->organization_id, ['role' => 'owner']);
        $headers = ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken, 'X-Organization-Id' => $this->trendyol->organization_id];
        $this->pull([$this->trendyolOrder('TY-9', 'Created', 1)]);
        $order = Order::where('external_id', 'TY-9')->firstOrFail();

        foreach (range(1, WriteErpSaleOrderJob::MAX_ATTEMPTS) as $i) {
            $this->writeJob($order->id, $this->fakeErp('Odoo refused sale.order.create: You are not allowed to access Sales Order'));
        }
        $this->assertSame(1, Notification::where('type', 'error')->count(), 'Told once, at the last quick retry.');
        $this->assertSame(9, $this->offeredToTrendyol(), 'Its stock stays held.');

        $this->withHeaders($headers)->getJson('/api/operations/erp-orders')->assertOk()
            ->assertJsonPath('0.external_id', 'TY-9')
            ->assertJsonPath('0.kind', 'permission')
            ->assertJsonPath('0.attempts', WriteErpSaleOrderJob::MAX_ATTEMPTS);

        $this->withHeaders($headers)->postJson("/api/operations/erp-orders/{$order->id}/resend")->assertOk();
        $this->assertSame(0, $order->fresh()->erp_attempts);
        Queue::assertPushed(WriteErpSaleOrderJob::class, fn ($job) => $job->orderId === $order->id);
    }

    public function test_orders_from_before_the_channel_was_connected_are_left_alone(): void
    {
        Queue::fake();
        $this->pull([$this->trendyolOrder('OLD-1', 'Delivered', 1, now()->subDays(5)->getTimestampMs())]);

        $this->assertNull(Order::where('external_id', 'OLD-1')->value('erp_status'));
        $this->assertSame(0, StockReservation::count());
        Queue::assertNotPushed(WriteErpSaleOrderJob::class);
    }

    public function test_a_product_odoo_does_not_know_stops_the_write_with_its_name(): void
    {
        Queue::fake();
        PlatformProduct::where('store_id', $this->odoo->id)->delete();
        $this->pull([$this->trendyolOrder('TY-4', 'Created', 1)]);
        $order = Order::where('external_id', 'TY-4')->firstOrFail();

        $this->writeJob($order->id, $this->fakeErp());

        $this->assertSame('failed', $order->fresh()->erp_status);
        $this->assertStringContainsString('LT-1 is not linked to a product in SPL Odoo', $order->fresh()->erp_error);
    }
}
