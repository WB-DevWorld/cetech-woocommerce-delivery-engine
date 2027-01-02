=== CETECH WooCommerce Delivery Engine ===
Contributors: cetech
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 1.0.0-m3.0-dev.65
License: Proprietary
WC requires at least: 8.0
WC tested up to: 11.4

Delivery, fulfilment-choice, delivery-pricing, shipment-status, and tracking engine for WooCommerce.

== Description ==

The plugin lets shoppers choose delivery or store pickup for each product, prices delivery by area, and records what was promised on the order. WooCommerce keeps its own cart, checkout, payment and order records.

What it covers:

* Delivery and pickup choices on the product page, cart and checkout (classic and block checkout)
* Delivery Areas, Delivery Options and rates, set site-wide, per category, per product or per variation
* Promised delivery dates, a list of holidays, and pickup hours, closures and daily capacity
* Shipment records, delivery and pickup statuses, and customer status emails
* A delivery status page for customers, and optional WhatsApp messages
* Records of goods that come back, with the shop's own returns policy
* A Needs Attention list for staff, bulk import with undo, and configuration export and import
* A REST API, signed webhooks and WP-CLI commands

This is a pre-release version. The newer features have their own switches and are off until staff turn them on.

**Requires:** WooCommerce 8.0 or later and PHP 8.3 to 8.5. PHP 8.5 is recommended.

**Tested with:** WordPress 7.2 and WooCommerce 11.4 on a test shop with sample data. WoodMart, WP Rocket, Redis, B2BKing, online payment and currency-switching plugins have not been tested with this version.

== Not included ==

* Proof of delivery by code or GPS, and driver accounts or apps
* Live carrier quotes, carrier booking or automatic tracking updates
* Automatic order completion when a delivery is marked delivered
* Warehouse scanning, return shipping labels, automatic refunds or a supplier portal

== Installation ==

1. Back up the database and the current plugin folder.
2. In WordPress, open Plugins, Add New, Upload Plugin, and choose the release ZIP. The ZIP is complete; no build step is needed.
3. Activate the plugin. WooCommerce must be active.
4. On a new site, set up Delivery Areas, options and rates, then press Activate Delivery Engine.
5. Open Needs Attention and fix what it lists. Clear the page cache.

When you update a site that is already active, the Activate button does not switch on new features. Turn those on in Settings.

== Frequently Asked Questions ==

= Does this plugin require WPML or WoodMart? =

No. WooCommerce is the only required plugin.

= What happens to a product whose delivery settings give no usable option? =

It cannot be added to the cart until the settings are fixed. It does not fall back to WooCommerce's own shipping rates. Needs Attention lists such products.

= Can I go back to an older version? =

Restore the database backup and the older plugin folder together. An older version cannot read shipment records that hold one of the newer statuses.

== Changelog ==

= 1.0.0-m3.0-dev.65 =
* Added: signed-in customers can save several delivery places, such as Home and Work, and pick one on a product or at checkout. Off by default.
* Added: with it, the checkout shows the whole delivery address at "Place order" and refuses the street of one saved place for a basket that goes to another.
* Database: no change.

= 1.0.0-m3.0-dev.63 =
* Changed: the product page asks for region, city or town, and area before it shows a delivery price or promise. A place that is not on the list can be typed.
* Added: the last place is filled in on every other product, and can be changed there at any time.
* Added: the area reaches the cart, the checkout, the order's delivery address and connected systems. A Delivery Area can hold one town or one area, with its own charge.
* Added: goods for another place than the basket ask whether the whole basket should go there.
* Fixed: a page that already knows the place shows the promised date again, and a press on "Add to cart" no longer gets lost while the options load.
* After installing: empty the stored product pages. Until then they sell as before, without the area.
* Database: no change.

= 1.0.0-m3.0-dev.62 =
* Changed: delivery options, "Add to cart", the cart and the checkout answer in about half the time of the version before. Prices, dates and stock are still looked up every time.

= 1.0.0-m3.0-dev.60 =
* Changed: a page with goods in the cart asks the database far fewer questions.
* Added: administrators are told when delivery dates are missing because the server's time zone data changed, and how to bring them back.
* Fixed: goods added after a visit to the checkout no longer show a second delivery fee on the cart page. The order never charged it.
* Added: an address whose town lies in another region than the one chosen, such as Kumasi with Greater Accra, is refused before the order, with a sentence that names both. Unknown towns, shared names and pickup pass.
* Fixed: with WoodMart's quantity prices, more of the same product joins its line and gets the lower price.

= 1.0.0-m3.0-dev.58 =
* Fixed: "Add to cart" with no delivery choice made now says so above the button and goes to the missing field.

= 1.0.0-m3.0-dev.57 =
* Fixed: after a refused payment and a changed cart, a customer keeps their collection day and is no longer told that it has just been taken.

= 1.0.0-m3.0-dev.56 =
* Fixed: an order to another country with a Delivery Charge is no longer refused at the last step for goods from the shop's own stock.
* Fixed: with WPML's multicurrency, the delivery fee on the product page is in the same currency as the price.

= 1.0.0-m3.0-dev.54 =
* Fixed: a rider's cash typed with a space in the wrong place, such as "12 50", is refused and no longer read as 1250.

= 1.0.0-m3.0-dev.53 =
* Fixed: the Delivery Report says how many orders have no delivery details, such as orders placed before the plugin was installed.

= 1.0.0-m3.0-dev.52 =
* Added: a tick on a Delivery Option, "Ends at a bus or parcel station". Staff, the customer's page and the emails then speak of the station and not of a rider to the customer's address. Prices and checkout stay the same.
* Added: for a station, staff see which station the customer wrote in the order note, or that nothing was written.
* Changed: staff can pick a date for a new estimate, and are warned when the customer would read a day without a date.
* Changed: the tracking form says when customers do not see the link because the setting is off.

= 1.0.0-m3.0-dev.51 =
* Fixed: the product page shows the same collection day as the cart and the order, not the free text of the pickup location.

= 1.0.0-m3.0-dev.50 =
* Changed: the Delivery Report opens with one sentence and four answers, compared with the period before. Then it links the orders that need someone, and keeps every figure with how it is counted closed until you open it. The figures and the files are the same.

= 1.0.0-m3.0-dev.49 =
* Fixed: the box "Delivery information" on an order shows what was refunded from the delivery charge, and what is left.
* Fixed: the same box shows the promised delivery date the customer sees, not the older estimate text.

= 1.0.0-m3.0-dev.47 =
* Added: the health check names the regions where checkout would refuse deliveries, because WooCommerce picks another shipping zone that has no Delivery method.

= 1.0.0-m3.0-dev.46 =
* Changed: marking a delivery Dispatched fills in its dispatch date by itself. A date staff typed before stays.

= 1.0.0-m3.0-dev.45 =
* Changed: when an order is deleted for good, its shipments, returns and collection days are deleted too, so they no longer stay on the staff pages as open work. The trash changes nothing. If a rider still holds cash for the order, its records stay.

= 1.0.0-m3.0-dev.44 =
* Added: a shop can follow the closed and open days of its company in ERPNext. Optional and off; shops without ERPNext need nothing.

= 1.0.0-m3.0-dev.43 =
* Fixed: a shop without a location pack offered every shopper the options of every region, and refused some of them at checkout. The product page now asks for the region.
* Fixed: after a partial refund or an edited order, the staff page still showed the first quantities to pack. It now shows what the order has now.
* Added: the health check reports an error when the delivery method is in no WooCommerce shipping zone. Checkout refuses every order then.

= 1.0.0-m3.0-dev.42 =
* Added: another system can send the real dispatch time with the status Dispatched, as it already could with Delivered.
* Fixed: saving tracking details on the shipment screen keeps the time of day of an unchanged dispatch date.

= 1.0.0-m3.0-dev.40 =
* Fixed: "Find" on Delivery Work did not find a cash on delivery order that nobody had started. It now finds every order with a delivery or pickup by its number, and by the customer's name or phone number.
* Changed: each line on Delivery Work starts with the order number.

= 1.0.0-m3.0-dev.39 =
* New: a holiday can be different in some Delivery Areas, for example deliveries in one region while the rest of the shop is closed. Areas without a choice of their own follow the shop.
* Fixed: the product page shows the promised date of the town the customer typed. Until the town was picked from the list it could show the shop's general date.

= 1.0.0-m3.0-dev.38 =
* Fixed: "Add to cart" pressed while the delivery options were still loading was refused, and the shopper had to choose the place again. The button now waits for the options, at most 15 seconds.

= 1.0.0-m3.0-dev.37 =
* Added: delivery fees are converted once beside seven more currency plugins, not only WOOCS/FOX: WPML's multicurrency (WCML), CURCY, YayCurrency, Currency Switcher by WP Wham, WPC Multi Currency, Price Based on Country and WooPayments. Aelia Currency Switcher is connected too, but was not tried with the real plugin.
* Fixed: a fee keeps its exact amount when the currency plugin has rounding rules.
* Fixed: with a currency plugin that is not known, a delivery fee can no longer be made lower by a second conversion.

= 1.0.0-m3.0-dev.36 =
* Fixed: customers can order at every hour of every day. A product offered only with an option such as "Same day" could not be ordered after its "Order before" time or on a day without delivery. Such an option now stays and arrives on the next delivery day.
* Changed: an option already in the cart is no longer refused when its time passes. The customer sees the new day, confirms it, and the order is placed.

= 1.0.0-m3.0-dev.35 =
* Added: a system that publishes products can ask over the API what the shop offers in a country or place. When something is missing, the answer says why and links to the page where staff put it right, and staff can go straight back.
* Added: a shipment in the API names the steps that can follow.

= 1.0.0-m3.0-dev.34 =
* Added: Delivery Work, a list of every order that still needs something from the shop. It is the first page of the menu, and on the dashboard and each order.
* Changed: a delivery or pickup opens as steps: check, pack, send, deliver, or check, set aside, hand over. The page says what to do now, who has the goods and what comes next, and offers the next order. Staff can look back at a step or undo it.
* Added: staff record that goods are packed. Customers don't see it.
* Added: a way back to the Setup Guide from the full pages it opens.

= 1.0.0-m3.0-dev.32 =
* Added: systems that publish products can ask over the API whether a product can be sold with delivery or pickup, and what the shop's default delivery setup is. Read only, for staff accounts, and only while the API is switched on.
* Added: a pickup in the API shows the last day the store keeps it.

= 1.0.0-m3.0-dev.31 =
* Added: one list of holidays for the shop. Staff say for each day whether deliveries are available, during the setup or later under Delivery Engine, Holidays.
* Added: date rules can count every day and deliver on a working day, so a next-day order on Sunday can arrive on Monday.
* Added: for chosen Delivery Options the date can count from the payment. The customer is told when a late payment moves it. Off by default.

= 1.0.0-m3.0-dev.30 =
* Fixed: beside the currency switcher WOOCS/FOX, a delivery fee was converted a second time in the cart and the order was refused. It is now converted once, and shoppers who pay in another currency can choose delivery.
* Fixed: editing a Delivery Charge keeps the currency it was made in. Amounts of an order are shown in the currency of that order.
* Added: System Status warns when a currency switcher is found that the plugin cannot work with.

= 1.0.0-m3.0-dev.28 =
* Added: Delivery Report, a staff page with the orders, late deliveries, failed deliveries and delivery income of a period, how each figure is counted, and two spreadsheet files to download. It comes with shipment records.

= 1.0.0-m3.0-dev.27 =
* Added: an email to staff when checkout refuses customers, with a test button. Off by default, and nobody is written to until an address is entered: Settings, Advanced settings, "Refused checkouts".
* Fixed: a setting that could not be saved, such as a wrong phone number, was reported as saved.

= 1.0.0-m3.0-dev.26 =
* Added: a Delivery Charge can have higher prices from a weight or from the length of the longest side. Blank by default, so prices stay as they are.
* Fixed: the configuration export left out the price rules of Delivery Charges, such as free delivery from an amount. Make a new export with this version.

= 1.0.0-m3.0-dev.24 =
* Returns: an administrator edits the reasons for a return and the ways goods come back: rename them, take them out of use, or add your own.
* Returns: customers can read the shop's own sentence for a way back, and WPML can translate it and the texts of the returns policy.
* No database change. Returns stay off until an administrator turns them on.

= 1.0.0-m3.0-dev.29 =
* Fixed: with a plugin that offers cities instead of regions at the checkout, every delivery order was refused. The checkout now reads such a city as its region and town. Staff can see and correct the list under Location Packs.
* Fixed: a space in the town field of the product page chose the first suggestion, so a name such as "Cape Coast" could not be typed.

= 1.0.0-m3.0-dev.23 =
* Added: after an order, customers can send a ready-written confirmation to the shop on WhatsApp with one button, and write something for it at checkout. Off by default: Settings, Advanced settings.

= 1.0.0-m3.0-dev.22 =
* Added: a Delivery Charge can be for the same day only. The option is then hidden on days without delivery, such as Sundays and holidays. Off by default.
* Added: when the promised date moves during checkout, the customer sees the new date and confirms it before the order is placed.

= 1.0.0-m3.0-dev.21 =
* Added: short messages with products, such as "Pre-order - Ready in 2 to 3 weeks", on product pages, in lists, in the cart and on orders, with a start and end. Off by default: Settings, Advanced settings, "Messages with products".

= 1.0.0-m3.0-dev.20 =
* Added: staff can record goods that come back, and the customer sees where the return stands. It is off until staff turn on "Returns" in Settings. Refunds are still made in WooCommerce.
* Changed: database version 16 adds two tables for returns. Back up the database before you update.

= 1.0.0-m3.0-dev.19 =
* Fixed: with a payment plugin such as Paystack active, the block checkout refused orders that need a delivery or pickup choice, whichever payment method the customer picked.

= 1.0.0-m3.0-dev.18 =
* Added: staff can print parcel labels from Today's Deliveries, from a rider's page and from a shipment, on A4 paper or on a label printer. Off by default: Settings, Advanced settings, "Printed parcel labels".

= 1.0.0-m3.0-dev.17 =
* Added: the plugin's own texts in French. It is a machine-made translation: a French speaker should read what customers see before a shop uses it.
* Added: with WPML, shoppers see the names and texts that staff type for delivery options and pickup locations in their own language.
* Fixed: some texts on staff pages and in the delivery choice could not be translated.
* Fixed: two staff notices asked for their translation too early.

= 1.0.0-m3.0-dev.16 =
* Added: a "Delivery status" block for the page where customers follow a delivery.
* Fixed: products with sizes can be bought with WooCommerce's "Add to Cart + Options" block, also with the Delivery selector block outside that form.
* Changed: in product lists, a product that needs a delivery choice has the button "Select options", which opens the product.

= 1.0.0-m3.0-dev.15 =
* Added: an administrator can choose to delete all Delivery Engine data when the plugin is deleted. It must be typed to confirm, ends after 24 hours and is off by default. WooCommerce orders always stay.
* Added: links to Logistics Profiles and to Suppliers & Origins on the Overview page.
* Fixed: promised dates counted in business days when the preparation time can end on two different days.
* Fixed: a button on Logistics Profiles that led to a page that no longer exists.
* Removed: the rest of the old "Use my checkout address" button on the Classic checkout.

= 1.0.0-m3.0-dev.14 =
* Added: a phone page for riders, opened by a private link, with their own deliveries and the cash they collect. Off by default.
* Database: version 15 adds two tables for it.

= 1.0.0-m3.0-dev.13 =
* Added: Today's Deliveries, a page for the day's work, and an address and phone number on each shipment.
* Added: price rules on a Delivery Charge: free from an amount, an order-by time and a minimum order.
* Added: CETECH's place list for Ghana and local names for places in Location Packs. The Setup Guide can load the list.
* Added: erase, export and a keep time for delivery details.
* Added: a delivery status page, WhatsApp messages, a delivery fee agreed after the order, and delivery details for search engines. All off by default.
* Changed: the product page shows a price from the town alone, and checkout opens with that town.
* Changed: plainer admin texts, a shorter Settings page and fewer database reads on pages without delivery.
* Removed: eight switches that did nothing and code that nothing used.

= 1.0.0-m3.0-dev.12 =
* Fixed: the address typed at checkout is used for every item without an address of its own, when it lies in the place chosen on the product.
* Fixed: orders with a coupon or a fee are accepted.
* Fixed: orders priced by a wider delivery area, and free delivery in a shop with tax, are accepted.

= 1.0.0-m3.0-dev.11 =
* Added: Needs Attention lists refused checkouts.
* Added: a setting that completes a paid order when everything in it was delivered or collected. Off by default.
* Added: Clean Start, which empties the plugin and keeps the installed locations. Off by default.
* Added: a template for translations.
* Changed: WooCommerce's own order API gives fewer of the plugin's hidden order fields.
* Changed: the package holds only what a shop needs.
* Fixed: an order completed before it had a shipment no longer starts one.
* Fixed: an interrupted upgrade from an old version can be finished.

= 1.0.0-m3.0-dev.10 =
* Development build. Database version 14. A virtual product (a service or a download) can be bought without a delivery choice when delivery settings are made for the whole shop.

= 1.0.0-m3.0-dev.9 =
* Development build. Database version 14. API clients can change shipments again: every such request was refused with "No shipment has this id".

= 1.0.0-m3.0-dev.8 =
* Development build. Database version 14. An older unpaid order keeps the delivery price saved on it, API clients can set tracking details and give the real time of a late delivery report, the delivery time of a shipment is stored, and an unused field is gone from the Location Packs page.

= 1.0.0-m3.0-dev.7 =
* Development build. Database version 14. Asks the shopper to confirm a changed delivery price, fits phone screens, saves the promised date on delivery orders, and fixes faults on the product page, cart and checkout.
* Versions between 1.0.0-rc.10 and this one are recorded in docs/STATUS_CURRENT.md in the repository.

= 1.0.0-rc.10 =
* Promotes the owner-qualified 1.0.0-dev.qual.1 core runtime to the tagged collaboration baseline. Schema remains 5. Not Stage 15. WPML/WCML and WP Rocket certification remain separate. Historical 1.0.0-dev.qual.1 and tagged 1.0.0-rc.9 remain unchanged.

= 1.0.0-dev.qual.1 =
* Pre-RC.10 qualification identity for the reconciled batch branch. Combines protected master (including the PHP 8.1 compatibility repair) with the recovered integrated.2 runtime delta. NON-RELEASE, UNTAGGED, PRE-RC.10, QUALIFICATION-ONLY. Not RC.10. Does not rebuild or replace historical 1.0.0-dev.integrated.2.

= 1.0.0-dev.integrated.2 =
* Customer storefront presentation cleanup: one delivery summary, progressive Change editor, compact checkout confirmation, and simpler incomplete-address copy. Schema remains 5. Business logic, rates, snapshots, and tagged 1.0.0-rc.9 are unchanged. Not RC.10. Does not rebuild 1.0.0-dev.integrated.1.

= 1.0.0-dev.integrated.1 =
* Combined candidate: qualified per-item customer context plus WCFM vendor administrative isolation. Restricted vendors cannot POST admin actions even with stale Delivery Engine capabilities. Schema remains 5. Tagged 1.0.0-rc.9 is unchanged. Not RC.10.

= 1.0.0-dev.peritem.1 =
* Per-item customer context foundation on cartstate.1 plus blocks-snapshot.1. Schema remains 5. Tagged 1.0.0-rc.9 is unchanged. Not RC.10. No storefront UI.

= 1.0.0-dev.blocks-snapshot.1 =
* Native Blocks/Store API checkout now persists the same immutable per-line Delivery Engine snapshot as Classic after the order address is copied. Schema remains 5. Tagged 1.0.0-rc.9 is unchanged.

= 1.0.0-dev.cartstate.1 =
* Post-RC.9 cart-state reconciliation: existing cart lines refresh to live Delivery Engine configuration, stale admin fingerprints no longer force duplicate shipping groups, and unavailable choices require in-cart reselection instead of remove-and-re-add. Schema remains 5. Tagged 1.0.0-rc.9 is unchanged.

= 1.0.0-rc.9 =
* Promotes the frozen 1.0.0-dev.blocks.4 Cart/Checkout Blocks runtime to the tagged release candidate. Schema remains 5. No behaviour change versus Blocks.4. Not Stage 15. Historical 1.0.0-dev.blocks.1–blocks.4 packages and tagged 1.0.0-rc.8 remain unchanged.

= 1.0.0-dev.blocks.4 =
* Constrained Delivery Area fallback: a Fallback area with location rules stays inside those rules. Only a ruleless fallback is Everywhere else. Test an address uses the WooCommerce country selector. Schema remains 5. Tagged 1.0.0-rc.8 is unchanged.

= 1.0.0-dev.blocks.3 =
* Matched Delivery Area pricing fallback: a selected Delivery Option can use a broader matching area when the more-specific area has no rate card. Invalid specific-area rates stay fail-closed. Schema remains 5.

= 1.0.0-dev.blocks.2 =
* Blocks mixed Delivery + Pickup: a valid GHS 0 Store Pickup quote is no longer treated as a missing Delivery Engine rate. Fail-closed remains for unquoted managed Delivery packages. Schema remains 5.

= 1.0.0-dev.blocks.1 =
* Settings honesty: Site-wide Defaults and variation inheritance are no longer experimental checkboxes. Dead Bulk/category/fallback/demo checkboxes removed. Integrations report detection status instead of blind toggles. Real WooCommerce Cart and Checkout Blocks adapter (Store API, validation, snapshots) with Classic checkout unchanged. Schema remains 5. Tagged 1.0.0-rc.8 is unchanged.

= 1.0.0-rc.8 =
* Promotes the owner-accepted 1.0.0-dev.fulfilment.4 Fulfilment Correctness runtime to the tagged release candidate. Schema remains 5. No new features. Not Stage 15. Historical 1.0.0-dev.fulfilment.1–fulfilment.4 packages and tagged 1.0.0-rc.7 remain unchanged.

= 1.0.0-dev.fulfilment.4 =
* Post-RC.7 Scenario 1 mixed-cart repair: Store Pickup packages no longer render WooCommerce “Shipping to” customer destination or Change address. Delivery packages keep normal shipping destination copy. Schema remains 5. Tagged 1.0.0-rc.7 is unchanged.

= 1.0.0-dev.fulfilment.3 =
* Post-RC.7 Scenario 1 cart presentation repair: human-readable Pickup Location address (never serialized JSON) and Store Pickup groups labelled as pickup at the store, not shipping to the customer address. Schema remains 5. Tagged 1.0.0-rc.7 is unchanged.

= 1.0.0-dev.fulfilment.2 =
* Post-RC.7 Scenario 1 admin repair: In Store available methods vs default customer choice, ECR Pickup Location, Pickup Locations R1 (reference code + country selector), and pickup readiness wired to the existing column. Schema remains 5. Tagged 1.0.0-rc.7 is unchanged.

= 1.0.0-dev.fulfilment.1 =
* Post-RC.7 fulfilment correctness: In Store Delivery + Store Pickup as concurrent customer choices, International single-offer auto-select, and fail-closed native-rate filtering on Delivery Engine-managed packages. Schema remains 5. Tagged 1.0.0-rc.7 is unchanged.

= 1.0.0-rc.7 =
* Promotes the owner-accepted 1.0.0-dev.bulk.9 Bulk Tools + R1 training-site runtime to the tagged release candidate. Schema remains 5. No new features. Not Stage 15. Historical 1.0.0-dev.bulk.7–bulk.9 packages and tagged 1.0.0-rc.6 remain unchanged.

= 1.0.0-dev.bulk.9 =
* Consolidated Bulk.8 physical-QA repair: real read-only validation scans, catalog safety for the last valid Delivery Option, Rate Card rollback fingerprinting, entity presentation, coherent async status, and explicit charge increase/decrease operations. Schema remains 5. Not RC.6, not RC.7, not Stage 15. Historical 1.0.0-dev.bulk.7 and 1.0.0-dev.bulk.8 packages are unchanged.

= 1.0.0-dev.bulk.8 =
* Bulk Tools background-execution portability: async Action Scheduler enqueue, bounded admin continue, waiting/stale job states, and Needs Attention for stalled jobs. Schema remains 5. Not RC.6, not RC.7, not Stage 15. Historical 1.0.0-dev.bulk.7 is unchanged.

= 1.0.0-dev.bulk.7 =
* Combined post-RC.6 development stream: Bulk Tools schema 5 plus approved R1 admin/setup repairs, R1 QA.1 request-path repairs, and a single primary Create/Save action on Delivery Option and Delivery Area forms. Not RC.6, not RC.7, not Stage 15.

= 1.0.0-rc.6 =
* Final post-RC.5 defect-fix release candidate. Delivery is listed in WooCommerce Add shipping method while the plugin is active; rates stay flag-gated. Delivery Area Region rules match WooCommerce state codes or that country’s labels (Ghana AA / Greater Accra) without migrating stored area data. Schema target remains 4. Owner-accepted from 1.0.0-rc.6-qa.2. Not a rewrite of tagged v1.0.0-rc.5.

= 1.0.0-rc.6-qa.2 =
* Defect-fix QA after 1.0.0-rc.6-qa.1. Delivery Area Region rules match either the WooCommerce state code or the human-readable state label for that country (for example Ghana AA and Greater Accra). Existing code-saved rules still work. No Delivery Area data migration. Schema target remains 4. Keeps the QA.1 shipping-method registry repair. Not a replacement for tagged v1.0.0-rc.5.

= 1.0.0-rc.6-qa.1 =
* Defect-fix QA after protected 1.0.0-rc.5. Delivery is listed in WooCommerce Add shipping method while the plugin is active, even before checkout is activated. Rates stay flag-gated. Add Delivery only to the WooCommerce zones where this plugin should operate; Rest of the World is optional. Schema target remains 4. Not a replacement for tagged v1.0.0-rc.5.

= 1.0.0-rc.5 =
* Final Stage 14 release candidate. Shipment records, staff Shipments workspace, customer shipment cards, COD action-required queue, and quantity-aware refund review. Schema target 4. Feature flags remain off until an Administrator enables them in Settings. Owner-accepted from 1.0.0-rc.5-qa.6.

= 1.0.0-rc.5-qa.6 =
* Repair candidate after QA.5 owner FAIL. Amount-only WooCommerce refunds (no refund line items) keep shipment status and appear in Needs Attention as refund review. Explicit full item-quantity refunds before dispatch still auto-cancel. Schema target remains 4. Not the final RC.5 release.

= 1.0.0-rc.5-qa.5 =
* Owner QA.5 candidate. Cash on Delivery orders that need delivery wait in Needs Attention for staff to create the shipment from the historical order record. Automatic COD creation remains off. Later payment confirmation stays idempotent. Staff History shows a unique name plus WordPress user ID. Customer View Order shows one contained card per shipment. Schema target remains 4. Not the final RC.5 release.

= 1.0.0-rc.5-qa.4 =
* Owner QA polish candidate. Staff Shipment History shows the WordPress account name. Customer Track shipment is a button-style control. Delivery Engine menu badges show unresolved Needs Attention and per-user unreviewed shipment activity. Includes the QA.3 Site-wide inheritance repair. Schema target remains 4. Not the final RC.5 release.

= 1.0.0-rc.5-qa.3 =
* Repair candidate after QA.2 owner FAIL. Untouched products inherit Site-wide required delivery fields even when optional supplier/origin/logistics/priority values are absent. Schema target remains 4. Not the final RC.5 release.

= 1.0.0-rc.5-qa.2 =
* Repair candidate after QA.1 owner FAIL. Checkout/email/View Order no longer fatal on customer delivery summary. Shipment creation requires payment-complete or a persisted paid date, not WooCommerce is_paid() status. Failed owner QA on Site-wide inheritance; superseded by 1.0.0-rc.5-qa.3. Not the final RC.5 release.

= 1.0.0-rc.5-qa.1 =
* Owner QA candidate for Stage 14 shipment records. Schema target 4. Shipment tables pin InnoDB. Feature flags remain off until enabled in Settings. Failed owner QA; superseded by 1.0.0-rc.5-qa.2. Not the final RC.5 release.

= 1.0.0-rc.4 =
* Release candidate after Stage 13F customer-facing delivery presentation polish. Owner physical QA.1 (`1.0.0-rc.4-qa.1`) accepted on FLAIROC; no additional QA build required.
* Compact public Delivery option + Estimated delivery on product, thank-you, My Account, and customer emails; WooCommerce shipping rate label uses the selected public Delivery Option label.
* Schema target remains 3; no migration. Tagged v1.0.0-rc.3 is untouched. Existing configuration, flags, exceptions, and order snapshots are not reset on folder replace.

= 1.0.0-rc.3 =
* Release candidate after Stage 13 / 13B / 13C / 13D / 13D-R1: site-wide defaults, WordPress-native admin UX, Setup Guide, Overview, legacy retirement from the normal menu, real role Access controls, and Administrator access recovery hardening.
* Owner physical QA.4 and QA.5 acceptance passed on FLAIROC prior to this tagged package.
* Schema target remains 3; no migration for the version bump.
* Administrator remains a protected full-access role; subordinate WordPress roles remain configurable; recovery uses manage_options independently of Technical Diagnostics.
* Existing RC.2 configuration, flags, exceptions, and order snapshots are not reset on folder replace.
* Shipments, tracking, Blocks checkout, bulk import, and carrier APIs remain out of scope.

= 1.0.0-rc.3-qa.5 =
* Owner physical retest QA package after Stage 13D-R1 administrator access / recovery hardening. Superseded by tagged 1.0.0-rc.3.
* Administrator is a protected full-access role; Access matrix edits subordinate WordPress roles only.
* Independent Restore Administrator Access recovery uses manage_options + nonce and does not depend on Technical Diagnostics.
* Existing RC.2 / QA.4 configuration, flags, exceptions, and order snapshots are not reset on folder replace.

= 1.0.0-rc.3-qa.3 =
* Owner physical retest QA package after Stage 13C-R3 local repair. Not a tagged RC.3 release.
* Includes Setup Guide Step 3 validation, International Air/Sea guided UX, Preview variation loading, and variable-parent readiness repairs.
* Existing RC.2 / QA.2 configuration, flags, exceptions, and order snapshots are not reset on folder replace.

= 1.0.0-rc.3-qa.2 =
* Owner physical retest QA package after Stage 13C-R1 local repair. Not a tagged RC.3 release.
* Includes wizard routing, capability self-heal, authoritative operational state, Preview/Needs Attention readiness, and staff UI privacy/formatting repairs.
* Existing RC.2 / QA.1 configuration, flags, exceptions, and order snapshots are not reset on folder replace.

= 1.0.0-rc.3-qa.1 =
* Owner-review QA package of Stage 13 / 13B-R2. Not a tagged RC.3 release.
* Adds site-wide fulfilment defaults, Setup Guide, Overview, and staff-facing admin UX on schema 3.
* Existing RC.2 configuration, flags, exceptions, and order snapshots are not reset on activation.

= 1.0.0-rc.2 =
* Classic Checkout release candidate through Stage 8C.
* Includes Stage 6 variable support, Stage 6C presentation cleanup, Stage 8 multi-product grouping, and Stage 8C order-admin technical meta cleanup.
* Delivery Settings is the primary admin workflow; Legacy Delivery Rules remain for migration/compatibility.
* Shipment records, tracking, Blocks checkout, and carrier APIs remain out of scope.

= 1.0.0-rc.1 =
* Release-candidate build for CETECH WooCommerce Delivery Engine V1.
* Adds delivery configuration, delivery offers, destination zones/rules, rate cards, and product delivery rules.
* Adds feature-flagged product delivery selector, cart selection capture, checkout validation, selected-offer shipping method, protected order snapshots, admin order snapshot display, customer order summary, and customer email summary.
* Shipment records, tracking timelines, carrier APIs, driver workflows, OTP/QR/GPS/POD, WooCommerce Blocks checkout support, and automatic order completion are not included in this RC.

= 0.1.0 =
* Phase 1A core foundation skeleton
* Bootstrap, feature flags, capabilities, HPOS compatibility declaration, integration registry placeholder
