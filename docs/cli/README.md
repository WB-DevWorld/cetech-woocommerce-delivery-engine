# Delivery Engine commands (WP-CLI)

Every command starts with `wp cetech-de`. `wp help cetech-de <command>` lists its options.

## Commands that read

| Command | What it shows |
|---|---|
| `status` | Versions, database state, switches that are on, modules that did not start |
| `doctor [--severity] [--strict]` | The checks from Technical diagnostic tools |
| `config switches` | Every feature switch, with its shipped default |
| `config effective <product> [--variation] [--profile]` | The settings that apply to a product, and their source |
| `config validate <file> [--mode]` | What importing a package would do. Nothing is imported |
| `config export [--file]` | The configuration package |
| `simulate product <product> --country [--state] [--city] [--postcode] [--quantity]` | The delivery choices a shopper would see |
| `simulate area --country [--state] [--city] [--postcode]` | The Delivery Areas for an address, in the order they are used |
| `simulate price --option --area [--quantity] [--currency] [--order-amount] [--at]` | The Rate Card price. `--order-amount` applies free delivery and the minimum order, `--at` is a shop time such as `2026-12-28 15:00` |
| `simulate date --option [--area] [--availability] [--at]` | The promised dates |
| `shipment list`, `shipment get <id>`, `shipment history <id>` | Shipments and what happened to them |
| `bulk status <job>` | How far a Bulk Tools job is |
| `pause status [--exit-code]`, `pause history` | Whether checkout is paused, and who changed it |

`simulate product` makes the same request as a shopper's browser. Like any such request, it records the automatic resume when a checkout pause has reached its end time.

## Commands that change something

| Command | What it changes | Permission |
|---|---|---|
| `config import <file> [--mode]` | Delivery Options, Delivery Areas, Rate Cards and the other package sections | `import_delivery_data` |
| `bulk preview --ids --actions [--variation-policy]` | Nothing on the shop: it prepares a job | `manage_product_delivery_rules` |
| `bulk apply <job>` | What the job prepared | The permission for that kind of job |
| `bulk cancel <job>` | Stops the job. Items already changed stay changed | The permission for that kind of job |
| `bulk continue <job>` | Runs the next batch of a started job now | The permission for that kind of job |
| `bulk rollback <job>` | Undoes a finished job, as a new job | The permission for the job that is undone |
| `shipment set-status <id> <status> [--reason] [--correction]` | The shipment status | `update_shipment_status` |
| `shipment set-tracking <id> [--carrier] [--tracking-number] [--tracking-url] [--dispatch-date] [--public-note]` | Only the details you give. An empty value clears one | `manage_shipments` |
| `shipment set-estimate <id> <estimate> --reason` | The current estimate. The original one is kept | `update_shipment_status` |
| `pause start --reason [--ends-at]` | Closes checkout for every customer | `manage_options` |
| `pause change [--reason] [--ends-at] [--clear-end]` | The reason or end time of the current pause | `manage_options` |
| `pause resume` | Opens checkout | `manage_options` |

- Each one needs `--user=<login>`. The change is recorded under that person, who needs the same permission as in wp-admin.
- Each one asks before it changes anything, except `bulk preview`, which changes nothing, and `bulk continue`, whose job was confirmed when it was applied or undone. In a script, add `--yes`; without it nothing changes and the command exits with 1.
- `--dry-run` shows the change without making it. For bulk jobs, `bulk preview` does this.
- If the shipment or the pause changed while you were deciding, nothing is written.
- Shipment commands need the `enable_shipment_records` switch, and pause commands need `enable_emergency_pause_control`.
- `CETECH_DE_EMERGENCY_WRITER_DISABLED` in `wp-config.php` also locks the pause commands.
- Times are in the shop's time zone.

A package with a row that would fail is refused whole.

To undo an import, run `bulk rollback <job id> --user=<login>`, then `bulk continue <undo job id> --user=<login>` until it is finished. It prints how much was restored, skipped and failed. `partially_rolled_back` means that the undo is not complete, and maybe that nothing was restored; the command then exits with 1. Imports made with an earlier version cannot be undone.

The kinds of bulk job and their permissions are the same as in Bulk Tools: product changes and checks need `manage_product_delivery_rules`, CSV files and package imports need `import_delivery_data`, and Rate Card changes need `manage_delivery_rate_cards`. A job that includes suppliers or origins also needs `manage_private_sources`.

Scripts written for an earlier version must add `--user=<login>` to every `bulk` command except `bulk status`, and `--yes` to `bulk apply`, `bulk cancel` and `bulk rollback`.

## Use in scripts

- `--format=json` prints only data on standard output. Warnings and errors go to standard error.
- In a table, `-` means unknown or not set.
- A command exits with 0 on success and 1 when it is refused or fails. These also exit with 1:
  - `doctor` when there is an error, or a warning with `--strict`;
  - `config validate` when a row would fail;
  - `bulk` commands when the job failed or finished with errors;
  - `simulate price` when there is no price;
  - `pause status --exit-code` while checkout is paused. It also exits with 1 when the state cannot be read.

## Access and privacy

- Reading needs no `--user`. Anyone who can run WP-CLI can already read the database.
- Shipment commands print the same fields as the API: no customer names, suppliers, origins, costs, rate cards or private notes.
- An unexpected failure prints its type only. The PHP error log has the file and line.
