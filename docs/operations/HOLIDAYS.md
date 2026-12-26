# Holidays

One list of holidays for the shop. For each one, staff say whether deliveries are available that day. New in `1.0.0-m3.0-dev.31`, asked for by the owner on 25 December 2026.

It has no switch. An empty list changes nothing. It needs no upgrade of the database.

## Fill in the list

**Delivery Engine → Holidays**, or step 4 of the setup guide, which shows the same list. It needs the right **Manage delivery settings**. The list can be changed at any time.

| Column | What to know |
| --- | --- |
| Date | One day. A holiday that comes back next year is a new line, so the choice is made again each year |
| Holiday | For staff. Customers do not see the name |
| Deliveries | "No deliveries" or "Deliveries available". **Until you choose, there are no deliveries that day**, and the page says how many choices are still open |
| Different for some Delivery Areas | Opens under Deliveries, once the holiday has a date. Choose an area and whether it has deliveries that day. Areas without a choice of their own follow the shop. New in `1.0.0-m3.0-dev.39` |
| Pickup | "As usual", or "Closed": nobody can collect that day at a Pickup Location that has opening hours or preparation days |

A shop in Ghana has the button **Fill in Ghana's public holidays**. It fills in the next 12 months and saves nothing until you do. Check it every year:

- The names and days follow the [Ministry of the Interior's list for 2026](https://www.mint.gov.gh/statutory-public-holidays/). No official list for 2027 was found on 25 December 2026.
- The government can move a holiday to a Friday or a Monday. Change the date when it is announced.
- Eid-ul-Fitr, Shaqq Day and Eid-ul-Adha are announced each year. The button does not guess them.

## What it does

- A day without deliveries counts like a day the shop never delivers: the promised date moves to the next delivery day, and an option with "Only the same day" is hidden that day while the product has another option.
- "Deliveries available" makes it a normal day. It does not open a weekday on which the shop never delivers, such as Sunday.
- An area's own choice wins over the shop's, to close a day and to open one. The area is the one the customer's address falls in, the same as for the price. Pickup does not follow areas: each Pickup Location has closures of its own.
- It counts for every rule under **Delivery promises**, also for rules published before. Only promised dates use it, so it needs them on (`enable_promised_dates`) and a published rule. The page says so when one is missing.
- A change counts for new orders. A date promised on an order stays.
- An option without a promised date, such as "to a bus station", does not change.
- The rules under Delivery promises still have closures of their own, for days that close one rule only. Such a day stays closed whatever the list says. The list names the rule when both have the same day.

## Limits

- An area that is no longer in use stays in the list as "Area … (not in use)" until you set it to "As above".
- The list has whole days, no half days.
- It is not part of the configuration export.
- At most 200 holidays. Those more than 400 days old leave the list at the next save.
- Customers see the date they get, not a sentence about the holiday.
- The shop's other systems (Medusa, the Bridge) do not read this list. The teams agree on theirs in [issue 285](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/285).

## How it is built

`HolidayStore` keeps one option, `cetech_de_holidays`, with a number that stops two people from overwriting each other. Published rules and calendars never change, so `PromiseHolidayOverlay` closes the days on copies, for one calculation. `PickupSchedule::with_holidays()` does the same for collection days. `Holiday::delivers()` gives the choice for an area; the area's id is saved in the holiday's row, only where it differs. The product page asks for the place of the request (`PromiseDateSurfaces::asked_for()`). Decisions 46 and 55 have the reasons.
