# Clean start

An administrator can empty the Delivery Engine and set it up again without installing the locations again. It answers [#50](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/50). It deletes data and is meant for test and training shops. **No clean start may run on the live shop or on staging without the owner's written yes and a fresh database backup.**

State at 24 December 2026: tried on a throwaway shop only (WordPress 7.2, WooCommerce 11.4.1, MariaDB 10.11, a real Ghana location pack).

## Run it

1. Make a full backup of the database. It is the only complete way back.
2. Settings, Advanced, Data tools: tick **Clean start tool**. The switch is off by default, and **Activate Delivery Engine** does not turn it on.
3. Open Delivery Engine, **Clean Start**. Only somebody with both `manage_options` and `manage_delivery_settings` gets there.
4. Read the counts. Choose the mode, tick the line about unfinished orders if there is one, and type `CLEAN START`.
5. Empty the page cache, start the Setup Guide, and turn the switch off again.
6. Download the backup file if you want to keep it. It is deleted from the server after 30 days.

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
| Riders, their links, their deliveries and cash not handed in yet | Goes | They belong to shipments that go. Settle the cash with the riders first |
| Returns and what came back | Goes | They belong to shipments that go. Finish open returns first |
| The returns policy and its earlier versions | Stays | Customers were promised it, and it names no delivery setting |
| The reasons for returns and the ways goods come back | Stays | They are words the shop chose, and they name no delivery setting |
| Shipments and their history | Goes | See [orders](#orders-that-already-have-shipments) |
| Delivery details on orders, delivery fees agreed after the order, saved destinations of customers | Goes | They name records that go. An order without them is treated like one from before the plugin |
| Product messages, the choice of messages on products, and what orders kept of them | Goes | They tell customers about delivery settings that go |
| Delivery, import duty and customs fee on products, per country | Goes | They are part of the delivery setup, and the system that owns them sends them again |
| The three parts of a delivery amount on an order | Stays | They explain money that the customer paid, and name no delivery setting |
| WhatsApp number and texts for the order confirmation, and what customers wrote for it | Goes. The text also stays in WooCommerce's customer note | Set it again for the real shop |
| The connection to the company's ERPNext, and the days it gave | Stays | They are not made in this shop, and the key is never shown again |
| The holiday list, and the choices of options whose date counts from the payment or that end at a station | Goes | They are part of the delivery setup, like the promise rules that use them |
| Bulk jobs, recipes, history, operation records | Goes | They describe records that go. Undoing an old bulk job would bring old settings back |
| Events not sent yet, and webhook deliveries | Goes | A message about a shipment that no longer exists misleads the receiver |
| Carts and visits that hold a delivery choice | Goes | An old choice would bring back an option that no longer exists. Other carts stay |
| Which promises were adopted, setup progress, contact number, pay-on-delivery choices, sitewide defaults | Goes | Setup |
| The list of refused checkouts in Needs Attention | Goes | It counts refusals under the old setup. The WooCommerce log keeps the details |
| When staff were last emailed about them, and that email | Goes | The same |
| The addresses for those emails | **Stays** | Losing them would silence the emails without a word |
| Location packs, places, spellings, links to the source, their files and revision | **Stays** | The point of this tool |
| Which region and town each city at the checkout stands for (Location Packs) | **Stays** | It describes places, not deliveries |
| Webhook addresses and their secrets | **Stays** | They describe another system. A secret is never shown again, so losing it breaks that system |
| Feature switches (also **Delivered completes the order**), staff rights, database version, finished one-time updates | **Stays** | Without them an update would run again, or rights would change by surprise |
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

- **It does not start** on a WordPress network, while a location pack is installing, while a bulk job, an area update or the sending of messages is working, within a minute of an order, when the database is not up to date, when a table cannot take changes back (not InnoDB), when the backup folder is not writable, or while another clean start runs.
- **All or nothing.** Copying, checking the copy, deleting and comparing happen in one database transaction. Any error puts everything back.
- **The copy is checked before anything is deleted.** The file is read back in full, and its rows are compared with the rows deleted.
- **The switch, the right, the form and the words are checked on the server.** With the switch off no code listens to the form. With it on, the request needs an administrator with both rights, a valid WordPress nonce, the chosen mode and the exact words `CLEAN START`.
- **Kept data is compared** before and after: row counts and checksums of each kept table, kept settings, and location files. A difference puts everything back.
- **A dropped connection** cannot turn a delete loose: each delete works only on the connection that began.
- **A receipt** of each run stays in the option `cetech_de_clean_start_receipts`: who, when, which site, the counts, the kept checksums, the backup's checksum and the result.

[#50](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/50) lists the backup before the confirmation. Here it is made right after it, inside the transaction, so that no order can slip in between the copy and the delete.

## When an order, a payment or a message arrives while it runs

Nobody's order or payment is lost: either the clean start finds it and puts everything back, or it was finished before.

| What happens meanwhile | What the plugin does |
| --- | --- |
| An order was placed, paid or changed in the last minute | The clean start does not begin. A checkout under way at that moment would save old choices afterwards |
| A customer places an order, or pays an older one, from the shop | They are told to try again in a few minutes. This ends by itself when the run ends or breaks off |
| A payment is reported by the payment service, or staff change an order | The order and its payment are saved. The clean start notices it and puts everything back |
| Customers browse and fill carts | Only the plugin's own rows are locked, and carts are removed last, so a customer waits at most for the end of the run |
| A customer is in the block checkout | WooCommerce saves a draft order there. If the plugin adds delivery details to it, the clean start notices them and puts everything back |
| Messages are being sent to connected systems | The clean start does not begin. A sender that starts during the run waits for it. Messages that went out stay sent, those still waiting are dropped |
| Anything else saves delivery data | It is noticed, and everything is put back |

Not covered: a payment report that began before the end of the run and is saved after it. It can leave a shipment behind for an order whose delivery details are gone. The payment itself is right. Run the tool again to remove the shipment.

## The backup file

It is in `uploads/cetech-delivery-engine/clean-start/`. Many web servers hand out any file in the uploads folder, and nginx ignores `.htaccess`. The file is therefore **encrypted**, so whoever fetches it by its address gets nothing readable. Each file has its own key (libsodium `secretstream`), which is only in the receipt in the database. It is never shown or logged.

The **Download** button checks the same rights as the page and gives the file without encryption: one JSON object per line, compressed. The checksum on the page belongs to that download. Carts and visits are counted but not copied, because they are short-lived and can hold other plugins' private data.

**It is deleted after 30 days**, by WordPress's daily clean-up (`wp_scheduled_delete`), also when the switch is off. Opening the page does it too, and an administrator can delete it earlier. The key goes with it, so a copy of the file in a server backup cannot be read either. If you remove the plugin, delete the file first: nothing deletes it afterwards.

It **holds personal data** from orders. Keep a downloaded file somewhere safe.

There is no restore button. The file is for looking things up, or for a developer to put single records back. To go back completely, restore the database backup from step 1.

## Limits

- With 10,000 made-up orders (60,000 records) it took 3 seconds and 175 MB of memory on the throwaway shop. A larger or slower shop was not measured.
- It needs a minute without orders, so it does not suit a busy shop.
- A customer whose page was open can save a new delivery choice right after the run. The result page then says so, and the tool can be run again.
- It does not run on a database that writes its binary log as statements (`binlog_format=STATEMENT`). Nothing is removed then.
- There is no command for `wp cetech-de`.
- Tried while a run was held open: the classic checkout, the block checkout, paying an older order, a confirmed payment and the sender of messages. Bank transfer only, no online payment service.
- Not tried: staging, WoodMart, WP Rocket, Redis, a marketplace shop.
