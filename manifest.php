<?php
/**
 * @license GNU General Public License v2.0
 */
return [
    'pluginVersion' => 'v1.0.0',
    'pluginName' => 'zenX Shipping',
    'pluginDescription' => 'ShipStation API v2 everything: parcel rates, LTL freight quotes and vendor ship-from origins at checkout, with flooring carton and free-shipping rules, optional markup, demo mode and admin test page. Quote only, never buys labels or books freight.',
    'pluginAuthor' => 'zenX',
    'pluginId' => 0,
    'zcVersions' => ['v2.2.0', 'v2.2.1', 'v2.2.2'],
    'changelog' => 'v1.0.0 2026-12-13: initial release; 2026-12-13 v2 edition: ShipStation API v2 parcel + freight + vendor origins + flooring/free rules; 2026-12-14 vanilla-stock fix (still v1.0.0, never published): optional product/attribute columns guarded and added by installer when missing, DB_PREFIX for zenX tables with legacy-table adoption, complete uninstall with retained-data purge docs, integer pluginId, escaping/CSRF/curl hardening, generic flooring-category detection; 2026-12-14 checkout fix (still v1.0.0, never published): module code/class/file renamed shipstation_rates -> zenxshipping and method ids flattened (no underscores, stock checkout splits module_method at the first underscore), quote(method) returns only the requested method, plain-text method titles, version-independent admin module loader, Google Places key as a proper setting + ZIP-to-city lookup toggle, US-only and outbound-lookup disclosure, installer migrates legacy config keys/installed-module entry preserving values',
    'pluginGroups' => [],
];
