# WhatsApp messages about deliveries

**State:** built and switched off. No message has ever been sent. Tried on a throwaway shop with WhatsApp's answers simulated, never with WhatsApp itself.

A customer can ask for WhatsApp messages about one order on the delivery status page, and stop them there. The shop then sends one message each time staff record one of the six statuses below. The status emails go out as before.

## Before it can be switched on

The shop's owner has to do these. They need a business identity and a payment card, so nobody else can do them.

1. Create a WhatsApp Business account in Meta Business Suite and verify the business.
2. Add a phone number for sending. Use one that is not already in the WhatsApp or WhatsApp Business app.
3. Add a payment method. [WhatsApp charges for each delivered message](https://developers.facebook.com/documentation/business-messaging/whatsapp/pricing), at the rate for the customer's country. Ghana is in "Rest of Africa". Since 1 October 2026 these messages are charged even when the customer wrote to the shop first.
4. Submit the six texts below as [message templates](https://developers.facebook.com/documentation/business-messaging/whatsapp/templates/overview) in WhatsApp Manager and wait for approval.
5. Create a system user with the permission `whatsapp_business_messaging` only, and a permanent access token for it.
6. In **Delivery Engine → Settings**, open **Advanced settings** and enter the *phone number ID* and the access token, and switch on "Let customers follow their delivery" and "WhatsApp messages about shipment status". Type the token there yourself. Never send it by email or chat.
7. Place a test order with your own phone number, ask for messages on the delivery status page, and record "Dispatched".

## The texts to submit

Category **Utility**, language **English** (`en`), variables by **name**. The names must match exactly. For the samples WhatsApp asks for, use `1234` and the address of your delivery status page.

| Name | Text |
| --- | --- |
| `cetech_delivery_dispatched` | Your order {{order_number}} has left our store. Follow it here: {{status_link}} You can stop these messages on that page. |
| `cetech_delivery_out_for_delivery` | Your order {{order_number}} is with the rider and on the way to you. Please keep your phone close. Follow it here: {{status_link}} You can stop these messages on that page. |
| `cetech_delivery_delivered` | We’ve recorded your order {{order_number}} as delivered. If you didn’t receive it, please contact us. Details: {{status_link}} You can stop these messages on that page. |
| `cetech_delivery_failed_attempt` | We tried to deliver your order {{order_number}} but couldn’t. Please contact us to arrange another attempt. Details: {{status_link}} You can stop these messages on that page. |
| `cetech_delivery_delayed` | Your order {{order_number}} is delayed. We’re sorry about the wait. You don’t need to do anything right now. Details: {{status_link}} You can stop these messages on that page. |
| `cetech_delivery_ready_for_collection` | Your order {{order_number}} is ready for you to collect. Please bring your order number and the name on the order. Details: {{status_link}} You can stop these messages on that page. |

The texts live in `src/Application/WhatsApp/WhatsAppMessages.php`. A change there needs a new approval at WhatsApp first.

## Rules built in

- **No answer means no.** Nothing is sent unless the customer pressed "Yes, message me on WhatsApp" for that order. A new phone number on the order needs a new answer.
- **No rider message for a station.** When the Delivery Option ends at a bus or parcel station, "Out for delivery" sends no message, because the approved text speaks of a rider on the way to the customer.
- **Stopping always works,** also while the connection is broken. Every message says where to stop.
- **What WhatsApp receives:** the phone number, the order number and the link to the status page. No name, address or price.
- **No second try.** An unclear answer may mean the message arrived, and each one costs money. The order notes say what happened.
- **A copy of the shop sends nothing.** The connection works only on the site address it was saved on.
- **Stored:** the answer, its time, the version of the wording, and a fingerprint of the phone number, on the order. It is in the customer's data export and is removed when their data is erased. The access token is stored encrypted.

## Not built

- A tick box at checkout. Customers are asked on the status page only, so that checkout stays as it is.
- Reading replies. A customer who writes "stop" in WhatsApp is not heard by the plugin. Staff who see such a reply open the customer's status page and stop the messages there.
- Knowing whether a message was delivered or read. The plugin only knows that WhatsApp accepted it.
