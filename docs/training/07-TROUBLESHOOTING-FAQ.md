# Troubleshooting FAQ (staff)

**Audience:** Everyday staff and administrators  
**Version:** 1.0.0-rc.12 (schema 6)  

Use this guide first. Do **not** edit PHP, run SQL, clear Redis globally, change the database by hand, install Code Snippets, change Nginx, or use SSH. Those steps belong only in the [Technical Support Appendix](09-TECHNICAL-SUPPORT-APPENDIX.md).

Geography deep guides: [14](14-LOCATION-PACKS-AND-GEOGRAPHY.md), [15](15-DELIVERY-AREAS-AND-COVERAGE-GROUPS.md).

---

## Why can't I select a city/locality?

WooCommerce can show Country and Region without a Location Pack. Locality search needs pack-backed city/town data **where WooCommerce does not already supply those places**. Training after RC.12 had **0** packs and no pack-backed locality data — expected, not a crash. Ask an administrator to install the Ghana (or other) pack only if customers must pick those deeper towns, then wait for **Ready**.

---

## Why do I see Country/Region but no Locality?

Same as above. Country-wide delivery can still work without forcing a locality. Changing Country clears Region and Locality; changing Region clears Locality.

---

## Why is a country, region or town missing on the product page?

The product page lists only places in your active Delivery Areas. Check that the area is active and covers the place, and that **WooCommerce → Settings → General** ships to the country. Regions and towns follow a change within two minutes; clear the page cache for the countries. The cart's address editor lists every place. More: [what shoppers see](14-LOCATION-PACKS-AND-GEOGRAPHY.md#customer-cascading-location-what-shoppers-see).

---

## Does installing a Location Pack create delivery prices?

No. Packs are a directory of places. Prices live on **Delivery Engine → Delivery Charges**. Teaching example GH₵30 is a charge, not a pack.

---

## Why does the system say review required?

The upgrade could not **safely prove** which canonical place old text (for example `"Accra"`) meant. Data was **not** destroyed. The plugin refused to guess. Install/verify the Location Pack, click **Match older areas now**, open the Delivery Area, confirm geography, tick **I checked these places and they are right**. Saving other fields will not clear the warning. Do not delete the area.

---

## Why did my old city rule not migrate automatically?

Without a usable locality pack the engine cannot prove `"Accra"` equals a specific canonical locality. Training: Accra and Kumasi became unmapped city / review-required after RC.11 → RC.12 for that reason.

---

## Why is my pack stuck on Importing?

Large imports continue in background batches. Refresh later. Use **Continue or try again** once to resume. Do not click rapidly. If Progress never moves, escalate with a screenshot of the row (status, progress, last error). Do not paste passwords.

---

## What does Continue or try again do?

It resumes pending, importing, or failed pack work (or retries the current dataset). It is not a price tool and not “reset geography.”

---

## Why is a broader area winning?

**Priority** uses **lower numbers first**, then geographic specificity. The special Accra area must have a lower number than Greater Accra general (example 8 vs 25) and must be usable (active, not review-required). Smallest area does not automatically win.

---

## What does priority mean?

A business ordering number on the Delivery Area. Lower = checked first when more than one area can match. Set it deliberately.

---

## Why is postcode hidden?

Postcode is shown/required only where relevant. Hidden often means “not needed,” not a defect.

---

## Can I delete the legacy rules after migration?

Do not delete Delivery Areas or charges to “clean up” review-required coverage. When canonical coverage is active, leftover old conditions are **compatibility evidence only**. Removing every coverage group requires an explicit confirmation so the engine does not silently fall back to hidden legacy conditions.

---

## Why is an excluded locality still receiving another broader Delivery Area?

Exclusions apply **inside that Coverage Group**. Another Delivery Area can still match. Use **Test an address** → Also matches.

---

## Why are two delivery services both available?

Two Delivery Options are assigned and both have charges for matching areas. That can be correct (Standard and Same Day).

---

## Why doesn't pickup appear on this product?

Pickup needs an In Store (or explicitly customized) path, an active Store pickup option, and a Pickup Location. Location Packs do not create pickup. International products do not offer pickup. Warehouse products stay on local delivery.

---

---

## Needs Attention (product listed, or Preview not Ready)

**What it means:** A required delivery value is missing or incomplete for this product or variation.

**Check first:**
1. Open **Delivery Engine → Needs Attention**.  
2. Open the product **Delivery** tab and **Preview Delivery**.  
3. Confirm Site-wide Defaults cover that fulfilment type (options, method, estimate).  
4. Confirm a Delivery Charge exists for the option + customer area.

**Safe fixes:**
- Complete Site-wide Defaults, or customize only the fields that must differ.  
- Prefer **Use Site-wide Default** / **Use Product Setting** when the level above is already correct.  
- Save, then re-check Preview. The product should leave Needs Attention when the setup is usable.

**Escalate when:** Preview still shows Needs Attention after defaults and the product Delivery tab look complete.

---

## No delivery option appears on the product page

**What it means:** The customer cannot choose delivery for that product/variation.

**Check first:**
- Correct product/variation selected?  
- Preview Delivery for that item?  
- Product published and visible?  
- For variable products: has a variation been selected?

**Safe fixes:**
- Complete setup until Preview is **Ready**.  
- Confirm Delivery Options are assigned (inherited or set here).  
- Ask an administrator to confirm Settings still show delivery choices on product pages.

**Escalate when:** Preview is Ready but the shop page still shows no options.

---

## The customer pressed "Add to cart" and it kept turning

The delivery options for the chosen place were still loading. The button waits for them, for at most 15 seconds, and then adds the product. If there is more than one new option, the page shows them and the customer chooses first.

If this happens often, the site is slow. Tell support which product and what time.

---

## Wrong delivery option appears

**What it means:** Options do not match what you expected for this product/variation.

**Check first:** Site-wide vs Product vs Variation; which layer Preview says is in use.

**Safe fixes:**
- Change the correct layer (do not fight inheritance by editing the wrong level).  
- Customize Delivery options only on the product/variation that must differ.  
- Save and Preview.

**Escalate when:** Options still wrong after the correct layer is updated. Remember International allows Air and/or Sea only.

---

## Delivery charge does not appear at checkout

**What it means:** WooCommerce is not showing the shipping fee for the customer’s choice.

**Check first:**
- Customer selected a Delivery option on the product?  
- Cart still shows that choice?  
- Destination matches a Delivery Area with a Delivery Charge for that option?

**Safe fixes:**
- Re-select delivery on the product and return to cart/checkout.  
- Ask an administrator to confirm Delivery Charges and that **Delivery** is enabled on the WooCommerce shipping zones where this plugin should operate. Rest of the World is optional unless leftover addresses are intentionally supported. Click-by-click: [12 — How to use each menu](12-SETUP-CONFIGURE-AND-TEST.md#how-to-add-the-delivery-shipping-method-in-woocommerce).  
- If the Delivery Area uses **State / Region**, run **Test an address** with the checkout name (for example `Greater Accra`) **and** with WooCommerce’s short code (for example `AA`). Both should name the same area. Do not rewrite the area unless the test still fails.

**Escalate when:** Selection is present but the fee is missing or $0 unexpectedly. Missing configuration must never silently become free shipping. Store pickup at **0.00** is allowed and is not a missing charge.

---

## Checkout says delivery pricing is not available (especially with pickup)

**What it means:** Mixed Delivery + Pickup, or Blocks checkout, may have been misread as a missing rate. Pickup at 0.00 is valid.

**Check first:** Is one item Delivery and another Store pickup? Does the Delivery line have a real fee? Is the pickup line FREE / 0.00?

**Safe fixes:** Re-select each item’s option on the product page. Confirm Delivery Charges for the delivery option + area. Do not copy charges onto every city to “make Air work.”

**Escalate when:** A genuine delivery item (not pickup) still has no fee after Preview is Ready and a charge exists.

---

## Test an address shows more than one Delivery Area

**What it means:** **Primary match** is the most specific area. **Also matches** are broader areas (for example a region around a city). Nested overlap is normal.

**Check first:** Region name and short code (`Greater Accra` and `AA`) still name the same areas.

**Safe fixes:** Leave nested city-in-region as designed. Price the option on the broader area if cities should inherit that option. Do **not** duplicate the charge onto every city.

**Escalate when:** The more-specific area has an invalid charge for the selected option (should fail closed) or the wrong option is substituted.

---

## Product inherited a setting I did not expect

**What it means:** The product is using Site-wide Defaults because it has no different value of its own.

**Check first:** Product Delivery tab — does it say it has no special settings? Customize view — is the field **Use Site-wide Default**?

**Safe fixes:** Set a different value only for fields that must differ; otherwise update Site-wide Defaults intentionally (that affects all inheriting products).

---

## Variation inherited the parent (and that is surprising)

**What it means:** The variation was left on **Use Product Setting**.

**Check first:** Variation Delivery summary, parent product, Preview source.

**Safe fixes:** Customize This Variation for only the fields that must differ, or change the parent if all variations should change together.

---

## Variation should differ from parent

**Steps:** Open the variation → **Customize This Variation** → set a different value for only the fields that must differ → **Save Variation Delivery Settings** → Preview → check the product page after selecting that variation.

---

## Customer changed variation

**What it means:** Delivery choices refresh for the newly selected variation. The previous variation’s choice must not silently stay if it is invalid.

**Check first:** Select Variation A, note options; switch to Variation B; confirm options update.

**Escalate when:** Options do not refresh or an old invalid choice remains selectable at checkout.

---

## Multiple products show delivery / share a charge

**What it means:** Compatible items can share one delivery fee. Incompatible fulfilment paths are separated.

**Check first:** Cart shipping lines and each line’s delivery choice.

**Escalate when:** Two incompatible paths are charged as one, or two compatible paths are charged twice incorrectly.

---

## Delivery charge appears wrong

**Check first:** Selected option, Delivery Area, Delivery Charge amount, quantity, and whether items share one delivery fee. A live **250.00** (for example) can be a configured charge, not a quantity bug — confirm the Delivery Charge record.

**Safe fixes:** Confirm the charge for area + option with an administrator. Do not invent a manual $0 workaround.

---

## Customer sees fulfilment labels, a long description, or a duplicate shipping price

**What it means:** Customer pages should show only Delivery option + Estimated delivery (plus pickup extras when present).

**Check first:** You are looking at the live customer product / thank-you / email — not the staff order panel.

**Escalate when:** Customers still see fulfilment headings, generic “Delivery method: Delivery”, or a second shipping-price block.

---

## Order Delivery information missing

**Check first:** Open the order → look for **Delivery information**. Confirm the order was placed after delivery saving was enabled.

**Escalate when:** Paid orders that should have delivery details show none. Do not invent details on the order.

---

## I cannot find an old menu name

**What it means:** An older guide used a different name. Use the current everyday pages instead. Do not hunt for the old screen.

**What to do:**

| If the old guide says | Use this now |
|-----------------------|--------------|
| Delivery Settings / Default Settings | Site-wide Defaults |
| Product-Specific Settings | Product **Delivery** tab / Product Exceptions |
| Variation-Specific Settings | Variation Delivery summary → Customize This Variation |
| Delivery Offers | Delivery Options |
| Destination Zones | Delivery Areas |
| Rate Cards | Delivery Charges |
| (missing) Location Packs | **Location Packs** — geography directory; not a price |
| Delivery Settings Preview | Preview Delivery (from the product tab or Overview) |
| Legacy Delivery Rules | **Do not look for it.** Use Site-wide Defaults and the product **Delivery** tab. |

If the name is not in this table, stay on the everyday menu in [00-START-HERE](00-START-HERE.md) and ask an administrator.

---

## I cannot find Shipments in the menu

**What it means:** Shipment records are off until an Administrator turns them on.

**Check first:** Ask an administrator whether **Keep shipment records** is on in **Delivery Engine → Settings**.

**Safe fixes:** Administrators follow playbook use case 20. Ordinary staff should not turn Settings on or off.

**Escalate when:** The setting is on but authorised staff still cannot see **Delivery Engine → Shipments**.

---

## Cash on Delivery order has no shipment

**What it means:** Delivery Engine does not create a shipment automatically while payment is unconfirmed. That is expected.

**Check first:** **Needs Attention** for “Cash on Delivery order awaiting shipment creation.” If the shop uses another pay-at-the-door method, an administrator ticks it under **Settings → Basic settings → Orders → Cash on Delivery methods**.

**Safe fixes:** Authorised staff create the shipment from the Order ID after reading the preview. Do **not** mark the order paid just to force a shipment. See playbook use case 24.

**Escalate when:** The preview looks right but creation fails, or a second shipment appears after later payment.

---

## An order says "fee agreed after your order"

**What it means:** There was no delivery price for that place, so the customer ordered first. The delivery waits until a fee is agreed.

**Check first:** **Delivery Engine → Delivery Fees**. The order is under "Waiting for a fee from you" or "Waiting for the customer".

**Safe fixes:** Work out the delivery cost, tax included, and send it with a short note. If the customer answers by phone, write the answer down on the same page. If they collect, choose the Pickup Location there. Do **not** change the shipping line of the order.

**Escalate when:** The customer wants neither, or wants money back. The plugin never refunds: a person who may refund does it in WooCommerce. See [the guide](../operations/DELIVERY_FEE_AFTER_ORDER.md).

---

## Customer has no Track shipment button

**What it means:** The button appears only when shipment records are on, customer tracking links are on, and a safe `http` or `https` tracking address is saved.

**Check first:** Settings (administrator), then the shipment tracking URL.

**Safe fixes:** Save a safe tracking URL. Do not paste an unsafe link.

**Escalate when:** All three conditions look true and the customer still has no button.

---

## Escalation checklist (give support)

- Product / variation / order IDs  
- What the customer sees (option name + estimate, or the problem)  
- What you already tried  
- Exact wording of Ready / Needs Attention  
- Plugin version shown in WordPress (**1.0.0-rc.12** expected)
