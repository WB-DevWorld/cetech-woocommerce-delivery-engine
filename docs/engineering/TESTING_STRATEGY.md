# Testing strategy

What is tested, where, and what green does not prove. Counts and results are from 24 December 2026 at commit `77e9b423`.

## The levels

| Level | Tool and place | Runs | What it proves |
| --- | --- | --- | --- |
| Rules and use cases | PHPUnit, `tests/Unit` | Every pull request, PHP 8.3, 8.4, 8.5 | Logic. Database and WordPress are stand-ins |
| Browser scripts | Vitest, `tests/js` | Every pull request | Script behaviour in a simulated page |
| Real database | PHPUnit with `phpunit.real-db.xml` | MariaDB 11.4, 11.8, MySQL 8.4 | Queries, locks, races, migrations |
| Real WordPress and WooCommerce | `scripts/ci-*.sh`, `scripts/qualification` | Every pull request that changes code | Install, upgrade, checkout through HTTP, order storage |
| Package | `package-on-merge.yml` | Merges to `master` and the M2 line | The ZIP installs on two empty sites |
| Browser | Playwright, `tests/playwright` | By hand | Few cases. Not in CI |
| Throwaway shop | By hand, in a browser | Before each package | A person can buy something |
| Staff acceptance | [Acceptance list](../../scripts/qualification/m2/acceptance-cases.md) | On training or staging | It works for the people who use it |

**Results of the review:** 7,201 PHPUnit tests with 42,215 assertions passed (PHP 8.3), 207 Vitest tests passed, and the control plane check passed. The real-database, WordPress and Playwright levels were **not** run in the review. Their last green CI run before the merge into `master` is in pull request 287.

## Commands

```bash
vendor/bin/phpunit                              # everything that needs no database, about 4 minutes
vendor/bin/phpunit tests/Unit/Shipment          # one folder
vendor/bin/phpunit --filter DeliveryPriceConfirmationTest # one class
vendor/bin/phpunit -c phpunit.real-db.xml       # needs the CETECH_DE_REAL_DB_* variables
npx vitest run
bash scripts/ci-lint-php.sh .
php scripts/verify-control-plane.php            # rules, records and documentation
node scripts/verify-product-control-plane.mjs --self-test
```

## What to test for which change

| Change | At least |
| --- | --- |
| Rule or calculation | Unit test, with limits and empty values |
| SQL | A real-database test on MariaDB and MySQL |
| A limit or once-only rule | Simultaneous requests on a real database |
| Something a shopper sees | A browser, classic and block checkout, phone and desktop width |
| Prices, checkout or order data | An order placed in a throwaway shop, delivery and pickup |
| Migration | New install, upgrade from the last release, and the way back |
| Admin list, count or export | A catalogue of the real size, with queries counted |
| REST or events | The contract file, which a test compares with the code |

Test data must look like real data: ids that contain `|`, empty strings, long names, and invented people.

## Adding a real-database test class

1. Give it a group and list the group in `phpunit.real-db.xml`, and as excluded in `phpunit.xml`.
2. Add its minimum number of tests in **two** places in `ci.yml`: the MariaDB 11.4 step and the `PROOFS` list of `php85-more-databases`. The minimum makes a silently skipped class fail.

## Page reads

`scripts/qualification/page-read-budget.php` runs in the WordPress job. It turns the checkout switches on, opens the home, account and shop pages with an empty cart, and fails when the plugin makes 10 or more database reads or opens a database connection of its own. It lists the reads it found. By hand, on a disposable site: `wp eval-file scripts/qualification/page-read-budget.php http://localhost:8080 --use-include`.

WordPress's own query count misses the plugin's separate connections, so the check asks the database server for those.

## Known gaps

| Gap | Effect | Suggested action |
| --- | --- | --- |
| No complete purchase in a browser in CI | The worst checkout faults were found by hand | Ten purchases on each package |
| Nothing measures time, or the number of queries in the admin, on product pages, or with goods in the cart | Slow pages were found by staff | A large made-up catalogue with query limits |
| No automated accessibility test | Keyboard and screen reader use rests on review | Add axe checks to the browser tests |
| Coverage is not measured | Nobody knows what is never run | Measure once, then decide |
| WoodMart, WP Rocket, WOOCS, B2BKing and Paystack are not in any test | Only staging has them | Staging checks in [RUN-STATE.md](../m3-m8/RUN-STATE.md#checks-to-include-in-the-staging-test) |
