# Lessons learned

Each lesson names the task it came from, what happened, and what to do. State at 23 December 2026. Pull request numbers are the evidence.

If you read only five: 1, 2, 9, 14 and 21.

## Testing

**1. A fake database proves the call, not the query.**
*Task: date revisions (#214).* The plugin refuses SQL functions it does not know. `GREATEST()` was one, so every revision failed in a real shop while the unit test passed.
*Do:* give every new query one test on a real MariaDB and a real MySQL. CI has a job for this. A new real-database test class also needs its minimum count in two places in [ci.yml](../../.github/workflows/ci.yml).

**2. Place an order in a real shop before calling anything done.**
*Task: upgrade trial, then [#266](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/266).* All CI was green, yet products with a supplier, origin or logistics profile could not be bought. A throwaway shop showed it at once. The same shop then found [#269](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/269), [#270](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/270) and [#272](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/272).
*Do:* for each package, buy one product of each kind on both checkouts, for delivery and pickup, on phone and desktop width.

**3. Test data must look like real data.**
*Task: promised dates (#279, fault 6).* Tests used group ids such as `g-1`. Real ids contain `|`, which the check refused, and the error was swallowed. The shopper saw a date that the order never kept.
*Do:* copy the shape of ids, names and empty values from a real order. Never catch an error without logging it.

**4. Test at the real size.**
*Tasks: [#192](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/192) and [#196](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/196).* A badge made every admin page take 11 to 17 seconds with 18,815 queries. A download passed with 262 rows and failed at about 3,760 products.
*Do:* run list, count, import and export features against a catalogue as big as the real one, and count the queries.

**5. Check the result, not the success message.**
*Task: bulk import (#243, [#256](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/256)).* Undo reported success and changed nothing. An import loaded 22 of 65 rows without complaint.
*Do:* read the data back after every write, and compare rows in with rows applied and rows refused.

**6. Race the code on purpose.**
*Tasks: API writes (#247) and pickup places (#258).* Sending many requests at once showed that `add_option` cannot guard a repeat, and proved that four places sell four times.
*Do:* for anything with a limit or a "once only" rule, test simultaneous requests against a real database.

**7. Test the way back, not only the way forward.**
*Task: upgrade trial from dev.2 to dev.4.* The plugin folder and the database backup had to be restored together. Statuses added later (#260) cannot be read by older versions.
*Do:* rehearse upgrade and restore on a throwaway shop, and compare row counts of every table.

**8. Clocks break tests at night.**
*Task: CI failure at 23:59 (#268).* Orders are accepted until local midnight on purpose. The test assumed otherwise.
*Do:* fix the clock in tests, and include one minute before and after midnight in the shop's time zone.

## Working with WordPress, WooCommerce and databases

**9. Hooks pass whatever they like.**
*Task: add to cart without options (#272).* WooCommerce passed an empty string to a function that demanded an `int`, and the shopper got an error page.
*Do:* accept loose types at the edge of WooCommerce, convert, then use strict types inside.

**10. A cached page is a public page.**
*Tasks: [#221](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/221), [#223](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/223), [#268](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/268) and [#279](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/279) (fault 7).* A stored product page could carry another shopper's place and fee. Separately, a page stored longer than its security token lives cannot load delivery options.
*Do:* keep shopper data out of cacheable pages. Until a fix for old tokens is confirmed in your version, keep page cache life at 10 hours or less.

**11. MariaDB is not MySQL.**
*Tasks: [#234](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/234), [#238](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/238).* `tx_isolation` is gone in MySQL 8, and MariaDB 11.8 changed how transactions see each other's data.
*Do:* never use a server variable without checking both. Expect other plugins to replace the database class.

**12. Nested transactions do not nest.**
*Task: [#233](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/233).* Starting a second transaction silently saved the first.
*Do:* let one layer own the transaction. Have inner code join it.

**13. Page builders duplicate parts of the page.**
*Task: block checkout (#270).* WooCommerce draws the order summary twice, one copy hidden. Our step went into the hidden one.
*Do:* choose the visible element, and check at desktop and phone width.

## Planning and scope

**14. Put something in front of people before building the engine.**
*Tasks: quotes (#82 to [#96](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/96)) and promotions (#116 to [#138](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/138)), against M2 (#140 to [#189](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/189)).* Weeks of engine work are unused. Three days driven by an acceptance list gave the version that people accepted.
*Do:* start with one thing a shopper or staff member can do. Build only the machinery it needs.

**15. Ask the business question first.**
*Task: price hold.* The hold was built in October. In December one question ("hold the price, or show the change?") made it unnecessary.
*Do:* write the question in one sentence, with a recommendation, before designing.

**16. A stack of pull requests is one big pull request.**
*Task: [#116](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/116) to [#138](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/138).* 23 changes depended on each other. When the plan changed, none could be used alone.
*Do:* do not start a third unmerged step. Merge switched off, or stop.

**17. Split large changes by kind.**
*Task: real places (#24).* About 29,750 lines at once were followed by at least five separate faults in two days.
*Do:* data, then admin, then shopper screens. Each with its own test on a shop.

**18. A second line needs an end date.**
*Task: M2 (#190, [#195](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/195), [#248](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/248)).* Each fix was made twice, and each merge brought conflicts.
*Do:* write the merge-back date in the pull request that opens the line.

**19. Never reuse a version number.**
*Task: m2.8.* Two different builds could carry the same number, so "m2.8 is installed" said nothing certain.
*Do:* new content, new number. Record the commit and SHA-256 with it.

## Working in parallel, with people and AI agents

**20. Shared counts and numbers cause the conflicts.**
*Task: December batch.* The feature files rarely collided. Exact totals in tests (tables, switches, classes) did, and each conflict cost another CI run of about an hour.
*Do:* check that required items are present, not how many there are. Keep one person or thread in charge of migration numbers.

**21. Look at the live source, not at notes.**
*Tasks: merge review and staging.* Notes said 14 pull requests, GitHub said 13. A plan assumed staging ran database version 6. It ran 12.
*Do:* before acting, read the live branch, pull request or site version, and write down when you read it.

**22. Say how far you read.**
*Task: project review.* The owner had to ask "is this all there is?" four times, because partial reading was reported as a full review. Files were called missing that were in the archive.
*Do:* list what you opened, what you skipped and why. Search everywhere before writing "missing".

**23. Green work needs someone, or something, watching it.**
*Tasks: [#266](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/266) (seven hours) and the November batch (about three weeks).* Both were ready and nobody was set to notice.
*Do:* when you open a pull request, set the reminder that will merge it or chase it.

**24. Write a stop down when it happens.**
*Task: 30 November.* The work stopped and no record said so. Rebuilding the state took time on 20 December.
*Do:* leave the next step, the branch and the reason in [RUN-STATE.md](../m3-m8/RUN-STATE.md) before ending.

**25. Approvals must be visible where the work is done.**
*Task: staging install of dev.6.* The owner approved in one place. The conversation doing the install could not see it, so they were asked again.
*Do:* pass on the owner's own words with the exact version and site. If an approval names one commit, freeze that commit before asking.

**26. A time in a status file must come from a clock.**
*Task: launch status.* Some entries carried times that were typed, and one lay in the future.
*Do:* take the time from the system when you write. Do not post "no change" every few minutes, because it hides the entries that matter.

## CI and releases

**27. Things you download will change or vanish.**
*Tasks: [#141](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/141), [#199](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/199), [#229](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/229) and [#216](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/216).* The PHP build changed version, then changed content under the same name, then was removed. A new major WP-CLI version also broke a job.
*Do:* host a copy of what you pin, check its checksum, and print the reason when the check fails.

**28. A pull request with no checks looks the same as one that passed.**
*Tasks: [#204](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/204) and [#246](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/246).* Pull requests into the batch and M2 lines ran no CI at first, because only `master` was listed.
*Do:* when you create a long-lived branch, first prove that a deliberately broken pull request goes red.

**29. Limits written for today's size fail tomorrow.**
*Task: [#231](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/231).* A helper accepted at most 1,000 source files. The code went from 997 to 1,008, and every branch failed for a reason that had nothing to do with it.
*Do:* make a limit say its own name and value when it fails.

**30. A false alarm still needs a decision.**
*Task: [#251](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/251).* A security scan flagged a made-up password in CI.
*Do:* show that the value is not real, ask the owner, and record the exception for that case only.

## Data and privacy

**31. Keep "imported", "checked" and "approved" apart.**
*Task: open location database.* A place from an open source is not a place a rider can find.
*Do:* store the state and the source with each record, and show only what fits the purpose.

**32. Check examples for real names.**
*Task: open location database.* Names of real people were found in a code example.
*Do:* use invented names in examples and tests, and scan for real ones before a repository becomes public.
