<?php

namespace App\Http\Controllers;

use App\Jobs\SyncOrdersJob;
use App\Jobs\SyncProductsJob;
use App\Models\Integration;
use App\Models\Organization;
use App\Models\Store;
use App\Models\SyncLog;
use App\Services\Catalogue\DataSource;
use App\Services\Integrations\AmazonService;
use App\Services\Integrations\Contracts\VerifiesConnection;
use App\Services\Integrations\IntegrationFactory;
use App\Services\Integrations\NoonService;
use App\Support\SyncErrorText;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class StoreController extends Controller
{
    /** Platforms whose address is the server Hubby sends the keys to. */
    private const ADDRESS_IS_HOST = ['odoo', 'woocommerce', 'shopify'];

    public function index(Request $request)
    {
        $organizationId = $request->header('X-Organization-Id');
        $stores = Store::where('organization_id', $organizationId)->with('integration')->get();

        // Why the last sync failed, in the platform's own words, so the card can say what to fix.
        $stores->each(function (Store $store) {
            $last = SyncLog::where('store_id', $store->id)->whereIn('status', ['success', 'failed'])
                ->whereIn('type', ['products', 'orders', 'inventory'])->latest('id')->first(['status', 'message']);
            $store->setAttribute('last_error', $last?->status === 'failed' ? SyncErrorText::clean($last->message, $store->integration) : null);
        });

        return response()->json($stores);
    }

    /**
     * Tell the dashboard which platforms have one-click OAuth available — i.e.
     * the operator has configured that platform's app client keys in the
     * environment. Platforms without keys are connectable by token only.
     */
    public function connectOptions()
    {
        // WooCommerce issues its own keys, so its one-click connect needs nothing from us.
        $oauthEnabled = ['woocommerce' => true];
        foreach (OAuthController::APP_KEY as $platform => $key) {
            $oauthEnabled[$platform] = filled(config($key));
        }

        return response()->json(['oauth_enabled' => $oauthEnabled]);
    }

    /**
     * Connect a merchant's store from the dashboard using their own API
     * credentials. This is the self-serve path a tenant uses — no platform-app
     * OAuth secrets required from the operator. The OAuth redirect flow
     * (OAuthController) is an optional convenience layered on top.
     */
    public function connect(Request $request)
    {
        $data = $request->validate($this->connectionRules(editing: false));
        $organizationId = $request->header('X-Organization-Id');
        $data['platform'] = $request->input('platform');

        [$accessToken, $secret] = $this->secrets($data, null);
        $store = new Store([
            'organization_id' => $organizationId,
            'name' => $data['name'],
            'platform' => $data['platform'],
            'domain' => $this->normaliseDomain($data['domain']),
            'status' => 'syncing',
            'market' => $data['market'] ?? null,
        ]);
        $integration = new Integration(['access_token' => $accessToken, 'refresh_token' => $secret, 'shop_domain' => $store->domain]);

        // Check the address and keys first, so a mistake is reported on the form, which keeps what was typed.
        if ($reason = $this->failedCheck($store, $integration)) {
            return response()->json(['message' => $reason], 422);
        }

        $store->save();
        $store->integration()->save($integration);

        // With nothing supplying the catalogue yet, this store becomes the master, so its
        // products and stock arrive with the first sync instead of waiting for a second step.
        $becameMaster = app(DataSource::class)->afterConnect($store);

        // Pull the merchant's catalog and orders in the background.
        SyncProductsJob::dispatch($store);
        SyncOrdersJob::dispatch($store);

        return response()->json([
            'message' => 'Store connected. Initial sync started.',
            'store' => $store->fresh()->load('integration'),
            'became_master' => $becameMaster,
        ], 201);
    }

    public function setMaster(Request $request, $id)
    {
        // The data source decides whose stock every channel follows: owners and admins only.
        $this->authorizeManager($request);
        $organizationId = $request->header('X-Organization-Id');
        $store = Store::where('organization_id', $organizationId)->findOrFail($id);
        app(DataSource::class)->makeMaster($store);

        return response()->json(['message' => "{$store->name} is now your data source", 'store' => $store->fresh()]);
    }

    public function sync(Request $request, $id)
    {
        $organizationId = $request->header('X-Organization-Id');
        $store = Store::where('organization_id', $organizationId)->findOrFail($id);

        try {
            $this->queueSync($store);
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'A sync for this store is being started already. Try again in a few seconds.'], 409);
        } catch (\Throwable $e) {
            Log::error("Could not queue a sync for store {$store->id}: ".$e->getMessage());

            return response()->json(['message' => 'Could not start the sync: Hubby\'s job queue did not accept it. Try again in a minute; if it keeps failing, contact support.'], 503);
        }

        return response()->json(['message' => 'Syncing started in the background']);
    }

    public function safetyStock(Request $request, int $id)
    {
        $org = Organization::findOrFail($request->header('X-Organization-Id'));
        $role = $org->users()->where('users.id', $request->user()->id)->first()?->pivot->role;
        abort_unless(in_array($role, ['owner', 'admin'], true), 403);
        $data = $request->validate(['safety_stock' => 'required|integer|min:0|max:100000']);
        $store = Store::where('organization_id', $org->id)->findOrFail($id);
        abort_if($store->is_master, 422, 'Safety stock applies to downstream channels, not the authoritative master.');
        abort_unless(Store::where('organization_id', $org->id)->where('is_master', true)->exists(), 422, 'Choose a master store before configuring channel safety stock.');
        $store->update($data);

        return response()->json(['safety_stock' => $store->safety_stock, 'message' => 'Saved. Applies to subsequent stock pushes.']);
    }

    public function syncAll(Request $request)
    {
        $organizationId = $request->header('X-Organization-Id');
        $stores = Store::where('organization_id', $organizationId)->get();

        foreach ($stores as $store) {
            $this->queueSync($store);
        }

        return response()->json(['message' => 'Syncing started for '.$stores->count().' stores']);
    }

    public function destroy(Request $request, $id)
    {
        $organizationId = $request->header('X-Organization-Id');
        $store = Store::where('organization_id', $organizationId)->findOrFail($id);

        $store->delete(); // Integration will cascade if defined in migration, or handle manually

        return response()->json(['message' => 'Store disconnected']);
    }

    /** What the edit form starts from. Secrets are never sent back: the form shows that one is saved. */
    public function connection(Request $request, int $id)
    {
        $store = Store::where('organization_id', $request->header('X-Organization-Id'))->with('integration')->findOrFail($id);
        $integration = $store->integration;

        return response()->json([
            'id' => $store->id,
            'name' => $store->name,
            'platform' => $store->platform,
            'domain' => $store->domain,
            'market' => $store->market,
            // Odoo's second field is the login email, not a secret.
            'login' => $store->platform === 'odoo' ? $integration?->refresh_token : null,
            'has_key' => filled($integration?->access_token),
            'has_secret' => filled($integration?->refresh_token),
        ]);
    }

    /**
     * Correct a connection without retyping it: a secret left blank keeps the saved one. The new
     * details are checked before they replace the old, so a typo cannot break a working store.
     */
    public function updateConnection(Request $request, int $id)
    {
        $this->authorizeManager($request);
        $store = Store::where('organization_id', $request->header('X-Organization-Id'))->with('integration')->findOrFail($id);
        $data = $request->validate($this->connectionRules(editing: true, platform: $store->platform));
        $data['platform'] = $store->platform;
        $this->guardSavedKey($data, $store);

        [$accessToken, $secret] = $this->secrets($data, $store->integration);
        $draft = $store->replicate()->fill([
            'name' => $data['name'],
            'domain' => $this->normaliseDomain($data['domain']),
            'market' => $data['market'] ?? $store->market,
        ]);
        $saved = $store->integration;
        // A one-click connection keeps the account id the platform gave it; a typed one follows the address.
        $shopDomain = $saved && $saved->shop_domain && $saved->shop_domain !== $store->domain ? $saved->shop_domain : $draft->domain;
        $integration = new Integration(['access_token' => $accessToken, 'refresh_token' => $secret, 'shop_domain' => $shopDomain]);
        if ($reason = $this->failedCheck($draft, $integration)) {
            return response()->json(['message' => $reason], 422);
        }

        $store->update(['name' => $draft->name, 'domain' => $draft->domain, 'market' => $draft->market]);
        $store->integration()->updateOrCreate([], [
            'access_token' => $accessToken,
            'refresh_token' => $secret,
            'shop_domain' => $shopDomain,
        ]);
        $this->queueSync($store->fresh());

        return response()->json(['message' => 'Connection saved. Syncing again.', 'store' => $store->fresh()->load('integration')]);
    }

    /** "Test connection": the same check as saving, with nothing saved. */
    public function testConnection(Request $request)
    {
        $this->authorizeManager($request);
        $existing = $request->filled('store_id')
            ? Store::where('organization_id', $request->header('X-Organization-Id'))->with('integration')->findOrFail($request->integer('store_id'))
            : null;
        $platform = $existing?->platform ?? $request->input('platform');
        $data = $request->validate(['name' => 'nullable|string|max:255'] + $this->connectionRules(editing: $existing !== null, platform: $platform));
        $data['platform'] = $platform;
        $this->guardSavedKey($data, $existing);

        $store = new Store([
            'organization_id' => $request->header('X-Organization-Id'),
            'name' => $data['name'] ?? 'Test',
            'platform' => $platform,
            'domain' => $this->normaliseDomain($data['domain']),
            'market' => $data['market'] ?? $existing?->market,
        ]);
        [$accessToken, $secret] = $this->secrets($data, $existing?->integration);
        $integration = new Integration(['access_token' => $accessToken, 'refresh_token' => $secret, 'shop_domain' => $store->domain]);

        if (! IntegrationFactory::make($platform) instanceof VerifiesConnection) {
            return response()->json(['ok' => null, 'message' => 'This platform can only be checked by saving: the first sync will show whether it works.']);
        }
        $reason = $this->failedCheck($store, $integration);

        return response()->json(['ok' => $reason === null, 'message' => $reason ?? 'Connected. Hubby can read this store.']);
    }

    /** @return array<string, mixed> */
    private function connectionRules(bool $editing, ?string $platform = null): array
    {
        $secret = $editing ? 'nullable' : 'required_without:credentials|nullable';

        return [
            'name' => 'required|string|max:255',
            'platform' => $editing ? 'nullable' : 'required|in:shopify,woocommerce,salla,zid,amazon,noon,trendyol,odoo',
            'domain' => 'required|string|max:255',
            'access_token' => $secret.'|string',
            // Platforms that need more than two secrets send them by name (Amazon).
            'credentials' => 'nullable|array',
            'credentials.*' => 'nullable|string|max:4000',
            // Some platforms need a second secret (e.g. WooCommerce consumer secret), Odoo the login email.
            'api_secret' => 'nullable|string',
            // The country the store sells in, for channels that span countries (noon, Trendyol).
            'market' => ['nullable', Rule::in(ChannelSetupController::MARKETS)],
        ];
    }

    /**
     * The two values an integration stores, from the form. A field left blank keeps what the
     * existing connection has, so correcting an address never means retyping a key.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function secrets(array $data, ?Integration $existing): array
    {
        $platform = $data['platform'];

        if ($platform === 'amazon') {
            // A seller's own private app: its two keys, and the refresh token it issued.
            $keys = array_filter($data['credentials'] ?? [], 'filled');
            $saved = json_decode((string) $existing?->access_token, true) ?: [];
            $clientId = $keys['client_id'] ?? $saved['client_id'] ?? null;
            $clientSecret = $keys['client_secret'] ?? $saved['client_secret'] ?? null;
            $refresh = $keys['refresh_token'] ?? $existing?->refresh_token;
            abort_if(! $clientId || ! $clientSecret || ! $refresh || empty($data['market']), 422,
                'Amazon needs the country, the app client id, the client secret and the refresh token.');
            abort_unless(isset(AmazonService::MARKETS[$data['market']]), 422, 'Amazon has no marketplace Hubby connects to in that country yet.');

            return [json_encode(['client_id' => $clientId, 'client_secret' => $clientSecret]), $refresh];
        }

        $token = filled($data['access_token'] ?? null) ? $data['access_token'] : $existing?->access_token;
        $second = filled($data['api_secret'] ?? null) ? $data['api_secret'] : $existing?->refresh_token;

        abort_if(blank($token), 422, 'Enter the API key.');
        // noon connects with a service-account key file rather than a token.
        abort_if($platform === 'noon' && ! NoonService::parseKey($token), 422,
            'Upload the key file noon gave you when you added the Service Account (a .json file).');

        return [$token, $second];
    }

    /**
     * Where the address is the server Hubby calls (Odoo, WooCommerce, Shopify), a saved key never
     * goes to a new address: changing the address means typing the key again.
     */
    private function guardSavedKey(array $data, ?Store $existing): void
    {
        if (! $existing || ! in_array($existing->platform, self::ADDRESS_IS_HOST, true)) {
            return;
        }
        $moved = strcasecmp($this->normaliseDomain($data['domain']), (string) $existing->domain) !== 0;
        abort_if($moved && blank($data['access_token'] ?? null), 422, 'You changed the address, so type the API key again.');
        abort_if($moved && $existing->platform !== 'odoo' && blank($data['api_secret'] ?? null), 422, 'You changed the address, so type the API secret again.');
    }

    /** Runs the platform's light check on an unsaved store. Returns why it failed, or null. */
    private function failedCheck(Store $store, Integration $integration): ?string
    {
        $service = IntegrationFactory::make($store->platform);
        if (! $service instanceof VerifiesConnection) {
            return null;
        }
        // A copy with an id of its own: connectors cache sign-in tokens by integration id, and an
        // unsaved check must never share a cache entry with another merchant's check.
        $probe = $integration->replicate();
        $probe->id = 'check-'.Str::uuid();
        $probeStore = $store->replicate();
        $probe->setRelation('store', $probeStore);
        $probeStore->setRelation('integration', $probe);

        try {
            $service->verifyConnection($probeStore);

            return null;
        } catch (\Throwable $e) {
            return $e->getMessage() ?: 'The platform did not accept this connection.';
        } finally {
            foreach (['amazon.token.', 'noon.session.', 'noon.warehouse-list.'] as $prefix) {
                Cache::forget($prefix.$probe->id);
            }
        }
    }

    /** Strip scheme and trailing slash so API base URLs build cleanly. */
    private function normaliseDomain(string $domain): string
    {
        return rtrim(preg_replace('#^https?://#', '', trim($domain)), '/');
    }

    private function authorizeManager(Request $request): void
    {
        $org = Organization::findOrFail($request->header('X-Organization-Id'));
        $role = $org->users()->where('users.id', $request->user()->id)->first()?->pivot->role;
        abort_unless(in_array($role, ['owner', 'admin'], true), 403);
    }

    private function queueSync(Store $store): void
    {
        Cache::lock('store-sync-'.$store->id, 10)->block(3, function () use ($store) {
            $pending = SyncLog::where('store_id', $store->id)->whereIn('status', ['queued', 'in_progress'])
                ->where('updated_at', '>', now()->subMinutes(30))->exists();
            if ($pending) {
                return;
            }
            $store->update(['status' => 'syncing']);
            foreach (['orders', 'products'] as $type) {
                $log = SyncLog::create(['store_id' => $store->id, 'type' => $type, 'status' => 'queued']);
                try {
                    if ($type === 'orders') {
                        SyncOrdersJob::dispatch($store, null, $log->id);
                    } else {
                        SyncProductsJob::dispatch($store, $log->id);
                    }
                } catch (\Throwable $e) {
                    $log->update(['status' => 'failed', 'message' => 'Could not queue the sync: Hubby\'s job queue did not accept it.']);
                    throw $e;
                }
            }
        });
    }
}
