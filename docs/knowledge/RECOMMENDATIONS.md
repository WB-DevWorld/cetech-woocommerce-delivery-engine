# Recommendations

Advice, not decisions. Anything that touches checkout, prices, payments, permissions, the database or a live shop needs the owner's yes. State at 24 December 2026.

## Before the plugin goes live (January 2027)

| # | Do | Why | Done when |
| --- | --- | --- | --- |
| 1 | Stop adding features to the batch | A moving target cannot be accepted | The list of open batch pull requests is empty |
| 2 | Have staff run the [acceptance list](../../scripts/qualification/m2/acceptance-cases.md) on staging, on their own phones | M2 succeeded this way, and only staging has the real theme, cache and payment plugins | Every row has a result, a person and a version |
| 3 | Rehearse the upgrade and the way back with a copy of the live shop | A staging database was [restored beside its shop](../operations/BACKUP_AND_RECOVERY.md#a-restore-beside-the-running-shop) on 25 December 2026. The live shop's data was never used | Row counts match, and an order works after both |
| 4 | Turn features on one at a time | 29 switches hide which one caused a fault | Each switch has a date and a result |
| 5 | Keep page cache life at 10 hours or less, and clear it after each install | Old stored pages cannot load delivery options (#279) | A day-old page still shows delivery, or the rule is in the install steps |
| 6 | Check what is inside the ZIP | The build script leaves `hq/`, `docs/` and `scripts/` out from the version after `dev.10`. Nobody has opened a ZIP to look yet | The file list of the ZIP holds only what a shop needs |
| 7 | Tag the January version on `master` (the batch was merged on 24 December) | The live version must come from the main line | Tag, checksum and commit are recorded together |

## In the first weeks after

| # | Do | Why |
| --- | --- | --- |
| 8 | Retire the M2 line | It doubles every fix |
| 9 | Remove the saved-quote code and the rest of the promotion code. Decided by the owner on 25 December 2026; it stays switched off until go-live | About 950 KB serves nobody |
| 10 | Host our own copy of pinned PHP and tools | The outside archive broke CI at least three times |
| 11 | Split the WordPress CI job and replace exact totals in tests | This is where parallel work loses the most time |
| 12 | Archive old documents and mark stale ones | New people and agents are sent the wrong way |
| 13 | Name a second reviewer | Every merge into `master` waits for one |

## Later

- **Central delivery service:** start by writing the shared questions and answers ("what can this address get, at what price, by when?"), and test them with one shop. Do not start with the engine.
- **Promotions and returns (#227, [#228](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/228)):** one discount or one policy, in one shop, for one month. Then decide about more.
- **Prices:** real delivery cost data does not exist yet. Record it from the first live order.

## For any project like this one

1. Release something a person can use within the first two weeks.
2. Keep one page that says what is true now, and delete or archive the page it replaces.
3. Keep at most two unmerged steps in a row.
4. Test in a real shop as part of CI, not at the end.
5. Give every long-lived branch, switch and approval an end date or an exact version.
