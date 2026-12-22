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
| `simulate price --option --area [--quantity] [--currency]` | The Rate Card price |
| `simulate date --option [--area] [--availability] [--at]` | The promised dates |
| `shipment list`, `shipment get <id>`, `shipment history <id>` | Shipments and what happened to them |
| `pause status [--exit-code]`, `pause history` | Whether checkout is paused, and who changed it |

`simulate product` makes the same request as a shopper's browser. Like any such request, it records the automatic resume when a checkout pause has reached its end time.

`bulk` and `config import` create background jobs, so they are not read commands.

## Use in scripts

- `--format=json` prints only data on standard output. Warnings and errors go to standard error.
- In a table, `-` means unknown or not set.
- A command exits with 0 on success and 1 when it is refused or fails. These also exit with 1:
  - `doctor` when there is an error, or a warning with `--strict`;
  - `config validate` when a row would fail;
  - `simulate price` when there is no price;
  - `pause status --exit-code` while checkout is paused. It also exits with 1 when the state cannot be read.

## Access and privacy

- Reading needs no `--user`. Anyone who can run WP-CLI can already read the database.
- Shipment commands print the same fields as the API: no customer names, suppliers, origins, costs, rate cards or private notes.
- An unexpected failure prints its type only. The PHP error log has the file and line.
