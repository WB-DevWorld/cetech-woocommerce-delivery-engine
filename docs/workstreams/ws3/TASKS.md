# WS3 Tasks — wbdevworld

> **History.** This file was last true in September 2026 and authorises nothing. For the present state read [`docs/STATUS_CURRENT.md`](../../STATUS_CURRENT.md) and [`docs/m3-m8/RUN-STATE.md`](../../m3-m8/RUN-STATE.md).

## WS3-P0 — Canonical repository/source recovery
**COMPLETE.** Historical recovery, RC.10–RC.12 promotions, product-truth publication, and subsequent post-RC.12 fix integration are preserved in GitHub history.

## WS3-P1 — Control plane / CI
**ACTIVE NARROW CLOSEOUT under Issue #45.**
- retire obsolete PR #15;
- synchronize all living status/control-plane documentation to post-#32 truth;
- classify surviving branches;
- retire only branches proven safe;
- run CI and merge the docs-only synchronization.

## WS3-P2 — Release governance
RC.12 remains immutable. RC.13 is not authorized. Training `1.0.0-dev.attention-count.1` is qualification evidence only. Pilot/FLAIROC/production promotion remains a separate owner decision.

## WS3-Q1 — Next product milestone
Not yet authorized. After Issue #45 closes, select the next Stable-1.0 realignment/product milestone from the owner-approved product control plane and open a fresh issue/branch from current protected master. Do not automatically start Wave 1 or Stage 15.
