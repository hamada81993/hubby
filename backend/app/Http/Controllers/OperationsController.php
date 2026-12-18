<?php

namespace App\Http\Controllers;

use App\Jobs\WriteErpSaleOrderJob;
use App\Models\CodTransaction;
use App\Models\Order;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ReturnRequest;
use App\Models\Shipment;
use App\Models\Store;
use App\Models\SyncLog;
use App\Support\ErpErrorKind;
use App\Support\SyncErrorText;
use Illuminate\Http\Request;

/** Live operational queues. Financial reports keep their separate cost.access gate. */
class OperationsController extends Controller
{
    private function queues(Request $request): array
    {
        $org = (int) $request->header('X-Organization-Id');
        $stores = Store::where('organization_id', $org)->when($request->integer('store_id'), fn ($q, $id) => $q->whereKey($id))->select('id');

        return [
            'fulfillment' => Order::whereIn('store_id', clone $stores)->whereIn('status', ['pending', 'processing', 'paid', 'authorized'])->where('is_held', false)
                ->where(fn ($q) => $q->whereNull('fulfillment_status')->orWhereNotIn('fulfillment_status', ['fulfilled', 'shipped', 'delivered'])),
            'held' => Order::whereIn('store_id', clone $stores)->where('is_held', true)->whereNotIn('status', ['cancelled', 'completed', 'refunded']),
            'delivery' => Shipment::where('organization_id', $org)->whereIn('store_id', clone $stores)->where(function ($q) {
                $q->whereIn('status', ['exception', 'delivery_attempted', 'failed_attempt', 'held', 'lost', 'damaged'])
                    ->orWhere(fn ($q) => $q->whereNotIn('status', Shipment::FINAL_STATUSES)->where('estimated_delivery_at', '<', now()));
            }),
            'cod' => CodTransaction::where('organization_id', $org)->whereIn('store_id', clone $stores)->where('status', 'collected')->where('due_at', '<', now()),
            'returns' => ReturnRequest::where('organization_id', $org)->whereIn('store_id', clone $stores)->whereIn('status', ['requested', 'received']),
            'stock' => ProductVariant::where('organization_id', $org)->where('stock', '<=', 5)
                ->when($request->integer('store_id'), fn ($q, $id) => $q->whereHas('platformProducts', fn ($p) => $p->where('store_id', $id))),
        ];
    }

    public function summary(Request $request)
    {
        $request->validate(['store_id' => 'nullable|integer']);
        $queues = $this->queues($request);
        $org = Organization::findOrFail($request->header('X-Organization-Id'));
        $stores = Store::where('organization_id', $org->id)->get(['id', 'name', 'platform']);

        return response()->json([
            'generated_at' => now()->toIso8601String(),
            'base_currency' => $org->base_currency ?? 'SAR',
            'stores' => $stores,
            'queues' => collect($queues)->map(fn ($q, $key) => ['key' => $key, 'count' => $q->count()])->values(),
            'stock_threshold' => 5,
        ]);
    }

    public function queue(Request $request, string $kind)
    {
        $queues = $this->queues($request);
        abort_unless(isset($queues[$kind]), 404);
        $rows = $queues[$kind]->orderBy('id')->paginate(20);
        $rows->through(fn ($row) => [
            'id' => $row->id,
            'label' => match ($kind) {
                'stock' => $row->sku,
                'returns' => $row->rma_number,
                'delivery' => $row->tracking_number ?? $row->reference ?? (string) $row->id,
                'cod' => $row->awb_number ?? (string) $row->order_id,
                default => $row->external_id,
            },
            'status' => $kind === 'stock' ? (string) $row->stock : $row->status,
            'href' => match ($kind) {
                'stock' => '/products/'.$row->product_id,
                'returns' => '/returns/'.$row->id,
                'delivery' => '/shipments/'.$row->id,
                'cod' => '/orders/'.$row->order_id,
                default => '/orders/'.$row->id,
            },
        ]);

        return response()->json($rows);
    }

    public function health(Request $request)
    {
        $stores = Store::where('organization_id', $request->header('X-Organization-Id'))->with('integration')->get();

        return response()->json($stores->map(function ($store) {
            // Provider error strings can contain credentials, so a failed job's reason is cleaned first.
            $logs = SyncLog::where('store_id', $store->id)->latest('id')->limit(15)->get(['id', 'type', 'status', 'message', 'created_at', 'updated_at'])
                ->map(function (SyncLog $log) use ($store) {
                    $log->message = $log->status === 'failed' ? SyncErrorText::clean($log->message, $store->integration) : null;

                    return $log;
                });
            $latest = SyncLog::whereIn('id', SyncLog::where('store_id', $store->id)->selectRaw('MAX(id)')->groupBy('type'))
                ->get(['id', 'type', 'status', 'updated_at']);
            $running = $latest->contains(fn ($log) => in_array($log->status, ['queued', 'in_progress']));
            $stalled = $latest->contains(fn ($log) => in_array($log->status, ['queued', 'in_progress']) && $log->updated_at->lt(now()->subMinutes(30)));
            $failed = $latest->contains('status', 'failed');

            return [
                'id' => $store->id, 'name' => $store->name, 'platform' => $store->platform,
                'last_synced_at' => $store->last_synced_at,
                'credential_expires_at' => $store->integration?->expires_at,
                'refund_push_supported' => in_array('refund', config('returns.capabilities.'.$store->platform, []), true),
                'state' => $stalled ? 'stalled' : ($running ? 'running' : ($failed ? 'failed' : ($logs->isEmpty() ? 'unknown' : 'healthy'))),
                'logs' => $logs,
            ];
        }));
    }

    /**
     * Channel orders that have not reached the ERP yet, with a reason a merchant can act on.
     * Their stock stays held until they do.
     */
    public function erpOrders(Request $request)
    {
        $organizationId = (int) $request->header('X-Organization-Id');
        $orders = Order::whereHas('store', fn ($q) => $q->where('organization_id', $organizationId))
            ->whereIn('erp_status', ['pending', 'writing', 'failed'])
            ->whereNotIn('status', ['cancelled', 'canceled', 'unsupplied'])
            ->with('store:id,name,platform')
            ->orderBy('id')
            ->limit(200)
            ->get(['id', 'store_id', 'external_id', 'placed_at', 'total', 'currency', 'erp_status', 'erp_error', 'erp_attempts', 'updated_at']);

        $erpIntegration = Store::where('organization_id', $organizationId)->where('is_master', true)->with('integration')->first()?->integration;

        return response()->json($orders->map(fn ($order) => [
            'id' => $order->id,
            'store' => $order->store?->only(['id', 'name', 'platform']),
            'external_id' => $order->external_id,
            'placed_at' => $order->placed_at,
            'total' => $order->total,
            'currency' => $order->currency,
            'erp_status' => $order->erp_status,
            'attempts' => $order->erp_attempts,
            'kind' => $order->erp_status === 'failed' ? ErpErrorKind::of($order->erp_error) : null,
            'reason' => $order->erp_status === 'failed' ? ErpErrorKind::explain($order->erp_error) : null,
            // The ERP's own words, cleaned of secrets and database details, for whoever fixes it.
            'detail' => $order->erp_status === 'failed' ? SyncErrorText::clean($order->erp_error, $erpIntegration) : null,
        ]));
    }

    /** After fixing the cause (a product link, a permission): try the order again now. */
    public function resendErpOrder(Request $request, int $id)
    {
        $organization = Organization::findOrFail($request->header('X-Organization-Id'));
        $role = $organization->users()->where('users.id', $request->user()->id)->first()?->pivot->role;
        abort_unless(in_array($role, ['owner', 'admin'], true), 403);

        $order = Order::whereHas('store', fn ($q) => $q->where('organization_id', $organization->id))
            ->whereIn('erp_status', ['failed', 'pending'])->findOrFail($id);
        $order->update(['erp_status' => 'failed', 'erp_attempts' => 0]);
        WriteErpSaleOrderJob::dispatch($order->id);

        return response()->json(['message' => 'Sent again.']);
    }

    public function search(Request $request)
    {
        $data = $request->validate(['q' => 'required|string|min:2|max:100']);
        $org = $request->header('X-Organization-Id');
        $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $data['q']).'%';
        $orders = Order::whereHas('store', fn ($q) => $q->where('organization_id', $org))
            ->where(fn ($q) => $q->where('external_id', 'like', $term)->orWhere('customer_name', 'like', $term)->orWhere('customer_email', 'like', $term))
            ->latest('id')->limit(8)->get()->map(fn ($o) => ['type' => 'order', 'label' => $o->external_id.' · '.$o->customer_name, 'href' => '/orders/'.$o->id]);
        $products = Product::where('organization_id', $org)
            ->where(fn ($q) => $q->where('name', 'like', $term)->orWhere('sku', 'like', $term)->orWhereHas('variants', fn ($v) => $v->where('sku', 'like', $term)))
            ->limit(8)->get()->map(fn ($p) => ['type' => 'product', 'label' => $p->name.' · '.$p->sku, 'href' => '/products/'.$p->id]);
        $shipments = Shipment::where('organization_id', $org)->where('tracking_number', 'like', $term)->limit(8)->get()
            ->map(fn ($s) => ['type' => 'shipment', 'label' => $s->tracking_number, 'href' => '/shipments/'.$s->id]);

        return response()->json($orders->concat($products)->concat($shipments)->values());
    }
}
