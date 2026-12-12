<?php

namespace Tests\Feature;

use App\Jobs\PushInventoryJob;
use App\Jobs\PushPricesJob;
use App\Jobs\SyncOrdersJob;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\SyncLog;
use App\Models\User;
use App\Services\Catalogue\DataSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class DataSourceTest extends TestCase
{
    use RefreshDatabase;

    protected $user;

    protected $organization;

    protected $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->organization = $this->makeOrganization($this->user);
        $this->user->organizations()->attach($this->organization->id, ['role' => 'owner']);
        $this->token = $this->user->createToken('test')->plainTextToken;
    }

    private function api()
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer '.$this->token,
            'X-Organization-Id' => $this->organization->id,
        ]);
    }

    private function connect(string $name = 'Woo')
    {
        return $this->api()->postJson('/api/stores/connect', [
            'name' => $name,
            'platform' => 'woocommerce',
            'domain' => 'https://'.strtolower($name).'.example.com',
            'access_token' => 'ck_test',
            'api_secret' => 'cs_test',
        ]);
    }

    private function store(array $attributes = []): Store
    {
        return Store::create(array_merge([
            'organization_id' => $this->organization->id,
            'name' => 'Channel',
            'platform' => 'woocommerce',
            'status' => 'connected',
        ], $attributes));
    }

    public function test_first_store_becomes_master_when_nothing_was_chosen()
    {
        Queue::fake();

        $this->connect()->assertCreated()->assertJsonPath('became_master', true)->assertJsonPath('store.is_master', true);
        $this->connect('Second')->assertCreated()->assertJsonPath('became_master', false);

        $this->assertSame('store', $this->organization->fresh()->data_source);
        $this->assertSame(1, Store::where('is_master', true)->count());
    }

    public function test_hubby_as_source_never_makes_a_store_master()
    {
        Queue::fake();
        $this->api()->putJson('/api/organization/data-source', ['data_source' => 'hubby'])->assertOk();

        $this->connect()->assertCreated()->assertJsonPath('became_master', false);
        $this->assertFalse(Store::first()->is_master);
    }

    public function test_erp_as_source_waits_for_the_erp_and_reads_only_when_it_feeds_channels_itself()
    {
        Queue::fake();
        $this->api()->putJson('/api/organization/data-source', ['data_source' => 'erp', 'erp_linked_to_channels' => true])
            ->assertOk()->assertJsonPath('erp_linked_to_channels', true);

        $this->connect()->assertCreated()->assertJsonPath('became_master', false);
        $channel = Store::first();
        $this->assertFalse($channel->is_master);
        $this->assertTrue($channel->orders_in);
        $this->assertFalse($channel->stock_out);
        $this->assertFalse($channel->prices_out);

        $odoo = $this->store(['name' => 'Odoo', 'platform' => 'odoo', 'status' => 'syncing']);
        $this->assertTrue(app(DataSource::class)->afterConnect($odoo));
        $this->assertTrue($odoo->fresh()->is_master);
    }

    public function test_choosing_a_source_hands_the_master_to_a_store_of_that_kind()
    {
        $channel = $this->store(['is_master' => true]);
        $odoo = $this->store(['name' => 'Odoo', 'platform' => 'odoo']);

        $this->api()->putJson('/api/organization/data-source', ['data_source' => 'erp'])
            ->assertOk()->assertJsonPath('master.id', $odoo->id);
        $this->assertFalse($channel->fresh()->is_master);

        $this->api()->putJson('/api/organization/data-source', ['data_source' => 'hubby'])
            ->assertOk()->assertJsonPath('master', null);
    }

    public function test_only_owners_and_admins_choose_the_source()
    {
        $this->organization->users()->updateExistingPivot($this->user->id, ['role' => 'staff']);

        $this->api()->putJson('/api/organization/data-source', ['data_source' => 'hubby'])->assertForbidden();
    }

    public function test_a_store_sync_does_not_overwrite_stock_once_hubby_is_the_source()
    {
        $store = $this->store();
        $this->assertTrue(DataSource::storeWritesStock($store), 'Before a choice the old behaviour stays.');

        $this->organization->update(['data_source' => 'hubby']);
        $this->assertFalse(DataSource::storeWritesStock($store->fresh()));
    }

    public function test_stock_is_not_sent_to_a_channel_with_stock_switched_off()
    {
        Http::fake();
        $this->store(['name' => 'Master', 'is_master' => true]);
        $on = $this->store(['name' => 'On']);
        $off = $this->store(['name' => 'Off', 'stock_out' => false]);
        $product = Product::create(['organization_id' => $this->organization->id, 'name' => 'Bag', 'sku' => 'BAG', 'price' => 10, 'stock' => 5]);
        $variant = ProductVariant::create(['organization_id' => $this->organization->id, 'product_id' => $product->id, 'name' => 'Bag', 'sku' => 'BAG', 'price' => 10, 'stock' => 5]);

        (new PushInventoryJob($variant))->handle();

        $this->assertTrue(SyncLog::where('store_id', $on->id)->where('type', 'inventory_push')->exists());
        $this->assertFalse(SyncLog::where('store_id', $off->id)->where('type', 'inventory_push')->exists());
    }

    public function test_orders_are_not_pulled_from_a_channel_with_orders_switched_off()
    {
        $store = $this->store(['orders_in' => false]);

        (new SyncOrdersJob($store))->handle();

        $this->assertFalse(SyncLog::where('store_id', $store->id)->exists());
    }

    public function test_switches_are_saved_from_channel_setup()
    {
        Queue::fake();
        $store = $this->store();

        $this->api()->putJson("/api/stores/{$store->id}/setup", ['orders_in' => true, 'stock_out' => false, 'prices_out' => false])
            ->assertOk()->assertJsonPath('stock_out', false)->assertJsonPath('prices_out', false)->assertJsonPath('orders_in', true);

        $this->assertFalse($store->fresh()->stock_out);
        Queue::assertNotPushed(PushPricesJob::class);
    }

    public function test_only_owners_and_admins_choose_the_data_source_store()
    {
        $owner = User::factory()->create();
        $org = $this->makeOrganization($owner);
        $staff = User::factory()->create();
        $staff->organizations()->attach($org->id, ['role' => 'staff']);
        $store = Store::create(['organization_id' => $org->id, 'name' => 'Odoo', 'platform' => 'odoo', 'status' => 'connected']);

        $this->withHeaders(['Authorization' => 'Bearer '.$staff->createToken('t')->plainTextToken, 'X-Organization-Id' => $org->id])
            ->postJson("/api/stores/{$store->id}/set-master")->assertForbidden();
        $this->assertFalse((bool) $store->fresh()->is_master);
    }
}
