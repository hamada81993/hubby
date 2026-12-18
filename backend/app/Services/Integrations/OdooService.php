<?php

namespace App\Services\Integrations;

use App\Models\Integration;
use App\Models\Order;
use App\Models\Store;
use App\Services\Erp\WritesProducts;
use App\Services\Erp\WritesSalesOrders;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Odoo as a catalogue source: products, variants, prices and stock are read from the
 * merchant's Odoo and nothing is written back.
 *
 * Credentials live on the store's integration:
 *  - `access_token`  → an Odoo API key (Preferences → Account Security → New API Key)
 *  - `refresh_token` → the login (email) the key belongs to
 *  - `stores.domain` → the Odoo host, optionally with `?db=<database>`
 *
 * Two transports are tried in order. Odoo 19+ exposes the JSON-2 API, which needs only the
 * key. Older versions use the classic JSON-RPC external API, which also needs the database
 * name and the login.
 */
class OdooService extends BaseIntegrationService implements WritesProducts, WritesSalesOrders
{
    private const PAGE = 200;

    /** The most records one sync reads from a model, so a misbehaving server cannot keep it busy for ever. */
    private const MAX_RECORDS = 50000;

    /** Resolved once per store, then reused for every call in the same sync. */
    private array $session = [];

    /**
     * Turns a hostname into its IPv4 addresses. Swappable so tests do not depend on DNS.
     *
     * @var null|\Closure(string): array<int, string>
     */
    public static ?\Closure $resolver = null;

    public function getAuthUrl(): string
    {
        // Odoo connects with an API key, not an OAuth redirect.
        return '';
    }

    public function exchangeCode(string $code): array
    {
        return [];
    }

    public function refreshToken(Integration $integration): void
    {
        // API keys do not expire on a refresh cycle.
    }

    public function fetchOrders(Store $store, array $params = []): array
    {
        // Odoo is connected as the product source, not as a sales channel.
        return [];
    }

    /**
     * Returns products already in Hubby's shape (see SyncProductsJob::mapProductData):
     * name, sku, description, price, stock, image_url and variants.
     */
    public function fetchProducts(Store $store): array
    {
        $this->refused = [];
        $templates = $this->readAll(
            $store,
            'product.template',
            [['sale_ok', '=', true]],
            ['name', 'default_code', 'barcode', 'list_price', 'description_sale', 'categ_id'],
        );
        if ($templates === []) {
            return [];
        }

        $variants = $this->readAll(
            $store,
            'product.product',
            [['product_tmpl_id', 'in', array_column($templates, 'id')]],
            ['product_tmpl_id', 'display_name', 'default_code', 'barcode', 'lst_price'],
        );

        $byTemplate = [];
        foreach ($variants as $variant) {
            // Many-to-one fields come back as [id, display name].
            $templateId = is_array($variant['product_tmpl_id']) ? $variant['product_tmpl_id'][0] : $variant['product_tmpl_id'];
            $byTemplate[$templateId][] = $variant;
        }

        $products = [];
        foreach ($templates as $template) {
            $rows = $byTemplate[$template['id']] ?? [];
            $mapped = array_map(fn (array $v) => [
                'external_id' => (string) $v['id'],
                'name' => (string) ($v['display_name'] ?? ''),
                'sku' => $this->text($v['default_code'] ?? null) ?? $this->text($v['barcode'] ?? null) ?? 'ODOO-VAR-'.$v['id'],
                'price' => (float) ($v['lst_price'] ?? $template['list_price'] ?? 0),
                // What can still be sold; on hand when this Odoo does not give free_qty.
                'stock' => (int) round((float) ($v['free_qty'] ?? $v['qty_available'] ?? 0)),
                // Odoo's cost price, when this user is allowed to see it.
                'cost' => isset($v['standard_price']) ? (float) $v['standard_price'] : null,
            ], $rows);

            $products[] = [
                'name' => (string) $template['name'],
                'sku' => $this->text($template['default_code'] ?? null)
                    ?? $this->text($template['barcode'] ?? null)
                    ?? ($mapped[0]['sku'] ?? 'ODOO-'.$template['id']),
                'description' => $this->text($template['description_sale'] ?? null),
                // Odoo's product category id; SyncProductsJob turns it into a Hubby category.
                'odoo_category' => is_array($template['categ_id'] ?? null) ? (int) $template['categ_id'][0] : null,
                'price' => (float) ($template['list_price'] ?? 0),
                'stock' => array_sum(array_column($mapped, 'stock')),
                // Odoo serves images only to a signed-in session; SyncOdooImagesJob copies them to us.
                'image_url' => null,
                'variants' => $mapped,
            ];
        }

        return $products;
    }

    public function fetchInventory(Store $store): array
    {
        $levels = [];
        foreach ($this->fetchProducts($store) as $product) {
            foreach ($product['variants'] as $variant) {
                $levels[] = ['sku' => $variant['sku'], 'quantity' => $variant['stock']];
            }
        }

        return $levels;
    }

    /**
     * Odoo's warehouses and how many units of each product sit in each.
     *
     * @return array{warehouses: array<int, array{id: int, name: string, code: string}>, levels: array<int, array{warehouse_id: int, product_id: string, quantity: int}>}
     */
    public function fetchWarehouseStock(Store $store): array
    {
        $warehouses = $this->readAll($store, 'stock.warehouse', [], ['name', 'code']);
        if ($warehouses === []) {
            return ['warehouses' => [], 'levels' => []];
        }

        // Internal locations only: stock at customers, suppliers or in transit is not on the shelf.
        $locations = $this->readAll($store, 'stock.location', [['usage', '=', 'internal']], ['warehouse_id']);
        $warehouseOf = [];
        foreach ($locations as $location) {
            if (is_array($location['warehouse_id'] ?? null)) {
                $warehouseOf[$location['id']] = (int) $location['warehouse_id'][0];
            }
        }

        $totals = [];
        foreach ($this->readAll($store, 'stock.quant', [['location_id', 'in', array_keys($warehouseOf)]], ['product_id', 'location_id', 'quantity']) as $quant) {
            $warehouse = $warehouseOf[$quant['location_id'][0] ?? 0] ?? null;
            $product = is_array($quant['product_id'] ?? null) ? (string) $quant['product_id'][0] : null;
            if ($warehouse && $product) {
                $totals[$warehouse][$product] = ($totals[$warehouse][$product] ?? 0) + (float) $quant['quantity'];
            }
        }

        $levels = [];
        foreach ($totals as $warehouse => $products) {
            foreach ($products as $product => $quantity) {
                $levels[] = ['warehouse_id' => $warehouse, 'product_id' => (string) $product, 'quantity' => (int) round($quantity)];
            }
        }

        return [
            'warehouses' => array_map(fn ($w) => ['id' => (int) $w['id'], 'name' => (string) $w['name'], 'code' => (string) ($w['code'] ?: 'WH'.$w['id'])], $warehouses),
            'levels' => $levels,
        ];
    }

    /**
     * Odoo's price lists with the price of each product they set directly.
     *
     * Rules that fix a price or take a percentage off the sales price are read, for a variant,
     * a product or every product, at quantity one and valid today. Formula rules and rules per
     * category are left out, and counted in `skipped`.
     *
     * @return array<int, array{id: string, name: string, currency: ?string, skipped: int, prices: array<string, float>}>
     */
    public function fetchPriceLists(Store $store): array
    {
        $lists = $this->readAll($store, 'product.pricelist', [], ['name', 'currency_id']);
        if ($lists === []) {
            return [];
        }
        $rules = $this->readAll($store, 'product.pricelist.item', [['pricelist_id', 'in', array_column($lists, 'id')]], [
            'pricelist_id', 'applied_on', 'product_tmpl_id', 'product_id', 'compute_price',
            'fixed_price', 'percent_price', 'min_quantity', 'date_start', 'date_end',
        ]);
        $variants = $this->readAll($store, 'product.product', [['sale_ok', '=', true]], ['product_tmpl_id', 'lst_price']);

        $now = now()->utc()->format('Y-m-d H:i:s');
        // Most specific rule wins: variant, then product, then every product.
        $rank = ['0_product_variant' => 0, '1_product' => 1, '3_global' => 2];
        $byList = [];
        $skipped = [];
        foreach ($rules as $rule) {
            $list = $rule['pricelist_id'][0] ?? 0;
            $usable = isset($rank[$rule['applied_on'] ?? ''])
                && in_array($rule['compute_price'] ?? '', ['fixed', 'percentage'], true)
                && (float) ($rule['min_quantity'] ?? 0) <= 1
                && (empty($rule['date_start']) || $rule['date_start'] <= $now)
                && (empty($rule['date_end']) || $rule['date_end'] >= $now);
            if (! $usable) {
                $skipped[$list] = ($skipped[$list] ?? 0) + 1;

                continue;
            }
            $byList[$list][] = $rule;
        }

        $result = [];
        foreach ($lists as $list) {
            $own = $byList[$list['id']] ?? [];
            usort($own, fn ($a, $b) => $rank[$a['applied_on']] <=> $rank[$b['applied_on']]);
            $prices = [];
            foreach ($variants as $variant) {
                $template = $variant['product_tmpl_id'][0] ?? null;
                foreach ($own as $rule) {
                    $applies = match ($rule['applied_on']) {
                        '0_product_variant' => ($rule['product_id'][0] ?? null) === $variant['id'],
                        '1_product' => ($rule['product_tmpl_id'][0] ?? null) === $template,
                        default => true,
                    };
                    if ($applies) {
                        $prices[(string) $variant['id']] = $rule['compute_price'] === 'fixed'
                            ? (float) $rule['fixed_price']
                            : round((float) ($variant['lst_price'] ?? 0) * (1 - (float) $rule['percent_price'] / 100), 2);
                        break;
                    }
                }
            }
            $result[] = [
                'id' => (string) $list['id'],
                'name' => (string) $list['name'],
                'currency' => is_array($list['currency_id'] ?? null) ? (string) $list['currency_id'][1] : null,
                'skipped' => $skipped[$list['id']] ?? 0,
                'prices' => $prices,
            ];
        }

        return $result;
    }

    public function updateInventory(Store $store, string $sku, int $qty): bool
    {
        // Read-only by design: Hubby never changes stock inside the merchant's Odoo.
        return true;
    }

    public function updateOrderStatus(Store $store, string $externalId, string $status): bool
    {
        return true;
    }

    public function cancelOrder(Store $store, string $externalId): bool
    {
        return true;
    }

    /**
     * Read every record of a model, a page at a time. Stock and cost are asked for on product
     * variants and dropped, one at a time, if this Odoo refuses them: stock when there is no
     * Inventory app, cost when the key's user may not see cost prices.
     */
    protected function readAll(Store $store, string $model, array $domain, array $fields, bool $withOptional = true): array
    {
        // Optional fields, tried together and given up one by one from the end.
        // free_qty is on hand minus what confirmed orders have reserved: what can still be sold.
        $optional = $withOptional && $model === 'product.product' ? ['qty_available', 'standard_price', 'free_qty'] : [];
        $records = [];
        $offset = 0;

        while (true) {
            try {
                $page = $this->call($store, $model, 'search_read', [
                    'domain' => $domain,
                    'fields' => [...$fields, ...$optional],
                    'limit' => self::PAGE,
                    'offset' => $offset,
                    'order' => 'id',
                ]);
            } catch (RuntimeException $e) {
                if ($optional === []) {
                    throw $e;
                }
                $this->refused[] = array_pop($optional);

                continue;
            }

            if (! array_is_list($page) || count($page) > self::PAGE) {
                throw new RuntimeException('Odoo returned an unexpected list of records.');
            }
            $records = [...$records, ...$page];
            if (count($page) < self::PAGE) {
                return $records;
            }
            $offset += self::PAGE;
            if ($offset >= self::MAX_RECORDS) {
                throw new RuntimeException('This Odoo has more than '.self::MAX_RECORDS.' products, which is above what one sync reads.');
            }
        }
    }

    /**
     * Each sellable product template's id and when it last changed, so pictures are only
     * fetched again for templates edited since the last copy.
     *
     * @return array<int, string> template id => write_date
     */
    public function templateVersions(Store $store): array
    {
        $versions = [];
        foreach ($this->readAll($store, 'product.template', [['sale_ok', '=', true]], ['write_date']) as $row) {
            $versions[(int) $row['id']] = (string) ($row['write_date'] ?? '');
        }

        return $versions;
    }

    /**
     * The picture of each given template, as Odoo stores it (base64), at 512 pixels. A template
     * without a picture comes back as null.
     *
     * @param  array<int, int>  $templateIds  at most a small batch; each picture is tens of KB
     * @return array<int, ?string> template id => base64 picture
     */
    public function templateImages(Store $store, array $templateIds): array
    {
        $rows = $this->call($store, 'product.template', 'search_read', [
            'domain' => [['id', 'in', array_values($templateIds)]],
            'fields' => ['image_512'],
            'limit' => count($templateIds),
        ]);
        $images = [];
        foreach ($rows as $row) {
            $images[(int) $row['id']] = is_string($row['image_512'] ?? null) && $row['image_512'] !== '' ? $row['image_512'] : null;
        }

        return $images;
    }

    /**
     * Odoo's product categories with their parents, for choosing what each channel is sent.
     *
     * @return array<int, array{id: int, name: string, parent_id: ?int}>
     */
    public function fetchCategories(Store $store): array
    {
        return array_map(fn (array $row) => [
            'id' => (int) $row['id'],
            // "All / Saleable / Laptops" reads better in one flat list than "Laptops".
            'name' => mb_substr($this->text($row['complete_name'] ?? null) ?? (string) ($row['name'] ?? ''), 0, 255),
            'parent_id' => is_array($row['parent_id'] ?? null) ? (int) $row['parent_id'][0] : null,
        ], $this->readAll($store, 'product.category', [], ['name', 'complete_name', 'parent_id']));
    }

    /** Which Odoo template each product variant (product.product id) belongs to. */
    public function variantTemplates(Store $store): array
    {
        $map = [];
        foreach ($this->readAll($store, 'product.product', [['sale_ok', '=', true]], ['product_tmpl_id'], withOptional: false) as $row) {
            $template = is_array($row['product_tmpl_id']) ? $row['product_tmpl_id'][0] : $row['product_tmpl_id'];
            $map[(string) $row['id']] = (int) $template;
        }

        return $map;
    }

    /**
     * A channel sale as a confirmed Odoo sale order, so Odoo reserves the stock and the team
     * delivers and invoices it there. The order's client reference is the channel order, so
     * running this again finds the same sale order instead of making a second one.
     */
    public function writeSaleOrder(Store $erp, Order $order, string $customerName, array $lines, ?string $warehouseId = null): string
    {
        $reference = mb_substr($customerName.' '.$order->external_id, 0, 255);
        $existing = $this->call($erp, 'sale.order', 'search_read', [
            'domain' => [['client_order_ref', '=', $reference]],
            'fields' => ['state'],
            'limit' => 1,
        ]);
        if ($existing !== []) {
            $id = (int) $existing[0]['id'];
            if (in_array($existing[0]['state'] ?? '', ['draft', 'sent'], true)) {
                $this->execute($erp, 'sale.order', 'action_confirm', [[$id]], ['ids' => [$id]]);
            }

            return (string) $id;
        }

        $values = [
            'partner_id' => $this->channelPartner($erp, $customerName),
            'client_order_ref' => $reference,
            'origin' => $reference,
            ...($warehouseId !== null ? ['warehouse_id' => (int) $warehouseId] : []),
            'order_line' => array_map(fn (array $line) => [0, 0, [
                'product_id' => (int) $line['erp_product_id'],
                'product_uom_qty' => $line['quantity'],
                'price_unit' => $line['price'],
            ]], $lines),
        ];
        $created = $this->execute($erp, 'sale.order', 'create', [$values], ['vals_list' => [$values]]);
        $id = (int) (is_array($created) ? ($created[0] ?? 0) : $created);
        if ($id <= 0) {
            throw new RuntimeException('Odoo did not return the new sale order.');
        }
        $this->execute($erp, 'sale.order', 'action_confirm', [[$id]], ['ids' => [$id]]);

        return (string) $id;
    }

    public function cancelSaleOrder(Store $erp, string $reference): void
    {
        $id = (int) $reference;
        $this->execute($erp, 'sale.order', 'action_cancel', [[$id]], ['ids' => [$id]]);
    }

    public function createProduct(Store $erp, string $sku, string $name, float $price): string
    {
        $existing = $this->call($erp, 'product.product', 'search_read', [
            'domain' => [['default_code', '=', $sku]],
            'fields' => ['id'],
            'limit' => 1,
            'context' => ['active_test' => false],
        ]);
        if ($existing !== []) {
            return (string) $existing[0]['id'];
        }

        $values = ['name' => $name, 'default_code' => $sku, 'list_price' => $price, 'sale_ok' => true];
        // Stock is tracked: is_storable from Odoo 18, type "product" before it. Whichever this
        // Odoo does not know is dropped; the product is still made, untracked, as a last resort.
        $template = null;
        foreach ([['is_storable' => true], ['type' => 'product'], []] as $tracking) {
            $attempt = $values + $tracking;
            try {
                $created = $this->execute($erp, 'product.template', 'create', [$attempt], ['vals_list' => [$attempt]]);
                $template = (int) (is_array($created) ? ($created[0] ?? 0) : $created);
                break;
            } catch (RuntimeException $e) {
                $field = array_key_first($tracking);
                if ($field === null || ! str_contains($e->getMessage(), $field) && ! str_contains(strtolower($e->getMessage()), 'wrong value')) {
                    throw $e;
                }
            }
        }
        if (! $template) {
            throw new RuntimeException('Odoo did not return the new product.');
        }
        $variant = $this->call($erp, 'product.product', 'search_read', [
            'domain' => [['product_tmpl_id', '=', $template]],
            'fields' => ['id'],
            'limit' => 1,
        ]);
        if ($variant === []) {
            throw new RuntimeException('Odoo made the product but returned no variant for it.');
        }

        return (string) $variant[0]['id'];
    }

    /** One customer per channel ("Trendyol"), as channels invoice the buyer in their own name. */
    private function channelPartner(Store $erp, string $name): int
    {
        $found = $this->call($erp, 'res.partner', 'search_read', [
            'domain' => [['name', '=', $name], ['is_company', '=', true]],
            'fields' => ['id'],
            'limit' => 1,
        ]);
        if ($found !== []) {
            return (int) $found[0]['id'];
        }
        $values = ['name' => $name, 'is_company' => true];
        $created = $this->execute($erp, 'res.partner', 'create', [$values], ['vals_list' => [$values]]);

        return (int) (is_array($created) ? ($created[0] ?? 0) : $created);
    }

    /**
     * A model method that changes data. The classic API takes positional arguments; Odoo 19's
     * JSON-2 API takes named ones, so both are given.
     */
    protected function execute(Store $store, string $model, string $method, array $args, array $kwargs): mixed
    {
        $session = $this->session($store);

        if ($session['transport'] === 'json2') {
            $response = $this->http($session)->withToken($session['key'])
                ->post("{$session['base']}/json/2/{$model}/{$method}", $kwargs);
            if ($response->failed()) {
                throw new RuntimeException("Odoo refused {$model}.{$method}: ".$this->errorText($response->json(), $response->status()));
            }

            return $response->json();
        }

        return $this->rpc($session, 'object', 'execute_kw', [
            $session['db'], $session['uid'], $session['key'], $model, $method, $args,
        ]);
    }

    /** One model method call, over whichever transport this Odoo answers on. */
    protected function call(Store $store, string $model, string $method, array $kwargs): array
    {
        $session = $this->session($store);

        if ($session['transport'] === 'json2') {
            $response = $this->http($session)->withToken($session['key'])
                ->post("{$session['base']}/json/2/{$model}/{$method}", $kwargs);

            if ($response->failed()) {
                throw new RuntimeException("Odoo refused {$model}.{$method}: ".$this->errorText($response->json(), $response->status()));
            }

            return $response->json() ?? [];
        }

        $domain = $kwargs['domain'] ?? [];
        unset($kwargs['domain']);

        return $this->rpc($session, 'object', 'execute_kw', [
            $session['db'], $session['uid'], $session['key'], $model, $method, [$domain], $kwargs,
        ]) ?? [];
    }

    /** Work out the host, key and transport for a store, signing in if the classic API is used. */
    protected function session(Store $store): array
    {
        if (isset($this->session[$store->id])) {
            return $this->session[$store->id];
        }

        $integration = $store->integration;
        $key = (string) $integration?->access_token;
        $login = (string) $integration?->refresh_token;
        [$host, $options, $ip] = $this->safeHost((string) $store->domain);
        $target = ['base' => "https://{$host}", 'host' => $host, 'ip' => $ip, 'key' => $key];

        // Odoo 19 and later: the key alone is enough.
        $probe = $this->http($target)->withToken($key)->post("{$target['base']}/json/2/res.users/context_get", []);
        if ($probe->successful()) {
            return $this->session[$store->id] = ['transport' => 'json2'] + $target;
        }
        if ($probe->status() === 401 || $probe->status() === 403) {
            throw new RuntimeException('Odoo rejected the API key. Create a new key under Preferences → Account Security and reconnect.');
        }

        // Older versions: database + login + key over JSON-RPC.
        if ($login === '') {
            throw new RuntimeException('This Odoo version needs the login email as well as the API key.');
        }
        $db = $options['db'] ?? $this->guessDatabase($target);
        $uid = $this->rpc($target, 'common', 'login', [$db, $login, $key]);
        if (! $uid) {
            throw new RuntimeException('Odoo did not accept this login and API key for that database.');
        }

        return $this->session[$store->id] = ['transport' => 'jsonrpc', 'db' => (string) $db, 'uid' => (int) $uid] + $target;
    }

    /**
     * The merchant types the Odoo address, so it is checked before this server calls it:
     * a plain public hostname only, never an internal or reserved address. The request is
     * then pinned to the address that was checked, so a second DNS answer cannot redirect it.
     *
     * @return array{0: string, 1: array<string, mixed>, 2: string}
     */
    protected function safeHost(string $domain): array
    {
        [$address, $query] = array_pad(explode('?', $domain, 2), 2, '');
        parse_str($query, $options);
        $parts = parse_url('https://'.trim($address));

        $extras = array_diff(array_keys($parts ?: []), ['scheme', 'host']);
        if (! $parts || empty($parts['host']) || $extras !== []) {
            throw new RuntimeException('Enter the Odoo address as a hostname only, for example your-company.odoo.com.');
        }

        $host = strtolower($parts['host']);
        $resolve = self::$resolver
            ?? fn (string $name): array => filter_var($name, FILTER_VALIDATE_IP) ? [$name] : (gethostbynamel($name) ?: []);
        $addresses = $resolve($host);
        if ($addresses === []) {
            throw new RuntimeException("Could not find the Odoo server {$host}.");
        }
        foreach ($addresses as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new RuntimeException('That Odoo address is not reachable from Hubby. Use the public address of your Odoo.');
            }
        }

        return [$host, $options, $addresses[0]];
    }

    /** A client for one checked Odoo host: pinned to its address, and it does not follow redirects. */
    protected function http(array $target)
    {
        return Http::acceptJson()->timeout(30)->withOptions([
            'allow_redirects' => false,
            'curl' => [CURLOPT_RESOLVE => ["{$target['host']}:443:{$target['ip']}"]],
        ]);
    }

    /** The database to sign in to: the only one the server lists, or the odoo.com subdomain. */
    protected function guessDatabase(array $target): string
    {
        try {
            $list = $this->rpc($target, 'db', 'list', []);
            if (is_array($list) && count($list) === 1) {
                return (string) $list[0];
            }
        } catch (RuntimeException) {
            // Listing databases is switched off on most hosted instances; fall through.
        }

        if (preg_match('/^([a-z0-9-]+)\.odoo\.com$/i', $target['host'], $m)) {
            return $m[1];
        }

        throw new RuntimeException('Could not tell which Odoo database to use. Add it to the URL, for example: your-company.example.com?db=your_database');
    }

    /** A classic JSON-RPC call to /jsonrpc. */
    protected function rpc(array $target, string $service, string $method, array $args): mixed
    {
        $response = $this->http($target)->post("{$target['base']}/jsonrpc", [
            'jsonrpc' => '2.0',
            'method' => 'call',
            'params' => ['service' => $service, 'method' => $method, 'args' => $args],
            'id' => 1,
        ]);

        if ($response->failed()) {
            throw new RuntimeException("Could not reach Odoo at {$target['host']} (HTTP {$response->status()}).");
        }
        if ($response->json('error')) {
            throw new RuntimeException('Odoo error: '.$this->errorText($response->json('error'), $response->status()));
        }

        return $response->json('result');
    }

    private function errorText(mixed $error, int $status): string
    {
        if (is_array($error)) {
            // Odoo's own short reason only, never a raw response body.
            return mb_substr((string) ($error['data']['message'] ?? $error['message'] ?? "HTTP {$status}"), 0, 160);
        }

        return "HTTP {$status}";
    }

    /** Odoo returns `false` for an empty text field. */
    /** Optional fields the last product fetch had to go without, such as qty_available or standard_price. */
    protected array $refused = [];

    /**
     * What the last product read could not see, in words for the merchant, so a sync that
     * succeeds without stock or cost says so instead of leaving everything at zero.
     */
    public function syncNotes(): ?string
    {
        $words = [
            'qty_available' => 'stock on hand (the Odoo user needs access to Inventory)',
            'standard_price' => 'cost prices (the Odoo user needs access to product costs)',
        ];
        $missing = array_values(array_intersect_key($words, array_flip(array_unique($this->refused))));

        return $missing === [] ? null : 'Odoo did not share '.implode(' or ', $missing).'.';
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
