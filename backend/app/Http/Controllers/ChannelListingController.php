<?php

namespace App\Http\Controllers;

use App\Jobs\SyncProductsJob;
use App\Jobs\WriteErpProductJob;
use App\Models\ChannelListing;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Services\Catalogue\ChannelListings;
use App\Support\SyncErrorText;
use Illuminate\Http\Request;

/** "New products from platforms": what the stores have and Hubby does not, and what to do. */
class ChannelListingController extends Controller
{
    public function index(Request $request)
    {
        $organizationId = (int) $request->header('X-Organization-Id');
        $status = $request->query('status', 'new');
        $erp = Store::where('organization_id', $organizationId)->where('is_master', true)->with('integration')->first();

        $listings = ChannelListing::where('organization_id', $organizationId)
            ->when($status !== 'all', fn ($q) => $q->where('status', in_array($status, ['new', 'linked', 'created', 'ignored'], true) ? $status : 'new'))
            ->when($request->filled('store_id'), fn ($q) => $q->where('store_id', $request->integer('store_id')))
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', '%'.$request->query('search').'%')
                ->orWhere('sku', 'like', '%'.$request->query('search').'%')))
            ->with('store:id,name,platform', 'productVariant:id,sku')
            ->orderByDesc('id')
            ->paginate(min(100, max(10, $request->integer('per_page', 50))));

        $listings->getCollection()->transform(function (ChannelListing $listing) use ($erp) {
            $data = $listing->only(['id', 'external_id', 'sku', 'name', 'price', 'stock', 'image_url', 'status', 'seen_at']);
            $data['store'] = $listing->store?->only(['id', 'name', 'platform']);
            $data['variant_sku'] = $listing->productVariant?->sku;
            $data['erp_error'] = $listing->erp_error ? SyncErrorText::clean($listing->erp_error, $erp?->integration) : null;

            return $data;
        });

        return response()->json($listings->toArray() + ['counts' => ChannelListing::where('organization_id', $organizationId)
            ->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')]);
    }

    /** It is a product we already have: link it (name another SKU, or use the code it came with). */
    public function link(Request $request, int $id, ChannelListings $listings)
    {
        $org = $this->managedOrganization($request);
        $listing = $this->listing($org, $id);
        $data = $request->validate(['sku' => 'required|string|max:191']);
        $variant = ProductVariant::where('sku', $data['sku'])
            ->whereHas('product', fn ($q) => $q->where('organization_id', $org->id))->first();
        abort_unless($variant, 422, 'No product in Hubby has that SKU.');

        $listings->link($listing, $variant);

        return response()->json(['message' => 'Linked.', 'variant_sku' => $variant->sku]);
    }

    /** It is new: make it in Hubby, and in the ERP when there is one. */
    public function create(Request $request, int $id, ChannelListings $listings)
    {
        $org = $this->managedOrganization($request);
        $listing = $this->listing($org, $id);
        abort_if($listing->status === 'created' && ! $listing->erp_error, 422, 'Already created.');

        if ($listing->status === 'created' && $listing->product_variant_id) {
            // Made in Hubby, refused by the ERP: try the ERP again.
            WriteErpProductJob::dispatch($listing->product_variant_id, $listing->id);
        } else {
            $listings->create($listing);
        }

        return response()->json(['message' => 'Created.']);
    }

    public function ignore(Request $request, int $id)
    {
        $listing = $this->listing($this->managedOrganization($request), $id);
        $listing->update(['status' => $request->boolean('undo') ? 'new' : 'ignored']);

        return response()->json(['message' => 'Saved.']);
    }

    /** Compare a store's products now, instead of waiting for the hourly check. */
    public function refresh(Request $request, int $storeId)
    {
        $org = $this->managedOrganization($request);
        $store = Store::where('organization_id', $org->id)->where('is_master', false)->findOrFail($storeId);
        SyncProductsJob::dispatch($store);

        return response()->json(['message' => 'Checking.']);
    }

    private function listing(Organization $org, int $id): ChannelListing
    {
        return ChannelListing::where('organization_id', $org->id)->with('store')->findOrFail($id);
    }

    private function managedOrganization(Request $request): Organization
    {
        $org = Organization::findOrFail($request->header('X-Organization-Id'));
        $role = $org->users()->where('users.id', $request->user()->id)->first()?->pivot->role;
        abort_unless(in_array($role, ['owner', 'admin'], true), 403);

        return $org;
    }
}
