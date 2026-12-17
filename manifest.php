<?php
/**
 * @license GNU General Public License v2.0
 */
return [
    'pluginVersion' => 'v1.0.2',
    'pluginName' => 'zenX Shipping',
    'pluginDescription' => 'ShipStation API v2 everything: parcel rates, LTL freight quotes and vendor ship-from origins at checkout, with flooring carton and free-shipping rules, optional markup, demo mode and admin test page. Quote only, never buys labels or books freight.',
    'pluginAuthor' => 'zenX',
    'pluginId' => 0,
    'zcVersions' => ['v220', 'v221', 'v222'],
    'changelog' => 'v1.0.0 2026-12-13: initial release; 2026-12-13 v2 edition: ShipStation API v2 parcel + freight + vendor origins + flooring/free rules; 2026-12-14 vanilla-stock fix (still v1.0.0, never published): optional product/attribute columns guarded and added by installer when missing, DB_PREFIX for zenX tables with legacy-table adoption, complete uninstall with retained-data purge docs, integer pluginId, escaping/CSRF/curl hardening, generic flooring-category detection; 2026-12-14 checkout fix (still v1.0.0, never published): module code/class/file renamed shipstation_rates -> zenxshipping and method ids flattened (no underscores, stock checkout splits module_method at the first underscore), quote(method) returns only the requested method, plain-text method titles, version-independent admin module loader, Google Places key as a proper setting + ZIP-to-city lookup toggle, US-only and outbound-lookup disclosure, installer migrates legacy config keys/installed-module entry preserving values; v1.0.1 2026-12-16: purge-SQL documentation fix (complete-removal SQL no longer drops stock Zen Cart columns products_length/products_width/products_height/product_ships_in_own_box, with explicit never-drop-stock-columns warning), support thread and GitHub links, single-copy zip layout, zcVersions in core v220/v221/v222 form, PHP 8.0+ requirement stated, emoji removed from checkout labels/method titles, plugin tables use server-default storage engine on fresh installs, ZIP-to-city lookup off by default on new installs (existing settings unchanged), plus always-free flag, freeze protection and shortened plain-text freight/pickup titles from the live v1.0.0 line; v1.0.2 2026-12-16: zenX-owned freight product fields (zenx_freight_* and zenx_protect_from_freezing) created by the installer on fresh installs and upgrades, existing FreightQuote column values copied over on upgrade, legacy FreightQuote columns left untouched and read only as a fallback, purge SQL drops only the zenX columns',
    'pluginGroups' => [],
];
