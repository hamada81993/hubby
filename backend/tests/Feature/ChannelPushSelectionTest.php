<?php

namespace Tests\Feature;

use App\Jobs\PushInventoryJob;
use App\Jobs\PushPricesJob;
use App\Models\Category;
use App\Models\PlatformProduct;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use App\Services\Catalogue\ChannelCatalogue;
use App\Services\Integrations\Contracts\SupportsPricePush;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * A channel connected now receives stock and prices only for the products the merchant
 * chose for it, so a first try on a few products cannot touch the rest of the catalogue.
 */
class ChannelPushSelectionTest extends TestCase
{
    use RefreshDatabase;

    private $org;

    private array $headers;

    private Store $trendyol;

    private Product $chosen;

    private Product $other;

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::factory()->create();
        $this->org = $this->makeOrganization($user);
        $user->organizations()->attach($this->org->id, ['role' => 'owner']);
        $this->headers = ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken, 'X-Organization-Id' => $this->org->id];

        Store::create(['organization_id' => $this->org->id, 'name' => 'Odoo', 'platform' => 'odoo', 'status' => 'connected', 'is_master' => true]);
        $this->trendyol = Store::create(['organization_id' => $this->org->id, 'name' => 'Trendyol', 'platform' => 'trendyol', 'status' => 'connected']);
        $this->chosen = Product::create(['organization_id' => $this->org->id, 'name' => 'Chosen', 'sku' => 'CH', 'price' => 10]);
        $this->chosen->variants()->create(['sku' => 'CH-1', 'price' => 10, 'stock' => 5]);
        $this->other = Product::create(['organization_id' => $this->org->id, 'name' => 'Other', 'sku' => 'OT', 'price' => 10]);
        $this->other->variants()->create(['sku' => 'OT-1', 'price' => 10, 'stock' => 5]);
    }

    /** The stores a stock push for this variant reaches, by name. */
    private function reached(ProductVariant $variant): array
    {
        $job = new class($variant) extends PushInventoryJob
        {
            public array $sent = [];

            protected function getService(Store $store)
            {
                return new class($this, $store)
                {
                    public function __construct(private $job, private $store) {}

                    public function updateInventory($store, $sku, $qty)
                    {
                        $this->job->sent[] = $store->name;

                        return true;
                    }
                };
            }
        };
        $job->handle();

        return $job->sent;
    }

    public function test_a_new_channel_is_sent_nothing_until_products_are_chosen(): void
    {
        $this->assertSame('selected', $this->trendyol->fresh()->push_scope);
        $this->assertNotContains('Trendyol', $this->reached($this->chosen->variants()->first()));
    }

    public function test_preview_counts_then_adding_sends_only_the_chosen_products(): void
    {
        Queue::fake();
        // The channel's sync already knows the chosen product.
        PlatformProduct::create(['product_variant_id' => $this->chosen->variants()->first()->id, 'store_id' => $this->trendyol->id, 'external_id' => 'TY-1']);

        $this->withHeaders($this->headers)->postJson("/api/stores/{$this->trendyol->id}/push-items", [
            'action' => 'add', 'preview' => true, 'product_ids' => [$this->chosen->id, $this->other->id],
        ])->assertOk()->assertJson(['variants' => 2, 'matched' => 1, 'unmatched' => 1, 'store' => 'Trendyol']);
        $this->assertSame(0, $this->trendyol->pushVariants()->count(), 'A preview changes nothing.');
        Queue::assertNothingPushed();

        $this->withHeaders($this->headers)->postJson("/api/stores/{$this->trendyol->id}/push-items", [
            'action' => 'add', 'product_ids' => [$this->chosen->id],
        ])->assertOk()->assertJsonPath('push.variants', 1)->assertJsonPath('push.matched', 1);
        Queue::assertPushed(PushInventoryJob::class, 1);

        $this->assertContains('Trendyol', $this->reached($this->chosen->variants()->first()));
        $this->assertNotContains('Trendyol', $this->reached($this->other->variants()->first()));

        $this->withHeaders($this->headers)->postJson("/api/stores/{$this->trendyol->id}/push-items", [
            'action' => 'remove', 'product_ids' => [$this->chosen->id],
        ])->assertOk()->assertJsonPath('push.variants', 0);
        $this->assertNotContains('Trendyol', $this->reached($this->chosen->variants()->first()));
    }

    public function test_saving_the_channel_setup_pushes_only_to_that_channel_and_only_chosen_products(): void
    {
        $this->trendyol->pushVariants()->attach($this->chosen->variants()->first()->id);
        Queue::fake();

        $this->withHeaders($this->headers)->putJson("/api/stores/{$this->trendyol->id}/setup", ['market' => 'tr'])->assertOk();

        Queue::assertPushed(PushInventoryJob::class, 1);

        // Switching to every product shows the full count.
        $this->withHeaders($this->headers)->putJson("/api/stores/{$this->trendyol->id}/setup", ['push_scope' => 'all'])
            ->assertOk()->assertJsonPath('push_scope', 'all')->assertJsonPath('push.variants', 2);
    }

    public function test_a_chosen_category_sends_its_products_and_those_under_it_except_one_taken_out(): void
    {
        $all = Category::create(['organization_id' => $this->org->id, 'name' => 'All', 'slug' => 'all']);
        $laptops = Category::create(['organization_id' => $this->org->id, 'name' => 'All / Laptops', 'slug' => 'laptops', 'parent_id' => $all->id]);
        $this->chosen->update(['category_id' => $laptops->id]);
        $this->other->update(['category_id' => $laptops->id]);
        $outside = Product::create(['organization_id' => $this->org->id, 'name' => 'Outside', 'sku' => 'OU', 'price' => 1]);
        $outside->variants()->create(['sku' => 'OU-1', 'price' => 1, 'stock' => 1]);
        Queue::fake();

        $this->withHeaders($this->headers)->putJson("/api/stores/{$this->trendyol->id}/setup", ['push_category_ids' => [$all->id]])
            ->assertOk()->assertJsonPath('push.variants', 2)->assertJsonPath('push_category_ids', [$all->id]);

        // Taken out of the category on Products.
        $this->withHeaders($this->headers)->postJson("/api/stores/{$this->trendyol->id}/push-items", ['action' => 'remove', 'product_ids' => [$this->other->id]])
            ->assertOk()->assertJsonPath('push.variants', 1);

        $this->assertContains('Trendyol', $this->reached($this->chosen->variants()->first()));
        $this->assertNotContains('Trendyol', $this->reached($this->other->variants()->first()));
        $this->assertNotContains('Trendyol', $this->reached($outside->variants()->first()));

        // A product added to the category later is sent too.
        $later = Product::create(['organization_id' => $this->org->id, 'name' => 'Later', 'sku' => 'LA', 'price' => 1, 'category_id' => $laptops->id]);
        $this->assertContains('Trendyol', $this->reached($later->variants()->create(['sku' => 'LA-1', 'price' => 1, 'stock' => 1])));
    }

    public function test_prices_go_only_to_chosen_products(): void
    {
        $list = PriceList::create(['organization_id' => $this->org->id, 'name' => 'TR', 'currency' => 'SAR']);
        foreach ([$this->chosen, $this->other] as $product) {
            $list->items()->create(['product_variant_id' => $product->variants()->first()->id, 'price' => 20]);
        }
        $this->trendyol->update(['price_list_id' => $list->id]);
        $this->trendyol->pushVariants()->attach($this->chosen->variants()->first()->id);

        $job = new class($this->trendyol) extends PushPricesJob
        {
            public array $sent = [];

            protected function getService(Store $store)
            {
                return new class($this) implements SupportsPricePush
                {
                    public function __construct(private $job) {}

                    public function updatePrice(Store $store, string $sku, float $price): bool
                    {
                        $this->job->sent[] = $sku;

                        return true;
                    }
                };
            }
        };
        $job->handle(app(ChannelCatalogue::class));

        $this->assertSame(['CH-1'], $job->sent);
    }

    public function test_only_managers_choose_and_never_for_another_organizations_store(): void
    {
        $viewer = User::factory()->create();
        $viewer->organizations()->attach($this->org->id, ['role' => 'viewer']);
        $this->withHeaders(['Authorization' => 'Bearer '.$viewer->createToken('t')->plainTextToken, 'X-Organization-Id' => $this->org->id])
            ->postJson("/api/stores/{$this->trendyol->id}/push-items", ['action' => 'add', 'product_ids' => [$this->chosen->id]])
            ->assertForbidden();

        $this->app['auth']->forgetGuards();
        $owner = User::factory()->create();
        $otherOrg = $this->makeOrganization($owner, 'Other');
        $owner->organizations()->attach($otherOrg->id, ['role' => 'owner']);
        $theirs = Product::create(['organization_id' => $otherOrg->id, 'name' => 'Theirs', 'sku' => 'TH', 'price' => 1]);
        $this->withHeaders($this->headers)->postJson("/api/stores/{$this->trendyol->id}/push-items", ['action' => 'add', 'product_ids' => [$theirs->id]])
            ->assertStatus(422);
    }
}
