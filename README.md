# CETECH WooCommerce Delivery Engine

A WooCommerce plugin that adds delivery and pickup choices, delivery pricing, shipment records and tracking on top of WooCommerce. WooCommerce remains the commerce authority. The WordPress plugin readme is [`readme.txt`](readme.txt).

**New here? Start at the [project knowledge index](PROJECT_KNOWLEDGE_INDEX.md).** It leads to the overview, architecture, guides, operations, decisions and lessons.

## Status

The plugin is pre-release (`1.0.0-*` release candidates and milestones). Do not infer the current release, deployment or authorised work from this file. Check these instead:

- [`docs/STATUS_CURRENT.md`](docs/STATUS_CURRENT.md): release and deployment state. The newest section is at the top.
- [`CURRENT-WORK.md`](CURRENT-WORK.md): authorised work in progress and central-file leases.
- [Releases](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/releases) and tags (`v1.0.0-*`): published packages. Tags never move.

## Requirements

- WordPress 6.5 or later and WooCommerce 8.0 or later. `readme.txt` has the tested-up-to versions.
- PHP 8.3 to 8.5.x. The CETECH production target is PHP 8.5; see [`docs/PHP-RUNTIME-POLICY.md`](docs/PHP-RUNTIME-POLICY.md).

## Where to start reading

The [project knowledge index](PROJECT_KNOWLEDGE_INDEX.md) lists every page by reader and by subject. [`docs/NAVIGATION.md`](docs/NAVIGATION.md) gives the reading order for people and AI agents and says where everything lives. [`docs/REPOSITORY-AND-WORKTREE-GUIDE.md`](docs/REPOSITORY-AND-WORKTREE-GUIDE.md) covers the repository, the branch lines and safe worktree use.

Before changing anything, read [`AGENTS.md`](AGENTS.md), [`docs/AUTHORITY.md`](docs/AUTHORITY.md), [`OWNERSHIP.md`](OWNERSHIP.md), [`CURRENT-WORK.md`](CURRENT-WORK.md) and [`CONTRIBUTING.md`](CONTRIBUTING.md).

## Development setup

```bash
composer install
npm ci
```

The [development guide](docs/engineering/DEVELOPMENT_GUIDE.md) has the rest: a test shop, where code goes, and standards.

## Checks that CI also runs

```bash
vendor/bin/phpunit
php scripts/verify-control-plane.php
bash scripts/ci-lint-php.sh cetech-woocommerce-delivery-engine.php uninstall.php src database
npx vitest run
```

If your PHP build does not load the SQLite extensions by default, run PHPUnit as `php -d extension=pdo_sqlite -d extension=sqlite3 -d memory_limit=2G vendor/bin/phpunit`.

CI also runs PHP-version, MariaDB and WordPress/WooCommerce jobs that need their own environments; see [`.github/workflows/ci.yml`](.github/workflows/ci.yml).

## Building a release package

Packages are built from an exact committed ref by the **Build Release Package** workflow ([`.github/workflows/release-package.yml`](.github/workflows/release-package.yml)). Run it manually with a version and a branch, tag or commit SHA. It uploads the ZIP and its `.sha256` as a workflow artifact, which **GitHub deletes after 30 days**. Before then, download and verify the artifact, or attach it to a GitHub release. The local equivalent is `scripts/build-v1-rc-package.ps1`, documented with versions and releases in [`docs/engineering/CI_CD_AND_RELEASE.md`](docs/engineering/CI_CD_AND_RELEASE.md).

Never rebuild or overwrite a package under a version that has already been released.

## Documentation

A change is finished when the pages it makes untrue are corrected in the same pull request. See [`DOCUMENTATION_MAINTENANCE.md`](DOCUMENTATION_MAINTENANCE.md).

## Security

See [`SECURITY.md`](SECURITY.md). This repository is public, so never commit credentials, customer data or private evidence.

## Licence

Proprietary. See [`LICENSE.md`](LICENSE.md).
