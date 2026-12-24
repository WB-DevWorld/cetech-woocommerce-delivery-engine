# Delivery HQ: the central delivery service

One place that decides what delivery costs and promises, for every shop. Shops ask it; none of them works out a price. This is "Option A", chosen by the owner on 23 December 2026 and recorded by the ERPNext team as [ADR-0012](https://github.com/WB-DevWorld/CETECH-ERPNext/blob/main/docs/adr/0012-delivery-hq-connected-mode.md).

**State, 24 December 2026:** the rules, quotes, order records, signed calls, storage and web address are built. They were tested on a throwaway WordPress site with a real MariaDB database. HQ is switched off until someone switches it on, and it is not deployed anywhere. It is not part of the 26 December launch.

## How it relates to the plugin

- This folder is **not in the plugin package**. The WooCommerce plugin, its checkout and its database are unchanged. HQ is a small WordPress plugin of its own, `cetech-delivery-hq.php`, for a site that is not a shop.
- HQ uses the plugin's own `DestinationZoneMatcher` and `RateQuoteEngine`, fed from a published rule set. There is one price engine, not two.
- No price, country, currency or area is written in code. They are data in the rule set (`src/Rules/RuleSet.php`, example in `tests/cases/rules.json`).

| Folder | What is in it |
|---|---|
| `contract/` | The contract clients build against, version 0.3 |
| `src/Contract` | Money, strict reading of input, refusals |
| `src/Rules` | The published rule set, handed to the engine's classes |
| `src/Quote` | Pricing a cart, and the choices for one product |
| `src/Record` | The frozen order record, the charge check, the status ladder |
| `src/Master` | Places, holidays and product facts sent by the Bridge |
| `src/Api` | Every call behind one method, with keys, roles and signatures |
| `src/Store` | What storage must do |
| `src/WordPress` | The real storage (seven tables of HQ's own), the web address and the commands |
| `tests/live` | A check that calls a running HQ over HTTP |

Run the tests with `vendor/bin/phpunit --testsuite Delivery-HQ`.

## Set it up on a test site

HQ needs WordPress, WooCommerce and the Delivery Engine plugin, all active, on a site that sells nothing. Never add it to a shop. The full steps for a server, with what the server needs, are in [INSTALL.md](INSTALL.md).

1. Put this folder in `wp-content/plugins/cetech-delivery-hq` and activate it. That makes HQ's tables and leaves HQ off.
2. Set `CETECH_HQ_SITE_SECRET` in `wp-config.php` to at least 32 random characters. It locks the clients' signing secrets in the database. If it is lost or changed, every client needs a new key.
3. Check and publish a rule set. `tests/cases/rules.json` is an example with made-up prices.
4. Add a client for each shop and one for the Bridge. The key and signing secret are shown once.
5. Switch HQ on.

```
wp cetech-hq rules check rules.json
wp cetech-hq rules publish rules.json
wp cetech-hq client add my_shop --role=shop --channels=my_shop
wp cetech-hq client add bridge --role=bridge --channels=my_shop
wp cetech-hq switch on
wp cetech-hq status
```

- The address is `/wp-json/cetech-de/v1/hq`. HQ refuses calls that do not come over HTTPS, except on a site whose `WP_ENVIRONMENT_TYPE` is `local` or `development`.
- `switch off` answers every call with 503 `hq_paused`, so clients use their fallback. `client revoke` stops one key at once.
- A published version cannot be changed. Publish a new version instead.
- Quotes that no order used are deleted after 30 days. Order records are kept.
- Deactivating or deleting HQ leaves its tables in place.
- `tests/live/check.php` checks a running test site. It needs `tests/cases/rules.json` published and a shop client for the channel `test_shop`. It writes data, so never point it at a real HQ.

## Who owns what

| Part | Team |
|---|---|
| HQ, this contract, delivery rules | Delivery Engine |
| Sending places and product facts, checking each order's charge, carrying statuses | Commerce Bridge |
| Packed weight and size, delivery class, where a product leaves from | PIM |
| Warehouses, holidays, dispatch, real delivery cost | ERPNext |
| A shipping option that carries HQ's quote | Medusa |

## Rules every client must follow

1. **Read `payable` before anything else.** Take the order only when it is `true`. A cart HQ cannot price has a total of `0.00`, and that does not mean free.
2. Keep `quote_id` and `cart_hash` with the order, and send both on `confirm`. Send `destination` and `lines` too, so HQ can see a cart that changed.
3. Ask again when the quote has expired or the cart, address or currency changed.
4. Give up after 3 seconds and use your fallback. Never show 0.00 because HQ did not answer.
5. Accept new fields in answers. HQ, on the other side, refuses fields it does not know in requests, so that nothing meant to change a price is ignored.

## Goods that need care: battery, flammable, dangerous, fragile, oversize

The Bridge can send these five marks with a product, as `flags`. `dangerous` means acid, poison, pressure or explosives. On their own they change nothing. A rule set can say what each mark means for delivery, in `flag_rules`:

```json
"flag_rules": {
  "flammable": {"never_offers": ["rider"]},
  "oversize": {"staff_quote": true}
}
```

- `never_offers` lists delivery offers that such goods never get. The next delivery offer on the product's list takes the place of a forbidden one. If none is left, the answer is `no_offer`.
- `staff_quote` means that staff have to price the delivery. The answer is `needs_staff_quote`.
- With several marks, every rule counts, so the strictest one wins.
- Collection stays possible. Send `pickup_allowed: false` for goods that can't be collected.
- A rule set with a misspelt mark, an unknown offer or a rule that forbids nothing is refused.
- A mark that is known to apply is always sent, also when nobody has answered the others.
- `flags: []` means that somebody looked and no mark applies. No `flags` at all means that nobody has said. Such goods get no mark's rule, unless their delivery class has `"needs_flags": true`: then delivery answers `missing_product_facts`.

Which goods may go by rider is the owner's decision. The example above is not a proposal.

## A product HQ can't read

One bad record in a product set doesn't hold back the others.

- HQ refuses only that product and takes the rest. The answer is 200.
- The answer always has a list `refused`, also when it is empty. Each entry has the `product_code`, a `code` for programs, the `field`, and a `reason` for people. The codes are `unknown_field`, `unknown_value` (such as a mark HQ doesn't know) and `invalid_value`.
- **The Bridge must read `refused` and show it to staff.** Nothing else says that a product was left out.
- A refused product answers `missing_product_facts`, for delivery and for collection, until a good record arrives. HQ never goes on with its old facts, because the value it could not read may be the danger.
- `created`, `updated` and `unchanged` don't count refused products.
- The whole set is still refused, and HQ keeps the last one, when the set itself is wrong: no source or date, older than the last one, a record without a `product_code`, the same code twice, or every product refused.
- Places and holidays are still refused as a whole set.

## Many pieces of the same goods

One bag of cement and sixty are the same product, but they don't travel the same way. A delivery class can have a highest number of pieces: `"max_pieces": 10`. Above it, delivery answers `needs_staff_quote` for those lines, and collection stays possible. Without a limit nothing is counted.

- HQ adds up all pieces of the class that leave from one origin, over every line of the cart that is to be delivered.
- A piece is one of what the customer orders. A box of 100 sold under its own code is one piece, and so is a half yard sold by the half yard.
- The number is the owner's decision. None is set.

## Free delivery from an order value

A price in the rule set can end at an order value: `"free_from": "500.00"` on a rate card, in the card's currency.

- When the goods cost that much or more, this price becomes `0.00`. Other offers keep theirs, so one can be free while another is not.
- The shop sends what the goods cost as `cart_subtotal`: the whole cart, after discounts, without delivery. That is what Medusa's rule counts today (`item_total`). HQ can't check the amount when it gives the quote. On `confirm`, send it again with `lines` and `destination`: a different total gives `cart_changed`.
- Without `cart_subtotal` the normal price is charged. The product page (`/options`) always shows the normal price, because it knows no cart.
- Goods without a price for delivery don't become free. `payable` stays the answer to read.
- A shop that promises free delivery only until a certain hour still tells its customers and staff so itself. HQ sends no dates yet.

The amount is the owner's decision. None is set; the one in `tests/cases/rules.json` is made up.

## Who sells, and who books the delivery charge

One order can hold goods of several companies. Two things say who is who, and neither changes a price.

- **`seller`** on a line, from the shop: the ERPNext Company name. A line without it belongs to the first name in the channel's `sellers`, if there is one. HQ doesn't check the name, so that a new company can't stop a checkout.
- **`charged_by`** on a group, from HQ: the company that books that delivery charge. HQ takes the first that fits:
  1. the channel's `delivery_company`;
  2. the company that owns the place the goods leave from, if it sells a line in the group;
  3. the seller, if all lines of the group have the same one.

**When none fits, `charged_by` is missing and the quote stays payable.** The price is right, and only the bookkeeping is open, so the customer goes on and staff choose the company. `rules check` and `rules publish` warn when a channel with several sellers has no `delivery_company`.

Send the same `seller` values on `confirm` as in the quote. The record keeps `seller` for each line and `charged_by` for each group. Tax stays with ERPNext. Whether a delivery company is set is the owner's decision. None is set.

## What changed from contract 0.2

| Change | Why |
|---|---|
| `seller` on a line, `charged_by` on a group | One order can hold goods of several companies |
| `cart_subtotal` is used, must be in the cart's currency, and is part of `cart_hash` | Free delivery from an order value |
| `confirm` may carry `cart_subtotal` | To see a goods total that changed after the quote |

## What changed from contract 0.1

| Change | Why |
|---|---|
| `payable` added to a quote | 0.1 answers an address outside every area with a total of 0.00, which a shop could show as free delivery |
| The signature also covers the method and path | In 0.1 a signed body could be sent again to a different quote or record |
| `confirm` may carry `destination` and `lines` | With only the hash that HQ itself gave out, `cart_changed` could never be found |
| `not_fully_priced` added to the mismatches; `quote_unknown` is a 404 only; `offline_quote_rejected` is left out until offline quotes exist | One meaning for each answer |
| `already_confirmed` (409) | One quote serves one order, and an order has one quote |
| `origin_id` added to product facts | Goods from two places are charged separately, and 0.1 had no way to say where a product leaves from |
| `generated_at` and `at` need an offset; an older or empty master set is refused | A late or failed send must not wipe newer facts |
| `dangerous` added to the marks in `flags` | Acid, poison, pressure and explosives had no mark. HQ refuses a product with a mark it doesn't know, so check that your HQ has it before you send it |
| `refused` added to the answer of `PUT /masters/{kind}`; a bad product no longer refuses the whole set | One bad record kept yesterday's facts for every product |
| `snapshot_format` replaces `snapshot_version` | HQ's record uses the engine's field names but is not the engine's version 3 |
| `currency` may be sent to `/options`; `market` is gone from its answer | HQ has no markets yet |

## Left open on purpose

- **Promise dates.** HQ sends the promise as text only. The engine's date rules are not connected.
- **Regions and towns** are matched by the exact name in the rule set (capitals don't matter). The plugin's place list, with its other spellings, is not connected.
- **Offline quotes.** `/rule-sets/current` gives the rules, but no client prices from them yet.
- **The customer's name, phone and street** are not kept. `confirm` drops them until someone needs them and says for how long.

## Next

1. A test server for HQ.
2. One test shop connected on a test server.
3. The Bridge's client, then Medusa's shipping option.
4. Screens for staff. Today everything is done from the server's command line.

Running HQ needs a server, which is a cost and so the owner's decision.
