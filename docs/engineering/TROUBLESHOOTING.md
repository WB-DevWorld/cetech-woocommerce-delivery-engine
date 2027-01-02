# Troubleshooting

Symptoms, causes and what to do. Each row comes from something that happened here. Staff questions are in the [training FAQ](../training/07-TROUBLESHOOTING-FAQ.md). If a shop cannot sell, go to [INCIDENT_RESPONSE.md](../operations/INCIDENT_RESPONSE.md) first.

## In a shop

Start with **Delivery Engine, Needs Attention**, then `wp cetech-de doctor`, then the WooCommerce log named `cetech-delivery-engine`.

| Symptom | Likely cause | Do |
| --- | --- | --- |
| No delivery choices on the product page | Delivery Engine is not activated, or the product has no usable option | Overview shows the state. `wp cetech-de simulate product <id> --country=GH --city=Accra` shows what a shopper gets |
| "Cannot be added to the cart" | No active option, area or charge fits | Needs Attention names the product. The shop's own shipping rates are never used instead |
| Choices are missing only for visitors | A stored page from before the update | Clear page, minified file and object caches. After an install this is required, not optional |
| Order refused with a "Reference" | A check failed on purpose | Needs Attention shows the reason and how often. Search the reference in the WooCommerce log |
| A delivery option disappears in the afternoon, or is refused for small orders | The Delivery Charge has an "Order before" time or a minimum order. The last option of a product never disappears for the time (from `dev.36`) | Delivery Charges shows the rules under the amount. `wp cetech-de simulate price` with `--order-amount` and `--at` shows the result |
| "The delivery price has changed" | The rate, the order amount or the time of day changed since the shopper last saw it | Normal. Placing the order again confirms it |
| Orders with a coupon or an extra fee are refused with "Your delivery choices need to be checked again" | A fault up to `1.0.0-m3.0-dev.11`: the last check knew no coupon or fee lines | Install a newer package. Until then, no coupons on delivery orders |
| Every checkout is refused | Checkout is paused, or the pause cannot be read | `wp cetech-de pause status` |
| A new switch does nothing after an update | On a site that is already active, the Activate button changes nothing | Tick it in Settings |
| Paid order without a shipment | Shipment records were off, creating it failed, or the order was set to Completed first, which starts none | Needs Attention, then the order's delivery box. For a completed order, create it from the Order ID if the goods still have to go out |
| Shipment list fails after going back to an older version | It holds a status that the old version does not know | Go forward again, or restore the matching database backup |
| A town is not found | No location pack for the country, or the pack has not finished | Delivery Engine, Location Packs |
| Upgrade stays at database version 3 with "unexpected shipment table created" | The upgrade to version 4 failed once, and packages up to `1.0.0-m3.0-dev.10` then refuse every retry | Install a newer package. The next request finishes the upgrade |
| Upgrade does not finish | A migration failed | `wp option get cetech_de_last_migration_status`, then [BACKUP_AND_RECOVERY.md](../operations/BACKUP_AND_RECOVERY.md). Do not edit the version by hand |
| Status emails do not arrive | The switch is off, or the site blocks mail, as staging does | Settings, then WooCommerce, Settings, Emails |
| Status emails come a minute late, or some are missing after quick changes | WooCommerce's "Deferred emails" is on (Settings, Advanced, Features). It sends from a queue. An email whose status is over by then is left out on purpose | Normal. The order notes name every email that was made. In a test, wait until the queue is empty: `wp action-scheduler action list --hook=woocommerce_send_queued_transactional_email --status=pending` |
| Customers see "next day" or "Monday to Saturday" and no date, though a date rule is published | The rule was published by a PHP with other time zone data than the website's. It happens when the host updates PHP, or when a script published it from the command line and that PHP is another one. Compare `timezone_version_get()` in both | Newer packages say so on the dashboard. Under Delivery promises, choose "Edit as a new draft" beside each published rule, save it unchanged and publish it. For a script, use the website's PHP |
| Two delivery boxes on the product page, or a crowded bar at the bottom | The theme prints the form a second time in a bar that stays on screen | Switch that bar off in the theme (WoodMart: Theme Settings, "Sticky add to cart", for computers and for phones) |
| The cart page shows a second delivery fee and the checkout shows one | Up to `1.0.0-m3.0-dev.58`, goods added after a visit to the checkout had only their town, and the cart page counted them apart. The order charged one delivery | Newer packages join them. Until then, tell the customer to open the checkout |
| "Add to cart" does nothing the first time, and works the second time | Up to `1.0.0-m3.0-dev.60`, a press right after typing the town was lost, because the options loaded again and the button moved | Install `1.0.0-m3.0-dev.62` or later. Until then, press again |
| More of the same product starts a second line at the full price | Up to `1.0.0-m3.0-dev.58`, WoodMart's mark for a quantity price split the line | Newer packages ignore that mark. Until then, keep quantity prices off, or change the number on the cart page |
| "Add to cart" seems to do nothing | Up to `1.0.0-m3.0-dev.57`, a press without a delivery choice was answered only at the top of the page | Newer packages say it above the button |
| "Add to cart" in the quick view of a theme such as WoodMart always fails | The quick view opens in a product list, and the delivery choice is only on the product page | Switch the quick view off in the theme (WoodMart: Theme Settings, Shop, Quick View). Customers then open the product |
| "Please select a delivery option" though the shopper chose a place | Up to `1.0.0-m3.0-dev.37`, "Add to cart" was pressed before the options had loaded | Newer packages wait for them. If it stays slow, look at how long `admin-ajax.php` takes |

## In development and CI

| Symptom | Cause | Do |
| --- | --- | --- |
| Tests need SQLite | PHP was built without it | Run with `-d extension=pdo_sqlite -d extension=sqlite3` |
| Unit tests pass, the shop fails | A stand-in accepted what a database refuses | Add a real-database test |
| "Migration" of yours never runs | Its number is at or below the stored version | Take the next free number |
| `DataLifecycleRegistryTest` fails after a merge | It counts tables, options and switches | Rebase and set the new totals |
| The static check in Control Plane fails | New code has a fault, or old code moved to another file | Correct it. [How it works](TESTING_STRATEGY.md#static-check-phpstan) |
| Documentation check fails | A link, an index entry or the code reference is out of date | Each line says which file. [DOCUMENTATION_MAINTENANCE.md](../../DOCUMENTATION_MAINTENANCE.md#when-the-check-fails) |
| The WordPress job stops at "Restore exact qualified PHP" | The outside archive changed | Compare the printed hashes, then pin again in a pull request of its own |
| A check was cancelled | A newer push to the same branch | Wait for the new run |
| A failed test names a time near midnight | The test uses the real clock | [Lesson 8](../../LESSONS_LEARNED.md#8-clocks-break-tests-at-night) |
| A secret scanner flags the CI database password | It is made up for each run | Show it, ask the owner, record the exception for that case |
| Wrong commit counts | A shallow clone | `git fetch --unshallow` |
