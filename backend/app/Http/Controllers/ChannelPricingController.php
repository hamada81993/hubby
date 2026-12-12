<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\FeeRule;
use App\Models\Organization;
use App\Models\OrderFee;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Services\Pricing\ChannelPricing;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Pricing per channel: the fees a merchant pays on each channel, and what every listed product
 * leaves after them, so a price that sells at a loss is caught before the sale.
 */
class ChannelPricingController extends Controller
{
    public function __construct(private readonly ChannelPricing $pricing) {}

    /** Every product listed on a store, with what it leaves at its current price. */
    public function store(Request $request, int $id)
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in([ChannelPricing::LOSS, ChannelPricing::THIN, ChannelPricing::OK, ChannelPricing::NO_COST])],
            'search' => 'nullable|string|max:100',
            'target_margin' => 'nullable|numeric|min:0|max:0.9',
        ]);
        $store = $this->findStore($request, $id);
        $rules = $this->pricing->rules($store);
        $target = isset($data['target_margin']) ? (float) $data['target_margin'] : 0.2;

        $variants = ProductVariant::query()
            ->where('organization_id', $store->organization_id)
            ->whereHas('platformProducts', fn ($q) => $q->where('store_id', $store->id))
            ->when($data['search'] ?? null, function ($q, $term) {
                $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $term).'%';
                $q->where(fn ($w) => $w->where('sku', 'like', $like)->orWhereHas('product', fn ($p) => $p->where('name', 'like', $like)));
            })
            ->with('product:id,name,image_url,category_id')
            ->orderBy('id')
            ->get();

        $rows = $variants->map(fn (ProductVariant $v) => [
            'variant_id' => $v->id,
            'sku' => $v->sku,
            'name' => $v->product?->name,
            'image_url' => $v->product?->image_url,
        ] + $this->pricing->quote($store, $v, $this->pricing->currentPrice($store, $v), $rules, $target));

        $counts = $rows->countBy('status');
        if ($data['status'] ?? null) {
            $rows = $rows->where('status', $data['status'])->values();
        }
        // The products losing money come first, the worst at the top.
        $rows = $rows->sortBy(fn ($r) => [$r['status'] === ChannelPricing::LOSS ? 0 : 1, $r['profit'] ?? PHP_INT_MAX])->values();

        return response()->json([
            'store' => ['id' => $store->id, 'name' => $store->name, 'platform' => $store->platform],
            'has_fee_rules' => $rules->isNotEmpty(),
            'counts' => [
                'loss' => $counts[ChannelPricing::LOSS] ?? 0,
                'thin' => $counts[ChannelPricing::THIN] ?? 0,
                'ok' => $counts[ChannelPricing::OK] ?? 0,
                'no_cost' => $counts[ChannelPricing::NO_COST] ?? 0,
            ],
            'rows' => $rows->take(500)->all(),
        ]);
    }

    /** What one product would leave at a price the merchant is thinking about. */
    public function quote(Request $request)
    {
        $data = $request->validate([
            'store_id' => 'required|integer',
            'variant_id' => 'required|integer',
            'price' => 'required|numeric|min:0|max:10000000',
            'target_margin' => 'nullable|numeric|min:0|max:0.9',
        ]);
        $store = $this->findStore($request, (int) $data['store_id']);
        $variant = ProductVariant::where('organization_id', $store->organization_id)->with('product')->findOrFail($data['variant_id']);

        return response()->json($this->pricing->quote($store, $variant, (float) $data['price'], null, (float) ($data['target_margin'] ?? 0.2)));
    }

    public function rules(Request $request)
    {
        $org = (int) $request->header('X-Organization-Id');

        return response()->json([
            'rules' => FeeRule::where('organization_id', $org)->orderBy('platform')->orderBy('type')->get(),
            'categories' => Category::where('organization_id', $org)->orderBy('name')->get(['id', 'name']),
            'types' => OrderFee::TYPES,
            'bases' => array_values(array_diff(FeeRule::BASES, [FeeRule::BASIS_PER_KG])),
        ]);
    }

    public function createRule(Request $request)
    {
        $this->authorizeManager($request);
        $rule = FeeRule::create($this->ruleData($request) + [
            'organization_id' => (int) $request->header('X-Organization-Id'),
            'effective_from' => now()->toDateString(),
            'is_active' => true,
        ]);

        return response()->json($rule, 201);
    }

    public function updateRule(Request $request, int $id)
    {
        $this->authorizeManager($request);
        $rule = FeeRule::where('organization_id', $request->header('X-Organization-Id'))->findOrFail($id);
        $rule->update($this->ruleData($request));

        return response()->json($rule);
    }

    public function deleteRule(Request $request, int $id)
    {
        $this->authorizeManager($request);
        FeeRule::where('organization_id', $request->header('X-Organization-Id'))->findOrFail($id)->delete();

        return response()->noContent();
    }

    private function ruleData(Request $request): array
    {
        $org = (int) $request->header('X-Organization-Id');
        $data = $request->validate([
            'platform' => 'required|string|max:32',
            'store_id' => ['nullable', 'integer', Rule::exists('stores', 'id')->where('organization_id', $org)],
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')->where('organization_id', $org)],
            'sku' => 'nullable|string|max:191',
            'type' => ['required', Rule::in(OrderFee::TYPES)],
            'subtype' => 'nullable|string|max:64',
            'basis' => ['required', Rule::in(array_diff(FeeRule::BASES, [FeeRule::BASIS_PER_KG]))],
            'rate' => 'required|numeric|min:0|max:1000000',
            'min_amount' => 'nullable|numeric|min:0',
            'max_amount' => 'nullable|numeric|min:0',
            'currency' => 'nullable|string|size:3',
            'is_active' => 'nullable|boolean',
        ]);
        if (in_array($data['basis'], FeeRule::ORDER_LEVEL_BASES, true) || $data['basis'] === FeeRule::BASIS_FLAT_PER_UNIT) {
            $data['currency'] ??= 'SAR';
        }
        if (str_starts_with($data['basis'], 'percent') && $data['rate'] > 100) {
            abort(422, 'A percentage fee cannot be more than 100%.');
        }

        return $data;
    }

    private function findStore(Request $request, int $id): Store
    {
        return Store::where('organization_id', $request->header('X-Organization-Id'))->with('organization')->findOrFail($id);
    }

    private function authorizeManager(Request $request): void
    {
        $org = Organization::findOrFail($request->header('X-Organization-Id'));
        $role = $org->users()->where('users.id', $request->user()->id)->first()?->pivot->role;
        abort_unless(in_array($role, ['owner', 'admin'], true), 403);
    }
}
