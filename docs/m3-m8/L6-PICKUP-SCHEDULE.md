# L6: pickup opening hours, closures and capacity

Switch: `enable_pickup_schedule` (off by default; also needs `enable_order_delivery_snapshot_persistence`, because an order's Pickup Locations are read from its saved delivery details). Database version 14.

**Activate Delivery Engine** turns it on together with checkout. On a shop that is already active, use the checkbox in Settings. Switching it off there is kept when the setup guide is finished again.

## What staff set

On each Pickup Location, all optional: weekly opening hours, closed periods, preparation time in open days, orders per day, how far ahead a day may be, and a time zone.

**Not set never means closed, full or zero.** A location with nothing set works exactly as before.

| Not set | What happens |
| --- | --- |
| Weekly hours | Every day counts as open; no times are shown |
| Preparation time | No collection day is shown or counted; the readiness text is shown instead |
| Orders per day | No limit |
| How far ahead | The next free day is used, up to 366 days ahead |

A daily limit needs a preparation time, so that every order counts on one known day.

## What customers get

- The engine plans the first open day with room. The product page, the cart, both checkouts, the order page and emails say "Planned for Tue 22 Dec, 09:00–17:00". It is never worded as ready; only staff can say that.
- A closed or fully booked location stays in the list with its reason and cannot be chosen.
- When every option of a product is a closed or fully booked location, the shop says so when the customer tries to add it.
- A product page that a page cache may store says nothing about closed or full. Adding to the cart, the cart and the checkout always check.

## Which shipping zone a pickup order uses

A pickup order has no delivery address, and WooCommerce matches a blank address only to "Locations not covered by your other zones". When the Delivery method is not there, the plugin uses the shop's own address to find the zone. A shop where the method is there works as before.

## Two customers and the last place

`PickupScheduleService::secure()` runs in the placement hooks (priority 30), after the delivery details are saved and before payment. It locks the location's schedule row, counts, and writes the reservation in one transaction. The second customer waits, then gets the next day or is refused. If the day differs from the one they were shown, the order is refused with the new day, and placing it again accepts it.

- An unpaid order holds its day as long as WooCommerce holds stock (`woocommerce_hold_stock_minutes`, or 60 minutes when that is empty).
- A customer's next order takes the place of their own unpaid order when it needs it (from `dev.55`, see below).
- Paid or accepted orders (processing, on hold, completed) keep it.
- Cancelled, refunded, failed, trashed and deleted orders give it back.
- An order accepted after its hold ended gets its day again if there is room, else the next free day, else it keeps its day over the limit. When the day moves or goes over the limit, an order note tells staff.

Changing hours or closures never moves a day an order already has; the form tells staff how many orders are affected.

A holiday that staff mark "Closed" under Pickup in the shop's [holiday list](../operations/HOLIDAYS.md) closes that day at every location with a schedule (from `dev.31`). It is not stored in the schedule.

## A customer's own unpaid order

When a payment is refused or left halfway, the order stays Pending and holds its day. If the customer then changes the cart, WooCommerce makes a new order. Up to `dev.54` the new order was told that the day "has just been taken", by the customer's own old order. Since `dev.55` ([decision 62](../knowledge/TECHNICAL_DECISIONS.md)):

- The new order takes the place over when only the customer's own unpaid order stands in the way. If there is room for both, both keep their days until the older hold ends.
- An order is the customer's own when it was placed in the same WooCommerce session: the same signed-in account, or the same guest cookie. A typed email never counts, and an order of another account is left out.
- An order that is paid, On hold or accepted in any other way never gives its place away.
- The change happens under the same lock as every reservation. If the new order is refused after all, the old one keeps its day. Other customers can't get in between.
- The older order stops showing its day and gets an order note for staff. If it is paid after all, it gets its day again if there is room, or the next day with room, as after a hold that ended.

## Storage

| Where | What |
| --- | --- |
| `pickup_schedules` | One row per location with anything set |
| `pickup_reservations` | One row per order and location |
| Order meta `_cetech_de_pickup_collection` | The day, time zone and hours the order was given; order views read only this |
| Session key `cetech_de_pickup_days_shown` | The day the customer last saw |
| Session key `cetech_de_pickup_orders` | The last five orders of this session that were given a day |

Turning the switch off stops the checks and the texts at checkout. Orders placed before that still show, keep and give back their days.

## Configuration export and import

A configuration package carries schedules in the section `pickup_schedules`, one row per location with anything set. The row names its Pickup Location by code (`pickup_location_code`), and "not set" is `null`. Orders' collection days are never exported.

- A wrong value refuses that row only; nothing is guessed. A row that sets nothing is skipped, so an import never clears a schedule.
- "Add missing" and "skip conflicts" leave a location's existing schedule alone; the other modes replace it as a whole.
- Undoing an import puts the earlier schedule back, unless staff changed it since. An imported location is kept while it has a schedule or orders still to be collected.
- Older plugin versions ignore this section.

## Limits

- One opening interval per day. Capacity counts orders, not items or parcels.
- Marking an order as collected does not free its place on that day.

## One promise, also on the product page

Found on the new staging shop on 26 December 2026 with `dev.47`: the product page said "ready in 5 hours", the order said Tuesday. The page showed the free text "Pickup readiness" of the Pickup Location. The cart and the order showed the day from the pickup hours.

Since `dev.51` ([decision 60](../knowledge/TECHNICAL_DECISIONS.md)):

- Where the pickup hours and a preparation time give a collection day, the product page shows that day, the same as the cart.
- A page that a page cache may store says "Collection day shown in the cart", because a stored day would go out of date.
- The free text is still shown for a location without a preparation time, and when the hours can't be read. The form of the Pickup Location says so.
- The list of new choices for a cart line whose option has gone shows the same day.
- The cart keeps the text of the option as before. Placed orders, the API for the product's delivery setup and the preview for staff don't change.

With an older version, empty the free text of every Pickup Location that has a preparation time.
