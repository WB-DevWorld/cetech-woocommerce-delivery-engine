# Known issues and technical debt

State at 23 December 2026, 23:50 UTC. Pull requests may have been merged since, so check the link before relying on a row. The live list for the batch is in [RUN-STATE.md](../m3-m8/RUN-STATE.md).

## Faults with a fix that is not merged

| Fault | Who is affected | Fix |
| --- | --- | --- |
| A typed town that was not clicked is treated as a different place, and classic checkout can clear name, phone and email | Shoppers | [#281](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/281) |
| The block cart says "was removed" when a delivery was only changed | Shoppers | [#281](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/281) |
| The block cart editor needs codes such as `GH`. A country name gives no price | Shoppers | [#281](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/281) |
| A product whose delivery settings became unusable no longer falls back to the shop's own flat rate, as it did in M2.8 | Shoppers and staff | Refused earlier with a message in [#280](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/280), rest in [#282](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/282) |
| A changed delivery price is not confirmed before payment | Shoppers | [#278](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/278) |
| Bulk commands on the server need no named person or confirmation | Staff with server access | [#276](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/276) |

Evidence for the first four is in [#279](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/279).

## Versions not to use

| Version | Reason |
| --- | --- |
| `1.0.0-m3.0-dev.4` | Refuses products with a supplier, origin or logistics profile at classic checkout. dev.2 and `master` have it too. Fixed in [#266](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/266) |
| `1.0.0-m3.0-dev.5` | A delivery order cannot be completed on desktop block checkout. Fixed in [#270](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/270) |

dev.6 still has the add-to-cart error page fixed in [#272](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/272).

## Not proven yet

Written and passing automated tests, but not confirmed where it counts:

- Staff acceptance of the batch.
- WoodMart, WP Rocket, Redis, WOOCS, B2BKing and Paystack together with the batch. Throwaway shops do not have them.
- A real iPhone. Mobile work was checked in a browser at phone width.
- Delivery emails in a real inbox.
- A webhook caused by a real checkout.
- API sign-in with WooCommerce keys from an outside system.
- An upgrade with a copy of real shop data. The trials used sample data.

## Decisions waiting for the owner

- Whether an older unpaid order keeps its delivery price after a rate change (#278). Recommended: it does.
- Which contact number shoppers see, and who pays for a second delivery attempt.
- Whether an order becomes Completed when delivered. We found no recorded answer.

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
| Two lines of code (M2 and batch) | | Every fix made twice | Retire M2 after go-live |
| WordPress CI job of about an hour | One job, 60-minute limit | Slow merges. A new push cancels the older run | Split it. [#251](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/251) already skips it for documents |
| 297 files in `docs/`, about 485,000 words | About 200 old stage records at the top | Nobody can read it, and old files look current | Move old records to an archive folder |
| `AI-HANDOFF.md` and the `docs/workstreams` status files | Last true in September and October | They send new readers to finished tasks | Mark as history |
| `readme.txt` | Describes a 0.1.0 skeleton and tested versions that are out of date | Wrong for anyone installing | Rewrite before go-live |
| Pinned PHP from an outside archive | | Broke CI at least three times | Host a copy |
| One person approves and most commits come from one account | | `master` needs a second reviewer, so [#224](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/224) and [#249](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/249) wait | Name a second reviewer |

## Open pull requests and issues

Nine pull requests: [#191](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/191) and [#203](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/203) (their content is already in the batch, so they can probably be closed), [#224](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/224) and [#249](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/249) (wait for a reviewer), [#276](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/276), [#278](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/278), [#279](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/279), [#281](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/281) and [#282](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/282).

Six issues: [#50](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/50), [#225](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/225), [#226](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/226), [#227](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/227), [#228](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/228) and [#273](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/273) (lessons and page checks from a sister project, worth using at acceptance).
