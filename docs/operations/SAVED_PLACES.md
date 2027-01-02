# Saved delivery places

Signed-in customers save the places they order to, such as Home and Work, and pick one on a product or at checkout. Asked for by the owner on 2 January 2027 ([decision 70](../knowledge/TECHNICAL_DECISIONS.md)). New in `dev.65`, no database change.

The switch is `enable_saved_places` ("Customers save several places", under Advanced settings). It is off, and the Activate button leaves it off. It needs the delivery choice on product pages and in the cart.

## What customers see

| Where | What |
| --- | --- |
| My account → Addresses | "Your delivery places" below WooCommerce's two addresses: add, change, remove, and mark one as the usual place. Works without JavaScript |
| Product page | The list, in the place form. The usual place is filled in when no town is known yet. A line names the chosen place with its whole address. Customers without saved places, and guests, see nothing new |
| Checkout, classic and block | The list above the form. "We deliver this order to", with the whole address, where the customer presses Place order, also for guests. A new address can be saved there under a name |

A basket that is collected, or that has an item with a street of its own, shows no list at checkout.

## The rules against a wrong address

The CETECH shop on Medusa and the Matlao shop were asked to follow the same ones.

1. **Every place has a name.** Two places of one account never share a name, and no address is kept twice. The name is never shown alone: area, town and region stand beside it.
2. **The chosen place is visible** wherever a delivery price is, in words and not by colour alone.
3. **Nothing is chosen silently.** A place is filled in only when the customer picked it in this visit or marked it as the usual one, and the page says so. Never simply the newest.
4. **Another place can mean another price.** The new price is shown before anything can be ordered.
5. **A difference stops the order.** When the picked place isn't the one the basket is priced for, the page names both and asks. "Send everything to Work" moves all items, or none when one of them can't go there.
6. **A changed field is another address.** Change the street after picking Home, and the page stops calling it Home. The saved Home stays as it was.
7. **The whole address before paying:** receiver, phone, street, area, town and region.
8. **A place with something missing isn't used.** It has no button until the customer completes it.
9. **Orders keep their own copy.** Changing or removing a place never changes an order.
10. **Private.** Only the signed-in customer gets their places, never as part of a page, because a page cache may store it. After signing out, the product form forgets the area that a saved place left in the browser.
11. **The shared place ID** goes beside the words where it is known. The words always count. Not built yet: the field `cetech_place_id` doesn't exist in the plugin.

**The street of one place with the area of another.** WooCommerce's address has no area. Home's street in Osu therefore passes for a basket that goes to Adenta, in the same town. Both checkouts refuse such an order and name the two places. If a customer really has the same street in both, they save it there under a name of its own first.

## For staff

- A customer can't find a place any more: places belong to one account. A guest order, or another email address, has none.
- "You can save up to 20 places": remove one that is no longer used.
- A town in another region is refused when it is saved, by the [same check](OPERATIONS_GUIDE.md#a-town-in-another-region) as at the checkout.
- Staff don't see the list in the admin. The address on the order counts.

## Data

One entry in the customer's profile, `_cetech_de_saved_places`: name, receiver, phone and address of each place. The underscore in front matters: WooCommerce's customer API gives fields without one to every connected system. Nobody else's page or the REST API shows it.

| When | What happens |
| --- | --- |
| The plugin is updated, switched off or removed | The places stay |
| The account is deleted | They go |
| Tools > Export and Erase Personal Data | They are included, also with the switch off |
| [Clean start](CLEAN_START.md) | They stay. Customers wrote them, and they name no delivery setting |
| [Delete all data](OPERATIONS_GUIDE.md#delete-the-plugin-and-its-data) | They go |

## Limits

- WooCommerce's own single billing and shipping address stays as it is. A saved place fills in the checkout form; WooCommerce then remembers that address as the last one used, as always.
- **Not tried:** WoodMart, WP Rocket, a shop whose region field holds another plugin's cities, and dollars. Try these on staging before switching it on.
- The French texts are machine-made.

## How it is built

`SavedPlaces` keeps and checks the places, `SavedPlacesEndpoint` answers the signed-in customer's browser, `SavedPlaceGuard` refuses the mixed address, `SavedPlacesAccount` is the form in the account and `SavedPlacesPrivacy` answers data requests. Which place is chosen is never stored: `assets/frontend/saved-places.js` compares the fields with the list each time. After a move, the new address is sent to the shop in the same step. In the checkout block, asking for the basket alone brought the old address back ([lesson 110](../../LESSONS_LEARNED.md#110-moving-the-goods-and-moving-the-address-are-one-step)).
