# Order confirmation by WhatsApp

After an order, the customer can press one button and send the shop a ready-written WhatsApp message, so staff can start on the order sooner. It is off by default. The owner asked for it on 25 December 2026.

This is a normal WhatsApp link. It needs no WhatsApp Business account, no access key and no contract with Meta, and it costs nothing per message. It is not the same as [the messages the shop sends about a delivery](WHATSAPP_MESSAGES.md).

State at 25 December 2026: built, and tried on a throwaway shop only (WordPress 7.2, WooCommerce 11.4.1, Storefront and Twenty Twenty-Five). See [what was and was not tested](#tested-and-not-tested).

## Turn it on

1. **Delivery Engine**, **Settings**, **Advanced settings**: find the order confirmation by WhatsApp.
2. Type the shop's WhatsApp number, with or without the country code, and tick the switch. Without a number customers see nothing.
3. Decide whether customers get the text field at checkout. It is on unless you untick it.
4. Change the heading, the short text, the button or the message if you like. An empty box, or the standard text, follows the shop's language.
5. Place a test order with a phone and press the button. Check that the chat that opens is the right one: the plugin can't tell whether a number is on WhatsApp.

**Activate Delivery Engine** does not turn this on, because the number has to be typed. WPML can translate texts the shop wrote itself.

## What the customer sees

| Where | What |
| --- | --- |
| Checkout, near the button that places the order | An optional text field for a message to the fulfilment team. Nothing opens WhatsApp here, so nobody leaves before the order is placed |
| Order-received page | The heading, the short text, the message, an extra text field and the button "Send Order Confirmation to Fulfilment via WhatsApp". What the customer typed at checkout is already in the message |
| The order in the customer's account | The same, as long as the order is pending, on hold or processing |

The button opens WhatsApp with the text typed in. **The customer still has to press send in WhatsApp.** The order is complete without it.

It is not shown for a completed, cancelled, refunded or failed order, for the separate order of [a delivery fee agreed later](DELIVERY_FEE_AFTER_ORDER.md), or to someone who may not see the order's delivery details.

## The message

These words are filled in: `{order_number}`, `{name}`, `{items}`, `{total}`, `{payment}`, `{delivery}`. A line whose words are all empty is left out. After ten products it says how many more there are.

The delivery line holds the option, the date and the town, or the pickup place. The street, phone number and email address are left out on purpose, because staff see them on the order.

## Rules for staff

- **A message is not proof of payment, or of an order.** The customer can change every word before sending, and anyone can write such a message. Open the order in WooCommerce and check its status and payment before anything is prepared or handed over.
- Never ask for a PIN, a password or a Mobile Money code on WhatsApp.
- A missing message is not a missing order. Go by the order list, never by WhatsApp.
- The plugin does not know whether a message was sent. WhatsApp doesn't say.

## How it is built

| Part | Where |
| --- | --- |
| Switch, number and texts | `OrderConfirmationSettings`: switch `enable_whatsapp_order_confirmation`, option `cetech_de_whatsapp_order_confirmation` |
| Message and link | `OrderConfirmationMessage`: `https://wa.me/<number>?text=<text>`, [as WhatsApp describes it](https://faq.whatsapp.com/5913398998672934) |
| Text from the checkout | `OrderConfirmationNote`: joined to WooCommerce's customer note, so staff see it on the order. A copy in the order field `_cetech_de_whatsapp_note` lets it be exported and erased |
| Pages | `WhatsAppOrderConfirmation`, with `assets/frontend/whatsapp-order-confirmation.js` and `whatsapp-checkout-block.js` |

The checkout text never blocks an order and changes no price. Without JavaScript the button still opens the message, but without the extra text. The plugin itself sends nothing to WhatsApp.

## Tested and not tested

Tried in a real browser at phone and desktop size: guest orders on the Classic and the block checkout, cash on delivery, bank transfer and pickup, the order-received and account pages for each status, another customer's order link, the settings form and a block theme.

**Not tested:** a real phone that opens WhatsApp, Paystack, WoodMart, WPML itself, a screen reader, and staging. The French is machine-made.

## The same button in other shops

For shops that are not WooCommerce, such as the storefronts on Medusa. A proposal: each team decides whether and when to build it.

1. **Two places.** An optional text field at checkout, at most 500 characters. The button only after the order is placed.
2. **Settings per shop, for its admin:** on or off (off at first), number, checkout field on or off, heading, short text, button and message. Nothing shows without a number. Keep the number in the shop's settings, not in a public repository.
3. **Link:** `https://wa.me/<digits with country code>?text=<URL-encoded text>`, in a new tab. Digits only: no `+`, zeros in front, spaces or dashes.
4. **Standard texts:** button "Send Order Confirmation to Fulfilment via WhatsApp"; short text "Send this confirmation to our fulfilment team on WhatsApp, so they can start preparing your order sooner."
5. **Message:** order number, name, products with quantities, total, payment method and whether the shop has recorded the payment, delivery or pickup choice with the town, and the customer's own text.
6. **Leave out** the street, phone number, email address, any payment code or transaction number, and any link that opens the order.
7. **Say "paid" only when the shop's own record says so.**
8. **Never** use it to ask for a payment. Sending confirms neither the order nor the payment, and the order must be complete without it.
9. **Save the text from the checkout with the order**, so staff see it even when the customer never presses the button. Include it when personal data is exported or erased.
10. **Show it only to the person who may see the order,** and not once the order is completed or cancelled.
11. **Several sellers in one order:** decide whose number is used before building.
12. **Every language of the shop,** a button that works with the keyboard, and at least 44 pixels high.
