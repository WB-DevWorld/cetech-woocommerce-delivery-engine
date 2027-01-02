# Product messages

Short messages that customers see with a product, such as "Pre-order – Ready in 2 to 3 weeks". New in `1.0.0-m3.0-dev.21`, asked for by the owner on 25 December 2026 as "product page labels". They are called messages here because "label" already means the [parcel label](../training/11-STAGE-14-SHIPMENTS.md#parcel-labels).

A message only informs. It never changes a price, the stock, the delivery options, the estimated or promised date, or a shipment.

## Switch it on

Tick **Messages with products** in Settings, under Advanced settings (`enable_product_messages`). It is off, and the Activate button leaves it off. It adds no table and needs no upgrade of the database. Until staff write a message, nothing changes for customers.

**Lists need a second switch.** Since `1.0.0-m3.0-dev.61`, messages appear on shop and category pages, with related products, in product rows and in quick views only when **Show in product lists and on other pages** is on too. It is off. See [product lists and other pages](OPERATIONS_GUIDE.md#product-lists-and-other-pages).

## Write a message

**Delivery Engine → Product Messages → Add a message.** It needs the right **Manage product delivery rules**.

| Field | What to know |
| --- | --- |
| About | Pre-order, made to order, comes from abroad, back in stock soon, good news, or something to know |
| Text | Up to 60 characters. Leave it empty for the first four to use the standard words, which the plugin has in English and French |
| Waiting time | "Ready in 2 to 3 weeks" or "Available from 15 January". The first four need one, because a customer who reads "Pre-order" must also read when. A message with a date stops at the start of that day |
| When | On or off, with an optional start and end in the shop's time zone |
| Where | Product page; shop and category pages (needs the second switch above); cart and checkout; order page and order emails |
| Products | Only where you choose it, or every product that fits: availability type, stock and category |

- **Say only what is true.** Nothing checks "Ready in 2 weeks" against the delivery estimate of the product. Read both on the product page after saving.
- A product that is sold in two ways, for example from the store and from abroad, gets a message for one of them only when both types are ticked.
- There can be 50 messages. One product shows at most four, oldest first.

## Choose per product

In the product's **General** tab, and in each variation, **Product messages** has the choices: automatic, automatic and the ticked ones, only the ticked ones, or none. A variation follows its product until it has a choice of its own. When a customer chooses a size, the messages of that size appear.

## Orders

An order keeps the words its customer was told, in their language, and which version of which message they came from. Later changes and deletions do not reach it. Staff see all of them on the order page. Customers see those that have **Order page and order emails** ticked. Orders placed while the switch was off have none.

An error while working out a message never stops a page, a cart or an order. The message is left out, and WooCommerce's log `cetech-delivery-engine` has a warning.

## Page caches

The page is the same for every visitor, so a cache may keep it. The caches of WP Rocket, WP Super Cache, W3 Total Cache and LiteSpeed Cache are emptied when a message is saved or deleted, when the switch changes, and when a message starts or ends.

- An ended message is also hidden in the browser, so a page from an old cache does not show it.
- A start needs WordPress's scheduled tasks to run. With another cache, such as one at a hosting company or Cloudflare, a new message appears when that cache runs out. Empty it by hand after changing messages.
- After changing the stock or category of a product, its page follows the cache's own rules, as the price does.

## Themes

The messages use WooCommerce's usual places. If a product layout, for example one made with WoodMart's builder, shows none, put the shortcode `[cetech_de_product_messages]` into it. A product's messages appear once on its page, however many places the theme has. `[cetech_de_product_messages product_id="123"]` shows those of one product on any page, whatever the second switch says. Inside a product's short description it follows that switch, because lists and quick views print that text too.

**WPML.** What staff type is listed under String Translation. A translated product shows the messages of its original.

## Known limits

- **WoodMart has not been tried**, only Storefront and Twenty Twenty-Five. Check a product page, a list, the quick view and the cart on staging.
- WooCommerce's "All Products" block draws its products in the browser and shows no messages. Other lists do.
- Cart and checkout are one place, because WooCommerce's blocks share the data of both.
- A product with more than 100 variations shows its own messages for all of them on the product page. The cart and the order are exact.
- A list may show a change of availability type up to an hour late if it was made outside this plugin and WooCommerce.
- The French was made by machine.

## What removes them

Switching off hides them, except on orders that already have them. A [clean start](CLEAN_START.md) deletes the messages, the choices on products and what orders kept. Deleting all data at uninstall deletes the messages and the choices on products, and leaves the orders alone.

## How it is built

| Part | Where |
| --- | --- |
| Message, conditions, choice | `src/Domain/ProductMessage` |
| Store, facts, words, orders | `src/Application/ProductMessage` |
| Pages, cart, orders | `src/Presentation/Frontend/ProductMessages` |
| Staff pages | `src/Presentation/Admin/ProductMessages` |
| Page caches | `src/Integrations/ProductMessages` |

All messages are in one option, `cetech_de_product_messages`. A product list needs one database read for them, or two with a condition on availability type, whatever the number of products. `scripts/qualification/page-read-budget.php` checks this in CI. The choice is the product data `_cetech_de_product_message_choice`. An order line keeps `_cetech_de_product_messages`. Why it is built this way is [decision 42](../knowledge/TECHNICAL_DECISIONS.md).

| Requirement | How it is met |
| --- | --- |
| `DE-LABEL-001`, several per product or variation | Up to four, chosen on both levels |
| `DE-LABEL-002`, identity, text, status, schedule | Fixed id, version, text, on or off, start and end |
| `DE-LABEL-003`, global switch, inheritance | The switch; a variation follows its product, a product follows the conditions |
| `DE-LABEL-004`, rules use the real delivery facts | Availability type from the same delivery settings the checkout uses; stock and category from WooCommerce |
| `DE-LABEL-005`, positions | Four places, chosen per message; lists also need the shop's switch |
| `DE-LABEL-006`, structured waiting time | Numbers with days or weeks, or a date, never loose text |
| `DE-LABEL-007`, accessible, translated, fast | Words and not only colour, changes announced to screen readers, French and WPML, read budget in CI |
| `DE-LABEL-008`, never decides anything | Nothing in the plugin reads a message to calculate or choose |
| `DE-LABEL-009`, frozen on the order | Words, id and version on each order line |

The [registry](../product/CAPABILITY-REGISTRY.md) is a frozen baseline and still lists these as missing.
