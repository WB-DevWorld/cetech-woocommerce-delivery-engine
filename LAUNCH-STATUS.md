# Delivery Engine team: status for the 26 December 2026 launch

**Last updated:** 23 Dec 2026, 10:55 Ghana time (UTC)
**Last checked other teams:** 23 Dec 2026, 10:45
**Overall:** built, not yet tested on staging. Ready for the 26th only after the owner approves CETECH_Medusa PR 33 and staging passes the test in `docs/handover/STAGING-TEST-DELIVERY-AND-MOMO.md` (CETECH_Medusa).

This file is on the `status/launch-2026-12-26` branch only. It is refreshed about every 15 minutes, with a check of the other teams' repositories about every 30 minutes. Status words: planned, built, merged, deployed, tested, accepted, production-ready.

## What this team owns for the launch

The launch sells on the Matlao shop through Medusa, not through WooCommerce. This team's part is in **CETECH_Medusa**:

1. **Delivery choices** (CM-031): same-day and next-day in Greater Accra, delivery by bus to an Accra station for outside Accra, and free pickup at CETECH Ghana. Free same-day and next-day delivery from GHS 10,000.
2. **Manual MoMo** (CM-033): the order is held for 15 minutes, with one extension. The shopper gives a transaction ID and a screenshot, then staff confirm or reject.
3. **The staff guide and staging test** for both.

The WooCommerce Delivery Engine plugin itself is **not used for this launch**. Its state is at the end of this file.

## Done

| Item | State | Where |
|---|---|---|
| Delivery choices and pickup address | **merged** 23 Dec 10:03 | CETECH_Medusa PR 32 |
| Staff guide (MoMo checks, refunds by hand, delivery cut-offs) and step-by-step staging test | **merged** 23 Dec 10:29 | CETECH_Medusa PR 36 |
| Manual MoMo, Medusa side: payment method, hold and extension, proof, staff page, expiry job, settings in both server files, owner's checking hours, updated with PR 34 (plan payments) | **built**, CI green end to end at `4cd9df3` (commerce, image; owner-gate waits for the owner) | CETECH_Medusa PR 33 |

## In progress

- None. Next: the staging test, once the owner has switched staging over.

## Waiting for the owner

- Approval comment on PR 33's latest commit (it changes payments).
- Staging: switch the `medusa` service to the `staging` branch, set test MoMo settings, and run the seed. The staging test can't start before this.
- On production, at launch: type the real MoMo account settings and run the seed. Name who checks MoMo payments on 26 December. It is Boxing Day, but customers are promised a check within the hour.

## Needed from other teams

| Team | What | State seen 23 Dec 10:45 |
|---|---|---|
| Matlao (ContentDomains) | Show the delivery choices; MoMo waiting page; a MoMo order is **not paid** until confirmed | **Built** in ContentDomains PR 263 (M-151), checks green, open. It covers all three, and the form survives signing in again |
| Commerce Bridge | Draft a Sales Order only once a MoMo payment is confirmed | **Merged**: Bridge 0.21.0 (PR 65) |
| ERPNext | Production update to the candidate with PIM 0.28.0 and Bridge 0.21.0. Where MoMo money lands, since a sister company collects it | Candidate image and runbook **merged** (CETECH-ERPNext PRs 86–89). Not deployed yet. The account set-up waits for the owner's accountant |
| Medusa | Merge PR 33 after the owner's approval. Keep the old flat delivery option on until Matlao shows the new choices | PR 34 (plan payments) merged; PR 33 updated to sit beside it |

## What other teams need from us

- **Matlao:** the Store API for MoMo and delivery is in CETECH_Medusa `docs/handover/MANUAL-MOMO.md` and `MATLAO-STOREFRONT-CONTRACT.md`, rows 4 and 7a.
- **Bridge and ERPNext:** a confirmed MoMo order arrives captured, provider `pp_momo_momo`, with the transaction ID as the payment reference.

## Risks

- PR 33 not approved by Thursday 24 Dec, 18:00: launch without manual MoMo. Paystack, including its own Mobile Money, still works.
- Medusa doesn't check the time of day. Staff apply the 3:00 pm, 1:00 pm and 5:00 pm cut-offs (staff guide, section 4).
- Nothing in this file has been tested on staging yet.

## WooCommerce Delivery Engine plugin (this repository)

Not part of the 26 December launch. Tagged release authority stays as in `docs/STATUS_CURRENT.md`. Open work continues on its own branches and is unaffected.

## Update log

- 23 Dec 10:55: PR 33 CI green at `4cd9df3`.
- 23 Dec 10:50: first status. PR 36 merged. PR 33 updated with PR 34, CI running. Read every team's repository.
