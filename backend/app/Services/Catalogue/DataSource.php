<?php

namespace App\Services\Catalogue;

use App\Models\Organization;
use App\Models\Store;
use Illuminate\Support\Facades\DB;

/**
 * Where a merchant's products, stock and prices come from, and the one place allowed to write them.
 */
class DataSource
{
    public const ERP = 'erp';

    public const HUBBY = 'hubby';

    public const STORE = 'store';

    public const ALL = [self::ERP, self::HUBBY, self::STORE];

    /** Platforms that are a back office (ERP), not a sales channel. */
    public const ERP_PLATFORMS = ['odoo'];

    public static function isErp(Store $store): bool
    {
        return in_array($store->platform, self::ERP_PLATFORMS, true);
    }

    /**
     * A store was just connected. If nothing supplies the catalogue yet, the first store that fits
     * the merchant's choice becomes the master, so its products and stock arrive without another step.
     *
     * @return bool whether the store became the master
     */
    public function afterConnect(Store $store): bool
    {
        return DB::transaction(function () use ($store) {
            $org = Organization::whereKey($store->organization_id)->lockForUpdate()->firstOrFail();

            if (! self::isErp($store) && $org->erp_linked_to_channels) {
                // The ERP already sends stock and prices to this channel.
                $store->update(['stock_out' => false, 'prices_out' => false]);
            }

            $fits = match ($org->data_source) {
                self::HUBBY => false,
                self::ERP => self::isErp($store),
                self::STORE => ! self::isErp($store),
                default => true,
            };
            if (! $fits || Store::where('organization_id', $org->id)->where('is_master', true)->exists()) {
                return false;
            }

            $store->update(['is_master' => true, 'safety_stock' => 0]);
            if ($org->data_source === null) {
                $org->update(['data_source' => self::isErp($store) ? self::ERP : self::STORE]);
            }

            return true;
        });
    }

    /** Make a store the master, and the merchant's data source follow it. */
    public function makeMaster(Store $store): void
    {
        DB::transaction(function () use ($store) {
            $org = Organization::whereKey($store->organization_id)->lockForUpdate()->firstOrFail();
            Store::where('organization_id', $org->id)->update(['is_master' => false]);
            $store->update(['is_master' => true, 'safety_stock' => 0]);
            $org->update(['data_source' => self::isErp($store) ? self::ERP : self::STORE]);
        });
    }

    /**
     * The merchant's answer to "where do your products, stock and prices come from?".
     */
    public function choose(Organization $org, string $source, bool $erpLinkedToChannels = false): void
    {
        DB::transaction(function () use ($org, $source, $erpLinkedToChannels) {
            $org = Organization::whereKey($org->id)->lockForUpdate()->firstOrFail();
            $linked = $source === self::ERP && $erpLinkedToChannels;
            $org->update(['data_source' => $source, 'erp_linked_to_channels' => $linked]);

            $master = Store::where('organization_id', $org->id)->where('is_master', true)->first();
            $masterFits = $master && match ($source) {
                self::ERP => self::isErp($master),
                self::STORE => ! self::isErp($master),
                default => false,
            };
            if ($master && ! $masterFits) {
                $master->update(['is_master' => false]);
                $master = null;
            }
            if (! $master && $source !== self::HUBBY) {
                // An already connected store of the right kind takes over, oldest first.
                $candidate = Store::where('organization_id', $org->id)
                    ->when($source === self::ERP,
                        fn ($q) => $q->whereIn('platform', self::ERP_PLATFORMS),
                        fn ($q) => $q->whereNotIn('platform', self::ERP_PLATFORMS))
                    ->orderBy('id')->first();
                $candidate?->update(['is_master' => true, 'safety_stock' => 0]);
            }

            if ($linked) {
                Store::where('organization_id', $org->id)->whereNotIn('platform', self::ERP_PLATFORMS)
                    ->update(['stock_out' => false, 'prices_out' => false]);
            }
        });
    }

    /**
     * Whether a sync from this store may overwrite the stock Hubby holds.
     */
    public static function storeWritesStock(Store $store): bool
    {
        if ($store->is_master) {
            return true;
        }
        $org = $store->organization;

        // Before the merchant chose, and with no master, the old behaviour stays: any store's count lands.
        return $org && $org->data_source === null
            && ! Store::where('organization_id', $store->organization_id)->where('is_master', true)->exists();
    }
}
