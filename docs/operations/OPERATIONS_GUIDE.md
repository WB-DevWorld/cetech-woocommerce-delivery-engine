# Operations guide

Installing, setting up, watching and updating the plugin on a real site. For staff at work the [training guides](../training/README.md) are the place to go, though they describe rc.12 and lack everything newer.

**State on 25 December 2026:** the live shop does not run the plugin. Staging runs dev.13. What is installed where is in [STATUS_CURRENT.md](../STATUS_CURRENT.md).

## Before any install

1. The owner has approved **this version on this site**, in words you can quote.
2. The package comes from a green commit, and its SHA-256 matches the record.
3. There is a fresh backup of the database **and** the plugin folder, and you know how to restore it: [BACKUP_AND_RECOVERY.md](BACKUP_AND_RECOVERY.md).
4. You have read the live version and database version on the site today, not in a note.
5. The site has PHP 8.3 to 8.5, WordPress 6.5 or later and WooCommerce 8.0 or later.
6. The version is not on the [list of versions not to use](../knowledge/KNOWN_ISSUES_AND_TECHNICAL_DEBT.md#versions-not-to-use).

## Install or update

| Site | Way |
| --- | --- |
| Training | The [Training operations](../../scripts/training-ops/README.md) workflow. It checks the ZIP, takes a backup, installs and clears caches |
| Staging and live | By hand: WordPress, Plugins, Add New, Upload Plugin, or `wp plugin install <zip> --force`. No workflow exists for them |

Then:

1. Load one admin page. The database upgrade runs by itself.
2. Check the result: `wp cetech-de status` and `wp cetech-de doctor`.
3. **Clear every cache**: page cache, minified files, object cache. Otherwise old scripts run against the new plugin.
4. Open Needs Attention.
5. Place one delivery order and one pickup order.
6. Record version, commit, checksum, time, backup name and results.

## Set up a new site

1. Install a location pack for the country.
2. Create Delivery Areas, Delivery Options, Delivery Charges and Pickup Locations. The Setup Guide leads through it.
3. Set Site-wide Defaults, then exceptions for single products.
4. Fix what Needs Attention lists.
5. Press **Activate Delivery Engine**. This switches on the shopper-facing features together.
6. Turn on the rest one at a time in Settings, and write down when and with what result.
7. Before customers order: set the keep time for delivery details to 5 years and 3 months, the owner's choice, and tick WooCommerce's setting for erase requests ([personal data](SECURITY_AND_PRIVACY.md#erase-export-and-keep-times)).

On a site that is **already active**, the button does not switch on new features. Tick those in Settings. Every switch, with its default, is in [CODE_REFERENCE.md](../reference/CODE_REFERENCE.md#feature-switches-30).

**Delivery details for search engines** is one of these switches. The Activate button leaves it off. Before ticking it:

1. Give each Delivery Option its days as numbers. An option with an estimate typed as text is left out.
2. Check that the Delivery Areas together cover the whole country. If one region has no option for a product, nothing about that product's delivery is published.
3. Tick it, open a simple product, and test the page's public address in Google's [Rich Results Test](https://search.google.com/test/rich-results). Google decides whether to show the details, and it can take days.

If an SEO plugin prints its own product data in place of WooCommerce's, the details do not appear.

To copy a setup to another site, use `wp cetech-de config export` and `config import`. Try it with `config validate` first.

To let customers order for places that have no delivery price yet, see [Delivery fee after the order](DELIVERY_FEE_AFTER_ORDER.md).

To empty a test shop and set it up again without installing its locations again, use [Clean start](CLEAN_START.md). It deletes data, so never use it on staging or a live shop without the owner's yes.

## Everyday watching

| Look at | How often | What it tells you |
| --- | --- | --- |
| Needs Attention | Daily | Refused checkouts, products without a usable option, orders without a shipment, late pickups |
| Today's Deliveries, when shipment records are on | Daily | What goes out today, what is late, and what has no fixed day |
| Riders, when the rider page is on | Daily | Deliveries without a rider, and the cash each rider still has to hand in |
| WooCommerce, Status, Logs, `cetech-delivery-engine` | After an install, and when something is reported | Refused checkouts with their reference, failed background work |
| WooCommerce, Status, Scheduled Actions, search `cetech` | Weekly | Failed or stuck background jobs |
| `wp cetech-de doctor` | Weekly and after changes | The same checks as the diagnostics page. It exits with 1 on an error, so a monitor can call it |
| Webhook deliveries, when webhooks are on | Daily | Receivers that do not answer |

**What does not exist (gap):** no message is sent when checkouts are refused (they show in Needs Attention and its badge), no dashboard, no uptime check that places an order. The log is only read when somebody looks. **RECOMMENDED** before going live: run `doctor` from the server's scheduler and have it write to a person.

Logs leave out suppliers, origins, costs and customer details. How long they are kept is WooCommerce's setting.

## Riders

The switch `enable_rider_page` is off, and the Activate button leaves it off. It needs shipment records and database version 15. The daily steps for staff are in the [training guide](../training/11-STAGE-14-SHIPMENTS.md#riders).

- Links use the site's own key. When the keys in `wp-config.php` change, every link stops and staff make new ones.
- Switching it off stops every link at once and removes the staff screen. Riders and cash records stay.
- A page cache or firewall must not store `/?cetech_de_rider=...`. The page tells them so. Check it once on a site with a new cache.

## Delivery status page

A page where a customer follows an order without signing in.

1. Turn on shipment records first (and pickup records, if the shop has store pickup). Without them the page only says that nothing is recorded yet.
2. In Settings, turn on the delivery status page and save. The plugin creates a page called "Follow your delivery", or you choose an existing page. It needs the shortcode `[cetech_de_delivery_status]`.
3. Add the page to the shop's menu, so customers without their email can find the form.

The link then appears on the order-received page, in WooCommerce's order emails for new orders, and in the shipment status emails. Orders with nothing to deliver get no link. The Activate button does not turn this on, because the page has to be chosen.

What it shows, who can open it and for how long: [security and privacy](SECURITY_AND_PRIVACY.md#the-delivery-status-page). Messages by WhatsApp: [WHATSAPP_MESSAGES.md](WHATSAPP_MESSAGES.md).

## Pause checkout

With `enable_emergency_pause_control` on, an administrator can stop all checkouts with a reason and an end time, from the admin or with `wp cetech-de pause start --reason="..." --user=<login>`. Resume with `pause resume`. Every change is recorded. See [INCIDENT_RESPONSE.md](INCIDENT_RESPONSE.md).

## Staging facts that surprise people

- It blocks all outgoing WordPress email, so status emails cannot be read there.
- Guest checkout is off and visitors see "Coming soon". Order tests need a staff login.
- It has the real theme, cache and payment plugins. No other test site does.

## Things to do by hand that nobody has automated

Installing on staging, clearing caches there, comparing versions between staging and live, and deleting old backups.
