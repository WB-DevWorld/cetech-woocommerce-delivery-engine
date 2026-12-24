# Knowledge transfer for other teams

What other CETECH and partner teams can take from this project. The reasons are in [LESSONS_LEARNED.md](../../LESSONS_LEARNED.md). **U** means useful in any project, **P** means that it belongs to this plugin or to WooCommerce.

## If you have ten minutes

1. Let a person do one real thing with your product in the first two weeks (U, [lesson 14](../../LESSONS_LEARNED.md#14-put-something-in-front-of-people-before-building-the-engine)).
2. Ask the business question before you design the machinery (U, [15](../../LESSONS_LEARNED.md#15-ask-the-business-question-first)).
3. Test the whole purchase in a real shop, not only the parts (U, [2](../../LESSONS_LEARNED.md#2-place-an-order-in-a-real-shop-before-calling-anything-done)).
4. Merge small, switched off, the day it is green (U, [16](../../LESSONS_LEARNED.md#16-a-stack-of-pull-requests-is-one-big-pull-request)).
5. Rehearse the way back before you need it (U, [7](../../LESSONS_LEARNED.md#7-test-the-way-back-not-only-the-way-forward)).

## What to reuse

| Pattern | What it solves | | Where |
| --- | --- | --- | --- |
| Rules that inherit field by field, with one resolver that also names the source | Thousands of products without thousands of settings | U | `EffectiveConfigurationResolver` |
| A copy of what was promised, on the order | Later changes never rewrite old orders | U | `src/Application/Order` |
| Switches that are off in the code, with an activation button | Merged work cannot surprise a shop | U | `FeatureFlags` |
| Show the new price and ask again | Honest prices without holding them | U | `DeliveryPriceConfirmation` |
| Outbox: store the event with the change, send it later, sign it | No lost and no invented events | U | `src/Infrastructure/Events`, `Webhooks` |
| Idempotency key with a unique database key | A repeated request does the work once | U | `src/Application/Api/Idempotency` |
| Take one of N places under a lock | No overbooking | U | pickup reservations |
| Modules that may fail alone | One fault does not take down the site | P | `src/Bootstrap/Module` |
| Numbered migrations that verify themselves under a lock | Safe upgrades with many visitors | P | `src/Core/Versioning` |
| An inventory of all stored data, with owner and policy | You know what to keep, export and erase | U | `DataLifecycleManifest` |
| A list for staff of what needs a decision | Problems reach people before customers do | U | Needs Attention |
| Contract files tested against the code | API documents that stay true | U | [docs/api](../api/README.md) |
| Facts generated from code, checked in CI | Reference pages that stay true | U | [DOCUMENTATION_MAINTENANCE.md](../../DOCUMENTATION_MAINTENANCE.md) |
| Package per merge, installed on empty sites | You find a broken package before a customer does | U | `package-on-merge.yml` |

The plugin's licence is proprietary. Other CETECH teams may reuse ideas freely. Copying code outside CETECH needs the owner's yes.

## Practices worth adopting

- **Before work:** search first, claim the task, name the base, name the test that will prove it.
- **During work:** one small change, real-looking test data, real databases, both sides of midnight.
- **Before "done":** a person saw it work, on a phone too. What was not tested is written down.
- **At release:** one number per build, checksum, quoted approval, backup, caches cleared.
- **After an incident:** a lesson, a test, and a line in troubleshooting.
- **With AI agents:** they must say what they read and what they skipped, take times from a clock, never treat another agent's word as approval, and leave the next step in the repository. See the [guide for AI agents](AI_AGENT_GUIDE.md).

## What to avoid

| Avoid | Because it cost us |
| --- | --- |
| Building the general engine first | About 950 KB of code without a user |
| Long stacks of unmerged work | 15 pull requests closed unused |
| A second release line without an end date | Every fix made twice |
| Exact totals in tests | A CI run of an hour for each collision |
| Trusting fakes at the edges | Four checkout faults that all tests missed |
| Many documents that all say "start here" | Readers followed old plans |
| Command output pasted into public records | Server details in a public repository |

## Standards to adopt

The short list, from our [standards assessment](STANDARDS_ASSESSMENT.md): Semantic Versioning, a clear commit message type, OWASP Top 10 as a review list, WCAG 2.2 AA for anything a customer uses, tests on every pull request, and checksums on every package.

## Tools we would choose again

GitHub Actions, PHPUnit, Vitest, a throwaway WordPress in Docker, real MariaDB and MySQL in CI, OpenAPI and AsyncAPI, WP-CLI, Mermaid diagrams inside Markdown.

## What you need before you start something similar

- One person who can answer business questions within a day, and a second who can review.
- A test site with the **same** versions and plugins as the live one, that never contacts real customers.
- A sample catalogue of the real size.
- Real cost data, or an agreement to collect it.
- An agreed way to approve, with version and site.
- A decision on what may be public.

## Taking over this plugin

| Day | Do |
| --- | --- |
| 1 | [Project overview](PROJECT_OVERVIEW.md), [architecture](../architecture/ARCHITECTURE.md), set up as in the [development guide](../engineering/DEVELOPMENT_GUIDE.md), and run the tests |
| 2 | Install on a local shop, set up one area and one charge, buy a delivery and a pickup, follow the shipment |
| 3 | [Known issues](KNOWN_ISSUES_AND_TECHNICAL_DEBT.md), [decisions](TECHNICAL_DECISIONS.md), [lessons](../../LESSONS_LEARNED.md), then one small fix from start to merge |

Ask for: GitHub access, a staff login for staging, and a talk with the owner. Knowledge that is **only in people's heads or private files:** server access, business terms, supplier arrangements, and why some early prices were chosen.
