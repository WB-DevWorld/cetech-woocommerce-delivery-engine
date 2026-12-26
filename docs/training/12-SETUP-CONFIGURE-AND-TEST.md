# Setup, configure, and test

**Audience:** Administrators and authorised configuration staff  
**Plugin:** CETECH WooCommerce Delivery Engine **1.0.0-rc.12** (schema **6**)  
**Open:** WordPress admin left menu → **Delivery Engine** (location-pin icon)

This is the canonical operational sequence. Each section is one menu or one test. You do **not** need PHP, databases, or plugin architecture.

**Everyday rule:** Install the place directory you need, describe where you serve, then set prices and product rules. Most products should inherit Site-wide Defaults.

Teaching example used below: Ghana Location Pack → Delivery Area **Greater Accra Selected Cities** → Coverage **Selected locations** Accra, Tema, Madina, Adenta → Standard Delivery → **GH₵30**.

---

## How to open the plugin

1. Log into WordPress admin.  
2. In the left menu, click **Delivery Engine**.  
3. If setup is not finished, you land on **Setup Guide**. If setup is finished, you land on **Overview**.  
4. The other plugin pages are listed under Delivery Engine. Click the name you need.

If a menu name is not in the list below, stop and ask an administrator.

### Menus you will use

1. Setup Guide (only while setup is incomplete, or from Settings later)  
2. Overview  
3. **Location Packs**  
4. Delivery Options  
5. Delivery Areas (Coverage Groups live here)  
6. Delivery Charges  
7. Pickup Locations  
8. Site-wide Defaults  
9. Settings  
10. Product Exceptions  
11. Needs Attention  
12. **Bulk Tools** (administrators / authorised catalog staff)  
13. Delivery Work, Today's Deliveries and Shipments (only after you turn that setting on; they then come first)

The product **Delivery** tab and **Preview Delivery** are plugin screens too. They live on the WooCommerce product editor, not in the left menu.

WooCommerce also needs this plugin’s shipping method, named **Delivery**, on a shipping zone. That step is not a Delivery Engine left-menu item. See **How to add the Delivery shipping method in WooCommerce** below.

---

## Before you configure geography

1. Confirm WooCommerce store country and currency. The Delivery Engine does not replace them.  
2. Decide whether you need **city/town** directory data WooCommerce does not already provide. You do **not** install every country’s Location Pack. Country/region coverage can use WooCommerce administrative geography without a pack.
3. Understand the pieces: Location Pack = directory of places; Delivery Area = business grouping; Coverage Group = which places qualify; Delivery Option = service; Delivery Charge = money.  
4. If this store upgraded from RC.11, expect some city rules to say **Review required** until a pack is **Ready** and you reconcile. Data was not destroyed.

Ghana is the training/reference market, not a product limitation.

---

## Recommended conceptual order (why this order)

1. Confirm WooCommerce / base store settings.  
2. Install / verify Location Packs **if** the business needs city/town directory data WooCommerce does not already provide.  
3. Create or review Delivery Options.  
4. Create Delivery Areas.  
5. Add Coverage Groups to those Delivery Areas.  
6. Configure Delivery Charges.  
7. Configure Pickup Locations where used.  
8. Configure global / product / variation delivery rules.  
9. Test in admin matcher tools (**Test an address**, **Check a delivery price**, **Preview Delivery**).  
10. Test the product page.  
11. Test cart.  
12. Test checkout.  
13. Place a safe test order (authorised only).  
14. Review snapshots / logs (order **Delivery information**; do not rewrite history).

**Why:** Charges need areas. Product rules need options. Customer tests need charges. A Location Pack is needed when you want city/town directory data WooCommerce does not already provide, or when old locality text needs reconciliation — not merely because a Coverage Group uses **Selected locations** or **Entire selected area except…**. Country/region coverage can use WooCommerce administrative geography without a pack. Skipping a needed Ghana pack is why upgraded Accra/Kumasi city rules sat on **Review required** on training.

**Setup Guide** can still build a first area and charge. After RC.12, still verify Coverage Groups and install packs before you rely on city pickers.

### First-time order (short)

**WooCommerce store settings** → **Location Packs** (if you need localities) → **Setup Guide** if showing, else **Delivery Options** → **Delivery Areas** + Coverage Groups → **Delivery Charges** → **Pickup Locations** (if pickup) → **Site-wide Defaults** → **Settings** → **add Delivery in WooCommerce shipping** → **Overview** → product **Delivery** tab and **Preview** → shop / cart / checkout → **Product Exceptions** / **Needs Attention** as needed → **Shipments** last. **Bulk Tools** is not part of first-time setup.

---

# 1. Setup Guide

**Menu:** **Delivery Engine → Setup Guide**  
After setup is complete, this leaves the left menu. Reopen from **Delivery Engine → Settings → Run Setup Guide Again**.

**What it is for**  
Builds the first store defaults, a first area, a first charge, then turns the engine on.

You can click **Save & finish later** on a step if you must stop. Come back to Setup Guide and continue.

## How to do Step 1 — Store Setup

1. Read **Store country** and **Store currency**. Delivery Engine does not replace WooCommerce here. If they are wrong, fix them in WooCommerce, then reload this step.  
2. Under **How will most products normally be fulfilled?**, click one card:  
   - **In Warehouse** — stored locally and delivered (best first choice for most stores)  
   - **In Store** — from a store; may include pickup  
   - **International** — Air and/or Sea only  
3. Click **Continue**.

## How to do Step 2 — Fulfilment Types

1. Under **Which fulfilment types does your store use?**, tick every type you really sell.  
2. First-time: tick **In Warehouse** only unless you truly need the others.  
3. Click **Continue**.

## How to do Step 3 — Site-wide Defaults

The subtitle looks like **Site-wide Defaults 1 of 1 — In Warehouse**. If you ticked more types, this step repeats.

### Create a Delivery Option here if the list is empty

1. Open **Create Delivery Option** (it may already be open).  
2. **Name:** type what customers should see, for example `Standard Delivery`.  
3. **Customer description:** optional. Skip it for now.  
4. **Estimated delivery:** `3–5 business days`.  
5. Leave **Active** ticked.  
6. Click **Create and select**.  
7. Tick the option in the list if it is not already ticked. You must have **at least one** ticked.

For International, use **Create Air or Sea Shipping option** and choose Air or Sea. Do not create a local option here.

### Fill the rest of this type

1. **Customer fulfilment:** In Warehouse is **Delivery only**. For In Store, choose Delivery only unless pickup is a real service.  
2. **Estimated delivery:** type `3–5 business days` if empty.  
3. If you offer pickup, add a pickup location on this step (name, address, city, ready time) and select it.  
4. Click **Save In Warehouse Default & Continue** (the button uses the type name).

## How to do Step 4 — Towns, Areas, Charges & Holidays

### Load the town list

1. Under **Town list**, click **Load the town list for Ghana** (the button names your store country).  
2. It loads in the background for a few minutes. Continue with the setup meanwhile.  
3. When it is finished, this step says **Ready** and how many places were loaded.

You can pass this without loading. Customers can then choose a region but no town. For another country or your own file, use **Location Packs** (section 3A).

### Add an area

1. Open **Add Delivery Area**.  
2. **Area name:** `Local delivery`.  
3. **City or region (optional):** leave blank the first time so it matches the whole store country.  
4. Click **Save area**.

### Add a charge

1. Open **Create Delivery Charge**.  
2. **Charge name:** `Standard local delivery`.  
3. Choose **Flat amount per delivery**.  
4. **Amount:** `25.00` (or your real fee).  
5. **Delivery option:** Standard Delivery.  
6. **Delivery area:** Local delivery.  
7. Click **Create charge**.  
8. Click **Continue**.

### Add the holidays

1. Under **Holidays**, type a date and a name, or click **Fill in Ghana’s public holidays**.  
2. Choose for each day: **No deliveries** or **Deliveries available**. Until you choose, there are no deliveries that day.  
3. Click **Save holidays**. You can change the list later under **Delivery Engine → Holidays** ([how it works](../operations/HOLIDAYS.md)).

## How to do Step 5 — Apply to Products

1. Read the counts (**Will use the defaults** / exceptions that are **Not changed** / **Needs review**).  
2. Click **Save & Apply Site-wide**.  
3. This does **not** copy frozen values onto every product. Exceptions stay.

## How to do Step 6 — Finish

1. If **WooCommerce shipping** is **Action needed**, click **Configure WooCommerce Shipping** and follow **How to add the Delivery shipping method in WooCommerce** (after Settings in this guide). Come back here and refresh until it says **Ready**.  
2. If you see **Activate Delivery Engine**, click it.  
3. Click **Go to Delivery Overview**.  
4. If the shop uses the **WoodMart** theme, ask an administrator to switch off its own **Estimate delivery** feature in the theme settings. Otherwise customers see two different delivery dates. On the live shop, the owner decides first.

**Check:** Overview is the everyday home. Setup Guide is gone from the left menu. Preview on a normal product is **Ready**.

---

# 2. Overview

**Menu:** **Delivery Engine → Overview**

**What it is for**  
Your daily home. It does not save settings.

## How to use it

1. Click **Delivery Engine → Overview**.  
2. Read the banner. It tells you if customers can use Site-wide Defaults.  
3. Note the primary fulfilment type.  
4. If Needs Attention is not zero, click through and fix those rows (section 12).  
5. Use the shortcuts when you need Defaults, Exceptions, or Preview.

**Check:** You can say “delivery is ready” or “this still needs work.” You did not change Advanced switches here.

---

# 3. Delivery Options

**Menu:** **Delivery Engine → Delivery Options**

**What it is for**  
The public names customers choose. Checkout uses this name on the shipping line.

## How to add an option

1. Click **Delivery Engine → Delivery Options**.  
2. Click **Add Delivery Option** (or **Create Delivery Option** if the list is empty).  
3. Under **What customers see**:  
   - **Customer-facing name:** `Standard Delivery` (required)  
   - **Short description:** leave blank for now (not shown on the compact product selector)  
   - **Delivery type:** choose **Local delivery** for warehouse/home delivery, **Store pickup** for collection, **Air Shipping** or **Sea Shipping** for International  
   - **Estimated delivery:** `3–6 business days`. This text is a staff note for the Delivery Options list; customers see the Estimated delivery saved in Site-wide Defaults (section 7), or on the product if it has its own  
   - **Status:** **Active**  
4. Do not open **Advanced details** unless you need a reference code. Leave it blank to auto-generate.  
5. Click **Create Delivery Option**.  
6. Click **Back to Delivery Options** if you are not already on the list.

## How to add Air or Sea

Same as above, but **Delivery type** = **Air Shipping** or **Sea Shipping**, and name them clearly, for example `Air Shipping`.

## How to edit an option

1. On the list, click **Edit**.  
2. Change the customer-facing name or estimate.  
3. Click **Save Delivery Option**.

## How to stop offering an option

1. Click **Edit**.  
2. Set **Status** to inactive, then **Save Delivery Option**.  
   Or use **Deactivate** on the list.  
3. Do not delete an option that Site-wide Defaults or Delivery Charges still use.

**Check:** The list shows it **Active**. You can tick it on Site-wide Defaults. The shop shows that exact name.

---

# 3A. Location Packs

**Menu:** **Delivery Engine → Location Packs**

**What it is for**  
A directory of places for one country. It does **not** set GH₵30.

Full guide: [14](14-LOCATION-PACKS-AND-GEOGRAPHY.md).

## How to install a Ghana pack

1. Open **Delivery Engine → Location Packs**.  
2. **Country:** choose Ghana.  
3. **Town list:** **Download the CETECH town list (Ghana)**. If the download does not work, choose a file instead.  
4. **What to do:** **Load the list, or continue loading**.  
5. Click **Load town list**.  
6. Wait for **Status** **Ready**. **Waiting to start** / **Loading** means work is still processing. Use **Continue or try again** once to resume — do not click rapidly.  
7. If **Needs attention**, read the error under the row. Do not edit the database.

**Provider** / **License** / **Checksum**, under **Technical details**, identify the dataset (CETECH town list, ODbL 1.0, or GeoNames, CC BY 4.0). Shoppers never contact the source.

## How to reconcile after an upgrade

1. Pack must be **Ready**.  
2. Click **Match older areas now**.  
3. Read the counts (checked, left alone, matched, still need your check, now in use).  
4. Open affected Delivery Areas. Confirm geography. Tick **I checked these places and they are right** when correct.

This button does not reset all areas and does not overwrite valid manual canonical coverage.

**Check:** **Your town lists** shows **Ready** for GH. Product-page locality search can find Accra after coverage exists. Prices still come from Delivery Charges.

---

# 4. Delivery Areas

**Menu:** **Delivery Engine → Delivery Areas**

**What it is for**  
A business grouping of destinations plus Coverage Groups that name which canonical places qualify. Together with a Delivery Charge, this decides the fee.

Full guide: [15](15-DELIVERY-AREAS-AND-COVERAGE-GROUPS.md).

## How to add the teaching example (one price for four cities)

1. Click **Delivery Engine → Delivery Areas**.  
2. Click **Add Delivery Area**.  
3. **Delivery area name:** `Greater Accra Selected Cities`.  
4. **Customer-facing label:** optional.  
5. **Status:** **Active**.  
6. Under Coverage groups, click **+ Add another coverage group** if needed.  
7. **Country:** Ghana.  
8. **Region:** Greater Accra.  
9. **Coverage:** **Selected locations**.  
10. Under **Include locations**, search and add Accra, Tema, Madina, Adenta.  
11. Leave postcode rows empty unless you need them.  
12. Under **Advanced details**, set **Priority** if this area must be preferred over a broader area (**lower numbers are checked first**). Example: Accra special service **8**, Greater Accra general **25**. Do not assume smallest area automatically wins.  
13. **Use for addresses no other area covers** — leave unticked for this example.  
14. Click **Create Delivery Area** (or **Save Delivery Area**).

Other modes:

- **Entire selected area** — all of Greater Accra.  
- **Entire selected area except…** — all of Greater Accra except Ada Foah and Prampram. Exclusions override inclusion inside that group.

Different levels = **AND**. Several places at the same level = **OR**. Extra groups = **OR**.

If a group says **Review required**, data was not destroyed. Install the pack, run **Match older areas now**, confirm places, tick **I checked these places and they are right**. Do not delete the area.

If you remove every coverage group, tick the confirmation that you will not silently fall back to hidden legacy conditions.

## How to test an address

1. Stay on **Delivery Areas** (list).  
2. Open **Test an address**.  
3. Fill **Country** (pick Ghana by name), **Region**, **City**, **Postcode** as needed.  
4. Click **Run test**.  
5. Read **Primary match** (first in the engine’s deterministic order: priority, then specificity).  
6. Read **Also matches** if more than one area covers the address. Nested coverage is normal. Pricing can use a charge from a broader matching area when the selected Delivery Option has no charge in the more-specific area. A different Delivery Option is never substituted.  
7. Fallback with geography is constrained (Greater Accra fallback never matches the United States). Fallback with no geography is true Everywhere else. No match stays unmatched — fail closed, not native WooCommerce shipping.

## How to edit an area

1. Click **Edit**.  
2. Change the name, Coverage Groups, or priority.  
3. Click **Save Delivery Area**.  
4. Run **Test an address** again.

**Check:** Accra, Tema, Madina, and Adenta match this area. A Greater Accra town you did not include does not, unless another group/area covers it. You can pick this area on a Delivery Charge. Do **not** copy the same charge onto every city so a missing city rate “works.”

---

# 5. Delivery Charges

**Menu:** **Delivery Engine → Delivery Charges**

**What it is for**  
The money customers pay for one area + one option.

## How to add a charge

1. Click **Delivery Engine → Delivery Charges**.  
2. Click **Add Delivery Charge**.  
3. Under **How should this delivery charge work?**, choose **Flat amount per delivery** the first time.  
   - **Amount per item** = the fee grows with quantity  
4. Under **Delivery area and option**:  
   - **Delivery area:** Local delivery  
   - **Delivery option:** Standard Delivery  
5. Under **Delivery fee**, type `25.00` next to the store currency.  
6. Leave **Advanced Details** closed (code, supplier, origin, dates).  
7. Click **Create Delivery Charge**.

The list **Charge Name** is built from the area and option. You do not type a separate name on this full page (Setup Guide does have a **Charge name** field).

A typed **0.00** means you *meant* free shipping. A missing charge must not become silent free shipping.

## How to check a price on this screen

1. On the Delivery Charges list, find **Check a delivery price**.  
2. Fill the test address and the same delivery option.  
3. Click **Check delivery price**.  
4. Read **Quote result.** It should show `25.00` (or your fee).  

Leave **Preview a rate card match** alone until you are comfortable. It uses extra internal fields.

## How to deactivate a charge

On the list, click **Deactivate** and confirm. Prefer deactivate over delete if the charge was used.

## How to edit a charge

1. Click **Edit**.  
2. Change the fee or how it works.  
3. Click **Save Delivery Charge**.

**Check:** The list shows area + option + amount, Active. After Settings are on, checkout shows that amount and the public option name.

---

# 6. Pickup Locations

**Menu:** **Delivery Engine → Pickup Locations**

Skip this whole menu if customers cannot collect orders.

## How to add a pickup location

1. Click **Delivery Engine → Pickup Locations**.  
2. Click **Add Pickup Location**.  
3. **Location name:** `Main store pickup`.  
4. **Reference code:** you can type `main-store-pickup` or follow the on-screen example.  
5. **Status:** **Active**.  
6. **Address:** fill Address line 1, City, and **Country code** (2 letters). Add line 2, region, postcode if you have them.  
7. **Phone**, **Email**, **Opening hours** (example `Mon–Fri 9:00 AM – 5:00 PM`), **Pickup instructions**.  
8. Click **Create Location**.

## How to use it

On **Site-wide Defaults** for **In Store**, set customer fulfilment to pickup (or delivery + pickup), tick a **Store pickup** Delivery Option, and select this location. Or customize one product the same way.

**Check:** Preview shows **Ready for pickup**. Thank-you shows address/instructions only if you filled them in.

---

# 7. Site-wide Defaults

**Menu:** **Delivery Engine → Site-wide Defaults**

**What it is for**  
The normal rules each fulfilment type uses. Products with no exception inherit these, field by field.

## How to set defaults for In Warehouse

1. Click **Delivery Engine → Site-wide Defaults**.  
2. Click the **In Warehouse** tab if you also use other types.  
3. Confirm **Fulfilment** shows In Warehouse and **Customer fulfilment** is **Delivery only**.  
4. Under **Delivery options**, tick **Standard Delivery**.  
5. **Estimated delivery:** `3–5 business days`. This one estimate is shown to customers for every Delivery Option ticked above, and the form does not save without it.  
6. Click **Save Changes**.  
7. Repeat for **In Store** or **International** tabs if those types are in use. International: tick only Air and/or Sea options.

If setup is still incomplete, you may also see **Save & Apply Site-wide**. That opens apply. It does not copy frozen values onto every product.

## How to change the primary default

Only if you understand the catalogue. On Site-wide Defaults, set which type ordinary unclassified products inherit (In Warehouse / In Store / International). Save.

**Check:** Edit a product with no exception → **Delivery** tab says it uses the Site-wide Default. **Preview Delivery** is **Ready**. The shop shows the option name + estimate. Later **Save Changes** update inherited fields immediately.

---

# 8. Settings

**Menu:** **Delivery Engine → Settings**

**What it is for**  
Store-wide switches. Not for editing one product.

**Basic settings** holds the ones most shops need. Open **Advanced settings** for the rest. Click **Save Changes** below them after you tick boxes (except **Activate Delivery Engine**, which is its own button).

## How to read General

1. Open **Settings**.  
2. Read **Delivery Engine status**, **Setup**, **WooCommerce shipping**.  
3. If **WooCommerce shipping** is **Action needed**, click **Configure WooCommerce Shipping** and follow **How to add the Delivery shipping method in WooCommerce** (next section). Return here and refresh until it says **Ready**.  
4. If setup and shipping are ready and you see **Activate Delivery Engine**, click that button. It turns on the supported customer path in one go (product choices, cart memory, checkout check, fees, saving details on orders, Site-wide Defaults for simple and variable products).

## How to turn on customer order and email details

1. Under **Customer experience**, tick:  
   - **Show delivery details on the customer’s order page**  
   - **Show delivery details in order emails**  
2. Save Settings.

## How to leave order saving on

Under **Advanced settings → Order details**, **Save delivery details on orders** should already be on after Activate. Leave it on.

## How to turn shipments on (later)

Only after checkout already works.

1. Under **Basic settings → Orders**, tick **Keep shipment records**.  
2. Optionally, under **Customer experience**, tick **Show tracking links to customers** if customers should get **Track shipment** when a safe `http`/`https` URL is saved.  
3. Save Settings.  
4. **Delivery Engine → Shipments** appears for authorised staff.

Tracking links alone do **not** create shipments and do not call carriers.

## How to reopen Setup Guide

Under Setup Guide, click **Run Setup Guide Again**. Review mode does not wipe exceptions.

## How to use Access

**Administrator** has a lock. Do not try to edit that row. To let Shop Manager (or another real WordPress role) work in the plugin, tick only the capabilities that role should have, then Save. For shipment staff you may grant **Manage shipments** and, separately, **Update shipment status**.

## Advanced

Leave it collapsed. Cart and Checkout Blocks work when WooCommerce uses those pages. Settings shows **WooCommerce Cart & Checkout Blocks** as status, not an experimental checkbox. Do not flip leftover experimental switches to “fix” shipping.

**Optional integrations** lists detected plugins. These are not on/off compatibility switches.

**Check:** General shows Active, Complete, Ready. A product on the shop shows delivery choices.

---

# How to add the Delivery shipping method in WooCommerce

This is the WooCommerce step the plugin needs so checkout can show the real delivery fee. It is **not** a Delivery Engine left-menu item.

WooCommerce shipping **zones** decide *whether* this method is offered for an address. Delivery Engine **Delivery Areas** and **Delivery Charges** decide *how much* the customer pays. You need both.

The method to add is named **Delivery**. That is this plugin. Do not add **Flat rate**, **Free shipping**, or **Local pickup** as a stand-in.

**Delivery** appears in WooCommerce’s **Add shipping method** list as soon as this plugin and WooCommerce are active. You can add it **before** Activate Delivery Engine. Checkout still will not charge a Delivery Engine fee until activation.

If a plugin warning says “CETECH Delivery shipping method”, that is the same **Delivery** row in WooCommerce’s list.

## How to open the WooCommerce shipping screen

Start from the plugin when you can:

1. Open **Delivery Engine → Setup Guide** (Finish step) or **Delivery Engine → Settings**.  
2. If **WooCommerce shipping** says **Action needed**, click **Configure WooCommerce Shipping**.  
3. You land on WooCommerce **Shipping zones**.

If that button is not showing, go to **WooCommerce → Settings → Shipping**.

## Which zones need Delivery

Add **Delivery** only to the WooCommerce shipping zones where you want this plugin’s fee to appear.

A zone without **Delivery** will not show this plugin’s fee for addresses in that zone. Leave it off if that zone should keep ordinary WooCommerce shipping, or no Delivery Engine shipping.

**Rest of the World** (WooCommerce often labels it **Locations not covered by your other zones**) is **optional**. Add Delivery there only if you intend this plugin to quote addresses that do not match your other zones.

**Typical store**

If the Shipping zones list already has a zone that covers how you sell (for example **Everywhere** or a country zone), add **Delivery** to that zone. You do not need extra zones for the plugin to work. Skip Rest of the World unless you also want this plugin to serve leftover addresses.

**If you have more custom zones**

Add **Delivery** only to the zones that should use this plugin. You do not have to add it to every zone.

**If you still need a custom zone**

Only add a new zone if the store does not already have one that covers how you sell:

1. Click **Add zone**.  
2. **Zone name:** a name staff will recognise, for example `Everywhere` or the country name.  
3. **Zone regions:** choose the countries or regions that zone should cover.  
4. Click **Save changes**.  
5. Add **Delivery** to that new zone if this plugin should serve those addresses. Rest of the World remains optional.

## How to add Delivery to one zone

1. On the zone screen, find **Shipping methods**.  
2. Click **Add shipping method**.  
3. In the list, choose **Delivery**.  
   - Description (if shown): uses the customer’s selected delivery option and configured charges.  
   - Skip **Flat rate**, **Free shipping**, and **Local pickup** for this job.  
4. Confirm with **Add shipping method** / **Continue** (the button WooCommerce shows).  
5. **Delivery** should now appear in the zone’s method list.  
6. Leave it **Enabled**. If there is an on/off control, it must be on.  
7. Click **Save changes** if WooCommerce still shows unsaved zone changes.

You do **not** type the delivery price here. The fee comes from **Delivery Engine → Delivery Charges**.

Repeat these steps for each zone where you want Delivery Engine shipping. Go back to **WooCommerce → Settings → Shipping** (or the zones list) after each zone, then open the next intended zone.

## What you may open after adding it

If you click the **Delivery** row, you may see:

- **Method title** — leave as **Delivery** unless an administrator has a reason to change the fallback label. Checkout still prefers the public Delivery Option name for the shipping line.  
- **Tax status** — leave as WooCommerce already set it unless tax staff told you otherwise.

Then close and return to the plugin.

## How to check it in the plugin

1. Go back to **Delivery Engine → Settings** or Setup Guide **Finish**.  
2. Refresh the page.  
3. **WooCommerce shipping** should say **Ready**.  
4. If it still says **Action needed**, **Delivery** is missing or disabled on the zone you intend to use. Open that zone and confirm **Delivery** is listed and enabled. Rest of the World is required only if you chose to support leftover addresses.

## Do not

- Do not use WooCommerce **Flat rate** to copy this plugin’s prices.  
- Do not expect a missing Delivery Charge to become free shipping.  
- Do not confuse this WooCommerce zone with **Delivery Engine → Delivery Areas**. Areas still need a matching charge.  
- Do not look for a Delivery Engine checkbox that “turns on Checkout Blocks.” Classic and Blocks both use the same Delivery Engine fees.  
- Do not add Flat rate or Local pickup as a backup for Delivery Engine packages. Leftover native methods must not quietly replace this plugin’s fee.

If other methods (Flat rate, Free shipping) are already on the same zone, ask an administrator before disabling those leftovers. For a Delivery Engine cart, native leftovers must not become the charged method.

**Check:** The WooCommerce zones you intend to use list **Delivery** and it is enabled. Rest of the World only if you chose to support it. Plugin **WooCommerce shipping** = **Ready**. On checkout (Classic **and** Blocks if the store uses both), with a matching address and a selected Delivery option, the shipping amount matches the Delivery Charge.

---

# 9. Product Delivery tab

**Where:** **WooCommerce → Products** → edit the product → **Delivery** tab  
For variations: expand the variation → Delivery summary.

This is plugin work. It is just not in the Delivery Engine left menu.

## How to leave a product on defaults (usual case)

1. Edit the product (practice on QA **#39705** if you have it).  
2. Open **Delivery**.  
3. If **Currently using** is the Site-wide Default, **stop**. Do not click Customize.

## How to give one product a different estimate

1. On the **Delivery** tab, click **Customize This Product**.  
2. For **Estimated delivery**, leave **Use Site-wide Default: …** on other fields.  
3. For Estimated delivery, choose **Use a different estimate** and type the new text, for example `5–8 business days`.  
4. Click **Save Product Delivery Settings**.  
5. Click **Preview Delivery** and confirm **Ready**.  
6. This product now appears under **Product Exceptions**.

To undo: click **Reset to Site-wide Defaults**, confirm, then Preview again.

## How to change only one variation

1. Edit the variable parent (QA **#39717**).  
2. Open the variation (QA **#39719** if only B should differ).  
3. Click **Customize This Variation**.  
4. Leave **Use Product Setting: …** on fields that should stay with the parent.  
5. For the field that must differ, choose the “set a different …” option and fill it.  
6. Click **Save Variation Delivery Settings**.  
7. Preview that variation. On the shop, select that variation first, then the delivery choice.

To undo that variation only: **Reset to Product Settings**.

**Check:** Shop shows the public option + estimate. Variable products update when the variation changes.

---

# 10. Preview Delivery

**Where:** product **Delivery** tab → **Preview Delivery**, or a link from Overview. Not a left-menu item.

## How to use it

1. Save the product or defaults first.  
2. Click **Preview Delivery**.  
3. Read **Ready** or **Needs Attention**.  
4. Read the table: Information | Result | Source (Site-wide, Product, or Variation).  
5. If Needs Attention, go back to Site-wide Defaults or Customize, save, then Preview again.

**Check:** Ready, and the shop matches Result. You cannot type prices here.

---

# 11. Product Exceptions

**Menu:** **Delivery Engine → Product Exceptions**

**What it is for**  
Products that differ from Site-wide Defaults. Keep this list short.

## How to find and edit an exception

1. Click **Product Exceptions**.  
2. Find the product. Note **Ready** or **Needs Attention**.  
3. Click **View / Edit**. That opens the product **Delivery** tab.  
4. Change only the fields that must differ. **Save Product Delivery Settings**. Preview.

## How to put a product back on defaults

1. On Product Exceptions, click **Reset to Site-wide Defaults** for **that product only**, and confirm.  
2. Or do the same reset on the product Delivery tab.  
3. Other products are not changed.

**Check:** Only intentional exceptions remain, all Ready.

---

# 12. Needs Attention

**Menu:** **Delivery Engine → Needs Attention**

Opening this page does **not** clear the badge. Finishing the work does.

## How to fix a product row

1. Click **Needs Attention**.  
2. Click **Fix Now**.  
3. Complete Site-wide Defaults for that type, or Customize only the missing product field.  
4. Save.  
5. **Preview Delivery** until **Ready**.  
6. Return to Needs Attention. The row should be gone.

## How to fix a shipment row (only if Shipments is on)

Rows can include: Cash on Delivery waiting for a shipment, delayed shipment, cancel after the parcel already moved, refund that needs a goods review.

1. Click the order or shipment link.  
2. For COD: press **Check the order** in the row — do not mark the order paid just to force it.  
3. For delayed: investigate, write how it was solved, and press the button that starts with **Solved**.  
4. For refund/cancel review: decide the physical goods; do not auto-cancel a parcel already in transit.

**Check:** The row disappears. The menu badge drops.

---

# 13. Shipments

**Menu:** **Delivery Engine → Shipments**  
Shows only after **Settings → Keep shipment records**.

**What it is for**  
The work record for a delivery group already saved on the order. Not a new order. Not a carrier login.

## How to run a day of deliveries

Start at **Delivery Engine → Delivery Work**: [step by step](11-STAGE-14-SHIPMENTS.md#delivery-work-step-by-step). To plan a rider's round, use [Today's Deliveries](11-STAGE-14-SHIPMENTS.md#todays-deliveries).

## How to open a shipment

1. Click **Shipments**.  
2. Search by order or reference (example `39737-D1`).  
3. Click the shipment.  
4. Read: order, address and phone, delivery option, items, original estimate, current estimate, tracking, History.

## How to move status

Use only the buttons on the screen, in this happy path:

**The order is right: start packing** → **The goods are packed** → **It has left the shop** → **The rider is on the way to the customer** → **The customer has the goods**.

If it is late: open **Something else happened**, choose **Record a delay or problem** and write the reason. When it is solved, write how, and press the button that starts with **Solved**. It continues where it stopped.

**Cancel this delivery** is under **Something else happened** and needs a reason. Customers never see internal reasons.

Saving tracking does **not** change status.

## How to add tracking

1. On the shipment, under **More about this order**, open **Tracking and note for the customer**.  
2. **Carrier:** public name, for example `DHL`.  
3. **Tracking number:** the carrier’s number (not the shipment reference).  
4. **Tracking URL:** full address starting with `http` or `https`.  
5. **Dispatch date:** optional. Filling it does not mark Dispatched.  
6. **Public shipment note:** optional; customers can see this.  
7. Click **Save tracking**.

Customers get **Track shipment** only if shipment records are on, tracking links are on, and the URL is safe.

## How to update the current estimate

1. Under **More about this order**, open **Change the estimate**. Change **Current estimate** only.  
2. Fill **Reason for updating the estimate** (required when the text actually changes). That reason is internal.  
3. Click **Update current estimate**.  
4. Original estimate stays as at checkout.

## How to create a shipment for Cash on Delivery

The order waits under **Delivery Work → New**. Press its button, check it, and press **The order is right: start packing**. Only when an order is missing there:

1. On **Shipments**, find **Create shipment from order**.  
2. Type the WooCommerce **Order ID**.  
3. Click **Find order**.  
4. Read the preview (order, payment method, destination, saved delivery option, items).  
5. If it is the right historical job, press **The order is right: start packing**.  
6. Do not type a new price or regroup items.  
7. Creating the same order twice shows the existing shipment.

Pickup groups are skipped. Air and Sea stay as separate shipments.

**Check:** One shipment per delivery group. History shows who did the work. View Order shows a customer card without staff names or private notes.

More jobs: [11 — Stage 14 shipments](11-STAGE-14-SHIPMENTS.md) and playbook use cases 20–30.

---

# How to use Bulk Tools

**Menu:** **Delivery Engine → Bulk Tools**

**What it is for**  
Preview large catalog or Delivery Charge changes, then apply them in the background. Not everyday product editing.

**Who**  
Administrators and authorised catalog staff.

## How to open it

1. Click **Delivery Engine → Bulk Tools**.  
2. Use the tabs: **Catalog**, **Import / Export**, **Validation & Cleanup**, **Jobs / History**, **Charges**.

## How to preview a catalog change

1. Open **Catalog**.  
2. Choose the products (prefer QA in training).  
3. Choose the action.  
4. Click the **Preview** control on that screen.  
5. Read whether targets would fail or are ready.  
6. Apply **only** when the preview is safe, during a change window.  
7. Open **Jobs / History** and wait. Do not click Apply again.

## How to scan for problems

1. Open **Validation & Cleanup**.  
2. Run the Validation Scan.  
3. Use the report. The scan does not invent free shipping.

## How to change a charge in bulk

1. Open **Charges**.  
2. Preview an amount change on QA only.  
3. Apply and, if needed, **Undo** from Jobs / History only with authorisation.

**Do not** import a configuration package onto production without a change window. **Do not** Apply a failed preview.

**Check:** You can name the five tabs and explain Preview → Apply → Jobs. Practice jobs: playbook 41–42.

---

# 14. How to check what customers see

This is still the plugin. It is not a left-menu item.

1. Open a product that inherits Site-wide Defaults (**View** on the product).  
2. Confirm: radio, **bold** public option name, **Estimated delivery:** line.  
3. Select the option. Add to cart. Confirm the cart still shows it.  
4. Go to checkout (**Classic** and, if the store uses them, **Cart/Checkout Blocks**). Use an address in the same country (and city if your area used a city).  
5. Confirm the shipping line amount matches the Delivery Charge and the label prefers the option name.  
6. If you offer pickup, add a pickup item with a delivery item. Delivery keeps its fee; pickup may be FREE / 0.00; there is no false “Delivery pricing is not available.”  
7. Stop before paying unless an administrator authorised a test order.  
8. For a variable product, select the variation **first**, then the delivery choice, then switch variations and confirm the options refresh.

Customers must not see “In Warehouse”, supplier names, or internal codes.

---

# Done checklist

- [ ] WooCommerce store country/currency confirmed  
- [ ] Location Packs needed by the business are **Ready** (you did not install every country)  
- [ ] You can add a Delivery Option, Area with Coverage Group, and Charge and save them  
- [ ] Teaching example works: Greater Accra Selected Cities + Accra/Tema/Madina/Adenta + Standard Delivery + GH₵30  
- [ ] Test an address Primary match / Also matches make sense. Priority is understood (lower number first; not “smallest always wins”)  
- [ ] A city without a charge for an option can use the broader area’s charge for **that same option**. You did not copy Air onto every city  
- [ ] Review required items were reconciled and confirmed, not deleted  
- [ ] Site-wide Defaults are saved; Preview is **Ready**  
- [ ] **Delivery** is enabled on the WooCommerce zones where you want this plugin to operate (Rest of the World only if you intend to support leftover addresses)  
- [ ] Settings show Active / shipping Ready; Advanced left alone; Blocks is a status row, not a toggle  
- [ ] Shop shows Country → Region → Locality (when a pack is ready) → option + estimate + fee  
- [ ] Classic **and** Blocks checkout (whichever the store uses) show the real fee  
- [ ] Mixed Delivery + Pickup (if offered): real delivery fee + pickup FREE / 0.00; no false missing-price warning  
- [ ] International is Air/Sea only; In Warehouse is local delivery only  
- [ ] You can customize one product field and reset it  
- [ ] Needs Attention is empty or you know how to Fix Now  
- [ ] You only open Shipments after that setting is on  
- [ ] Bulk Tools: you know Preview before Apply, or you will not open it  

Every box is also on [13 — Feature coverage and confirmation](13-FEATURE-COVERAGE-AND-CONFIRMATION.md).

If something fails: [07 — Troubleshooting FAQ](07-TROUBLESHOOTING-FAQ.md). Stay in these menus. Do not edit PHP. Do not change delivery details on an old paid order.

---

## New-store example

1. WooCommerce store = Ghana, currency = GHS.  
2. Install Ghana Location Pack; wait until **Ready**.  
3. Create Delivery Option **Standard Delivery**.  
4. Create Delivery Area **Greater Accra Selected Cities** with Coverage **Selected locations**: Accra, Tema, Madina, Adenta.  
5. Create Delivery Charge **GH₵30** for that area + option.  
6. Set Site-wide Defaults to that option.  
7. Add WooCommerce shipping method **Delivery** on the Ghana zone.  
8. Preview QA **#39705**.  
9. Product page: Ghana → Greater Accra → Accra → Standard Delivery GH₵30.  
10. Cart, checkout, authorised test order, read the order snapshot.

---

## Upgrade-from-RC.11 example

Training upgraded **RC.11 / schema 5 → RC.12 / schema 6**. Migration converted five Delivery Areas. Accra and Kumasi became **Review required** / unmapped city because **no Ghana Location Pack** was installed. WooCommerce still showed Ghana regions. Locality search had no pack-backed results. That is expected.

Staff path:

1. Backup (human-controlled).  
2. Let the normal plugin upgrade finish. Do not invoke migration classes. Do not downgrade schema.  
3. Confirm version **1.0.0-rc.12** / schema **6**.  
4. Install Ghana Location Pack; wait for **Ready**.  
5. **Match older areas now**.  
6. Open Accra/Kumasi areas; confirm canonical geography; tick **I checked these places and they are right**.  
7. Test an address, PDP, cart, checkout.  
8. Keep Delivery Areas, charges, and rules. Do not delete them to “start clean.”

---

## Related guides

- [00 — Start here](00-START-HERE.md)  
- [01 — Quick Start](01-QUICK-START.md)  
- [02 — Complete Administrator Guide](02-COMPLETE-ADMIN-GUIDE.md)  
- [03 — Use-Case Playbook](03-USE-CASE-PLAYBOOK.md)  
- [04 — Visual Walkthrough](04-VISUAL-WALKTHROUGH.md)  
- [05 — Staff Training Manual](05-STAFF-TRAINING-MANUAL.md)  
- [07 — Troubleshooting FAQ](07-TROUBLESHOOTING-FAQ.md)  
- [11 — Stage 14 shipments](11-STAGE-14-SHIPMENTS.md)  
- [13 — Feature coverage and confirmation](13-FEATURE-COVERAGE-AND-CONFIRMATION.md)  
- [14 — Location Packs](14-LOCATION-PACKS-AND-GEOGRAPHY.md)  
- [15 — Delivery Areas and Coverage Groups](15-DELIVERY-AREAS-AND-COVERAGE-GROUPS.md)
