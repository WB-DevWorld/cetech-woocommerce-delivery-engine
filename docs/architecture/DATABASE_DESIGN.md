# Database design

**VERIFIED** against `src/Bootstrap/DataLifecycleManifest.php`, `src/Core/Versioning` and `database/migrations` on 24 December 2026. The current version number, all table names and all options are in [CODE_REFERENCE.md](../reference/CODE_REFERENCE.md), which is generated.

## What is stored where

| Kind | Place | Example |
| --- | --- | --- |
| Settings, areas, rates, places, shipments, events | Own tables, `{wp prefix}delivery_engine_*` | `rate_cards`, `shipments` |
| What was promised on an order | WooCommerce order and line data, through WooCommerce's own functions | `_cetech_de_delivery_snapshot` |
| The shopper's current choice | The WooCommerce session | `cetech_de_delivery_selection` |
| Switches, version, notices | WordPress options, prefix `cetech_de_` | `cetech_de_db_version` |
| Short-lived results | Transients and a bounded cache of place searches | `cetech_de_geo_*` |

The plugin never writes to WooCommerce's or WordPress's own tables directly.

## Table groups

```mermaid
erDiagram
  destination_zones ||--o{ destination_rules : "has rules"
  destination_zones ||--o{ destination_coverage_groups : "covers"
  destination_coverage_groups ||--o{ destination_coverage_members : "places"
  destination_coverage_groups ||--o{ destination_coverage_postcodes : "postcodes"
  geography_packs ||--o{ geography_locations : "supplies"
  geography_locations ||--o{ geography_location_aliases : "other names"
  geography_locations ||--o{ destination_coverage_members : "chosen in"
  delivery_offers ||--o{ rate_cards : "priced by"
  rate_cards ||--o{ rate_card_rules : "everyday rules"
  destination_zones ||--o{ rate_cards : "for area"
  configuration_scopes ||--o{ configuration_fields : "values"
  configuration_scopes ||--o{ configuration_collections : "lists"
  shipments ||--o{ shipment_items : "holds"
  shipments ||--o{ shipment_events : "history"
  shipments ||--o| shipment_promises : "promised date"
  pickup_locations ||--o| pickup_schedules : "opening hours"
  pickup_locations ||--o{ pickup_reservations : "places taken"
  riders ||--o{ rider_deliveries : "delivers"
  shipments ||--o| rider_deliveries : "given to a rider"
  shipments ||--o{ returns : "goods come back"
  returns ||--o{ return_items : "holds"
  event_outbox ||--o{ webhook_deliveries : "sent as"
  webhook_subscriptions ||--o{ webhook_deliveries : "sent to"
  bulk_jobs ||--o{ bulk_job_items : "steps"
```

The lines show meaning, not constraints: **there are no foreign keys**. The code keeps the links, and guards such as the check before deleting a rate protect them ([#233](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/233)).

| Group | Since version | Used by shoppers or staff today |
| --- | --- | --- |
| Configuration and audit | 1, 2 | Yes. `product_delivery_rules` is the older rule store |
| Scoped configuration (site, product, variation) | 3 | Yes |
| Shipments | 4 | Yes, when switched on |
| Bulk jobs | 5 | Yes |
| Geography and coverage | 6 | Yes |
| Operations and rule versions | 7, 8 | Yes, behind guarded writes and promise rules |
| Delivery quotes | 9 | No. See [decision 7](../knowledge/TECHNICAL_DECISIONS.md) |
| Promises and shipment promises | 10, 11 | Yes, when promised dates are on |
| Promotion budgets | 12 | No |
| Events and webhooks | 13 | When switched on |
| Pickup hours and places | 14 | When switched on |
| Riders, their deliveries and the cash they report | 15 | When switched on |
| Returns and what came back. Adding one locks the row of its shipment, so two people can't return the same item twice | 16 | When switched on |

Every release is on one of these versions: rc.2 and rc.4 on 3; rc.5 and rc.6 on 4; rc.9 to rc.11 on 5; rc.12 and the M2 line on 6; `master` on 14, the batch on 16.

## How migrations work

- Files in `database/migrations`, one class each, with a number, `up()` and `verify()`.
- They only go forward. **There is no `down()`.** The way back is a restored backup: [BACKUP_AND_RECOVERY.md](../operations/BACKUP_AND_RECOVERY.md).
- They run by themselves on the first request after an update. A database lock lets one request do the work, and the others carry on with the old version.
- The version is stored only after `verify()` passes. The last result is in the option `cetech_de_last_migration_status`.
- An upgrade that fails is tried again on the next request. Before that, the runner repeats `verify()` of the version the shop is at, while tables of the failed upgrade may already exist. So `verify()` checks **only what its own migration made**, and never refuses because something else exists ([lesson 46](../../LESSONS_LEARNED.md#46-check-what-you-made-not-what-should-be-missing)).
- `up()` must be safe to repeat after a stop at any point. Copying rows goes in one transaction.
- A migration whose number is at or below the stored version is **skipped without an error**. Two branches must never use the same number.

**To add one:**

1. Agree on the number. The next free one is in [RUN-STATE.md](../m3-m8/RUN-STATE.md#migration-numbers).
2. Add only: new tables or columns that older code can ignore.
3. Register new tables, options and data keys in `DataLifecycleManifest`, and decide in `CleanStartPolicy` whether a [clean start](../operations/CLEAN_START.md) removes them.
4. Test a new install and an upgrade on MariaDB and MySQL. `MigrationRecoveryRealDatabaseTest` finds every migration by itself, refuses each new table once and expects the retry to finish.
5. Run `php scripts/verify-docs.php --write`.
6. Database changes need the owner's approval.

## Consistency

- Checkout writes that must happen once run in one transaction on a guarded connection with row locks.
- Inner code joins an open transaction and never starts a second one ([lesson 12](../../LESSONS_LEARNED.md#12-nested-transactions-do-not-nest)).
- Shipment `updated_at` comes from the database clock.
- Limits and "only once" rules rest on unique keys, not on a check followed by a write ([lesson 6](../../LESSONS_LEARNED.md#6-race-the-code-on-purpose)).

## Uninstall and retention

Deleting the plugin **keeps all delivery data**. If staff tick the uninstall option, only the plugin's capabilities, its place-search cache and a notice are removed. No row of shipments, events or reservations is removed by age, so these tables grow with orders. Customer details inside them can be removed, on request or after a keep time that starts as "keep": see [erase, export and keep times](../operations/SECURITY_AND_PRIVACY.md#erase-export-and-keep-times).

An administrator can empty the plugin's tables with a [clean start](../operations/CLEAN_START.md), which keeps the locations. Rows are deleted one table at a time in one transaction, never truncated, so ids go on counting.

## Known limits

- **Packages up to `1.0.0-m3.0-dev.10` can lock themselves between version 3 and 4.** When migration 4 fails after its first table, every retry is refused with "unexpected shipment table created". Reproduced on 24 December 2026 and repaired after `dev.10`. A stuck shop needs no manual work: with the newer code, the next request finishes the upgrade. A shop at version 4 or later was never affected.
- The upgrade to version 3 copies the first 500 old product rules only. Found by reading; it matters only to a shop that is still at version 2 with more rules than that.
- Nothing measures table growth or slow queries. The number of reads on ordinary pages is [checked in CI](../engineering/TESTING_STRATEGY.md#page-reads).
