# Sources and reviews

Where the knowledge base gets its facts, how far each review read, and the review log. **To find a page, use the [project knowledge index](../../PROJECT_KNOWLEDGE_INDEX.md).** The files in this folder explain the project and its past. They are not the live status. For that, read [RUN-STATE.md](../m3-m8/RUN-STATE.md) (the batch) and [STATUS_CURRENT.md](../STATUS_CURRENT.md) (released versions).

The labels for certainty are explained [in the index](../../PROJECT_KNOWLEDGE_INDEX.md#how-sure-we-are). Status words follow [AGENTS.md](../../AGENTS.md): written, tested, merged, accepted on staging and approved for the live shop are five different things.

## What was reviewed, and what was not

### 24 December 2026: complete knowledge base

Batch branch at `77e9b423`.

| Source | Coverage |
| --- | --- |
| Code | Structure and size of every folder. Start-up, switches, migrations, stored data, prices, checkout, shipments, API, events and commands read in part or in full. **Not** a line-by-line review of the 148,000 lines |
| Markdown documents | All 279 checked by script for links and private details. The governing, status, product, API, command, design and team pages read. Most stage records were **not** read |
| Git, issues, pull requests | Full history, all branches and tags, all 290 titles and states. Texts searched by keyword, about 25 read |
| CI and GitHub settings | All workflows and the live branch and tag rules. Secret scanning, environments and code scanning settings could not be read |
| Tests | PHPUnit and Vitest run and passed. Real-database, WordPress and browser tests **not** run |
| The owner's computer | Read only: 18 working folders, private documents and the archive's index. Decisions from 4 and 5 December were rewritten without private details. Design files and most of the archive were not opened |
| Staging, training and the live shop | **Not accessed** |

### 23 December 2026: first edition

| Source | Coverage |
| --- | --- |
| Git | Full history of `master`, `fix/m2-2026-10` and `batch/m3-m8-2026-11`, from the first commit on 5 July 2026 |
| Pull requests and issues | Titles, dates, state and size of all 224 pull requests and 58 issues. About 45 descriptions read in full |
| Working conversations | All 20 project conversations since 20 December. They are private, so they are summarised here and not quoted or linked |
| Repository documents | The authority, status, decision, design and recovery documents. **Not** every one of the 297 files under `docs/` |
| Code | Structure, sizes and the files named here. Not a line-by-line review |

**Not available then:** the conversations from before 20 December (known only through what they left in Git and documents), some older work records that could not be found, and the inside of staging and the live shop. No tests were run for that review. Test results are quoted from the pull request or record named beside them.

## Keeping it current

Reviewed every day since 25 December 2026, and about every three days before that. Each review:

1. Reads what changed since the last one: commits, pull requests, issues and conversations.
2. Adds or corrects entries **in place**. A lesson that turned out wrong is corrected, not contradicted further down.
3. Reads what the other teams learned and tells them what is new here: [the routine](SHARED_LEARNING.md#the-routine).
4. Adds a line below when something was recorded, and at least once a week.

| Review | Covered | Result |
| --- | --- | --- |
| 23 December 2026 | 5 July to 23 December 2026 | First edition |
| 24 December 2026 | Whole project | Index, architecture, engineering, operations, security, standards, risks and roadmap added. Lessons 33 to 39 added, and all lessons put in one form. Outdated pages corrected or marked. Server details removed from five records |
| 24 December 2026, afternoon | The merge of the batch into `master` | Status, branch and protection pages updated. Documentation check added to CI |
| 24 December 2026, afternoon | The trial of `dev.8` on a real WordPress | Lesson 41 added |
| 24 December 2026, evening | Delivery facts for all 146 kinds of product | [Product delivery data](../reference/PRODUCT_DELIVERY_DATA.md) and lesson 42 added |
| 24 December 2026, evening | The teams' discussion of files on product pages | Lesson 43 and a line in [integrations](../architecture/INTEGRATIONS.md#related-projects) added |
| 24 December 2026, night | Failed database upgrades | Lesson 46 added; [database design](../architecture/DATABASE_DESIGN.md#how-migrations-work) says what a check may cover |
| 25 December 2026 | Database reads on every page | Lesson 51, decision 28 and the [page reads](../engineering/TESTING_STRATEGY.md#page-reads) check added |
| 25 December 2026 | Plain admin texts and shorter settings | Lesson 53 added; staff guides use the new words |
| 25 December 2026 | Everyday price rules, and test orders with coupons and fees | Lesson 48, decision 30 and rows in [troubleshooting](../engineering/TROUBLESHOOTING.md) added |
| 25 December 2026 | Personal data, browser order tests, agreed delivery fee, delivery status page | Lessons 52, 54, 55 and 57 and decisions 29 and 32 to 34 added |
| 25 December 2026 | Delivery details for search engines | Lesson 56 and decision 31 added; a row in [integrations](../architecture/INTEGRATIONS.md) and [known limits](KNOWN_ISSUES_AND_TECHNICAL_DEBT.md#known-limits) |
| 25 December 2026 | Joining five pull requests, and a wrong number in a check | Lesson 77 added |
| 25 December 2026, night | The lessons of the ten other teams | [Shared learning](SHARED_LEARNING.md), lesson 78, and the step [after any restore](../operations/BACKUP_AND_RECOVERY.md#after-any-restore-what-was-ended-must-stay-ended) added |
| 26 December 2026 | The noticeboard of all teams, POII's lessons and ERPNext's newest | [What we took over](SHARED_LEARNING.md#what-we-took-over): the restore check no longer passes on an empty answer |
| 27 December 2026 | The noticeboard of all teams and Tool Tracker's lessons | Lesson 93 added, and eight rows in [what we took over](SHARED_LEARNING.md#what-we-took-over). A rider's cash with a space in the wrong place is now refused |
| 27 December 2026 | A refused payment on a pickup order with one place a day | Lesson 95 and decision 62 added |
| 27 December 2026 | Trials for a shop that sells to five countries | Lessons 96 and 97, decision 63 |
| 27 December 2026 | Another team's walk through the shop as a guest | Lesson 98 |
| 28 December 2026 | The noticeboard of all teams and the CETECH shop's lessons | Lesson 99 added, six rows in [what we took over](SHARED_LEARNING.md#what-we-took-over), and safer import commands in [backup and recovery](../operations/BACKUP_AND_RECOVERY.md#go-back-after-a-bad-update) |
| 30 December 2026 | The noticeboard of all teams, 28 to 30 December. The review of 29 December did not take place | Lesson 99 corrected, seven rows in [what we took over](SHARED_LEARNING.md#what-we-took-over), and a way back that keeps the orders in [backup and recovery](../operations/BACKUP_AND_RECOVERY.md#if-only-the-code-must-go-back) |
| 31 December 2026 | The noticeboard of all teams, 30 December | Four rows in [what we took over](SHARED_LEARNING.md#what-we-took-over). No new lesson |
| 1 January 2027 | The noticeboard of all teams, 31 December | Seven rows in [what we took over](SHARED_LEARNING.md#what-we-took-over), and the [operations guide](../operations/OPERATIONS_GUIDE.md#everyday-watching) says which log can hold customers' details. No new lesson |
| 2 January 2027 | The noticeboard of all teams, 1 and 2 January | Six rows in [what we took over](SHARED_LEARNING.md#what-we-took-over), and the state of [dependency alerts](../engineering/DEVELOPMENT_GUIDE.md#dependencies) corrected. No new lesson |

Lessons that also help the team building the shared storefront are sent to [Complicated-Storefront](https://github.com/WB-DevWorld/Complicated-Storefront), rewritten for that project.
