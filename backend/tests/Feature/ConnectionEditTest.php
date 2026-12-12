<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Models\SyncLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ConnectionEditTest extends TestCase
{
    use RefreshDatabase;

    protected $user;

    protected $organization;

    protected $token;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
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

    private function trendyol(): Store
    {
        $store = Store::create([
            'organization_id' => $this->organization->id,
            'name' => 'SPLPRO',
            'platform' => 'trendyol',
            'domain' => '123456',
            'status' => 'error',
            'market' => 'sa',
        ]);
        $store->integration()->create(['access_token' => 'saved-key', 'refresh_token' => 'saved-secret', 'shop_domain' => '123456']);

        return $store;
    }

    public function test_a_rejected_connection_is_reported_and_nothing_is_saved()
    {
        Http::fake(['*' => Http::response(['message' => 'Unauthorized'], 401)]);

        $this->api()->postJson('/api/stores/connect', [
            'name' => 'SPLPRO', 'platform' => 'trendyol', 'domain' => '123456',
            'access_token' => 'wrong', 'api_secret' => 'wrong', 'market' => 'sa',
        ])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Trendyol rejected the API key'));

        $this->assertSame(0, Store::count());
    }

    public function test_the_edit_form_gets_the_details_but_never_the_secrets()
    {
        $store = $this->trendyol();

        $this->api()->getJson("/api/stores/{$store->id}/connection")
            ->assertOk()
            ->assertJsonPath('domain', '123456')
            ->assertJsonPath('has_key', true)
            ->assertJsonPath('has_secret', true)
            ->assertJsonMissing(['saved-key'])
            ->assertJsonMissing(['saved-secret']);
    }

    public function test_a_blank_secret_keeps_the_saved_one()
    {
        Http::fake(['*' => Http::response(['content' => []], 200)]);
        $store = $this->trendyol();

        $this->api()->putJson("/api/stores/{$store->id}/connection", ['name' => 'SPLPRO KSA', 'domain' => '654321', 'market' => 'sa'])
            ->assertOk();

        $store->refresh();
        $this->assertSame('SPLPRO KSA', $store->name);
        $this->assertSame('654321', $store->domain);
        $this->assertSame('saved-key', $store->integration->access_token);
        $this->assertSame('saved-secret', $store->integration->refresh_token);
        $this->assertSame('654321', $store->integration->shop_domain);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/sellers/654321/orders'));
    }

    public function test_an_edit_that_fails_its_check_leaves_the_working_connection_alone()
    {
        Http::fake(['*' => Http::response([], 401)]);
        $store = $this->trendyol();

        $this->api()->putJson("/api/stores/{$store->id}/connection", ['name' => 'SPLPRO', 'domain' => '123456', 'access_token' => 'typo'])
            ->assertStatus(422);

        $this->assertSame('saved-key', $store->fresh()->integration->access_token);
    }

    public function test_test_connection_checks_without_saving()
    {
        Http::fake(['*' => Http::response(['content' => []], 200)]);
        $store = $this->trendyol();

        $this->api()->postJson('/api/stores/test-connection', ['store_id' => $store->id, 'domain' => '123456'])
            ->assertOk()->assertJsonPath('ok', true);
        $this->api()->postJson('/api/stores/test-connection', ['platform' => 'woocommerce', 'domain' => 'shop.example.com', 'access_token' => 'ck', 'api_secret' => 'cs'])
            ->assertOk()->assertJsonPath('ok', null);

        $this->assertSame(1, Store::count());
    }

    public function test_the_store_list_says_why_the_last_sync_failed()
    {
        $store = $this->trendyol();
        SyncLog::create(['store_id' => $store->id, 'type' => 'products', 'status' => 'failed', 'message' => 'Could not find the Odoo server erp.example.com.']);

        $this->api()->getJson('/api/stores')->assertOk()
            ->assertJsonPath('0.last_error', 'Could not find the Odoo server erp.example.com.');

        SyncLog::create(['store_id' => $store->id, 'type' => 'products', 'status' => 'success']);
        $this->api()->getJson('/api/stores')->assertJsonPath('0.last_error', null);
    }

    public function test_a_saved_key_is_never_sent_to_a_new_odoo_address()
    {
        Http::fake();
        $store = Store::create(['organization_id' => $this->organization->id, 'name' => 'Odoo', 'platform' => 'odoo', 'domain' => 'erp.example.com', 'status' => 'error']);
        $store->integration()->create(['access_token' => 'saved-key', 'refresh_token' => 'me@example.com', 'shop_domain' => 'erp.example.com']);

        $this->api()->postJson('/api/stores/test-connection', ['store_id' => $store->id, 'domain' => 'attacker.example.net'])
            ->assertStatus(422)->assertJsonPath('message', 'You changed the address, so type the API key again.');
        $this->api()->putJson("/api/stores/{$store->id}/connection", ['name' => 'Odoo', 'domain' => 'attacker.example.net'])
            ->assertStatus(422);

        Http::assertNothingSent();
        $this->assertSame('erp.example.com', $store->fresh()->domain);
    }

    public function test_only_managers_test_a_connection()
    {
        $store = $this->trendyol();
        $this->organization->users()->updateExistingPivot($this->user->id, ['role' => 'staff']);

        $this->api()->postJson('/api/stores/test-connection', ['store_id' => $store->id, 'domain' => '123456'])->assertForbidden();
    }

    public function test_only_owners_and_admins_edit_a_connection()
    {
        $store = $this->trendyol();
        $this->organization->users()->updateExistingPivot($this->user->id, ['role' => 'staff']);

        $this->api()->putJson("/api/stores/{$store->id}/connection", ['name' => 'x', 'domain' => '1'])->assertForbidden();
    }
}
