# Project history

What was done, why, how, what went wrong and where it stands. State at 23 December 2026, 23:50 UTC. See [README.md](README.md) for sources and limits.

## In short

- The plugin adds delivery and pickup choices, delivery prices, delivery areas, shipments and tracking to WooCommerce.
- Three lines of code exist. **`master`** holds the released candidates and the October work. **`fix/m2-2026-10`** is the small line that people accepted (tagged up to `v1.0.0-m2.5`). **`batch/m3-m8-2026-11`** holds everything newer and is what is planned to go live.
- The live shop does not run the plugin. Going live is planned for January 2027, from the batch.

| Fact (23 December) | Number |
| --- | --- |
| Commits reachable from the batch / master / M2 line | 948 / 674 / 544 |
| Commits per month, July to December | 42, 136, 154, 318, 77, 221 |
| Pull requests: merged / open / closed without merging | 185 / 9 / 30 |
| Issues: total / open | 58 / 6 |
| PHP files in `src` on the batch, and lines | 1,118 and about 150,000 |
| Database versions | M2 is 6, batch is 14 |

Work came in bursts: 30 pull requests merged on 29 October and 24 on 22 December, none from 10 to 27 October and none from 30 November to 20 December.

## Phase 1: first version (5 July to 1 September)

| | |
| --- | --- |
| **What** | A core skeleton, delivery options, areas and rates, product selection, checkout checks and order records, all on 5 and 6 July. Then, from 10 August, rule inheritance (site, category, product, variation), shipments and tracking, bulk tools, and block checkout support. Release candidates rc.2 to rc.9. |
| **Why** | WooCommerce's own shipping is chosen at checkout. The owner needed the delivery choice on the product page, with area prices and pickup. |
| **How** | Numbered stages, each closed by a document and a package tested on a site. A gap analysis on 10 August found that rules did not inherit at all, and that set the order of the next stages. |
| **Files** | `src/Domain`, `src/Application`, `src/Infrastructure`, `database/`, [ARCHITECTURE-PLAN.md](../ARCHITECTURE-PLAN.md) |
| **Challenges** | Several QA packages were needed per stage because faults showed only on a real shop. The rc.7 audit found that fulfilment lost facts between cart, order and shipment. |
| **Outcome** | rc.9 on 1 September. |
| **Incomplete** | About 200 stage documents were left at the top of `docs/`, and most are now history. |
| **Could improve** | Work was committed straight to `master` with no pull requests, and some was never pushed (see phase 2). |

See [POST-RC7-FULFILMENT-CORRECTNESS-AUDIT.md](../POST-RC7-FULFILMENT-CORRECTNESS-AUDIT.md) and [POST-RC-ARCHITECTURE-GAP-ANALYSIS.md](../POST-RC-ARCHITECTURE-GAP-ANALYSIS.md).

## Phase 2: team rules and recovery (15 to 16 September)

| | |
| --- | --- |
| **What** | Ownership for three people, CI, pull request and release rules (#1). Recovery of work that existed on only one computer (#2, [#9](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/9), [#10](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/10)). rc.10 (#16), rc.11 with prices on the product page (#19, [#21](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/21)). |
| **Why** | More than one person was going to work on the code, and unpublished branches and worktrees held real work. |
| **How** | Every local branch, worktree and unreachable commit was listed, pinned and compared before anything was merged. |
| **Files** | [AGENTS.md](../../AGENTS.md), [OWNERSHIP.md](../../OWNERSHIP.md), [docs/team](../team/COLLABORATION.md), [recovery report](../recovery/POST-RC9-LOCAL-RECOVERY-REPORT.md) |
| **Outcome** | One shared history. The rules are still in force. |
| **Could improve** | The rules assumed three people editing at once. Most later commits came from one account, so some of the ceremony protected against a situation that rarely happened (conclusion). |

## Phase 3: real places and product plan (17 to 22 September)

| | |
| --- | --- |
| **What** | Areas built from real countries, regions and towns, with location packs (#24, about 29,750 added lines, 16 development builds). rc.12 (#27). A register of 372 requirements and the product constitution (#25). Minimum PHP raised from 8.1 to 8.3 (#37). |
| **Why** | Typed area names never matched what shoppers typed. |
| **Challenges** | One large change was followed by a run of faults: mixed-destination carts flattened to one address (#30), the Ghana import stopping half way (#34), political records overwriting country names (#36), saved regions hiding the town field (#40), and three screens showing three different counts (#43). |
| **How resolved** | Each fault got its own issue and pull request within two days. |
| **Outcome** | All merged by 22 September. An audit against the register counted 82 requirements done, 164 partly done and 90 missing. |
| **Could improve** | Split it: data first, then admin, then shopper screens. |

## Phase 4: contracts, quotes and promises (5 to 10 October)

| | |
| --- | --- |
| **What** | Corrections to admin rights and migrations (#55). Seven shared contracts (#57 to [#80](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/80)): repeat-safe operations, explanations, rule lifecycle, data lifecycle, emergency control. A saved delivery quote (#82 to [#96](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/96)). Service promises, meaning dates (#98 to [#112](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/112)). |
| **Why** | The register asked for prices and dates that can be proved later. |
| **How** | Design document, owner approval, implementation, review document, for each piece. |
| **Challenges** | A PHP 8.5.11 crash with the JIT compiler on (#54). The proofs grew larger than the features. |
| **Outcome** | Merged, switched off. The promise work became the base of today's delivery dates. The saved quote (about 855 KB of code) is not used by any shopper: in December the owner chose to show a changed price before payment instead of holding prices. |
| **Could improve** | Ask the owner the business question (hold prices or show the change?) before building the machinery. |

## Phase 5: promotions and returns (21 to 27 October)

| | |
| --- | --- |
| **What** | Discounts on delivery with budgets (#115 to [#132](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/132)), then return and refund policies (#133 to [#138](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/138)). |
| **How** | 24 pull requests, each on top of the previous one. The last, [#138](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/138), added about 27,500 lines. |
| **Challenges** | None could be merged alone, and none was ever seen by a shopper or staff member. |
| **Outcome** | [#115](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/115) was merged, and the content of [#116](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/116) to [#123](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/123) came in through [#139](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/139). The rest was closed unmerged on 20 December. The branches are kept, and the subjects live on as [#227](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/227) and [#228](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/228). |
| **Could improve** | One small discount, used by one shop, before the engine behind it. |

## Phase 6: M2, the version people accepted (28 to 30 October, then November)

| | |
| --- | --- |
| **What** | About 50 pull requests in three days on a separate line (#140 to [#189](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/189)), versions m2.1 to m2.4. |
| **Why** | The owner needed something staff could use, and `master` had moved into engines that were switched off. |
| **How** | An [acceptance list](../../scripts/qualification/m2/acceptance-cases.md) of shopper and staff cases. Install on training, run the list, fix, reinstall. |
| **Challenges** | The base was older than `master`, so the two lines had drifted by 153 and 99 commits and 47 shared files. |
| **Outcome** | Accepted by the owner and management on 30 October and tagged `v1.0.0-m2.4`. Merged back into `master` in [#190](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/190) with ten conflicts. |
| **After release** | Every admin page took 11 to 17 seconds on the full catalogue because a menu badge checked every product (#192, m2.5). A catalogue download failed at about 3,760 products although it had passed with 262 rows (#196, m2.6). |
| **Could improve** | Test with a catalogue the size of the real one before acceptance. |

This was the most productive period of the project. [M2-REUNIFICATION-ASSESSMENT-2026-10-30.md](../M2-REUNIFICATION-ASSESSMENT-2026-10-30.md) has the merge detail.

## Phase 7: the M3 to M8 batch (28 November to 6 December)

| | |
| --- | --- |
| **What** | Promised dates (#207, [#208](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/208), [#214](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/214)), staff rules for dates (#215, [#219](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/219)), REST API (#209), blocks and shortcodes (#210), emergency pause (#211). All behind switches that are off. |
| **How** | Parallel lanes, each adding itself through one module list (#206), so lanes did not edit the same start-up file. |
| **Challenges** | Usage limits, a lost connection and a permission block stopped the work. The stop on 30 November was not written down. Only 7.49 of the 72 authorised hours were counted. |
| **Outcome** | Finished pull requests waited until 20 December. |
| **Could improve** | Merge each finished piece at once. Write down every stop when it happens. |

See [LANE-PLAN.md](../m3-m8/LANE-PLAN.md) and [TIME-LEDGER.md](../m3-m8/TIME-LEDGER.md).

## Phase 8: replan, stabilise, fill the gaps (20 to 23 December)

On 20 December the owner withdrew the old scope, and work restarted in parallel conversations with one coordinator. Each row is one piece of work.

| Task | Why, and what changed | What went wrong and how it was solved | State on 23 December |
| --- | --- | --- | --- |
| Merge the waiting work | Finished pull requests from November | The local list was wrong: 13 were open, not 14, and only 5 were green. One test helper stopped at 1,000 source files while the code had passed that (#231) | Merged |
| Remove dead work | 17 pull requests and 2 issues nobody would finish | None. Subjects moved to [#225](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/225) to [#228](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/228), branches kept | Done |
| Date revisions refused | [#214](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/214) | The plugin's own SQL guard refused `GREATEST()`. The unit test used a fake database, so it passed | Merged |
| M2 line database faults | [#233](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/233), copied to the batch in [#248](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/248) | The check before deleting a rate looked in the wrong table and always found nothing. Nested transactions saved the outer one early | Merged as m2.7, not installed |
| Checkout on other databases | [#234](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/234), [#238](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/238), [#241](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/241), [#251](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/251) | A setting removed in MySQL 8, plugins that replace the database class, and a lock taken on every read | Merged. CI now runs MariaDB 11.4 and 11.8, and MySQL 8.4 |
| Cash on delivery | [#237](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/237), [#253](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/253) | Only WooCommerce's own method was recognised | Merged. Staging retest open |
| Bulk import | [#243](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/243), [#244](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/244), [#255](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/255), [#256](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/256) | Undo said it had worked and changed nothing. Replace kept only the last rule. One CSV loaded 22 of 65 rows | Merged on both lines |
| Command line | [#240](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/240), [#250](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/250), [#254](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/254), [#261](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/261) | One package check ran into its 12-second limit; a rerun passed | Merged. [#276](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/276) (named person and confirmation) open |
| API writes | [#247](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/247) | WordPress `add_option` is not safe against simultaneous requests. Replaced by a unique key in the database, then tested with 240 racing requests on 40 keys | Merged |
| Signed webhooks | [#242](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/242) | None recorded that changed the design | Merged, off. Never fired by a real checkout |
| Pickup hours and capacity | [#258](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/258), [#267](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/267), [#269](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/269) | Pickup was refused when the Delivery method was only in the shop's own zone | Merged. Ten shoppers racing for four places gave four orders |
| Delivery statuses and emails | [#260](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/260), [#263](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/263), [#265](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/265), [#274](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/274) | An older version cannot read a list that contains the new statuses | Merged. No real inbox checked |
| Supplier or origin products refused at checkout | [#266](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/266) | Every CI run missed it. A throwaway shop found it. The green fix then waited seven hours because nothing was set to notice it | Merged |
| Cached pages | [#268](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/268) | A stored page could show one shopper's place and fee to another | Merged |
| Block checkout address step | [#270](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/270) | On desktop, the step was placed in a hidden copy of the order summary | Merged |
| Add to cart without choosing options | [#272](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/272) | A strict `int` type on a WooCommerce hook that sometimes passes an empty string gave an error page | Merged |
| Mobile screens and cart faults | [#277](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/277), [#280](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/280), [#281](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/281) | See the regression row | First two merged, [#281](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/281) open |
| Changed price at checkout | [#278](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/278) | Needed a decision first: show the new price, no hold | Open |
| Regression on WordPress 7.2 and WooCommerce 11.4.1 | [#279](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/279) | Eight faults. Late retest: three fixed, one mostly fixed, one fixed in [#277](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/277), three waiting for [#281](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/281) | Open |
| Development packages | dev.3 to dev.6, records in [RUN-STATE.md](../m3-m8/RUN-STATE.md) | dev.3 was replaced before use. dev.4 and dev.5 must not be used | dev.6 installed on staging after a checked backup. dev.7 not built |

### Related work outside this plugin

- **Open location database** ([cetech-open-places](https://github.com/WB-DevWorld/cetech-open-places)): 160,037 places in seven countries from open sources. Places confirmed by staff and places approved by the owner are separate states. Most Ghana entries are still drafts.
- **The 26 December launch** uses Medusa and another storefront, **not** this plugin. For it, this project helped with delivery choices and a manual mobile money payment method. A go or no-go decision is due on 24 December. It is in progress, and nothing here says it has launched.
- **A central delivery service** for all shops was chosen as the long-term direction and has no start date.
