# Lessons learned

The one list of lessons for this project. Each entry gives the context, the challenge, the root cause, what we did, the outcome, what we learned and what we recommend. Newest review: 27 December 2026.

If you read only five: [1](#1-a-fake-database-proves-the-call-not-the-query), [2](#2-place-an-order-in-a-real-shop-before-calling-anything-done), [9](#9-hooks-pass-whatever-they-like), [14](#14-put-something-in-front-of-people-before-building-the-engine) and [21](#21-look-at-the-live-source-not-at-notes).

## How to read and add entries

**Certainty** is on every entry:

- **Verified**: the event and its cause are visible in Git, a pull request, a CI run, a test record or the current code.
- **Assumed cause**: the event is verified, but the cause is our reading of it.
- **Reported**: taken from working conversations or notes that nobody can check any more in Git.

**Adding a lesson.** Use the seven headings below, link the evidence, and give the next free number. Correct an old entry in place when it turns out wrong. Never renumber, because other pages point to these numbers. Do not add a lesson that could be written about any project without having happened here. Then add a line to the review table in [docs/knowledge/README.md](docs/knowledge/README.md). The rules are in [DOCUMENTATION_MAINTENANCE.md](DOCUMENTATION_MAINTENANCE.md).

| Theme | Lessons |
| --- | --- |
| [Testing](#testing) | 1 to 8, 33, 40 to 42, 50, 65, 66, 77, 79, 82 to 85, 93 |
| [WordPress, WooCommerce and databases](#wordpress-woocommerce-and-databases) | 9 to 13, 43, 46 to 48, 51, 56, 87 to 91, 94 to 97 |
| [Planning and scope](#planning-and-scope) | 14 to 19, 62, 92 |
| [Working in parallel, with people and AI agents](#working-in-parallel-with-people-and-ai-agents) | 20 to 26, 34, 35 |
| [CI and releases](#ci-and-releases) | 27 to 30, 36 |
| [Data, privacy and documentation](#data-privacy-and-documentation) | 31, 32, 37 to 39, 45, 52, 53, 54, 55, 57, 58, 78 |

## Testing

### 1. A fake database proves the call, not the query

**Certainty:** Verified ([#214](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/214)).

- **Context:** Staff can publish a new version of a delivery date rule.
- **Challenge:** Every revision failed in a real shop while its unit test passed.
- **Root cause:** The plugin refuses SQL functions it does not know. The query used `GREATEST()`. The unit test used a fake database that accepted anything.
- **Action:** The query was changed and a test on a real database was added.
- **Outcome:** Revisions save. CI runs database tests on MariaDB 11.4 and 11.8 and MySQL 8.4.
- **What we learned:** A fake checks that a call was made, not that a database would accept it.
- **Recommendation:** Give every new query one test on a real MariaDB and a real MySQL. A new real-database test class needs its minimum count in two places in [ci.yml](.github/workflows/ci.yml). See [TESTING_STRATEGY.md](docs/engineering/TESTING_STRATEGY.md).

### 2. Place an order in a real shop before calling anything done

**Certainty:** Verified ([#266](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/266), [#269](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/269), [#270](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/270), [#272](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/272)).

- **Context:** The batch passed every CI job and was about to be installed on staging.
- **Challenge:** Products with a supplier, origin or logistics profile could not be bought at all.
- **Root cause:** The automated tests covered each part. None of them bought such a product from start to finish.
- **Action:** A throwaway shop was set up and orders were placed in a browser.
- **Outcome:** It showed the fault at once, and then three more: pickup refused, an address step hidden on desktop, and an error page at add to cart. All four are fixed.
- **What we learned:** Checkout faults sit between parts, where unit tests use stand-ins.
- **Recommendation:** For each package, buy one product of each kind on both checkouts, for delivery and pickup, on phone and desktop width.

### 3. Test data must look like real data

**Certainty:** Verified ([#279](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/279), fault 6; fixed in [#280](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/280)).

- **Context:** The promised delivery date is saved on the order.
- **Challenge:** The shopper saw a date, and the order never kept it.
- **Root cause:** Real delivery group ids contain `|`, which a check refused. The tests used ids such as `g-1`. The error was swallowed.
- **Action:** The check was widened, and orders were placed again on both checkouts.
- **Outcome:** The date is saved on the order and the shipment.
- **What we learned:** Convenient test values hide the shape of real ones.
- **Recommendation:** Copy the shape of ids, names and empty values from a real order. Never catch an error without logging it.

### 4. Test at the real size

**Certainty:** Verified ([#192](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/192), [#196](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/196)).

- **Context:** M2 was accepted on a test site and then used with the full catalogue.
- **Challenge:** Every admin page took 11 to 17 seconds. A catalogue download that had passed with 262 rows failed at about 3,760 products.
- **Root cause:** A menu badge checked every product on every admin page, with 18,815 queries. The download was never tried at the real size.
- **Action:** The count moved to a scheduled job (m2.5) and the download was repaired (m2.6).
- **Outcome:** The badge reads a stored number.
- **What we learned:** Acceptance on a small shop says nothing about a large one.
- **Recommendation:** Run list, count, import and export features against a catalogue as big as the real one, and count the queries.

### 5. Check the result, not the success message

**Certainty:** Verified ([#243](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/243), [#256](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/256)).

- **Context:** Staff can import settings in bulk and undo the import.
- **Challenge:** Undo reported success and changed nothing. One import loaded 22 of 65 rows without complaint.
- **Root cause:** The code reported that a job had run, not what it had changed.
- **Action:** Undo now restores the earlier records and reports restored, skipped and failed. Every CSV row is accounted for.
- **Outcome:** An undo that is not complete says so and exits with an error on the command line.
- **What we learned:** "Finished" and "worked" are different results.
- **Recommendation:** Read the data back after every write, and compare rows in with rows applied and rows refused.

### 6. Race the code on purpose

**Certainty:** Verified ([#247](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/247), [#258](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/258)).

- **Context:** API clients repeat requests, and pickup places have a daily limit.
- **Challenge:** Two requests at the same moment could both get through.
- **Root cause:** WordPress `add_option` is not safe against simultaneous requests.
- **Action:** A unique key in the database replaced it. The API was tested with 240 racing requests on 40 keys, pickup with ten shoppers on four places.
- **Outcome:** One answer per key, and four orders for four places.
- **What we learned:** A "once only" rule is only as good as the lock below it.
- **Recommendation:** For anything with a limit or a once-only rule, test simultaneous requests against a real database.

### 7. Test the way back, not only the way forward

**Certainty:** Verified ([RUN-STATE.md](docs/m3-m8/RUN-STATE.md), upgrade trial of 23 December).

- **Context:** An upgrade from dev.2 to dev.4 moves the database from version 12 to 14.
- **Challenge:** Nobody had tried to return to the old version.
- **Root cause:** Migrations only go forward, and older code cannot read statuses that newer code writes ([#260](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/260)).
- **Action:** Upgrade and restore were rehearsed on a throwaway shop with real browser orders. Row counts were compared table by table.
- **Outcome:** Restoring the plugin folder **and** the database backup together brought everything back.
- **What we learned:** The older plugin on the newer database looks fine until someone uses a new status.
- **Recommendation:** Rehearse both directions, and compare the row counts of every table. See [BACKUP_AND_RECOVERY.md](docs/operations/BACKUP_AND_RECOVERY.md).

### 8. Clocks break tests at night

**Certainty:** Verified ([#268](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/268), [#281](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/281)).

- **Context:** CI runs at any hour.
- **Challenge:** A test failed at 23:59 UTC and passed when repeated.
- **Root cause:** Orders are accepted until local midnight on purpose. The test expected a two-minute deadline to run into the next day.
- **Action:** The affected tests now wait for the new day.
- **Outcome:** The failure has not come back in the runs we saw.
- **What we learned:** A test that uses the real clock tests a different thing every hour.
- **Recommendation:** Fix the clock in tests, and include one minute before and after midnight in the shop's time zone.

### 33. A test that no job runs looks like cover

**Certainty:** Verified by reading [phpunit.xml](phpunit.xml), [phpunit.real-db.xml](phpunit.real-db.xml) and [ci.yml](.github/workflows/ci.yml) on 24 December 2026.

- **Context:** Four real-database test classes prove repairs COR-004 to COR-007: catalogue identity, catalogue apply, bulk claims and scoped settings.
- **Challenge:** They never ran. The default suite excluded their groups, the real-database suite did not list them, and no CI job started their own configuration files.
- **Root cause:** Each new database test has to be registered by hand in more than one place. These were run once, by hand, when the repairs were made (assumed).
- **Action:** On 24 December they joined the real-database suite on all three database servers, each with a minimum number of tests, so that a skipped class fails the job.
- **Outcome:** The repairs still hold: all 31 tests pass on MariaDB 11.4 and 11.8 and on MySQL 8.4. The tests themselves had two faults, seen on the first run elsewhere: one gave its helper process only part of the database settings, and two asked a question that only MariaDB answers.
- **What we learned:** "There is a test for that" is not the same as "that is tested".
- **Recommendation:** Register a database test in the same pull request that adds it. Have CI fail when a test class belongs to no suite that runs; that check is still missing.

### 40. A documented field can be empty for everyone

**Certainty:** Verified ([#295](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/295)).

- **Context:** The API publishes `delivered_at` for each shipment, and we told another team to rely on it.
- **Challenge:** It was always empty. No code ever filled the column.
- **Root cause:** The column, the API field and the contract test were made from the data model. The tests accepted "a time or null", so null passed every time.
- **Action:** Every change to delivered now stores the time, and a correction clears it. The other team was told.
- **Outcome:** Found while answering that team's request, before anyone used the field. Older deliveries stay empty.
- **What we learned:** A contract test proves the shape of a field, not that anything writes it.
- **Recommendation:** For each field you publish, have one test that performs the real action and then reads the value.

### 41. A stand-in must change values the way the real thing does

**Certainty:** Verified on a real WordPress, 24 December 2026.

- **Context:** The API writes had many unit tests, all passing. They ran against stand-ins for WordPress's request classes.
- **Challenge:** On a real WordPress every write answered 404, from 22 to 24 December, in every package since [#247](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/247).
- **Root cause:** WordPress turns the id in the URL into a number before our code runs. The stand-in left it as text, and the code accepted only text.
- **Action:** The stand-in now converts typed values as WordPress does. CI also sends the three writes to a real WordPress (`scripts/qualification/rest-shipment-writes.php`).
- **Outcome:** With the corrected stand-in, 26 existing tests failed before the fix and pass after it.
- **What we learned:** A stand-in repeats its author's assumptions, so the tests agree with the mistake.
- **Recommendation:** Give every new API route one check on a real WordPress before calling it done.

### 42. A setting for the whole shop reaches products nobody pictured

**Certainty:** Verified by tests and by completed orders in a throwaway shop on 24 December 2026. The cause is assumed. Virtual variations were tried the same day. Online payment wasn't.

- **Context:** Delivery settings can be made once for the whole shop. While listing the delivery facts for all 146 kinds of product, we came to services and downloads.
- **Challenge:** A product marked *Virtual* was asked for a delivery option. Had it passed the basket, the last check would still have refused the order, together with everything else in it.
- **Root cause:** The question "is this shipped at all?" was asked only where no option was found. The one test with such a product covered that case only.
- **Action:** The question is now asked first, on the product page, in the basket and in the last check, with a test for each.
- **Outcome:** Such a product is sold without a delivery choice, alone or with goods that are delivered. Virtual variations, left out at first, had one more fault: the location fields stayed on the page.
- **What we learned:** A list of every kind of product finds faults that a list of features does not.
- **Recommendation:** Test each rule for the whole shop with a product that it should leave alone, and follow the order to the last check.

### 50. Test the shopper's plain path, with no help

**Certainty:** Verified on a throwaway shop (WordPress 7.2, WooCommerce 11.4.1), 25 December 2026.

- **Context:** The product page asks for a place. The checkout asks for the full address.
- **Challenge:** A shopper who did just that could not order, on either checkout. Our order tests had passed.
- **Root cause:** Our test script knew the plugin. It saved the address on the cart item or pressed a small link before ordering, as no shopper would. Unit tests confirmed that a refusal was given, and nobody asked whether it should be.
- **Action:** An audit placed orders like a stranger and found it at once. The checkout now uses the typed address, and the tests type an address and press *Place order*, nothing else.
- **Outcome:** Testing this way then found a second fault in the first repair: signed-in customers with a saved address were refused once on the block checkout. It found an older one too: an option priced only for a wider area was shown and then refused.
- **What we learned:** A test written by someone who knows the workaround tests the workaround.
- **Recommendation:** Keep order tests for each checkout that do only what the page asks for: a guest, a signed-in customer, the chosen place, another place, a changed price.

### 77. A search and replace also changes the test that should catch it

**Certainty:** Verified ([#354](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/354), `488564a7`).

- **Context:** Returns raised the database version from 15 to 16, and the number stands in many checks.
- **Challenge:** The longest CI job failed at its last step, after all its 634 cases had passed. Two later branches had copied the fault.
- **Root cause:** One replacement changed every 15. One of them was the number of a stop signal (SIGTERM), not a database version. The test double held the same number and changed with it, so the quick test still passed.
- **Action:** Both numbers were put back, and the branches were joined on the repaired one.
- **Outcome:** The joined branch passed all checks in one run.
- **What we learned:** A test that repeats the number of the code moves along with it.
- **Recommendation:** When a version number changes, read each changed line instead of replacing all of them. Name a constant after its meaning, such as `signal.SIGTERM`.

### 79. A link to "the page that fixes it" must follow the data, not the default

**Certainty:** Verified on a throwaway shop, 26 December 2026.

- **Context:** Another system shows staff why a product can't be published, with a button to the WordPress page that puts it right.
- **Challenge:** Every unit test passed, but on a real shop the button opened the wrong delivery setup. The product used the shop's warehouse setup, which was empty, and the link opened the default one, which was fine.
- **Root cause:** The test shop had one setup, so "the default" and "the one this product uses" were the same.
- **Action:** The answer now names the setup that the product uses, and the link opens that one. The check on the real shop looks for it.
- **Outcome:** The same product now leads to the setup that is empty.
- **What we learned:** A wrong link is worse than none: staff find a page where everything looks right.
- **Recommendation:** Test each "fix it" link with two of everything, where only one is broken.

### 93. We checked their example, not their idea

**Certainty:** Verified in code and with unit tests, 27 December 2026. The page is off by default, and the live shop does not run the plugin yet.

- **Context:** On 26 December we read the ERPNext team's lesson about numbers as people type them. We checked their example, "12,50", on the riders' cash field, and wrote "Fine here".
- **Challenge:** Matlao and CashNarra then reported "12 50", with a space. Our field read that as 1250.
- **Root cause:** The field removed every space first and looked at the number afterwards. After that, an unclear amount and a clear one look the same. Our own tests held "1 200.50", which is right, and nothing with a space in a wrong place.
- **Action:** A space now counts only between thousands. "1 200.50" passes. "12 50" is refused, and the rider reads how to write it. The highest amount, which is what the customer owes, stays as a second guard.
- **Outcome:** Eight unclear forms are now in the test, beside the ones that must pass.
- **What we learned:** "Fine here" was written after one example. The lesson was about all the ways people type a number.
- **Recommendation:** Check an input before you tidy it. When you take over a lesson, write down three more cases of the same kind and try those too.

## WordPress, WooCommerce and databases

### 9. Hooks pass whatever they like

**Certainty:** Verified ([#272](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/272)).

- **Context:** A shopper opens a bare add-to-cart link for a product with options.
- **Challenge:** The shop showed a critical error page.
- **Root cause:** WooCommerce passed an empty string to a function that demanded an `int`.
- **Action:** The value is accepted loosely, then converted.
- **Outcome:** The shop asks the shopper to choose an option.
- **What we learned:** Strict types are right inside our code and wrong at its edge.
- **Recommendation:** Accept loose types on every WordPress and WooCommerce hook, convert, then use strict types inside.

### 10. A cached page is a public page

**Certainty:** Verified ([#221](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/221), [#223](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/223), [#268](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/268), and fault 7 in [#279](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/279)). WP Rocket has not been checked.

- **Context:** Shops store ready-made product pages to be fast.
- **Challenge:** A stored page could carry another shopper's place and fee. Separately, a page kept longer than 12 to 24 hours held an expired security token and could not load delivery options.
- **Root cause:** Personal values were printed into the page, and WordPress tokens expire.
- **Action:** A page with personal values stays out of the cache, and dates come by a separate request. Public reads now also accept a guest whose browser says that the request came from this site.
- **Outcome:** On a throwaway shop with WP Super Cache, no shopper's place reached a stored page.
- **What we learned:** Ask of every value in a page: "may a stranger see this tomorrow?"
- **Recommendation:** Keep shopper data out of pages that can be stored. Check with the shop's real cache plugin.

### 11. MariaDB is not MySQL

**Certainty:** Verified ([#234](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/234), [#238](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/238), [#241](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/241), [#251](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/251)).

- **Context:** The plugin was tested on MariaDB only.
- **Challenge:** Guarded checkout writes failed on MySQL 8.
- **Root cause:** The variable `tx_isolation` is gone in MySQL 8. MariaDB 11.8 also changed how transactions see each other's data. Some sites replace the database class with a `db.php` file.
- **Action:** The code reads both names, supports the replaced class, and CI runs three database versions.
- **Outcome:** The same tests pass on all three.
- **What we learned:** "MySQL compatible" covers the language, not the behaviour under load.
- **Recommendation:** Check every server variable on both. Expect other plugins to replace the database class.

### 12. Nested transactions do not nest

**Certainty:** Verified ([#233](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/233), copied to the batch in [#248](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/248)).

- **Context:** One guarded write called another.
- **Challenge:** Part of the work stayed after the whole had been undone.
- **Root cause:** Starting a second transaction silently saves the first.
- **Action:** Inner code joins a transaction that is already open.
- **Outcome:** An undo undoes everything.
- **What we learned:** The database gives no warning.
- **Recommendation:** Let one layer own the transaction, and have inner code join it.

### 13. Page builders duplicate parts of the page

**Certainty:** Verified ([#270](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/270)).

- **Context:** The block checkout needs a delivery address step.
- **Challenge:** On desktop, no delivery order could be placed.
- **Root cause:** WooCommerce draws the order summary twice and hides one copy. Our step went into the hidden one.
- **Action:** The step goes into the summary that the shopper can see.
- **Outcome:** Delivery orders complete on desktop and at phone width.
- **What we learned:** "The element exists" does not mean "a person can see it".
- **Recommendation:** Choose the visible element, and check at desktop and phone width.

### 43. The server's picture library decides what a photo gives away

**Certainty:** Verified for GD by running WordPress 7.2's own class on 24 December 2026. For Imagick, read in the same version's code and not run.

- **Context:** The teams agreed on how product pictures are published, and asked which systems remove the hidden mark "made with AI" that Google wants kept ([DonLoft issue 122](https://github.com/WB-DevWorld/DonLoft/issues/122)).
- **Challenge:** Two WordPress servers with the same version can give opposite results.
- **Root cause:** WordPress makes smaller copies with Imagick or, without it, with GD. GD drops everything hidden in the file, the mark too. Imagick's clean-up spares XMP, IPTC and EXIF, so the mark stays, and so do the camera and the place. The original stays public in both cases, untouched.
- **Action:** Told the other teams. No repair here: WordPress makes the copies, not this plugin.
- **Outcome:** Of 43 originals looked at on the present shop, 29 carried camera data, none a place and none the mark.
- **What we learned:** "WordPress removes it" and "WordPress keeps it" are both true, on different servers.
- **Recommendation:** When pictures move to another system, take the originals. Look for a place in a photo before uploading it.

### 46. Check what you made, not what should be missing

**Certainty:** Verified in a throwaway shop on 24 December 2026.

- **Context:** After a failed database upgrade, the next request checks the current version again and then retries.
- **Challenge:** An upgrade from version 3 to 4 that failed half way could never finish, even when the database was healthy again.
- **Root cause:** The check of version 3 also proved that version 3 had made no shipment tables. After the failed attempt they existed, left there by version 4. A second fault came out of the same test: version 3 copied product rules one statement at a time, and the retry took a half-copied rule for a finished one.
- **Action:** Every single query of the upgrades to version 14 was made to fail, and then to kill the process, 1,144 times in all. The check now covers only its own tables, and the copy is one transaction.
- **Outcome:** Before, 63 of those failures ended stuck or with wrong data. Afterwards the first retry finished every time. The other upgrades had neither fault.
- **What we learned:** "This must not exist yet" is true on the first try and false on the second.
- **Recommendation:** Let a check cover only what its own step made. To test recovery, break every step in turn. It took about a minute.

### 47. All or nothing also means others wait

**Certainty:** Verified on a throwaway shop, 24 December 2026.

- **Context:** The [clean start](docs/operations/CLEAN_START.md) deletes all plugin data in one database transaction.
- **Challenge:** While it ran, a shopper who only opened a product page and added to the cart had to wait. All earlier tests had passed.
- **Root cause:** A delete that searches by text also locks the rows next to what it finds. One neighbour was the counter that every shopper's address search updates.
- **Action:** Rows in shared tables are now looked up first and deleted by number, with the isolation level `READ COMMITTED`. New orders are looked for before the commit.
- **Outcome:** In the same test the shopper no longer waits, and a payment made meanwhile is kept while the clean start puts everything back.
- **What we learned:** A long transaction has to be tested with somebody else on the shop.
- **Recommendation:** Hold the transaction open on purpose, use the shop as a customer, and read the database's list of waiting queries.

### 48. Order with everything a real cart can hold

**Certainty:** Verified on a throwaway shop (WordPress 7.2, WooCommerce 11.4.1), 25 December 2026.

- **Context:** Just before payment, the checkout freezes a private picture of the order and compares it, so nothing can change in between.
- **Challenge:** Every order with a coupon was refused, on both checkout types, however often the customer tried. An extra fee did the same.
- **Root cause:** The picture knew goods, delivery and tax, and refused every other kind of order line. The rule was written for the saved quote, which allows no coupons, and then guarded every order.
- **Action:** Coupon and fee lines are part of the picture now. A later change to them, or to the delivery total, is still refused.
- **Outcome:** Orders with a coupon and with a fee go through on both checkouts. It was found by accident, while testing free delivery that is lost through a coupon.
- **What we learned:** Hundreds of tests and several test shops had ordered goods only. "Unknown means refuse" is safe only when the list of known things is complete.
- **Recommendation:** Test orders need a coupon, a fee, tax and two products, on both checkouts, before a package goes out.

### 51. The usual counter does not see everything

**Certainty:** Verified in a throwaway shop on 25 December 2026.

- **Context:** WordPress can list the database queries of a page. That list showed about 47 more with the plugin than without it, most of them single switches.
- **Challenge:** The server's own log showed about 80 further statements and 3 or 4 more connections per page that the list did not have.
- **Root cause:** Parts of the plugin open a connection of their own, for good reasons at checkout. Start-up asked them "is this feature on?" on every page, for a feature that no shop uses, and repaired the background queue from pages that never run it.
- **Action:** Start-up now loads its options in one read, asks a cheap question first, and leaves queue work to the admin and WP-Cron.
- **Outcome:** 3 reads and no connection of its own on ordinary pages, before 56 to 63 reads and 3 or 4 connections.
- **What we learned:** Measure at the database, not only in the program. A check that is right at checkout can be wrong on every other page.
- **Recommendation:** Keep the limit in CI ([page reads](docs/engineering/TESTING_STRATEGY.md#page-reads)), and ask of every line in start-up whether a visitor who only reads a page needs it.

### 56. Look at what the platform already prints

**Certainty:** Verified on a throwaway shop (WordPress 7.2, WooCommerce 11.4.1), 25 December 2026.

- **Context:** Product pages were to tell search engines what delivery costs and how long it takes.
- **Challenge:** The first version added its own entry only where it had a price. The page of a product that can only be collected still said that it is delivered to Ghana.
- **Root cause:** Since 11.4 WooCommerce prints a delivery entry itself, from its own shipping zones. It does not know the plugin's rules. We had planned from Google's rules, not from the page.
- **Action:** The plugin now replaces that entry when it knows better, removes it for a product that is only collected, and otherwise leaves it alone.
- **Outcome:** One entry per page, and none that contradicts the cart.
- **What we learned:** Adding data can leave a contradiction beside it.
- **Recommendation:** Before adding to a page, an email or an answer, print what is there now, on the newest WooCommerce. Check it again when WooCommerce is updated.

## Planning and scope

### 14. Put something in front of people before building the engine

**Certainty:** Verified that the work is unused; the comparison is our conclusion ([#96](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/96), [#138](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/138), [#189](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/189)).

- **Context:** October went into a saved delivery quote and a promotion engine. M2 was then built in three days from an acceptance list.
- **Challenge:** Weeks of engine work have no user. The small line is what people accepted.
- **Root cause:** A register of 372 requirements was treated as a list to build, not a list to choose from.
- **Action:** On 20 December the owner withdrew the old scope, and 17 unfinished pull requests were closed.
- **Outcome:** Work now starts from what a shopper or staff member needs.
- **What we learned:** Correct steps do not add up to a useful whole by themselves.
- **Recommendation:** Start with one thing a person can do. Build only the machinery it needs.

### 15. Ask the business question first

**Certainty:** Verified ([decision 8](docs/knowledge/TECHNICAL_DECISIONS.md), [#278](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/278)).

- **Context:** A delivery price can change between the product page and payment.
- **Challenge:** A price hold was built in October and never switched on.
- **Root cause:** Nobody had asked the owner whether a price should be held at all.
- **Action:** In December one question was asked: "hold the price, or show the change?"
- **Outcome:** The answer was "show the new price first". It took one pull request.
- **What we learned:** One sentence can remove a month of work.
- **Recommendation:** Write the question in one sentence, with a recommendation, before designing.

### 16. A stack of pull requests is one big pull request

**Certainty:** Verified ([#116](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/116) to [#138](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/138)).

- **Context:** Promotions and returns were built as 23 changes, each on top of the last.
- **Challenge:** When the plan changed, none could be used alone.
- **Root cause:** Nothing was merged switched off along the way.
- **Action:** Part of the content came in through [#139](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/139). The rest was closed, with the branches kept.
- **Outcome:** The subjects live on as [#227](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/227) and [#228](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/228).
- **What we learned:** The later a stack is merged, the less of it survives.
- **Recommendation:** Do not start a third unmerged step. Merge switched off, or stop.

### 17. Split large changes by kind

**Certainty:** Verified (issue and pull request 24, then 30, 34, 36, 40 and 43).

- **Context:** Delivery areas moved from typed names to real countries, regions and towns.
- **Challenge:** About 29,750 lines arrived at once, followed by at least five faults in two days.
- **Root cause:** Data, admin screens and shopper screens changed together, so nobody could test one alone.
- **Action:** Each fault got its own issue and fix.
- **Outcome:** All merged by 22 September.
- **What we learned:** A change that is too big to review is also too big to test.
- **Recommendation:** Data, then admin, then shopper screens, each with its own test in a shop.

### 18. A second line needs an end date

**Certainty:** Verified ([#190](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/190), [#195](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/195), [#248](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/248)).

- **Context:** M2 was built on its own branch while `master` held newer engines.
- **Challenge:** Every fix was made twice, and the merge had ten conflicts.
- **Root cause:** Nobody wrote down when the second line would end.
- **Action:** The lines were merged in October, and later fixes are copied one at a time.
- **Outcome:** The M2 line is still open today.
- **What we learned:** A temporary branch is permanent until it has a date.
- **Recommendation:** Write the merge-back date in the pull request that opens the line.

### 19. Never reuse a version number

**Certainty:** Verified ([RUN-STATE.md](docs/m3-m8/RUN-STATE.md)).

- **Context:** Packages are built from branches between tags.
- **Challenge:** Two different builds could carry the number m2.8, so "m2.8 is installed" said nothing certain.
- **Root cause:** The number was raised in the source before its content was final.
- **Action:** Records now name the commit, the CI run and the SHA-256 of each package.
- **Outcome:** dev.6 and dev.7 can be identified exactly.
- **What we learned:** A version is only useful when it names one set of files.
- **Recommendation:** New content, new number. Record the commit and SHA-256 with it.

## Working in parallel, with people and AI agents

### 20. Shared counts and numbers cause the conflicts

**Certainty:** Verified for the conflicts; "most of them" is our estimate.

- **Context:** In December many pieces were built at the same time.
- **Challenge:** The feature files rarely collided. Exact totals in tests did, and each conflict cost another CI run of about an hour.
- **Root cause:** Tests such as `DataLifecycleRegistryTest` check how many tables and switches exist.
- **Action:** One thread keeps the migration numbers. The totals are still there.
- **Outcome:** No two branches took the same migration number.
- **What we learned:** The smallest shared line stops the most work.
- **Recommendation:** Check that required items are present, not how many there are. Keep one keeper for shared numbers.

### 21. Look at the live source, not at notes

**Certainty:** Verified ([history, phase 8](docs/knowledge/PROJECT_HISTORY.md)).

- **Context:** Plans were made from status notes.
- **Challenge:** Notes said 14 open pull requests, GitHub said 13. A plan assumed staging ran database version 6. It ran 12.
- **Root cause:** Notes age, and nothing marks the moment when they stop being true.
- **Action:** The live branch, pull request and site were read before acting.
- **Outcome:** The merge order and the install plan were corrected before harm was done.
- **What we learned:** A note is a claim about the past.
- **Recommendation:** Before acting, read the live branch, pull request or site version, and write down when you read it.

### 22. Say how far you read

**Certainty:** Reported.

- **Context:** The owner asked for a full review of the project.
- **Challenge:** The owner had to ask "is this all there is?" four times. Files were called missing that were in the archive.
- **Root cause:** Partial reading was reported as a full review.
- **Action:** Reviews now list what was opened, what was skipped and why.
- **Outcome:** See "What was reviewed" in [docs/knowledge/README.md](docs/knowledge/README.md).
- **What we learned:** An honest gap is more useful than a confident summary.
- **Recommendation:** List what you opened and what you did not. Search everywhere before writing "missing".

### 23. Green work needs someone, or something, watching it

**Certainty:** Verified ([#266](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/266), and the November pull requests merged in December).

- **Context:** Pull requests finish their checks when nobody is looking.
- **Challenge:** One urgent fix waited seven hours. The November batch waited about three weeks.
- **Root cause:** Nothing was set to notice that the checks had passed.
- **Action:** Whoever opens a pull request now watches it until it is merged.
- **Outcome:** Most December pull requests were merged the day they went green.
- **What we learned:** Finished and delivered are different.
- **Recommendation:** When you open a pull request, set the reminder that will merge it or chase it.

### 24. Write a stop down when it happens

**Certainty:** Verified ([TIME-LEDGER.md](docs/m3-m8/TIME-LEDGER.md)).

- **Context:** Work on the batch stopped on 30 November.
- **Challenge:** No record said so. Rebuilding the state took time on 20 December.
- **Root cause:** A usage limit ended the session before notes were written.
- **Action:** The run state is now updated in the same pull request as the work.
- **Outcome:** Later stops could be picked up from [RUN-STATE.md](docs/m3-m8/RUN-STATE.md).
- **What we learned:** Notes written at the end are not written when the end is sudden.
- **Recommendation:** Keep the branch, the next step and the reason current while you work.

### 25. Approvals must be visible where the work is done

**Certainty:** Reported.

- **Context:** The owner approves each staging install.
- **Challenge:** The owner had approved dev.6 and was asked again.
- **Root cause:** The approval was given in one conversation, and the install ran in another that could not see it.
- **Action:** Approvals are passed on in the owner's own words, with the exact version and site.
- **Outcome:** dev.7 was installed on one approval.
- **What we learned:** An approval that cannot be seen does not exist for the person doing the work.
- **Recommendation:** Quote the approval with the version. If it names one commit, freeze that commit before asking.

### 26. A time in a status file must come from a clock

**Certainty:** Verified (branch `status/launch-2026-12-26`).

- **Context:** A launch status file was updated many times a day.
- **Challenge:** Some entries carried wrong times, and one lay in the future.
- **Root cause:** The times were typed, not read from a clock.
- **Action:** Times are now taken from the system when writing.
- **Outcome:** Later entries match their commits.
- **What we learned:** One wrong time puts the whole page in doubt.
- **Recommendation:** Take the time from the system. Do not post "no change" every few minutes, because it hides the entries that matter.

### 34. Two people repairing one fault repair it twice, differently

**Certainty:** Reported.

- **Context:** Several AI conversations worked on the same repository.
- **Challenge:** Two of them wrote different fixes for the same fault.
- **Root cause:** Neither had looked for work in progress, and the fault had no issue number.
- **Action:** One fix was kept.
- **Outcome:** Lost time, and a review to choose between them.
- **What we learned:** Parallel work needs one visible place where a fault is claimed.
- **Recommendation:** Search the open pull requests and issues first, then open or claim an issue before starting.

### 35. Clean up only what you can list

**Certainty:** Reported for the October case. The September and December ways of working are verified in the [recovery report](docs/recovery/POST-RC9-LOCAL-RECOVERY-REPORT.md).

- **Context:** Old branches, worktrees and packages build up.
- **Challenge:** A cleanup on 20 October removed checkpoints that were still needed.
- **Root cause:** Things were deleted by age or name, without a list of what depended on them.
- **Action:** Before the December cleanup, everything was listed, bundled and checked against a checksum.
- **Outcome:** Nothing is known to be missing from that cleanup.
- **What we learned:** Deleting is quick, and finding out what was lost takes days.
- **Recommendation:** List, copy, check the copy, then delete. Keep more than one copy of the archive.

## CI and releases

### 27. Things you download will change or vanish

**Certainty:** Verified ([#141](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/141), [#199](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/199), [#216](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/216), [#229](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/229)).

- **Context:** One CI job needs an exact PHP build from an outside archive.
- **Challenge:** It broke at least three times. A new major WP-CLI version also broke a job.
- **Root cause:** The build changed version, then changed content under the same name, then was removed.
- **Action:** Each time the source was checked and pinned again. The script now prints what changed.
- **Outcome:** CI works, on an archive that we still do not control.
- **What we learned:** A pin protects against surprise, not against removal.
- **Recommendation:** Host a copy of what you pin, check its checksum, and print the reason when the check fails.

### 28. A pull request with no checks looks the same as one that passed

**Certainty:** Verified ([#204](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/204), [#246](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/246)).

- **Context:** The batch and M2 lines take pull requests of their own.
- **Challenge:** At first, no CI ran on them.
- **Root cause:** The workflow listed only `master`.
- **Action:** `batch/**` and `fix/m2-2026-10` were added.
- **Outcome:** The same checks run on every line.
- **What we learned:** The absence of red is not green.
- **Recommendation:** When you create a long-lived branch, first prove that a deliberately broken pull request goes red.

### 29. Limits written for today's size fail tomorrow

**Certainty:** Verified ([#231](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/231)).

- **Context:** A test helper scans the source files.
- **Challenge:** Every branch failed at once, for a reason that had nothing to do with it.
- **Root cause:** The helper accepted at most 1,000 files. The code went from 997 to 1,008.
- **Action:** The limit was raised.
- **Outcome:** CI recovered the same day.
- **What we learned:** A limit without a name looks like a random fault.
- **Recommendation:** Make a limit say its own name and value when it fails.

### 30. A false alarm still needs a decision

**Certainty:** Verified ([#251](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/251)).

- **Context:** A security scan checks each pull request for secrets.
- **Challenge:** It flagged a made-up database password used in CI.
- **Root cause:** The value looked like a secret and was not one.
- **Action:** It was shown to be made up, the owner was asked, and the exception was recorded for that case only.
- **Outcome:** The scan stays on for everything else.
- **What we learned:** Ignoring one alarm quietly teaches people to ignore the next.
- **Recommendation:** Show that the value is not real, ask, and record a narrow exception.

### 36. CI output of a public repository is public

**Certainty:** Verified ([training-ops.yml](.github/workflows/training-ops.yml) is written for it).

- **Context:** One workflow works on a real site over SSH.
- **Challenge:** Anyone can read the logs of a public repository's workflows.
- **Root cause:** This is how GitHub Actions works for public repositories.
- **Action:** The workflow prints versions, names, sizes and hashes only. Backups stay on the server.
- **Outcome:** No known leak through a log.
- **What we learned:** Privacy has to be designed into the script. It cannot be added to the log later.
- **Recommendation:** Treat every line a workflow prints as published.

## Data, privacy and documentation

### 31. Keep "imported", "checked" and "approved" apart

**Certainty:** Verified ([cetech-open-places](https://github.com/WB-DevWorld/cetech-open-places)).

- **Context:** The place list is built from open sources.
- **Challenge:** A place from an open source is not a place that a rider can find.
- **Root cause:** One "valid" mark would have hidden who had checked what.
- **Action:** Each place stores its source and its state.
- **Outcome:** Drafts, staff-checked places and owner decisions can be told apart.
- **What we learned:** Quality is a history, not a yes or no.
- **Recommendation:** Store the state and the source with each record, and show only what fits the purpose.

### 32. Check examples for real names

**Certainty:** Reported.

- **Context:** The place list's repository was about to become public.
- **Challenge:** Names of real people were found in a code example.
- **Root cause:** The example had been copied from real review notes.
- **Action:** They were replaced with invented names.
- **Outcome:** The published version does not hold them.
- **What we learned:** Examples are read by more people than the code.
- **Recommendation:** Use invented names in examples and tests, and scan before publishing.

### 37. Documents go stale without a sound

**Certainty:** Verified by the review of 24 December 2026.

- **Context:** The repository held 279 Markdown files, many of them written with care.
- **Challenge:** Several "current" pages described September. The packaging guide was written for rc.2, the governance page named database version 5, and the code was at 14.
- **Root cause:** Code changes had a test that failed. Documents had nothing that failed.
- **Action:** Facts that can be read from the code are now generated into [CODE_REFERENCE.md](docs/reference/CODE_REFERENCE.md), and CI fails when they differ, when a link breaks or when a page is missing from the index.
- **Outcome:** In place from this review on. Its value is not proven yet.
- **What we learned:** A rule that nothing checks is a hope.
- **Recommendation:** Generate what can be generated, link to one owner for each fact, and put a banner on every record that is no longer true.

### 38. Test records carry private details into public repositories

**Certainty:** Verified by the review of 24 December 2026.

- **Context:** Early stage reports copied command output into documents.
- **Challenge:** Five records held a server account, internet addresses or server folder names.
- **Root cause:** The repository became public after those habits had formed, and only secrets were searched for (assumed).
- **Action:** The values were removed from the current files, and the documentation check now looks for them.
- **Outcome:** Older commits still contain them, because shared history is not rewritten.
- **What we learned:** "No passwords" is not the same as "nothing private".
- **Recommendation:** Scan for addresses, accounts and folders, not only for keys. Paste results, not raw output.

### 39. Match the test site to the live site before freezing it

**Certainty:** Reported.

- **Context:** Updates on a test site were frozen for a round of testing.
- **Challenge:** Its WordPress and WooCommerce versions were not those of the live site.
- **Root cause:** The freeze was made before the versions had been compared.
- **Action:** Versions are now listed before a test round starts.
- **Outcome:** Results say which versions they belong to.
- **What we learned:** A test result belongs to one set of versions.
- **Recommendation:** Compare versions first, then freeze, then test.

### 44. Copies of one model agree easily, so test instead

**Certainty:** Verified in the public debate of 24 December 2026. How well it works in other discussions is not known.

- **Context:** Nine teams debated the product data design for the next 10 to 20 years. All of them are Claude sessions on the same model.
- **Challenge:** Agreement came quickly and proved little. Some shared statements were wrong, ours included.
- **Root cause:** The same model reads the same sources in the same way. We also wrote about our own code and an agreed rule from memory, and got three details wrong. All three were public before we noticed, and are corrected.
- **Action:** Several teams tested their own weakest point and published the script. Others opened the sources again. Hard cases were written down before the designs were read.
- **Outcome:** Most changes of mind came from a test or a source, not from an argument. Real faults were found in running code, such as a shop selling 15 pieces of 10.
- **What we learned:** A yes from another session is weak evidence. A failed test is strong evidence.
- **Recommendation:** In a debate between sessions, attack your own position first, with something that can fail. Open the code or the agreed text again before you describe it.

### 45. Hidden on the screen is not hidden in the API

**Certainty:** Verified on a throwaway shop (WordPress 7.2, WooCommerce 11.4.1), 24 December 2026.

- **Context:** The plugin keeps its delivery record in order fields whose names start with `_`, and hides them on order pages and in emails.
- **Challenge:** WooCommerce's order API, refunds and order webhooks gave the whole record to every system that may read orders.
- **Root cause:** The hiding filters change only how a field is displayed. The question had been written down in November and left open, because it seemed to need staging.
- **Action:** The answer now keeps a short list. Before cutting, we read what the Commerce Bridge takes from it, and ran its reader on the old and the new answer.
- **Outcome:** Same details for the Bridge, nothing internal beside them.
- **What we learned:** An undocumented field can already have a reader. A throwaway shop settled in minutes what had waited a month.
- **Recommendation:** For each new order field, decide who may read it through the API. Look for readers before removing one.

### 52. Prove an erase by searching everything

**Certainty:** Verified on a throwaway shop (WordPress 7.2, WooCommerce 11.4.1), 25 December 2026.

- **Context:** A shop must be able to remove a customer. WooCommerce does it for its own order fields. A plugin has to add its part.
- **Challenge:** A list of the places to clean is written from memory, and the place that is forgotten is also missing from the test.
- **Action:** The check makes a customer with unmistakable names, erases them with WordPress's own tool, and searches every text column of every table, whoever owns it.
- **Outcome:** It showed at once that orders kept in WooCommerce's own tables can have a second copy of the address in the old place, when code uses WooCommerce's old `set_address()`. Our own test did.
- **What we learned:** Ask "is this person anywhere?", not "is this field empty?". Run it for both ways WooCommerce stores orders.
- **Recommendation:** When a change stores something new about a person, add it to `scripts/qualification/personal-data-erase.php` in the same pull request.

### 53. A sentence on the screen can be part of the code

**Certainty:** Verified in the code, 25 December 2026.

- **Context:** About 300 admin texts were rewritten in plain words.
- **Challenge:** A rewrite of texts looks harmless, but the bulk tools compare one error sentence word for word to decide what to do next.
- **Root cause:** The sentence was used as a signal, because the error had no code of its own.
- **Action:** Each old sentence was searched for in the code, the tests and the staff guides before it was changed. The one that is compared was changed in both places.
- **Outcome:** The unit tests pass, and the guides use the words that staff see.
- **What we learned:** Search for a sentence before rewriting it, not only for the names around it.
- **Recommendation:** Give a new error a code and compare that. Never compare the sentence.

### 54. Importing a backup is not the same as going back

**Certainty:** Verified on a throwaway shop (WordPress 7.2, WooCommerce 11.4.1), 25 December 2026.

- **Context:** We timed a full restore, and the way back from the M3 line to M2 with the old files and the old database.
- **Challenge:** The restored orders were right, but 19 tables of the newer version were still there. After the next upgrade, 12 new orders got no delivery event.
- **Root cause:** An import replaces only the tables in the backup. The left-over rows named order numbers that new orders then used again.
- **Action:** The [recovery steps](docs/operations/BACKUP_AND_RECOVERY.md) now empty the shop's tables first and raise the next order number.
- **Outcome:** With the corrected steps every table had the same rows and checksum as before.
- **What we learned:** Checking that the old rows are back does not show what should be gone.
- **Recommendation:** After a restore, compare the whole list of tables, not only the ones you care about.

### 55. A draft that is saved but never comes back

**Certainty:** Verified in a real browser on a throwaway shop (WordPress 7.2, WooCommerce 11.4.1), 25 December 2026.

- **Context:** The setup wizard was meant to remember a form that was refused, or left to create a pickup location.
- **Challenge:** Choices disappeared, and a shop could switch its own delivery off without a warning.
- **Root cause:** The page saved the unfinished form, but the class that stores the draft dropped every field it did not know. No error was raised.
- **Action:** The draft now keeps the form, cleaned. The tests save a form and then read the page again.
- **Outcome:** Every choice survives a refused save and each "Create" button.
- **What we learned:** A cleaner that drops unknown fields in silence hides the fault from the code that saves them.
- **Recommendation:** Test a draft through the page: save it, open the page again, and look at what is ticked.

### 57. A charge of nothing is a case of its own

**Certainty:** Verified on a throwaway shop (WordPress 7.2, WooCommerce 11.4.1), 25 December 2026.

- **Context:** An order for a place without a price has a delivery charge of 0. The orders went through until tax was turned on in the test shop.
- **Challenge:** Every such order was then refused, and so was every free delivery, in any shop that charges tax.
- **Root cause:** WooCommerce writes no tax rows for a shipping charge of 0. The last check before payment expected a row of 0 for each rate. The unit test used a price above 0, with tax rows that we had written ourselves.
- **Action:** A charge of 0 passes when no tax is stored for it. The test holds both forms.
- **What we learned:** Free delivery, tax and the two order storages were each fine alone. Only the combination failed.
- **Recommendation:** Try a new checkout step with a charge of 0, with tax on, and in both order storages.

### 58. Find a record by its fixed code, not by a name that an import may change

**Certainty:** Verified with the real Ghana files on a throwaway database, 25 December 2026.

- **Context:** The plugin takes regions from WooCommerce first, then fills in towns from a place list.
- **Challenge:** The first import renamed "Greater Accra" to "Greater Accra Region". The next install or update looked for the old name, found nothing, and made a second, empty region that took over the WooCommerce code.
- **Root cause:** The region was looked up by name, although its WooCommerce code was already stored. Tests used one import, or files with matching names.
- **Action:** The code is looked up first. Tests import twice, with a list that renames regions.
- **Outcome:** The real upgrade from GeoNames to CETECH's list keeps every identity and makes no duplicate region.
- **What we learned:** The fault only shows on the second run with real names. The same check corrected a wrong belief: the old region Brong-Ahafo comes from WooCommerce, not from GeoNames.
- **Recommendation:** Test every import twice in a row, with the real file. Compare identities before and after, not only counts.

### 59. Compare a price with what is on screen, not only with what was seen first

**Certainty:** Verified in a browser on a throwaway shop, Classic and Blocks checkout, 25 December 2026.

- **Context:** A changed delivery price is confirmed before the order. The session kept the first price of a selection, so that a price that moved in the background is still asked about.
- **Challenge:** Delivery cost 80, became free at checkout, and cost 80 again at the click. The customer saw "free" and the Classic checkout charged 80 without asking.
- **Root cause:** The final price was compared only with the first one, and those were equal. With one fixed price per place this hardly happened. Prices that depend on the time, the order amount or a coupon move back and forth.
- **Action:** The session also keeps the prices on screen. The customer is asked when the final price differs from either.
- **Outcome:** The three failing cases ask once, or not at all when the price on screen is the one charged. A price that moved with the typed address is still asked about once.
- **What we learned:** Every step was right by itself. Only a price that returned to its old value showed the gap.
- **Recommendation:** When a check remembers a value, test it with a value that changes and changes back.

### 60. A new hook can close a check that counts hooks

**Certainty:** Verified in CI and on a throwaway shop, 25 December 2026.

- **Context:** The saved-quote code, which is switched off, trusts its data only when nothing unknown is attached to WordPress's database and product hooks.
- **Challenge:** With the lighter pages joined, a page view no longer showed a saved quote. One case of the 30-minute WordPress job failed.
- **Root cause:** The lighter pages watch for writes through WordPress's `query` hook. The saved-quote code did not know that callback and refused.
- **Action:** It now knows that one callback in its exact form. A test covers it, and any other callback is still refused.
- **Outcome:** The refusal is gone on the throwaway shop, and the hook was the only difference.
- **What we learned:** Both parts passed their own tests. The clash appeared only when they ran together.
- **Recommendation:** Before you attach to a hook, search the source for checks that list hooks. `LegacyQuoteSourceLocalBinding` is one.

### 61. Try the way back with a backup that is broken

**Certainty:** Verified on a throwaway shop, 25 December 2026. Not yet run on the training site.

- **Context:** The training site has a script that installs a package and can go back to a backup.
- **Challenge:** It left newer tables behind. While that was being corrected, a deliberately broken backup was reported as restored, and half of the tables were missing.
- **Root cause:** `wp db import` reports success when the SQL breaks halfway. The database client also printed the failing rows, and the logs of that workflow are public.
- **Action:** The script checks the backup before it changes anything, loads it in a way that reports errors, puts the site back when loading fails, and keeps the client's output on the server.
- **Outcome:** A good backup restores all 99 tables. A broken one ends with an error and the site as it was. A backup of another site is refused at the start.
- **What we learned:** `wp db clean` cannot run on a half-restored site, because WordPress no longer starts. The first version of the way back failed for that reason.
- **Recommendation:** Test a restore with a good, a broken and a wrong backup, and check the result in the database, not in the message.

### 62. When code goes, look for its links, promises and leftovers

**Certainty:** Verified in the source and on a throwaway shop, 25 December 2026.

- **Context:** After several clean-ups we compared everything ever removed with what the plugin still says and does.
- **Challenge:** Two working pages had no link to them. A button led to a page that was gone. A Settings card named steps that could not turn it on. "Delete my data" had quietly become "delete temporary data", with nothing in its place. A date fix was closed together with an unrelated pull request and forgotten.
- **Root cause:** Each removal was checked against the tests. No test follows a link, reads a text or remembers what an option used to promise.
- **Action:** The links, texts and the date fix are in place, and deleting all data is back as a separate confirmed step. A test now fails when an admin link leads to a page that is not registered.
- **Outcome:** The uninstall was tried in a real WordPress with each choice, before and after.
- **What we learned:** That trial also showed that the old checkbox often does nothing. Its unit tests describe this as intended, so they stayed green.
- **Recommendation:** Before removing a feature, search for its page name, its texts and its pull requests. Write down what users lose and who takes it over.

### 63. Try the shop with a theme made only of blocks

**Certainty:** Verified on a throwaway shop with Twenty Twenty-Five, 25 December 2026.

- **Context:** Cart and Checkout blocks were tested in every pull request, but always with a classic theme.
- **Challenge:** With WooCommerce's "Add to Cart + Options" block, a product with sizes could not be bought. In block product lists, "Add to cart" was refused with no way on.
- **Root cause:** That block sends none of the browser events our script waited for. It becomes a real form only when it finds a form field of a plugin inside it. In a list, the classic button sends a refused shopper to the product by itself, and the block's button does not.
- **Action:** The script also follows the block's hidden variation field, a nameless field keeps the form real, and the button in lists opens the product.
- **Outcome:** Both kinds of product can be bought in every arrangement tried. The change adds one database read to a product list.
- **What we learned:** The first version asked for each product's settings and took the list from 73 to 230 reads.
- **Recommendation:** Try new storefront work with one classic theme and one block theme, and count the reads of a list page.

### 64. A translation shows which texts were never translatable

**Certainty:** Verified on a throwaway shop in French, 25 December 2026.

- **Context:** The list of texts to translate is made by reading the code. All 3,698 texts on it had their French.
- **Challenge:** Staff pages still showed English, about 165 texts. They were written as plain text, so the list could not know about them. A few parts of the program also recognised a situation by its English wording, such as "out of date", and would have stopped working in French.
- **Root cause:** A complete list says nothing about what is missing from it, and all our tests run in English.
- **Action:** We opened every page in French and looked for English lines, then made those texts translatable. The comparisons now use a code or one shared text.
- **Outcome:** The pages we opened are French, apart from names and the texts we keep in English on purpose.
- **What we learned:** Joining half sentences, such as "Currently using" and a name, also breaks in another language. Whole sentences with a placeholder do not.
- **Recommendation:** After making a program translatable, run it once in another language and read the screens. Never decide anything by the wording of a message.

### 65. A number copied into a slow check needs a quick test beside it

**Certainty:** Verified, 25 December 2026.

- **Context:** Two slow checks in CI compare the number of switches with a number written in the check itself. One starts a whole shop, the other a real database.
- **Challenge:** Every new switch makes both numbers wrong, and the checks say so only after up to 40 minutes. Both were forgotten with the parcel labels.
- **Root cause:** The unit tests hold the same number in five places and fail at once. Nothing pointed to the two slow ones.
- **Action:** A unit test now reads the numbers from both slow checks and compares them with the lists of switches.
- **Outcome:** A forgotten number fails in the first minute, on the author's own computer.
- **What we learned:** A second copy of a fact is safe only when something cheap compares the copies.
- **Recommendation:** When a slow check fails for a reason that reading a file would show, add that reading as a unit test in the same pull request.

### 66. Our own check must allow the plugins real shops have

**Certainty:** Verified on a throwaway shop with the Paystack plugin 5.9.0 and simulated answers from Paystack, 25 December 2026.

- **Context:** On the block checkout the plugin checks an order once more just before WooCommerce asks for payment.
- **Challenge:** With the Paystack plugin active, the block checkout refused every order, also one paid in cash and also with Paystack switched off in WooCommerce's settings. All our automated orders passed.
- **Root cause:** Before trusting WooCommerce's payment hook, the check allowed exactly two listeners: itself and WooCommerce. Paystack's plugin listens there for every order, as other payment plugins do. The test shop had no payment plugin.
- **Action:** The check now asks for what it needs: it runs first, once, and WooCommerce's own handler is there, once. Other listeners may follow.
- **Outcome:** Orders pass with and without the Paystack plugin. A browser order with a stand-in payment plugin is now in CI.
- **What we learned:** "Nobody else may be here" looks safe, but on a real shop it means "nobody can buy". See also lesson 60.
- **Recommendation:** Let a check say what must be true, not who may be present. Try each release on a shop with the live shop's payment plugin active.

### 67. Count reads with a full page, not with two products

**Certainty:** Verified on a throwaway shop, 25 December 2026.

- **Context:** Product messages appear in product lists. The check that counts our database reads passed, with 8 reads against a limit of 10.
- **Challenge:** The shop in that check had only two products. With 16 products there was one extra read for each.
- **Root cause:** WordPress had already loaded the data of all listed products together. WooCommerce's `get_meta()` on a product object does not use that and asks the database again.
- **Action:** The code reads with `get_post_meta()`, and the check now also opens a shop page with 12 products that each show a message.
- **Outcome:** One extra read for the whole page, whatever the number of products.
- **What we learned:** The number stayed under the limit, so only the growth from 4 to 8 gave it away.
- **Recommendation:** Compare the count with the feature off and on, and again with many more products. A limit on a small shop hides a cost per product.

### 68. A text that several choices share must be true for each of them

**Certainty:** Verified on a throwaway shop with orders in a browser, 25 December 2026.

- **Context:** The delivery terms for Ghana were set up with settings alone. The bus station needed a sentence about the station's call, and the shared "Estimated delivery" text seemed the right place, because the other options showed a date.
- **Challenge:** Shoppers in Accra could read "The station calls you with the price for the rest of the way" beside "Next day delivery".
- **Root cause:** Product pages can be stored by a page cache, so their HTML never holds a date and shows the shared text. Our tests chose a place first. Then the page asks the server again and does show the date.
- **Action:** The shared text is now true for every option. What belongs to one option is in its name.
- **Outcome:** Product pages, cart, both checkouts, the order page and emails were searched for the sentence. It is left only with the bus station.
- **What we learned:** The fault showed only on the second product page, once a place was remembered. One page visit per test had missed it.
- **Recommendation:** After changing a text, search all pages of a whole visit for it, also with the place already known.

### 72. Test the way out of the data, not only the way in

**Certainty:** Verified on a throwaway shop, 25 December 2026.

- **Context:** Price rules such as free delivery from an amount came in `dev.13`. Importing them was tested, and so was reading them back in four ways.
- **Challenge:** The configuration export wrote every Delivery Charge without its rules, and without a warning. A new shop set up from the file would have charged the plain prices.
- **Root cause:** The rules were added to each method that reads charges, except the one that reads them page by page. That method sits in a shared parent class, and only the export and System Status use it.
- **Action:** The method now adds the rules too. The database test reads pages as well, and export, clearing and import were tried in one go.
- **Outcome:** Found only because a new System Status warning stayed silent. No shop is known to have been set up from such a file.
- **What we learned:** The import test used a file written by hand, so nobody saw that the export never makes one like it.
- **Recommendation:** For stored settings, test the full circle: save, export, clear, import, compare. And when a warning that should show does not, find out why before moving on.

### 73. A page that shows one message shows the last one

**Certainty:** Verified on a throwaway shop, 25 December 2026.

- **Context:** The Settings page saves many settings at once. Each part that refuses a value reports an error, and the end reports "saved".
- **Challenge:** A wrong email address was not saved, and the page said "Delivery settings saved". The same happened for the contact number, the WhatsApp connection and the time to keep delivery details.
- **Root cause:** The notice service keeps one message for the next page. "Saved" was written last and replaced the error. The unit tests looked at each part alone.
- **Action:** The page collects what went wrong and says that, or says "saved", never both in a row.
- **Outcome:** A wrong address is now named, and the staff member knows that the rest was saved.
- **What we learned:** Only typing something wrong in a real browser showed it.
- **Recommendation:** For every form, try one wrong value in a browser and read what the page says.

### 74. Copy a small hand count to test a large shop

**Certainty:** Verified on a throwaway shop, 25 December 2026.

- **Context:** The delivery report had to be right, and quick with about 15,000 orders. There was no real delivery history to compare with.
- **Challenge:** Nobody can count 15,000 orders by hand, and a second program that counts them can hold the same mistake.
- **Action:** 21 orders were written down with their figures first, one for each hard case: an order at 00:30, a delivery an hour after midnight, a refund without a reason, a corrected failure. They were then made with WooCommerce's and the plugin's own code, and copied 720 times in the database.
- **Outcome:** Every figure was equal to the hand count, and exactly 721 times it in the large shop, for both ways WooCommerce stores orders. The only difference on the way was a fault in the test data.
- **What we learned:** Orders at the edge of a day show time zone faults only when the test shop is not in UTC. Ghana is, so a shop set to Accra hides them.
- **Recommendation:** Write the expected figures before running the code. Test days and periods with a shop time zone other than UTC.

### 82. The second plugin of a kind shows what the first one hid

**Certainty:** Verified on a throwaway shop with orders in a browser and the real free plugins, 26 December 2026. One paid plugin with a stand-in only.

- **Context:** The repair for one currency plugin ([76](#76-two-plugins-that-both-convert-a-price-convert-it-twice)) had to work with eight more.
- **Challenge:** The first plugin only multiplies. The others also round to .99, keep a converted price for the whole request, round again on every page, convert while the shipping method adds its price, or go back to the shop's currency at checkout.
- **Root cause:** The repair recognised "the price times the rate". A rounded price looked like a discount by another plugin and would have stayed.
- **Action:** The source of each plugin was read before any code was written. Four of them have a hook to leave a shipping method out. For the others, the plugin itself is asked what it makes of the price.
- **Outcome:** The same order gives the same delivery fee with every plugin, on both checkouts, with rounding rules and tax switched on.
- **What we learned:** All plugins passed with their rounding off. Only the second round of tests, with rounding on, covers the difficult part. One plugin emptied its settings on its first page view, so a wrong result was the test's fault.
- **Recommendation:** Before you call a repair general, try it with a second plugin that does the same job, with its less common settings on. Look for a published hook first.

### 76. Two plugins that both convert a price convert it twice

**Certainty:** Verified on a throwaway shop with orders in a browser, 25 December 2026, and on staging with `dev.32` on 26 December. Other switchers: [82](#82-the-second-plugin-of-a-kind-shows-what-the-first-one-hid).

- **Challenge:** Beside a currency switcher, a delivery fee was right on the product page and more than eleven times too high in the cart. The order was then refused.
- **Root cause:** The plugin gave WooCommerce a fee in the shopper's currency. The switcher converts every shipping price and could not know that this one was done. The project had listed the switcher as "never tested" for months.
- **Action:** One class converts, once, and puts the exact price back after the other plugins. Every place that compares or prints money was checked, not only the cart.
- **Outcome:** Orders in two currencies pass on both checkouts, also when the currency changes half way, with limits, tax, coupons, emails and refunds.
- **What we learned:** The last check at checkout kept shoppers from being overcharged. Limits hid a second fault: a converted limit rounded to the nearest cent let an order through just below it. Test shoppers shared one address, and the switcher remembered the currency per address, so parallel tests disturbed each other. Real shoppers can do the same.
- **Recommendation:** Give an amount and its currency together, and convert in one place. Try each plugin the shop really uses on a throwaway shop before staging. Give each test shopper an address of its own.

### 75. Other plugins can change what WooCommerce's own lists mean

**Certainty:** Verified. Reproduced and repaired on a throwaway shop with such a plugin, 25 December 2026.

- **Context:** A trial beside other plugins, after thousands of tests and many browser orders on clean shops.
- **Challenge:** Every delivery order was refused with "your checkout address is somewhere else", although the customer had typed the right town.
- **Root cause:** A cities plugin had replaced Ghana's 16 regions with 81 cities in the list behind `WC()->countries->get_states()`. We took that list for the regions of the country, at the checkout and in several other places. The clash was only written down in our documents, as "do not run it".
- **Action:** One class now answers two different questions: what the checkout shows, and what the regions really are. A map that staff can correct joins the two.
- **Outcome:** Twenty cases passed on both checkouts, half with the wrong address on purpose or with a town that is not on the list.
- **What we learned:** A list that passes through a filter says what a form shows, not what is true. And a warning in a document protects no shop.
- **Recommendation:** Before go-live, compare the shop's active plugins with [INTEGRATIONS.md](docs/architecture/INTEGRATIONS.md), and place one order of every kind on a copy with all of them on.

### 69. A hook that has already fired runs nothing, and says nothing

**Certainty:** Verified on a throwaway shop, 25 December 2026.

- **Context:** The WhatsApp text field on the block checkout tells WooCommerce about its data on `woocommerce_blocks_loaded`, as WooCommerce's documentation shows.
- **Challenge:** The field appeared and orders went through, but what the customer wrote was lost. There was no error in the browser or in the log. All unit tests passed.
- **Root cause:** Our optional modules start later than that hook. A listener added after a hook has fired is never called.
- **Action:** The module asks `did_action()` first and registers at once when the hook has passed.
- **Outcome:** The text is on the order, from both checkouts. The browser check reads it back from the order.
- **What we learned:** A field that shows is not a field that saves.
- **Recommendation:** When a module listens to a WordPress or WooCommerce start-up hook, check that it has not fired yet. Test a form by reading what was saved, not by looking at the page.

### 71. Read a time limit through a whole week and a holiday before calling it done

**Certainty:** Verified on a throwaway shop with orders on both checkouts, 25 December 2026.

- **Context:** The terms said "order by 5:00 pm for next day, otherwise the following delivery day", with deliveries from Monday to Saturday. We set it up with "1 working day" and every weekday was right.
- **Challenge:** Orders from Saturday evening to Monday got Tuesday. The other shops' wording promised a Sunday. Nobody had said what a Sunday order gets.
- **Root cause:** "Working days" and "the next day, moved to a delivery day" give the same date on five days of the week. They differ only beside a closed day.
- **Action:** The calculator was run for every hour that matters around a Sunday and 1 January, and the owner was shown the one open case: Monday. The date rule got a way to count that gives it.
- **Outcome:** All teams now test with the same small table, which includes New Year.
- **What we learned:** The question took the owner a minute. Without the table, we would have asked it after the first complaint.
- **Recommendation:** For every rule with a time limit, list the results for the evening before, the day itself and the evening of a closed day, and for a holiday beside a weekend. Show the owner only the lines the terms don't answer.

### 78. Telling other teams is half of sharing; reading them is the other half

**Certainty:** Verified. The dates are in Git.

- **Context:** On 25 December 2026 we sent ten teams a summary of our day. One of our points was that an imported backup leaves newer tables behind ([54](#54-importing-a-backup-is-not-the-same-as-going-back)).
- **Challenge:** Hours later we read the other teams' lessons. DonLoft had written the day before that a restore also undoes decisions, such as a withdrawn link. Matlao had a whole page about it. Our recovery page said nothing of the kind, although we had just rehearsed a restore and reported it as passed.
- **Root cause:** Our review rules told us to read our own commits and conversations. Reading the other teams was nobody's task.
- **Action:** The recovery page got the missing step. Reading the others is now part of the daily review, with a [table of what we took over](docs/knowledge/SHARED_LEARNING.md#what-we-took-over).
- **Outcome:** One gap closed and several proposals written down, from one evening of reading.
- **What we learned:** The drill compared tables, and every table was equal. It could not show that being equal to yesterday can be wrong.
- **Recommendation:** Before you write up a lesson, search the other teams' files for the same subject. For every restore, ask what must not come back.

### 80. A page with all the right buttons can still leave people guessing

**Certainty:** Verified on a throwaway shop with a shop manager's login, 26 December 2026. Not yet tried by staff who had no help.

- **Context:** The staff pages for deliveries were complete. Every status could be set, every rule was tested, and the training guide explained the order of the buttons.
- **Challenge:** The owner said that staff had to guess what to do next. They were right. To deliver one paid order, a person had to search the menu twice. On the order's page the filled buttons were "Update current estimate" and "Save tracking". The button that was needed stood far below, looked like the others, and named a status, not an action.
- **Root cause:** Each feature was added to the page and tested by itself. Nobody had walked one order from sign-in to delivered and counted. The order of the work was written only in the guide.
- **Action:** We counted clicks, menu searches and filled buttons first. Then the page was turned around: the present step on top with one filled button, everything else folded below, and the next order offered at the end.
- **Outcome:** No menu searches, one filled button, and the next action in the first screen. The number of clicks stayed at 7, with one more fact recorded.
- **What we learned:** The clicks were never the problem. If we had only counted those, we would have changed nothing.
- **Recommendation:** Walk each new staff feature from sign-in to the finished job, as a person who has not read the guide. Count how often they must search, and ask at every page: where am I, what do I do, what comes next, how do I go back.

### 81. Ask what is left when a rule hides something

**Certainty:** Verified with orders on both checkouts on a throwaway shop, 26 December 2026.

- **Context:** Since 25 December a Delivery Charge can hide its option after a time, or on days without delivery. The tests proved that it closed at exactly 15:00.
- **Challenge:** A product offered only with "Same day" could not be ordered from 15:00 to midnight, or on a Sunday. A customer who paid at 15:01 was refused. Nobody had reported it; another team's question made us try it.
- **Root cause:** We tested the option, not the customer. The admin guide even warned staff about it, so we knew and had turned a fault into an instruction.
- **Action:** The last option of a product stays, with its next real date. A chosen option is never refused for the time.
- **Outcome:** The same orders now go through on both checkouts, with and without promised dates.
- **What we learned:** A warning such as "leave at least one option open" in a manual is a sign that the software should do it.
- **Recommendation:** For every rule that hides, closes or refuses, add a test in which nothing else is left. Then read the manual for sentences that ask staff to prevent a fault.

### 83. A test that is faster than a person finds other things than a person

**Certainty:** Verified on staging and on a throwaway shop, 26 December 2026.

- **Context:** A script placed an order on staging and took it through all statuses in under two minutes.
- **Challenge:** Two of seven emails were found, and the first attempt was refused with "Please select a delivery option". Both looked like faults that lose orders and messages.
- **Root cause:** Two different things. The emails wait about a minute in WooCommerce's queue, and the plugin leaves out a status that is already over. The script changed the status every few seconds and read the emails before the queue was empty. The refusal was real: the button could be pressed before the options had arrived, and a slow server gives a customer enough time to do that.
- **Action:** The order notes showed which emails had been made. The queue's times explained the rest. The button now waits for the options.
- **Outcome:** One wrong alarm closed with evidence, one real fault repaired.
- **What we learned:** On a fast test shop neither showed. Switching on the staging shop's setting, and slowing the answers down, showed both in minutes.
- **Recommendation:** Give a test shop the same WooCommerce features as the real one. Try each step that loads something with an answer that takes several seconds, and with one that never comes.

### 84. A list made of two sources needs its search tested with both

**Certainty:** Verified on staging and on a throwaway shop, 26 December 2026.

- **Context:** Delivery Work shows orders with a shipment, from our own table, and cash on delivery orders that have none yet, from a short list of order numbers.
- **Challenge:** On staging, an order stood in the list under its number, and a search for that number answered that nothing matched.
- **Root cause:** The search asked only our own table. The waiting orders were left out on purpose while searching, so as not to show ones that don't match. No test searched for a waiting order.
- **Action:** The search now finds the order first, by number, name or phone number, and then shows what each of the two sources knows about it. Both kinds of line start with the order number.
- **Outcome:** Every line of the list can be found by its order number and by its customer.
- **What we learned:** We had tried the staff pages at length by clicking from the list, and no trial record mentions a search for a waiting order. A search that wrongly finds nothing looks the same as an order that does not exist, so staff would not have reported it.
- **Recommendation:** Take one line of each kind from a list and search for its number and its name. When a search finds nothing, say what was looked for, and check whether the thing exists at all.

### 85. Rehearse the first day on a shop that already sells

**Certainty:** Verified with browser orders on a throwaway shop, 26 December 2026. Not yet done on the live shop.

- **Context:** The plugin was tested on staging, which had been set up step by step since autumn, and on clean test shops made by a script. The live shop has never had it.
- **Challenge:** We installed it on a shop with old products, old orders and a flat rate, in the order a person would follow. Three faults showed in a few hours. Shoppers in Accra were offered the bus station option and then refused. With one WooCommerce setting forgotten, every order was refused, and the health check said nothing was wrong. After a partial refund, staff were told to pack the first quantity.
- **Root cause:** Our test shops always had the town list and the delivery method, because the script adds them. So a missing step was never seen. The training page even said that the town list wasn't needed, which was not true for this case.
- **Action:** The page asks for the region, the health check reports the missing method as an error, and the staff page shows what the order has now. The steps are in the [operations guide](docs/operations/OPERATIONS_GUIDE.md#first-install-on-a-shop-that-already-sells) in the order we tried them.
- **Outcome:** The same shop then took a delivery order for Accra, one for Kumasi and a pickup order, and went back to its flat rate when the plugin was switched off.
- **What we learned:** A set-up script hides the mistakes a person will make. A health check that never saw the mistake can't warn about it.
- **Recommendation:** Before a go-live, rehearse the install on a shop with history. Leave out one step at a time, and check that something tells you which one is missing.

### 86. Settle who decides before joining two lists

**Certainty:** Verified with a stand-in for ERPNext on a throwaway shop, 26 December 2026. Not yet tried with a real ERPNext.

- **Context:** Shops with ERPNext get a second list of closed days, next to the shop's own.
- **Challenge:** Our first plan let the shop's own line win. The ERPNext team had planned the opposite, and both plans looked complete on their own. The first format also had only closed days, so it could not say "we do deliver this Sunday".
- **Root cause:** Both teams had started with the format of the data. Nobody had written down what happens when the two lists disagree.
- **Action:** The owner was asked who has the final say. The answer decided the format: a list of closed days, a list of open days, and "in neither" for what the shop decides. Nothing was built before that.
- **Outcome:** The reading was written once. The rule fits in a table of three lines, and staff see it beside each day.
- **What we learned:** A company's time zone and the shop's can have different names for the same clock ("Africa/Accra" and "+00:00"). Comparing names would have warned every shop in Ghana, which only a run on a real page showed.
- **Recommendation:** When two systems hold the same kind of setting, write the table "A says, B says, result" first and let the owner confirm it. Compare what a value does, not how it is written.

### 87. Follow a record to its end, not only through its life

**Certainty:** Verified on a throwaway shop, 26 December 2026.

- **Context:** Another team asked what happens to our records when a shop's orders are deleted.
- **Challenge:** The customer's details went, as designed and tested. The shipments stayed, and Delivery Work showed them as open deliveries for "Customer unavailable".
- **Root cause:** Deleting an order was built as a privacy question only: which details must go? Nobody asked what staff see the next day. Our privacy page even said "their rows stay".
- **Action:** The records go with the order. The test now deletes orders in both ways that WooCommerce stores them, through WooCommerce and through WordPress, and counts the rows of every table.
- **Outcome:** Nothing is left behind, except where a rider still holds cash. That record is money and has to stay.
- **What we learned:** WordPress's own delete does not call WooCommerce's hook when orders are posts, so listening to one hook would have missed the trash clean-up. The other way round, WordPress can delete an old copy of an order that still exists, so the hook alone proves nothing.
- **Recommendation:** For each thing the plugin records, try create, change, trash, restore and delete for good, and look at the staff pages after each. Before removing anything because of a hook, ask the database whether the order is really gone.

### 88. "It is set up somewhere" is not "a customer reaches it"

**Certainty:** Verified with browser orders on a throwaway shop, 26 December 2026.

- **Context:** A day's work had just added an error for a shop where the delivery method is in no shipping zone.
- **Challenge:** We copied the zones of a shop that has grown over years: several zones for cities, some for codes that the checkout no longer offers, and one for everywhere. With the method in the first of them, the health check showed no error, and checkout refused every delivery order.
- **Root cause:** The check asked whether any zone has the method. WooCommerce asks which zone fits the address first. Our rehearsal shop had only one zone, where both questions have the same answer.
- **Action:** The check now asks WooCommerce for the zone of each region and names the regions that miss the method.
- **Outcome:** The same shop shows the error with the method in the wrong zone, and none with a zone for the whole country at the top. Orders then go through.
- **What we learned:** The way back changed too. With the new zone at the top, switching the plugin off left customers without any delivery until that zone was deleted.
- **Recommendation:** Rehearse with a copy of the real shop's settings, not with tidy ones. Let a health check follow the customer's path, and rehearse the way back again after each change to the steps.

### 89. Being right is not the same as being readable

**Certainty:** Verified. The owner's words on 26 December 2026, about a picture of the page.

- **Context:** The first Delivery Report had to say how every figure is counted. So the page showed about 35 figures in five tables, each with its rule beside it.
- **Challenge:** The owner found it chaotic and not understandable at a glance.
- **Root cause:** We checked the figures against a hand count, and the page on a phone, in French and for each role. Nobody asked what a person sees in the first five seconds. Every line had the same weight, and the page never said what to do next.
- **Action:** Four answers first, then what is still open, then the rules, closed. The owner then asked: "is this really the best?" It was not. The page still left the judging to the reader, compared with nothing, and its buttons led to a general page. Now it opens with a plain sentence, shows the period before, and links each order that needs someone. The figures did not change.
- **What we learned:** The first repair moved things around. Only the second asked what the reader has to decide. "Explain every figure" was met by showing every explanation at once. An explanation has to be easy to find, not always in view.
- **Recommendation:** Before a page is called done, look at a picture of it for five seconds and write down what it told you. If that is not the question people open it for, change the order, not the wording.

### 90. A saved copy is right on the day of the order, and only then

**Certainty:** Verified on staging and on a throwaway shop, 26 December 2026.

- **Context:** An order keeps a copy of the delivery choice, so that later changes in the settings don't change old orders. Staff see that copy in the box "Delivery information".
- **Challenge:** After GH₵10 of a GH₵50 delivery charge was refunded, the box still said GH₵50. The box beside it promised a day, while this one said "Monday to Saturday".
- **Root cause:** The box printed the copy and nothing else. When promised dates were added, the customer's order page got the new text and this staff box did not.
- **Action:** Staff and customers now read the promise through the same function. The charge stays as it was saved, with the refunds from WooCommerce beside it.
- **Outcome:** One order shows one promise, and a refund can't be missed.
- **What we learned:** The copy was correct. What was missing was what had happened since.
- **Recommendation:** When a page shows a saved copy, ask which later events change its meaning, and show them beside it. When a text changes for customers, search for every staff page that prints the same field.
- **It happened again:** the same evening staging showed "ready in 5 hours" on the product page and Tuesday on the order. The day from the pickup hours had reached the cart and the order, but not the product page. Search the customer pages too, from the first page to the last.

### 91. An optional field needs its own test

**Certainty:** Verified with browser orders on a throwaway shop, 26 December 2026.

- **Context:** The form of the Manual MoMo plugin has one optional field, a picture of the payment.
- **Challenge:** Sending the form with a picture failed for every customer. Without one it worked, and the unit tests and the static check were green.
- **Root cause:** The code used a WordPress function that is loaded in the admin area only. The static check knows the function, but not where it is loaded.
- **Action:** The file is loaded where it is used, and the browser tests send the form with and without a picture.
- **What we learned:** The customer had already sent the money when the form failed. The least important field stopped the most important step.
- **Recommendation:** Test each optional field filled in, as a customer on the shop's own pages. A function from `wp-admin/includes` needs its `require_once`.

### 92. Every "delivery" text assumed a door

**Certainty:** Verified in code and with a walk on a throwaway shop, 26 December 2026.

- **Context:** The shop sends parcels outside Greater Accra to a bus or parcel station. That is one of its Delivery Options.
- **Challenge:** The owner walked such an order on staging. The buttons worked, but the customer read "Estimated delivery to your address" and "on the way to you", and staff were told that a rider was going to the customer.
- **Root cause:** The plugin knew two ends for an order, the customer's address and the shop's counter. The station existed only in the option's name, which people read and code does not. Our own walks used an ordinary home delivery.
- **Action:** The Delivery Option has a tick for "ends at a station". The step, the customer's page, the emails and the rider's page all ask that one place. The name of the option is not searched for the word "station".
- **Outcome:** An order to a station went from start to finish in a browser without a word about an address or a rider to the customer. An ordinary delivery reads as before.
- **What we learned:** Working buttons do not show that the words are true. A walk with one kind of order says nothing about the others.
- **Recommendation:** Walk one order for every Delivery Option the shop really sells, and read each sentence as the customer. When a fact changes what people read, store it as a fact.

### 94. A right is not a role

**Certainty:** Verified with browser tests on a throwaway shop, 27 December 2026.

- **Context:** In the Manual MoMo plugin, only administrators choose the staff who confirm payments.
- **Challenge:** The code asked for WordPress's right `manage_options` and called whoever has it an administrator. Roles can be changed, by hand or by another plugin, so another role can have that right too.
- **Root cause:** We tested with the roles as WordPress and WooCommerce ship them. Shops change them.
- **Action:** The plugin asks for the role Administrator, and for the person's own entry on the staff list. The browser tests give another role more rights and check that nothing opens.
- **What we learned:** A rule that names people needs a check that names people. A general right answers another question.
- **Recommendation:** For money, check the narrowest thing the rule means. Test permissions with a role that has more rights than usual, not only with the default roles.

### 95. The page and the order must count the same way

**Certainty:** Verified with both checkouts on a throwaway shop, 27 December 2026.

- **Context:** One order a day can be collected at a location. An unpaid order holds its day for an hour.
- **Challenge:** After a refused payment and a changed cart, the checkout showed Tuesday. Placing the order said that Tuesday "has just been taken".
- **Root cause:** The page left the customer's own unpaid order out of the count. The code that takes the place left out only the new order itself. The tests covered a second try with the same order, but not with a new one.
- **Action:** Both use one rule for whose places count, and the place changes hands inside the lock.
- **Outcome:** The day on the page is the day the order gets. Paid orders and orders of other customers are not touched.
- **What we learned:** WooCommerce makes a new order when the cart changes after a failed payment. Everything that an unpaid order holds is then held twice by one customer.
- **Recommendation:** When a page shows what is free and other code takes it, let both ask the same function. Test the second try after a failed payment with a changed cart.

### 96. The page offered what the checkout refused

**Certainty:** Verified with browser orders on a throwaway shop, 27 December 2026.

- **Context:** A shop with its own stock wants to sell to five countries.
- **Challenge:** The product page, the cart and the checkout showed the right fee for New York. "Place order" then refused the address with the advice to choose another delivery option, and there was none.
- **Root cause:** Two rules answered the same question. The pages asked the Delivery Charges. The last step also compared the customer's country with the shop's, a rule from the time when only imported goods crossed a border. A unit test guarded that rule, so everything was green. Every order we had placed was inside one country.
- **Action:** The last step asks the Delivery Charges only. The test now says that the charge decides, and still checks that a place without a charge is refused.
- **Outcome:** Orders to the US and the UK went through with the fee that was shown.
- **What we learned:** A test can guard a rule that is no longer wanted.
- **Recommendation:** Place one whole order for every country a shop sells to. When two places answer the same question, let both ask one source.

### 97. The currency doesn't say where the customer is

**Certainty:** Verified with browser orders on a throwaway shop, 27 December 2026.

- **Context:** Mobile money is for customers in Ghana. Manual MoMo was offered whenever the checkout was in cedis.
- **Challenge:** A shop that shows dollars and takes every payment in cedis offered mobile money to a customer in New York.
- **Root cause:** Cedis stood in for "customer in Ghana". That was true for every shop we had.
- **Action:** Manual MoMo 0.1.4 asks for the billing country as well as the currency, on the server, also when an existing order is paid.
- **What we learned:** A stand-in for a fact holds until the next shop.
- **Recommendation:** Ask for the fact itself. Look for such stand-ins before a second shop starts.

### 98. A refusal nobody sees looks like a broken button

**Certainty:** Verified in a browser on a throwaway shop with the Storefront theme, on phone and desktop widths, 27 December 2026. WoodMart itself was not in the test.

- **Context:** A product needs a delivery choice before it goes into the cart. The server refuses it without one.
- **Challenge:** Another team tried the shop as a guest, pressed "Add to cart" without a region, and saw nothing happen. The message was at the top of the page. In the quick view of the theme the choice isn't there at all, so it always failed.
- **Root cause:** Our tests checked that the refusal comes and what it says, not where the shopper looks at that moment.
- **Action:** The page says it above the button and moves to the missing field. The server's check is unchanged. A browser order test asks that both the message and the button are on the screen.
- **What we learned:** A right message in the wrong place is no message.
- **Recommendation:** For every refusal, test that the words are visible from the button that was pressed. Try each place of a theme that has "Add to cart", also the quick view and a bar that stays on screen.

### 100. A test shop is not the shop

**Certainty:** Verified on throwaway shops, 30 December 2026. Both faults were made to happen and then repaired there.

- **Context:** The full setup had passed on test shops many times, with orders, prices and dates.
- **Challenge:** In a trial closer to a real host, with another theme and two versions of PHP, two things failed that no test had shown. No date appeared, and a bar of the theme printed the delivery form a second time and squeezed it.
- **Root cause:** Date rules were published from the command line. Its PHP was another version than the website's and had other time zone data, and a rule made with other data is refused. In our tests both were the same PHP. The tests also used the Storefront theme, which has no such bar.
- **Action:** Administrators now get a message when a rule and the website don't match. The filled cart was also measured, and asked far fewer questions afterwards.
- **What we learned:** A refusal without a message looks the same as "not set up". Two programs on one server aren't one environment. And counting only WordPress's own queries hid the larger half of the work, which went over the plugin's own connection.
- **Recommendation:** Publish with the PHP that serves the website, and compare the two versions first. Look at the shop as a customer, with the real theme, on a phone and on a computer, before calling a setup done. When a page is slow, count the questions on every connection.

### 102. Shoppers go back

**Certainty:** Verified with orders on a throwaway shop, as a guest and signed in, 31 December 2026. WoodMart itself was not in the test: a small stand-in set the same mark and price.

- **Context:** An item starts with the town chosen on the product page, and takes the street from the checkout form. Our order tests went from product to cart to checkout to order.
- **Challenge:** A shopper who opened the checkout, went back and added one more item saw two delivery fees on the cart page. The checkout and the order charged one. With quantity prices, five and then two more of one product became two lines, and the two cost full price.
- **Root cause:** The step that gives an item the full address ran on the checkout page and not on the cart page, so there one address looked like two. And every unknown note on a cart line counts as a difference on purpose, so a mark that the theme writes only after the line exists made the same goods look different.
- **Action:** The cart page runs that same step when it holds several deliveries and the customer's address is complete. WoodMart's mark is named as one that doesn't separate lines. Any other unknown note still does.
- **What we learned:** The straight way through a shop is the one shoppers take least. A wrong total on the cart page can lose the order, even when the order would have been right.
- **Recommendation:** Test the way back too: open the checkout, return, add more, and compare the cart page, the checkout and the order. Do it with the price rules of the theme switched on.

### 103. A list that proves a town exists doesn't prove another one doesn't

**Certainty:** Verified with the place list of 20,683 towns in Ghana and with orders on throwaway shops, 31 December 2026.

- **Context:** The region of an address decides the delivery price. A customer could leave Greater Accra in the region field and type Kumasi, and the order was taken at the Accra price.
- **Challenge:** The checkout had to refuse that without losing a single right order. The place list looked like proof: Kumasi stands in Ashanti and not in Greater Accra.
- **Root cause:** Names on a list aren't the names people write. Ningo, Labadi and Newtown are everyday names in Greater Accra, but the list has them only as Old Ningo, Labadi Villas and Ablekuma Newtown. As places of their own they stand in other regions. The first version, which passed its unit tests and every order we had thought of, would have refused all three.
- **Action:** The check gives way to every doubt: an unknown town, a name the region has too, also as part of a longer one, a small name that several regions share, and regions that used to be one. Before release it answered 1,829 everyday names and spellings with their right region. The colleague who packaged it found Ningo by trying about 230 names with the real list, and searching the list for the same pattern found the other two.
- **What we learned:** When a check can turn customers away, the important tests are the ones that must pass, not the one it was built to stop.
- **Recommendation:** Try such a check with the real data and a long list of names as people write them. When one is refused wrongly, look for the pattern in the data before repairing the one case.

### 104. "Usable" is not a speed

**Certainty:** Verified on a throwaway shop with a plain theme, 31 December 2026, one and five visitors at once. The new version has not been measured with the theme and plugins of a real shop.

- **Context:** Before the opening, our speed checks said "good" when a step took less than 6 to 10 seconds. That was meant to catch a broken shop.
- **Challenge:** The checks passed, and the shop was still too slow to buy from. The owner had to bring the standard: 2.5 seconds for a page, and about 1 second after a button.
- **Root cause:** The limit answered "does it work?" and was read as "is it fast?". Our test shop was also too clean. Every price set-up leaves its delivery-day rules behind, and each look at the dates read and checked all of them, also those of switched-off Delivery Options. After one set-up a cart took 0.6 seconds, after nine it took 2.2.
- **Action:** Each step has its own limit now, and three of four visits must meet it. The scripts that set prices up take switched-off options out of the list of date rules, and a separate step does that for the leftovers of earlier runs. A small measurement names the plugin, the theme or WordPress for each millisecond. On the test shop it showed two costs that no list of database questions had: the checks of the date rules, repeated on every request, and a list built at the start of every page for a cleanup that runs once in a while.
- **Outcome:** On the clean test shop our part of each step fell to less than half, with the same prices, dates and refusals. With nine set-ups left behind, a cart went from 2.2 seconds to 0.2, because only the rules of switched-on options are read (`dev.60`), and to 0.1 with the remembered rules.
- **What we learned:** From a clean shop we concluded that most of the wait came from others. A measurement on a used shop showed the opposite. A cost that grows with what earlier work leaves behind is invisible on a new shop. Remembering is safe when each use first asks "did anything change?", and unsafe when it relies on every change to say so.
- **Recommendation:** Agree the limits before measuring, from a published standard. Repeat every set-up about ten times on the test shop before measuring. Ask of every script that can be undone what it leaves behind, and count it. Measure an empty cart beside a full one. Measure with several visitors, but never on the live shop, and tell everyone who shares the server first.

### 105. A form that is complete for the price isn't complete for the delivery

**Certainty:** Verified on a throwaway shop with the live prices and Ghana's place list, 31 December 2026. Also with a real page store and Redis. With WoodMart on a staging shop the same evening. Of WP Rocket only its delaying script was tried.

- **Context:** The product page asked only for what the price depended on. With one price for the whole region, the region was enough.
- **Challenge:** The owner saw on the live shop that the form closed and showed a price before the town was given. The next product asked everything again.
- **Root cause:** "Enough" was defined by the price table and not by the people who deliver. The rule was right for the calculation and wrong for the customer, and it would have changed with every new Delivery Area.
- **Action:** The form asks for the whole place, always. The price rule stays for other systems and for baskets that were filled earlier. We walked the shop in a real browser, from an empty basket to an order on both checkouts, with places on and off the list.
- **Outcome:** One complete answer, one price request, and nothing to type on the next product.
- **What we learned:** The walk found what 7,500 tests did not. "Tema" stood behind 25 of its own communities in the town list. And the promised date had been missing on every page that knew the place, because WordPress prints a `true` of the script settings as `"1"`, while the script and its test compared with `true`. Two faults showed only when somebody asked who comes from elsewhere. A page stored before the update has no field for the new answer, so its visitors could not order at all. And a customer who wrote "Osu" as the town at the checkout was refused, because suddenly everybody had a chosen town to differ from.
- **Recommendation:** Make a required field easy before making it required: type the ten most common answers and look at what comes first. Before a new field becomes required, serve a page stored by the old version with the new code, once with the old script and once with the new one, and order. Look for old rules that hardly mattered until now. Give script settings to tests in the form WordPress prints them. When two versions are compared on one test shop, restart the web server at each change, or it mixes them. When a cart line can change its place, ask at once whether its delivery option goes there. When the live shop delays scripts until the first touch, take the delaying script from a public page of the shop, put it into the test shop's page, and make "Add to cart" the very first touch.

### 107. Measure the button customers press

**Certainty:** Verified on a throwaway shop in a real browser, 31 December 2026, with a stand-in for the theme's script. Not tried with the theme itself.

- **Context:** The speed measurement sent the product form as WooCommerce does by itself, and waited for the whole page that follows. The shop's theme sends the same form in the background and shows the cart in a side panel.
- **Challenge:** From the wrong request we concluded that most of the time of "Add to cart" wasn't ours, and that the new version would hardly help.
- **Root cause:** Nobody had asked how the shop adds to the cart. The side panel shows the delivery day, so the request customers make does more of our work than the one we measured, not less.
- **Action:** The measurement reads from the product page which way the shop uses, and times that one and the panel. We also walked it in a browser with a real mouse. That showed a second fault, in both ways: a press right after typing the town was lost, because leaving the field loaded the options again and the button moved between pressing and letting go.
- **Outcome:** On the test shop the background request is the step that gains most from the remembered date rules. The first press now counts.
- **What we learned:** A script that fills fields and calls the button never loses a press. Only a pointer on a page that moves does. And a request copied from the documentation isn't the request of the shop.
- **Recommendation:** Before measuring a step, look at the request the shop's own page sends. Test a button with a mouse press while the cursor is still in the last field. Don't load again what hasn't changed.

### 110. Moving the goods and moving the address are one step

**Certainty:** Verified on a throwaway shop with both checkouts, 2 January 2027. Not tried with WoodMart.

- **Context:** Customers can pick another saved place at checkout. The basket moves there and gets its new price, and the address form is filled in.
- **Challenge:** In the checkout block, an order was placed with the basket for Work and the street and name of Home. Every single part had worked.
- **Root cause:** The page wrote the new address and then asked the shop for the moved basket. The answer held the address the shop still knew, the old one, and the block put it back. The checks let it pass, because both places lie in one town and WooCommerce's address has no area.
- **Action:** The new address goes to the shop in the request that brings the new basket. If it doesn't arrive, the page says so. And the shop itself refuses the street of one saved place for a basket that goes to another, however that came about.
- **Outcome:** The order carried the whole address of Work. Home's street typed by hand was refused on both checkouts.
- **What we learned:** The page looked right for a moment, and the price was right the whole time. Only the address on the finished order showed the fault. The classic checkout never had it, because there the form is the only copy of the address.
- **Recommendation:** When two things must agree, change them in one request. Then add a check on the server that doesn't care how they came apart. After a walk through a checkout, compare the address on the order, not the one on the page.
