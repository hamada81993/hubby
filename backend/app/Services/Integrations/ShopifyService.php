<?php

namespace App\Services\Integrations;

use App\Models\Order;
use App\Models\Store;
use App\Models\Integration;
use App\Services\Integrations\Contracts\CapturesOrderFees;
use App\Services\Profit\FeeCapture\ShopifyFeeParser;
use App\Services\Integrations\Contracts\SupportsPricePush;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ShopifyService extends BaseIntegrationService implements SupportsPricePush, CapturesOrderFees, SupportsReturnsInterface
{
    /** A supported Admin API version. Shopify retires each one about a year after release. */
    private const API_VERSION = '2026-01';

    /** The most pages (250 rows each) one list read follows. */
    private const MAX_PAGES = 40;

    public function getAuthUrl(): string
    {
        $shop = request('shop'); // myshopify.com URL
        $apiKey = config('services.shopify.api_key');
        // read_shopify_payments_payouts lets us read the actual processing fees on each order.
        $scopes = 'read_orders,write_orders,read_products,write_products,read_inventory,write_inventory,read_shopify_payments_payouts';
        $redirectUri = route('oauth.callback', ['platform' => 'shopify']);

        return "https://{$shop}/admin/oauth/authorize?client_id={$apiKey}&scope={$scopes}&redirect_uri={$redirectUri}";
    }

    public function exchangeCode(string $code): array
    {
        $shop = request('shop');
        $apiKey = config('services.shopify.api_key');
        $apiSecret = config('services.shopify.api_secret');

        $response = Http::post("https://{$shop}/admin/oauth/access_token", [
            'client_id' => $apiKey,
            'client_secret' => $apiSecret,
            'code' => $code,
        ]);

        return $response->json();
    }

    public function refreshToken(Integration $integration): void
    {
        // Shopify offline tokens don't expire usually, but online ones do.
        // For MVP we assume offline tokens.
    }

    protected function getHttpClient(Integration $integration)
    {
        return Http::withHeaders([
            'X-Shopify-Access-Token' => $this->token($integration),
            'Content-Type' => 'application/json',
        ]);
    }

    /**
     * The Admin API token. A store connected with an admin token (shpat_…) uses it as is.
     * A store connected with an app's client id and secret (apps made in Shopify's Dev
     * Dashboard) trades them for a token that lasts a day, kept until shortly before it ends.
     */
    private function token(Integration $integration): string
    {
        $key = (string) $integration->access_token;
        $secret = (string) $integration->refresh_token;
        if ($secret === '' || str_starts_with($key, 'shp')) {
            return $key;
        }

        return Cache::remember("shopify.token.{$integration->id}", now()->addHours(20), function () use ($integration, $key, $secret) {
            $shop = $integration->shop_domain ?: $integration->store?->domain;
            $response = Http::asForm()->post("https://{$shop}/admin/oauth/access_token", [
                'grant_type' => 'client_credentials',
                'client_id' => $key,
                'client_secret' => $secret,
            ]);
            if ($response->failed() || ! $response->json('access_token')) {
                throw new \RuntimeException('Shopify did not accept the app client id and secret: '.Str::limit($response->body(), 200));
            }

            return (string) $response->json('access_token');
        });
    }

    /** Orders changed since the last pull, in any status. */
    public function fetchOrders(Store $store, array $params = []): array
    {
        $domain = $store->domain;
        $startedAt = now();
        // A webhook asks for one order by id; a pull asks for what changed.
        $query = isset($params['ids']) ? $params : $params + [
            'status' => 'any',
            'updated_at_min' => $this->ordersSince($store)->toIso8601String(),
            'limit' => 250,
        ];

        $orders = $this->pages($store, "https://{$domain}/admin/api/" . self::API_VERSION . "/orders.json", 'orders', $query);
        if ($orders !== null && ! isset($params['ids'])) {
            $this->ordersPulled($store, $startedAt);
        }

        return $orders ?? [];
    }

    public function fetchProducts(Store $store): array
    {
        $domain = $store->domain;

        return $this->pages($store, "https://{$domain}/admin/api/" . self::API_VERSION . "/products.json", 'products', ['limit' => 250]) ?? [];
    }

    /**
     * Every page of a list, following Shopify's Link header, or null when the first page
     * could not be read.
     */
    private function pages(Store $store, string $url, string $key, array $query): ?array
    {
        $rows = [];
        for ($page = 0; $page < self::MAX_PAGES && $url; $page++) {
            // An empty query would wipe the page cursor the next-page address carries.
            $client = $this->getHttpClient($store->integration);
            $response = $query ? $client->get($url, $query) : $client->get($url);
            if ($response->failed()) {
                Log::error("Shopify {$key} failed for store {$store->id}: ".Str::limit($response->body(), 300));

                return $rows ?: null;
            }
            array_push($rows, ...($response->json($key) ?? []));
            // The next page's address carries the filters itself.
            $url = preg_match('/<([^>]+)>;\s*rel="next"/', (string) $response->header('Link'), $m) ? $m[1] : null;
            $query = [];
        }

        return $rows;
    }

    public function updatePrice(Store $store, string $sku, float $price): bool
    {
        $variant = $this->variantsBySku($store)[$sku] ?? null;
        if (! $variant) {
            Log::warning("Shopify updatePrice: could not resolve SKU [{$sku}] on store {$store->id}.");

            return false;
        }
        $response = $this->getHttpClient($store->integration)
            ->put("https://{$store->domain}/admin/api/" . self::API_VERSION . "/variants/{$variant['id']}.json", [
                'variant' => ['id' => $variant['id'], 'price' => number_format($price, 2, '.', '')],
            ]);
        if ($response->failed()) {
            Log::error("Shopify updatePrice failed for SKU {$sku}: ".Str::limit($response->body(), 300));
        }

        return $response->successful();
    }

    /**
     * SKU → variant id and inventory item id for the whole store, kept for ten minutes so a
     * run of stock or price updates reads the catalogue once.
     *
     * @return array<string, array{id: int, inventory_item_id: ?int}>
     */
    private function variantsBySku(Store $store): array
    {
        return Cache::remember("shopify.skus.{$store->id}", now()->addMinutes(10), function () use ($store) {
            $map = [];
            $products = $this->pages($store, "https://{$store->domain}/admin/api/" . self::API_VERSION . "/products.json", 'products', ['fields' => 'id,variants', 'limit' => 250]);
            foreach ($products ?? [] as $product) {
                foreach ($product['variants'] ?? [] as $variant) {
                    if (filled($variant['sku'] ?? null)) {
                        $map[$variant['sku']] = ['id' => $variant['id'], 'inventory_item_id' => $variant['inventory_item_id'] ?? null];
                    }
                }
            }

            return $map;
        });
    }

    /** Stock by SKU, as the store's products report it. */
    public function fetchInventory(Store $store): array
    {
        $levels = [];
        foreach ($this->fetchProducts($store) as $product) {
            foreach ($product['variants'] ?? [] as $variant) {
                if (filled($variant['sku'] ?? null)) {
                    $levels[] = ['sku' => $variant['sku'], 'quantity' => (int) ($variant['inventory_quantity'] ?? 0)];
                }
            }
        }

        return $levels;
    }

    public function updateInventory(Store $store, string $sku, int $qty): bool
    {
        $domain = $store->domain;
        $client = $this->getHttpClient($store->integration);
        $base = "https://{$domain}/admin/api/" . self::API_VERSION . "";

        $inventoryItemId = $this->inventoryItemIdForSku($store, $sku);
        $locationId = $this->primaryLocationId($store);

        if (! $inventoryItemId || ! $locationId) {
            Log::warning("Shopify updateInventory: could not resolve SKU [{$sku}] on store {$store->id}.");
            return false;
        }

        $response = $client->post("{$base}/inventory_levels/set.json", [
            'location_id' => $locationId,
            'inventory_item_id' => $inventoryItemId,
            'available' => $qty,
        ]);

        if ($response->failed()) {
            Log::error("Shopify updateInventory failed for SKU {$sku}: " . $response->body());
            return false;
        }

        return true;
    }

    /**
     * Actual Shopify Payments processing fees for an order, from its transactions.
     * Needs the read_shopify_payments_payouts scope (see getAuthUrl).
     */
    public function fetchOrderFees(Store $store, Order $order): array
    {
        $domain = $store->domain;

        $response = $this->getHttpClient($store->integration)
            ->get("https://{$domain}/admin/api/" . self::API_VERSION . "/orders/{$order->external_id}/transactions.json");

        if ($response->failed()) {
            Log::error("Shopify fetchOrderFees failed for {$order->external_id}: ".$response->body());

            return [];
        }

        return ShopifyFeeParser::parse($response->json('transactions') ?? []);
    }

    public function updateOrderStatus(Store $store, string $externalId, string $status): bool
    {
        $status = strtolower($status);

        if ($status === 'cancelled' || $status === 'canceled') {
            return $this->cancelOrder($store, $externalId);
        }

        // "shipped"/"delivered" map to a Shopify fulfillment. Anything else has
        // no direct REST equivalent (Shopify derives status from fulfillment +
        // financial state), so we report that nothing was pushed.
        if (in_array($status, ['shipped', 'fulfilled', 'delivered'], true)) {
            return $this->fulfillOrder($store, $externalId);
        }

        Log::info("Shopify has no direct status mapping for [{$status}] (order {$externalId}); skipped push.");
        return false;
    }

    public function cancelOrder(Store $store, string $externalId): bool
    {
        $domain = $store->domain;
        $client = $this->getHttpClient($store->integration);

        $response = $client->post(
            "https://{$domain}/admin/api/" . self::API_VERSION . "/orders/{$externalId}/cancel.json"
        );

        if ($response->failed()) {
            Log::error("Shopify cancelOrder failed for {$externalId}: " . $response->body());
            return false;
        }

        Log::info("Shopify order canceled: {$externalId}");
        return true;
    }

    /**
     * Create a fulfillment for every fulfillment order so the order reads as shipped.
     */
    protected function fulfillOrder(Store $store, string $externalId): bool
    {
        $domain = $store->domain;
        $client = $this->getHttpClient($store->integration);
        $base = "https://{$domain}/admin/api/" . self::API_VERSION . "";

        $foResponse = $client->get("{$base}/orders/{$externalId}/fulfillment_orders.json");
        if ($foResponse->failed()) {
            Log::error("Shopify fulfillment_orders lookup failed for {$externalId}: " . $foResponse->body());
            return false;
        }

        $fulfillmentOrders = $foResponse->json('fulfillment_orders') ?? [];
        $ok = false;

        foreach ($fulfillmentOrders as $fo) {
            $response = $client->post("{$base}/fulfillments.json", [
                'fulfillment' => [
                    'line_items_by_fulfillment_order' => [
                        ['fulfillment_order_id' => $fo['id']],
                    ],
                ],
            ]);

            if ($response->successful()) {
                $ok = true;
            } else {
                Log::error("Shopify fulfillment failed for {$externalId}: " . $response->body());
            }
        }

        return $ok;
    }

    /** The store's primary (first) inventory location id, cached per request. */
    protected function primaryLocationId(Store $store): ?int
    {
        $domain = $store->domain;
        $response = $this->getHttpClient($store->integration)
            ->get("https://{$domain}/admin/api/" . self::API_VERSION . "/locations.json");

        if ($response->failed()) {
            Log::error("Shopify locations lookup failed: " . $response->body());
            return null;
        }

        return $response->json('locations.0.id');
    }

    // --- Returns two-way sync (spec 03 §5.3) -------------------------------------------------

    public function supportsReturnCapability(string $capability): bool
    {
        // Only refunds today — Shopify's Return objects (fetch/approve/reject) require a GraphQL
        // client this codebase doesn't have yet (M2 follow-up), and labels need Spec 04.
        return in_array($capability, config('returns.capabilities.shopify', []), true);
    }

    /**
     * Refund an order over the REST Admin API. Refunds still live in REST (only Return objects
     * moved to GraphQL), so this is safe. We attach the refund to the order's original sale/capture
     * transaction so the money actually goes back through the same gateway; without a resolvable
     * parent transaction we cannot move money, so we report failure rather than silently record a
     * zero-value refund.
     *
     * @return array{id:string,status:string,amount:float}|null
     */
    public function refundOrder(Store $store, string $externalOrderId, array $payload): ?array
    {
        $amount = round((float) ($payload['amount'] ?? 0), 2);
        if ($amount <= 0) {
            return null;
        }

        $client = $this->getHttpClient($store->integration);
        $base = "https://{$store->domain}/admin/api/" . self::API_VERSION . "";

        $parent = $this->parentTransactionId($client, $base, $externalOrderId);
        if (! $parent) {
            Log::error("Shopify refundOrder: no parent transaction for order {$externalOrderId}; cannot refund.");

            return null;
        }

        $response = $client->post("{$base}/orders/{$externalOrderId}/refunds.json", [
            'refund' => [
                'currency' => $payload['currency'] ?? $store->organization?->base_currency ?? 'SAR',
                'notify' => (bool) ($payload['notify'] ?? false),
                'note' => $payload['note'] ?? 'Refund via Hubby returns',
                'transactions' => [[
                    'parent_id' => $parent,
                    'amount' => number_format($amount, 2, '.', ''),
                    'kind' => 'refund',
                    'gateway' => $payload['gateway'] ?? null,
                ]],
            ],
        ]);

        if ($response->failed()) {
            Log::error("Shopify refundOrder failed for {$externalOrderId}: ".$response->body());

            return null;
        }

        $refund = $response->json('refund') ?? [];

        return [
            'id' => (string) ($refund['id'] ?? ''),
            'status' => 'succeeded',
            'amount' => $amount,
        ];
    }

    /** The order's original sale/capture transaction id — the parent a refund attaches to. */
    protected function parentTransactionId($client, string $base, string $externalOrderId): ?int
    {
        $response = $client->get("{$base}/orders/{$externalOrderId}/transactions.json");
        if ($response->failed()) {
            return null;
        }

        $transactions = $response->json('transactions') ?? [];
        foreach ($transactions as $tx) {
            if (in_array($tx['kind'] ?? '', ['sale', 'capture'], true) && ($tx['status'] ?? '') === 'success') {
                return (int) $tx['id'];
            }
        }

        return null;
    }

    public function fetchReturns(Store $store, array $params = []): array
    {
        return []; // needs the Shopify GraphQL Return API — M2 follow-up.
    }

    public function approveReturn(Store $store, string $externalReturnId, array $payload = []): bool
    {
        return false;
    }

    public function rejectReturn(Store $store, string $externalReturnId, string $reason): bool
    {
        return false;
    }

    public function createReturnLabel(Store $store, string $externalReturnId, array $payload = []): ?array
    {
        return null; // needs Spec 04 (Shipping & Labels).
    }

    /** Resolve a SKU to its Shopify inventory_item_id. */
    protected function inventoryItemIdForSku(Store $store, string $sku): ?int
    {
        return $this->variantsBySku($store)[$sku]['inventory_item_id'] ?? null;
    }
}
