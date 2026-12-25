# Technical decisions

The choices that shape the code, why they were made, and whether we would make them again. State at 24 December 2026.

This is a guide, not a second authority. Binding decisions are in [DECISION-CONFLICT-REGISTER.md](../product/DECISION-CONFLICT-REGISTER.md), [PRODUCT-CONSTITUTION.md](../product/PRODUCT-CONSTITUTION.md) and [L2-PROMISE-RULES-DESIGN.md](../m3-m8/L2-PROMISE-RULES-DESIGN.md). If this file disagrees with them, they win.

| # | Decision | Why | What it cost | Again? |
| --- | --- | --- | --- | --- |
| 1 | WooCommerce is the only required dependency. Themes and other plugins are optional | The plugin must work in any shop | Each optional plugin needs its own staging check | Yes |
| 2 | Layers: Domain, Application, Infrastructure, Presentation, Integrations | Rules can be tested without WordPress | Many small files. Fakes hid faults at the edges | Yes, with earlier real-shop tests |
| 3 | Rules inherit from site to category to product to variation, resolved in one place | Staff cannot set rules on thousands of products | "Nothing set" had to be kept apart from "off" and "zero" | Yes, from the first day |
| 4 | An order keeps a copy of what the shopper was told | Later price or rule changes must not rewrite old orders | Old readers must survive new fields. See `src/Application/Order` | Yes |
| 5 | New features are behind switches that are off in the code, and staff activate them. See [FeatureFlags.php](../../src/Bootstrap/FeatureFlags.php) | Merged work cannot surprise a shop | 34 switches. "Switched off" was read in two ways: off in the code, or off in this shop | Yes, with an end date for each switch |
| 6 | Numbered, forward-only migrations. See [MigrationRunner.php](../../src/Core/Versioning/MigrationRunner.php) | Safe upgrades | A number at or below the stored one is skipped, so two branches must never pick the same number. The way back is a restored backup | Yes, with one keeper of numbers |
| 7 | A saved, locked delivery quote (October) | Prove the price the shopper saw | About 855 KB of code no shopper uses | **No.** Decision 8 answers the need |
| 8 | If the delivery price changes, show the new price and ask before payment (23 December) | Simple and honest, no expiry rules | An older unpaid order keeps its saved price ([#284](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/284)) | Yes |
| 9 | Never store a page that contains a shopper's place or fee. Dates come by a separate request (#221, [#223](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/223), [#268](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/268)) | A page cache must not show one shopper's data to another | An old stored page can hold an expired security token | Yes |
| 10 | Repeat-safe API writes use a unique database key, not `add_option` (#247) | `add_option` can let two requests through | One more table | Yes |
| 11 | Webhooks are written to an outbox in the same transaction, then sent and signed (#242) | A crash cannot lose or invent an event | Needs a worker and retries | Yes |
| 12 | A pause that cannot be read stops checkout. See `src/Integrations/EmergencyControl` | A pause must be trustworthy | A read fault becomes a refused sale. This caused real checkout faults (#238, [#266](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/266)) | Yes, with a plain message and a log entry (#270) |
| 13 | A separate small line for M2 | Give staff something usable at once | Two lines, every fix made twice, one large merge (#190) | Only with an end date set at the start |
| 14 | One module list that lanes add themselves to (#206) | Lanes stopped editing the same start-up file | Exact counts in tests still collided | Yes |
| 15 | CI pins an exact PHP build | The same result every time | Broke at least three times when the outside archive changed (#141, [#199](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/199), [#229](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/229)) | Yes, from a copy we host |
| 16 | Tests run on MariaDB and MySQL (#241, [#251](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/251)) | Shops use both | Longer CI | Yes, from the first database query |
| 17 | Location data from open sources only, with the source kept per place | It can be published and shared | Slow human checking | Yes |
| 18 | A central delivery service later; platform-built delivery for the December launch | The date was too close for a new service | Two sets of delivery rules for a while | Yes |
| 19 | One index, one lessons file, facts generated from code, and a check in CI (24 December) | Pages went stale without anyone noticing | Each change must also correct its pages | Too early to say |
| 20 | The plugin may arrange payment through WooCommerce orders, and never processes a payment or decides that one succeeded (owner, 5 December) | WooCommerce and the payment provider are the authority | Deposits need linked orders | Yes |
| 21 | Store pickup wherever a product has an active pickup location, whatever its source (owner, 28 October) | Warehouse goods can be collected too | An older rule table had to be corrected | Yes |
| 22 | When Delivery HQ can't tell which company books a delivery charge, it leaves the name out and the customer goes on (24 December). The ERPNext team had proposed to refuse the quote | The price is certain, only the bookkeeping is open | Staff choose the company for such orders. The set-up warns | Too early to say |
| 23 | The administrator decides whether the last delivery completes the order (owner, 5 December). The switch is off by default, and an order without confirmed payment is never completed by it (technical, 24 December) | WooCommerce records a payment when an order becomes Completed, and decision 20 leaves that to people | Staff still complete cash on delivery orders by hand | Yes |
| 24 | A clean start keeps locations and webhook addresses, removes shipments and delivery details but never orders, and runs as one database transaction with a checked copy (24 December). See [CLEAN_START.md](../operations/CLEAN_START.md) | A half-emptied shop is worse than a full one. Each kind of data has a written reason | New data needs a decision, or the tool refuses. No restore button | Too early to say |
| 25 | Free delivery from an amount, an order-by time and a minimum order belong to one Delivery Charge and are stored in the old, unused table `rate_card_rules` (technical, 25 December). The charge that matches decides; a refusal there does not move on to a wider area. Times are compared with the moment the order is placed | No database change. Staff see a price and its rules in one place. A wider area must not quietly offer what the nearer one refused | A free delivery "if paid before 1 pm" is only approximated: a payment that is confirmed later does not change the price | Too early to say |
| 26 | A delivery fee agreed after the order is a second WooCommerce order. The first order and its payment never change, and the plugin never refunds (25 December). See [DELIVERY_FEE_AFTER_ORDER.md](../operations/DELIVERY_FEE_AFTER_ORDER.md) | Adding a fee to a paid order would change what the customer already paid for, and a finished payment is not raised afterwards | Two orders for one sale, linked to each other. Reports count both | Too early to say |

Directions that the owner has confirmed but that are not built are in the [roadmap](ROADMAP_AND_BACKLOG.md#product-directions-the-owner-has-confirmed).

## Choices we rejected

- **Shipping only the tested October commit, packaging `master` with two engines, or rebuilding** (28 October). The first left out accepted corrections, the second could refuse purchases, the third threw away the only tested product. The project extended the one working engine instead, in releases that are useful by themselves.
- **Holding the price for a time.** More states, expiry rules and support questions than the problem deserves.
- **Reviving the promotion and returns stacks as they are.** Nothing in them has been in front of a user. [#227](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/227) and [#228](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/228) start from the need.
- **Copying places from closed map services.** Their terms do not allow it for a public list.
- **Fixing red CI by skipping the check.** Each break was repaired or re-pinned, except a security scan's false alarm on a test password (#251), which the owner approved.
