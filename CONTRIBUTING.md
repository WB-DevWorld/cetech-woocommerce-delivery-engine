# Contributing

The steps in detail, with set-up and standards, are in the [development guide](docs/engineering/DEVELOPMENT_GUIDE.md).

1. Read `AGENTS.md`, `OWNERSHIP.md`, `CURRENT-WORK.md`, `docs/AUTHORITY.md` and your workstream package.
2. Work only on an explicitly authorized task from a clean known base.
3. Use `ws1/**`, `ws2/**`, `ws3/**` or `fix/**`; multi-owner milestones use neutral `batch/**` integration branches.
4. Keep commits scoped. Preserve unrelated work. Never force-push another developer's branch.
5. Run the task's required checks and inspect the diff before handoff.
6. Correct the documents your change makes untrue, in the same pull request. `DOCUMENTATION_MAINTENANCE.md` says which.
7. Handoff exact base/head SHAs, changed paths, evidence, environment/side effects, blockers and next action.
8. Critical WS3-authored changes require another competent human reviewer.
9. No AI approval or green CI substitutes for human production authorization.
