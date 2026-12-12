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

class ChannelPricingTest extends TestCase
{
    use RefreshDatabase;

    private function setUpShop(string $role = 'owner'): array
    {
        $owner = User::factory()->create();
        $org = $this->makeOrganization($owner);
        $owner->organizations()->attach($org->id, ['role' => 'owner']);
        $user = $owner;
        if ($role !== 'owner') {
            $user = User::factory()->create();
            $user->organizations()->attach($org->id, ['role' => $role]);
        }
        $headers = ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken, 'X-Organization-Id' => $org->id];
        $store = Store::create(['organization_id' => $org->id, 'name' => 'Trendyol', 'platform' => 'trendyol', 'status' => 'connected']);
        $product = Product::create(['organization_id' => $org->id, 'name' => 'Mug', 'sku' => 'MUG', 'price' => 10, 'stock' => 5]);
        $variant = ProductVariant::create(['organization_id' => $org->id, 'product_id' => $product->id, 'name' => 'Mug', 'sku' => 'MUG', 'price' => 10, 'stock' => 5]);
        PlatformProduct::create(['product_variant_id' => $variant->id, 'store_id' => $store->id, 'external_id' => 'T-1']);
        ProductCost::create([
            'organization_id' => $org->id, 'product_variant_id' => $variant->id, 'product_id' => $product->id, 'sku' => 'MUG',
            'method' => 'fixed', 'unit_cost' => 5, 'landed_unit_cost' => 5, 'landed_unit_cost_base' => 5,
            'currency' => 'SAR', 'valid_from' => now()->subDay()->toDateString(),
        ]);

        return [$headers, $store, $variant];
    }

    private function hanisExampleRules(array $headers): void
    {
        $this->withHeaders($headers)->postJson('/api/pricing/fee-rules', ['platform' => 'trendyol', 'type' => 'commission', 'basis' => 'percent_of_item', 'rate' => 10])->assertCreated();
        $this->withHeaders($headers)->postJson('/api/pricing/fee-rules', ['platform' => 'trendyol', 'type' => 'shipping', 'basis' => 'flat_per_order', 'rate' => 11])->assertCreated();
    }

    public function test_a_price_under_the_fees_and_cost_is_flagged_as_a_loss_with_the_price_that_breaks_even()
    {
        [$headers, $store] = $this->setUpShop();
        $this->hanisExampleRules($headers);

        // 10 SAR with VAT inside: 8.70 net, 1.00 commission, 11 shipping, 5 cost.
        $row = $this->withHeaders($headers)->getJson("/api/pricing/stores/{$store->id}")->assertOk()
            ->assertJsonPath('counts.loss', 1)
            ->json('rows.0');

        $this->assertSame('loss', $row['status']);
        $this->assertEquals(8.7, $row['net_price']);
        $this->assertEquals(12.0, $row['fees_total']);
        $this->assertEquals(-8.3, $row['profit']);
        // 16 fixed / (1/1.15 − 0.10) per riyal.
        $this->assertEquals(20.79, $row['break_even_price']);
        $this->assertGreaterThan($row['break_even_price'], $row['suggested_price']);
    }

    public function test_the_calculator_says_what_a_new_price_would_leave()
    {
        [$headers, $store, $variant] = $this->setUpShop();
        $this->hanisExampleRules($headers);

        $quote = $this->withHeaders($headers)->postJson('/api/pricing/quote', ['store_id' => $store->id, 'variant_id' => $variant->id, 'price' => 40])->assertOk()->json();

        // 34.78 net − 4.00 commission − 11 shipping − 5 cost.
        $this->assertEquals(14.78, $quote['profit']);
        $this->assertSame('ok', $quote['status']);
    }

    public function test_a_category_rule_only_applies_to_its_category()
    {
        [$headers, $store] = $this->setUpShop();
        $orgId = $headers['X-Organization-Id'];
        $other = \App\Models\Category::create(['organization_id' => $orgId, 'name' => 'Phones', 'slug' => 'phones']);
        $this->withHeaders($headers)->postJson('/api/pricing/fee-rules', ['platform' => 'trendyol', 'type' => 'commission', 'basis' => 'percent_of_item', 'rate' => 50, 'category_id' => $other->id])->assertCreated();

        $this->withHeaders($headers)->getJson("/api/pricing/stores/{$store->id}")->assertJsonPath('rows.0.fees_total', 0);
    }

    public function test_without_a_cost_the_product_is_marked_as_missing_its_cost()
    {
        [$headers, $store] = $this->setUpShop();
        ProductCost::query()->delete();

        $this->withHeaders($headers)->getJson("/api/pricing/stores/{$store->id}")->assertJsonPath('rows.0.status', 'no_cost')->assertJsonPath('rows.0.profit', null);
    }

    public function test_someone_who_may_not_see_costs_cannot_open_pricing()
    {
        [$staff, $store, $variant] = $this->setUpShop('staff');

        $this->withHeaders($staff)->getJson("/api/pricing/stores/{$store->id}")->assertForbidden();
        $this->withHeaders($staff)->getJson('/api/pricing/fee-rules')->assertForbidden();
        $this->withHeaders($staff)->postJson('/api/pricing/quote', ['store_id' => $store->id, 'variant_id' => $variant->id, 'price' => 10])->assertForbidden();
    }

    public function test_only_managers_change_fee_rules_and_never_another_organizations()
    {
        [$staff, $store] = $this->setUpShop('staff');
        $this->withHeaders($staff)->postJson('/api/pricing/fee-rules', ['platform' => 'trendyol', 'type' => 'commission', 'basis' => 'percent_of_item', 'rate' => 10])->assertForbidden();

        $this->app['auth']->forgetGuards();
        [$owner] = $this->setUpShop();
        $this->withHeaders($owner)->getJson("/api/pricing/stores/{$store->id}")->assertNotFound();
        $this->withHeaders($owner)->postJson('/api/pricing/fee-rules', ['platform' => 'trendyol', 'type' => 'commission', 'basis' => 'percent_of_item', 'rate' => 120])->assertStatus(422);
    }
}
