# Clean start

An administrator can empty the Delivery Engine and set it up again without installing the locations again. It answers [#50](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/50). It deletes data and is meant for test and training shops. **No clean start may run on the live shop or on staging without the owner's written yes and a fresh database backup.**

State at 24 December 2026: tried on a throwaway shop only (WordPress 7.2, WooCommerce 11.4.1, MariaDB 10.11, a real Ghana location pack).

## Run it

1. Make a full backup of the database. It is the only complete way back.
2. Settings, Advanced, Data tools: tick **Clean start tool**. The switch is off by default, and **Activate Delivery Engine** does not turn it on.
3. Open Delivery Engine, **Clean Start**. Only somebody with both `manage_options` and `manage_delivery_settings` gets there.
4. Read the counts. Choose the mode, tick the line about unfinished orders if there is one, and type `CLEAN START`.
5. Empty the page cache, start the Setup Guide, and turn the switch off again.
6. Download the backup file, keep it somewhere safe, and delete it on the page.

Products show up in Needs Attention until delivery is set up again. That is expected.

## What goes and what stays

The list is in [CleanStartPolicy.php](../../src/Domain/CleanStart/CleanStartPolicy.php). A clean start refuses to run while a table, option or data key in the [data inventory](../reference/CODE_REFERENCE.md) has no decision there, and a test fails first.

| Data | Choice | Reason |
| --- | --- | --- |
| Delivery Options, Areas, Charges, Pickup Locations, defaults, exceptions, suppliers, origins, logistics profiles | Goes | This is the setup that starts again |
| Which places a Delivery Area covers | Goes | It belongs to the area. The places themselves stay |
| Pickup hours, closures, capacity and reserved places | Goes | They name a Pickup Location that goes |
| Promise rules and promotion budgets | Goes | They name Delivery Options that go |
| Saved delivery quotes | Goes | They hold prices from charges that go |
| Shipments and their history | Goes | See [orders](#orders-that-already-have-shipments) |
| Delivery details on orders, saved destinations of customers | Goes | They name records that go. An order without them is treated like one from before the plugin |
| Bulk jobs, recipes, history, operation records | Goes | They describe records that go. Undoing an old bulk job would bring old settings back |
| Events not sent yet, and webhook deliveries | Goes | A message about a shipment that no longer exists misleads the receiver |
| Carts and visits that hold a delivery choice | Goes | An old choice would bring back an option that no longer exists. Other carts stay |
| Which promises were adopted, setup progress, contact number, pay-on-delivery choices, sitewide defaults | Goes | Setup |
| Location packs, places, spellings, links to the source, their files and revision | **Stays** | The point of this tool |
| Webhook addresses and their secrets | **Stays** | They describe another system. A secret is never shown again, so losing it breaks that system |
| Feature switches, staff rights, database version, finished one-time updates | **Stays** | Without them an update would run again, or rights would change by surprise |
| A checkout pause | **Stays** | A paused checkout must not open by itself |
| A reader's place in the event list | **Stays** | Ids go on counting and are never used twice, so the place stays right |
| Orders, products, users, other plugins, their scheduled jobs | **Stays** | Not ours |

Afterwards there is one empty site-wide scope at version 1, as on a new install. The database version does not change and nothing is downloaded.

## Orders that already have shipments

The order stays with its products, customer, addresses, totals, shipping line and status. Its shipment, the chosen option, the promised date and the pickup details go into the backup file.

- **Finished orders** (completed, cancelled, refunded, failed): nothing more is asked.
- **Unfinished orders:** the page shows how many there are, and staff must tick that they understand. The server counts again and refuses when there are more by then.
- Changing the status of a cleaned order later makes no new shipment and no false warning. Tried on the throwaway shop.

Refusing whenever an unfinished order exists was rejected: a test shop always has some. Keeping the shipments was rejected too: they would point at options, areas and pickup places that are gone.

## What keeps it safe

- **It does not start** on a WordPress network, while a location pack is installing, while a bulk job or area update is working, when the database is not up to date, when a table cannot take changes back (not InnoDB), when the backup folder is not writable, or while another clean start runs.
- **All or nothing.** Copying, checking the copy, deleting and comparing happen in one database transaction. Any error puts everything back.
- **The copy is checked before anything is deleted.** The file is read back in full, and its rows are compared with the rows deleted.
- **Kept data is compared** before and after: row counts and checksums of each kept table, kept settings, and location files. A difference puts everything back.
- **A dropped connection** cannot turn a delete loose: each delete works only on the connection that began.
- **A receipt** of each run stays in the option `cetech_de_clean_start_receipts`: who, when, which site, the counts, the kept checksums, the backup's checksum and the result.

[#50](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/50) lists the backup before the confirmation. Here it is made right after it, inside the transaction, so that no order can slip in between the copy and the delete.

## The backup file

It is in `uploads/cetech-delivery-engine/clean-start/`, with a name that cannot be guessed. One JSON object per line, compressed. Carts and visits are counted but not copied, because they are short-lived and can hold other plugins' private data.

It **holds personal data** from orders. The folder refuses visitors on Apache. On nginx only the unguessable name protects it, so download it and delete it soon.

There is no restore button. The file is for looking things up, or for a developer to put single records back. To go back completely, restore the database backup from step 1.

## Limits

- The transaction locks the plugin's tables while it runs. Checkouts wait or fail for that time. With 10,000 made-up orders and shipments (60,000 records) it took 6 seconds and 146 MB of memory on the throwaway shop. A larger or slower shop was not measured.
- A visitor can save a new delivery choice right after the deletion. The result page then says so, and the tool can be run again.
- There is no command for `wp cetech-de`.
- Not tried: staging, WoodMart, WP Rocket, Redis, a marketplace shop.
