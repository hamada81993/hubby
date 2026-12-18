<?php

namespace Tests\Feature;

use App\Models\PlatformProduct;
use App\Models\Product;
use App\Models\ProductCost;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The products table pages through every product, and the cards above it count and filter. */
class ProductListSummaryTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $role = 'owner'): array
    {
        $owner = User::factory()->create();
        $org = $this->makeOrganization($owner);
        $owner->organizations()->attach($org->id, ['role' => 'owner']);
        $user = $owner;
        if ($role !== 'owner') {
            $user = User::factory()->create();
            $user->organizations()->attach($org->id, ['role' => $role]);
        }

        return [$org, ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken, 'X-Organization-Id' => $org->id]];
    }

    private function product($org, string $sku, float $price, int $stock): Product
    {
        $product = Product::create(['organization_id' => $org->id, 'name' => $sku, 'sku' => $sku, 'price' => $price, 'stock' => $stock]);
        ProductVariant::create(['organization_id' => $org->id, 'product_id' => $product->id, 'name' => $sku, 'sku' => $sku, 'price' => $price, 'stock' => $stock]);

        return $product;
    }

    public function test_cards_count_and_filter_the_table_and_price_the_stock_at_cost(): void
    {
        [$org, $headers] = $this->member();
        $this->product($org, 'OK-1', 100, 40);
        $this->product($org, 'EMPTY', 50, 0);
        $this->product($org, 'LOW', 20, 3);
        $this->product($org, 'FREE', 0, 30);
        $this->product($org, 'ODOO-77', 10, 5); // a SKU Hubby made up because Odoo had none
        ProductCost::create(['organization_id' => $org->id, 'sku' => 'OK-1', 'unit_cost' => 60, 'valid_from' => '2026-01-01']);
        ProductCost::create(['organization_id' => $org->id, 'sku' => 'LOW', 'unit_cost' => 10, 'valid_from' => '2026-01-01']);
        // Another merchant's products are never counted.
        [$other] = $this->member();
        $this->product($other, 'THEIRS', 0, 0);

        $this->app['auth']->forgetGuards();
        $this->withHeaders($headers)->getJson('/api/products/summary')->assertOk()->assertJson([
            'total' => 5, 'out_of_stock' => 1, 'low_stock' => 2, 'no_price' => 1, 'no_sku' => 1,
            // 40 × 60 + 3 × 10; FREE (30) and ODOO-77 (5) have no cost.
            'stock_value' => ['value' => 2430, 'priced_units' => 43, 'unpriced_units' => 35],
        ]);

        $skus = fn (string $filter) => collect($this->withHeaders($headers)->getJson('/api/products?filter='.$filter)->assertOk()->json('data'))->pluck('sku')->all();
        $this->assertSame(['EMPTY'], $skus('out_of_stock'));
        $this->assertSame(['LOW', 'ODOO-77'], $skus('low_stock'));
        $this->assertSame(['FREE'], $skus('no_price'));
        $this->assertSame(['ODOO-77'], $skus('no_sku'));
        $this->withHeaders($headers)->getJson('/api/products?filter=nope')->assertStatus(422);
    }

    public function test_the_table_pages_through_every_product_with_a_total(): void
    {
        [$org, $headers] = $this->member();
        foreach (range(1, 120) as $i) {
            Product::create(['organization_id' => $org->id, 'name' => "P$i", 'sku' => "P$i", 'price' => 1, 'stock' => 1]);
        }

        $this->withHeaders($headers)->getJson('/api/products?per_page=50&page=3')->assertOk()
            ->assertJson(['total' => 120, 'from' => 101, 'to' => 120, 'last_page' => 3])
            ->assertJsonPath('data.0.sku', 'P101');
    }

    public function test_the_table_sorts_by_a_column_either_way(): void
    {
        [$org, $headers] = $this->member();
        $this->product($org, 'B', 50, 1);
        $this->product($org, 'A', 200, 9);
        $this->product($org, 'C', 10, 4);

        $skus = fn (string $query) => collect($this->withHeaders($headers)->getJson('/api/products?'.$query)->assertOk()->json('data'))->pluck('sku')->all();
        $this->assertSame(['A', 'B', 'C'], $skus('sort=price&direction=desc'));
        $this->assertSame(['C', 'B', 'A'], $skus('sort=price&direction=asc'));
        $this->assertSame(['A', 'C', 'B'], $skus('sort=stock&direction=desc'));
        $this->assertSame(['A', 'B', 'C'], $skus('sort=sku'));
        $this->withHeaders($headers)->getJson('/api/products?sort=id;drop')->assertStatus(422);
    }

    public function test_products_on_no_store_are_counted_and_listed(): void
    {
        [$org, $headers] = $this->member();
        $store = Store::create(['organization_id' => $org->id, 'name' => 'Odoo', 'platform' => 'odoo', 'status' => 'connected']);
        $linked = $this->product($org, 'LINKED', 10, 1);
        PlatformProduct::create(['product_variant_id' => $linked->variants()->first()->id, 'store_id' => $store->id, 'external_id' => '1']);
        $this->product($org, 'LEFTOVER', 0, 0);

        $this->withHeaders($headers)->getJson('/api/products/summary')->assertOk()->assertJsonPath('unlinked', 1);
        $this->assertSame(['LEFTOVER'], collect($this->withHeaders($headers)->getJson('/api/products?filter=unlinked')->json('data'))->pluck('sku')->all());
    }

    public function test_stock_value_is_hidden_from_those_who_may_not_see_costs(): void
    {
        [$org, $headers] = $this->member('viewer');
        $this->product($org, 'OK-1', 100, 40);

        $this->withHeaders($headers)->getJson('/api/products/summary')->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('stock_value', null);
    }
}
