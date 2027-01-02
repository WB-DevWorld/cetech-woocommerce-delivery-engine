# Roadmap and backlog

What comes next, what is wanted, and what was decided about it. **This list authorises nothing.** Work that may start is in [CURRENT-WORK.md](../../CURRENT-WORK.md) and in the owner's latest words. State on 24 December 2026.

## The road to going live

| Step | State |
| --- | --- |
| 1. dev.7 on staging | Done, 24 December |
| 2. Batch into `master` (pull request [#287](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/287)) | Done on 24 December 2026 |
| 3. Test orders on staging by staff | Not started. Needs a staff login |
| 4. The [staging checklist](../m3-m8/RUN-STATE.md#checks-to-include-in-the-staging-test), with the real theme, cache and payment plugins | Not started |
| 5. Upgrade and restore with a copy of real data | Not done |
| 6. Release candidate: tag, ZIP, checksum | After 2 to 5 |
| 7. Live shop | Planned for January 2027. Needs its own written approval |

[RECOMMENDATIONS.md](RECOMMENDATIONS.md) has the same period as advice, with reasons.

The launch on 26 December 2026 is another shop on another platform. Its status is in the [launch status file](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/blob/status/launch-2026-12-26/LAUNCH-STATUS.md).

## Product directions the owner has confirmed

From talks on 4 and 5 December 2026. The build order made then was withdrawn on 20 December, but the directions were not taken back. "Agreed" means that the owner said so. "Proposed" parts still need a yes.

| Direction | Agreed | Still only proposed | Built |
| --- | --- | --- | --- |
| Everything a seller needs works with WordPress, WooCommerce and this plugin alone | Yes | | Yes |
| Anything optional is a setting with a safe default | Yes | | Yes |
| The plugin may arrange payment through WooCommerce orders. It never processes a payment or decides that one succeeded | Yes | | Nothing breaks it today |
| Admin decides which payment methods count as pay on delivery | Yes | Limits per area, option or value | The list: yes ([#253](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/253)). Limits: no |
| Order data names the delivery area and town | Yes | | Yes |
| Admin controls towns: own spellings, served towns, requests from shoppers | Yes | | No |
| Admin chooses the countries served | Yes | | No |
| Price by weight and size before 1.0 | Yes | CETECH's own prices, and real product weights | Built in `dev.26`: steps by weight and by longest side. Blank until staff fill them in |
| "Delivery arranged after the order", for places that cannot be priced ahead. If the customer refuses the fee, the order becomes a pickup, or is cancelled and refunded | Yes. On 25 December: a customer who refuses can collect, or the shop contacts them. No refund is promised | | Built, behind a switch: [how it works](../operations/DELIVERY_FEE_AFTER_ORDER.md). To do: try it on staging with the real payment provider. Refunds stay a step for staff |
| Deposits and later delivery fees, through linked orders | The need | The way to build it | No |
| Staff confirm manual payments in WordPress | Yes | A second person | Yes, as the separate plugin [Manual MoMo](../../manual-momo/README.md), on the new staging shop since 26 December |
| Admin decides whether the last delivery completes the order | Yes | Off by default | Yes: the setting "Delivered completes the order", off by default |
| A code to prove handover | The idea | How it is checked | No |
| WhatsApp beside email, with consent set per country | Yes | How it is built | Built, off and never used: it needs a [WhatsApp Business account](../operations/WHATSAPP_MESSAGES.md). Consent is per order, the same in every country |
| Customers send their order confirmation to the shop on WhatsApp | Yes | | Built, off: [guide](../operations/WHATSAPP_ORDER_CONFIRMATION.md) |
| Origin of imported goods hidden from customers by default | Yes | | Origin is private: yes. Import milestones: no |
| Ready-made defaults and a guided setup that can be opened again | Yes | A tour | The Setup Guide: yes |
| Cater for sellers who ship straight from a supplier | Yes | The features | Partly: suppliers and origins |
| The test site acts like the live one but never contacts real customers | Yes | Removing personal data from it | Staging blocks email |
| Separate charges per currency | Unclear | Four ways of working | A charge in the shopper's currency wins; otherwise it is converted at the shop's rate (`dev.30`) |
| Location packs that do not depend on one server | Unclear | Signed, ready-made packs | No |

## Backlog

| Subject | What is wanted | Tracked in |
| --- | --- | --- |
| Business-day previews, phone workflow for staff. The date calculation itself was repaired in `dev.15` | Replan | [#226](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/226) |
| Promotions | Start with one discount in one shop | [#227](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/227) |
| Returns: more than the first version | One shop-wide policy and the records are built (`dev.20`, behind a switch), with lists of reasons and ways back that an administrator edits (`dev.24`). Not built: emails about a return, a customer asking for one online, rules for single products, returns in the API and webhooks. First see how staff use it | [#228](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/228) |
| Tester guide for the new scope | The [first guide](../testing/README.md) covers delivery and pickup orders. Promised dates, checkout pause, imports and setting up pickup hours still need one | [#225](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/225) |
| Clean start for an administrator that keeps location packs | Built, behind a switch: [CLEAN_START.md](../operations/CLEAN_START.md). To do: try it on staging, with the owner's yes | [#50](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/50) |
| Ease-of-use lessons from a sister project | Use at acceptance | [#273](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/273) |
| Pricing methods | First plus additional, volume weight, per vehicle, distance, surcharges, size limits. Save the inputs of each price on the order | no issue |
| Geography | One list of served countries, staff spellings that survive a new import, demand from towns not served, postcode ranges, one minimum order for a whole area (each Delivery Charge can have its own) | no issue |
| Languages | A French speaker reads the machine-made French, first what customers see. Later: other languages and right-to-left layout. See [translations](../engineering/DEVELOPMENT_GUIDE.md#translations) | no issue |
| Marketplaces | One shared joint, then WCFM, Dokan and others. Sellers never get the plugin's own rights | no issue |
| Central delivery service | A test server, answers from the other teams | [hq/README.md](../../hq/README.md) |
| Delivery, import duty and customs fee for each product and country | One list from ERPNext for both of FLAIROC's shops. Proposed only: [the idea and what Medusa lacks](../architecture/INTEGRATIONS.md#flairocs-nextjs-shop-on-medusa) | [CETECH-ERPNext 352](https://github.com/WB-DevWorld/CETECH-ERPNext/issues/352) |
| Open place list in the plugin | Connect [cetech-open-places](https://github.com/WB-DevWorld/cetech-open-places) as a location source | no issue |
| Cash on delivery for a parcel that goes to a station | The rider's page still says to collect the cash, though the customer is not at the station (`dev.52`). The shop opens without cash on delivery (the owner, 26 December), so this doesn't come up at launch. **Settle it before cash on delivery is ever switched on:** should checkout offer it for a station at all? | no issue |

The full list of wishes is the [requirement register](../product/CAPABILITY-REGISTRY.md). It is a list to choose from, not a list to build ([lesson 14](../../LESSONS_LEARNED.md#14-put-something-in-front-of-people-before-building-the-engine)).

## Technical work

| Priority | Work | Why |
| --- | --- | --- |
| Before live | Set the keep time to 5 years and 3 months (chosen by the owner on 25 December), and tick WooCommerce's setting for orders | [How it works](../operations/SECURITY_AND_PRIVACY.md#erase-export-and-keep-times) |
| Before live | Have a French speaker check the texts customers see, or leave the French files out of the package | The translation is machine-made. [State](../m3-m8/RUN-STATE.md) |
| Soon after | Remove the saved-quote (price hold) code. The owner decided this on 25 December 2026. Until go-live it stays switched off | [What depends on it](KNOWN_ISSUES_AND_TECHNICAL_DEBT.md#technical-debt) |
| Soon after | Attach the text filter of `CartFulfilmentPackagePresentation` (`gettext`) only while WooCommerce draws the delivery choices, and take it off right after. Today it runs for every text of every page | About 55,000 calls and 0.05 seconds on one checkout page, measured by the AccessLobby team on 27 December 2026. Our own measurement is still to be made |
| Soon after | Retire the M2 line, host pinned tools, archive other unused code | [Recommendations](RECOMMENDATIONS.md) |
| Later | Split `Plugin.php` and large admin pages, one editor for all four screens, code style checks | [Technical debt](KNOWN_ISSUES_AND_TECHNICAL_DEBT.md#technical-debt) |

## Decisions the owner still has to make

1. Who reviews regularly as the second person. A second account approved #287 on 24 December. Every merge into `master` needs such a review.
2. Which contact number shoppers see, and who pays for a second delivery attempt.
3. Whether a customer who refuses a later delivery fee chooses between pickup and cancelling, or the shop does.
4. How much data loss and downtime is acceptable.
5. Who may pause checkout without asking.
6. Turning on Dependabot alerts, a setting only an administrator can change ([how](../engineering/DEVELOPMENT_GUIDE.md#dependencies)).
7. When tax falls due on prepaid, pay-on-delivery and deposit orders. This needs an accountant.
