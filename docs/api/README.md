# Delivery Engine REST API, `cetech-de/v1`

The contract is `cetech-de-v1.openapi.json` (OpenAPI 3.1) in this folder. A unit test (`tests/Unit/Api/OpenApiDocumentTest.php`) fails when the document, the registered routes, the route schemas or real payloads disagree. This page lists the points a reader must design for.

Events and webhooks are described in [EVENTS.md](EVENTS.md).

The central delivery service for all shops, Delivery HQ, has its own contract and is not part of the plugin package: [hq/README.md](../../hq/README.md).

The API reads delivery records and makes three kinds of shipment change, and takes the [fees of products](#fees-per-product-and-country). It exists only while the Delivery Engine REST API switch (`enable_rest_api`) is on. The switch ships off. Stability is **experimental** until the product owner classifies it (DE-API-011).

## Routes

| Route | Access |
|---|---|
| `GET /wp-json/cetech-de/v1/orders/{id}/delivery` | Staff: `read_private_shop_orders`, `edit_shop_orders` or `manage_shipments` |
| `GET /wp-json/cetech-de/v1/shipments` | Staff |
| `GET /wp-json/cetech-de/v1/shipments/{id}` | Staff |
| `POST /wp-json/cetech-de/v1/shipments/{id}/status` | Staff with `update_shipment_status` |
| `POST /wp-json/cetech-de/v1/shipments/{id}/tracking` | Staff with `manage_shipments` |
| `POST /wp-json/cetech-de/v1/orders/{id}/shipments` | Staff with `manage_shipments` |
| `GET /wp-json/cetech-de/v1/delivery-options` | Public, rate-limited |
| `GET /wp-json/cetech-de/v1/delivery-setup` | Staff |
| `GET /wp-json/cetech-de/v1/products/{id}/delivery` | Staff |
| `POST /wp-json/cetech-de/v1/product-fees` | Staff with `manage_woocommerce` |
| `GET /wp-json/cetech-de/v1/product-fees/read?sku=…` | Staff with `manage_woocommerce` |

The same order delivery block is also added to WooCommerce's own order response (`/wp-json/wc/v3/orders`) as `cetech_delivery`, so a reader with an existing WooCommerce REST key needs no new route.

## Fees per product and country

From `dev.66`, for a Delivery Charge that takes its amounts from each product. One system owns the amounts; nobody types them twice.

```json
POST /product-fees
{ "currency": "GHS", "dry_run": true, "products": [
  { "sku": "EXAMPLE-1", "countries": {
    "US": { "delivery": "500.00", "further_piece": "120.00", "import_duty": "310.55", "customs_fee": "40.00" },
    "GB": { "delivery": "450.00", "import_duty": "0", "customs_fee": "0" } } } ] }
```

- Amounts are for **one piece**, as texts with at most two decimals. `1,250` is refused, not read as 1.
- **A country that is left out is not sold to.** Zero must be sent as zero. `further_piece` may be left out.
- What you send replaces all countries of that SKU. Sending it again changes nothing, so no `Idempotency-Key` is needed. At most 100 products in one request.
- The answer is 200 with one `state` for each product: `saved`, `unchanged` or `refused`, with a `reason` and the wrong `field`. **Read every state:** a refused product keeps its old amounts while the others are saved.
- A variation without a row for a country takes the row of its product.
- On orders, `shipping_lines[].meta_data` of `wc/v3` has `_cetech_de_part_delivery`, `_cetech_de_part_import_duty` and `_cetech_de_part_customs_fee`, in the order's currency. They add up to the line's total when the order is placed. If another plugin or staff change the line later, the parts stay as they were, so compare the sum before booking.

## Before a product is published

For a system that publishes products, such as the Commerce Bridge. Both routes only read. Choosing or changing a setup is still done by staff in WordPress.

1. **Ask the shop for the market:** `GET /delivery-setup?country=TG`, with `state` and `city` for one place. `ready` is true when a new product without settings of its own gets a delivery or pickup choice. `state` is `ready`, `not_set_up` or `switched_off`. `place` says what happens in that market. Without a country, the answer is about the shop as a whole. It also lists the setups and the active Delivery Areas with their countries.
2. **Create the product as a draft, then ask about it:** `GET /products/{id}/delivery`. Drafts are answered.
3. **Publish when `ready` is true.** Otherwise keep the draft and show staff the `reason` and a button to `fix.url`, with `fix.label` on it.
4. **When staff come back, ask again.** Never take "they came back" as "it is fixed".

| `state` | `ready` | Meaning |
|---|---|---|
| `ready` | yes | Shoppers get at least one delivery or pickup choice |
| `nothing_to_deliver` | yes | A service or download (marked Virtual in WooCommerce) |
| `not_set_up` | no | Neither the shop's default nor the product's own settings give a choice |
| `blocked` | no | There are settings, but nothing a shopper can choose now, so it can't be bought |
| `switched_off` | no | Delivery choices on product pages are off for the whole shop |
| `no_variations` | no | A variable product without variations |

**The market** (`place` in `GET /delivery-setup`, for the shop's default setup):

| `place` | Meaning | `fix` |
|---|---|---|
| `served` | Something is delivered there. For a country alone: to at least a part of it, see `delivery_areas` of each choice | none |
| `pickup_only` | Nothing is delivered there. Customers can only collect | where to add delivery, if you want it |
| `not_served` | Nothing is delivered there, and customers can't collect | `delivery_areas` or `delivery_charges` |
| `incomplete` | It depends on the exact place. Give the region and the town | none |

- **`choices`** are the delivery and pickup choices of the default setup there: name, promise in words, and the areas. No prices.
- **`ready` does not change with the place.** A shop can be ready and still deliver nothing to Togo, so look at both.
- **`fix`** names the task, the WordPress roles that may do it (`who`) and the page (`url`). It is null when nothing is missing.
- **The way back:** add `return_url` (https only) and `return_label`, such as "Togo, French". The page in WordPress then shows a button "Back to Togo, French" until staff use it, hide it, or eight hours pass. The link itself works for seven days, and only this shop can make one. Staff sign in to WordPress with their own account.
- **`setup`**, in the answer about a product, is the key of the setup that the product uses.
- **`revision`** of a setup, in `GET /delivery-setup`, changes when its settings, one of its Delivery Options or its pickup location change. A person's check of a setup holds while it stays the same. New prices and Delivery Areas don't change it. A plugin update may change it once.
- **Pickup** is `store_pickup` in `fulfilment_choice`, everywhere in this API.
- **`delivery_option_id`** stays the same when staff rename or change a Delivery Option. It belongs to one shop: a copy or a rebuilt shop can have other numbers.
- **`settings_from`** says whose settings apply: `shop` (the default), `product`, `variation`, or `older_rules` (product rules made before the setups existed).
- **A variable product** without `variation_id` is ready only when every variation is. `variations_not_ready` names the others. Give a `variation_id` for its choices.
- **Prices need a place:** `?country=GH&state=…&city=Accra&quantity=2`. `place` is then `served`, `pickup_only`, `not_served` or `incomplete` (a town or region is needed).
  - `price.amount` is for the asked quantity in the shop's currency. It is null when the fee is agreed after the order, so never read null as free. `price` itself is null without a place.
  - Prices can depend on weight, order value and time. Show them for information and don't store them: checkout decides.
- **`ready` speaks of the settings, not of one place.** A product can be ready and still not be delivered to a town.
- **`estimate` is a text for people**, not a date.

## Writes

- **Send an `Idempotency-Key` with every write.** Use one new key for each intended change (8 to 128 letters, digits or `. _ : -`), and repeat the request with the same key until it is answered.
  - A repeat of an accepted request gets the first answer again, with `Idempotency-Replayed: true`. Nothing runs twice.
  - The stored answer shows the shipment as it was then. Read the shipment for its state now.
  - Answers are kept for 7 days, per user. Only a hash of the key is stored.
  - The same key with a different request is refused with 422, once the first request was accepted. This also stops a late repeat of a tracking request whose expected values changed because staff typed another number.
  - A refused request changes nothing and does not use up its key. After a 409 for a changed shipment, the same key may carry a corrected request.
  - After a timeout, a 500 `cetech_de_rest_write_failed` or a 409 `cetech_de_rest_request_in_progress`, repeat with the same key.
- **Changing a status** follows the same rules as the shipment screen in WordPress and is recorded in the shipment history under the calling user.
  - Send `expected_status` to be refused with 409 when somebody else changed the shipment first. The answer names the `current_status`.
  - `delayed`, `failed_attempt`, `returned_to_store`, `cancelled` and leaving `delayed` need a `reason`. Corrections stay with staff in WordPress.
  - A pickup goes `awaiting_fulfilment`, `processing`, `ready_for_collection`, `collected`. No step can be skipped. The shop must record pickups (switch `enable_pickup_collection`).
  - `collect_by` in the answer is the last day the store keeps a ready pickup, 7 days after it was made ready or after staff agreed to keep it longer. The customer's email says the same day. It can't be set through the API.
  - `next_steps` of a shipment names the statuses that can follow, with their words and whether a reason is needed. Show only those as buttons, and read the shipment again after each change.
  - `ready_for_collection` and `collected` exist only for `fulfilment_choice` `store_pickup`. The dispatch, transit, attempt, return and `delivered` statuses exist only for deliveries.
  - `occurred_at` is the real time of a dispatch or a delivery, because a request can arrive minutes or days later. It goes with `dispatched` and `delivered` only.
    - With `delivered` it becomes `delivered_at`. Without it, `delivered_at` is the time of the request.
    - With `dispatched` it becomes `dispatched_at`, in place of a date staff typed before. Customers see its date on their order. Without it, a date staff typed stays, and otherwise `dispatched_at` is the time of the request. Versions before `dev.42` refuse `occurred_at` here, and before `dev.46` an unreported time stays empty.
    - It must carry a time zone offset, and is refused with `cetech_de_rest_invalid_occurred_at` when it is in the future (5 minutes of clock difference are allowed) or more than 30 days ago.
    - The shipment history and the event's `timestamp` keep the time the change was recorded.
    - If the shipment already has the status, the request is accepted and the stored time stays as it is.
  - `dispatched_at` is cleared when goods that left go back to `processing`, and set again at the next dispatch.
  - `delivered_at` is null for deliveries recorded before this field was filled. A correction that takes a shipment out of `delivered` clears it.
- **Setting tracking details** covers `carrier`, `tracking_number` and `tracking_url`, with the rules of the shipment screen in WordPress. It is recorded in the shipment history under the calling user and raises `shipment.tracking_updated`.
  - Send only what should change. A field that is left out keeps its value; null or an empty text clears it.
  - Send `expected_carrier`, `expected_tracking_number` or `expected_tracking_url` to be refused with 409 `cetech_de_rest_tracking_conflict` when somebody else changed that detail first. The answer gives the current values. Without them, the last write wins.
  - The link must be a full `http` or `https` address, without a user name or password.
  - **Set the tracking details first, then change the status to `dispatched`.** They are two requests, each with its own key. The customer's status email shows the details stored when the status changes.
  - The public note can't be set through the API. The dispatch date (`dispatched_at`) goes with the status `dispatched`, as `occurred_at`. Store pickups have no tracking details.
- **Accept status codes you don't know.** New ones can be added without a new API version. Show `status_label` and treat the code as "not finished".
- **Creating shipments** is for pay-on-delivery orders only. Prepaid orders get theirs when payment completes.
  - One shipment is created per delivery group, from the delivery record frozen on the order. Existing shipments are returned, never duplicated.
  - An order with a Service Promise is refused with `cetech_de_rest_staff_creation_required`: staff create its shipments in WordPress.
  - An order whose delivery fee is still to be agreed is refused with `cetech_de_rest_delivery_fee_not_agreed`. Try again after the customer has accepted the fee or chosen to collect.
- **What a write never does:** it does not change the WooCommerce order's payment, prices or totals.
  - The order's status changes in one case only: the setting "Delivered completes the order" is on (it ships off). A paid order in Processing then becomes Completed when its last shipment is delivered or collected, whether staff or the API recorded it.
- **Give the integration its own user** with only the capabilities it needs, and a WooCommerce key with read/write permission.

## First test from another system

For the first real requests to a test shop. The answers below are those of a clean WordPress and WooCommerce, where an automatic check sends the same calls.

**Needed first**

1. Package `1.0.0-m3.0-dev.9` or later. In earlier ones every write answers 404.
2. The switches `enable_rest_api` and `enable_shipment_records` on. With the first one off, every route answers 404.
   - `enable_rest_api` is not on the plugin's Settings page. Turn it on with `wp option update cetech_de_enable_rest_api 1`, and off again with `0`. It works at once and changes no data.
   - `wp cetech-de status` shows which switches are on.
3. A WooCommerce key with **read/write** permission. Its user needs `manage_shipments` and `update_shipment_status`. Administrators and shop managers have both unless they were taken away under the plugin's access settings. An existing key of such a user works, and no second key is needed.
4. A test order for **delivery**, not pickup, with a shipment in `awaiting_fulfilment`. A paid order has one. For pay on delivery, call `POST /orders/{id}/shipments` first.
5. The key sent as user name and password (HTTP Basic) over `https`.

**The calls**, each write with its own new `Idempotency-Key`:

| # | Request | Expected |
|---|---|---|
| 1 | `GET /orders/{id}/delivery` | 200, with the shipment's `id` and status |
| 2 | `POST /shipments/{id}/status` `{"status":"dispatched"}` | 409: a step can't be skipped |
| 3 | `POST /shipments/{id}/status` `{"status":"processing","expected_status":"awaiting_fulfilment"}` | 200 |
| 4 | `POST /shipments/{id}/tracking` `{"carrier":"Test courier","tracking_number":"TEST-1","tracking_url":"https://example.com/TEST-1"}` | 200 |
| 5 | Call 4 again with the **same** `Idempotency-Key` | 200 with `Idempotency-Replayed: true` |
| 6 | `POST /shipments/{id}/tracking` `{"tracking_number":"TEST-2","expected_tracking_number":"OTHER"}` | 409 `cetech_de_rest_tracking_conflict` |
| 7 | `POST /shipments/{id}/status` `{"status":"dispatched","expected_status":"processing","occurred_at":"<an hour ago, with offset>"}` | 200 |
| 8 | `POST /shipments/{id}/status` `{"status":"out_for_delivery","expected_status":"dispatched"}` | 200 |
| 9 | `POST /shipments/{id}/status` `{"status":"delivered","expected_status":"out_for_delivery","occurred_at":"<half an hour ago, with offset>"}` | 200 |
| 10 | `GET /shipments/{id}` | 200, `delivered`, `TEST-1`, and `dispatched_at` and `delivered_at` equal to the times sent |

**If it fails**

- **404 `rest_no_route`:** the API switch is off.
- **401 on a read:** the key did not sign in. Try the same key on `/wp-json/wc/v3/orders`. If it works there, either the site address in WordPress's settings has another path than the one you call, or another plugin resolved the user too early: tell us.
- **401 on a write only:** the key is read-only.
- **403:** the key's user lacks the capability.
- Send us the `X-Request-ID` of the answer, never the key.

Customer emails for these statuses go out if that switch is on and the shop can send email. Use a test order with your own address.

## Points to design for

- **`group_ref` changes if the site's salts are rotated.**
  - It is a keyed hash of the order and the internal group, made with the site's authentication salt. It is unique within an order and cannot be linked across orders.
  - It is stable only while those salts are unchanged. Security plugins and incident response rotate them, and then every `group_ref` changes.
  - Key a group on `shipping_line_id` first. Use `group_ref` to join shipments to their group in the same read.
- **Re-read shipments with an overlap.**
  - Poll `GET /shipments?changed_since=…` with the last `updated_at` you saw **minus 2 minutes**, then follow `next_cursor` until it is null.
  - `updated_at` has one-second precision and is set before the write commits. A row that commits late can therefore carry an earlier `updated_at` than rows you have already passed, and the cursor alone would miss it.
  - Repeated rows are harmless: de-duplicate on `id` and `updated_at`.
- **Each order on `/wc/v3/orders` costs 2 extra queries.**
  - Building the block reads the order's shipments: 2 indexed queries per order, so a page of 100 orders adds about 200. Each different Delivery Area in the response adds one more.
  - Ask for `_fields` without `cetech_delivery` when you do not need the block; it is then not built.
- **Public rate limit.**
  - `delivery-options` allows 30 requests per minute per client and answers 429 with `Retry-After` beyond that.
  - The client is the `REMOTE_ADDR` address, and an IPv6 client is counted by its /64. Forwarded headers are not trusted.
  - The budget belongs to the route, whatever the case of the requested path.
- **Errors and correlation.**
  - Every error is `{ code, message, data: { status, request_id } }`. Codes are stable; messages are translated.
  - Every response carries `X-Request-ID`. A safe incoming `X-Request-ID` is kept.
- **WooCommerce REST keys on `cetech-de/v1`.**
  - Accepted only for requests whose REST route starts with `/cetech-de/`, in the `/wp-json/…` path or a `?rest_route=` query.
  - Proven over HTTP on a clean WordPress and WooCommerce, reads and writes, and checked there on every change (`scripts/qualification/rest-woocommerce-key.php`).
  - Proven on staging with its other plugins on 26 December 2026 (`dev.35`): the Commerce Bridge took one delivery from `processing` to `delivered`, tracking details included, and every call was accepted.
  - Not yet tried on the live shop. A plugin that resolves the current user very early defeats it; then the `/wc/v3/orders` block still serves reads.
- **Privacy.** No payload carries supplier, origin or logistics-profile ids, internal costs, rate cards, notes, the customer's delivery address, the matching location or the internal group id. The town name is the one exception, in the order delivery block only (see the next point).
- **Delivery Area and town.**
  - Each delivery group in the order delivery block carries `delivery_area` (`code`, `name`) and `place` (`name`, the town), so a reader can report orders by area and town. Both are null for pickup.
  - The block is served only to staff and authorised API clients: on its own route, and in WooCommerce's order response, which already contains the full address. No public route carries either field.
  - Key on `delivery_area.code`. The area is the one frozen on the order; its code and name are read from the area record, so a rename shows on old orders too, and a deleted area gives null.
  - `place` is the town as the customer chose it, which can be free text. It never holds a street, postcode or recipient.

## Hidden order fields in WooCommerce's own answers

WooCommerce puts every field of an order and its lines in `meta_data`, hidden ones too, and sends the same answer in its order webhooks. This holds whether or not our own API is switched on. The plugin therefore shortens its part of that answer (`WooCommerceOrderPrivateFields`):

| Where | What stays |
| --- | --- |
| Order, `wc/v2` and `wc/v3` | `_cetech_de_delivery_quote_snapshot` (shortened), `_cetech_de_promise_snapshot` (shortened), `_cetech_de_order_delivery_snapshot_version`, `_cetech_de_shipment_creation_state`, `_cetech_de_shipment_creation_error_code`, `_cetech_de_shipment_creation_attempted_at`, `_cetech_de_cod_awaiting_shipment` |
| Order line, `wc/v2` and `wc/v3` | `_cetech_de_delivery_snapshot` (shortened), `_cetech_de_delivery_snapshot_version` |
| Refunds, and `wc/v4` | Nothing of ours |

- **The promised days** stand in `_cetech_de_promise_snapshot`, as JSON text: `{"format":1,"groups":[{"fulfilment_choice":"delivery","from":"2027-01-04","to":"2027-01-04","timezone":"UTC"}]}`, one entry per delivery or pickup. Without a promised day, as for a pickup that staff announce, `groups` is empty or the field is missing. Read it after the payment is confirmed: a late payment can move them to later days.
- **Left out of the records:** the internal group id, rate card, rule and option ids, the price quote, and the recipient's address and phone per line. The place keeps country, region and town. The order's own `shipping` address is WooCommerce's and does not change.
- **`cetech_de_group_id` on shipping lines is left out.** Use the shipping line's `id`, which the delivery block gives as `shipping_line_id`.
- **These fields are a courtesy to the Commerce Bridge, not a contract.** New readers use `cetech_delivery`. A new hidden field is left out until it is added to the list in the class.
- **Sending an order back is safe.** A change to any of these records through `wc/v2` or `wc/v3` is ignored, so the shortened copy can't replace the stored one.
