## Task / workstream
- Task:
- Workstream / owner:
- Base SHA:
- Head SHA:
- Batch/milestone:

## Scope

## Central leases / shared contracts affected

## Tests and evidence
- Composer:
- PHP lint (8.3 minimum supported and 8.5 production target):
- PHPUnit (include PHP 8.3 minimum, PHP 8.4 compatibility, PHP 8.5 CETECH production target):
- JS:
- Package/extracted ZIP (if applicable):
- Runtime/browser/staging evidence (if applicable):
- PHP 8.5 WordPress/WooCommerce/HPOS evidence (if this change can affect runtime):

## Experience and quality check
Answer each question that applies with one result: **Verified** (say where, on which build and conditions), **Failed** (link the issue), **Unknown** (not run yet; name the next check) or **N/A** (give the reason). "Not tested" is Unknown, not N/A. A wording-only change needs Q2, Q4 and Q6; a change to price, checkout, order snapshot, shipments or permissions needs all ten.

- Q1 Need: which shopper or staff task does this help, and could a setting or a simpler path do instead?
- Q2 Fit: does it use the same terms as `docs/ADMIN-UI-LANGUAGE-GUIDE.md` and fit the host theme?
- Q3 Journey: can people start, finish, leave and come back (product page, cart, checkout, order, shipment)?
- Q4 States: is every affected state honest (loading, unavailable, failed, pending, changed, unknown)? Nothing unconfirmed shown as done, and no zero-fee fallback.
- Q5 Correctness: does the effect happen once, on the server, within the user's capability (price, snapshot, shipment)?
- Q6 Inclusion: keyboard, screen reader, zoom and small screen checked for changed UI?
- Q7 Adaptation: Classic and Blocks checkout, cached pages, mobile data, different roles?
- Q8 Performance: quote time, queries, extra connections or locks, and page weight compared with before?
- Q9 Trust: no private supplier/origin data or secrets exposed; WooCommerce stays the money authority?
- Q10 Handoff: for anything another system or person receives, who confirms it and who recovers a failure?

## Documentation
Pages corrected because this change made them untrue, and lessons recorded (see `DOCUMENTATION_MAINTENANCE.md`), or why none:

## Environment / remote side effects

## Security/privacy review

## Out of scope / deferred

## Handoff
- Next owner/action:
