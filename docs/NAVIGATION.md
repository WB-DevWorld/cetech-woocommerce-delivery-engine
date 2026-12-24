# Navigation: what to read, and where things live

For subjects, explanations and lessons, use the [project knowledge index](../PROJECT_KNOWLEDGE_INDEX.md). This page covers the binding rules and the folders. It is an index. It does not replace the governance files it points to. If this page and one of them disagree, the governance file wins; [`AUTHORITY.md`](AUTHORITY.md) gives the full order.

## Reading order, for people and AI agents

1. [`AGENTS.md`](../AGENTS.md): operating rules, workstreams, branch names, environment safety, release truth.
2. [`docs/AUTHORITY.md`](AUTHORITY.md): which source wins when sources conflict, and the product control plane.
3. [`docs/STATUS_CURRENT.md`](STATUS_CURRENT.md): release and deployment state.
4. [`CURRENT-WORK.md`](../CURRENT-WORK.md): authorised work in progress and who holds each central-file lease.
5. [`OWNERSHIP.md`](../OWNERSHIP.md): what WS1, WS2 and WS3 own, and the central leases.
6. [`CONTRIBUTING.md`](../CONTRIBUTING.md): the working steps for every change.
7. [`docs/team/`](team/): collaboration, environments and side effects, release governance, repository protection.
8. `docs/workstreams/ws1|ws2|ws3/`: each workstream's `TASKS.md`, `STATUS.md` and `HANDOFF.md`.
9. The task or issue you are working on.

In `STATUS_CURRENT.md` and `CURRENT-WORK.md` the newest section is at the top, and older sections are historical. Never act on an older section's "pending" or "do not merge" wording without checking what came after it.

## Where things live

| Path | Contents |
|---|---|
| `cetech-woocommerce-delivery-engine.php` | Plugin main file and version identity (a central lease) |
| `src/Bootstrap/` | Plugin wiring: `Plugin.php`, `FeatureFlags.php`, service container, activation, deactivation, uninstall, data lifecycle (central leases) |
| `src/Core/` | Requirements, capabilities, versioning, health, WooCommerce feature compatibility |
| `src/Domain/` | Domain model and contracts: configuration, coverage, offers, economics, currency, promotion, audit, data lifecycle |
| `src/Application/` | Services that use the domain: cart, checkout, calculator, configuration, bulk tools, customer context and others |
| `src/Infrastructure/` | Persistence plus WordPress and WooCommerce adapters |
| `src/Integrations/` | WooCommerce integrations: Blocks, delivery quotes, service promise, status, emergency control, WCFM, registry |
| `src/Presentation/` | Admin, frontend, email and CLI surfaces |
| `database/migrations/` | Schema migrations (schema version is a central lease) |
| `tests/` | PHPUnit `Unit/` and `Integration/` suites, `Support/` and `Fixtures/`, Vitest tests in `js/`, Playwright in `playwright/`, WordPress `stubs/` |
| `phpunit*.xml` | The default suite (`phpunit.xml`) and the SQL and real-database suites |
| `assets/` | Admin and frontend CSS and JavaScript |
| `scripts/` | CI scripts (`ci-*.sh`), control-plane verifiers, the package builder (`build-v1-rc-package.ps1`), `qualification/`, `training-ops/` |
| `.github/workflows/` | `ci.yml`, `package-on-merge.yml`, `release-package.yml`, `publish-release.yml`, `training-ops.yml`, `sync-training-docs.yml` |
| `hq/` | Delivery HQ, a separate plugin for a future central delivery service. Not deployed |
| `docker/php85-qa/` | Isolated PHP 8.5 qualification environment |
| `Design Reference/` | Admin UI design images |
| `docs/architecture/`, `docs/engineering/`, `docs/operations/`, `docs/knowledge/` | The knowledge base |
| `docs/reference/` | Reference page generated from the code |
| `docs/api/`, `docs/cli/` | Contracts for the REST API, events and commands |
| `docs/product/` | The product control plane: constitution, capability registry, release scope, compatibility, decisions, traceability, realignment plan |
| `docs/team/`, `docs/workstreams/` | Team process and per-workstream records |
| `docs/training/` | Staff training guides (start at `00-START-HERE.md`) |
| `docs/m2/`, `docs/qualification/`, `docs/recovery/`, `docs/review/`, `docs/ui/` | Milestone, qualification, recovery, review and UI records |
| `docs/*.md` (`PHASE-*`, `STAGE-*`, `POST-RC*`, `RC*-FINALIZATION`, `COR-*`, `OPENING-*`, `ISSUE-*`, `W*`) | Records of earlier stages. Treat them as history unless `STATUS_CURRENT.md` or `CURRENT-WORK.md` points to one as current. |
| `docs/REPOSITORY-AND-WORKTREE-GUIDE.md` | The repository, branch lines, worktrees, syncing and recovery |

## Search before you build

Much of what a new task needs may already exist, possibly under another name, or be in flight on a branch. Before writing new code or docs:

1. Look up the requirement in `docs/product/CAPABILITY-REGISTRY.yaml` (the YAML wins over the Markdown rendering).
2. Search the code: `git grep -n "<ClassName or hook name>"`.
3. Search the integration branch as well as `master`, for example `git grep -n "<term>" origin/batch/<name>`.
4. Check the [open pull requests](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pulls) and [issues](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues).
5. Read the owning workstream's `HANDOFF.md`.

If something similar exists, extend it or ask its owner. Do not build a parallel version.

## Rules that catch people out

- The repository is **public**. Never commit credentials, customer or order data, live-site evidence, chat exports or third-party licensed files.
- Worktrees do not isolate databases, carts, sessions, caches or external effects ([`team/ENVIRONMENTS.md`](team/ENVIRONMENTS.md)).
- Implemented, tested, CI green, approved, merged, staging accepted and production approved are separate states. Say which one you mean.
- Never move a release tag, and never overwrite a release artifact under the same version.
