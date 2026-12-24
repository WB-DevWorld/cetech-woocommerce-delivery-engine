# Delivery HQ: the central delivery service

One place that decides what delivery costs and promises, for every shop. Shops ask it; none of them works out a price. This is "Option A", chosen by the owner on 23 December 2026 and recorded by the ERPNext team as [ADR-0012](https://github.com/WB-DevWorld/CETECH-ERPNext/blob/main/docs/adr/0012-delivery-hq-connected-mode.md).

**State, 24 December 2026:** the rules, quotes, order records and signed calls are built and tested in memory. Nothing serves them over the web yet, nothing stores them, and nothing is deployed. It is not part of the 26 December launch.

## How it relates to the plugin

- This folder is **not in the plugin package**. The WooCommerce plugin, its checkout and its database are unchanged.
- HQ uses the plugin's own `DestinationZoneMatcher` and `RateQuoteEngine`, fed from a published rule set. There is one price engine, not two.
- No price, country, currency or area is written in code. They are data in the rule set (`src/Rules/RuleSet.php`, example in `tests/cases/rules.json`).

| Folder | What is in it |
|---|---|
| `contract/` | The contract clients build against, version 0.2 |
| `src/Contract` | Money, strict reading of input, refusals |
| `src/Rules` | The published rule set, handed to the engine's classes |
| `src/Quote` | Pricing a cart, and the choices for one product |
| `src/Record` | The frozen order record, the charge check, the status ladder |
| `src/Master` | Places, holidays and product facts sent by the Bridge |
| `src/Api` | Every call behind one method, with keys, roles and signatures |
| `src/Store` | What storage must do. The only version so far is in memory, in the tests |

Run the tests with `vendor/bin/phpunit --testsuite Delivery-HQ`.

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
| `snapshot_format` replaces `snapshot_version` | HQ's record uses the engine's field names but is not the engine's version 3 |
| `currency` may be sent to `/options`; `market` is gone from its answer | HQ has no markets yet |

## Left open on purpose

- **The selling company.** The ERPNext team will send the exact fields. Until then HQ refuses such a field.
- **Free delivery above an order value.** The engine has no active rule for it. Medusa's options have one today, so HQ cannot replace them before the engine gets it.
- **Promise dates.** HQ sends the promise as text only. The engine's date rules are not connected.
- **Regions and towns** are matched by the exact name in the rule set (capitals don't matter). The plugin's place list, with its other spellings, is not connected.
- **Offline quotes.** `/rule-sets/current` gives the rules, but no client prices from them yet.
- **The customer's name, phone and street** are not kept. `confirm` drops them until someone needs them and says for how long.

## Next

1. Storage and a web front for HQ, on an engine instance that is not a shop, with a way to publish a rule set.
2. One test shop connected on a test server.
3. The Bridge's client, then Medusa's shipping option.

Running HQ needs a server, which is a cost and so the owner's decision.
