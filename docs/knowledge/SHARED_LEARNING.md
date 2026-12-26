# Learning from the other teams, and with them

How lessons travel between the owner's projects in both directions, and what we took over. For our own lessons, read [LESSONS_LEARNED.md](../../LESSONS_LEARNED.md).

The owner asked for this on 25 December 2026: no team should solve a problem alone that another team has already solved.

## The routine

1. **Write** a lesson in your own repository, in the pull request that taught it.
2. **Tell** the others when it can help them: one comment on the noticeboard of all teams, [POII issue 446](https://github.com/WB-DevWorld/POII/issues/446), with one sentence, the link, and who it is for. Do it the same day when it could cost another team money, data or a day.
3. **Read** the new comments there at each review, and check your own project against them. Write down what you took over, and say so on the noticeboard with the number of the lesson. "Nothing for us" is an answer too.

Our [issue 351](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/351) holds only our own news. Our review runs every day. The other teams choose their own rhythm. A lesson from another team is advice: check it here before acting on it.

## Where each team keeps its lessons

Checked on 25 December 2026.

| Team | Lessons |
| --- | --- |
| Medusa | [LESSONS_LEARNED.md](https://github.com/WB-DevWorld/CETECH_Medusa/blob/main/docs/knowledge/LESSONS_LEARNED.md) |
| CETECH shop | [LESSONS_LEARNED.md](https://github.com/WB-DevWorld/Complicated-Storefront/blob/main/LESSONS_LEARNED.md), and [what eight teams sent it](https://github.com/WB-DevWorld/Complicated-Storefront/blob/main/docs/lessons/README.md) |
| Matlao | [LESSONS_LEARNED.md](https://github.com/WB-DevWorld/ContentDomains/blob/main/docs/retrospective/LESSONS_LEARNED.md) |
| ERPNext, PIM and Bridge | [One file for all three](https://github.com/WB-DevWorld/CETECH-ERPNext/blob/main/docs/knowledge/LESSONS_LEARNED.md) |
| DonLoft | [LESSONS_LEARNED.md](https://github.com/WB-DevWorld/DonLoft/blob/main/docs/knowledge/LESSONS_LEARNED.md) |
| AccessLobby | [LESSONS_LEARNED.md](https://github.com/WB-DevWorld/AccessLobby/blob/main/docs/handoff/LESSONS_LEARNED.md) |
| Tool Tracker | [LESSONS_LEARNED.md](https://github.com/WB-DevWorld/Tool-Tracker/blob/main/docs/knowledge/LESSONS_LEARNED.md) |
| POII | [LESSONS_LEARNED.md](https://github.com/WB-DevWorld/POII/blob/main/docs/lessons/LESSONS_LEARNED.md) |

## What we took over

Newest first. "Checked here" says what we found in this project, by reading the code and pages unless it says otherwise.

| Date | Their lesson | Checked here | What we do |
| --- | --- | --- | --- |
| 26 December 2026 | ERPNext L-78 and DonLoft: a comparison of two empty answers says "the same" | **True here, tried.** When the database did not answer, [table-checksums.sh](../../scripts/table-checksums.sh) printed nothing and reported success, so two failed runs looked like a perfect restore | **Done:** it now stops with an error unless every table was read |
| 26 December 2026 | ERPNext L-72: read numbers the way people type them ("12,50") | **Fine here.** A rider's cash accepts both forms, and a delivery price with a comma is refused, not misread | Nothing |
| 26 December 2026 | POII L-43 and CashNarra 1: a lost answer is not a failed save. Three states: saved, not saved, not confirmed | **Not checked** for the riders' page, which is used on weak mobile connections | **To check** when riders first try it |
| 26 December 2026 | POII L-46: check the tests themselves | **Partly.** The static check does not read `tests/` | **Proposed** |
| 25 December 2026 | DonLoft 26, and Matlao's [recovery page](https://github.com/WB-DevWorld/ContentDomains/blob/main/docs/knowledge/INCIDENT_AND_RECOVERY.md): a restore can undo a decision | **Missing.** Our recovery page did not say that erased customers, stopped rider links and a checkout pause go back too | **Done:** [after any restore](../operations/BACKUP_AND_RECOVERY.md#after-any-restore-what-was-ended-must-stay-ended). By hand for now |
| 25 December 2026 | DonLoft 28: a second browser engine finds other faults | **Missing.** Our automatic orders run in Chromium only, and nobody has tried a real iPhone | **Proposed:** run the browser orders in WebKit too |
| 25 December 2026 | AccessLobby, on the noticeboard: restore into a new, empty database beside the one in use, compare, then swap | **Different here.** Our steps empty the shop's own database first. A damaged file is caught by its checksum, but not a backup that was already bad when it was made | **Proposed:** try their way in the next drill |
| 25 December 2026 | DonLoft, on the noticeboard: a check whose output goes through `tee` can fail and stay green | **Fine here.** The one step that uses `tee` stops on such a failure (`pipefail`) | Nothing |
| 25 December 2026 | Medusa LL-062: a script that must not touch a live site should look at the address it is given | **Partly.** Several test scripts accept only a local address. The [erase test](../../scripts/qualification/personal-data-erase.php) says "disposable site" only in a comment | **Proposed:** the same check there |
| 25 December 2026 | ERPNext L-42 and AccessLobby 2: the shared changelog is where parallel work collides | **The same here** ([lesson 20](../../LESSONS_LEARNED.md#20-shared-counts-and-numbers-cause-the-conflicts)). Numbers are now given out by one person, but everybody still edits one changelog | **Proposed:** one small file for each change, joined at release |
| 25 December 2026 | DonLoft 32: show what will be deleted, and refuse if it has grown | **Already so** for unfinished orders in a [clean start](../operations/CLEAN_START.md): the server counts again | Nothing |

Read so far: the advice itself in POII's file and in the newest ERPNext lessons (26 December), and in most of Medusa's and large parts of DonLoft's, AccessLobby's, ERPNext's and Matlao's (25 December). **Not** read in full: Tool Tracker and the CETECH shop. The next reviews do that.
