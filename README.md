# zenX Shipping

**Version:** v1.0.5. **Requires:** Zen Cart 2.2.0–2.2.2 and PHP 8.0 or newer.
**Support thread:** https://www.zen-cart.com/threads/207562
**Source:** https://github.com/jimmieJNS/zenx-shipping

> **ShipStation account required.** zenX Shipping requires a ShipStation account. Connect your carriers in ShipStation first. Classic mode uses a ShipStation API key + secret and quotes parcel only (UPS/FedEx/USPS). Version 2 uses a ShipStation v2 API key and can quote parcel + freight; freight also requires a connected freight provider in ShipStation. Demo mode shows sample rates and does not need an account.

Everything through your own ShipStation account at Zen Cart checkout,
via **ShipStation API v2** — quote only, never buys a label or books
freight.

- **Parcel:** `POST /v2/rates` (api-key header), carrier IDs
  auto-discovered from `GET /v2/carriers`, multi-package in one call.
  Discounted UPS/FedEx/USPS rates (Ground Saver, Ground Advantage…)
  instead of retail carrier rates.
- **Freight (LTL):** `POST /v2/freight/quotes` against a freight
  provider connected in ShipStation (auto-discovered), pallet
  handling unit, product freight class/NMFC, liftgate/notify/
  residential accessorials.
- **Vendor origins:** cart grouped by ship-from origin. Each product's
  Shipping tag/vendor resolves via the saved vendor origins
  (Tools > zenX Shipping > Vendor ship-from origins, Add/Edit buttons —
  no JSON to type), then the origins already on file, then the store.
  Each origin leg is rated separately and summed. Vendor pickup
  addresses are managed the same way (Vendor pickup addresses).
- **Store rules built in:** flooring ≤3 cartons = call for shipping,
  >3 cartons = freight only; free shipping over threshold with
  never-free flag/longest-side limit, no weight limit. POS/admin exempt from carton rule.
- **Carrier rules are built in:** each Shipping tag only
  shows the carriers/services chosen there for its weight band and
  destination region (e.g. a light-parcel tag USPS only up to 5 lb, UPS Ground only
  5–150 lb, freight over 150 lb; a FedEx tag Ground/Home only;
  a freight-only tag freight only). UPS Ground Saver stays hidden unless explicitly allowed.
- **Store + vendor local pickup are built in:** $0 pickup at your
  store (Store Origin name/address; region from Store Pickup
  Postcodes, else the configured Stock - Local region, else all
  postcodes — no separate Store Pickup module needed) and free
  pickup at the vendor warehouse for every enabled Vendor Pickup
  method when the customer postcode is in its pickup region;
  disabled methods stay hidden; flooring ≤3 cartons can still be
  picked up (with a call-for-shipping note).
- Classic API fallback (parcel, store origin) when API_VERSION=classic.
- Demo mode with labelled sample parcel + freight rates, plus a
  Tools > zenX Shipping test page (parcel/freight, origin lookup).

GPL-2.0. ShipStation is a trademark of its owner; not affiliated.
- **Freight delivery-location choice:** Commercial / Residential /
  Construction / Terminal Pickup dropdown (+ Inside Delivery),
  remembered cart → checkout; vendor pickup shows warehouse
  address + Ready-for-Pickup-By processing date. The package
  renders the dropdown itself (footer observer + popup-estimator
  template override), so it shows on stock Zen Cart and
  ZCA Bootstrap templates with no template edits; templates that
  already print the quote's `html_input` are detected and never
  get a second copy.

## zenX-owned shipping data (independence)

Carrier rules, tag mapping, vendor origins, pickup warehouses/ZIP
regions/addresses, processing days and boxes live in zenX Shipping's
own tables (`zenx_shipping_*`). Quoting never reads another shipping
module's tables or files. The product-edit **Shipper** dropdown
(Stock + vendor tags, values preserved exactly) is zenX-owned:
`admin/includes/languages/english/zenx_shipping_custom_product_field_functionality.php`
plus an admin observer that renders/saves it without double-loading.

Install: plugin installer creates the tables (with your `DB_PREFIX`) and adds the optional product shipping columns when missing — see Install/Uninstall below. If the store already has
configured shipping data, open **Tools > zenX Shipping** and click
**Migrate existing shipping data into zenX Shipping** (one click,
idempotent, counts shown). Managers on the same page: carrier rules,
vendor pickup warehouses, processing days, boxes (search/add/edit/
delete), pickup addresses and ship-from origins. Loose items pack
into the smallest box that fits; own-box items ship alone. Generic
installs without existing data start empty and use Default Services.

## Install

1. Back up the store database first.
2. Upload the plugin folder so it sits at
   `zc_plugins/JnsShipStationRates/v1.0.5/` in your Zen Cart root
   (the zip already contains that `JnsShipStationRates/v1.0.5/`
   layout — unzip it into `zc_plugins/`), then install the plugin
   (Admin > Modules > Plugin Manager). The
   installer registers **Tools > zenX Shipping**, creates the seven
   zenX tables with your store's `DB_PREFIX` (for example
   `zen_zenx_shipping_methods` when the prefix is `zen_`), and adds
   the optional per-product shipping columns listed below when a
   vanilla store does not already have them. Existing columns and
   data are never altered, and tables left by a pre-`DB_PREFIX`
   version are adopted (renamed to the prefixed name) rather than
   orphaned.
3. Modules > Shipping > install **zenX Shipping**. It ships
   **disabled with blank credentials**; leave it disabled until your
   ShipStation key and store origin are entered and test quotes look
   right, or turn on Demo Mode to try it with sample rates.
4. If the store already has configured shipping data, open
   **Tools > zenX Shipping** and click **Migrate existing shipping
   data into zenX Shipping** (one click, idempotent). A fresh vanilla
   store has nothing to migrate: it starts empty, quotes from the
   store origin, and uses the Default Services list.

### Optional product columns (added by the installer when missing)

`products_length`, `products_width`, `products_height`,
`product_ships_in_own_box`, `product_is_always_free_shipping`,
`Shipping` (the Shipper tag), `vendor`, `ships_from_vendor`,
`products_pallet_qty` and the zenX-owned freight fields
`zenx_freight_enable`, `zenx_freight_class`, `zenx_freight_length`,
`zenx_freight_width`, `zenx_freight_height`, `zenx_freight_nmfc`,
`zenx_freight_hzmt`, `zenx_freight_package_type`,
`zenx_freight_commodity_type`, `zenx_freight_content_type` and
`zenx_protect_from_freezing` on `products`, plus
`products_attributes_length/width/height` on `products_attributes`.
Note: `products_length/width/height`, `product_ships_in_own_box`
and `product_is_always_free_shipping` are stock Zen Cart 2.x
columns (already present on 2.2; the installer only adds them if a
store is somehow missing them) — never drop them. The columns this
plugin itself adds are `Shipping`, `vendor`, `ships_from_vendor`,
`products_pallet_qty`, the `zenx_freight_*` fields,
`zenx_protect_from_freezing` and the three attribute dimension
columns. The installer creates the zenX freight fields itself, so a
shop without FreightQuote gets every field from zenX alone, and a
shop running both plugins keeps separate values. On upgrade, values
already stored in the legacy FreightQuote columns
(`products_freightquote_*`, `products_protect_from_freezing`) are
copied into the zenX fields; the legacy columns are left untouched
(FreightQuote may own them) and are read only as a fallback when a
zenX field is empty. Writes go to the zenX fields only.
Defaults are safe (no dimensions, store origin, free-shipping
eligible, no freight class/NMFC/pallet quantity), and every read is
guarded, so quoting also works if a column is later removed. The
product-edit **Shipper** dropdown saves to `products.Shipping`.

The flooring carton rule finds flooring by category: set
**Flooring Category IDs** / **Molding Category IDs** in the module
settings, or leave them blank to match categories named "Flooring"
and "Moldings". Turn the rule off if you do not sell flooring by the
carton.

## US destinations only + outbound lookups (disclosure)

Quoting is for **US destinations only** (5-digit ZIP codes).
Besides ShipStation (the plugin's purpose), two optional outbound
lookups can happen, and neither reports store data to the plugin
author:

1. **ZIP-to-city (api.zippopotam.us)** — when the cart estimator
   has a ZIP but no city, the ZIP is sent to `api.zippopotam.us`
   to resolve city/state so USPS/freight can quote. Setting
   **ZIP-to-City Lookup** (off by default on new installs; turn it
   on to enable the lookup) controls this; zip-only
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

## Upgrade / reinstall

Back up first, then use Plugin Manager upgrade/install as prompted.
Schema repair is idempotent and preserves merchant configuration,
zenX tables and product shipping data.

## Uninstall

1. Modules > Shipping: remove **zenX Shipping** (this deletes its
   settings, credentials included).
2. Modules > Plugin Manager: uninstall **zenX Shipping**. That
   deregisters the Tools page and admin-profile registration,
   removes the module from the installed-shipping-modules list, and
   deletes any remaining `MODULE_SHIPPING_ZENXSHIPPING_*`
   configuration (including the Google Places key).

By design, uninstall **keeps merchant shipping data** so an
accidental uninstall does not destroy your setup: the seven
`zenx_shipping_*` tables (with your `DB_PREFIX`, if any) and the
product shipping columns/data remain, and reinstalling reconnects
to them. Settings and credentials must be re-entered after a
reinstall.

### Complete removal / purge (only if you truly want the data gone)

Back up first. After uninstalling as above, delete the plugin
folder `zc_plugins/JnsShipStationRates/` and run SQL like the
following, replacing `PREFIX_` with your Zen Cart `DB_PREFIX`
(often blank, in which case remove `PREFIX_` entirely):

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

The optional product columns are shared territory — other shipping
tools may use some of them (for example the freight class/NMFC/
pallet fields). Only drop a column if you are sure nothing else
uses it:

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

**WARNING — never drop stock Zen Cart columns.** `products_length`,
`products_width`, `products_height`, `product_ships_in_own_box` and
`product_is_always_free_shipping` are standard Zen Cart 2.x product
fields that core reads and writes. They are **not** part of this
purge. Dropping them deletes every product's dimensions and breaks
product saves in the admin. The purge below drops only columns this
plugin added.

This purge
permanently deletes zenX Shipping setup data; it does not delete
Zen Cart orders, products or customers.
