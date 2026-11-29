<?php

namespace App\Services\Integrations;

use App\Models\Integration;
use App\Models\PlatformProduct;
use App\Models\Store;
use App\Services\Integrations\Contracts\SupportsPricePush;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Zid Merchant API (https://docs.zid.sa).
 *
 * Zid issues two tokens together and wants both on every call. We store:
 *   - access_token  → the `authorization` token, sent as "Authorization: Bearer …"
 *   - refresh_token → the manager `access_token`, sent as "X-Manager-Token"
 *   - shop_domain / store.domain → the store id
 *
 * Both tokens last years, so nothing is refreshed here. Everything is pulled or pushed on
 * our schedule; Zid allows 60 requests a minute per store.
 */
class ZidService extends BaseIntegrationService implements SupportsPricePush
{
    private const PAGE = 100;

    private const MAX_PAGES = 30;

    private function apiBase(): string
    {
        return rtrim(config('services.zid.base_url', 'https://api.zid.sa/v1'), '/');
    }

    /** Connected with tokens from the merchant's Zid app until Hubby's own Zid app is live. */
    public function getAuthUrl(): string
    {
        return '';
    }

    public function exchangeCode(string $code): array
    {
        return [];
    }

    public function refreshToken(Integration $integration): void {}

    protected function getHttpClient(Integration $integration)
    {
        return Http::withToken((string) $integration->access_token)
            ->acceptJson()
            ->withHeaders([
                'X-Manager-Token' => (string) $integration->refresh_token,
                'Store-Id' => (string) $integration->shop_domain,
                'Role' => 'Manager',
                'Accept-Language' => 'en',
            ]);
    }

    /** Orders changed since the last pull, with their lines. */
    public function fetchOrders(Store $store, array $params = []): array
    {
        $startedAt = now();
        $orders = $this->pages($store, '/managers/store/orders', 'orders', $params + [
            // The default list leaves the products out.
            'payload_type' => 'default',
            'date_attribute' => 'updated_at',
            'date_from' => $this->ordersSince($store)->toDateString(),
            'per_page' => self::PAGE,
        ], 'page');
        if ($orders !== null) {
            $this->ordersPulled($store, $startedAt);
        }

        return $orders ?? [];
    }

    /** Products already in Hubby's shape (see SyncProductsJob::mapProductData). */
    public function fetchProducts(Store $store): array
    {
        $products = [];
        foreach ($this->pages($store, '/products/', 'results', ['page_size' => self::PAGE, 'extended' => 'true'], 'page') ?? [] as $product) {
            $variants = array_map(fn (array $v) => $this->variant($v), $product['variants'] ?? []);
            $own = $this->variant($product);
            $products[] = [
                'name' => $own['name'],
                'sku' => $own['sku'],
                'description' => $this->text($product['short_description'] ?? null) ?: null,
                'price' => $own['price'],
                'stock' => $variants ? array_sum(array_column($variants, 'stock')) : $own['stock'],
                'image_url' => $product['images'][0]['image']['medium'] ?? $product['images'][0]['image']['full_size'] ?? null,
                'variants' => $variants ?: [$own],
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
        return $this->updateBySku($store, $sku, ['quantity' => max(0, $qty), 'is_infinite' => false], 'updateInventory');
    }

    public function updatePrice(Store $store, string $sku, float $price): bool
    {
        return $this->updateBySku($store, $sku, ['price' => $price], 'updatePrice');
    }

    public function updateOrderStatus(Store $store, string $externalId, string $status): bool
    {
        $status = match (strtolower($status)) {
            'processing' => 'preparing',
            'shipped' => 'indelivery',
            'canceled' => 'cancelled',
            default => strtolower($status),
        };
        $response = $this->getHttpClient($store->integration)
            ->post($this->apiBase()."/managers/store/orders/{$externalId}/change-order-status", ['order_status' => $status]);
        if ($response->failed()) {
            Log::error("Zid updateOrderStatus failed for {$externalId}: ".Str::limit($response->body(), 300));
        }

        return $response->successful();
    }

    public function cancelOrder(Store $store, string $externalId): bool
    {
        return $this->updateOrderStatus($store, $externalId, 'cancelled');
    }

    /** Change the Zid product that carries a SKU. Variants are products of their own in Zid. */
    private function updateBySku(Store $store, string $sku, array $changes, string $what): bool
    {
        $id = $this->productIdForSku($store, $sku);
        if (! $id) {
            Log::warning("Zid {$what}: SKU [{$sku}] not found on store {$store->id}.");

            return false;
        }
        $response = $this->getHttpClient($store->integration)->patch($this->apiBase()."/products/{$id}/", $changes);
        if ($response->failed()) {
            Log::error("Zid {$what} failed for SKU {$sku}: ".Str::limit($response->body(), 300));
        }

        return $response->successful();
    }

    /** The product id remembered from the last product sync, else a search of the store. */
    private function productIdForSku(Store $store, string $sku): ?string
    {
        $known = PlatformProduct::where('store_id', $store->id)
            ->where(fn ($q) => $q->where('external_sku', $sku)->orWhereHas('productVariant', fn ($v) => $v->where('sku', $sku)))
            ->where('external_id', '!=', '')
            ->value('external_id');
        if ($known) {
            return (string) $known;
        }

        $response = $this->getHttpClient($store->integration)->get($this->apiBase().'/products/', ['search' => $sku, 'extended' => 'true']);
        foreach ($response->json('results') ?? [] as $product) {
            foreach ([$product, ...($product['variants'] ?? [])] as $candidate) {
                if (($candidate['sku'] ?? null) === $sku) {
                    return (string) $candidate['id'];
                }
            }
        }

        return null;
    }

    /** One Zid product (or variant) as a Hubby variant. */
    private function variant(array $product): array
    {
        return [
            'external_id' => (string) $product['id'],
            'name' => $this->text($product['name'] ?? ''),
            'sku' => filled($product['sku'] ?? null) ? (string) $product['sku'] : 'ZID-'.$product['id'],
            'price' => (float) ($product['sale_price'] ?? $product['price'] ?? 0),
            'stock' => (int) ($product['quantity'] ?? 0),
        ];
    }

    /** Zid returns names either as text or as {ar, en}. */
    private function text(mixed $value): string
    {
        return is_array($value) ? (string) ($value['en'] ?? $value['ar'] ?? '') : (string) $value;
    }

    /** Every page of a list, or null when the store could not be read. */
    private function pages(Store $store, string $path, string $key, array $query, string $pageParam): ?array
    {
        $rows = [];
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $response = $this->getHttpClient($store->integration)->get($this->apiBase().$path, $query + [$pageParam => $page]);
            if ($response->failed()) {
                Log::error("Zid {$path} failed for store {$store->id}: ".Str::limit($response->body(), 300));

                return null;
            }
            $batch = $response->json($key) ?? [];
            array_push($rows, ...$batch);
            if (count($batch) < self::PAGE) {
                break;
            }
        }

        return $rows;
    }
}
