# Install Delivery HQ on a test server

For a new, empty WordPress site that sells nothing. Never run this on a shop. No step here touches another site on the same server, but check `$SITE` before each session.

## What the server needs

| Need | Why |
|---|---|
| WordPress 6.5 or newer, WooCommerce 8.0 or newer | The Delivery Engine plugin's own minimum. The steps were tried on WordPress 7.2 with WooCommerce 11.4.1 |
| PHP 8.3 or newer, on the web and on the command line, with `mysqli`, `sodium` and `curl` | HQ locks signing secrets with `sodium`; the live check uses `curl` |
| MariaDB or MySQL with InnoDB, and a database of the site's own | HQ relies on row locks and unique keys. Tried on MariaDB 10.11 |
| HTTPS, and WordPress must know it is HTTPS | HQ refuses plain HTTP. Behind a proxy that ends TLS, `is_ssl()` must still be true |
| The `Authorization` header must reach PHP | Clients send their key in it. So the site can't also have a web server password (basic auth), which uses the same header |
| No page cache, bot check or browser challenge on `/wp-json/cetech-de/v1/hq` | The callers are servers, not browsers |
| A clock kept right (NTP) | A signature is valid for five minutes |
| WP-CLI, run as the site's own user | HQ has no screens |
| A daily backup of the database **and** `wp-config.php`, kept private | `CETECH_HQ_SITE_SECRET` is in `wp-config.php`. A database without it can't check any client's signature |

## Steps

Set these first. `$SRC` must be outside every web folder.

```bash
SITE=/path/to/the/hq/site          # the WordPress folder
SRC=$HOME/delivery-hq              # working files
ADDRESS=https://the-hq-address     # no slash at the end
ENGINE_ZIP=/path/to/the/engine.zip # a checked Delivery Engine package, dev.7 or newer
COMMIT=master                      # the commit of this repository to install
```

**1. Check the server. Stop if a line is wrong.**

```bash
wp --path="$SITE" option get siteurl
wp --path="$SITE" core version
wp --path="$SITE" plugin list
wp --path="$SITE" eval 'echo "products: ", count( wc_get_products( [ "limit" => 5 ] ) ), ", orders: ", count( wc_get_orders( [ "limit" => 5 ] ) ), "\n";'
wp --path="$SITE" eval 'echo PHP_VERSION, " ", extension_loaded("sodium") ? "sodium" : "NO SODIUM", " ", extension_loaded("curl") ? "curl" : "NO CURL", "\n";'
sha256sum "$ENGINE_ZIP"
```

The address must be HQ's own, both counts must be 0, and the checksum must be the one recorded for that package.

**2. Back up**, even when the site is empty.

```bash
mkdir -p "$SRC" && chmod 700 "$SRC"
wp --path="$SITE" db export "$SRC/before-hq.sql"
cp "$SITE/wp-config.php" "$SRC/wp-config.before-hq.php"
```

**3. Get HQ's files.** The tests stay outside the web folder.

```bash
git clone --quiet https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine.git "$SRC/repo"
git -C "$SRC/repo" checkout --quiet "$COMMIT"
git -C "$SRC/repo" rev-parse HEAD
mkdir "$SITE/wp-content/plugins/cetech-delivery-hq"
cp -R "$SRC/repo/hq/cetech-delivery-hq.php" "$SRC/repo/hq/src" "$SITE/wp-content/plugins/cetech-delivery-hq/"
```

**4. Set the site secret, then activate.** The secret is not shown.

```bash
wp --path="$SITE" config set CETECH_HQ_SITE_SECRET "$(openssl rand -hex 32)" --quiet
wp --path="$SITE" option update blog_public 0
wp --path="$SITE" rewrite structure '/%postname%/'
wp --path="$SITE" plugin install "$ENGINE_ZIP" --activate
wp --path="$SITE" plugin activate cetech-delivery-hq
wp --path="$SITE" cetech-hq status
```

It must say `Switch: off`.

**5. Check that it is off, from outside.** The answer must be 503 with `hq_paused`.

```bash
curl -sS -i "$ADDRESS/wp-json/cetech-de/v1/hq/options"
```

**6. Try it with made-up prices.** The keys go to a private file, not to the screen.

```bash
wp --path="$SITE" cetech-hq rules publish "$SRC/repo/hq/tests/cases/rules.json"
( umask 077
  wp --path="$SITE" cetech-hq client add check-shop --role=shop --channels=test_shop > "$SRC/shop.txt"
  wp --path="$SITE" cetech-hq client add check-bridge --role=bridge --channels=test_shop > "$SRC/bridge.txt" )
wp --path="$SITE" cetech-hq switch on
HQ_URL="$ADDRESS/wp-json/cetech-de/v1/hq" \
HQ_SHOP_KEY=$(sed -n 's/^Key: //p' "$SRC/shop.txt") HQ_SHOP_SECRET=$(sed -n 's/^Signing secret: //p' "$SRC/shop.txt") \
HQ_BRIDGE_KEY=$(sed -n 's/^Key: //p' "$SRC/bridge.txt") HQ_BRIDGE_SECRET=$(sed -n 's/^Signing secret: //p' "$SRC/bridge.txt") \
php "$SRC/repo/hq/tests/live/check.php"
```

It must end with `0 failed`. If every signed call fails with 401, the `Authorization` header is probably lost on the way to PHP.

**7. Leave it off**, with the trial keys gone.

```bash
wp --path="$SITE" cetech-hq switch off
wp --path="$SITE" cetech-hq client revoke check-shop
wp --path="$SITE" cetech-hq client revoke check-bridge
rm "$SRC/shop.txt" "$SRC/bridge.txt"
wp --path="$SITE" cetech-hq status
```

Real prices and real clients come later, as a new rule set version and new keys.

## Go back

`wp cetech-hq switch off` stops HQ at once; clients then use their fallback. To remove it, deactivate `cetech-delivery-hq`, then delete its folder. To undo everything on this site, also restore `before-hq.sql` and `wp-config.before-hq.php` from step 2.
