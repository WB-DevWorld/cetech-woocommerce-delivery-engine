# Integrations

What the plugin connects to, how, and how well each connection is proven. State on 24 December 2026.

"Proven" means that somebody saw it work, not that code exists.

## Other plugins, themes and services

| System | How it connects | Status | Evidence or gap |
| --- | --- | --- | --- |
| WooCommerce | Hooks, a shipping method, Store API, order data functions | **VERIFIED** on 11.3.1 and 11.4.1, classic and block checkout | [regression record](../../scripts/qualification/m3/M2-REGRESSION-1.0.0-m3.0-dev.7-source-wp72.md) |
| Action Scheduler | Background jobs, inside WooCommerce | **VERIFIED** in CI | |
| CETECH open places | Ghana file from the public repository [cetech-open-places](https://github.com/WB-DevWorld/cetech-open-places), downloaded when staff ask, or uploaded | **VERIFIED** on a throwaway shop, 25 December 2026. Not on staging | Data under ODbL 1.0: credit on a public page |
| GeoNames | Country files, downloaded when staff ask, or uploaded | **VERIFIED** for Ghana | Data under CC BY 4.0: name the source when showing it |
| Page caches | Pages with personal values are kept out. Product messages are the same for everyone; WP Rocket, WP Super Cache, W3 Total Cache and LiteSpeed are emptied when one starts, ends or changes, which was not tried with a real cache | **VERIFIED** with WP Super Cache. **UNKNOWN** with WP Rocket on this version | [#268](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/268) |
| Redis object cache | Through WordPress only | **VERIFIED** on a throwaway shop with Redis Object Cache 3.1.2: orders on both checkouts, 25 December 2026. **HISTORICAL** on test sites with older versions | |
| WoodMart theme | WooCommerce's normal hooks, no special code | **HISTORICAL** for M2. **UNKNOWN** for the batch | acceptance list |
| WCFM marketplace | Sellers are kept out of delivery administration, always on when WCFM is present | **HISTORICAL**, tested in September | [record](../POST-RC9-WCFM-ISOLATION-QA.md) |
| WPML | The names, descriptions and instructions staff type are listed in WPML's String Translation and shown in the shopper's language. A translated product uses the delivery settings of its original. Only WPML's documented hooks are used (`src/Integrations/WPML`). Always on when WPML is present, no switch | **VERIFIED** with a stand-in for those hooks: four French orders on both checkouts, 25 December 2026. On staging with the real WPML 5.4.2, French product pages show the plugin's French (25 December). **UNKNOWN** with it: texts staff type and a French order. Its multicurrency is in the row on currency switchers | [how to translate](../operations/OPERATIONS_GUIDE.md#translate-what-staff-typed-wpml) |
| VitePOS | None. The reserved switch name was removed in `dev.13` | **Not in the plugin** | |
| Currency switchers | The plugin reads the rates of the switcher and converts each delivery fee once (`src/Integrations/Currency`). Built in: WOOCS/FOX, WPML's multicurrency (WCML), CURCY, YayCurrency, Currency Switcher by WP Wham, WPC Multi Currency, Price Based on Country, WooPayments and Aelia. Others connect through the filter `cetech_de_currency_switcher`. An unknown one gives a warning in System Status | **VERIFIED** on a throwaway shop with orders in two currencies on both checkouts: WOOCS 1.5.9 (25 December 2026, from `dev.30`), and from `dev.37` on 26 December WCML 5.9.3, CURCY 2.2.25, YayCurrency 3.3.5, WP Wham 2.16.7, WPC 1.1.4, Price Based on Country 4.4.2 and WooPayments 11.3.1 with a simulated account, each also with rounding and tax on the classic checkout. WOOCS also on staging with `dev.32` (26 December): one order with next-day delivery in each of its two currencies, with one fee from the product page to the order. **STAND-IN ONLY:** Aelia, a paid plugin. **UNKNOWN**: the paid versions of these plugins, and WCML together with WPML and translated products | [known limit](../knowledge/KNOWN_ISSUES_AND_TECHNICAL_DEBT.md#known-limits), [how it works](ARCHITECTURE.md#currencies) |
| Payment plugins (Paystack and others) | Through WooCommerce order statuses. On the block checkout the plugin checks the order first on `woocommerce_rest_checkout_process_payment_with_context`; other plugins may listen after it | **VERIFIED** on a throwaway shop with the Paystack plugin 5.9.0 and simulated answers from Paystack, both checkouts, 25 December 2026, from `dev.19`. Before that, the block checkout refused every order while such a plugin was active. **UNKNOWN** with Paystack itself | [lesson 66](../../LESSONS_LEARNED.md) |
| Cities Shipping Zones, and others that fill the region field with cities | [CheckoutRegionMap](../../src/Application/Destination/CheckoutRegionMap.php) reads each entry as a region and town. It works with any such plugin through WooCommerce's own list of regions, and names none | **VERIFIED** on a throwaway shop with version 1.3.4: orders on both checkouts, 25 December 2026. Not tried: its own shipping prices by distance, its extra region field and its shipping zones. A shop that takes places and prices from this plugin does not need it | [decision 50](../knowledge/TECHNICAL_DECISIONS.md), [staff steps](../training/14-LOCATION-PACKS-AND-GEOGRAPHY.md#match-cities-at-the-checkout) |
| Search engines | schema.org `OfferShippingDetails`, added to the product data that WooCommerce prints. Switch `enable_search_delivery_details` | **VERIFIED** on a throwaway shop with WooCommerce 11.4.1: the published price and days are those of the cart. **UNKNOWN** in Google itself and with SEO plugins | [Google's rules](https://developers.google.com/search/docs/appearance/structured-data/merchant-listing), read in December 2026 |
| WhatsApp (Meta's Cloud API) | The plugin posts one approved text per shipment status, for orders whose customer asked. Off by default | **UNKNOWN**: tried against a simulated answer only, no real message was ever sent | [what is needed](../operations/WHATSAPP_MESSAGES.md) |
| WhatsApp (a link the customer opens) | After an order, a button opens `wa.me` with a ready-written message to the shop. The plugin sends nothing and learns nothing back. Off by default | **VERIFIED** on a throwaway shop up to the link. **UNKNOWN** on a real phone | [the guide](../operations/WHATSAPP_ORDER_CONFIRMATION.md) |
| Carriers | None. Staff type tracking details | By design | constitution, section 10 |

## Interfaces that others can use

| Interface | Contract | Switch | Proven with a real outside system |
| --- | --- | --- | --- |
| REST API `cetech-de/v1` | [api/README.md](../api/README.md), [OpenAPI file](../api/cetech-de-v1.openapi.json) | `enable_rest_api` | No |
| Delivery block in WooCommerce's order response | Same page | `enable_rest_api` | No |
| Events and signed webhooks | [EVENTS.md](../api/EVENTS.md), [AsyncAPI file](../api/cetech-de-events-v1.asyncapi.json) | `enable_webhooks` | No. Never fired by a real checkout on a real site |
| Commands | [cli/README.md](../cli/README.md) | none | Used on throwaway shops |
| Shortcodes and blocks: Delivery selector, Delivery information, Shopping destination | `src/Presentation/Embeds`, `assets/blocks` | `enable_delivery_embeds` | Throwaway shops, with Storefront and Twenty Twenty-Five |
| Shortcode and block: Delivery status | `src/Presentation/Frontend/DeliveryStatusPage.php`, `assets/blocks/delivery-status` | `enable_delivery_status_page` | Throwaway shop |
| PHP hooks | [CODE_REFERENCE.md](../reference/CODE_REFERENCE.md#extension-points-for-php-code-8) | none | |

The two contract files are tested against the code, so they cannot drift without a red check. The API is marked experimental. GraphQL is not offered.

### Webhooks in short

- An event is written to `event_outbox` in the same transaction as the change, then sent by a background worker.
- Every message is signed, and the receiver must check the signature and the time.
- Secrets are stored encrypted. Failed messages are tried again.
- A receiver can get a message twice or late. It should use the event id, then read the current state from the API.

## Related projects

| Project | Relation |
| --- | --- |
| [cetech-open-places](https://github.com/WB-DevWorld/cetech-open-places) | An open list of places, built by the same owner. **Not connected** to the plugin yet. The data licence is ODbL 1.0 |
| Delivery HQ, [`hq/`](../../hq/README.md) | A future central delivery service with its own contract. Off, not deployed |
| Manual MoMo, [`manual-momo/`](../../manual-momo/README.md) | A separate payment plugin, joined only through WooCommerce's order statuses. **VERIFIED** on a throwaway shop with both plugins, 26 December 2026: no shipment record while the order is On hold, on both checkouts. **NOT TRIED:** pickup days of a cancelled MoMo order; in the code a cancelled order gives them back. Never add it to the cash on delivery methods |
| FLAIROC's Next.js shop, on [Medusa](https://github.com/WB-DevWorld/CETECH_Medusa) | None in code: that shop doesn't use this plugin. The same charges should hold in both of FLAIROC's shops. Medusa keeps them for each **company**, not for each shop: [what it can hold](#flairocs-nextjs-shop-on-medusa) |
| Commerce Bridge | A planned reader of the API and events. What we offered is in [COMMERCE-BRIDGE-INTERFACE.md](../m3-m8/COMMERCE-BRIDGE-INTERFACE.md) |
| DonLoft and the Commerce Bridge's picture store | None. Neither this plugin nor Delivery HQ reads, stores or publishes a product's pictures or papers. The WooCommerce shop keeps its own in WordPress's media library. All teams agreed on 24 December 2026 that this shop keeps its library until it is replaced or connected, that battery test papers (UN 38.3) stand in the product system as private papers, and that proof of delivery is not one of those papers: [the agreed text](https://github.com/WB-DevWorld/DonLoft/blob/main/docs/34-product-files.md#what-the-teams-agreed). The owner has not approved it yet. A file taken down in the picture store must also be deleted by hand in this shop, if it holds a copy |
| Storefront team | Shares our lessons, in their repository's `docs/lessons/delivery-engine/` |

## FLAIROC's Next.js shop on Medusa

The owner asked for this shop on 2 January 2027: Ghana first, countries abroad later. Who does what stands in [CETECH-ERPNext issue 352](https://github.com/WB-DevWorld/CETECH-ERPNext/issues/352). Our part is the delivery charges.

**VERIFIED** on a local Medusa (its `main`, `78196ec`) with a pretend payment, 2 January 2027. **NOT TRIED:** staging, the real Paystack, the storefront.

| Question | Answer |
| --- | --- |
| Ghana | Medusa's `add-company` makes the same choices and charges as for the other companies: same day, next day, bus station, free delivery from an amount, and collection. Nothing has to be built |
| Another company's charges | Unchanged by the new company, by its shop, by a later seed and by a changed FLAIROC price |
| Two shops of one company | They share its charges. A different charge for each shop isn't possible without more work |
| Collection | Switched off for FLAIROC until its pickup place is known, because Medusa's text names another company's store. It stays off after a seed |
| A charge for each country | Possible today as one fixed amount |
| A charge for each product and country | **Not possible today.** It needs new code in Medusa |

**PROPOSED for abroad.** We want one model in both of FLAIROC's shops. The ERPNext and Medusa teams have not agreed to it yet, and it isn't built.

- ERPNext holds one list and sends it to this plugin and to Medusa. A row has `SKU`, `country`, `delivery`, `further_piece`, `import_duty` and `customs_fee`, with amounts in cedis. A size without its own row uses the product's row.
- An empty amount means "not sold there", never "free". Only `further_piece` may be empty: then each piece pays its full delivery.
- Where `further_piece` is filled in, the piece with the highest delivery pays it in full, and each other piece pays its own `further_piece`. Import duty and customs fee always count for each piece.
- The customer sees one shipping fee with import duty inside. The order keeps `delivery`, `import_duty` and `customs_fee` apart, in its own currency. They add up to the shipping line, and a rounding difference goes to `delivery`.
- A customer abroad who pays in cedis must get their own country's price converted, not Ghana's price.

## Before you add an integration

1. Agree on one call with one real system, and let it use that call before you write the next ([why](../knowledge/WHAT_WE_WOULD_DO_DIFFERENTLY.md#api-and-integrations)).
2. Core code must work without it.
3. Put the adapter in `src/Integrations` or a module, never in Domain.
4. Send no supplier, origin, cost or address that the receiver does not need.
5. Update this page with what was really tested.
