# Architecture

How the plugin is built today. Read from the code of `1.0.0-m3.0-dev.7` on 24 December 2026, so statements are **VERIFIED** unless a line says otherwise. Exact lists (switches, tables, routes, events) are in the generated [CODE_REFERENCE.md](../reference/CODE_REFERENCE.md). The product's rules are in the [product constitution](../product/PRODUCT-CONSTITUTION.md). [ARCHITECTURE-PLAN.md](../ARCHITECTURE-PLAN.md) is the original plan from before the first line of code, kept as **HISTORICAL**.

## In one minute

- One WordPress plugin, organised as a modular monolith: one package, clear layers, optional modules.
- WooCommerce stays the authority for products, cart, checkout, payment, tax, orders and refunds. The plugin owns delivery and pickup: choices, areas, prices, dates, shipments.
- The server decides. The browser never sends a price, a date or an eligibility result that the server believes.
- Rules are set once for the site and may be overridden per product and per variation. One resolver answers "what applies here?".
- An order keeps a copy of what the shopper was told. Later changes never rewrite it.
- New features are off until staff switch them on.

## Technology

| Part | Choice | Where it is stated |
| --- | --- | --- |
| Language | PHP 8.3 to 8.5, `strict_types` | [PHP-RUNTIME-POLICY.md](../PHP-RUNTIME-POLICY.md) |
| Host | WordPress 6.5 or later, WooCommerce 8.0 or later (high-performance order storage, classic and block checkout) | plugin header, `readme.txt` |
| Database | MariaDB or MySQL through `$wpdb`, plus a second guarded connection for writes that must be locked | `src/Infrastructure` |
| Background work | Action Scheduler (part of WooCommerce), and one WP-Cron event | [CODE_REFERENCE.md](../reference/CODE_REFERENCE.md#other-stored-data-and-scheduled-work) |
| Browser code | Plain JavaScript and CSS in `assets/`, no build step | `assets/` |
| Runtime packages | None. Composer is used for class loading only | `composer.json` |
| Tests | PHPUnit 10, Vitest with jsdom, Playwright, shell and Python checks on a real WordPress | [TESTING_STRATEGY.md](../engineering/TESTING_STRATEGY.md) |

## The system around it

```mermaid
flowchart LR
  shopper([Shopper]) --> woo
  staff([Shop staff]) --> wp
  subgraph site[One WordPress site]
    wp[WordPress admin] --> de
    woo[WooCommerce<br/>catalogue, cart, checkout, orders, payment] <--> de[Delivery Engine]
    de --> db[(MariaDB or MySQL)]
    de --> as[Action Scheduler]
  end
  geo[CETECH town list or GeoNames] -.->|location packs, when staff ask| de
  de -.->|signed webhooks, when switched on| other[Other systems]
  other -.->|REST API, when switched on| de
  ops([Operator]) -->|WP-CLI| de
```

Dotted lines are off by default. The integrations are described in [INTEGRATIONS.md](INTEGRATIONS.md).

[Delivery HQ](../../hq/README.md), in `hq/`, is a **separate** plugin for a central delivery service. It shares no code or tables with this one and is not deployed anywhere.

[Manual MoMo](../../manual-momo/README.md), in `manual-momo/`, is a **separate** plugin too: a payment method for Mobile Money that staff confirm by hand. It is no part of this plugin's package, so an update of one can't break the other.

## Layers

| Layer | Holds | May depend on |
| --- | --- | --- |
| `src/Domain` | Rules, value objects, enums and repository interfaces. No WordPress | nothing |
| `src/Application` | Use cases: cart, checkout, prices, dates, shipments, bulk jobs, diagnostics | Domain |
| `src/Infrastructure` | Database repositories, WordPress and WooCommerce adapters, webhook sending | Domain, Application |
| `src/Integrations` | Optional or theme-side joints: Blocks, WCFM, emergency control, pickup, promise rules | Application |
| `src/Presentation` | Admin pages, shop screens, emails, REST controllers, commands | Application |
| `src/Core`, `src/Support` | Capabilities, versions, migrations, health, small helpers | nothing above |
| `src/Bootstrap` | Start-up, switches, service container, module list, install and uninstall | everything |

**Limits of this picture.** Some Application classes call WordPress functions directly, so the layers are a strong habit and not a wall. No tool enforces them. `src/Bootstrap/Plugin.php` still wires most services by hand in 2,656 lines.

## Start-up

1. `cetech-woocommerce-delivery-engine.php` sets constants, loads classes and registers activation and deactivation.
2. `Plugin::boot` checks requirements. Without WooCommerce it shows a notice and stops.
3. `BootOptions` loads the switches and version options in one database read. Each stays its own row, because the quote fences, the uninstaller and WP-CLI read them by name. Add an option there when every page needs it. `PageReadReuseWindow` then decides whether this request is only a page view, or one of the few background requests that only show something (`LOOKUPS` in that class). Then each of the plugin's plain queries is asked once (`PageReadReuse`). New code that reads settings, places or prices should use `PageReadReuse::results()` or `row()`, but never for a locked read or a final check. Date rules have a database connection of their own: `PromiseVersionReadService` reads them for customers in one read-only snapshot (`OperationReadSession`), where the same statement is asked once. `RememberedPromiseRuleSource` keeps the checked rules for ten minutes, but asks with one question on every request whether any of them changed, started or ended, and reads them again if so. The date is worked out each time.
4. Pending migrations run, one request at a time, under a database lock. See [DATABASE_DESIGN.md](DATABASE_DESIGN.md).
5. Services are registered in the container, and the action `cetech_de_services_registered` fires.
6. `src/Bootstrap/Module/PluginModules.php` starts the optional modules in a fixed order: currency, promise rules, promised dates, emergency pause, embeds, REST API, events, pickup schedule, delivery status page with WhatsApp messages, order confirmation by WhatsApp, clean start, privacy, search data, delivery fee after the order, rider page, product messages, holidays, parcel labels, returns, emails about refused checkouts, delivery report, translation, commands. A module that throws is recorded by `ModuleFailures` and does not stop the others.

**To add a feature**, add a module to that list. Do not add more to `Plugin.php`.

**Start-up runs on every page a shopper opens.** Work that only the admin or the background queue needs belongs behind `is_admin()` or `ActionSchedulerReadiness::request_can_run_queue()`. CI holds the limit: [page reads](../engineering/TESTING_STRATEGY.md#page-reads).

## Currencies

One rule: **a delivery amount is converted once, from the currency it was typed in to the one the shopper pays in.** `ShopCurrency` is the only place that converts.

- A Delivery Charge in the shopper's currency is used as it is. If there is none, `RateQuoteEngine` converts one from another currency. Fees are rounded to the shop's decimals. Limits, such as "Free delivery from", are rounded up.
- Switchers convert WooCommerce's shipping prices themselves. Where a switcher has a hook to leave a shipping method out, `connect()` uses it for ours. Otherwise `ConvertedShippingRates` hands over the amount in the switcher's base currency and puts the exact price back afterwards. It asks the switcher what it makes of the amount, so its rounding is not taken for a discount by another plugin.
- Orders, shipments and agreed fees keep the currency and amount they were made with. They are printed with `ShopCurrency::price_html()`, never with a bare `wc_price()`, which a switcher may convert again.
- Ask `ShopCurrency::of_cart()` for the shopper's currency, not `get_woocommerce_currency()`.
- A switcher is a class that implements `CurrencySwitcher`. The classes in `src/Integrations/Currency` are built in, and `CurrencyModule` uses the first one it finds. Most extend `StoreCurrencySwitcher`. The filter `cetech_de_currency_switcher` returns another. Without a switcher nothing is converted.
- WPML's multicurrency rounds a second time on `woocommerce_shipping_packages`, on every page, also for rates WooCommerce kept from an earlier one. Its class puts the cost back there too.

## From product page to delivery

```mermaid
sequenceDiagram
  actor S as Shopper
  participant P as Product page
  participant C as Cart
  participant K as Checkout
  participant O as Order
  participant H as Shipment
  S->>P: chooses place and delivery or pickup
  P->>P: server returns allowed options, price, date
  S->>C: adds to cart
  C->>C: choice checked and stored with the line
  C->>K: lines grouped into delivery packages
  K->>K: price and choice calculated again
  alt price or date changed since last shown
    K-->>S: shows old and new price, asks again
  end
  K->>O: order placed, delivery details and date copied
  O->>H: paid, or accepted pay-on-delivery
  H-->>S: status emails and order page
```

| Step | Main classes | What is guaranteed |
| --- | --- | --- |
| Settings that apply | `EffectiveConfigurationResolver` | One answer per product and variation, with its source |
| Choice on the product page | `src/Application/Selector`, `ProductDeliverySelectorRenderer` | Only valid options. No usable option means no add to cart |
| Places the page lists | `ServedPlaces`, `StorefrontGeographyEndpoint` | Only countries, regions and towns in the active Delivery Areas. It shortens lists only; the matcher still decides. Not limited when an area can match anywhere or the areas can't be read |
| Capture in the cart | `CartDeliverySelectionCapture` | The choice is checked on the server and given a fingerprint |
| Grouping | `DeliveryGroupIdentity`, `ShippingPackageBuilder` | Lines with a different offer, place, supplier or origin travel and are priced apart |
| Price | `RateQuoteEngine`, `SelectedOfferShippingRateCalculator` | A WooCommerce shipping rate named `delivery_engine_selected_offer`. No matching rate is refused, never free. `PriceRules` on the matched charge can make it free, change it, raise it by weight or size (`ParcelContents` reads the products) or refuse it; it never moves on to a wider area. With the switch for it on, a place without a rate can be sold with a [fee agreed after the order](../operations/DELIVERY_FEE_AFTER_ORDER.md) |
| Opening the checkout | `ChosenPlacePrefill` | The one place chosen on the product fills the empty address form. An address with a street is never changed |
| Checks at checkout | `CheckoutDeliverySelectionValidator`, `DeliveryPriceConfirmation`, `EmergencyCheckoutHooks` | Choice still valid, price and promised date confirmed, checkout not paused |
| Copy on the order | `OrderDeliverySnapshotPersister`, `PromiseOrderFreeze` | Never rewritten by later settings |
| Shipments | `PaidOrderShipmentSubscriber`, the cash-on-delivery subscriber, `ShipmentService` | One shipment per delivery group, created once. A group whose fee is still to be agreed waits. `DeliveredOrderCompletionSubscriber` can complete the order after the last delivery, when its switch is on |
| Status changes | `src/Application/Shipment` | Allowed moves only, recorded with who and when. The WooCommerce order status is not changed |
| Telling search engines | `ProductDeliveryTerms`, `ProductOfferShippingData` | Only when its switch is on. Price and days per country, taken from the same options and charges as the cart. Not certain means not said |
| Telling others | Emails, REST, event outbox | An event is stored in the same transaction as the change |

## Rules that must survive any change

These come from the constitution and the [governing rules](../DELIVERY-ENGINE-GOVERNING-RULES.md), and the code follows them today.

1. Prices, dates and eligibility are calculated on the server, again at checkout.
2. A missing rate is an error, never a free delivery.
3. A shopper's choice is never replaced silently.
4. "Not set" is different from zero, closed and off.
5. Supplier, origin and internal cost never reach a shopper, an API answer or a public log.
6. An order's delivery copy is not rewritten.
7. A page that can be cached holds nothing personal.
8. Theme and other plugins are optional.

## Parts that exist but serve nobody yet

| Part | State | Evidence |
| --- | --- | --- |
| Saved delivery quote (`DeliveryQuote` folders, tables of versions 9) | Complete, switched off. Superseded by "show the new price". Its economics records, currency conversion and first lifecycle class were removed, because nothing called them. The rest is wired into the order path, so it can't be removed on its own | [decision 7](../knowledge/TECHNICAL_DECISIONS.md) |
| Promotion: the part that reads an old order snapshot and installs two empty tables | The rest of the engine (budgets, eligibility, calculation) was removed. Nothing called it. It is in the Git history up to `1.0.0-m3.0-dev.11` | [#227](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/227) |
| The October engine for return and refund policies | Not in the code. Branches only. Returns themselves are, since `1.0.0-m3.0-dev.20`: `src/{Domain,Application}/Returns`, [decision 41](../knowledge/TECHNICAL_DECISIONS.md) | [#228](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/228) |
| Rows of eight removed switches (WPML, WCML, WoodMart, WCFM, VitePOS, timeline, bulk import, demo data) | Nothing reads them. The saved rows stay, and `RETIRED_FEATURE_FLAG_OPTIONS` in the data inventory lists them | [switch table](../reference/CODE_REFERENCE.md#feature-switches-36) |

## Known weak points

`Plugin.php` is a bottleneck, some admin pages are near 80 KB, and the delivery editor exists separately on four screens. Details and suggested actions are in [KNOWN_ISSUES_AND_TECHNICAL_DEBT.md](../knowledge/KNOWN_ISSUES_AND_TECHNICAL_DEBT.md#technical-debt). Reasons for the main choices are in [TECHNICAL_DECISIONS.md](../knowledge/TECHNICAL_DECISIONS.md).
