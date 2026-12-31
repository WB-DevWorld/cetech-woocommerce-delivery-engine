# Documentation maintenance

How documents stay true when the code changes. The owner made this a permanent rule on 24 December 2026. It applies to people and AI agents.

## The rule

**A change is not finished until the pages it makes untrue are corrected, in the same pull request.** If nothing needs to change, the pull request says so.

1. **One home for each fact.** Other pages link to it. Never copy a version, a count or a status to a second place.
2. **Generate what can be generated.** `docs/reference/CODE_REFERENCE.md` is built from the code. Do not edit it.
3. **Correct in place.** Do not add a second opinion further down, or a new file beside the old one.
4. **Say how sure you are**, with the labels in the [index](PROJECT_KNOWLEDGE_INDEX.md#how-sure-we-are). Never write that something was tested when it was not.
5. **Mark history.** When a page stops being true, correct it or put a line at the top that says so and links to its replacement. Do not delete records.
6. **Public means public.** No keys, server addresses, accounts, customers, business figures or private conversations: [the rules](docs/operations/SECURITY_AND_PRIVACY.md#rules-for-this-public-repository).

## Three truths, kept apart

What the business wants, what the systems do, and why it was decided are three separate records ([CLAUDE.md](CLAUDE.md) says where each lives). Each change asks three questions:

1. Did a business rule or a process change? Then the owner decided something: record it first.
2. Did a system change? Correct its pages here.
3. Do the two still agree? If not, write a gap with evidence. Code never corrects a rule by itself.

The owner's project compares the three every day. That finds what was missed, and it doesn't replace the table below.

## What to update when

| You changed | Update |
| --- | --- |
| A switch, table, option, right, status, route, event or hook | Run `php scripts/verify-docs.php --write` |
| Version number | The same command, and [CHANGELOG.md](CHANGELOG.md) |
| Database | [Database design](docs/architecture/DATABASE_DESIGN.md), and [migration numbers](docs/m3-m8/RUN-STATE.md#migration-numbers) |
| Checkout, prices, layers or modules | [Architecture](docs/architecture/ARCHITECTURE.md) |
| API, webhooks, another plugin or service | The contract in [docs/api](docs/api/README.md), and [integrations](docs/architecture/INTEGRATIONS.md) |
| A command | [docs/cli](docs/cli/README.md) |
| Tests, CI or the build | [Testing](docs/engineering/TESTING_STRATEGY.md), [CI and releases](docs/engineering/CI_CD_AND_RELEASE.md) |
| Installing, settings, monitoring or caches | [Operations guide](docs/operations/OPERATIONS_GUIDE.md) |
| Permissions, personal data or logging | [Security and privacy](docs/operations/SECURITY_AND_PRIVACY.md) |
| What staff see | [Training guides](docs/training/README.md), `readme.txt` |
| What is released or installed where | [STATUS_CURRENT.md](docs/STATUS_CURRENT.md), [RUN-STATE.md](docs/m3-m8/RUN-STATE.md) |

| It happened | Record it in |
| --- | --- |
| The owner changed a business rule, a process or a relation between shops | The private business register first, then the pages here that it makes untrue |
| What a system does differs from an approved requirement | A gap in the private register. Its public, technical part in [known issues](docs/knowledge/KNOWN_ISSUES_AND_TECHNICAL_DEBT.md) or [the systems around the plugin](docs/architecture/ECOSYSTEM.md#known-differences-between-intention-and-reality) |
| Another system connects, or a fact gets another owner | [The systems around the plugin](docs/architecture/ECOSYSTEM.md) |
| A significant decision, by the owner or a technical one | [Technical decisions](docs/knowledge/TECHNICAL_DECISIONS.md), with date, reason and what was rejected. Product rules go in the [decision register](docs/product/DECISION-CONFLICT-REGISTER.md) |
| A surprise, a fault with a cause, or a better way | [LESSONS_LEARNED.md](LESSONS_LEARNED.md) |
| A fault that stays open | An issue, and [known issues](docs/knowledge/KNOWN_ISSUES_AND_TECHNICAL_DEBT.md) |
| A symptom that others will meet | [Troubleshooting](docs/engineering/TROUBLESHOOTING.md) |
| A new risk, or one that is gone | [Risks](docs/knowledge/RISKS_AND_MITIGATIONS.md) |
| Planned work changed | [Roadmap](docs/knowledge/ROADMAP_AND_BACKLOG.md) |
| A new page | A link in the [index](PROJECT_KNOWLEDGE_INDEX.md). Add a page only when no existing one fits |

## The automatic check

`php scripts/verify-docs.php` runs in the **Control Plane** check on every pull request. It fails when

- the code reference does not match the code;
- a link to a file or a heading in this repository is broken;
- a page in `docs/architecture`, `docs/engineering`, `docs/knowledge`, `docs/operations` or `docs/reference` is missing from the index;
- one of the main pages is missing;
- a page seems to hold a key, a server login, a public internet address or a server's home folder.

It cannot tell whether a sentence is true, and it does not check links to other sites. That is what reviews are for.

### When the check fails

| Message | Do |
| --- | --- |
| does not match the code | `php scripts/verify-docs.php --write`, look at the difference, commit it |
| links to a missing file or heading | Correct the link. When you rename a heading, search for its links |
| is not linked from the index | Add it to the index, or merge it into an existing page |
| looks like it holds | Remove the value. If it was a real key, change the key first. If it is a false alarm, reword the line, or make the pattern narrower in a reviewed change |

## Reviews

| When | Who | What |
| --- | --- | --- |
| Every pull request | Author, then reviewer | The table above |
| Every day while work is active | The scheduled lessons review | New lessons, decisions and issues since the last one, here and [at the other teams](docs/knowledge/SHARED_LEARNING.md). A line in the [review log](docs/knowledge/README.md#keeping-it-current) |
| Before every release | Whoever builds it | Status, changelog, operations, risks, known issues, `readme.txt` |
| After an incident | Whoever handled it | Lesson, troubleshooting row, test |
| Every three months | Owner or deputy | [Standards](docs/knowledge/STANDARDS_ASSESSMENT.md), security and privacy, links to other sites, and pages that nobody needs |

## Writing

- Plain words, short sentences, the answer first. Explain a term once, or link to the [glossary](docs/knowledge/GLOSSARY.md).
- Tables for facts, sentences for reasons. A diagram (Mermaid) only when it saves words.
- Commands that a reader can copy, and that somebody has run.
- Dates as "24 December 2026", never "recently".
- Two screens per page if you can. Split by subject, not by date.

## Copies on a computer

GitHub is the original. A local folder is a copy: update it with `git pull --ff-only` and never edit it as a second version. Private notes stay outside the repository, and nothing private is copied in.
