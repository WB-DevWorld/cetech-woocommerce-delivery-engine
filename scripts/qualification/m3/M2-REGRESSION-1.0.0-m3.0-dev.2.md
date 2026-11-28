# M2 acceptance ledger regression on `1.0.0-m3.0-dev.2` (staging), guest phase

| Field | Value |
|---|---|
| Package under test | `1.0.0-m3.0-dev.2` (release-package run 46158700669) |
| ZIP SHA-256 | `f8404ca392aa88fa93670ce26c774a54e54ae76cf2d2cd06b08ff118771d495b` |
| Source commit | `fc2c347` |
| Site | staging.cetechbpa.com, in-place upgrade from `1.0.0-m2.6` (schema 6) to `1.0.0-m3.0-dev.2` (schema 12) at 15:31 UTC; every M3–M8 switch off |
| Date | 2026-11-28, guest session 15:55–16:10 UTC |
| Tester | Claude Code verifier (L9), built-in browser, guest (not signed in) |
| Ledger | `scripts/qualification/m2/acceptance-cases.md` (written for training; rows C1–C14 and S1–S12) |
| Result in one line | **Guest phase blocked.** The whole staging storefront is in WooCommerce "Coming soon" mode for guests, so no customer row could run and no Cash on Delivery order was placed. |

## Stack as observed by a guest

| Item | Observed | How |
|---|---|---|
| WordPress | 7.1.5 | core asset URLs |
| WooCommerce | 11.3.1 | plugin asset URLs |
| Theme | WoodMart 8.6.8 with WoodMart child | body classes, theme asset versions |
| B2BKing | active (Pro 5.6.80, logged-out state) | body class, public script |
| WPML | not detected (consistent with inactive) | no WPML REST namespace, no WPML or sitepress assets |
| WOOCS currency switcher | active, GHS current, USD/GHS switcher | `woocs/v3` REST namespace, switcher markup, `currency-ghs` body class |
| WP Rocket | on | page signature on the cached home page, `wp-rocket/v1` namespace; cache-bypass URLs are served uncached |
| Redis object cache | on | page signature |
| Delivery Engine | `1.0.0-m3.0-dev.2` | `product-delivery-selector.js?ver=1.0.0-m3.0-dev.2` on product 10152 |
| Checkout | **Classic** (shortcode) | checkout page 13 renders the `[woocommerce_checkout]` container and no `woocommerce/checkout` block; cart page 12 has no cart block |
| Site visibility | **Coming soon, whole site** | home, product search, product 10152, cart and checkout all render the `woocommerce/coming-soon` block ("… is coming soon") for a guest, on cache-bypass and cached URLs alike |
| HPOS, PHP, schema | not observable to a guest | schema 12 comes from the install record |

The ledger's stack row requires WPML and B2BKing. Staging has B2BKing but not WPML, so any later run on staging is evidence for the staging stack, not for the ledger's training stack.

## Customer cases

Common reason for every row: **blocked by WooCommerce Coming soon mode**. A guest gets the coming-soon page instead of the product page, cart and checkout. No product form, delivery chooser, cart line or checkout form is in the page. The Delivery Engine source has no coming-soon code (`src/` has no match), so this is a site setting, not a plugin result.

The extra notes come from the plugin's own storefront endpoints, called read-only from the product page with the product page script's parameters (see "Server-side signal" below). They show what the rows should find once the storefront opens. They are not ledger results.

| Case | Covers | Result | Reason and evidence |
|---|---|---|---|
| C1 | Delivery order, COD and Paystack test | NOT RUN | Storefront blocked. The Paystack half also needs Paystack test mode (out of scope for this phase). Signal: product 10152 to Accra gives Standard Delivery ₵30.00, "1-2 business days". |
| C2 | Pickup order ₵0 with the location recorded | NOT RUN | Storefront blocked. Signal: 10152 offers Store Pickup at "Test Pickup Point", Free, "Same day". |
| C3 | Mixed cart (one Delivery line, one Pickup line) | NOT RUN | Storefront blocked. A fixture exists: 10152 as Pickup plus 10144 or 54233 as Delivery. |
| C4 | Outside coverage refused | NOT RUN | Storefront blocked. On staging Kumasi **is** covered (10152: Standard Delivery ₵50.00). The ledger's Kumasi location does not apply here. Tamale (Northern Region) returns no delivery option for 10152, only the pickup option, so Tamale is the staging C4 location. |
| C5 | Variable product | NOT RUN | Storefront blocked. Signal: Common Nails (10271) variations 31375 and 31376 each return Standard ₵30.00 and Express ₵15.00. Their estimates differ ("5-8 business days" against "2 - 3 business days"), so the per-variation re-render is observable. There is no pickup variation (the pickup branch stays blocked, as on training). |
| C6 | WoodMart mobile usable | NOT RUN | Storefront blocked. |
| C7 | Two-line cart totals equal (D1) | NOT RUN | Storefront blocked. |
| C8 | PDP gate (both / Delivery only / Pickup only) | NOT RUN | Storefront blocked. Signal: 10152 offers both choices. 10144 (Wall Plug M12) and 54233 (SHINESTAR WHITE) offer Delivery only. No Pickup-only kit product was seen. |
| C9 | Compact line with Change | NOT RUN | Storefront blocked. The expected 10152 line to Accra is "Standard Delivery · Accra · 1-2 business days · ₵30.00". |
| C10 | Pickup location deactivated, then reselection | NOT RUN | Storefront blocked. The row also needs staff to deactivate a location (staff phase). |
| C11 | Mixed managed/native cart keeps the Woo address | NOT RUN | Storefront blocked. The row also needs a product without a delivery option (native shipping). |
| C12 | COR-025 coherent reselection (Classic and Blocks) | NOT RUN | Storefront blocked. The Blocks half cannot be observed on staging: the checkout is Classic and the Blocks adapter flag is off. |
| C13 | COR-024 replaced location | NOT RUN | Storefront blocked. The row also needs staff to replace or remove a location (staff phase). |
| C14 | COR-034 order routes and email wording | NOT RUN | The guest-with-key half needs a guest order, and none could be placed. The owner and other-customer halves need customer accounts. The email half needs the mailer render (staff/SSH). |

## Fresh Cash on Delivery order

**Not placed.** A guest cannot reach the checkout: `/checkout/` redirects to the empty cart, and the cart page shows the coming-soon page. Nothing was added to the cart, no order was created and no account was touched.

## Staff cases

S1–S12: staff phase, pending sign-in.

## Server-side signal (supplementary, not a ledger result)

The product page for 10152 still loads the packaged selector script and its configuration (the coming-soon template replaces only the body). From that page, the tester made the same `admin-ajax.php` calls the script makes: the locality search and the delivery options for a product and a location. Each was read-only and none changed the cart. All answered `success`. No 5xx or error was seen.

| Product | Location | Options returned |
|---|---|---|
| 10152 Wall Plug (M8) – 1pcs | Accra, Greater Accra | Delivery: Standard Delivery ₵30.00, "1-2 business days" (default). Store Pickup: Test Pickup Point, Free, "Same day" |
| 10152 | Kumasi, Ashanti | Delivery: Standard Delivery ₵50.00, "1-2 business days". Store Pickup: Test Pickup Point, Free |
| 10152 | Tamale, Northern | Store Pickup only (no delivery option) |
| 10144 Wall Plug (M12) – 1pcs | Accra | Delivery: Standard Delivery ₵30.00, "2 - 3 business days" |
| 54233 SHINESTAR Interior Emulsion Paint – WHITE | Accra | Delivery: Standard Delivery ₵30.00 and Express Delivery ₵15.00, both "2 - 3 business days" |
| 10271 Common Nails, variation 31375 | Accra | Standard ₵30.00 and Express ₵15.00, "5-8 business days" |
| 10271 Common Nails, variation 31376 | Accra | Standard ₵30.00 and Express ₵15.00, "2 - 3 business days" |

The locality search for "Accra" returned the same four suggestions the M2 ledger records (Accra, Greater Accra; Accra, Western North; Accra Central; Accra New Town).

## Findings

1. **Blocker (site setting, not the plugin): staging is in WooCommerce Coming soon mode for the whole site.** Every storefront URL a guest opens renders the coming-soon page, so the guest phase and the COD order cannot run. The 24 Nov staff test kit notes describe the public shop as visible, so the setting changed after that. A guest cannot see when. Frank can unblock it in one of three ways:
   - give the verifier WooCommerce's private share link (Settings → Site visibility), which keeps staging private;
   - set Site visibility to Live for the test window;
   - accept that the customer rows run signed in during the staff phase. That is a deviation from a guest run and must be recorded as one.
2. **No regression signal from the plugin's storefront endpoints** on `1.0.0-m3.0-dev.2`. The locality search and the delivery options answer as M2 did, with the staff kit's fixtures, and with every M3–M8 switch off. The visible customer behaviour is still unproven until the storefront opens.
3. **The staging fixtures differ from the ledger's training fixtures.**
   - Kumasi is covered at ₵50, so C4 needs an uncovered locality such as Tamale.
   - Accra Standard Delivery is ₵30, not the ledger's assumed ₵50.
   - Express (₵15) is cheaper than Standard (₵30) and shows the same estimate. This is staff fixture data, not a defect.
   - There is no Pickup-only product and no pickup variation.
   - WPML is inactive, and the ledger's stack row requires it.
4. **Cosmetic, harmless:** while the site is in Coming soon mode, the product page still enqueues the delivery selector's script and configuration. WooCommerce swaps the template after the plugin enqueues, so the page loads the assets without using them.
