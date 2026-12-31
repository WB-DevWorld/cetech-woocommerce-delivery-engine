# CETECH Manual MoMo

A small WooCommerce payment method, separate from the Delivery Engine. The customer sends Mobile Money from their own phone and gives the transaction ID. Staff look in the MoMo wallet, then confirm or reject. It follows the [Matlao shop's flow](https://github.com/WB-DevWorld/CETECH_Medusa/blob/main/docs/handover/MANUAL-MOMO.md).

**State on 31 December 2026:** version 0.1.5, not on any shop yet. Version 0.1.3 was tried on a copy of the live shop with a test wallet. Not in a live shop.

It shares no code, table or setting with the Delivery Engine. Either one can be updated, switched off or deleted alone.

## What happens

| Step | Order | Goods |
| --- | --- | --- |
| The customer chooses "Send MoMo yourself" and places the order | On hold, no day paid | Kept |
| The next page, and an email with a link to it, show the amount, the MoMo number, the account name and the time left: 15 minutes. In the last 5 minutes the customer can add 15 more, once | On hold | Kept |
| The customer sends the number they paid from, the transaction ID, their WhatsApp number and, if they like, a picture. The time limit no longer counts | On hold | Kept |
| The customer presses **Cancel this order**, before sending details | Cancelled. The items go back to their cart | Back on sale |
| Staff press **Confirm** | `payment_complete()` with the transaction ID, so Processing | Sold |
| Staff press **Reject** and write a reason. The customer gets it by email | Cancelled | Back on sale |
| No details in time. The customer gets an email | Cancelled by the shop's job queue, within about 5 minutes | Back on sale |

Nothing the customer does can mark an order as paid.

## Rules

- **A transaction ID counts once.** The database refuses the second one, also when both arrive together. After a rejection it is free again, because the money may be real and belong to the next order.
- **One decision wins.** Two staff members, or a customer and the clock, can't both change a payment.
- **No order without a way out.** From 0.1.5 the customer can cancel until the details are sent. After that the money may be on its way, so only staff decide.
- **The items are not lost.** When a customer cancels, they are back in the cart with the delivery that was chosen. When the time ran out or staff rejected the payment, the page has the button "Put the items back in my cart". It works once, and only in the browser that placed the order, as long as WooCommerce keeps its session. A coupon has to be typed again. In another browser the page leads to the shop.
- **The name must differ from the other MoMo choice.** A payment company's MoMo also arrives "on your phone", so from 0.1.5 a new set-up is called "Send MoMo yourself". A shop that saved its settings before keeps its name until somebody changes it.
- **Small orders only:** at most 10 pieces of one product, and one unpaid MoMo order per person (same account, email or phone). The number of pieces is a setting. An order that is refused for this stays Pending payment, holds no stock, and is cancelled by WooCommerce's own job after the time in WooCommerce > Settings > Products > Inventory > Hold stock. If that field is empty, nobody cancels it.
- **The picture is optional.** A setting makes it needed.
- **The page never asks for a PIN or a one-time code,** and says so.
- **Customers in Ghana only.** From 0.1.4 the method is shown when the billing country is Ghana, or not known yet. A shop can take cedis from customers abroad, so the currency alone doesn't tell.
- **Ghana cedi only.** While the shopper has another currency on screen, the method is not shown. The amount to send is always printed in cedis, also when the shopper changes the currency after ordering. `Rules::cedis()` prints it, never `wc_price()`, because a switcher can put its own sign in front.
- **Who may confirm:** people with the role Administrator, and the accounts they add by name at the bottom of the list. Other rights of a role don't count, however many it has. Only administrators choose the staff. The list and the order's notes show who decided, and when.
- **Who may change the MoMo name, number and network:** people with the role Administrator only. Other people who manage the shop can change the rest.

## Set up

1. Install the ZIP and activate it. The method starts switched off.
2. **WooCommerce > Settings > Payments > Manual MoMo:** type the account name, number and network, the hours in which staff check, and the addresses that get an email when a payment waits. Tick "Offer manual MoMo at checkout".
3. **MoMo payments** in the menu: add the staff accounts that may confirm.
4. Place one small order and pay it for real. Confirm it, and look at the order.

The site's job queue must run (WooCommerce > Status > Scheduled Actions, `cetech_momo_sweep`). Use a real cron job, because without visitors WordPress's own clock stands still. The customer's page and the staff list also end orders whose time is over when somebody opens them.

**Never** add "Manual MoMo" to the Delivery Engine's list of cash on delivery methods. The goods would be prepared before the money is seen.

## For staff

1. Open **MoMo payments**. The oldest payment to check is first.
2. Open the wallet's own statement. The transaction ID, the exact amount and the time must fit. **A picture can be edited, so it is never enough.**
3. All fits: **Confirm**. If the customer mistyped the ID, correct it there first. Something is missing: write to the customer on WhatsApp before you reject.
4. **Always confirm in this list.** Someone who may edit orders can still set an order to Processing by hand. The list then says "Not confirmed here" with their name, and the order has no transaction ID.

**Money that comes after the order was cancelled:** if the goods are still there, set the order to On hold. The customer gets a new time limit and can send the details on the same page. Otherwise send the money back.

**Refunds:** send the money from the wallet first, then record the refund on the order. This plugin can't send money.

## Data

- One table, `{prefix}cetech_momo_payments`, with one row per order. It goes when WooCommerce deletes the order for good. After orders were deleted directly in the database, run `wp cetech-momo clean`.
- Pictures are kept in that table and not in the uploads folder. They are drawn again as a small JPEG, which removes hidden data such as the place. Only people who may confirm can open them. They are deleted 90 days after the decision.
- WordPress's tools to export and erase personal data include the numbers and the picture. The transaction ID stays with the order as proof of payment.
- Deleting the plugin removes its settings and keeps the table.
- The account name and number are settings. Never write them in code, tests or a public issue.

## For other systems

The method's ID is `cetech_momo`. Until staff confirm, the order is `on-hold`, its `date_paid` and its `transaction_id` are empty. After that `transaction_id` holds the ID.

## Build and test

```bash
# from the repository's root, from a commit
git archive --format=zip --prefix=cetech-manual-momo/ -o /tmp/cetech-manual-momo-0.1.5.zip HEAD:manual-momo \
  cetech-manual-momo.php uninstall.php src assets README.md
vendor/bin/phpunit --testsuite Manual-MoMo
```

The browser tests are in `scripts/browser-orders/momo.spec.mjs` and run in CI ([how to run them](../docs/engineering/TESTING_STRATEGY.md#real-browser-orders)).

**Tried on a staging copy of the live shop** (WoodMart, classic checkout, 26 and 27 December 2026), with test orders:

- a delivery order at phone size, sent with a picture and confirmed: Processing, paid date and a delivery record
- a used transaction ID, and a second unpaid order with the same phone number: both refused
- a rejected order: cancelled, and the reason is in the note to the customer
- a pickup order that ran out of time: cancelled, stock and the place on the pickup day given back. The clean-up was started by hand, because background jobs are off on that shop
- an order with US dollars on screen: MoMo offered, order and payment page in cedis
- the staff list: a picture opened, Confirm and Reject pressed, and a payment refused when the order's total had changed or another order had used the ID
- the button "Add 15 minutes", and the limit: 11 pieces refused, 10 accepted
- with 0.1.3: updated over 0.1.1 with the wallet kept, a shop manager who isn't on the list kept out, and with 14 pieces in stock 11 refused and then 10 ordered

**Only on a throwaway shop:** cancelling, and items that go back to the cart (0.1.5, browser tests, both checkouts); adding and removing staff (browser tests), and a shop manager who changes the wallet's number on the settings screen, which is not kept (by hand, and a test of the saved setting).

**Not tried anywhere:** 0.1.5 with WoodMart or a page cache, WP Rocket's delayed scripts, the background job on a shop with real visitors, a real MoMo payment, and real email. FOX 1.5.9 and the free WPML currency plugin were also tried by hand on a throwaway shop.
