# Project overview

What this project is, for whom, and where it ends. The binding text is the [product constitution](../product/PRODUCT-CONSTITUTION.md) and the [scope for 1.0](../product/RELEASE-SCOPE.md). State on 24 December 2026.

## The problem

WooCommerce asks for shipping at checkout, offers one price per cart, and does not say when things arrive. The shop needed the opposite: a customer picks **delivery or store pickup on the product page**, sees the price for their own town and a date, and the shop keeps that promise on the order.

## Vision and objectives

**Vision:** an independent delivery and pickup plugin that any WooCommerce shop can use, in any country, with nothing else installed. CETECH is the first customer, not the only one.

| Objective | How we know | State |
| --- | --- | --- |
| Shoppers know price and place before they pay | Same price on product page, cart, checkout and order | **VERIFIED** on test shops |
| Shoppers know the date | Date shown and saved on the order | Built, off by default |
| Staff set rules once, not per product | Site, product and variation rules | **VERIFIED** |
| Orders keep what was promised | A later price change leaves old orders alone | **VERIFIED** in tests |
| Staff can follow each parcel and pickup | Shipment records, statuses, emails | Built, waiting for staff acceptance |
| Other systems can read deliveries | API, events | Built, off, no outside user yet |
| CETECH's shop uses it | Real orders | **Not yet.** Installed on the live shop at the end of December 2026. On 31 December customers could look and choose, and not pay yet |

## Who uses it

| Person | Does |
| --- | --- |
| Shopper | Chooses place, delivery or pickup. Follows the order |
| Shop staff | Prepare and send orders, change statuses, answer Needs Attention |
| Shop manager | Areas, options, charges, pickup places, exceptions |
| Administrator | Switches, permissions, pause, installs |
| Developer or other system | API, events, commands |

## Scope

**In:** choices, areas and places, delivery prices, promised dates, pickup hours and capacity, order records, shipments and statuses, customer emails, bulk tools, API, webhooks, commands, diagnostics.

**Built but not used:** saved price quotes, promotion rules.

**Wanted, not built:** see [ROADMAP_AND_BACKLOG.md](ROADMAP_AND_BACKLOG.md).

**Out, on purpose:**

- Processing payments, tax, product prices, stock and refunds. These stay with WooCommerce.
- Driver apps, GPS, proof by photo or code, live carrier prices and bookings, unless the owner reopens them.
- A second product, *Connected*, that works with a central system. It would be a separate plugin. [Delivery HQ](../../hq/README.md) is the first step of the central side.

**Assumptions:** staff keep areas and charges up to date. There is no real delivery cost data yet, so prices come from the market and not from our own costs. The name will change before the plugin is sold.

## How far along it is

The September audit against 372 requirements counted 82 as done, 164 as partly done and 90 as missing. **HISTORICAL:** much was added in October and December, and nobody has counted again. Do not quote it as a present percentage.

## People

| Role | Who |
| --- | --- |
| Owner, and approver of releases | Frank (`@wbdevworld`), also responsible for core, data, security and releases |
| Shopper screens | Ben (`@Ben-001-sys`) |
| Orders, shipments and WooCommerce | Emmanuel (`@Emmanuel-coder-prog`) |
| Most code, tests and documents | AI agents, working under the owner's rules |

See [OWNERSHIP.md](../../OWNERSHIP.md). **Risk:** no second person regularly reviews.
