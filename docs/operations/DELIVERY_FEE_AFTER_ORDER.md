# Delivery fee agreed after the order

For places without a delivery price, the customer can order first. Staff then send a delivery fee, and the customer accepts it or collects the goods. It is off by default.

State at 25 December 2026: built, and tried on a throwaway shop only (WordPress 7.2, WooCommerce 11.4.1, MariaDB). Not on staging, and not tried with a real payment provider.

## Turn it on

1. Set up at least one Pickup Location, so that a customer who refuses the fee can collect.
2. Settings: tick **Agree the delivery fee after the order**. **Save delivery details on the order** must be on too. **Activate Delivery Engine** does not turn this one on.
3. Delivery Engine, **Delivery Fees**, Settings: tick the Delivery Options that may be ordered without a price. With none ticked, nothing changes in the shop.
4. Choose the countries, the days a customer has to answer, and what the shop promises [when the customer refuses](#when-the-customer-refuses).

It works only where **no** Delivery Charge fits the address. Where there is a price, customers see and pay it as before. A charge that is broken, a minimum order that is not met or an order-by time that has passed still refuses the order. The customer must give a region or a town.

## What happens

| Step | Customer | Staff |
| --- | --- | --- |
| Order | Reads "delivery fee agreed after your order" on the product page, in the cart and at checkout, with the rule for refusing. Pays for the products only | The order is listed under Delivery Fees, "Waiting for a fee from you". No delivery can be created yet |
| Fee | Gets an email with the fee, the note and the last day to answer | Type the fee, tax included, and a note. A new fee takes the place of the one before |
| Accepts, paid online | Goes straight to the payment page | The delivery is created when the fee is paid |
| Accepts, paid on delivery | Pays the fee together with the goods | Create the shipment by hand, as for every pay-on-delivery order. The amount to collect holds the fee, in the email and on Today's deliveries |
| Collects | Chooses a Pickup Location. There is no fee | The order becomes a pickup |
| Wants neither | Reads that the shop will be in touch, or the refund promise | Get an email and decide |

Staff can write down an answer that came by phone or message. The history shows who did it.

The fee is a separate WooCommerce order with one shipping line. The first order, its total and its payment never change. When a price appears or goes away while somebody is at the checkout, the order is refused once, the customer reads what changed, and placing it again confirms.

While the feature is on, the product page lists every region and town of the chosen countries, not only those with a Delivery Area.

An unpaid fee can still be exchanged for collecting; a paid one cannot.

## When the customer refuses

The setting **If the customer does not accept the fee** decides what customers read before they order and again with the fee.

| Choice | What the customer reads |
| --- | --- |
| They can collect, or you contact them (default, chosen by the owner on 25 December 2026) | If neither suits you, tell us and we will contact you |
| They can collect, or get everything back | If neither suits you, we cancel the order and give back everything you paid |
| They can only collect | If you do not accept the fee, you collect the order |

**The plugin never refunds or cancels an order by itself.** Staff do that in WooCommerce. When an order is cancelled after its fee was paid, a note on the order says that the fee is still there to decide about.

## When something goes wrong

| What you see | What to do |
| --- | --- |
| "The customer still has to agree to the delivery fee" when creating a shipment | Send the fee, or write down the customer's answer |
| The customer says that the fee has ended | Send it again |
| The customer cancelled the payment | Nothing. When the fee order is cancelled, the customer can answer again |
| The fee was paid but the page still waits | Open the order under Delivery Fees. It looks at the payment again |
| The feature is turned off while orders are open | Those orders can still be finished. Only new ones stop. The page leaves the menu but still opens at `admin.php?page=cetech-delivery-engine-delivery-fees` |

## For developers

- Rules: `src/Domain/FeeAfterOrder`. Steps: `FeeAfterOrderService`, one at a time per order through a database lock. Start-up: `FeeAfterOrderModule`.
- `FeeAfterOrder::covers()` is asked only when every matched Delivery Area answers that it has no rate card for the option. Any other refusal stays a refusal.
- The shipping line is marked `cetech_de_fee_after_order`. The agreement is on the order in `_cetech_de_fee_arrangement`, its status in `_cetech_de_fee_status`. The fee order names its main order in `_cetech_de_fee_for_order`. There is no table and no migration.
- Actions: `cetech_de_delivery_fee_offered` (order id, offer number) and `cetech_de_delivery_fee_answered` (order id, status, who).
- The [API](../api/README.md) answers `cetech_de_rest_delivery_fee_not_agreed` when a shipment is asked for too early.
- One fee covers all deliveries of an order that were sold without a price.
- `FeeAfterOrder::countries()` tells `ServedPlaces` where not to shorten the lists of places.
- Anything that works out the cash to collect must add `FeeArrangementStore::fee_to_collect()`: the fee is in an order of its own.
- Erasing personal data removes the note and keeps the fee. The export holds both.
- Not covered by automatic tests: the lock, the fee order and the pages. They were tried by hand on the throwaway shop, in both ways WooCommerce stores orders, with tax on and off, and with four answers sent at the same moment.
