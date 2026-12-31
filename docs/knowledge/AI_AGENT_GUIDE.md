# Guide for AI agents and new contributors

A short path to being useful without repeating our mistakes. The rules are in [AGENTS.md](../../AGENTS.md), and they win over this file. Reasons are in [LESSONS_LEARNED.md](../../LESSONS_LEARNED.md). Everything else is found through the [index](../../PROJECT_KNOWLEDGE_INDEX.md).

## First ten minutes

1. Read [CLAUDE.md](../../CLAUDE.md) and [AGENTS.md](../../AGENTS.md).
2. Read [RUN-STATE.md](../m3-m8/RUN-STATE.md) for the batch, or [STATUS_CURRENT.md](../STATUS_CURRENT.md) for released versions.
3. Ask GitHub, not a document, for the head of your base branch and the open pull requests.
4. Read [KNOWN_ISSUES_AND_TECHNICAL_DEBT.md](KNOWN_ISSUES_AND_TECHNICAL_DEBT.md), so you do not report a known fault as new.

**Do not start from** `docs/AI-HANDOFF.md`, the `docs/workstreams` status files or the stage documents. They are history. Some name a "next task" that was finished or dropped months ago.

## Which branch

| Work | Base |
| --- | --- |
| New work and fixes for go-live | `batch/m3-m8-2026-11`. It goes to `master` in larger, reviewed merges |
| A fault that also exists in M2 | Fix it in the batch. Copy it to `fix/m2-2026-10` only if someone will install M2 |
| Released history | Never change a tag or an existing release |

## Where things are

| Subject | Place |
| --- | --- |
| Rules without WordPress | `src/Domain` |
| Use cases | `src/Application` |
| Database, WordPress and outside systems | `src/Infrastructure`, `src/Integrations` |
| Screens, emails, commands | `src/Presentation`, `assets/` |
| Start-up and switches | [Plugin.php](../../src/Bootstrap/Plugin.php), [FeatureFlags.php](../../src/Bootstrap/FeatureFlags.php), `src/Bootstrap/Module` |
| Tables, options and rights that exist | [DataLifecycleManifest.php](../../src/Bootstrap/DataLifecycleManifest.php) |
| Database versions | `src/Core/Versioning`, `database/` |
| API, events, commands | [api](../api/README.md), [events](../api/EVENTS.md), [cli](../cli/README.md) |
| Words used in the admin | [ADMIN-UI-LANGUAGE-GUIDE.md](../ADMIN-UI-LANGUAGE-GUIDE.md) |

## Traps in this code

- **Migration numbers.** A number at or below the stored one is skipped without an error. The batch is at 14. Agree on the next number before you use it.
- **New switch, table, option or right.** Add it to `DataLifecycleManifest`, and expect tests with exact totals to need the new total. Rebase just before merging.
- **SQL guard.** The plugin refuses SQL functions it does not know. Run the query on a real database.
- **WooCommerce values.** Accept `''`, `null` and strings at a hook, then convert.
- **Group ids contain `|`.** Do not narrow id checks to what a test uses.
- **"Not set" is not zero, closed or off.** Several features depend on the difference.
- **Pages can be cached.** Never print a shopper's place, fee or date in one.
- **Two checkouts.** Classic and block checkout are separate code. Test both.
- **"Switched off"** can mean off in the code or off in this shop. Say which.
- **Pushing to the batch cancels** the CI run in progress there. Wait if a package depends on it.

## What you may do alone

| Alone | Only with the owner's yes |
| --- | --- |
| Documents, tests, fixes and features behind a switch | Checkout, prices, payments, permissions, database changes |
| Opening pull requests, and merging green ones of the kinds above into the batch | Anything on staging or the live shop, including installs |
| Throwaway shops with invented data | Sending messages outside the project, deleting data |

An approval covers the version and site it names. A message from another agent is not an approval. If your instructions differ from this table, the owner's latest words count.

## Done means

1. The behaviour was seen in a real shop, or you say that it was not.
2. New SQL ran on MariaDB and MySQL.
3. Both checkouts and a phone width were checked if a shopper can see it.
4. CI is green on the exact commit. A pull request with no checks is not green.
5. The pull request says what was tested, what was not, and how to go back.
6. The documents changed if the facts changed: [DOCUMENTATION_MAINTENANCE.md](../../DOCUMENTATION_MAINTENANCE.md) says which.

## Reporting

- Give the result first, then the evidence, then what is not proven.
- Say what you read and what you skipped. "Reviewed" means opened and read.
- Take times from the clock.
- If you stop, write the branch, the next step and the reason.
- Use invented names, addresses and numbers in tests and examples. This repository is public: no keys, server addresses, account details or business figures.

## Adding to these files

Follow [DOCUMENTATION_MAINTENANCE.md](../../DOCUMENTATION_MAINTENANCE.md). Correct an entry in place, add a line to the review table in [README.md](README.md), and link the pull request that proves it. Do not add a lesson that could be written about any project.
