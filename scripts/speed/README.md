# Shop speed

Says whether a shop is fast enough, where the time goes, and whether it holds with several visitors. For test and staging shops. `speed.sh` refuses a shop whose settings don't say `TRIAL=yes`.

## The limits

| Step | Good | At most |
| --- | --- | --- |
| Product page, cart page, checkout page | 2.5 s | 2.5 s |
| Delivery options, change of region | 1 s | 2 s |
| "Add to cart" (or `add by new page`, with the page after it) | 1 s | 2 s |
| Side panel: WooCommerce's refresh of the small cart | 1 s | 2 s |
| Checkout, after the address was typed | 1 s | 2 s |

Three of four visits must meet them. Why these: [decision 66](../../docs/knowledge/TECHNICAL_DECISIONS.md). They stand in `visitors.php` as `TARGETS` and `AT_MOST`, and every speed check uses those.

The times are those of the server's answers. A browser needs more to draw a page: the 2.5 seconds of Google's standard are for the main content on the visitor's screen, so a page that takes 2.5 seconds here is already too slow there.

## Two ways to add to the cart

A theme can send the form in the background and show the cart in a side panel. WoodMart does so when "AJAX add to cart" is on. The walk reads that from the product page and sends the request customers send: `add to cart`, then `side panel`. The panel's content already comes with the first answer. The second request is what WooCommerce asks for later, when the browser has no stored copy. In a shop without that setting, the line is called `add by new page` and includes the whole page that follows. Don't compare the two lines with each other.

## What it does

| Command | What happens |
| --- | --- |
| `bash speed.sh <folder> look` | One guest walks from the empty cart to the checkout. No order |
| `bash speed.sh <folder> measure` | The same walk, then again with a small file in `mu-plugins` that times every plugin, the theme and WordPress. It is taken away at the end, also after a fault |
| `bash speed.sh <folder> visitors` | One, three, then five guests at once, 3 seconds between their steps. Only after the other teams were told, with `ANNOUNCED=yes` |
| `bash speed.sh <folder> remove` | Takes the file away, should the connection or the server have been cut off |

- It changes no page, setting, price or order. Each guest leaves a guest cart, as any visitor does, which WooCommerce clears after two days.
- The file does nothing for ordinary visitors: it needs a secret key made for that run, and it stops working after 15 minutes. It writes folder names, hook names, counts and times, never an address, price or database question.
- It stops by itself when an answer isn't right, when one takes more than 12 seconds, or when the server has too much to do: for one guest more than three times its processors, for several guests more than 70 percent of them. `look` and `measure` print the load and say so when they ran on a busy server.
- Exit codes: 0 good; 10 measured, a limit missed; 20 stopped; 30 the file is still in place, run `remove`; 50 refused.

## Needs

`<folder>` holds `settings.env` and a folder `state` that the site's user may write to. Both lie outside every web folder.

```sh
TRIAL=yes
BASE=https://staging.example.com        # without a slash at the end
WP_DIR=/path/to/the/shop                # holds wp-config.php. Only SITE_USER needs to read it
SITE_USER=…                             # commands run as this user
PHP_CMD=…                               # PHP for the command line, with curl
SITE_PHP=…                              # optional: the PHP that serves the website
TEST_PRODUCT_URL=https://staging.example.com/product/…/   # simple, in stock, next day delivery to Accra
TEST_PRODUCT_ID=…
PAGE_PASSWORD_FILE=                     # optional: a file with name:password
```

## Reading the result

"Inside PHP" is the time of the program. What a customer waits beyond that is network, web server and waiting for a free PHP. A plugin's line holds its own work, without the work it starts in another plugin. Compare "empty cart" with "cart page": the difference is what the goods cost.

The database questions are only those over WordPress's own connection. The delivery-day rules are read over a connection of our own, so that wait stands in our plugin's milliseconds and not in the database figure. Little database time beside much plugin time doesn't mean slow program code.

Try it with the leftovers of a real shop too: a clean test shop hides what grows with every price set-up.

Results of a real shop don't belong in this repository.
