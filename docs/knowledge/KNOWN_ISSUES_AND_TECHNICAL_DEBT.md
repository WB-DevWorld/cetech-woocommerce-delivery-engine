# Known issues and technical debt

State at 24 December 2026. Pull requests may have been merged since, so check the link before relying on a row. The live list for the batch is in [RUN-STATE.md](../m3-m8/RUN-STATE.md).

## Faults fixed in dev.7

The faults listed here on 23 December are fixed in the batch and in the `1.0.0-m3.0-dev.7` package: town, address and "was removed" faults ([#281](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/281)), products with no usable delivery setting ([#280](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/280), [#282](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/282)), a changed delivery price ([#278](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/278)) and bulk commands without a named person ([#276](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/276)). Evidence is in [#279](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/279). Older packages still have them.

Paying an older unpaid order after a rate change is fixed by [#284](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/284), which is not in dev.7.

## Open faults and doubts

Rows that say "Repaired" stop an order only on the versions they name.

| Subject | What we know | Certainty |
| --- | --- | --- |
| Goods from abroad, by air or by sea | Up to `dev.55`, and in `dev.54.1`, the product page and the cart offer "International" goods with their price, but the checkout refuses the order when the address is in the shop's own country. Repaired in `dev.56`. **Don't give a product on a live shop air or sea shipping before it runs `dev.56` or newer** | Verified on 31 December 2026 on a throwaway shop with the classic checkout: refused on `dev.54.1`, ordered on `dev.58` |
| Services and downloads | Up to `dev.9`, a product marked *Virtual* can't be bought when shop-wide delivery settings are on. Repaired in `dev.10` | Verified by tests and by orders in a throwaway shop. Virtual variations were tried too. Not tried: online payment |
| Database upgrade from version 3 to 4 | Up to `dev.10`, a failure half way blocks every retry. Repaired after `dev.10`. See [database design](../architecture/DATABASE_DESIGN.md#known-limits) | Verified: reproduced and repaired in a throwaway shop |
| Checkbox "Remove temporary data and permissions when uninstalling" | It does nothing when the background clean-up of location answers is unfinished, or when an update changed the list of stored data since that clean-up last ran. The same change also stops that clean-up itself. Nothing is lost: the data and the permissions stay. "Delete all Delivery Engine data" is not affected | Verified on a throwaway shop on 25 December 2026 |
| Blocks with WoodMart | The plugin's blocks and WooCommerce's block product page were tried with Storefront and Twenty Twenty-Five only | Unknown with WoodMart and on staging |
| Currency fallback | Thirteen places assume GHS or USD when WooCommerce gives no currency. WooCommerce always gives one, so shoppers should never meet it | Found by reading |
| Package contents | Packages up to `dev.10` hold internal folders (`docs/`, `scripts/` and, from `dev.8`, `hq/`). Repaired for the next version. See [builds](../engineering/CI_CD_AND_RELEASE.md#known-problems) | Verified in the script. No ZIP opened |
| Needs Attention in another language | The counted list stores each reason as a finished sentence. Staff who use another language read it in the language it was counted in, until the next count. The repair is to store a code and translate it when shown | Found by reading |
| REST switch text | Staff read "read-only", but the API can also change a status, create shipments and set tracking details | Verified |
| Delivery dates as a range | A date rule with two different numbers of days and "Every day, delivered on a working day" shows customers no date. The preview for staff shows none either, but doesn't say why. Use "Working days" for a range | Verified, 27 December 2026 |

## Known limits

- **Goods that may not fly.** Nothing in the plugin stops a battery, a liquid or a fragile product from getting air shipping. Logistics profiles, suppliers and origins only choose a price. A person must check it. Duty, customs and volume weight aren't calculated.
- **More than one currency.** A delivery fee is converted at the shop's rate beside the currency plugins listed under [Integrations](../architecture/INTEGRATIONS.md) (WOOCS/FOX from `dev.30`, the others from `dev.37`). Aelia's was tried with a stand-in only. With any other one, only charges in the currency WooCommerce reports are offered, System Status warns, and a discount on delivery by a third plugin is lost for shoppers in another currency. A converted fee does not follow the rounding rules of the currency plugin: for a round fee, add a charge in that currency. Up to `dev.22`, WOOCS made the cart convert the fee twice and the order was refused. How it works: [Currencies](../architecture/ARCHITECTURE.md#currencies).
- **WOOCS can mix up shoppers.** With its storage set to "transient" it remembers the currency per internet address, so people behind one address, such as a mobile network, can change each other's currency. Its session storage avoids that. The plugin asks the shopper to confirm when the currency changes during checkout.
- **Delivery details for search engines.** One price and one range of days per country, because Google reads regions only for the United States, Australia and Japan. In Ghana that means "at most" the dearest area. Left out: a product with options until one is named in the page's address, estimates typed as text, shops that tax delivery, countries beyond ten, and countries reached only through "Everywhere else", except the shop's own. A new location pack or a pause of checkout counts after at most an hour, later where a page cache keeps the page.

## Versions not to use

| Version | Reason |
| --- | --- |
| `1.0.0-m3.0-dev.4` | Refuses products with a supplier, origin or logistics profile at classic checkout. dev.2 had it too. Fixed in [#266](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/266) |
| `1.0.0-m3.0-dev.54.1` and older | Fine for goods in the shop's own country. Not for goods that come from abroad by air or by sea: see "Open faults and doubts" |
| `1.0.0-m3.0-dev.5` | A delivery order cannot be completed on desktop block checkout. Fixed in [#270](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/270) |

dev.6 still has the add-to-cart error page fixed in [#272](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/272).

## Not proven yet

Written and passing automated tests, but not confirmed where it counts:

- Staff acceptance of the batch.
- WoodMart, WP Rocket and B2BKing together with the batch. Throwaway shops do not have them. The Paystack plugin and Redis were tried on a throwaway shop, Paystack with simulated answers only. WOOCS/FOX was tried there too, and on staging with `dev.32`.
- A real iPhone. Mobile work was checked in a browser at phone width.
- Delivery emails in a real inbox.
- Delivery details for search engines in Google's Rich Results Test, which needs a public page, and next to an SEO plugin.
- A webhook caused by a real checkout.
- API sign-in with WooCommerce keys on the live shop. It works on staging (26 December 2026, `dev.35`) and on a clean shop, where CI checks it. The steps for a first test are in the [API guide](../api/README.md#first-test-from-another-system).
- An upgrade with a copy of real shop data. The trials used sample data.

## Decisions waiting for the owner

- Which contact number shoppers see, and who pays for a second delivery attempt.

All open decisions are in the [roadmap](ROADMAP_AND_BACKLOG.md#decisions-the-owner-still-has-to-make).

## Technical debt

| Debt | Size | Cost today | Suggested action |
| --- | --- | --- | --- |
| Saved-quote engine that no shopper uses | About 855 KB in code that names it | Every reader and every CI run pays for it. Promise code refers to it, so it cannot simply be deleted | Links mapped on 25 December 2026. It sits in the start-up in `Plugin.php`, in the checkout pause check and in the order snapshot writer, and most of the WordPress CI job is built on it. Keep `PromiseQuotePlacementActivation` (the promised dates read its stored rules), the readers of old orders and all tables. The owner decided on 25 December 2026: it stays switched off until go-live, and the rest is removed after it, together with that part of the CI job |
| Rest of the promotion code: a snapshot reader and the two tables of database version 12 | About 1,000 lines | Small. The engine itself was removed | Goes with the saved-quote code. A new start is [#227](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/227) |
| `src/Bootstrap/Plugin.php` | 2,656 lines | Most conflicts and the hardest file to review | Move groups into modules as in [#206](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/206) |
| Adding to the cart, the address step and placing an order still read the delivery settings again for every check of a cart line | Not counted on their own; the checkout page asked up to 30 times before | A little server time per step. Page views read them once | Leave it: a pause and a changed price must be noticed there at once ([decision 36](TECHNICAL_DECISIONS.md)) |
| Large admin pages (setup, bulk tools, health check) | Nearly 80 KB each | Slow to change safely | Split when next changed |
| Lines over 400 characters | 396 lines in 135 files | Unreadable changes | Reformat a file when it is next changed |
| Old findings of the static check | [The list](../../scripts/phpstan/baseline.neon) | Unused methods and conditions that never change hide real faults | Correct a file's findings when it is next changed, then [make the list shorter](../engineering/TESTING_STRATEGY.md#static-check-phpstan) |
| 29 feature switches (eight without a function were removed) | | Many combinations are never tested together | Remove each switch once its feature is accepted |
| Exact totals in tests, such as `DataLifecycleRegistryTest` | | Parallel work collides | Check for required items instead |
| Two lines of code (M2 and batch) | | Every fix made twice | Retire M2 after go-live |
| WordPress CI job of 30 to 57 minutes | One job, 90-minute limit | Slow merges. A new push cancels the older run | It cannot simply be split: each proof checks the receipts of the ones before it. [#251](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/251) already skips it for documents |
| 297 files in `docs/`, about 485,000 words | About 200 old stage records at the top | Nobody can read it, and old files look current | Move old records to an archive folder |
| Pinned PHP from an outside archive | | Broke CI at least three times | Host a copy |
| One person approves and most commits come from one account | | `master` needs a second reviewer, and an older rule on it asks for checks that no longer exist, so each merge needs the owner ([RUN-STATE](../m3-m8/RUN-STATE.md#the-next-pull-request-into-master)) | Remove the older rule. Name a standing second reviewer |

## Open pull requests and issues

The batch reached `master` on 24 December 2026 with [#287](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/287). #191, #203, #224 and #249 closed with it.

Seven issues: [#50](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/50), [#225](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/225), [#226](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/226), [#227](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/227), [#228](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/228) and [#273](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/273) (lessons and page checks from a sister project, worth using at acceptance) and [#285](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/285) (delivery questions for the CETECH shop).
