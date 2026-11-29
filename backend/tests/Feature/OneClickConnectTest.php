<?php

namespace Tests\Feature;

use App\Jobs\SyncOrdersJob;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Connecting a store by approving Hubby on the platform, with no keys copied. */
class OneClickConnectTest extends TestCase
{
    use RefreshDatabase;

    private array $headers;

    private int $orgId;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Queue::fake();
        $user = User::factory()->create();
        $org = $this->makeOrganization($user);
        $user->organizations()->attach($org->id, ['role' => 'owner']);
        $this->orgId = $org->id;
        $this->headers = ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken, 'X-Organization-Id' => $org->id];
        config(['app.frontend_url' => 'https://app.example.com', 'services.salla.client_id' => 'salla-app', 'services.salla.client_secret' => 'salla-secret']);
    }

    /** The `state` the redirect endpoint put in the platform's address. */
    private function start(string $platform, array $query = []): array
    {
        $url = $this->withHeaders($this->headers)->getJson("/api/oauth/{$platform}/redirect?".http_build_query($query))->assertOk()->json('url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $params);

        return [$url, $params];
    }

    public function test_salla_approval_creates_the_store_with_its_tokens(): void
    {
        [$url, $params] = $this->start('salla', ['name' => 'My Salla']);
        $this->assertStringStartsWith('https://accounts.salla.sa/oauth2/auth?', $url);
        $this->assertSame('offline_access', $params['scope']);

        Http::fake([
            'accounts.salla.sa/oauth2/token' => Http::response(['access_token' => 'AT', 'refresh_token' => 'RT', 'expires_in' => 1209600]),
            'accounts.salla.sa/oauth2/user/info' => Http::response(['data' => ['merchant' => ['id' => 4455, 'name' => 'Boutique', 'domain' => 'https://boutique.salla.sa']]]),
        ]);

        $this->get('/api/oauth/salla/callback?code=abc&state='.$params['state'])
            ->assertRedirect('https://app.example.com/stores?connected=salla');

        $store = Store::where('organization_id', $this->orgId)->with('integration')->sole();
        $this->assertSame(['My Salla', 'salla', 'boutique.salla.sa', 'syncing'], [$store->name, $store->platform, $store->domain, $store->status]);
        $this->assertSame(['AT', 'RT', '4455'], [$store->integration->access_token, $store->integration->refresh_token, $store->integration->shop_domain]);
        $this->assertTrue($store->integration->expires_at->isFuture());
        Queue::assertPushed(SyncOrdersJob::class);

        // The same link cannot be used twice.
        $this->get('/api/oauth/salla/callback?code=abc&state='.$params['state'])
            ->assertRedirectContains('connect_error=');
        $this->assertSame(1, Store::count());
    }

    public function test_woocommerce_issues_keys_to_hubby_and_the_store_appears(): void
    {
        [$url, $params] = $this->start('woocommerce', ['shop' => 'https://shop.example.com/']);
        $this->assertStringStartsWith('https://shop.example.com/wc-auth/v1/authorize?', $url);
        $this->assertSame(['Hubby', 'read_write'], [$params['app_name'], $params['scope']]);

        // WooCommerce posts the keys it made, naming the connection by the state we gave it.
        $keys = ['key_id' => 1, 'user_id' => $params['user_id'], 'consumer_key' => 'ck_x', 'consumer_secret' => 'cs_x', 'key_permissions' => 'read_write'];
        $this->postJson('/api/oauth/woocommerce/keys', $keys)->assertOk();
        $this->postJson('/api/oauth/woocommerce/keys', $keys)->assertOk();

        $store = Store::with('integration')->sole();
        $this->assertSame(['woocommerce', 'shop.example.com', $this->orgId], [$store->platform, $store->domain, $store->organization_id]);
        $this->assertSame(['ck_x', 'cs_x'], [$store->integration->access_token, $store->integration->refresh_token]);

        $this->get('/api/oauth/woocommerce/callback?success=1&state='.$params['user_id'])
            ->assertRedirect('https://app.example.com/stores?connected=woocommerce');

        // Keys for a connection nobody started are refused.
        $this->postJson('/api/oauth/woocommerce/keys', ['user_id' => 'made-up'] + $keys)->assertStatus(422);
    }

    public function test_a_platform_whose_app_is_not_set_up_says_so(): void
    {
        config(['services.zid.client_id' => null]);

        $this->withHeaders($this->headers)->getJson('/api/oauth/zid/redirect')->assertStatus(422);
        $this->withHeaders($this->headers)->getJson('/api/stores/connect-options')
            ->assertOk()->assertJson(['oauth_enabled' => ['woocommerce' => true, 'salla' => true, 'zid' => false]]);
    }
}
