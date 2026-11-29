<?php

namespace App\Services\Integrations;

use App\Models\Store;
use App\Models\Integration;
use App\Services\Integrations\Contracts\SupportsPricePush;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class WooCommerceService extends BaseIntegrationService implements SupportsPricePush, SupportsReturnsInterface
{
    /** Orders per request, and the most pages one pull reads. */
    private const PAGE = 100;

    private const MAX_PAGES = 30;

    /** Keys are made in the store's own admin: there is nowhere to redirect to. */
    public function getAuthUrl(): string
    {
        return '';
    }

    public function exchangeCode(string $code): array
    {
        return [];
    }

    /** Consumer keys do not expire. */
    public function refreshToken(Integration $integration): void {}

    /** Orders changed since the last pull, newest change first, with their lines. */
    public function fetchOrders(Store $store, array $params = []): array
    {
        $startedAt = now();
        $orders = $this->pages($store, 'orders', $params + [
            'modified_after' => $this->ordersSince($store)->utc()->format('Y-m-d\TH:i:s'),
            'dates_are_gmt' => 'true',
            'orderby' => 'modified',
            'order' => 'desc',
        ]);
        if ($orders !== null) {
            $this->ordersPulled($store, $startedAt);
        }

        return $orders ?? [];
    }

    /**
     * Products already in Hubby's shape (see SyncProductsJob::mapProductData). A product with
     * variations brings each variation as a variant; a simple product is its own single variant.
     */
    public function fetchProducts(Store $store): array
    {
        $products = [];
        foreach ($this->pages($store, 'products', ['status' => 'publish']) ?? [] as $product) {
            $variants = [];
            if (($product['type'] ?? '') === 'variable') {
                foreach ($this->pages($store, "products/{$product['id']}/variations") ?? [] as $variation) {
                    $variants[] = [
                        'external_id' => (string) $variation['id'],
                        'name' => implode(' / ', array_column($variation['attributes'] ?? [], 'option')),
                        'sku' => filled($variation['sku'] ?? null) ? $variation['sku'] : 'WOO-VAR-'.$variation['id'],
                        'price' => (float) ($variation['price'] ?: 0),
                        'stock' => (int) ($variation['stock_quantity'] ?? 0),
                    ];
                }
            }
            $sku = filled($product['sku'] ?? null) ? $product['sku'] : 'WOO-'.$product['id'];
            $products[] = [
                'name' => (string) ($product['name'] ?? ''),
                'sku' => $sku,
                'description' => strip_tags((string) ($product['short_description'] ?? '')) ?: null,
                'price' => (float) ($product['price'] ?: 0),
                'stock' => $variants ? array_sum(array_column($variants, 'stock')) : (int) ($product['stock_quantity'] ?? 0),
                'image_url' => $product['images'][0]['src'] ?? null,
                'variants' => $variants ?: [[
                    'external_id' => (string) $product['id'],
                    'name' => (string) ($product['name'] ?? ''),
                    'sku' => $sku,
                    'price' => (float) ($product['price'] ?: 0),
                    'stock' => (int) ($product['stock_quantity'] ?? 0),
                ]],
            ];
        }

        return $products;
    }

    public function fetchInventory(Store $store): array
    {
        $levels = [];
        foreach ($this->fetchProducts($store) as $product) {
            foreach ($product['variants'] as $variant) {
                $levels[] = ['sku' => $variant['sku'], 'quantity' => $variant['stock']];
            }
        }

        return $levels;
    }

    public function updateInventory(Store $store, string $sku, int $qty): bool
    {
        // Stock is only followed by WooCommerce when the product manages it.
        return $this->updateBySku($store, $sku, ['manage_stock' => true, 'stock_quantity' => max(0, $qty)], 'updateInventory');
    }

    public function updatePrice(Store $store, string $sku, float $price): bool
    {
        return $this->updateBySku($store, $sku, ['regular_price' => number_format($price, 2, '.', '')], 'updatePrice');
    }

    public function updateOrderStatus(Store $store, string $externalId, string $status): bool
    {
        $status = match (strtolower($status)) {
            'shipped', 'delivered' => 'completed',
            'canceled' => 'cancelled',
            default => strtolower($status),
        };
        $response = $this->wooClient($store)->put($this->wooUrl($store, "orders/{$externalId}"), ['status' => $status]);
        if ($response->failed()) {
            Log::error("Woo updateOrderStatus failed for {$externalId}: ".$response->body());
        }

        return $response->successful();
    }

    public function cancelOrder(Store $store, string $externalId): bool
    {
        return $this->updateOrderStatus($store, $externalId, 'cancelled');
    }

    /** Find the product or variation that carries a SKU and change it. */
    private function updateBySku(Store $store, string $sku, array $changes, string $what): bool
    {
        $found = $this->wooClient($store)->get($this->wooUrl($store, 'products'), ['sku' => $sku]);
        $item = $found->json('0');
        if ($found->failed() || ! is_array($item)) {
            Log::warning("Woo {$what}: SKU [{$sku}] not found on store {$store->id}.");

            return false;
        }

        // A variation is changed under its parent product.
        $path = ($item['type'] ?? '') === 'variation' && ! empty($item['parent_id'])
            ? "products/{$item['parent_id']}/variations/{$item['id']}"
            : "products/{$item['id']}";
        $response = $this->wooClient($store)->put($this->wooUrl($store, $path), $changes);
        if ($response->failed()) {
            Log::error("Woo {$what} failed for SKU {$sku}: ".$response->body());
        }

        return $response->successful();
    }

    /**
     * Every page of a list endpoint, or null when the store could not be read (so the caller
     * does not mistake a failure for an empty list).
     */
    private function pages(Store $store, string $path, array $query = []): ?array
    {
        $rows = [];
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $response = $this->wooClient($store)->get($this->wooUrl($store, $path), $query + ['per_page' => self::PAGE, 'page' => $page]);
            if ($response->failed()) {
                Log::error("Woo {$path} failed for store {$store->id}: ".Str::limit($response->body(), 300));

                return null;
            }
            $batch = $response->json() ?? [];
            array_push($rows, ...$batch);
            if (count($batch) < self::PAGE) {
                break;
            }
        }

        return $rows;
    }

    // --- Returns two-way sync (spec 03 §5.3) -------------------------------------------------

    public function supportsReturnCapability(string $capability): bool
    {
        // WooCommerce core has no native "return" object (those are plugin territory), but it does
        // have a first-class REST refund endpoint — so refunds push and nothing else does.
        return in_array($capability, config('returns.capabilities.woocommerce', []), true);
    }

    /**
     * Refund an order via the WooCommerce REST API (`POST /orders/{id}/refunds`). Woo authenticates
     * with a consumer key/secret pair over Basic auth; we store them as the integration's
     * access_token (key) and refresh_token (secret).
     *
     * @return array{id:string,status:string,amount:float}|null
     */
    public function refundOrder(Store $store, string $externalOrderId, array $payload): ?array
    {
        $amount = round((float) ($payload['amount'] ?? 0), 2);
        if ($amount <= 0) {
            return null;
        }

        $response = $this->wooClient($store)
            ->post($this->wooUrl($store, "orders/{$externalOrderId}/refunds"), [
                'amount' => number_format($amount, 2, '.', ''),
                'reason' => $payload['note'] ?? 'Refund via Hubby returns',
                'api_refund' => true, // ask the gateway to move the money, not just record it
            ]);

        if ($response->failed()) {
            Log::error("Woo refundOrder failed for {$externalOrderId}: ".$response->body());

            return null;
        }

        $refund = $response->json() ?? [];

        return [
            'id' => (string) ($refund['id'] ?? ''),
            'status' => 'succeeded',
            'amount' => $amount,
        ];
    }

    public function fetchReturns(Store $store, array $params = []): array
    {
        return [];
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
        return null;
    }

    protected function wooClient(Store $store)
    {
        $integration = $store->integration;

        return Http::withBasicAuth(
            (string) $integration?->access_token,
            (string) $integration?->refresh_token,
        )->acceptJson();
    }

    protected function wooUrl(Store $store, string $path): string
    {
        $domain = rtrim((string) $store->domain, '/');

        return "https://{$domain}/wp-json/wc/v3/{$path}";
    }
}
