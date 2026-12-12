<?php

namespace App\Services\Pricing;

use App\Models\FeeRule;
use App\Models\PriceListItem;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Services\Profit\CostResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What one unit sold on a channel leaves the merchant, before the sale happens.
 *
 * It uses the same fee rules the profit report applies after a sale, the store's VAT settings and
 * the SKU's cost, so the number here is the number the profit report will show later. A single
 * unit is a single order, so order-level fees (a flat shipping charge) fall on that one unit.
 */
class ChannelPricing
{
    public const LOSS = 'loss';
    public const THIN = 'thin';
    public const OK = 'ok';
    public const NO_COST = 'no_cost';

    /** A margin under this share of the net price is flagged as thin. */
    public const THIN_MARGIN = 0.05;

    public function __construct(private readonly CostResolver $costs) {}

    /** The fee rules in force today for this store, most specific first. */
    public function rules(Store $store): Collection
    {
        return FeeRule::query()
            ->matching((int) $store->organization_id, (string) $store->platform, $store->id, now()->toDateString())
            ->get();
    }

    /** The price the channel sells this variant at: its price list's price, or the variant's own. */
    public function currentPrice(Store $store, ProductVariant $variant): float
    {
        if ($store->price_list_id) {
            $listed = PriceListItem::where('price_list_id', $store->price_list_id)
                ->where('product_variant_id', $variant->id)->value('price');
            if ($listed !== null) {
                return (float) $listed;
            }
        }

        return (float) $variant->price;
    }

    public function quote(Store $store, ProductVariant $variant, float $price, ?Collection $rules = null, ?float $targetMargin = null): array
    {
        $rules ??= $this->rules($store);
        $categoryId = $variant->product?->category_id;
        [$vatRate, $inclusive] = $this->vat($store);

        // Most specific rule per (type, subtype), as the profit report picks them.
        $percent = 0.0;
        $flat = 0.0;
        $fees = [];
        $seen = [];
        foreach ($rules as $rule) {
            if ($rule->sku !== null && $rule->sku !== $variant->sku) {
                continue;
            }
            if ($rule->category_id !== null && $rule->category_id !== $categoryId) {
                continue;
            }
            $slot = $rule->type.'|'.($rule->subtype ?? '-');
            if (isset($seen[$slot])) {
                continue;
            }
            $seen[$slot] = true;

            $isPercent = in_array($rule->basis, [FeeRule::BASIS_PERCENT_OF_ITEM, FeeRule::BASIS_PERCENT_OF_ORDER], true);
            if (! $isPercent && ! in_array($rule->basis, [FeeRule::BASIS_FLAT_PER_ORDER, FeeRule::BASIS_FLAT_PER_UNIT], true)) {
                continue; // per_kg needs a weight we don't store yet
            }
            $amount = $isPercent ? $price * (float) $rule->rate / 100 : (float) $rule->rate;
            $clamped = $this->clamp($amount, $rule);
            // A floor or cap makes the fee stop following the price: count it as flat at this price.
            if ($isPercent && abs($clamped - $amount) < 0.00001) {
                $percent += (float) $rule->rate / 100;
            } else {
                $flat += $clamped;
            }
            $fees[] = ['rule_id' => $rule->id, 'type' => $rule->type, 'subtype' => $rule->subtype, 'amount' => round($clamped, 2)];
        }

        $netFactor = $inclusive && $vatRate > 0 ? 1 / (1 + $vatRate) : 1.0;
        $netPrice = $price * $netFactor;
        $feesTotal = array_sum(array_column($fees, 'amount'));

        $resolved = $this->costs->resolve((int) $store->organization_id, $variant->sku, $store->id, Carbon::now());
        $cost = $resolved->isFound() ? (float) $resolved->landedUnitCostBase : null;

        $profit = $cost === null ? null : $netPrice - $feesTotal - $cost;
        $margin = $profit === null || $netPrice <= 0 ? null : $profit / $netPrice;

        return [
            'price' => round($price, 2),
            'vat' => round($price - $netPrice, 2),
            'net_price' => round($netPrice, 2),
            'fees' => $fees,
            'fees_total' => round($feesTotal, 2),
            'cost' => $cost === null ? null : round($cost, 2),
            'profit' => $profit === null ? null : round($profit, 2),
            'margin' => $margin === null ? null : round($margin, 4),
            'break_even_price' => $cost === null ? null : $this->priceFor($cost + $flat, $percent, $netFactor, 0.0),
            'suggested_price' => $cost === null || $targetMargin === null ? null : $this->priceFor($cost + $flat, $percent, $netFactor, $targetMargin),
            'status' => match (true) {
                $profit === null => self::NO_COST,
                $profit < 0 => self::LOSS,
                $margin < self::THIN_MARGIN => self::THIN,
                default => self::OK,
            },
            'has_fee_rules' => $fees !== [],
        ];
    }

    /**
     * The price at which profit is the target share of the net price:
     * p·n − p·r − fixed = m·p·n  →  p = fixed / (n(1 − m) − r).
     * Null when fees alone take that much of every riyal, so no price is high enough.
     */
    private function priceFor(float $fixed, float $percent, float $netFactor, float $margin): ?float
    {
        $perRiyal = $netFactor * (1 - $margin) - $percent;

        return $perRiyal <= 0 ? null : round($fixed / $perRiyal, 2);
    }

    private function clamp(float $amount, FeeRule $rule): float
    {
        if ($rule->min_amount !== null) {
            $amount = max($amount, (float) $rule->min_amount);
        }
        if ($rule->max_amount !== null) {
            $amount = min($amount, (float) $rule->max_amount);
        }

        return $amount;
    }

    /** @return array{0: float, 1: bool} VAT rate and whether prices include it, as the profit report reads them. */
    private function vat(Store $store): array
    {
        $org = $store->organization;
        $rate = (float) ($store->vat_rate ?? $org?->default_vat_rate ?? 0);
        $inclusive = $store->prices_include_vat ?? $org?->prices_include_vat ?? true;

        return [$rate, (bool) $inclusive];
    }
}
