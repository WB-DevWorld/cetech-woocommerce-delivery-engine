# Repository Authority and Chronology

Use this order when sources conflict:
1. the owner's newest explicit instruction, for the subject it names;
2. approved business requirements and accepted decisions: the owner's decision register, the product control plane below, accepted ADRs and contracts;
3. current authoritative documents: project governance, `CURRENT-WORK.md` and `docs/STATUS_CURRENT.md`;
4. verified implementation: code, immutable release refs, and current release and QA evidence;
5. current workstream task and handoff records;
6. historical documents, work-history and conversation exports, private AI memory;
7. unresolved proposals;
8. new recommendations and assumptions.

The owner set this order on 31 December 2026 ([decision 68](knowledge/TECHNICAL_DECISIONS.md)). Before that, code stood above accepted decisions.

**Two different questions.** For what *should* happen, the order above decides. For what *does* happen, such as what is released, installed or switched on, only code, release refs and evidence count, and no document can overrule them. When the two answers differ, that is a gap: write it down with its evidence. Never rewrite an approved requirement to match the code.

Existing project governance files such as `docs/PROJECT-GOVERNANCE.md`, `docs/PROJECT-RULES.md` and `docs/AI-HANDOFF.md` remain important. They must be reconciled against newer repository/release truth; stale historical implementation-status statements must not override newer evidence.

`PROJECT_KNOWLEDGE_INDEX.md` and the pages it calls the knowledge base explain and connect these sources. They do not outrank them, except `docs/reference/CODE_REFERENCE.md`, which is generated from the code.

Never erase historical decisions merely because they are superseded. Mark them historical/superseded and link to the newer authority.

## Product control plane

The owner-accepted product-truth baseline is published under `docs/product/`. Use each artifact only for the truth it governs:

| Artifact | Governing truth |
|---|---|
| `docs/product/PRODUCT-CONSTITUTION.md` | Product identity, ownership boundaries, architectural invariants, and negative invariants |
| `docs/product/CAPABILITY-REGISTRY.yaml` | Machine-readable Requirement IDs, atomic requirements, release intent, and conformance classification |
| `docs/product/CAPABILITY-REGISTRY.md` | Human-readable rendering of the registry; the YAML file wins if registry rows differ |
| `docs/product/RELEASE-SCOPE.md` | Stable 1.0 inclusion, post-1.0 completion, optional certification, and deferral boundaries |
| `docs/product/COMPATIBILITY-CERTIFICATION.md` | Designed, implemented, tested, and physically certified compatibility claims |
| `docs/product/DECISION-CONFLICT-REGISTER.md` | Explicit owner decisions, chronology, supersessions, and negative-invariant findings |
| `docs/product/DESIGN-CODE-TRACEABILITY.md` | Evidence-backed mapping between product requirements and inspected implementation |
| `docs/product/REALIGNMENT-PLAN.md` | Approved dependency order, protected foundations, and implementation waves |
| `docs/product/AUDIT-MANIFEST.yaml` | Audit provenance, counts, limitations, acceptance checkpoint, and resume state |
| `docs/product/README.md` | Package index, source coverage, limitations, and publication boundary |
| `docs/PHP-RUNTIME-POLICY.md` | Supported/certified PHP 8.3–8.5.x, minimum 8.3, CETECH production 8.5.x, CI matrix |

`CURRENT-WORK.md` and `docs/STATUS_CURRENT.md` continue to govern live work authorization and release/deployment state. Product-control-plane artifacts do not by themselves prove that a capability is implemented, accepted, released, certified, or deployed. A newer explicit owner decision may amend the baseline, but the change must be recorded in the decision register and reflected in the registry without renumbering frozen Requirement IDs.
