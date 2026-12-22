# Delivery Engine REST API, `cetech-de/v1`

The contract is `cetech-de-v1.openapi.json` (OpenAPI 3.1) in this folder. A unit test (`tests/Unit/Api/OpenApiDocumentTest.php`) fails when the document, the registered routes, the route schemas or real payloads disagree. This page lists the points a reader must design for.

Events and webhooks are described in [EVENTS.md](EVENTS.md).

The API is read-only and exists only while the Delivery Engine REST API switch (`enable_rest_api`) is on. The switch ships off. Stability is **experimental** until the product owner classifies it (DE-API-011).

## Routes

| Route | Access |
|---|---|
| `GET /wp-json/cetech-de/v1/orders/{id}/delivery` | Staff: `read_private_shop_orders`, `edit_shop_orders` or `manage_shipments` |
| `GET /wp-json/cetech-de/v1/shipments` | Staff |
| `GET /wp-json/cetech-de/v1/shipments/{id}` | Staff |
| `GET /wp-json/cetech-de/v1/delivery-options` | Public, rate-limited |

The same order delivery block is also added to WooCommerce's own order response (`/wp-json/wc/v3/orders`) as `cetech_delivery`, so a reader with an existing WooCommerce REST key needs no new route.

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
  - This is not yet proven on a live site: a plugin that resolves the current user very early defeats it. Until it is, the `/wc/v3/orders` block is the supported path.
- **Privacy.** No payload carries supplier, origin or logistics-profile ids, internal costs, rate cards, notes, the customer's delivery address, the matching location or the internal group id. The town name is the one exception, in the order delivery block only (see the next point).
- **Delivery Area and town.**
  - Each delivery group in the order delivery block carries `delivery_area` (`code`, `name`) and `place` (`name`, the town), so a reader can report orders by area and town. Both are null for pickup.
  - The block is served only to staff and authorised API clients: on its own route, and in WooCommerce's order response, which already contains the full address. No public route carries either field.
  - Key on `delivery_area.code`. The area is the one frozen on the order; its code and name are read from the area record, so a rename shows on old orders too, and a deleted area gives null.
  - `place` is the town as the customer chose it, which can be free text. It never holds a street, postcode or recipient.
