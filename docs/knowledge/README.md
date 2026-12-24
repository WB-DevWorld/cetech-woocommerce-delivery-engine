# Project knowledge: history, lessons and advice

What this project did, why, what went wrong, and what we would do differently. Written so that a new contributor, another team or an AI agent can learn from it without reading several hundred thousand words of working notes.

**State described: 23 December 2026, 23:50 UTC**, batch branch at `0ad0073b`. These files explain the past. They are not the live status. For that, read [RUN-STATE.md](../m3-m8/RUN-STATE.md) (the batch) and [STATUS_CURRENT.md](../STATUS_CURRENT.md) (released versions).

## Which file to read

| You want to | Read |
| --- | --- |
| Start work today, as a person or an AI agent | [AI_AGENT_GUIDE.md](AI_AGENT_GUIDE.md) |
| Know what happened, task by task | [PROJECT_HISTORY.md](PROJECT_HISTORY.md) |
| Avoid mistakes we already made | [LESSONS_LEARNED.md](LESSONS_LEARNED.md) |
| Know why the code is the way it is | [TECHNICAL_DECISIONS.md](TECHNICAL_DECISIONS.md) |
| Know what is unfinished, fragile or untested | [KNOWN_ISSUES_AND_TECHNICAL_DEBT.md](KNOWN_ISSUES_AND_TECHNICAL_DEBT.md) |
| Decide what to do next | [RECOMMENDATIONS.md](RECOMMENDATIONS.md) |
| Read our honest view of our own work | [PROJECT_RETROSPECTIVE.md](PROJECT_RETROSPECTIVE.md) |
| Plan a similar project | [WHAT_WE_WOULD_DO_DIFFERENTLY.md](WHAT_WE_WOULD_DO_DIFFERENTLY.md) |

## How sure we are

Three labels are used where it matters:

- **Fact**: seen in Git, a pull request, a CI run or a test record.
- **Conclusion**: our reading of several facts. It could be wrong.
- **Recommendation**: advice. Nobody has to have approved it.

Status words follow [AGENTS.md](../../AGENTS.md): written, tested, merged, accepted on staging and approved for the live shop are five different things.

## What was reviewed, and what was not

| Source | Coverage |
| --- | --- |
| Git | Full history of `master`, `fix/m2-2026-10` and `batch/m3-m8-2026-11`, from the first commit on 5 July 2026 |
| Pull requests and issues | Titles, dates, state and size of all 224 pull requests and 58 issues. About 45 descriptions read in full |
| Working conversations | All 20 project conversations since 20 December. They are private, so they are summarised here and not quoted or linked |
| Repository documents | The authority, status, decision, design and recovery documents. **Not** every one of the 297 files under `docs/` |
| Code | Structure, sizes and the files named here. Not a line-by-line review |

**Not available:** the conversations from before 20 December (known only through what they left in Git and documents), some older work records that could not be found, and the inside of staging and the live shop. No tests were run for this review. Test results are quoted from the pull request or record named beside them.

## Keeping it current

Reviewed about every three days, from 23 December 2026. Each review:

1. Reads what changed since the last one: commits, pull requests, issues and conversations.
2. Adds or corrects entries **in place**. A lesson that turned out wrong is corrected, not contradicted further down.
3. Adds a line below, also when nothing worth recording was found.

| Review | Covered | Result |
| --- | --- | --- |
| 23 December 2026 | 5 July to 23 December 2026 | First edition |

Lessons that also help the team building the shared storefront are sent to [Complicated-Storefront](https://github.com/WB-DevWorld/Complicated-Storefront), rewritten for that project.
