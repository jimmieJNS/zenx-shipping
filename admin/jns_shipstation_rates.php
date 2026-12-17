<?php
/** Tools > zenX Shipping: vendor pickup addresses, vendor
 * ship-from origins, status + test quote.
 * @license GNU General Public License v2.0
 */
require 'includes/application_top.php';
global $db, $messageStack;

/**
 * Zen Cart's AdminRequestSanitizer htmlspecialchars()-encodes POST
 * values, so "Vendor & Co Orlando" arrives entity-encoded. Decode
 * entities (repeatedly, for double-encoded values) before using a
 * value as a map key or displaying it, or Save creates a duplicate
 * entry under the encoded key instead of updating the canonical one.
 */
function jns_ssr_decode($s) {
    $s = is_scalar($s) ? (string)$s : '';
    for ($i = 0; $i < 3; $i++) {
        $decoded = html_entity_decode($s, ENT_QUOTES, 'UTF-8');
        if ($decoded === $s) {
            break;
        }
        $s = $decoded;
    }
    return $s;
}

/** SQL-escape a string value via the Zen Cart DB layer. */
function jns_ssr_esc($value) {
    global $db;
    return $db->prepare_input(is_scalar($value) ? (string)$value : '');
}
/** Actual table name exists? (information_schema, cached per request) */
function jns_ssr_table_exists($table) {
    global $db;
    static $cache = [];
    if (!preg_match('/^[A-Za-z0-9_]+$/', (string)$table)) {
        return false;
    }
    if (!isset($cache[$table])) {
        try {
            $row = $db->Execute("SELECT TABLE_NAME FROM information_schema.TABLES"
                . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '"
                . jns_ssr_esc($table) . "' LIMIT 1");
            $cache[$table] = !$row->EOF;
        } catch (Throwable $e) {
            $cache[$table] = false;
        }
    }
    return $cache[$table];
}
/**
 * Actual name of a zenX-owned table, DB_PREFIX included. Falls back
 * to a pre-DB_PREFIX unprefixed table when only that exists, so
 * existing data is never orphaned.
 */
function jns_ssr_table($suffix) {
    $allowed = ['methods', 'tag_methods', 'regions', 'carrier_configs',
        'origins', 'processing', 'boxes'];
    if (!in_array($suffix, $allowed, true)) {
        throw new InvalidArgumentException('Unknown zenX Shipping table: ' . $suffix);
    }
    $base = 'zenx_shipping_' . $suffix;
    $prefix = defined('DB_PREFIX') ? (string)DB_PREFIX : '';
    if ($prefix === '') {
        return $base;
    }
    $prefixed = $prefix . $base;
    return (jns_ssr_table_exists($prefixed) || !jns_ssr_table_exists($base))
        ? $prefixed : $base;
}
/** Does $table (actual name) have $column? Cached per request. */
function jns_ssr_column_exists($table, $column) {
    global $db;
    static $cache = [];
    if (!preg_match('/^[A-Za-z0-9_]+$/', (string)$table)
        || !preg_match('/^[A-Za-z0-9_]+$/', (string)$column)) {
        return false;
    }
    $key = $table . '.' . $column;
    if (!isset($cache[$key])) {
        try {
            $row = $db->Execute("SELECT COLUMN_NAME FROM information_schema.COLUMNS"
                . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '"
                . jns_ssr_esc($table) . "' AND COLUMN_NAME = '"
                . jns_ssr_esc($column) . "' LIMIT 1");
            $cache[$key] = !$row->EOF;
        } catch (Throwable $e) {
            $cache[$key] = false;
        }
    }
    return $cache[$key];
}
/**
 * Load the catalog shipping module class from wherever this plugin
 * folder lives (encapsulated path relative to this admin file,
 * legacy path, or any zc_plugins copy), without assuming a folder
 * name. Returns true when the class is available.
 */
function jns_ssr_load_module() {
    if (class_exists('zenxshipping')) {
        return true;
    }
    $candidates = [
        dirname(__DIR__) . '/catalog/includes/modules/shipping/zenxshipping.php',
    ];
    if (defined('DIR_FS_CATALOG')) {
        // Any installed version folder, newest last glob order is
        // not relied on: the relative path above (this plugin's own
        // folder, whatever version it is) is tried first.
        foreach ((array)glob(DIR_FS_CATALOG
            . 'zc_plugins/*/v*/catalog/includes/modules/shipping/zenxshipping.php') as $found) {
            $candidates[] = $found;
        }
    }
    foreach ($candidates as $file) {
        if (is_file($file)) {
            require_once $file;
            if (class_exists('zenxshipping')) {
                return true;
            }
        }
    }
    return class_exists('zenxshipping');
}
/** Scalar POST value or default (arrays/objects become default). */
function jns_ssr_post($key, $default = '') {
    $value = $_POST[$key] ?? null;
    return is_scalar($value) ? (string)$value : $default;
}
function jns_ssr_e($s) { return htmlspecialchars(jns_ssr_decode($s), ENT_QUOTES, 'UTF-8'); }

/**
 * Rendered HTML instructions (INSTRUCTIONS.html beside INSTRUCTIONS.md
 * in the plugin folder). Only the marked fragment is echoed in-page;
 * the same file opens standalone in a browser. Presentation only.
 */
function jns_ssr_instructions_html() {
    $file = dirname(__DIR__) . '/INSTRUCTIONS.html';
    if (!is_readable($file)) {
        return '<p>Instructions file not found. See INSTRUCTIONS.md in the plugin folder.</p>';
    }
    $html = (string)file_get_contents($file);
    $start = strpos($html, '<!-- zenx-instructions:start -->');
    $end = strpos($html, '<!-- zenx-instructions:end -->');
    if ($start === false || $end === false || $end <= $start) {
        return '<p>Instructions could not be read. See INSTRUCTIONS.md in the plugin folder.</p>';
    }
    return substr($html, $start, $end - $start);
}
/** Canonical map key: decoded, single-spaced, trimmed. */
function jns_ssr_key($s) {
    return trim(preg_replace('/\s+/', ' ', jns_ssr_decode($s)));
}
/** Remove every entry whose key matches $key (entity/case-insensitive). */
function jns_ssr_unset_key(array &$map, $key) {
    $want = strtolower(jns_ssr_key($key));
    if ($want === '') {
        return;
    }
    foreach (array_keys($map) as $existing) {
        if (strtolower(jns_ssr_key($existing)) === $want) {
            unset($map[$existing]);
        }
    }
}
/**
 * Normalize a stored map: canonical keys, duplicates merged.
 * Pickup addresses keep the most complete address (ZIP wins);
 * origin entries merge field by field, non-empty values win.
 */
function jns_ssr_normalize_map(array $map) {
    $out = [];
    foreach ($map as $key => $value) {
        $canonical = jns_ssr_key($key);
        if ($canonical === '') {
            continue;
        }
        $match = null;
        foreach (array_keys($out) as $existing) {
            if (strtolower($existing) === strtolower($canonical)) {
                $match = $existing;
                break;
            }
        }
        if ($match === null) {
            $out[$canonical] = is_array($value)
                ? array_map(static fn($v) => is_string($v) ? jns_ssr_decode($v) : $v, $value)
                : jns_ssr_decode($value);
            continue;
        }
        if (is_array($value) && is_array($out[$match])) {
            foreach ($value as $field => $v) {
                if (is_string($v)) {
                    $v = jns_ssr_decode($v);
                }
                if ($v !== '' && $v !== null) {
                    $out[$match][$field] = $v;
                }
            }
        } elseif (is_string($value)) {
            $candidate = jns_ssr_decode($value);
            $current = (string)$out[$match];
            $score = static fn($a) => (preg_match('/\b\d{5}(-\d{4})?\b/', (string)$a) ? 1000 : 0)
                + strlen((string)$a);
            if ($score($candidate) > $score($current)) {
                $out[$match] = $candidate;
            }
        }
    }
    return $out;
}
function jns_ssr_cfg($suffix, $default = '') {
    $key = 'MODULE_SHIPPING_ZENXSHIPPING_' . $suffix;
    return defined($key) ? trim((string)constant($key)) : $default;
}

/** Read a module setting straight from the DB (always current). */
function jns_ssr_db_cfg($suffix) {
    global $db;
    $key = 'MODULE_SHIPPING_ZENXSHIPPING_' . $suffix;
    try {
        $row = $db->Execute("SELECT configuration_value FROM " . TABLE_CONFIGURATION .
            " WHERE configuration_key = '" . $db->prepare_input($key) . "' LIMIT 1");
        return $row->EOF ? null : (string)$row->fields['configuration_value'];
    } catch (Throwable $e) {
        return null;
    }
}
function jns_ssr_map($suffix) {
    $map = json_decode((string)jns_ssr_db_cfg($suffix), true);
    return is_array($map) ? jns_ssr_normalize_map($map) : [];
}
function jns_ssr_save_map($suffix, array $map) {
    global $db;
    $map = jns_ssr_normalize_map($map);
    $key = 'MODULE_SHIPPING_ZENXSHIPPING_' . $suffix;
    $value = $map === [] ? '' : json_encode($map, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (jns_ssr_db_cfg($suffix) === null) {
        $db->Execute("INSERT INTO " . TABLE_CONFIGURATION .
            " (configuration_title, configuration_key, configuration_value, configuration_description," .
            " configuration_group_id, sort_order, date_added) VALUES ('" .
            $db->prepare_input($suffix) . "', '" . $db->prepare_input($key) . "', '" .
            $db->prepare_input($value) . "', '', '6', '0', now())");
    } else {
        $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value = '" .
            $db->prepare_input($value) . "', last_modified = now()" .
            " WHERE configuration_key = '" . $db->prepare_input($key) . "'");
    }
}
/** Split "123 Main St, City, ST 12345" into fields. */
function jns_ssr_parse_address($address) {
    $address = trim(is_scalar($address) ? (string)$address : '');
    if (preg_match('/^(.*),\s*([^,]+),\s*([A-Za-z]{2})(?:\s+(\d{5}(?:-\d{4})?))?$/', $address, $m)) {
        return ['street' => trim($m[1]), 'city' => trim($m[2]),
                'state' => strtoupper($m[3]), 'zip' => $m[4] ?? ''];
    }
    return ['street' => $address, 'city' => '', 'state' => '', 'zip' => ''];
}
function jns_ssr_clean($v, $max = 120) {
    return substr(trim(preg_replace('/\s+/', ' ', jns_ssr_decode($v))), 0, $max);
}

$installed = defined('MODULE_SHIPPING_ZENXSHIPPING_STATUS');
$enabled = jns_ssr_cfg('STATUS') === 'True';
$demo = jns_ssr_cfg('DEMO_MODE', 'False') === 'True';
$hasCreds = jns_ssr_cfg('V2_API_KEY') !== '' || (jns_ssr_cfg('API_KEY') !== '' && jns_ssr_cfg('API_SECRET') !== '');

$test = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $sessionToken = is_scalar($_SESSION['securityToken'] ?? null)
        ? (string)$_SESSION['securityToken'] : '';
    if ($sessionToken === '' || !isset($_POST['securityToken'])
        || !is_scalar($_POST['securityToken'])
        || !hash_equals($sessionToken, (string)$_POST['securityToken'])) {
        $messageStack->add_session('Security token mismatch. Please try again.', 'error');
        zen_redirect(zen_href_link(FILENAME_JNS_SHIPSTATION_RATES));
    }
    $action = jns_ssr_post('jns_action');
    if ($action !== '') {
        $anchor = strpos($action, 'origin_') === 0 ? '#jns-vendor-origins' : '#jns-pickup-addresses';
        $fail = static function ($msg) use ($messageStack, $anchor) {
            $_SESSION['jns_ssr_form'] = $_POST;
            $messageStack->add_session($msg, 'error');
            zen_redirect(zen_href_link(FILENAME_JNS_SHIPSTATION_RATES) . $anchor);
        };
        if ($action === 'pickup_save' || $action === 'pickup_delete') {
            $map = jns_ssr_map('PICKUP_ADDRESSES');
            if ($action === 'pickup_delete') {
                $key = jns_ssr_clean($_POST['original_key'] ?? '');
                jns_ssr_unset_key($map, $key);
                jns_ssr_save_map('PICKUP_ADDRESSES', $map);
                $messageStack->add_session('Pickup address removed for ' . $key . '.', 'success');
            } else {
                $warehouse = jns_ssr_clean($_POST['warehouse_custom'] ?? '') !== ''
                    ? jns_ssr_clean($_POST['warehouse_custom'])
                    : jns_ssr_clean($_POST['warehouse'] ?? '');
                if ($warehouse === '__custom') {
                    $warehouse = '';
                }
                $street = jns_ssr_clean($_POST['street'] ?? '');
                $city = jns_ssr_clean($_POST['city'] ?? '', 60);
                $state = strtoupper(jns_ssr_clean($_POST['state'] ?? '', 2));
                $zip = jns_ssr_clean($_POST['zip'] ?? '', 10);
                if ($warehouse === '' || $street === '' || $city === '') {
                    $fail('Pick a warehouse and fill in the street address and city.');
                }
                if (!preg_match('/^[A-Z]{2}$/', $state)) {
                    $fail('State needs to be the 2-letter code, like FL.');
                }
                if ($zip !== '' && !preg_match('/^\d{5}(-\d{4})?$/', $zip)) {
                    $fail('ZIP needs to be 5 digits (or blank if you do not have it yet).');
                }
                $original = jns_ssr_clean($_POST['original_key'] ?? '');
                // Upsert by canonical warehouse: drop the original key
                // and any entity/case variant of the target warehouse.
                jns_ssr_unset_key($map, $original);
                jns_ssr_unset_key($map, $warehouse);
                $map[$warehouse] = $street . ', ' . $city . ', ' . $state
                    . ($zip !== '' ? ' ' . $zip : '');
                jns_ssr_save_map('PICKUP_ADDRESSES', $map);
                $messageStack->add_session('Pickup address saved for ' . $warehouse . '.', 'success');
            }
        } elseif ($action === 'origin_save' || $action === 'origin_delete') {
            $map = jns_ssr_map('ORIGIN_MAP');
            if ($action === 'origin_delete') {
                $key = jns_ssr_clean($_POST['original_key'] ?? '');
                jns_ssr_unset_key($map, $key);
                jns_ssr_save_map('ORIGIN_MAP', $map);
                $messageStack->add_session('Saved origin removed for ' . $key
                    . ' — it goes back to the origin already on file.', 'success');
            } else {
                $tag = jns_ssr_clean($_POST['tag_custom'] ?? '') !== ''
                    ? jns_ssr_clean($_POST['tag_custom'], 80)
                    : jns_ssr_clean($_POST['tag'] ?? '', 80);
                if ($tag === '__custom') {
                    $tag = '';
                }
                $name = jns_ssr_clean($_POST['name'] ?? '', 80);
                $street = jns_ssr_clean($_POST['street'] ?? '');
                $city = jns_ssr_clean($_POST['city'] ?? '', 60);
                $state = strtoupper(jns_ssr_clean($_POST['state'] ?? '', 2));
                $zip = jns_ssr_clean($_POST['zip'] ?? '', 10);
                if ($tag === '' || $city === '') {
                    $fail('Pick a Shipping tag and fill in the city it ships from.');
                }
                if (!preg_match('/^[A-Z]{2}$/', $state)) {
                    $fail('State needs to be the 2-letter code, like FL.');
                }
                if (!preg_match('/^\d{5}(-\d{4})?$/', $zip)) {
                    $fail('ZIP needs to be 5 digits — the quotes rate from that ZIP.');
                }
                $original = jns_ssr_clean($_POST['original_key'] ?? '', 80);
                $entry = [];
                foreach ([$original, $tag] as $candidate) {
                    foreach ($map as $existingKey => $existing) {
                        if (strtolower(jns_ssr_key($existingKey)) === strtolower(jns_ssr_key($candidate))
                            && is_array($existing)) {
                            $entry = $existing;
                            break 2;
                        }
                    }
                }
                jns_ssr_unset_key($map, $original);
                jns_ssr_unset_key($map, $tag);
                $entry['name'] = $name !== '' ? $name : $tag;
                $entry['address'] = $street;
                $entry['city'] = $city;
                $entry['state'] = $state;
                $entry['postcode'] = $zip;
                $map[$tag] = $entry;
                jns_ssr_save_map('ORIGIN_MAP', $map);
                $messageStack->add_session('Ship-from origin saved for ' . $tag . '.', 'success');
            }
        } elseif ($action === 'migrate' || $action === 'rule_save' || $action === 'rule_delete'
            || $action === 'pickup_region_save' || $action === 'processing_save'
            || $action === 'processing_delete' || $action === 'box_save' || $action === 'box_delete') {
            jns_ssr_load_module();
            $esc = static fn($v) => jns_ssr_esc($v);
            if ($action === 'migrate') {
                if (!class_exists('zenxshipping')) {
                    $fail('Shipping module file not found.');
                }
                $module = new zenxshipping();
                $counts = $module->migrateLegacyData();
                if (empty($counts['legacy_found'])) {
                    $messageStack->add_session('No existing configured shipping data found to migrate. zenX Shipping tables are ready for manual entry below.', 'warning');
                } else {
                    $messageStack->add_session('Migration complete: ' . $counts['methods'] . ' methods, '
                        . $counts['tag_methods'] . ' tag links, ' . $counts['regions'] . ' regions, '
                        . $counts['carrier_configs'] . ' carrier configs, ' . $counts['origins'] . ' origins, '
                        . $counts['processing'] . ' processing rows, ' . $counts['boxes'] . ' boxes, '
                        . $counts['pickup_addresses'] . ' pickup addresses. Quoting now uses zenX-owned data only.', 'success');
                }
                $anchor = '#jns-migration';
            } elseif ($action === 'rule_save' || $action === 'rule_delete') {
                $ref = (int)jns_ssr_post('method_ref', '0');
                if ($action === 'rule_delete') {
                    if ($ref > 0) {
                        $db->Execute("DELETE FROM " . jns_ssr_table('regions') . " WHERE method_ref = " . $ref);
                        $db->Execute("DELETE FROM " . jns_ssr_table('carrier_configs') . " WHERE method_ref = " . $ref);
                        $db->Execute("DELETE FROM " . jns_ssr_table('tag_methods') . " WHERE method_ref = " . $ref);
                        $db->Execute("DELETE FROM " . jns_ssr_table('methods') . " WHERE method_ref = " . $ref);
                    }
                    $messageStack->add_session('Shipping rule deleted.', 'success');
                } else {
                    $title = jns_ssr_clean($_POST['admin_title'] ?? '', 120);
                    $tag = jns_ssr_clean($_POST['tag'] ?? '', 80);
                    $rates = jns_ssr_clean($_POST['table_of_rates'] ?? '', 255);
                    $postcodes = jns_ssr_clean($_POST['countries_postcodes'] ?? '', 500);
                    $enabledRule = !empty($_POST['enabled']) ? 1 : 0;
                    if ($title === '' || $tag === '') {
                        $fail('Give the rule a name and a Shipping tag.');
                    }
                    if ($rates !== '' && !preg_match(
                        '/^(\*|[0-9]*\.?[0-9]+)(\s*-\s*(\*|[0-9]*\.?[0-9]+))?\s*:\s*(ups|fedex|usps|freightquote)(\s*,\s*(\*|[0-9]*\.?[0-9]+)(\s*-\s*(\*|[0-9]*\.?[0-9]+))?\s*:\s*(ups|fedex|usps|freightquote))*$/i',
                        $rates)) {
                        $fail('Rate table needs entries like 5:usps,5-150:ups,150-*:freightquote.');
                    }
                    if ($postcodes !== '' && !preg_match('/^[A-Za-z0-9:,!\- ]+$/', $postcodes)) {
                        $fail('Postcodes list has unexpected characters.');
                    }
                    if ($ref <= 0) {
                        $row = $db->Execute("SELECT COALESCE(MAX(method_ref), 0) + 1 AS n FROM " . jns_ssr_table('methods'));
                        $ref = (int)$row->fields['n'];
                        $db->Execute("INSERT INTO " . jns_ssr_table('methods') . " (method_ref, admin_title, method_title, enabled) VALUES ("
                            . $ref . ", '" . $esc($title) . "', '', " . $enabledRule . ")");
                        $db->Execute("INSERT INTO " . jns_ssr_table('regions') . " (method_ref, region, region_title, countries_postcodes, table_of_rates) VALUES ("
                            . $ref . ", 1, '', '" . $esc($postcodes) . "', '" . $esc($rates) . "')");
                    } else {
                        $db->Execute("UPDATE " . jns_ssr_table('methods') . " SET admin_title = '" . $esc($title)
                            . "', enabled = " . $enabledRule . " WHERE method_ref = " . $ref);
                        $regionId = (int)jns_ssr_post('region_id', '0');
                        if ($regionId > 0) {
                            $db->Execute("UPDATE " . jns_ssr_table('regions') . " SET table_of_rates = '" . $esc($rates)
                                . "', countries_postcodes = '" . $esc($postcodes) . "' WHERE id = " . $regionId);
                        }
                    }
                    $db->Execute("INSERT IGNORE INTO " . jns_ssr_table('tag_methods') . " (tag, method_ref) VALUES ('"
                        . $esc($tag) . "', " . $ref . ")");
                    $messageStack->add_session('Shipping rule saved for ' . $tag . '.', 'success');
                }
                $anchor = '#jns-carrier-rules';
            } elseif ($action === 'pickup_region_save') {
                $regionId = (int)jns_ssr_post('region_id', '0');
                $ref = (int)jns_ssr_post('method_ref', '0');
                $postcodes = jns_ssr_clean($_POST['countries_postcodes'] ?? '', 2000);
                if ($postcodes !== '' && !preg_match('/^[A-Za-z0-9:,!\- ]+$/', $postcodes)) {
                    $fail('Customer ZIP list has unexpected characters.');
                }
                $address = jns_ssr_clean($_POST['address'] ?? '', 255);
                $enabledPickup = !empty($_POST['enabled']) ? 1 : 0;
                if ($regionId > 0) {
                    $db->Execute("UPDATE " . jns_ssr_table('regions') . " SET countries_postcodes = '" . $esc($postcodes)
                        . "', address = '" . $esc($address) . "' WHERE id = " . $regionId);
                }
                if ($ref > 0) {
                    $db->Execute("UPDATE " . jns_ssr_table('methods') . " SET enabled = " . $enabledPickup
                        . " WHERE method_ref = " . $ref);
                }
                $messageStack->add_session('Pickup warehouse saved.', 'success');
                $anchor = '#jns-pickup-regions';
            } elseif ($action === 'processing_save' || $action === 'processing_delete') {
                $tag = jns_ssr_clean($_POST['tag'] ?? '', 80);
                $carrier = strtolower(jns_ssr_clean($_POST['carrier'] ?? '', 20));
                if (!in_array($carrier, ['', 'ups', 'fedex', 'usps', 'freightquote'], true)) {
                    $fail('Pick a carrier from the list.');
                }
                if ($action === 'processing_delete') {
                    $db->Execute("DELETE FROM " . jns_ssr_table('processing') . " WHERE tag = '" . $esc($tag)
                        . "' AND carrier = '" . $esc($carrier) . "'");
                    $messageStack->add_session('Processing days removed for ' . $tag . '.', 'success');
                } else {
                    $days = max(0, min(30, (int)jns_ssr_post('days', '0')));
                    if ($tag === '') {
                        $fail('Pick a Shipping tag for processing days.');
                    }
                    $db->Execute("INSERT INTO " . jns_ssr_table('processing') . " (tag, carrier, days) VALUES ('"
                        . $esc($tag) . "', '" . $esc($carrier) . "', " . $days . ")"
                        . " ON DUPLICATE KEY UPDATE days = VALUES(days)");
                    $messageStack->add_session('Processing days saved for ' . $tag . '.', 'success');
                }
                $anchor = '#jns-processing';
            } else { // box_save / box_delete
                $boxId = (int)jns_ssr_post('box_id', '0');
                if ($action === 'box_delete') {
                    if ($boxId > 0) {
                        $db->Execute("DELETE FROM " . jns_ssr_table('boxes') . " WHERE id = " . $boxId);
                    }
                    $messageStack->add_session('Box deleted.', 'success');
                } else {
                    $title = jns_ssr_clean($_POST['title'] ?? '', 100);
                    $length = max(0.0, min(1000.0, (float)jns_ssr_post('length', '0')));
                    $width = max(0.0, min(1000.0, (float)jns_ssr_post('width', '0')));
                    $height = max(0.0, min(1000.0, (float)jns_ssr_post('height', '0')));
                    $weight = max(0.0, min(10000.0, (float)jns_ssr_post('weight', '0')));
                    $status = !empty($_POST['status']) ? 1 : 0;
                    if ($title === '' || $length <= 0 || $width <= 0 || $height <= 0) {
                        $fail('Box needs a name and length/width/height.');
                    }
                    $volume = $length * $width * $height;
                    if ($boxId > 0) {
                        $db->Execute("UPDATE " . jns_ssr_table('boxes') . " SET title = '" . $esc($title)
                            . "', length = " . $length . ", width = " . $width . ", height = " . $height
                            . ", weight = " . $weight . ", volume = " . $volume . ", status = " . $status
                            . " WHERE id = " . $boxId);
                    } else {
                        $db->Execute("INSERT INTO " . jns_ssr_table('boxes') . " (title, length, width, height, weight, volume, box_type, status) VALUES ('"
                            . $esc($title) . "', " . $length . ", " . $width . ", " . $height . ", "
                            . $weight . ", " . $volume . ", 'custom_box', " . $status . ")");
                    }
                    $messageStack->add_session('Box saved: ' . $title . '.', 'success');
                }
                $anchor = '#jns-boxes';
            }
        }
        unset($_SESSION['jns_ssr_form']);
        zen_redirect(zen_href_link(FILENAME_JNS_SHIPSTATION_RATES) . $anchor);
    }
    $zip = substr(preg_replace('/[^0-9]/', '', jns_ssr_post('zip')), 0, 5);
    $state = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', jns_ssr_post('state')), 0, 2));
    $packages = [];
    $count = max(1, min(20, (int)jns_ssr_post('packages', '1')));
    for ($i = 0; $i < $count; $i++) {
        $packages[] = [
            'weight' => max(0.01, min(10000.0, (float)jns_ssr_post('weight', '10'))),
            'length' => max(0.0, min(1000.0, (float)jns_ssr_post('length', '0'))),
            'width' => max(0.0, min(1000.0, (float)jns_ssr_post('width', '0'))),
            'height' => max(0.0, min(1000.0, (float)jns_ssr_post('height', '0'))),
        ];
    }
    // Load the shipping module class from the plugin (catalog side).
    jns_ssr_load_module();
    if (class_exists('zenxshipping') && $zip !== '') {
        $module = new zenxshipping();
        $dest = [
            'postcode' => $zip,
            'city' => trim(jns_ssr_clean(jns_ssr_post('city'), 60)),
            'state' => $state,
            'country' => 'US',
            'residential' => empty($_POST['commercial']),
            'freight_location' => isset($_POST['freight_location'])
                ? max(0, min(4, (int)jns_ssr_post('freight_location', '0')))
                : (!empty($_POST['commercial']) ? 1 : 0),
            'freight_inside' => !empty($_POST['freight_inside']),
        ];
        $type = jns_ssr_post('type', 'parcel') === 'freight' ? 'freight' : 'parcel';
        $tag = jns_ssr_clean(jns_ssr_post('tag'), 80);
        $vendor = jns_ssr_clean(jns_ssr_post('vendor'), 80);
        $origin = $tag !== '' || $vendor !== ''
            ? $module->resolveOrigin($tag, $vendor, 1, $type === 'freight')
            : $module->storeOrigin();
        $group = [
            'type' => $type, 'origin' => $origin,
            'label' => $vendor !== '' ? $vendor : ($tag !== '' ? $tag : 'Store'),
            'vendor' => $vendor,
            'tags' => $tag !== '' ? [$tag => true] : ['Stock' => true],
            'packages' => $packages,
            'weight' => array_sum(array_column($packages, 'weight')),
            'units' => count($packages),
            'subtotal' => 0, 'has_flooring' => false, 'flooring_cartons' => 0,
            'freight_class' => trim(jns_ssr_clean(jns_ssr_post('freight_class', '50'), 10)),
            'nmfc' => '', 'pallet_qty' => 0,
            'protect_from_freezing' => !empty($_POST['protect_from_freezing']),
        ];
        $rules = $module->carrierRules($group, $dest);
        $group['carrier_rules'] = $rules;
        if ($rules !== null && $type === 'parcel'
            && !array_intersect($rules['carriers'], ['ups', 'fedex', 'usps'])
            && in_array('freightquote', $rules['carriers'], true)) {
            $type = 'freight';
            $group['type'] = 'freight';
        }
        $rates = $type === 'freight'
            ? $module->quoteFreightGroup($group, $dest)
            : $module->quoteParcelGroup($group, $dest);
        // Store pickup + vendor local pickup (zenX Shipping) for this ZIP.
        $pickupRates = $module->storePickupRates($dest)
            + $module->vendorPickupRates($group, $dest);
        $totals = [];
        if ($rates === null && $pickupRates === []) {
            $totals['error'] = ['name' => 'API call failed — check v2 API key, carriers / freight provider connected in ShipStation', 'cost' => null];
        } else {
            $totals = $pickupRates + ($rates ?? []);
        }
        uasort($totals, static fn($a, $b) => ($a['cost'] ?? PHP_FLOAT_MAX) <=> ($b['cost'] ?? PHP_FLOAT_MAX));
        $markup = max(0.0, (float)jns_ssr_cfg('MARKUP_PERCENT', '0'));
        $handling = max(0.0, (float)jns_ssr_cfg('HANDLING_FEE', '0'));
        $test = ['zip' => $zip, 'state' => $state, 'packages' => $packages, 'module' => $module, 'group' => $group,
                 'rows' => $totals, 'markup' => $markup, 'handling' => $handling, 'origin' => $origin, 'type' => $type,
                 'rules' => $rules, 'tag' => $tag];
    }
}
/* ---- Vendor pickup addresses + vendor ship-from origins (managers) ---- */
$pickupMap = jns_ssr_map('PICKUP_ADDRESSES');
$originMap = jns_ssr_map('ORIGIN_MAP');
$formFlash = $_SESSION['jns_ssr_form'] ?? [];
unset($_SESSION['jns_ssr_form']);

// Load the shipping module class (catalog side) for address/origin lookups.
jns_ssr_load_module();
$ssrModule = ($installed && class_exists('zenxshipping')) ? new zenxshipping() : null;

// Every enabled vendor pickup warehouse.
$warehouses = [];
try {
    $rows = $db->Execute(
        "SELECT DISTINCT m.admin_title AS admin_title, rc.region_title AS region_title," .
        " m.method_title AS method_title, rc.method_ref AS method, rc.address AS region_address" .
        " FROM " . jns_ssr_table('methods') . " m" .
        " JOIN " . jns_ssr_table('regions') . " rc ON rc.method_ref = m.method_ref" .
        " WHERE m.enabled = 1" .
        " AND (m.admin_title LIKE 'Vendor Pickup%' OR m.admin_title LIKE '% - Local')" .
        " AND m.admin_title NOT LIKE 'Stock%' ORDER BY rc.region_title, m.admin_title"
    );
    while (!$rows->EOF) {
        $f = $rows->fields;
        $region = jns_ssr_key($f['region_title'] ?? '');
        $adminTitle = jns_ssr_key($f['admin_title']);
        $vendor = trim(preg_replace('/^Vendor Pickup\s*-\s*/i', '', $adminTitle));
        $vendor = trim(preg_replace('/\s*-\s*Local$/i', '', $vendor));
        $key = $region !== '' ? $region : $adminTitle;
        if (!isset($warehouses[$key])) {
            $cityGuess = $region;
            foreach (array_unique([$vendor]) as $prefix) {
                if ($prefix !== '' && stripos($cityGuess, $prefix) === 0) {
                    $cityGuess = trim(substr($cityGuess, strlen($prefix)));
                    break;
                }
            }
            $tags = [];
            try {
                $tagRows = $db->Execute(
                    "SELECT tag AS field_value FROM " . jns_ssr_table('tag_methods') .
                    " WHERE method_ref = " . (int)$f['method']);
                while (!$tagRows->EOF) {
                    $tags[] = (string)$tagRows->fields['field_value'];
                    $tagRows->MoveNext();
                }
            } catch (Throwable $e) {
            }
            $resolved = $ssrModule !== null
                ? $ssrModule->vendorPickupAddress(
                    ['region_title' => $region, 'admin_title' => $adminTitle,
                     'region_address' => (string)($f['region_address'] ?? ''),
                     'method_title' => (string)($f['method_title'] ?? '')], $tags)
                : '';
            $warehouses[$key] = [
                'key' => $key, 'label' => $region !== '' ? $region : $vendor,
                'vendor' => $vendor, 'city_guess' => $cityGuess,
                'resolved' => $resolved,
                'saved' => (static function () use ($pickupMap, $key) { foreach (array_keys($pickupMap) as $k) { if (strtolower($k) === strtolower($key)) { return true; } } return false; })(),
            ];
        }
        $rows->MoveNext();
    }
} catch (Throwable $e) {
    $warehouses = [];
}

// Every Shipping tag in use, with its current effective ship-from origin.
$shippingTags = [];
$tagQueries = ["SELECT DISTINCT tag AS tag FROM " . jns_ssr_table('tag_methods')];
if (jns_ssr_column_exists(TABLE_PRODUCTS, 'Shipping')) {
    $tagQueries[] = "SELECT DISTINCT Shipping AS tag FROM " . TABLE_PRODUCTS
        . " WHERE Shipping <> '' AND Shipping IS NOT NULL";
}
foreach ($tagQueries as $sql) {
    try {
        $rows = $db->Execute($sql);
        while (!$rows->EOF) {
            $tag = jns_ssr_key($rows->fields['tag']);
            if ($tag !== '') {
                $shippingTags[$tag] = true;
            }
            $rows->MoveNext();
        }
    } catch (Throwable $e) {
    }
}
$shippingTags = array_keys($shippingTags);
sort($shippingTags, SORT_NATURAL | SORT_FLAG_CASE);
$effectiveOrigins = [];
if ($ssrModule !== null) {
    foreach ($shippingTags as $tag) {
        $origin = $ssrModule->resolveOrigin($tag, '', strcasecmp($tag, 'Stock') === 0 ? 0 : 1, false);
        $source = (string)($origin['source'] ?? '');
        $effectiveOrigins[$tag] = [
            'origin' => $origin,
            'where' => $source === 'ORIGIN_MAP' ? 'Saved here'
                : (strpos($source, 'store') === 0 ? 'Store' : 'zenX Shipping origins'),
        ];
    }
}
$storeOrigin = $ssrModule !== null ? $ssrModule->storeOrigin() : null;

?>
<!doctype html>
<html <?php echo HTML_PARAMS; ?>>
<head>
<meta charset="<?php echo CHARSET; ?>">
<title>zenX Shipping</title>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<div class="container-fluid">
<h1>zenX Shipping</h1>
<p>Everything through ShipStation API <strong>v2</strong>: parcel rates,
LTL freight quotes, and vendor ship-from origins (zenX-owned origins,
managed below). Flooring carton and free-shipping rules are built in, and
<strong>carrier rules</strong>: each Shipping
tag only shows the carriers/services chosen for it for its weight and
destination (e.g. a light-parcel tag USPS only up to 5 lb, UPS
Ground only; FedEx tags = Ground/Home only; freight-only tags =
freight only), and <strong>vendor local pickup</strong> is offered free
at the vendor warehouse when the customer ZIP is in its pickup region. Quote only — labels/freight are still bought/booked
in ShipStation.</p>

<div class="alert alert-info" style="border-left:5px solid #1b4f72;border-radius:12px">
<strong>ShipStation account required.</strong> <?php echo jns_ssr_e('zenX Shipping requires a ShipStation account. Connect your carriers in ShipStation first. Classic mode uses a ShipStation API key + secret and quotes parcel only (UPS/FedEx/USPS). Version 2 uses a ShipStation v2 API key and can quote parcel + freight; freight also requires a connected freight provider in ShipStation. Demo mode shows sample rates and does not need an account.'); ?>
</div>

<?php if (!$installed) { ?>
<div class="alert alert-warning">Shipping module not installed yet. Go to
<strong>Modules &gt; Shipping</strong>, install <strong>zenX Shipping</strong>,
enter your v2 API key and store origin, then enable it. To try it
first with sample rates, turn on <strong>Demo Mode</strong> instead of entering
credentials.</div>
<?php } elseif ($demo) { ?>
<div class="alert alert-warning"><strong>Demo mode is on</strong> — checkout and
the test below use clearly labelled sample rates, no API call. Never leave
demo mode on in a live store.</div>
<?php } elseif (!$hasCreds) { ?>
<div class="alert alert-warning">No v2 API key entered yet. In ShipStation:
<strong>Settings &gt; Account &gt; API Settings &gt; API Version V2 &gt;
Generate API Key</strong> — copy it into Modules &gt; Shipping &gt;
zenX Shipping. Freight also needs a freight provider connected in
ShipStation.</div>
<?php } elseif ($enabled) { ?>
<div class="alert alert-success">zenX Shipping is on with live credentials.</div>
<?php } else { ?>
<div class="alert alert-info">Credentials entered, module currently disabled in
Modules &gt; Shipping.</div>
<?php } ?>

<div class="jns-jumpbar" style="display:flex;flex-wrap:wrap;gap:8px;margin:16px 0">
<a class="btn btn-primary" href="#jns-instructions" style="border-radius:999px;padding:10px 18px;font-size:16px">📖 Instructions</a>
<a class="btn btn-default" href="#jns-pickup-addresses" style="border-radius:999px;padding:10px 16px">Pickup addresses</a>
<a class="btn btn-default" href="#jns-vendor-origins" style="border-radius:999px;padding:10px 16px">Vendor origins</a>
<a class="btn btn-default" href="#jns-carrier-rules" style="border-radius:999px;padding:10px 16px">Carrier rules</a>
<a class="btn btn-default" href="#jns-pickup-regions" style="border-radius:999px;padding:10px 16px">Pickup warehouses</a>
<a class="btn btn-default" href="#jns-processing" style="border-radius:999px;padding:10px 16px">Processing days</a>
<a class="btn btn-default" href="#jns-boxes" style="border-radius:999px;padding:10px 16px">Boxes</a>
<a class="btn btn-default" href="#jns-test-quote" style="border-radius:999px;padding:10px 16px">Test a quote</a>
</div>

<style>
.jns-mgr{background:#fff;border:1px solid #d7e3ee;border-left:5px solid #1b4f72;border-radius:14px;padding:16px 18px;margin:18px 0;box-shadow:0 2px 10px rgba(27,79,114,.08)}
.jns-mgr h2{margin-top:0;color:#1b4f72}
.jns-mgr .jns-add-btn{font-size:16px;padding:10px 18px;border-radius:999px}
.jns-mgr .jns-card{border:1px solid #d7e3ee;border-radius:12px;padding:12px 14px;margin:12px 0;background:#f7fafc}
.jns-mgr .jns-fields{display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end}
.jns-mgr .jns-fields label{flex:1 1 150px;margin:0}
.jns-mgr .jns-fields label.jns-wide{flex:2 1 240px}
.jns-mgr .jns-fields label.jns-narrow{flex:0 1 90px}
.jns-mgr input,.jns-mgr select{min-height:42px;font-size:15px}
.jns-mgr .jns-actions{display:flex;gap:8px;flex-wrap:wrap}
.jns-mgr .btn{min-height:42px;border-radius:999px;padding:8px 16px}
.jns-mgr table{width:100%}
.jns-mgr details{margin-top:12px}
.jns-mgr summary{cursor:pointer;font-weight:700;color:#1b4f72;padding:8px 0;font-size:15px}
.jns-mgr .jns-badge{display:inline-block;border-radius:999px;padding:2px 10px;font-size:12px;font-weight:700;background:#e8f1f8;color:#1b4f72}
.jns-mgr .jns-badge.jns-none{background:#fdecea;color:#922b21}
.jns-mgr .jns-badge.jns-saved{background:#e6f4ea;color:#146c43}
.jns-mgr .jns-filter{max-width:320px;margin:6px 0 10px}
</style>

<div class="jns-mgr" id="jns-pickup-addresses">
<h2>Vendor pickup addresses</h2>
<p>The street address customers see under a vendor pickup option, so they know
where to go. Pick the warehouse, type the address, save — no codes or text
blobs. Warehouses that already show an address keep showing it; saving one
here just sets (or fixes) that warehouse's address.</p>
<button type="button" class="btn btn-primary jns-add-btn" id="jns-pickup-add-btn">＋ Add pickup address</button>
<div class="jns-card" id="jns-pickup-add"<?php echo empty($formFlash) || ($formFlash['jns_action'] ?? '') !== 'pickup_save' ? ' style="display:none"' : ''; ?>>
<form method="post" autocomplete="off" action="<?php echo zen_href_link(FILENAME_JNS_SHIPSTATION_RATES); ?>">
<input type="hidden" name="securityToken" value="<?php echo jns_ssr_e($_SESSION['securityToken'] ?? ''); ?>">
<input type="hidden" name="jns_action" value="pickup_save">
<input type="hidden" name="original_key" id="jns-pickup-original" value="<?php echo jns_ssr_e($formFlash['original_key'] ?? ''); ?>">
<div class="jns-fields">
<label class="jns-wide">Warehouse
<select class="form-control" name="warehouse" id="jns-pickup-warehouse">
<option value="">— pick a warehouse —</option>
<?php foreach ($warehouses as $w) { $saved = null; foreach ($pickupMap as $mk => $mv) { if (strtolower($mk) === strtolower($w['key'])) { $saved = $mv; break; } } $parts = $saved !== null ? jns_ssr_parse_address($saved) : ['street' => '', 'city' => $w['city_guess'], 'state' => '', 'zip' => '']; ?>
<option value="<?php echo jns_ssr_e($w['key']); ?>"
 data-street="<?php echo jns_ssr_e($parts['street']); ?>" data-city="<?php echo jns_ssr_e($parts['city']); ?>"
 data-state="<?php echo jns_ssr_e($parts['state']); ?>" data-zip="<?php echo jns_ssr_e($parts['zip']); ?>"
 data-saved="<?php echo $saved !== null ? '1' : ''; ?>"
<?php echo (($formFlash['warehouse'] ?? '') === $w['key']) ? ' selected' : ''; ?>><?php echo jns_ssr_e($w['label']); ?><?php echo $saved !== null ? ' (address saved)' : ($w['resolved'] !== '' ? ' (address on file)' : ' (no address yet)'); ?></option>
<?php } ?>
<option value="__custom">Other warehouse (type it below)</option>
</select></label>
<label class="jns-wide">Other warehouse name (only if picked above)
<input class="form-control" name="warehouse_custom" id="jns-pickup-custom" placeholder="e.g. Vendor Tampa" value="<?php echo jns_ssr_e($formFlash['warehouse_custom'] ?? ''); ?>"></label>
</div>
<div class="jns-fields">
<label class="jns-wide">Street address
<input class="form-control" name="street" id="jns-pickup-street" placeholder="e.g. 123 Main St Ste 200" value="<?php echo jns_ssr_e($formFlash['street'] ?? ''); ?>"></label>
<label>City<input class="form-control" name="city" id="jns-pickup-city" value="<?php echo jns_ssr_e($formFlash['city'] ?? ''); ?>"></label>
<label class="jns-narrow">State<input class="form-control" name="state" id="jns-pickup-state" maxlength="2" placeholder="FL" value="<?php echo jns_ssr_e($formFlash['state'] ?? ''); ?>"></label>
<label class="jns-narrow">ZIP<input class="form-control" name="zip" id="jns-pickup-zip" placeholder="ZIP" value="<?php echo jns_ssr_e($formFlash['zip'] ?? ''); ?>"></label>
<div class="jns-actions"><button class="btn btn-success" type="submit">Save address</button></div>
</div>
<p style="margin:8px 0 0;color:#5d6d7e">ZIP can be left blank if you don't have it yet — add it later by editing the row below.</p>
</form>
</div>

<?php if ($pickupMap === []) { ?>
<p style="margin-top:12px">No pickup addresses saved here yet. Warehouses with an address
already on file still show it to customers.</p>
<?php } ?>
<?php foreach ($pickupMap as $key => $address) { $parts = jns_ssr_parse_address($address); ?>
<div class="jns-card">
<form method="post" autocomplete="off" action="<?php echo zen_href_link(FILENAME_JNS_SHIPSTATION_RATES); ?>">
<input type="hidden" name="securityToken" value="<?php echo jns_ssr_e($_SESSION['securityToken'] ?? ''); ?>">
<input type="hidden" name="jns_action" value="pickup_save">
<input type="hidden" name="original_key" value="<?php echo jns_ssr_e($key); ?>">
<div class="jns-fields">
<label class="jns-wide">Warehouse
<select class="form-control" name="warehouse">
<?php $known = isset($warehouses[$key]); if (!$known) { ?>
<option value="<?php echo jns_ssr_e($key); ?>" selected><?php echo jns_ssr_e($key); ?></option>
<?php } foreach ($warehouses as $w) { ?>
<option value="<?php echo jns_ssr_e($w['key']); ?>"<?php echo $w['key'] === $key ? ' selected' : ''; ?>><?php echo jns_ssr_e($w['label']); ?></option>
<?php } ?>
</select></label>
<label class="jns-wide">Street address<input class="form-control" name="street" value="<?php echo jns_ssr_e($parts['street']); ?>"></label>
<label>City<input class="form-control" name="city" value="<?php echo jns_ssr_e($parts['city']); ?>"></label>
<label class="jns-narrow">State<input class="form-control" name="state" maxlength="2" value="<?php echo jns_ssr_e($parts['state']); ?>"></label>
<label class="jns-narrow">ZIP<input class="form-control" name="zip" value="<?php echo jns_ssr_e($parts['zip']); ?>"></label>
<div class="jns-actions">
<button class="btn btn-primary" type="submit">Save</button>
<button class="btn btn-danger jns-delete" type="submit" name="jns_action" value="pickup_delete">Delete</button>
</div>
</div>
</form>
</div>
<?php } ?>

<details>
<summary>See every pickup warehouse and the address customers see</summary>
<input class="form-control jns-filter" type="search" placeholder="Filter warehouses…" data-jns-filter="jns-warehouse-table">
<table class="table table-striped" id="jns-warehouse-table">
<tr><th>Warehouse</th><th>Address customers see</th><th></th><th></th></tr>
<?php foreach ($warehouses as $w) { ?>
<tr>
<td><strong><?php echo jns_ssr_e($w['label']); ?></strong></td>
<td><?php echo $w['resolved'] !== '' ? '📍 ' . jns_ssr_e($w['resolved']) : '<em>none yet</em>'; ?></td>
<td><?php if ($w['saved']) { ?><span class="jns-badge jns-saved">Saved here</span><?php } elseif ($w['resolved'] !== '') { ?><span class="jns-badge">Already on file</span><?php } else { ?><span class="jns-badge jns-none">No address yet</span><?php } ?></td>
<td><button type="button" class="btn btn-default jns-pickup-edit" data-warehouse="<?php echo jns_ssr_e($w['key']); ?>"><?php echo $w['saved'] || $w['resolved'] !== '' ? 'Edit' : 'Add'; ?></button></td>
</tr>
<?php } ?>
</table>
</details>
</div>

<div class="jns-mgr" id="jns-vendor-origins">
<h2>Vendor ship-from origins</h2>
<p>Where each vendor ships from — the quotes rate from that city and ZIP.
Most are already on file and keep working as they are. Save one here only to
set it or fix it; a saved origin stays even if the old setup goes away.
<?php if ($storeOrigin !== null) { ?>Store stock ships from
<strong><?php echo jns_ssr_e(trim($storeOrigin['city'] . ', ' . $storeOrigin['state'] . ' ' . $storeOrigin['postcode'])); ?></strong>
(the Store Origin fields in the module settings).<?php } ?></p>
<button type="button" class="btn btn-primary jns-add-btn" id="jns-origin-add-btn">＋ Add vendor origin</button>
<div class="jns-card" id="jns-origin-add"<?php echo empty($formFlash) || ($formFlash['jns_action'] ?? '') !== 'origin_save' ? ' style="display:none"' : ''; ?>>
<form method="post" autocomplete="off" action="<?php echo zen_href_link(FILENAME_JNS_SHIPSTATION_RATES); ?>">
<input type="hidden" name="securityToken" value="<?php echo jns_ssr_e($_SESSION['securityToken'] ?? ''); ?>">
<input type="hidden" name="jns_action" value="origin_save">
<input type="hidden" name="original_key" id="jns-origin-original" value="<?php echo jns_ssr_e($formFlash['original_key'] ?? ''); ?>">
<div class="jns-fields">
<label class="jns-wide">Shipping tag / vendor
<select class="form-control" name="tag" id="jns-origin-tag">
<option value="">— pick a tag —</option>
<?php foreach ($shippingTags as $tag) { $eff = $effectiveOrigins[$tag]['origin'] ?? null; ?>
<option value="<?php echo jns_ssr_e($tag); ?>"
 data-name="<?php echo jns_ssr_e($eff['name'] ?? $tag); ?>" data-street="<?php echo jns_ssr_e($eff['address'] ?? ''); ?>"
 data-city="<?php echo jns_ssr_e($eff['city'] ?? ''); ?>" data-state="<?php echo jns_ssr_e($eff['state'] ?? ''); ?>"
 data-zip="<?php echo jns_ssr_e($eff['postcode'] ?? ''); ?>"
<?php echo (($formFlash['tag'] ?? '') === $tag) ? ' selected' : ''; ?>><?php echo jns_ssr_e($tag); ?><?php echo (static function () use ($originMap, $tag) { foreach (array_keys($originMap) as $k) { if (strtolower($k) === strtolower($tag)) { return true; } } return false; })() ? ' (saved here)' : ''; ?></option>
<?php } ?>
<option value="__custom">Other tag (type it below)</option>
</select></label>
<label class="jns-wide">Other tag (only if picked above)
<input class="form-control" name="tag_custom" id="jns-origin-custom" value="<?php echo jns_ssr_e($formFlash['tag_custom'] ?? ''); ?>"></label>
<label>Warehouse name<input class="form-control" name="name" id="jns-origin-name" value="<?php echo jns_ssr_e($formFlash['name'] ?? ''); ?>"></label>
</div>
<div class="jns-fields">
<label class="jns-wide">Street address (optional)
<input class="form-control" name="street" id="jns-origin-street" value="<?php echo jns_ssr_e($formFlash['street'] ?? ''); ?>"></label>
<label>City<input class="form-control" name="city" id="jns-origin-city" value="<?php echo jns_ssr_e($formFlash['city'] ?? ''); ?>"></label>
<label class="jns-narrow">State<input class="form-control" name="state" id="jns-origin-state" maxlength="2" placeholder="FL" value="<?php echo jns_ssr_e($formFlash['state'] ?? ''); ?>"></label>
<label class="jns-narrow">ZIP<input class="form-control" name="zip" id="jns-origin-zip" value="<?php echo jns_ssr_e($formFlash['zip'] ?? ''); ?>"></label>
<div class="jns-actions"><button class="btn btn-success" type="submit">Save origin</button></div>
</div>
</form>
</div>

<?php if ($originMap === []) { ?>
<p style="margin-top:12px">No origins saved here yet — every tag below is using the
origin already on file, and that keeps working.</p>
<?php } ?>
<?php foreach ($originMap as $key => $entry) { if (!is_array($entry)) { continue; } ?>
<div class="jns-card">
<form method="post" autocomplete="off" action="<?php echo zen_href_link(FILENAME_JNS_SHIPSTATION_RATES); ?>">
<input type="hidden" name="securityToken" value="<?php echo jns_ssr_e($_SESSION['securityToken'] ?? ''); ?>">
<input type="hidden" name="jns_action" value="origin_save">
<input type="hidden" name="original_key" value="<?php echo jns_ssr_e($key); ?>">
<div class="jns-fields">
<label class="jns-wide">Shipping tag / vendor
<select class="form-control" name="tag">
<?php if (!in_array($key, $shippingTags, true)) { ?>
<option value="<?php echo jns_ssr_e($key); ?>" selected><?php echo jns_ssr_e($key); ?></option>
<?php } foreach ($shippingTags as $tag) { ?>
<option value="<?php echo jns_ssr_e($tag); ?>"<?php echo $tag === $key ? ' selected' : ''; ?>><?php echo jns_ssr_e($tag); ?></option>
<?php } ?>
</select></label>
<label>Warehouse name<input class="form-control" name="name" value="<?php echo jns_ssr_e($entry['name'] ?? $key); ?>"></label>
<label class="jns-wide">Street address (optional)<input class="form-control" name="street" value="<?php echo jns_ssr_e($entry['address'] ?? ''); ?>"></label>
<label>City<input class="form-control" name="city" value="<?php echo jns_ssr_e($entry['city'] ?? ''); ?>"></label>
<label class="jns-narrow">State<input class="form-control" name="state" maxlength="2" value="<?php echo jns_ssr_e($entry['state'] ?? ''); ?>"></label>
<label class="jns-narrow">ZIP<input class="form-control" name="zip" value="<?php echo jns_ssr_e($entry['postcode'] ?? ''); ?>"></label>
<div class="jns-actions">
<button class="btn btn-primary" type="submit">Save</button>
<button class="btn btn-danger jns-delete" type="submit" name="jns_action" value="origin_delete">Delete</button>
</div>
</div>
</form>
</div>
<?php } ?>

<details>
<summary>See where every tag ships from right now</summary>
<input class="form-control jns-filter" type="search" placeholder="Filter tags…" data-jns-filter="jns-origin-table">
<table class="table table-striped" id="jns-origin-table">
<tr><th>Shipping tag</th><th>Ships from</th><th></th><th></th></tr>
<?php foreach ($effectiveOrigins as $tag => $row) { $o = $row['origin']; ?>
<tr>
<td><strong><?php echo jns_ssr_e($tag); ?></strong></td>
<td><?php echo jns_ssr_e(trim(($o['city'] !== '' ? $o['city'] . ', ' : '') . $o['state'] . ' ' . $o['postcode'])); ?></td>
<td><span class="jns-badge<?php echo $row['where'] === 'Saved here' ? ' jns-saved' : ''; ?>"><?php echo jns_ssr_e($row['where']); ?></span></td>
<td><?php if (strcasecmp($tag, 'Stock') !== 0) { ?><button type="button" class="btn btn-default jns-origin-edit" data-tag="<?php echo jns_ssr_e($tag); ?>">Edit</button><?php } ?></td>
</tr>
<?php } ?>
</table>
</details>
</div>

<script>
(function () {
  function show(id) { var el = document.getElementById(id); if (el) { el.style.display = ''; el.scrollIntoView({behavior: 'smooth', block: 'center'}); } }
  function fill(prefix, opt, fields) {
    fields.forEach(function (f) {
      var input = document.getElementById(prefix + f);
      if (input && opt) { input.value = opt.getAttribute('data-' + f) || ''; }
    });
  }
  var pickupBtn = document.getElementById('jns-pickup-add-btn');
  if (pickupBtn) { pickupBtn.addEventListener('click', function () { show('jns-pickup-add'); }); }
  var originBtn = document.getElementById('jns-origin-add-btn');
  if (originBtn) { originBtn.addEventListener('click', function () { show('jns-origin-add'); }); }

  var warehouse = document.getElementById('jns-pickup-warehouse');
  if (warehouse) {
    warehouse.addEventListener('change', function () {
      var opt = warehouse.options[warehouse.selectedIndex];
      document.getElementById('jns-pickup-original').value =
        opt && opt.getAttribute('data-saved') ? warehouse.value : '';
      fill('jns-pickup-', opt, ['street', 'city', 'state', 'zip']);
    });
  }
  document.querySelectorAll('.jns-pickup-edit').forEach(function (btn) {
    btn.addEventListener('click', function () {
      show('jns-pickup-add');
      if (warehouse) {
        warehouse.value = btn.getAttribute('data-warehouse');
        warehouse.dispatchEvent(new Event('change'));
      }
    });
  });

  var tag = document.getElementById('jns-origin-tag');
  if (tag) {
    tag.addEventListener('change', function () {
      var opt = tag.options[tag.selectedIndex];
      document.getElementById('jns-origin-original').value = tag.value;
      fill('jns-origin-', opt, ['name', 'street', 'city', 'state', 'zip']);
    });
  }
  document.querySelectorAll('.jns-origin-edit').forEach(function (btn) {
    btn.addEventListener('click', function () {
      show('jns-origin-add');
      if (tag) {
        tag.value = btn.getAttribute('data-tag');
        tag.dispatchEvent(new Event('change'));
      }
    });
  });

  // Delete needs a second click (no confirm() dialogs).
  document.querySelectorAll('.jns-delete').forEach(function (btn) {
    btn.addEventListener('click', function (e) {
      if (!btn.dataset.armed) {
        e.preventDefault();
        btn.dataset.armed = '1';
        btn.textContent = 'Click again to delete';
        setTimeout(function () { delete btn.dataset.armed; btn.textContent = 'Delete'; }, 6000);
      }
    });
  });

  document.querySelectorAll('[data-jns-filter]').forEach(function (input) {
    input.addEventListener('input', function () {
      var q = input.value.toLowerCase();
      var table = document.getElementById(input.getAttribute('data-jns-filter'));
      if (!table) { return; }
      table.querySelectorAll('tr').forEach(function (row, i) {
        if (i === 0) { return; }
        row.style.display = row.textContent.toLowerCase().indexOf(q) === -1 ? 'none' : '';
      });
    });
  });
})();
</script>


<?php
/* ---- zenX-owned data: migration + managers ---- */
$zenxCounts = $ssrModule !== null ? $ssrModule->zenxDataCounts() : [];
$ruleRows = []; $pickupRegionRows = []; $processingRows = []; $boxRows = [];
try {
    $rows = $db->Execute("SELECT m.method_ref, m.admin_title, m.enabled, r.id AS region_id,"
        . " r.region_title, r.countries_postcodes, r.table_of_rates,"
        . " GROUP_CONCAT(DISTINCT tm.tag ORDER BY tm.tag SEPARATOR ', ') AS tags"
        . " FROM " . jns_ssr_table('methods') . " m"
        . " LEFT JOIN " . jns_ssr_table('regions') . " r ON r.method_ref = m.method_ref"
        . " LEFT JOIN " . jns_ssr_table('tag_methods') . " tm ON tm.method_ref = m.method_ref"
        . " GROUP BY m.method_ref, m.admin_title, m.enabled, r.id, r.region_title,"
        . " r.countries_postcodes, r.table_of_rates ORDER BY m.admin_title, r.region");
    while (!$rows->EOF) { $ruleRows[] = $rows->fields; $rows->MoveNext(); }
} catch (Throwable $e) {}
try {
    $rows = $db->Execute("SELECT m.method_ref, m.admin_title, m.enabled, r.id AS region_id,"
        . " r.region_title, r.countries_postcodes, r.address"
        . " FROM " . jns_ssr_table('methods') . " m JOIN " . jns_ssr_table('regions') . " r ON r.method_ref = m.method_ref"
        . " WHERE m.admin_title LIKE 'Vendor Pickup%' OR m.admin_title LIKE '% - Local'"
        . " ORDER BY m.admin_title, r.region");
    while (!$rows->EOF) { $pickupRegionRows[] = $rows->fields; $rows->MoveNext(); }
} catch (Throwable $e) {}
try {
    $rows = $db->Execute("SELECT tag, carrier, days FROM " . jns_ssr_table('processing') . " ORDER BY tag, carrier");
    while (!$rows->EOF) { $processingRows[] = $rows->fields; $rows->MoveNext(); }
} catch (Throwable $e) {}
$boxQuery = jns_ssr_clean(is_scalar($_GET['box_q'] ?? null) ? $_GET['box_q'] : '', 60);
try {
    // No LIKE wildcards from the search box; plain substring search.
    $escQ = jns_ssr_esc(str_replace(['%', '_', '\\'], '', $boxQuery));
    $rows = $db->Execute("SELECT id, title, length, width, height, weight, status FROM " . jns_ssr_table('boxes')
        . ($boxQuery !== '' ? " WHERE title LIKE '%" . $escQ . "%'" : "")
        . " ORDER BY volume ASC LIMIT 50");
    while (!$rows->EOF) { $boxRows[] = $rows->fields; $rows->MoveNext(); }
} catch (Throwable $e) {}
$tokenField = '<input type="hidden" name="securityToken" value="'
    . jns_ssr_e($_SESSION['securityToken'] ?? '') . '">';
?>

<div class="jns-mgr" id="jns-migration">
<h2>zenX Shipping data</h2>
<p>Carrier rules, vendor origins, pickup warehouses, processing days and
boxes live in zenX Shipping's own tables — quoting does not read any other
shipping module's data. Current counts:
<strong><?php echo (int)($zenxCounts['methods'] ?? 0); ?> methods</strong>,
<?php echo (int)($zenxCounts['tag_methods'] ?? 0); ?> tag links,
<?php echo (int)($zenxCounts['regions'] ?? 0); ?> regions,
<?php echo (int)($zenxCounts['carrier_configs'] ?? 0); ?> carrier configs,
<?php echo (int)($zenxCounts['origins'] ?? 0); ?> origins,
<?php echo (int)($zenxCounts['processing'] ?? 0); ?> processing rows,
<strong><?php echo (int)($zenxCounts['boxes'] ?? 0); ?> boxes</strong>.</p>
<form method="post" autocomplete="off" action="<?php echo zen_href_link(FILENAME_JNS_SHIPSTATION_RATES); ?>">
<?php echo $tokenField; ?>
<input type="hidden" name="jns_action" value="migrate">
<button class="btn btn-primary" type="submit">Migrate existing shipping data into zenX Shipping</button>
<span>One click, safe to re-run — it replaces the migrated zenX data with a fresh copy of the store's existing configured shipping data (rules, origins, pickup regions/addresses, processing days, boxes).</span>
</form>
</div>

<div class="jns-mgr" id="jns-carrier-rules">
<h2>Carrier rules by Shipping tag</h2>
<p>Which carriers each Shipping tag may use, by weight band and destination.
Rate table examples: <code>5:usps,5-150:ups,150-*:freightquote</code> =
USPS up to 5 lb, UPS 5–150 lb, freight over 150 lb.
<code>*:fedex</code> = FedEx at any weight. Postcodes blank = everywhere;
a list like <code>US:12345,12346</code> limits the region.</p>
<details><summary>＋ Add a rule</summary>
<form method="post" autocomplete="off" action="<?php echo zen_href_link(FILENAME_JNS_SHIPSTATION_RATES); ?>">
<?php echo $tokenField; ?><input type="hidden" name="jns_action" value="rule_save">
<div class="jns-fields">
<label class="jns-wide">Rule name<input class="form-control" name="admin_title" placeholder="e.g. VendorA"></label>
<label>Shipping tag<select class="form-control" name="tag">
<?php foreach ($shippingTags as $tagOption) { ?><option value="<?php echo jns_ssr_e($tagOption); ?>"><?php echo jns_ssr_e($tagOption); ?></option><?php } ?>
</select></label>
<label class="jns-wide">Rate table<input class="form-control" name="table_of_rates" placeholder="5:usps,5-150:ups,150-*:freightquote"></label>
<label class="jns-wide">Postcodes (blank = everywhere)<input class="form-control" name="countries_postcodes"></label>
<label><input type="checkbox" name="enabled" value="1" checked> Enabled</label>
</div><div class="jns-actions"><button class="btn btn-success" type="submit">Save rule</button></div>
</form></details>
<input class="form-control jns-filter" type="search" placeholder="Filter rules…" data-jns-filter="jns-rules-table">
<table class="table table-striped" id="jns-rules-table">
<tr><th>Rule</th><th>Shipping tags</th><th>Region</th><th>Rate table</th><th>On</th><th>Edit</th></tr>
<?php foreach ($ruleRows as $rule) { ?>
<tr>
<td><?php echo jns_ssr_e($rule['admin_title']); ?></td>
<td><?php echo jns_ssr_e($rule['tags'] ?? ''); ?></td>
<td><?php echo jns_ssr_e($rule['region_title'] ?? ''); ?></td>
<td><code><?php echo jns_ssr_e($rule['table_of_rates'] ?? ''); ?></code></td>
<td><?php echo (int)$rule['enabled'] === 1 ? 'Yes' : 'No'; ?></td>
<td><details><summary>Edit</summary>
<form method="post" autocomplete="off" action="<?php echo zen_href_link(FILENAME_JNS_SHIPSTATION_RATES); ?>">
<?php echo $tokenField; ?><input type="hidden" name="jns_action" value="rule_save">
<input type="hidden" name="method_ref" value="<?php echo (int)$rule['method_ref']; ?>">
<input type="hidden" name="region_id" value="<?php echo (int)($rule['region_id'] ?? 0); ?>">
<label>Rule name<input class="form-control" name="admin_title" value="<?php echo jns_ssr_e($rule['admin_title']); ?>"></label>
<label>Shipping tag<input class="form-control" name="tag" value="<?php echo jns_ssr_e(explode(',', (string)($rule['tags'] ?? ''))[0]); ?>"></label>
<label>Rate table<input class="form-control" name="table_of_rates" value="<?php echo jns_ssr_e($rule['table_of_rates'] ?? ''); ?>"></label>
<label>Postcodes<input class="form-control" name="countries_postcodes" value="<?php echo jns_ssr_e($rule['countries_postcodes'] ?? ''); ?>"></label>
<label><input type="checkbox" name="enabled" value="1"<?php echo (int)$rule['enabled'] === 1 ? ' checked' : ''; ?>> Enabled</label>
<div class="jns-actions"><button class="btn btn-success" type="submit">Save</button>
<button class="btn btn-danger jns-delete" type="submit" name="jns_action" value="rule_delete">Delete rule</button></div>
</form></details></td>
</tr>
<?php } ?>
</table>
</div>

<div class="jns-mgr" id="jns-pickup-regions">
<h2>Vendor pickup warehouses</h2>
<p>Free pickup shows when the customer ZIP is in the warehouse list below.
Edit the ZIP list, street address, or turn a warehouse off. Flooring of
3 cartons or less can still be picked up at a qualifying warehouse.</p>
<input class="form-control jns-filter" type="search" placeholder="Filter warehouses…" data-jns-filter="jns-pickup-regions-table">
<table class="table table-striped" id="jns-pickup-regions-table">
<tr><th>Warehouse</th><th>Region</th><th>Address</th><th>On</th><th>Edit</th></tr>
<?php foreach ($pickupRegionRows as $pickup) { ?>
<tr>
<td><?php echo jns_ssr_e($pickup['admin_title']); ?></td>
<td><?php echo jns_ssr_e($pickup['region_title'] ?? ''); ?></td>
<td><?php echo jns_ssr_e($pickup['address'] ?? ''); ?></td>
<td><?php echo (int)$pickup['enabled'] === 1 ? 'Yes' : 'No'; ?></td>
<td><details><summary>Edit</summary>
<form method="post" autocomplete="off" action="<?php echo zen_href_link(FILENAME_JNS_SHIPSTATION_RATES); ?>">
<?php echo $tokenField; ?><input type="hidden" name="jns_action" value="pickup_region_save">
<input type="hidden" name="method_ref" value="<?php echo (int)$pickup['method_ref']; ?>">
<input type="hidden" name="region_id" value="<?php echo (int)$pickup['region_id']; ?>">
<label>Customer ZIPs (comma list)<textarea class="form-control" name="countries_postcodes" rows="3"><?php echo jns_ssr_e($pickup['countries_postcodes'] ?? ''); ?></textarea></label>
<label>Street address<input class="form-control" name="address" value="<?php echo jns_ssr_e($pickup['address'] ?? ''); ?>"></label>
<label><input type="checkbox" name="enabled" value="1"<?php echo (int)$pickup['enabled'] === 1 ? ' checked' : ''; ?>> Enabled</label>
<div class="jns-actions"><button class="btn btn-success" type="submit">Save warehouse</button></div>
</form></details></td>
</tr>
<?php } ?>
</table>
</div>

<div class="jns-mgr" id="jns-processing">
<h2>Processing days</h2>
<p>Warehouse processing days added before transit, per Shipping tag
(optionally per carrier). These drive the Delivery By / Ready for Pickup
dates.</p>
<details><summary>＋ Add processing days</summary>
<form method="post" autocomplete="off" action="<?php echo zen_href_link(FILENAME_JNS_SHIPSTATION_RATES); ?>">
<?php echo $tokenField; ?><input type="hidden" name="jns_action" value="processing_save">
<div class="jns-fields">
<label>Shipping tag<select class="form-control" name="tag">
<?php foreach ($shippingTags as $tagOption) { ?><option value="<?php echo jns_ssr_e($tagOption); ?>"><?php echo jns_ssr_e($tagOption); ?></option><?php } ?>
</select></label>
<label>Carrier<select class="form-control" name="carrier">
<option value="">All carriers</option><option value="ups">UPS</option>
<option value="fedex">FedEx</option><option value="usps">USPS</option>
<option value="freightquote">Freight</option></select></label>
<label class="jns-narrow">Days<input class="form-control" type="number" min="0" max="30" name="days" value="1"></label>
</div><div class="jns-actions"><button class="btn btn-success" type="submit">Save</button></div>
</form></details>
<input class="form-control jns-filter" type="search" placeholder="Filter processing…" data-jns-filter="jns-processing-table">
<table class="table table-striped" id="jns-processing-table">
<tr><th>Shipping tag</th><th>Carrier</th><th>Days</th><th>Edit</th></tr>
<?php foreach ($processingRows as $proc) { ?>
<tr><td><?php echo jns_ssr_e($proc['tag']); ?></td>
<td><?php echo jns_ssr_e($proc['carrier'] === '' ? 'All' : $proc['carrier']); ?></td>
<td><?php echo (int)$proc['days']; ?></td>
<td><form method="post" autocomplete="off" action="<?php echo zen_href_link(FILENAME_JNS_SHIPSTATION_RATES); ?>" style="display:flex;gap:6px;align-items:center">
<?php echo $tokenField; ?><input type="hidden" name="jns_action" value="processing_save">
<input type="hidden" name="tag" value="<?php echo jns_ssr_e($proc['tag']); ?>">
<input type="hidden" name="carrier" value="<?php echo jns_ssr_e($proc['carrier']); ?>">
<input class="form-control" type="number" min="0" max="30" name="days" value="<?php echo (int)$proc['days']; ?>" style="width:80px">
<button class="btn btn-success" type="submit">Save</button>
<button class="btn btn-danger jns-delete" type="submit" name="jns_action" value="processing_delete">Delete</button>
</form></td></tr>
<?php } ?>
</table>
</div>

<div class="jns-mgr" id="jns-boxes">
<h2>Boxes</h2>
<p><?php echo (int)($zenxCounts['boxes'] ?? 0); ?> boxes on file. Loose items are
packed into the smallest box that fits (own-box items always ship alone);
the chosen box dimensions are what ShipStation rates and what the customer
sees in the package summary.</p>
<details><summary>＋ Add a box</summary>
<form method="post" autocomplete="off" action="<?php echo zen_href_link(FILENAME_JNS_SHIPSTATION_RATES); ?>">
<?php echo $tokenField; ?><input type="hidden" name="jns_action" value="box_save">
<div class="jns-fields">
<label class="jns-wide">Box name<input class="form-control" name="title" placeholder="e.g. Warehouse Box 12x12x12"></label>
<label class="jns-narrow">Length<input class="form-control" name="length"></label>
<label class="jns-narrow">Width<input class="form-control" name="width"></label>
<label class="jns-narrow">Height<input class="form-control" name="height"></label>
<label class="jns-narrow">Max lb<input class="form-control" name="weight"></label>
<label><input type="checkbox" name="status" value="1" checked> Active</label>
</div><div class="jns-actions"><button class="btn btn-success" type="submit">Save box</button></div>
</form></details>
<form method="get" action="<?php echo zen_href_link(FILENAME_JNS_SHIPSTATION_RATES); ?>" style="margin:8px 0">
<label>Search boxes <input class="form-control" name="box_q" value="<?php echo jns_ssr_e($boxQuery); ?>" placeholder="e.g. 12x12" style="max-width:260px;display:inline-block"></label>
<button class="btn btn-primary" type="submit">Search</button>
</form>
<table class="table table-striped" id="jns-boxes-table">
<tr><th>Box</th><th>Dimensions</th><th>Max lb</th><th>Active</th><th>Edit</th></tr>
<?php foreach ($boxRows as $box) { ?>
<tr><td><?php echo jns_ssr_e($box['title']); ?></td>
<td><?php echo jns_ssr_e(rtrim(rtrim($box['length'], '0'), '.') . 'x' . rtrim(rtrim($box['width'], '0'), '.') . 'x' . rtrim(rtrim($box['height'], '0'), '.')); ?></td>
<td><?php echo jns_ssr_e(rtrim(rtrim($box['weight'], '0'), '.')); ?></td>
<td><?php echo (int)$box['status'] === 1 ? 'Yes' : 'No'; ?></td>
<td><details><summary>Edit</summary>
<form method="post" autocomplete="off" action="<?php echo zen_href_link(FILENAME_JNS_SHIPSTATION_RATES); ?>">
<?php echo $tokenField; ?><input type="hidden" name="jns_action" value="box_save">
<input type="hidden" name="box_id" value="<?php echo (int)$box['id']; ?>">
<label>Box name<input class="form-control" name="title" value="<?php echo jns_ssr_e($box['title']); ?>"></label>
<label>Length<input class="form-control" name="length" value="<?php echo jns_ssr_e($box['length']); ?>"></label>
<label>Width<input class="form-control" name="width" value="<?php echo jns_ssr_e($box['width']); ?>"></label>
<label>Height<input class="form-control" name="height" value="<?php echo jns_ssr_e($box['height']); ?>"></label>
<label>Max lb<input class="form-control" name="weight" value="<?php echo jns_ssr_e($box['weight']); ?>"></label>
<label><input type="checkbox" name="status" value="1"<?php echo (int)$box['status'] === 1 ? ' checked' : ''; ?>> Active</label>
<div class="jns-actions"><button class="btn btn-success" type="submit">Save</button>
<button class="btn btn-danger jns-delete" type="submit" name="jns_action" value="box_delete">Delete box</button></div>
</form></details></td></tr>
<?php } ?>
</table>
</div>


<h2 id="jns-test-quote">Test a quote</h2>
<p>Rates one package size, repeated for multi-package orders, exactly like
checkout does. Markup/handling from the module settings are shown separately.</p>
<form method="post" autocomplete="off" action="<?php echo zen_href_link(FILENAME_JNS_SHIPSTATION_RATES); ?>">
<input type="hidden" name="securityToken" value="<?php echo jns_ssr_e($_SESSION['securityToken'] ?? ''); ?>">
<div class="row">
  <div class="col-md-2"><label>To ZIP<br><input class="form-control" name="zip" value="<?php echo jns_ssr_e($_POST['zip'] ?? '95020'); ?>"></label></div>
  <div class="col-md-1"><label>State<br><input class="form-control" name="state" value="<?php echo jns_ssr_e($_POST['state'] ?? 'CA'); ?>"></label></div>
  <div class="col-md-2"><label>City (optional)<br><input class="form-control" name="city" value="<?php echo jns_ssr_e($_POST['city'] ?? ''); ?>"></label></div>
  <div class="col-md-1"><label>Packages<br><input class="form-control" type="number" min="1" max="20" name="packages" value="<?php echo jns_ssr_e($_POST['packages'] ?? '1'); ?>"></label></div>
  <div class="col-md-1"><label>Weight lb ea<br><input class="form-control" name="weight" value="<?php echo jns_ssr_e($_POST['weight'] ?? '10.5'); ?>"></label></div>
  <div class="col-md-1"><label>Length in<br><input class="form-control" name="length" value="<?php echo jns_ssr_e($_POST['length'] ?? '8'); ?>"></label></div>
  <div class="col-md-1"><label>Width in<br><input class="form-control" name="width" value="<?php echo jns_ssr_e($_POST['width'] ?? '8'); ?>"></label></div>
  <div class="col-md-1"><label>Height in<br><input class="form-control" name="height" value="<?php echo jns_ssr_e($_POST['height'] ?? '8'); ?>"></label></div>
  <div class="col-md-1"><label>Type<br><select class="form-control" name="type"><option value="parcel"<?php echo (jns_ssr_post('type') !== 'freight') ? ' selected' : ''; ?>>Parcel</option><option value="freight"<?php echo (jns_ssr_post('type') === 'freight') ? ' selected' : ''; ?>>Freight</option></select></label></div>
  <div class="col-md-2"><label>Shipping tag (origin)<br><input class="form-control" name="tag" placeholder="e.g. VendorB_Freight" value="<?php echo jns_ssr_e($_POST['tag'] ?? ''); ?>"></label></div>
  <div class="col-md-1"><label>Vendor<br><input class="form-control" name="vendor" value="<?php echo jns_ssr_e($_POST['vendor'] ?? ''); ?>"></label></div>
  <div class="col-md-1"><label>Freight class<br><input class="form-control" name="freight_class" value="<?php echo jns_ssr_e($_POST['freight_class'] ?? '50'); ?>"></label></div>
  <div class="col-md-2"><label>Freight delivery location<br><select class="form-control" name="freight_location">
<?php foreach ([1 => 'Commercial Business (no dock)', 2 => 'Commercial with Dock', 0 => 'Residential / Home', 3 => 'Construction Site', 4 => 'Terminal Pickup'] as $locId => $locName) { ?>
<option value="<?php echo $locId; ?>"<?php echo (int)jns_ssr_post('freight_location', '0') === $locId ? ' selected' : ''; ?>><?php echo jns_ssr_e($locName); ?></option>
<?php } ?></select></label></div>
  <div class="col-md-1"><label><br><input type="checkbox" name="freight_inside" value="1"<?php echo !empty($_POST['freight_inside']) ? ' checked' : ''; ?>> Inside delivery (residential)</label></div>
  <div class="col-md-1"><label><br><input type="checkbox" name="commercial" value="1"<?php echo !empty($_POST['commercial']) ? ' checked' : ''; ?>> Commercial (parcel)</label></div>
  <div class="col-md-2"><label><br><input type="checkbox" name="protect_from_freezing" value="1"<?php echo !empty($_POST['protect_from_freezing']) ? ' checked' : ''; ?>> Protect from freezing (freight, in season/cold state)</label></div>
  <div class="col-md-1"><label><br><button class="btn btn-primary" type="submit">Get rates</button></label></div>
</div>
</form>

<?php if ($test !== null) { ?>
<h3><?php echo $test['type'] === 'freight'
    ? jns_ssr_e($test['module']->shipmentSummary($test['group'])) . ' (' . count($test['packages']) . ' carton(s))'
    : count($test['packages']) . ' package(s)'; ?> to <?php echo jns_ssr_e($test['zip']); ?>
<?php echo jns_ssr_e($test['state']); ?><?php echo $demo ? ' — DEMO sample rates' : ''; ?></h3>
<p><?php echo jns_ssr_e(ucfirst($test['type'])); ?> from
<strong><?php echo jns_ssr_e($test['origin']['label'] ?? ''); ?></strong>
(<?php echo jns_ssr_e($test['origin']['source'] ?? ''); ?>)</p>
<?php if (!empty($test['rules'])) { ?>
<p>Carrier rules<?php echo $test['tag'] !== '' ? ' for tag <strong>' . jns_ssr_e($test['tag']) . '</strong>' : ''; ?>:
carriers allowed <strong><?php echo jns_ssr_e($test['rules']['carriers'] === [] ? 'none for this weight/destination' : implode(', ', $test['rules']['carriers'])); ?></strong><?php echo $test['rules']['services'] !== [] ? '; services allowed <strong>' . jns_ssr_e(implode(', ', $test['rules']['services'])) . '</strong>' : ''; ?>
(<?php echo jns_ssr_e($test['rules']['source'] ?? ''); ?>). Carriers/services not chosen for the tag are hidden.</p>
<?php } ?>
<table class="table table-striped" style="max-width:900px">
<tr><th>Service</th><th>Delivery / Pickup By</th><th>Processing</th><th>Label cost</th><th>Customer pays</th></tr>
<?php foreach ($test['rows'] as $code => $row) { ?>
<?php $eta = $row['cost'] === null || !isset($test['module']) ? [null, null]
    : (!empty($row['pickup']) ? $test['module']->pickupReadyBy($test['group'])
       : $test['module']->deliveryBy($test['group'], (string)$code, $row)); ?>
<tr>
  <td><?php echo jns_ssr_e($row['name']); ?><?php if (!empty($row['pickup_address'])) { ?><br><span style="color:#7f8c8d">📍 <?php echo jns_ssr_e($row['pickup_address']); ?></span><?php } ?><?php if (!empty($row['terminal_address'])) { ?><br><span style="color:#7f8c8d">📍 <?php echo jns_ssr_e(trim(($row['terminal_name'] ?? '') . ' — ' . $row['terminal_address'], ' —')); ?><?php if (!empty($row['terminal_phone'])) { ?><br>☎ Phone: <?php echo jns_ssr_e($row['terminal_phone']); ?><?php } ?></span><?php } ?></td>
  <td><?php echo $eta[0] === null ? '—' : jns_ssr_e($eta[0]); ?></td>
  <td><?php echo $eta[1] === null ? '—' : (int)$eta[1] . '-day warehouse processing delay'; ?></td>
  <td><?php echo $row['cost'] === null ? '—' : '$' . number_format($row['cost'], 2); ?></td>
  <td><?php echo $row['cost'] === null ? '—' : '$' . number_format($row['cost'] * (1 + $test['markup'] / 100) + $test['handling'], 2); ?></td>
</tr>
<?php } ?>
</table>
<?php if ($test['rows'] === []) { ?>
<p>No rates returned. Check carriers are connected in ShipStation and the
carrier codes in the module settings match.</p>
<?php } ?>
<?php } ?>

<div class="jns-mgr" id="jns-instructions">
<h2>📖 Instructions</h2>
<p>Full zenX Shipping instructions — install, ShipStation modes, managers, settings,
quoting, store rules, freeze protection, testing, troubleshooting and uninstall.
Use the Contents links to jump to a section.</p>
<?php echo jns_ssr_instructions_html(); ?>
</div>

<h2 id="jns-before-live">Before going live</h2>
<ul>
<li>Enter the v2 API key, turn Demo Mode off, and verify parcel + freight test quotes against ShipStation.</li>
<li>Confirm a freight provider is connected in ShipStation (freight quotes need one).</li>
<li>Vendor ship-from origins and vendor pickup addresses are managed with the Add/Edit buttons above — no text blobs to type. Carrier/service choices are controlled by Carrier Rules, SERVICES and DEFAULT_SERVICES.</li>
<li>Method titles are short plain text (e.g. “Store Pickup | Ready by Dec 18”; freight shows pallet, location, Delivery by date and processing note). Processing days are edited in the Processing days manager above.</li>
<li>Freight quotes show the zenX-style delivery-location dropdown (Commercial Business / Commercial with Dock / Residential / Construction Site / Terminal Pickup, plus Inside Delivery on residential); the pick carries from cart estimate to checkout and rates liftgate/residential/construction/hold-at-terminal accordingly. Terminal Pickup also shows the carrier terminal street address + phone when a Google Places API Key is entered in the module settings (Google Places lookup near the customer ZIP; blank key = no lookup).</li>
<li>Vendor local pickup: free pickup at the vendor warehouse shows when the customer ZIP is in that warehouse's pickup region for the product's Shipping tag. Disabled pickup methods stay hidden. $0 Store Pickup is built into zenX Shipping (Store Pickup settings on the module); local delivery is not pickup.</li>
<li>Quote only — labels and freight booking still happen in ShipStation.</li>
</ul>
</div>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body>
</html>
