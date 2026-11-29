<?php

namespace App\Services\Integrations;

use App\Models\Store;
use App\Models\Integration;
use App\Services\Integrations\Contracts\SupportsPricePush;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SallaService extends BaseIntegrationService implements SupportsPricePush
{
    private const API = 'https://api.salla.dev/admin/v2';

    /** How far back an order pull looks, and how many pages (60 orders each) it reads. */
    private const ORDER_WINDOW_DAYS = 14;

    private const MAX_ORDER_PAGES = 10;

    private const MAX_PRODUCT_PAGES = 100;

    public function getAuthUrl(): string
    {
        $clientId = config('services.salla.client_id');
        $redirectUri = route('oauth.callback', ['platform' => 'salla']);

        return "https://accounts.salla.sa/oauth2/auth?client_id={$clientId}&response_type=code&scope=offline_access&redirect_uri={$redirectUri}";
    }

    public function exchangeCode(string $code): array
    {
        $response = Http::asForm()->post("https://accounts.salla.sa/oauth2/token", [
            'client_id' => config('services.salla.client_id'),
            'client_secret' => config('services.salla.client_secret'),
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => route('oauth.callback', ['platform' => 'salla']),
        ]);

        return $response->json();
    }

    /**
     * Salla access tokens last 14 days and refresh tokens are single-use: using one twice
     * revokes the merchant's access. So a refresh runs under a lock, and only when needed.
     */
    public function refreshToken(Integration $integration): void
    {
        Cache::lock("salla.refresh.{$integration->id}", 30)->block(10, function () use ($integration) {
            $integration->refresh();
            if (! $integration->refresh_token || ($integration->expires_at && $integration->expires_at->gt(now()->addDay()))) {
                return;
            }

            $response = Http::asForm()->post('https://accounts.salla.sa/oauth2/token', [
                'client_id' => config('services.salla.client_id'),
                'client_secret' => config('services.salla.client_secret'),
                'grant_type' => 'refresh_token',
                'refresh_token' => $integration->refresh_token,
            ]);

            if ($response->successful() && $response->json('access_token')) {
                $data = $response->json();
                $integration->update([
                    'access_token' => $data['access_token'],
                    'refresh_token' => $data['refresh_token'] ?? $integration->refresh_token,
                    'expires_at' => now()->addSeconds((int) ($data['expires_in'] ?? 14 * 86400)),
                ]);
            } else {
                Log::error("Salla token refresh failed for integration {$integration->id}: ".Str::limit($response->body(), 200));
            }
        });
    }

    /** A client with a token that is still good: refreshed first when it is about to run out. */
    protected function getHttpClient(Integration $integration)
    {
        if ($integration->refresh_token && $integration->expires_at && $integration->expires_at->lt(now()->addDay())) {
            $this->refreshToken($integration);
        }

        return Http::withToken((string) $integration->access_token)->acceptJson();
    }

    /**
     * Orders placed in the recent window, each with its lines. Salla's list has no
     * "changed since" filter and leaves SKUs out of the lines, so the lines of an order are
     * asked for separately, and only when the order is new to us or its status moved.
     */
    public function fetchOrders(Store $store, array $params = []): array
    {
        $orders = $this->pages($store, '/orders', $params + [
            'from_date' => now()->subDays(self::ORDER_WINDOW_DAYS)->toDateString(),
        ], self::MAX_ORDER_PAGES);

        foreach ($orders ?? [] as $i => $order) {
            if ($this->alreadyHeld($store, (string) $order['id'], (string) ($order['status']['name'] ?? 'pending'))) {
                $orders[$i]['items'] = [];

                continue;
            }
            $items = $this->getHttpClient($store->integration)
                ->get(self::API.'/orders/items', ['order_id' => $order['id']]);
            $orders[$i]['items'] = $items->successful() ? ($items->json('data') ?? []) : ($order['items'] ?? []);
        }

        return $orders ?? [];
    }

    public function fetchProducts(Store $store): array
    {
        return $this->pages($store, '/products', [], self::MAX_PRODUCT_PAGES) ?? [];
    }

    public function fetchInventory(Store $store): array
    {
        $levels = [];
        foreach ($this->fetchProducts($store) as $product) {
            // A product with options keeps its stock on its SKUs.
            foreach (($product['skus'] ?? []) ?: [$product] as $row) {
                if (! empty($row['sku'])) {
                    $levels[] = ['sku' => $row['sku'], 'quantity' => (int) ($row['stock_quantity'] ?? $row['quantity'] ?? 0)];
                }
            }
        }

        return $levels;
    }

    /** Sets the quantity of a SKU (a product's or a variant's). Salla applies it within minutes. */
    public function updateInventory(Store $store, string $sku, int $qty): bool
    {
        $response = $this->getHttpClient($store->integration)->post(self::API.'/products/quantities/bulk', [
            // "identifer" is how Salla spells these fields.
            'products' => [['identifer_type' => 'sku', 'identifer' => $sku, 'quantity' => max(0, $qty), 'mode' => 'overwrite']],
        ]);

        if ($response->failed()) {
            Log::error("Salla updateInventory failed for SKU {$sku}: ".Str::limit($response->body(), 300));
        }

        return $response->successful();
    }

    public function updatePrice(Store $store, string $sku, float $price): bool
    {
        $response = $this->getHttpClient($store->integration)
            ->post(self::API.'/products/sku/'.rawurlencode($sku).'/price', ['price' => $price]);

        if ($response->failed()) {
            Log::error("Salla updatePrice failed for SKU {$sku}: ".Str::limit($response->body(), 300));
        }

        return $response->successful();
    }

    /** Pages of a list (60 rows each), or null when the store could not be read. */
    private function pages(Store $store, string $path, array $query, int $maxPages): ?array
    {
        $rows = [];
        for ($page = 1; $page <= $maxPages; $page++) {
            $response = $this->getHttpClient($store->integration)->get(self::API.$path, $query + ['per_page' => 60, 'page' => $page]);
            if ($response->failed()) {
                Log::error("Salla {$path} failed for store {$store->id}: ".Str::limit($response->body(), 300));

                return $rows ?: null;
            }
            array_push($rows, ...($response->json('data') ?? []));
            if ($page >= (int) ($response->json('pagination.totalPages') ?? 1)) {
                break;
            }
        }

        return $rows;
    }

    public function updateOrderStatus(Store $store, string $externalId, string $status): bool
    {
        // Salla moves orders via a status slug.
        $slug = match (strtolower($status)) {
            'processing' => 'under_review',
            'shipped' => 'in_progress',
            'delivered' => 'delivered',
            'cancelled', 'canceled' => 'canceled',
            default => strtolower($status),
        };

        $response = $this->getHttpClient($store->integration)
            ->post(self::API."/orders/{$externalId}/status", [
                'slug' => $slug,
            ]);

        if ($response->failed()) {
            Log::error("Salla updateOrderStatus failed for {$externalId}: " . $response->body());
            return false;
        }

        return true;
    }

    public function cancelOrder(Store $store, string $externalId): bool
    {
        return $this->updateOrderStatus($store, $externalId, 'canceled');
    }
}
