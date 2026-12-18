<?php

namespace App\Support;

use App\Models\Store;

/**
 * Prices in Hubby and the ERP are stated the organization's way (with VAT or without,
 * organizations.prices_include_vat). A channel may state them the other way
 * (stores.prices_include_vat). This converts between the two at the organization's rate;
 * a channel that has not answered is taken to match the organization.
 */
final class VatConvention
{
    /** A channel's price, as the organization (and its ERP) states prices. */
    public static function toOrganization(float $price, Store $channel): float
    {
        [$channelIncludes, $orgIncludes, $rate] = self::sides($channel);

        return self::convert($price, $channelIncludes ?? $orgIncludes, $orgIncludes, $rate);
    }

    /** An organization price (a price list), as this channel states prices. */
    public static function toChannel(float $price, Store $channel): float
    {
        [$channelIncludes, $orgIncludes, $rate] = self::sides($channel);

        return self::convert($price, $orgIncludes, $channelIncludes ?? $orgIncludes, $rate);
    }

    private static function sides(Store $channel): array
    {
        $organization = $channel->organization;

        return [
            $channel->prices_include_vat,
            (bool) ($organization?->prices_include_vat ?? true),
            (float) ($channel->vat_rate ?? $organization?->default_vat_rate ?? 0.15),
        ];
    }

    private static function convert(float $price, bool $fromIncludes, bool $toIncludes, float $rate): float
    {
        if ($fromIncludes === $toIncludes) {
            return round($price, 4);
        }

        return round($fromIncludes ? $price / (1 + $rate) : $price * (1 + $rate), 4);
    }
}
