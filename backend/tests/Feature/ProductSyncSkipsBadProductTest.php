<?php

namespace Tests\Feature;

use App\Jobs\SyncProductsJob;
use App\Models\Product;
use App\Models\Store;
use App\Models\SyncLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductSyncSkipsBadProductTest extends TestCase
{
    use RefreshDatabase;

    private function runSync(array $products): SyncLog
    {
        $user = User::factory()->create();
        $org = $this->makeOrganization($user);
        $store = Store::create(['organization_id' => $org->id, 'name' => 'Salla', 'platform' => 'salla', 'status' => 'syncing']);
        $log = SyncLog::create(['store_id' => $store->id, 'type' => 'products', 'status' => 'queued']);

        $job = new class($store, $log->id) extends SyncProductsJob
        {
            public array $fake = [];

            protected function getService()
            {
                $products = $this->fake;

                return new class($products)
                {
                    public function __construct(private array $products) {}

                    public function fetchProducts($store): array
                    {
                        return $this->products;
                    }
                };
            }
        };
        $job->fake = $products;
        $job->handle();

        return $log->fresh();
    }

    public function test_one_broken_product_is_skipped_and_named_and_the_rest_are_saved()
    {
        $log = $this->runSync([
            ['id' => 1, 'name' => 'Good', 'sku' => 'G-1', 'price' => ['amount' => 10], 'quantity' => 3],
            ['name' => 'Broken, no id and no sku'],
        ]);

        $this->assertSame('success', $log->status);
        $this->assertStringContainsString('1 product(s) skipped', $log->message);
        $this->assertTrue(Product::where('sku', 'G-1')->exists());
    }

    public function test_a_name_longer_than_the_column_is_cut_not_refused()
    {
        $log = $this->runSync([['id' => 7, 'name' => str_repeat('ب', 400), 'sku' => 'LONG-1', 'price' => ['amount' => 5], 'quantity' => 1]]);

        $this->assertSame('success', $log->status);
        $this->assertSame(255, mb_strlen(Product::where('sku', 'LONG-1')->value('name')));
    }

    public function test_when_nothing_can_be_saved_the_sync_fails_with_the_first_reason()
    {
        $log = $this->runSync([['name' => 'Broken']]);

        $this->assertSame('failed', $log->status);
        $this->assertStringContainsString('No product could be saved', $log->message);
    }
}
