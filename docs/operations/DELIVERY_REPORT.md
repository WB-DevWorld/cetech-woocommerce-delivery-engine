# Delivery report

**Delivery Engine → Delivery Report**, from `1.0.0-m3.0-dev.28`. It answers four questions about a period: how many orders, how many deliveries were late, how many failed, and what customers paid for delivery.

It only reads. It has no switch: it is there when shipment records (`enable_shipment_records`) are on.

## The page

From `dev.50` the page goes from the answer to the detail:

1. **One sentence**: how the period went, from the late deliveries. Red when half or more were late, green when none was.
2. **Four cards**: orders, late deliveries, failed deliveries, delivery income. The red part of a bar is the share that was late or failed. **Period before** is the same figure to compare with.
   From `dev.53` the first card also says how many orders are **without delivery details**: no delivery or pickup choice from Delivery Engine is stored. Right after the first install that is every older order. Orders for services and downloads are always like this. Nobody can say whether they were late or failed, so they are missing there. What the customer paid for shipping is in the delivery income.
3. **Worth a look**: only what someone can still do about this period, such as a delivery past its promised day, with a button for each order. The first ten orders are listed. It is not there when nothing is open.
4. **All figures and how they are counted**: closed. Open one to see every line and its rule. Currencies stand side by side and are never added.
5. The two spreadsheet files.

### The period before

| Shown | Compared with |
| --- | --- |
| Days from the 1st of a month, in one month | The same days of the month before. A whole month with the whole month before |
| 1 January until a day in a later month | The same days of the year before |
| Any other dates | As many days, right before |

The page says "better" or "worse" only when at least 10 deliveries were due in both periods and the late share differs by 5 points or more. With fewer, one delivery would decide it. When the period before can't be read or has too many orders, the page shows no comparison. The files hold the chosen period only.

**Other dates** opens the two date fields.

## Who sees it

| Right | Sees |
| --- | --- |
| **Manage shipments** | Orders, late and failed deliveries |
| **Manage shipments** and WooCommerce's `view_woocommerce_reports` | Delivery income too |

Administrators and shop managers have both. The downloaded files follow the same rights.

## How it counts

Everything is about the **orders placed in the period**, in the shop's time zone, with what happened to them later. A late refund therefore changes the figures of the month of the order, not of the month of the refund.

| Figure | Counted | Not counted |
| --- | --- | --- |
| Orders | Every order that goes ahead, also a refunded one | Pending payment, failed and cancelled orders (shown apart), drafts, the bin, and the second order that carries a [fee agreed later](DELIVERY_FEE_AFTER_ORDER.md) |
| Late | Delivered after the last day promised at checkout, or not delivered while that day is over. A date that staff moved later does not change it | Deliveries without a promised day, cancelled shipments, orders without a shipment. Each is shown apart when there are any |
| Failed | "Delivery attempt failed" or "Returned to store" recorded at least once, also when a later attempt worked. One delivery counts once | A failure that staff took back with a correction. Goods that a customer sends back after delivery: those are [returns](OPERATIONS_GUIDE.md#returns) |
| Delivery income | The shipping amount of paid orders and paid fees agreed later, without tax, minus delivery money given back | Tax (shown apart), orders without a recorded payment (shown as "Not paid yet"), what a delivery costs the shop, and what a customer pays to send goods back |

- **Late** is counted out of the deliveries that can be judged by now, and **failed** out of those that left the shop.
- **Refunds.** A refund with an amount on the shipping line lowers the income. A refund of the whole order gives all delivery money back. A refund of a part, entered as one amount, does not say what it is for: it is shown as not known and is not taken off.
- **Cash on delivery** becomes income when WooCommerce records the payment, normally when the order is set to Completed. Until then it is under "Not paid yet".
- **Currencies** are never added together. Each has its own figures. An amount is in the currency of its order and is never converted, also beside a currency switcher.
- **"No data yet"** means that nothing was recorded. A 0 is a real zero.

## Checking it by hand

**Download the orders behind them** gives one row for each order, without customer names. Adding up a column gives the figure on the page. The rows can be compared with WooCommerce and with Shipments.

## Limits

- A period has at most 366 days and 50,000 orders. Above that the page asks for a shorter one instead of showing a part.
- Six database reads, whatever the number of orders. With 15,862 orders on a test machine: 0.7 seconds with WooCommerce's order tables, 3 seconds with orders kept as posts.
- Order numbers changed by another plugin are not used: the files show WooCommerce's order ID.
- **Checked** on a throwaway shop with invented orders and in `DeliveryReportRealDatabaseTest`, both against a hand count. **Not checked:** real orders, because the shop has hardly any deliveries yet.

The reasons are in [decision 49](../knowledge/TECHNICAL_DECISIONS.md).
