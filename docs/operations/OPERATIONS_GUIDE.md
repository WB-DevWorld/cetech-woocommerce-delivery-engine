# Operations guide

Installing, setting up, watching and updating the plugin on a real site. For staff at work the [training guides](../training/README.md) are the place to go, though they describe rc.12 and lack everything newer.

**State on 27 December 2026:** the live shop does not run the plugin. The new staging shop runs dev.54, the first one dev.43. What is installed where is in [STATUS_CURRENT.md](../STATUS_CURRENT.md).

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
8. If the site has French pages: have a French speaker read the texts customers see first. The French that comes with the plugin is machine-made.
9. If the site uses the WoodMart theme: switch off its Estimate delivery feature (theme option `estimate_delivery_enabled`). It shows its own "Estimated delivery" dates, which contradict the plugin's. On the live shop, ask the owner first. Switch off its quick view too (Theme Settings, Shop, Quick View): it has "Add to cart" but not the delivery choice, so it always fails.

On a site that is **already active**, the button does not switch on new features. Tick those in Settings. Every switch, with its default, is in [CODE_REFERENCE.md](../reference/CODE_REFERENCE.md#feature-switches-36).

**Delivery details for search engines** is one of these switches. The Activate button leaves it off. Before ticking it:

1. Give each Delivery Option its days as numbers. An option with an estimate typed as text is left out.
2. Check that the Delivery Areas together cover the whole country. If one region has no option for a product, nothing about that product's delivery is published.
3. Tick it, open a simple product, and test the page's public address in Google's [Rich Results Test](https://search.google.com/test/rich-results). Google decides whether to show the details, and it can take days.

If an SEO plugin prints its own product data in place of WooCommerce's, the details do not appear.

To give a second shop its own options, areas, prices and dates in one step, fill in a settings file for the [setup script](../../scripts/shop-setup/README.md). It checks that it runs on the right shop, and it can put everything back.

To copy a setup to another site, use `wp cetech-de config export` and `config import`. Try it with `config validate` first.

To let customers order for places that have no delivery price yet, see [Delivery fee after the order](DELIVERY_FEE_AFTER_ORDER.md).

To empty a test shop and set it up again without installing its locations again, use [Clean start](CLEAN_START.md). It deletes data, so never use it on staging or a live shop without the owner's yes.

### First install on a shop that already sells

Rehearsed on 26 December 2026 on a throwaway shop with WordPress 7.2, WooCommerce 11.4.1, products, old orders and a flat rate. Not yet done on a real shop. The live shop needs the owner's yes for each step.

1. Make a [backup](BACKUP_AND_RECOVERY.md). Write down the version, the number of orders, and the shipping zones with their methods.
2. Install and activate the plugin. Shoppers see no change: their switches start off. In the rehearsal old orders and totals stayed the same.
3. Install the location pack for the country. Without it shoppers can choose a region but not a town.
4. Go through the Setup Guide, then enter the areas, options and charges.
5. In WooCommerce → Settings → Shipping, make sure that every address you deliver to reaches a zone with the **Delivery** method. **Without it checkout refuses the order.**
   - One zone for the country: add the method there and leave the old flat rate beside it.
   - Several zones: make a new zone for the whole country with only the Delivery method, and drag it to the **top** of the list. WooCommerce uses the first zone that fits. Don't change the old zones, they are the way back.
6. Run `wp cetech-de doctor`, or open Needs Attention. Go on only with no errors. "Checkout refuses deliveries to some regions" names the regions that reach a zone without the method.
7. Press **Activate Delivery Engine**, at a quiet hour. Old rates are not offered for products the plugin handles.
8. Place one delivery order in each area and one pickup order. Compare the fee at checkout, on the order and in the email.

**The way back:** if you made a new zone at the top, delete that zone first. Otherwise customers find no delivery at all. Then deactivate the plugin. In the rehearsal the shop offered its flat rate again at once, orders and their fees stayed as they were, and after activating it again the shipments were still there. Orders placed in between have no shipment, so staff send them as before. If the flat rate was removed or disabled, put it back **before** deactivating, or customers in that zone find no delivery.

**Also tried on that shop:** guest checkout switched off, so that the customer makes an account while ordering, and the script delay of WP Rocket, imitated with its own loader because the plugin is not free. Delivery and pickup orders went through with the first. With the second, the delivery choice worked on a computer and at phone width, and the fee at checkout was right. The real WP Rocket has not been tried for visitors who are not signed in.

### A shop that has an old version of the plugin

Read the version and the database version first: `wp cetech-de status`, or `wp option get cetech_de_db_version` where the old version doesn't know that command yet. An old setup can hold test prices that are still switched on.

1. Make a [backup](BACKUP_AND_RECOVERY.md), then install the new version over the old one. [What was tried](BACKUP_AND_RECOVERY.md#what-has-been-tried), from database version 4 on.
2. **The new version is active at once if the old one was.** Customers see the old options and prices until you replace them, so do both in the same quiet hour, or while the shop is closed.
3. Replace the old setup with the [setup script](../../scripts/shop-setup/README.md) or by hand. It switches the old records off and keeps them for old orders.
4. Go on with step 5 of the first install.

## Delivery terms for Ghana

The owner's terms of 23, 25 and 27 December 2026, as settings. No code is needed. Checked with orders on both checkouts, on a throwaway shop with `dev.17`, `dev.22` and `dev.31`. A live shop still needs the owner's yes.

| Delivery Option | Delivery Area | Delivery Charge | Everyday rules on the charge |
| --- | --- | --- | --- |
| Same day delivery | Greater Accra, whole region, priority 10 | 80 | Free from `10000.01`, only before `12:00`. Order before `15:00`, then hidden. **Only the same day** ticked (from `dev.22`) |
| Next day delivery | The same | 50 | Free from `10000.01`. Leave both times blank |
| To a bus station (write which one in the order notes; the station calls you with the price for the rest of the way) | Ghana except Greater Accra, priority 20 | 30 | None |

1. Check that the shop uses GHS and Ghana time, and that the Ghana places are installed.
2. Create the areas, options and charges above. Offer the options on "In warehouse" and "In store" goods, in Site-wide Defaults.
3. In **Settings**, turn on promised dates (`enable_promised_dates`). Without it customers see no dates, and the 5:00 pm limit does nothing. It is off by default.
4. Under **Delivery promises**, apply the rules to same day and next day, and publish one rule for each. Both have Monday to Saturday as working days and count lead time as **Every day, delivered on a working day** (from `dev.31`). Same day: cut-off `15:00`, 0 days. Next day: cut-off `17:00`, 1 day.
5. Under **[Holidays](HOLIDAYS.md)**, enter the holidays and choose for each. Decided so far: no deliveries on 1 January 2027 (the owner, 25 December). Before `dev.31`, enter them as closures in both rules.
6. Under **Delivery promises**, **Count from the payment**, tick **Next day delivery** (from `dev.31`). The owner's rule is "paid by 5:00 pm". What it does is [below](#dates-that-count-from-the-payment).
7. Set "Estimated delivery" to "Monday to Saturday". All options of a product share this text, so it must be true for each of them. Customers see it beside an option without a date. Until `dev.54.7`, they also saw it on every product page that remembered their place.
8. Store pickup is free at CETECH Ghana. Only "In store" goods can be collected.

What to know:

- A free amount counts from exactly that amount, so "over 10,000" is `10000.01`.
- The 5:00 pm limit belongs in the date rule. As "Order before" on the charge, it would hide next day from the product page for the evening.
- Free same-day delivery needs the payment confirmed before 1:00 pm (the owner, 23 and 27 December). A price is fixed when the order is placed and can't wait for the payment, so the setting is one hour earlier, `12:00`. Payments by hand should therefore be checked within the hour, orders above 10,000 first. When one is confirmed after 1:00 pm, the order still promises the same day: staff call the customer, agree on the next delivery day and write it in a note to the customer. The delivery stays free.
- Leave **Same day delivery** unticked under **Count from the payment**. An order confirmed after 3:00 pm would move to the next day, but keep the price of 80 instead of 50.
- Customers do not see an option's description. What they must know about one option goes in its name.
- Next day from Friday 5:00 pm to Sunday 5:00 pm arrives on Monday, and later on Sunday on Tuesday (the owner, 25 December). With "Working days", the only choice before `dev.31`, every order from Saturday 5:00 pm to Monday 5:00 pm arrives on Tuesday.
- "Only the same day" hides that option on Sundays, holidays and after its cut-off, as long as the product has another Delivery Option. [Customers can always order](../training/02-COMPLETE-ADMIN-GUIDE.md#customers-can-always-order) (from `dev.36`). It follows the date rule, so it works only while promised dates are on.
- A customer who sees one date and orders after it has moved, for example just after 5:00 pm, is stopped once, sees both dates and confirms.
- Products that take longer need their own options. Otherwise they promise the same dates.

### A price for one town or one area

From `dev.54.8` and `dev.63`. The form already asks for region, town and area, so a new price changes nothing for the customer.

1. **Delivery Areas**, add one. Choose the region, set **Coverage** to "Selected locations", and pick the town or the area. Give it a **smaller** priority number than the area of the whole region, for example 9 beside 10.
2. **Delivery Charges**, add one for each Delivery Option that this place should offer, with the new price. Copy the everyday rules (free from, order before) from the region's charge. They are not inherited.
3. Open a product, choose the place, and compare the price with the checkout.

What decides: the Delivery Area with the smaller priority number is asked first, and at the same number the more exact place wins. An option without a charge there keeps the region's price. Tried on 31 December with 40 for Tema and 35 for Osu, beside 50 for Greater Accra, on the product page and at checkout.

To stop asking for the area, a developer can return false from the filter `cetech_de_delivery_area_required`. Region and town stay required.

A place that isn't on the list has the price of its town, or of the region when the town is unknown too. It can only have a price of its own when the [place list](../training/14-LOCATION-PACKS-AND-GEOGRAPHY.md) has it. For another spelling, [add a local name](../training/14-LOCATION-PACKS-AND-GEOGRAPHY.md#add-a-local-name).

## Everyday watching

| Look at | How often | What it tells you |
| --- | --- | --- |
| Needs Attention | Daily | Refused checkouts, products without a usable option, orders without a shipment, late pickups |
| Delivery Work, when shipment records are on | All day | Every order that still needs something from the shop, and its next step |
| Today's Deliveries, when shipment records are on | Daily | What goes out today, what is late, and what has no fixed day |
| Delivery Report, when shipment records are on | Monthly | Orders, late and failed deliveries, delivery income. [How it counts](DELIVERY_REPORT.md) |
| Riders, when the rider page is on | Daily | Deliveries without a rider, and the cash each rider still has to hand in |
| WooCommerce, Status, Logs, `cetech-delivery-engine` | After an install, and when something is reported | Refused checkouts with their reference, failed background work |
| WooCommerce, Status, Scheduled Actions, search `cetech` | Weekly | Failed or stuck background jobs |
| `wp cetech-de doctor` | Weekly and after changes | The same checks as the diagnostics page. It exits with 1 on an error, so a monitor can call it |
| Webhook deliveries, when webhooks are on | Daily | Receivers that do not answer |

**What does not exist (gap):** no dashboard, no uptime check that places an order. The log is only read when somebody looks. **RECOMMENDED** before going live: run `doctor` from the server's scheduler and have it write to a person.

Logs leave out suppliers, origins, costs and customer details. How long they are kept is WooCommerce's setting.

## Riders

The switch `enable_rider_page` is off, and the Activate button leaves it off. It needs shipment records and database version 15. The daily steps for staff are in the [training guide](../training/11-STAGE-14-SHIPMENTS.md#riders).

- Links use the site's own key. When the keys in `wp-config.php` change, every link stops and staff make new ones.
- Switching it off stops every link at once and removes the staff screen. Riders and cash records stay.
- A page cache or firewall must not store `/?cetech_de_rider=...`. The page tells them so. Check it once on a site with a new cache.

## Parcel labels

The switch `enable_delivery_labels` ("Printed parcel labels", under Advanced settings) is off, and the Activate button leaves it off. It needs shipment records and no database change. The steps for staff are in the [training guide](../training/11-STAGE-14-SHIPMENTS.md#parcel-labels).

- The sender on the label is the site title, the store address in WooCommerce's settings and the contact phone number in Delivery Engine's settings. Fill them in first.
- Print one test sheet per printer. The print window must use the same paper, 100% size and no margins. Many office printers leave out the outer 4 to 5 mm of a sheet. The text stays 7 mm away from the edge.
- The QR code is drawn on the shop's own server. It holds only the address of the shipment's staff page, which asks for a login.
- Switching it off removes the buttons and the label page.

## Order confirmation by WhatsApp

The switch `enable_whatsapp_order_confirmation` (under Advanced settings) is off, and the Activate button leaves it off. It also needs the shop's WhatsApp number. Settings, rules for staff and what was tested: [WHATSAPP_ORDER_CONFIRMATION.md](WHATSAPP_ORDER_CONFIRMATION.md). A message from a customer never proves a payment.

## Returns

The switch `enable_returns` ("Returns", under Advanced settings) is off, and the Activate button leaves it off. It needs shipment records and database version 16. The steps for staff are in the [training guide](../training/11-STAGE-14-SHIPMENTS.md#returns).

1. Turn the switch on and save.
2. Open **Delivery Engine → Returns** and fill in **Your returns policy** with what the owner decided. "Customers read now" shows the exact words. Leave it empty to promise nothing.
3. Fill in the contact phone number in Settings. Customers are told to call it to ask for a return.
4. If you like, open **Edit the lists** under **Reasons and ways back**, on the same page. It needs the right to change delivery settings. Rename an entry, untick **In use** to stop offering it, or add your own. For your own entry, choose what it **works like**: that decides who pays under the policy, what the customer reads and which rules apply. It can't be changed later.

- A new name also shows on earlier returns. If the meaning changes, take the old entry out of use and add a new one.
- Entries can't be deleted, because earlier returns name them.
- A new policy applies to orders placed after it was saved. Older orders keep the one they were placed under, or none.
- Texts typed in the policy, and your own sentences for the ways back, are translated in [WPML](#translate-what-staff-typed-wpml). Without a translation they are shown as typed.
- Switching it off hides the pages and the customer's view. Returns and the policy stay.
- To go back to a version before database 16, use the backup from before the update, as for every database change.

## A town in another region

The checkout refuses an address whose town lies in another region than the one chosen, such as Kumasi with Greater Accra, and tells the customer which region the town is in. It uses the place list that is loaded under Location Packs, and without one it does nothing. Pickup is never refused.

- A customer near a border can be surprised. Kasoa lies in Central, and Peduase in Eastern, though both feel like Accra.
- If a right address is refused, tell the customer to write the nearest larger town and to put the place in the street address. Then add the name as a local name of that place under Location Packs, and it passes from then on.
- An unknown town, or a name that several regions have, passes. Staff still compare town and region before they confirm a payment.

## Emails about refused checkouts

The switch `enable_refused_checkout_emails` ("Email staff when checkout refuses customers", under Advanced settings) is off, and the Activate button leaves it off. New in `dev.27`. No database change.

1. Under **Settings**, **Advanced settings**, **Refused checkouts**, enter up to five addresses and save.
2. Press **Send a test email**, and check that it arrives. This works with the switch off too.
3. Tick the box and save.

- **What is reported:** the same refusals that Needs Attention lists. Refusals that only ask the customer to choose or confirm something are not. Orders that WooCommerce or a payment plugin refuses are not either.
- **How often:** at most one email an hour for each reason, and one a day for "checkout is paused". Refusals in between are counted and come with the next email. A row that staff marked as checked is not sent.
- **When:** the customer's request only plans a task, and Action Scheduler sends the email (`cetech_de_refused_checkout_email`, under WooCommerce, Status, Scheduled Actions). A slow or broken mail server can't hold up a checkout. WordPress's scheduled tasks must run, or the email waits.
- **If sending fails:** three tries, ten minutes apart, then again after the next refusal. The WooCommerce log says so.
- **Where email is blocked**, as on a test shop: Settings shows the last email in full, and how many addresses it was handed over for. Whether it arrived, the plugin can't know.
- **Not covered:** a shop that is down, or a checkout page that doesn't load. No refusal is recorded then.

**VERIFIED** on 25 December 2026 on a throwaway shop (WordPress 7.2, WooCommerce 11.4.1): a forced fault on both checkouts reached a test mailbox, and refusals took as long with a mail server that never answered.

## Dates that count from the payment

A date is promised when the order is placed. For the options ticked under **Delivery promises**, **Count from the payment**, it is worked out again when the payment is confirmed. Nothing is ticked to begin with. New in `1.0.0-m3.0-dev.31`.

- An online payment is confirmed by the payment service, usually within a minute. A bank transfer or mobile money checked by hand is confirmed when staff set the order to Processing or Completed. So check payments before the cut-off.
- A payment after the cut-off moves the date. The customer gets a note on the order with the old and the new date, and WooCommerce emails it. Keep the "Customer note" email on.
- The cart, the checkout and an unpaid order say that the date counts from when the payment is confirmed.
- The date never moves earlier. The price stays. Cash on delivery keeps the date of the order, and so does an order that already has a shipment.
- When staff untick an option, dates that have moved stay.

## Holidays

The shop's list of holidays, with a choice about deliveries for each, is in [Holidays](HOLIDAYS.md). Look through it every December, and when the government announces or moves a holiday.

## Product messages

The switch `enable_product_messages` ("Messages with products", under Advanced settings) is off, and the Activate button leaves it off. It adds no table. Writing messages, page caches, themes and limits are in [Product messages](PRODUCT_MESSAGES.md). WordPress's scheduled tasks must run, or a message with a start appears late on cached pages.

## Delivery status page

A page where a customer follows an order without signing in.

1. Turn on shipment records first (and pickup records, if the shop has store pickup). Without them the page only says that nothing is recorded yet.
2. In Settings, turn on the delivery status page and save. The plugin creates a page called "Follow your delivery", or you choose an existing page. It needs the "Delivery status" block or the shortcode `[cetech_de_delivery_status]`.
3. Add the page to the shop's menu, so customers without their email can find the form.

The link then appears on the order-received page, in WooCommerce's order emails for new orders, and in the shipment status emails. Orders with nothing to deliver get no link. The Activate button does not turn this on, because the page has to be chosen.

What it shows, who can open it and for how long: [security and privacy](SECURITY_AND_PRIVACY.md#the-delivery-status-page). Messages by WhatsApp: [WHATSAPP_MESSAGES.md](WHATSAPP_MESSAGES.md).

## Translate what staff typed (WPML)

The plugin brings its own words in each language it ships. What staff type, such as the name of a Delivery Option, is translated in WPML. You need WPML with its String Translation add-on, and WooCommerce Multilingual (WCML) for translated products.

1. Save the delivery options, pickup locations and products in the shop's default language, then open any page of the WordPress admin.
2. Open WPML → String Translation and choose the group "CETECH Delivery Engine". It lists the names and descriptions of Delivery Options, the name, instructions and ready time of pickup locations, each different "Estimated delivery" text, and what the shop wrote for customers about returns.
3. Translate them. A text without a translation is shown as staff typed it. After you change a text, translate it again.

- **Set delivery on the original product only.** A translated product uses the same settings. Its Delivery panel says so and links to the original.
- An order keeps the language in which it was placed.
- Addresses and the names of places are not translated.
- A shop without WPML works as before.

**Before a shop relies on it,** place one order for delivery and one for pickup in each language, and change the language once with an item in the cart. This was tested with a stand-in for WPML, not with WPML itself.

## More than one currency

With WOOCS/FOX (from `dev.30`), or with WPML's multicurrency, CURCY, YayCurrency, Currency Switcher by WP Wham, WPC Multi Currency, Price Based on Country, WooPayments or Aelia (from `dev.37`):

1. Type each Delivery Charge once, in the currency you decide prices in. A new charge lets you choose it. It can't be changed after saving.
2. Shoppers who pay in another currency see it converted at the switcher's rate. For a round price in that currency, add a second charge in it: it wins over the converted one. Rounding rules of the currency plugin are for its product prices and don't change a delivery fee.
3. "Free delivery from" and "Minimum order" are typed in the charge's currency and compared with the amount the shopper sees.
4. If **System Status** says that the currency switcher is not supported, place one test order in each currency before you sell.

Some plugins show prices in one currency and take payment in the shop's own, such as CURCY and YayCurrency with their checkout setting off. The fee then changes currency at checkout together with the goods. Price Based on Country picks the currency from the shopper's address, so it can change when they type it.

Use one currency plugin at a time. With Aelia, a paid plugin that we could not try, place one test order in each currency first.

WOOCS with its storage set to "transient" remembers the currency per internet address. Shoppers behind the same address can then change each other's currency. Consider its session storage.

**A currency can change at checkout by design:** a shop can show dollars and take every payment in cedis. The delivery fee is then converted once, with the goods. Tried with WPML's currency plugin 5.9.3 without WPML itself, on a throwaway shop, 27 December 2026. Payment methods that look at the currency only are then offered to customers abroad too, so check who sees which method.

## Sell to other countries

From `dev.56`, goods from the shop's own stock can go abroad:

1. Add the countries in **WooCommerce > Settings > General**, and a WooCommerce shipping zone for them with our delivery method.
2. Make a Delivery Area for each country, or one for several, and a Delivery Charge for it. A country without a charge can't order.
3. Use prices by weight. The highest step reached is the price, and it stays the same above the last step. A product without a weight pays the lowest price. A price per kilogram and the volumetric weight of light, bulky goods are not built.
4. Place one whole order for each country.

### Fees of each product, abroad

From `dev.66`. For goods whose delivery, import duty and customs fee differ too much for prices by weight.

1. Do steps 1 and 2 above. On the charge, choose **Delivery, import duty and customs fee of each product**, leave the delivery fee at 0 and add no price rules.
2. Turn on the REST API switch and give the system that owns the amounts a WooCommerce key with read/write. Its user needs `manage_woocommerce`. Staff type the amounts there, once. They can't be typed in WordPress.
3. That system [sends the amounts](../api/README.md#fees-per-product-and-country). A product or size without a row for a country can't be sent there: the customer reads that delivery isn't available.
4. Place one order with one piece, and one with two different products.

What to know:

- Import duty and customs fee count for each piece, and so does delivery. With an amount for "further piece", the dearest piece pays delivery in full and the others pay that lower amount.
- Only pieces that go out as one delivery are counted together. Two Delivery Options in one cart are two deliveries.
- Customers see one price, with "(import duty included)" when duty or customs is above zero. Type a zero where nothing is included, so that the page doesn't promise it.
- "Free from" an order value doesn't work with this way of charging.
- Translated copies of a product (WPML) have an ID of their own. Send the amounts for the SKU, then check the translated page too. This wasn't tried.
- An order already placed keeps its amounts.

## Pause checkout

With `enable_emergency_pause_control` on, an administrator can stop all checkouts with a reason and an end time, from the admin or with `wp cetech-de pause start --reason="..." --user=<login>`. Resume with `pause resume`. Every change is recorded. See [INCIDENT_RESPONSE.md](INCIDENT_RESPONSE.md).

## Delete the plugin and its data

Deactivating the plugin or installing another version never deletes anything. Deleting it on the Plugins page doesn't either, unless you chose it first:

| Choice in Settings | What goes when the plugin is deleted |
| --- | --- |
| Nothing (as installed) | Only the plugin's files |
| "Remove temporary data and permissions when uninstalling", under Advanced settings → Maintenance | Remembered location answers, the counted Needs Attention list and the Delivery Engine permissions of each role. It is skipped when a background clean-up is unfinished or the plugin was updated since; see [known issues](../knowledge/KNOWN_ISSUES_AND_TECHNICAL_DEBT.md#open-faults-and-doubts) |
| "Delete all Delivery Engine data", at the bottom of the page | Everything listed below |

**Delete all data** is for a shop that stops using the plugin. It can't be undone, so [make a backup](BACKUP_AND_RECOVERY.md) first. Never use it on staging or a live shop without the owner's yes.

1. As an administrator, open **Delivery Engine → Settings** and open "Delete all Delivery Engine data" at the bottom.
2. Type `DELETE ALL DATA` and press the button. Nothing is deleted yet. A warning now stands at the top of Settings, with the time it ends.
3. Within 24 hours, deactivate and delete the plugin on the Plugins page. After 24 hours you must confirm again. **Cancel, keep my data** takes it back earlier.

**Never delete the old version to update the plugin while this is confirmed.** WordPress then deletes all the data as well. Upload the new version and choose "Replace current with uploaded", which deletes nothing.

| Goes | Stays |
| --- | --- |
| All 50 plugin tables: settings, shipments, riders, returns, installed locations, events | WooCommerce orders, with the delivery details saved on them |
| All saved options, switches and temporary rows that begin with `cetech_de_` | Products and WooCommerce's shipping zones and settings. The empty Delivery method can be removed from a zone by hand |
| The plugin's settings on user accounts, and its permissions on roles. A permission given to one person directly stays | The delivery status page in WordPress, if there is one |
| `uploads/cetech-delivery-engine/`, with location files and Clean Start backups | Carts of visitors, until WooCommerce ends them. WooCommerce's log files |

If the database refuses to delete the tables, nothing else is deleted either, and the reason is in the PHP error log. On a WordPress network (multisite) the choice is not offered.

Tried on 25 December 2026 on a throwaway shop with WordPress 7.2 and WooCommerce 11.4.1: with no choice, with a choice that had run out and with a valid one, and by installing the plugin again afterwards. With no valid choice the tables, options, files and orders were the same before and after. In all cases the test order was the same.

## Staging facts that surprise people

- It blocks all outgoing WordPress email, so status emails cannot be read there.
- Guest checkout is off and visitors see "Coming soon". Order tests need a staff login.
- It has the real theme, cache and payment plugins. No other test site does.

## Things to do by hand that nobody has automated

Installing on staging, clearing caches there, comparing versions between staging and live, and deleting old backups.
