<?php

namespace Tests\Feature;

use App\Jobs\SyncProductsJob;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductCost;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\SyncLog;
use App\Models\User;
use App\Services\Integrations\OdooService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OdooProductSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // No DNS in tests: every hostname resolves to one public address.
        OdooService::$resolver = fn (string $host): array => ['93.184.216.34'];
    }

    protected function tearDown(): void
    {
        OdooService::$resolver = null;
        parent::tearDown();
    }

    private function odooStore(string $domain): Store
    {
        $user = User::factory()->create();
        $organization = $this->makeOrganization($user);
        $store = Store::create([
            'organization_id' => $organization->id,
            'name' => 'My Odoo',
            'platform' => 'odoo',
            'domain' => $domain,
            'status' => 'syncing',
        ]);
        $store->integration()->create([
            'access_token' => 'odoo-api-key',
            'refresh_token' => 'owner@example.com',
            'shop_domain' => $domain,
        ]);

        return $store;
    }

    public function test_products_are_imported_over_the_classic_json_rpc_api(): void
    {
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/json/2/')) {
                return Http::response('Not found', 404); // an Odoo older than 19
            }
            $params = $request['params'];
            if ($params['service'] === 'common') {
                return Http::response(['jsonrpc' => '2.0', 'result' => 7]);
            }
            [$db, $uid, $key, $model] = $params['args'];
            $this->assertSame(['acme', 7, 'odoo-api-key'], [$db, $uid, $key]);

            return Http::response(['jsonrpc' => '2.0', 'result' => $model === 'product.template'
                ? [
                    ['id' => 1, 'name' => 'Oud Al Layl', 'default_code' => 'OUD-50', 'barcode' => false, 'list_price' => 220.0, 'description_sale' => 'Evening oud'],
                    ['id' => 2, 'name' => 'Linen mist', 'default_code' => false, 'barcode' => false, 'list_price' => 31.0, 'description_sale' => false],
                ]
                : [
                    ['id' => 11, 'product_tmpl_id' => [1, 'Oud Al Layl'], 'display_name' => 'Oud Al Layl (50ml)', 'default_code' => 'OUD-50', 'barcode' => false, 'lst_price' => 220.0, 'qty_available' => 12.0, 'standard_price' => 96.0],
                    ['id' => 21, 'product_tmpl_id' => [2, 'Linen mist'], 'display_name' => 'Linen mist', 'default_code' => false, 'barcode' => '6281000000017', 'lst_price' => 31.0, 'qty_available' => 3.0],
                ]]);
        });

        $store = $this->odooStore('erp.example.com?db=acme');
        (new SyncProductsJob($store))->handle();

        $this->assertSame('connected', $store->fresh()->status);
        $oud = Product::where('sku', 'OUD-50')->firstOrFail();
        $this->assertSame('Oud Al Layl', $oud->name);
        $this->assertEquals(220, $oud->price);
        $this->assertEquals(12, $oud->stock);
        // No internal reference on the template: the variant's barcode stands in.
        $this->assertDatabaseHas('products', ['sku' => '6281000000017', 'name' => 'Linen mist', 'description' => null]);
        $this->assertSame(2, ProductVariant::count());
        $this->assertDatabaseHas('platform_products', ['store_id' => $store->id, 'external_id' => '11']);

        // The cost price comes across once, and a hand-entered cost is left alone afterwards.
        $this->assertDatabaseHas('product_costs', ['sku' => 'OUD-50', 'unit_cost' => 96, 'source' => 'api']);
        $this->assertDatabaseMissing('product_costs', ['sku' => '6281000000017']);
        ProductCost::where('sku', 'OUD-50')->update(['source' => 'manual', 'unit_cost' => 80]);
        (new SyncProductsJob($store))->handle();
        $this->assertSame(1, ProductCost::where('sku', 'OUD-50')->count());
        $this->assertEquals(80, ProductCost::where('sku', 'OUD-50')->value('unit_cost'));
    }

    public function test_odoo_19_is_read_with_the_api_key_alone(): void
    {
        Http::fake(function (Request $request) {
            $this->assertSame('Bearer odoo-api-key', $request->header('Authorization')[0]);
            if (str_ends_with($request->url(), '/res.users/context_get')) {
                return Http::response(['lang' => 'en_US']);
            }

            return Http::response(str_contains($request->url(), 'product.template')
                ? [['id' => 5, 'name' => 'Amber candle', 'default_code' => 'AMB-220', 'barcode' => false, 'list_price' => 115.0, 'description_sale' => false]]
                : [['id' => 50, 'product_tmpl_id' => [5, 'Amber candle'], 'display_name' => 'Amber candle', 'default_code' => 'AMB-220', 'barcode' => false, 'lst_price' => 115.0, 'qty_available' => 17.0]]);
        });

        $store = $this->odooStore('acme.odoo.com');
        (new SyncProductsJob($store))->handle();

        $this->assertSame('connected', $store->fresh()->status);
        $this->assertDatabaseHas('products', ['sku' => 'AMB-220', 'stock' => 17]);
    }

    public function test_a_sync_without_stock_rights_says_so(): void
    {
        Http::fake(function (Request $request) {
            if (str_ends_with($request->url(), '/res.users/context_get')) {
                return Http::response(['lang' => 'en_US']);
            }
            if (str_contains($request->url(), 'product.product') && in_array('qty_available', $request['fields'] ?? [], true)) {
                return Http::response(['message' => 'You are not allowed to access Quants'], 403);
            }

            return Http::response(str_contains($request->url(), 'product.template')
                ? [['id' => 5, 'name' => 'Amber candle', 'default_code' => 'AMB-220', 'barcode' => false, 'list_price' => 115.0, 'description_sale' => false]]
                : [['id' => 50, 'product_tmpl_id' => [5, 'Amber candle'], 'display_name' => 'Amber candle', 'default_code' => 'AMB-220', 'barcode' => false, 'lst_price' => 115.0]]);
        });

        $store = $this->odooStore('acme.odoo.com');
        (new SyncProductsJob($store))->handle();

        $this->assertSame('connected', $store->fresh()->status);
        $log = SyncLog::where('store_id', $store->id)->latest('id')->first();
        $this->assertSame('success', $log->status);
        $this->assertStringContainsString('stock on hand', $log->message);
    }

    public function test_pictures_are_copied_to_our_storage_and_only_fetched_again_when_changed(): void
    {
        Storage::fake('public');
        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';
        $svg = base64_encode('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $imageReads = 0;
        $writeDate = '2026-12-01 10:00:00';

        Http::fake(function (Request $request) use ($png, $svg, &$imageReads, &$writeDate) {
            if (str_ends_with($request->url(), '/res.users/context_get')) {
                return Http::response(['lang' => 'en_US']);
            }
            $fields = $request['fields'] ?? [];
            if (str_contains($request->url(), 'product.template')) {
                if ($fields === ['image_512']) {
                    $imageReads++;

                    return Http::response([['id' => 5, 'image_512' => $png], ['id' => 6, 'image_512' => $svg], ['id' => 7, 'image_512' => false]]);
                }
                if ($fields === ['write_date']) {
                    return Http::response([['id' => 5, 'write_date' => $writeDate], ['id' => 6, 'write_date' => $writeDate], ['id' => 7, 'write_date' => $writeDate]]);
                }

                return Http::response([
                    ['id' => 5, 'name' => 'Amber candle', 'default_code' => 'AMB', 'barcode' => false, 'list_price' => 115.0, 'description_sale' => false],
                    ['id' => 6, 'name' => 'Svg thing', 'default_code' => 'SVG', 'barcode' => false, 'list_price' => 5.0, 'description_sale' => false],
                    ['id' => 7, 'name' => 'Mist', 'default_code' => 'MST', 'barcode' => false, 'list_price' => 9.0, 'description_sale' => false],
                ]);
            }
            if (str_contains($request->url(), 'product.product')) {
                return Http::response([
                    ['id' => 50, 'product_tmpl_id' => [5, 'Amber candle'], 'display_name' => 'Amber candle', 'default_code' => 'AMB', 'barcode' => false, 'lst_price' => 115.0, 'qty_available' => 1.0],
                    ['id' => 60, 'product_tmpl_id' => [6, 'Svg thing'], 'display_name' => 'Svg thing', 'default_code' => 'SVG', 'barcode' => false, 'lst_price' => 5.0, 'qty_available' => 1.0],
                    ['id' => 70, 'product_tmpl_id' => [7, 'Mist'], 'display_name' => 'Mist', 'default_code' => 'MST', 'barcode' => false, 'lst_price' => 9.0, 'qty_available' => 1.0],
                ]);
            }

            return Http::response([]);
        });

        $store = $this->odooStore('acme.odoo.com');
        // Mist already has a picture someone uploaded in Hubby; Odoo has none for it.
        Product::create(['organization_id' => $store->organization_id, 'name' => 'Mist', 'sku' => 'MST', 'price' => 9, 'stock' => 1, 'image_url' => 'https://hubby.test/storage/products/own.jpg']);
        (new SyncProductsJob($store))->handle(); // the picture job runs right after, on the sync queue

        $amber = Product::where('sku', 'AMB')->first()->image_url;
        $this->assertStringContainsString('/storage/products/odoo/'.$store->organization_id.'/', $amber);
        Storage::disk('public')->assertExists(substr($amber, strpos($amber, '/storage/') + 9));
        $this->assertNull(Product::where('sku', 'SVG')->first()->image_url, 'An SVG is never stored.');
        $this->assertSame('https://hubby.test/storage/products/own.jpg', Product::where('sku', 'MST')->first()->image_url);
        $this->assertSame(1, $imageReads);

        // Nothing changed in Odoo: the next sync keeps the pictures and asks for none.
        (new SyncProductsJob($store))->handle();
        $this->assertSame($amber, Product::where('sku', 'AMB')->first()->image_url);
        $this->assertSame(1, $imageReads);

        // A template edited in Odoo is asked for again.
        $writeDate = '2026-12-02 09:00:00';
        (new SyncProductsJob($store))->handle();
        $this->assertSame(2, $imageReads);
    }

    public function test_categories_come_from_odoo_with_their_parents(): void
    {
        $categories = [
            ['id' => 1, 'name' => 'All', 'complete_name' => 'All', 'parent_id' => false],
            ['id' => 9, 'name' => 'Laptops', 'complete_name' => 'All / Laptops', 'parent_id' => [1, 'All']],
        ];
        Http::fake(function (Request $request) use (&$categories) {
            if (str_ends_with($request->url(), '/res.users/context_get')) {
                return Http::response(['lang' => 'en_US']);
            }
            if (str_contains($request->url(), 'product.category')) {
                return Http::response($categories);
            }

            return Http::response(str_contains($request->url(), 'product.template')
                ? [['id' => 5, 'name' => 'Laptop 250', 'default_code' => 'LT-250', 'barcode' => false, 'list_price' => 2880.0, 'description_sale' => false, 'categ_id' => [9, 'All / Laptops']]]
                : [['id' => 50, 'product_tmpl_id' => [5, 'Laptop 250'], 'display_name' => 'Laptop 250', 'default_code' => 'LT-250', 'barcode' => false, 'lst_price' => 2880.0, 'qty_available' => 3.0]]);
        });

        $store = $this->odooStore('acme.odoo.com');
        (new SyncProductsJob($store))->handle();

        $laptops = Category::where('name', 'All / Laptops')->firstOrFail();
        $this->assertSame('All', $laptops->parent->name);
        $this->assertSame($laptops->id, Product::where('sku', 'LT-250')->value('category_id'));

        // Renamed in Odoo: the same category is updated, not duplicated.
        $categories[1]['complete_name'] = 'All / Notebooks';
        (new SyncProductsJob($store))->handle();
        $this->assertSame(2, Category::count());
        $this->assertSame('All / Notebooks', $laptops->fresh()->name);
    }

    public function test_a_channel_sale_becomes_a_confirmed_sale_order_once(): void
    {
        $calls = [];
        $existing = [];
        Http::fake(function (Request $request) use (&$calls, &$existing) {
            if (str_contains($request->url(), '/json/2/')) {
                return Http::response('Not found', 404); // Odoo 18: the classic API
            }
            $params = $request['params'];
            if ($params['service'] === 'common') {
                return Http::response(['jsonrpc' => '2.0', 'result' => 7]);
            }
            [, , , $model, $method, $args] = $params['args'];
            $calls[] = "{$model}.{$method}";
            $result = match ("{$model}.{$method}") {
                'sale.order.search_read' => $existing,
                'res.partner.search_read' => [],
                'res.partner.create' => 12,
                'sale.order.create' => 99,
                default => true,
            };
            if ("{$model}.{$method}" === 'sale.order.create') {
                $this->assertSame(12, $args[0]['partner_id']);
                $this->assertSame('Trendyol TY-1', $args[0]['client_order_ref']);
                $this->assertSame([0, 0, ['product_id' => 501, 'product_uom_qty' => 2, 'price_unit' => 2880.0]], $args[0]['order_line'][0]);
            }
            if ("{$model}.{$method}" === 'sale.order.action_confirm') {
                $this->assertSame([[99]], $args);
            }

            return Http::response(['jsonrpc' => '2.0', 'result' => $result]);
        });

        $store = $this->odooStore('erp.example.com?db=acme');
        $order = new Order(['external_id' => 'TY-1']);
        $lines = [['erp_product_id' => '501', 'quantity' => 2, 'price' => 2880.0, 'name' => 'LT-1']];

        $this->assertSame('99', app(OdooService::class)->writeSaleOrder($store, $order, 'Trendyol', $lines));
        $this->assertSame(['sale.order.search_read', 'res.partner.search_read', 'res.partner.create', 'sale.order.create', 'sale.order.action_confirm'], $calls);

        // Already written (a retry after a timeout): found by its reference, nothing new is made.
        $calls = [];
        $existing = [['id' => 99, 'state' => 'sale']];
        $this->assertSame('99', (new OdooService)->writeSaleOrder($store, $order, 'Trendyol', $lines));
        $this->assertSame(['sale.order.search_read'], $calls);
    }

    public function test_a_channel_product_is_created_in_odoo_tracked_and_found_again(): void
    {
        $calls = [];
        $existing = [];
        Http::fake(function (Request $request) use (&$calls, &$existing) {
            if (str_contains($request->url(), '/json/2/')) {
                return Http::response('Not found', 404);
            }
            $params = $request['params'];
            if ($params['service'] === 'common') {
                return Http::response(['jsonrpc' => '2.0', 'result' => 7]);
            }
            [, , , $model, $method, $args] = $params['args'];
            $calls[] = "{$model}.{$method}";
            if ("{$model}.{$method}" === 'product.template.create' && isset($args[0]['is_storable'])) {
                // Odoo 17 has no is_storable.
                return Http::response(['jsonrpc' => '2.0', 'error' => ['message' => 'Odoo Server Error', 'data' => ['message' => "Invalid field 'is_storable' on model 'product.template'"]]]);
            }
            if ("{$model}.{$method}" === 'product.template.create') {
                $this->assertSame(['name' => 'Mouse', 'default_code' => 'NEW-1', 'list_price' => 50.0, 'sale_ok' => true, 'type' => 'product'], $args[0]);
            }
            $result = match ("{$model}.{$method}") {
                'product.product.search_read' => str_contains(json_encode($args), 'product_tmpl_id') ? [['id' => 88]] : $existing,
                'product.template.create' => 41,
                default => true,
            };

            return Http::response(['jsonrpc' => '2.0', 'result' => $result]);
        });
        $store = $this->odooStore('erp.example.com?db=acme');

        $this->assertSame('88', app(OdooService::class)->createProduct($store, 'NEW-1', 'Mouse', 50.0));
        $this->assertSame(['product.product.search_read', 'product.template.create', 'product.template.create', 'product.product.search_read'], $calls);

        $calls = [];
        $existing = [['id' => 88]];
        $this->assertSame('88', (new OdooService)->createProduct($store, 'NEW-1', 'Mouse', 50.0));
        $this->assertSame(['product.product.search_read'], $calls, 'Already there: nothing is made twice.');
    }

    public function test_a_rejected_key_marks_the_store_as_failed_with_a_reason(): void
    {
        Http::fake(['*' => Http::response(['message' => 'Invalid apikey'], 401)]);

        $store = $this->odooStore('acme.odoo.com');
        (new SyncProductsJob($store))->handle();

        $this->assertSame('error', $store->fresh()->status);
        $this->assertDatabaseHas('sync_logs', ['store_id' => $store->id, 'status' => 'failed']);
        $this->assertSame(0, Product::count());
    }

    public function test_an_internal_address_is_never_called(): void
    {
        Http::fake();

        foreach (['127.0.0.1', '10.0.0.5', '169.254.169.254', 'erp.example.com:8069', 'user@erp.example.com', 'erp.example.com/admin'] as $domain) {
            OdooService::$resolver = fn (string $host): array => [filter_var($host, FILTER_VALIDATE_IP) ? $host : '93.184.216.34'];
            $store = $this->odooStore($domain);
            (new SyncProductsJob($store))->handle();
            $this->assertSame('error', $store->fresh()->status, $domain);
        }

        // A public name that resolves to a private address is refused as well.
        OdooService::$resolver = fn (string $host): array => ['192.168.1.20'];
        $store = $this->odooStore('erp.example.com');
        (new SyncProductsJob($store))->handle();
        $this->assertSame('error', $store->fresh()->status);

        Http::assertNothingSent();
    }
}
