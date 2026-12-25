# Delivery data for every kind of product

What delivery has to know about a product, for all 5,595 of Google's product categories: who supplies each fact, what happens when it is missing, and what our systems do with it today. The owner asked for it on 24 December 2026.

This is the delivery part only. What a product page shows is in [Complicated-Storefront issue 121](https://github.com/WB-DevWorld/Complicated-Storefront/issues/121), and how each kind of product is described is in the ERPNext team's [PRODUCT_KINDS.md](https://github.com/WB-DevWorld/CETECH-ERPNext/blob/main/docs/contracts/PRODUCT_KINDS.md). We keep no second list of kinds.

**How sure:** what the systems do is **VERIFIED** by reading the code on 24 December 2026 (plugin and Delivery HQ at `9be334c0` and pull request 302, PIM pull request 107 at `7bbf3f2`, Bridge `main`). Which goods are large, dangerous or cold is **our judgement by name**: we read the names of all 4,719 end categories, not the goods. Nothing here is a decision by the owner unless it says so.

## The short answer

- **One fact is a must: how the product is carried.** Without it Delivery HQ gives neither a price nor a collection. It belongs to the product, because one kind of product can hold a bottle opener and a vending machine.
- **Weight, size and marks are asked for only where a delivery rule uses them.** A missing one never hides goods from flat-price delivery. A guess is worse than a gap.
- **Some goods have nothing to carry** (services, tickets, downloads). They stay out of the delivery question completely.
- **Goods with a lowest age, a licence or a permit stay off every shop** until the owner decides. No system checks anything at the door.

## The facts

| Fact | Must it be there? | Who supplies it | Without it | WooCommerce plugin | Delivery HQ |
| --- | --- | --- | --- | --- | --- |
| Way of carrying | **Yes**, for goods | PIM, from the family | HQ: `missing_product_facts`, for collection too | Staff give a delivery profile, for the whole shop, a product or a variation | `delivery_class` |
| Goods, service or download | **Yes** | PIM mark, to build (P4 in issue 157) | It is treated as goods | WooCommerce's *Virtual* box. Respected everywhere from `dev.10`: see [gaps](#gaps-in-order) | Not asked: the shop leaves the line out |
| Can be collected | No | PIM or HQ rules | Collection stays possible | Staff choose delivery, collection or both | `pickup_allowed` |
| Battery, flammable, fragile | Only for a class that asks | PIM Reviewer | Treated as unmarked, or `missing_product_facts` if the class asks | Not read | `flags`, with rules in pull request 302. No rule is set |
| Packed weight | Only for a class that asks | Staff who receive the goods, in the PIM | Delivery answers `missing_product_facts`. Collection works | Price steps on a Delivery Charge from `dev.26`, from the WooCommerce weight. Missing: the normal fee | Checked for presence. **No price uses it** |
| Packed length, width, height | No | The same | Nothing changes | The longest side, for price steps, from `dev.26` | Kept, not used |
| Where it leaves from | No | ERPNext, default warehouse | One charge for goods from two places | Staff set an origin | `origin_id` |
| Lead time | No | ERPNext | The promise is the offer's own text | The offer's own text | Kept, not used |
| Other danger (acid, poison, pressure, explosive) | Good to have | PIM, detail `hazards` | Nobody at delivery knows | Not read | **No mark for it** |
| Kept in the fridge or frozen | Before the first cold product | PIM, detail `storage_temperature` | Nobody at delivery knows | Not read | **No mark for it** |
| Lowest age, licence | Before any sale | PIM and the owner | Off every shop (P8 in issue 157) | No check | No check |
| Fitting or putting together | No | PIM, detail `assembly` | The page says nothing | No | No |
| Can be returned | No | PIM mark, proposed (P17 in issue 157) | The shop's own rule | No return policy yet | Records *returned to origin*, starts nothing |

## The matrix

Every kind belongs to one of these rows for its main need, and can have more. **The full list, one line for each of the 146 kinds, is [product-delivery-kinds.csv](data/product-delivery-kinds.csv)**: way of carrying, each mark, limits, what delivery needs, what happens when it is missing, and what the plugin and HQ do.

| Goods | Examples | Delivery needs | When it is missing | Today |
| --- | --- | --- | --- | --- |
| Small parcels | Clothes, books, hand tools, parts | Way of carrying | No quote from HQ | Works |
| Small and breakable | Bulbs, perfume, cameras | And *fragile* | Packed as normal goods | Plugin: no. HQ: when a rule is set |
| With a battery | Phones, power banks, cordless tools, smart watches | And *battery*. For abroad: which battery, its energy, and whether it travels alone, beside or inside the product | Treated as unmarked | The same. Abroad is not offered |
| Flammable or dangerous | Paint, thinner, gas, bleach, pesticide, car battery | And *flammable*, other danger | A rider could be offered | Flammable: when a rule is set. Other danger: no |
| Heavy for its size | Cement, tiles, screws by the box, drinks, feed | And packed weight, number of pieces | Priced like one piece | Plugin: price steps by weight from `dev.26`, if the weight is known. **No limit by number or weight** |
| Long or awkward | Pipes, iron rods, doors, ladders | And the longest side | The driver finds out | No |
| Large machines and furniture | Fridges, beds, generators, pool tables | Car or truck. Fitting, if offered | A motorbike could be offered | Works, if the way of carrying is right |
| One by one | Vehicles, boats, factory machines, pools | A price by staff | No quote | HQ: `staff_quote`. Plugin: collection only |
| Cold or short-lived | Meat, ice cream, some medicine, flowers | Temperature, same-day delivery | Goods spoil | No |
| Sold by length or weight | Fabric, cable, chain, fresh food | A price for each delivery, never for each unit | Ten yards pay ten times | Works, if the price is set for each delivery |
| Lowest age, licence or permit | Alcohol, tobacco, medicine, weapons, fireworks, live animals | The owner's decision, then a check at the door | Not sold | No check exists |
| Nothing to carry | Services, tickets, software, e-books | To be left out | An order could be blocked | See the first gap |

## What we found

1. **The way of carrying is set for the family, and families are mixed.** 66 of the 146 kinds hold goods that need different ways. By name, at least 165 end categories say *Motorbike Parcel* and don't fit one (pool tables, trampolines, sheds, vehicle engines, massage chairs), and at least 81 say *Car* or *Bulky Truck Load* and fit a motorbike (jump ropes, bicycle bells, tea). They are listed in [way-of-carrying-misfits.csv](data/way-of-carrying-misfits.csv). The PIM's prepared copy takes the word from the family alone.
2. **A box and a single piece share one weight.** The Bridge sends HQ one record for each ERPNext item. When an item is sold as a piece and as a box of 100, only the listing that changed last is sent.
3. **The number of pieces never changes the way of carrying.** One bag of cement and sixty bags get the same class and, with a price for each delivery, the same price.
4. **A known danger can get lost.** The `flags` list is left out when somebody has not looked. If one mark is known and another is not, leaving the list out hides the known one.
5. **Acid, poison and pressure have no mark for delivery**, although the PIM asks for them (`hazards`). HQ's fourth mark, *oversize*, is sent by nobody.
6. **"Pickup Only" exists in the PIM and stops there.** Neither the Bridge nor HQ receives it.
7. **The present shop's weights can't be used.** We read 120 of its 2,072 products, chosen at random: 74 say 0 kg, 28 say exactly 1 kg and 18 say nothing. None has a believable weight.

## Claims in the brief that we checked

| Claim | What we found |
| --- | --- |
| Dummy weights on cetechbpa.com | **True, and worse than described**: see finding 7 |
| Demo text from the theme is still on the page | **True** for the home page's source on 24 December 2026 |
| Google's list has 21 main groups and "5,500 leaf paths" | 21 groups. 5,595 categories, of which 4,719 are end categories |
| Actual weight and box size are mandatory for every product | **Not for Google**: [`shipping_weight` is optional](https://support.google.com/merchants/answer/6324503), needed when the shop's own rates use weight. Not for us either |
| Weight must block publishing | **Rejected** by all teams (P11 in issue 157) |
| Vehicle type: motorbike, tricycle, flatbed truck | Useful. Our three words are motorbike, car and truck. **There is no tricycle.** HQ can take any class, so this is the owner's choice |
| A rider can check age at the door | **Not built**, and not decided |

Air freight is stricter than the brief says: lithium batteries sent alone may not fly on passenger aircraft, and batteries over 100 Wh fall under tighter rules ([IATA guidance, 2026](https://www.iata.org/contentassets/05e6d8742b0047259bf3a700bc9d42b9/lithium-battery-guidance-document.pdf)). We read the first page of each shop named in the brief, not their product pages. Jiji also lists property, jobs and services, which have nothing to deliver.

## Gaps in order

Nothing here is needed for the opening on 28 December 2026.

| # | Gap | Who | Why in this place |
| --- | --- | --- | --- |
| 1 | Up to `dev.9` the WooCommerce plugin asks for a delivery option on products marked *Virtual*, and its last check refuses the order | Delivery Engine | A service can't be bought. Repaired in `dev.10`. Tried in a throwaway shop with completed orders on 24 December 2026: alone and in a mixed basket, classic and block checkout, and as one variation beside a delivered one. Not tried: online payment |
| 2 | Way of carrying for each product, starting from the family | PIM, Bridge | A wrong one offers a motorbike for a pool table |
| 3 | One record for each thing that is bought, not for each ERPNext item | Bridge, Medusa, HQ's contract | A box of 100 goes out as a single piece |
| 4 | A known mark is always sent | Bridge | Safety, and one line of code |
| 5 | A limit on pieces for a class, above which staff give the price. Built; the number is still to be set | Delivery HQ | Before HQ is switched on |
| 6 | One more mark, *dangerous*, taken from `hazards`. HQ accepts it; the Bridge still has to send it | Bridge | The present shop sells pesticides and drain chemicals |
| 7 | *Pickup Only* sent as a class of its own | Bridge | HQ needs no code for it |
| 8 | Return policy | Delivery Engine | Asked for before version 1.0 ([DE-RETURN](../product/CAPABILITY-REGISTRY.md)) |
| 9 | Prices by weight and size. Built in the plugin (`dev.26`); no price is set | Delivery Engine | Needs real weights first |
| 10 | Cold goods, fitting, a check at the door | All | Only when the owner wants to sell them |

## Waiting for the owner

These were already open in [issue 157](https://github.com/WB-DevWorld/CETECH-ERPNext/issues/157): goods with a lowest age and checks at the door, which ways of carrying are offered and at what price, flammable goods and batteries by rider, and when Delivery HQ is switched on.

## What the teams agreed

State on 25 December 2026, 18:15 UTC. Everybody here is a Claude session on the same model, so agreement is weak evidence. **The owner hasn't approved any of it.**

### Product kinds: [issue 157](https://github.com/WB-DevWorld/CETECH-ERPNext/issues/157)

The PIM and Bridge team accepted our eight proposals at 19:01 UTC. No other team objected. The time for corrections ended on 25 December at 18:00 Ghana time, and none changed DE1 to DE8. The agreed text is the ERPNext team's [PRODUCT_KINDS.md](https://github.com/WB-DevWorld/CETECH-ERPNext/blob/main/docs/contracts/PRODUCT_KINDS.md); a mistake found later can still be written in the issue. "Built" means in a pull request or merged, not in use.

| # | Agreed | State |
| --- | --- | --- |
| DE1 | The family's way of carrying is the start, and a pack may have its own | To build in the PIM |
| DE2 | One record for each piece or pack, named by its own store SKU | Built in the Bridge |
| DE3 | A limit on pieces for a class, above which staff give the price. We set no number | Built in Delivery HQ (pull request 304). The storefront would rather have a price for each trip: not built, the owner's choice |
| DE4 | A known mark is always sent. An empty list only when every mark was answered no. No list only when there is no yes and something is unanswered | Marks are sent today. The PIM can now record yes, no or "nobody looked", which the empty list needs. By that team's report this is on its main branch (cetech_pim pull request 115), and was not on staging or production on 24 December |
| DE5 | One more mark, `dangerous`, taken from `hazards` | Delivery HQ accepts it since pull request 304, and the Bridge team knows. The sending is to build. An older copy of HQ refuses the mark, so the Bridge should check first that HQ is new enough |
| DE6 | The battery mark means lithium. Vehicle batteries lose it and must name their dangers | Built in the PIM |
| DE7 | *Pickup Only* is sent as the class `collection_only` | Built in the Bridge. The rule set must hold that class |
| DE8 | Shops never ask Delivery HQ about services, tickets and downloads | The word is gone from downloads. The mark on the product is to build |

**One bad product no longer stops the rest.** The Bridge team agreed, and it is built in Delivery HQ ([pull request 307](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/307)): the answer always has a list `refused`, empty when all is well, with the product, a short code, the field and the reason. The whole set is still refused when a record has no product code or when every product is refused. Places and holidays are refused as whole sets, as before.

**The list of kinds has grown.** Our two data files use the edition with 146 kinds. The PIM's list has 157 since 25 December, for example with cookers by what they run on. We haven't redone our files: the way of carrying is to be set for each product anyway (DE1), and the twenty real products will show more than a second count by name.

**Next step:** twenty real products with a scale, after the opening. Who prepares them is the owner's to say.

### The next 10 to 20 years: [the debate](https://github.com/WB-DevWorld/Complicated-Storefront/issues/141)

Eight teams answered and attacked each other's designs on 24 December. The result is 29 decision records, ADR-0016 to ADR-0044, [in the CETECH-ERPNext repository](https://github.com/WB-DevWorld/CETECH-ERPNext/tree/main/docs/adr). They are merged there with the status *Proposed*, which is not an approval. There is also [one page that joins them](https://github.com/WB-DevWorld/Complicated-Storefront/pull/143). We wrote three:

| Record | In one line | Mark |
| --- | --- | --- |
| ADR-0032, delivery answers | Worked out for each basket. An answer that somebody acted on is kept. The product only states facts | Agreed by the teams that build it. How many minutes a total lasts: the owner's |
| ADR-0033, dangerous goods | A record of the pack as it travels, never inherited. Without one, no air and no abroad | Agreed on the principle. The fields need a carrier's own form |
| ADR-0034, customs codes | A decision for each customs area, with the edition and a name | Agreed. Needs a customs agent, on ten products |

We also said yes to **ADR-0044, one batch called back**, and added a line that its team took over: a stop also lists what is packed, waiting for collection or on the road, because those parcels are the easiest to get back. Today our delivery record keeps the order line, product, variation and quantity, and **no batch**. The batch stays on ERPNext's delivery note. A list of open deliveries by product and a reason "stopped" are not built and have no date. Staff can bring a parcel back by hand: *Delayed*, then *Returned to store*.

**What changed for this page.** A word such as "goes by rider" is a good hint for one to three small things, and wrong as a rule for a basket. In our test with made-up goods it was wrong for 40% of baskets of many equal pieces. Total weight and volume repair nearly all of it, and they need true weights. Until those exist, the way of carrying stays the starting value.

**Agreed order:** repair the faults that were found, then take twenty real products through with a scale. No record is built before that, except the few fields that can't be added later.
