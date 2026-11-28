# L2 promise rules: runtime identity and the promised-date provider

Lane L2a, M3 (`DE-PROMISE-*`). Written 2026-11-28 against the Wave A contract (`fix/m3m8-wave-a-contract`). This note covers deliverables 1 and 2. The order freeze (3) and the pause coupling (4) follow in a later pull request and will extend this note.

## 1. Runtime identity (deliverable 1)

**Problem.** `NativePromiseRuntimeCapture::capture()` (identity format 1):

- hashed the PHP binary, every executable mapping in `/proc/self/maps` and, with system time-zone data (`0.system`, as on staging), about 600 zoneinfo files, on every call;
- ran twice per product-page render;
- refused every host without `/proc`, including Windows CI;
- tied a promise to one interpreter build. Staging serves web requests on PHP-FPM 8.3 and runs cron on CLI 8.4, so a promise captured at checkout could never be used by the cron process.

**Format 2** (`PromiseRuntimeIdentity`) records what decides the arithmetic, and nothing about the PHP build:

| Fact | Source | Why |
|---|---|---|
| Time-zone data version | `timezone_version_get()` | Calendars carry it, and the calculator compares it (unchanged). |
| Host time-zone release | first line of `/usr/share/zoneinfo/tzdata.zi` (`# version 2025b`), else `+VERSION`; only when the version is `0.system` | `0.system` does not say which release the host has. |
| Calculation format | `PromiseRuntimeIdentity::CALCULATION_FORMAT` (1) | Bump it when the calculator or the calendar arithmetic changes a result. |

- **Strength.** `release`: id `tz-2025.2-c1` or `tz-0.system-2025b-c1`. When `0.system` is in use but the release file is unreadable (missing, or hidden by `open_basedir`), the identity digests the transitions PHP itself reports for ten fixed probe zones (2000–2040). It is weaker and says so: `tz-0.system-tr<12 hex>-c1`. It never refuses.
- **Cost.** It is computed once per PHP process (a static memo). The strong path reads one short line of one file. The weak path costs about 1–4 ms, once.
- **Shape.** The shape is unchanged: `timezone_data_version`, `runtime_id`, `digest`. So `PromiseInput`, the historical codec, shipment promises and every caller work unedited, including lane L1's `NativePromisePdpRuntime`.
- **Matching.** `PromiseCalculationRuntime::matches()` refuses a malformed runtime instead of raising. A format 1 (`php-…`) runtime never matches a format 2 one. No format 1 promise exists on any site, because the engine has never run on one.
- **Not recorded in the rule reference.** The agreed reference (§2.6) names the rule version, not the runtime. Section 4 proposes where the frozen promise keeps its runtime id.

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
- **Dates** are calendar days in `wp_timezone()` (staging: `+00:00`). An instant at exactly local midnight counts as the end of the previous day, which covers a close of `24:00`.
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

### 2.7 Cost and caching (per request)

- **One answer** per Delivery Option, destination facts and minute. Cut-offs and openings are whole minutes, so the minute decides admission exactly; the tests prove both sides of a cut-off.
- **One storage read** per assignment key and minute. Two Delivery Options that both fall back to the site-wide rule share its read.
- **The stored configuration** is read once.
- A **failed read** is remembered, so one page never retries an unreadable store.
- **Worst case:** a page with *n* Delivery Options opens at most *n* + 1 read sessions. Each session is its own `mysqli` connection with the readiness probes. This needs measuring on staging with the page cache bypassed before the switch goes on (lead, LANE-PLAN §7).

### 2.8 Authorization

`PromiseRulesReadAuthorizer` grants one exact global assignment key, read-only, under its own authority `service_promise.rules.public.v1`. It never grants a write, an author, another key or another scope. A refused grant opens no connection.

## 3. What the policy model cannot express, and the smallest additive change

Frank's default: lead time varies **per delivery area** and **per fulfilment profile** (for example in-store or in-warehouse), scoped to a Delivery Option or site-wide.

**Missing.** `ServicePromisePolicy` (format 1) has one graph whose durations are fixed. Neither the policy nor the assignment key has a delivery-area or fulfilment-profile dimension; assignment scopes are only `global`, `product` and `variation`. Today a rule's lead time is the same in every area and for every profile, so the provider ignores `destination_zone_id` and `fulfilment_availability`.

**Proposal (no migration, no new table, no new column):** an optional `lead_time_variants` list in a **format 2** `ServicePromisePolicy`:

```text
lead_time_variants: list of {
  destination_zone_id: int|null,          // a Delivery Area; null = any area
  fulfilment_availability: string|null,   // e.g. in_store / in_warehouse; null = any profile
  component_id: string,                   // the graph component whose duration it replaces
  duration: PromiseDuration               // the same shape as the graph's durations
}
```

- **Matching.** The most specific variant wins: area and profile, then area only, then profile only, then none (the graph's own duration). A variant that needs a fact the request does not know is skipped; if nothing matches, the graph's own duration applies.
- **Use.** The provider substitutes the matched duration into a detached copy of the policy before calculating. The stored policy and its digest are unchanged.
- **Compatibility.** Format 1 bodies, their digests and every existing reader are unchanged. Format 2 bodies fit the existing `body_json` (32 KiB). The lifecycle, assignments, loaders and qualification vectors do not change.
- **Not chosen:** one policy per area and profile cell, keyed through invented endpoint names. It overloads endpoint ids and costs up to four reads per Delivery Option.

This needs a lead decision, with lane L2b, which authors the rules. It is not implemented in this pull request.

## 4. Requests to the lead (deliverables 1 and 2)

1. **Decide §3** (format 2 `lead_time_variants`), so L2b can build the area and profile editor and L2a can implement it.
2. **Where the frozen promise keeps its runtime id.** The agreed reference has no room for it. Proposal for deliverable 3: keep `PromiseDisplay::to_array()` unchanged per group in `_cetech_de_promise_snapshot`, and add one sibling key in the same meta value, `{ "groups": { <group id>: <display> }, "runtime": <runtime_id> }`. Alternatively, record it in the order note only. The shape of the meta is yours to approve.
3. **Measure** product-page cost on staging with the switch on and a site-wide test rule (§2.7).
