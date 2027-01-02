# Staff test guide: delivery and pickup orders on staging

For shop staff. You place one delivery order and one pickup order on the staging shop, take each to the end, and write down what you saw. You need no technical knowledge.

| | |
| --- | --- |
| Version to test | `1.0.0-m3.0-dev.43`, database (schema) 16 |
| Where | The staging shop only, **never the live shop** |
| Time | Plan about an hour for tests 1 to 4. The extra tests are for afterwards |
| Report | Copy the [test report](TEST-REPORT.md) and fill it in as you go |

**You can start.** Staging has `dev.43` since 26 December 2026. Test 1 shows you the version. If it changes while you test, note both numbers. The steps were written from the plugin's source and brought in line with `dev.35` on 26 December. The page for riders is switched off, so there is no Riders menu. Staff have not walked through the steps on staging yet. If a button has another name than here, write that down too: the guide may be wrong.

## Rules

1. This guide is public. The staging address and your login come from the test coordinator. Never write them, a customer's name or a phone number in a GitHub issue.
2. Use made-up customer details. First name `TEST`, last name your initials. Use an email address of your own, not a customer's.
3. Pay with **Cash on Delivery** only. Don't enter a real card or mobile money number. If Cash on Delivery isn't offered, write BLOCKED.
4. Don't change prices, areas or settings, unless a test says so.
5. **Don't cancel or delete your test orders.** We check the records behind them afterwards, and cancelling one that has already left the store makes a new task in Needs Attention.
6. When something goes wrong, take a screenshot **before** you try again.

These things are normal on staging:

- Visitors who aren't logged in see "Coming soon" or a shop with "No products", and guests can't check out. Log in before you look for a product, and stay logged in for every step.
- In a list of products, the button says "Select options" and opens the product. You choose the delivery there.
- The shop is also in French and Spanish. Do every test except 21 in **English**.
- No email leaves the site. An empty inbox is not a fault. Test 2 shows where to look instead.
- A Cash on Delivery order does **not** get its shipment by itself. Staff create it.

## Test 1: before you start

1. Log in to staging. If the WP Rocket menu is in the bar at the top, use it to clear the cache.
2. Open **Delivery Engine → Settings**. The line near the top must read `Delivery Engine 1.0.0-m3.0-dev.43 · schema 16`. Can't open Settings? Ask an administrator to read the line to you. Another version? Stop, and tell the coordinator.
3. On the same page, an administrator checks that these are ticked:
   - Show delivery details on the customer’s order page
   - Keep shipment records
   - Record store pickups
   - Email customers about their delivery
4. Check that **Shipments** and **Needs Attention** are in the Delivery Engine menu. Open Needs Attention and write down what is already there.
5. In the shop, find one product that offers **Delivery** and one that offers **Store Pickup**. It can be the same product.

**Pass when** the version is right, the four boxes are ticked, both menus are there and you have your products. If something is missing, write **BLOCKED** and stop. Don't set up areas, prices or pickup places yourself.

## Test 2: a delivery order

### Place it

1. Open the product. Under **Delivery & pickup**, choose **Delivery**.
2. The country is already filled in. Start typing the town, choose it from the list, and wait for the price. Then choose a delivery option. Only places the shop delivers to are in the list. If the page asks for a region as well, choose it.
3. Write down the option, the estimated time and the **delivery fee**. Add the product to the cart.
4. In the cart, check that the option, place and fee are the same.
5. Go to the checkout. The country, region and town you chose must already be there, unless your account has a saved address with a street. Fill in the TEST name and a street, and keep the same town. There is no link or button for the address any more: what you type here is the delivery address. If the page says the address is somewhere else, copy the words into your report.
6. Check that the fee is still the same and that the total is products plus delivery. Choose Cash on Delivery and place the order. Write down the order number.

**Pass when** the order is placed, and option, place and fee were the same on every page.

### Look at it as the customer

7. Open **My account → Orders** and open the order. It must show **Delivery details** with your delivery option.

### Create the shipment

8. In the admin, open the order under **WooCommerce → Orders**. The box **Delivery information** must show the option and charge you wrote down.
9. Open **Delivery Engine → Delivery Work**. Your order must be under **New**. Press its button. (Before dev.34: open **Needs Attention** and press **Create Shipment**.)
10. Check the order, the option and the items, then press **The order is right: start packing**. The page says that it is saved and opens the next step, **Pack the goods**. The number is the order number with `-D1`, and the status is **Processing**. (Before dev.34: press **Create shipment**; the status is then **Awaiting fulfilment**.)
11. Open Needs Attention again. Your order must be gone from the Cash on Delivery list.

**Pass when** there is exactly one shipment, with the right items, and the task is gone.

### Take it to the customer

12. Press these one at a time. The page always shows only the next one filled. After each, open the order in My account in another tab and reload it.

| Press | The customer's order page must say |
| --- | --- |
| (nothing yet; before dev.34: Mark as Processing) | Processing |
| The goods are packed (new in dev.34) | Still Processing |
| It has left the shop (before: Mark as Dispatched) | Dispatched |
| The rider is on the way to the customer (before: Mark as Out for delivery) | Out for delivery, "Your items are on the way to you." |
| The customer has the goods (before: Mark as Delivered) | Delivered |

The page now shows the shipment under **Delivery shipments** instead of Delivery details. That is right.

13. At the bottom of the shipment page, **History: who did what** must list every step with your name.

**Pass when** the customer's page followed every step and History is complete.

### Look for the emails

14. Dispatched, Out for delivery and Delivered each make one email. Processing makes none. Look in the **order notes** on the admin order page, or ask an administrator to open **WooCommerce → Status → Logs** and the log `transactional-emails`.

Staging stops the email from leaving, so a note may say *sent* or *failed*. Both show that the shop tried. An older WooCommerce keeps neither notes nor this log. If you find nothing in either place, write **NOT TESTED**, not FAIL.

## Test 3: a pickup order

1. Open the product. Under **Delivery & pickup**, choose **Store Pickup**, then a pickup location. Write down the location and the text about when it is ready. Add it to the cart.
2. Check the cart and the checkout. They must name the same location. No delivery fee may appear, unless that location charges one.
3. If the shop has set opening hours and a preparation time for the location, you also see "Planned for" and a day. Check that it is not a closed day. No day shown means none is set up, which is not a fault.
4. Fill in the TEST name, choose Cash on Delivery and place the order. Write down the order number.
5. Open the order in My account. It must show the pickup location and its address.
6. In **Delivery Work**, under **New**, open this order. The number will end in `-P1`. Leave it open while you do the first line of the table. (Before dev.34: in Needs Attention, press **Create Shipment**, check it, and press **Create shipment**.)
7. Take it through these steps, and reload the customer's page after each. At Ready for collection, stop and check that the shipment page says **Keep for the customer until**, with the day 7 days from today:

| Press | The customer's order page must say |
| --- | --- |
| (nothing yet) | No pickup record yet. Before dev.34: Awaiting fulfilment, "Not ready yet. Please wait until this says “Ready for collection” before you come." |
| The order is right: set the goods aside (before: Mark as Processing) | Processing, "Not ready yet. Please wait until this says “Ready for collection” before you come." |
| The goods are ready to collect (before: Mark as Ready for collection) | Ready for collection, "Your items are set aside for you to collect." |
| The customer has collected the goods (before: Mark as Collected) | Collected |

8. Look for one email, for Ready for collection, as in test 2. Collected makes none.

**Pass when** the location stayed the same everywhere, the customer was never told to come too early, and the record ends at Collected. The buttons Dispatched and Delivered must never appear on a pickup.

## Test 4: on a phone

Use a real phone, logged in to staging. Write down the phone and browser.

1. Open the shop, a product, the cart and the checkout.
2. On the product, switch between Delivery and Store Pickup, and choose a town.
3. Open your two orders in My account.

**Pass when** you can read and press everything, nothing is cut off or on top of something else, and you never have to scroll sideways. You don't have to place another order.

## Extra tests

Do these only after tests 1 to 4. Each needs a new Cash on Delivery order with a shipment, unless it says otherwise.

| Test | Do | Must happen |
| --- | --- | --- |
| 5. Failed delivery | Take a delivery to Out for delivery. Open **It could not be delivered**, write what happened and save. Later press **Try again: the rider is on the way**, then **The customer has the goods** | The shipment appears in Needs Attention under **Shipment operations**, and leaves it when it is out for delivery again. The customer never sees your reason |
| 6. Delay | On a delivery that is being packed, open **Something else happened**, then **Record a delay or problem**, write a reason and save. Then write how it was solved and press **Solved: go back to packing** | It appears in Needs Attention, and leaves it when you resume. The customer never sees your reason |
| 7. Keep a pickup longer | On a pickup that is Ready for collection, press **Keep for 7 days from today** | A message confirms it, and History says "Kept longer for collection". No email |
| 8. Service or download | Buy a product marked *Virtual*, alone. Then buy it together with a delivered product | The virtual product never asks for a delivery option or adds a fee. Both orders can be placed. New in dev.10. Before you start, check that the product is rightly marked *Virtual*: staging has seven that are, wholly or for some options, and at least one looks like real goods. Write down each one that should be delivered |
| 9. Product with choices | Press Add to cart on a product with options (size, colour) without choosing one. Then choose one | First you are asked to choose, with no error page. After you choose, the delivery options appear and the product can be added |
| 10. Price changed during checkout. Only for someone who looks after Delivery Charges | Go to the checkout with a delivery product and leave the page open. In another tab, change that Delivery Charge. Go back and place the order. **Then put the old charge back** | The first try is refused, and names the old and the new price. The second try places the order at the new price |
| 11. Address in another town | Choose a town on the product and go to the checkout. Type an address in a **different** town that the shop delivers to, and try to order. Then put the first town back and order | With the wrong town, the order is refused, and the words name the product and say why. With the right town, the order is placed |
| 12. Today's Deliveries | Open **Delivery Engine → Today's Deliveries**. Find a test delivery with a shipment that is not delivered yet. Tick **only that one**, choose Processing under "Set the ticked deliveries to" and press **Change status** | The list shows the address, phone number, items and what is still to be paid. Only your delivery changes, and the customer's order page follows |
| 13. Settings. Only for an administrator | Open **Delivery Engine → Settings** and take a screenshot, also of **Advanced settings**. Change nothing and press the save button. Reload the page | The same boxes are ticked as before |
| 14. Parcel labels, new in dev.18. An administrator first turns on **Printed parcel labels** under Settings, Advanced settings | Open **Today's Deliveries**, tick **one** test delivery and press **Print labels**. Choose the paper your printer has, press **Print**, and print it on real paper. Scan the square code with a phone that is logged in to staging. Then open a pickup under Shipments and press **Print label** | One label with the right name, address, phone number and order number. Nothing is cut off and all four edges are on the paper. The code opens that shipment. The pickup label names the pickup place and shows no address of the customer |
| 15. Returns, new in dev.20. An administrator first turns on **Returns** under Settings, Advanced settings, and enters the returns policy under **Delivery Engine → Returns** | Place a new test order, so that it has the policy. Set its shipment to Delivered. On the shipment press **Record a return** for one item, with a message to the customer. Then open the return, enter that it arrived, make a refund on the test order in WooCommerce, choose it on the return and press **Finish the return**. Look at the order in My Account after each step | The customer's page shows the policy, the return, your message and each new status, and never the note for staff. Without a refund you can't finish it as "Money given back". The order's total and status change only through your refund |
| 15b. Customers ask for a return, new in dev.64. An administrator also turns on **Customers can ask for a return online** | As the customer, open a delivered test order in My Account, press **Request a return** and send it. As staff, open **Delivery Engine → Returns**, accept it, enter that the goods arrived, then under **Give money back** press **Work out the refund** and confirm. Do it again as a guest on the delivery status page, and refuse that one. Turn the switch off and look at the order again | The customer sees each step and gets an email for it. The amount is what was paid for those goods. With cash or Mobile Money by hand the page says that you must pay the customer yourself. A second press refunds nothing. With the switch off the button is gone |
| 16. Product messages, new in dev.21. An administrator first turns on **Messages with products** under Settings, Advanced settings | Open **Delivery Engine → Product Messages** and add a **Pre-order** message, ready in 2 to 3 weeks, only for products where you choose it. Open one test product, **General** tab, and set **Product messages** to "Only the ones ticked below" with that message ticked. Look at the product page, the shop page and the **quick view**, on a computer and on a phone. Buy the product with Cash on Delivery. Then switch the message off | "Pre-order" and "Ready in 2 to 3 weeks" appear once in each place, and nowhere on other products. The cart, the checkout and the order show "Please note". After switching it off, the product page no longer shows it, and the order still does |
| 17. Price by weight, new in dev.26. Only for someone who looks after Delivery Charges | Give one test product a weight of 30 on its **Shipping** tab. Edit the Delivery Charge you use for tests, and under **Price by weight** enter from 20, with a price above the normal fee. Look at the unit beside the box. Order that product, and then a light one. **Then clear the row and put the old weight back** | The heavy product shows the higher price on its page, in the cart, at the checkout and on the order. The light one keeps the normal fee |
| 18. Email about refused checkouts, new in dev.27. Only for an administrator | Under **Settings**, **Advanced settings**, **Refused checkouts**, enter your own address and save. Press **Send a test email**. Open **Read the last email** | The page says the test was handed over, and shows its text. Staging blocks email, so nothing arrives there unless technical support has allowed it |
| 19. Delivery Report, new in dev.28 | Open **Delivery Engine → Delivery Report** and choose a period with a few test orders. Press **Download the orders behind them**. Count the same orders by hand under WooCommerce, Orders, and under Shipments | Orders, late and failed deliveries and delivery income are the same as your count. Without test orders in the period it says "No data yet" |
| 20. Order confirmation by WhatsApp, new in dev.23. An administrator first ticks **Order confirmation by WhatsApp** under Settings, Advanced settings, and types a WhatsApp number the team reads | On a phone, start an order, write something in the field for the fulfilment team, and place the order. Press **Send Order Confirmation to Fulfilment via WhatsApp** and send the message | WhatsApp opens the chat of the right number with the order, the total, the delivery choice and what you wrote. The same text is on the order in WooCommerce. Pressing nothing also leaves a normal order |
| 22. Delivery work without help, new in dev.34. For somebody who has never used the plugin. Nobody explains anything | Give them a login with **Manage shipments** and **Update shipment status**, three new test orders (one paid, one Cash on Delivery, one pickup) and one sentence: "Get these to the customer." Watch and write down each time they stop, ask or use the menu | They reach the end of all three alone. They can say at any moment where the order is, what to do and what comes next. Write down the time and every place where they hesitated |
| 21. An order in French. Only for someone who reads French | Switch the shop to French and do test 2 up to placing the order. The French was written by machine | The order is placed, and the delivery option, place and fee are the same on every page. Write down each text that is wrong, odd or still in English, with the page |
| 23. A delivery to a station, new in dev.52. Somebody who manages Delivery Options first ticks **Ends at a bus or parcel station** on the option that goes to a station | Place an order with that option **without** an order note, and one that names a station in the note. Take both through **Delivery Work**, and look at them as the customer after each step. Change the estimate with **New date** once | Without a note, staff are told to ask which station. With a note, the station is shown. After "It has left the shop" comes "The station has the parcel". No page or email speaks of the customer's address or of a rider coming to them. The new estimate shows the day with its date |

## Results and faults

| Word | Use it when |
| --- | --- |
| PASS | You did every step yourself and it matched |
| FAIL | You did it and something was different |
| BLOCKED | You couldn't do it, because something was missing |
| NOT TESTED | You left it out, or couldn't see the result |

**Tell the coordinator at once**, and stop testing, if an order charged the wrong amount, delivery was free when it shouldn't be, you saw another customer's details, or nobody can check out.

If the checkout refuses an order, copy the whole message, with its **Reference** if there is one. We can find the cause with it.

When you finish, send the coordinator the filled-in [test report](TEST-REPORT.md).

## Learn more

[What the shipment statuses mean](../training/11-STAGE-14-SHIPMENTS.md) · [All checks planned for staging](../m3-m8/RUN-STATE.md#checks-to-include-in-the-staging-test), the technical ones included
