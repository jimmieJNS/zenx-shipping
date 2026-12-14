<?php
/**
 * zenX Shipping — admin setting helpers.
 * @license GNU General Public License v2.0
 */

/**
 * Managed-map settings (Vendor Pickup Addresses, Vendor Ship-From
 * Origins): no text blob to hand-edit. The stored value rides along
 * in a hidden field (unchanged when module settings are saved);
 * entries are added/edited with the Add/Edit buttons on
 * Tools > zenX Shipping.
 */
function zen_cfg_jns_managed_map($anchor, $label, $value, $key)
{
    // modules.php passes the value with quotes already escaped as
    // &quot;; decode first so the hidden field submits the exact
    // stored value back, byte for byte.
    $raw = html_entity_decode((string)$value, ENT_QUOTES, 'UTF-8');
    $map = json_decode($raw, true);
    $count = is_array($map) ? count($map) : 0;
    $url = defined('FILENAME_JNS_SHIPSTATION_RATES')
        ? zen_href_link(FILENAME_JNS_SHIPSTATION_RATES) . '#' . $anchor
        : '';
    $html = '<input type="hidden" name="configuration['
        . htmlspecialchars((string)$key, ENT_QUOTES, 'UTF-8') . ']" value="'
        . htmlspecialchars($raw, ENT_QUOTES, 'UTF-8') . '">';
    $html .= '<span>' . ($count === 1 ? '1 saved entry. ' : $count . ' saved entries. ')
        . 'Add or edit them with the buttons under <strong>'
        . htmlspecialchars((string)$label, ENT_QUOTES, 'UTF-8') . '</strong>'
        . ($url !== '' ? ' on the <a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8')
            . '">Tools &gt; zenX Shipping</a> page' : ' on the Tools &gt; zenX Shipping page')
        . ' — nothing to type here.</span>';
    return $html;
}
