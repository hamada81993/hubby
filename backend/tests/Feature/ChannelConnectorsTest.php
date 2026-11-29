<?php

namespace Tests\Feature;

use App\Jobs\SyncOrdersJob;
use App\Jobs\SyncProductsJob;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use App\Services\Integrations\AmazonService;
use App\Services\Integrations\SallaService;
use App\Services\Integrations\ShopifyService;
use App\Services\Integrations\WooCommerceService;
use App\Services\Integrations\ZidService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Each sales channel pulled and pushed over its API: orders with their lines, products with
 * their variants, and stock and price sent by SKU. HTTP is faked from the platforms' documented
 * shapes.
 */
class ChannelConnectorsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Queue::fake();
    }

    private function store(string $platform, array $integration, array $extra = []): Store
    {
        $org = $this->makeOrganization(User::factory()->create());
        $store = Store::create(['organization_id' => $org->id, 'name' => ucfirst($platform), 'platform' => $platform, 'status' => 'connected'] + $extra);
        $store->integration()->create($integration);

        return $store->fresh('integration');
    }

    public function test_woocommerce_orders_products_stock_and_price(): void
    {
        $store = $this->store('woocommerce', ['access_token' => 'ck_1', 'refresh_token' => 'cs_1'], ['domain' => 'shop.example.com']);
        Http::fake([
            'shop.example.com/wp-json/wc/v3/orders*' => Http::response([[
                'id' => 77, 'status' => 'processing', 'total' => '150.00', 'currency' => 'SAR', 'date_created_gmt' => '2026-11-28T09:00:00',
                'billing' => ['first_name' => 'Sara', 'last_name' => 'A', 'email' => 'sara@example.com'],
                'line_items' => [['id' => 1, 'name' => 'Oud', 'sku' => 'OUD-50', 'quantity' => 2, 'price' => 75]],
            ]]),
            'shop.example.com/wp-json/wc/v3/products/9/variations*' => Http::response([
                ['id' => 91, 'sku' => 'TEE-S', 'price' => '40', 'stock_quantity' => 3, 'attributes' => [['option' => 'S']]],
                ['id' => 92, 'sku' => 'TEE-M', 'price' => '40', 'stock_quantity' => 5, 'attributes' => [['option' => 'M']]],
            ]),
            'shop.example.com/wp-json/wc/v3/products?sku=TEE-M' => Http::response([['id' => 92, 'type' => 'variation', 'parent_id' => 9]]),
            'shop.example.com/wp-json/wc/v3/products?sku=OUD-50' => Http::response([['id' => 8, 'type' => 'simple']]),
            'shop.example.com/wp-json/wc/v3/products/*' => Http::response(['id' => 1]),
            'shop.example.com/wp-json/wc/v3/products*' => Http::response([
                ['id' => 8, 'type' => 'simple', 'name' => 'Oud', 'sku' => 'OUD-50', 'price' => '75', 'stock_quantity' => 10, 'images' => []],
                ['id' => 9, 'type' => 'variable', 'name' => 'Tee', 'sku' => 'TEE', 'price' => '40', 'stock_quantity' => null, 'images' => []],
            ]),
        ]);

        (new SyncOrdersJob($store, null, null, true))->handle();
        $order = Order::where('store_id', $store->id)->sole();
        $this->assertSame(['77', 'processing', 'Sara A'], [$order->external_id, $order->status, $order->customer_name]);
        $this->assertSame('OUD-50', $order->items()->sole()->sku);
        // The pull asks only for what changed, and signs with the consumer key and secret.
        Http::assertSent(fn ($r) => str_contains($r->url(), '/orders?') && str_contains($r->url(), 'modified_after=')
            && $r->hasHeader('Authorization', 'Basic '.base64_encode('ck_1:cs_1')));

        (new SyncProductsJob($store))->handle();
        $this->assertEqualsCanonicalizing(['OUD-50', 'TEE-S', 'TEE-M'], ProductVariant::pluck('sku')->all());

        $woo = new WooCommerceService;
        $this->assertTrue($woo->updateInventory($store, 'TEE-M', 4));
        Http::assertSent(fn ($r) => $r->method() === 'PUT' && str_ends_with($r->url(), '/products/9/variations/92')
            && $r['stock_quantity'] === 4 && $r['manage_stock'] === true);
        $this->assertTrue($woo->updatePrice($store, 'OUD-50', 80));
        Http::assertSent(fn ($r) => $r->method() === 'PUT' && str_ends_with($r->url(), '/products/8') && $r['regular_price'] === '80.00');
    }

    public function test_zid_sends_both_tokens_and_reads_orders_with_their_products(): void
    {
        $store = $this->store('zid', ['access_token' => 'AUTH', 'refresh_token' => 'MANAGER', 'shop_domain' => '555']);
        Http::fake([
            'api.zid.sa/v1/managers/store/orders*' => Http::response(['orders' => [[
                'id' => 9001, 'order_status' => ['code' => 'new'], 'order_total' => '99.00', 'currency_code' => 'SAR',
                'customer' => ['name' => 'Omar', 'email' => 'omar@example.com'], 'created_at' => '2026-11-28 10:00:00',
                'products' => [['id' => 'p1', 'name' => ['ar' => 'عود', 'en' => 'Oud'], 'sku' => 'OUD-50', 'quantity' => 1, 'price' => 99]],
            ]]]),
            'api.zid.sa/v1/products/abc/' => Http::response([], 200),
            'api.zid.sa/v1/products/*' => Http::response(['results' => [
                ['id' => 'abc', 'sku' => 'OUD-50', 'name' => ['en' => 'Oud'], 'price' => 99, 'quantity' => 7, 'images' => []],
            ]]),
        ]);

        (new SyncOrdersJob($store, null, null, true))->handle();
        $order = Order::where('store_id', $store->id)->sole();
        $this->assertSame(['9001', 'new', 'Omar'], [$order->external_id, $order->status, $order->customer_name]);
        $this->assertSame(['Oud', 'OUD-50'], [$order->items()->sole()->name, $order->items()->sole()->sku]);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'payload_type=default') && str_contains($r->url(), 'date_attribute=updated_at')
            && $r->hasHeader('Authorization', 'Bearer AUTH') && $r->hasHeader('X-Manager-Token', 'MANAGER') && $r->hasHeader('Store-Id', '555'));

        $this->assertTrue((new ZidService)->updateInventory($store, 'OUD-50', 3));
        Http::assertSent(fn ($r) => $r->method() === 'PATCH' && str_ends_with($r->url(), '/products/abc/') && $r['quantity'] === 3);
    }

    public function test_salla_reads_order_lines_once_and_sets_stock_and_price_by_sku(): void
    {
        $store = $this->store('salla', ['access_token' => 'TOKEN']);
        Http::fake([
            'api.salla.dev/admin/v2/orders/items*' => Http::response(['data' => [
                ['id' => 1, 'name' => 'Oud', 'sku' => 'OUD-50', 'quantity' => 2, 'amounts' => ['price_without_tax' => ['amount' => 50]]],
            ]]),
            'api.salla.dev/admin/v2/orders*' => Http::response(['data' => [[
                'id' => 3001, 'status' => ['name' => 'under_review'], 'amounts' => ['total' => ['amount' => 100, 'currency' => 'SAR']],
                'customer' => ['first_name' => 'Lina', 'last_name' => 'K', 'email' => 'lina@example.com'], 'date' => ['date' => '2026-11-28 08:00:00'],
            ]], 'pagination' => ['totalPages' => 1]]),
            'api.salla.dev/admin/v2/products/*' => Http::response(['status' => 201]),
        ]);

        (new SyncOrdersJob($store, null, null, true))->handle();
        (new SyncOrdersJob($store, null, null, true))->handle();

        $this->assertSame('OUD-50', Order::where('store_id', $store->id)->sole()->items()->sole()->sku);
        // The second pull found the order unchanged, so its lines were not asked for again.
        Http::assertSentCount(3);

        $salla = new SallaService;
        $this->assertTrue($salla->updateInventory($store, 'OUD-50', 6));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/products/quantities/bulk')
            && $r['products'][0] === ['identifer_type' => 'sku', 'identifer' => 'OUD-50', 'quantity' => 6, 'mode' => 'overwrite']);
        $this->assertTrue($salla->updatePrice($store, 'OUD-50', 55.5));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/products/sku/OUD-50/price') && $r['price'] === 55.5);
    }

    public function test_shopify_follows_pages_and_trades_app_keys_for_a_token(): void
    {
        $store = $this->store('shopify', ['access_token' => 'client-id', 'refresh_token' => 'client-secret', 'shop_domain' => 'demo.myshopify.com'], ['domain' => 'demo.myshopify.com']);
        $variant = fn (int $id, string $sku) => ['id' => $id, 'sku' => $sku, 'inventory_item_id' => $id + 1000];
        Http::fake([
            'demo.myshopify.com/admin/oauth/access_token' => Http::response(['access_token' => 'shpat_day', 'expires_in' => 86399]),
            'demo.myshopify.com/admin/api/*/products.json?page_info=two' => Http::response(['products' => [['id' => 2, 'variants' => [$variant(21, 'B')]]]]),
            'demo.myshopify.com/admin/api/*/products.json*' => Http::response(
                ['products' => [['id' => 1, 'variants' => [$variant(11, 'A')]]]],
                200,
                ['Link' => '<https://demo.myshopify.com/admin/api/2026-01/products.json?page_info=two>; rel="next"'],
            ),
            'demo.myshopify.com/admin/api/*/variants/21.json' => Http::response(['variant' => ['id' => 21]]),
        ]);

        $this->assertTrue((new ShopifyService)->updatePrice($store, 'B', 19.5));

        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/admin/oauth/access_token') && $r['grant_type'] === 'client_credentials');
        Http::assertSent(fn ($r) => $r->method() === 'PUT' && str_ends_with($r->url(), '/variants/21.json')
            && $r->hasHeader('X-Shopify-Access-Token', 'shpat_day') && $r['variant']['price'] === '19.50');
    }

    public function test_amazon_is_per_seller_and_per_country(): void
    {
        $store = $this->store('amazon', [
            'access_token' => json_encode(['client_id' => 'amzn1.app', 'client_secret' => 'secret']),
            'refresh_token' => 'Atzr|seller',
            'shop_domain' => 'A1SELLER',
        ], ['domain' => 'A1SELLER', 'market' => 'ae']);
        Http::fake([
            'api.amazon.com/auth/o2/token' => Http::response(['access_token' => 'Atza|hour', 'expires_in' => 3600]),
            'sellingpartnerapi-eu.amazon.com/orders/v0/orders/111-1/orderItems' => Http::response(['payload' => ['OrderItems' => [
                ['OrderItemId' => 'i1', 'Title' => 'Oud', 'SellerSKU' => 'AMZ-OUD', 'QuantityOrdered' => 2, 'ItemPrice' => ['Amount' => '200.00']],
            ]]]),
            'sellingpartnerapi-eu.amazon.com/orders/v0/orders*' => Http::response(['payload' => ['Orders' => [[
                'AmazonOrderId' => '111-1', 'OrderStatus' => 'Unshipped', 'PurchaseDate' => '2026-11-28T07:00:00Z',
                'OrderTotal' => ['Amount' => '200.00', 'CurrencyCode' => 'AED'],
            ]]]]),
            'sellingpartnerapi-eu.amazon.com/listings/*' => Http::response(['status' => 'ACCEPTED']),
        ]);

        (new SyncOrdersJob($store, null, null, true))->handle();
        $order = Order::where('store_id', $store->id)->sole();
        $this->assertSame(['111-1', 'unshipped', 'AED'], [$order->external_id, $order->status, $order->currency]);
        $this->assertSame(['AMZ-OUD', 2, 100.0], [$order->items()->sole()->sku, $order->items()->sole()->quantity, (float) $order->items()->sole()->price]);
        // The seller's own app keys and refresh token, and the UAE marketplace.
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/auth/o2/token') && $r['client_id'] === 'amzn1.app' && $r['refresh_token'] === 'Atzr|seller');
        Http::assertSent(fn ($r) => str_contains($r->url(), '/orders/v0/orders?') && str_contains($r->url(), 'MarketplaceIds=A2VIGQ35RCS4UG')
            && $r->hasHeader('x-amz-access-token', 'Atza|hour'));

        $amazon = new AmazonService;
        $this->assertTrue($amazon->updateInventory($store, 'AMZ-OUD', 9));
        Http::assertSent(fn ($r) => $r->method() === 'PATCH'
            && str_contains($r->url(), '/listings/2021-08-01/items/A1SELLER/AMZ-OUD?marketplaceIds=A2VIGQ35RCS4UG')
            && $r['patches'][0]['value'][0] === ['fulfillment_channel_code' => 'DEFAULT', 'quantity' => 9]);
        $this->assertTrue($amazon->updatePrice($store, 'AMZ-OUD', 120));
        Http::assertSent(fn ($r) => $r->method() === 'PATCH' && ($r['patches'][0]['value'][0]['currency'] ?? null) === 'AED');
    }
}
