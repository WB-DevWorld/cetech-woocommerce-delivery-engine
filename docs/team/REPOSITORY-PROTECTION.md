# Repository Protection — GitHub Free / Public Repository

The organization currently uses GitHub Free. Protected branches and repository rulesets are therefore available while this repository is public; converting it to private on GitHub Free removes those private-repository protection capabilities.

After CI has produced stable check names, configure protection for `master` with at least:
- require a pull request before merging;
- require at least one approving review;
- dismiss stale approvals when new commits are pushed where practical;
- require Code Owner review for owned paths;
- require conversation resolution;
- require the Delivery Engine CI checks;
- block force pushes;
- block branch deletion;
- apply the rule to administrators where practical, with only deliberate emergency bypass;
- protect `v*` release tags from deletion/update through a tag ruleset if available.

The connected ChatGPT GitHub App can inspect rulesets but its exposed actions cannot create/edit repository rules. Until a human configures these settings in GitHub, documentation/CI are controls but not enforcement.


## Observed on 24 December 2026

Read from GitHub's rulesets:

- `master`: no deletion, no force push, a pull request with one approval, approvals dropped by a new push, and eight required checks on an up-to-date branch. Their names match the present workflow. The ruleset does not require a code owner's review, but the older rule below does. Repository administrators can always bypass.
- `master` also has an older branch protection rule. It asks for a code owner's review and for four checks, two of which no longer exist: `PHP / PHPUnit 8.2` and `Runtime PHP 8.1`. Recommendation: remove the old rule and keep the ruleset. That is the owner's decision.
- Tags `v*`: no deletion, no change, no force push.
- `batch/**` and `fix/**`: no rules.
- Dependabot alerts: off. The owner turned them on on 27 December 2026.

## Observation of 22 September 2026 (history)

Protected `master` is active, but the branch-protection API still reports historical required-status context names (`JavaScript / Vitest`, `PHP / PHPUnit 8.2`, `Runtime PHP 8.1`, `Control Plane`) while the current CI workflow has moved to PHP 8.3 minimum / PHP 8.5 production-target gates plus compatibility, MariaDB, WordPress/WooCommerce, Vitest, Control Plane, and `CI Required Gates`.

Do not interpret the historical branch-protection context list as the current PHP support policy. The current support policy is PHP 8.3–8.5.x. Repository protection should be reviewed in GitHub UI/rulesets so enforced check names match the current CI workflow; this documentation task does not silently alter repository rules.
