<?php
/**
 * zenX Shipping product-edit Shipping dropdown.
 *
 * Renders the Shipper dropdown (Stock + vendor tags) on the admin
 * product edit page and saves the pick to products.Shipping, using
 * the zenX-owned options list in
 * admin/includes/languages/english/zenx_shipping_custom_product_field_functionality.php.
 * Values are preserved exactly; no product tags are renamed.
 * Guarded so it never double-renders or redeclares anything while
 * other shipping tools are still installed.
 *
 * @license GNU General Public License v2.0
 */
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}

class zcObserverZenxShippingDropdown extends base
{
    public function __construct()
    {
        $this->attach($this, [
            'NOTIFY_ADMIN_PRODUCT_COLLECT_INFO_EXTRA_INPUTS',
            'NOTIFY_MODULES_UPDATE_PRODUCT_END',
        ]);
    }

    private function options(): array
    {
        global $zenx_shipping_custom_product_field_options;
        if (!isset($zenx_shipping_custom_product_field_options)
            || !is_array($zenx_shipping_custom_product_field_options)) {
            $file = dirname(__DIR__, 2)
                . '/languages/english/zenx_shipping_custom_product_field_functionality.php';
            if (is_file($file)) {
                include $file;
            }
        }
        $options = [];
        $seen = [];
        foreach ((array)($zenx_shipping_custom_product_field_options ?? []) as $option) {
            $value = trim((string)($option['value'] ?? ''));
            if ($value === '' || isset($seen[$value])
                || preg_match('/[^A-Za-z0-9\-_]/', $value)) {
                continue;
            }
            $seen[$value] = true;
            $title = trim((string)($option['title'] ?? ''));
            $options[] = ['id' => $value, 'text' => $title !== '' ? $title : $value];
        }
        // Keep any tag already saved on products selectable, even if it
        // is not in the options list (never silently rewrite a tag).
        global $db;
        try {
            $rows = $db->Execute(
                "SELECT DISTINCT Shipping FROM " . TABLE_PRODUCTS
                . " WHERE Shipping <> '' AND Shipping IS NOT NULL"
            );
            while (!$rows->EOF) {
                $value = trim((string)$rows->fields['Shipping']);
                if ($value !== '' && !isset($seen[$value])
                    && !preg_match('/[^A-Za-z0-9\-_]/', $value)) {
                    $seen[$value] = true;
                    $options[] = ['id' => $value, 'text' => $value];
                }
                $rows->MoveNext();
            }
        } catch (Throwable $e) {
        }
        // Tags known to the carrier rules stay selectable even before
        // any product uses them.
        try {
            $rows = $db->Execute(
                "SELECT DISTINCT tag FROM zenx_shipping_tag_methods WHERE tag <> ''"
            );
            while (!$rows->EOF) {
                $value = trim((string)$rows->fields['tag']);
                if ($value !== '' && !isset($seen[$value])
                    && !preg_match('/[^A-Za-z0-9\-_]/', $value)) {
                    $seen[$value] = true;
                    $options[] = ['id' => $value, 'text' => $value];
                }
                $rows->MoveNext();
            }
        } catch (Throwable $e) {
        }
        usort($options, static fn($a, $b) => strcasecmp($a['text'], $b['text']));
        return $options;
    }

    private function currentTag(int $productsId, $pInfo): string
    {
        if (isset($pInfo->Shipping) && trim((string)$pInfo->Shipping) !== '') {
            return trim((string)$pInfo->Shipping);
        }
        if ($productsId > 0) {
            global $db;
            try {
                $row = $db->Execute(
                    "SELECT Shipping FROM " . TABLE_PRODUCTS
                    . " WHERE products_id = " . $productsId . " LIMIT 1"
                );
                if (!$row->EOF) {
                    return trim((string)($row->fields['Shipping'] ?? ''));
                }
            } catch (Throwable $e) {
            }
        }
        return '';
    }

    public function update(&$class, $eventID, $paramsArray = [], &$extraProductInputs = null)
    {
        if ($eventID === 'NOTIFY_ADMIN_PRODUCT_COLLECT_INFO_EXTRA_INPUTS') {
            static $rendered = false;
            if ($rendered || !is_array($extraProductInputs)) {
                return;
            }
            // Do not double-render if another tool already added a
            // Shipping/Shipper dropdown to this form.
            foreach ($extraProductInputs as $existing) {
                $field = (string)($existing['label']['field_name'] ?? '');
                if (in_array($field, ['zenx_shipping_tag', 'Shipping'], true)) {
                    return;
                }
            }
            $rendered = true;
            $pInfo = $paramsArray;
            $productsId = isset($pInfo->products_id) ? (int)$pInfo->products_id : 0;
            $current = $this->currentTag($productsId, $pInfo);
            $options = $this->options();
            if ($current !== '' && !in_array($current, array_column($options, 'id'), true)) {
                array_unshift($options, ['id' => $current, 'text' => $current]);
            }
            $label = defined('TEXT_ZENX_SHIPPING_CUSTOM_PRODUCT_FIELD_LABEL')
                ? TEXT_ZENX_SHIPPING_CUSTOM_PRODUCT_FIELD_LABEL : 'Shipper';
            $selectTitle = defined('TEXT_ZENX_SHIPPING_CUSTOM_PRODUCT_FIELD_SELECT_TITLE')
                ? TEXT_ZENX_SHIPPING_CUSTOM_PRODUCT_FIELD_SELECT_TITLE : 'Select a Shipping Method';
            $all = array_merge(
                [['id' => '', 'text' => $selectTitle]],
                $options
            );
            $extraProductInputs[] = [
                'label' => [
                    'text' => $label . ':',
                    'field_name' => 'zenx_shipping_tag',
                ],
                'input' => zen_draw_pull_down_menu(
                    'zenx_shipping_tag',
                    $all,
                    $current,
                    'class="form-control" id="zenx_shipping_tag"'
                ),
            ];
            return;
        }

        if ($eventID === 'NOTIFY_MODULES_UPDATE_PRODUCT_END') {
            if (!isset($_POST['zenx_shipping_tag'])) {
                return;
            }
            $productsId = (int)($paramsArray['products_id'] ?? 0);
            if ($productsId <= 0) {
                return;
            }
            $tag = trim((string)$_POST['zenx_shipping_tag']);
            if ($tag !== '' && preg_match('/[^A-Za-z0-9\-_]/', $tag)) {
                return;
            }
            $valid = array_column($this->options(), 'id');
            if ($tag !== '' && !in_array($tag, $valid, true)) {
                return;
            }
            global $db;
            try {
                $db->Execute(
                    "UPDATE " . TABLE_PRODUCTS
                    . " SET Shipping = '" . $db->prepare_input($tag) . "'"
                    . " WHERE products_id = " . $productsId
                );
            } catch (Throwable $e) {
            }
        }
    }
}
