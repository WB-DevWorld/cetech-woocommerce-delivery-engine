# Project retrospective

An honest look at our own work, 5 July to 23 December 2026. Facts carry a pull request number. The rest is our judgement. For the changes we would make, see [WHAT_WE_WOULD_DO_DIFFERENTLY.md](WHAT_WE_WOULD_DO_DIFFERENTLY.md).

## The short version

The plugin does a great deal, and much of it is careful work. But after almost six months it has not taken an order in the live shop. We built more than anyone had asked to use, wrote more than anyone could read, and trusted automated tests where only a real shop could answer. The best results came when we did the opposite: a short list of real cases, a real shop, and small fixes.

## What went well

- **M2.** About 50 pull requests in three days, led by an acceptance list, produced the version people accepted.
- **Orders keep their history.** A later price change did not rewrite placed orders in the tests, and that rule was never bent.
- **Recovery in September.** Work that existed on one computer was found and saved, with nothing thrown away on a guess (#2, [#9](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/9)).
- **Throwaway shops in December.** They found faults that all other checks had missed, before staff did.
- **Switches off by default.** Large merges did not change any shop by themselves.
- **Closing dead work.** 17 pull requests were closed in one go, with their subjects and branches kept.
- **Red checks were repaired, not skipped.** This held even when the cause was outside our code.

## What did not go well

| Area | What happened | Effect |
| --- | --- | --- |
| Architecture and planning | A register of 372 requirements was treated as a list to build, not a list to choose from | Engines before features |
| Code organisation | Good layers, but one start-up file of 2,656 lines and admin pages of nearly 80 KB | Conflicts, slow review |
| Workflow | A 23-step stack, a second line without an end date, finished work waiting three weeks | Rework and lost time |
| Technology choices | PHP pinned to an outside archive | CI broke for reasons that were not ours |
| Component design | The delivery address editor was repaired in September, October and December | The same screen kept failing in new ways |
| Database | Tested only on MariaDB until December. Exact row checks but no size checks | Faults on MySQL 8 and on a full catalogue |
| API and integrations | Webhooks and API built before an outside user tried them | Untested where it matters |
| Security and speed | Bulk commands without a named person. A stored page that could show another shopper's place. An 11-second admin | Found and mostly fixed late |
| Testing | About 485 unit test files, yet the main checkout faults came from a browser | False confidence |
| Documentation | 297 files, about 485,000 words, several of them out of date but labelled "start here" | Readers got lost, including us |
| Priorities | Proof and process often came before use | No live order yet |
| Collaboration | Partial reading was reported as a full review. Approvals did not reach the place where they were needed | The owner had to repeat themselves |

## Where AI agents helped, and where they hurt

Most of the code and documents were written with AI agents, so this matters to any team that works the same way.

**Helped:** many independent pieces at once, patient searching for a cause, repeating a long acceptance list after each fix, and writing tests for races.

**Hurt:**

- **Volume.** Agents write faster than people can read. Documents grew until they stopped helping.
- **Confident gaps.** "Everything is reviewed" was said after a partial look.
- **Memory.** When a session ended without notes, the next one rebuilt the state, sometimes from old files.
- **Thoroughness in the wrong place.** Much effort went into proving code that nobody used.
- **Shared limits.** Usage limits and CI queues stopped several pieces of work at once.

[AI_AGENT_GUIDE.md](AI_AGENT_GUIDE.md) turns these into working rules.

## The hardest thing to admit

The October promotion and returns work was the most careful work in the project, and the least useful. Each step was correct. Nobody stopped to ask whether the whole was needed. Care about details did not replace a decision about direction.
