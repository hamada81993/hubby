<?php

namespace App\Http\Controllers;

use App\Jobs\SyncOrdersJob;
use App\Jobs\SyncProductsJob;
use App\Models\Store;
use App\Services\Integrations\AmazonService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Connecting a store without copying keys: the merchant is sent to the platform, approves
 * Hubby there, and comes back connected.
 *
 *  - Salla, Zid, Amazon: the platform returns a code to `callback`, which we trade for tokens.
 *  - WooCommerce: the store itself issues keys and posts them to `wooKeys`.
 *
 * `redirect` remembers who started the connection (organisation, name, country) under a
 * random `state` for ten minutes; whatever comes back must carry that state, once, and must
 * come back in the browser that started it (a cookie holds the state's hash). Without that,
 * someone could start a connection in their own organisation and have another merchant
 * approve it, attaching that merchant's store to the wrong account.
 */
class OAuthController extends Controller
{
    /** The setting that shows Hubby's app on a platform has been configured on this server. */
    public const APP_KEY = [
        'salla' => 'services.salla.client_id',
        'zid' => 'services.zid.client_id',
        'amazon' => 'services.amazon.app_id',
    ];

    private const COOKIE = 'hubby_connect';

    public function redirect(Request $request, string $platform)
    {
        $data = $request->validate([
            'name' => 'nullable|string|max:255',
            'shop' => 'nullable|string|max:255',
            'market' => ['nullable', Rule::in(ChannelSetupController::MARKETS)],
        ]);

        if ($platform !== 'woocommerce' && (! isset(self::APP_KEY[$platform]) || blank(config(self::APP_KEY[$platform])))) {
            return response()->json([
                'message' => ucfirst($platform).' one-click connect is not switched on yet. Connect with keys instead.',
            ], 422);
        }

        $state = Str::random(40);
        Cache::put("oauth.state.{$state}", [
            'platform' => $platform,
            'organization_id' => (int) $request->header('X-Organization-Id'),
            'name' => $data['name'] ?? null,
            'market' => $data['market'] ?? null,
            'shop' => $this->host($data['shop'] ?? null),
        ], now()->addMinutes(10));

        $callback = route('oauth.callback', ['platform' => $platform]);
        $url = match ($platform) {
            'salla' => 'https://accounts.salla.sa/oauth2/auth?'.http_build_query([
                'client_id' => config('services.salla.client_id'),
                'response_type' => 'code',
                'scope' => 'offline_access',
                'redirect_uri' => $callback,
                'state' => $state,
            ]),
            'zid' => 'https://oauth.zid.sa/oauth/authorize?'.http_build_query([
                'client_id' => config('services.zid.client_id'),
                'redirect_uri' => $callback,
                'response_type' => 'code',
                'state' => $state,
            ]),
            'amazon' => $this->amazonUrl($data['market'] ?? null, $state),
            'woocommerce' => $this->wooUrl($data['shop'] ?? null, $state),
        };

        if (! $url) {
            return response()->json(['message' => $platform === 'woocommerce'
                ? 'Enter your store address first, for example shop.example.com.'
                : 'Choose the country your Amazon account sells in first.'], 422);
        }

        return response()->json(['url' => $url])->cookie(
            self::COOKIE, hash('sha256', $state), 10, '/', null, $request->isSecure(), true, false, 'lax',
        );
    }

    /** Whether this browser is the one that started the connection the state belongs to. */
    private function startedHere(Request $request, string $state): bool
    {
        return $state !== '' && hash_equals(hash('sha256', $state), (string) $request->cookie(self::COOKIE));
    }

    /** The platform sends the merchant back here with a code. Ends on the Stores page. */
    public function callback(Request $request, string $platform)
    {
        $state = (string) $request->query('state');
        $pending = Cache::pull('oauth.state.'.$state);
        if (! is_array($pending) || $pending['platform'] !== $platform) {
            return $this->back(null, 'This connection link has expired. Start again from Stores.');
        }
        if (! $this->startedHere($request, $state)) {
            Cache::forget('oauth.woo.'.$state);

            return $this->back(null, 'Finish the connection in the same browser you started it in.');
        }

        // WooCommerce comes back without a code: the keys it issued were delivered to wooKeys.
        if ($platform === 'woocommerce') {
            $keys = Cache::pull('oauth.woo.'.$state);
            if ((int) $request->query('success') !== 1 || ! is_array($keys)) {
                return $this->back(null, 'The store did not approve the connection, or its keys did not arrive. Try again.');
            }
            $this->connect($pending, [
                'domain' => $pending['shop'],
                'name' => $pending['shop'],
                'access_token' => $keys['key'],
                'refresh_token' => $keys['secret'],
            ]);

            return $this->back('woocommerce');
        }

        try {
            $connection = match ($platform) {
                'salla' => $this->salla((string) $request->query('code')),
                'zid' => $this->zid((string) $request->query('code')),
                'amazon' => $this->amazon($request),
            };
        } catch (\Throwable $e) {
            Log::error("OAuth callback failed for {$platform}: ".$e->getMessage());

            return $this->back(null, ucfirst($platform).' did not complete the connection. Try again.');
        }

        $this->connect($pending, $connection);

        return $this->back($platform);
    }

    /**
     * WooCommerce posts the keys it made for us here, server to server. `user_id` is the
     * state we sent. The keys are only held: the store is created when the merchant's own
     * browser comes back (callback), which is what proves whose connection this is.
     */
    public function wooKeys(Request $request)
    {
        $state = (string) $request->input('user_id');
        $pending = Cache::get('oauth.state.'.$state);
        $key = (string) $request->input('consumer_key');
        $secret = (string) $request->input('consumer_secret');
        if (! is_array($pending) || $pending['platform'] !== 'woocommerce' || $key === '' || $secret === '' || empty($pending['shop'])) {
            return response()->json(['message' => 'Unknown or expired connection.'], 422);
        }
        Cache::put('oauth.woo.'.$state, ['key' => $key, 'secret' => $secret], now()->addMinutes(10));

        return response()->json(['status' => 'ok']);
    }

    /** @return array{domain: string, name: string, access_token: string, refresh_token: ?string, expires_at?: mixed, platform_id?: ?string, shop_domain?: ?string} */
    private function salla(string $code): array
    {
        $tokens = Http::asForm()->post('https://accounts.salla.sa/oauth2/token', [
            'client_id' => config('services.salla.client_id'),
            'client_secret' => config('services.salla.client_secret'),
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => route('oauth.callback', ['platform' => 'salla']),
        ])->throw()->json();

        // Which store this is, so its orders and webhooks can be tied to it.
        $merchant = Http::withToken($tokens['access_token'])->acceptJson()
            ->get('https://accounts.salla.sa/oauth2/user/info')->json('data.merchant') ?? [];

        return [
            'domain' => $this->host($merchant['domain'] ?? null) ?: (string) ($merchant['id'] ?? ''),
            'name' => (string) ($merchant['name'] ?? 'Salla'),
            'access_token' => $tokens['access_token'],
            'refresh_token' => $tokens['refresh_token'] ?? null,
            'expires_at' => now()->addSeconds((int) ($tokens['expires_in'] ?? 14 * 86400)),
            'shop_domain' => isset($merchant['id']) ? (string) $merchant['id'] : null,
            'platform_id' => isset($merchant['id']) ? (string) $merchant['id'] : null,
        ];
    }

    private function zid(string $code): array
    {
        $tokens = Http::asForm()->post('https://oauth.zid.sa/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => config('services.zid.client_id'),
            'client_secret' => config('services.zid.client_secret'),
            'redirect_uri' => route('oauth.callback', ['platform' => 'zid']),
            'code' => $code,
        ])->throw()->json();

        $authorization = (string) ($tokens['authorization'] ?? $tokens['Authorization'] ?? '');
        $manager = (string) ($tokens['access_token'] ?? '');
        if ($authorization === '' || $manager === '') {
            throw new \RuntimeException('Zid did not return both tokens.');
        }

        $profile = Http::withToken($authorization)->acceptJson()
            ->withHeaders(['X-Manager-Token' => $manager])
            ->get(rtrim(config('services.zid.base_url', 'https://api.zid.sa/v1'), '/').'/managers/account/profile')
            ->json('user.store') ?? [];
        $storeId = isset($profile['id']) ? (string) $profile['id'] : '';

        return [
            'domain' => $storeId,
            'name' => (string) ($profile['title'] ?? $profile['username'] ?? 'Zid'),
            'access_token' => $authorization,
            'refresh_token' => $manager,
            'shop_domain' => $storeId,
            'platform_id' => $storeId,
            // Zid's own refresh token, for renewing the pair before it runs out (about yearly).
            'expires_at' => isset($tokens['expires_in']) ? now()->addSeconds((int) $tokens['expires_in']) : null,
        ];
    }

    private function amazon(Request $request): array
    {
        $sellerId = (string) $request->query('selling_partner_id');
        $tokens = Http::asForm()->post('https://api.amazon.com/auth/o2/token', [
            'grant_type' => 'authorization_code',
            'code' => (string) $request->query('spapi_oauth_code'),
            'redirect_uri' => route('oauth.callback', ['platform' => 'amazon']),
            'client_id' => config('services.amazon.client_id'),
            'client_secret' => config('services.amazon.client_secret'),
        ])->throw()->json();
        if ($sellerId === '' || empty($tokens['refresh_token'])) {
            throw new \RuntimeException('Amazon did not return the seller and a refresh token.');
        }

        return [
            'domain' => $sellerId,
            'name' => 'Amazon',
            // The access token is renewed from the refresh token on every use (AmazonService).
            'access_token' => '',
            'refresh_token' => $tokens['refresh_token'],
            'shop_domain' => $sellerId,
            'platform_id' => $sellerId,
        ];
    }

    /** Create the store for whoever started the connection, and pull its first data. */
    private function connect(array $pending, array $connection): void
    {
        $store = Store::create([
            'organization_id' => $pending['organization_id'],
            'name' => $pending['name'] ?: $connection['name'],
            'platform' => $pending['platform'],
            'domain' => $connection['domain'],
            'status' => 'syncing',
            'market' => $pending['market'] ?? null,
        ]);
        $store->integration()->create([
            'access_token' => $connection['access_token'],
            'refresh_token' => $connection['refresh_token'] ?? null,
            'expires_at' => $connection['expires_at'] ?? null,
            'shop_domain' => $connection['shop_domain'] ?? $connection['domain'],
            'platform_id' => $connection['platform_id'] ?? null,
        ]);

        app(\App\Services\Catalogue\DataSource::class)->afterConnect($store);

        SyncProductsJob::dispatch($store);
        SyncOrdersJob::dispatch($store);
    }

    private function amazonUrl(?string $market, string $state): ?string
    {
        $row = AmazonService::MARKETS[strtolower((string) $market)] ?? null;

        return $row ? "https://{$row[2]}/apps/authorize/consent?".http_build_query([
            'application_id' => config('services.amazon.app_id'),
            'state' => $state,
            'redirect_uri' => route('oauth.callback', ['platform' => 'amazon']),
        ]) : null;
    }

    /** WooCommerce's own approval page, on the merchant's store. */
    private function wooUrl(?string $shop, string $state): ?string
    {
        $host = $this->host($shop);

        return $host ? "https://{$host}/wc-auth/v1/authorize?".http_build_query([
            'app_name' => 'Hubby',
            'scope' => 'read_write',
            'user_id' => $state,
            'return_url' => route('oauth.callback', ['platform' => 'woocommerce']).'?state='.$state,
            'callback_url' => route('oauth.woo-keys'),
        ]) : null;
    }

    /** A bare host (with any sub-path a WordPress install lives under) from what was typed. */
    private function host(?string $address): ?string
    {
        $address = rtrim((string) preg_replace('#^https?://#i', '', trim((string) $address)), '/');

        return $address !== '' && preg_match('#^[a-z0-9.-]+\.[a-z]{2,}(/[\w./-]*)?$#i', $address) ? $address : null;
    }

    /** Send the merchant's browser to the Stores page with the outcome. */
    private function back(?string $connected, ?string $error = null)
    {
        $frontend = rtrim((string) (config('app.frontend_url') ?: config('app.url')), '/');

        return redirect()->away($frontend.'/stores?'.http_build_query(array_filter([
            'connected' => $connected,
            'connect_error' => $error,
        ])));
    }
}
