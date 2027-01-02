# Set up the deliveries of a shop

`shop-delivery.php` puts a shop's Delivery Options, Delivery Areas, prices, dates and holidays into the plugin in one step, from a settings file. It can also put everything back. Use it to give a second shop its own terms, or to set up a copy of a shop the same way as the shop itself.

It is not part of the plugin package. It needs `1.0.0-m3.0-dev.31` or later, and a finished Setup Guide.

**A shop's real settings file does not belong in this public repository.** `example.json` has made-up prices.

## Steps

Copy the script and the shop's settings file to a folder on the server that is outside the web. Make a [backup](../../docs/operations/BACKUP_AND_RECOVERY.md) first. A live shop needs the owner's yes.

1. Look. This only reads, and must end with "Ready to apply.":
   `wp eval-file shop-delivery.php check <settings.json> --user=<administrator>`
2. Apply. The record file must be new, and outside the web:
   `wp eval-file shop-delivery.php apply <settings.json> <record.json> --user=<administrator>`
3. Keep the record file. Going back needs it:
   `wp eval-file shop-delivery.php undo <settings.json> <record.json> --user=<administrator>`

Don't add `--context=admin`. With it, WooCommerce can stop WP-CLI before the script starts.

"Apply" stops before any change when the file is for another shop address, currency, country or time, or when an entry is wrong or unknown. It switches the old options, areas and charges off and deletes nothing.

If staff changed settings after "apply", compare first. "Undo" puts back the values in the record.

"Apply" also takes options that are switched off, by this run or earlier, off the list of options that show dates. Each one left on it slows the cart and checkout a little. Their date rules stay, and "undo" puts the list back.

## The settings file

| Entry | Meaning |
| --- | --- |
| `shop`, `site` | The shop's name, and its address exactly as WordPress has it (Settings, General, Site Address) |
| `country`, `currency`, `timezone` | Two letters, three letters, and a name such as `Africa/Accra` |
| `kinds` | Kinds of goods that get these options: `in_warehouse`, `in_store`, `international`. Only the kinds the Setup Guide switched on are changed |
| `replace_routes` | Old options of these routes are switched off: `local_delivery`, `air`, `sea`. Without the entry, local delivery only |
| `delivery_days` | `mon` to `sun` |
| `no_date_text` | Shown where no date applies. All options of a product share it, so it must be true for each |
| `options` | Under a code of your own: `name` and `text` as customers read them, `order` in the list, `route`. With `order_by` (`"17:00"`) and `days` (0 is the same day) customers see a date. With `days_to` as well they see a range, and both numbers count delivery days: 7 and 14 is "7 to 14 working days". `from_payment` counts that date from the payment |
| `areas` | Under a code of your own: `name`, `order`, and either `regions` or `except_regions`. An empty `except_regions` is the whole country. `country` (`"US"`) is needed for a country other than the shop's. WooCommerce must ship to it |
| `charges` | One for each `option` and `area`: `amount` as text (`"50"`), and `rules` from the list below. `currency` (`"GHS"`) is for a charge in another currency than the shop's, and needs a currency plugin with a rate |
| `holidays` | `date` and `name` of days without deliveries. Days already in the shop's list stay as they are |
| `pickup` | `name` and `ready_text` of the pickup place. It is made from the shop address in WooCommerce, and only when the shop has no active place. `retire` lists the codes of old test places |

For goods that lie in the shop's own warehouse or store, `route` stays `local_delivery`, also when they go abroad by air: customers read the option's name, not the route. `air` and `sea` are for the kind `international`.

Every area needs an option with a charge, or customers there can't order. Give every shop the same codes in all its files and copies.

| Rule | Meaning |
| --- | --- |
| `free_from_amount` | Free from exactly this amount. "Over 10,000" is `"10000.01"` |
| `free_until_time` | Free only before this time |
| `order_by_time` | The option is hidden from this time on |
| `same_day_only` | `"1"` hides the option when the date would not be today |
| `late_amount` | With `order_by_time`: the fee from that time on, instead of hiding the option |
| `minimum_amount` | The option needs an order of at least this amount |

Prices by weight or size have the same names as in the plugin's own export: `weight_steps`, `weight_unit`, `size_steps`, `size_unit`, `steps_when_free`.

[Delivery terms for Ghana](../../docs/operations/OPERATIONS_GUIDE.md#delivery-terms-for-ghana) explains what these rules do for customers.

## Test

`test.sh <folder of the shop> <wp-cli.phar>` runs the example on a throwaway shop: it refuses a wrong file, applies, refuses to apply twice, and undoes. CI runs it on the shop of the [browser orders](../browser-orders/setup.sh).
