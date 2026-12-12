<?php

namespace App\Services\Integrations;

use App\Models\Order;
use App\Models\Store;
use App\Services\Integrations\Contracts\VerifiesConnection;
use App\Models\Integration;
use App\Services\Integrations\Contracts\CapturesOrderFees;
use App\Services\Integrations\Support\AwsSignatureV4;
use App\Services\Profit\FeeCapture\AmazonFeeParser;
use App\Services\Integrations\Contracts\SupportsPricePush;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;

/**
 * Amazon Selling Partner API (SP-API) integration.
 *
 * Every seller is its own account, so nothing about the seller lives in server config:
 *   - store.domain / shop_domain → the Seller ID (Merchant Token)
 *   - store.market               → the country, which decides the marketplace and the region
 *   - integration.refresh_token  → the seller's Login with Amazon refresh token
 *   - integration.access_token   → {"client_id","client_secret"} of the seller's own private
 *     app. Left out when the seller authorised Hubby's public app, whose keys are in config.
 *
 * The refresh token is traded for an access token that lasts an hour, sent in the
 * `x-amz-access-token` header. Amazon dropped the AWS signature requirement in October 2023;
 * requests are still SigV4-signed when IAM credentials are configured.
 */
class AmazonService extends BaseIntegrationService implements CapturesOrderFees, SupportsPricePush, VerifiesConnection
{
    /** country → [SP-API region, marketplace id, Seller Central host, currency]. */
    public const MARKETS = [
        'sa' => ['eu', 'A17E79C6D8DWNP', 'sellercentral.amazon.sa', 'SAR'],
        'ae' => ['eu', 'A2VIGQ35RCS4UG', 'sellercentral.amazon.ae', 'AED'],
        'eg' => ['eu', 'ARBP9OOSHTCHU', 'sellercentral.amazon.eg', 'EGP'],
        'tr' => ['eu', 'A33AVAJ2PDY3EV', 'sellercentral.amazon.com.tr', 'TRY'],
        'gb' => ['eu', 'A1F83G8C2ARO7P', 'sellercentral-europe.amazon.com', 'GBP'],
        'de' => ['eu', 'A1PA6795UKMFR9', 'sellercentral-europe.amazon.com', 'EUR'],
        'us' => ['na', 'ATVPDKIKX0DER', 'sellercentral.amazon.com', 'USD'],
    ];

    /** The most pages of orders one pull follows. */
    private const MAX_PAGES = 20;

    /** The store's market row, falling back to the server default for stores without one. */
    private function market(?Store $store): array
    {
        return self::MARKETS[strtolower((string) $store?->market)] ?? [
            config('services.amazon.region', 'eu'),
            config('services.amazon.marketplace_id', self::MARKETS['sa'][1]),
            self::MARKETS['sa'][2],
            'SAR',
        ];
    }

    private function region(?Store $store = null): string
    {
        return strtolower($this->market($store)[0]);
    }

    private function marketplaceId(Store $store): string
    {
        return $this->market($store)[1];
    }

    private function sellerId(Store $store): string
    {
        return (string) ($store->integration?->shop_domain ?: $store->domain ?: config('services.amazon.seller_id'));
    }

    /** AWS region the SP-API endpoint lives in (for SigV4). */
    private function signingRegion(?Store $store = null): string
    {
        return match ($this->region($store)) {
            'eu' => 'eu-west-1',
            'fe' => 'us-west-2',
            default => 'us-east-1',
        };
    }

    private function endpoint(?Store $store = null): string
    {
        return match ($this->region($store)) {
            'eu' => 'https://sellingpartnerapi-eu.amazon.com',
            'fe' => 'https://sellingpartnerapi-fe.amazon.com',
            default => 'https://sellingpartnerapi-na.amazon.com',
        };
    }

    /** Where a seller authorises Hubby's public app. Each country has its own Seller Central. */
    public function getAuthUrl(?string $market = null): string
    {
        $appId = config('services.amazon.app_id');
        $host = self::MARKETS[strtolower((string) $market)][2] ?? self::MARKETS['sa'][2];
        $state = csrf_token();

        return "https://{$host}/apps/authorize/consent"
            . "?application_id={$appId}&state={$state}";
    }

    public function exchangeCode(string $code): array
    {
        $response = Http::asForm()->post('https://api.amazon.com/auth/o2/token', [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'client_id' => config('services.amazon.client_id'),
            'client_secret' => config('services.amazon.client_secret'),
        ]);

        return $response->json() ?? [];
    }

    /** Drop the cached access token so the next call trades the refresh token again. */
    public function refreshToken(Integration $integration): void
    {
        Cache::forget("amazon.token.{$integration->id}");
    }

    /** The app keys this seller's refresh token belongs to: their own, or Hubby's. */
    private function appKeys(Integration $integration): array
    {
        $own = json_decode((string) $integration->access_token, true);

        return is_array($own) && ! empty($own['client_id']) && ! empty($own['client_secret'])
            ? [$own['client_id'], $own['client_secret']]
            : [config('services.amazon.client_id'), config('services.amazon.client_secret')];
    }

    /** A current access token for the seller, renewed a little before its hour is up. */
    private function accessToken(Integration $integration): string
    {
        return Cache::remember("amazon.token.{$integration->id}", now()->addMinutes(50), function () use ($integration) {
            [$clientId, $clientSecret] = $this->appKeys($integration);
            $response = Http::asForm()->post('https://api.amazon.com/auth/o2/token', [
                'grant_type' => 'refresh_token',
                'refresh_token' => $integration->refresh_token,
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
            ]);
            if ($response->failed() || ! $response->json('access_token')) {
                throw new \RuntimeException('Amazon did not accept the app keys and refresh token: '.Str::limit($response->body(), 200));
            }

            return (string) $response->json('access_token');
        });
    }

    public function verifyConnection(Store $store): void
    {
        $this->verify($store);
    }

    /** Checks the keys by asking Amazon which marketplaces the seller takes part in. */
    public function verify(Store $store): void
    {
        Cache::forget("amazon.token.{$store->integration->id}");
        $response = $this->getHttpClient($store->integration)->get($this->endpoint($store).'/sellers/v1/marketplaceParticipations');
        if ($response->failed()) {
            throw new \RuntimeException('Amazon refused the connection: '.Str::limit($response->body(), 200));
        }
    }

    protected function getHttpClient(Integration $integration)
    {
        $client = Http::withHeaders([
            'x-amz-access-token' => $this->accessToken($integration),
            'user-agent' => 'Hubby/1.0 (Language=PHP)',
        ]);

        $signer = $this->signer($integration->store);
        if ($signer === null) {
            return $client;
        }

        // Sign at send time: SigV4 covers the fully-built request (method, path, query, headers,
        // body), none of which exist yet here.
        return $client->withRequestMiddleware(
            fn (RequestInterface $request) => $signer->sign($request, now())
        );
    }

    /** Build the SigV4 signer, or null when IAM credentials aren't provisioned. */
    private function signer(?Store $store = null): ?AwsSignatureV4
    {
        $accessKey = config('services.amazon.aws_access_key_id');
        $secretKey = config('services.amazon.aws_secret_access_key');

        if (! $accessKey || ! $secretKey) {
            return null;
        }

        return new AwsSignatureV4(
            accessKey: $accessKey,
            secretKey: $secretKey,
            region: $this->signingRegion($store),
            service: 'execute-api',
            sessionToken: config('services.amazon.aws_session_token'),
        );
    }

    /**
     * Orders changed since the last pull, each with its lines under `OrderItems`. The lines
     * need a call per order, made only for orders that are new to us or whose status moved.
     *
     * Uses Orders API v0, which Amazon keeps running until 27 March 2027.
     */
    public function fetchOrders(Store $store, array $params = []): array
    {
        $startedAt = now();
        $base = $this->endpoint($store);
        $query = $params + [
            'MarketplaceIds' => $this->marketplaceId($store),
            'LastUpdatedAfter' => $this->ordersSince($store)->utc()->format('Y-m-d\TH:i:s\Z'),
            'MaxResultsPerPage' => 100,
        ];

        $orders = [];
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $response = $this->getHttpClient($store->integration)->get($base.'/orders/v0/orders', $query);
            if ($response->failed()) {
                Log::error('Amazon fetchOrders failed: '.Str::limit($response->body(), 300));

                return $orders;
            }
            array_push($orders, ...($response->json('payload.Orders') ?? []));
            $next = $response->json('payload.NextToken');
            if (! $next) {
                break;
            }
            // A follow-up page is asked for by its token alone.
            $query = ['MarketplaceIds' => $this->marketplaceId($store), 'NextToken' => $next];
        }
        $this->ordersPulled($store, $startedAt);

        foreach ($orders as $i => $order) {
            $orders[$i]['OrderItems'] = [];
            if ($this->alreadyHeld($store, (string) $order['AmazonOrderId'], strtolower((string) ($order['OrderStatus'] ?? '')))) {
                continue;
            }
            $items = $this->getHttpClient($store->integration)->get($base."/orders/v0/orders/{$order['AmazonOrderId']}/orderItems");
            $orders[$i]['OrderItems'] = $items->json('payload.OrderItems') ?? [];
        }

        return $orders;
    }

    /**
     * Amazon has no simple call that lists a seller's own offers, so products come from the
     * master store and are matched to Amazon by seller SKU (see Product codes).
     */
    public function fetchProducts(Store $store): array
    {
        return [];
    }

    /** Amazon is a sales channel here, never the stock master. */
    public function fetchInventory(Store $store): array
    {
        return [];
    }

    /** Sets the quantity of a seller-fulfilled SKU. Stock held by Amazon (FBA) is not ours to set. */
    public function updateInventory(Store $store, string $sku, int $qty): bool
    {
        return $this->patchListing($store, $sku, [
            'op' => 'replace',
            'path' => '/attributes/fulfillment_availability',
            'value' => [['fulfillment_channel_code' => 'DEFAULT', 'quantity' => max(0, $qty)]],
        ], 'updateInventory');
    }

    public function updatePrice(Store $store, string $sku, float $price): bool
    {
        return $this->patchListing($store, $sku, [
            'op' => 'merge',
            'path' => '/attributes/purchasable_offer',
            'value' => [[
                'currency' => $this->market($store)[3],
                'audience' => 'ALL',
                'marketplace_id' => $this->marketplaceId($store),
                'our_price' => [['schedule' => [['value_with_tax' => $price]]]],
            ]],
        ], 'updatePrice');
    }

    /** One change to a listing through the Listings Items API. */
    private function patchListing(Store $store, string $sku, array $patch, string $what): bool
    {
        $sellerId = $this->sellerId($store);
        if ($sellerId === '') {
            Log::warning("Amazon {$what} skipped: store {$store->id} has no Seller ID.");

            return false;
        }

        $url = $this->endpoint($store)."/listings/2021-08-01/items/{$sellerId}/".rawurlencode($sku)
            .'?marketplaceIds='.$this->marketplaceId($store);
        $response = $this->getHttpClient($store->integration)->patch($url, ['productType' => 'PRODUCT', 'patches' => [$patch]]);

        // Amazon answers 200 for a patch it then rejects; the verdict is in `status`.
        if ($response->failed() || strtoupper((string) $response->json('status')) === 'INVALID') {
            Log::error("Amazon {$what} failed for {$sku}: ".Str::limit($response->body(), 300));

            return false;
        }

        return true;
    }

    /**
     * Actual per-order fees from SP-API Finances (commission, FBA fulfilment, etc.).
     * Requires the Finance role on the app; SigV4-signed like every other SP-API call.
     */
    public function fetchOrderFees(Store $store, Order $order): array
    {
        $response = $this->getHttpClient($store->integration)
            ->get($this->endpoint($store)."/finances/v0/orders/{$order->external_id}/financialEvents");

        if ($response->failed()) {
            Log::error("Amazon fetchOrderFees failed for {$order->external_id}: ".$response->body());

            return [];
        }

        return AmazonFeeParser::parse($response->json('payload.FinancialEvents') ?? []);
    }

    public function updateOrderStatus(Store $store, string $externalId, string $status): bool
    {
        // Amazon order status is seller-driven only for cancellation/confirmation;
        // arbitrary status transitions aren't supported via SP-API.
        if (in_array(strtolower($status), ['cancelled', 'canceled'], true)) {
            return $this->cancelOrder($store, $externalId);
        }

        Log::info("Amazon has no direct status mapping for [{$status}] (order {$externalId}).");
        return false;
    }

    public function cancelOrder(Store $store, string $externalId): bool
    {
        Log::info("Amazon order cancellation requested for {$externalId} (handled via seller feed).");
        return false;
    }
}
