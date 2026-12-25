# CI, builds and releases

How a change becomes a package, and a package becomes an installed version. **VERIFIED** from `.github/workflows` and GitHub's settings on 24 December 2026.

```mermaid
flowchart LR
  A[Pull request] --> B{8 required checks}
  B -->|green and reviewed| C[Merge]
  C --> D[Package per merge<br/>90 days]
  C --> E[Build Release Package<br/>by hand, 30 days]
  C --> F[Tag v*] --> G[Draft release with ZIP]
  E --> H[Staging install<br/>owner's yes and backup]
  G --> H
  H --> I[Staff acceptance] --> J[Live shop<br/>separate written approval]
```

Nothing installs itself on a site. That is on purpose: Git can undo code, but not orders, emails or database changes.

## Workflows

| Workflow | Starts | Does |
| --- | --- | --- |
| [Delivery Engine CI](../../.github/workflows/ci.yml) | Pull requests to `master`, `batch/**`, `fix/m2-2026-10`, and pushes | All checks below |
| [Package on Merge](../../.github/workflows/package-on-merge.yml) | Merge to `master` or the M2 line | Builds a ZIP and installs it on two empty sites |
| [Build Release Package](../../.github/workflows/release-package.yml) | By hand, with a version and an exact commit | ZIP and `.sha256`, kept 30 days |
| [Publish Release](../../.github/workflows/publish-release.yml) | A `v*` tag | Checks version and CI, attaches the ZIP to a **draft** release |
| [Training operations](../../.github/workflows/training-ops.yml) | By hand, with a reviewer's approval | Inspect, back up, install or roll back the training site |
| [Sync training docs](../../.github/workflows/sync-training-docs.yml) | `docs/training` changes on `master` | Copies the guides to the training repository |

Delivery Engine CI keeps its test result files for 14 days and the browser screenshots for 7. Download a result you need as lasting proof and record it in the repository before then. Installable packages are kept longer: see the package workflows.

### The checks

| Check | Time | Notes |
| --- | --- | --- |
| PHP 8.3, 8.4, 8.5 | minutes | Class loading, syntax, PHPUnit |
| MariaDB 11.4, MariaDB 11.8, MySQL 8.4 | minutes | Real-database tests |
| WordPress/WooCommerce on PHP 8.5 | 30 to 57 minutes, limit 90 | Skipped for drafts and for documents only |
| Real browser orders | about 5 minutes, limit 15 | Skipped like the job above. [What it buys](TESTING_STRATEGY.md#real-browser-orders) |
| JavaScript / Vitest | minutes | |
| Control Plane | about a minute | Required records, the requirement register, the documentation check, and the [static check](TESTING_STRATEGY.md#static-check-phpstan) of the PHP code |
| CI Required Gates | seconds | Fails when any check above failed |

- "Documents only" means that every changed file is under `docs/`, is a `.md` file or is an issue template.
- A new push to a branch cancels the run before it. Let a run finish when a package depends on it.
- About 20 jobs run at once for the whole account, so many pull requests wait for each other.

### Protection on GitHub

`master`: no deletion, no force push, eight required checks on an up-to-date branch, and one approval that a new push cancels. Repository administrators can pass by it. An older rule also asks for a code owner's review and for two checks that no longer exist. Tags `v*`: cannot be changed or deleted. The batch branch has no protection of its own. Details: [REPOSITORY-PROTECTION.md](../team/REPOSITORY-PROTECTION.md).

## Version numbers

- `1.0.0-rc.N` release candidates, `1.0.0-m2.N` the accepted M2 line, `1.0.0-m3.0-dev.N` development builds. There is no `1.0.0` yet.
- New content, new number. A number is never used for two different builds.
- Four places must agree: the plugin header, `CETECH_DE_VERSION`, `Stable tag` in `readme.txt`, and the tag. A check refuses a tag that does not match.
- After raising it, run `php scripts/verify-docs.php --write` and add a line to [CHANGELOG.md](../../CHANGELOG.md).

## Build a package

1. The commit is merged and all its checks are green.
2. Run **Build Release Package** from the default branch, with the version and the full commit hash as `ref`.
3. Check that the run prints the commit you meant.
4. Download the ZIP and its `.sha256` before 30 days pass, and compare them.
5. Record version, commit, run number and SHA-256 in [RUN-STATE.md](../m3-m8/RUN-STATE.md).

Installing it is in the [operations guide](../operations/OPERATIONS_GUIDE.md#install-or-update).

On Windows the same build is `scripts/build-v1-rc-package.ps1 -Version <version>`. Its exclusion list is the truth about what a package leaves out.

## Known problems

- **Packages up to `dev.10` hold `hq/`** (from `dev.8`) **and most of `docs/` and `scripts/`.** The build script now leaves these folders and the records in the root folder out, and the package check refuses a package that has them. The first smaller package is the one after `dev.10`.
- One job depends on a PHP archive that we do not control. It broke at least three times ([lesson 27](../../LESSONS_LEARNED.md#27-things-you-download-will-change-or-vanish)).
- Dependabot alerts are off until the owner turns them on ([how](DEVELOPMENT_GUIDE.md#dependencies)). Actions are mostly pinned by tag.
