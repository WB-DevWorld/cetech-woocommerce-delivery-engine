# Stage 14 shipments — staff training

**Plugin:** CETECH WooCommerce Delivery Engine **1.0.0-rc.12** (schema **6**)  
**Audience:** Administrators and authorised shipment staff  
**Everyday home:** WordPress admin → **Delivery Engine → Overview**  
**Shipments home:** **Delivery Engine → Shipments** (only after an Administrator turns shipment records on)

This guide uses everyday staff language. It does **not** teach PHP, databases, or carrier integrations.

Screenshots are not recaptured for this package. Use these written steps on the live screens.

---

## What a shipment is

A **shipment** is the Delivery Engine’s operational record for fulfilling a **delivery** group that was saved on a WooCommerce order.

It is **not**:

- a new WooCommerce order
- a replacement for WooCommerce payment, totals, or refunds
- a Store Pickup ticket
- a live carrier tracking feed

WooCommerce remains the owner of money, products, customer details, and payment. The Delivery Engine shipment is the staff work record for moving the goods.

The shipment is built from the **historical delivery details already saved on that order**. Staff must not rebuild it from today’s product settings.

---

## Turning Shipments on (Administrators only)

Shipment records stay **off** after upgrade until an Administrator turns them on.

1. Open **Delivery Engine → Settings**.
2. Turn on **Keep shipment records**. That creates eligible shipments and shows the **Shipments** menu.
3. Optionally turn on **Show tracking links to customers**. Customers then see **Track shipment** only when a shipment has a safe `http` or `https` tracking URL.

Customer timeline is **not** in this release.

Tracking links on their own do **not** create shipments. This does **not** call carriers or refresh tracking automatically.

---

## Delivery work, step by step

**Delivery Engine → Delivery Work** is where the working day starts, from `1.0.0-m3.0-dev.34` on. It is also a box on the WordPress dashboard and on every WooCommerce order, so nobody has to search the menu. It needs **Manage shipments**, and **Update shipment status** to press the buttons.

The list holds every order that still needs something, problems first, then the oldest. Each line says who, what and where, which step the order is at, and has one button that opens that step.

| List | What is in it |
|------|---------------|
| New | Orders nobody has started, cash on delivery ones included |
| To pack | Checked. The goods still have to be packed, or set aside for a pickup |
| To send out | Packed, waiting to leave the shop |
| On the way | With a rider, a courier or the bus station |
| Waiting to be collected | Pickups that are ready |
| Problem | Delayed, not delivered, or brought back |

**Find an order.** Type the order number, with or without "Order" or "#", the delivery's number such as `54492-D1`, the tracking number, or the customer's name or phone number. Finished orders are found too. A phone number is found with or without the country code; if it stands in the order with spaces, type the same spaces. A search by name or phone looks at the 200 newest matching orders. If the page says that the order has no delivery or pickup, open the order: it may not be paid yet.

An order opens as one page with its steps on top. A delivery has four: **Check the order, Pack the goods, Send it out, Deliver to the customer**. A pickup has three: **Check the order, Set the goods aside, Hand over to the customer**.

1. Read what the page asks. It shows the goods, the customer and the address, and says who has the goods now.
2. Do it. Then press the one filled button, which says what is true afterwards, such as **The goods are packed**.
3. The page says that it is saved and opens the next step of the same order.
4. When you are done with the order for now, the page offers the next one.

| You want to | Do this |
|-------------|---------|
| Look at an earlier step | Click it. Looking changes nothing |
| Go back because something was recorded by mistake | Open the step, choose **This was a mistake: do this step again**, and press **Go back to**. Once the goods have left the shop, you also write what was wrong. The customer gets no email about it |
| Record that the customer was not there | **It could not be delivered**, with the reason. The page then asks you to call the customer |
| Record a delay, or cancel | **Something else happened** |
| Return to the list | **Back to Delivery Work** at the top. Your list, page and place are kept |
| Stop in the middle | Just stop. The order is at the same step for you or a colleague |

Good to know:

- Only what is pressed is recorded. Opening, reloading or printing changes nothing.
- If a colleague changed the order while your page was open, nothing is saved. The page says what the order is now and repeats what you typed.
- "Packed" is for staff. The customer still reads **Processing**, and gets no email. Goods that come back must be packed again.
- The page warns when the order is not paid, was cancelled, or has no address or phone number.
- **More about this order** holds tracking, the estimate, the charge, the history and **Correct status**.

---

### When the parcel goes to a station

Some Delivery Options end at a bus or parcel station and not at the customer's address. Whoever manages Delivery Options ticks **Ends at a bus or parcel station** on each of them. The tick is never set by itself, and it changes no price and nothing at checkout. It also works for orders that are already open. Then:

- **Check the order** asks whether you know the station. **Station, as the customer wrote it** shows the order note. If nothing is written, a warning says so: call the customer, and write the station in the customer's note on the order.
- After **It has left the shop**, the next button is **The station has the parcel**. The status is then In transit, and staff pages call it **With the station**.
- Record **The customer has the goods** only when you know it. Call the customer if you are not sure.
- The customer's page and the emails say **Estimated arrival at the station**, and never that a rider is on the way to their address.
- A rider sees **Take this to the station** and the button **The station has it**. The parcel then leaves the rider's list.

If staff or another system record **Out for delivery** all the same, it reads **On the way to the station**. The list of statuses, the history and the API keep the general names.

---

## Shipments menu

When shipment records are on, authorised staff see **Delivery Engine → Shipments**. It lists every delivery and pickup, finished ones too. For what has to be done now, use **Delivery Work**.

Use the list to search and open a shipment. The detail screen shows:

- shipment reference (for example `39737-D1`)
- WooCommerce order
- delivery address, and the phone number with **Call** and **WhatsApp**
- delivery option
- items and quantities
- original estimated delivery
- current estimated delivery, if later updated
- tracking fields, when present
- staff History

Use **Create shipment from order** when a legitimate order needs a shipment and one was not created automatically (typical for Cash on Delivery). Enter the WooCommerce Order ID, review the read-only preview, then confirm. Do not type delivery prices or regroup items.

---

## Today's deliveries

**Delivery Engine → Today's Deliveries** is the page to run a day from. It needs the same permission as **Shipments**. It is not in the version named at the top of this guide, but in versions after `1.0.0-m3.0-dev.11`.

Each delivery shows the address, the phone number with **Call** and **WhatsApp**, the area, the items, the customer's note, when it was promised, its status, and what the order still has to pay.

| Group | What is in it |
|-------|---------------|
| Late | The last promised day has passed. |
| Today | Promised for today, or already out with the rider. |
| No fixed day | The order has no promised date, or staff changed the estimate by hand. Decide yourself when it goes out. |

**Later days** and **Delivered today** have their own tabs. Pickups are not here: they are under **Delivery Work**. Under each status is a link to the next step of that delivery.

A normal day:

1. If the page says that cash on delivery orders are not in the list yet, press **Check new orders** and check them first.
2. Choose an **Area** if one rider takes one area.
3. Tick the rider's deliveries and press **Print list**. Only the ticked ones are printed. With nothing ticked, all are.
4. When the goods leave, tick them, choose the status and press **Change status**.
5. When they are handed over, tick them again and choose **Delivered**. For a failed attempt, choose **Delivery attempt failed** and write the reason.

Good to know:

- Up to 50 deliveries can be changed at a time. The allowed steps are the same as on the shipment's own page, so **Processing** goes to **Dispatched** before **Out for delivery**. A delivery that cannot take the step stays as it is, and the message names it.
- Every change sends the same customer email as a single change does. Tick with care: an email cannot be taken back. Cancelling and corrections stay on the shipment's own page.
- **WhatsApp** opens a chat with a first sentence typed in. Nothing is sent until you press send. The button is missing when the country code of the number is not certain. When a customer wrote two numbers, both buttons use the first.
- "Not paid yet" is the amount for the **whole order**. If the order has several deliveries, it is shown on each: collect it once.
- A printed list holds customers' names, addresses and phone numbers. Take it back from the rider and destroy it.

---

## Delivery report

**Delivery Engine → Delivery Report** shows how deliveries went: orders, late deliveries, failed deliveries and delivery income. It needs **Manage shipments**, and is not in versions before `1.0.0-m3.0-dev.28`. Delivery income is only shown to people who may see WooCommerce reports.

1. Choose a period: a button such as **Last month**, or **Other dates**, two dates and **Show**. The dates are the days on which the orders were placed.
2. Read the sentence at the top and the four cards. **Period before** shows the same figure for the period before. Then look under **Worth a look**: it lists what is still open, with a button for each order. To see how a figure is counted, open it under **All figures and how they are counted**.
3. To check a figure, press **Download the orders behind them** and add up its column.

The report is only as good as what staff record. Set shipments to **Delivered** on the same day, and use **Delivery attempt failed** when nobody was there. "No data yet" means that nothing was recorded, not that the figure is zero.

---

## Riders

**Delivery Engine → Riders** gives each rider their own list on their phone. The page is there only after an Administrator turns on **Riders and their phone page** in Settings. It needs **Manage shipments**, and is not in versions up to `1.0.0-m3.0-dev.13`.

1. **Add rider**: name and phone number. A rider needs no login.
2. Open the rider and press **Make a link**. Choose 1 day unless there is a reason for longer. Press **Send on WhatsApp** and send it to that rider only.
3. Under **Deliveries without a rider**, tick the deliveries, choose the rider and press **Give to this rider**. You can also do it on the shipment's own page.
4. When the goods leave, change the status to **Dispatched** or **Out for delivery**. Only then does the rider see the address and phone number. Before that they see the order number.
5. When the rider comes back, open them, count the money and press **I received …**. If the amount is wrong, press **Correct** first.

What the rider can do on the phone:

| Button | What happens |
|--------|--------------|
| Call, WhatsApp | Opens a call or chat with the customer. |
| I am on my way | The status becomes **Out for delivery**. |
| Delivered | The status becomes **Delivered**. For cash on delivery the rider first says how much cash they got: all, less or nothing. |
| Could not deliver | The status becomes **Delivery attempt failed**, with the reason in the shipment's history. |

Good to know:

- These changes send the same customer emails as when staff make them.
- The cash is what the rider **says**. It never marks an order as paid or completed. Do that yourself, as you do now.
- A delivery fee agreed after the order that is paid at the door is part of the amount the rider collects.
- An order that is not paid and is not cash on delivery shows "Payment is not confirmed", without a Delivered button. The rider calls you.
- If an order was cancelled while the rider is out, their page says **Do not deliver**.
- A delivery moves to another rider until cash is recorded for it. After that it stays with the rider who has the money.
- A delivery you set to **Delayed** hides the address again until you change it back.
- **Phone lost, or link sent to the wrong person: press Stop this link at once.** A new link also ends the old one.
- When a rider leaves, untick **Delivers for the shop**. To remove their details, also replace the name and clear the number.

---

## Parcel labels

Labels to stick on parcels, for deliveries, bus station parcels and store pickups. The buttons are there only after an Administrator turns on **Printed parcel labels** in Settings, under Advanced settings. They need **Manage shipments**, and are not in versions up to `1.0.0-m3.0-dev.17`.

1. Open the labels, in one of three places. **Today's Deliveries**: tick the deliveries and press **Print labels**. With nothing ticked, all of them are printed. **Riders**: open a rider and press **Print labels** for their open deliveries. **A shipment**, also a pickup: press **Print label**.
2. Choose the paper: A4 with four labels, or a label printer with 100 × 150 mm labels. This computer remembers it.
3. For one shipment in several boxes, enter the **Number of parcels**. The labels then say "Parcel 1 of 3" and so on.
4. Press **Print**. In the print window choose the same paper, 100% size and no margins.

Good to know:

- "Not paid yet" is the amount for the whole order at the moment of printing. If the customer pays afterwards, print the label again.
- What is inside is left out, so that nobody is tempted by it. Tick **Print what is inside** if you need it. The customer's note is left out too, because everybody who holds the parcel can read it.
- The square code opens the shipment on a phone that is signed in to the shop. For anyone else it opens the login page.
- A cancelled shipment or order gets no label. The page names it.
- A label holds a customer's name, address and phone number. Destroy the ones you don't use.
- The plugin does not remember which labels were printed.

## Returns

Goods that come back: after a delivery or pickup, or because a delivery failed or was refused. The page is there only after an Administrator turns on **Returns** in Settings, under Advanced settings. It needs **Manage shipments**, and is not in versions up to `1.0.0-m3.0-dev.19`.

**A return moves no money by itself.** A person always confirms a refund.

**A customer asked for it online?** Then the return is already there, under **Requests from customers** on the Returns page. Read why, choose how the goods come back and press **Accept the return**, or write why not and press **Refuse the request**. The customer reads your message. Then go on with step 3. This is there from `1.0.0-m3.0-dev.64`, if an Administrator turned it on.

1. Open the shipment and press **Record a return**. Enter how many of each product come back, the reason and how they come back. A message at the top says until which day the customer may return the order, if the shop's policy has a number of days.
2. Write to the customer in **Message to the customer**, for example when you will collect the goods. Write everything that is not for them in **Note for staff**.
3. When the goods travel, press **They are on the way back**. You can skip this step.
4. When they arrive, count and check them. Open the return under **Delivery Engine → Returns**, enter how many arrived and their condition, and press **The goods arrived**.
5. Decide what happens. To give money back, use **Give money back** (from `1.0.0-m3.0-dev.64`): choose the goods, press **Work out the refund**, check the amount and confirm. Read whether the payment method sends the money or **you must pay the customer yourself**, as with Mobile Money by hand and cash. You also choose there whether the goods go back into stock. If you made the refund on the WooCommerce order, or for a replacement, use **Finish the return** instead.

Good to know:

- The customer sees the return with their order in My Account, and on the delivery status page: the status, the goods, who pays for the way back and your message. They get an email at each step only if customers can ask for returns online in your shop. Otherwise, call them.
- For a parcel that could not be delivered, also set the shipment to **Returned to store**. The return reminds you.
- When a customer refuses the onward price at a station, choose that reason. If the shop has the rule, the return tells you to give back everything they paid, the delivery included.
- You can record a return after the last day, or for goods that the policy leaves out. The page warns you, and the decision is yours.
- A finished or cancelled return can't be opened again. Its notes can still be corrected. A cancelled one frees its items for a new return.
- Marked as arrived by mistake? Press **Marked by mistake: the goods are not here**. It is refused when the goods that had not arrived are in another return by now. Cancel that one first.
- The policy that customers read is on the same page, and so are the lists of reasons and ways back, from `1.0.0-m3.0-dev.24` on. Only people with the right to change delivery settings can change them ([how](../operations/OPERATIONS_GUIDE.md#returns)).

---

## Needs Attention

**Needs Attention** is the operational inbox. Opening it does **not** clear a task.

Shipment-related rows can include:

- Cash on Delivery order awaiting shipment creation
- delayed shipment
- pickup that the customer has not collected in 7 days
- order cancelled after the shipment already progressed
- refund that needs a physical fulfilment review

**Refused checkouts** can be listed at the top: the plugin stopped customers from ordering. See the [admin guide](02-COMPLETE-ADMIN-GUIDE.md#page-needs-attention).

Each shipment row should take you to the WooCommerce order and/or the shipment, as permitted.

A task disappears when the underlying work is done (for example the COD shipment is created, the delayed shipment is recovered, or the shipment is cancelled or delivered according to the existing rules). Do not look for a separate “dismiss” button for a correctly completed task. Only refused checkouts have one, **Mark as checked**.

The **Needs Attention** menu badge counts these unresolved operational items. It is **not** the same as the **Shipments** activity badge.

---

## Status meanings

| Status | Meaning for staff |
|--------|-------------------|
| Awaiting fulfilment | The delivery shipment exists and is waiting to be worked. |
| Processing | Staff are preparing the shipment. |
| Dispatched | The shipment has been sent. |
| In transit | The shipment is on the way. |
| Out for delivery | The rider has it and is on the way to the customer. |
| Delivery attempt failed | The rider tried and could not hand it over. Write the internal reason. |
| Returned to store | The goods are back at the store. Send them again (Processing) or cancel. |
| Ready for collection | Pickup only. The goods are set aside and the customer may come. |
| Collected | Pickup only. The customer has the goods. |
| Delayed | The shipment is late or blocked and needs attention. |
| Delivered | The shipment is complete. |
| Cancelled | The shipment will not be fulfilled. |

Saving a tracking number does **not** by itself change status.

---

## Normal status progression

Typical happy path:

**Awaiting fulfilment → Processing → Dispatched → In transit → Delivered**

**Out for delivery** can come between Dispatched or In transit and Delivered.

Pickup path: **Awaiting fulfilment → Processing → Ready for collection → Collected**. Choose Ready for collection only when the goods are really set aside, not when the order is paid.

The store keeps a pickup for 7 days, counted from the last time it was marked Ready for collection. The shipment page shows the last day, and so does the customer's email. The day after, the pickup appears in **Needs Attention**: call the customer. Nothing is cancelled automatically. If the customer asks for more time, press **Keep for 7 days from today** on the shipment page and tell the customer the new day, because no email goes out. The row then leaves Needs Attention until the new day passes.

At collection, check the order number and the name on the order. Ask for an ID card only for expensive items. If someone else collects, the customer must have given you that person's name first.

**Delayed** can appear when the shipment is late; recover it to a progressed status when movement resumes.

Use the buttons of the step on the shipment's page: [Delivery work, step by step](#delivery-work-step-by-step). Do not invent a status.

Marking **Dispatched** fills in today as the dispatch date, which the customer sees on the order. If you typed a date before, yours stays. Correct a wrong date under the tracking details.

**Delivered**, **Collected** and **Cancelled** are finished outcomes for ordinary work.

---

## Emails to the customer

If an Administrator turns on **Email customers about their delivery** in Settings, the customer gets an email when staff record Dispatched, Out for delivery, Delivered, Delivery attempt failed, Delayed or Ready for collection. In transit, Collected, Cancelled and corrections send nothing.

Record a status only when it has really happened: the email goes out straight away and cannot be taken back. The internal reason is never in the email. The public note is shown in the Delayed and Delivery attempt failed emails, so check it before you save the status.

An Administrator can change the subject, heading and main message, or switch off a single email under **WooCommerce → Settings → Emails**.

The **Contact phone number** in Settings appears in the Delivered, Delivery attempt failed and Ready for collection emails. While it is empty, those emails only ask the customer to reply, so someone must read the replies.

---

## Delayed workflow

If a shipment is **Delayed**:

1. It appears in **Needs Attention**.
2. Investigate the real fulfilment problem.
3. When it is moving again, change status using the supported recovery action (for example back to **In transit**).
4. The delayed Needs Attention row clears when the shipment leaves Delayed.

Do not leave Delayed as a parking status for finished work.

---

## Correction workflow

Authorised staff may **correct** a status when the recorded status is wrong (for example the parcel was already delivered).

A correction **requires an internal reason**.

Customers see the corrected status. They must **never** see the internal correction reason.

---

## Tracking

Enter, when you have them:

- public carrier display name
- tracking number
- a safe tracking URL (`http` or `https` only)

Customers get **Track shipment** only when:

1. shipment records are on
2. customer tracking links are on. While they are off, the tracking form says so, and customers see only the carrier and the number
3. the stored URL is a safe http/https link

No URL, or an unsafe URL, means **no** customer Track button.

This release does **not** poll carriers or update tracking automatically.

---

## Original vs current estimated delivery

- **Original estimated delivery** is what the customer was given at checkout. It stays on the record.
- **Current estimated delivery** may be updated later if the operational estimate changes. Pick the **New date**, and the customer reads the day with its date, such as Monday 28 December 2026. For more than one day, write it in your own words, with the dates. Words without a date are saved with a warning.

Updating the current estimate does **not** overwrite the original. Customers may see that the estimate was updated. Internal reasons stay internal.

---

## Prepaid / online automatic creation

For a prepaid or online-paid Delivery Engine order, confirmed WooCommerce payment creates the delivery shipment automatically.

Confirmation means WooCommerce payment complete, or a persisted paid date. A “paid-looking” order status is **not** enough on its own.

Automatic creation uses the historical order delivery groups. It does **not** reread today’s product configuration.

An order that is set to **Completed** before a shipment exists gets **no** automatic shipment. Completed means finished, so there is nothing left to prepare. This holds for Cash on Delivery too. If the goods still have to go out, create the shipment from the Order ID. The exception is a shop where the payment itself completes the order: the shipment is created then.

---

## Cash on Delivery workflow

Cash on Delivery is a real fulfilment job even when payment has not been recorded yet.

1. The customer places a COD order. Thank You is normal.
2. WooCommerce may mark the order Processing. Delivery Engine does **not** automatically create a shipment while payment is unconfirmed (`date_paid` empty).
3. **Needs Attention** shows an action-required row: Cash on Delivery order awaiting shipment creation.
4. Staff open the order in **Delivery Work**, under **New**, or from Needs Attention.
5. The page is filled from the **saved order delivery details**. Staff check them. They do not re-enter delivery prices or options.
6. **The order is right: start packing** creates the shipment and opens the next step. The COD Needs Attention task clears.
7. If payment is recorded later, Delivery Engine must **not** create a second shipment.

Do **not** mark the order paid just to force a shipment. Do **not** expect automatic COD creation.

---

## Delivered completes the order (optional)

**Settings → Delivered completes the order** is off by default. An administrator decides. While it is off, staff complete orders in WooCommerce as before.

When it is on, recording **Delivered** or **Collected** also sets the WooCommerce order to **Completed**, if all of this is true:

- the order is **Processing** and its payment is confirmed;
- every shipment and pickup record of the order is closed;
- every product line was delivered or collected, apart from refunded pieces.

WooCommerce then sends its own “order completed” email, next to any delivery email. The order gets a note that says why it changed.

These stay open for staff: Cash on Delivery orders whose payment is not confirmed, orders with a service or another line without a shipment, store pickups while pickup records are off, and orders where a cancelled shipment was not refunded. A **correction** to Delivered does not complete the order, and correcting a delivery later does not open the order again.

---

## Manual shipment creation from Order ID

On **Delivery Engine → Shipments**:

1. Enter the WooCommerce Order ID.
2. Choose **Find order**.
3. Read the preview (order, customer, payment method, destination summary, historical delivery option, items, groups).
4. Confirm only if the preview is the right historical job.

Rules:

- One shipment per eligible historical **delivery** group.
- Store Pickup groups are skipped, unless pickup records are turned on.
- Creating the same order twice does **not** create a duplicate shipment.
- If the shipment already exists, the screen shows it.

Staff need shipment permission. A direct URL or form post cannot bypass that.

---

## Pickup behaviour

Store Pickup is not a delivery shipment.

- Pickup-only orders do not get a delivery shipment task.
- A mixed order (pickup + delivery) creates a shipment only for the genuine delivery group.

Do not invent a pickup shipment so the counts “look even.”

If an Administrator turns on **pickup records**, each pickup gets its own record, numbered with **P** (for example 50386-P1), and staff mark it Ready for collection and Collected. A pickup has no carrier, tracking or dispatch date.

---

## Air and Sea as separate shipments

International Air and International Sea are different delivery groups.

If one order has both, staff should see separate shipments, for example:

- `39744-D1` — Air
- `39744-D2` — Sea

Work each shipment on its own. Do not merge them by hand.

---

## Cancellation handling

WooCommerce owns the order cancel. Delivery Engine follows conservatively:

- If the shipment has **not** been dispatched yet, cancelling the WooCommerce order can automatically cancel that shipment.
- If the shipment is already **Dispatched**, **In transit**, **Delayed**, or **Delivered**, the shipment status stays. **Needs Attention** asks staff to review the physical goods.

Do not pretend a parcel already in transit was never sent.

---

## Refund handling

WooCommerce owns the refund money. Delivery Engine never changes what the customer paid for shipping. The box **Delivery information** on the order shows the charge as it was paid, with **Refunded from the delivery charge** and what is left below it. For that, enter the refund on the shipping line. A refund of another line, or of no line, is shown as **Refunded on the whole order**.

- **Full item-quantity refund** of every item on a not-yet-dispatched shipment → that shipment can be auto-cancelled.
- **Amount-only refund** (money refunded, no refund line quantities) → shipment status stays. **Needs Attention** asks for a physical fulfilment review.
- **Partial quantity**, mixed, or unclear refunds → status stays; review required.
- **What to pack after a partial refund or an edited order** → open the delivery in **Delivery Work**. "Goods" shows what the order has now, with the earlier number beside it: `1 × Tape (was 3)`. Pack that. If goods were added to the order after the shipment was made, the page names them. They are on no shipment, so ask whoever changed the order whether they go along.
- **Any refund after dispatch / in transit / delivered** → do not auto-cancel. Review required.

Never treat “order status = refunded” or a refund amount alone as proof that the physical goods were returned. Record that under [Returns](#returns).

---

## Staff identity and History

Shipment History records who did the work.

Staff events should identify a unique person, for example:

**Jane Love (Staff · User #3)**

If several people share a first name, the WordPress user ID still distinguishes them. System-created events show **System**.

The human name may link to the WordPress user edit screen only when the current user is allowed to edit that account. History does **not** show staff email or login on purpose.

Customers never see staff names or user IDs.

---

## Badges

**Needs Attention badge**  
Counts unresolved operational tasks (including COD awaiting shipment creation, delayed shipments, cancel-after-progress, and refund review). Opening the page does **not** clear the count. Completing the work does.

**Shipments activity badge**  
Shows that there is new shipment activity the **current user** has not reviewed yet. Opening Shipments acknowledges it for that user only. It does not clear another person’s badge. It is not the same as Needs Attention.

Unauthorized users must not see operational counts.

---

## Permissions

Administrators keep full access.

Other roles are granted in **Settings → Access**:

- **Manage shipments** — open Delivery Work, Shipments, Today's Deliveries, the Delivery Report, Riders and Returns, see customers' addresses and phone numbers, view detail, save tracking, create a shipment from an order
- **Update shipment status** — change status, for one or many, corrections, current ETA

A person who can view shipments must not change status unless update permission is granted. Hiding a menu item is not security; the server still checks permission.

---

## What staff must never change

Do **not**:

- edit the amount the customer already paid for shipping
- rewrite historical order delivery details to match today’s product settings
- invent free shipping
- expose supplier, origin, Logistics Profile, Rate Card, internal cost, or private notes to customers
- show internal correction reasons on customer pages
- mark a COD order paid just to create a shipment
- create a fake Store Pickup shipment
- merge Air and Sea into one shipment by hand
- call carriers or paste tracking from an unsafe `javascript:` link

---

## Historical order data is the authority

When a shipment is created — automatically after confirmed payment, or manually from an Order ID — Delivery Engine uses the **saved order snapshot**.

Today’s Site-wide Defaults or Product Exceptions do **not** rewrite that historical job.

Past orders keep what the customer bought. Change future settings on Site-wide Defaults or Product Exceptions, not on old orders.

---

## Customer View Order

Customers may see **Delivery shipments** as one card per shipment, with status, current estimate, items, tracking number, and **Track shipment** when allowed.

They must **not** see:

- staff identity
- supplier / origin / Logistics Profile / Rate Card
- internal cost
- private notes
- correction reasons
- delivery group ids or other technical identifiers

WooCommerce **Order Again** is a separate store action. The Delivery shipments section sits below it and must not be confused with it.

### Following a delivery without signing in

If **Settings → Delivery status page** is on, customers can also open **Follow your delivery** from their emails, or type their order number with the email address or phone number on the order. They see the same cards and each recorded step with its time. A step you correct is no longer shown.

If a customer says the page does not find their order, check the order number and the email address or phone number **on the order**. The page closes 90 days after the last change. Never send one customer's link to another person.

---

## Related training

- Everyday home and golden rules: [00 — Start here](00-START-HERE.md)
- Each menu, including how to do the work: [12 — How to use each menu](12-SETUP-CONFIGURE-AND-TEST.md)
- Administrator configuration: [02 — Complete Administrator Guide](02-COMPLETE-ADMIN-GUIDE.md)
- Staff course (catalogue and checkout): [05 — Staff Training Manual](05-STAFF-TRAINING-MANUAL.md)
- Shipment jobs as use cases: [03 — Use-Case Playbook](03-USE-CASE-PLAYBOOK.md) (use cases 20–30)
- Screen tour: [04 — Visual Walkthrough](04-VISUAL-WALKTHROUGH.md) section 19
