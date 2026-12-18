<?php

use App\Jobs\AmortizeExpensesJob;
use App\Jobs\GenerateDailyAnalyticsJob;
use App\Jobs\RefreshTokenJob;
use App\Jobs\SyncInventoryJob;
use App\Jobs\SyncOrdersJob;
use App\Jobs\SyncProductsJob;
use App\Jobs\WriteErpProductJob;
use App\Jobs\WriteErpSaleOrderJob;
use App\Models\ChannelListing;
use App\Models\Order;
use App\Models\Store;
use Illuminate\Support\Facades\Schedule;

Schedule::job(new RefreshTokenJob)->hourly();
Schedule::job(new GenerateDailyAnalyticsJob)->dailyAt('00:00');
Schedule::job(new SyncInventoryJob)->everyFiveMinutes();
// Channel orders the ERP did not take yet (it was down, or a product was not linked): try
// again every 10 minutes, then hourly for good once the merchant has been told. A run that
// died half way is taken over too. An order is never dropped.
$erpBacklog = fn () => Order::whereNotIn('status', ['cancelled', 'canceled', 'unsupplied'])
    ->where(fn ($q) => $q->where('erp_status', 'failed')
        ->orWhere(fn ($q) => $q->where('erp_status', 'writing')->where('updated_at', '<', now()->subMinutes(WriteErpSaleOrderJob::STALE_MINUTES)))
        ->orWhere(fn ($q) => $q->where('erp_status', 'pending')->where('updated_at', '<', now()->subMinutes(WriteErpSaleOrderJob::STALE_MINUTES))));
Schedule::call(fn () => $erpBacklog()->where('erp_attempts', '<', WriteErpSaleOrderJob::MAX_ATTEMPTS)
    ->pluck('id')->each(fn ($id) => WriteErpSaleOrderJob::dispatch($id)))->everyTenMinutes()->name('retry-erp-sale-orders');
Schedule::call(fn () => $erpBacklog()->where('erp_attempts', '>=', WriteErpSaleOrderJob::MAX_ATTEMPTS)
    ->pluck('id')->each(fn ($id) => WriteErpSaleOrderJob::dispatch($id)))->hourly()->name('retry-erp-sale-orders-hourly');
// Integrations are pulled over each platform's API on a schedule, never left to webhooks alone.
// Orders every minute: the closest an API pull gets to live.
Schedule::job(new SyncOrdersJob(null, null, null, true))->everyMinute();
// Products and prices hourly, from the master store only: pulling every channel would let each
// one overwrite the price in turn.
// Each sales channel's products are compared with Hubby's every hour: new ones are listed,
// linked or created as the store is set to (new_products).
Schedule::call(fn () => Store::where('is_master', false)->where('platform', '!=', 'odoo')->where('status', 'connected')->get()
    ->filter(fn (Store $store) => $store->newProductsMode() !== 'off')
    ->each(fn (Store $store) => SyncProductsJob::dispatch($store)))->hourly()->name('compare-channel-products');
// Products made in Hubby from a channel that the ERP has not taken yet: try again.
Schedule::call(fn () => ChannelListing::where('status', 'created')->whereNotNull('erp_error')->whereNotNull('product_variant_id')
    ->pluck('product_variant_id', 'id')->each(fn ($variantId, $id) => WriteErpProductJob::dispatch($variantId, $id)))->hourly()->name('retry-erp-products');
Schedule::call(fn () => Store::where('is_master', true)->each(fn ($store) => SyncProductsJob::dispatch($store)))
    ->hourly()->name('sync-master-products');
// Keep expense_allocations current so the P&L's operating-expenses line stays accurate (spec 01).
Schedule::job(new AmortizeExpensesJob)->dailyAt('00:15');
