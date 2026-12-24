# M3–M8 time ledger

> **Closed (2026-12-21).** This ledger measured the M3–M8 authorization that was withdrawn on 2026-12-20. Its last entry is 6 December; later work is not counted here.

Allowance: 72 hours of active work (Frank's authorization, 28 November 2026, section 2).

Rules:
- Count the lead session's wall-clock time while work is in progress. Agents running in parallel inside a block do not add hours.
- CI time counts.
- Time spent waiting for Frank or other people is not counted: answers, approvals, sign-ins, merges, staff testing. Each pause is logged with its reason.
- All times are UTC.

## Budget by phase

| Phase | Budget (h) | Used (h) | Status |
|---|---|---|---|
| 0 Orientation | 3 | 0.55 | done 14:30 |
| 1 Base | 6 | 0 | in progress (#205 CI running) |
| 2 Wave A | 15 | 0 | not started |
| 3 Wave B | 18 | 0 | not started |
| 4 Wave C | 12 | 0 | not started |
| 5 Final | 8 | 0 | not started |
| Reserve | 10 | 0 | — |
| **Total** | **72** | — | |

A phase that runs more than 25% over its budget stops work: report it and propose what to move or drop.

## Work blocks

| # | Start (UTC) | Stop (UTC) | Phase | What was done | Block (h) | Running total (h) |
|---|---|---|---|---|---|---|
| 1 | 2026-11-28 13:57 | 14:30 | 0 | Section 11 complete. Auth and heads confirmed. CI trigger gap fixed by #203 and #204. Batch branch and worktrees created. Four research agents covered the Commerce Bridge, registry, code and design inputs. Staging read-only check. Interface note, lane plan, registry proposals, notice draft, intake §1–3, `CURRENT-WORK` leases. Phase 1 base merge and dev.2 bump in #205, with local gates equal to `master`'s baseline | 0.55 | 0.55 |
| 2 | 2026-11-28 14:30 | 15:20 | 1 + 2 | Wave A contract (#206) written, reviewed and fixed. Six lanes started. #204 and #205 merged. `1.0.0-m3.0-dev.2` built (run 46158700669) and verified. Staging backed up | 0.83 | 1.38 |
| 3 | 2026-11-28 15:30 | 16:10 | 1 + 2 | Lanes resumed. Staging installed (schema 6 → 12, clean). Let's Encrypt certificate on Frank's word. #206 merged. #207 (L1) and #208 (L2a part 1) opened and in review. Guest regression blocked by WooCommerce "Coming soon" | 0.67 | 2.05 |
| 4 | 2026-11-28 20:45 | about 21:20 | 1 + 2 | Agents resumed. #207 and #208 merged after verifier PASS and green CI. #209 (L7), #210 (L5) and #211 (L3) opened. The lead added L3's central CI edits. Frank signed in; the signed-in M2 regression started | 0.58 | 2.63 |
| 5 | 2026-11-30 10:29 | about 11:40 | 1 + 2 | Every agent resumed after a connection drop. Verifier PASS on #209, #210 and #213; #212, #214 and #215 opened. The verifier reported the staging currency change (GHS to USD, not made by this batch). All agents then stopped on the 5-hour usage limit; nothing recorded the stop at the time | 1.18 | 3.81 |
| 5a | 2026-12-03 (separate report session) | — | — | Report-only run on Frank's plan-and-status prompt: `PLAN-AND-STATUS-2026-12-03.md` in Frank's `Claude outputs/m3-m8/`. No code changed | 0.5 | 4.31 |
| 6 | 2026-12-06 12:06 | 15:17 | 1 + 2 | Resumed on Frank's instruction to continue on his own judgement. Read the earlier work chats: the 30 Nov stop was the usage limit, and Frank decided on 4–5 Dec (Commerce Bridge chat) that staging goes back to GHS, done by his staff. `gh` switched back to `wbdevworld`. Merging into the batch branch was refused by the session's permission layer, so #209, #210 and #213 wait for Frank. #214 fixed (package verifier import rule); lanes 2.6 and 2.8 resumed; verifier on #215 and #212; answers to the Bridge's questions written. CI-wide WordPress break found (WP-CLI 3.0) and pinned (#216, #217). Opened or fixed #218 to #223; lead fixed #219's real-database test. Verifier PASS on every open pull request | 3.18 | 7.49 |

## Pauses (not counted)

| Start (UTC) | Stop (UTC) | Waiting for | Reason |
|---|---|---|---|
| 2026-11-28 15:20 | 15:30 | usage limit | Session usage limit; the lanes were stopped and then resumed |
| 2026-11-28 16:10 | 20:45 | Frank's sign-in, then the usage limit | Staff phase waiting for Frank to sign in. All agents stopped on the 5-hour usage limit (reset 20:10 UTC) |
| 2026-11-28 about 21:20 | 2026-11-30 10:29 | network, then Frank's "Try again" | Every agent's connection dropped (ECONNRESET); the work resumed on Frank's word |
| 2026-11-30 about 11:40 | 2026-12-06 12:06 | usage limit, then Frank's reply to the 3 Dec report | All agents stopped on the 5-hour usage limit. Logged late, on 6 Dec. The three ready pull requests and two local lanes were not blocked during this gap |
