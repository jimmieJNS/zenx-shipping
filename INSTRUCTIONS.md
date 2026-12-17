# zenX Shipping — instructions

**Version:** v1.0.2. **Requires:** Zen Cart 2.2.0–2.2.2 and PHP 8.0 or newer.
**Support thread:** https://www.zen-cart.com/threads/207562
**Source:** https://github.com/jimmieJNS/zenx-shipping

> **ShipStation account required.** zenX Shipping requires a
> ShipStation account. Connect your carriers in ShipStation first.
> Classic mode uses a ShipStation API key + secret and quotes parcel
> only (UPS/FedEx/USPS). Version 2 uses a ShipStation v2 API key and
> can quote parcel + freight; freight also requires a connected
> freight provider in ShipStation. Demo mode shows sample rates and
> does not need an account.

## Install

1. Upload the plugin folder so it sits at
   `zc_plugins/JnsShipStationRates/v1.0.2/` in your Zen Cart root
   (the zip already contains that layout — unzip it into
   `zc_plugins/`), then install the plugin
   (Admin > Modules > Plugin Manager). The
   installer creates the zenX Shipping tables (with your
   `DB_PREFIX`), adds the optional product shipping columns when
   missing, and registers **Tools > zenX Shipping**.
2. Modules > Shipping > install **zenX Shipping**. Leave it disabled
   until your key is entered and test quotes look right.
3. In ShipStation: Settings > Account > API Settings > **API Version
   V2 > Generate API Key** — copy it into **ShipStation v2 API Key**
   in the module settings. (Classic mode instead: Classic API Key +
   Secret, parcel only, store origin only.)
4. Set the store origin name/address/city/state/postcode/phone.
5. Freight: connect a freight provider in ShipStation first
   (Settings > Shipping > Freight). The module auto-discovers the
   provider account; pin the Freight Provider Account ID only if you
   have several.
6. If the store already has configured shipping data (carrier rules,
   vendor origins, pickup regions, processing days, boxes), open
   **Tools > zenX Shipping** and click **Migrate existing shipping
   data into zenX Shipping**. It is one click, idempotent, and shows
   counts. Quoting then reads only zenX Shipping's own tables.
   A fresh store with no existing data starts empty and uses the
   Default Services list.

## Configure (Tools > zenX Shipping managers)

Everything is edited with Add/Edit/Delete buttons and dropdowns —
no JSON or text blobs for normal editing:

- **Carrier rules** — per Shipping tag, which carriers/services may
  quote by weight band and destination region (e.g. a light-parcel
  tag USPS only up to 5 lb, UPS Ground only 5–150 lb, freight over
  150 lb; a FedEx tag Ground/Home only; a freight-only tag freight
  only). UPS Ground Saver stays hidden unless **Also Offer UPS
  Ground Saver** is on.
- **Vendor ship-from origins** — where each vendor/tag ships from;
  each origin leg is rated separately and summed.
- **Store Pickup** (module settings) — $0 pickup at your store,
  built in; no separate Store Pickup module needed. Set Store
  Origin name/address, and optionally Store Pickup Postcodes
  (blank = configured Stock - Local region, else all postcodes).
- **Vendor pickup warehouses + pickup addresses** — free pickup at
  the vendor warehouse when the customer postcode is in its pickup
  region for the product's Shipping tag. Disabled warehouses stay
  hidden. Pickup shows the warehouse address and a
  Ready-for-Pickup-By date.
- **Processing days** — per tag/carrier warehouse delay added before
  transit in the Delivery By date.
- **Boxes** — search/add/edit/delete box dimensions, max pounds and
  Active. Loose items pack into the smallest active box that fits;
  own-box items ship alone. The chosen box dimensions are rated and
  shown in the package summary.
- **Product-edit Shipper dropdown** — Stock plus your vendor tags.
  Tags already on products and tags in the carrier rules appear
  automatically; values are saved to the product unchanged.

## Quoting behaviour

- Parcel: ShipStation API v2 rates, carriers auto-discovered,
  filtered to the carriers/services the rules allow. Classic API
  fallback quotes parcel from the store origin.
- Freight (LTL): ShipStation v2 freight quotes via your connected
  freight provider, pallet handling unit, product freight
  class/NMFC, liftgate/notify/residential accessorials. Freight
  shows pallet(s), not package count.
- Freight delivery-location dropdown: Commercial Business,
  Commercial with Dock, Residential / Home (+ optional Inside
  Delivery), Construction Site, Terminal Pickup. The pick is
  remembered cart → checkout and re-rates accessorials. Terminal
  Pickup shows the carrier terminal address + phone when a
  Google Places API Key is entered in settings. The dropdown
  hides when pickup is the only option.
- Optional store rules (module settings): flooring carton rule
  (3 cartons or less = call for shipping, over 3 = freight only;
  store/vendor pickup can still satisfy it), free shipping over a
  threshold for eligible items (never-free flag and longest-side
  limit stop it), markup percent, handling fee.
- Delivery dates: plain-text method titles with carrier/freight
  service, package/pallet summary, "(Delivery By: Weekday, Month
  D, YYYY)" and a processing-delay note (no HTML in titles, so
  order emails/admin stay clean). Cheapest method shows first; the rest hide
  behind "Show N more shipping options" in the cart estimator and
  checkout.
- Quote only — zenX Shipping never buys a label or books freight.
  Labels and freight are booked in ShipStation.

## Test before enabling

Use Demo Mode (labelled sample rates, no API call) or the
Tools > zenX Shipping test page with your real key: a light parcel,
a heavier parcel, a vendor-origin parcel, a freight shipment, a
vendor pickup postcode, and a mixed cart. Then turn Demo Mode off
and enable. Never leave demo mode on in a live store.

GPL-2.0. ShipStation is a trademark of its owner; not affiliated.

## US destinations only + outbound lookups (disclosure)

Quoting is for **US destinations only** (5-digit ZIP codes).
Besides ShipStation (the plugin's purpose), two optional outbound
lookups can happen, and neither reports store data to the plugin
author:

1. **ZIP-to-city (api.zippopotam.us)** — when the cart estimator
   has a ZIP but no city, the ZIP is sent to `api.zippopotam.us`
   to resolve city/state so USPS/freight can quote. Setting
   **ZIP-to-City Lookup** (off by default on new installs; turn it on to enable) controls this; zip-only
   estimates may then return no USPS/freight rates. Demo Mode makes
   no such call.
2. **Google Places (Terminal Pickup)** — only when you enter a
   **Google Places API Key** in the module settings, a
   carrier-terminal search near the customer ZIP is sent to Google
   Places to show the terminal address + phone. Blank key = no
   Google call and no terminal address shown.

Method titles are **plain text** (service, package summary,
Delivery By date, processing note) with no HTML/style, because
Zen Cart stores the chosen title with the order and shows it in
emails and admin. The module code is `zenxshipping` and method
ids contain no underscores, as stock Zen Cart checkout requires.

## Vanilla stores, DB_PREFIX and product columns

The plugin installer creates the seven zenX tables with your
store's `DB_PREFIX` and adds the optional per-product shipping
columns when missing (`products_length/width/height`,
`product_ships_in_own_box`, `product_is_always_free_shipping`,
`Shipping`, `vendor`, `ships_from_vendor`, `products_pallet_qty`,
the zenX-owned freight fields `zenx_freight_enable`,
`zenx_freight_class`, `zenx_freight_length/width/height`,
`zenx_freight_nmfc`, `zenx_freight_hzmt`,
`zenx_freight_package_type`, `zenx_freight_commodity_type`,
`zenx_freight_content_type`, `zenx_protect_from_freezing`, and
attribute length/width/height). The installer creates the zenX
freight fields itself: a shop without FreightQuote gets every field
from zenX alone, and a shop running both plugins keeps separate
values. On upgrade, values in the legacy FreightQuote columns
(`products_freightquote_*`, `products_protect_from_freezing`) are
copied into the zenX fields; legacy columns are left untouched and
read only as a fallback. Existing columns/data are otherwise never
altered; safe defaults apply (store origin,
no dimensions, free-shipping eligible), and every read is guarded
if a column is absent. A fresh store with no legacy shipping data
starts empty and uses Default Services from the store origin. The
flooring carton rule uses the **Flooring/Molding Category IDs**
settings, or categories named "Flooring"/"Moldings" when those are
blank; turn the rule off if you do not sell flooring by the carton.

## Upgrade / reinstall

Back up first, then Plugin Manager upgrade/install as prompted.
Schema repair is idempotent and preserves configuration, zenX
tables and product shipping data.

## Uninstall

1. Modules > Shipping: remove **zenX Shipping** (deletes its
   settings, credentials included).
2. Modules > Plugin Manager: uninstall **zenX Shipping** (removes
   the Tools page/profile registration, the installed-modules list
   entry, and any remaining `MODULE_SHIPPING_ZENXSHIPPING_*`
   configuration, including the Google Places key).

Uninstall intentionally **keeps** the seven `zenx_shipping_*`
tables (with your `DB_PREFIX`) and the product shipping
columns/data, so an accidental uninstall does not destroy your
setup and reinstalling reconnects to them. Settings and credentials
must be re-entered after a reinstall.

### Complete removal / purge (only if you truly want the data gone)

Back up first. After uninstalling, delete
`zc_plugins/JnsShipStationRates/` and run the following, replacing
`PREFIX_` with your Zen Cart `DB_PREFIX` (often blank — then remove
`PREFIX_` entirely):

```sql
DROP TABLE IF EXISTS
 PREFIX_zenx_shipping_methods, PREFIX_zenx_shipping_tag_methods,
 PREFIX_zenx_shipping_regions, PREFIX_zenx_shipping_carrier_configs,
 PREFIX_zenx_shipping_origins, PREFIX_zenx_shipping_processing,
 PREFIX_zenx_shipping_boxes;
DELETE FROM PREFIX_configuration
 WHERE configuration_key LIKE 'MODULE_SHIPPING_ZENXSHIPPING_%'
    OR configuration_key LIKE 'MODULE_SHIPPING_SHIPSTATION_RATES_%';
DELETE FROM PREFIX_admin_pages_to_profiles
 WHERE page_key = 'toolsJnsShipStationRates';
```

Optional product columns may be shared with other shipping tools;
only drop one if you are sure nothing else uses it:

**WARNING — never drop stock Zen Cart columns.** `products_length`,
`products_width`, `products_height`, `product_ships_in_own_box` and
`product_is_always_free_shipping` are standard Zen Cart 2.x product
fields that core reads and writes. They are **not** part of this
purge. Dropping them deletes every product's dimensions and breaks
product saves in the admin. The purge below drops only columns this
plugin added.


```sql
-- Optional, only when nothing else uses these columns:
ALTER TABLE PREFIX_products
 DROP COLUMN Shipping, DROP COLUMN vendor,
 DROP COLUMN ships_from_vendor,
 DROP COLUMN products_pallet_qty,
 DROP COLUMN zenx_freight_enable, DROP COLUMN zenx_freight_class,
 DROP COLUMN zenx_freight_length, DROP COLUMN zenx_freight_width,
 DROP COLUMN zenx_freight_height, DROP COLUMN zenx_freight_nmfc,
 DROP COLUMN zenx_freight_hzmt, DROP COLUMN zenx_freight_package_type,
 DROP COLUMN zenx_freight_commodity_type,
 DROP COLUMN zenx_freight_content_type,
 DROP COLUMN zenx_protect_from_freezing;
ALTER TABLE PREFIX_products_attributes
 DROP COLUMN products_attributes_length,
 DROP COLUMN products_attributes_width,
 DROP COLUMN products_attributes_height;
```

## Always-free and never-free products

A product flagged always free shipping ships free at any price, with
no free-shipping threshold math: an always-free-only cart quotes $0
("This item ships free"), and in a mixed cart those lines are
excluded from weight, packages and the threshold while the rest of
the cart rates normally. A product flagged never free is excluded
from the free-shipping threshold rule. Method titles are short plain
text, e.g. `Store Pickup | Ready by Dec 18`.

## Freeze protection (freight)

Mark freezable products (adhesives, caulk, sealants, sealers) with
the Protect From Freezing product flag. When a flagged product ships
by freight, in season (Freight Freeze Protection settings; season
defaults Oct 1-Apr 30) to a listed Freeze Protection State, the quote
requests carrier freeze protection and the title says
"incl. freeze protection". Freight only — parcel has no equivalent
service. If no carrier returns a freeze-protected rate, no freight
rate is shown rather than silently selling an unprotected winter
shipment. Book the freight with the same protection and mark the BOL
accordingly.

## HTML instructions

A readable HTML version of these instructions (contents links,
numbered steps, callouts, settings tables, print-friendly) ships as
`INSTRUCTIONS.html` beside this file and is rendered on
Tools > zenX Shipping under **Instructions**.
