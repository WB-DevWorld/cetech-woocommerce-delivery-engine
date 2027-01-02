# M3–M8 batch: run state

**The original M3–M8 scope is no longer valid** (Frank, 2026-12-20). The project is being replanned. This file says what the batch branch contains and what is still open. The plan that produced it, including its waves, gates and lanes, is history and must not be continued from here.

Last updated: 2026-12-24, from live GitHub and the batch source, together with the pull request that carries this text.

## What the batch contains

Source identity `1.0.0-m3.0-dev.65`, schema target 16. `master` has all of this except #292, #293, #295, #303, #309, working API writes (`dev.9`) and everything new from `dev.11` to `dev.65` (`dev.59`, `dev.61` and `dev.64` are not in it), since #287 (2026-12-24, `d9286874`). Migration 13 is for delivery events, 14 for pickup hours and capacity, 15 (`dev.14`) for riders, and 16 (`dev.20`) for returns. It holds `1.0.0-m2.6` and these additions:

| Area | Built | Switch (default off) | Pull requests |
|---|---|---|---|
| Promised delivery dates | Dates on the product page, cart, checkout, order pages and emails, falling back to the M2 duration when no rule applies. The date is frozen on the order at placement. Product pages stay page-cacheable | `enable_promised_dates` | #206, #207, #208, #214, #220, #221, #223 |
| Promise rules | Guided staff screen; saved rules are the ones the engine uses. A version takes effect when published; future start dates are refused | `enable_promised_dates` | #215, #219 |
| Emergency pause | Administrators only, with reason, optional end time, banner and audit trail | `enable_emergency_pause_control` | #211, #218 |
| Shortcodes and blocks | Delivery selector, delivery information, advisory shopping destination. The delivery status page has its own block (`dev.16`) | `enable_delivery_embeds` | #210, #223 |
| REST API | `cetech-de/v1`: reads, three shipment writes with idempotency keys (change a status, with the real time of a late delivery report, not in `dev.7`; set the carrier, tracking number and link, not in `dev.7`; create the shipments of a pay-on-delivery order), a delivery block on WooCommerce's order response, and two reads for a system that publishes products: the shop's delivery setup, from `dev.35` also for a country or place with a link to the page that repairs a gap, and the delivery of one product (`dev.32`) | `enable_rest_api` | #209, #239, #247, #292, #295, #367, #368 |
| Delivery events and webhooks | Events recorded in three new tables and sent as signed webhooks | `enable_webhooks` | #242 |
| Bulk imports | Undo of a configuration import restores the earlier records; replace mode keeps every Delivery Area rule; every product CSV row is imported; an area rule that can never match is refused; pickup hours, closures and capacity travel in the configuration export | none | #243, #255, #267 |
| Cash on Delivery | Staff can name other pay-on-delivery methods, not only WooCommerce's own | none | #253 |
| Shipments | Every write moves `updated_at`, stamped from the database clock | none | #213, #248 |
| Delivery Work | The staff's list of open orders and a guided page for each: four steps for a delivery, three for a pickup, one next action, a way back, the next order. Recording "packed" is a note in the history, not a status. New in `dev.34` | `enable_shipment_records` |
| Today's Deliveries | Staff page for a day: address, call and WhatsApp buttons, area, one status change for many, printed list. After `dev.11` | `enable_shipment_records` | see [CHANGELOG](../../CHANGELOG.md) |
| Delivery Report | Staff page and spreadsheet files: orders, late and failed deliveries and delivery income of a period, with how each is counted. Reads only. New in `dev.28` | `enable_shipment_records` | see [guide](../operations/DELIVERY_REPORT.md) |
| Riders | A private, expiring link opens a phone page with one rider's own deliveries: address, call and WhatsApp, delivered or not, and the cash collected. Staff give out deliveries, stop links and mark cash as received. No payment or order is changed. Not in the Activate button. Adds two tables. New in `dev.14` | `enable_rider_page` (needs `enable_shipment_records`) | see [CHANGELOG](../../CHANGELOG.md) |
| Parcel labels | Staff print a label for a delivery or pickup, on A4 or on a label printer, with a QR code that opens the shipment for signed-in staff. Nothing is stored. Not in the Activate button. New in `dev.18` | `enable_delivery_labels` (needs `enable_shipment_records`) | see [CHANGELOG](../../CHANGELOG.md) |
| Returns | Staff record goods that come back, and the customer sees where the return stands. The shop's returns policy is a setting that starts empty. No refund, stock, order or shipment is changed. Not in the Activate button. Adds two tables. New in `dev.20`. From `dev.24` an administrator edits the reasons and ways back | `enable_returns` (needs `enable_shipment_records`) | see [CHANGELOG](../../CHANGELOG.md) |
| Price by weight or size | Rows on a Delivery Charge: from this weight, or this longest side, this price. New in `dev.26` | none, blank by default | see [CHANGELOG](../../CHANGELOG.md) |
| Date from the payment | For Delivery Options that staff tick, a payment after the cut-off moves the promised date and tells the customer. New in `dev.31`, no option ticked | none; works with `enable_promised_dates` | see [guide](../operations/OPERATIONS_GUIDE.md#dates-that-count-from-the-payment) |
| Holidays | One list for the shop, in the setup and on its own page. Staff say for each day whether deliveries are available, and whether pickup is closed. All date rules use it. New in `dev.31`, no switch | none; works with `enable_promised_dates` | see [guide](../operations/HOLIDAYS.md) |
| Company days from ERPNext | A shop that follows its company reads the closed and open days every hour; they win over its own list. The last good copy stays when ERPNext can't be reached. Not in the Activate button. New in `dev.44`, tried with a stand-in for ERPNext only | `enable_company_days` | see [guide](../operations/COMPANY_DAYS.md) |
| Product messages | Staff write short messages such as "Pre-order", with a waiting time, a start and end, and rules for which products. Customers see them on product pages, in lists, in the cart and on orders, and an order keeps them. Not in the Activate button. Not tried with WoodMart. New in `dev.21` | `enable_product_messages` | see [guide](../operations/PRODUCT_MESSAGES.md) |
| Order confirmation by WhatsApp | After the order the customer sends the shop a ready-written WhatsApp message with one button. Optional text field at checkout. A normal link, no WhatsApp Business account. Not in the Activate button. New in `dev.23`. See [the guide](../operations/WHATSAPP_ORDER_CONFIRMATION.md) | `enable_whatsapp_order_confirmation`, and a number | see [CHANGELOG](../../CHANGELOG.md) |
| Saved delivery places | Signed-in customers save up to 20 places and pick one on a product or at checkout. Both checkouts name the whole address and refuse a mixed one. Not in the Activate button. Not tried with WoodMart or WP Rocket. New in `dev.65` | `enable_saved_places` | see [guide](../operations/SAVED_PLACES.md) |
| Delete all data | An administrator types a confirmation in Settings; if the plugin is deleted within 24 hours, its data goes too. WooCommerce orders stay. New in `dev.15` | none, confirmed each time | see [CHANGELOG](../../CHANGELOG.md) |
| MySQL 8 | Guarded checkout writes read the isolation level on MySQL 8 as well as MariaDB | none | #234 |
| M2 line fixes | Rate-card delete guard, transactions that join an open one, one migration run at a time (#233 on the M2 line) | none | #248 |
| Checkout connection | Works on sites with a `db.php` drop-in; an emergency-pause read no longer takes a lock | none | #238 |
| Checkout with a supplier, origin or logistics profile | Classic checkout refused every delivery product whose settings name one of them. `dev.2` to `dev.4` and `master` have this fault; the M2 line does not have the check that caused it | none | #266 |
| Pickup and shipping zones | Pickup orders were refused when our Delivery method was only in the shop's own shipping zone | none | #269 |
| Block checkout | The delivery address step was hidden on desktop screens, so no delivery order could be placed there | none | #270 |
| Product with options | A bare add-to-cart link, with no option chosen, ended in a critical error page. The shopper is now asked to choose. `dev.2` to `dev.6` have this fault | none | #272 |
| Refused checkouts | Written to the WooCommerce log under the reference the shopper sees. After `dev.10`, Needs Attention lists them too, one row per reason, until staff mark the row as checked | none | #270, #314 |
| Emails about refused checkouts | Staff whose addresses are in Settings get an email when checkout refuses customers: one an hour for each reason, one a day during a pause, no customer details. Not in the Activate button. New in `dev.27` | `enable_refused_checkout_emails` | see [guide](../operations/OPERATIONS_GUIDE.md#emails-about-refused-checkouts) |
| Cached product pages | A page showing one shopper's saved location, or the pause notice, stays out of the page cache | none | #268 |
| Changed delivery price | If the price changed since the customer last saw it, the order is not placed the first time: the message names the old and new price, and placing it again confirms. Classic and block checkout. There is no price hold | none | #278 |
| Phones | The Delivery and Store Pickup switch, location fields, cart table and buttons fit small screens; "Your deliveries" shows the new pickup day after a day fills up | none | #277 |
| Checkout address | Delivery items without an address of their own take the address typed at checkout, if it lies in the place chosen on the product. Otherwise the page names the item and says why. A changed price is confirmed first. The block cart editor has country and region lists and town suggestions | none | #281, `dev.12` |
| Storefront limits and refusals | See "Found on 2026-12-23" below | none | #280 |
| Delivery and pickup statuses | Out for delivery, failed attempt, returned to store, ready for collection and collected. The delivery statuses work whenever shipment records are on; the switch covers pickup records only. A pickup not collected after 7 days is listed in Needs Attention; nothing is cancelled. Staff can keep a pickup 7 days longer | `enable_pickup_collection` | #260, #265, #274 |
| Status emails | Six customer emails sent on status changes. Staff can edit the main message of each, and enter a contact number for customers in Settings | `enable_shipment_status_emails` | #263, #265, #274 |
| Pickup hours and capacity | Weekly hours, closures, preparation time and orders per day for each Pickup Location. The engine plans the first open day with room and reserves it at checkout. A location with nothing set works as before. The Activate Delivery Engine button turns it on. Rules: `docs/m3-m8/L6-PICKUP-SCHEDULE.md` | `enable_pickup_schedule` | #258, #269 |
| Command-line tools | WP-CLI commands that read status, configuration, shipments and the pause, and commands for imports, shipments and the pause. The `bulk` commands need a named staff member with the right permission, and ask before they apply, cancel or undo | none | #240, #250, #254, #261, #276 |
| Personal data | WordPress's export and erase tools cover the saved shopping destination, orders, shipments and saved carts. Keep time, off | none | #252, privacy pull request |
| Older unpaid orders | An unpaid order is paid at the delivery price saved on it, also after the rate changed. Not in `dev.7` | none | #284 |
| Delivered completes the order | A paid order in Processing becomes Completed once every item was delivered, collected or refunded. Not in `dev.10`, and not in the Activate button | `enable_complete_order_on_delivery` | #314 |
| Hidden order fields | WooCommerce's own order API and webhooks give only the plugin's fields that the Commerce Bridge reads. Not in `dev.10` | none | #316 |
| Completed before a shipment | Such an order no longer starts a shipment "Awaiting fulfilment". Not in `dev.10` | none | #315 |
| Interrupted upgrades | An upgrade from version 2 or 3 that stops half way finishes on the next request. Not in `dev.10` | none | #317 |
| Clean start | An administrator empties the plugin and keeps installed locations. Orders stay; what is removed goes into an encrypted file for 30 days. Not in `dev.10`. See [the guide](../operations/CLEAN_START.md) | `enable_clean_start` | this version's pull request |
| Delivery details for search engines | Price and days in the product data that WooCommerce prints, per country, when every address in the country has an option. Not in `dev.11`, and not in the Activate button | `enable_search_delivery_details` | this version's pull request |
| Delivery fee after the order | For places without a price: the customer orders, staff send a fee, the customer accepts it or collects. Not in `dev.11`. See [the guide](../operations/DELIVERY_FEE_AFTER_ORDER.md) | `enable_delivery_fee_after_order` | this version's pull request |
| Price rules | On each Delivery Charge: free from an order amount, an order-by time and a minimum order. Blank means nothing changes. New in `dev.13` | none | #327 |
| Delivery status page and WhatsApp messages | Customers follow a delivery without signing in, and can ask for WhatsApp messages. No real WhatsApp message was ever sent. New in `dev.13` | `enable_delivery_status_page`, `enable_whatsapp_updates` | #328 |
| Ghana place list | CETECH's own list in Location Packs and the Setup Guide, and local names added by staff. New in `dev.13` | none | #326 |
| Price from the town alone | The product page lists only served places and shows the price once a town is chosen. Checkout opens with that town. New in `dev.13` | none | #324 |
| Translations | `languages/` holds a template with every text, and French since `dev.17`, machine-made and not yet read by a French speaker | none | this version's pull request |
| Central delivery service (Delivery HQ) | The first part of a separate WordPress plugin in `hq/`, for a site that is not a shop. It is not in the plugin package, changes no plugin code or table, and answers nothing until it is switched on. Not deployed anywhere. See `hq/README.md` | its own | #288 |
| CI and records | Checks on pull requests into `batch/**` and `fix/m2-2026-10`, WP-CLI pin, PHP 8.5.13 pin, regression records, project history and lessons, README and navigation | none | #204, #212, #216, #222, #224, #231, #235, #241, #249, #251, #259, #279, #283 |

**Evidence.** The newest package is `1.0.0-m3.0-dev.57`, built from `85314b50` ([run 52173320152](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/actions/runs/52173320152), ZIP SHA-256 `0b78e8577c0876b5e76be62dfd80ce6e9e65a870a05e665672ba494d40549769`), with database version 16. Before it came `1.0.0-m3.0-dev.56`, built from `11aa5cd7` ([run 52167636551](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/actions/runs/52167636551), ZIP SHA-256 `cce35aee73ebec23f8a2354d0a67bd4f33a06e9ff37b5800ab98d0bd400c8745`), with database version 16. Before it came `1.0.0-m3.0-dev.54`, built from `f3670be0` ([run 52078697974](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/actions/runs/52078697974), ZIP SHA-256 `ee3155e6d42a623ad6b04e0d83220c536dba061ee805c89f699883ab26434e72`), with database version 16. Before it came `1.0.0-m3.0-dev.53`, built from `6cd31994` ([run 52033450441](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/actions/runs/52033450441), ZIP SHA-256 `27d1e56859ebc2238386f101004e302e419b8da0848caf5d973e57718b7ec109`), with database version 16. It holds `dev.51` and `dev.52`, which have no package of their own, and was not installed on staging by itself. Before it came `1.0.0-m3.0-dev.50`, built from `e2a2e23a` ([run 52024128865](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/actions/runs/52024128865), ZIP SHA-256 `60b6d92b76574d489eb0d91497d9cedf31a11faefb6146ac4c62e177d51727c9`), with database version 16. Before it came `1.0.0-m3.0-dev.49`, which was not installed on staging by itself, built from `976f654e` ([run 52017248742](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/actions/runs/52017248742), ZIP SHA-256 `a2ce6edee61db1f29c79f835306e1f029e7a418e0f6b24a2f084608dae5dee64`), with database version 16. Before it came `1.0.0-m3.0-dev.47`, built from `b0e3ea79` ([run 52011672234](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/actions/runs/52011672234), ZIP SHA-256 `e049a54dc43268da98375b0bc84ce2a64ee54bd50fba4f4a6bb7bf297d497234`), and `1.0.0-m3.0-dev.43`, built from `ec266bbe` ([run 52004265485](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/actions/runs/52004265485), ZIP SHA-256 `2db3c87c7f8c45111d27ae1b6abe8a6dd98f60057534c074082933adf58dd729`), with database version 16. Earlier came `1.0.0-m3.0-dev.38`, built from `147ae359` ([run 51986383101](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/actions/runs/51986383101), ZIP SHA-256 `d19023a6d63cd6e0be81d471342ca8e419bc53d81a49cbb2e665535fe3e7e20c`), with database version 16. It installs on both throwaway sites of that run and is on staging since 2026-12-26, about 18:30 UTC. Before it came `1.0.0-m3.0-dev.35`, built from `4f9a7224` ([run 51979172677](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/actions/runs/51979172677), ZIP SHA-256 `047d061c0fe73c63587157fd1ccc63f5a6e620f22768eae2176417f1f7c8fef4`), with database version 16. It installs on both throwaway sites of that run and was on staging on 2026-12-26 from about 17:45 UTC until `dev.38`. Before it came `1.0.0-m3.0-dev.32`, built from `1f561e89` ([run 51974382612](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/actions/runs/51974382612), ZIP SHA-256 `4689fa45c83f9d3bfb431f3c179a16a03150f5c1cf22adc01c35bcc39ae024d0`), with database version 16. It installs on both throwaway sites of that run and was on staging on 2026-12-26 until `dev.35`. Before it came `1.0.0-m3.0-dev.28`, built from `e0065c15` ([run 51852199799](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/actions/runs/51852199799), ZIP SHA-256 `821799fe3b5497c1c1dd6027a55f21de19e2eaca7ce397c186c0c58717c85727`), with database version 16. Before it came `1.0.0-m3.0-dev.22`, built from `dd66fedf` ([run 51843756573](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/actions/runs/51843756573), ZIP SHA-256 `dccb94ef52579f2a2e599c75ececd5234d6fcd491ad2f9114c9fe2c09c598afa`), with database version 16. Before it came `1.0.0-m3.0-dev.17`, built from `7e87e7f2` ([run 51828061369](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/actions/runs/51828061369), ZIP SHA-256 `4fa9ded97c256698cfc913dd4aae50118fc418a868993d6eaa0ad969022677c9`), on staging from 2026-12-25. `dev.15` was built and never installed, and `dev.16` was never built as a package. Before it came `1.0.0-m3.0-dev.14`, built from `4237edcf` ([run 51801220382](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/actions/runs/51801220382), ZIP SHA-256 `5397f90025de1b0e2a8f6b5de7b85370ea9b69ea55a4a98228a1681114f2c5e7`). It installs on both throwaway sites of that run, reaches schema 15 and was on staging on 2026-12-25 until `dev.17`. Before it came `1.0.0-m3.0-dev.13`, built from `1a578d29` ([run 51730845059](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/actions/runs/51730845059), ZIP SHA-256 `4f1519657df7fa2c4d7ddb030aa0f3766c2dc8621462d2648ddca36f7c7f7e36`). It was on staging on 2026-12-25 until `dev.14`. Before it came `1.0.0-m3.0-dev.12`, built from `7cc0cbe8` ([run 51721486305](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/actions/runs/51721486305), ZIP SHA-256 `64fb38b7d23d0b578b3c691c1f5d3a731a9360bfc7de14622bcbd7fc6fd73ef3`), replaced by `dev.13` while it waited for its installation on staging. Before it came `1.0.0-m3.0-dev.11`, built from `95d11557` ([run 51696708738](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/actions/runs/51696708738), ZIP SHA-256 `40817f1d189f47dd58c7a0cefd4a19d19c27c16a4706964e71f15f5ae9fc6516`). It was on staging on 2026-12-25 until `dev.13`. It has the checkout address fault that `dev.12` fixes. Before it came `1.0.0-m3.0-dev.10`, built from `10ef78b4` ([run 51668148160](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/actions/runs/51668148160), ZIP SHA-256 `a0177b30a307d03b860d1402fd2cb4bec0ce700dd4849a7ce25b7cc85e56dc38`). It was on staging from 2026-12-24 until `dev.11`. Before it came `1.0.0-m3.0-dev.9`, built from `a28936de` ([run 51611196795](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/actions/runs/51611196795), ZIP SHA-256 `e107d0e3bdba0d8e6d70f663e65d1aa5daa1cbb372a87bd2a36e8e01b846dd73`). It was on staging on 2026-12-24 until `dev.10`. Its plugin code is `dev.8` plus the API fix. `1.0.0-m3.0-dev.8` was built from `d80a2c29` ([run 51602646754](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/actions/runs/51602646754), ZIP SHA-256 `cd15c0a56d3a4fc1fbf8eb10a652e3c7823bf89f4a93c53b82e968ef9c25cc85`) and must not be installed: its API writes answer 404. `1.0.0-m3.0-dev.7`, on staging before it, was built from `d83a5aa0` ([run 51480031527](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/actions/runs/51480031527), ZIP SHA-256 `94849deabde1200a8fd2e5b500855491eca7b6a22b8033b917931cd8e5eaad6f`). `dev.6` was built from `5caf98b9` (run 51343235747, ZIP SHA-256 `f36aca2a20eb67b60c71e0e650158104e9b8449a71f0b4e6fdf3e087479983f3`). It installed on two empty throwaway sites (PHP 8.3 with MariaDB 11.8, PHP 8.5 with MySQL 8.4) and reached schema 14. Every CI job was green on each pull request in it, including the real-database tests on MariaDB 11.4, MariaDB 11.8 and MySQL 8.4. The `dev.4` and `dev.5` packages must not be used: classic checkout in `dev.4` and block checkout in `dev.5` refuse delivery orders. No staff member has reported on these features yet. The `dev.7` source passed a retest on WordPress 7.2 and WooCommerce 11.4.1 (`scripts/qualification/m3/M2-REGRESSION-1.0.0-m3.0-dev.7-source-wp72.md`).

**Upgrade trial, 2026-12-23.** A throwaway shop (WordPress 7.1.5, WooCommerce 11.3.1, PHP 8.3, MariaDB 11.8) ran `dev.2` with orders placed in a real browser, four shipments with history, rates, areas and settings. Both plugin folders were built from source, not taken from the package.

- Upgrading to `dev.4` moved the database from 12 to 14 and kept every row of the 89 existing tables, apart from version and housekeeping options. The five new tables were added.
- Restoring the database backup and the `dev.2` folder together brought back every row, and a new checkout worked.
- `dev.2` alone over version 14 opened its screens and took an order. Once a shipment held a new status, its shipment list failed.
- `dev.5` and `dev.6` were tried the same way and kept every row too. On `dev.6`, delivery and pickup orders completed on both the classic and the block checkout.
- `dev.6` to `dev.7`, by source: every table and option was identical afterwards. Delivery and pickup orders completed.
- `dev.7` to `dev.8`, by source, 2026-12-24: every row of the 94 tables was identical afterwards. Delivery orders completed on both checkouts and a pickup order on the classic one. An unpaid order kept its delivery price after the rate changed. The three API writes failed on this shop, and in `dev.7` too, and worked with the fix in `dev.9`: tracking set and cleared, a late delivery report kept its time, a repeated request got the first answer, and an id in the body did not redirect the write.
- `dev.9` with #303, by source, 2026-12-24, with shop-wide delivery settings: a virtual product could not be bought before, and could after, alone and together with a delivered one, on both checkouts, and from a basket saved on `dev.9`. The virtual line carries no delivery record or charge. A virtual variation beside a delivered one was tried with #309, at desktop and phone width: its location fields and an earlier choice go away, and come back with the delivered variation. Not tried: online payment.
- Block checkout on `dev.5`: a pickup order completed. On a desktop screen a delivery order could not: WooCommerce prints the order summary twice and hides one copy, and the delivery address step went into the hidden one. The M2 line has the same code. With the fix below, a delivery order completed after the address was added.
- Not covered: a copy of staging's data and its other plugins.

## What stands between `master` and go-live

Frank chose the batch, not the M2 line, for the January 2027 go-live (2026-12-23). It reached `master` on 2026-12-24. Going live needs its own approval, which names the package.

1. **Staging.** A new staging shop, a fresh copy of the live shop, has `1.0.0-m3.0-dev.54` since 2026-12-27, 17:27 UTC: no errors in the setup check, and guest orders for delivery and pickup, the collection day on every page and the station wording were checked. Before it came `1.0.0-m3.0-dev.50` on 2026-12-26 at about 23:30 UTC. A delivery order, a pickup order, prices in US dollars, the report and a part refund were checked. Before it came `1.0.0-m3.0-dev.47` at about 22:25 UTC: delivery, pickup and deletion were checked by 22:40 UTC. One fault was found, [two promises on one pickup](L6-PICKUP-SCHEDULE.md#one-promise-also-on-the-product-page), repaired in `dev.51`. On the first staging shop, `1.0.0-m3.0-dev.43` was installed on 2026-12-26 at about 20:45 UTC. The database stays at 16. A test order in cedis (GH₵50.00) and one in dollars ($2.62) each had one fee everywhere. Find by name, phone and number worked. A holiday for Greater Accra only moved the date there and nowhere else, and was removed again. The setup check showed no errors. Before it, `1.0.0-m3.0-dev.38` was installed at about 18:30 UTC. One test order in cedis and one in dollars each had one fee everywhere (GH₵50.00 and $4.37). "Add to cart" pressed early on a WoodMart product page waited and kept the place. Not checked yet: a same-day option after its last hour, which staging's settings did not allow to try. Before it, `1.0.0-m3.0-dev.35` was installed and checked at about 17:45 UTC. Before that, `1.0.0-m3.0-dev.32` was installed on 2026-12-26 at about 16:30 UTC, after a backup from 16:23. The database is now at 16, so going back means the older plugin files together with that backup. There were no errors, and the Delivery Charges are unchanged. A test delivery order was placed and taken to Delivered, with the right fee: with `dev.17`, staging had refused every delivery order, because of the cities plugin there. WhatsApp order confirmation and dates from the payment start switched off, and the holiday list starts empty. An order in dollars passed the same day: a GH₵50 fee was $4.37 on the product page, in the cart, at checkout and in the order.

   The state of 25 December, for the record: `1.0.0-m3.0-dev.17` was installed on 2026-12-25 at about 18:30 UTC on Frank's go-ahead, after a checked backup from 18:22. It replaced `dev.14`; `dev.15` and `dev.16` were never installed there. The database stays at 15. Going back means `dev.14` together with that backup. No table or module was missing, and the same 14 switches are on, the REST API (for callers with a key only) among them. The page for riders, webhooks and Clean Start are off. The public pages open, in English and in French, and the PHP error log is empty. WPML 5.4.2 is active there with English, French and Spanish: the plugin's texts on French product pages are now in French. In product lists, simple products show "Select options", checked in the page source. Not seen yet: delivery options after a size is chosen, in a browser, and an order in French. Not tried yet, because they need a staff login: Today's Deliveries, saving Settings, and an order for which only a place was chosen on the product. The [staff test guide](../testing/README.md) has steps for all three. The API writes were not tried there. The customer delivery summary, shipment records, pickup records and status emails are switched on. Pages load, Needs Attention was empty after the install of `dev.11`, and a product with options now asks the shopper to choose. No order has been placed on it yet: staging has guest checkout off and shows "Coming soon" to visitors, so staff have to log in for that. WordPress email is blocked there, so the status emails cannot be read in a mail app.
2. **Staff acceptance.** The M2 regression run on this line (`scripts/qualification/m3/M2-REGRESSION-1.0.0-m3.0-dev.2.md`) was mostly blocked by staging settings and has not been repeated.
3. **The package that goes live.** `dev.7` was built before #284, and its API writes do not work. The version that goes live has to be built from `dev.9` or later, and tested on staging first.
4. **Customer details.** The owner chose to keep delivery details for 5 years and 3 months (2026-12-25). Before customers order on the live shop, choose that time in Delivery Engine, Settings, Advanced settings, and tick "Remove personal data from orders on request" in WooCommerce, Settings, Accounts & Privacy ([why](../operations/SECURITY_AND_PRIVACY.md#erase-export-and-keep-times)). The choice is new after `dev.13`.
5. **French texts.** They are machine-made (new in `dev.17`). Before go-live, either a French speaker has checked what customers see and the corrections are in, or the package is built without the French files. Not checked yet: whether the live shop has French pages.
6. **WoodMart's own delivery dates.** If the shop uses the WoodMart theme, switch off its Estimate delivery feature (theme option `estimate_delivery_enabled`), after Frank's yes for the live shop. It shows its own "Estimated delivery" dates, which contradict the plugin's. The source was confirmed in the theme's files on 2026-12-26. On staging it is switched off since 2026-12-26.

### The next pull request into `master`

Finished work is collected in `batch/m3-m8-2026-11`, one tested merge at a time. Before the next pull request, `master` has to be merged into the batch. Two protections apply:

- The ruleset asks for eight checks on an up-to-date branch and one approving review from someone other than the author. A new commit drops the approval, so the batch stays still during a review.
- An older branch protection asks for two checks that no longer exist ("PHP / PHPUnit 8.2" and "Runtime PHP 8.1") and for a code owner's review. For most files the only code owner is `wbdevworld`, who cannot approve their own pull request. No pull request from that account can meet it. Frank allowed going past it once, for #287, which had the review and all eight checks.

## Migration numbers

`master` is at schema 14 and the batch at 16: 13 is delivery events and webhooks (#242), 14 is pickup opening hours, closures and capacity (#258), 15 is riders and their deliveries, 16 is returns. The next free version is 17. The runner skips a migration at or below the stored version, so numbers must reach the batch in order.

## Checks to include in the staging test

- Seven products of staging's catalogue are marked *Virtual*, wholly or for some options. From `dev.10` they are sold with no delivery choice and no delivery fee. Staff check first whether each mark is right, then order one of them (#303), and switch between a delivered and a virtual variation (#309).
- A real checkout with `enable_webhooks` on, to confirm that `order.delivery_frozen` is recorded (#242).
- From `dev.7`: open `/?add-to-cart=` with the id of a product with options. The shop must ask the shopper to choose, not show an error page.
- The M2 regression rows that were blocked in November.
- A fresh Cash on Delivery order (#253).
- An order for a product whose delivery settings name a supplier, an origin or a logistics profile (#266).
- On the block checkout, a delivery order on a desktop screen and on a phone, with the address added from checkout.
- From `dev.30`: the same goods with delivery in each currency of the switcher, on the product page, in the cart, at checkout and on the order. The delivery fee must be converted once. Where prices by weight or size are filled in, also a heavy product. Passed on 26 December with `dev.32` in both currencies, without a heavy product. WoodMart's pop-up cart shows the delivery option and date, but no fee.
- The product page, cart and checkout on a real iPhone and with the WoodMart theme (#277). They were tried only in Chromium with the Storefront theme.
- An order paid online.
- WP Rocket with promised dates and shortcodes switched on: a cached product page must not show one shopper's date or destination to another.
- WordPress's export and erase tools for a shopper with a saved destination (#252).
- All six status emails, sent by the real WooCommerce and read in a mail app (#263). Then open one under WooCommerce, Settings, Emails, change its Main message and send it again (#265).
- One pickup order from checkout to Collected with `enable_pickup_collection` on, and the pickup card on the customer's order page on a phone (#260). The shipment page and the ready-for-collection email show the last day the store keeps the goods (#265).
- A pickup order with our Delivery method only in the shop's own shipping zone (#269).
- Staging is already active, so the Activate Delivery Engine button changes nothing there. Tick these by hand in Settings: `enable_customer_order_delivery_summary`, `enable_customer_email_delivery_summary`, shipment records, `enable_pickup_collection` and `enable_shipment_status_emails` (#274). On a new site the button turns them on.
- Enter a Contact phone number in Settings and send the six status emails. Press "Keep for 7 days from today" on a pickup that is ready for collection (#274).
- On classic and block checkout, with only a place chosen on the product, type a full address there and place the order. Then try an address in another town: the page must name the item and say why (`dev.12`).
- Change a delivery price while an order is being filled in. The first attempt must show the new price, the second must place the order (#278).
- With promised dates on, a delivery order must show its date on the order page and the shipment (#280).
- Pickup hours and capacity (#258), with `enable_pickup_schedule` and `enable_order_delivery_snapshot_persistence` on. The Activate Delivery Engine button turns on the first one (#269). No real shop checkout has been tried yet:
  - a location with no hours or capacity behaves as before;
  - a closed day and a full day move the order to the next open day;
  - the last place goes to only one of two orders;
  - cancelling an order gives its place back.

### Going back after the staging test

- The sure way back is the backup taken before the install. It loses orders placed since.
- The migrations to 13 and 14 only add five empty tables, and the one to 15 adds two. `1.0.0-m3.0-dev.2` ran on the newer schema in the trial above.
- Turning `enable_pickup_schedule` off stops its checks and checkout texts. Existing orders keep their days.
- An older version cannot read a shipment record that holds one of the new statuses from #260, and its shipment list fails. Before reinstalling an older version, set every such record back to an old status.

## Smaller open points

- Checkout refusals are written to the WooCommerce log under the reference the shopper sees. That includes a block checkout refused during WooCommerce's cart check, once per submitted order. Cart reads are not logged. The same refusals are counted for Needs Attention in the option `cetech_de_checkout_refusal_alerts`. A refusal that only asks the customer to do something (choose an option, confirm a new price, pick another day) is not listed.
- Block checkout: the delivery address step goes into the order summary the shopper can see.
- A product page printed the shopper's saved location and fee into HTML that a page cache may store, so another shopper could be served it (#223). The same went for the notice shown while checkout is paused. Such a page is now kept out of the cache; every other product page stays cacheable. This was seen and fixed on a throwaway shop. With WP Super Cache no shopper's location reached a cached page. WP Rocket still has to be checked on staging.
- `NATIVE-W2P04-PROMISE-DEADLINE-EQUALITY-BEFORE-QUOTE-TTL-DENIED` failed on `abcc4f9c` at 23:59 UTC. Orders under that policy are accepted until midnight at the latest, on purpose, and the test expected its two-minute deadline to run into the next day. The test now waits for the new day.

The follow-ups listed under "Follow-ups recorded" in the 6 December section were checked against the code on 2026-12-23. Still open, and not needed for the merge:

- For Frank to confirm: the "Reference: …" text on refused checkouts (#218) and "label — date" on alternatives (#220).

Found on 2026-12-23 on a throwaway shop with WordPress 7.2 and WooCommerce 11.4.1, and closed:

- The location search stopped for every shopper behind one busy address, such as a mobile network's. It allowed 40 requests a minute and never started counting again under steady traffic. It now allows 300 new lookups a minute per address, counts afresh every minute, and leaves cached answers out. The options request of the shortcodes and blocks had the same fault and has the same fix.
- A product whose delivery settings give no usable option could be added to the cart, and then blocked payment for the whole cart, because our products never use the shop's own shipping rates. It is now refused when it is added. If it is already in the cart, checkout names it and asks the shopper to remove it. Products that are not shipped are not affected. The same text appears when the settings break after the shopper has already chosen an option.
- With promised dates on, the date was never saved on a delivery order, so the order page and the shipment showed the general estimate. The saved record refused the "|" in every real delivery group id; the tests used ids without it. Both checkouts were tried again with real orders.
- A page cache that keeps a product page longer than 12 to 24 hours also kept an expired security token, and the page could not offer delivery. The options, location and destination requests now also accept a guest whose browser says the request came from this site. A signed-in customer still needs a valid token.
- An item for which only a region or country was chosen now takes a checkout address inside it. A changed price is not taken unseen: the shopper confirms it first (`dev.12`). An item with an address saved in the cart keeps that address.

Closed on 2026-12-23 with #275:

- A resumed checkout gets the delivery window of that moment (#214 N1). It applies to an unpaid order (pending or failed) without a shipment. Every other order keeps the window it was given.
- Creating a shipment and updating its estimate now lock the shipment first, then the promise (#214 N2).
- A process that runs longer than a minute reads the promise rules again (#214 N5).

Closed on 2026-12-21 with #248: the page-cache guard no longer trusts `wp_is_json_request()` (#221 N1); the selector pre-fill and the overwrite guard have tests (#223); shipment writes use the database clock (#213); the stored-data inventory lists the shopping destination and the request-limit keys. The test for a second rule version published over a live one (#219) came with #241.

---

# History

Everything below is kept as written at the time. Its "next actions" and pull request states are out of date.

## State on 2026-12-06

This section supersedes the older sections below where they disagree.

**Resumed 2026-12-06 12:06 UTC** on Frank's instruction to continue on his own judgement. Work had stopped on 30 Nov at about 11:40 UTC because every agent hit the 5-hour usage limit; the stop is now logged in `TIME-LEDGER.md`.

**Phase:** Step 2 (Wave A), with Step 1's M2 regression rows still blocked. Next gate: Gate A.

**Decisions found in Frank's other work chats (Commerce Bridge, 4–5 Dec):**
- Staging goes back to GHS, done by Frank's staff. Until then the M2 rows, the Cash on Delivery order and every browser ledger stay blocked.
- "Delivery Engine should be to work in any currency." This is DE-FX (M6), outside this authorization. It is recorded, not built.

**Lead decision (6 Dec), Gate A:** no future start dates for promise rules. A rule version takes effect when it is published; the gateway refuses a future start and the screen no longer mentions scheduling (#219). Scheduled activation needs a real activation path later.

**Blocked by this session's permission layer:** merging pull requests into `batch/m3-m8-2026-11`. Under section 3 of the authorization the lead may merge when CI is green and the verifier has passed; under section 10 a permission block is not worked around. Frank merges, or allows the merges.

### Pull requests into the batch

| PR | What | Verifier | CI | Merge |
|---|---|---|---|---|
| #216 | CI: pin WP-CLI 2.12.0 with its SHA-256 | lead CI fix | all green | **first** |
| #213 | shipment `updated_at` on every write | PASS (`a132371`) | green | ready |
| #209 | L7 read-only REST API | PASS (`66a741d`) | green | ready |
| #210 | L5 shortcodes, blocks, advisory destination | PASS (`fc11ab1`) | green | ready |
| #215 | L2b staff promise-rules screen | PASS (`154ab4d`) | green | ready |
| #212 | M2 regression record | PASS (`3216d64`; wording `936c9a7`) | WordPress job red before #216 | after #216 |
| #214 | L2a freeze at placement | PASS (`ea3d235`); lead fixes N3, N4 in `960ee75` | WordPress job red before #216 | after #216 |
| #218 | L3 pause follow-ups; removes the "Pause" pre-selection hazard on staging | PASS (`a175969`) | WordPress job red before #216 | after #216 |
| #219 | L2a rules gateway (stacked on #214, #215) | PASS (`ce8f0bd`, third review; B2 fixed by the lead: the real-database test takes revisions from results) | MariaDB green (both runs); WordPress red before #216 | after #214, #215 |
| #220 | L1 "Change" panel wording (2.13) | PASS (`d552e9f`) | WordPress job red before #216 | after #216 |
| #221 | L1 cacheable product pages (2.12, L1 half) | PASS (`862c867`) | WordPress job red before #216 | after #216 |
| #223 | L5 cacheable product pages (2.12, L5 half): selector fetches dates on first load; embeds print the same markup for everyone and fill the destination in the browser (stacked on #210, #221) | PASS (`f8d629a`) | WordPress job red before #216 | after #210, #221 |

Into `master` for Frank: #217 (the same WP-CLI pin, all green), #203 (CI trigger), #191 (M3 intake). Into `fix/m2-2026-10`: #202.

After #216 merges, a branch whose WordPress job failed needs `batch` merged in, or a re-run, to turn green.

### Lanes working at the end of 6 Dec

| Item | Branch | State |
|---|---|---|
| 2.12 cacheable product pages, L5 half | `fix/m3m8-l5-cacheable-pdp` | PR #223 opened; lane finished |

### Found on 6 Dec

- **CI:** WP-CLI 3.0.0/3.0.1 (1 Dec) broke the clean-site plugin activation in the WordPress job on every branch. #216/#217 pin 2.12.0; both are green.
- **`RetentionTest::test_fixed_ceiling_hundred_inspections_and_new_row_exclusion`** fails on Frank's laptop at the batch head too. It depends on wall-clock time; treat it as local noise, not a regression.
- **Answers to the Commerce Bridge's questions** (completed Cash on Delivery orders, currency) are in Frank's `Claude outputs/m3-m8/DE-ANSWERS-TO-BRIDGE-2026-12-06.md`, for Frank to forward. They list five likely Delivery Engine defects, including checkout refusals that are never logged (`EmergencyControlProjection::for_diagnostic_log` has no caller) and an order record that can carry a WOOCS-converted amount under the wrong currency label.

### Follow-ups recorded

- #214 review N1 (a resumed checkout keeps the first frozen window), N2 (lock order: an ETA update locks promise then shipments, `create()` the reverse), N5 (provider captures never expire in long-lived processes), N7 (the runtime id includes the site time zone; note it in the design note).
- #213 writes `updated_at` from the PHP clock while #214's touch uses `GREATEST()`; a few seconds of skew between PHP and the database could still reorder writes. Use `GREATEST()` there too later.
- #218: end time in the repeated hour when clocks go back; the " Reference: …" customer text needs Frank; a runbook note that an expired pause is never recorded as resumed while the switch is off.
- #220: Classic alternatives now read "label — date" (Frank to confirm the wording); reselection lists stay on M2 unless a lease on `CartDeliveryReselectionRenderer` is granted.
- #221 review: N1, the uncached-request guard also trusts `wp_is_json_request()` (the client's Accept header), so a product-page GET with `Accept: application/json` could put a date into HTML a cold page cache stores; decide on AJAX and REST only. N2 (Gate A item): until the L5 half lands, simple products show M2 text on the product page with the switch on, and the embed's `DONOTCACHEPAGE` (#210) still makes embed pages uncacheable. N3: WP Rocket check and m2.6 speed comparison on staging.
- #223 review: the selector-after-embed pre-fill step and the overwrite guard need real tests (mutations survived). The guest nonce printed into cacheable pages no longer matters (see the expired token fix above).
- #223 (L5): the M2 product-page hook still prints the shopper's browsing location and fee into product HTML (unchanged since M2, even with every switch off); a page cache could serve it to another shopper. Gate A item: move it to the browser using the new `cetech_de_shopping_context` read. Known gaps: the info embed shows M2 text when the shopper has no location; a destination outside the base country pre-fills the country only. Not yet tested in a browser.
- #219: a real-database test for a v2 published over a live v1, then reassigned (the `ci.yml` pin becomes 3). The version list skips the receipt checks of the single read; one calendar per save (data lifecycle); on `+00:00` sites the runtime identity now records `UTC` (no promise was captured on staging: every M3–M8 switch is off there).

### Next action

1. Frank: merge #216 (and #217 on `master`), then the ready pull requests in the table order, or allow the lead to merge.
2. Lead: finish the reviews of #219 and #221 and the L5 cacheable half; then item 2.14 (data-lifecycle registrations, after #209 and #210 merge).
3. When staging is back in GHS: the M2 regression rows, the Cash on Delivery order, the WP Rocket check, the m2.6 speed baseline, then the Gate A package and staging install.

## Phase

**Phase 0, Orientation** (budget 3 h). Started 2026-11-28 13:57 UTC.

| Section 11 step | State |
|---|---|
| 1. Auth, fetch, confirm heads | Done. `gh` is signed in as `wbdevworld` with `repo` and `workflow` scopes. `master` = `08422f06` (identity `1.0.0-m3.0-dev.1`). `fix/m2-2026-10` = `ef02a220` (`1.0.0-m2.6`). `8ed5809`, `221164d` and `89c693f` are on the M2 line and not on `master`. `fix/m2-6-records` (`b93452bd`) is not merged. The latest tag is `v1.0.0-m2.5` (`8af9dcd1`). Staging and training facts are re-checked at phase 1. |
| 2. CI on pull requests into `batch/**` | Was missing: `pull_request` covered `master` only. Fixed by PR #203 (to `master`, for Frank) and PR #204 (the same commit `ab40389`, into the batch branch). |
| 3. Worktree, batch branch, state files, leases | Batch branch created and pushed. These files written. Leases: see `CURRENT-WORK.md`. |
| 4. Read sources and the Commerce Bridge; interface note; lane plan | Done. See `COMMERCE-BRIDGE-INTERFACE.md`, `LANE-PLAN.md` (with the phase 0 findings in §1), `REGISTRY-PROPOSALS.md` and `NOTICE-WS1-WS2-DRAFT.md`. The M3 intake sections 1 to 3 are filled (`docs/M3-INTAKE-AND-AUTHORISATION-DRAFT-2026-10-30.md`). The private Bridge reading notes are in Frank's `Claude outputs/m3-m8/`. |
| 5. Phase 0 report with the section 5 questions | Sent in chat 2026-11-28. |

## Branches and worktrees

| Branch | Worktree (beside Frank's folder) | Base | Purpose |
|---|---|---|---|
| `batch/m3-m8-2026-11` | `../cetech-m3m8-lead` | `master` `08422f06` | Integration branch, owned by the lead |
| `fix/ci-pull-requests-into-batch` | `../cetech-m3m8-ci` | `master` `08422f06` | CI trigger (#203, #204) |
| `fix/m3m8-base-merge-m2-6` | `../cetech-m3m8-base` | `master` `08422f06` | Phase 1 base: merge of `1.0.0-m2.6` and version `1.0.0-m3.0-dev.2` (#205) |

Frank's own folder (`cetech-woocommerce-delivery-engine`, on `master`, holding his untracked material) is never switched, reset, cleaned or stashed.

## Lanes

Planned in `docs/m3-m8/LANE-PLAN.md`. Wave A started on 2026-11-28 at 14:50 UTC from contract head `feb90a3` (PR #206). The briefs are in the lead's scratchpad (`lanes/COMMON-BRIEF.md` and the per-lane files).

| Lane | Branch | Worktree | State |
|---|---|---|---|
| L2a promise engine, provider, freeze | `fix/m3m8-l2a-promise-engine` | `../cetech-m3m8-l2a` | working |
| L1 promise dates on customer surfaces | `fix/m3m8-l1-promise-surfaces` | `../cetech-m3m8-l1` | working |
| L2b staff promise-rules screen | `fix/m3m8-l2b-promise-rules-screen` | `../cetech-m3m8-l2b` | working |
| L3 emergency pause | `fix/m3m8-l3-emergency-pause` | `../cetech-m3m8-l3` | working |
| L5 shortcodes, blocks, shopping destination | `fix/m3m8-l5-embeds` | `../cetech-m3m8-l5` | working |
| L7 read-only REST API | `fix/m3m8-l7-rest-read` | `../cetech-m3m8-l7` | working |
| L9 verifier | none (review comments) | none | reviewed #204 and #205 (PASS); reviewing #206 |

The lead splits L2 into L2a (engine) and L2b (screen), so the screen does not wait for the engine.

## Open pull requests from this batch

| PR | Base | Head | Purpose | CI | Verifier |
|---|---|---|---|---|---|
| #203 | `master` | `fix/ci-pull-requests-into-batch` | `pull_request` trigger for `batch/**` | running | n/a (Frank merges) |
| #204 | `batch/m3-m8-2026-11` | `fix/ci-pull-requests-into-batch` | the same commit, into the batch branch | green | PASS. **Merged** 2026-11-28 14:54 UTC as `3cf94b66` |
| #205 | `batch/m3-m8-2026-11` | `fix/m3m8-base-merge-m2-6` | Phase 1 base: `1.0.0-m2.6` merged, `1.0.0-m3.0-dev.2` | WordPress job running | PASS (non-blocking: `BASE-MERGE-M2-6.md` does not mention the dev.2 bump, which is recorded here instead) |
| #206 | `batch/m3-m8-2026-11` | `fix/m3m8-wave-a-contract` | Wave A contract: module seam, four switches (off), promise display contract. Stacked on #205 | running | in review |

## Hours

See `docs/m3-m8/TIME-LEDGER.md`. Block 1 open since 13:57 UTC.

## Wave A progress (2026-11-28 21:00 UTC)

| PR | Lane | State |
|---|---|---|
| #206 | contract | merged `4761f8ca` |
| #207 | L1 promise surfaces | verifier PASS; CI green on both runs; **merged** `111a9020` |
| #208 | L2a runtime identity and provider | in review. L2a continues on `fix/m3m8-l2a-promise-freeze`: freeze, `lead_time_variants`, one connection per request |
| #209 | L7 read-only REST API | in review |
| #210 | L5 shortcodes, blocks, shopping destination | in review |
| — | L2b rules screen, L3 pause | working |

**Gate A follow-ups (owner in brackets):**

1. **Speed (L5 + L1).** Promised dates must reach the product page through the selector's AJAX payload, so product HTML stays page-cacheable. Today L1's guard defines `DONOTCACHEPAGE` whenever a date is printed, and L5's shopping-destination display does the same. Neither may stay on for ordinary product pages before `enable_promised_dates` or `enable_delivery_embeds` is switched on. Measure on staging against the m2.6 baseline.
2. **Change panel (L1, new lease).** `CartCustomerContextEditorRenderer` still shows M2 text in its "Change" panel alternatives, and so does the Blocks option list.
3. **Data-lifecycle registrations (lead, one pull request after the lane merges):**
   - L5: session key and user meta `cetech_de_shopping_destination`;
   - L7: transient prefix `cetech_de_api_rl_` and cache group `cetech_de_api_rate`;
   - any keys from L2a or L3.
4. **Shipments cursor (lead).** Every shipment writer must bump `updated_at`, or the `changed_since` cursor misses changes; `WpdbShipmentRepository::update()` does not. The verifier is listing the writers. The `(updated_at, id)` index waits for the first Wave B migration.
5. **Questions for Frank (ask together):**
   - order and email wording "Estimated delivery: Delivery between …";
   - the REST rate limit (30 per minute), the "experimental" API label (`DE-API-011`), and whether Delivery Option ids may be public;
   - ~~whether `/wc/v3/orders` `meta_data` may keep exposing `_cetech_de_*` snapshots to authorised readers.~~ Shortened to what the Commerce Bridge reads (24 December 2026, a technical choice that can be changed): [the list](../api/README.md#hidden-order-fields-in-woocommerces-own-answers).
6. **Staging check.** Confirm WP Rocket honours `DONOTCACHEPAGE`.

## Phase 1 status (2026-11-28 15:40 UTC)

**Done.** `1.0.0-m3.0-dev.2` is **installed on staging**:
- 15:31 UTC, in-place upgrade from `1.0.0-m2.6`;
- schema 6 → **12**, migration status `success`;
- all 41 domain tables present;
- caches purged;
- no 5xx and no new PHP errors afterwards.

The install record is in Frank's `Claude outputs/m3-m8/STAGING-INSTALL-1.0.0-m3.0-dev.2.md`. The backup is `20261128T151338Z`. The lanes were resumed at 15:30 UTC.

**Blocked, a question to Frank.** Staging serves a **self-signed TLS certificate** (from 2026-11-01), and the laptop's Avast re-signs it with an untrusted root. The built-in browser (`ERR_CERT_AUTHORITY_INVALID`) and curl therefore refuse the site. This blocks:
- the browser re-run of the M2 ledger;
- the fresh Cash on Delivery order;
- all later browser ledgers.

The fix is outside the repository: a trusted certificate on staging, or a browser route Frank chooses.

**Also seen on staging:**
- WOOCS (`woocommerce-currency-switcher` 1.5.7.1) is active.
- WordPress is 7.1.5 and WooCommerce 11.3.1.

**Unblocked 15:51 UTC.** On Frank's "Yes, run it", Claude ran `clpctl lets-encrypt:install:certificate --domainName=staging.cetechbpa.com`. Staging now has a Let's Encrypt (YR1) certificate, valid to 2027-02-26 and renewed by CloudPanel. The built-in browser and curl open the site.

**Next in phase 1.** The verifier runs the M2 ledger's guest phase and places a fresh Cash on Delivery order. Its branch is `fix/m3m8-l9-m2-regression` (worktree `../cetech-m3m8-l9`). The staff phase follows once Frank signs in to staging himself in the built-in browser.

**Merged.** #206 was merged 15:44 UTC as `4761f8ca`.

## Earlier pause 2026-11-28 15:20–15:30 UTC (usage limit)

- **Merged into the batch:** #204, #205 (`04b2bc79`).
- **#206 (contract):** head `ae036fe`; the verifier's re-review had not finished.
- **Package:** `1.0.0-m3.0-dev.2` built by release-package run 46158700669 from `fc2c347`. 3,998,849 bytes, SHA-256 `f8404ca392aa88fa93670ce26c774a54e54ae76cf2d2cd06b08ff118771d495b`. One top folder, header and define read dev.2. Saved in Frank's `Claude outputs/m3-m8/`. **Not installed.**
- **Staging backup taken, nothing installed:** `(server path removed)/backups/staging-db-before-m3.0-dev.2-20261128T151338Z.sql.gz` (64,426,375 bytes, SHA-256 `cbb7651b…`) and `cetech-plugin-m2.6-20261128T151338Z.tar.gz` (1,667,385 bytes, SHA-256 `544befc3…`). Staging is still `1.0.0-m2.6`, schema 6. Take a fresh backup if any orders are placed before the install.
- **Lane agents** L1, L2a, L2b, L3, L5 and L7 were **stopped mid-work**. Their partial, uncommitted changes are in `../cetech-m3m8-<lane>`. Resume each one with its brief (scratchpad `lanes/`) and `git status` in its worktree.

## Next action

1. Verifier review of #204 and #205. Merge each when CI is green.
2. The lead's Wave A contract pull request (`LANE-PLAN.md` §3), stacked on #205. Then start lanes L1, L2, L3, L5, L7 and L9.
3. Phase 1: base merge of `fix/m2-2026-10` into the batch branch (keeping the `master` identity) by pull request, dev package `1.0.0-m3.0-dev.N`, staging backup, install, schema 6 → 12, re-run of the M2 ledger, and a fresh Cash on Delivery order to check Needs Attention.

## Parked questions for Frank

The section 5 inputs, asked once at the end of phase 0:

1. Real promise rules and their owner (cut-off, working days, holidays, lead time per area and fulfilment profile, wording).
2. Confirm or change defaults 3 (date-range wording), 4 (pause rules) and 6 (freeze at order placement).
3. Whether the staging theme's own calendar delivery dates on cart and order pages are to be switched off.
4. Brand name, and how the plugin will be distributed and updated.
5. Staff testers and dates for each gate.
6. Paystack test mode on staging, and browser sign-ins when needed.
