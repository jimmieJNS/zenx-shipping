<?php
/**
 * zenX Shipping for Zen Cart — ShipStation API v2 edition
 *
 * Everything through ShipStation, quote only (never buys a label):
 *
 *  - PARCEL: POST https://api.shipstation.com/v2/rates with the v2
 *    API key in the `api-key` header. Carrier IDs are auto-discovered
 *    from GET /v2/carriers (send_rates carriers only) unless pinned in
 *    settings. Multi-package shipments are rated in one call.
 *  - FREIGHT (LTL): POST /v2/freight/quotes against a freight
 *    provider account connected in ShipStation (auto-discovered from
 *    GET /v2/freight/provider_accounts unless pinned). Handling unit
 *    is a pallet; commodity freight class / NMFC come from the
 *    product's freight fields when present.
 *  - VENDOR ORIGINS: the cart is grouped by ship-from origin. Each
 *    product's Shipping tag / vendor resolves to an origin address:
 *    saved vendor origins first (Tools > zenX Shipping), then the origins
 *    already configured in the configured shipping methods (Shipping tag -> method
 *    -> region source city/state/postcode), then the store origin.
 *    Each origin group is rated separately and summed, so a cart
 *    shipping from the store + two vendors quotes all three legs.
 *  - STORE RULES built in:
 *    flooring 3 cartons or less = call-for-shipping message (no
 *    online shipping quote; $0 store pickup still offered);
 *    flooring over 3 cartons = freight only; free shipping for
 *    eligible tools/supplies over the threshold (never-free flag
 *    and longest-side limit honoured; no weight limit). POS/admin exempt
 *    from the flooring carton rule.
 *  - CARRIER RULES replicated from the configured shipping methods: each Shipping
 *    tag's enabled methods define, by weight band and destination
 *    postcode region, which carrier may quote (e.g. a light-parcel tag up to
 *    5 lb = USPS only, 5-150 lb = UPS only, 150+ = freight; other
 *    tags = FedEx only or freight only), and each method's
 *    calculator service switches define which services show (UPS
 *    Ground only, FedEx Ground/Home only, USPS Ground Advantage +
 *    Priority only in the current setup). Services/carriers not
 *    chosen in the configured shipping methods are never shown. UPS Ground Saver
 *    (not in the carrier rules) is off unless explicitly
 *    allowed in settings.
 *  - FREIGHT DELIVERY LOCATION choice: Commercial
 *    Business (no dock), Commercial with Dock, Residential / Home,
 *    Construction Site, Terminal Pickup (hold at carrier terminal),
 *    plus optional Inside Delivery on residential. Same request /
 *    session keys
 *    (freightquote_delivery_location 0-4, freightquote_inside_delivery)
 *    so a cart-estimate pick carries into checkout. Terminal Pickup
 *    also shows the cheapest freight carrier's terminal street
 *    address + phone inside the delivery-location box, right under
 *    the dropdown (like the Inside Delivery option on residential;
 *    other carriers keep theirs under their method). Lookup is
 *    Google Places API (New) text search near the
 *    customer, validated to belong to that carrier — the same lookup
 *    using the maps key
 *    already configured internally for freight terminal lookup;
 *    there is no key field to fill in).
 *  - VENDOR LOCAL PICKUP replicated from the configured shipping methods: every
 *    enabled "Vendor Pickup - <vendor>" method (plus the 4 Seasons /
 *    AAT "- Local" methods) is offered free ($0, the price in its
 *    table of rates) when the customer's postcode is in that
 *    method's pickup region for the product's Shipping tag — e.g.
 *    each vendor warehouse. Disabled
 *    pickup methods stay hidden, exactly as
 *    in the configured shipping methods. Local delivery is not a
 *    pickup method. STORE PICKUP is built in too: $0 pickup at the
 *    store (origin name/address settings) when the customer
 *    postcode is in the store pickup region (STORE_PICKUP_POSTCODES,
 *    else the configured "Stock - Local" pickup region, else all
 *    postcodes) — no separate Store Pickup module needed. Pickup
 *    also satisfies the flooring rule: 3 cartons or less can still
 *    be picked up at the store / vendor warehouse when the postcode
 *    is in its pickup region.
 *  - DELIVERY DATE in the method title: service, package summary,
 *    "(Delivery By: Weekday, Month D, YYYY)" (transit days +
 *    processing days, weekends skipped) and an "* Includes N-day
 *    warehouse processing delay" note. Processing days come from
 *    PROCESSING_DAYS_MAP (per Shipping tag/vendor), else the
 *    configured shipping method's shipping-days-delay, else the
 *    PROCESSING_DAYS setting (blank = 1). Method titles are plain
 *    text (no HTML/style), because Zen Cart stores the chosen title
 *    with the order and shows it in emails and admin.
 *
 * US ONLY: quoting is for US destinations (5-digit ZIP). Two
 * optional outbound lookups besides ShipStation, both disclosed in
 * README/INSTRUCTIONS: (1) when the cart estimator has a ZIP but no
 * city, the ZIP is sent to api.zippopotam.us to resolve city/state
 * (ZIP_CITY_LOOKUP setting, off by default on new installs, opt-in);
 * (2) Terminal Pickup freight lookups send a carrier-terminal
 * search near the customer ZIP to Google Places, only when a
 * Google Places API Key is entered in settings (blank = no lookup,
 * no terminal address shown). Neither reports store data to the
 * plugin author.
 *
 * Classic API (ssapi.shipstation.com/shipments/getrates, key+secret)
 * remains as a fallback when API_VERSION = classic (parcel only,
 * store origin only).
 *
 * Demo mode returns clearly labelled sample parcel + freight rates
 * with no API call. Never enable demo mode on a live store.
 *
 * @license GNU General Public License v2.0
 * ShipStation is a trademark of its owner; this plugin is not
 * affiliated with or endorsed by ShipStation.
 */

class zenxshipping extends base
{
    public $code;
    public $title;
    public $description;
    public $icon;
    public $enabled;
    public $sort_order;
    public $tax_class;
    public $tax_basis;
    public $quotes = [];
    protected $_check;
    private $_originCache = [];
    private $_carrierIds = null;
    private $_carrierCodes = [];
    private $_freightProviderId = null;
    private $_zenxTables = null;
    private $_carrierRuleCache = [];
    private $_terminalCache = [];
    private $_placesKey = null;
    private $_columnCache = [];
    private $_tableCache = [];

    public function __construct()
    {
        $this->code = 'zenxshipping';
        $this->title = defined('MODULE_SHIPPING_ZENXSHIPPING_TEXT_TITLE')
            ? MODULE_SHIPPING_ZENXSHIPPING_TEXT_TITLE : 'zenX Shipping';
        if ($this->cfg('DEMO_MODE', 'False') === 'True') {
            $this->title .= ' (Demo)';
        }
        $this->description = defined('MODULE_SHIPPING_ZENXSHIPPING_TEXT_DESCRIPTION')
            ? MODULE_SHIPPING_ZENXSHIPPING_TEXT_DESCRIPTION : '';
        $this->sort_order = defined('MODULE_SHIPPING_ZENXSHIPPING_SORT_ORDER')
            ? MODULE_SHIPPING_ZENXSHIPPING_SORT_ORDER : null;
        if ($this->sort_order === null) {
            return;
        }
        $this->icon = '';
        $this->tax_class = (int)$this->cfg('TAX_CLASS', '0');
        $this->tax_basis = $this->cfg('TAX_BASIS', 'Shipping');
        $hasCreds = $this->cfg('API_VERSION', 'v2') === 'classic'
            ? ($this->cfg('API_KEY') !== '' && $this->cfg('API_SECRET') !== '')
            : ($this->cfg('V2_API_KEY') !== '' || $this->cfg('API_KEY') !== '');
        $this->enabled = $this->cfg('STATUS') === 'True'
            && ($this->cfg('DEMO_MODE', 'False') === 'True' || $hasCreds);
        if ($this->enabled && function_exists('zen_get_shipping_enabled')) {
            $this->enabled = zen_get_shipping_enabled($this->code);
        }
        $this->update_status();
    }

    private function cfg(string $suffix, string $default = ''): string
    {
        $key = 'MODULE_SHIPPING_ZENXSHIPPING_' . $suffix;
        if (defined($key)) {
            return trim((string)constant($key));
        }
        // Renamed settings: fall back to the older internal key.
        $aliases = [
            'CARRIER_RULES' => 'USE_ADVSHIPPER_CARRIER_RULES',
            'USE_VENDOR_ORIGINS' => 'USE_ADVSHIPPER_ORIGINS',
        ];
        if (isset($aliases[$suffix])) {
            $old = 'MODULE_SHIPPING_ZENXSHIPPING_' . $aliases[$suffix];
            if (defined($old)) {
                return trim((string)constant($old));
            }
        }
        return $default;
    }


    /* ---------------- schema helpers (vanilla-stock safety) ---------------- */

    private function dbPrefix(): string
    {
        return defined('DB_PREFIX') ? (string)DB_PREFIX : '';
    }

    /** SQL-escape a string value via the Zen Cart DB layer. */
    private function esc($value): string
    {
        global $db;
        return $db->prepare_input(is_scalar($value) ? (string)$value : '');
    }

    /** Scalar request value, or $default for arrays/objects/missing. */
    private function requestScalar(array $source, string $key, string $default = ''): string
    {
        $value = $source[$key] ?? null;
        return is_scalar($value) ? (string)$value : $default;
    }

    private function tableExistsActual(string $table): bool
    {
        global $db;
        if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            return false;
        }
        if (!isset($this->_tableCache[$table])) {
            try {
                $row = $db->Execute(
                    "SELECT TABLE_NAME FROM information_schema.TABLES" .
                    " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" .
                    $this->esc($table) . "' LIMIT 1"
                );
                $this->_tableCache[$table] = !$row->EOF;
            } catch (Throwable $e) {
                $this->_tableCache[$table] = false;
            }
        }
        return $this->_tableCache[$table];
    }

    /**
     * Actual name of a zenX-owned table. Uses DB_PREFIX; on a
     * prefixed store where only a pre-DB_PREFIX unprefixed table
     * exists (and the installer has not adopted it yet), that table
     * keeps being used so existing data is never orphaned.
     */
    private function zenxTable(string $suffix): string
    {
        $allowed = ['methods', 'tag_methods', 'regions', 'carrier_configs',
            'origins', 'processing', 'boxes'];
        if (!in_array($suffix, $allowed, true)) {
            throw new InvalidArgumentException('Unknown zenX Shipping table: ' . $suffix);
        }
        $base = 'zenx_shipping_' . $suffix;
        $prefix = $this->dbPrefix();
        if ($prefix === '') {
            return $base;
        }
        $prefixed = $prefix . $base;
        if ($this->tableExistsActual($prefixed) || !$this->tableExistsActual($base)) {
            return $prefixed;
        }
        return $base;
    }

    /**
     * Actual name of a legacy advshipper_* table (migration only),
     * prefixed or unprefixed, or null when it does not exist.
     */
    private function legacyTable(string $base): ?string
    {
        $allowed = ['advshipper_method_configs', 'advshipper_method_admin_titles',
            'advshipper_method_titles', 'advshipper_method_custom_product_field_values',
            'advshipper_region_configs', 'advshipper_region_titles',
            'advshipper_region_ups_configs', 'advshipper_region_fedex_configs',
            'advshipper_region_usps_configs', 'advshipper_region_freightquote_configs',
            'advshipper_boxes_manager'];
        if (!in_array($base, $allowed, true)) {
            return null;
        }
        $prefixed = $this->dbPrefix() . $base;
        if ($prefixed !== $base && $this->tableExistsActual($prefixed)) {
            return $prefixed;
        }
        return $this->tableExistsActual($base) ? $base : null;
    }

    /** Does $table (actual name, prefix included) have $column? Cached. */
    private function columnExists(string $table, string $column): bool
    {
        global $db;
        if (!preg_match('/^[A-Za-z0-9_]+$/', $table)
            || !preg_match('/^[A-Za-z0-9_]+$/', $column)) {
            return false;
        }
        $key = $table . '.' . $column;
        if (!isset($this->_columnCache[$key])) {
            try {
                $row = $db->Execute(
                    "SELECT COLUMN_NAME FROM information_schema.COLUMNS" .
                    " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" .
                    $this->esc($table) . "' AND COLUMN_NAME = '" .
                    $this->esc($column) . "' LIMIT 1"
                );
                $this->_columnCache[$key] = !$row->EOF;
            } catch (Throwable $e) {
                $this->_columnCache[$key] = false;
            }
        }
        return $this->_columnCache[$key];
    }

    /**
     * Optional (non-stock) product columns this module can use, with
     * the safe default used when the column is absent on a vanilla
     * store: no dimensions, not own-box, free-shipping eligible,
     * store origin, no freight class/NMFC/pallet quantity.
     * Column => [default SQL literal, definition if installer adds it].
     */
    private function optionalProductColumns(): array
    {
        return [
            'products_length' => ['0', "decimal(10,4) NOT NULL DEFAULT 0"],
            'products_width' => ['0', "decimal(10,4) NOT NULL DEFAULT 0"],
            'products_height' => ['0', "decimal(10,4) NOT NULL DEFAULT 0"],
            'product_ships_in_own_box' => ['0', "tinyint(1) NOT NULL DEFAULT 0"],
            'product_is_always_free_shipping' => ['0', "tinyint(1) NOT NULL DEFAULT 0"],
            'Shipping' => ["''", "varchar(191) NOT NULL DEFAULT ''"],
            'vendor' => ["''", "varchar(191) NOT NULL DEFAULT ''"],
            'ships_from_vendor' => ['0', "tinyint(1) NOT NULL DEFAULT 0"],
            'products_pallet_qty' => ['0', "decimal(10,2) NOT NULL DEFAULT 0"],
            // zenX-owned freight fields (v1.0.2): created by this
            // plugin's installer on fresh installs and upgrades, so a
            // shop without FreightQuote still gets every field, and a
            // shop running both plugins keeps separate values.
            'zenx_freight_enable' => ["'0'", "char(1) NOT NULL DEFAULT '0'"],
            'zenx_freight_class' => ["''", "varchar(10) NOT NULL DEFAULT ''"],
            'zenx_freight_length' => ['48', "int NOT NULL DEFAULT 48"],
            'zenx_freight_width' => ['40', "int NOT NULL DEFAULT 40"],
            'zenx_freight_height' => ['48', "int NOT NULL DEFAULT 48"],
            'zenx_freight_nmfc' => ["''", "varchar(32) NOT NULL DEFAULT ''"],
            'zenx_freight_hzmt' => ["'false'", "varchar(5) NOT NULL DEFAULT 'false'"],
            'zenx_freight_package_type' => ["'PLT'", "varchar(32) NOT NULL DEFAULT 'PLT'"],
            'zenx_freight_commodity_type' => ["'GeneralMerchandise'", "varchar(32) NOT NULL DEFAULT 'GeneralMerchandise'"],
            'zenx_freight_content_type' => ["'NewCommercialGoods'", "varchar(32) NOT NULL DEFAULT 'NewCommercialGoods'"],
            'zenx_protect_from_freezing' => ['0', "tinyint(1) NOT NULL DEFAULT 0"],
            // Legacy FreightQuote-owned columns: read-only fallback
            // when the zenX field is empty. Never written, never
            // created, never dropped by this plugin.
            'products_freightquote_class' => ["''", "varchar(10) NOT NULL DEFAULT ''"],
            'products_freightquote_nmfc' => ["''", "varchar(32) NOT NULL DEFAULT ''"],
            'products_protect_from_freezing' => ['0', "tinyint(1) NOT NULL DEFAULT 0"],
        ];
    }

    /** Optional attribute dimension columns, same idea. */
    private function optionalAttributeColumns(): array
    {
        return [
            'products_attributes_length' => ['0', "decimal(10,4) NOT NULL DEFAULT 0"],
            'products_attributes_width' => ['0', "decimal(10,4) NOT NULL DEFAULT 0"],
            'products_attributes_height' => ['0', "decimal(10,4) NOT NULL DEFAULT 0"],
        ];
    }

    /**
     * SELECT list fragment for optional columns: the real column
     * when present, a default literal aliased to the column name
     * when absent, so quoting never fatals on a vanilla store.
     */
    private function optionalSelectList(string $table, array $columns): string
    {
        $parts = [];
        foreach ($columns as $column => [$default]) {
            $parts[] = $this->columnExists($table, $column)
                ? $column
                : $default . ' AS ' . $column;
        }
        return implode(', ', $parts);
    }

    /**
     * Add the optional product/attribute shipping columns when
     * missing (installer / module install only, never at quote
     * time). Existing columns and data are left untouched.
     */
    /**
     * zenX freight field => [legacy FreightQuote column, SQL default
     * literal]. The installer creates every zenX column itself (fresh
     * install or upgrade), then copies existing FreightQuote values
     * over so merchants do not re-enter freight data. Legacy columns
     * are left untouched: FreightQuote may own them.
     */
    private function zenxFreightColumnMap(): array
    {
        return [
            'zenx_freight_enable' => ['products_freightquote_enable', "'0'"],
            'zenx_freight_class' => ['products_freightquote_class', "''"],
            'zenx_freight_length' => ['products_freightquote_length', '48'],
            'zenx_freight_width' => ['products_freightquote_width', '40'],
            'zenx_freight_height' => ['products_freightquote_height', '48'],
            'zenx_freight_nmfc' => ['products_freightquote_nmfc', "''"],
            'zenx_freight_hzmt' => ['products_freightquote_hzmt', "'false'"],
            'zenx_freight_package_type' => ['products_freightquote_package_type', "'PLT'"],
            'zenx_freight_commodity_type' => ['products_freightquote_commodity_type', "'GeneralMerchandise'"],
            'zenx_freight_content_type' => ['products_freightquote_content_type', "'NewCommercialGoods'"],
            'zenx_protect_from_freezing' => ['products_protect_from_freezing', '0'],
        ];
    }

    public function ensureShippingColumns(): void
    {
        global $db;
        $legacyReadOnly = ['products_freightquote_class',
            'products_freightquote_nmfc', 'products_protect_from_freezing'];
        $newlyAdded = [];
        foreach ([TABLE_PRODUCTS => $this->optionalProductColumns(),
                  TABLE_PRODUCTS_ATTRIBUTES => $this->optionalAttributeColumns()] as $table => $columns) {
            foreach ($columns as $column => [, $definition]) {
                if (in_array($column, $legacyReadOnly, true)) {
                    continue; // FreightQuote's columns: never create
                }
                if (!$this->columnExists($table, $column)) {
                    $db->Execute("ALTER TABLE " . $table .
                        " ADD COLUMN " . $column . " " . $definition);
                    $this->_columnCache[$table . '.' . $column] = true;
                    $newlyAdded[] = $column;
                }
            }
        }
        // Copy legacy FreightQuote values into the zenX fields.
        // A just-created column takes the legacy value for every row
        // (exact copy). An existing column is only filled where it
        // still holds its default and the legacy value differs, so
        // zenX values a merchant already set are never overwritten.
        foreach ($this->zenxFreightColumnMap() as $zenx => [$legacy, $default]) {
            if (!$this->columnExists(TABLE_PRODUCTS, $legacy)
                || !$this->columnExists(TABLE_PRODUCTS, $zenx)) {
                continue;
            }
            if (in_array($zenx, $newlyAdded, true)) {
                $db->Execute("UPDATE " . TABLE_PRODUCTS . " SET " . $zenx .
                    " = " . $legacy . " WHERE " . $legacy . " IS NOT NULL");
            } else {
                $db->Execute("UPDATE " . TABLE_PRODUCTS . " SET " . $zenx .
                    " = " . $legacy . " WHERE " . $zenx . " = " . $default .
                    " AND " . $legacy . " IS NOT NULL AND " . $legacy .
                    " <> " . $default);
            }
        }
    }

    /**
     * Decode HTML entities (repeatedly). Admin POST values arrive
     * htmlspecialchars()-encoded, so a stored key may read
     * "Vendor &amp; Co Orlando" for the canonical "Vendor & Co Orlando".
     */
    private function decodeEntities(string $s): string
    {
        for ($i = 0; $i < 3; $i++) {
            $decoded = html_entity_decode($s, ENT_QUOTES, 'UTF-8');
            if ($decoded === $s) {
                break;
            }
            $s = $decoded;
        }
        return $s;
    }

    /** Canonical map key: decoded, single-spaced, trimmed. */
    private function canonicalKey(string $s): string
    {
        return trim(preg_replace('/\s+/', ' ', $this->decodeEntities($s)));
    }

    /** Map entry by canonical key, entity/case-insensitive. */
    private function mapEntry(array $map, string $key)
    {
        $want = strtolower($this->canonicalKey($key));
        if ($want === '') {
            return null;
        }
        foreach ($map as $existing => $value) {
            if (strtolower($this->canonicalKey((string)$existing)) === $want) {
                return $value;
            }
        }
        return null;
    }

    private function cfgBool(string $suffix, bool $default = false): bool
    {
        $v = $this->cfg($suffix, $default ? 'True' : 'False');
        return strcasecmp($v, 'True') === 0 || $v === '1';
    }

    /**
     * Parse a multi-select setting (Services / Default Services /
     * Carriers). Stored as "code=Label, code=Label" by the admin
     * checkbox picker; plain comma codes from older installs work too.
     */
    private function cfgList(string $suffix, string $default = ''): array
    {
        $out = [];
        foreach (explode(',', strtolower($this->cfg($suffix, $default))) as $entry) {
            $code = trim(explode('=', trim($entry), 2)[0]);
            if ($code !== '') { // '--none--' = nothing ticked, kept as a marker
                $out[] = $code;
            }
        }
        return array_values(array_unique($out));
    }

    /** Services ticked in settings; Ground Saver follows its own toggle. */
    private function serviceAllowlist(): array
    {
        $allow = $this->cfgList('SERVICES');
        if ($this->cfgBool('ALLOW_GROUND_SAVER')
            && in_array('ups_ground', $allow, true)
            && !in_array('ups_ground_saver', $allow, true)) {
            $allow[] = 'ups_ground_saver';
        }
        return $allow;
    }

    public function update_status()
    {
        global $order, $db;
        if (!$this->enabled || (defined('IS_ADMIN_FLAG') && IS_ADMIN_FLAG === true)) {
            return;
        }
        $zone = (int)$this->cfg('ZONE', '0');
        if ($zone > 0 && isset($order->delivery['country']['id'])) {
            $check = $db->Execute(
                "SELECT zone_id FROM " . TABLE_ZONES_TO_GEO_ZONES .
                " WHERE geo_zone_id = " . $zone .
                " AND zone_country_id = " . (int)$order->delivery['country']['id']
            );
            $ok = false;
            while (!$check->EOF) {
                if ((int)$check->fields['zone_id'] < 1
                    || (int)$check->fields['zone_id'] === (int)($order->delivery['zone_id'] ?? 0)) {
                    $ok = true;
                    break;
                }
                $check->MoveNext();
            }
            if (!$ok) {
                $this->enabled = false;
            }
        }
    }

    private function debugLog(string $title, $data = ''): void
    {
        if (!$this->cfgBool('DEBUG')) {
            return;
        }
        $dir = defined('DIR_FS_LOGS') ? DIR_FS_LOGS : sys_get_temp_dir();
        $body = is_string($data) ? $data : json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        @file_put_contents(
            $dir . '/zenxshipping_debug.log',
            '[' . date('Y-m-d H:i:s') . '] ' . $title . "\n" . $body . "\n\n",
            FILE_APPEND | LOCK_EX
        );
    }

    /* ---------------- origins ---------------- */

    public function storeOrigin(): array
    {
        $origin = [
            'name' => $this->cfg('ORIGIN_NAME', 'Store'),
            'address' => $this->cfg('ORIGIN_ADDRESS'),
            'city' => $this->cfg('ORIGIN_CITY'),
            'state' => strtoupper($this->cfg('ORIGIN_STATE')),
            'postcode' => $this->cfg('ORIGIN_POSTCODE'),
            'country' => 'US',
            'source' => 'store settings',
            'warehouse_id' => $this->cfg('WAREHOUSE_ID'),
        ];
        $origin['label'] = trim(($origin['city'] !== '' ? $origin['city'] . ', ' : '') . $origin['state'] . ' ' . $origin['postcode']);
        return $origin;
    }

    private function zenxTablesExist(): bool
    {
        global $db;
        if ($this->_zenxTables !== null) {
            return $this->_zenxTables;
        }
        $this->_zenxTables = false;
        try {
            $names = array_map(fn($suffix) => "'" . $this->esc($this->zenxTable($suffix)) . "'",
                ['methods', 'tag_methods', 'regions', 'carrier_configs']);
            $row = $db->Execute(
                "SELECT COUNT(*) AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()" .
                " AND TABLE_NAME IN (" . implode(',', $names) . ")"
            );
            $this->_zenxTables = !$row->EOF && (int)$row->fields['c'] >= 4;
        } catch (Throwable $e) {
            $this->_zenxTables = false;
        }
        return $this->_zenxTables;
    }

    /**
     * Resolve ship-from origin for a product Shipping tag / vendor.
     * $preferFreight picks freight-method origins first for freight tags.
     */
    public function resolveOrigin(string $tag, string $vendor, int $shipsFromVendor, bool $preferFreight = false): array
    {
        $cacheKey = strtolower($tag . '|' . $vendor . '|' . $shipsFromVendor . '|' . ($preferFreight ? 'f' : 'p'));
        if (isset($this->_originCache[$cacheKey])) {
            return $this->_originCache[$cacheKey];
        }
        $origin = null;

        // 1) Manual map: {"TagOrVendor":{"name":..,"address":..,"city":..,"state":..,"postcode":..}}
        $map = json_decode($this->cfg('ORIGIN_MAP'), true);
        if (is_array($map)) {
            foreach ([$tag, $vendor] as $k) {
                $entry = $k !== '' ? $this->mapEntry($map, $k) : null;
                if (is_array($entry) && !empty($entry['postcode'])) {
                    $origin = [
                        'name' => $this->decodeEntities((string)($entry['name'] ?? ($vendor ?: $tag))),
                        'address' => $this->decodeEntities((string)($entry['address'] ?? '')),
                        'city' => $this->decodeEntities((string)($entry['city'] ?? '')),
                        'state' => strtoupper((string)($entry['state'] ?? '')),
                        'postcode' => (string)$entry['postcode'],
                        'country' => (string)($entry['country'] ?? 'US'),
                        'source' => 'ORIGIN_MAP',
                        'warehouse_id' => (string)($entry['warehouse_id'] ?? ''),
                    ];
                    break;
                }
            }
        }

        // 2) Store stock ships from the store.
        if ($origin === null && ($shipsFromVendor === 0 || $tag === '' || strcasecmp($tag, 'Stock') === 0)) {
            $origin = $this->storeOrigin();
        }

        // 3) zenX-owned vendor origins (Tools > zenX Shipping).
        if ($origin === null && $this->cfgBool('USE_VENDOR_ORIGINS', true) && $tag !== '' && $this->zenxTablesExist()) {
            $origin = $this->zenxOrigin($tag, $vendor, $preferFreight);
        }

        // 4) Fall back to store origin (never guess a vendor address).
        if ($origin === null) {
            $origin = $this->storeOrigin();
            $origin['source'] = 'store fallback (no origin mapped for ' . ($tag ?: $vendor) . ')';
        }
        $origin['label'] = trim(($origin['city'] !== '' ? $origin['city'] . ', ' : '') . $origin['state'] . ' ' . $origin['postcode']);
        $this->_originCache[$cacheKey] = $origin;
        return $origin;
    }

    private function zenxOrigin(string $tag, string $vendor, bool $preferFreight): ?array
    {
        global $db;
        $esc = fn($v) => $this->esc($v);
        try {
            $row = $db->Execute(
                "SELECT name, address, city, state, postcode, source FROM " . $this->zenxTable('origins') .
                " WHERE tag = '" . $esc($tag) . "' LIMIT 1"
            );
            if (!$row->EOF && trim((string)$row->fields['postcode']) !== '') {
                return [
                    'name' => $this->decodeEntities((string)($row->fields['name'] ?: ($vendor ?: $tag))),
                    'address' => $this->decodeEntities((string)($row->fields['address'] ?? '')),
                    'city' => $this->decodeEntities((string)($row->fields['city'] ?? '')),
                    'state' => strtoupper((string)($row->fields['state'] ?? '')),
                    'postcode' => trim((string)$row->fields['postcode']),
                    'country' => 'US',
                    'source' => (string)($row->fields['source'] ?? 'zenX Shipping origins'),
                    'warehouse_id' => '',
                ];
            }
            // Fall back to the carrier-config source for the tag's methods.
            $carrierOrder = $preferFreight
                ? ['freight', 'fedex', 'ups', 'usps'] : ['fedex', 'ups', 'freight', 'usps'];
            // Store-stock methods never define a vendor origin.
            // Stores migrating from a setup whose store methods are
            // not titled "Stock..." can list those method refs in
            // ORIGIN_EXCLUDED_METHOD_REFS instead.
            $excludedRefs = array_values(array_filter(array_map('intval',
                explode(',', $this->cfg('ORIGIN_EXCLUDED_METHOD_REFS'))),
                static fn($ref) => $ref > 0));
            $rows = $db->Execute(
                "SELECT cc.carrier, cc.source_address, cc.source_city, cc.source_state, cc.source_postcode" .
                " FROM " . $this->zenxTable('carrier_configs') . " cc" .
                " JOIN " . $this->zenxTable('tag_methods') . " tm ON tm.method_ref = cc.method_ref" .
                " LEFT JOIN " . $this->zenxTable('methods') . " m ON m.method_ref = cc.method_ref" .
                " WHERE tm.tag = '" . $esc($tag) . "'" .
                " AND (m.admin_title IS NULL OR m.admin_title NOT LIKE 'Stock%')" .
                ($excludedRefs !== []
                    ? " AND cc.method_ref NOT IN (" . implode(',', $excludedRefs) . ")" : '') .
                " AND cc.source_postcode <> ''"
            );
            $candidates = [];
            while (!$rows->EOF) {
                $zip = trim((string)$rows->fields['source_postcode']);
                $state = strtoupper(trim((string)$rows->fields['source_state']));
                if (strlen($state) !== 2) {
                    $state = ($zip === $this->cfg('ORIGIN_POSTCODE'))
                        ? strtoupper($this->cfg('ORIGIN_STATE')) : '';
                }
                $city = trim((string)$rows->fields['source_city']);
                $ti = array_search((string)$rows->fields['carrier'], $carrierOrder, true);
                $score = (10 - ($ti === false ? 4 : $ti) * 3)
                    + ($zip !== $this->cfg('ORIGIN_POSTCODE') ? 5 : 0)
                    + ($city !== '' ? 1 : 0) + ($state !== '' ? 1 : 0);
                $candidates[] = ['score' => $score,
                    'name' => $vendor !== '' ? $vendor : $tag,
                    'address' => trim((string)($rows->fields['source_address'] ?? '')),
                    'city' => $city, 'state' => $state, 'postcode' => $zip,
                    'country' => 'US', 'source' => 'zenX Shipping carrier config',
                    'warehouse_id' => ''];
                $rows->MoveNext();
            }
            if ($candidates !== []) {
                usort($candidates, static fn($a, $b) => $b['score'] <=> $a['score']);
                unset($candidates[0]['score']);
                return $candidates[0];
            }
        } catch (Throwable $e) {
        }
        return null;
    }

    /* ---------------- Carrier rules ---------------- */

    /** ShipStation service codes for a carrier when no calculator row exists. */
    private function defaultServicesForCarrier(string $carrier): array
    {
        return [
            'ups' => ['ups_ground'],
            'fedex' => ['fedex_ground', 'fedex_home_delivery'],
            'usps' => ['usps_ground_advantage', 'usps_priority_mail'],
            'freightquote' => [],
        ][$carrier] ?? [];
    }

    /** Does a configured region postcode definition cover $zip? */
    private function advRegionMatchesZip(string $definition, string $zip): bool
    {
        $definition = trim($definition);
        if ($definition === '' || $zip === '') {
            return true;
        }
        $positive = [];
        $excluded = [];
        foreach (explode(',', $definition) as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            if (strpos($entry, ':') !== false) {
                $entry = trim(substr($entry, strpos($entry, ':') + 1));
            }
            if ($entry === '' || strcasecmp($entry, 'US') === 0) {
                continue; // country-wide entry; exclusions still apply
            }
            if ($entry[0] === '!') {
                $excluded[] = substr($entry, 1);
            } else {
                $positive[] = $entry;
            }
        }
        if (in_array($zip, $excluded, true)) {
            return false;
        }
        return $positive === [] || in_array($zip, $positive, true);
    }

    /**
     * Carrier/service rules for one shipment group, read from the
     * configured shipping methods chosen for the group's Shipping tags:
     * weight bands + postcode regions from table_of_rates, service
     * switches from the UPS/FedEx/USPS calculator configs.
     *
     * Returns null when no rule applies (rules off, no configured
     * Shipper tables, or no tag/method found) — caller then uses
     * DEFAULT_SERVICES. Returns carriers=[] with found=true when a
     * method exists but no carrier covers this weight/destination
     * (e.g. freight-only tag under its freight weight, or a
     * vendor-pickup-only postcode) — The carrier rules would show
     * no carrier method there either.
     */
    public function carrierRules(array $group, array $dest): ?array
    {
        global $db;
        if (!$this->cfgBool('CARRIER_RULES', true) || !$this->zenxTablesExist()) {
            return null;
        }
        $tags = array_values(array_filter(array_keys($group['tags'] ?? []), static fn($t) => trim((string)$t) !== ''));
        if ($tags === [] && !empty($group['label']) && ($group['label'] ?? '') !== 'Store') {
            $tags = [(string)$group['label']];
        }
        if ($tags === []) {
            $tags = ['Stock'];
        }
        $weight = 0.0;
        foreach (($group['packages'] ?? []) as $p) {
            $weight += (float)($p['weight'] ?? 0);
        }
        if ($weight <= 0) {
            $weight = (float)($group['weight'] ?? 0);
        }
        $zip = substr(preg_replace('/[^0-9]/', '', (string)($dest['postcode'] ?? '')), 0, 5);
        $residential = !empty($dest['residential']);
        $cacheKey = strtolower(implode(',', $tags)) . '|' . round($weight, 2) . '|' . $zip . '|' . ($residential ? 'r' : 'c');
        if (array_key_exists($cacheKey, $this->_carrierRuleCache)) {
            return $this->_carrierRuleCache[$cacheKey];
        }

        $esc = fn($v) => $this->esc($v);
        $tagList = "'" . implode("','", array_map($esc, $tags)) . "'";
        $methods = [];
        $rows = $db->Execute(
            "SELECT DISTINCT tm.method_ref AS method FROM " . $this->zenxTable('tag_methods') . " tm" .
            " JOIN " . $this->zenxTable('methods') . " m ON m.method_ref = tm.method_ref AND m.enabled = 1" .
            " WHERE tm.tag IN ($tagList)"
        );
        while (!$rows->EOF) {
            $methods[] = (int)$rows->fields['method'];
            $rows->MoveNext();
        }
        if ($methods === []) {
            return $this->_carrierRuleCache[$cacheKey] = null;
        }

        $carriers = [];
        $carrierMethods = [];
        $found = false;
        $rows = $db->Execute(
            "SELECT method_ref AS method, table_of_rates, countries_postcodes FROM " . $this->zenxTable('regions') .
            " WHERE method_ref IN (" . implode(',', $methods) . ")"
        );
        while (!$rows->EOF) {
            $rates = (string)$rows->fields['table_of_rates'];
            if (!preg_match('/:(ups|fedex|usps|freightquote)\b/i', $rates)) {
                $rows->MoveNext();
                continue; // free / pickup / local / flat-rate method: no carrier
            }
            if (!$this->advRegionMatchesZip((string)($rows->fields['countries_postcodes'] ?? ''), $zip)) {
                $rows->MoveNext();
                continue;
            }
            $found = true;
            if (preg_match_all('/(\*|[0-9]*\.?[0-9]+)(?:\s*-\s*(\*|[0-9]*\.?[0-9]+))?\s*:\s*(ups|fedex|usps|freightquote)\b/i', $rates, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $m) {
                    $low = $m[1];
                    $high = $m[2] ?? '';
                    $carrier = strtolower($m[3]);
                    if ($low === '*') {
                        $inBand = true;
                    } elseif ($high === '') {
                        $inBand = $weight <= (float)$low; // "5:usps" = up to 5 lb
                    } elseif ($high === '*') {
                        // "150-*:freightquote" = 150 lb and up
                        $inBand = $weight >= (float)$low;
                    } else {
                        // "5-150:ups" = over 5, up to 150 (5 itself is the USPS band)
                        $inBand = $weight > (float)$low && $weight <= (float)$high;
                    }
                    if ($inBand) {
                        $carriers[$carrier] = true;
                        $carrierMethods[$carrier][(int)$rows->fields['method']] = true;
                    }
                }
            }
            $rows->MoveNext();
        }
        if (!$found) {
            // Methods exist but none cover this destination (pickup-only
            // postcode etc.): mirror the carrier rules, show no carrier.
            return $this->_carrierRuleCache[$cacheKey] = [
                'found' => true, 'carriers' => [], 'services' => [],
                'methods' => $methods, 'weight' => $weight,
                'source' => 'Carrier rules: no carrier method covers ' . $zip,
            ];
        }

        // Service switches + processing days from zenX carrier configs.
        $services = [];
        $processingDays = [];
        foreach (array_keys($carriers) as $carrier) {
            $carrierKey = $carrier === 'freightquote' ? 'freight' : $carrier;
            $methodIds = array_keys($carrierMethods[$carrier] ?? []);
            $foundServices = [];
            if ($methodIds !== []) {
                try {
                    $cfgRows = $db->Execute(
                        "SELECT services, processing_days FROM " . $this->zenxTable('carrier_configs') .
                        " WHERE carrier = '" . $carrierKey . "'" .
                        " AND method_ref IN (" . implode(',', $methodIds) . ")"
                    );
                    while (!$cfgRows->EOF) {
                        $processingDays[$carrier] = max($processingDays[$carrier] ?? 0,
                            (int)($cfgRows->fields['processing_days'] ?? 0));
                        foreach (explode(',', (string)($cfgRows->fields['services'] ?? '')) as $code) {
                            $code = trim($code);
                            if ($code !== '') {
                                $foundServices[$code] = true;
                            }
                        }
                        $cfgRows->MoveNext();
                    }
                } catch (Throwable $e) {
                    $foundServices = [];
                }
            }
            if ($carrier !== 'freightquote' && $foundServices === []) {
                foreach ($this->defaultServicesForCarrier($carrier) as $code) {
                    $foundServices[$code] = true;
                }
            }
            $services += $foundServices;
        }
        // Residential gets FedEx Home Delivery, commercial FedEx Ground.
        if ($residential) {
            unset($services['fedex_ground']);
        } else {
            unset($services['fedex_home_delivery']);
        }
        // Ground Saver is not in the carrier rules: only when
        // explicitly allowed, and only alongside UPS Ground.
        if ($this->cfgBool('ALLOW_GROUND_SAVER') && isset($services['ups_ground'])) {
            $services['ups_ground_saver'] = true;
        }

        return $this->_carrierRuleCache[$cacheKey] = [
            'found' => true,
            'carriers' => array_keys($carriers),
            'services' => array_keys($services),
            'methods' => $methods,
            'processing_days' => $processingDays,
            'weight' => $weight,
            'source' => 'zenX Shipping rules, methods ' . implode(',', $methods),
        ];
    }


    /**
     * Vendor local pickup options for one shipment group, matching
     * the configured pickup methods: enabled "Vendor Pickup - <vendor>" methods
     * (and the "<vendor> - Local" ones, e.g. 4 Seasons, AAT) whose
     * region postcode list covers the customer's postcode, for the
     * group's Shipping tag(s). Price comes from the method's table
     * of rates ("<price>*:0</price>" = free pickup). Disabled
     * disabled methods never show. Store pickup
     * ("Stock - Local") is excluded here — storePickupRates()
     * offers it for every tag — and Local Delivery is not pickup.
     *
     * Every tag in the group must be pickup-eligible at the same
     * warehouse: a group mixing a pickup tag with a non-pickup tag
     * gets no pickup option (The carrier rules would need separate
     * methods for those products).
     *
     * Returns rates keyed vendor_pickup_<method>_<region>.
     */
    public function vendorPickupRates(array $group, array $dest): array
    {
        global $db;
        if (!$this->cfgBool('VENDOR_PICKUP', true) || !$this->zenxTablesExist()) {
            return [];
        }
        $tags = array_values(array_filter(array_keys($group['tags'] ?? []),
            static fn($t) => trim((string)$t) !== ''));
        if ($tags === []) {
            return [];
        }
        $zip = substr(preg_replace('/[^0-9]/', '', (string)($dest['postcode'] ?? '')), 0, 5);
        if ($zip === '') {
            return [];
        }
        $esc = fn($v) => $this->esc($v);
        $tagList = "'" . implode("','", array_map($esc, $tags)) . "'";
        try {
            $rows = $db->Execute(
                "SELECT tm.tag AS tag, rc.method_ref AS method, rc.region, rc.countries_postcodes," .
                " rc.table_of_rates, m.admin_title AS admin_title, m.method_title AS method_title," .
                " rc.region_title AS region_title, rc.address AS region_address" .
                " FROM " . $this->zenxTable('tag_methods') . " tm" .
                " JOIN " . $this->zenxTable('methods') . " m ON m.method_ref = tm.method_ref AND m.enabled = 1" .
                " JOIN " . $this->zenxTable('regions') . " rc ON rc.method_ref = tm.method_ref" .
                " WHERE tm.tag IN ($tagList)" .
                " AND (m.admin_title LIKE 'Vendor Pickup%' OR m.admin_title LIKE '% - Local')" .
                " AND m.admin_title NOT LIKE 'Stock%'" .
                " ORDER BY rc.method_ref, rc.region"
            );
        } catch (Throwable $e) {
            return [];
        }
        $byTag = [];
        while (!$rows->EOF) {
            $f = $rows->fields;
            if ($this->advRegionMatchesZip((string)($f['countries_postcodes'] ?? ''), $zip)) {
                // Price from the table of rates: "<price>*:0</price>".
                $cost = 0.0;
                if (preg_match('/\*:\s*([0-9]*\.?[0-9]+)/', (string)$f['table_of_rates'], $m)) {
                    $cost = (float)$m[1];
                }
                $code = 'vendor_pickup_' . (int)$f['method'] . '_' . (int)$f['region'];
                $byTag[(string)$f['tag']][$code] = [
                    'name' => $this->vendorPickupName($f),
                    'cost' => $cost,
                    'days' => null,
                    'carrier' => 'pickup',
                    'pickup' => true,
                    'method' => (int)$f['method'],
                    'region' => (int)$f['region'],
                    'region_title' => trim((string)($f['region_title'] ?? '')),
                    'pickup_address' => $this->vendorPickupAddress($f, $tags),
                ];
            }
            $rows->MoveNext();
        }
        // Intersection across tags: same warehouse for the whole group.
        $rates = null;
        foreach ($tags as $tag) {
            if (empty($byTag[$tag])) {
                return [];
            }
            $rates = $rates === null ? $byTag[$tag] : array_intersect_key($rates, $byTag[$tag]);
            if ($rates === []) {
                return [];
            }
        }
        return $rates ?? [];
    }

    /**
     * $0 store pickup, built into zenX Shipping (no separate Store
     * Pickup module). Offered for every shipment group — the store
     * can order vendor items in for pickup — when the customer
     * postcode is in the store pickup region: STORE_PICKUP_POSTCODES
     * when set, else the configured enabled "Stock - Local" /
     * "Store Pickup" pickup region, else every postcode. Name and
     * address come from the Store Origin settings (falling back to
     * the configured pickup address / store name). Also satisfies
     * the flooring rule: 3 cartons or less shows store pickup with
     * a call-for-shipping note instead of an online shipping quote.
     */
    public function storePickupRates(array $dest, bool $flooringCallOnly = false): array
    {
        global $db;
        if (!$this->cfgBool('STORE_PICKUP', true)) {
            return [];
        }
        $zip = substr(preg_replace('/[^0-9]/', '', (string)($dest['postcode'] ?? '')), 0, 5);
        if ($zip === '') {
            return [];
        }
        $postcodes = $this->cfg('STORE_PICKUP_POSTCODES');
        $address = '';
        if ($postcodes === '' && $this->zenxTablesExist()) {
            try {
                $row = $db->Execute(
                    "SELECT rc.countries_postcodes, rc.address" .
                    " FROM " . $this->zenxTable('methods') . " m" .
                    " JOIN " . $this->zenxTable('regions') . " rc ON rc.method_ref = m.method_ref" .
                    " WHERE m.enabled = 1" .
                    " AND (m.admin_title = 'Stock - Local' OR m.admin_title LIKE 'Store Pickup%')" .
                    " ORDER BY m.method_ref, rc.region LIMIT 1"
                );
                if (!$row->EOF) {
                    $postcodes = (string)($row->fields['countries_postcodes'] ?? '');
                    $address = trim((string)($row->fields['address'] ?? ''));
                }
            } catch (Throwable $e) {
                // No configured store pickup region: all postcodes.
            }
        }
        if (!$this->advRegionMatchesZip($postcodes, $zip)) {
            return [];
        }
        $storeName = $this->cfg('ORIGIN_NAME');
        if ($storeName === '' && defined('STORE_NAME')) {
            $storeName = trim((string)STORE_NAME);
        }
        if ($address === '') {
            $parts = array_filter([
                $this->cfg('ORIGIN_ADDRESS'),
                trim($this->cfg('ORIGIN_CITY') . ', ' . $this->cfg('ORIGIN_STATE')
                    . ' ' . $this->cfg('ORIGIN_POSTCODE'), ', '),
            ]);
            $address = implode(', ', $parts);
        }
        $rate = [
            'name' => 'Store Pickup' . ($storeName !== '' ? ' — ' . $storeName : ''),
            'cost' => 0.0,
            'days' => null,
            'carrier' => 'pickup',
            'pickup' => true,
            'store_pickup' => true,
            'pickup_address' => $address,
        ];
        if ($flooringCallOnly) {
            $phone = $this->storePhone();
            $rate['note'] = 'Flooring shipping for 3 cartons or less is by phone — call '
                . ($storeName !== '' ? $storeName : 'the store')
                . ($phone !== '' ? ' at ' . $phone : '') . ', or choose Store Pickup.';
        }
        return ['store_pickup' => $rate];
    }

    /** Display name for a vendor pickup rate, from the zenX Shipping titles. */
    private function vendorPickupName(array $f): string
    {
        $title = trim($this->decodeEntities((string)($f['method_title'] ?? '')));
        // "{method_extra_title}" is zenX Shipping's free-shipping
        // switch, not part of the name; Alpha Tile / MSI titles are
        // only that placeholder, so fall back to the admin title.
        $title = trim(str_replace('{method_extra_title}', '', $title));
        $title = trim(preg_replace('/\s+/', ' ',
            strip_tags(str_replace(['<br>', '<br/>', '<br />'], ' — ', $title))));
        if ($title === '') {
            $vendor = trim(preg_replace('/^Vendor Pickup\s*-\s*/i', '',
                $this->decodeEntities((string)($f['admin_title'] ?? ''))));
            $title = 'Pickup at ' . ($vendor !== '' ? $vendor : 'Vendor') . ' Warehouse';
        }
        $region = $this->canonicalKey((string)($f['region_title'] ?? ''));
        if ($region !== '' && stripos($title, $region) === false
            && !preg_match('/\d{5}/', $title)) {
            // Name the warehouse city (Vendor Orlando, Vendor
            // Braselton...); titles with a street address already say where.
            $title .= ' — ' . $region;
        }
        return $title;
    }

    /**
     * Street address of the pickup warehouse, shown under the pickup
     * method in zenX style did. Sources, in order: the
     * PICKUP_ADDRESSES setting (managed in Tools > zenX Shipping;
     * keyed by region title, e.g.
     * "Vendor Orlando"), a street address already in the configured
     * Shipper method title (4 Seasons / AAT / Pelican), then the
     * source address configured on the vendor's other configured
     * Shipper methods when its city matches the pickup region city.
     * Never guesses: no match = no address line.
     */
    public function vendorPickupAddress(array $f, array $tags = []): string
    {
        global $db;
        if (!empty($f['region_address']) && trim((string)$f['region_address']) !== '') {
            return trim($this->decodeEntities((string)$f['region_address']));
        }
        $region = $this->canonicalKey((string)($f['region_title'] ?? ''));
        $map = json_decode($this->cfg('PICKUP_ADDRESSES'), true);
        if (is_array($map)) {
            $adminTitle = $this->canonicalKey((string)($f['admin_title'] ?? ''));
            $vendorName = trim(preg_replace('/^Vendor Pickup\s*-\s*/i', '', $adminTitle));
            foreach ([$region, trim($adminTitle . ' ' . $region), $adminTitle, $vendorName] as $key) {
                $address = $key !== '' ? $this->mapEntry($map, $key) : null;
                if (is_string($address) && trim($address) !== '') {
                    return trim($this->decodeEntities($address));
                }
            }
        }
        $title = (string)($f['method_title'] ?? '');
        if (preg_match('/<span[^>]*>(.*?)<\/span>/s', $title, $m)) {
            $addr = trim(preg_replace('/\s+/', ' ',
                strip_tags(str_replace(['<br>', '<br/>', '<br />'], ', ', $m[1]))));
            if (preg_match('/\d/', $addr)) {
                return $addr;
            }
        }
        if ($tags === [] || $region === '' || !$this->zenxTablesExist()) {
            return '';
        }
        // Region titles are "<vendor> <city>"; city = title minus vendor.
        $vendor = trim(preg_replace('/^Vendor Pickup\s*-\s*/i', '',
            $this->decodeEntities((string)($f['admin_title'] ?? ''))));
        $city = trim(str_ireplace([$vendor], '', $region));
        if ($city === '') {
            return '';
        }
        $esc = fn($v) => $this->esc($v);
        $tagList = "'" . implode("','", array_map($esc, $tags)) . "'";
        try {
            $rows = $db->Execute(
                "SELECT cc.source_address, cc.source_city, cc.source_state, cc.source_postcode" .
                " FROM " . $this->zenxTable('carrier_configs') . " cc" .
                " JOIN " . $this->zenxTable('tag_methods') . " tm ON tm.method_ref = cc.method_ref" .
                " WHERE tm.tag IN ($tagList)" .
                " AND LOWER(cc.source_city) = '" . strtolower($esc($city)) . "'" .
                " AND cc.source_postcode <> '' AND cc.source_postcode <> '" .
                $esc($this->cfg('ORIGIN_POSTCODE')) . "'"
            );
            while (!$rows->EOF) {
                $street = trim((string)$rows->fields['source_address']);
                if (preg_match('/^\d/', $street)) {
                    return $street . ', ' . trim((string)$rows->fields['source_city'])
                        . ', ' . strtoupper(trim((string)$rows->fields['source_state']))
                        . ' ' . trim((string)$rows->fields['source_postcode']);
                }
                $rows->MoveNext();
            }
        } catch (Throwable $e) {
        }
        return '';
    }

    /* ---------------- freight delivery location ---------------- */

    /** Location choices, same freight location codes. */
    public static function freightLocations(): array
    {
        return [
            1 => ['Commercial Business', 'No Forklift or Dock'],
            2 => ['Commercial with Dock', 'Has Forklift or Dock'],
            0 => ['Residential / Home', 'Curbside with Liftgate'],
            3 => ['Construction Site', 'Job-site or Limited Access'],
            4 => ['Terminal Pickup', 'Pick up at Carrier Dock'],
        ];
    }

    /**
     * Customer's freight delivery-location choice. Explicit request
     * wins and is remembered in the session (same keys
     * used, so cart estimate -> checkout keeps the pick); default is
     * Residential, or Commercial (no dock) for a company address.
     * Inside Delivery is residential-only.
     * Returns [location code, inside delivery bool].
     */
    public function freightDeliveryChoice(array $dest): array
    {
        if (isset($_REQUEST['freightquote_delivery_location'])
            && is_scalar($_REQUEST['freightquote_delivery_location'])) {
            $loc = (int)$_REQUEST['freightquote_delivery_location'];
            $loc = ($loc >= 0 && $loc <= 4) ? $loc : 0;
            $_SESSION['jns_freightquote_delivery_location'] = $loc;
        } elseif (isset($dest['freight_location'])) {
            $loc = (int)$dest['freight_location'];
            $loc = ($loc >= 0 && $loc <= 4) ? $loc : 0;
        } elseif (isset($_SESSION['jns_freightquote_delivery_location'])) {
            $loc = (int)$_SESSION['jns_freightquote_delivery_location'];
            $loc = ($loc >= 0 && $loc <= 4) ? $loc : 0;
        } else {
            $loc = !empty($dest['residential']) ? 0 : 1;
        }
        if (isset($_REQUEST['freightquote_inside_delivery'])
            && is_scalar($_REQUEST['freightquote_inside_delivery'])) {
            $_SESSION['jns_inside_delivery_selected'] =
                ((int)$_REQUEST['freightquote_inside_delivery'] === 1) ? 1 : 0;
        }
        $inside = $loc === 0
            && (!empty($dest['freight_inside'])
                || !empty($_SESSION['jns_inside_delivery_selected']));
        if ($loc !== 0) {
            $_SESSION['jns_inside_delivery_selected'] = 0;
        }
        return [$loc, $inside];
    }

    /**
     * zenX-style dropdown for the delivery-location choice.
     * Changing it reloads the current page with the choice in the
     * query string (same keys), so the freight
     * legs re-rate and the pick is remembered in the session from
     * cart estimate through checkout.
     *
     * NOTE: zen_href_link() already returns &amp;-separated URLs, so
     * the link must be entity-decoded before escaping for the
     * attribute — escaping it as-is double-escapes to &amp;amp; and
     * the freightquote_* parameters never reach $_REQUEST (the
     * picker then appears stuck on Residential).
     */
    public function freightLocationPickerHtml(array $dest, ?array $terminal = null, array $freightMethodIds = []): string
    {
        if (!$this->cfgBool('FREIGHT_LOCATION_CHOICE', true)) {
            return '';
        }
        [$loc, $inside] = $this->freightDeliveryChoice($dest);
        $page = trim($this->requestScalar($_GET, 'main_page', 'shopping_cart'));
        $page = preg_replace('/[^a-z0-9_]/i', '', $page) ?: 'shopping_cart';
        $params = function_exists('zen_get_all_get_params')
            ? zen_get_all_get_params(['freightquote_delivery_location', 'freightquote_inside_delivery'])
            : '';
        $url = static function (string $qs) use ($page, $params): string {
            $link = function_exists('zen_href_link') && !empty($_SESSION['languages_id'])
                ? zen_href_link($page, $params . $qs)
                : 'index.php?main_page=' . $page . '&' . $params . $qs;
            return html_entity_decode((string)$link, ENT_QUOTES, 'UTF-8');
        };
        $esc = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        // The picker only matters when a freight method is selected.
        // On checkout pages it starts hidden unless the session's
        // chosen method is one of this quote's freight methods; the
        // sync script below shows/hides it as the selection changes
        // (and after AJAX shipping-section refreshes). The cart
        // estimator has no shipping radios, so it always shows there.
        $freightIds = array_values(array_filter(array_map('strval', $freightMethodIds)));
        $sessionMethod = (string)($_SESSION['shipping']['id'] ?? '');
        $startHidden = str_contains($page, 'checkout')
            && !in_array($sessionMethod, $freightIds, true);
        $html = '<div class="jns-freight-location" data-zenx-freight-picker="1"'
            . ' data-freight-methods="' . $esc(implode(',', $freightIds)) . '"'
            . ($startHidden ? ' hidden' : '')
            . ' style="margin:12px 0 10px 0; text-align:left; clear:both;'
            . ' max-width:560px; background:linear-gradient(180deg,#ffffff,#f7f3ec);'
            . ' border:1px solid var(--jns-border,#e3ddd2); border-left:4px solid var(--jns-accent,#e8871e);'
            . ' border-radius:.75rem; padding:12px 14px; box-sizing:border-box;">'
            . '<label for="jns-freight-location-select" style="font-size:12px; font-weight:700;'
            . ' letter-spacing:.04em; text-transform:uppercase; color:var(--jns-navy,#17365d);'
            . ' display:block; margin-bottom:8px;">Select your delivery location type</label>'
            // No name attribute: option values are re-rate URLs, and a
            // named select inside the checkout form would post the URL
            // as freightquote_delivery_location (casting to 0).
            . '<select id="jns-freight-location-select"'
            . ' class="form-select jns-freight-location-select"'
            . ' onchange="if(this.value){window.location.href=this.value;}"'
            . ' style="width:100%; min-height:44px; border:2px solid var(--jns-blue,#1f6fb2);'
            . ' border-radius:999px; background-color:#ffffff; color:var(--jns-navy,#17365d);'
            . ' font-weight:600; font-size:14px; padding:8px 40px 8px 16px; cursor:pointer;'
            . ' box-shadow:0 .25rem .75rem rgba(23,54,93,.12); box-sizing:border-box;">';
        foreach (self::freightLocations() as $id => [$title, $desc]) {
            $html .= '<option value="'
                . $esc($url('freightquote_inside_delivery=0&freightquote_delivery_location=' . $id)) . '"'
                . ($loc === $id ? ' selected="selected"' : '') . '>'
                . $esc($title . ' — ' . $desc) . '</option>';
        }
        $html .= '</select>';
        if ($loc === 4 && !empty($terminal['address'])) {
            // Terminal address + phone inside the delivery-location
            // box, right under the dropdown — same spot/style as
            // the Inside Delivery option on Residential. This is
            // the cheapest freight carrier's terminal (named here);
            // other carriers show theirs under their own method.
            $html .= '<div class="jns-freight-terminal" style="background:#f4f8fb;'
                . ' border:1px dashed var(--jns-blue,#1f6fb2); border-radius:.75rem;'
                . ' padding:10px 12px; margin-top:10px; box-sizing:border-box;">'
                . '<span style="font-size:12px; font-weight:700; color:var(--jns-navy,#17365d); line-height:1.4;">'
                // No "Terminal Pickup" label inside the box — the
                // dropdown right above it already says that.
                . (!empty($terminal['carrier']) ? '' . $esc($terminal['carrier']) . '<br>' : '')
                . '<span style="font-weight:normal; color:#555555;">'
                // Address + phone only — no terminal business name
                // (the carrier is already named on the line above).
                . $esc($terminal['address'])
                . (!empty($terminal['phone'])
                    ? '<br>Phone: ' . $esc($terminal['phone']) : '')
                . '<br><span style="color:#c0392b;">* Bring photo ID and your order confirmation for terminal pickup.</span>'
                . '</span></span></div>';
        }
        if ($loc === 0) {
            $toggle = $inside ? '0' : '1';
            // Match the Terminal Pickup info box: pale blue panel,
            // dashed blue border, navy heading, grey detail text,
            // and the surcharge warning as the red final line.
            $html .= '<label class="jns-freight-inside" style="display:flex; align-items:flex-start; gap:10px; cursor:pointer;'
                . ' background:#f4f8fb; border:1px dashed var(--jns-blue,#1f6fb2); border-radius:.75rem;'
                . ' padding:10px 12px; margin-top:10px; box-sizing:border-box;">'
                . '<input type="checkbox" name="freightquote_inside_delivery" value="1"'
                . ($inside ? ' checked="checked"' : '')
                . ' data-jns-freight-inside-url="'
                . $esc($url('freightquote_delivery_location=0&freightquote_inside_delivery=' . $toggle)) . '"'
                . ' onchange="window.location.href=this.getAttribute(\'data-jns-freight-inside-url\');"'
                . ' style="width:18px; height:18px; margin-top:2px; flex-shrink:0;'
                . ' accent-color:var(--jns-blue,#1f6fb2); cursor:pointer;">'
                . '<span style="font-size:12px; font-weight:700; color:var(--jns-navy,#17365d); line-height:1.4;">'
                . 'OPTIONAL: Do you require Inside Delivery?<br>'
                . '<span style="font-weight:normal; color:#555555;">'
                . 'Check this if the driver needs to bring the pallet inside your garage/doorway.'
                . '<br><span style="color:#c0392b;">* Accessorial surcharges apply.</span>'
                . '</span></span></label>';
        }
        $html .= '</div>';
        // Show the dropdown only while a freight method is the
        // selected shipping method: Store Pickup (or parcel, or
        // nothing) selected = hidden, freight selected = shown, and
        // its controls still re-quote on change. The template
        // renders this picker BEFORE the shipping radios and
        // one-page checkouts swap the shipping section via AJAX
        // (scripts inside swapped fragments never run), so sync is
        // deferred to DOMContentLoaded, bound by delegation on the
        // document, and re-run by a MutationObserver after fragment
        // swaps. No shipping radios (cart estimator) = always shown.
        $html .= '<script>(function(){'
            . 'function sync(){'
            . 'document.querySelectorAll("[data-zenx-freight-picker]").forEach(function(box){'
            . 'var radios=document.querySelectorAll(\'input[type="radio"][name="shipping"]\');'
            . 'if(!radios.length){box.hidden=false;box.style.display="";return;}'
            . 'var sel=document.querySelector(\'input[type="radio"][name="shipping"]:checked\');'
            . 'var list=(box.getAttribute("data-freight-methods")||"").split(",").filter(Boolean);'
            . 'var show=false;'
            . 'if(sel){'
            . 'if(list.length){show=list.indexOf(sel.value)!==-1;}'
            . 'else{var lab=sel.id?document.querySelector(\'label[for="\'+sel.id+\'"]\'):null;'
            . 'var t=lab?lab.textContent:"";'
            . 'show=!/pickup/i.test(sel.value||"")||/freight/i.test(t);}'
            . '}'
            . 'box.hidden=!show;box.style.display=show?"":"none";'
            . '});}'
            . 'if(window.__zenxFreightPickerSync){window.__zenxFreightPickerSync();return;}'
            . 'window.__zenxFreightPickerSync=sync;'
            . 'document.addEventListener("change",function(e){'
            . 'if(e.target&&e.target.name==="shipping")sync();});'
            . 'if(document.readyState==="loading"){'
            . 'document.addEventListener("DOMContentLoaded",sync);}else{sync();}'
            . 'var t;new MutationObserver(function(){clearTimeout(t);'
            . 't=setTimeout(sync,50);})'
            . '.observe(document.documentElement,{childList:true,subtree:true});'
            . '})();</script>';
        return $html;
    }

    /**
     * Keep only rates the carrier rules (or DEFAULT_SERVICES when no
     * zenX Shipping rule applies) allow, intersected with the
     * SERVICES allowlist setting.
     */
    private function filterRatesByRules(array $rates, ?array $rules): array
    {
        $allow = null;
        if ($rules !== null) {
            $allow = $rules['services'];
        } else {
            $defaults = $this->cfgList('DEFAULT_SERVICES');
            if ($defaults !== []) {
                $allow = array_values($defaults);
            }
        }
        $settingAllow = $this->serviceAllowlist();
        if ($settingAllow !== []) {
            $allow = $allow === null ? array_values($settingAllow) : array_values(array_intersect($allow, $settingAllow));
        }
        if ($allow === null) {
            return $rates;
        }
        $allowSet = array_fill_keys($allow, true);
        return array_filter($rates, static fn($code) => isset($allowSet[strtolower((string)$code)]), ARRAY_FILTER_USE_KEY);
    }

    /* ---------------- cart -> shipment groups ---------------- */

    /** Flooring carton count + indexes, same flooring rule. */
    public function flooringCartonInfo(array $products): array
    {
        global $db;
        $info = ['cartons' => 0, 'indexes' => [], 'molding_indexes' => []];
        if (!$this->cfgBool('FLOORING_RULE', true)
            || (defined('IS_ADMIN_FLAG') && IS_ADMIN_FLAG === true)
            || isset($_SESSION['POStoken'])) {
            return $info;
        }
        $ids = [];
        foreach ($products as $p) {
            if ((int)($p['id'] ?? 0) > 0) {
                $ids[] = (int)$p['id'];
            }
        }
        if ($ids === []) {
            return $info;
        }
        $rows = [];
        $res = $db->Execute(
            "SELECT products_id, master_categories_id, products_quantity_order_min, " .
            "product_is_always_free_shipping, products_virtual FROM " . TABLE_PRODUCTS .
            " WHERE products_id IN (" . implode(',', array_unique($ids)) . ")"
        );
        while (!$res->EOF) {
            $rows[(int)$res->fields['products_id']] = $res->fields;
            $res->MoveNext();
        }
        $parents = [];
        $names = [];
        $languageId = max(1, (int)($_SESSION['languages_id'] ?? 1));
        $res = $db->Execute(
            "SELECT c.categories_id, c.parent_id, cd.categories_name FROM " . TABLE_CATEGORIES . " c" .
            " LEFT JOIN " . TABLE_CATEGORIES_DESCRIPTION . " cd" .
            " ON cd.categories_id = c.categories_id AND cd.language_id = " . $languageId
        );
        // Which category tree counts as flooring: explicit category
        // IDs from settings when given, otherwise a category named
        // "Flooring" (moldings likewise by ID or the name
        // "Moldings"). No store-specific IDs are baked in.
        $flooringCatIds = array_values(array_filter(array_map('intval',
            explode(',', $this->cfg('FLOORING_CATEGORY_IDS'))),
            static fn($id) => $id > 0));
        $moldingCatIds = array_values(array_filter(array_map('intval',
            explode(',', $this->cfg('MOLDING_CATEGORY_IDS'))),
            static fn($id) => $id > 0));
        while (!$res->EOF) {
            $parents[(int)$res->fields['categories_id']] = (int)$res->fields['parent_id'];
            $names[(int)$res->fields['categories_id']] = strtolower(trim((string)$res->fields['categories_name']));
            $res->MoveNext();
        }
        foreach ($products as $pi => $prod) {
            $pid = (int)($prod['id'] ?? 0);
            if ($pid <= 0 || !isset($rows[$pid])) {
                continue;
            }
            // Always-free (flag 1) / virtual lines ship free with no
            // carton math: they never count toward the flooring rule.
            if ((int)($rows[$pid]['product_is_always_free_shipping'] ?? 0) === 1
                || (int)($rows[$pid]['products_virtual'] ?? 0) === 1) {
                continue;
            }
            $cat = (int)$rows[$pid]['master_categories_id'];
            $isFlooring = false;
            $isMolding = false;
            $guard = 0;
            while ($cat > 0 && $guard++ < 25) {
                if ($flooringCatIds !== []
                    ? in_array($cat, $flooringCatIds, true)
                    : (($names[$cat] ?? '') === 'flooring')) {
                    $isFlooring = true;
                }
                // Moldings: configured tree OR any collection
                // "Moldings" / "<Collection> Moldings" category.
                // (Configured IDs alone missed collection moldings
                // such as "Momentum Moldings", which then counted
                // as flooring cartons and hit the call-only rule.)
                $catName = $names[$cat] ?? '';
                if (in_array($cat, $moldingCatIds, true)
                    || $catName === 'moldings' || $catName === 'molding'
                    || str_ends_with($catName, ' moldings')
                    || str_ends_with($catName, ' molding')) {
                    $isMolding = true;
                }
                $cat = $parents[$cat] ?? 0;
            }
            if ($isMolding) {
                $info['molding_indexes'][(int)$pi] = true;
            }
            if (!$isFlooring || $isMolding) {
                continue;
            }
            $qty = (float)($prod['quantity'] ?? 0);
            if ($qty <= 0) {
                continue;
            }
            $orderMin = (float)$rows[$pid]['products_quantity_order_min'];
            $cartons = $orderMin > 1
                ? (int)ceil($qty / $orderMin - 0.000001)
                : (int)ceil($qty - 0.000001);
            $info['cartons'] += max(1, $cartons);
            $info['indexes'][(int)$pi] = true;
        }
        return $info;
    }

    /**
     * Group cart into origin shipments.
     * Each group: origin, tag/vendor label, type parcel|freight,
     * packages[], items[], weight, subtotal, free_eligible flags.
     */
    public function buildShipments(): array
    {
        global $db;
        $products = [];
        if (isset($_SESSION['cart']) && is_object($_SESSION['cart'])
            && method_exists($_SESSION['cart'], 'get_products')) {
            $products = $_SESSION['cart']->get_products();
        }
        $flooring = $this->flooringCartonInfo($products);
        $maxWeight = max(1.0, (float)$this->cfg('MAX_PACKAGE_WEIGHT', '70'));
        $tare = max(0.0, (float)$this->cfg('PACKAGE_TARE_LBS', '0.5'));
        $groups = [];
        $alwaysFree = [];

        foreach ($products as $pi => $item) {
            $pid = (int)($item['id'] ?? 0);
            if ($pid < 1) {
                continue;
            }
            // Optional columns are defaulted when absent (vanilla
            // store): see optionalProductColumns().
            $row = $db->Execute(
                "SELECT products_model, products_weight, products_quantity_order_min, products_virtual, " .
                $this->optionalSelectList(TABLE_PRODUCTS, $this->optionalProductColumns()) .
                " FROM " . TABLE_PRODUCTS . " WHERE products_id = " . $pid . " LIMIT 1"
            );
            if ($row->EOF) {
                continue;
            }
            $f = $row->fields;
            // Always Free Shipping (flag 1) and virtual products:
            // no grouping, packaging, weight or threshold math at
            // all — the line simply ships free (quote() titles it
            // "This item ships free"). The rest of the cart rates
            // normally without this line's weight or subtotal.
            if ((int)($f['product_is_always_free_shipping'] ?? 0) === 1
                || (int)($f['products_virtual'] ?? 0) === 1) {
                $alwaysFree[] = [
                    'pid' => $pid,
                    'model' => (string)($f['products_model'] ?? ''),
                    'quantity' => (float)($item['quantity'] ?? 1),
                    'virtual' => (int)($f['products_virtual'] ?? 0) === 1,
                ];
                continue;
            }
            $tag = trim((string)($f['Shipping'] ?? ''));
            $vendor = trim((string)($f['vendor'] ?? ''));
            $isFlooring = isset($flooring['indexes'][(int)$pi]);
            $isMolding = isset($flooring['molding_indexes'][(int)$pi]);
            $freightTag = stripos($tag, 'freight') !== false;
            $origin = $this->resolveOrigin($tag, $vendor, (int)($f['ships_from_vendor'] ?? 0), $freightTag || $isFlooring);

            $qtyRaw = (float)($item['quantity'] ?? 1);
            $orderMin = (float)$f['products_quantity_order_min'];
            // Area-sold lines: cart qty is SF/SY, order_min = coverage per
            // carton, products_weight is per SF/SY.
            if ($orderMin > 1) {
                $units = max(1, (int)ceil($qtyRaw / $orderMin - 0.000001));
                $unitWeight = (float)$f['products_weight'] * $orderMin;
            } else {
                $units = max(1, (int)ceil($qtyRaw - 0.000001));
                $unitWeight = (float)$f['products_weight'];
            }
            $length = (float)($f['products_length'] ?? 0);
            $width = (float)($f['products_width'] ?? 0);
            $height = (float)($f['products_height'] ?? 0);

            if (!empty($item['attributes']) && is_array($item['attributes'])) {
                foreach ($item['attributes'] as $optionId => $valueId) {
                    if (!is_numeric($valueId)) {
                        continue;
                    }
                    try {
                        $attr = $db->Execute(
                            "SELECT " .
                            $this->optionalSelectList(TABLE_PRODUCTS_ATTRIBUTES,
                                $this->optionalAttributeColumns()) .
                            ", options_values_weight, options_values_weight_prefix" .
                            " FROM " . TABLE_PRODUCTS_ATTRIBUTES .
                            " WHERE products_id = " . $pid .
                            " AND options_id = " . (int)$optionId .
                            " AND options_values_id = " . (int)$valueId . " LIMIT 1"
                        );
                    } catch (Throwable $e) {
                        continue;
                    }
                    if ($attr->EOF) {
                        continue;
                    }
                    $length = max($length, (float)($attr->fields['products_attributes_length'] ?? 0));
                    $width = max($width, (float)($attr->fields['products_width'] ?? 0));
                    $height = max($height, (float)($attr->fields['products_attributes_height'] ?? 0));
                    $adj = (float)$attr->fields['options_values_weight'];
                    if ($adj != 0.0) {
                        $unitWeight += ($attr->fields['options_values_weight_prefix'] === '-') ? -$adj : $adj;
                    }
                }
            }
            $unitWeight = max(0.01, $unitWeight);
            $price = (float)($item['final_price'] ?? $item['price'] ?? 0);
            $lineTotal = $price * $qtyRaw;

            $type = 'parcel';
            if (($isFlooring && $flooring['cartons'] > 3) || $freightTag) {
                $type = 'freight';
            }
            $key = $type . '|' . $origin['postcode'] . '|' . strtolower($vendor !== '' ? $vendor : $tag);
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'key' => $key,
                    'type' => $type,
                    'origin' => $origin,
                    'label' => $vendor !== '' ? $vendor : ($tag !== '' ? $tag : 'Store'),
                    'vendor' => $vendor,
                    'tags' => [],
                    'packages' => [],
                    'loose' => [],
                    'items' => [],
                    'weight' => 0.0,
                    'subtotal' => 0.0,
                    'units' => 0,
                    'freight_class' => '',
                    'nmfc' => '',
                    'pallet_qty' => 0.0,
                    'free_subtotal' => 0.0,
                    'free_longest' => 0.0,
                    'has_flooring' => false,
                    'has_molding' => false,
                    'vendor_origin' => false,
                    'protect_from_freezing' => false,
                ];
            }
            $g = &$groups[$key];
            $g['tags'][$tag] = true;
            $g['subtotal'] += $lineTotal;
            $g['units'] += $units;
            $g['weight'] += $unitWeight * $units;
            $g['has_flooring'] = $g['has_flooring'] || $isFlooring;
            $g['has_molding'] = $g['has_molding'] || $isMolding;
            // Vendor-origin: carrier must collect at the vendor,
            // not at the store (pickup fee applies to moldings).
            $g['vendor_origin'] = $g['vendor_origin']
                || (int)($f['ships_from_vendor'] ?? 0) === 1
                || (string)($origin['postcode'] ?? '') !== (string)$this->cfg('ORIGIN_POSTCODE');
            // zenX freight fields first; legacy FreightQuote columns
            // are a read-only fallback when the zenX field is empty.
            $zenxClass = trim((string)($f['zenx_freight_class'] ?? ''));
            if ($zenxClass !== '') {
                $g['freight_class'] = $zenxClass;
            } elseif ((string)($f['products_freightquote_class'] ?? '') !== '') {
                $g['freight_class'] = (string)$f['products_freightquote_class'];
            }
            $zenxNmfc = trim((string)($f['zenx_freight_nmfc'] ?? ''));
            if ($zenxNmfc !== '') {
                $g['nmfc'] = $zenxNmfc;
            } elseif ((string)($f['products_freightquote_nmfc'] ?? '') !== '') {
                $g['nmfc'] = (string)$f['products_freightquote_nmfc'];
            }
            if ((float)($f['products_pallet_qty'] ?? 0) > 0) {
                $g['pallet_qty'] = (float)$f['products_pallet_qty'];
            }
            $g['protect_from_freezing'] = $g['protect_from_freezing']
                || (int)($f['zenx_protect_from_freezing'] ?? 0) === 1
                || (int)($f['products_protect_from_freezing'] ?? 0) === 1;
            // Free-shipping eligibility: flag 3 = never free; flooring never free.
            $freeFlag = (int)($f['product_is_always_free_shipping'] ?? 0);
            if ($freeFlag !== 3 && !$isFlooring && !$isMolding && $type === 'parcel') {
                $g['free_subtotal'] += $lineTotal;
                $g['free_longest'] = max($g['free_longest'], $length, $width, $height);
            }
            $g['items'][] = [
                'pid' => $pid, 'model' => (string)$f['products_model'],
                'units' => $units, 'unit_weight' => $unitWeight,
                'length' => $length, 'width' => $width, 'height' => $height,
                'tag' => $tag, 'flooring' => $isFlooring, 'molding' => $isMolding,
            ];
            $ownBox = (int)($f['product_ships_in_own_box'] ?? 0) === 1 || $unitWeight >= $maxWeight || $type === 'freight';
            for ($i = 0; $i < $units; $i++) {
                $unit = ['weight' => $unitWeight, 'length' => $length, 'width' => $width, 'height' => $height];
                if ($ownBox) {
                    $unit['weight'] += $tare;
                    $g['packages'][] = $unit;
                } else {
                    $g['loose'][] = $unit;
                }
            }
            unset($g);
        }

        // Pack loose items per group; promote heavy/oversize parcel groups
        // to freight when freight is enabled.
        foreach ($groups as $key => &$g) {
            $loose = $g['loose'];
            usort($loose, static fn($a, $b) => $b['weight'] <=> $a['weight']);
            $box = null;
            foreach ($loose as $unit) {
                if ($box === null || $box['weight'] + $unit['weight'] > $maxWeight) {
                    if ($box !== null) {
                        $box = $this->applyChosenBox($box);
                        $box['weight'] += $tare;
                        $g['packages'][] = $box;
                    }
                    $box = $unit;
                } else {
                    $box['weight'] += $unit['weight'];
                    $box['length'] = max($box['length'], $unit['length']);
                    $box['width'] = max($box['width'], $unit['width']);
                    $box['height'] = max($box['height'], $unit['height']);
                }
            }
            if ($box !== null) {
                $box = $this->applyChosenBox($box);
                $box['weight'] += $tare;
                $g['packages'][] = $box;
            }
            unset($g['loose']);
            if ($g['type'] === 'parcel' && $this->cfgBool('FREIGHT_ENABLED', true)) {
                $longest = 0.0;
                foreach ($g['packages'] as $p) {
                    $longest = max($longest, $p['length'], $p['width'], $p['height']);
                }
                if ($g['weight'] > 150 || $longest > 108) {
                    $g['type'] = 'freight';
                }
            }
            $g['flooring_cartons'] = $flooring['cartons'];
        }
        unset($g);
        return ['groups' => array_values($groups),
            'flooring_cartons' => $flooring['cartons'],
            'always_free_items' => $alwaysFree];
    }

    /** Legacy helper kept for the admin test page / older code. */
    public function buildPackages(): array
    {
        $built = $this->buildShipments();
        $packages = [];
        foreach ($built['groups'] as $g) {
            foreach ($g['packages'] as $p) {
                $packages[] = $p;
            }
        }
        return $packages;
    }

    /* ---------------- ShipStation v2 API ---------------- */

    private function v2Key(): string
    {
        $k = $this->cfg('V2_API_KEY');
        return $k !== '' ? $k : $this->cfg('API_KEY');
    }

    public function v2Request(string $method, string $path, ?array $payload = null)
    {
        // Fixed host; only internal v2 paths, never a caller-supplied URL.
        if (!in_array(strtoupper($method), ['GET', 'POST'], true)
            || !preg_match('#^/v2/[A-Za-z0-9/_-]+$#', $path)) {
            return null;
        }
        $ch = curl_init('https://api.shipstation.com' . $path);
        $headers = ['Content-Type: application/json', 'api-key: ' . $this->v2Key()];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        if ($payload !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        }
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        $this->debugLog("v2 $method $path HTTP $status", $body === false ? $error : $body);
        if ($body === false || $status < 200 || $status >= 300) {
            return null;
        }
        $decoded = json_decode((string)$body, true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Connected v2 carrier IDs, optionally limited to the carriers
     * the carrier rules allow for this shipment
     * (ups/fedex/usps). Pinned CARRIER_IDS are used as-is; service
     * filtering still applies to the returned rates.
     */
    public function discoverCarrierIds(array $onlyCarriers = []): array
    {
        if ($this->_carrierIds === null) {
            $pinned = array_filter(array_map('trim', explode(',', $this->cfg('CARRIER_IDS'))));
            if ($pinned !== []) {
                $this->_carrierIds = array_values($pinned);
            } else {
                $ids = [];
                $resp = $this->v2Request('GET', '/v2/carriers');
                foreach (($resp['carriers'] ?? []) as $carrier) {
                    if (!empty($carrier['disabled_by_billing_plan'])) {
                        continue;
                    }
                    if (isset($carrier['send_rates']) && $carrier['send_rates'] === false) {
                        continue;
                    }
                    if (!empty($carrier['carrier_id'])) {
                        $id = (string)$carrier['carrier_id'];
                        $ids[] = $id;
                        $code = strtolower((string)($carrier['carrier_code'] ?? $carrier['code'] ?? ''));
                        if ($code === '' && !empty($carrier['friendly_name'])) {
                            $name = strtolower((string)$carrier['friendly_name']);
                            $code = strpos($name, 'ups') !== false ? 'ups'
                                : (strpos($name, 'fedex') !== false ? 'fedex'
                                : ((strpos($name, 'usps') !== false || strpos($name, 'stamps') !== false) ? 'usps' : ''));
                        }
                        if ($code === 'stamps_com') {
                            $code = 'usps';
                        }
                        // ShipStation walleted carriers (fedex_walleted,
                        // ups_walleted) are the same carrier for rules.
                        $code = preg_replace('/_walleted$/', '', $code);
                        if ($code !== '') {
                            $this->_carrierCodes[$id] = $code;
                        }
                    }
                }
                $this->_carrierIds = $ids;
            }
        }
        // Carriers ticked in settings (prefilled UPS/FedEx/USPS) limit
        // which connected carriers are rated; carrier rules narrow further.
        $ticked = array_map(
            static fn($c) => $c === 'stamps_com' ? 'usps' : $c,
            $this->cfgList('CARRIERS', 'ups, fedex, stamps_com')
        );
        if ($ticked !== []) {
            $onlyCarriers = $onlyCarriers === []
                ? $ticked
                : array_values(array_intersect($onlyCarriers, $ticked));
            if ($onlyCarriers === [] && $this->_carrierCodes !== []) {
                return [];
            }
        }
        if ($onlyCarriers === [] || $this->_carrierCodes === []) {
            return $this->_carrierIds;
        }
        $filtered = [];
        foreach ($this->_carrierIds as $id) {
            $code = $this->_carrierCodes[$id] ?? '';
            if ($code === '' || in_array($code, $onlyCarriers, true)) {
                $filtered[] = $id;
            }
        }
        return $filtered;
    }

    public function discoverFreightProviderId(): string
    {
        if ($this->_freightProviderId !== null) {
            return $this->_freightProviderId;
        }
        $pinned = $this->cfg('FREIGHT_PROVIDER_ACCOUNT_ID');
        if ($pinned !== '') {
            return $this->_freightProviderId = $pinned;
        }
        $resp = $this->v2Request('GET', '/v2/freight/provider_accounts');
        $accounts = $resp['freight_provider_accounts'] ?? [];
        $first = $accounts[0]['freight_provider_account_id'] ?? '';
        return $this->_freightProviderId = (string)$first;
    }

    /**
     * USPS and freight rating need a destination city, but the cart
     * estimator is often used zip-only (city left blank) — both legs
     * then return no rates and a mixed parcel+freight cart shows
     * "rates unavailable". When the city is blank, resolve it (and a
     * missing state) from the ZIP via the free zippopotam.us lookup,
     * cached in the session. A city the customer typed is never
     * overridden; checkout addresses already carry one. Demo mode
     * makes no external call.
     */
    public function ensureDestCity(array $dest): array
    {
        if ((trim((string)($dest['city'] ?? '')) !== '' && trim((string)($dest['state'] ?? '')) !== '') || $this->cfgBool('DEMO_MODE')
            || !$this->cfgBool('ZIP_CITY_LOOKUP', false)) {
            return $dest;
        }
        $zip = substr(preg_replace('/[^0-9]/', '', (string)($dest['postcode'] ?? '')), 0, 5);
        $country = strtoupper((string)($dest['country'] ?? 'US'));
        if (strlen($zip) !== 5 || $country !== 'US') {
            return $dest;
        }
        $found = null;
        if (isset($_SESSION['ss_zip_city'][$zip]) && is_array($_SESSION['ss_zip_city'][$zip])) {
            $found = $_SESSION['ss_zip_city'][$zip];
        } else {
            $ch = curl_init('https://api.zippopotam.us/us/' . $zip);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 3,
                CURLOPT_CONNECTTIMEOUT => 2,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);
            $body = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            if ($body !== false && $status === 200) {
                $decoded = json_decode((string)$body, true);
                $place = $decoded['places'][0] ?? null;
                if (is_array($place) && trim((string)($place['place name'] ?? '')) !== '') {
                    $found = [
                        'city' => trim((string)$place['place name']),
                        'state' => strtoupper(trim((string)($place['state abbreviation'] ?? ''))),
                    ];
                }
            }
            if (isset($_SESSION) && is_array($_SESSION)) {
                $_SESSION['ss_zip_city'][$zip] = $found;
            }
        }
        if (is_array($found) && ($found['city'] ?? '') !== '') {
            $dest['city'] = $found['city'];
            if (($found['state'] ?? '') !== '') {
                $dest['state'] = $found['state'];
            }
            $this->debugLog('Resolved destination city from ZIP', $zip . ' -> ' . $dest['city'] . ', ' . ($dest['state'] ?? ''));
        }
        return $dest;
    }

    private function storePhone(): string
    {
        $phone = trim($this->cfg('ORIGIN_PHONE'));
        if ($phone === '' && defined('STORE_TELEPHONE_CUST_SERVICE')) {
            $phone = trim((string)STORE_TELEPHONE_CUST_SERVICE);
        }
        return $phone;
    }

    private function addressPayload(array $addr, bool $residential, string $fallbackName): array
    {
        return [
            'name' => ($addr['name'] ?? '') !== '' ? $addr['name'] : $fallbackName,
            'company_name' => ($addr['name'] ?? '') !== '' ? $addr['name'] : $fallbackName,
            'phone' => $this->storePhone(),
            'address_line1' => ($addr['address'] ?? '') !== '' ? $addr['address'] : 'Warehouse',
            'city_locality' => $addr['city'] ?? '',
            'state_province' => $addr['state'] ?? '',
            'postal_code' => $addr['postcode'] ?? '',
            'country_code' => $addr['country'] ?? 'US',
            'address_residential_indicator' => $residential ? 'yes' : 'no',
        ];
    }

    /** Rate one parcel group. Returns [code => [name,cost,days]] or null. */
    public function quoteParcelGroup(array $group, array $dest)
    {
        $dest = $this->ensureDestCity($dest);
        $rules = $group['carrier_rules'] ?? $this->carrierRules($group, $dest);
        if ($rules !== null && !array_intersect($rules['carriers'], ['ups', 'fedex', 'usps'])) {
            return []; // Carrier rules allow no parcel carrier here
        }
        if ($this->cfgBool('DEMO_MODE')) {
            return $this->filterRatesByRules($this->demoParcelRates($group, $dest), $rules);
        }
        if ($this->cfg('API_VERSION', 'v2') === 'classic') {
            $classic = $this->classicParcelGroup($group, $dest, $rules);
            return $classic === null ? null : $this->filterRatesByRules($classic, $rules);
        }
        $carrierIds = $this->discoverCarrierIds($rules['carriers'] ?? []);
        if ($carrierIds === []) {
            return null;
        }
        $packages = [];
        foreach ($group['packages'] as $p) {
            $pkg = ['weight' => ['value' => round($p['weight'], 2), 'unit' => 'pound']];
            if ($p['length'] > 0 && $p['width'] > 0 && $p['height'] > 0) {
                $pkg['dimensions'] = [
                    'unit' => 'inch',
                    'length' => $p['length'], 'width' => $p['width'], 'height' => $p['height'],
                ];
            }
            $packages[] = $pkg;
        }
        $shipment = [
            'validate_address' => 'no_validation',
            'ship_to' => $this->addressPayload($dest, $dest['residential'], 'Customer'),
            'confirmation' => $this->cfg('CONFIRMATION', 'none'),
            'packages' => $packages,
        ];
        if (!empty($group['origin']['warehouse_id'])) {
            $shipment['warehouse_id'] = $group['origin']['warehouse_id'];
        } else {
            $shipment['ship_from'] = $this->addressPayload($group['origin'], false, $group['label']);
        }
        $rateOptions = ['carrier_ids' => $carrierIds];
        $allow = $this->serviceAllowlist();
        if ($rules !== null) {
            $allow = $allow === [] ? $rules['services'] : array_values(array_intersect($allow, $rules['services']));
        }
        if ($allow !== []) {
            $rateOptions['service_codes'] = array_values($allow);
        }
        $resp = $this->v2Request('POST', '/v2/rates', [
            'rate_options' => $rateOptions,
            'shipment' => $shipment,
        ]);
        $rows = $resp['rate_response']['rates'] ?? null;
        if (!is_array($rows)) {
            return null;
        }
        $rates = [];
        foreach ($rows as $row) {
            if (empty($row['service_code'])) {
                continue;
            }
            $cost = 0.0;
            foreach (['shipping_amount', 'insurance_amount', 'confirmation_amount', 'other_amount'] as $k) {
                $cost += (float)($row[$k]['amount'] ?? 0);
            }
            if ($cost <= 0) {
                continue;
            }
            $code = (string)$row['service_code'];
            if (!isset($rates[$code]) || $cost < $rates[$code]['cost']) {
                $rates[$code] = [
                    'name' => (string)($row['service_type'] ?? $code),
                    'cost' => round($cost, 2),
                    'days' => isset($row['delivery_days']) ? (int)$row['delivery_days'] : null,
                    'eta_date' => (string)($row['estimated_delivery_date'] ?? ''),
                    'carrier' => (string)($row['carrier_code'] ?? ''),
                ];
            }
        }
        return $this->filterRatesByRules($rates, $rules);
    }

    /**
     * Pallet handling unit(s) for a freight group: every carton in the
     * group rides on pallet(s) — 17 flooring cartons are 1 pallet, not
     * 17 packages. One pallet unless the product's pallet quantity or
     * 2,000 lb per pallet says otherwise. The freight quote and the
     * on-screen summary both use this, so they always agree.
     * Returns ['pallets' => int, 'length' => 48, 'width' => 40, 'height' => float].
     */
    public function freightPalletInfo(array $group): array
    {
        $totalWeight = max(1.0, (float)($group['weight'] ?? 0));
        $pallets = 1;
        if (!empty($group['pallet_qty']) && $group['pallet_qty'] > 0) {
            $pallets = max(1, (int)ceil(($group['units'] ?? 1) / $group['pallet_qty']));
        } elseif ($totalWeight > 2000) {
            $pallets = (int)ceil($totalWeight / 2000);
        }
        $packages = $group['packages'] ?? [];
        $height = 36.0;
        foreach ($packages as $p) {
            $height = max($height, min(72.0, (float)$p['height'] * max(1, (int)ceil(count($packages) / 4))));
        }
        return ['pallets' => $pallets, 'length' => 48, 'width' => 40, 'height' => $height];
    }

    /**
     * On-screen shipment summary: freight shows pallet(s) with pallet
     * dimensions, parcel shows package count with box dimensions.
     */
    public function shipmentSummary(array $group, string $code = ''): string
    {
        $fmt = static fn($v) => rtrim(rtrim(number_format((float)$v, 1), '0'), '.');
        if (($group['type'] ?? '') === 'freight' || str_starts_with($code, 'freight_')) {
            $info = $this->freightPalletInfo($group);
            return $info['pallets'] . ' Pallet' . ($info['pallets'] === 1 ? '' : 's')
                . ' ' . $fmt($info['length']) . 'x' . $fmt($info['width']) . 'x' . $fmt($info['height']);
        }
        $packages = $group['packages'] ?? [];
        if ($packages === []) {
            return '';
        }
        $first = $packages[0];
        $dims = ($first['length'] ?? 0) > 0
            ? $fmt($first['length']) . 'x' . $fmt($first['width']) . 'x' . $fmt($first['height'])
            : '';
        return count($packages) . ' Package' . (count($packages) === 1 ? '' : 's')
            . ($dims !== '' ? ' ' . $dims : '');
    }


    /* ---------------- terminal pickup address + phone ---------------- */

    /**
     * Google Places key for terminal lookup, from the module
     * settings (Google Places API Key). Blank = terminal lookup is
     * off and no call is made to Google. Never logged.
     */
    private function placesApiKey(): string
    {
        if ($this->_placesKey !== null) {
            return $this->_placesKey;
        }
        // Settings field; a migrated key lands in the same setting.
        $this->_placesKey = $this->cfg('MAPS_KEY');
        return $this->_placesKey;
    }

    /** Parse one Places API place row; null when it has no street address. */
    private function parseTerminalPlace(array $place): ?array
    {
        if (empty($place['formattedAddress'])) {
            return null;
        }
        $parts = array_map('trim', explode(',', (string)$place['formattedAddress']));
        if (count($parts) < 2 || $parts[0] === '') {
            return null;
        }
        $out = ['street' => $parts[0], 'city' => $parts[1] ?? '', 'state' => '', 'zip' => '',
            'id' => (string)($place['id'] ?? ''),
            'name' => (string)($place['displayName']['text'] ?? ''),
            'phone' => (string)($place['nationalPhoneNumber']
                ?? ($place['internationalPhoneNumber'] ?? ''))];
        if (isset($parts[2]) && preg_match('/^([A-Za-z]{2})\s+(\d{5})/', $parts[2], $m)) {
            $out['state'] = strtoupper($m[1]);
            $out['zip'] = $m[2];
        }
        return $out;
    }

    /**
     * One Google Places API (New) text search; up to 5 candidates
     * (empty array on any failure). Checking only the first hit
     * accepted look-alike businesses (e.g. "AAA Freight Inc" for
     * AAA Cooper, with no phone) ahead of the real terminal.
     */
    private function lookupTerminalPlaces(string $query): array
    {
        $apiKey = $this->placesApiKey();
        if ($apiKey === '' || trim($query) === '') {
            return [];
        }
        $ch = curl_init('https://places.googleapis.com/v1/places:searchText');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['textQuery' => $query, 'regionCode' => 'US']),
            CURLOPT_TIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'X-Goog-Api-Key: ' . $apiKey,
                'X-Goog-FieldMask: places.id,places.displayName,places.formattedAddress,places.nationalPhoneNumber,places.internationalPhoneNumber',
            ],
        ]);
        $res = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($res === false || $http !== 200) {
            return [];
        }
        $data = json_decode((string)$res, true);
        $out = [];
        foreach (array_slice($data['places'] ?? [], 0, 5) as $place) {
            $parsed = $this->parseTerminalPlace(is_array($place) ? $place : []);
            if ($parsed !== null) {
                $out[] = $parsed;
            }
        }
        return $out;
    }

    /** Place Details phone fallback when a search hit carries none. */
    private function lookupTerminalPhone(string $placeId): string
    {
        $apiKey = $this->placesApiKey();
        if ($apiKey === '' || $placeId === '') {
            return '';
        }
        $ch = curl_init('https://places.googleapis.com/v1/places/' . urlencode($placeId));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => [
                'X-Goog-Api-Key: ' . $apiKey,
                'X-Goog-FieldMask: nationalPhoneNumber,internationalPhoneNumber',
            ],
        ]);
        $res = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($res === false || $http !== 200) {
            return '';
        }
        $data = json_decode((string)$res, true);
        return (string)($data['nationalPhoneNumber']
            ?? ($data['internationalPhoneNumber'] ?? ''));
    }

    /**
     * Carrier terminal closest to the customer: name, street address
     * and phone, validated to actually belong to that carrier (a
     * wrong address is worse than none). Session-cached per carrier +
     * destination ZIP. Returns null when nothing trustworthy is found.
     */
    public function resolveTerminal(string $carrierName, array $dest): ?array
    {
        $carrierName = trim(preg_replace('/\s+/', ' ', str_replace(['—', '(Demo)'], ' ', $carrierName)));
        if ($carrierName === '') {
            return null;
        }
        // v2: v1 session entries may hold a look-alike business with
        // no phone (first-hit matching) — never reuse them.
        $cacheKey = 'v2|' . strtolower($carrierName) . '|' . ($dest['postcode'] ?? '');
        if (array_key_exists($cacheKey, $this->_terminalCache)) {
            return $this->_terminalCache[$cacheKey];
        }
        if (isset($_SESSION['jns_terminal_cache'][$cacheKey])) {
            return $this->_terminalCache[$cacheKey] = $_SESSION['jns_terminal_cache'][$cacheKey] ?: null;
        }
        $core = trim(preg_replace('/\s+/', ' ', preg_replace('/[^A-Za-z0-9 ]/', ' ', $carrierName)));
        // Significant carrier tokens: the place name must contain the
        // first two (e.g. "aaa cooper"), not just the first ("aaa"
        // also matches AAA Freight / AAA insurance). Generic service
        // words don't count (FedEx Freight -> "fedex").
        $generic = ['freight', 'logistics', 'transportation', 'lines', 'line',
            'express', 'standard', 'economy', 'priority', 'service', 'services'];
        $tokens = array_values(array_filter(
            explode(' ', strtolower($core)),
            static fn($t) => $t !== '' && !in_array($t, $generic, true)
        ));
        if ($tokens === []) {
            $tokens = [strtolower(strtok($core, ' ') ?: '')];
        }
        $nameNeedle = implode(' ', array_slice($tokens, 0, 2));
        $near = trim(($dest['city'] ?? '') . ' ' . ($dest['state'] ?? '') . ' ' . ($dest['postcode'] ?? ''));
        $queries = array_unique(array_filter([
            trim($core . ' terminal ' . $near),
            trim($carrierName . ' freight terminal near ' . $near),
            trim($carrierName . ' service center near ' . trim(($dest['city'] ?? '') . ' ' . ($dest['state'] ?? ''))),
            trim($carrierName . ' terminal ' . ($dest['state'] ?? '')),
        ]));
        $destState = strtoupper(trim((string)($dest['state'] ?? '')));
        $place = null;      // best: in-state, validated, with phone
        $fallback = null;   // validated but out-of-state and/or no phone
        foreach ($queries as $query) {
            foreach ($this->lookupTerminalPlaces($query) as $candidate) {
                $placeName = trim(preg_replace('/\s+/', ' ',
                    preg_replace('/[^a-z0-9 ]/', ' ', strtolower((string)($candidate['name'] ?? '')))));
                if ($nameNeedle !== '' && !str_contains($placeName, $nameNeedle)) {
                    continue; // unrelated / look-alike business
                }
                if (preg_match('/shipsite|onsite|drop box|office|store|authorized|insurance|member services/', $placeName)) {
                    continue; // parcel counter, not an LTL freight terminal
                }
                if ($candidate['phone'] === '' && $candidate['id'] !== '') {
                    $candidate['phone'] = $this->lookupTerminalPhone($candidate['id']);
                }
                $inState = $destState === '' || $candidate['state'] === ''
                    || $candidate['state'] === $destState;
                if ($inState && $candidate['phone'] !== '') {
                    $place = $candidate;
                    break 2;
                }
                // Keep searching for an in-state terminal with a
                // phone; remember the first validated hit meanwhile.
                $fallback ??= $candidate;
            }
        }
        $place ??= $fallback;
        $terminal = null;
        if ($place !== null) {
            $address = $place['street']
                . ($place['city'] !== '' ? ', ' . $place['city'] : '')
                . ($place['state'] !== '' ? ', ' . $place['state'] : '')
                . ($place['zip'] !== '' ? ' ' . $place['zip'] : '');
            $terminal = [
                'name' => $place['name'] !== '' ? $place['name'] : $carrierName . ' Terminal',
                'address' => $address,
                'phone' => $place['phone'],
            ];
        }
        $this->_terminalCache[$cacheKey] = $terminal;
        if (isset($_SESSION)) {
            $_SESSION['jns_terminal_cache'][$cacheKey] = $terminal ?? [];
        }
        return $terminal;
    }

    /** Terminal details straight from a freight quote row, if present. */
    private function terminalFromQuote(array $q): ?array
    {
        foreach (['destination_terminal', 'destinationTerminal', 'terminal',
                  'hold_at_terminal', 'pickup_terminal', 'destination'] as $key) {
            $node = $q[$key] ?? null;
            if (!is_array($node)) {
                continue;
            }
            $street = (string)($node['address_line1'] ?? $node['addressLines'] ?? $node['address'] ?? $node['street'] ?? '');
            if ($street === '') {
                continue;
            }
            $city = (string)($node['city_locality'] ?? $node['city'] ?? '');
            $state = (string)($node['state_province'] ?? $node['stateProvinceCode'] ?? $node['state'] ?? '');
            $zip = (string)($node['postal_code'] ?? $node['postalCode'] ?? $node['zip'] ?? '');
            return [
                'name' => (string)($node['name'] ?? $node['locationName'] ?? $node['company_name'] ?? ''),
                'address' => trim($street . ($city !== '' ? ', ' . $city : '')
                    . ($state !== '' ? ', ' . $state : '') . ($zip !== '' ? ' ' . $zip : '')),
                'phone' => (string)($node['phone'] ?? $node['phone_number'] ?? ''),
            ];
        }
        return null;
    }

    /**
     * On Terminal Pickup, attach each shown carrier's terminal name,
     * street address and phone to its rate (cheapest MAX_METHODS
     * carriers; session-cached). Demo rates get the real terminal too
     * so the pickup card can be checked before going live.
     */
    private function attachTerminalInfo(array $rates, array $dest, int $freightLoc): array
    {
        if ($freightLoc !== 4 || !$this->cfgBool('SHOW_TERMINAL_ADDRESS', true)) {
            return $rates;
        }
        $sorted = $rates;
        uasort($sorted, static fn($a, $b) => ($a['cost'] ?? PHP_FLOAT_MAX) <=> ($b['cost'] ?? PHP_FLOAT_MAX));
        $max = max(1, (int)$this->cfg('MAX_METHODS', '6'));
        $done = 0;
        foreach (array_keys($sorted) as $code) {
            if ($done >= $max) {
                break;
            }
            $done++;
            if (!empty($rates[$code]['terminal_address'])
                && !empty($rates[$code]['terminal_phone'])) {
                continue;
            }
            $carrierName = (string)($rates[$code]['carrier_name'] ?? '');
            if ($carrierName === '') {
                $carrierName = trim(str_replace(['Freight —', 'Freight -'], '', (string)($rates[$code]['name'] ?? '')));
            }
            $terminal = $this->resolveTerminal($carrierName, $dest);
            if ($terminal !== null) {
                // Quote-supplied terminal wins for the address; the
                // lookup only fills in a missing phone.
                if (empty($rates[$code]['terminal_address'])) {
                    $rates[$code]['terminal_name'] = $terminal['name'];
                    $rates[$code]['terminal_address'] = $terminal['address'];
                }
                if (empty($rates[$code]['terminal_phone'])) {
                    $rates[$code]['terminal_phone'] = $terminal['phone'];
                }
            }
        }
        return $rates;
    }

    /** Rate one freight group via v2 freight quotes. */
    /**
     * Freeze protection (Protect From Freezing) applies only to
     * flagged freezable products, in the configured winter season
     * (default Oct 1-Apr 30, carrier PFF season), shipping to a
     * configured cold-weather state. It is a shipper-requested
     * LTL accessorial, never automatic by temperature.
     */
    public function freezeProtectionApplies(array $group, array $dest): bool
    {
        if (empty($group['protect_from_freezing'])
            || !$this->cfgBool('FREIGHT_FREEZE_PROTECTION', true)) {
            return false;
        }
        $parse = static function (string $v, string $fallback): string {
            $v = trim($v);
            return preg_match('/^(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])$/', $v) ? $v : $fallback;
        };
        $start = $parse($this->cfg('FREIGHT_FREEZE_SEASON_START', '10-01'), '10-01');
        $end = $parse($this->cfg('FREIGHT_FREEZE_SEASON_END', '04-30'), '04-30');
        $today = date('m-d');
        $inSeason = $start <= $end
            ? ($today >= $start && $today <= $end)
            : ($today >= $start || $today <= $end);
        if (!$inSeason) {
            return false;
        }
        $state = strtoupper(trim((string)($dest['state'] ?? '')));
        if (strlen($state) !== 2) {
            return false;
        }
        $cold = array_filter(array_map('trim', explode(',', strtoupper(
            $this->cfg('FREIGHT_FREEZE_STATES',
                'AK,CO,CT,DC,IA,ID,IL,IN,KS,KY,MA,MD,ME,MI,MN,MO,MT,ND,NE,NH,NJ,NM,NV,NY,OH,OR,PA,RI,SD,UT,VA,VT,WA,WI,WV,WY')))));
        return in_array($state, $cold, true);
    }

    public function quoteFreightGroup(array $group, array $dest)
    {
        if (!$this->cfgBool('FREIGHT_ENABLED', true)) {
            return null;
        }
        $dest = $this->ensureDestCity($dest);
        $rules = $group['carrier_rules'] ?? $this->carrierRules($group, $dest);
        $flooringFreight = !empty($group['has_flooring']) && (int)($group['flooring_cartons'] ?? 0) > 3;
        if ($rules !== null && !in_array('freightquote', $rules['carriers'], true) && !$flooringFreight) {
            return []; // Carrier rules allow no freight carrier here
        }
        $freezeProtection = $this->freezeProtectionApplies($group, $dest);
        if ($this->cfgBool('DEMO_MODE')) {
            $demo = $this->demoFreightRates($group, $dest);
            foreach ($demo as &$demoRate) {
                $demoRate['freeze_protection'] = $freezeProtection;
            }
            unset($demoRate);
            return $demo;
        }
        [$freightLoc, $freightInside] = $this->freightDeliveryChoice($dest);
        $providerId = $this->discoverFreightProviderId();
        if ($providerId === '') {
            return null;
        }
        $totalWeight = max(1.0, (float)$group['weight']);
        // All cartons in the group ride on pallet(s): 1 pallet unless
        // pallet quantity / weight forces more (see freightPalletInfo).
        $palletInfo = $this->freightPalletInfo($group);
        $pallets = $palletInfo['pallets'];
        $height = $palletInfo['height'];
        $class = $this->snapFreightClass((string)($group['freight_class'] ?? ''));
        $commodity = [
            'description' => $group['label'] . ' flooring / building materials',
            'quantity' => max(1, (int)ceil($group['units'] / $pallets)),
            'weight' => round($totalWeight / $pallets, 2),
            'weight_unit' => 'pound',
            'packaging_type' => 'carton',
            'freight_class' => $class,
        ];
        if (!empty($group['nmfc'])) {
            $commodity['nmfc_code'] = (string)$group['nmfc'];
        }
        $payload = [
            'freight_provider_account_id' => $providerId,
            'ship_from' => [
                'company_name' => $group['origin']['name'] ?: $group['label'],
                'address_line1' => $group['origin']['address'] ?: 'Warehouse',
                'city_locality' => $group['origin']['city'],
                'state_province' => $group['origin']['state'],
                'postal_code' => $group['origin']['postcode'],
                'country_code' => 'US',
                'location_type' => 'commercial',
            ],
            'ship_to' => [
                'city_locality' => $dest['city'] ?? '',
                'state_province' => $dest['state'] ?? '',
                'postal_code' => $dest['postcode'],
                'country_code' => $dest['country'] ?? 'US',
                'location_type' => [0 => 'residential', 1 => 'commercial',
                    2 => 'commercial', 3 => 'construction',
                    4 => 'carrier_terminal'][$freightLoc],
            ],
            'handling_units' => [[
                'type' => 'pallet',
                'quantity' => $pallets,
                'length' => $palletInfo['length'], 'width' => $palletInfo['width'], 'height' => $height,
                'dimension_unit' => 'inch',
                'stackable' => false,
                'commodities' => [$commodity],
            ]],
            // Accessorial mapping: liftgate except Commercial-with-Dock
            // and Terminal Pickup; Terminal = hold at carrier terminal.
            'accessorials' => [
                'liftgate_delivery' => $freightLoc !== 2 && $freightLoc !== 4
                    && $this->cfgBool('FREIGHT_LIFTGATE', true),
                'notify_before_delivery' => $this->cfgBool('FREIGHT_NOTIFY', true),
                'residential_delivery' => $freightLoc === 0,
                'construction_site_delivery' => $freightLoc === 3,
                'hold_at_terminal' => $freightLoc === 4,
                'inside_delivery' => $freightInside,
                'protection_from_cold' => $freezeProtection,
            ],
        ];
        $resp = $this->v2Request('POST', '/v2/freight/quotes', $payload);
        $quotes = $resp['quotes'] ?? null;
        if (!is_array($quotes)) {
            return null;
        }
        $rates = [];
        foreach ($quotes as $q) {
            $cost = (float)($q['total_charges'] ?? 0);
            if ($cost <= 0) {
                continue;
            }
            $carrier = (string)($q['carrier_name'] ?? 'Freight');
            $code = 'freight_' . strtolower(preg_replace('/[^a-z0-9]+/i', '_', $carrier . '_' . ($q['service_name'] ?? '')));
            $terminal = $freightLoc === 4 ? $this->terminalFromQuote($q) : null;
            $rates[$code] = [
                'name' => 'Freight — ' . $carrier . (!empty($q['service_name']) ? ' ' . $q['service_name'] : ''),
                'carrier_name' => $carrier,
                'terminal_name' => $terminal['name'] ?? '',
                'terminal_address' => $terminal['address'] ?? '',
                'terminal_phone' => $terminal['phone'] ?? '',
                'cost' => round($cost, 2),
                'days' => isset($q['transit_days']) ? (int)$q['transit_days'] : null,
                'eta_date' => (string)($q['estimated_delivery_date'] ?? $q['delivery_date'] ?? ''),
                'carrier' => (string)($q['carrier_scac'] ?? ''),
                'freight_location' => $freightLoc,
                'freight_inside' => $freightInside,
                'freeze_protection' => $freezeProtection,
            ];
        }
        return $this->attachTerminalInfo($rates, $dest, $freightLoc);
    }

    private function snapFreightClass(string $class): string
    {
        $valid = ['50','55','60','65','70','77.5','85','92.5','100','110','125','150','175','200','250','300','400','500'];
        $class = trim($class);
        if (in_array($class, $valid, true)) {
            return $class;
        }
        $default = $this->cfg('FREIGHT_DEFAULT_CLASS', '50');
        return in_array($default, $valid, true) ? $default : '50';
    }

    /* ---------------- classic API fallback ---------------- */

    public function getRates(string $carrierCode, array $package, array $dest)
    {
        if (!in_array($carrierCode, ['ups', 'fedex', 'stamps_com', 'usps'], true)) {
            return null;
        }
        if ($this->cfgBool('DEMO_MODE')) {
            $group = ['packages' => [$package], 'weight' => $package['weight'], 'label' => 'Store',
                      'origin' => $this->storeOrigin(), 'type' => 'parcel'];
            $all = $this->demoParcelRates($group, $dest);
            $prefix = ['ups' => 'ups_', 'fedex' => 'fedex_', 'stamps_com' => 'usps_'][$carrierCode] ?? '';
            return array_filter($all, static fn($k) => str_starts_with($k, $prefix), ARRAY_FILTER_USE_KEY);
        }
        $payload = [
            'carrierCode' => $carrierCode,
            'serviceCode' => null,
            'packageCode' => null,
            'fromPostalCode' => $this->cfg('ORIGIN_POSTCODE'),
            'fromCity' => $this->cfg('ORIGIN_CITY') ?: null,
            'fromState' => $this->cfg('ORIGIN_STATE') ?: null,
            'toState' => $dest['state'] ?: null,
            'toCountry' => $dest['country'] ?: 'US',
            'toPostalCode' => $dest['postcode'],
            'toCity' => $dest['city'] ?: null,
            'weight' => ['value' => round($package['weight'] * 16, 2), 'units' => 'ounces'],
            'confirmation' => $this->cfg('CONFIRMATION', 'none'),
            'residential' => $dest['residential'],
        ];
        if ($package['length'] > 0 && $package['width'] > 0 && $package['height'] > 0) {
            $payload['dimensions'] = [
                'units' => 'inches',
                'length' => $package['length'], 'width' => $package['width'], 'height' => $package['height'],
            ];
        }
        $ch = curl_init('https://ssapi.shipstation.com/shipments/getrates');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_USERPWD => $this->cfg('API_KEY') . ':' . $this->cfg('API_SECRET'),
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $this->debugLog("classic getrates $carrierCode HTTP $status", (string)$body);
        if ($body === false || $status < 200 || $status >= 300) {
            return null;
        }
        $rows = json_decode((string)$body, true);
        if (!is_array($rows)) {
            return null;
        }
        $rates = [];
        foreach ($rows as $row) {
            if (empty($row['serviceCode'])) {
                continue;
            }
            $rates[(string)$row['serviceCode']] = [
                'name' => (string)($row['serviceName'] ?? $row['serviceCode']),
                'cost' => (float)($row['shipmentCost'] ?? 0) + (float)($row['otherCost'] ?? 0),
                'days' => null, 'carrier' => $carrierCode,
            ];
        }
        return $rates;
    }

    private function classicParcelGroup(array $group, array $dest, ?array $rules = null)
    {
        $carriers = array_diff($this->cfgList('CARRIERS', 'ups, fedex, stamps_com'), ['--none--']);
        if ($rules !== null) {
            $carriers = array_filter($carriers, static function ($carrier) use ($rules) {
                $code = $carrier === 'stamps_com' ? 'usps' : $carrier;
                return in_array($code, $rules['carriers'], true);
            });
        }
        $totals = [];
        foreach ($carriers as $carrier) {
            $perService = [];
            foreach ($group['packages'] as $package) {
                $rates = $this->getRates($carrier, $package, $dest);
                if ($rates === null) {
                    $perService = [];
                    break;
                }
                foreach ($rates as $code => $rate) {
                    if (!isset($perService[$code])) {
                        $perService[$code] = ['name' => $rate['name'], 'cost' => 0.0, 'packages' => 0, 'days' => null, 'carrier' => $carrier];
                    }
                    $perService[$code]['cost'] += $rate['cost'];
                    $perService[$code]['packages']++;
                }
            }
            foreach ($perService as $code => $rate) {
                if ($rate['packages'] === count($group['packages'])) {
                    unset($rate['packages']);
                    $totals[$code] = $rate;
                }
            }
        }
        return $totals === [] ? null : $totals;
    }

    /* ---------------- demo rates ---------------- */

    private function demoParcelRates(array $group, array $dest): array
    {
        $far = !str_starts_with((string)$dest['postcode'], '3');
        $zone = $far ? 1.6 : 1.0;
        $catalog = [
            'ups_ground_saver' => ['UPS Ground Saver (Demo)', 4.00, 0.35, 5],
            'ups_ground' => ['UPS Ground (Demo)', 5.60, 0.45, 3],
            'fedex_ground' => ['FedEx Ground (Demo)', 6.00, 0.50, 3],
            'fedex_home_delivery' => ['FedEx Home Delivery (Demo)', 6.20, 0.52, 3],
            'usps_ground_advantage' => ['USPS Ground Advantage (Demo)', 3.90, 0.38, 4],
            'usps_priority_mail' => ['USPS Priority Mail (Demo)', 5.40, 0.55, 3],
            'ups_2nd_day_air' => ['UPS 2nd Day Air (Demo)', 16.00, 1.20, 2],
        ];
        $rates = [];
        foreach ($catalog as $code => [$name, $base, $perLb, $days]) {
            $cost = 0.0;
            foreach ($group['packages'] as $p) {
                $cost += ($base + $perLb * max(1.0, (float)$p['weight'])) * $zone;
            }
            $rates[$code] = ['name' => $name, 'cost' => round($cost, 2), 'days' => $days, 'carrier' => explode('_', $code)[0]];
        }
        return $rates;
    }

    private function demoFreightRates(array $group, array $dest): array
    {
        [$freightLoc, $freightInside] = $this->freightDeliveryChoice($dest);
        $far = !str_starts_with((string)$dest['postcode'], '3');
        $zone = $far ? 1.45 : 1.0;
        $lb = max(1.0, (float)$group['weight']);
        return $this->attachTerminalInfo([
            'freight_aaa_cooper' => [
                'name' => 'Freight — AAA Cooper (Demo)', 'carrier_name' => 'AAA Cooper',
                'cost' => round((185 + 0.52 * $lb) * $zone, 2), 'days' => 3, 'carrier' => 'AACT',
                'freight_location' => $freightLoc, 'freight_inside' => $freightInside,
            ],
            'freight_fedex_freight' => [
                'name' => 'Freight — FedEx Freight Economy (Demo)', 'carrier_name' => 'FedEx Freight',
                'cost' => round((215 + 0.58 * $lb) * $zone, 2), 'days' => 4, 'carrier' => 'FXFE',
                'freight_location' => $freightLoc, 'freight_inside' => $freightInside,
            ],
        ], $dest, $freightLoc);
    }

    /* ---------------- processing days + delivery date (zenX Shipping style) ---------------- */

    /** Carrier key used for processing-day lookups: ups/fedex/usps/freightquote. */
    public function carrierKeyForRate(string $code, array $rate, array $group): string
    {
        if (($group['type'] ?? '') === 'freight' || str_starts_with($code, 'freight_')) {
            return 'freightquote';
        }
        foreach (['ups', 'fedex', 'usps'] as $carrier) {
            if (str_starts_with(strtolower($code), $carrier . '_')
                || str_starts_with(strtolower((string)($rate['carrier'] ?? '')), $carrier)) {
                return $carrier;
            }
        }
        return strtolower(explode('_', $code)[0]);
    }

    /**
     * Warehouse processing days for one shipment leg, like the
     * shipping-days-delay set per configured shipping method.
     * Precedence: PROCESSING_DAYS_MAP (per Shipping tag / vendor /
     * label, optionally "Tag:carrier") > the zenX Shipping
     * method's delay for this carrier > PROCESSING_DAYS setting
     * (blank = 1). Set PROCESSING_DAYS to force one value everywhere
     * only when no map/configured value applies.
     */
    public function processingDays(array $group, string $carrierKey): int
    {
        $map = json_decode($this->cfg('PROCESSING_DAYS_MAP'), true);
        if (is_array($map)) {
            $keys = [];
            foreach (array_keys($group['tags'] ?? []) as $tag) {
                $keys[] = $tag . ':' . $carrierKey;
                $keys[] = (string)$tag;
            }
            foreach ([$group['vendor'] ?? '', $group['label'] ?? ''] as $name) {
                if ((string)$name !== '') {
                    $keys[] = $name . ':' . $carrierKey;
                    $keys[] = (string)$name;
                }
            }
            $keys[] = $carrierKey;
            $keys[] = 'default';
            foreach ($keys as $key) {
                if (isset($map[$key]) && is_numeric($map[$key])) {
                    return max(0, (int)$map[$key]);
                }
            }
        }
        if ($this->zenxTablesExist()
            && in_array($carrierKey, ['ups', 'fedex', 'usps', 'freightquote'], true)) {
            global $db;
            $esc = fn($v) => $this->esc($v);
            $names = array_merge(array_keys($group['tags'] ?? []),
                [(string)($group['vendor'] ?? ''), (string)($group['label'] ?? '')]);
            foreach (array_filter($names) as $name) {
                try {
                    $row = $db->Execute(
                        "SELECT days FROM " . $this->zenxTable('processing') . " WHERE tag = '" . $esc($name) . "'" .
                        " AND carrier IN ('" . $esc($carrierKey) . "', '')" .
                        " ORDER BY carrier DESC LIMIT 1"
                    );
                    if (!$row->EOF) {
                        return max(0, (int)$row->fields['days']);
                    }
                } catch (Throwable $e) {
                    break;
                }
            }
        }
        $adv = $group['carrier_rules']['processing_days'][$carrierKey] ?? null;
        if ($adv !== null) {
            return max(0, (int)$adv);
        }
        $setting = $this->cfg('PROCESSING_DAYS');
        return $setting === '' ? 1 : max(0, (int)$setting);
    }

    /** Add business days (skip Sat/Sun; USPS skips Sunday only, in zenX style). */
    public function addTransitDays(int $timestamp, int $days, string $carrierKey): int
    {
        $added = 0;
        while ($added < $days) {
            $timestamp = strtotime('+1 day', $timestamp);
            $dow = (int)date('N', $timestamp);
            if ($carrierKey === 'usps' ? $dow < 7 : $dow < 6) {
                $added++;
            }
        }
        return $timestamp;
    }

    /**
     * Delivery-by date for a rate: ShipStation's estimated date (or
     * transit days, with zenX Shipping's fallbacks when the API
     * gives none) plus the warehouse processing days.
     * Returns [formatted date, processing days].
     */
    public function deliveryBy(array $group, string $code, array $rate): array
    {
        $carrierKey = $this->carrierKeyForRate($code, $rate, $group);
        $processing = $this->processingDays($group, $carrierKey);
        $eta = trim((string)($rate['eta_date'] ?? ''));
        if ($eta !== '' && ($ts = strtotime($eta)) !== false && $ts > time() - 86400) {
            // Carrier date assumes it ships today; processing pushes it out.
            $ts = $this->addTransitDays($ts, $processing, $carrierKey);
            return [date('l, F j, Y', $ts), $processing];
        }
        $days = isset($rate['days']) && $rate['days'] !== null ? (int)$rate['days'] : 0;
        if ($days <= 0) {
            $days = match (true) {
                str_contains($code, 'priority_mail') && !str_contains($code, 'express') => 2,
                str_contains($code, '2nd_day'), str_contains($code, '2_day') => 2,
                str_contains($code, 'next_day'), str_contains($code, 'overnight') => 1,
                default => 3,
            };
        }
        $ts = $this->addTransitDays(time(), $processing + $days, $carrierKey);
        return [date('l, F j, Y', $ts), $processing];
    }

    /**
     * Vendor pickup ready date: warehouse processing days only, no
     * transit. Returns [formatted date, processing days].
     */
    public function pickupReadyBy(array $group): array
    {
        $processing = $this->processingDays($group, 'freightquote');
        $ts = $this->addTransitDays(time(), $processing, 'freightquote');
        return [date('l, F j, Y', $ts), $processing];
    }

    /**
     * Checkout-safe method id. Zen Cart checkout splits the posted
     * "module_method" choice at the first underscore, so neither
     * the module code (zenxshipping) nor any method id may contain
     * an underscore. Internal ShipStation service codes keep their
     * underscores; only the id handed to checkout is flattened.
     */
    public static function methodId(string $code): string
    {
        $id = strtolower(preg_replace('/[^a-z0-9]+/i', '', $code));
        return $id !== '' ? $id : 'rate';
    }

    /** Plain-text fragment: tags stripped, entities decoded, spaced. */
    private function plainText(string $s): string
    {
        return trim(preg_replace('/\s+/', ' ', strip_tags($this->decodeEntities($s))));
    }

    /** Short date for method titles: "Dec 31, 2026". */
    private function shortDate(string $date): string
    {
        $ts = strtotime($date);
        if ($ts === false) {
            return $date;
        }
        // Year only when it is not the current year.
        return date('Y', $ts) === date('Y') ? date('M j', $ts) : date('M j, Y', $ts);
    }

    /**
     * Compact carrier/service name for method titles: title-case
     * long ALL-CAPS words ("AAA COOPER TRANSPORTATION Standard"
     * -> "AAA Cooper Standard"); short acronyms (AAA, UPS, DHL)
     * and USPS stay as-is, and generic Transportation/Transport
     * is dropped.
     */
    private function shortName(string $name): string
    {
        $name = preg_replace_callback('/\b[A-Z]{4,}\b/', static function ($m) {
            return $m[0] === 'USPS' ? 'USPS' : ucfirst(strtolower($m[0]));
        }, $this->plainText($name));
        return trim(preg_replace('/\s+/', ' ', preg_replace('/\bTransportation\b|\bTransport\b/', '', $name)));
    }

    /** Compact freight delivery-location label for method titles. */
    private function shortFreightLocation(int $loc): string
    {
        return [
            1 => 'Commercial, no dock/forklift',
            2 => 'Commercial w/ dock',
            0 => 'Residential curbside liftgate',
            3 => 'Construction/limited access',
            4 => 'Terminal pickup',
        ][$loc] ?? '';
    }

    /**
     * Method title as plain text, kept short: service, package
     * summary, pickup/terminal address, delivery date and the
     * processing note, separated by " | ". No HTML, style or
     * emoji: Zen Cart stores the chosen title with the order and
     * shows it in confirmation emails and on the admin order page,
     * where a long title wraps over the totals.
     */
    public function styledTitle(array $group, string $code, array $rate, string $name, bool $suppressTerminal = false): string
    {
        // Store pickup needs no store name, box dims or street
        // address in the title: Zen Cart stores this title on the
        // order and shows it at checkout / POS / admin, where the
        // long form wraps over the totals. "Store Pickup | Ready
        // by Dec 18" says everything the customer needs.
        $isStorePickup = !empty($rate['store_pickup']) || $code === 'store_pickup';
        $parts = [$isStorePickup ? 'Store Pickup' : $this->shortName($name)];
        if ($code === 'free_shipping') {
            // Only ever rendered inside the FREE Shipping method
            // itself, so it cannot promise free shipping the quote
            // did not actually offer.
            $parts[] = 'Items in cart qualify for FREE shipping.';
        }
        // Freight cartons ride on pallet(s): show "1 Pallet: 48x40xH",
        // never the carton count as packages. Parcel shows packages.
        // Package/pallet summary only for shipped methods; a
        // pickup customer does not need box dimensions.
        $summary = empty($rate['pickup']) ? $this->shipmentSummary($group, $code) : '';
        if ($summary !== '') {
            $parts[] = $this->plainText($summary);
        }
        if (!empty($rate['pickup'])) {
            // Vendor warehouse address stays (that is where they
            // go); the store's own address does not.
            if (!$isStorePickup && !empty($rate['pickup_address'])) {
                $parts[] = $this->plainText((string)$rate['pickup_address']);
            }
            if (!empty($rate['note'])) {
                $parts[] = $this->plainText((string)$rate['note']);
            }
            if ($this->cfgBool('SHOW_DELIVERY_DATE', true)) {
                [$readyDate, $processing] = $this->pickupReadyBy($group);
                // Ready date already includes processing; only
                // vendor pickup spells that out.
                $parts[] = 'Ready by ' . $this->shortDate($readyDate)
                    . (!$isStorePickup && $processing > 0 ? ' (incl. ' . $processing . '-day processing)' : '');
            }
        }
        if (isset($rate['freight_location'])) {
            // No location sentence under the pallet on Terminal
            // Pickup — the dropdown already says it.
            if ((int)$rate['freight_location'] !== 4) {
                $parts[] = $this->shortFreightLocation((int)$rate['freight_location'])
                    . (!empty($rate['freight_inside']) ? ' + inside' : '');
            }
            // The cheapest freight carrier's terminal moves up into
            // the delivery-location box (suppressTerminal); other
            // carriers keep theirs here under their method.
            if (!$suppressTerminal && (int)$rate['freight_location'] === 4 && !empty($rate['terminal_address'])) {
                $parts[] = $this->plainText((string)$rate['terminal_address']);
                if (!empty($rate['terminal_phone'])) {
                    $parts[] = 'Phone: ' . $this->plainText((string)$rate['terminal_phone']);
                }
                $parts[] = 'Bring photo ID + order confirmation.';
            }
        }
        if (!empty($rate['freeze_protection'])) {
            $parts[] = 'incl. freeze protection';
        }
        if (empty($rate['pickup']) && $this->cfgBool('SHOW_DELIVERY_DATE', true)) {
            [$date, $processing] = $this->deliveryBy($group, $code, $rate);
            $parts[] = 'Delivery by ' . $this->shortDate($date)
                . ($processing > 0 ? ' (incl. ' . $processing . '-day processing)' : '');
        }
        return implode(' | ', array_filter($parts, static fn($v) => $v !== ''));
    }

    /* ---------------- quote ---------------- */

    public function quote($method = '')
    {
        global $order;
        $this->quotes = ['id' => $this->code, 'module' => $this->title, 'methods' => []];

        // Always-free-only cart: no destination, carrier or
        // threshold math needed — it ships free, full stop.
        $built = $this->buildShipments();
        $alwaysFreeItems = $built['always_free_items'] ?? [];
        if ($built['groups'] === [] && $alwaysFreeItems !== []) {
            $this->quotes['methods'][] = [
                'id' => self::methodId('free_shipping'),
                'title' => count($alwaysFreeItems) === 1
                    ? 'FREE Shipping | This item ships free'
                    : 'FREE Shipping | These items ship free',
                'cost' => 0.0,
            ];
            if ((string)$method !== ''
                && self::methodId((string)$method) !== self::methodId('free_shipping')) {
                $this->quotes['methods'] = [];
                $this->quotes['error'] = MODULE_SHIPPING_ZENXSHIPPING_TEXT_ERROR;
            }
            if (isset($this->tax_class) && $this->tax_class > 0
                && isset($order->delivery['country']['id'], $order->delivery['zone_id'])) {
                $this->quotes['tax'] = zen_get_tax_rate($this->tax_class, $order->delivery['country']['id'], $order->delivery['zone_id']);
            }
            return $this->quotes;
        }

        $destZip = trim((string)($order->delivery['postcode'] ?? ''));
        if ($destZip === '' && isset($_REQUEST['zone_postcode'])) {
            $destZip = trim($this->requestScalar($_REQUEST, 'zone_postcode'));
        }
        if ($destZip === '' && !empty($_SESSION['cart_zip_code'])) {
            $destZip = trim((string)$_SESSION['cart_zip_code']);
        }
        $destZip = substr(preg_replace('/[^0-9]/', '', $destZip), 0, 5);
        if ($destZip === '') {
            $this->quotes['error'] = MODULE_SHIPPING_ZENXSHIPPING_TEXT_ERROR;
            return $this->quotes;
        }
        $destState = '';
        $zoneId = (int)($order->delivery['zone_id'] ?? 0);
        $countryId = (int)($order->delivery['country']['id'] ?? 223);
        if ($zoneId > 0 && function_exists('zen_get_zone_code')) {
            $destState = (string)zen_get_zone_code($countryId, $zoneId, '');
        }
        if ($destState === '' && isset($_REQUEST['zone_id'])
            && is_scalar($_REQUEST['zone_id']) && function_exists('zen_get_zone_code')) {
            $destState = (string)zen_get_zone_code(223, (int)$_REQUEST['zone_id'], '');
        }
        $dest = [
            'name' => trim((string)($order->delivery['name'] ?? 'Customer')),
            'address' => trim((string)($order->delivery['street_address'] ?? '')),
            'postcode' => $destZip,
            // USPS + freight need a destination city; the zip-only
            // estimator passes it as zone_city / session cart_city.
            'city' => trim((string)($order->delivery['city'] ?? '')) !== ''
                ? trim((string)$order->delivery['city'])
                : trim($this->requestScalar($_REQUEST, 'zone_city',
                    is_scalar($_SESSION['cart_city'] ?? null) ? (string)$_SESSION['cart_city'] : '')),
            'state' => $destState,
            'country' => (string)($order->delivery['country']['iso_code_2'] ?? 'US'),
            'residential' => trim((string)($order->delivery['company'] ?? '')) === '',
        ];
        // Zip-only estimator: USPS/freight legs need a city.
        $dest = $this->ensureDestCity($dest);
        [$dest['freight_location'], $dest['freight_inside']] =
            $this->freightDeliveryChoice($dest);

        $groups = $built['groups'];
        if ($groups === []) {
            $this->quotes['error'] = MODULE_SHIPPING_ZENXSHIPPING_TEXT_ERROR;
            return $this->quotes;
        }
        // Flooring rule: 3 cartons or less cannot be quoted online
        // for shipping — but vendor warehouse pickup (configured
        // Shipper behaviour) is still offered when the customer's
        // postcode is in the vendor's pickup region.
        $flooringCallOnly = $built['flooring_cartons'] > 0 && $built['flooring_cartons'] <= 3;

        $markup = max(0.0, (float)$this->cfg('MARKUP_PERCENT', '0'));
        $freightMarkupCfg = $this->cfg('FREIGHT_MARKUP_PERCENT');
        $freightMarkup = $freightMarkupCfg === '' ? $markup : max(0.0, (float)$freightMarkupCfg);
        $handling = max(0.0, (float)$this->cfg('HANDLING_FEE', '0'));

        // Rate every origin group; free-eligible portion rides free.
        $rated = [];
        $hasFreight = false;
        foreach ($groups as $g) {
            $freeApplies = $this->cfgBool('FREE_SHIPPING', true)
                && $g['type'] === 'parcel'
                && $g['free_subtotal'] > (float)$this->cfg('FREE_THRESHOLD', '100')
                && $g['free_longest'] <= (float)$this->cfg('FREE_MAX_LENGTH', '108')
                && $g['free_subtotal'] >= $g['subtotal'] - 0.005;
            // Vendor local pickup (zenX Shipping): free at the
            // vendor warehouse when the postcode is in its region,
            // plus $0 store pickup built into this module.
            $pickupRates = $this->storePickupRates($dest, $flooringCallOnly)
                + $this->vendorPickupRates($g, $dest);
            if ($flooringCallOnly) {
                // No online shipping quote for 3 cartons or less;
                // store / vendor warehouse pickup is the only option
                // this module may offer.
                if ($pickupRates === []) {
                    $storeName = defined('STORE_NAME') && trim((string)STORE_NAME) !== '' ? trim((string)STORE_NAME) : 'the store';
                    $phone = $this->storePhone();
                    $this->quotes['error'] = 'Flooring orders of 3 cartons or less cannot be quoted online — please call ' . $storeName . ($phone !== '' ? ' at ' . $phone : '') . ' for shipping or pickup options.';
                    return $this->quotes;
                }
                $rated[] = ['group' => $g, 'rates' => $pickupRates];
                continue;
            }
            if ($freeApplies) {
                $rated[] = ['group' => $g, 'rates' => $pickupRates + [
                    'free_shipping' => ['name' => 'FREE Shipping', 'cost' => 0.0, 'days' => null, 'carrier' => ''],
                ]];
                continue;
            }
            // Carrier rules for this tag/weight/destination:
            // only the carriers/services chosen there may quote.
            $rules = $this->carrierRules($g, $dest);
            $g['carrier_rules'] = $rules;
            if ($rules !== null) {
                $parcelCarriers = array_intersect($rules['carriers'], ['ups', 'fedex', 'usps']);
                $freightAllowed = in_array('freightquote', $rules['carriers'], true);
                $flooringFreight = !empty($g['has_flooring']) && $built['flooring_cartons'] > 3;
                if ($parcelCarriers === [] && !$freightAllowed && !$flooringFreight) {
                    if ($pickupRates !== []) {
                        // Pickup-only postcode, in zenX style.
                        $rated[] = ['group' => $g, 'rates' => $pickupRates];
                        continue;
                    }
                    $this->debugLog('No carrier allowed by carrier rules', $g['label'] . ' ' . ($rules['source'] ?? ''));
                    $this->quotes['error'] = MODULE_SHIPPING_ZENXSHIPPING_TEXT_ERROR;
                    return $this->quotes;
                }
                if ($g['type'] === 'parcel' && $parcelCarriers === [] && $freightAllowed) {
                    $g['type'] = 'freight'; // freight-only tag in the configured shipping methods
                } elseif ($g['type'] === 'freight' && !$freightAllowed && $parcelCarriers !== [] && !$flooringFreight) {
                    $g['type'] = 'parcel'; // parcel carrier chosen, no freight method
                }
            }
            if ($g['type'] === 'freight') {
                $hasFreight = true;
            }
            $rates = $g['type'] === 'freight'
                ? $this->quoteFreightGroup($g, $dest)
                : $this->quoteParcelGroup($g, $dest);
            if ($rates === null || $rates === []) {
                if ($pickupRates === []) {
                    $this->debugLog('No rates for group', $g['label'] . ' ' . $g['type'] . ' from ' . $g['origin']['label']);
                    $this->quotes['error'] = MODULE_SHIPPING_ZENXSHIPPING_TEXT_ERROR;
                    return $this->quotes;
                }
                $rates = [];
            }
            $rates = $pickupRates + $rates;
            uasort($rates, static fn($a, $b) => $a['cost'] <=> $b['cost']);
            $rated[] = ['group' => $g, 'rates' => $rates];
        }

        // Vendor pickup fee: UPS/FedEx collecting a molding
        // shipment at the vendor warehouse is an on-call pickup
        // (per stop, not per package). Added once per shipment
        // group to UPS/FedEx parcel quotes only — never to
        // pickup, free, USPS or freight methods.
        $moldingPickupFee = max(0.0, (float)$this->cfg('MOLDING_VENDOR_PICKUP_FEE', '0'));
        $applyMarkup = function (array $g, float $cost, array $rate = []) use ($markup, $freightMarkup, $handling, $moldingPickupFee): float {
            if ($cost <= 0) {
                return 0.0;
            }
            $m = $g['type'] === 'freight' ? $freightMarkup : $markup;
            $fee = 0.0;
            $carrier = strtolower((string)($rate['carrier'] ?? ''));
            if ($moldingPickupFee > 0 && $g['type'] === 'parcel'
                && !empty($g['has_molding']) && !empty($g['vendor_origin'])
                && empty($rate['pickup'])
                && in_array($carrier, ['ups', 'fedex'], true)) {
                $fee = $moldingPickupFee;
            }
            return round($cost * (1 + $m / 100) + $handling + $fee, 2);
        };

        // The delivery-location dropdown only makes sense when a
        // freight method is actually offered — hide it when every
        // quoted method is a warehouse pickup.
        $hasFreightMethod = false;
        // Radio values (module_method) of the freight methods in
        // this quote, so the picker can show only while one of
        // them is selected.
        $freightMethodIds = [];
        // Cheapest freight carrier's terminal, shown inside the
        // delivery-location box under the dropdown (Terminal Pickup).
        $pickerTerminal = null;
        if (count($rated) === 1) {
            $g = $rated[0]['group'];
            $maxMethods = max(1, (int)$this->cfg('MAX_METHODS', '6'));
            $shownRates = array_slice($rated[0]['rates'], 0, $maxMethods, true);
            $pickerTerminalCode = null;
            foreach ($shownRates as $code => $rate) {
                if ($g['type'] === 'freight' && empty($rate['pickup'])
                    && (int)($rate['freight_location'] ?? -1) === 4
                    && !empty($rate['terminal_address'])) {
                    $pickerTerminalCode = (string)$code;
                    $pickerTerminal = [
                        'carrier' => preg_replace('/\s*\(Demo\)\s*$/', '', (string)$rate['name']),
                        'name' => $rate['terminal_name'] ?? '',
                        'address' => $rate['terminal_address'],
                        'phone' => $rate['terminal_phone'] ?? '',
                    ];
                    break; // rates sorted cheapest first
                }
            }
            foreach ($shownRates as $code => $rate) {
                if ($g['type'] === 'freight' && empty($rate['pickup'])) {
                    $hasFreightMethod = true;
                    $freightMethodIds[] = 'zenxshipping_' . self::methodId((string)$code);
                }
                $name = $rate['name'];
                if (empty($rate['pickup']) && $g['origin']['postcode'] !== $this->cfg('ORIGIN_POSTCODE')) {
                    $name .= ' — ships from ' . $g['label'] . ' (' . $g['origin']['label'] . ')';
                }
                $this->quotes['methods'][] = [
                    'id' => self::methodId((string)$code),
                    'title' => $this->styledTitle($g, (string)$code, $rate, $name,
                        $pickerTerminalCode !== null && (string)$code === $pickerTerminalCode),
                    'cost' => $applyMarkup($g, (float)$rate['cost'], $rate),
                ];
            }
        } else {
            // Multi-origin: cheapest combination + ground/freight combo.
            $combos = [];
            foreach (['cheapest', 'ground'] as $mode) {
                $total = 0.0;
                $names = [];
                $legMeta = [];
                $comboFreight = false;
                foreach ($rated as $r) {
                    $pick = null;
                    foreach ($r['rates'] as $code => $rate) {
                        if ($mode === 'ground'
                            && !preg_match('/ground|freight|free/i', $code . ' ' . $rate['name'])) {
                            continue;
                        }
                        $pick = [$code, $rate];
                        break; // rates sorted cheapest first
                    }
                    if ($pick === null) {
                        $pick = [array_key_first($r['rates']), reset($r['rates'])];
                    }
                    if ($r['group']['type'] === 'freight' && empty($pick[1]['pickup'])) {
                        $comboFreight = true;
                    }
                    $total += $applyMarkup($r['group'], (float)$pick[1]['cost'], $pick[1]);
                    [$etaDate, $processing] = !empty($pick[1]['pickup'])
                        ? $this->pickupReadyBy($r['group'])
                        : $this->deliveryBy($r['group'], (string)$pick[0], $pick[1]);
                    $etaLabel = !empty($pick[1]['pickup']) ? 'Ready by ' : 'Delivery by ';
                    $isStorePickup = !empty($pick[1]['store_pickup'])
                        || (string)$pick[0] === 'store_pickup';
                    // Pickup legs carry no box dims; vendor pickup
                    // keeps its warehouse address, store pickup
                    // carries neither address nor store name.
                    $legSummary = empty($pick[1]['pickup'])
                        ? $this->shipmentSummary($r['group'], (string)$pick[0]) : '';
                    if (!$isStorePickup && !empty($pick[1]['pickup_address'])) {
                        $legSummary = trim($legSummary . ' ' . $pick[1]['pickup_address']);
                    }
                    if (isset($pick[1]['freight_location'])) {
                        // No location sentence on Terminal Pickup —
                        // the dropdown already says it.
                        if ((int)$pick[1]['freight_location'] !== 4) {
                            $legSummary = trim($legSummary . ' — '
                                . $this->shortFreightLocation((int)$pick[1]['freight_location'])
                                . (!empty($pick[1]['freight_inside']) ? ' + inside' : ''));
                        }
                        if ((int)$pick[1]['freight_location'] === 4 && !empty($pick[1]['terminal_address'])) {
                            if ($mode === 'cheapest' && $pickerTerminal === null) {
                                // Shown inside the delivery-location
                                // box under the dropdown instead.
                                $pickerTerminal = [
                                    'carrier' => preg_replace('/\s*\(Demo\)\s*$/', '', (string)$pick[1]['name']),
                                    'name' => $pick[1]['terminal_name'] ?? '',
                                    'address' => $pick[1]['terminal_address'],
                                    'phone' => $pick[1]['terminal_phone'] ?? '',
                                ];
                            } elseif ($pickerTerminal === null
                                || $pickerTerminal['address'] !== $pick[1]['terminal_address']) {
                                $legSummary = trim($legSummary . ' '
                                    . $pick[1]['terminal_address']
                                    . (!empty($pick[1]['terminal_phone']) ? ' Phone: ' . $pick[1]['terminal_phone'] : ''));
                            }
                        }
                    }
                    $legParts = [$r['group']['label'] . ': '
                        . ($isStorePickup ? 'Store Pickup' : $this->shortName((string)$pick[1]['name']))];
                    if ((string)$pick[0] === 'free_shipping') {
                        $legParts[] = 'Items in cart qualify for FREE shipping.';
                    }
                    if ($legSummary !== '') {
                        $legParts[] = $legSummary;
                    }
                    if (!empty($pick[1]['freeze_protection'])) {
                        $legParts[] = 'incl. freeze protection';
                    }
                    if ($etaDate !== '') {
                        $legParts[] = $etaLabel . $this->shortDate($etaDate)
                            . (!$isStorePickup && $processing > 0 ? ' (incl. ' . $processing . '-day processing)' : '');
                    } elseif (!$isStorePickup && $processing > 0) {
                        $legParts[] = 'incl. ' . $processing . '-day processing';
                    }
                    $leg = $this->plainText(implode(' | ', $legParts));
                    $names[] = $leg;
                    $legMeta[] = [
                        'store_pickup' => $isStorePickup,
                        'eta' => $etaDate,
                        'note' => (string)($pick[1]['note'] ?? ''),
                    ];
                }
                // Every leg picked up at the same store is one
                // pickup, not "Shipping (2 shipments)" with the
                // store name/address/dims repeated per origin:
                // collapse to a single short title with the
                // latest ready date.
                $titleOverride = null;
                if ($legMeta !== [] && count(array_filter($legMeta,
                        static fn($m) => !empty($m['store_pickup']))) === count($legMeta)) {
                    $titleOverride = 'Store Pickup';
                    if ($this->cfgBool('SHOW_DELIVERY_DATE', true)) {
                        $latest = 0;
                        foreach ($legMeta as $m) {
                            $ts = strtotime((string)$m['eta']);
                            if ($ts !== false && $ts > $latest) {
                                $latest = $ts;
                            }
                        }
                        if ($latest > 0) {
                            $titleOverride .= ' | Ready by ' . $this->shortDate(date('Y-m-d', $latest));
                        }
                    }
                    foreach ($legMeta as $m) {
                        if ($m['note'] !== '' && !str_contains($titleOverride, $m['note'])) {
                            $titleOverride .= ' | ' . $this->plainText($m['note']);
                        }
                    }
                }
                $combos[$mode] = ['total' => round($total, 2), 'names' => $names,
                    'freight' => $comboFreight, 'title_override' => $titleOverride];
            }
            $comboTitle = function (string $heading, array $legs): string {
                return $this->plainText($heading . ' | ' . implode(' ; ', $legs));
            };
            $this->quotes['methods'][] = [
                'id' => self::methodId('combined_cheapest'),
                'title' => $combos['cheapest']['title_override']
                    ?? $comboTitle('Shipping (' . count($rated) . ' shipments)', $combos['cheapest']['names']),
                'cost' => $combos['cheapest']['total'],
            ];
            $hasFreightMethod = !empty($combos['cheapest']['freight']);
            if (!empty($combos['cheapest']['freight'])) {
                $freightMethodIds[] = 'zenxshipping_' . self::methodId('combined_cheapest');
            }
            if (abs($combos['ground']['total'] - $combos['cheapest']['total']) > 0.005) {
                $hasFreightMethod = $hasFreightMethod || !empty($combos['ground']['freight']);
                if (!empty($combos['ground']['freight'])) {
                    $freightMethodIds[] = 'zenxshipping_' . self::methodId('combined_ground');
                }
                $this->quotes['methods'][] = [
                    'id' => self::methodId('combined_ground'),
                    'title' => $combos['ground']['title_override']
                        ?? $comboTitle('Ground / Freight (' . count($rated) . ' shipments)', $combos['ground']['names']),
                    'cost' => $combos['ground']['total'],
                ];
            }
        }

        // Mixed cart: always-free lines were excluded from every
        // package above; say so on the method title so the paid
        // shipping on the rest is not mistaken for charging them.
        if ($alwaysFreeItems !== []) {
            $note = count($alwaysFreeItems) === 1
                ? 'This item ships free'
                : 'These items ship free';
            foreach ($this->quotes['methods'] as &$m) {
                if (!str_contains((string)$m['title'], $note)) {
                    $m['title'] .= ' | ' . $note;
                }
            }
            unset($m);
        }

        // Core re-quotes a single chosen method as quote($method):
        // return only that method (legacy underscore ids from older
        // sessions are flattened the same way before comparing).
        if ((string)$method !== '') {
            $want = self::methodId((string)$method);
            $this->quotes['methods'] = array_values(array_filter(
                $this->quotes['methods'],
                static fn($m) => ($m['id'] ?? '') === $want
            ));
            if ($this->quotes['methods'] === []) {
                $this->quotes['error'] = MODULE_SHIPPING_ZENXSHIPPING_TEXT_ERROR;
            }
        }

        if ($hasFreight && $hasFreightMethod) {
            // Delivery-location dropdown (Commercial / Residential /
            // Construction / Terminal Pickup + Inside Delivery),
            // rendered by the estimator + checkout templates. Hidden
            // entirely when pickup is the only option offered, and
            // hidden in checkout while a pickup method is selected.
            $picker = $this->freightLocationPickerHtml($dest, $pickerTerminal, $freightMethodIds);
            if ($picker !== '') {
                $this->quotes['html_input'] = $picker;
                // Core checkout/estimator templates (and ZCA
                // Bootstrap) never print html_input, so also stash
                // the picker for the package's own renderer: the
                // NOTIFY_FOOTER_END observer and the popup-estimator
                // template override inject it when the active
                // template did not already render it.
                $GLOBALS['zenx_freight_picker_html'] = $picker;
            }
        }
        if (isset($this->tax_class) && $this->tax_class > 0) {
            $this->quotes['tax'] = zen_get_tax_rate($this->tax_class, $order->delivery['country']['id'], $order->delivery['zone_id']);
        }
        return $this->quotes;
    }

    public function check()
    {
        global $db;
        if (!isset($this->_check)) {
            $row = $db->Execute("SELECT configuration_value FROM " . TABLE_CONFIGURATION .
                " WHERE configuration_key = 'MODULE_SHIPPING_ZENXSHIPPING_STATUS'");
            $this->_check = $row->RecordCount();
        }
        return $this->_check;
    }


    /* ---------------- zenX-owned data + migration ---------------- */

    /** Create zenX Shipping tables (idempotent). */
    public function createZenxTables(): void
    {
        global $db;
        $ddl = [
            "CREATE TABLE IF NOT EXISTS " . $this->zenxTable('methods') . " (
                method_ref int NOT NULL, admin_title varchar(191) NOT NULL DEFAULT '',
                method_title text, enabled tinyint NOT NULL DEFAULT 1,
                PRIMARY KEY (method_ref)) DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS " . $this->zenxTable('tag_methods') . " (
                tag varchar(191) NOT NULL, method_ref int NOT NULL,
                PRIMARY KEY (tag, method_ref), KEY idx_method (method_ref)
                ) DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS " . $this->zenxTable('regions') . " (
                id int NOT NULL AUTO_INCREMENT, method_ref int NOT NULL,
                region int NOT NULL DEFAULT 1, region_title varchar(191) NOT NULL DEFAULT '',
                countries_postcodes text, table_of_rates text, address varchar(255) NOT NULL DEFAULT '',
                PRIMARY KEY (id), KEY idx_method (method_ref)
                ) DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS " . $this->zenxTable('carrier_configs') . " (
                id int NOT NULL AUTO_INCREMENT, method_ref int NOT NULL,
                carrier varchar(20) NOT NULL, services varchar(255) NOT NULL DEFAULT '',
                processing_days int NOT NULL DEFAULT 0,
                source_address varchar(191) NOT NULL DEFAULT '',
                source_city varchar(100) NOT NULL DEFAULT '',
                source_state varchar(10) NOT NULL DEFAULT '',
                source_postcode varchar(20) NOT NULL DEFAULT '',
                PRIMARY KEY (id), UNIQUE KEY idx_method_carrier (method_ref, carrier)
                ) DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS " . $this->zenxTable('origins') . " (
                tag varchar(191) NOT NULL, name varchar(191) NOT NULL DEFAULT '',
                address varchar(191) NOT NULL DEFAULT '', city varchar(100) NOT NULL DEFAULT '',
                state varchar(10) NOT NULL DEFAULT '', postcode varchar(20) NOT NULL DEFAULT '',
                source varchar(191) NOT NULL DEFAULT '',
                PRIMARY KEY (tag)) DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS " . $this->zenxTable('processing') . " (
                tag varchar(191) NOT NULL, carrier varchar(20) NOT NULL DEFAULT '',
                days int NOT NULL DEFAULT 0,
                PRIMARY KEY (tag, carrier)) DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS " . $this->zenxTable('boxes') . " (
                id int NOT NULL AUTO_INCREMENT, title varchar(100) NOT NULL DEFAULT '',
                length decimal(8,2) NOT NULL DEFAULT 0, width decimal(8,2) NOT NULL DEFAULT 0,
                height decimal(8,2) NOT NULL DEFAULT 0, weight decimal(8,2) NOT NULL DEFAULT 0,
                volume decimal(12,2) NOT NULL DEFAULT 0, box_type varchar(40) NOT NULL DEFAULT 'custom_box',
                status tinyint NOT NULL DEFAULT 1,
                PRIMARY KEY (id), KEY idx_volume (volume)
                ) DEFAULT CHARSET=utf8mb4",
        ];
        foreach ($ddl as $sql) {
            $db->Execute($sql);
        }
        $this->_zenxTables = null;
    }

    /** Counts of zenX-owned data, for the Tools page. */
    public function zenxDataCounts(): array
    {
        global $db;
        $counts = [];
        foreach (['methods', 'tag_methods', 'regions', 'carrier_configs',
                  'origins', 'processing', 'boxes'] as $name) {
            $counts[$name] = 0;
            try {
                $row = $db->Execute("SELECT COUNT(*) AS c FROM " . $this->zenxTable($name));
                if (!$row->EOF) {
                    $counts[$name] = (int)$row->fields['c'];
                }
            } catch (Throwable $e) {
            }
        }
        return $counts;
    }

    /**
     * One-click migration: copy the store's existing configured
     * shipping data (methods, tag mapping, regions, carrier service
     * switches, origins, pickup regions/addresses, processing days,
     * boxes, terminal maps key) into zenX-owned tables/settings.
     * This is the ONLY code that reads the legacy advshipper_* tables;
     * quoting never does. Idempotent: re-running replaces the
     * migrated zenX data with a fresh copy. Returns counts.
     * No keys are returned or displayed.
     */
    public function migrateLegacyData(): array
    {
        global $db;
        $this->createZenxTables();
        $esc = fn($v) => $this->esc($v);
        $counts = ['methods' => 0, 'tag_methods' => 0, 'regions' => 0,
            'carrier_configs' => 0, 'origins' => 0, 'processing' => 0,
            'boxes' => 0, 'pickup_addresses' => 0, 'maps_key' => 0,
            'legacy_found' => 0];
        // Legacy tables may be prefixed or unprefixed; every table
        // and column is checked before use, and zenX data is only
        // cleared once the required legacy tables/columns are
        // confirmed present (a partial legacy install must not wipe
        // existing zenX setup).
        $legacy = [];
        foreach (['advshipper_method_configs', 'advshipper_method_admin_titles',
                  'advshipper_method_titles',
                  'advshipper_method_custom_product_field_values',
                  'advshipper_region_configs', 'advshipper_region_titles',
                  'advshipper_region_ups_configs', 'advshipper_region_fedex_configs',
                  'advshipper_region_usps_configs',
                  'advshipper_region_freightquote_configs',
                  'advshipper_boxes_manager'] as $base) {
            $legacy[$base] = $this->legacyTable($base);
        }
        $required = [
            'advshipper_method_configs' => ['method', 'enabled'],
            'advshipper_method_custom_product_field_values' => ['field_value', 'method'],
            'advshipper_region_configs' => ['method', 'region',
                'countries_postcodes', 'table_of_rates'],
        ];
        foreach ($required as $base => $columns) {
            if ($legacy[$base] === null) {
                return $counts;
            }
            foreach ($columns as $column) {
                if (!$this->columnExists($legacy[$base], $column)) {
                    return $counts;
                }
            }
        }
        $hasColumn = fn($base, $column) => $legacy[$base] !== null
            && $this->columnExists($legacy[$base], $column);
        $counts['legacy_found'] = 1;
        foreach (['methods', 'tag_methods', 'regions', 'carrier_configs',
                  'origins', 'processing', 'boxes'] as $name) {
            $db->Execute("DELETE FROM " . $this->zenxTable($name));
        }
        // Methods + titles + enabled (title tables optional).
        $adminTitleSelect = $hasColumn('advshipper_method_admin_titles', 'title')
            && $hasColumn('advshipper_method_admin_titles', 'method')
            ? 'at.title AS admin_title' : "'' AS admin_title";
        $adminTitleJoin = $adminTitleSelect !== "'' AS admin_title"
            ? " LEFT JOIN " . $legacy['advshipper_method_admin_titles']
                . " at ON at.method = mc.method" : '';
        $methodTitleSelect = $hasColumn('advshipper_method_titles', 'title')
            && $hasColumn('advshipper_method_titles', 'method')
            ? 'mt.title AS method_title' : "'' AS method_title";
        $methodTitleJoin = $methodTitleSelect !== "'' AS method_title"
            ? " LEFT JOIN " . $legacy['advshipper_method_titles']
                . " mt ON mt.method = mc.method" : '';
        $rows = $db->Execute(
            "SELECT mc.method, mc.enabled, " . $adminTitleSelect . ", " . $methodTitleSelect .
            " FROM " . $legacy['advshipper_method_configs'] . " mc" .
            $adminTitleJoin . $methodTitleJoin
        );
        $seenMethod = [];
        while (!$rows->EOF) {
            $ref = (int)$rows->fields['method'];
            if (!isset($seenMethod[$ref])) {
                $seenMethod[$ref] = true;
                $db->Execute("INSERT INTO " . $this->zenxTable('methods') . " (method_ref, admin_title, method_title, enabled)"
                    . " VALUES (" . $ref . ", '" . $esc($this->canonicalKey((string)($rows->fields['admin_title'] ?? ''))) . "', '"
                    . $esc((string)($rows->fields['method_title'] ?? '')) . "', "
                    . ((int)$rows->fields['enabled'] === 1 ? 1 : 0) . ")");
                $counts['methods']++;
            }
            $rows->MoveNext();
        }
        // Tag -> method mapping.
        $rows = $db->Execute("SELECT DISTINCT field_value, method FROM "
            . $legacy['advshipper_method_custom_product_field_values']
            . " WHERE field_value <> ''");
        while (!$rows->EOF) {
            $db->Execute("INSERT IGNORE INTO " . $this->zenxTable('tag_methods') . " (tag, method_ref) VALUES ('"
                . $esc(trim((string)$rows->fields['field_value'])) . "', "
                . (int)$rows->fields['method'] . ")");
            $counts['tag_methods']++;
            $rows->MoveNext();
        }
        // Regions (postcode lists + rate tables + region titles).
        $regionTitleSelect = $hasColumn('advshipper_region_titles', 'title')
            && $hasColumn('advshipper_region_titles', 'method')
            && $hasColumn('advshipper_region_titles', 'region')
            ? 'rt.title AS region_title' : "'' AS region_title";
        $regionTitleJoin = $regionTitleSelect !== "'' AS region_title"
            ? " LEFT JOIN " . $legacy['advshipper_region_titles']
                . " rt ON rt.method = rc.method AND rt.region = rc.region" : '';
        $rows = $db->Execute(
            "SELECT rc.method, rc.region, rc.countries_postcodes, rc.table_of_rates, "
            . $regionTitleSelect .
            " FROM " . $legacy['advshipper_region_configs'] . " rc" . $regionTitleJoin
        );
        while (!$rows->EOF) {
            $db->Execute("INSERT INTO " . $this->zenxTable('regions')
                . " (method_ref, region, region_title, countries_postcodes, table_of_rates) VALUES ("
                . (int)$rows->fields['method'] . ", " . (int)$rows->fields['region'] . ", '"
                . $esc($this->canonicalKey((string)($rows->fields['region_title'] ?? ''))) . "', '"
                . $esc((string)($rows->fields['countries_postcodes'] ?? '')) . "', '"
                . $esc((string)($rows->fields['table_of_rates'] ?? '')) . "')");
            $counts['regions']++;
            $rows->MoveNext();
        }
        // Carrier configs: service switches, processing delay, source.
        $flagMaps = [
            'ups' => ['table' => 'advshipper_region_ups_configs', 'delay' => 'ups_shipping_delay_days',
                'flags' => ['shipping_service_gnd' => 'ups_ground', 'shipping_service_3ds' => 'ups_3_day_select',
                    'shipping_service_2da' => 'ups_2nd_day_air', 'shipping_service_1da' => 'ups_next_day_air',
                    'shipping_service_1dp' => 'ups_next_day_air_saver', 'shipping_service_std' => 'ups_standard']],
            'fedex' => ['table' => 'advshipper_region_fedex_configs', 'delay' => 'shipping_days_delay',
                'flags' => ['shipping_service_fedex_ground' => 'fedex_ground',
                    'shipping_service_ground_home_delivery' => 'fedex_home_delivery',
                    'shipping_service_fedex_ground_economy' => 'fedex_ground_economy',
                    'shipping_service_fedex_2_day' => 'fedex_2_day',
                    'shipping_service_fedex_express_saver' => 'fedex_express_saver',
                    'shipping_service_standard_overnight' => 'fedex_standard_overnight',
                    'shipping_service_priority_overnight' => 'fedex_priority_overnight']],
            'usps' => ['table' => 'advshipper_region_usps_configs', 'delay' => 'shipping_days_delay',
                'flags' => ['domestic_ground_advantage' => 'usps_ground_advantage',
                    'domestic_priority' => 'usps_priority_mail',
                    'domestic_express' => 'usps_priority_mail_express',
                    'domestic_first_class' => 'usps_first_class_mail',
                    'domestic_media' => 'usps_media_mail']],
            'freight' => ['table' => 'advshipper_region_freightquote_configs',
                'delay' => 'freightquote_shipping_days_delay', 'flags' => []],
        ];
        foreach ($flagMaps as $carrier => $map) {
            $table = $legacy[$map['table']] ?? null;
            if ($table === null || !$this->columnExists($table, 'method')) {
                continue;
            }
            $colOrDefault = function ($column, $default) use ($table) {
                return $this->columnExists($table, $column)
                    ? $column : $default . ' AS ' . $column;
            };
            $sourceCols = $carrier === 'usps'
                ? "'' AS source_address, '' AS source_city, '' AS source_state, "
                    . $colOrDefault('source_postcode', "''")
                : implode(', ', [
                    $colOrDefault('source_address', "''"),
                    $colOrDefault('source_city', "''"),
                    $colOrDefault('source_state', "''"),
                    $colOrDefault('source_postcode', "''"),
                ]);
            $flagCols = [];
            foreach (array_keys($map['flags']) as $flagColumn) {
                $flagCols[] = $colOrDefault($flagColumn, '0');
            }
            $cols = 'method, ' . $sourceCols . ', '
                . $colOrDefault($map['delay'], '0') . ' AS delay_days'
                . ($flagCols !== [] ? ', ' . implode(', ', $flagCols) : '');
            // delay alias: colOrDefault may already alias; normalize.
            $cols = str_replace(' AS ' . $map['delay'] . ' AS delay_days',
                ' AS delay_days', $cols);
            $rows = $db->Execute("SELECT " . $cols . " FROM " . $table);
            while (!$rows->EOF) {
                $services = [];
                foreach ($map['flags'] as $col => $code) {
                    if ((int)($rows->fields[$col] ?? 0) === 1) {
                        $services[] = $code;
                    }
                }
                $db->Execute("INSERT INTO " . $this->zenxTable('carrier_configs')
                    . " (method_ref, carrier, services, processing_days, source_address, source_city, source_state, source_postcode)"
                    . " VALUES (" . (int)$rows->fields['method'] . ", '" . $carrier . "', '"
                    . $esc(implode(',', $services)) . "', " . (int)($rows->fields['delay_days'] ?? 0) . ", '"
                    . $esc(trim((string)($rows->fields['source_address'] ?? ''))) . "', '"
                    . $esc(trim((string)($rows->fields['source_city'] ?? ''))) . "', '"
                    . $esc(strtoupper(trim((string)($rows->fields['source_state'] ?? '')))) . "', '"
                    . $esc(trim((string)($rows->fields['source_postcode'] ?? ''))) . "')"
                    . " ON DUPLICATE KEY UPDATE services = VALUES(services),"
                    . " processing_days = VALUES(processing_days), source_address = VALUES(source_address),"
                    . " source_city = VALUES(source_city), source_state = VALUES(source_state),"
                    . " source_postcode = VALUES(source_postcode)");
                $counts['carrier_configs']++;
                $rows->MoveNext();
            }
        }
        // Boxes / packer data (optional table/columns).
        $boxesTable = $legacy['advshipper_boxes_manager'];
        if ($boxesTable !== null) {
            $boxSelect = [];
            foreach (['title' => "''", 'length' => '0', 'width' => '0',
                      'height' => '0', 'weight' => '0', 'volume' => '0',
                      'box_type' => "'custom_box'", 'status' => '1'] as $column => $default) {
                $boxSelect[] = $this->columnExists($boxesTable, $column)
                    ? $column : $default . ' AS ' . $column;
            }
            $rows = $db->Execute("SELECT " . implode(', ', $boxSelect)
                . " FROM " . $boxesTable);
            while (!$rows->EOF) {
                $f = $rows->fields;
                $db->Execute("INSERT INTO " . $this->zenxTable('boxes') . " (title, length, width, height, weight, volume, box_type, status)"
                    . " VALUES ('" . $esc((string)($f['title'] ?? '')) . "', " . (float)($f['length'] ?? 0) . ", "
                    . (float)($f['width'] ?? 0) . ", " . (float)($f['height'] ?? 0) . ", " . (float)($f['weight'] ?? 0) . ", "
                    . (float)($f['volume'] ?? 0) . ", '" . $esc((string)($f['box_type'] ?? 'custom_box')) . "', "
                    . ((int)($f['status'] ?? 1) === 1 ? 1 : 0) . ")");
                $counts['boxes']++;
                $rows->MoveNext();
            }
        }
        // Terminal maps key -> zenX-owned config (never displayed).
        $freightLegacy = $legacy['advshipper_region_freightquote_configs'];
        if ($freightLegacy !== null
            && $this->columnExists($freightLegacy, 'freightquote_maps_api_key')) {
            $row = $db->Execute("SELECT freightquote_maps_api_key AS k FROM " . $freightLegacy
                . " WHERE freightquote_maps_api_key IS NOT NULL AND freightquote_maps_api_key <> '' LIMIT 1");
            if (!$row->EOF && trim((string)$row->fields['k']) !== '') {
                $key = trim((string)$row->fields['k']);
                $exists = $db->Execute("SELECT configuration_id FROM " . TABLE_CONFIGURATION
                    . " WHERE configuration_key = 'MODULE_SHIPPING_ZENXSHIPPING_MAPS_KEY' LIMIT 1");
                if ($exists->EOF) {
                    $db->Execute("INSERT INTO " . TABLE_CONFIGURATION
                        . " (configuration_title, configuration_key, configuration_value, configuration_description,"
                        . " configuration_group_id, sort_order, date_added) VALUES ('Terminal Maps Key (internal)',"
                        . " 'MODULE_SHIPPING_ZENXSHIPPING_MAPS_KEY', '" . $esc($key) . "',"
                        . " 'Internal key for terminal address lookup. Managed by migration; no admin field.',"
                        . " '6', '999', now())");
                } else {
                    $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value = '" . $esc($key) . "'"
                        . " WHERE configuration_key = 'MODULE_SHIPPING_ZENXSHIPPING_MAPS_KEY'");
                }
                $counts['maps_key'] = 1;
            }
        }
        // Origins for every tag: saved map first, then carrier-config
        // source scoring (same rules quoting used before), then store.
        $store = $this->storeOrigin();
        $originMap = json_decode($this->cfg('ORIGIN_MAP'), true);
        $tags = [];
        $rows = $db->Execute("SELECT DISTINCT tag FROM " . $this->zenxTable('tag_methods'));
        while (!$rows->EOF) {
            $tags[] = (string)$rows->fields['tag'];
            $rows->MoveNext();
        }
        if ($this->columnExists(TABLE_PRODUCTS, 'Shipping')) {
            $rows = $db->Execute("SELECT DISTINCT Shipping FROM " . TABLE_PRODUCTS
                . " WHERE Shipping <> '' AND Shipping IS NOT NULL");
            while (!$rows->EOF) {
                $tags[] = trim((string)$rows->fields['Shipping']);
                $rows->MoveNext();
            }
        }
        foreach (array_unique(array_filter($tags)) as $tag) {
            $origin = null;
            if (is_array($originMap)) {
                $entry = $this->mapEntry($originMap, $tag);
                if (is_array($entry) && !empty($entry['postcode'])) {
                    $origin = ['name' => (string)($entry['name'] ?? $tag),
                        'address' => (string)($entry['address'] ?? ''),
                        'city' => (string)($entry['city'] ?? ''),
                        'state' => strtoupper((string)($entry['state'] ?? '')),
                        'postcode' => (string)$entry['postcode'], 'source' => 'Saved origin'];
                }
            }
            if ($origin === null && strcasecmp($tag, 'Stock') === 0) {
                $origin = ['name' => $store['name'], 'address' => $store['address'],
                    'city' => $store['city'], 'state' => $store['state'],
                    'postcode' => $store['postcode'], 'source' => 'Store'];
            }
            if ($origin === null) {
                $found = $this->zenxOrigin($tag, '', false);
                if ($found !== null) {
                    $origin = $found;
                    $origin['source'] = 'Migrated vendor origin';
                }
            }
            if ($origin === null || trim((string)$origin['postcode']) === ''
                || trim((string)$origin['postcode']) === trim((string)$store['postcode'])) {
                if ($origin === null) {
                    $origin = ['name' => $store['name'], 'address' => $store['address'],
                        'city' => $store['city'], 'state' => $store['state'],
                        'postcode' => $store['postcode'],
                        'source' => 'Store fallback — no vendor origin on file, verify'];
                }
            }
            $db->Execute("INSERT INTO " . $this->zenxTable('origins') . " (tag, name, address, city, state, postcode, source)"
                . " VALUES ('" . $esc($tag) . "', '" . $esc($this->canonicalKey((string)$origin['name'])) . "', '"
                . $esc((string)($origin['address'] ?? '')) . "', '" . $esc((string)($origin['city'] ?? '')) . "', '"
                . $esc(strtoupper((string)($origin['state'] ?? ''))) . "', '"
                . $esc(trim((string)$origin['postcode'])) . "', '" . $esc((string)($origin['source'] ?? '')) . "')"
                . " ON DUPLICATE KEY UPDATE name = VALUES(name), address = VALUES(address),"
                . " city = VALUES(city), state = VALUES(state), postcode = VALUES(postcode), source = VALUES(source)");
            $counts['origins']++;
        }
        // Processing days per tag/carrier from carrier configs + map.
        $rows = $db->Execute(
            "SELECT tm.tag, cc.carrier, MAX(cc.processing_days) AS days" .
            " FROM " . $this->zenxTable('tag_methods') . " tm" .
            " JOIN " . $this->zenxTable('carrier_configs') . " cc ON cc.method_ref = tm.method_ref" .
            " GROUP BY tm.tag, cc.carrier"
        );
        while (!$rows->EOF) {
            $carrier = (string)$rows->fields['carrier'] === 'freight'
                ? 'freightquote' : (string)$rows->fields['carrier'];
            $db->Execute("INSERT INTO " . $this->zenxTable('processing') . " (tag, carrier, days) VALUES ('"
                . $esc((string)$rows->fields['tag']) . "', '" . $esc($carrier) . "', "
                . (int)$rows->fields['days'] . ")"
                . " ON DUPLICATE KEY UPDATE days = VALUES(days)");
            $counts['processing']++;
            $rows->MoveNext();
        }
        $procMap = json_decode($this->cfg('PROCESSING_DAYS_MAP'), true);
        if (is_array($procMap)) {
            foreach ($procMap as $k => $v) {
                if (!is_numeric($v)) {
                    continue;
                }
                $parts = explode(':', (string)$k, 2);
                $db->Execute("INSERT INTO " . $this->zenxTable('processing') . " (tag, carrier, days) VALUES ('"
                    . $esc(trim($parts[0])) . "', '" . $esc(trim($parts[1] ?? '')) . "', " . (int)$v . ")"
                    . " ON DUPLICATE KEY UPDATE days = VALUES(days)");
                $counts['processing']++;
            }
        }
        // Pickup warehouse addresses into regions.
        $pickupMap = json_decode($this->cfg('PICKUP_ADDRESSES'), true);
        $rows = $db->Execute(
            "SELECT r.id, r.region_title, m.admin_title, m.method_title" .
            " FROM " . $this->zenxTable('regions') . " r JOIN " . $this->zenxTable('methods') . " m ON m.method_ref = r.method_ref" .
            " WHERE m.admin_title LIKE 'Vendor Pickup%' OR m.admin_title LIKE '% - Local'"
        );
        $regionRows = [];
        while (!$rows->EOF) {
            $regionRows[] = $rows->fields;
            $rows->MoveNext();
        }
        foreach ($regionRows as $f) {
            $address = '';
            if (is_array($pickupMap)) {
                $adminTitle = $this->canonicalKey((string)$f['admin_title']);
                $vendorName = trim(preg_replace('/^Vendor Pickup\s*-\s*/i', '', $adminTitle));
                foreach ([(string)$f['region_title'], trim($adminTitle . ' ' . $f['region_title']),
                          $adminTitle, $vendorName] as $key) {
                    $entry = $key !== '' ? $this->mapEntry($pickupMap, $key) : null;
                    if (is_string($entry) && trim($entry) !== '') {
                        $address = trim($this->decodeEntities($entry));
                        break;
                    }
                }
            }
            if ($address === '' && preg_match('/<span[^>]*>(.*?)<\/span>/s', (string)$f['method_title'], $m)) {
                $addr = trim(preg_replace('/\s+/', ' ',
                    strip_tags(str_replace(['<br>', '<br/>', '<br />'], ', ', $m[1]))));
                if (preg_match('/\d/', $addr)) {
                    $address = $addr;
                }
            }
            if ($address !== '') {
                $db->Execute("UPDATE " . $this->zenxTable('regions') . " SET address = '" . $esc($address) . "'"
                    . " WHERE id = " . (int)$f['id']);
                $counts['pickup_addresses']++;
            }
        }
        $this->_zenxTables = null;
        $this->_originCache = [];
        $this->_carrierRuleCache = [];
        return $counts;
    }

    /* ---------------- boxes / packer ---------------- */

    private $_boxes = null;

    /** Active zenX boxes, smallest first. */
    public function zenxBoxes(): array
    {
        if ($this->_boxes !== null) {
            return $this->_boxes;
        }
        $this->_boxes = [];
        if (!$this->zenxTablesExist()) {
            return $this->_boxes;
        }
        global $db;
        try {
            $rows = $db->Execute("SELECT title, length, width, height, weight, volume"
                . " FROM " . $this->zenxTable('boxes') . " WHERE status = 1 AND length > 0"
                . " ORDER BY volume ASC, length ASC");
            while (!$rows->EOF) {
                $this->_boxes[] = $rows->fields;
                $rows->MoveNext();
            }
        } catch (Throwable $e) {
        }
        return $this->_boxes;
    }

    /**
     * Smallest zenX box that fits the contents (any rotation) and
     * whose weight capacity covers the contents. Null when no box
     * data / nothing fits — caller keeps product dimensions.
     */
    public function chooseBox(float $length, float $width, float $height, float $weight): ?array
    {
        $need = [$length, $width, $height];
        sort($need);
        if ($need[2] <= 0) {
            return null;
        }
        foreach ($this->zenxBoxes() as $box) {
            $have = [(float)$box['length'], (float)$box['width'], (float)$box['height']];
            sort($have);
            if ($have[0] >= $need[0] && $have[1] >= $need[1] && $have[2] >= $need[2]
                && ((float)$box['weight'] <= 0 || (float)$box['weight'] >= $weight)) {
                return ['title' => (string)$box['title'],
                    'length' => (float)$box['length'], 'width' => (float)$box['width'],
                    'height' => (float)$box['height']];
            }
        }
        return null;
    }



    /** Swap loose-package dimensions for the chosen zenX box, if any. */
    private function applyChosenBox(array $package): array
    {
        $chosen = $this->chooseBox((float)($package['length'] ?? 0),
            (float)($package['width'] ?? 0), (float)($package['height'] ?? 0),
            (float)($package['weight'] ?? 0));
        if ($chosen !== null) {
            $package['length'] = $chosen['length'];
            $package['width'] = $chosen['width'];
            $package['height'] = $chosen['height'];
            $package['box_title'] = $chosen['title'];
        }
        return $package;
    }

    private function settings(): array
    {
        return [
            ['STATUS', 'Enable zenX Shipping', 'False',
                'zenX Shipping requires a ShipStation account. Connect your carriers in ShipStation first. Classic mode uses a ShipStation API key + secret and quotes parcel only (UPS/FedEx/USPS). Version 2 uses a ShipStation v2 API key and can quote parcel + freight; freight also requires a connected freight provider in ShipStation. Demo mode shows sample rates and does not need an account. Leave disabled until your key is entered (or demo mode is on for testing).',
                "zen_cfg_select_option(array('True', 'False'), "],
            ['DEMO_MODE', 'Demo Mode (sample rates)', 'False',
                'Return clearly labelled sample parcel + freight rates with no API call. Never enable on a live store.',
                "zen_cfg_select_option(array('True', 'False'), "],
            ['API_VERSION', 'API Version', 'v2',
                'v2 = api.shipstation.com (parcel + freight + vendor origins). classic = legacy ssapi getrates (parcel, store origin only).',
                "zen_cfg_select_option(array('v2', 'classic'), "],
            ['V2_API_KEY', 'ShipStation v2 API Key', '',
                'ShipStation > Settings > Account > API Settings > API Version V2 > Generate API Key. Keep it private.', ''],
            ['API_KEY', 'Classic API Key (fallback)', '',
                'Only used when API Version = classic.', ''],
            ['API_SECRET', 'Classic API Secret (fallback)', '',
                'Only used when API Version = classic.', ''],
            ['CARRIERS', 'Carriers', 'ups, fedex, stamps_com',
                'Tick the carriers to rate. Prefilled with UPS, FedEx and USPS. Carrier Rules below still decide which carrier each Shipping tag may use.',
                "zen_cfg_select_multioption_pairs(array('ups=UPS', 'fedex=FedEx', 'stamps_com=USPS'), "],
            ['SERVICES', 'Services Offered', 'ups_ground, fedex_ground, fedex_home_delivery, usps_ground_advantage, usps_priority_mail',
                'Tick the services to offer. Prefilled with the ground services. Carrier Rules below still decide which services each Shipping tag may use, so ticking a service here does not force it onto a tag.',
                "zen_cfg_select_multioption_pairs(array('ups_ground=UPS Ground', 'ups_ground_saver=UPS Ground Saver', 'ups_3_day_select=UPS 3 Day Select', 'ups_2nd_day_air=UPS 2nd Day Air', 'ups_next_day_air=UPS Next Day Air', 'ups_next_day_air_saver=UPS Next Day Air Saver', 'ups_standard=UPS Standard', 'fedex_ground=FedEx Ground', 'fedex_home_delivery=FedEx Home Delivery', 'fedex_ground_economy=FedEx Ground Economy', 'fedex_2_day=FedEx 2Day', 'fedex_express_saver=FedEx Express Saver', 'fedex_standard_overnight=FedEx Standard Overnight', 'fedex_priority_overnight=FedEx Priority Overnight', 'usps_ground_advantage=USPS Ground Advantage', 'usps_priority_mail=USPS Priority Mail', 'usps_priority_mail_express=USPS Priority Mail Express', 'usps_first_class_mail=USPS First-Class Mail', 'usps_media_mail=USPS Media Mail'), "],
            ['CARRIER_IDS', 'Carrier IDs (optional)', '',
                'Leave blank — connected carriers are found automatically and limited by the Carriers ticked above. Only fill this in to pin specific v2 carrier_ids (se-...).', ''],
            ['CARRIER_RULES', 'Carrier Rules', 'True',
                'Only show the carriers/services chosen for each Shipping tag, by weight band and destination region (e.g. a light-parcel tag USPS only up to 5 lb, UPS Ground only 5-150 lb, freight over 150 lb; a FedEx tag Ground/Home only; a freight-only tag freight only).',
                "zen_cfg_select_option(array('True', 'False'), "],
            ['VENDOR_PICKUP', 'Vendor Local Pickup', 'True',
                'Offer free pickup at the vendor warehouse for every enabled vendor pickup method when the customer postcode is in that warehouse pickup region (each vendor warehouse in its pickup region). Disabled pickup methods stay hidden.',
                "zen_cfg_select_option(array('True', 'False'), "],
            ['STORE_PICKUP', 'Store Pickup', 'True',
                'Offer $0 pickup at your store (Store Origin name/address below), built into zenX Shipping — no separate Store Pickup module needed. Shown when the customer postcode is in the store pickup region, including flooring orders of 3 cartons or less (with a call-for-shipping note).',
                "zen_cfg_select_option(array('True', 'False'), "],
            ['STORE_PICKUP_POSTCODES', 'Store Pickup Postcodes (optional)', '',
                'Comma-separated customer postcodes that may choose store pickup (e.g. 34652,34668). Blank = use the configured Stock - Local pickup region when one exists, otherwise every postcode.',
                ''],
            ['ALLOW_GROUND_SAVER', 'Also Offer UPS Ground Saver', 'False',
                'Ground Saver stays hidden while carrier rules are on unless this is turned on. Turn on to also offer it wherever UPS Ground is allowed.',
                "zen_cfg_select_option(array('True', 'False'), "],
            ['DEFAULT_SERVICES', 'Default Services', 'ups_ground, fedex_ground, fedex_home_delivery, usps_ground_advantage, usps_priority_mail',
                'Services offered when a Shipping tag has no carrier rule. Prefilled with the ground services.',
                "zen_cfg_select_multioption_pairs(array('ups_ground=UPS Ground', 'ups_ground_saver=UPS Ground Saver', 'ups_3_day_select=UPS 3 Day Select', 'ups_2nd_day_air=UPS 2nd Day Air', 'ups_next_day_air=UPS Next Day Air', 'ups_next_day_air_saver=UPS Next Day Air Saver', 'ups_standard=UPS Standard', 'fedex_ground=FedEx Ground', 'fedex_home_delivery=FedEx Home Delivery', 'fedex_ground_economy=FedEx Ground Economy', 'fedex_2_day=FedEx 2Day', 'fedex_express_saver=FedEx Express Saver', 'fedex_standard_overnight=FedEx Standard Overnight', 'fedex_priority_overnight=FedEx Priority Overnight', 'usps_ground_advantage=USPS Ground Advantage', 'usps_priority_mail=USPS Priority Mail', 'usps_priority_mail_express=USPS Priority Mail Express', 'usps_first_class_mail=USPS First-Class Mail', 'usps_media_mail=USPS Media Mail'), "],
            ['FREIGHT_ENABLED', 'Freight (LTL) Quotes', 'True',
                'Quote LTL freight through ShipStation v2 for freight-tagged, flooring-over-3-cartons, over-150-lb and over-108-inch shipments. Requires a freight provider connected in ShipStation.',
                "zen_cfg_select_option(array('True', 'False'), "],
            ['FREIGHT_PROVIDER_ACCOUNT_ID', 'Freight Provider Account ID (optional)', '',
                'Blank = first active freight provider account on the ShipStation account.', ''],
            ['FREIGHT_MARKUP_PERCENT', 'Freight Markup Percent (optional)', '',
                'Blank = use the parcel Markup Percent.', ''],
            ['FREIGHT_DEFAULT_CLASS', 'Default Freight Class', '50',
                'Used when a product has no freight class. 50 is a common default.', ''],
            ['FREIGHT_LIFTGATE', 'Freight Liftgate Delivery', 'True',
                'Include liftgate delivery in freight quotes.',
                "zen_cfg_select_option(array('True', 'False'), "],
            ['FREIGHT_NOTIFY', 'Freight Notify Before Delivery', 'True',
                'Include call-before-delivery in freight quotes.',
                "zen_cfg_select_option(array('True', 'False'), "],
            ['FREIGHT_FREEZE_PROTECTION', 'Freight Freeze Protection', 'True',
                'Add the carrier Protect From Freezing accessorial to freight quotes for products flagged Protect From Freezing, in season, to cold-weather states. If no carrier offers it, no unprotected freight rate is shown (pickup/call instead). Mark the BOL PROTECT FROM FREEZING when booking.',
                "zen_cfg_select_option(array('True', 'False'), "],
            ['FREIGHT_FREEZE_SEASON_START', 'Freeze Protection Season Start (MM-DD)', '10-01',
                'First day freeze protection can apply. Carrier season is typically Oct 1-Apr 30.',
                ''],
            ['FREIGHT_FREEZE_SEASON_END', 'Freeze Protection Season End (MM-DD)', '04-30',
                'Last day freeze protection can apply.',
                ''],
            ['FREIGHT_FREEZE_STATES', 'Freeze Protection States', 'AK,CO,CT,DC,IA,ID,IL,IN,KS,KY,MA,MD,ME,MI,MN,MO,MT,ND,NE,NH,NJ,NM,NV,NY,OH,OR,PA,RI,SD,UT,VA,VT,WA,WI,WV,WY',
                'Comma-separated destination state codes where flagged freezable freight gets freeze protection in season. Edit to match where you actually need it.',
                ''],
            ['FREIGHT_LOCATION_CHOICE', 'Freight Delivery Location Choice', 'True',
                'Show the zenX-style delivery-location dropdown on freight quotes: Commercial Business (no dock), Commercial with Dock, Residential / Home, Construction Site, Terminal Pickup (hold at carrier terminal), plus optional Inside Delivery on residential. The pick is remembered from cart estimate through checkout.',
                "zen_cfg_select_option(array('True', 'False'), "],
            ['SHOW_TERMINAL_ADDRESS', 'Show Terminal Pickup Address + Phone', 'True',
                'On Terminal Pickup, show the cheapest freight carrier terminal street address and phone inside the delivery-location box under the dropdown (other carriers under their method). The terminal is looked up near the customer ZIP through Google Places and needs the Google Places API Key below; blank key = no lookup and no terminal address.',
                "zen_cfg_select_option(array('True', 'False'), "],
            ['MAPS_KEY', 'Google Places API Key (optional)', '',
                'Optional. Used only for Terminal Pickup freight: a carrier-terminal search near the customer ZIP is sent to Google Places to show the terminal address + phone. Leave blank to make no Google call (terminal address simply is not shown). Keep it private.', ''],
            ['ZIP_CITY_LOOKUP', 'ZIP-to-City Lookup (zippopotam.us)', 'False',
                'When the cart estimator has a ZIP but no city, send the ZIP to api.zippopotam.us to resolve city/state so USPS/freight can quote. Off by default on new installs; leave off to make no such call (zip-only estimates may then return no USPS/freight rates). Quoting is US destinations only either way.',
                "zen_cfg_select_option(array('True', 'False'), "],
            ['PICKUP_ADDRESSES', 'Vendor Pickup Addresses', '',
                'Street address shown under a vendor pickup method. Add and edit these with the buttons in Tools > zenX Shipping > Vendor pickup addresses — no text to type here. Warehouses without a saved address use the address already on file for that vendor, if any.',
                "zen_cfg_jns_managed_map('jns-pickup-addresses', 'Vendor pickup addresses', "],
            ['USE_VENDOR_ORIGINS', 'Vendor Ship-From Origins', 'True',
                'Use the zenX-owned vendor ship-from origins for each Shipping tag (Tools > zenX Shipping). Saved origins below override these.',
                "zen_cfg_select_option(array('True', 'False'), "],
            ['ORIGIN_EXCLUDED_METHOD_REFS', 'Origin-Excluded Method Refs (advanced, optional)', '',
                'Comma-separated carrier-rule method refs that must never define a vendor ship-from origin (store-stock methods are already excluded by their "Stock" title). Blank for most stores.', ''],
            ['ORIGIN_MAP', 'Vendor Ship-From Origins', '',
                'Where each vendor ships from. Add and edit these with the buttons in Tools > zenX Shipping > Vendor ship-from origins — no text to type here.',
                "zen_cfg_jns_managed_map('jns-vendor-origins', 'Vendor ship-from origins', "],
            ['ORIGIN_NAME', 'Store Origin Name', '', 'Business name parcels ship from.', ''],
            ['ORIGIN_ADDRESS', 'Store Origin Address', '', 'Street address parcels ship from.', ''],
            ['ORIGIN_POSTCODE', 'Store Origin Postcode', '', 'Postcode parcels ship from.', ''],
            ['ORIGIN_CITY', 'Store Origin City', '', '', ''],
            ['ORIGIN_STATE', 'Store Origin State Code', '', 'Two-letter code, e.g. FL.', ''],
            ['ORIGIN_PHONE', 'Store Origin Phone', '', 'Phone sent with ship-from addresses and shown in call-for-shipping messages. Blank = store customer-service phone.', ''],
            ['WAREHOUSE_ID', 'ShipStation Warehouse ID (optional)', '',
                'v2 warehouse_id for the store ship-from location. Blank = send the store address above.', ''],
            ['FLOORING_RULE', 'Flooring Carton Rule', 'True',
                'Flooring 3 cartons or less = call for shipping (no online quote); over 3 cartons = freight only. POS/admin exempt. Turn off if you do not sell flooring by the carton.',
                "zen_cfg_select_option(array('True', 'False'), "],
            ['FLOORING_CATEGORY_IDS', 'Flooring Category IDs (optional)', '',
                'Comma-separated category IDs whose tree counts as flooring for the carton rule, e.g. 9. Blank = any category named "Flooring". Set this if your flooring category has another name.', ''],
            ['MOLDING_CATEGORY_IDS', 'Molding Category IDs (optional)', '',
                'Comma-separated category IDs whose tree counts as moldings (excluded from the flooring carton count), e.g. 4402. Collection categories named "Moldings" or "<Collection> Moldings" always count as moldings too.', ''],
            ['FREE_SHIPPING', 'Free Shipping Rule', 'True',
                'Free shipping when the eligible tools/supplies subtotal passes the threshold. No weight limit — only the never-free product flag and the longest-side limit below stop it.',
                "zen_cfg_select_option(array('True', 'False'), "],
            ['FREE_THRESHOLD', 'Free Shipping Threshold ($)', '100', 'Eligible subtotal must exceed this.', ''],
            ['FREE_MAX_LENGTH', 'Free Shipping Max Longest Side (in)', '108', '', ''],
            ['MARKUP_PERCENT', 'Markup Percent', '0',
                'Percent added to ShipStation label/freight cost. 0 = customer pays your cost.', ''],
            ['HANDLING_FEE', 'Handling Fee', '0', 'Flat amount added per shipment group.', ''],
            ['MOLDING_VENDOR_PICKUP_FEE', 'Molding Vendor Pickup Fee', '0',
                'Flat amount added once per shipment when UPS/FedEx must collect a molding shipment at the vendor warehouse (carrier on-call pickup charge, per stop). UPS/FedEx parcel quotes only; never pickup/free/USPS/freight. 0 = off (default). For reference, the UPS future-day on-call pickup fee has been 9.65.', ''],
            ['SHOW_DELIVERY_DATE', 'Show Delivery By Date + Processing Delay', 'True',
                'Show (Delivery By: Weekday, Month D, YYYY) with a red "* Includes N-day warehouse processing delay" line, instead of "est. X days".',
                "zen_cfg_select_option(array('True', 'False'), "],
            ['PROCESSING_DAYS', 'Warehouse Processing Days (fallback)', '',
                'Processing days added before transit when no per-tag map or configured method delay applies. Blank = 1. Per-tag values below win over this.', ''],
            ['PROCESSING_DAYS_MAP', 'Processing Days Overrides (advanced, optional)', '',
                'Overrides per Shipping tag or vendor, e.g. {"VendorA":1,"VendorB_Freight":2,"Stock":1}. Add ":carrier" for one carrier, e.g. {"Stock:ups":2,"Stock:usps":1}. Blank = use each configured method\'s processing delay.',
                ''],
            ['MAX_PACKAGE_WEIGHT', 'Max Package Weight (lb)', '70',
                'Loose items are grouped into boxes up to this weight. Own-box items always ship alone.', ''],
            ['PACKAGE_TARE_LBS', 'Package Tare Weight (lb)', '0.5',
                'Box/packing weight added per package before rating.', ''],
            ['CONFIRMATION', 'Delivery Confirmation', 'none',
                'Confirmation type included in parcel rates.',
                "zen_cfg_select_option(array('none', 'delivery', 'signature', 'adult_signature'), "],
            ['MAX_METHODS', 'Max Methods Shown', '6', 'Cheapest services shown at checkout (single-origin carts).', ''],
            ['TAX_CLASS', 'Tax Class', '0', 'Use the following tax class on the shipping fee.',
                'zen_cfg_pull_down_tax_classes('],
            ['TAX_BASIS', 'Tax Basis', 'Shipping', 'On what basis is Shipping Tax calculated.',
                "zen_cfg_select_option(array('Shipping', 'Billing', 'Store'), "],
            ['ZONE', 'Shipping Zone', '0', 'If a zone is selected, only enable this method for that zone.',
                'zen_cfg_pull_down_zone_classes('],
            ['DEBUG', 'Debug Logging', 'False',
                'Log API responses to logs/zenxshipping_debug.log. Credentials are never logged.',
                "zen_cfg_select_option(array('True', 'False'), "],
            ['SORT_ORDER', 'Sort Order', '0', 'Sort order of display.', ''],
        ];
    }

    public function install(): void
    {
        global $db;
        $this->createZenxTables();
        $this->ensureShippingColumns();
        $sort = 0;
        foreach ($this->settings() as [$suffix, $title, $default, $description, $setFunction]) {
            $key = 'MODULE_SHIPPING_ZENXSHIPPING_' . $suffix;
            $exists = $db->Execute("SELECT configuration_id FROM " . TABLE_CONFIGURATION .
                " WHERE configuration_key = '" . $key . "' LIMIT 1");
            if (!$exists->EOF) {
                $sort++;
                continue;
            }
            $useFunction = '';
            if ($suffix === 'TAX_CLASS') {
                $useFunction = 'zen_get_tax_class_title';
            } elseif ($suffix === 'ZONE') {
                $useFunction = 'zen_get_zone_class_title';
            }
            $db->Execute("INSERT INTO " . TABLE_CONFIGURATION .
                " (configuration_title, configuration_key, configuration_value, configuration_description," .
                " configuration_group_id, sort_order, use_function, set_function, date_added) VALUES ('" .
                $db->prepare_input($title) . "', '" . $key . "', '" . $db->prepare_input($default) . "', '" .
                $db->prepare_input($description) . "', '6', '" . $sort . "', '" .
                $db->prepare_input($useFunction) . "', '" . $db->prepare_input($setFunction) . "', now())");
            $sort++;
        }
    }

    public function remove(): void
    {
        global $db;
        // Settings (credentials included) go; zenX tables and
        // product shipping columns/data are retained (see README).
        $installed = $db->Execute(
            "SELECT configuration_value FROM " . TABLE_CONFIGURATION .
            " WHERE configuration_key = 'MODULE_SHIPPING_INSTALLED' LIMIT 1"
        );
        if (!$installed->EOF) {
            $list = array_filter(array_map('trim',
                explode(';', (string)$installed->fields['configuration_value'])));
            $list = array_values(array_diff($list, ['zenxshipping.php', 'shipstation_rates.php']));
            $db->Execute(
                "UPDATE " . TABLE_CONFIGURATION .
                " SET configuration_value = '" . $this->esc(implode(';', $list)) . "'" .
                " WHERE configuration_key = 'MODULE_SHIPPING_INSTALLED'"
            );
        }
        $db->Execute("DELETE FROM " . TABLE_CONFIGURATION .
            " WHERE configuration_key LIKE 'MODULE_SHIPPING_ZENXSHIPPING_%'" .
            " OR configuration_key LIKE 'MODULE_SHIPPING_SHIPSTATION_RATES_%'");
    }

    public function keys(): array
    {
        $keys = [];
        foreach ($this->settings() as $setting) {
            $keys[] = 'MODULE_SHIPPING_ZENXSHIPPING_' . $setting[0];
        }
        return $keys;
    }
}
