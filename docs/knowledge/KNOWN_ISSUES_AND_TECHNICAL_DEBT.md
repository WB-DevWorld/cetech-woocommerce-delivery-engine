# Known issues and technical debt

State at 24 December 2026. Pull requests may have been merged since, so check the link before relying on a row. The live list for the batch is in [RUN-STATE.md](../m3-m8/RUN-STATE.md).

## Faults fixed in dev.7

The faults listed here on 23 December are fixed in the batch and in the `1.0.0-m3.0-dev.7` package: town, address and "was removed" faults ([#281](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/281)), products with no usable delivery setting ([#280](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/280), [#282](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/282)), a changed delivery price ([#278](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/278)) and bulk commands without a named person ([#276](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/276)). Evidence is in [#279](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/279). Older packages still have them.

Paying an older unpaid order after a rate change is fixed by [#284](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/284), which is not in dev.7.

## Open faults and doubts

Only the first of these is known to stop an order on the current version.

| Subject | What we know | Certainty |
| --- | --- | --- |
| Services and downloads | Up to `dev.9`, a product marked *Virtual* can't be bought when shop-wide delivery settings are on. Repaired in `dev.10` | Verified by tests and by orders in a throwaway shop. Virtual variations were tried too. Not tried: online payment |
| Database upgrade from version 3 to 4 | If migration 4 fails half way, the check of migration 3 blocks every retry. See [database design](../architecture/DATABASE_DESIGN.md#known-limits) | Found by reading. Not reproduced |
| Block add to cart | The choice travels through global variables that are overwritten and never cleared (`BlocksAddToCartBridge.php`) | Found by reading. No mix-up seen |
| Currency fallback | Thirteen places assume GHS or USD when WooCommerce gives no currency. WooCommerce always gives one, so shoppers should never meet it | Found by reading |
| Late shipment | When staff set a paid order to Completed before a shipment exists, a delivery shipment may start as "awaiting fulfilment" | Found by reading. Not tested |
| WooCommerce's order API | May return the plugin's hidden order fields. See [security gaps](../operations/SECURITY_AND_PRIVACY.md#gaps) | Unknown. One read on staging settles it |
| Package contents | `hq/` is not on the build script's exclusion list. See [builds](../engineering/CI_CD_AND_RELEASE.md#known-problems) | Verified in the script. No ZIP checked |
| REST switch text | Staff read "read-only", but the API can also change a status, create shipments and set tracking details | Verified |

## Known limits

- **More than one currency.** Delivery rates are read in the order's currency and never converted. A shop that switches currency needs rates in each one. This has not been tested with a currency-switching plugin.

## Versions not to use

| Version | Reason |
| --- | --- |
| `1.0.0-m3.0-dev.4` | Refuses products with a supplier, origin or logistics profile at classic checkout. dev.2 had it too. Fixed in [#266](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/266) |
| `1.0.0-m3.0-dev.5` | A delivery order cannot be completed on desktop block checkout. Fixed in [#270](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/270) |

dev.6 still has the add-to-cart error page fixed in [#272](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/272).

## Not proven yet

Written and passing automated tests, but not confirmed where it counts:

- Staff acceptance of the batch.
- WoodMart, WP Rocket, Redis, WOOCS, B2BKing and Paystack together with the batch. Throwaway shops do not have them.
- A real iPhone. Mobile work was checked in a browser at phone width.
- Delivery emails in a real inbox.
- A webhook caused by a real checkout.
- API sign-in with WooCommerce keys on staging or the live shop, with their other plugins. It works on a clean shop, and CI checks it there. The steps for the first test are in the [API guide](../api/README.md#first-test-from-another-system).
- An upgrade with a copy of real shop data. The trials used sample data.

## Decisions waiting for the owner

- Which contact number shoppers see, and who pays for a second delivery attempt.
- Whether an order becomes Completed when delivered **is** answered: the administrator decides (5 December 2026). The setting is not built.

All open decisions are in the [roadmap](ROADMAP_AND_BACKLOG.md#decisions-the-owner-still-has-to-make).

## Technical debt

| Debt | Size | Cost today | Suggested action |
| --- | --- | --- | --- |
| Saved-quote engine that no shopper uses | About 855 KB in code that names it | Every reader and every CI run pays for it. Promise code refers to it, so it cannot simply be deleted | Map the links, then remove or archive after go-live |
| Promotion code without a product behind it | About 94 KB | Same | Decide with [#227](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/227) |
| `src/Bootstrap/Plugin.php` | 2,656 lines | Most conflicts and the hardest file to review | Move groups into modules as in [#206](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/206) |
| Large admin pages (setup, bulk tools, health check) | Nearly 80 KB each | Slow to change safely | Split when next changed |
| Lines over 400 characters | 396 lines in 135 files | Unreadable changes | Reformat a file when it is next changed |
| 31 feature switches | | Many combinations are never tested together | Remove each switch once its feature is accepted |
| Exact totals in tests, such as `DataLifecycleRegistryTest` | | Parallel work collides | Check for required items instead |
| Database tests COR-004 to COR-007 run in no CI job | Four classes | Repairs are not proven again after a change | Add their groups to the real-database job |
| Two lines of code (M2 and batch) | | Every fix made twice | Retire M2 after go-live |
| WordPress CI job of 30 to 57 minutes | One job, 90-minute limit | Slow merges. A new push cancels the older run | It cannot simply be split: each proof checks the receipts of the ones before it. [#251](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/251) already skips it for documents |
| 297 files in `docs/`, about 485,000 words | About 200 old stage records at the top | Nobody can read it, and old files look current | Move old records to an archive folder |
| Pinned PHP from an outside archive | | Broke CI at least three times | Host a copy |
| One person approves and most commits come from one account | | `master` needs a second reviewer, and an older rule on it asks for checks that no longer exist, so each merge needs the owner ([RUN-STATE](../m3-m8/RUN-STATE.md#the-next-pull-request-into-master)) | Remove the older rule. Name a standing second reviewer |

## Open pull requests and issues

The batch reached `master` on 24 December 2026 with [#287](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/287). #191, #203, #224 and #249 closed with it.

Seven issues: [#50](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/50), [#225](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/225), [#226](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/226), [#227](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/227), [#228](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/228) and [#273](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/273) (lessons and page checks from a sister project, worth using at acceptance) and [#285](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/285) (delivery questions for the CETECH shop).
