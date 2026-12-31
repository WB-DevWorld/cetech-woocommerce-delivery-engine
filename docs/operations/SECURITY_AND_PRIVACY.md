# Security and privacy

What protects the shop and its customers today, and what is missing. From the code and settings on 24 December 2026. This is our own reading, **not an audit or a certificate**. How to report a weakness is in [SECURITY.md](../../SECURITY.md).

## What we protect

Customer addresses and phone numbers, prices at checkout, supplier and cost information, webhook secrets, and the ability to sell at all.

## Protections in place

| Threat | Protection | Status |
| --- | --- | --- |
| A shopper changes a price or option in the browser | Everything is calculated again on the server. A missing rate is refused | **VERIFIED**, unit and shop tests |
| Staff do more than they should | 18 separate capabilities. Admin actions check a nonce and a capability | **VERIFIED** in code. The [list](../reference/CODE_REFERENCE.md#capabilities-18) |
| Marketplace sellers reach delivery settings | WCFM sellers are always kept out | **HISTORICAL** test, September |
| One shopper sees another's place through a page cache | Pages with personal values are not cached | **VERIFIED** with WP Super Cache. WP Rocket still to check |
| Private supplier and cost data leaks | Left out of shopper pages, API, commands and logs. A guard checks API answers | **VERIFIED** in tests |
| Repeated or racing requests | Unique keys, row locks, idempotency keys | **VERIFIED**, race tests |
| Flooding public requests | 30 a minute for options over the API, 300 new place searches and 300 price answers for product and cart pages a minute per address. A shop whose proxy hides the shoppers' addresses raises the last one with the filter `cetech_de_storefront_options_per_minute`, because all shoppers then share it | **VERIFIED** in code |
| Another system's link leads staff to a false site | The button back to a calling system is shown only for an https address signed by this shop, given by somebody with the staff right to read the API. The link works for seven days, the note names the site, and the address stays in a cookie for eight hours. Nothing is stored in the database | **VERIFIED** in tests and a browser |
| A rider's link is guessed, changed or used too long | The link is signed with the site's own key, ends after 1, 7 or 30 days, and stops at once when staff stop or replace it or the rider leaves. After 30 wrong links in a minute, an address has to wait | **VERIFIED** in tests and on a throwaway shop |
| A rider sees or changes another rider's delivery | Every read and every button checks that the delivery is theirs. The answer is the same as for one that does not exist | **VERIFIED** in tests and on a throwaway shop |
| Forged webhooks | Signature and time on each message. Secrets are stored encrypted | **VERIFIED** in tests, not with a real receiver |
| SQL injection | Prepared statements, and a guard on the checkout connection that refuses unknown functions | **VERIFIED** in code |
| Secrets in the repository | GitGuardian on pull requests, `.gitignore`, and the documentation check | **VERIFIED**. A search of the current files on 24 December found no key or password |
| Changes to releases | Protected tags, checksums, builds from a named commit | **VERIFIED** |

## Gaps

| Gap | Risk | Suggested action | Priority |
| --- | --- | --- | --- |
| No outside security review | Unknown faults | One review of checkout, API and webhooks before switching the last two on | High |
| Dependabot alerts are off, Actions pinned by tag | A changed tool could reach the build | Turn alerts on. Pin Actions by commit | Medium |
| A rider's link works for whoever has it, and it is in the web server's access log | Someone else sees that rider's open deliveries until the link ends | Use one-day links. Stop the link when a phone is lost. Keep access logs private | Medium |
| Security scan of code (such as CodeQL for JavaScript, or a PHP scanner) is not run | Known patterns are missed | Add one in CI | Medium |
| The package carries most of `docs/` and `scripts/` to the shop | Shows internal records | Exclude them from the build | Medium |
| Old commits and early records hold a few server details | They help an attacker a little | Removed from current files. The owner decides about the rest | Low |
| One GitHub account does most work and can pass by the review rule | One stolen login is enough | Two-factor login, a second reviewer, an account of its own for automation | High |

## Personal data

| Data | Where | Kept |
| --- | --- | --- |
| Name, address, phone | WooCommerce order. A copy of the delivery address in the order's delivery record | With the order, or until [erased](#erase-export-and-keep-times) |
| The same name, address and phone on the staff pages Delivery Work, Today's Deliveries and Shipment | Read from the order each time and not stored again. Seen by staff with **Manage shipments** | A printed list lasts until the shop destroys it. **WhatsApp** gives the number to WhatsApp when staff press it |
| Tracking number and link, carrier, notes on a shipment | Shipment tables. For a short time also the stored answer to an API write | The same |
| Cart of a signed-in customer, with the address chosen for each product | User profile and session (WooCommerce) | Until ordered, emptied or erased |
| Whether the customer asked for WhatsApp messages: yes or no, when, and a one-way fingerprint of the phone number | WooCommerce order | With the order, or until [erased](#erase-export-and-keep-times) |
| What the customer writes at checkout for the fulfilment team, when `enable_whatsapp_order_confirmation` is on | In the customer note of the WooCommerce order, with a copy in an order field | With the order, or until [erased](#erase-export-and-keep-times) |
| The same name, address, phone and note on a rider's phone page, when `enable_rider_page` is on | Read from the order each time. Only the rider's own deliveries, and only from Dispatched until delivered | Not stored by the page, and browsers are told not to keep it |
| The same name, address and phone on a printed parcel label, when `enable_delivery_labels` is on. What is inside and the customer's note only when staff tick them | Read from the order each time and not stored. Needs **Manage shipments**. Browsers are told not to keep the page. The QR code holds no customer data, only the address of the staff page | On paper, until the parcel's owner or the shop destroys it |
| Order numbers, days, statuses and delivery money in the files of the Delivery Report. No names, addresses or phone numbers | Made when staff with **Manage shipments** press the button, and not stored. Money only with WooCommerce's right to see reports | In the downloaded file, until the shop destroys it |
| Riders: name, phone, their deliveries and the cash they report | Two tables of the plugin. The rider's name and message are also in the shipment history, which only staff see | No limit, and no WordPress tool covers it. When a rider leaves, untick them, replace the name and clear the number on the Riders page. The history keeps the name |
| Returns: which items came back, why and in what state, a message to the customer and a note for staff, when `enable_returns` is on | Two tables of the plugin. Seen by staff with **Manage shipments**. The customer sees their own return without the staff note and the state of the goods. The order's private notes name each step, without either text | Both texts until [erased](#erase-export-and-keep-times). The rest, without personal details, stays |
| What a customer writes with a request for a return, when `enable_return_requests` is on | A private field of the order, which WooCommerce's order API leaves out. Seen by staff with **Manage shipments** and by the customer, and sent to the shop in one email. Only the customer the order belongs to, or a person with the order's private link, can send a request, five for each order at most | Until [erased](#erase-export-and-keep-times) |
| Town and area | Session, order, delivery record | Session: until it ends. Order: with it |
| Saved shopping destination of a signed-in customer | User profile | Until removed. WordPress's export and erase tools cover it |
| Staff name on changes | Shipment history, audit log | No limit |
| Refused checkouts: reason, number, times, last reference. No customer details | One site option | Until staff mark them as checked |
| Email addresses of up to five staff who hear about refused checkouts, when entered in Settings. The last email is kept too, without an address and without customer details | Two site options | Until somebody empties the field. When a staff member leaves, take their address out. No WordPress tool covers it |
| A delivery fee agreed after the order: fee, note to the customer, pickup place, who answered when | WooCommerce order, and a second WooCommerce order for the fee with the same name and address | With the order |
| Network address | Counters that limit requests | 60 seconds |
| Delivery details of orders removed by a [clean start](CLEAN_START.md) | A file in `uploads/cetech-delivery-engine/clean-start/` (encrypted) | 30 days, or until an administrator deletes it on the Clean Start page |

The plugin sends nothing to CETECH. If the shop connects [WhatsApp](WHATSAPP_MESSAGES.md) and a customer asks for messages, WhatsApp receives the phone number, the order number and the link to the delivery status page. With the [order confirmation by WhatsApp](WHATSAPP_ORDER_CONFIRMATION.md), WhatsApp receives what the customer sends: order number, name, products, total, payment method and town. The plugin itself sends nothing there. The shop's privacy notice must say so. GitHub (for the CETECH place list) or GeoNames sees only the server that downloads a country file. Webhooks go only to addresses that staff add. A shop that [follows its company's days](COMPANY_DAYS.md) asks the ERPNext address that staff entered, with its key and without customer data.

**Law (UNKNOWN, ask a lawyer):** in Ghana the [Data Protection Act, 2012 (Act 843)](https://ghalii.org/akn/gh/act/2012/843/eng@2012-05-18) applies to customer data, and a new bill was introduced in 2025. We could not confirm its state. Before going live, decide and write down: what the shop's privacy notice says about delivery, and who answers requests for access or removal.

### The delivery status page

It is public, so it is built as if the link may be passed on:

- It shows item names, recorded steps with their times, the estimate, carrier, tracking and the note to the customer. Never a name, address, email address, full phone number, price, reason or staff note.
- The link holds a secret made from the order and the site's own key. It opens no other order and no WooCommerce page. If the site's keys are changed, old links stop working and the form still works.
- The form answers the same for an unknown order and for wrong details. It takes 5 tries a minute for one order number and 30 for one network address. The filter `cetech_de_delivery_status_tries_per_minute` changes the second, for a shop behind a proxy that hides its visitors' addresses.
- It closes 90 days after the last change to the order and its shipments, and when the customer's details are erased.
- Pages with an order are never cached, are hidden from search engines, and do not pass their address to other sites.

### Erase, export and keep times

**VERIFIED** on a throwaway shop, with orders in WooCommerce's own tables and as posts. `scripts/qualification/personal-data-erase.php` erases a test customer and then searches every table of the site for them. CI runs it.

| When | What happens to delivery details |
| --- | --- |
| Tools > Erase Personal Data | The address, recipient, tracking details and notes go, the two texts of a return, and the saved cart and destination. The option, price, dates and status stay. **Orders are included only when WooCommerce > Settings > Accounts & Privacy > "Remove personal data from orders on request" is ticked.** It is off in a new WooCommerce |
| WooCommerce removes or anonymizes old orders (its own keep times, same page) | The same |
| An order is deleted for good, by staff or when WooCommerce or WordPress empties the trash | Its shipments with their items, history and promised dates go, and its returns, collection days and rider entries. It also leaves the Delivery Report. **There is no undo except a backup.** An order in the trash keeps everything. While a rider holds cash for the order that was not handed in, the records stay, and only the customer's details go. An order deleted directly in the database is not noticed: everything stays |
| The keep time in Delivery Engine > Settings > Advanced > Data tools is over | The same details go, and the order keeps its own address. It counts from the last change to the order, its shipments and its returns, and skips an order with an unfinished shipment or return. **It starts at "Keep them", which removes nothing.** The owner chose 5 years and 3 months for the CETECH shop. Only administrators can change it. It runs with WooCommerce's daily clean-up |
| Tools > Export Personal Data | WooCommerce's order export also has the delivery address and recipient, tracking, the customer note, and returns with the message to the customer. Staff notes are left out |

What stays, on purpose:

- The audit log and the events for other systems, also of a deleted order. They hold order numbers and codes, not the customer's details. No event tells other systems that an order was deleted.
- The name of the shipping line, as WooCommerce saved it. It can name a town.
- The code that joins a shipment to its part of the order. It holds a shortened one-way hash of the address, no readable detail.
- Backups, emails already sent, a clean start file, and what another system read through the API or a webhook. The shop must deal with those itself.
- What other plugins keep. On a shop with order tables, old code that calls WooCommerce's `set_address()` on an order leaves a second copy that WooCommerce's own eraser misses. This plugin doesn't call it.

## Rules for this public repository

- No keys, passwords, server addresses, accounts, customer data, prices of suppliers, business figures or private conversations. Not in code, documents, issues, pull requests or CI output.
- Use invented names and `example.com` in examples.
- Paste results, not raw output.
- If in doubt, leave it out and ask the owner.
