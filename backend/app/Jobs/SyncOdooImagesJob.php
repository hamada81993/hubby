<?php

namespace App\Jobs;

use App\Models\PlatformProduct;
use App\Models\Product;
use App\Models\Store;
use App\Services\Integrations\IntegrationFactory;
use App\Services\Integrations\OdooService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Copy Odoo's product pictures to Hubby's own storage. Odoo serves /web/image only to a
 * signed-in session, so the dashboard cannot load them from Odoo directly.
 *
 * Runs after a product sync. Pictures are read 50 at a time, and only for templates Odoo has
 * changed since the last look (by write_date). A template with no picture in Odoo leaves
 * whatever picture the product already has.
 */
class SyncOdooImagesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const BATCH = 50;

    /** Larger pictures are skipped: image_512 is normally well under 1 MB. */
    private const MAX_BYTES = 5 * 1024 * 1024;

    /** Only raster pictures are kept; an SVG served from our domain could carry script. */
    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];

    /**
     * Seconds of work per run. A queue worker may stop a job after a minute, so a long copy
     * (a first sync of a thousand pictures) stops here and queues itself to carry on; what was
     * done is remembered, so the next run starts where this one stopped.
     */
    private const RUN_SECONDS = 40;

    public $timeout = 120;

    public $tries = 1;

    public function __construct(public Store $store) {}

    public function handle(): void
    {
        $store = $this->store->fresh();
        if (! $store || $store->platform !== 'odoo') {
            return;
        }

        try {
            $service = $this->service($store);
            $productsByTemplate = $this->productsByTemplate($service, $store);
            if ($productsByTemplate === []) {
                return;
            }
            $versions = $service->templateVersions($store);

            $todo = [];
            foreach ($productsByTemplate as $templateId => $productIds) {
                $version = $versions[$templateId] ?? null;
                // Fetched when Odoo changed the template since the last look, or never looked at.
                if ($version !== null && Cache::get($this->key($store, $templateId)) !== $version) {
                    $todo[] = $templateId;
                }
            }

            $copied = 0;
            $started = microtime(true);
            foreach (array_chunk($todo, self::BATCH) as $batch) {
                if (microtime(true) - $started > self::RUN_SECONDS) {
                    self::dispatch($store);
                    Log::info("SyncOdooImagesJob: store {$store->id} copied {$copied} picture(s); carrying on in a new run.");

                    return;
                }
                foreach ($service->templateImages($store, $batch) as $templateId => $base64) {
                    if ($base64 !== null && ($url = $this->save($store, $base64))) {
                        // A picture the merchant uploaded in Hubby is kept; one we copied before is replaced.
                        Product::whereIn('id', $productsByTemplate[$templateId] ?? [])
                            ->where(fn ($q) => $q->whereNull('image_url')->orWhere('image_url', 'like', '%/storage/products/odoo/%'))
                            ->update(['image_url' => $url]);
                        $copied++;
                    }
                }
                // Remembered for the whole batch, so a template Odoo did not answer for is not asked for every run.
                foreach ($batch as $templateId) {
                    Cache::forever($this->key($store, $templateId), $versions[$templateId]);
                }
            }
            Log::info("SyncOdooImagesJob: store {$store->id} checked ".count($todo).' template(s), copied '.$copied.' picture(s).');
        } catch (\Throwable $e) {
            // Pictures are a nice-to-have: a failure here must not mark the store as broken.
            Log::warning("SyncOdooImagesJob failed for store {$store->id}: ".$e->getMessage());
        }
    }

    protected function service(Store $store): OdooService
    {
        return IntegrationFactory::make($store->platform);
    }

    /**
     * Hubby products linked to this Odoo, grouped by Odoo template, through the listings the
     * product sync made (external_id is the product.product id).
     *
     * @return array<int, array<int, int>> template id => product ids
     */
    private function productsByTemplate(OdooService $service, Store $store): array
    {
        $listings = PlatformProduct::where('store_id', $store->id)
            ->join('product_variants', 'product_variants.id', '=', 'platform_products.product_variant_id')
            ->pluck('product_variants.product_id', 'platform_products.external_id');
        if ($listings->isEmpty()) {
            return [];
        }

        $groups = [];
        foreach ($service->variantTemplates($store) as $variantId => $templateId) {
            if (isset($listings[$variantId])) {
                $groups[$templateId][$listings[$variantId]] = (int) $listings[$variantId];
            }
        }

        return array_map('array_values', $groups);
    }

    /** Store the picture under a name made from its content, and return its public address. */
    private function save(Store $store, string $base64): ?string
    {
        $bytes = base64_decode($base64, true);
        if ($bytes === false || $bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            return null;
        }
        $type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $extension = self::TYPES[$type] ?? null;
        if ($extension === null) {
            return null;
        }

        $path = "products/odoo/{$store->organization_id}/".sha1($bytes).'.'.$extension;
        $disk = Storage::disk('public');
        if (! $disk->exists($path)) {
            $disk->put($path, $bytes);
        }

        return rtrim(config('app.url'), '/').'/storage/'.$path;
    }

    private function key(Store $store, int $templateId): string
    {
        return "odoo-image:{$store->id}:{$templateId}";
    }
}
