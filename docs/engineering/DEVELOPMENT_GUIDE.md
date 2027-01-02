# Development guide

From a fresh computer to a merged change. The binding rules are in [AGENTS.md](../../AGENTS.md) and [CONTRIBUTING.md](../../CONTRIBUTING.md), and they win over this page.

## Set up

You need Git, PHP 8.3 to 8.5 with Composer, and Node 22.

```bash
git clone https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine.git
cd cetech-woocommerce-delivery-engine
git switch batch/m3-m8-2026-11     # finished work collects here, see STATUS_CURRENT.md
composer install
npm ci
vendor/bin/phpunit
npx vitest run
```

Both installs and both test runs were done on 24 December 2026 on a clean Linux machine with PHP 8.3 (**VERIFIED**: 7,201 PHP tests in about four minutes, 207 JavaScript tests).

If PHP has no SQLite by default, run `php -d extension=pdo_sqlite -d extension=sqlite3 -d memory_limit=2G vendor/bin/phpunit`.

### A shop to try things in

| Way | Use it for |
| --- | --- |
| [docker/php85-qa](../../docker/php85-qa/README.md) | WordPress with PHP 8.5 and MariaDB on `http://localhost:8085`. Install WooCommerce by hand. Not run in the review of 24 December |
| Any local WordPress with WooCommerce | Link or copy the plugin folder into `wp-content/plugins` and run `composer install --no-dev` in it |

Never point two working folders at the same shop. Staging and the live shop are not development sites: see [ENVIRONMENTS.md](../team/ENVIRONMENTS.md).

### Configuration

The plugin needs **no environment variables and no keys**. Everything is set in WordPress. For development there are two extras:

- Real-database tests read `CETECH_DE_REAL_DB_HOST`, `_PORT`, `_USER`, `_PASSWORD` and `_NAME`. The user must be able to create tables in an empty, throwaway database.
- `CETECH_DE_EMERGENCY_WRITER_DISABLED` in `wp-config.php` locks the emergency pause.

Keep passwords in a local `.env.local`, which Git ignores.

## Make a change

1. **Look first.** Search the code, the [requirement register](../product/CAPABILITY-REGISTRY.md), open pull requests and issues, and [known issues](../knowledge/KNOWN_ISSUES_AND_TECHNICAL_DEBT.md). Much already exists, sometimes switched off.
2. **Pick the base.** The batch for new work. It goes to `master` in larger merges. See [branch lines](../REPOSITORY-AND-WORKTREE-GUIDE.md#branch-lines).
3. **Claim it.** One issue or draft pull request, so nobody does the same work ([lesson 34](../../LESSONS_LEARNED.md#34-two-people-repairing-one-fault-repair-it-twice-differently)).
4. **Build small.** One behaviour, behind a switch if a shopper or staff member would notice it.
5. **Test**, as in [TESTING_STRATEGY.md](TESTING_STRATEGY.md).
6. **Update the documents** in the same pull request: [DOCUMENTATION_MAINTENANCE.md](../../DOCUMENTATION_MAINTENANCE.md) says which.
7. **Open the pull request** with the template. Say what was not tested.
8. **Watch it** until it is merged.

Who may merge what is in [CURRENT-WORK.md](../../CURRENT-WORK.md). Checkout, prices, payments, permissions, database changes and anything on a live site need the owner's yes.

### Where new code goes

| You are adding | Put it in |
| --- | --- |
| A rule or calculation | `src/Domain`, with a unit test and no WordPress calls |
| A use case | `src/Application` |
| A query | A repository in `src/Infrastructure/Persistence`, with a real-database test |
| A screen, email or command | `src/Presentation` |
| Start-up wiring | A module in `src/Bootstrap/Module`, not `Plugin.php` |
| A switch | `FeatureFlags`, `FeatureFlagLabels`, `DataLifecycleManifest` |
| A table | A migration: [DATABASE_DESIGN.md](../architecture/DATABASE_DESIGN.md#how-migrations-work) |

## Coding standards

These describe the code as it is. The full rules are in [PROJECT-RULES.md](../PROJECT-RULES.md) and the [governing rules](../DELIVERY-ENGINE-GOVERNING-RULES.md).

- `declare(strict_types=1)`, `final` classes, dependencies through the constructor.
- WordPress spacing (tabs, spaces inside brackets) with PSR-4 names under `CetechDeliveryEngine\`.
- Loose types at a WordPress or WooCommerce hook, strict types inside.
- Money as amount and currency together. Never a float from the browser.
- `$wpdb->prepare` for every value. Escape on output, clean on input. Check a nonce **and** a capability for every admin action.
- Every text a person can read goes through a translation function with the plugin's text domain, and uses the words in [ADMIN-UI-LANGUAGE-GUIDE.md](../ADMIN-UI-LANGUAGE-GUIDE.md).
- Never catch an error without logging it. Never log a supplier, origin, cost, address or key.
- A comment says why, not what.
- Lines under about 160 characters, files under about 500 lines, for new code.

**Enforced:** PHP syntax, and the [static check](TESTING_STRATEGY.md#static-check-phpstan) for new faults. **Not enforced:** code style. Adding PHPCS with the WordPress rules is a **RECOMMENDED** next step.

### Translations

The plugin is written in English. `languages/cetech-woocommerce-delivery-engine.pot` lists every text that can be translated. French (`fr_FR`) is the only translation shipped.

**The French is machine-made. No French speaker has checked it.** Before a shop uses it, a French speaker should read what customers see: product page, cart, checkout, order pages, emails and the delivery status page.

- **Rebuild the template before a release package**, not in every pull request: `php scripts/make-translation-template.php`. Add `--check` to only see whether it is out of date. No CI job runs this, so a new text never fails a pull request. It needs [WP-CLI](https://wp-cli.org/) as `wp`, or `WP_CLI_PHAR=/path/to/wp-cli.phar`.
- **Write the text and the text domain as plain strings in the call.** The template is made by reading the code, so a text in a variable is missed. The script follows small wrappers such as `$this->tr( 'Text' )`. Anything else goes in its `POT_VARIABLE_TEXTS` list.
- **To bring a language up to date** after a new template: `wp i18n update-po languages/cetech-woocommerce-delivery-engine.pot languages`, translate what is empty in the `.po` file, then `wp i18n make-mo languages` and, for the block editor, `wp i18n make-json languages --no-purge` (WP-CLI 2: without `--no-purge` it takes texts out of the `.po` file. WP-CLI 3 leaves the file alone and refuses that option). Commit all four files. A text without a translation shows in English and fails no check. `TranslationFilesTest` checks that placeholders match and that the `.mo` file was made from the `.po` file.
- **To add a language**, start with a copy of the template named after it, such as `cetech-woocommerce-delivery-engine-de_DE.po`, and do the same.
- **To correct a text in one shop**, put your own files in `wp-content/languages/plugins`. They win over the ones in the plugin.
- **Never ask for a text before `init`.** WordPress then logs a notice on each page. A notice made while the plugin starts gets a function instead of a text, see `AdminNotice`. `EarlyTextsTest` starts the plugin and checks this.
- **Never compare a translated text in code.** Compare a code, or the same translated text from one method, such as `ScopedConfigurationNotices::stale_message()`.
- WordPress finds the folder by itself [from 6.8](https://make.wordpress.org/core/2025/03/12/i18n-improvements-6-8/). The plugin supports 6.5, so the main file loads it on `init`.

**These stay in English on purpose:** the messages saved with bulk jobs and imports, the System Status report and its checks, command-line output, API descriptions and error details, and role and product names. What staff type themselves, such as the name of a Delivery Option, is not part of the plugin's texts.

**VERIFIED** on 25 December 2026, WordPress 7.2 with WooCommerce 11.4.1 and Storefront, in French: guest orders for delivery and for pickup on both checkouts, the order emails, the delivery status page, the dispatch, delivery, delay and pickup emails, and the staff pages. Emails follow the language WooCommerce switches to. On WordPress 6.5.5: one text, one plural and one block editor text. **Not tested:** the Delivery status block in the editor, right-to-left layout, WoodMart, and WooCommerce's own French next to the plugin's.

### Commits and versions

- Commit messages start with a type (`fix:`, `feat:`, `docs:`, `ci:`, `test:`), as in [Conventional Commits](https://www.conventionalcommits.org/). This is a habit and is not checked. Older history does not follow it.
- Versions follow [Semantic Versioning](https://semver.org/) with a pre-release part. See [CI_CD_AND_RELEASE.md](CI_CD_AND_RELEASE.md#version-numbers).

## Dependencies

| Kind | State |
| --- | --- |
| PHP, at runtime | None. Only Composer's class loader is shipped |
| PHP, for tests | PHPUnit 10.5. `composer.lock` is ignored by Git, so it is not pinned |
| PHP, for the static check | PHPStan with WordPress, WooCommerce and WP-CLI definitions, pinned in `scripts/phpstan/composer.lock` |
| JavaScript, at runtime | None |
| JavaScript, for tests | Vitest and jsdom, pinned in `package-lock.json` |
| CI | GitHub Actions, mostly pinned by tag and not by commit |

**Checked on 27 December 2026:** `npm audit` finds nothing after the update to Vitest 4 and jsdom 29. Before it, the test tools had known faults, three of them critical. None was in anything that is shipped. `composer audit` found nothing on 24 December.

**If `npm install` stops with "Cannot read properties of null (reading 'edgesOut')"**, that is a fault in npm 10. Use `npx npm@11 install`. `npm ci` works with both.

**Alerts:** GitHub can warn when a listed tool has a known fault. **Dependabot alerts** are on since 27 December 2026. They read `master`, so an alert closes when the update reaches `master`, not the batch. An administrator can also turn on **Dependabot security updates** under Settings, Advanced Security. [dependabot.yml](../../.github/dependabot.yml) puts the security fixes for each kind of tool in one pull request and asks for no others. It works once it is on `master`.

**Rules:** add no runtime package without a written reason, because WordPress loads every plugin's classes together and versions clash. Update test tools in a pull request of their own. Run both audits before a release.
