# Delivery Engine team: launch status (opening reported for 28 December 2026)

**Last updated:** 24 Dec 2026, 19:57 Ghana time (UTC)
**Last checked other teams:** 24 Dec 2026, 19:41
**When the shop opens:** **Monday 28 December 2026**, as the Medusa team reported the owner's word on 24 Dec 17:21 ([CETECH_Medusa issue 52](https://github.com/WB-DevWorld/CETECH_Medusa/issues/52)); we have not had it from the owner directly. It was 26 December before that. The owner's rule of 23 Dec still stands: the shop opens once production passes every test ([Matlao's status](https://github.com/WB-DevWorld/ContentDomains/blob/status/launch-2026-12-26/LAUNCH-STATUS.md), 23 Dec 21:14; [Medusa's status](https://github.com/WB-DevWorld/CETECH_Medusa/blob/claude/project-thread-vemhgr/docs/handover/LAUNCH-STATUS.md)). This replaces the 18:00 decision time this file used before. The storefront team's own targets for today and tomorrow at 18:00 are theirs, as they wrote them.

**The plan for 28 December**, both Matlao and the CETECH shop, as proposed on issue 52: real costs and product approval on 25 and 26 Dec, ERPNext's last production update on Sunday 27, then the opening. Until that update, no order that ERPNext should see goes on production Medusa.
**Overall:** merged, and **tested locally together with Matlao: 29 of 29 checks pass**. **Deployed to staging** (since 23 Dec 21:30; its server code is `ca288fa`, with Medusa 2.24.3, since 24 Dec 03:37; its release endpoint shows `1e249a5` at 16:57, with Medusa PR 81, which our local test passed 29 of 29). **Production Medusa runs `ca288fa` on all three servers since 24 Dec 09:49**, on the owner's yes, with the crash test repeated on it (Medusa team). It still has a Paystack test key and no published products. Its seed ran on 23 Dec 23:51, before PR 50, so the CETECH store address there is still "To be confirmed". On staging the Medusa team, who hold the key, report the delivery check passing, pickup included, and the shopper's half of MoMo passing. Not yet tested on staging: the staff half (Confirm, Reject, refund), which needs a sign-in to staging Admin, and free delivery from GHS 10,000.

This file is on the `status/launch-2026-12-26` branch, with an identical copy in the project folder on the owner's computer, updated in the same round. It is the team's living record: the launch first, then the whole project's pending tasks, decisions, dependencies, blockers and next steps (the **Project record** section). It is refreshed about every 15 minutes, with a check of the other teams' repositories about every 30 minutes. Status words: planned, built, merged, deployed, tested, accepted, production-ready.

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
| Staff guide follows Matlao's delivery policy in force from its opening (written for 26 Dec) (station refusal refunds the GHS 30 too; pickup kept 14 days) | **merged** 23 Dec 12:09 | CETECH_Medusa PR 41 |
| Staging test, part C, follows Matlao's three-step checkout (Bag, Delivery, Pay): delivery choices, GHS 10,000 rule, bus station fields and note, manual MoMo through Confirm, Reject and expiry | **merged** 23 Dec 13:51 | CETECH_Medusa PR 42 |
| One command for the shopper's side of the staging MoMo test (`scripts/check-momo.mjs`): MoMo offered, order placed, waiting screen, early extension refused, bad proof refused, proof accepted, hold running out. Refuses production | **merged** 23 Dec 22:05; passed on a throwaway local Medusa, the hold running out included (cancelled after 16 minutes) | CETECH_Medusa PR 45 |
| Manual MoMo, Medusa side: payment method, hold and extension, proof, staff page, expiry job, settings in both server files, owner's checking hours, beside plan payments (PR 34) | **merged** 23 Dec 10:45 on the owner's approval of `4cd9df3`; released to the `staging` branch | CETECH_Medusa PR 33 |

## Local test with Matlao (not staging)

23 Dec, about 11:35. Matlao's real shop code (ContentDomains `main` `1b92290`, which includes PR 263) ran against a real local Medusa (CETECH_Medusa `main` `82d68a0`), on throwaway databases with a made-up product, a test MoMo account and a pretend Paystack. **29 of 29 checks pass:**

- Delivery: same-day 80, next-day 50, station 30 and pickup 0, each with its title and description. The old flat price is hidden. At GHS 10,000, same-day and next-day are free while station stays 30, and the prices come back below it. Checkout works with each choice.
- MoMo: order placed and stock held, never paid while only authorized. The waiting screen shows the amount and the test account. An early extension is refused, one extension at 4 minutes left works, and a second is refused. Proof is refused without a screenshot. A reused transaction ID is refused.
- Staff Confirm makes Matlao mark the order paid once, with one "Payment received". Staff Reject cancels it and frees the stock. An expired hold is cancelled by Medusa's job and Matlao shows it.

Re-run 23 Dec 17:05 after Matlao changed its shop service (PR 272), on Matlao `517dcdc` with Medusa `3469d6b`: **29 of 29 pass again**.

Re-run 23 Dec 22:34 after Medusa PR 44 (company delivery codes), on Medusa `e1feced` with Matlao `517dcdc`: **29 of 29 pass**, and `check-momo.mjs` steps 1 to 6 pass.

Re-run 24 Dec 02:36 after Medusa PR 49 (a Paystack return page per shop; it touches the MoMo routes' set-up) and Matlao PR 277 (shop descriptions as words): Medusa `76cb4ba` with Matlao `0a5abe9`, **29 of 29 pass**, and `check-momo.mjs` steps 1 to 6 pass.

Re-run 24 Dec 03:08 after Medusa PR 57 (AccessLobby sign-in, off until its key is set) and PR 56 (withdrawn products, two dependency updates): Medusa `d710b04` with Matlao `fdbbec5`, **29 of 29 pass**, and `check-momo.mjs` steps 1 to 6 pass.

Re-run 24 Dec 03:43 after Medusa PR 60 (**Medusa 2.24.3 and vite 8**, merged 03:23 and on staging): Medusa `ca288fa` with Matlao `fdbbec5`, **29 of 29 pass**, and `check-momo.mjs` steps 1 to 6 pass.

Re-run 24 Dec 04:12 after Matlao PR 281 (Medusa's own line amounts): Medusa `ca288fa` with Matlao `27e41a1`, **29 of 29 pass**.

Re-run 24 Dec 04:43 after Matlao PR 280 (prices in cedis or dollars, switched off): Medusa `ca288fa` with Matlao `d30525a`, **29 of 29 pass**.

Re-run 24 Dec 05:47 after Matlao PR 283 (the dollar view, switched off): Medusa `ca288fa` with Matlao `1a75fea`, **29 of 29 pass**.

Re-run 24 Dec 06:51 after Matlao PR 288 (reads the seller the Bridge names, switched off): Medusa `ca288fa` with Matlao `50148c1`, **29 of 29 pass**.

Re-run 24 Dec 16:29 after Medusa PR 81 (a basket with a promotion is worked out again when a payment starts, for every payment method): Medusa `1e249a5` with Matlao `d27ebe0`, **29 of 29 pass**, and `check-momo.mjs` steps 1 to 6 pass. Our baskets have no promotion, so this shows the new check lets them through; a basket with an ended promotion was not tried.

Script and results: `launch-evidence/` on this branch.

## In progress

- The staging test. The Medusa team, who hold the key, report that the delivery check passes, pickup included, and that the shopper's half of MoMo passed (orders 20 and 21). Still to do: the staff half, which needs a sign-in to staging Admin, and the GHS 10,000 check, which needs stock (we asked in CETECH_Medusa issue 52). We checked without the key that staging answers, Admin loads, and the MoMo staff route refuses anyone not signed in.

## Waiting for the owner

- Staging: switched over (23 Dec 21:30), and the Medusa team runs the shopper's tests there. Still needed: someone signed in to staging Admin, for Confirm, Reject and refund, if the Medusa team can't.
- On production, at launch: type the real MoMo account settings and run the seed.

## Needed from other teams

| Team | What | State seen 23 Dec 11:02 |
|---|---|---|
| Matlao (ContentDomains) | Show the delivery choices; MoMo waiting page; a MoMo order is **not paid** until confirmed | **Built** in ContentDomains PR 263 (M-151), **merged** 11:07, and tested locally with Medusa (above). Plan payments (PR 261) merged 10:41 |
| Commerce Bridge | Draft a Sales Order only once a MoMo payment is confirmed | **Merged**: Bridge 0.21.0 (PR 65). Since 12:10 (PR 68) the draft also carries the promised delivery day, from our same-day and next-day option names and the time of payment (staff guide section 4 rules). Checked against our option names: they match |
| ERPNext | Production update to the candidate with PIM 0.30.0 and Bridge 0.23.0 (moved again 24 Dec 03:26, PRs 123–124; Bridge 0.23.0 changes no order, payment or delivery-day code). Where MoMo money lands, since a sister company collects it | Candidate image and runbook **merged** (CETECH-ERPNext PRs 86–89). Launch stock script and rehearsed runbook merged (PR 90). Not deployed yet. The account set-up waits for the owner's accountant |
| Medusa | Keep the old flat delivery option on until Matlao shows the new choices | PRs 32–38 merged, including manual MoMo. Deployed to staging: staging runs `ca288fa` (Medusa 2.24.3) |


**Asked on GitHub, 24 Dec 02:20.** We check for replies every 30 minutes.

| Team | Asked | Link | Reply |
|---|---|---|---|
| Medusa | Confirm the test MoMo account and the seed on staging. Post the staging test results by step. Do the staff half (Confirm, Reject, refund) if someone can sign in to staging Admin. Add stock for the GHS 10,000 check. No key in the issue | [CETECH_Medusa issue 52](https://github.com/WB-DevWorld/CETECH_Medusa/issues/52) | None yet |
| ERPNext | Confirm that the production update covers the delivery-charge account (runbook row 6b, `delivery_income.py`), or that production already has it | [CETECH-ERPNext issue 118](https://github.com/WB-DevWorld/CETECH-ERPNext/issues/118) | **Answered 02:24:** production already has the account, named on the CB store in Medusa, so row 6b is only a check. Not yet proven end to end: the practice order will show it |
| Medusa | PR 60 (Medusa 2.24.3, vite 8) came after the production rehearsal. Will they rehearse again, or launch on the rehearsed version? | [CETECH_Medusa issue 62](https://github.com/WB-DevWorld/CETECH_Medusa/issues/62) | **Closed by us, overtaken:** production moved to `ca288fa` (2.24.3) at 09:49 on the owner's yes, and the crash test was repeated on it. A paid checkout on production is not tested yet: that's the practice order |

What the Medusa team already reports on staging (their live status, 24 Dec 02:18): the delivery check passes, pickup included. The shopper's half of MoMo passed (orders 20 and 21): the 15 minutes, one extension and no second, proof sent, a reused transaction ID refused, and expiry with the stock back. Not yet tested: the staff half, which needs a sign-in to staging's Admin (order 20 waits for it), and free delivery from GHS 10,000, which needs a product with enough stock. **We haven't run these on staging ourselves**, because we have no key.

Open questions to us in the other teams' issues, pull requests and status files: read again 24 Dec 2026 10:19, every repository's main branch and status file. Nothing for the launch is asked of us. The asks for later are under **What other teams need from us**.
## What other teams need from us

- **Matlao:** the Store API for MoMo and delivery is in CETECH_Medusa `docs/handover/MANUAL-MOMO.md` and `MATLAO-STOREFRONT-CONTRACT.md`, rows 4 and 7a.
- **Bridge and ERPNext:** a confirmed MoMo order arrives captured, provider `pp_momo_momo`, with the transaction ID as the payment reference.
- **Bridge, after the launch** (its `docs/JOBS.md`, job 10, B5 to B7: dispatch, tracking, proof of delivery). Their `DELIVERY_ENGINE_FIELDS.md` describes m3.0-dev.2. Since then the plugin has the `cetech-de/v1` REST routes, including changing a shipment's status (writes work from dev.9, on staging since 15:52 with the REST API switch off; below) (PRs 239 and 247, `docs/api/README.md`), and signed events and webhooks (PR 242, `docs/api/EVENTS.md`). These are **on master since 11:30** (PR 287, `d9286874`). Both switches ship off. REST keys on these routes and a real checkout with webhooks on are not proven on a real site. Nothing is on the live shop. **Told the Bridge team in [cetech_commerce_bridge issue 96](https://github.com/WB-DevWorld/cetech_commerce_bridge/issues/96)**, asking what dispatch, tracking and proof of delivery still need. **They answered at 10:26:** both gaps are real. They ask us, first, for a call that sets carrier, tracking number and link (plugin PR 292, merged into the batch 12:19; the Bridge was told); second, an optional `occurred_at` time on the status call; then `proof_method` (`delivery_code` or `none`) on `delivered`, and a write-only delivery code that only the customer sees. Their docs are being corrected (Bridge PR 97). Our answer is on the issue. An optional `occurred_at` on the status call is PR 295, merged into the batch at 14:15; the Bridge was told. The proof method and the delivery code are designed, not built, for after the launch. **Fault found 24 Dec, by a trial of dev.8 on a real WordPress:** every REST call that changes a shipment (status, tracking) answers "No shipment has this id", even for shipments that exist. Reading works. The fault was also in dev.7, which staging ran until 15:52. **Fixed:** PR 299 merged into the batch at 15:06 (`a28936de`), as GitHub shows. Test version **dev.9 is built** (run 51611196795: ZIP built and checked, installed on two throwaway sites, all passed). From dev.9 on, the status, tracking and shipment-creation calls work, tried on a real WordPress. **dev.9 is installed on WooCommerce staging since 15:52**, after a checked backup (reported by the plugin threads): the main pages load, the error log is empty, the database version is 14, and no rollback was needed. Not tested there: orders (they need a staff login) and the API writes. The REST API switch is **off** on staging, so no shipment call can be tried there yet. The Bridge team was told (issue 96, 15:11). The Bridge team was told to wait.
- **ERPNext, after the launch** (its ADR-0012 and `docs/contracts/delivery-hq/README.md`): Delivery HQ. Their contract is a proposal, and the HQ side is ours. **Our contract 0.2 is `hq/contract/delivery-hq-v1.openapi.json`**, merged with PR 288, **on master since 11:30** (PR 287). It has the same seven calls as their 0.1. HQ is off and deployed nowhere. **Told the ERPNext team on [CETECH-ERPNext issue 120](https://github.com/WB-DevWorld/CETECH-ERPNext/issues/120)**, which already asked them about the four changes, the selling company's fields and who fills in the PIM's delivery facts. **They answered at 10:30:** all four changes are fine, and the Bridge will build its HQ client to 0.2. Their contract README now points at our file (CETECH-ERPNext PR 133, merged 10:52). The Bridge's Delivery HQ builders follow 0.2, still off and sending nothing (Bridge PR 99, merged 11:01). Who fills in the product facts is a proposal the owner hasn't confirmed.
- **All teams, product and commerce architecture** (for the owner, not needed before the opening): 26 proposed decision records in CETECH-ERPNext PR 167, with one joining page in Complicated-Storefront PR 143. They wait for the owner.
- **DonLoft** ([DonLoft issue 122](https://github.com/WB-DevWorld/DonLoft/issues/122) and their PR 123, for after the opening): our answer to all ten proposals is posted, with three changes asked for in PR 123. First answers are due Fri 25 Dec 18:00.
- **ERPNext team, product rules for every kind of product** ([CETECH-ERPNext issue 157](https://github.com/WB-DevWorld/CETECH-ERPNext/issues/157), for after the opening): **our answer is posted** (24 Dec 18:07), with five points marked as the owner's to decide and no dates promised. Their text is due Fri 25 Dec 18:00. Our delivery data for every kind of product followed there, with eight proposals: **not agreed yet**, objections due Fri 25 Dec 18:00.
- **Storefront:** D1 to D3, below.


### The storefront team's requests (Complicated-Storefront)

Their list is `docs/plan/REQUESTS-TO-TEAMS.md`. D1 to D3 are ours. **Our answers: [docs/plan/DELIVERY-ANSWERS.md](https://github.com/WB-DevWorld/Complicated-Storefront/blob/main/docs/plan/DELIVERY-ANSWERS.md)** on their main branch (from PR 19, merged).

| Request | State |
|---|---|
| D1: the same Ghana delivery prices for the CETECH shop | Waits for the owner's answer. **Needed by Sat 26 Dec, 18:00** (storefront, [issue 285](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/285), 24 Dec 18:31); different prices would be set at Medusa, with no change to the shop's code |
| D2: delivery abroad | A proposal, waiting for the owner |
| D3: goods that can't be sent abroad | A draft |

Checked on a throwaway local Medusa at `6a3b246`, not staging:
- Every delivery choice shows on the "CETECH Next.js shop" channel, with either `cb` or `cetech` as the seller. Matlao's channel is unchanged.
- If CETECH is the seller, its "CETECH store" location still has the address "To be confirmed", and the seed doesn't fill it.
- `flat-delivery.ts` switches the old GHS 30 option off for every channel at once. The storefront has been asked to hide it on their side until then.
- The CETECH store address: [CETECH_Medusa PR 50](https://github.com/WB-DevWorld/CETECH_Medusa/pull/50) makes the seed fill it with the CETECH Ghana address. **Merged** 24 Dec 02:27 (`342e7e5`), on the owner's approval of 02:21 to merge pending pull requests. That approval doesn't confirm the address, so the seed is not to be run on production for it until the owner does.
- The storefront's first working shop (their PR 14, merged 01:47) shows the delivery choices Medusa offers for the basket. It lists no payment methods for the CETECH shop yet, so manual MoMo isn't offered there. If they add it, they need the MoMo waiting screen (`/store/momo/...`) as Matlao has. Since their PR 24 (merged 02:38), it offers Medusa's real delivery choices and never the old flat GHS 30 one, which it recognises by its code. That matches our option codes.

## Risks

- If manual MoMo can't pass the staging test before the shop opens, open without it (its settings left empty). Paystack, including its own Mobile Money, still works.
- Medusa doesn't check the time of day. Staff apply the 3:00 pm, 1:00 pm and 5:00 pm cut-offs (staff guide, section 4).
- On staging, only the delivery check and the shopper's half of MoMo are tested (by the Medusa team). The staff half (Confirm, Reject, refund) and free delivery from GHS 10,000 are not.
- Production runs Medusa 2.24.3 since 09:49, with its crash test repeated. Our delivery and MoMo checks passed on it locally; a paid checkout on production isn't tested yet.
- Every paid delivery choice (GHS 80, 50 or 30) needs a delivery-charge account for Consolidated Businesses in ERPNext. Without it, the Bridge holds those orders for a person. ERPNext has a script for it (`delivery_income.py`, CETECH-ERPNext PR 97, merged 13:35); it has to be run on production with the update.

## WooCommerce Delivery Engine plugin (this repository)

Not part of the launch (now reported for 28 December). Tagged release authority stays as in `docs/STATUS_CURRENT.md`. Open work continues on its own branches and is unaffected.

- PR 269 (pickup orders check out in every shop setup; pickup hours on at activation): **merged** 13:14, as GitHub shows.
- PR 270 (delivery address step on the block checkout; refused checkouts logged): **merged** 13:24, as GitHub shows. The batch thread reports that dev build dev.6 is built and passed its upgrade trial on a throwaway shop. Its full CI run 51343234629 on `batch/m3-m8-2026-11` passed, as GitHub shows. PR 271 (docs) is merged. The owner said yes at 14:41 to backing up the WooCommerce staging site and installing dev.6. Reported by the threads doing it: dev.6 is installed on WooCommerce staging after a checked backup. Its checkout still needs a logged-in staff test.
- PR 272 fixes the error page shown when a product with options is added to the cart without choosing them. Merged into the batch (reported by the batch thread). It is in dev.7.
- PRs 274, 275, 276 (safer bulk command-line tools), 277 (mobile layouts and pickup day), 278 (customers confirm a changed delivery price), 280 (four storefront faults), 281, 282 and 283 (lessons documents): merged into the batch. PR 279 is merged too. dev.7 is **built**, with all checks passed, from `d83a5aa0`. It passed on WordPress 7.2 with WooCommerce 11.4.1, with all eight faults fixed (batch thread report). It is not installed on staging: the owner has been asked. PR 284: a draft waiting for an owner decision.
- dev.7 was installed on WooCommerce staging at 02:21 (replaced by dev.9 at 15:52), after a checked backup, on the owner's approval. No errors have been logged since. Order, pickup and email tests have not been run: they need a staff login (reported by the plugin threads).
- PRs 284 and 286: merged into the batch. PR 284 (its option chosen by the coordinator, not the owner) passed all its checks. It isn't in dev.7, so it goes in the next package. PR 289 (the record of the dev.7 staging install): merged.
- PR 287 brought the batch into master: **merged 11:30** (`d9286874`) on the owner's decision, after a second account's approval and eight green checks. The January plugin version, the delivery API, events and the Delivery HQ code are on master. Nothing was installed on staging or the live shop. PR 291 (knowledge base) merged into the batch at 11:31, as GitHub shows. As GitHub shows at 12:24: PRs 292 (tracking by REST), 294 (docs: master holds the January version) and 293 (an unused field removed from a form handler) **merged** into the batch at 12:19, 12:22 and 12:37. PRs 297 (a documentation check on every pull request), 295 (the real delivery time when a report arrives late) and 298 (version 1.0.0-m3.0-dev.8) **merged** into the batch at 13:34, 14:15 and 14:15, as GitHub shows. The batch thread is building dev.8 with 292 and 295. PR 296 (steps to install Delivery HQ on a test server) **merged** at 14:41. The owner is asked before dev.8 goes on staging. PR 287's checks on master all passed.
- **Fault found 24 Dec, by a trial of dev.8 on a real WordPress:** every REST call that changes a shipment (status, tracking) answers "No shipment has this id", even for shipments that exist. Reading works. The fault was also in dev.7, which staging ran until 15:52. The fix is PR 299 (with version dev.9), open, 10 checks passed and 1 running at 15:04. dev.9 is not built yet; no dev.8 or dev.9 package is published on GitHub. The Bridge team was told to wait.
- PR 288: the first part of the central delivery service, for after the launch. It has its storage and web address, is switched off and runs nowhere. Merged into the batch, so it goes to master with 287.

## Project record (whole project, read 24 Dec 2026 10:19)

### Pending tasks
- **Launch (Medusa):** the staff half of MoMo on staging (Confirm, Reject, refund) and free delivery from GHS 10,000; the practice order end to end, which also proves the delivery-charge account in ERPNext.
- **Plugin:** on staging, dev.9 is installed; still to test are orders (staff login) and the API writes, which need the REST API switch on. PR 301 (records the dev.9 package and its staging install) **merged** at 16:18 (`9be334c0`). PR 302 (Delivery HQ rules for flammable, fragile, oversize and battery goods; HQ stays off) **merged** into the batch at 18:50, all 12 checks passed. PR 303 (delivery data for every kind of product, and services and downloads can be bought without a delivery choice when the delivery settings cover the whole shop) **merged** into the batch at 19:43, all 12 checks passed. Open at 19:57, checks running, none failed: PR 304 (Delivery HQ: a limit on pieces for a delivery class, and a new mark), PR 305 (where product pictures and papers live, and lesson 43) and PR 306 (what the teams agreed on product and delivery data). The batch's own checks on `9be334c0` **all passed** (11 of 11, as GitHub shows). PRs 291 to 294 merged. A Delivery HQ test site: the owner offered a staging server and has the list of what it needs; no decision yet, not needed for the launch. Then the next package, with PR 284. Staff-login tests of dev.7 on WooCommerce staging (orders, pickup, emails).
- **After the launch:** the plugin side of the Bridge's asks on issue 96: tracking by REST (PR 292) and `occurred_at` (PR 295), merged into the batch; working from dev.9 (fix PR 299), on staging with the REST API switch off, then `proof_method` and a customer-only delivery code (designed, not built). The owner's confirmation of who fills in the PIM's delivery facts (issue 120). Also the storefront's D2 and D3, and the Dependabot upgrades left until after the 26th.

### Decisions
- 23 Dec: launch on Medusa first; the WooCommerce plugin is not in this launch.
- 23 Dec: delivery choices and prices (same-day 80, next-day 50, station 30, pickup 0, Greater Accra), free same-day and next-day from GHS 10,000 before 1 pm, and manual MoMo, all by the owner.
- 23 Dec, 21:54 and 24 Dec, 02:21: the owner approved building and merging what doesn't need them, and merging pending pull requests for 8 hours (until about 10:21 on 24 Dec). That didn't confirm the CETECH store address.
- PR 284's option was chosen by the coordinator, not the owner.
- 24 Dec, 12:03: the owner stopped AccessLobby sign-in for the Delivery Engine. Nothing is planned for it on our side.
- 24 Dec, 09:34: the owner approved updating production Medusa to `ca288fa` (Medusa 2.24.3), with one repeated crash test (Medusa team's status). That settles issue 62.

### Dependencies
- Medusa team: staging key and Admin sign-in for the staff half; issue 52 (stock for the GHS 10,000 check, results by step).
- ERPNext team: launch products and stock in production Medusa. Their production update is done: PIM 0.30.0 and Bridge 0.23.0 since 24 Dec (their PR 134).
- Matlao: its release `27e41a1` on matlao.com, which our 29 checks passed with Medusa `ca288fa`.
- AccessLobby: no production release during the Dokploy maintenance.

### Blockers
- **Needs the owner:** the GO to open the shop, once production passes every test; a sign-in to staging Admin for the staff half, if the Medusa team can't; the production MoMo settings, typed by the owner, and the seed; the CETECH store address before the seed runs for it; the storefront's D1 and D2; nothing more on the plugin right now.
- **Needs another team:** an answer on Medusa issue 52. After the launch: the owner on who fills in the PIM's delivery facts (CETECH-ERPNext issue 120).

### Next steps
1. Keep the 15- and 30-minute rounds, re-testing when delivery or MoMo code merges.
2. Once production passes every test, on the owner's GO: production MoMo settings and seed, the delivery check from outside (`scripts/check-delivery.mjs`), the practice order, then the delivery-charge account check.
3. After the launch: act on the ERPNext and Bridge answers (issues 120 and 96), then D2 and D3.

## Update log

- 24 Dec 19:57: plugin PR 303 merged into the batch (all checks passed). PRs 304, 305 and 306 open, checks running, none failed. The teams' 26 proposed architecture decisions (CETECH-ERPNext PR 167) wait for the owner; none is needed before the opening.
- 24 Dec 19:41: plugin PRs 303, 304 and 305 have one check left each, none failed. No new comment on our issues. The storefront added visit counting without personal data and a new theme, in its own code. No change touches Medusa's delivery or MoMo code; staging Medusa unchanged; no re-test. Issue 52 and Bridge issue 96: no new replies. Storefront D1 still waits for the owner (needed by Sat 26 Dec 18:00).
- 24 Dec 19:24: plugin PRs 303, 304 and 305 still open with checks running, none failed. Nothing new from the owner.
- 24 Dec 19:08: our issue 285: the storefront's and Matlao's questions on delivery facts by product are answered (18:37); nothing else waits there. Our answer to DonLoft's ten proposals is posted (their issue 122). Plugin PRs 303, 304 and 305 open, checks running. PIM 0.33.0 and Bridge 0.27.1 released. No change touches Medusa's delivery or MoMo code; staging Medusa unchanged; no re-test. Issue 52 and Bridge issue 96: no new replies.
- 24 Dec 18:52: plugin PR 302 merged into the batch (all checks passed). PRs 303 and 304 open, checks running. Our delivery data for every kind of product is posted on CETECH-ERPNext issue 157 with eight proposals, for the teams to question by Fri 25 Dec 18:00. Storefront D1 still waits for the owner (needed by Sat 26 Dec 18:00).
- 24 Dec 18:35: our issue 285: the storefront's three questions were answered at 18:19. They now need the owner's Ghana delivery prices (D1) by Sat 26 Dec 18:00. Their 17:27 questions on delivery facts by product, and Matlao's of 17:54, are being answered as part of CETECH-ERPNext issue 157. The storefront lets the owner set how customers pay for delivery (its PR 126, off). PIM 0.32.0 and Bridge 0.27.0 are released, as ERPNext candidates. Staging Medusa unchanged. No change touches Medusa's delivery or MoMo code, so no re-test. Issue 52 and Bridge issue 96: no new replies.
- 24 Dec 18:18: our answer on CETECH-ERPNext issue 157 (product rules for every kind of product) is posted, with five points left to the owner and no dates promised. Plugin PR 302 (Delivery HQ rules for marked goods, HQ still off) is open into the batch with one check running. Storefront D1 still waits for the owner.
- 24 Dec 18:03: no change to the 28 December plan, and nothing new on issue 52 since 17:24; that plan asks nothing of this team. The storefront merged its own checkout work (its PR 122: the rider is paid for delivery, two companies in one basket, discounts), in its code only. Other changes are product facts, off. No change touches Medusa's delivery or MoMo code, so no re-test. Bridge issue 96: no reply. Storefront D1 still waits for the owner.
- 24 Dec 17:44: title and opening line now say 28 December, as reported by the Medusa team on issue 52, not yet from the owner directly. The branch keeps its name, since other teams link to it. Nothing new from the owner.
- 24 Dec 17:29: issue 52 has replies at last. ERPNext production gets one more update just before the opening, and no order that ERPNext should see goes on production Medusa until then. At 17:21 the Medusa team gave the owner's word: **opening Monday 28 December**, both shops, with the ERPNext update proposed for Sunday 27. Storefront D1 still waits for the owner; nothing new on it. Other changes are product facts and payment drafts in the Bridge and PIM, off. No change touches delivery or MoMo code, so no re-test. Bridge issue 96: no reply.
- 24 Dec 17:12: no change since 24 Dec 16:57. Nothing new from the owner.
- 24 Dec 16:57: the batch checks on `9be334c0` all passed. Staging Medusa now reports `1e249a5` (with PR 81), which our 16:29 local test passed. The storefront rebuilt its basket and checkout, switched off (its PR 105), and shows accounts on staging. Other changes are product facts for the PIM and Bridge, off. Nothing touches Medusa's delivery or MoMo code, so no re-test. Issue 52 and Bridge issue 96: no new replies.
- 24 Dec 16:40: batch checks on `9be334c0`: 9 passed, none failed, one (WordPress and WooCommerce) still running. Nothing new from the owner.
- 24 Dec 16:30: Medusa merged PR 81, which works out a basket with a promotion again when any payment starts, MoMo included. I re-ran the local test on `1e249a5`: 29 of 29 pass, and the MoMo check passes. Plugin PR 301 merged; none is open, and the batch checks are running. The storefront now shows delivery cost and time on the product page (its PR 110). Issue 52: no reply. Bridge issue 96: our dev.9 note; no Bridge reply since.
- 24 Dec 16:08: **dev.9 installed on WooCommerce staging at 15:52**, after a checked backup. Pages load, the error log is empty, and the database is at version 14. Orders and the API writes are not tested, and the REST API switch is off there. PR 301 now records the install too, and its checks are running again. Nothing new from the owner.
- 24 Dec 15:53: dev.9 on WooCommerce staging is approved, not installed yet. PR 301 passed all its checks and is open. The Bridge fixed one refused order holding back the drafts after it (its PR 106, main). Other changes are rehearsal scripts and storefront docs. No change touches delivery or MoMo code, so no re-test. Issue 52: no reply.
- 24 Dec 15:36: the owner approved one trim of the shared staging build cache, used only while space is short. It has not been reported done. dev.9 is still waiting for the owner's install yes, so staging stays on dev.7. PR 301 has one check still running.
- 24 Dec 15:21: fix PR 299 merged into the batch at 15:06, as GitHub shows. dev.9 built and checked (run 51611196795), not installed; staging stays on dev.7 until the owner's yes. The Bridge was told, and its notes on our fields now match (its 25dd310). PR 301 (records dev.9) is open. Medusa and other teams hold staging builds while space is short (AccessLobby issue 367). No change touches delivery or MoMo code, so no re-test. Issue 52: no reply.
- 24 Dec 15:04: fix PR 299 (dev.9) still has one check running. No new test version is published. Nothing new from the owner.
- 24 Dec 14:49: plugin PR 296 merged into the batch; fix PR 299 (dev.9) has one check left. The Bridge team says nothing of theirs calls our write routes yet; their sending part comes after the launch, switched off. We told them not to rely on the writes until the fix merges. The teams are agreeing one storage plan for the shared staging server (AccessLobby issue 367). No change touches delivery or MoMo code, so no re-test. Issue 52: no reply.
- 24 Dec 14:33: **correction:** a trial of dev.8 on a real WordPress showed that every REST call that changes a shipment (status, tracking) answers "No shipment has this id", even for shipments that exist. Reading works. dev.7 on staging has the same fault. Fix PR 299 (dev.9) is open, with checks running. The Bridge team was told to wait.
- 24 Dec 14:18: removed 18:00 as the launch decision time. The shop opens once production passes every test, by the owner's word recorded by Matlao and Medusa.
- 24 Dec 14:17: **matlao.com runs the launch version `27e41a1` since 13:23, with payments off** (Matlao's status). The Matlao and Medusa status files say that, on the owner's word of 23 Dec, there are no fixed clock times: the shop opens once the production servers pass every test, even after 26 December. That would replace the 18:00 decision in this file, and the coordinator is checking it. Plugin PRs 295 and 298 merged into the batch, and dev.8 is being built. Nobody asked us for anything new. No change touches delivery or MoMo code, so no re-test. Issue 52: no reply.
- 24 Dec 14:01: plugin PRs 295 and 296 are green and open; PR 298 (dev.8) has one check still running. Nothing new from the owner.
- 24 Dec 13:45: plugin PR 297 merged into the batch; PR 298 (dev.8) is in checks, and 295 and 296 are green. Medusa reports production alerts confirmed and an encrypted backup restored. ERPNext put PIM 0.31.0 and Bridge 0.26.0 on staging (production stays on the launch versions). Nobody asked us for anything new. No change touches delivery or MoMo code, so no re-test. Issue 52: no reply.
- 24 Dec 13:28: plugin PRs 295 and 297 have one check each still running; 296 has all checks passed. Nothing new from the owner.
- 24 Dec 13:13: **production Medusa runs `b5fb68a`** since 13:04 (only documents, tests and check scripts differ from `ca288fa`, by the Medusa team). Teams freed space on the shared staging server, and builds may go on. The storefront opened checkout on its staging with Paystack test payments and turned sign-in on there. The Bridge has staff sign-in with AccessLobby (off). Nobody asked us for anything new. No change touches delivery or MoMo code, so no re-test. Issue 52: no reply. Plugin PRs 295 to 297 in checks; dev.8 follows.
- 24 Dec 12:56: plugin PR 296 has all checks passed, 295 has 3 still running, and 297 (documentation check in CI) is new. Nothing new from the owner.
- 24 Dec 12:41: plugin PR 293 merged into the batch; 295 and 296 have checks running. The Bridge released 0.25.0 (main, not production). ERPNext's ADR-0015 (staff sign in with AccessLobby through the Bridge) asks nothing of us. The rest are Medusa and storefront docs and switched-off storefront features. No change touches delivery or MoMo, so no re-test. Issue 52: no reply.
- 24 Dec 12:24: plugin PRs 292 (tracking by REST) and 294 merged into the batch, and the Bridge was told. PRs 293, 295 (`occurred_at`) and 296 (Delivery HQ install steps) are open. The owner offered a staging server for a Delivery HQ test site; no decision yet.
- 24 Dec 12:09: ERPNext's contract README links our HQ contract on master (their PR 139), and their runbook records the production update as done. The Bridge merged one payment for a basket with goods of two companies to main (not in production 0.23.0). Nobody asked us for anything new. No change touches delivery or MoMo code, so no re-test. Issue 52: no reply. The owner stopped AccessLobby sign-in for the Delivery Engine (12:03).
- 24 Dec 11:53: GitHub shows plugin PR 291 merged into the batch at 11:31, and PR 292 open with 10 checks passed and one running. Nothing new from the owner.
- 24 Dec 11:37: **plugin PR 287 merged into master at 11:30** (`d9286874`), on the owner's decision. I corrected ERPNext issue 120 and Bridge issue 96: the HQ contract, REST routes and events are on master now. **ERPNext production runs PIM 0.30.0 and Bridge 0.23.0** (their PR 134). The Bridge corrected its notes on our fields (its 501eed6). No change touches delivery or MoMo code, so no re-test. Issue 52: no reply.
- 24 Dec 11:20: no change. Plugin PR 287 waits for the owner's decision on the older master rule, and 291 and 292 wait with it. Nothing new from the owner.
- 24 Dec 11:05: plugin PR 287 was approved by a second account and is green. An older master protection rule still blocks it, and the owner decides. ERPNext's contract README now points at our HQ 0.2 (their PR 133), and the Bridge's HQ builders follow it (Bridge PR 99, off). Medusa took the staging address out of its public test guide (docs only). No change touches delivery or MoMo code, so no re-test. Issue 52: no reply.
- 24 Dec 10:48: we answered the Bridge on issue 96. `occurred_at` is built and tested locally, and its pull request follows PR 292. Plugin PRs 291 and 292 wait for their checks, and 287 waits for its review. Nothing new from the owner.
- 24 Dec 10:34: **production Medusa runs `ca288fa` (Medusa 2.24.3) since 09:49**, on the owner's yes, with its crash test repeated, so I closed issue 62. ERPNext accepted our HQ contract 0.2 (issue 120). The Bridge listed what B5 to B7 need (issue 96): tracking by REST first (our PR 292), then a time on status changes, a proof method and a customer-only delivery code. Since 10:00: Medusa and storefront docs and display changes, and Bridge trade prices and categories (off). Nothing touches delivery or MoMo, so no re-test. Issue 52: no reply.
- 24 Dec 10:22: corrected: the Bridge's B5 to B7 and Delivery HQ are already built in the batch branch (REST routes and shipment status, PRs 239 and 247; signed events, PR 242; HQ contract 0.2, PR 288). Told the ERPNext team on issue 120 and the Bridge team on issue 96, with the limits: batch only, switched off, not proven on a real site, nothing on the live shop.
- 24 Dec 10:19: read every team's main branch and status file for asks of us. Nothing for the launch. For later: Delivery HQ (ERPNext says we own its contract) and status updates and events for the Bridge (B5 to B7). Added the whole-project record and a copy on the owner's computer.
- 24 Dec 10:00: Medusa merged PR 61 (a speed test, not shop code; staging still runs `ca288fa`). The storefront merged eight PRs on designs, search, quick order and lists, none touching delivery or payment. No re-test needed. Medusa issues 52 and 62: no new replies. Plugin PR 287 waits for its review. Nothing new from the owner.
- 24 Dec 09:44: no change. Plugin PR 287 waits for its review. Nothing new from the owner.
- 24 Dec 09:29: the storefront merged four PRs (business customer prices, a new design, sales channels on shop records, and a note on where earlier orders are). None changes the delivery choices or payment methods, so no re-test. No other team changed anything. Staging Medusa still runs `ca288fa`. Medusa issues 52 and 62: no new replies. Plugin PR 287 waits for its review. Nothing new from the owner.
- 24 Dec 09:12: no change. Plugin PR 287 waits for its review. Nothing new from the owner.
- 24 Dec 08:57: the storefront merged eight PRs (designs, search, picture uploads, and PR 44: the seller shown at payment, ERPNext's rate, and a basket check before paying). None changes the delivery choices or payment methods, so no re-test. No other team changed anything. Staging Medusa still runs `ca288fa`. Medusa issues 52 and 62: no new replies. Plugin PR 287 waits for its review. Nothing new from the owner.
- 24 Dec 08:40: no change. Plugin PR 287 waits for its review. Nothing new from the owner.
- 24 Dec 08:25: corrected the top line and the Medusa row: staging runs `ca288fa`, not `6a3b246`. The storefront merged seven PRs at 08:14–08:22, including checkout sign-in and saved addresses (PR 43) and whole-order tests on staging's Medusa version (PR 37). None changes delivery choices or payment, so no re-test. Medusa issues 52 and 62: no new replies. Plugin PR 287 waits for its review. Nothing new from the owner.
- 24 Dec 08:08: no change. Plugin PR 287 waits for its review. Nothing new from the owner.
- 24 Dec 07:53: no new commits in the other teams' repositories since 07:21. Staging Medusa still runs `ca288fa`. Medusa issues 52 and 62: no new replies. Plugin PR 287 waits for its review. Nothing new from the owner.
- 24 Dec 07:36: no change. Plugin PR 287 waits for its review. Nothing new from the owner.
- 24 Dec 07:21: no new commits in any of the other teams' repositories since 06:52. Staging Medusa still runs `ca288fa`. Medusa issues 52 and 62: no new replies. Plugin PR 287 waits for its review. Nothing new from the owner.
- 24 Dec 07:04: no change. Plugin PR 287 waits for its review. Nothing new from the owner.
- 24 Dec 06:52: Matlao merged PR 288 (reads the seller the Bridge names, off), which touches its shop service, so I re-ran the local test: 29 of 29 pass. Also: the Bridge notes several sellers on Matlao (off), and AccessLobby clears page caches when sign-in settings change. Medusa issues 52 and 62: no new replies. Plugin PR 287 waits for its review. Nothing new from the owner.
- 24 Dec 06:32: plugin PR 287 passed all eight required checks at `77e9b423` and waits for one review from a second person. Nothing new from the owner.
- 24 Dec 06:17: the PIM released 0.31.0 and the Bridge 0.24.0 (packing and delivering orders, several sellers, dollar orders and more, all off). ERPNext names them as the next candidate for staging only, **after** the launch: production's launch update stays on PIM 0.30.0 and Bridge 0.23.0 (their PR 127). No Medusa or Matlao change touching delivery or MoMo, so no re-test. Medusa issues 52 and 62: no new replies. Nothing new from the owner.
- 24 Dec 06:00: no change. Nothing new from the owner.
- 24 Dec 05:48: Matlao merged PR 283 (dollar view, off), which touches its shop service, so I re-ran the local test: 29 of 29 pass. The Bridge merged dollar orders (PR 83) and several sellers per product (PR 88) to main, both off and not in the launch candidate. Medusa issues 52 and 62: no new replies. Plugin PR 288 merged into the batch; 287 re-runs its checks, ready for review around 07:30.
- 24 Dec 05:28: no change. Nothing new from the owner.
- 24 Dec 05:13: the Medusa team hasn't answered issues 52 and 62. Their live status says they mean to launch `ca288fa` (Medusa 2.24.3), with no new rehearsal recorded. Matlao's release commit is now `27e41a1`, which our 04:12 test passed 29 of 29 with `ca288fa`. Since 04:44: Bridge quantity prices at Medusa (off) on main, and Matlao help and reporting changes. No delivery or MoMo change, so no re-test. Plugin PR 287 passed all eight checks and will run them again.
- 24 Dec 04:56: plugin PR 287's last required check is expected around 05:00. Nothing new from the owner.
- 24 Dec 04:44: Matlao merged PR 280 (cedis or dollars, off), which touches its shop service and checkout, so I re-ran the local test: 29 of 29 pass. On issue 62 the ERPNext team posted their Bridge check against staging on 2.24.3; the Medusa team hasn't answered. Issue 52: no reply. The Bridge merged PR 80 (packs at Medusa, off) to main, which is not in the launch candidate.
- 24 Dec 04:24: plugin PR 287 checks expected to finish around 04:45. Nothing new from the owner.
- 24 Dec 04:13: Matlao merged PR 281, which changes how its shop reads Medusa's line amounts in delivery and MoMo, so I re-ran the local test: 29 of 29 pass. The Bridge merged PR 79 (shipped and delivered from Medusa, off) to main at 03:56. It is not in the 0.23.0 launch candidate, which was made before. ERPNext's runbook now names one update to 0.30.0 and 0.23.0. Medusa issues 52 and 62: no replies yet. Plugin PR 287 checks still running.
- 24 Dec 03:52: plugin PR 289 merged; PR 287 is ready, with its checks running, then needs a second person's review; PR 288 passed its checks and waits for 287. Nothing new from the owner.
- 24 Dec 03:45: asked the Medusa team whether they will rehearse the production update again on Medusa 2.24.3 or launch on the rehearsed version (issue 62).
- 24 Dec 03:44: Medusa merged PR 60, which moves Medusa to 2.24.3 and vite 8 (now on staging, `ca288fa`). I re-ran the local test: 29 of 29 pass, and the MoMo check passes. ERPNext's launch candidate is now PIM 0.30.0 with Bridge 0.23.0, whose changes are all switched off and touch no order or payment code. The PIM added "Can it be sent abroad?" (D49). Medusa issue 52: no reply yet. Plugin PR 284 merged into the batch, for the next package.
- 24 Dec 03:20: plugin PR 286 merged into the batch; 284 on its last check; 289 checks running; 287 stays a draft. Nothing new from the owner.
- 24 Dec 03:09: Medusa issue 52 has no reply yet. Medusa merged PR 57 (customer sign-in, off) and PR 56 (withdrawn products, two dependency updates), both near our code, so I re-ran the local test: 29 of 29 pass, and the MoMo check passes. The storefront now offers the real delivery choices and hides the old flat one. Also: ERPNext ADR-0014 (several sellers per product) and a runbook for part-delivered lines; Matlao: plans only with real money in live mode. Staging Medusa runs `76cb4ba`.
- 24 Dec 02:48: plugin section brought up to date (284 and 286 open, 287 a draft, 288 waits for 287). No answer yet from the owner on the Ghana prices, delivery abroad or the CETECH store address.
- 24 Dec 02:37: ERPNext answered issue 118: production already has the delivery-charge account. Medusa issue 52 has no reply yet. Medusa merged PR 49 (Paystack return page per shop) and Matlao PR 277 (shop text), both touching code near delivery and MoMo, so I re-ran the local test: 29 of 29 pass, and the MoMo check passes. Plugin dev.7 is on WooCommerce staging. Also: PIM 0.30.0; ERPNext ADR-0013 on fulfilment in the Bridge (for after launch); the storefront merged checkout fixes and pages. Staging Medusa still reports `6a3b246`.
- 24 Dec 02:27: merged CETECH_Medusa PR 50 (`342e7e5`, all checks green) on the owner's 02:21 approval. The address itself is not confirmed, so the seed is not to run on production for it until it is. The merge releases to staging.
- 24 Dec 02:20: asked the Medusa team for help with the staging test (issue 52) and ERPNext to confirm the delivery-charge account (issue 118). Recorded what Medusa already reports from staging. No open questions to us found in the other teams' repositories.
- 24 Dec 02:16: Complicated-Storefront PR 19 merged; linked our delivery answers page. No answer yet from the owner on D1, delivery abroad, the CETECH store address (PR 50) or installing dev.7. Still waiting for the staging key.
- 24 Dec 02:02: opened CETECH_Medusa PR 50 (the CETECH store gets the CETECH Ghana address; not merged, waits for the owner on D1). Corrected the staging commit: it runs `6a3b246`. Since 01:31, the storefront merged its first working shop with checkout (PR 14), which uses Medusa's delivery choices and offers no MoMo yet, plus categories (15) and search (16). The Bridge added its shop contract and optional wholesale VAT (off). The PIM added voice notes (off). ERPNext added a set-up script for a US-dollar company. None changes Medusa delivery or MoMo, so no re-test. Still waiting for the staging key.
- 24 Dec 01:57: added the storefront team's requests D1 to D3, with our answers in Complicated-Storefront PR 19. Plugin dev.7 is built with all checks passed and PR 279 is merged; not installed on staging. Still waiting for the staging key.
- 24 Dec 01:45: no change. Plugin dev.7 checks still running at last report. Staging Medusa unchanged. Still waiting for the staging key.
- 24 Dec 01:30: the plugin dev.7 source passed on WordPress 7.2 with WooCommerce 11.4.1; its full checks are still running. Since 01:01 only the PIM changed: two photo features, both off to start (PRs 88, 94). No delivery or MoMo code changed, so no re-test. Staging unchanged. Still waiting for the staging key.
- 24 Dec 01:15: plugin PRs 281 and 282 merged into the batch; dev.7 is being built from `d83a5aa0`, checks running. Staging Medusa unchanged. Still waiting for the staging key.
- 24 Dec 01:01: since 00:31, the Bridge and the PIM only pointed their agent notes to the shared lessons, and the PIM tidied a report (PR 93). No delivery or MoMo code changed, so no re-test. Plugin unchanged since 00:45. Staging unchanged (`6a3b246`). Still waiting for the staging key.
- 24 Dec 00:45: plugin PR 283 merged into the batch. Staging Medusa unchanged. Still waiting for the staging key.
- 24 Dec 00:31: plugin PR 278 merged into the batch; PR 284 is a draft for an owner decision. Since 00:01, the Bridge added the first part of "Delivery HQ" (PR 77). It holds settings and a preview, sends nothing and doesn't touch orders, so it is for after launch. Also: the Bridge shows product words per place (off by default), the PIM made pages plainer and added two switched-off features, and Medusa and ERPNext added lessons documents. Staging runs `6a3b246` (docs only since `e1feced`). No delivery or MoMo code changed, so no re-test. Still waiting for the staging key.
- 24 Dec 00:16: plugin PR 276 merged into the batch. Staging Medusa unchanged. Still waiting for the staging key.
- 24 Dec 00:01: since 23:31, the Medusa team fixed plain http behind the load balancer (PR 46). The Bridge simplified its store app pages, and the PIM made pages plain and added a pricing option that is off by default (PRs 86, 89). None touches delivery or MoMo, so no re-test. Plugin PR 283 opened. Staging unchanged (`e1feced`). Still waiting for the staging key.
- 23 Dec 23:45: plugin PR 282 opened. Staging Medusa unchanged. Still waiting for the staging key.
- 23 Dec 23:31: plugin PR 280 merged into the batch. Since 23:01: the Bridge sends packed sizes and weights to WooCommerce shops, off until ticked (PR 78). The PIM hides cost on price floors (PR 84). ERPNext added product set-up script fixes (PRs 109, 111). None touches Medusa delivery or MoMo, so no re-test. Staging unchanged (`e1feced`). Still waiting for the staging key.
- 23 Dec 23:15: plugin PR 277 merged into the batch. Staging Medusa unchanged. Still waiting for the staging key.
- 23 Dec 23:01: plugin PR 274 merged into the batch. Since 22:30, ERPNext proposed a "Delivery HQ" design and API contract (ADR-0012, PR 107, documents only). It matters for the central delivery engine planned after launch, not for the 26th. ERPNext also added a PIM readiness script (PR 105), and the PIM added a pricing option that is off by default (PR 87). No delivery or MoMo code changed, so no re-test. Staging unchanged (`e1feced`). Still waiting for the staging key.
- 23 Dec 22:45: plugin PR 275 merged into the batch; eight faults found on WordPress 7.2 / WooCommerce 11.4.1 are being fixed before dev.7. Staging Medusa unchanged. Still waiting for the staging key.
- 23 Dec 22:35: Medusa PR 44 merged at 22:14 (it also fixes delivery codes when a company is renamed), and staging runs it (`e1feced`). I re-ran the local test: 29 of 29 pass, and the MoMo check passes. Test machines stopped. Since 22:06 the Bridge, PIM and ERPNext added public-safety checks for keys, the Bridge merged one plugin for any WooCommerce shop (PR 71), and ERPNext added scripts that are not part of the launch. Plugin PR 278 is open. Still waiting for the staging key.
- 23 Dec 22:17: the local check of the MoMo hold running out passed: with no proof, the order expired after 16 minutes. Test machines stopped. Plugin PRs 274–277 are open. Still waiting for the staging key.
- 23 Dec 22:06: built and merged `check-momo.mjs` (CETECH_Medusa PR 45, all checks green), so part B of the staging test runs in one command once the key is there. Since 21:31 the Medusa team merged PR 43 (files in a bucket for several servers; not MoMo or delivery), and staging now runs it (`a3e17d2`). Plugin PR 272 is in the batch; dev.7 is in progress. Still waiting for the staging key.
- 23 Dec 21:46: corrected the lines that still said staging wasn't switched over. Checked without the key: staging runs the `staging` branch head (`3469d6b`), Admin loads, and the MoMo staff route exists and refuses anyone not signed in. Waiting for the key.
- 23 Dec 21:31: **staging Medusa is switched over.** Its release endpoint now reports `3469d6b`, which is Medusa main with delivery choices and manual MoMo. The staging test can start once the owner shares the staging publishable key and confirms the test MoMo settings and seed. Steps in Medusa Admin need someone signed in. Since 21:01: PIM 0.29.1 (PR 81, pictures only) and the ERPNext candidate is now PIM 0.29.1 with Bridge 0.22.0 (PRs 101–103). None touches delivery or MoMo.
- 23 Dec 21:15: no change. Staging Medusa still reports release "unknown", not switched over.
- 23 Dec 21:01: since 20:31, the Bridge released 0.22.0 (PR 69; a shared store for product pictures and documents, off until switched on), and ERPNext moved its launch candidate to PIM 0.29.0 with Bridge 0.22.0 (PRs 99–100). Bridge 0.22.0 doesn't change order, payment or delivery-day code, so the MoMo capture wait from 0.21.0 and the delivery-day rules stay as checked. AccessLobby added a production set-up script. Staging Medusa still not switched over.
- 23 Dec 20:45: no change. Staging Medusa still reports release "unknown", not switched over.
- 23 Dec 20:31: since 20:00 only the PIM changed: release 0.29.0 (PR 80), with the media work from today. It doesn't touch delivery or MoMo. The ERPNext launch candidate named PIM 0.28.0, so whether 0.29.0 goes in is ERPNext's call. Staging Medusa still not switched over.
- 23 Dec 20:15: no change. Staging Medusa still reports release "unknown", not switched over.
- 23 Dec 20:00: no changes in any team's repository since 19:30. Staging Medusa still not switched over.
- 23 Dec 19:45: no change. Staging Medusa still reports release "unknown", not switched over.
- 23 Dec 19:30: no changes in any team's repository since 19:01. Staging Medusa still not switched over.
- 23 Dec 19:15: no change. Staging Medusa still reports release "unknown", not switched over.
- 23 Dec 19:01: since 18:30 only the PIM changed: PR 79 adds pictures for each colour or version. It doesn't touch delivery or MoMo. Staging Medusa still not switched over.
- 23 Dec 18:45: no change. Staging Medusa still reports release "unknown", not switched over.
- 23 Dec 18:30: since 18:00 only AccessLobby changed (outside-app approval, switched off), nothing for the shop. Staging Medusa still not switched over.
- 23 Dec 18:15: no change. Staging Medusa still reports release "unknown", not switched over.
- 23 Dec 18:00: no changes in any team's repository since 17:30. Staging Medusa still not switched over.
- 23 Dec 17:45: no change. Staging Medusa still reports release "unknown", not switched over.
- 23 Dec 17:30: since 17:00 only Matlao changed: PR 274 records the slow-shop decision, docs only. Staging Medusa still not switched over.
- 23 Dec 17:15: no change. Staging Medusa still reports release "unknown", not switched over.
- 23 Dec 17:05: Matlao merged PR 272, which changes its shop service (one slow store no longer holds up the shop). I re-ran the local test on Matlao `517dcdc` with Medusa `3469d6b`, and 29 of 29 pass. The test machines are stopped again. Also since 16:31: Matlao merged PRs 269 and 271 (pages) and the PIM merged PR 78 (media per shop). Staging Medusa still not switched over.
- 23 Dec 16:45: no change. Staging Medusa still reports release "unknown", not switched over.
- 23 Dec 16:31: no changes in any team's repository since 16:00. Staging Medusa still not switched over.
- 23 Dec 16:15: no change. Staging Medusa still reports release "unknown", not switched over.
- 23 Dec 16:00: since 15:31, ERPNext merged PR 98 (documents and pictures) and AccessLobby merged CNS-001 (switched off). Neither touches the shop. Staging Medusa still not switched over.
- 23 Dec 15:45: plugin PR 272 waits for the owner's approval. Staging Medusa still not switched over.
- 23 Dec 15:31: since 15:01 only AccessLobby changed (developer tools), nothing for the shop. Plugin PR 272 still open. Staging Medusa still not switched over.
- 23 Dec 15:15: no change. Staging Medusa still reports release "unknown", not switched over.
- 23 Dec 15:01: plugin dev.6 installed on WooCommerce staging (thread report), and plugin PR 272 is open. No changes in the other teams' repositories since 14:31. Staging Medusa still not switched over.
- 23 Dec 14:45: the WooCommerce staging backup and dev.6 install have started on the owner's yes and are not finished. Staging Medusa still not switched over.
- 23 Dec 14:31: plugin dev.6 full CI passed (run 51343234629) and PR 271 merged, both confirmed on GitHub. Since 14:01 only AccessLobby changed, with nothing for the shop. Staging still not switched over.
- 23 Dec 14:16: no change. Staging still reports release "unknown", not switched over.
- 23 Dec 14:01: since 13:31, ERPNext merged `delivery_income.py` (PR 97), the account for delivery charges that our paid delivery choices need; added to Risks. Matlao merged a release-tooling fix (PR 270). No delivery or MoMo code changed, so no re-test was needed. Staging still not switched over.
- 23 Dec 13:52: the staging test now walks Matlao's three checkout steps (PR 42, merged). Plugin dev.6 passed its upgrade trial on a throwaway shop and its CI is still running (batch thread report). Staging still not switched over.
- 23 Dec 13:31: since 13:01, Matlao split its checkout into three steps (PR 267). It changes only Matlao's web pages, not the calls my local test checks against Medusa, so no re-test was needed; Matlao's own web tests cover it. ERPNext merged stock and price tools (PRs 94–96). Plugin PR 270 merged. Staging still not switched over.
- 23 Dec 13:16: plugin PR 269 merged, PR 270 open, waiting for its checks. Staging still not switched over.
- 23 Dec 13:01: since 12:30, only ERPNext changed, by updating its status copy (PR 93). No delivery or MoMo changes anywhere. Staging still not switched over.
- 23 Dec 12:45: no change. Staging still reports release "unknown", not switched over.
- 23 Dec 12:31: since 12:00, the Bridge merged PR 68, which sets the promised delivery day from our option names. I read its rules and they match ours, so no change is needed. The PIM merged PRs 76 and 77. No delivery or MoMo code changed, so no re-test was needed. Staging is still not switched over.
- 23 Dec 12:15: no change. Staging still reports release "unknown", not switched over.
- 23 Dec 12:11: since 11:33, Matlao merged its shop policies for 26 Dec (PR 254) and Promote changes (PR 268), and the Bridge merged order-change handling (PR 67). None of these touch the delivery or MoMo code, so no re-test was needed. The staff guide now follows Matlao's delivery policy (PR 41, merged). Staging still not switched over.
- 23 Dec 11:45: corrected the 11:48 and 11:40 times written ahead of the clock; the test was at 11:37 and the other-team check at 11:33. Local test machines stopped. Staging still not switched over.
- 23 Dec 11:37: local test, Matlao against Medusa: 29 of 29 pass on both `main`s. Since 11:02: Matlao merged PR 263 (delivery and MoMo). Medusa merged PR 39 (MoMo never cancels a captured order) and PR 40 (delivery price check). ERPNext merged PRs 91 and 92 (prices, product loader). Staging is still not switched over.
- 23 Dec 11:16: no change. Staging still reports release "unknown", so it hasn't been switched over and the staging test hasn't started.
- 23 Dec 11:03: checked every team. Staging not yet switched over, so the staging test hasn't started. Matlao merged plan payments (PR 261); its delivery and MoMo work (PR 263) is still open.
- 23 Dec 10:50: PR 33 (manual MoMo) merged on the owner's approval and released to the staging branch.
- 23 Dec 10:40: the owner confirmed no named MoMo checker is needed for the 26th.
- 23 Dec 10:36: PR 33 CI green at `4cd9df3`.
- 23 Dec 10:33: first status. PR 36 merged. PR 33 updated with PR 34, CI running. Read every team's repository.
