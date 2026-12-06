# M2 acceptance ledger regression on `1.0.0-m3.0-dev.2` (staging)

| Field | Value |
|---|---|
| Package under test | `1.0.0-m3.0-dev.2` (release-package run 46158700669) |
| ZIP SHA-256 | `f8404ca392aa88fa93670ce26c774a54e54ae76cf2d2cd06b08ff118771d495b` |
| Source commit | `fc2c347` |
| Site | staging.cetechbpa.com, in-place upgrade from `1.0.0-m2.6` (schema 6) to `1.0.0-m3.0-dev.2` (schema 12) on 2026-11-28 at 15:31 UTC; every M3–M8 switch off |
| Dates | Guest phase: 2026-11-28, 15:55–16:10 UTC. Signed-in phase: 2026-11-28, 20:50–21:00 UTC; interrupted (the tester's connection dropped); resumed 2026-11-30, 10:29–10:40 UTC |
| Tester | Claude Code verifier (L9), built-in browser |
| Ledger | `scripts/qualification/m2/acceptance-cases.md` (written for training; rows C1–C14 and S1–S12) |
| Result in one line | **Mostly blocked by the staging environment.** On 28 Nov the guest storefront was in "Coming soon" mode. Between 28 Nov 21:00 and 30 Nov 10:29 UTC the store currency changed from GHS to USD, so every delivery quote is withheld. 1 PASS (S6, trivially: nothing needed attention). 3 partial PASS (C8 both-choice branch, C9 product-page half, S7 upgrade half). 0 FAIL. 22 NOT RUN. No Cash on Delivery order was placed. |

## Deviations

- **Signed in, not a guest.** The customer rows ran signed in as Frank's administrator account, because staging is in WooCommerce Coming soon mode. B2BKing is active, and the admin is not a B2B customer. Frank signed in himself; the tester never signed in or out.
- **The admin account's persistent cart was emptied.** On 28 Nov at about 20:59 UTC, the tester removed six lines so the test cart held only test lines. None of the six lines had a Delivery Engine choice.
  - The lines were, as product or variation ID × quantity: 32845 × 1, 36900 × 1, 35532 × 3, 41252 × 4, 20919 × 4, 33416 × 1.
  - They cannot be re-added as they were. A re-add without a delivery choice is refused with "Please select a delivery option for this product." (the M2 cart-capture rule).
  - The cart stays empty for Frank to rebuild.
- **Two-day gap.** The signed-in phase stopped on 28 Nov at about 21:00 UTC and resumed on 30 Nov at 10:29 UTC.
- **The environment changed during the gap.** WooCommerce → Settings → General → Currency reads **USD** (position right) on 30 Nov. On 28 Nov at 16:00 UTC, the guest Store API returned GHS for product 10152 (₵3.43). On 28 Nov at 20:57 UTC, the signed-in product page showed ₵3.43 and a ₵30.00 delivery fee.
  - On 30 Nov, WOOCS reports USD as its base currency, and product 10152 shows 0.30$.
  - The tester changed no WooCommerce, WOOCS or Delivery Engine setting.
- **Supplementary endpoint calls (guest phase).** These were read-only `admin-ajax.php` calls with the product page script's own parameters (see the guest-phase section). They are not ledger results.

## Stack as observed

| Item | Observed | How |
|---|---|---|
| WordPress | 7.1.5 | core asset URLs |
| WooCommerce | 11.3.1 | plugin asset URLs |
| Theme | WoodMart 8.6.8 with WoodMart child | body classes, theme asset versions |
| B2BKing | active (Pro 5.6.80) | body class, public script |
| WPML | installed but inactive | Delivery Engine Settings → Optional integrations; no WPML REST namespace |
| WOOCS currency switcher | active. GHS was current on 28 Nov; USD is current and base on 30 Nov | `woocs/v3` namespace, `currency-*` body class, `woocs_current_currency` |
| Store currency | GHS on 28 Nov, **USD on 30 Nov** | Store API `prices.currency_code`, WooCommerce General settings |
| WP Rocket | on | page signature on cached pages, `wp-rocket/v1` namespace |
| Redis object cache | on | page signature |
| Delivery Engine | `1.0.0-m3.0-dev.2`, schema 12 | Settings header "Delivery Engine 1.0.0-m3.0-dev.2 · schema 12"; product page script `?ver=1.0.0-m3.0-dev.2` |
| Checkout | **Classic** (shortcode); Blocks "Supported", currently in use "No" | checkout page 13 has no `woocommerce/checkout` block; Settings → Technical details |
| Site visibility | Coming soon, whole site, for guests | home, search, product, cart and checkout render the `woocommerce/coming-soon` block for a guest |
| Delivery Engine switches (Settings, 28 Nov) | on: order snapshot, shipment records. Off: customer order summary, email summary, tracking links. The customer timeline is disabled | Settings checkboxes |
| HPOS | on | orders open under `admin.php?page=wc-orders` |

The ledger's stack row requires WPML and B2BKing. Staging has B2BKing but not WPML, so these rows are evidence for the staging stack, not for the ledger's training stack.

## Customer cases

"Currency" below means: blocked by the store currency change to USD. Since then the Delivery Engine withholds every Delivery quote (it fails closed on a currency mismatch, as designed). Only the Store Pickup card (Free) is offered, so no Delivery line can be added.

| Case | Covers | Result | Evidence |
|---|---|---|---|
| C1 | Delivery order, COD and Paystack test | NOT RUN | **COD half: currency.** On 30 Nov at 10:36 UTC, product 10152 to Accra returns only the pickup option (`price_currency` USD). The Delivery card is withheld, so the order could not be built. **Paystack half:** Paystack test mode is not confirmed. |
| C2 | Pickup order ₵0 with the location recorded | NOT RUN | Not in this run's order budget (one order, Delivery to Accra). Staff order 54348 (25 Nov, before the upgrade) is a COD Store Pickup order. After the upgrade its Delivery information box still reads "Store pickup / Test Pickup Point / Same day / Delivery charge ₵ 0.00", with no shipment and no Needs Attention row. That is consistent with C2, but it is not this run's evidence. |
| C3 | Mixed cart | NOT RUN | Currency. |
| C4 | Outside coverage refused | NOT RUN | Currency: while every Delivery quote is withheld, an "outside coverage" refusal cannot be told apart. The staging location for this row is Tamale (the guest-phase signal shows no delivery option there; Kumasi is covered at ₵50). |
| C5 | Variable product | NOT RUN | Currency. |
| C6 | WoodMart mobile usable | NOT RUN | Not reached before the interruption. After it, the customer journey is blocked by the currency change. |
| C7 | Two-line cart totals equal (D1) | NOT RUN | Currency. |
| C8 | PDP gate | **partial PASS (both-choice branch)**; the other branches NOT RUN | 28 Nov, 20:52 UTC, GHS, product 10152 (offers both choices). Nothing is pre-selected and both panels are hidden until a choice. Choosing Store Pickup auto-selects the lone pickup card. Delivery-only branch: no UI observation (the guest-phase signal shows 10144 and 54233 as Delivery only). Pickup-only: no fixture on staging. |
| C9 | Compact line with Change | **partial PASS (product-page half)**; the cart and checkout halves NOT RUN | 28 Nov, 20:55 UTC, GHS, product 10152. Delivery → Ghana → Greater Accra → City "Accra" (suggestion "Accra — Accra, Greater Accra Region") gives one line "Standard Delivery · Accra · 1-2 business days · ₵ 30.00" with one Change. Change reopens the chooser with the card still selected. Store Pickup gives "Store Pickup — Test Pickup Point · Same day · Free" with one Change. The cart line and checkout plan were not reached (currency). |
| C10 | Pickup location deactivated, then reselection | NOT RUN | Needs a staff write (deactivate "Test Pickup Point"). Writes were deferred while the environment is in an unexpected state. |
| C11 | Mixed managed/native cart keeps the Woo address | NOT RUN | Currency. Also needs a native-shipping product. |
| C12 | COR-025 coherent reselection (Classic and Blocks) | NOT RUN | Currency. The Blocks half is not observable: Classic checkout only. |
| C13 | COR-024 replaced location | NOT RUN | Needs a second pickup location (a staff create, which leaves residue). Writes deferred. |
| C14 | COR-034 order routes and email wording | NOT RUN | No test order was placed. |

Other customer-side observations (28 Nov, GHS unless stated):
- **Region-narrowed City suggestions hold.** With Region set to Greater Accra, "Accra" lists only Accra, Accra Central and Accra New Town, all in Greater Accra. That is the m2.4 fix.
- **Add to cart without a delivery choice is refused** with "Please select a delivery option for this product." (30 Nov, cart URL add). That is the M2 cart-capture rule.
- **A remembered location does not load options.** On a fresh product page, with a location remembered from the session, choosing Delivery shows the filled Country, Region and City but requests no options (no card, no message) until the City is edited. `assets/frontend/product-delivery-selector.js` is byte-identical to the M2 line (`origin/fix/m2-2026-10`), so this is M2 behaviour, not a regression. It is a UX note.
- **The WoodMart sticky add-to-cart bar has a second delivery selector**, independent of the main one. It stays unchosen when the main selector has a choice.
- **Under USD (30 Nov), the withheld Delivery quote is silent.** With Delivery chosen and Accra entered, the panel shows the heading "Delivery to Accra" with no card and no message. A customer is not told why.

## Fresh Cash on Delivery order

**Not placed.**
- On 30 Nov, WooCommerce → Orders has no order for "QA Test M3 Regression" (searched at 10:31 UTC). The newest order is 54348 from 25 Nov, so no duplicate exists.
- After the currency change, product 10152 to Accra cannot be added as Delivery, because the Delivery quote is withheld.
- No order, shipment or account data was created.

## Needs Attention

| Time (UTC) | Menu badge | Page |
|---|---|---|
| 2026-11-28 20:51 | none ("Shipments 1": one shipment with new activity) | "Nothing needs attention" |
| 2026-11-30 10:34 (37 h 43 min later, connection gap) | none | "Nothing needs attention" |

There was no test order to watch, so the timing question stays open. Read-only look at the late-November COD orders on staging:
- **54346** (24 Nov, COD, On hold): an "AccessLobby qualification sample" line. Its Delivery information box says "No delivery information is saved on this order." It is not a Delivery Engine order, so Needs Attention correctly ignores it. It is the only COD order dated 24 Nov. That makes it the likely "COD order that never appeared" from staff testing. This is likely, not proven.
- **54347** (25 Nov, COD, Delivery to Accra ₵30.00): has shipment 54347-D1 (Delivered), so it has left any queue.
- **54348** (25 Nov, COD, Store Pickup ₵0.00): pickup orders get no shipment and no queue row.

## Staff cases

| Case | Result | Evidence |
|---|---|---|
| S1 | NOT RUN | Writes deferred (environment changed). Read-only: Delivery Charges lists three active cards, all shown with "$" since the currency change:<br>• Greater Accra Selected Cities / Standard, 30.00 flat;<br>• General Delivery Area / Standard, 50.00 flat;<br>• General Delivery Area / Express, 15.00 per item.<br>Three more cards are inactive. |
| S2 | NOT RUN | Writes deferred (environment changed). |
| S3 | NOT RUN | No COD Delivery test order (currency). Pre-upgrade order 54347 kept its shipment 54347-D1 through the upgrade. |
| S4 | NOT RUN | No test shipment. |
| S5 | NOT RUN | No test order. Rate-card writes deferred. |
| S6 | **PASS, trivial (both empty)** | 28 Nov 20:51 and 30 Nov 10:34 UTC: no Needs Attention badge in the menu, and the page says "Nothing needs attention". No open COD Delivery order exists, so the match is trivial. |
| S7 | **partial PASS (upgrade half only)**; rollback NOT RUN | Settings reads "Delivery Engine 1.0.0-m3.0-dev.2 · schema 12". After the upgrade, the areas, options, charges, the "Test Pickup Point" location, orders 54346–54348 and shipment 54347-D1 are all present (observed after only; no before/after comparison). The rollback rehearsal belongs to phase 5, with its own backup. |
| S8 | NOT RUN | No non-administrator test user exists. The only Shop-Manager-only user is a real staff account. The Shop manager role holds every Delivery Engine grant, Site-wide Defaults included, so the fixture would need a grant change, which is not permitted. User Switching is active. |
| S9 | NOT RUN | Bulk import or apply was allowed only around the tester's own order, and no order was placed. |
| S10 | NOT RUN | No product with an inactive scope or an invalid list on staging (Needs Attention is empty). |
| S11 | NOT RUN in the browser | Part A proves it, as on M2. |
| S12 | NOT RUN | Needs the tester's own order. |

## Guest phase (2026-11-28, 15:55–16:10 UTC)

As a guest, every storefront URL rendered WooCommerce's coming-soon page:
- home, product search, product 10152, the cart and the checkout;
- on cache-bypass and cached URLs alike.

No customer row could run as a guest. The Delivery Engine source has no coming-soon code, so this is a site setting.

Read-only endpoint signal from that session (GHS, then the store currency). These are the product page script's own `admin-ajax.php` calls; all answered `success`:

| Product | Location | Options returned |
|---|---|---|
| 10152 Wall Plug (M8) – 1pcs | Accra, Greater Accra | Standard Delivery ₵30.00, "1-2 business days" (default); Store Pickup, Test Pickup Point, Free, "Same day" |
| 10152 | Kumasi, Ashanti | Standard Delivery ₵50.00; Store Pickup, Free |
| 10152 | Tamale, Northern | Store Pickup only |
| 10144 Wall Plug (M12) – 1pcs | Accra | Standard Delivery ₵30.00, "2 - 3 business days" |
| 54233 SHINESTAR Interior Emulsion Paint – WHITE | Accra | Standard ₵30.00 and Express ₵15.00, both "2 - 3 business days" |
| 10271 Common Nails, variations 31375 and 31376 | Accra | Standard ₵30.00 and Express ₵15.00; estimates "5-8 business days" and "2 - 3 business days" |

## Findings

1. **Blocker: the staging store currency changed from GHS to USD** between 28 Nov 21:00 and 30 Nov 10:29 UTC.
   - The tester did not make the change, and neither did this batch: GHS was still current more than five hours after the upgrade (28 Nov 20:55 UTC, row C9), and the plugin has no code that writes the store currency.
   - **Decision (Frank, 4–5 Dec 2026, recorded 6 Dec):** staging goes back to GHS, done by Frank's staff (WooCommerce General currency and the WOOCS base currency). Re-run the rows below once it is back.
   - The Delivery Engine now withholds every Delivery quote. That is the designed fail-closed result of a currency mismatch.
   - Customer rows C1, C3–C7, C9 (cart and checkout), C11 and C12, the COD order, and S3–S5 and S12 wait for staging to be back in GHS.
2. **Earlier blocker (guest phase):** the whole site is in WooCommerce Coming soon mode for guests. The customer rows here ran signed in as a deviation. Only Frank or his staff may lift it (WooCommerce → Settings → Site visibility); this batch does not change site settings.
3. **No regression from M2 seen** in what could run:
   - product-page gate and compact line (C8, C9);
   - Region-narrowed City suggestions;
   - the cart-capture refusal;
   - Needs Attention badge equal to the page;
   - version and schema display.
4. **Staff-visible differences from M2, which the lead should confirm are intended:**
   - Settings shows an **"Emergency checkout control"** form, from `master` (`EmergencyControlSettings`). The Settings page renders it unconditionally, whatever `enable_emergency_pause_control` says.
   - While checkouts are enabled, its "Requested state" is pre-selected to "Pause checkouts and unpaid delivery-order payments" (the form offers the opposite state). One click on "Save checkout control" would pause checkouts. The tester did not touch it. With `enable_emergency_pause_control` on, #211 (merged into the batch on 30 Nov) replaces this older form with the new pause screen and refuses its POST; with the switch off, as on staging, the older form is unchanged. The pause follow-ups lane (item 2.8 in Frank's 3 Dec plan, `PLAN-AND-STATUS-2026-12-03.md`, kept outside the repository) takes it on.
   - Settings also shows a "Delivery price review" section (Disabled), and the menu shows "Delivery promises", with every M3–M8 switch off.
5. **UX (new under a currency mismatch):** a withheld Delivery quote leaves the product page with the "Delivery to Accra" heading and no card or message.
6. **UX, M2 behaviour:**
   - A remembered location does not load options until the City is edited.
   - The WoodMart sticky add-to-cart bar carries a second, unsynced selector.
7. **Fixture notes:**
   - Kumasi is covered at ₵50; use Tamale for C4.
   - Accra is ₵30.
   - Express (₵15) is priced per item, so it is cheaper than Standard (₵30 flat) for one item.
   - There is no Pickup-only product and no pickup variation.
   - There is only one pickup location, so C12's location move and C13 need a second one.
8. **The admin account's cart was emptied** (see Deviations). The six original lines cannot be re-added without a delivery choice.
