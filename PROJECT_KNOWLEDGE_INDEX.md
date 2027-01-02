# Project knowledge index

**Start here.** This is the central entry point to everything known about the CETECH WooCommerce Delivery Engine. Every page of the knowledge base is linked from here, and every fact has one home. Rules for keeping it true: [DOCUMENTATION_MAINTENANCE.md](DOCUMENTATION_MAINTENANCE.md).

## What is true right now

| Question | Page |
| --- | --- |
| What is released, on staging, live? | [docs/STATUS_CURRENT.md](docs/STATUS_CURRENT.md) |
| What is in the batch, and what blocks going live? | [docs/m3-m8/RUN-STATE.md](docs/m3-m8/RUN-STATE.md) |
| Where does the 26 December 2026 launch stand, and what do we and other teams wait for? | [LAUNCH-STATUS.md](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/blob/status/launch-2026-12-26/LAUNCH-STATUS.md), updated about every 15 minutes |
| Who may work on what? | [CURRENT-WORK.md](CURRENT-WORK.md), [OWNERSHIP.md](OWNERSHIP.md) |
| Which source wins when two disagree? | [docs/AUTHORITY.md](docs/AUTHORITY.md) |

These pages change often. Everything below explains and does not report status.

## By reader

| You are | Read, in this order |
| --- | --- |
| New to the project | [Overview](docs/knowledge/PROJECT_OVERVIEW.md), [architecture](docs/architecture/ARCHITECTURE.md), [glossary](docs/knowledge/GLOSSARY.md) |
| A developer | [Development guide](docs/engineering/DEVELOPMENT_GUIDE.md), [testing](docs/engineering/TESTING_STRATEGY.md), [known issues](docs/knowledge/KNOWN_ISSUES_AND_TECHNICAL_DEBT.md) |
| An AI agent | [AGENTS.md](AGENTS.md), [guide for AI agents](docs/knowledge/AI_AGENT_GUIDE.md), [lessons](LESSONS_LEARNED.md) |
| Running a site | [Operations guide](docs/operations/OPERATIONS_GUIDE.md), [backup](docs/operations/BACKUP_AND_RECOVERY.md), [incidents](docs/operations/INCIDENT_RESPONSE.md) |
| Shop staff | [Training guides](docs/training/README.md), [staff test guide for staging](docs/testing/README.md) |
| Another team | [Knowledge transfer](docs/knowledge/KNOWLEDGE_TRANSFER.md) |
| The owner or a manager | [Overview](docs/knowledge/PROJECT_OVERVIEW.md), [roadmap and open decisions](docs/knowledge/ROADMAP_AND_BACKLOG.md), [risks](docs/knowledge/RISKS_AND_MITIGATIONS.md) |

## All pages

### Project

| Page | Holds |
| --- | --- |
| [README.md](README.md) | Front page: what it is, how to set it up |
| [Project overview](docs/knowledge/PROJECT_OVERVIEW.md) | Vision, objectives, users, scope, people |
| [Roadmap and backlog](docs/knowledge/ROADMAP_AND_BACKLOG.md) | Next steps, agreed directions, wishes, open decisions |
| [Risks and mitigations](docs/knowledge/RISKS_AND_MITIGATIONS.md) | What could go wrong |
| [Project history](docs/knowledge/PROJECT_HISTORY.md) | What happened, by phase |
| [CHANGELOG.md](CHANGELOG.md) | Versions and what each brought |
| [Glossary](docs/knowledge/GLOSSARY.md) | Words and short names |

### Architecture

| Page | Holds |
| --- | --- |
| [Architecture](docs/architecture/ARCHITECTURE.md) | System, layers, technology, data flow, rules |
| [Database design](docs/architecture/DATABASE_DESIGN.md) | Tables, migrations, consistency, retention |
| [Integrations](docs/architecture/INTEGRATIONS.md) | WooCommerce, themes, plugins, API, webhooks |
| [Code reference](docs/reference/CODE_REFERENCE.md) | Generated: versions, switches, tables, options, rights, statuses, routes, events, hooks |
| [Delivery data for every kind of product](docs/reference/PRODUCT_DELIVERY_DATA.md) | What delivery must know about goods of every Google category, who supplies it, what happens without it, the gaps, and what the teams agreed on 24 December 2026 (with the proposed ADR-0032 to 0034) |
| [Technical decisions](docs/knowledge/TECHNICAL_DECISIONS.md) | Why it is built this way |
| [REST API](docs/api/README.md), [events and webhooks](docs/api/EVENTS.md), [commands](docs/cli/README.md) | Contracts |
| [Product control plane](docs/product/README.md) | Constitution, 372 requirements, scope for 1.0, owner decisions |

### Engineering

| Page | Holds |
| --- | --- |
| [Development guide](docs/engineering/DEVELOPMENT_GUIDE.md) | Set-up, workflow, coding standards, dependencies |
| [Testing strategy](docs/engineering/TESTING_STRATEGY.md) | Levels, commands, gaps |
| [Staff test guide](docs/testing/README.md), [test report](docs/testing/TEST-REPORT.md) | Delivery and pickup orders on staging, step by step |
| [CI, builds and releases](docs/engineering/CI_CD_AND_RELEASE.md) | Workflows, versions, packages |
| [Troubleshooting](docs/engineering/TROUBLESHOOTING.md) | Symptoms, causes, answers |
| [CONTRIBUTING.md](CONTRIBUTING.md), [AGENTS.md](AGENTS.md) | Binding working rules |
| [Repository and worktrees](docs/REPOSITORY-AND-WORKTREE-GUIDE.md), [navigation](docs/NAVIGATION.md) | Branches, folders, recovery of work |
| [PHP versions](docs/PHP-RUNTIME-POLICY.md), [admin words](docs/ADMIN-UI-LANGUAGE-GUIDE.md), [engineering rules](docs/DELIVERY-ENGINE-GOVERNING-RULES.md) | Policies |

### Operations and security

| Page | Holds |
| --- | --- |
| [Operations guide](docs/operations/OPERATIONS_GUIDE.md) | Install, set up, watch, pause |
| [Manual MoMo](manual-momo/README.md) | The separate payment plugin: set-up, staff steps, rules, data |
| [Backup and recovery](docs/operations/BACKUP_AND_RECOVERY.md) | Going back, disaster recovery, what was tried |
| [Setup script for a shop](scripts/shop-setup/README.md) | Options, areas, prices and dates of one shop from a settings file, and the way back |
| [Clean start](docs/operations/CLEAN_START.md) | Emptying a test shop and keeping its locations: what goes, what stays, why |
| [Delivery fee after the order](docs/operations/DELIVERY_FEE_AFTER_ORDER.md) | Ordering for a place without a price: settings, staff steps, refusal rule, how it is built |
| [Holidays](docs/operations/HOLIDAYS.md) | The shop's holiday list: deliveries yes or no per day, Ghana's public holidays, limits, how it is built |
| [Company days from ERPNext](docs/operations/COMPANY_DAYS.md) | For a shop that follows its company: who decides, set-up, messages, limits. Optional and off |
| [Product messages](docs/operations/PRODUCT_MESSAGES.md) | "Pre-order" and other short messages with products: writing, choosing products, caches, limits, how it is built |
| [Delivery report](docs/operations/DELIVERY_REPORT.md) | Orders, late and failed deliveries and delivery income of a period: how each figure is counted, who sees it, limits |
| [Saved delivery places](docs/operations/SAVED_PLACES.md) | Home, Work and other places of a customer: what they see, the rules against a wrong address, where the data is |
| [Incident response](docs/operations/INCIDENT_RESPONSE.md) | First fifteen minutes, leaks, afterwards |
| [Order confirmation by WhatsApp](docs/operations/WHATSAPP_ORDER_CONFIRMATION.md) | The button customers press after an order: settings, staff rules, and the same button for other shops |
| [WhatsApp messages](docs/operations/WHATSAPP_MESSAGES.md) | What the owner must arrange, texts to submit, rules |
| [Security and privacy](docs/operations/SECURITY_AND_PRIVACY.md) | Protections, gaps, personal data |
| [SECURITY.md](SECURITY.md) | How to report a weakness |
| [Environments](docs/team/ENVIRONMENTS.md), [release rules](docs/team/RELEASE-GOVERNANCE.md), [protection on GitHub](docs/team/REPOSITORY-PROTECTION.md) | Team rules |

### Lessons and quality

| Page | Holds |
| --- | --- |
| [LESSONS_LEARNED.md](LESSONS_LEARNED.md) | The one list of lessons |
| [Shared learning](docs/knowledge/SHARED_LEARNING.md) | The routine with the other teams, where their lessons are, and what we took over |
| [Known issues and technical debt](docs/knowledge/KNOWN_ISSUES_AND_TECHNICAL_DEBT.md) | What is broken, unproven or fragile |
| [Knowledge transfer](docs/knowledge/KNOWLEDGE_TRANSFER.md) | For other teams: reuse, adopt, avoid |
| [Standards assessment](docs/knowledge/STANDARDS_ASSESSMENT.md) | OWASP, WCAG, ISO and others, without claims |
| [Recommendations](docs/knowledge/RECOMMENDATIONS.md) | Advice for the coming months |
| [Retrospective](docs/knowledge/PROJECT_RETROSPECTIVE.md), [what we would do differently](docs/knowledge/WHAT_WE_WOULD_DO_DIFFERENTLY.md) | Our honest view |
| [Sources and reviews](docs/knowledge/README.md) | What was read, what was not, and the review log |

## Trace a subject

| Subject | Decision | Code or design | How to operate it | Lesson |
| --- | --- | --- | --- | --- |
| Prices that change | [8](docs/knowledge/TECHNICAL_DECISIONS.md) | [Flow](docs/architecture/ARCHITECTURE.md#from-product-page-to-delivery) | [Troubleshooting](docs/engineering/TROUBLESHOOTING.md#in-a-shop) | [15](LESSONS_LEARNED.md#15-ask-the-business-question-first) |
| Rules that inherit | [3](docs/knowledge/TECHNICAL_DECISIONS.md) | [Architecture](docs/architecture/ARCHITECTURE.md) | [Set up a site](docs/operations/OPERATIONS_GUIDE.md#set-up-a-new-site) | [22](LESSONS_LEARNED.md#22-say-how-far-you-read) |
| Promised dates | [4, 8, 9](docs/knowledge/TECHNICAL_DECISIONS.md) | [Promise rules design](docs/m3-m8/L2-PROMISE-RULES-DESIGN.md) | [Switches](docs/reference/CODE_REFERENCE.md#feature-switches-37) | [3](LESSONS_LEARNED.md#3-test-data-must-look-like-real-data) |
| Pickup hours and places | [Owner's rules](docs/m3-m8/L6-PICKUP-SCHEDULE.md) | [Database](docs/architecture/DATABASE_DESIGN.md) | [Staging checks](docs/m3-m8/RUN-STATE.md#checks-to-include-in-the-staging-test) | [6](LESSONS_LEARNED.md#6-race-the-code-on-purpose) |
| Database upgrades | [6](docs/knowledge/TECHNICAL_DECISIONS.md) | [Migrations](docs/architecture/DATABASE_DESIGN.md#how-migrations-work) | [Going back](docs/operations/BACKUP_AND_RECOVERY.md) | [7](LESSONS_LEARNED.md#7-test-the-way-back-not-only-the-way-forward), [12](LESSONS_LEARNED.md#12-nested-transactions-do-not-nest) |
| Cached pages | [9](docs/knowledge/TECHNICAL_DECISIONS.md) | [Integrations](docs/architecture/INTEGRATIONS.md) | [After an install](docs/operations/OPERATIONS_GUIDE.md#install-or-update) | [10](LESSONS_LEARNED.md#10-a-cached-page-is-a-public-page) |
| API and webhooks | [10, 11](docs/knowledge/TECHNICAL_DECISIONS.md) | [API](docs/api/README.md), [events](docs/api/EVENTS.md) | [Watching](docs/operations/OPERATIONS_GUIDE.md#everyday-watching) | [6](LESSONS_LEARNED.md#6-race-the-code-on-purpose) |
| Emergency pause | [12](docs/knowledge/TECHNICAL_DECISIONS.md) | [Commands](docs/cli/README.md) | [Incidents](docs/operations/INCIDENT_RESPONSE.md) | [2](LESSONS_LEARNED.md#2-place-an-order-in-a-real-shop-before-calling-anything-done) |
| Feature switches | [5](docs/knowledge/TECHNICAL_DECISIONS.md) | [Code reference](docs/reference/CODE_REFERENCE.md) | [Set up a site](docs/operations/OPERATIONS_GUIDE.md#set-up-a-new-site) | [16](LESSONS_LEARNED.md#16-a-stack-of-pull-requests-is-one-big-pull-request) |
| CI and its pinned tools | [15, 16](docs/knowledge/TECHNICAL_DECISIONS.md) | [Workflows](docs/engineering/CI_CD_AND_RELEASE.md) | [Troubleshooting](docs/engineering/TROUBLESHOOTING.md#in-development-and-ci) | [27](LESSONS_LEARNED.md#27-things-you-download-will-change-or-vanish) |
| Speed | [28, 64, 66](docs/knowledge/TECHNICAL_DECISIONS.md) | [Start-up](docs/architecture/ARCHITECTURE.md#start-up) | [Limits and measuring](scripts/speed/README.md) | [107](LESSONS_LEARNED.md#107-measure-the-button-customers-press), [104](LESSONS_LEARNED.md#104-usable-is-not-a-speed) |
| The delivery place on the product page | [67](docs/knowledge/TECHNICAL_DECISIONS.md) | [Location precision](docs/POST-RC12-PDP-LOCATION-PRECISION.md) | [A price for one town or one area](docs/operations/OPERATIONS_GUIDE.md#a-price-for-one-town-or-one-area) | [105](LESSONS_LEARNED.md#105-a-form-that-is-complete-for-the-price-isnt-complete-for-the-delivery) |
| Several saved places per customer | [70](docs/knowledge/TECHNICAL_DECISIONS.md) | [How it is built](docs/operations/SAVED_PLACES.md#how-it-is-built) | [Guide](docs/operations/SAVED_PLACES.md) | [110](LESSONS_LEARNED.md#110-moving-the-goods-and-moving-the-address-are-one-step) |
| Central delivery service | [18](docs/knowledge/TECHNICAL_DECISIONS.md) | [hq/README.md](hq/README.md) | Not deployed | |

## How sure we are

- **VERIFIED**: seen in code, Git, GitHub settings, a CI run or a test record.
- **HISTORICAL**: was true then. It may not be now.
- **INFERRED**: our reading of several facts.
- **RECOMMENDED**: advice that nobody has to have approved.
- **UNKNOWN**: we looked and could not find out, or nobody has tried.

Older pages say *fact*, *conclusion* and *recommendation* for the first, third and fourth.

## Records of earlier work

About 150 files at the top of `docs/` (`PHASE-*`, `STAGE-*`, `RC*`, `POST-RC*`, `COR-*`, `W*`), and `docs/workstreams`, `docs/m2`, `docs/recovery` and `docs/review`, are **history**. They prove what was done and tested then. They are not instructions, and some name a "next task" that was dropped months ago. [docs/AI-HANDOFF.md](docs/AI-HANDOFF.md) and [docs/ARCHITECTURE-PLAN.md](docs/ARCHITECTURE-PLAN.md) are history too.

## Not in this repository, on purpose

The repository is public. Server access, business terms, supplier arrangements, private design standards, the archive of early conversations and third-party theme files are kept privately by the owner. Ask the owner. Do not copy them here.

## References

[WooCommerce developer documentation](https://developer.woocommerce.com/docs/), [WordPress developer resources](https://developer.wordpress.org/), [GeoNames](https://www.geonames.org/) (CC BY 4.0), [OpenAPI](https://spec.openapis.org/oas/latest.html), [AsyncAPI](https://www.asyncapi.com/docs), and the standards linked in the [assessment](docs/knowledge/STANDARDS_ASSESSMENT.md). Related repositories: [cetech-open-places](https://github.com/WB-DevWorld/cetech-open-places).
