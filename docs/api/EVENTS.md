# Delivery Engine events and webhooks

The Delivery Engine can tell another system that something was recorded: an order's delivery terms were fixed, a shipment changed, delivery settings changed, or delivery checkout was paused. It sends each event as a signed HTTP request (a webhook).

The contract is `cetech-de-events-v1.asyncapi.json` (AsyncAPI 3.0) in this folder. A unit test (`tests/Unit/Events/AsyncApiDocumentTest.php`) fails when the document and the real events disagree.

Events exist only while the `enable_webhooks` switch is on. The switch ships off. Stability is **experimental**.

## What each event says, and what it does not

An event states only what the Delivery Engine has recorded. Do not read more into it.

| Event | It says | It does not say |
|---|---|---|
| `order.delivery_frozen` | The delivery terms are fixed on the order | That the order is paid |
| `shipment.created` | A shipment record exists. With `fulfilment_choice` `store_pickup` it is a pickup | That anything is packed, ready or sent |
| `shipment.status_changed` | The shipment history holds this new status | Any later status. `processing` is not dispatched, and `dispatched` is not delivered |
| `shipment.tracking_updated` | Tracking details were added or changed | That the shipment moved |
| `shipment.estimate_updated` | The delivery estimate changed | The new estimate |
| `configuration.changed` | Settings of one area changed | Which values changed |
| `checkout.paused`, `checkout.pause_updated`, `checkout.resumed` | Delivery checkout was paused, the pause changed, or it ended | The reason |

- No event means "paid". Only a status of `ready_for_collection` or `collected` says a pickup is ready or collected, and only once staff record it.
- `timestamp` is when the change was recorded. For the real time of a delivery, read `delivered_at` from the REST API.
- New status codes can be added. Accept codes you don't know, and don't treat them as finished.
- `correction: true` on a status event means staff corrected a mistake, so a shipment can move backwards.
- For current values, read the shipment or order through the [REST API](README.md). Events carry no addresses, notes, staff, prices, costs or suppliers.

## A request

```
POST /your/address
content-type: application/json
webhook-id: evt_5dd0fe74b2a8c0d3cf91dd79044341f3
webhook-timestamp: 1797885506
webhook-signature: v1,<base64>

{"id":"evt_5dd0fe74b2a8c0d3cf91dd79044341f3","type":"shipment.status_changed","schema_version":1,"timestamp":"2026-12-21T20:38:25Z","subject":"shipment:41","sequence":77,"data":{"shipment_id":41,"shipment_number":"DE-1001-1","order_id":1001,"group_ref":"…","fulfilment_choice":"delivery","recorded_by":"staff","previous_status":"processing","status":"dispatched","correction":false}}
```

`schema_version` rises only for a breaking change. New event types and new fields can appear without one, so ignore what you do not know.

## Check every request

The signature follows the [Standard Webhooks](https://www.standardwebhooks.com/) scheme, so its libraries work.

1. Take the raw body, before parsing it.
2. Join `webhook-id`, `webhook-timestamp` and the body with full stops: `id.timestamp.body`.
3. Decode the part of your secret after `whsec_` from base64. That is the key.
4. Compute HMAC-SHA256 and encode it as base64. Compare it, in constant time, with each `v1,` value in `webhook-signature`. There are two values for 24 hours after a secret is replaced.
5. Refuse the request if `webhook-timestamp` is more than 5 minutes from your clock.
6. If you have already processed this `webhook-id`, answer 200 and do nothing more.

Steps 5 and 6 together stop a captured request from being used again. `tests/Integration/Events/webhook-receiver.php` is a small working receiver.

## Repeats, order and retries

- **Repeats.** An event can arrive more than once, for example when your answer was lost. The id and body are the same each time.
- **Order.** Events can arrive out of order. Keep the highest `sequence` you applied for each `subject`, and ignore an event at or below it. Sequence numbers have gaps.
- **Answer** with any 2xx status within 10 seconds, then do the slow work. Redirects are not followed and count as a failure.
- **Retries.** After a failure the event is sent again after about 1 minute, 5 minutes, 30 minutes, 2, 5, 10, 14, 20 and 24 hours: ten attempts over about three days. A longer `Retry-After` of up to 24 hours is honoured.
- **Given up.** After the last attempt the delivery is marked `dead`, written to the WooCommerce log, and kept. Staff can queue it again.
- **410 Gone** disables the webhook for good.
- **Delay.** Events are collected about once a minute, when the site's background tasks run.

## For staff

There is no settings page yet. Everything is done with WP-CLI while the switch is on.

| Command | What it does |
|---|---|
| `wp cetech-de webhook add <url> --name=<name> [--events=<types>]` | Adds a webhook and shows its secret once |
| `wp cetech-de webhook list` | Lists webhooks |
| `wp cetech-de webhook pause <id>` / `resume <id>` | Holds events, then sends the held ones |
| `wp cetech-de webhook disable <id>` | Stops a webhook for good |
| `wp cetech-de webhook rotate-secret <id>` | Makes a new secret; the old one works for 24 more hours |
| `wp cetech-de webhook deliveries [--state=<state>]` | Shows recent deliveries |
| `wp cetech-de webhook retry <delivery-id>` | Queues a dead delivery again |
| `wp cetech-de webhook confirm-site <id>` | Allows sending from the site's current address |
| `wp cetech-de webhook run` | Collects and sends now |

- **Addresses** must be public `https://` addresses. Private and local addresses are refused.
- **Copies of the shop.** A webhook sends only from the site address it was added on, so a staging copy does not send to the real receivers. After a real change of address, use `confirm-site`.
- **Secrets** are encrypted with the site's authentication salt. If the salts change, each webhook stops sending until its secret is rotated.

## Limits to know

- **First start.** Events begin when the switch is first turned on. Earlier history is not sent.
- **Switching off** stops recording and sending. When the switch is turned on again, shipment, settings and pause events from the time it was off are sent. `order.delivery_frozen` events from that time are not.
- **`order.delivery_frozen`** is recorded at the end of the checkout request. If the request is cut off or the database fails at that moment, the event is missing. Checkout itself is never affected. Use the REST API to reconcile orders.
- **Not covered yet:** delivery quotes, delivery choices before an order, geography packs, and a stable WordPress action for other plugins.
- **No clean-up yet.** Recorded events and deliveries are kept.
