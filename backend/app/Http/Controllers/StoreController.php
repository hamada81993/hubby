<?php

namespace App\Http\Controllers;

use App\Jobs\SyncOrdersJob;
use App\Jobs\SyncProductsJob;
use App\Models\Organization;
use App\Models\Store;
use App\Models\SyncLog;
use App\Services\Integrations\AmazonService;
use App\Services\Integrations\NoonService;
use App\Support\SyncErrorText;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class StoreController extends Controller
{
    public function index(Request $request)
    {
        $organizationId = $request->header('X-Organization-Id');
        $stores = Store::where('organization_id', $organizationId)->with('integration')->get();

        // Why the last sync failed, in the platform's own words, so the card can say what to fix.
        $stores->each(function (Store $store) {
            $last = SyncLog::where('store_id', $store->id)->whereIn('status', ['success', 'failed'])
                ->whereIn('type', ['products', 'orders', 'inventory'])->latest('id')->first(['status', 'message']);
            $store->setAttribute('last_error', $last?->status === 'failed' ? SyncErrorText::clean($last->message, $store->integration) : null);
            // A sync that worked but could not see everything (Odoo without stock rights, skipped products).
            $store->setAttribute('last_note', $last?->status === 'success' && $last->message ? SyncErrorText::clean($last->message, $store->integration) : null);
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
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'platform' => 'required|in:shopify,woocommerce,salla,zid,amazon,noon,trendyol,odoo',
            'domain' => 'required|string|max:255',
            'access_token' => 'required_without:credentials|nullable|string',
            // Platforms that need more than two secrets send them by name (Amazon).
            'credentials' => 'nullable|array',
            'credentials.*' => 'string|max:4000',
            // Some platforms need a second secret (e.g. WooCommerce consumer secret).
            'api_secret' => 'nullable|string',
            // The country the store sells in, for channels that span countries (noon, Trendyol).
            'market' => ['nullable', Rule::in(ChannelSetupController::MARKETS)],
        ]);

        // noon connects with a service-account key file rather than a token.
        if ($data['platform'] === 'noon' && ! NoonService::parseKey($data['access_token'])) {
            return response()->json([
                'message' => 'Upload the key file noon gave you when you added the Service Account (a .json file).',
            ], 422);
        }

        if ($data['platform'] === 'amazon') {
            // A seller's own private app: its two keys, and the refresh token it issued.
            $keys = $data['credentials'] ?? [];
            abort_if(
                empty($keys['client_id']) || empty($keys['client_secret']) || empty($keys['refresh_token']) || empty($data['market']),
                422,
                'Amazon needs the country, the app client id, the client secret and the refresh token.',
            );
            abort_unless(isset(AmazonService::MARKETS[$data['market']]), 422, 'Amazon has no marketplace Hubby connects to in that country yet.');
            $data['access_token'] = json_encode(['client_id' => $keys['client_id'], 'client_secret' => $keys['client_secret']]);
            $data['api_secret'] = $keys['refresh_token'];
        }

        $organizationId = $request->header('X-Organization-Id');

        // Normalise the domain (strip scheme/trailing slash) so API base URLs build cleanly.
        $domain = rtrim(preg_replace('#^https?://#', '', trim($data['domain'])), '/');

        $store = Store::create([
            'organization_id' => $organizationId,
            'name' => $data['name'],
            'platform' => $data['platform'],
            'domain' => $domain,
            'status' => 'syncing',
            'market' => $data['market'] ?? null,
        ]);

        $store->integration()->create([
            'access_token' => $data['access_token'],
            'refresh_token' => $data['api_secret'] ?? null,
            'shop_domain' => $domain,
        ]);

        if (in_array($store->platform, ['noon', 'amazon'], true)) {
            // Sign in once now, so a wrong or disabled key is reported on the form.
            try {
                $store->platform === 'noon'
                    ? app(NoonService::class)->verify($store->integration)
                    : app(AmazonService::class)->verify($store->load('integration'));
            } catch (\Throwable $e) {
                $store->integration()->delete();
                $store->delete();

                return response()->json(['message' => $e->getMessage()], 422);
            }
        }

        // Pull the merchant's catalog and orders in the background.
        SyncProductsJob::dispatch($store);
        SyncOrdersJob::dispatch($store);

        return response()->json([
            'message' => 'Store connected. Initial sync started.',
            'store' => $store->load('integration'),
        ], 201);
    }

    public function setMaster(Request $request, $id)
    {
        $organizationId = $request->header('X-Organization-Id');
        $store = Store::where('organization_id', $organizationId)->findOrFail($id);
        DB::transaction(function () use ($organizationId, $store) {
            Organization::whereKey($organizationId)->lockForUpdate()->firstOrFail();
            Store::where('organization_id', $organizationId)->update(['is_master' => false]);
            $store->update(['is_master' => true, 'safety_stock' => 0]);
        });

        return response()->json(['message' => "{$store->name} is now the master store", 'store' => $store]);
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
