<?php

namespace Tests\Feature;

use App\Models\PlatformProduct;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A product must only ever show the stores of its own organization. The old `stores` relation
 * joined listings on products.id, so a listing of another organization with the same id leaked
 * that organization's store into this product's row.
 */
class ProductStoreIsolationTest extends TestCase
{
    use RefreshDatabase;

    private function tenant(string $name): array
    {
        $user = User::factory()->create();
        $org = $this->makeOrganization($user, $name);
        $user->organizations()->attach($org->id, ['role' => 'owner']);

        return [$org, ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken, 'X-Organization-Id' => $org->id]];
    }

    private function product($org, string $sku): array
    {
        $product = Product::create(['organization_id' => $org->id, 'name' => $sku, 'sku' => $sku, 'price' => 10, 'stock' => 1]);
        $variant = ProductVariant::create(['organization_id' => $org->id, 'product_id' => $product->id, 'name' => $sku, 'sku' => $sku, 'price' => 10, 'stock' => 1]);

        return [$product, $variant];
    }

    public function test_products_and_inventory_show_only_the_organizations_own_stores()
    {
        [$a, $headersA] = $this->tenant('Hani');
        [$b, $headersB] = $this->tenant('Other merchant');

        // Organization A's product is created first, so it shares its id with B's first listing.
        [$productA] = $this->product($a, 'A-1');
        $odoo = Store::create(['organization_id' => $a->id, 'name' => 'Odoo', 'platform' => 'odoo', 'status' => 'connected']);

        [, $variantB] = $this->product($b, 'B-1');
        $shopB = Store::create(['organization_id' => $b->id, 'name' => 'Other Shopify', 'platform' => 'shopify', 'status' => 'connected']);
        $listingB = PlatformProduct::create(['product_variant_id' => $variantB->id, 'store_id' => $shopB->id, 'external_id' => 'x']);
        $this->assertSame($productA->id, $listingB->id, 'The ids line up the way the leak needed.');

        foreach (['/api/products' => 'data.0.stores', '/api/inventory' => '0.stores'] as $url => $path) {
            $this->withHeaders($headersA)->getJson($url)->assertOk()
                ->assertJsonPath($path, [])
                ->assertDontSee('Other Shopify');
            // A new request as the other merchant: drop the login the previous request left behind.
            $this->app['auth']->forgetGuards();
            $this->withHeaders($headersB)->getJson($url)->assertOk()
                ->assertJsonPath($path.'.0.name', 'Other Shopify');
            $this->app['auth']->forgetGuards();
        }

        $this->withHeaders($headersA)->getJson("/api/products/{$productA->id}")->assertOk()->assertDontSee('Other Shopify');
        $this->assertNotNull($odoo);
    }

    public function test_a_listing_pointing_at_another_organizations_store_is_not_shown()
    {
        [$a, $headersA] = $this->tenant('Hani');
        [$b] = $this->tenant('Other merchant');
        [$productA, $variantA] = $this->product($a, 'A-1');
        $foreign = Store::create(['organization_id' => $b->id, 'name' => 'Foreign Salla', 'platform' => 'salla', 'status' => 'connected']);
        PlatformProduct::create(['product_variant_id' => $variantA->id, 'store_id' => $foreign->id, 'external_id' => 'y']);

        $this->withHeaders($headersA)->getJson('/api/products')->assertOk()->assertDontSee('Foreign Salla');
        $this->withHeaders($headersA)->getJson("/api/products/{$productA->id}")->assertOk()->assertDontSee('Foreign Salla');
    }
}
