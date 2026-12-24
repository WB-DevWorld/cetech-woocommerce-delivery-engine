# M2 acceptance ledger regression on the `1.0.0-m3.0-dev.7` source (throwaway shop, WordPress 7.2)

| Field | Value |
|---|---|
| Source under test | First run: `3df7bba`. **Final retest: `d83a5aa`**, the source of the dev.7 package (both version string `1.0.0-m3.0-dev.7`, schema 14). Staged with `scripts/ci-stage-production-tree.sh`. The tests ran on this staged source |
| Package built from it | `1.0.0-m3.0-dev.7` from `d83a5aa0`, Actions run 51480031527, ZIP SHA-256 `94849deabde1200a8fd2e5b500855491eca7b6a22b8033b917931cd8e5eaad6f` (values from the batch thread). The ZIP itself was not installed here |
| Comparison build | `1.0.0-m2.8` from `fix/m2-2026-10` (schema 6), on the same WordPress and WooCommerce |
| Site | A throwaway shop in a cloud container with test data only. Not staging, not the live shop |
| Date | 2026-12-23 and 2026-12-24, UTC |
| Tester | Claude Code, headless Chromium (Playwright). Scripted, no person |
| Ledger | `scripts/qualification/m2/acceptance-cases.md` (C1–C14, S1–S12) |
| Result in one line | **All eight faults found on `3df7bba` are fixed on `d83a5aa`, and nothing new was found that should hold the package.** One difference from M2.8 stays on purpose: a product with unusable delivery settings is refused instead of sold with the shop's own flat rate. Paystack, WoodMart and the other staging plugins are untested |

## Stack

| Item | Version or setting |
|---|---|
| WordPress / WooCommerce | 7.2 / 11.4.1, HPOS on |
| Themes | Storefront 4.6.2; Ipsum (the WordPress 7.2 default) |
| Page cache | WP Super Cache 3.1.1, serving real cached pages to guests |
| PHP / database | 8.3.6 (FPM, nginx) / MariaDB 11.8 |
| Currency | GHS |
| Locations | Ghana GeoNames pack installed |
| Delivery setup | Greater Accra: Standard ₵30, Express ₵45. Ashanti: Standard ₵50. Two pickup locations. The shop zone "Ghana" holds the Delivery method and a flat rate of ₵12 |

**How this differs from staging:** no WoodMart, WP Rocket, Redis, WOOCS, B2BKing or Paystack. PHP 8.3 only. These stay untested.

## Final retest on `d83a5aa` (2026-12-24)

| Checked | Result |
|---|---|
| Fault 1, location limit | Fixed: 12 shoppers on one address in 26 seconds, none refused (24 in 49 seconds on `0ad0073b`) |
| Fault 2, unusable settings | Fixed: adding is refused; if the product is already in the cart, both carts and checkouts name it and ask the shopper to remove it. Once it was removed on the classic checkout, the order went through. "Complete the delivery address for 1 item" can still show beside the message on the block pages |
| Fault 3, products with options | Fixed: orders on classic checkout, desktop and 375 px |
| Fault 4, typed city | Fixed: "Use my checkout address" accepts a typed city; name, phone and email stay |
| Fault 5, false "removed" notice | Fixed: no such notice on three block checkout orders with delivery |
| Fault 6, promised date | Fixed: shown on classic delivery orders |
| Fault 7, expired cached page | Fixed for guests |
| Fault 8, block cart editor | Fixed: Country and Region are lists; Kumasi gives ₵50 |
| Changed delivery price (#278) | **PASS, both checkouts.** ₵30 to ₵35 to ₵20 on classic and ₵50 to ₵55 to ₵40 on block. Each change stops the order once and names the old and new price; placing it again gives an order at the new price |
| Block checkout orders | PASS: pickup, delivery on desktop and phone, mixed |
| C4, C7, C8, C9, C10, C13 (text edit) | PASS again |
| Location leak through the page cache | PASS again, on seven pages |
| Upgrade from M2.8 | PASS: schema 6 to 14, all 27 existing plugin tables identical, pickup order placed afterwards |
| S3, S4, S6 | PASS: badge and page both 33; a shipment was created from the Cash on Delivery queue with the promised date as its original estimate; status, tracking and a new estimate saved, original kept |
| Order page and email | PASS for a guest: delivery details with the right key only; the email shows the promised date |
| Admin screens | All 13 menu screens open; `doctor` reports no errors |

Not repeated on `d83a5aa`: S1, S2, S5, S8 to S12, the order page of a signed-in customer, and going back to M2.8.

## Customer cases

The two case tables below describe the first run on `3df7bba`.

Guest shopper unless stated. "Both" means classic and block checkout.

| Case | Result | Evidence |
|---|---|---|
| C1 | **PASS (cash on delivery), both**; Paystack NOT RUN | ₵80 + ₵30 = ₵110. A paid order was simulated with `payment_complete`; the shipment was created automatically |
| C2 | **PASS, both** | ₵0 delivery; location, address and instructions on the order; no Cash on Delivery queue row |
| C3 | **PASS for delivery + pickup**; **FAIL** when a product as in C11 is added | One delivery and one pickup package. With the C11 product the whole order is refused (fault 2) |
| C4 | **PASS** | Tamale: "Delivery is not available to this location."; adding is refused |
| C5 | **FAIL on `3df7bba`, PASS on `d1965e1`** | On `3df7bba`, with both choices, the Delivery choice is lost after each country or region change (fault 3). A bare `?add-to-cart=` link asks for the options and no longer gives an error page (#272) |
| C6 | **PASS at 375 px, not on WoodMart** | Block checkout and classic checkout delivery orders placed; no sideways scrolling on the classic cart and checkout, Storefront and Ipsum |
| C7 | **PASS** | Same total whichever product is added first; quantity 2 keeps one ₵30 charge |
| C8 | **PASS** | Nothing preselected; adding without a choice is refused; pickup-only and delivery-only explain themselves |
| C9 | **PASS** | One line with one Change on product page, cart and checkout |
| C10 | **PASS (classic)** | Deactivated location asks for a new choice; nothing is substituted |
| C11 | **FAIL, regression** | M2.8 sells the product with the ₵12 flat rate (order placed). `3df7bba` offers no shipping method (fault 2) |
| C12 | **PASS, both carts** | Accra ₵30, then pickup ₵0, then Kumasi ₵50; line, package and total agree after each save. On the block cart this needs codes, not names (fault 8) |
| C13 | **PASS (classic)** | Replaced location asks for a new choice and lists the new one without substituting it; a readiness text edit refreshes without asking. The replacement was made in the database |
| C14 | **PASS** | Owner sees shipment, carrier, tracking and revised estimate; another customer is refused; a guest needs the right key. HTML and plain emails carry the delivery or pickup wording |

Also: products with a supplier, origin and logistics profile order normally on both checkouts (#266). Pickup works when the Delivery method is only in the shop's own zone (#269); M2.8 refuses that case.

## Staff cases

| Case | Result | Evidence |
|---|---|---|
| S1 | **PASS**, rate tester NOT RUN | Option, area, charge and pickup location created; charge and pickup location edited |
| S2 | **PASS** | Blank form refused, stored settings unchanged; valid form saved |
| S3 | **PASS** | Paid order gets a shipment; Cash on Delivery goes to the queue and is created from there |
| S4 | **PASS** | Processing, tracking and new estimate in one step; the original estimate is kept |
| S5 | **PASS** | Charge changed from ₵30 to ₵35; the placed order kept ₵30 |
| S6 | **PASS** | Badge 7 = 6 Cash on Delivery orders + 1 product |
| S7 | **PASS** | See Upgrade below |
| S8 | **PASS** | A shop manager without the grants is refused. The "Roll back eligible items" button is still shown (same on M2) |
| S9 | **PASS** | Re-import of an export: 11 of 11 unchanged. A bad row is skipped with its line and reason. One real apply completed |
| S10 | **PASS for an invalid product**; inactive settings NOT RUN | Listed in Needs Attention |
| S11 | NOT RUN | Automated tests only, as on M2 |
| S12 | **PASS** | A damaged order snapshot is listed under Needs review, with no raw data shown |

## Upgrade and way back (S7)

- M2.8 to `3df7bba` moved the schema from 6 to 14. Every existing plugin table kept the same row count and checksum; only new tables were added. A pickup order was placed afterwards.
- Restoring the database backup and the M2.8 folder brought every table back identical.
- Sample data only. A copy of real shop data was not tried.

## Page cache

| Check | Result |
|---|---|
| A shopper's location or fee in a page another shopper gets | **PASS**, never seen. Pages built for a shopper with a saved location are not stored |
| Promised dates (`enable_promised_dates` on) in a stored product page | **PASS**, no date is stored; the shopper's own request brings it |
| A stored page older than the WordPress nonce life | **FAIL** (fault 7). Simulated by putting expired nonces in the stored files |
| A shopper with a saved location who gets a stored page | The location is blank and must be entered again. Not wrong, but a nuisance |

## Faults

| # | Fault | Cause or place | State |
|---|---|---|---|
| 1 | About the 14th shopper behind one internet address gets no Region field, and is told "Delivery is not available to this location" | Limit of 40 location requests per address, renewed on each request (`StorefrontGeographyEndpoint::allow_request()`) | **Fixed, retested on `0ad0073b`** (#280): 24 shoppers on one address in 49 seconds, 252 requests, none refused. The limit is now 300 a minute |
| 2 | A product with unusable delivery settings loses the shop's own flat rate and dead-ends at checkout. **Regression from M2.8** | `EmergencyCheckoutHooks::package_rates()` with `EmergencyOwnershipClassifier` | **Fixed, retested on `d83a5aa`** (#280, #282): the product is refused with a clear message, also when it is already in the cart. The flat rate does not return, which is a difference from M2.8 that Frank must know about |
| 3 | A product with options and both choices loses the Delivery choice after each country or region change | `variable-delivery-selector.js` clears the options before reading the choice | **Fixed, retested on `d1965e1`** (#277): the choice stays, also after changing the option, and delivery orders were placed on desktop and at 375 px |
| 4 | A city typed in full without clicking a suggestion makes "Use my checkout address" answer "different destination"; on the classic checkout the name, phone and email are cleared | `ApplyCustomerContextToEligibleLinesService` compares a location with a key to one without | **Fixed, retested on `d83a5aa`** (#281) |
| 5 | The block cart and checkout say "was removed from your cart" when a delivery is only changed | Likely the new cart key; not confirmed | **Fixed, retested on `d83a5aa`** (#281) |
| 6 | **The promised date is never saved on a delivery order.** The shopper sees "Delivery between Thu 24 Dec and Fri 25 Dec" and the order says "2-3 business days". Both checkouts | `PromiseOrderFreezeSnapshot::group_id()` refuses the `\|` that real delivery group ids contain; the error is swallowed. Unit tests use ids such as `g-1`. Allowing `\|` on the test shop fixed a classic order | **Fixed, retested on `0ad0073b`** (#280): the date is saved and shown on delivery and mixed orders on both checkouts |
| 7 | A stored product page older than 12 to 24 hours cannot offer delivery: "Delivery options are temporarily unavailable." | Expired nonces in the stored page; the endpoints answer 400 | **Fixed, retested on `0ad0073b`** (#280): a guest on an expired page gets regions, prices and options. A request from another site is still refused |
| 8 | The block cart editor has plain text boxes for Country and Region. "Ghana" and "Ashanti" give a line with no price; only "GH" and "AH" work. Same field in the M2 code | `blocks-checkout.js:356` | **Fixed, retested on `d83a5aa`** (#281). The classic cart never had it |

Minor: clicking Add to cart in the moment while delivery options are still loading is refused with "Please select a delivery option for this product." Nothing wrong is ordered.

No PHP errors came from the plugin, apart from one "translation loaded too early" notice for the `woocommerce` domain at activation, which M2.8 gives too. `doctor` reported no errors.

## Still to do

1. Paystack, WoodMart, WP Rocket, Redis, WOOCS and B2BKing: only staging can show these.
2. S1 rate tester, S10 inactive settings, S11 in the browser.
