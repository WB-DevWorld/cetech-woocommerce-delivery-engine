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
| Flooding public requests | 30 a minute for options over the API, 300 new place searches a minute per address | **VERIFIED** in code |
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
| Name, address, phone | WooCommerce order. A copy of the delivery address in the order's delivery record | With the order |
| The same name, address and phone on the staff pages Today's Deliveries and Shipment | Read from the order each time and not stored again. Seen by staff with **Manage shipments** | A printed list lasts until the shop destroys it. **WhatsApp** gives the number to WhatsApp when staff press it |
| The same name, address, phone and note on a rider's phone page, when `enable_rider_page` is on | Read from the order each time. Only the rider's own deliveries, and only from Dispatched until delivered | Not stored by the page, and browsers are told not to keep it |
| Riders: name, phone, their deliveries and the cash they report | Two tables of the plugin. The rider's name and message are also in the shipment history, which only staff see | No limit, and no WordPress tool covers it. When a rider leaves, untick them, replace the name and clear the number on the Riders page. The history keeps the name |
| Town and area | Session, order, delivery record | Session: until it ends. Order: with it |
| Saved shopping destination of a signed-in customer | User profile | Until removed. WordPress's export and erase tools cover it |
| Staff name on changes | Shipment history, audit log | No limit |
| Refused checkouts: reason, number, times, last reference. No customer details | One site option | Until staff mark them as checked |
| Network address | Counters that limit requests | 60 seconds |
| Delivery details of orders removed by a [clean start](CLEAN_START.md) | A file in `uploads/cetech-delivery-engine/clean-start/` (encrypted) | 30 days, or until an administrator deletes it on the Clean Start page |

The plugin sends nothing to CETECH or anyone else. GeoNames sees only the server that downloads a country file. Webhooks go only to addresses that staff add.

**Law (UNKNOWN, ask a lawyer):** in Ghana the [Data Protection Act, 2012 (Act 843)](https://ghalii.org/akn/gh/act/2012/843/eng@2012-05-18) applies to customer data, and a new bill was introduced in 2025. We could not confirm its state. Before going live, decide and write down: how long delivery records are kept, what the shop's privacy notice says about delivery, and who answers requests for access or removal. The plugin registers one eraser, for the saved destination only (**VERIFIED**). So erasing an order's personal data in WooCommerce probably leaves the address in the plugin's own order record (**INFERRED**, not tested).

## Rules for this public repository

- No keys, passwords, server addresses, accounts, customer data, prices of suppliers, business figures or private conversations. Not in code, documents, issues, pull requests or CI output.
- Use invented names and `example.com` in examples.
- Paste results, not raw output.
- If in doubt, leave it out and ask the owner.
