<?php

namespace App\Services\Integrations;

use App\Models\Integration;
use App\Models\Order;
use App\Models\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

abstract class BaseIntegrationService implements IntegrationServiceInterface
{
    /** Pulls overlap by this much, so an order changed while the last pull ran is not missed. */
    private const PULL_OVERLAP_MINUTES = 15;

    protected function getHttpClient(Integration $integration)
    {
        return Http::withToken($integration->access_token);
    }

    /**
     * The moment to ask a channel for orders changed since: the start of the last pull that
     * finished, less an overlap. A store's first pull goes back $firstDays.
     */
    protected function ordersSince(Store $store, int $firstDays = 30): Carbon
    {
        $last = Cache::get("orders.pulled.{$store->id}");

        return $last
            ? Carbon::createFromTimestamp((int) $last)->subMinutes(self::PULL_OVERLAP_MINUTES)
            : now()->subDays($firstDays);
    }

    /** Record that a pull which began at $startedAt read everything it asked for. */
    protected function ordersPulled(Store $store, Carbon $startedAt): void
    {
        Cache::forever("orders.pulled.{$store->id}", $startedAt->getTimestamp());
    }

    /**
     * Whether we already hold this order in this status. Channels that need a second call per
     * order for its lines use this to make that call only for new or changed orders.
     */
    protected function alreadyHeld(Store $store, string $externalId, string $status): bool
    {
        return Order::where('store_id', $store->id)->where('external_id', $externalId)->value('status') === $status;
    }
}
