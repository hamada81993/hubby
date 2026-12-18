<?php

namespace Tests\Feature;

use App\Jobs\SyncProductsJob;
use App\Jobs\WriteErpProductJob;
use App\Models\ChannelListing;
use App\Models\PlatformProduct;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use App\Services\Erp\WritesProducts;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Beside an ERP, a sales channel never renames, reprices or creates products by itself:
 * known products are linked, new ones are ignored, listed or created as the store says.
 */
class ChannelNewProductsTest extends TestCase
{
    use RefreshDatabase;

    private Store $odoo;

    private Store $trendyol;

    private ProductVariant $variant;

    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::factory()->create();
        $org = $this->makeOrganization($user);
        $user->organizations()->attach($org->id, ['role' => 'owner']);
        $this->headers = ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken, 'X-Organization-Id' => $org->id];
        $this->odoo = Store::create(['organization_id' => $org->id, 'name' => 'SPL Odoo', 'platform' => 'odoo', 'status' => 'connected', 'is_master' => true]);
        $this->trendyol = Store::create(['organization_id' => $org->id, 'name' => 'Trendyol', 'platform' => 'trendyol', 'status' => 'connected', 'push_scope' => 'all']);
        $product = Product::create(['organization_id' => $org->id, 'name' => 'Laptop (Odoo name)', 'sku' => 'LT', 'price' => 2880]);
        $this->variant = $product->variants()->create(['sku' => 'LT', 'price' => 2880, 'stock' => 10]);
        PlatformProduct::create(['product_variant_id' => $this->variant->id, 'store_id' => $this->odoo->id, 'external_id' => '501']);
    }

    private function trendyolSync(array $products): void
    {
        $job = new class($this->trendyol, $products) extends SyncProductsJob
        {
            public function __construct(Store $store, private array $products)
            {
                parent::__construct($store);
            }

            protected function getService()
            {
                return new class($this->products)
                {
                    public function __construct(private array $products) {}

                    public function fetchProducts($store)
                    {
                        return $this->products;
                    }
                };
            }
        };
        $job->handle();
    }

    private function item(string $id, string $sku, string $name, float $price): array
    {
        return ['id' => $id, 'title' => $name, 'stockCode' => $sku, 'barcode' => $sku, 'salePrice' => $price, 'quantity' => 3];
    }

    public function test_a_channel_never_renames_or_reprices_what_the_erp_owns(): void
    {
        Queue::fake();
        $this->trendyolSync([$this->item('ty-1', 'LT', 'Laptop (Trendyol name)', 999)]);

        $this->variant->refresh();
        $this->assertSame('Laptop (Odoo name)', $this->variant->product->name);
        $this->assertEquals(2880, $this->variant->price);
        $this->assertSame(10, $this->variant->stock);
        $this->assertSame('ty-1', PlatformProduct::where('store_id', $this->trendyol->id)->value('external_id'), 'It is linked.');
        $this->assertSame(0, ChannelListing::count());
    }

    public function test_a_new_product_is_listed_for_review_by_default_and_not_created(): void
    {
        Queue::fake();
        $this->trendyolSync([$this->item('ty-2', 'NEW-1', 'Mouse', 50)]);

        $this->assertSame('review', $this->trendyol->fresh()->newProductsMode());
        $this->assertSame(1, Product::count());
        $listing = ChannelListing::firstOrFail();
        $this->assertSame(['new', 'NEW-1', 'Mouse'], [$listing->status, $listing->sku, $listing->name]);

        $this->withHeaders($this->headers)->getJson('/api/channel-listings')->assertOk()
            ->assertJsonPath('data.0.name', 'Mouse')->assertJsonPath('counts.new', 1);
    }

    public function test_off_ignores_new_products(): void
    {
        $this->trendyol->update(['new_products' => 'off']);
        $this->trendyolSync([$this->item('ty-3', 'NEW-2', 'Cable', 10)]);

        $this->assertSame(0, ChannelListing::count());
        $this->assertSame(1, Product::count());
    }

    public function test_the_merchant_links_a_listing_to_a_product_with_another_code(): void
    {
        Queue::fake();
        $this->trendyolSync([$this->item('ty-4', 'TY-LAPTOP', 'Laptop', 2880)]);
        $listing = ChannelListing::firstOrFail();

        $this->withHeaders($this->headers)->postJson("/api/channel-listings/{$listing->id}/link", ['sku' => 'LT'])->assertOk();

        $this->assertSame('linked', $listing->fresh()->status);
        $link = PlatformProduct::where('store_id', $this->trendyol->id)->firstOrFail();
        $this->assertSame([$this->variant->id, 'ty-4', 'TY-LAPTOP'], [$link->product_variant_id, $link->external_id, $link->external_sku]);

        // Next time it is simply recognised.
        $this->trendyolSync([$this->item('ty-4', 'TY-LAPTOP', 'Laptop', 2880)]);
        $this->assertSame(1, ChannelListing::count());
    }

    public function test_create_makes_it_in_hubby_without_stock_and_sends_it_to_the_erp(): void
    {
        Queue::fake();
        $this->trendyolSync([$this->item('ty-5', 'NEW-3', 'Keyboard', 115)]);
        $listing = ChannelListing::firstOrFail();

        $this->withHeaders($this->headers)->postJson("/api/channel-listings/{$listing->id}/create")->assertOk();

        $variant = ProductVariant::where('sku', 'NEW-3')->firstOrFail();
        $this->assertSame(['Keyboard', 0], [$variant->product->name, $variant->stock]);
        $this->assertSame('created', $listing->fresh()->status);
        Queue::assertPushed(WriteErpProductJob::class, fn ($job) => $job->variantId === $variant->id);

        $erp = new class implements WritesProducts
        {
            public array $made = [];

            public function createProduct(Store $erp, string $sku, string $name, float $price): string
            {
                $this->made[] = [$sku, $name, $price];

                return '777';
            }
        };
        $job = new class($variant->id, $listing->id) extends WriteErpProductJob
        {
            public object $erp;

            protected function service(Store $erp): mixed
            {
                return $this->erp;
            }
        };
        $job->erp = $erp;
        $job->handle();
        $job->handle();

        $this->assertSame([['NEW-3', 'Keyboard', 115.0]], $erp->made, 'Made once, even when run twice.');
        $this->assertSame('777', PlatformProduct::where('store_id', $this->odoo->id)->where('product_variant_id', $variant->id)->value('external_id'));
    }

    public function test_auto_creates_new_ones_by_itself(): void
    {
        Queue::fake();
        $this->trendyol->update(['new_products' => 'auto']);
        $this->trendyolSync([$this->item('ty-6', 'NEW-4', 'Bag', 80)]);

        $this->assertTrue(ProductVariant::where('sku', 'NEW-4')->exists());
        $this->assertSame('created', ChannelListing::value('status'));
        Queue::assertPushed(WriteErpProductJob::class);
    }

    public function test_compare_now_runs_at_most_once_every_ten_minutes_per_store(): void
    {
        Queue::fake();
        $this->withHeaders($this->headers)->postJson("/api/stores/{$this->trendyol->id}/compare-products")->assertOk();
        $this->withHeaders($this->headers)->postJson("/api/stores/{$this->trendyol->id}/compare-products")->assertStatus(429);
        $this->withHeaders($this->headers)->postJson('/api/channel-listings/compare')->assertStatus(429);
        Queue::assertPushed(SyncProductsJob::class, 1);

        $this->travel(Store::COMPARE_THROTTLE + 1)->seconds();
        $this->withHeaders($this->headers)->postJson('/api/channel-listings/compare')->assertOk()->assertJsonPath('stores', 1);
        Queue::assertPushed(SyncProductsJob::class, 2);
    }

    public function test_the_nightly_comparison_skips_manual_stores(): void
    {
        Queue::fake();
        $manual = Store::create(['organization_id' => $this->trendyol->organization_id, 'name' => 'Noon', 'platform' => 'noon', 'status' => 'connected', 'products_compare' => 'manual']);
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => $e->description === 'compare-channel-products');
        $this->assertSame('0 3 * * *', $event->expression);
        $this->assertSame('Asia/Riyadh', $event->timezone);

        $event->run($this->app);

        Queue::assertPushed(SyncProductsJob::class, fn ($job) => (fn () => $this->store)->call($job)?->id === $this->trendyol->id);
        Queue::assertNotPushed(SyncProductsJob::class, fn ($job) => (fn () => $this->store)->call($job)?->id === $manual->id);
    }

    public function test_only_managers_decide(): void
    {
        $this->trendyolSync([$this->item('ty-7', 'NEW-5', 'Pen', 5)]);
        $listing = ChannelListing::firstOrFail();
        $staff = User::factory()->create();
        $staff->organizations()->attach($this->trendyol->organization_id, ['role' => 'member']);

        $this->withHeaders(['Authorization' => 'Bearer '.$staff->createToken('t')->plainTextToken, 'X-Organization-Id' => $this->trendyol->organization_id])
            ->postJson("/api/channel-listings/{$listing->id}/create")->assertForbidden();
    }
}
