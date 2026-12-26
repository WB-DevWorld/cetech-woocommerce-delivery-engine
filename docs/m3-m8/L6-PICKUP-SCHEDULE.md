# L6: pickup opening hours, closures and capacity

Switch: `enable_pickup_schedule` (off by default; also needs `enable_order_delivery_snapshot_persistence`, because an order's Pickup Locations are read from its saved delivery details). Database version 14.

**Activate Delivery Engine** turns it on together with checkout. On a shop that is already active, use the checkbox in Settings. Switching it off there is kept when the setup guide is finished again.

## What staff set

On each Pickup Location, all optional: weekly opening hours, closed periods, preparation time in open days, orders per day, how far ahead a day may be, and a time zone.

**Not set never means closed, full or zero.** A location with nothing set works exactly as before.

| Not set | What happens |
| --- | --- |
| Weekly hours | Every day counts as open; no times are shown |
| Preparation time | No collection day is shown or counted; the readiness text stays |
| Orders per day | No limit |
| How far ahead | The next free day is used, up to 366 days ahead |

A daily limit needs a preparation time, so that every order counts on one known day.

## What customers get

- The engine plans the first open day with room. The cart, both checkouts, the order page and emails say "Planned for Tue 22 Dec, 09:00–17:00". It is never worded as ready; only staff can say that.
- A closed or fully booked location stays in the list with its reason and cannot be chosen.
- When every option of a product is a closed or fully booked location, the shop says so when the customer tries to add it.
- A product page that a page cache may store says nothing about closed or full. Adding to the cart, the cart and the checkout always check.

## Which shipping zone a pickup order uses

A pickup order has no delivery address, and WooCommerce matches a blank address only to "Locations not covered by your other zones". When the Delivery method is not there, the plugin uses the shop's own address to find the zone. A shop where the method is there works as before.

## Two customers and the last place

`PickupScheduleService::secure()` runs in the placement hooks (priority 30), after the delivery details are saved and before payment. It locks the location's schedule row, counts, and writes the reservation in one transaction. The second customer waits, then gets the next day or is refused. If the day differs from the one they were shown, the order is refused with the new day, and placing it again accepts it.

- An unpaid order holds its day as long as WooCommerce holds stock (`woocommerce_hold_stock_minutes`, or 60 minutes when that is empty).
- Paid or accepted orders (processing, on hold, completed) keep it.
- Cancelled, refunded, failed, trashed and deleted orders give it back.
- An order accepted after its hold ended gets its day again if there is room, else the next free day, else it keeps its day over the limit. When the day moves or goes over the limit, an order note tells staff.

Changing hours or closures never moves a day an order already has; the form tells staff how many orders are affected.

A holiday that staff mark "Closed" under Pickup in the shop's [holiday list](../operations/HOLIDAYS.md) closes that day at every location with a schedule (from `dev.31`). It is not stored in the schedule.

## Storage

| Where | What |
| --- | --- |
| `pickup_schedules` | One row per location with anything set |
| `pickup_reservations` | One row per order and location |
| Order meta `_cetech_de_pickup_collection` | The day, time zone and hours the order was given; order views read only this |
| Session key `cetech_de_pickup_days_shown` | The day the customer last saw |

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

## Known fault: two promises on one pickup

Found on the new staging shop on 26 December 2026 with `dev.47`. The product page said the order is ready in 5 hours. The order said Tuesday. The first is the free text "When is an order ready for pickup?" of the Pickup Location, which the product page always shows. The second is the collection day that the pickup hours give, which the cart, the checkout and the order show.

Until it is fixed: empty the free text of every Pickup Location that has a preparation time and pickup hours.

Proposal for a later version, not decided:

1. Where pickup hours give a collection day, the product page no longer shows the free text. It shows the same collection day as the cart.
2. A page that a page cache may store can't show a day, because it would be out of date. It says that the collection day is shown in the cart.
3. The Pickup Location form says that the text is only used without a preparation time, and the setup check names the places that have both.
4. The free text stays for places without pickup hours. Placed orders don't change.
