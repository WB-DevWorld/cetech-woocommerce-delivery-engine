# Changelog

Versions and what each brought, newest first. Before `1.0.0`, any version may change behaviour. Status and checksums are in [STATUS_CURRENT.md](docs/STATUS_CURRENT.md) and [RUN-STATE.md](docs/m3-m8/RUN-STATE.md). Changes in the older development builds are listed in `readme.txt`.

Types follow [Keep a Changelog](https://keepachangelog.com/). "Database" is the schema version.

## Not in the plugin package

- **Added:** a [setup script](scripts/shop-setup/README.md) that gives a shop its delivery options, areas, prices, dates and holidays from a settings file, and can put them back. Each shop has its own file.
- **Added:** [Manual MoMo](manual-momo/README.md) 0.1.4, a separate payment plugin in `manual-momo/`: the customer pays from their own phone and sends the transaction ID, chosen staff confirm or reject. Off until it is installed and set up.
- **Changed:** Manual MoMo 0.1.4 is offered only to customers with a billing address in Ghana. Before, the cedi alone decided, and a shop that takes cedis from everybody offered it abroad.
- **Changed:** the setup script takes areas in other countries, charges in a second currency and delivery times as a range, and says when customers would never see an option.
- **Fixed:** Manual MoMo 0.1.1 always prints the amount to send in cedis. With a currency switcher on dollars, 0.1.0 showed an order of 150 cedis as "$150.00".
- **Fixed:** Manual MoMo 0.1.3 lets go of the pieces of an order that it refuses. With low stock, a customer who was refused for too many pieces couldn't order the allowed number for up to an hour.
- **Changed:** Manual MoMo 0.1.2 goes by the role Administrator and by the names on the staff list, not by the rights of a role, when it decides who may confirm payments, choose the staff or change the wallet.
- **Added:** Delivery HQ, a separate plugin in `hq/`, off and not deployed ([#288](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/288)).
- **Added:** Delivery HQ's rule sets can keep battery, flammable, fragile or oversize goods from a delivery offer, or ask for a staff quote. No such rule is set ([#302](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/302)).
- **Added:** a delivery class in Delivery HQ can have a highest number of pieces; above it, staff give the price. No limit is set. HQ also accepts the mark `dangerous` ([#304](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/304)).
- **Added:** Delivery HQ can deliver free from an order value, and says which company books a delivery charge when an order has several sellers. No amount or company is set ([#313](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/313)).
- **Changed:** Delivery HQ refuses a product it can't read on its own and takes the rest of the set. Its answer lists what was refused ([#307](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/307)).
- **Tests:** CI signs in to the API with a WooCommerce key over HTTP and sends every call of one delivery. The [API guide](docs/api/README.md#first-test-from-another-system) has the steps for a first test from another system.
- **Fixed:** a rollback on the training site removes newer tables before it loads the backup, notices a backup that breaks halfway and puts the site back, and keeps the failing rows out of the public log. Training backups also hold the location pack files.
- **Documentation:** the project knowledge base, starting at [PROJECT_KNOWLEDGE_INDEX.md](PROJECT_KNOWLEDGE_INDEX.md).
- **Documentation:** the [delivery data for every kind of product](docs/reference/PRODUCT_DELIVERY_DATA.md), for all of Google's categories. It holds what the teams agreed by the deadline of 25 December, with links to the proposed decision records ADR-0032 to ADR-0034 and ADR-0044 in CETECH-ERPNext.
- **Documentation:** how to [try a restore beside the running shop](docs/operations/BACKUP_AND_RECOVERY.md#a-restore-beside-the-running-shop), with the times measured on a staging server.

## 1.0.0-m3.0-dev.65, 2 January 2027 (development, database 16)

Several saved delivery places, asked for by the owner ([decision 70](docs/knowledge/TECHNICAL_DECISIONS.md), [guide](docs/operations/SAVED_PLACES.md)). Behind the new switch `enable_saved_places`, off. The numbers dev.61 and dev.64 are kept for other work.

- **Added:** signed-in customers save up to 20 places under My account → Addresses, each with a name such as Home or Work, and pick one on a product or at both checkouts. An address typed at checkout can be saved there.
- **Added:** rules against the wrong address. The chosen place is always named with its whole address. A place other than the one the basket is priced for is asked about first, and then the whole basket moves or nothing does. A changed field is no longer called by the saved name.
- **Added:** with the switch on, the checkout shows the whole delivery address once more at "Place order", also to guests.
- **Added:** with the switch on, both checkouts refuse an order with the street of one saved place for a basket that goes to another. WooCommerce sees one town and would take it.
- **Added:** saved places are part of WordPress's export and erasure of personal data. They stay after an update and after a clean start (policy version 13), and go with the account or with "Delete all data".
- **Not tried:** WoodMart, WP Rocket, a cities plugin in the region field, and dollars.
- **Database:** no change. One new entry in a customer's profile.

## 1.0.0-m3.0-dev.63, 31 December 2026 (development, database 16)

The complete delivery place, asked for by the owner on 31 December ([decision 67](docs/knowledge/TECHNICAL_DECISIONS.md)). `dev.54.8` is the same change for the shop on the `dev.54` line.

- **Fixed:** "Change" in the cart to a place where the item's delivery option isn't offered. The item lost its price and nothing said why. It now takes the only other option that goes there and says so. With several it names them and keeps the place, with none the item stays as it was. The block cart keeps its form open and names what is offered. The fault is older than this version, and `dev.54.8` still has it.
- **Fixed:** the region list on products with sizes and in the cart no longer offers "Brong-Ahafo" once a place list is loaded. Its towns are in Bono, Bono East and Ahafo.
- **Changed:** in the shop's own country, and in every country with a loaded place list, the product page shows a delivery price or promise only when region, city or town, and area are given. Other countries need the town, not the area. Before, the region alone could be enough. Pickup needs no place. Items that were in the basket before the update keep their price without an area.
- **Changed:** the field is called "Region / State". In countries with another word, such as Province or County, that word stays.
- **Added:** an area field with places near the chosen town. A town or area that is not on the list can be typed.
- **Added:** the last complete place is remembered and filled in on every other product, also for guests and on pages from a page cache. "Change" is always there. The browser keeps region, town, area and the chosen option for 90 days, never the street, name or phone.
- **Added:** the area goes along to the cart, both checkouts, the order's delivery address (second address line), the REST API and exports of personal data. A checkout that opens without an address starts with the chosen region and town.
- **Added:** a Delivery Area that holds a single town or area also prices a place that was typed by name ([how to](docs/operations/OPERATIONS_GUIDE.md#a-price-for-one-town-or-one-area)). A charge for the area wins over one for its town.
- **Added:** when a product goes to another place than the basket, the page offers to send the whole basket there. A message names what moved. Without the tick, the cart shows a second delivery with its own price.
- **Changed:** the list of towns begins with the exact name. "Tema" came after 25 of its own communities.
- **Fixed:** a product page that already knew the place showed the general text ("Monday to Saturday") instead of the promised date, because the script did not recognise the switch for it.
- **Changed:** a customer who writes the chosen area as the town at the checkout, such as "Osu" or "Osu, Accra", is no longer sent back. Another town still has to be chosen in the cart.
- **Fixed:** the closed delivery line of a product with sizes no longer begins the time with "Estimated delivery:". It reads like that of a simple product.
- **After installing:** empty the stored product pages. A page stored before the update has no area field. It keeps selling by the older rule, without the area, until it is renewed. A page that has the field can't skip it.
- **Going back:** the version before (tried with `dev.54.7`) reads baskets and orders with an area and can prepare their shipments. It doesn't show the area on the product page or in the cart, but the order's address keeps it. This doesn't hold for orders made through the saved-quote feature, which is off on the shop: older versions refuse their records when they hold an area.
- **Database:** no change.

## 1.0.0-m3.0-dev.62, 31 December 2026 (development, database 16)

Not on staging yet. The number dev.61 is kept for other work. For the shop that runs the `dev.54` line, the same work is in `dev.54.7`, which is not merged.

- **Changed:** delivery options, "Add to cart", the cart and the checkout answer in about half the time of `dev.60`. That was measured on a test shop with a plain theme, also with five visitors at once. Prices, dates, stock and refusals were the same.
- **Changed:** the published date rules are remembered after they were checked. One small question, asked every time, sees any change to them, and then they are read and checked in full again. The date itself, the cut-off, closed days, prices, stock and a pause are still worked out for every request. See decision 66.
- **Changed:** "Add to cart" no longer asks the same delivery setting twice while the page is prepared. Just before the goods go into the cart, everything is read again.
- **Changed:** less work at the start of every request, and the texts of a page are only looked at while one of our packages is shown.
- **Fixed:** "Add to cart" pressed right after typing the town was lost without a word. Leaving the field loaded the same options again, and the button moved away under the pointer. Options for an unchanged place aren't loaded again now, and a press whose button moved still counts.
- **Fixed:** when a theme adds to the cart in the background, without a new page, a refusal is now said above the button too. Themes put it at the top of the page, which may be out of sight.
- **Added:** [speed limits for each step](scripts/speed/README.md), a walk with several guests at once, and a measurement that says which plugin, theme or server part takes the time. It adds to the cart the way the shop's theme does: in the background with a side panel, or with a new page.
- **Tests:** a page with a product in the cart may make fewer than 25 plugin reads ([page reads](docs/engineering/TESTING_STRATEGY.md#page-reads)).
- **Database:** no change. One new transient, `cetech_de_date_rules`, which may be deleted at any time (clean start policy version 11).

## 1.0.0-m3.0-dev.60, 31 December 2026 (development, database 16)

Not on staging yet. The number dev.59 is kept for other work.

- **Changed:** a page with goods in the cart is made with far fewer database questions. On a test shop with four published date rules, a cart with one product asked the plugin's questions 427 times and now about 50 times, and one look at the date rules takes about 180 statements instead of about 690. Prices, dates and refusals are the same. How it works: [ARCHITECTURE.md](docs/architecture/ARCHITECTURE.md#start-up) and decision 64.
- **Added:** a message for administrators, on the dashboard and on every Delivery Engine page, when published date rules were made with other time zone data than the website uses. Customers then see no date. The message says how to bring the dates back. See [TROUBLESHOOTING.md](docs/engineering/TROUBLESHOOTING.md#in-a-shop).
- **Fixed:** the cart page counted two deliveries when a shopper opened the checkout, went back and added something for the same address. The checkout and the order always charged one. The cart page now joins such goods as the checkout does, for guests and for signed-in customers with a saved address. Goods for another place stay a delivery of their own.
- **Fixed:** with WoodMart's quantity prices, a line that had reached its lower price no longer took up more of the same product. A second line began, at the full price. WoodMart's mark for such a line no longer counts as a difference.
- **Added:** the checkout refuses an address whose town lies in another region than the one chosen, such as Kumasi with Greater Accra. Until now the region alone decided the price and the route. The customer reads which region the town is in and corrects either of the two. It covers delivery lines, a separate shipping address, and both checkouts. Pickup is never refused.
- **Added:** that check speaks only when there is no doubt. A town that isn't on the place list passes, and so does a name that the chosen region has too, a small place whose name several other regions share, a name that is part of a longer one in the chosen region (Ningo and Old Ningo), and a pair of regions that used to be one. Without a loaded [location pack](docs/training/14-LOCATION-PACKS-AND-GEOGRAPHY.md) it does nothing.
- **Fixed:** a message that holds for several lines stands once on the checkout.
- **Added:** WooCommerce's own order answers show the promised delivery days, so that the Commerce Bridge can read them: from, to and time zone for each delivery, without internal ids. Read only. See the [API guide](docs/api/README.md#hidden-order-fields-in-woocommerces-own-answers).
- **Database:** no change.

## 1.0.0-m3.0-dev.58, 27 December 2026 (development, database 16)

Not on staging yet.

- **Fixed:** "Add to cart" with no delivery option, pickup or place chosen looked as if it did nothing, because the message stood only at the top of the page. The page now says it above the button and goes to the missing field. The check on the server is the same, and answers as before when JavaScript is off.
- **Database:** no change. Only a script and a style file changed.

## 1.0.0-m3.0-dev.57, 27 December 2026 (development, database 16)

Not on staging yet.

- **Fixed:** a customer whose payment was refused, and who then changed the cart, could be told that their collection day "has just been taken", by their own unpaid order. The new order now takes over that place. Paid and accepted orders, and orders of other customers, never lose theirs. See [a customer's own unpaid order](docs/m3-m8/L6-PICKUP-SCHEDULE.md#a-customers-own-unpaid-order) and decision 62.
- **Database:** no change. One new entry in the checkout session; the clean start clears it (policy version 9).

## 1.0.0-m3.0-dev.56, 27 December 2026 (development, database 16)

Not on staging yet.

- **Fixed:** an order to another country was refused at the last step when the goods came from the shop's own warehouse or store, although the country had a Delivery Charge and the fee was shown. Now the charge decides. A country without a charge is still refused. The same holds for "International" goods to an address in the shop's own country.
- **Fixed:** with the currency part of WPML, the product page showed a delivery fee in the shop's currency beside a price in the shopper's, such as $4.35 beside a price in cedis. Cart, checkout and order were right.
- **Database:** no change.

## 1.0.0-m3.0-dev.54, 27 December 2026 (development, database 16)

On the new staging shop since 27 December 2026, 17:27 UTC.

- **Fixed:** on the riders' page and in the correction of a rider's cash, an amount with a space in the wrong place, such as "12 50", was read as 1250. It is now refused with a message that shows how to write it. "1 200.50" and "1,200.50" still work.
- **Database:** no change.

## 1.0.0-m3.0-dev.53, 26 December 2026 (development, database 16)

On staging as part of `dev.54`.

- **Fixed:** the Delivery Report counted orders without a delivery or pickup choice, such as orders placed before the plugin was installed, but did not say so. The figures for delivery and pickup then looked wrong. The first card and the list of figures now show how many there are.
- **Database:** no change.

## 1.0.0-m3.0-dev.52, 26 December 2026 (development, database 16)

On staging as part of `dev.54`.

- **Added:** a tick on a Delivery Option, **Ends at a bus or parcel station**. After the order, staff pages, the customer's page, the emails and the rider's page then speak of the station, and staff record that the station has the parcel. Tick it on each such option after the install; nothing is ticked by itself. It changes no price and nothing at checkout.
- **Added:** for a station, staff see which station the customer wrote in the order note, or a warning that nothing was written.
- **Changed:** staff can pick a date for a new estimate, and the customer reads "Monday 28 December 2026". Words without a date, such as "Monday", are saved with a warning.
- **Changed:** the tracking form says that customers do not see the link while **Show tracking links to customers** is off.
- **Database:** no change. One new saved setting, `cetech_de_station_options`; the clean start clears it (policy version 8).

## 1.0.0-m3.0-dev.51, 26 December 2026 (development, database 16)

On staging as part of `dev.54`.

- **Fixed:** the product page could promise something else than the order. It showed the free text of a Pickup Location, such as "Ready in 5 hours", while the cart and the order showed the day from the pickup hours. Where the hours give a collection day, the product page now shows that day. On a page that a page cache may store it says that the day is shown in the cart. Locations without a preparation time keep their text. See [one promise](docs/m3-m8/L6-PICKUP-SCHEDULE.md#one-promise-also-on-the-product-page) and decision 60.
- **Database:** no change.

## 1.0.0-m3.0-dev.50, 26 December 2026 (development, database 16)

On the new staging shop from 26 December 2026, about 23:30 UTC, to 27 December 2026.

- **Changed:** the Delivery Report reads at a glance. It opens with one plain sentence on how the period went. Four cards answer how many orders, how many late, how many failed and what delivery brought in, each with the figure of the period before. **Worth a look** lists what someone can still do, with a link to each order. Every figure and how it is counted is below, closed until you open it, with currencies side by side. The figures, the rights and the downloaded files are the same.
- **Database:** no change.

## 1.0.0-m3.0-dev.49, 26 December 2026 (development, database 16)

On staging as part of `dev.50`. The number `dev.48` was never used.

- **Fixed:** after a refund, the box **Delivery information** on a WooCommerce order still showed the full delivery charge and nothing else. It now shows the refund and what is left, for each delivery and for the order. Other refunds are shown for the whole order.
- **Fixed:** the same box showed the estimate text of the Delivery Option, such as "Monday to Saturday", beside a promised date. It now shows what the customer reads on the order: the promised date or the collection day, and the estimate only when there is none.

## 1.0.0-m3.0-dev.47, 26 December 2026 (development, database 16)

On the new staging shop on 26 December 2026, from about 22:25 to 23:30 UTC.

- **Added:** the setup check and `wp cetech-de doctor` name the regions where checkout would refuse a delivery. WooCommerce uses the first shipping zone that fits an address, so on a shop with several zones the Delivery method can be in a zone that no customer reaches. It is an error when no region of the shop's country is covered, and a warning when some aren't.
- **Documentation:** the steps for a [first install](docs/operations/OPERATIONS_GUIDE.md#first-install-on-a-shop-that-already-sells) on a shop with several shipping zones, and a safer way back.

## 1.0.0-m3.0-dev.46, 26 December 2026 (development, database 16)

On the new staging shop since 26 December 2026, as part of `dev.47`.

- **Changed:** marking a delivery **Dispatched** stores that moment as its dispatch date, on every screen, on the rider's page and through the API. Customers see the date on their order. A date staff typed before stays, and a time sent through the API wins. When goods that left are prepared again, the date is cleared, so the next dispatch gets its own. The owner decided this on 26 December. Deliveries dispatched before this version keep an empty date.

## 1.0.0-m3.0-dev.45, 26 December 2026 (development, database 16)

On the new staging shop since 26 December 2026, as part of `dev.47`.

- **Changed:** when an order is deleted for good, its shipments with their items, history and promised dates, its returns and its collection days are deleted with it. Before, they stayed on Delivery Work and Shipments as open work for "Customer unavailable". The order also leaves the lists behind Needs Attention. **There is no undo except a backup.**
- The trash changes nothing. While a rider holds cash for the order that was not handed in, its records stay, without the customer's details. The audit log and the events for other systems stay ([what goes and what stays](docs/operations/SECURITY_AND_PRIVACY.md#erase-export-and-keep-times)).
- Orders deleted before this version keep their old records, and so do orders that are deleted directly in the database.

## 1.0.0-m3.0-dev.44, 26 December 2026 (development, database 16)

On the new staging shop since 26 December 2026, as part of `dev.47`.

- **Added:** a shop can [follow the closed and open days of its company in ERPNext](docs/operations/COMPANY_DAYS.md). They are read once an hour, win over the shop's own holidays, and are shown on the Holidays page. When ERPNext can't be reached, the last days stay and customers go on ordering. New switch `enable_company_days`, off; the Activate button leaves it off. A shop without ERPNext changes in nothing.
- **Database:** no change.

## 1.0.0-m3.0-dev.43, 26 December 2026 (development, database 16)

On staging since 26 December 2026, about 20:45 UTC. Found while rehearsing a [first install](docs/operations/OPERATIONS_GUIDE.md#first-install-on-a-shop-that-already-sells) on a throwaway shop.

- **Fixed:** without a location pack, a shopper who had only a country was offered the options of every Delivery Area in it. With one price for a region and one for "the country except that region", the product page showed the wrong option, and checkout then refused the order. The page now asks for the region when an area needs it. Areas for a whole country still ask for nothing more.
- **Fixed:** after a partial refund, or when staff edited the order, the staff page of a delivery still showed the first quantities. It now shows what the order has now, with the earlier number beside it, and names goods that are on none of the order's shipments. The shipment itself is not changed.
- **Added:** Needs Attention's setup check and `wp cetech-de doctor` report an error when the delivery method is in no WooCommerce shipping zone. Every order is refused then, and nothing said so.
- **Database:** no change.

## 1.0.0-m3.0-dev.42, 26 December 2026 (development, database 16)

On staging since 26 December 2026, as part of `dev.43`. The number `dev.41` was never used.

- **Added:** the delivery API accepts `occurred_at` with the status `dispatched` and stores it as `dispatched_at`, as it already did with `delivered`. Asked for after the Commerce Bridge's first trial on staging. Marking a delivery dispatched without a time still leaves the date empty. See the [API guide](docs/api/README.md#writes).
- **Fixed:** saving tracking details on the shipment screen no longer resets the time of day of a dispatch date that was not changed.
- **Database:** no change.

## 1.0.0-m3.0-dev.40, 26 December 2026 (development, database 16)

On staging since 26 December 2026, as part of `dev.43`.

- **Fixed:** "Find" on Delivery Work did not find a cash on delivery order that nobody had started, although the order stood in the list. It now finds orders with and without a shipment.
- **Added:** "Find" also takes `#54492`, `Order 54492`, the customer's name and the phone number, with or without the country code. When an order exists but has no delivery or pickup, the page says so and links to it.
- **Changed:** each line on Delivery Work starts with the order number. The delivery's own number, such as `54492-D1`, stands below it.
- **Database:** no change.

## 1.0.0-m3.0-dev.39, 26 December 2026 (development, database 16)

On staging since 26 December 2026, as part of `dev.43`.

- **Added:** on the [Holidays](docs/operations/HOLIDAYS.md) page, a holiday can be different in some Delivery Areas, in both directions. The other areas follow the shop. It needs no other system.
- **Fixed:** the product page takes the promised date of the place the customer asks for, like the price does. A typed town that was not picked from the list, and every product with variations, could show the date without the area's own rules.

## 1.0.0-m3.0-dev.38, 26 December 2026 (development, database 16)

On staging since 26 December 2026, about 18:30 UTC.

- **Fixed:** "Add to cart" pressed while the delivery options were still loading was refused, and the page came back without the chosen place. The button now waits for the options and then goes on. It works with themes that add to the cart in their own way. With several new options it shows them first. After 15 seconds, or when the options can't be loaded, it goes on without waiting and the server decides.
- **Database:** no change.

## 1.0.0-m3.0-dev.37, 26 December 2026 (development, database 16)

On staging since 26 December 2026, about 18:30 UTC, as part of `dev.38`.

- **Added:** delivery fees and limits are converted once beside seven more currency plugins: WPML's multicurrency (WCML), CURCY, YayCurrency, Currency Switcher by WP Wham, WPC Multi Currency, Price Based on Country and WooPayments. Tried with their free versions; WooPayments with a simulated account ([what was tried](docs/architecture/INTEGRATIONS.md)).
- **Added:** a connection for Aelia Currency Switcher, a paid plugin. It follows its published instructions and was tried with a stand-in only.
- **Fixed:** rounding rules of a currency plugin, such as prices that end in .99, no longer change a delivery fee.
- **Fixed:** with a currency plugin that is not known, a second conversion could still make a fee lower. The shopper now always gets the fee of the Delivery Charge, or no delivery when no charge fits the currency. A price that another plugin made free stays free. A discount on delivery by another plugin is lost there, because nothing tells it from a conversion.
- **Changed:** a class for the filter `cetech_de_currency_switcher` needs two more methods, `converted_shipping_cost()` and `connect()`.
- **Unchanged:** shops without a currency plugin, and WOOCS/FOX.

## 1.0.0-m3.0-dev.36, 26 December 2026 (development, database 16)

On staging since 26 December 2026, about 18:30 UTC, as part of `dev.38`.

- **Fixed:** the hour, the weekday and holidays no longer stop an order. A product offered only with a same-day option could not be ordered after the "Order before" time or on a day without delivery. When no other Delivery Option is left, the option now stays and arrives on the next delivery day ([decision 53](docs/knowledge/TECHNICAL_DECISIONS.md)).
- **Changed:** an option already in the cart keeps its price when its time passes. The customer is shown the new day once and confirms it. Before, the order was refused until they chose another option.
- **Fixed:** a promised date never names today once the "Order before" time of the Delivery Charge has passed, also when the date rule has no cut-off. An option without promised dates says "Next delivery day after Fri 8 Jan".

## 1.0.0-m3.0-dev.35, 26 December 2026 (development, database 16)

On staging since 26 December 2026, about 17:45 UTC.

- **Added:** `GET /delivery-setup` answers for a country or place: what the default setup offers there, and the countries of each Delivery Area. Both routes say in words what is missing and link to the page where staff put it right. The calling system can add its own address, and staff then see a button back to it ([how to use it](docs/api/README.md#before-a-product-is-published)).
- **Added:** a shipment in the API names the steps that can follow (`next_steps`).
- **Database:** no change.

## 1.0.0-m3.0-dev.34, 26 December 2026 (development, database 16)

On staging since 26 December 2026, about 17:45 UTC, as part of `dev.35`. The number `dev.33` was never used.

- **Added:** **Delivery Work**, the first page of the menu while shipment records are on. It lists every order that still needs something from the shop, problems first, and each line opens the next step. The same work is on the dashboard, on each WooCommerce order and on the Overview ([how it works](docs/training/11-STAGE-14-SHIPMENTS.md#delivery-work-step-by-step)).
- **Changed:** the page of a delivery or pickup leads through its steps. It says where the order is, what to do, who has the goods and what comes next, has one filled button, and offers the next order. An earlier step can be looked at without changing anything, or done again. The rest of the page is folded under "More about this order".
- **Changed:** checking a Cash on Delivery order creates its shipment and opens packing in one press.
- **Added:** staff record that a delivery is packed before it can be recorded as gone. It is a note in the history: no new status, nothing for the customer.
- **Changed:** Today's Deliveries, Needs Attention, Riders and Returns open the right step and lead back to the same list. Returns show their steps too.
- **Added:** when two people work on one order, the second is told what changed and gets their typed text back.
- **Added:** the full pages that the Setup Guide opens lead back to it. Its finished steps can be opened again.
- **Database:** no change. No change to checkout, prices, payments or permissions.

## 1.0.0-m3.0-dev.32, 26 December 2026 (development, database 16)

On staging since 26 December 2026, about 16:30 UTC.

- **Added:** a shipment in the API says `collect_by`, the last day the store keeps a ready pickup.
- **Added:** two API routes for a system that publishes products: `GET /delivery-setup` (the shop's default delivery setup) and `GET /products/{id}/delivery` (whether a product can be sold with delivery or pickup, its choices and, for a place, their prices). They only read, need a staff account and exist only while the API switch is on ([how to use them](docs/api/README.md#before-a-product-is-published)).
- **Changed:** those prices are in the currency the cart uses beside a currency switcher (dev.30).
- **Database:** no change.

## 1.0.0-m3.0-dev.31, 25 December 2026 (development, database 16)

On staging since 26 December 2026, as part of `dev.32`.

- **Added:** a list of holidays for the whole shop, in the setup guide and under Delivery Engine → Holidays. Staff say for each day whether deliveries are available, and can close pickup too. Ghana's public holidays can be filled in with one button and are then checked by staff. An empty list changes nothing ([how it works](docs/operations/HOLIDAYS.md)). Asked for by the owner on 25 December.
- **Added:** a third way to count lead time in a date rule, "Every day, delivered on a working day". The cut-off then counts on every day, so a next-day order from Friday evening to Sunday before 5:00 pm arrives on Monday. Existing rules keep the way they have.
- **Added:** "Count from the payment", a tick per Delivery Option under Delivery promises. When the payment is confirmed after the cut-off, the order gets the later date and the customer is told by an order note and its email. Off for every option to begin with ([how it works](docs/operations/OPERATIONS_GUIDE.md#dates-that-count-from-the-payment)).
- **Database:** no change.

## 1.0.0-m3.0-dev.30, 25 December 2026 (development, database 16)

On staging since 26 December 2026, as part of `dev.32`.

- **Fixed:** with a currency switcher that converts shipping prices itself (WOOCS/FOX), the cart showed the delivery fee converted twice, and the order was then refused. The fee is now converted once, everywhere.
- **Fixed:** shoppers who pay in a currency without a Delivery Charge of its own could not choose delivery. The charge is now converted at the shop's rate. A charge in the shopper's own currency still wins.
- **Changed:** "Free delivery from", "Minimum order" and the other amounts of a charge are compared in the currency the shopper sees. A converted limit is rounded up, so nobody passes below it.
- **Added:** when the currency changes during checkout, the order stops once and names both currencies.
- **Fixed:** opening and saving a Delivery Charge could turn 50 of one currency into 50 of another. A charge keeps its currency. A new one can choose it when the shop has a known switcher.
- **Fixed:** staff pages, the rider page, delivery emails and agreed fees print an amount in the currency of its order.
- **Added:** System Status warns about a switcher that the plugin does not know. The filter `cetech_de_currency_switcher` connects another one.
- **Added:** prices by weight or size (dev.26) are converted with the fee, once. The weights and lengths themselves do not change.
- **Unchanged:** shops without a currency switcher.

## 1.0.0-m3.0-dev.28, 25 December 2026 (development, database 16)

On staging since 26 December 2026, as part of `dev.32`.

- **Added:** Delivery Report, a staff page for a chosen period: orders, late deliveries, failed deliveries and delivery income. Each figure stands beside the words that say how it is counted, and what is not recorded is shown as not known, never as 0. Two spreadsheet files can be downloaded: the figures, and one row for each order to check them with. It comes with shipment records and has no switch of its own. Delivery income needs WooCommerce's right to see reports.
- **Database:** no change.

## 1.0.0-m3.0-dev.27, 25 December 2026 (development, database 16)

On staging since 26 December 2026, as part of `dev.32`.

- **Added:** an email to staff when checkout refuses customers, so that somebody hears of it who is not in WordPress. An administrator enters up to five addresses under Settings, Advanced settings, Refused checkouts, and can send a test. At most one email an hour about the same problem, and one a day while checkout is paused. It names the problem, what to do and the last reference, and holds no customer details. The switch "Email staff when checkout refuses customers" is off, and the Activate button leaves it off ([how it works](docs/operations/OPERATIONS_GUIDE.md#emails-about-refused-checkouts)). Asked for by the owner on 25 December.
- **Fixed:** when one setting on the Settings page could not be saved, such as a contact number with letters, the page still said only "Delivery settings saved". It now names what was not saved.
- **Database:** no change.

## 1.0.0-m3.0-dev.26, 25 December 2026 (development, database 16)

On staging since 26 December 2026, as part of `dev.32`.

- **Added:** prices by weight or size on a Delivery Charge: "from 20 kg, 150". Blank by default, so no price changes until staff fill in a row. The customer sees the price on the product page, in the cart and on both checkouts. How it adds up is in the [admin guide](docs/training/02-COMPLETE-ADMIN-GUIDE.md).
- **Added:** System Status and `wp cetech-de doctor` report products without a weight or size once a charge uses one. They pay the normal fee.
- **Added:** `wp cetech-de simulate price --product=<id>` weighs the product.
- **Fixed:** the configuration export left out the price rules of every Delivery Charge, such as free delivery from an amount. A new shop set up from such a file had the plain prices. Export again with this version; older files stay incomplete.
- **Database:** no change. The rows are stored with the other price rules.

## 1.0.0-m3.0-dev.24, 25 December 2026 (development, database 16)

On staging since 26 December 2026, as part of `dev.32`.

- **Added:** an administrator edits the list of reasons for a return and the list of ways goods come back, on the Returns page. Entries can be renamed, taken out of use, or added. A new entry works like one of the plugin's own, which decides who pays and which rules apply. Asked for by the owner on 25 December.
- **Added:** a way back can have the shop's own sentence for the customer, shown while the shop waits for the goods.
- **Added:** WPML can translate that sentence and the texts typed in the returns policy. A shop with WPML lists its texts again once after the update.
- **Fixed:** a return whose reason or way back is unknown can still be opened. Before, it stopped the page.
- **Database:** no change. The lists are one new setting, and a clean start keeps it.

## 1.0.0-m3.0-dev.29, 25 December 2026 (development, database 16)

On staging since 26 December 2026, as part of `dev.32`.

- **Fixed:** a plugin that replaces a country's regions with a list of cities at the checkout made this plugin refuse every delivery order, because "GHACCRA" was compared with the region "AA". Such an entry is now read as its region and town, wherever an address is compared or priced: both checkouts, areas and charges, and orders. An address that is really somewhere else is still refused.
- **Added:** "Cities at the checkout" under Location Packs, shown only while another plugin replaced the regions. It lists each city with its region and town. Larger towns of Ghana are suggested; a name that two regions share waits for staff ([how to use it](docs/training/14-LOCATION-PACKS-AND-GEOGRAPHY.md#match-cities-at-the-checkout)).
- **Fixed:** loading a location pack, setting up areas and the product page use WooCommerce's own regions, also while another plugin replaced them.
- **Fixed:** a space typed in the town field chose the first suggestion on the list, so "Medina Estates" or "Cape Coast" could become another town.
- **Database:** no change. One new setting, `cetech_de_checkout_region_map`.

## 1.0.0-m3.0-dev.23, 25 December 2026 (development, database 16)

On staging since 26 December 2026, as part of `dev.32`.

- **Added:** customers can send their order confirmation to the shop on WhatsApp. An optional text field at checkout, and after the order a ready-written message with the button "Send Order Confirmation to Fulfilment via WhatsApp", on the order-received page and in the customer's account. Staff set the number and can change every text. It is a normal WhatsApp link, so it needs no WhatsApp Business account. Behind the switch "Order confirmation by WhatsApp", which is off ([guide, and the same button for other shops](docs/operations/WHATSAPP_ORDER_CONFIRMATION.md)). Asked for by the owner on 25 December.
- **Privacy:** the text from the checkout is part of the order's customer note, and is exported and erased with the delivery details.
- **Database:** no change since `dev.20`. One option and one order field.

## 1.0.0-m3.0-dev.22, 25 December 2026 (development, database 16)

On staging since 26 December 2026, as part of `dev.32`.

- **Added:** "Only the same day", a tick on a Delivery Charge. The option is hidden when it cannot arrive on the day of the order, so "Same day" is no longer sold on a Sunday or a holiday with the date of the next delivery day. Off by default. It works only while promised dates are on.
- **Added:** when the promised date moves while a customer is at the checkout, for example just after the cut-off, the order stops once and names the old and the new date. Placing it again confirms the new date. A price and a date that both change are shown together. Paying for an older order is not stopped.
- **Database:** no change.

## 1.0.0-m3.0-dev.21, 25 December 2026 (development, database 16)

On staging since 26 December 2026, as part of `dev.32`.

- **Added:** short messages with products, such as "Pre-order – Ready in 2 to 3 weeks" or "Good news", on product pages, in lists, in the cart and checkout, and on orders and their emails. Staff write them under Delivery Engine → Product Messages, with a start and end, and choose the products by availability type, stock and category or one by one. An order keeps the words its customer was told. Behind the switch "Messages with products", which is off ([how to use it](docs/operations/PRODUCT_MESSAGES.md)). Asked for by the owner on 25 December. Not tried with WoodMart.
- **Database:** no change since `dev.20`.

## 1.0.0-m3.0-dev.20, 25 December 2026 (development, database 16)

On staging since 26 December 2026, as part of `dev.32`.

- **Added:** staff record goods that come back after a delivery or pickup, and parcels that come back because a delivery failed or was refused: which products and how many, why, how they come back, who pays for the way back, whether they arrived and in what state, and how it ended. A new page **Returns** lists them, and each shipment shows its own. Never more can come back than was sent.
- **Added:** the customer sees where a return stands, in My Account with the order and on the delivery status page.
- **Added:** the shop writes its own returns policy on the same page: a number of days, who pays for the way back, goods that can't come back and free text. It starts empty, and then customers read nothing about it. An order keeps the policy it was placed under.
- All of this is behind the switch "Returns", which is off ([how to use it](docs/training/11-STAGE-14-SHIPMENTS.md#returns)). Asked for by the owner on 25 December.
- **Not changed:** refunds. Staff make them in WooCommerce and choose that refund on the return. A return changes no order status, total, payment, stock or shipment.
- **Privacy:** erasing, exporting and the time to keep delivery details cover returns too. An order is not cleaned by age while goods are still coming back.
- **Database:** version 16 adds two tables, for returns and their items. No existing table changes, and no permission is added.

## 1.0.0-m3.0-dev.19, 25 December 2026 (development, database 15)

On staging since 26 December 2026, as part of `dev.32`.

- **Fixed:** with a payment plugin such as Paystack active, the block checkout refused every order with "Your delivery choices need to be checked again", also when the customer paid in cash. The Classic checkout was not affected. The plugin now accepts other plugins on WooCommerce's payment hook, as long as its own check runs first and WooCommerce's handler is there.
- **Tests:** the browser orders place one order while a stand-in payment plugin is active.
- **Database:** no change.

## 1.0.0-m3.0-dev.18, 25 December 2026 (development, database 15)

On staging since 26 December 2026, as part of `dev.32`.

- **Added:** staff print a label to stick on a parcel, for deliveries, bus station parcels and store pickups. It shows the shop, the delivery option, the customer's name, address and phone number, what is still to be paid, the order number and a QR code that opens the shipment for signed-in staff. Four labels on an A4 sheet, or one on a 100 × 150 mm label printer. Buttons are on Today's Deliveries, on a rider's page and on each shipment. Behind the switch "Printed parcel labels", which is off ([how to use it](docs/training/11-STAGE-14-SHIPMENTS.md#parcel-labels)). Asked for by the owner on 25 December.
- **Database:** no change. Nothing is stored about labels.

## 1.0.0-m3.0-dev.17, 25 December 2026 (development, database 15)

On staging since 25 December 2026, about 18:30 UTC.

- **Added:** the plugin's own texts in French, for customers and staff. They show when the site, or the reader's own language, is French. The translation is machine-made: a French speaker should read what customers see before a shop uses it.
- **Added:** with WPML, shoppers see in their language what staff type: names and descriptions of Delivery Options, names, instructions and ready times of pickup locations, and "Estimated delivery" texts. They are translated in WPML's String Translation ([how](docs/operations/OPERATIONS_GUIDE.md#translate-what-staff-typed-wpml)). A translated product uses the delivery settings of its original. Tried with a stand-in for WPML's hooks, not with WPML itself. A shop without WPML does not change.
- **Fixed:** some texts could not be translated at all, because they were fixed in English. They are parts of the product page's delivery choice, and on staff pages the names of the settings, their explanations and several notices. In English, a few labels read slightly differently.
- **Fixed:** the notices "requires WooCommerce" and "is active" were translated before WordPress had loaded any translation. In a translated shop that filled the debug log.
- **Database:** no change.

## 1.0.0-m3.0-dev.16, 25 December 2026 (development, database 15)

Reached staging with `dev.17`.

- **Added:** a block, "Delivery status", for the page where customers follow a delivery. It does the same as the shortcode `[cetech_de_delivery_status]` and is offered in the editor while that page is switched on.
- **Fixed:** a product with sizes could not be bought with WooCommerce's "Add to Cart + Options" block, because no delivery choice appeared. With the Delivery selector block placed outside that form, no product could be bought. Both work now.
- **Changed:** in product lists, a product that needs a delivery choice has the button "Select options", which opens the product. Before, "Add to cart" there was always refused. This applies once shop-wide delivery settings are saved. A shop that sets up products one by one keeps the old button. This holds for classic themes too.

## 1.0.0-m3.0-dev.15, 25 December 2026 (development, database 15)

Reached staging with `dev.17`.

- **Added:** an administrator can have all Delivery Engine data deleted together with the plugin. It is confirmed at the bottom of Settings by typing `DELETE ALL DATA`, ends by itself after 24 hours, can be cancelled, and is off by default. WooCommerce orders and the delivery details saved on them always stay ([what goes and what stays](docs/operations/OPERATIONS_GUIDE.md#delete-the-plugin-and-its-data)). The older checkbox for temporary data and permissions keeps its meaning.
- **Added:** beside that choice, before and after it is confirmed, a warning to update by uploading the new version over the old one. Deleting the old version first would delete the data.
- **Added:** the Overview page links to Logistics Profiles and to Suppliers & Origins. Both pages worked, but nothing led to them.
- **Fixed:** a promised date counted in business days was refused when the earliest and the latest start fell on different dates. It is now worked out, and still refused when the calendar can't prove the order of the dates ([#226](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/226)).
- **Fixed:** "Manage product rules" on Logistics Profiles led to a page that no longer exists. It opens Product Exceptions.
- **Fixed:** the checkbox for temporary data at uninstall also removes the counted Needs Attention list, which stayed behind.
- **Changed:** "Delivery price review" is shown in Settings only where it can be turned on. Before, it named setup steps that could not turn it on. Two texts on Delivery Charges no longer name "advanced pricing rules" that do not exist.
- **Removed:** the rest of the old "Use my checkout address" button on the Classic checkout, which was no longer shown. A page that is still open in a browser and sends it is ignored. The Checkout block keeps its own button.
- **Database:** no change.

## 1.0.0-m3.0-dev.14, 25 December 2026 (development, database 15)

On staging on 25 December 2026, from 15:37 UTC until `dev.17`.

- **Added:** a phone page for riders, opened by a private link that ends by itself and that staff can stop. A rider sees only their own deliveries, calls the customer, and records delivered, not delivered and the cash collected. Staff give out deliveries and mark cash as received on the new Riders page. Orders and payments are not changed. Behind the switch "Riders and their phone page", which is off ([how to use it](docs/training/11-STAGE-14-SHIPMENTS.md#riders)).
- **Added:** the keep time for delivery details can be 5 years and 3 months. The setting still starts at "Keep them".
- **Database:** version 15 adds two tables, for riders and their deliveries. No existing table changes.

## 1.0.0-m3.0-dev.13, 25 December 2026 (development, database 14)

On staging on 25 December, from 07:27 to 15:37 UTC. No staff test is recorded.

- **Added:** Today's Deliveries, a staff page to run a day from: late, today's and undated deliveries by area, with address, call and WhatsApp buttons, items, what is still to be paid, one status change for up to 50 deliveries, and a list to print. It appears when shipment records are on. No database change ([how to use it](docs/training/11-STAGE-14-SHIPMENTS.md#todays-deliveries)).
- **Added:** a shipment's own page shows the delivery address, the phone number with call and WhatsApp buttons, and the customer's note.
- **Changed:** pages that show no delivery are lighter. In a test shop the plugin's own database reads went from 56 to 3 on the home and account pages and from 63 to 3 on the shop page, and it no longer opens 3 or 4 database connections of its own there. Saved switches are untouched: each keeps its own row, they are only read together.
- **Changed:** pages are lighter for shoppers with goods in the cart. In a test shop with one product in the cart, the plugin's own database reads went from 102 to 10 on the shop and cart pages and from 182 to 10 on the checkout page. Prices, messages and orders came out the same with and without the change. Adding to the cart, placing an order and paying still read every setting again.
- **Changed:** the script and styles for the Cart and Checkout blocks load only where those blocks are shown. Before, a shop that uses the blocks sent them with every page.
- **Changed:** a page view no longer writes "Optional integration detection completed" to the log. What was detected is on the System Status page.
- **Changed:** the background queue is checked and repaired from the admin, WP-Cron and WP-CLI, where it also runs, and no longer from shoppers' pages.
- **Fixed:** the form for choosing a delivery option again has its style in the classic mini-cart on every page.
- **Tests:** CI fails when the plugin makes 10 or more database reads, or opens a connection of its own, on the home, account or shop page with an empty cart, or when a page asks for the same delivery setting twice with a product in the cart.
- **Added:** WordPress's erase and export tools cover the delivery details of orders, shipments and saved carts. For orders, WooCommerce's setting "Remove personal data from orders on request" decides ([how it works](docs/operations/SECURITY_AND_PRIVACY.md#erase-export-and-keep-times)).
- **Added:** a setting for how long the delivery details of finished orders are kept. It starts at "Keep them", which removes nothing. No database change.
- **Added:** the delivery option answers for product and cart pages have a request limit per address, like place search. They answer for published products only, except to staff who may see the draft.
- **Changed:** about 300 admin texts are in plain words. The new words are in the [language guide](docs/ADMIN-UI-LANGUAGE-GUIDE.md#words-to-use). Error messages name a field by its label, not by its internal key.
- **Changed:** Settings shows ten basic settings. The rest, with Access, is in a closed "Advanced settings" section, and status information is in a closed section of its own. No setting was removed, and saved values stay as they are.
- **Fixed:** checkboxes without a name for screen readers, most of them in the Access table, have one.
- **Changed:** the product page fills in the country and lists only the countries, regions and towns in the active Delivery Areas. The shopper can start with the town: Delivery, then the town, gives the price. Before, they went through every country, then the region, then the town. A town that is not served says so. No database change.
- **Added:** checkout opens with the country, region and town chosen on the product, on the Classic page and the Checkout block. An address that already has a street stays, and a cart that goes to two places fills in nothing.
- **Tests:** CI places orders in a real browser on a fresh shop, on both checkouts, on a phone and a desktop screen.
- **Fixed:** the setup wizard keeps what was ticked and typed on the page when you create a pickup location, a Delivery Option or a Delivery Charge there. Before, "Create and select" for a pickup location could untick Delivery, and a refused form lost its entries.
- **Fixed:** the wizard refuses Delivery Options that are ticked while Delivery is not, and says why. Before, it dropped them without a word. A type with Store Pickup only no longer needs a delivery estimate.
- **Removed:** the wizard's "Advanced pricing rules" choice for a new Delivery Charge. It saved a charge that was not what it said.
- **Added:** everyday price rules on each Delivery Charge: free delivery from an order amount, if wanted only before a time of day; an order-by time, after which the option is hidden or costs another fee; and a minimum order. All are blank, so nothing changes until staff fill them in ([guide](docs/training/02-COMPLETE-ADMIN-GUIDE.md#page-delivery-charges)).
- **Added:** `wp cetech-de simulate price` takes `--order-amount` and `--at`, to see the price at an exact amount and time.
- **Changed:** the saved price quote, which is switched off, refuses to work while any price rule exists. It does not know them.
- **Added:** a setting "Delivery details for search engines", off by default and not part of the Activate button. The product data that WooCommerce prints then holds the delivery price and days, taken from the shop's own Delivery Options and Charges. A country is named only when every address in it can get the product. Where areas differ, it gives the highest price. A product that can only be collected no longer claims to be delivered. No database change ([limits](docs/knowledge/KNOWN_ISSUES_AND_TECHNICAL_DEBT.md#known-limits)).
- **Added:** delivery fee agreed after the order. For a place without a delivery price the customer can order first; staff send a fee under Delivery Engine, Delivery Fees, and the customer accepts it or collects the goods. The fee is a separate WooCommerce order. The plugin never refunds. Behind the switch "Agree the delivery fee after the order", which is off. While it is on, the product page lists every place of the chosen countries, and a price that appears or goes away during checkout is shown first. No database change. See [the guide](docs/operations/DELIVERY_FEE_AFTER_ORDER.md).
- **Added:** a delivery status page. A customer sees each recorded step of a delivery or pickup without signing in, through the link in the order's emails or with the order number and the email address or phone number on the order. It shows no name, address or price. Off by default, no database change ([how it works](docs/operations/OPERATIONS_GUIDE.md#delivery-status-page)).
- **Added:** WhatsApp messages about six shipment statuses, for customers who ask for them on that page. Off by default and never used: it needs a WhatsApp Business account and approved texts first ([what is needed](docs/operations/WHATSAPP_MESSAGES.md)).
- **Added:** the Setup Guide loads the town list of the shop's country, CETECH's own list for Ghana, in the step for Delivery Areas and Delivery Charges. The step can be passed without it.
- **Changed:** the Setup Guide uses the same plain words as the rest of the admin.
- **Changed:** Location Packs asks for the country by name, and shows the status in words. A chosen file is used instead of the download, and a file that did not arrive gives an error.
- **Added:** Location Packs can install CETECH's own [open place list](https://github.com/WB-DevWorld/cetech-open-places) for Ghana: 16 regions, 261 districts and about 21,000 places. It is the first choice when the shop is in Ghana. Places that Delivery Areas use keep their identity, region and district ([guide](docs/training/14-LOCATION-PACKS-AND-GEOGRAPHY.md)).
- **Added:** staff can add local names to a place. Shoppers find the place by that name, and typed addresses match it. Updates of the list keep the names.
- **Fixed:** a second install or update of a GeoNames pack could make a second, empty copy of a region, such as Greater Accra, and give it the region's WooCommerce code.
- **Fixed:** the tables on Location Packs scroll sideways on a phone.
- **Tests:** CI looks for faults in the PHP code without running it (PHPStan) and refuses new ones. See [the static check](docs/engineering/TESTING_STRATEGY.md#static-check-phpstan).
- **Removed:** eight switches that never did anything: WPML, WCML, WoodMart, WCFM and Vitepos adapters, customer timeline, bulk import and demo data. Bulk Tools, WCFM isolation and the detection of those plugins work as before. Saved rows stay in the database. Settings → Advanced no longer shows the two panels that only said "not available".
- **Removed:** the unused promotion engine: 23 files that nothing called. Prices, checkout and orders are not affected. The two promotion tables, and any rows in them, stay.
- **Removed:** ten unused files around the saved delivery price: economics records, currency conversion, and a lifecycle class that a later one replaced. The saved price itself is unchanged and stays switched off.
- **Fixed:** a delivery price that changed on the checkout screen and then changed back was charged without asking, for example when free delivery ended just before the order was placed. The shopper now sees the change and confirms it.

## 1.0.0-m3.0-dev.12, 25 December 2026 (development, database 14)

Never installed on staging: `dev.13` replaced it.

- **Fixed:** a shopper who chose only a country, region or town on the product could not order: both checkouts refused the full address typed there. Now every delivery item without an address of its own takes the address typed at checkout, if it lies in the place chosen for that item. An address elsewhere, or one the chosen option does not serve, is explained by product name, and can be corrected on the same page.
- **Changed:** the red "add an address" message no longer greets shoppers who have only just opened the checkout, and the button "Use my checkout address" is gone. If the typed address changes the delivery price, the shopper sees the new price and confirms it.
- **Fixed:** an order was refused at the last check when the chosen option had no price for the shopper's own delivery area and checkout charged the price of a wider one, such as all of Ghana. The order now records that price.
- **Fixed:** free delivery was refused at the last check in a shop that charges tax.
- **Fixed:** the block checkout said an item "was removed from your cart" when only its delivery address had changed.
- **Fixed:** an order with a coupon or an extra fee was refused at the last check of the checkout, on both checkout types, with "Your delivery choices need to be checked again". Trying again did not help.

## 1.0.0-m3.0-dev.11, 25 December 2026 (development, database 14)

On staging on 25 December until `dev.13`. Staff did not test it.

- **Changed:** the package leaves out `docs/`, `scripts/`, `hq/` and the project's own records. A shop needs none of them.
- **Fixed:** an order set to Completed before it had a delivery shipment no longer gets one that says "Awaiting fulfilment". It was most visible with cash on delivery. Pickups already worked this way. When the payment itself completes the order, the shipment is still created.
- **Changed:** WooCommerce's own order API and order webhooks give fewer of the plugin's hidden order fields: only what the Commerce Bridge reads. Refunds give none. The stored order keeps everything. See [the list](docs/api/README.md#hidden-order-fields-in-woocommerces-own-answers).
- **Fixed:** after a refused add to cart on the block pages, a product that another plugin added in the same request could take the refused product's delivery choice.
- **Fixed:** a database upgrade from version 3 to 4 that fails half way finishes on the next request. Before, every retry was refused. Shops already stuck there continue by themselves.
- **Fixed:** an upgrade from version 2 to 3 that is interrupted while it copies product rules starts the copy again. Before, the retry kept half-copied rules and reported success.
- **Added:** Needs Attention lists refused checkouts, one row per reason, with how often, when and the last reference. Staff mark a row as checked. No customer details are stored.
- **Changed:** a product refused at add to cart because checkout is paused or cannot be checked is written to the log, like a refused checkout.
- **Added:** a setting "Delivered completes the order", off by default. A paid order in Processing becomes Completed once everything in it was delivered or collected.
- **Added:** Clean Start, a page where an administrator empties the plugin and keeps the installed locations. Orders stay; their delivery details and shipments go into a checked, encrypted backup file that is deleted after 30 days. Behind the switch "Clean start tool", which is off. No database change ([#50](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/50), [guide](docs/operations/CLEAN_START.md)).
- **Added:** the plugin can be translated. `languages/` holds a template with every text, and translations placed there are loaded. No translation is included ([how](docs/engineering/DEVELOPMENT_GUIDE.md#translations)).
- **Fixed:** the block editor texts of the delivery blocks can be translated too.
- **Fixed:** the description of the REST API switch no longer calls the API read-only. It also changes statuses and tracking, and creates shipments for pay-on-delivery orders.

## 1.0.0-m3.0-dev.10, 24 December 2026 (development, database 14)

On staging since 24 December. Not accepted by staff yet.

- **Fixed:** a product marked *Virtual* (a service, a download) is sold without a delivery choice. Shop-wide delivery settings made the product page ask for one, and the last check refused the order ([#303](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/303)).
- **Fixed:** when a product has delivered and virtual variations, choosing the virtual one puts the location fields away. The line that names an earlier delivery choice goes too, also when a variation has no option or the options can't be loaded ([#309](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/309)).

## 1.0.0-m3.0-dev.9, 24 December 2026 (development, database 14)

On staging on 24 December, until `dev.10` replaced it.

- **Fixed:** the three API writes (a status, tracking details, the shipments of a pay-on-delivery order) work. On a real WordPress they answered 404 "No shipment has this id" for every shipment, in all versions since [#247](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/247) ([#299](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/299)).

## 1.0.0-m3.0-dev.8, 24 December 2026 (development, database 14)

Built, tried on a throwaway shop and replaced by `dev.9` before any install, because its API writes do not work.

- **Fixed:** an older unpaid order is paid at the delivery price saved on it ([#284](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/284)).
- **Removed:** an unused field from the Location Packs form handler ([#293](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/293)).
- **Added:** API clients can set a shipment's carrier, tracking number and link ([#292](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/292)), and give the real time of a delivery that is reported late ([#295](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/295)). Both are behind the API switch.
- **Fixed:** `delivered_at` is stored when a shipment becomes delivered; it was always empty ([#295](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/295)).

## 1.0.0-m3.0-dev.7, 24 December 2026 (development, database 14)

On staging on 24 December, until `dev.9` replaced it.

- **Added:** the customer confirms a changed delivery price ([#278](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/278)). Bulk commands name a person and ask first ([#276](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/276)).
- **Changed:** screens fit phones ([#277](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/277)). A product without a usable delivery option is refused at add to cart ([#280](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/280), [#282](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/282)).
- **Fixed:** error page for products with options ([#272](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/272)), promised date not saved on the order, address and town faults ([#281](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/281)), location search blocked behind busy addresses ([#280](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/280)).

## 1.0.0-m3.0-dev.2 to dev.6, November and December 2026 (development, database 12 to 14)

- **Added:** promised dates and their rules, emergency pause, shortcodes and blocks, REST API, webhooks (database 13), pickup hours and capacity (database 14), new shipment and pickup statuses, customer status emails, commands, undo for imports.
- **Fixed:** MySQL 8 and MariaDB 11.8, cash on delivery with other payment methods, personal data in cached pages.
- **Do not use dev.4 or dev.5.** They refuse delivery orders ([#266](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/266), [#270](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/270)).

## 1.0.0-m2.6 to m2.8 (M2 line, database 6)

Fixes only: catalogue download, estimate texts, rate deletion guard, import undo. Built or prepared, never tagged. m2.6 ran on staging.

## 1.0.0-m2.5, 3 November 2026 (tag, prerelease, database 6)

- **Fixed:** admin pages took 11 to 17 seconds with a large catalogue ([#192](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/192)).

## 1.0.0-m2.4, 30 October 2026 (tag, prerelease, database 6)

The first version accepted by the owner and management.

- **Added:** delivery or pickup first on the product page, one short line with "Change", pickup for goods from any source that have a pickup location, one charge per shipment when goods come from different places, catalogue import and export.

## 1.0.0-rc.12, 20 September 2026 (tag, prerelease, database 6)

- **Added:** Delivery Areas from real countries, regions and towns, and Location Packs.

## 1.0.0-rc.11, 16 September 2026 (tag, database 5)

- **Added:** delivery prices on the product page.

## 1.0.0-rc.10, 16 September 2026 (tag, database 5)

- The common starting point for the team, after recovery of unpublished work.

## 1.0.0-rc.9, 1 September 2026 (tag, database 5)

- **Added:** cart and checkout blocks.

## Earlier tags

rc.6 (20 August, database 4), rc.5 (19 August, database 4, shipments), rc.4 (14 August, database 3), rc.2 (12 August, database 3, rules that inherit). rc.7 and rc.8 are named in records but have no tag in this repository.
