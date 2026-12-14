# zenX Shipping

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
- **Vendor local pickup is built in:** free pickup at
  the vendor warehouse for every enabled Vendor Pickup method when
  the customer postcode is in its pickup region; disabled methods
  stay hidden; flooring ≤3 cartons can still be picked up.
- Classic API fallback (parcel, store origin) when API_VERSION=classic.
- Demo mode with labelled sample parcel + freight rates, plus a
  Tools > zenX Shipping test page (parcel/freight, origin lookup).

GPL-2.0. ShipStation is a trademark of its owner; not affiliated.
- **Freight delivery-location choice:** Commercial / Residential /
  Construction / Terminal Pickup dropdown (+ Inside Delivery),
  remembered cart → checkout; vendor pickup shows warehouse
  address + Ready-for-Pickup-By processing date.

## zenX-owned shipping data (independence)

Carrier rules, tag mapping, vendor origins, pickup warehouses/ZIP
regions/addresses, processing days and boxes live in zenX Shipping's
own tables (`zenx_shipping_*`). Quoting never reads another shipping
module's tables or files. The product-edit **Shipper** dropdown
(Stock + vendor tags, values preserved exactly) is zenX-owned:
`admin/includes/languages/english/zenx_shipping_custom_product_field_functionality.php`
plus an admin observer that renders/saves it without double-loading.

Install: plugin installer creates the tables. If the store already has
configured shipping data, open **Tools > zenX Shipping** and click
**Migrate existing shipping data into zenX Shipping** (one click,
idempotent, counts shown). Managers on the same page: carrier rules,
vendor pickup warehouses, processing days, boxes (search/add/edit/
delete), pickup addresses and ship-from origins. Loose items pack
into the smallest box that fits; own-box items ship alone. Generic
installs without existing data start empty and use Default Services.
