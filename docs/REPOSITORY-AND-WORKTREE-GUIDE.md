# Repository and worktree guide

How the repository is organised, how to work in it safely with Git worktrees, and how to recover work. Rules here come from [`AGENTS.md`](../AGENTS.md), [`CONTRIBUTING.md`](../CONTRIBUTING.md) and [`docs/team/`](team/); if this guide disagrees with them, they win.

## The repository

- **Authoritative repository:** `https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine`. The default branch is `master`. The repository is public, and rulesets protect `master` and the `v*` tags.
- **Earlier repository:** `janelove-tech/cetech-woocommerce-delivery-engine` was the project's first home (July–August 2026). An audit on 20 December 2026 found that every commit and tag in it is also in WB-DevWorld. It is a historical reference only: do not push to it, branch from it or open pull requests there.
- When using the GitHub CLI, name the repository explicitly (`--repo WB-DevWorld/cetech-woocommerce-delivery-engine`), or set it once per clone with `gh repo set-default WB-DevWorld/cetech-woocommerce-delivery-engine`.

## Branch lines

There can be more than one active line at a time. [`docs/STATUS_CURRENT.md`](STATUS_CURRENT.md) and `CURRENT-WORK.md` say which lines are current and what each contains.

| Line | Purpose |
|---|---|
| `master` | Canonical release branch. It changes only through reviewed pull requests. |
| `batch/**` | Temporary integration branch for a multi-owner milestone, owned by the integration editor. Task branches merge into it, and the owner merges it to `master` at the documented gates. |
| `fix/<milestone>` (for example `fix/m2-2026-10`) | Maintenance line for an accepted milestone, when one is needed. Its fixes reach `master` through a merge or a batch. |
| `ws1/**`, `ws2/**`, `ws3/**`, `fix/**` | One bounded task each, owned by that workstream (`OWNERSHIP.md`). |

Do not create permanent `develop`, `qa`, `uat`, `integration` or `archive/**` branches.

To see how two lines relate:

```bash
git fetch origin --prune
git rev-list --left-right --count origin/master...origin/batch/<name>   # commits only on master, only on the batch
git merge-base --is-ancestor origin/master origin/batch/<name> && echo "batch contains master"
```

## Working with worktrees

A worktree is a second working folder attached to the same local repository. Use one worktree per task, so that each task has a clean, known base.

```bash
# Create, from a fresh base
git fetch origin --prune
git worktree add ../<repo>-<task> -b ws3/<task> origin/master

# See what exists
git worktree list

# Remove, only once its branch is pushed and its work is merged or abandoned
git -C ../<repo>-<task> status --short     # must print nothing
git worktree remove ../<repo>-<task>       # refuses if the worktree has changes; do not add --force
git worktree prune                         # forgets worktrees whose folders were already deleted
```

- A worktree shares branches, stashes and objects with the main checkout. Removing a worktree does not delete its branch.
- Untracked and ignored files (`vendor/`, `node_modules/`, local notes) are per folder. A new worktree starts without them. If `composer install` cannot run locally, copy `vendor/` from another checkout of the same `composer.json`, then run `composer dump-autoload`.
- **Worktrees do not isolate environments.** Two worktrees pointed at the same WordPress site share its database, carts, sessions, orders, Redis, WP Rocket and Action Scheduler ([`team/ENVIRONMENTS.md`](team/ENVIRONMENTS.md)).
- Never delete a worktree folder by hand while it still has uncommitted or unpushed work.

## Keeping a checkout in sync

```bash
git fetch origin --prune
git switch master
git merge --ff-only origin/master      # moves forward only; stops if master has local commits
```

- Use fast-forward-only updates on `master`. If it refuses, find out why before doing anything else.
- Never use `git reset --hard`, `git clean -fd` or `git clean -fdx` in a checkout that may hold local material. `git clean -fdx` also deletes ignored files.
- Never force-push, and never rewrite another developer's branch.

## Local material that is not in Git

The repository is public, and anything inside a working folder is one `git add -A` away from being published.

- Keep credentials outside the repository. A gitignored `.env.local` is the documented minimum (`DEVELOPMENT-ENVIRONMENT.md`); a private folder outside every checkout is safer.
- Keep chat exports, live-site evidence, customer data, third-party licensed files (for example themes) and personal notes outside the working folder too.
- Keep archives and backups outside the working folder, so that a re-clone or a `git clean` cannot remove them.

## Release packages

- Packages come from the **Build Release Package** workflow (`.github/workflows/release-package.yml`). Run it manually with a version and an exact branch, tag or SHA. The commit GitHub shows on the run is the commit of the workflow file it ran from (usually `master`). The packaged source is the `ref` you entered; its "Show source provenance" step prints the exact SHA.
- **The workflow artifact expires after 30 days.** Download it, check the `.sha256`, and either keep it in a backup or attach it to a GitHub release before it expires.
- Release tags (`v1.0.0-*`) never move, and a released version's ZIP is never rebuilt or replaced.

## Recovering work

1. **From GitHub:** every pushed branch and tag can be fetched again with `git fetch origin`. Pull requests merged with a normal merge commit keep all their commits in the target branch's history.
2. **From a local Git bundle**, if someone made one of local-only branches, stashes or tags:

   ```bash
   git bundle verify <file>.bundle          # run inside any repository
   git init --bare restore.git
   git -C restore.git fetch <file>.bundle 'refs/*:refs/*'
   git -C restore.git for-each-ref          # check the restored refs
   ```

   Then inspect or cherry-pick from `restore.git`. Never restore into a working checkout by resetting it.
3. **Stashes** live only in the local repository that made them. Push work to a branch instead of leaving it in a stash.
