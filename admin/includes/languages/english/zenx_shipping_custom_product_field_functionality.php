<?php
/**
 * zenX Shipping product-edit Shipping dropdown options.
 *
 * Generic starter list only. The dropdown also lists every Shipping
 * tag already saved on a product and every tag in the carrier rules,
 * so a store's own vendor tags appear automatically after migration
 * or once products use them. Values are saved to products.Shipping
 * unchanged; titles are display labels only. Add your own vendor
 * tags to this list if you want them selectable before any product
 * or carrier rule uses them.
 *
 * @license GNU General Public License v2.0
 */

if (!defined('TEXT_ZENX_SHIPPING_CUSTOM_PRODUCT_FIELD_LABEL')) {
    define('TEXT_ZENX_SHIPPING_CUSTOM_PRODUCT_FIELD_LABEL', 'Shipper');
}
if (!defined('TEXT_ZENX_SHIPPING_CUSTOM_PRODUCT_FIELD_SELECT_TITLE')) {
    define('TEXT_ZENX_SHIPPING_CUSTOM_PRODUCT_FIELD_SELECT_TITLE', 'Select a Shipping Method');
}

$zenx_shipping_custom_product_field_options = [
    ['value' => 'Stock', 'title' => 'Stock'],
    ['value' => 'Stock_Ready_To_Ship', 'title' => 'Stock - Ready to Ship'],
    ['value' => 'Stock_NOT_FREE_SHIPPING', 'title' => 'Stock - Not Free Shipping'],
    ['value' => 'Stock_Freight', 'title' => 'Stock - Freight'],
    ['value' => 'Always_FREE_Shipping', 'title' => 'Always FREE Shipping'],
    ['value' => 'Vendor_Freight', 'title' => 'Vendor - Freight'],
    ['value' => 'Vendor_Ready_To_Ship', 'title' => 'Vendor - Ready to Ship'],
    ['value' => 'Vendor_NOT_FREE_SHIPPING', 'title' => 'Vendor - Not Free Shipping'],
];
