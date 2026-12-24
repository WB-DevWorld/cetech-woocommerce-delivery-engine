# L2 promise rules: runtime identity, promised dates and the order freeze

Lane L2a, M3 (`DE-PROMISE-*`). Written 2026-11-28 against the Wave A contract (`fix/m3m8-wave-a-contract`). Sections 1 and 2 are deliverables 1 and 2 (PR #208). Sections 3 to 6 are the follow-up pull request: the lead's decisions of 28 November on lead-time variants, the snapshot shape and one read session, then the order freeze (deliverable 3) and the pause coupling (deliverable 4).

## 1. Runtime identity (deliverable 1)

**Problem.** `NativePromiseRuntimeCapture::capture()` (identity format 1):

- hashed the PHP binary, every executable mapping in `/proc/self/maps` and, with system time-zone data (`0.system`, as on staging), about 600 zoneinfo files, on every call;
- ran twice per product-page render;
- refused every host without `/proc`, including Windows CI;
- tied a promise to one interpreter build. Staging serves web requests on PHP-FPM 8.3 and runs cron on CLI 8.4, so a promise captured at checkout could never be used by the cron process.

**Format 3** (`PromiseRuntimeIdentity`, after the verifier review of #208) records what decides the arithmetic, and nothing about the PHP build. It reads **no file**, so it is the same for every PHP process on a host with the same tzdata, whatever its file access:

| Fact | Source | Why |
|---|---|---|
| Time-zone data version | `timezone_version_get()` | Calendars carry it, and the calculator compares it (unchanged). |
| Site zone and its transitions | `wp_timezone_string()` (UTC without WordPress), and `DateTimeZone::getTransitions()` for 2000–2040 | Dates are shown in the site zone, so a tzdata change for that zone must change the identity. It is always included. |
| Probe-zone transitions | ten fixed zones, `getTransitions()` for 2000–2040; only with `0.system` | `0.system` names no release, so the transitions stand in for it. |
| Calculation format | `PromiseRuntimeIdentity::CALCULATION_FORMAT` (1) | Bump it when the calculator or the calendar arithmetic changes a result. |

- **Id.** `tz-<version>-z<12 hex of the transition digest>-c1`, for example `tz-2025.2-z1a2b3c4d5e6f-c1`.
- **Why format 3.** Format 2 chose a strong id when `tzdata.zi` was readable and a weak one when it was not. A PHP-FPM pool with `open_basedir` and an unrestricted CLI would then derive different identities, which breaks the checkout-to-cron match the freeze needs (review finding 1). Format 2 also covered only ten fixed zones (finding 2); format 3 always covers the site zone.
- **Proof.** A test runs two PHP processes, one with `open_basedir` hiding `/usr/share/zoneinfo`, and proves they derive the same identity.
- **Cost.** It is computed once and then served from a static memo. Under PHP-FPM, static properties reset per request, so that is once per request: one zone with bundled tzdata, eleven with `0.system` (a few milliseconds).
- **Accepted residual risk.** The PHP version is deliberately left out (lane brief), so timelib differences between PHP minor versions on one host (staging: FPM 8.3, CLI 8.4) are not detected. `CALCULATION_FORMAT` covers only the plugin's own arithmetic.
- **Earlier formats** (`php-…` from format 1, `tz-…-2025b-c1` and `tz-…-tr…-c1` from format 2) still decode wherever a runtime is stored. They never match a format 3 identity, so an old input is refused as `source_changed`. No format 1 or format 2 promise exists on a site.
- **Shape.** The shape is unchanged: `timezone_data_version`, `runtime_id`, `digest`. So `PromiseInput`, the historical codec, shipment promises and every caller work unedited, including lane L1's `NativePromisePdpRuntime`.
- **Matching.** `PromiseCalculationRuntime::matches()` refuses a malformed runtime instead of raising.
- **Not recorded in the rule reference.** The agreed reference (§2.6) names the rule version, not the runtime. The frozen promise keeps the runtime id beside its groups (§4, lead's decision 2).

## 2. The promised-date provider (deliverable 2)

`PromiseRulesDateProvider` implements the contract's `PromiseDateProvider`.

### 2.1 Wiring

`PromiseRulesModule::register()` binds the provider while `enable_promised_dates` is on, and binds `NullPromiseDateProvider` while it is off or when no switch service exists. The bound provider also checks the switch on every call. `Plugin.php` is unchanged.

### 2.2 Independent of quote adoption

- The provider needs the promise site binding (`site_key`) and the Delivery Option registry. Both live in the option `cetech_de_service_promise_adoption`.
- It reads them with `get_option()` through the new `PromiseQuotePlacementActivation::stored_rules_configuration()`. That method ignores the quote prerequisites, the quote switches and the adoption `enabled` flag. It returns null for a missing or foreign binding, or for unreadable bytes. This is the file's only change (decoupling only).
- It grants no quote, placement, capture or write authority.
- Redis, coupons and the quote fences do not matter to it.

### 2.3 Where rules live: keys over the existing assignment table

There is no migration. One convention (`PromiseRuleKeys`) serves the provider and lane L2b's rules screen:

| Rule | Assignment key (`scope_kind`, `scope_id`, `service_kind`, `service_code`, `endpoint`, `endpoint_kind`) |
|---|---|
| Delivery Option rule | `global`, `0`, plus the Delivery Option's registry entry: its service kind and code, and its destination endpoint and kind (doorstep entries only) |
| Site-wide rule | `global`, `0`, `merchant`, `site_wide`, `site-wide-doorstep`, `doorstep` (reserved) |

- The policy behind a key must carry the same service, endpoint and scope. `PromiseStoredAssignment::assert_policy()` already enforces that.
- The order is the Delivery Option rule first, then the site-wide rule.
- Product and variation scopes are not consulted. Frank's model is "a Delivery Option, or site-wide". A product-scoped promise can be added later as one more candidate key.

### 2.4 Resolution, per candidate key

| Captured state | Meaning | Provider |
|---|---|---|
| `absent`, `inherit` | no rule at this scope | try the next, wider key |
| `unavailable` | the assigned version is not published, or not effective at this instant | try the next key (a future-dated option rule leaves the site-wide rule in force until it starts) |
| `disabled` | staff switched promises off for this scope | **null**; no wider rule overrides it |
| `assigned` | a published, effective rule | calculate |

### 2.5 Calculation

- The provider uses the existing `DeterministicPromiseCalculator`, on the same hypothetical, quote-free input as the staff preview (`PromiseConfigurationService::hypothetical_input()`, made public, not changed). A date shown to a customer is therefore the date staff previewed.
- Working days, holidays and cut-offs come from the rule's business calendar and cut-off.
- The useful anchor is `order_accepted`: "if the order is placed now". The provider takes the earliest `from` and latest `until` over the policy's endpoint terminal components.
- **Dates** are calendar days in the site time zone, normalized by `PromiseSiteTimezone` (§8.4; staging's `+00:00` is `UTC`). An instant at exactly local midnight is assigned by the duration unit of its component (`PromiseRuleWindowCalculator::day()`):
  - **Day units** (`business_days`, `calendar_days`; every guided rule): midnight belongs to the day it starts. A business-day completion is the start of an opening, so with whole-day openings (`00:00`–`24:00`) a completion moved past a weekend to Monday 00:00 is a Monday delivery. The earlier "midnight ends the previous day" rule turned that into a Sunday, a closed day.
  - **Minute units** (`business_minutes`, `elapsed_minutes`; technical-editor rules only): the completion is the exact end of the work, so midnight is the end of the previous day. Work ending at a `24:00` close is that day's, never the next (closed) day's.
  - Any other instant is simply its local calendar day.
- **Null** (the surface keeps the M2 duration, `DE-PROMISE-009`) when:
  - the switch is off;
  - the request is for pickup (M2 readiness text until lane L6);
  - nothing is configured;
  - no rule applies, or a rule is disabled;
  - the rule is payment-relative (`payment_confirmed` has no order-time date);
  - capacity is required (no capacity observer exists);
  - the result is not an absolute window;
  - a calendar's time-zone data differs from the runtime's;
  - the assignment has no version identity;
  - storage cannot be read.

  The provider never throws to a surface.

### 2.6 Rule reference

The reference uses the lead's agreed format, `promise:<scope>:<version uuid>`, with scope `site` or `offer-<Delivery Option id>`. The version uuid is the published policy version's immutable `version_uuid`. `PromiseEffectiveAssignment` gained an optional `version_uuid` (additive). `PromiseVersionReadService::capture_assignment()` fills it from the version row it has already locked and validated.

### 2.7 Cost, locking and caching (per request)

- **One answer** per Delivery Option, destination facts and minute. Cut-offs and openings are whole minutes, so the minute decides admission exactly; the tests cover both sides of a cut-off.
- **One storage session per request** (lead's decision 3). The first ask reads every key the request could need, in one owned session through `PromiseVersionReadService::read_assignments()`: each doorstep Delivery Option key in the registry (at most 200), and the site-wide key. Every later ask, for any Delivery Option, fact or minute, reuses that capture.
- **Eligibility at the exact instant.** Effective dates and publication are judged at the exact instant of the first ask, not at its minute. Lifecycle instants carry microseconds, so judging at the minute could show the previous state for up to 59 s after a publish (review finding 4). Each window is still calculated at its own ask's minute.
- **No row locks** (review finding 3). `read_assignments()` uses plain consistent reads inside the session's REPEATABLE READ snapshot. There is no `SELECT … FOR UPDATE`, so product pages never queue behind each other or behind staff publishing. The staff paths (`capture_assignment()`, `capture_assignments()`, lifecycle writes) keep their locking reads. A real-database test checks both: the staff capture's promise-table statements lock, and the customer read's do not.
- **A failed read is remembered** for the rest of the request (a latch). No other Delivery Option, fact or minute retries it, so an unreadable store costs one connection attempt per request.
- **The stored configuration** is read once per provider instance.
- **Cost.** At most one `mysqli` operation session per request, whatever the number of Delivery Options, with plain reads (an absent key is one query). This still needs measuring on staging with the page cache bypassed before the switch goes on (lead, LANE-PLAN §7).
- **Long-lived processes** (review finding 5). The answer memo is cleared after 512 entries. The configuration and the capture are per provider instance, so a CLI or queue process that keeps one provider for a long time should build a new one per job.

### 2.8 Authorization

`PromiseRulesReadAuthorizer` grants one exact global assignment key, read-only, under its own authority `service_promise.rules.public.v1`. It never grants a write, an author, another key or another scope. A refused grant opens no connection.

## 3. Lead time per Delivery Area and fulfilment availability (lead's decision 1, implemented)

Frank's default: lead time varies **per delivery area** and **per fulfilment profile** (for example in-store or in-warehouse), scoped to a Delivery Option or site-wide. Format 1 policies have fixed graph durations and no area or profile dimension.

**Format 2 `ServicePromisePolicy`** adds one optional field, `lead_time_variants`. There is no migration, no new table and no new column. Format 1 bodies, their digests and every existing reader are unchanged.

```text
lead_time_variants: list (1 to 64) of PromiseLeadTimeVariant {
  format_version: 1,
  destination_zone_id: int|null,          // a Delivery Area id; null = any area
  fulfilment_availability: string|null,   // in_store, in_warehouse, ...; null = any availability
  component_id: string,                   // the graph component whose duration it replaces
  duration: PromiseDuration               // the same shape as the graph's durations
}
```

- **Construction (lane L2b).** `PromiseLeadTimeVariant::create( $zone_id, $availability, $component_id, $duration )`, then a policy body with `format_version: 2` and `lead_time_variants`. It is saved through the existing lifecycle.
- **Matching** (`ServicePromisePolicy::for_destination()`), per component: area and availability (rank 3), then area only (2), then availability only (1), then the component's own duration. A request fact that is unknown never matches a variant that names it. So "area 5, any availability" outranks "any area, in store".
- **Refused at save time** (the body is parsed when it is saved):
  - two variants with the same component, area and availability;
  - a variant naming neither an area nor an availability (it would duplicate the default);
  - an unknown component;
  - a calendar the policy does not declare;
  - an empty list (use format 1);
  - format 2 without the field, or format 1 with it.
- **Use.** The provider calculates with the detached format 1 copy that `for_destination()` returns. The stored policy, its digest and its version uuid (the rule reference) are unchanged.
- **Old engine.** The quote engine (M4) reads format 2 bodies, but ignores the variants. It is off in M3.

## 4. Freeze at order placement (deliverable 3, lead's decision 2)

`PromiseOrderFreeze`:
- It hooks `woocommerce_checkout_order_processed` (Classic, priority 20) and `woocommerce_store_api_checkout_order_processed` (Blocks, priority 20). That is after the line snapshots are written (priority 10) and before the emergency final check. It runs only while `enable_promised_dates` is on.
- **Drafts** (`checkout-draft`) are never frozen.
- **Write once.** An order that already carries `_cetech_de_promise_snapshot`, even an unreadable one, is never written again, and nothing recomputes it from current rules. One exception, added on 2026-12-23: when WooCommerce resumes an unpaid checkout (order `pending` or `failed`, no shipment yet), a readable value is evaluated again at that moment.
- **Per delivery group** (the line snapshot's `delivery_group_id`, the shipping line's `cetech_de_group_id`):
  - each delivery line is asked with its Delivery Option, area, availability and quantity, at the order's creation time;
  - every line must have a promise;
  - the group promise is the latest start and latest end of its lines, because a group ships together, with the rule reference of the line that ends last;
  - a group with a pickup line, an unknown Delivery Option or a line without a promise is left out, so it keeps the M2 text.
- **Stored value** (`PromiseOrderFreezeSnapshot`): `{ "format": 1, "groups": { "<group id>": PromiseDisplay::to_array() }, "runtime": "<runtime_id>" }`. It is written even when `groups` is empty, which marks the order as evaluated.
- **Reading.** `PromiseOrderFreezeReader` implements `FrozenOrderPromiseReader` and returns only `array<group id, PromiseDisplay>`. An unknown format, malformed JSON or an invalid group reads as empty, never as an error. The module binds it while the switch is on, and `NullFrozenOrderPromiseReader` while it is off.
- **Staff order view** (`FrozenPromiseOrderMetaBox`, a new file): an admin side box on the order screen, Classic and HPOS, only while the switch is on. It shows each group's frozen window in the shared wording (`PromiseDateRangeFormatter`), its rule reference and the runtime id. It needs `edit_shop_order` or `manage_woocommerce`. It does not touch the shared delivery snapshot display.
- **Real database.** No real-database test is needed: the freeze writes order meta through the WooCommerce order API, not through `OperationConnection`.

## 5. Shipment estimate reconciliation (deliverable 3)

- Shipments already keep two estimates: `eta_original`, written once at creation, and `eta_current`, which staff move through `ShipmentEtaService`; the original is never rewritten (COR-032). The admin and customer shipment views already show a different current estimate as revised.
- `FrozenShipmentEstimate::original_text( $order_id, $group_id, $fallback )` returns the group's frozen promise in the shared wording, or the planner's M2 text when nothing was frozen (or the switch is off).
- The shipment planner (`HistoricalShipmentPlanner`, a central file) must call it. That is request 1 below. After that, a shipment's original estimate is the frozen promise for its group, and later staff updates show as a revised estimate.
- The quote-packet shipment promises (`NativeShipmentPromiseRuntime`, `ShipmentPromiseService`) are unchanged. They exist only for quote-adopted orders (M4); an M3 order has no packet, so `create_aggregate()` already returns no promise aggregate for it.

## 6. Pause coupling (deliverable 4): decision

**Kept.** While checkout is suspended, publishing, scheduling, activating or assigning promise rules is refused (`NativePromiseConfigurationAuthority`, `mutation_allowed`). Reads, previews, the provider and the order freeze are not affected.

Why:
- A rule changed during an incident would reach customers the moment checkout resumes, without having been seen on a live checkout.
- Frank's flow is routine rule editing while the store is open. The pause is an exception for administrators, and lifting it takes one action.
- If the pause state cannot be read, rule writes are refused (fail closed). An absent state reads as the legacy default, "enabled", so a store that has never paused can always edit its rules.

Follow-ups:
- When lane L3's portable pause store lands, the `mutation_allowed` closure in `Plugin.php` should read L3's state, not the old C07 store (request 2).
- Lane L2b's screen should explain a refused save: "Checkout is paused. Promise rules can be changed again after checkout resumes."

## 7. Requests to the lead

1. **Shipment planner (central).** In `src/Application/Shipment/HistoricalShipmentPlanner.php`:
   - add the constructor `public function __construct( private ?\CetechDeliveryEngine\Application\PromiseRules\FrozenShipmentEstimate $frozen = null ) {}`;
   - after `$eta = [] !== $etas ? (string) array_key_first( $etas ) : null;` add `if ( null !== $this->frozen ) { $eta = $this->frozen->original_text( $context->order_id, (string) $group_id, $eta ); }`.

   In `Plugin.php` (around line 1264), construct it with `$container->get( FrozenShipmentEstimate::class )`, which `PromiseRulesModule` binds. With the switch off it returns the planner's own text, so behaviour is unchanged.
2. **Pause source.** Point `NativePromiseConfigurationAuthority`'s `mutation_allowed` closure at L3's pause state once L3 merges (§6).
3. **Speed.** Measure product-page cost on staging with the switch on (§2.7).
4. **L2b wording (Gate A, §8.3).** Done in this PR (lead, `f15c5da`): the screen no longer mentions scheduling. The publish result always reads "Version %d is published.", the button always reads "Publish version %d", and the "When" help reads "A rule version takes effect when you publish it. Future start dates are not available yet." Merge #215 first, because this PR edits its screen file.
5. **Real-database proof.** `tests/Integration/ServicePromise/PromiseRulesGatewayRealDatabaseTest` (2 tests) runs in the existing `service-promise-persistence-real-db` group; its count is pinned in `ci.yml`. The real lifecycle inserts a new rule at revision 1, so the first save returns `r2`; the test takes each revision from the previous result, and `InMemoryPromiseRuleStore` starts new objects at revision 1 too. Still to add: a v2 published over a live v1, then reassigned (the pin becomes 3).

## 8. The guided rules screen on the engine (lane L2b's port)

Lane L2b's screen (`PromiseRulesScreen`) talks only to its port `PromiseRulesScreenGateway`. `PromiseRulesModule` binds that port to `EnginePromiseRulesGateway`; `PromiseRulesScreenFactory` already prefers a bound gateway, so neither `PromiseConfigurationPage` nor `Plugin.php` changes. If the binding cannot be built (no configuration service), the factory keeps L2b's "not available yet" adapter.

### 8.1 Storage through the store port

- `EnginePromiseRulesGateway` writes only through `PromiseRuleStore`, and every list, load and publish read goes through it too. The production adapter, `ConfigurationServicePromiseRuleStore`, delegates every call to `PromiseConfigurationService`, so the permission checks, the pause coupling (§6), locking, receipts and revision compare-and-swap are the existing lifecycle's. The gateway adds no authority of its own, and it checks access before and after every operation.
- **One read outside the port:** the preview's "with the rules published now" side reads published rules exactly as customers would, through `StoredPromiseRuleSource` on the operation connection factory (read-only, behind the gateway's access check).
- **One guided version** is one `ServicePromisePolicy` version (format 1, or format 2 with lead-time variants, §3) plus **its own** `BusinessCalendarVersion` object, `<policy id>-v<n>-cal-<8 hex>`, unique to the save that made it. Publishing a new version therefore never retires the calendar the live version uses, and a save whose calendar was stored but whose rule was refused leaves an unused orphan calendar instead of blocking the next save of version `n`.
- Logical ids: `guided-site` for the site-wide rule, `guided-offer-<Delivery Option id>` for an option's rule. Both are stored with the `global` scope.
- Tokens: a version key is `<scope key>:v<n>` (`site:v3`, `delivery_option:12:v2`); a revision is `r<object revision>` of the scope's policy object.

### 8.2 Save, publish, retire

| Screen action | Engine operations | Assignment |
|---|---|---|
| Save draft | refused with a plain message while the rule has an open version (below) or the start is in the future (§8.3); otherwise the version's calendar: create, seal, **publish** (nothing reads it until a policy that names it is assigned); then the policy: create (draft) | none |
| Publish a draft | policy: seal, publish (the cut-over retires the previous published version) | set to this exact version, **only once it is published** |
| Publish an already published version | none | repaired if it does not name this version (a missed assignment after a refused or unconfirmed second step) |
| Retire | policy: retire (frees the open slot when it is the draft) | unchanged; it now names a retired version, which the provider reads as `unavailable`, so the next wider rule (or the M2 text) applies |

The gateway meets these real lifecycle rules (`PromiseLifecycleOperationProfile`) with plain messages, never the concurrent-edit message:
- **One open version per rule.** A create is refused while the rule has a draft, sealed or scheduled version. The gateway checks first: "Version 1 is still a draft. Publish version 1, or retire it, before saving another version of this rule." (for a scheduled version left by an older build: "Version 1 is scheduled. Scheduled versions are not available yet: retire version 1, then save the rule again."). Nothing is stored, not even a calendar.
- **Predecessor.** A draft records the version that was live when it was drafted and can be published only while that version is still the live one. If it was retired meanwhile: "Version 2 was drafted while version 1 was in use. Version 1 has since been retired, so version 2 can no longer be published. Retire version 2, then use "Edit as a new draft" on it, save, and publish the new draft."
- The in-memory store used by the unit tests (`InMemoryPromiseRuleStore`) enforces these rules and the activation guards (unchanged object since scheduling, original author), proved by `InMemoryPromiseRuleStoreTest`; `PromiseRulesGatewayRealDatabaseTest` runs the gateway on the real lifecycle.

- The calendar is published at save time so that "publish" is one policy cut-over; a calendar left in draft by an older save is sealed and published before its policy.
- The version list uses a new plain read, `PromiseConfigurationService::inspect_versions()` → `PromiseConfigurationReadService::versions()` → `WpdbPromiseRepository::find_versions_for_object()` (no row locks), with the same authorization before and after the read as `inspect_version()`. It returns each row's id and predecessor id for the checks above. It does not verify each row's receipts as `version()` does; load and publish re-read the exact version through `version()`.
- Each save adds one published calendar object, and a refused save leaves an unused one. That is negligible at M3 volumes; the data-lifecycle and retention work should know about it.
- Refusals map to the screen: `stale_revision` → the concurrent-edit message with the latest version; `not_authorized` → refused; `invalid_input` → a field error naming the start, end and checkout pause; anything else → "not confirmed".

### 8.3 No future start dates (lead's Gate A decision)

The lifecycle has no automatic activation: `promise.version.activate` needs the original author's present grant in an admin request and an object unchanged since scheduling, so a cron cannot run it, and a scheduled version holds the rule's only open slot. So, for M3:
- Saving a rule whose start is in the future is refused on the start field: "A rule version takes effect when you publish it. Future start dates are not available yet." Nothing is stored.
- Publishing a draft publishes it at once; the gateway never schedules. A draft whose start lies in the future (from an older build) is refused with the same message.
- The screen says the same: a version takes effect when it is published, and future start dates are not available yet (request 4 in §7, done).

### 8.4 Site time zone

`PromiseSiteTimezone` turns the WordPress zone into an IANA name the engine accepts: city names are kept; `+00:00`, `UTC`, `Z` and `GMT` become `UTC`; other whole-hour offsets become `Etc/GMT∓N`; other offsets (for example `+05:30`) are refused with a staff message pointing to Settings → General. The provider, the preview, the guided rule's calendar and the runtime identity all use the same normalized name. The runtime capture normalizes once per process inside its existing memo (§1), so it reads no file and costs nothing per call.

### 8.5 Switch off

With `enable_promised_dates` off, staff can still prepare, test and publish rules (the screen says customer dates are off), but nothing customer-facing reads them: the date provider and the frozen-order reader are the Null ones, and no checkout or order-screen hook is added. `PromiseRulesModuleTest` proves this.
