#!/usr/bin/env bash
# Builds a fresh throwaway shop for the browser order tests: WordPress, WooCommerce,
# Storefront, this plugin, one delivery price, one pickup location and two products.
# It deletes and rebuilds its own work folder and database. Never point it at a real shop.
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(cd "$HERE/../.." && pwd)"
WORK="${BROWSER_ORDERS_WORK:-${RUNNER_TEMP:-/tmp}/cetech-de-browser-orders}"
SITE_PORT="${BROWSER_ORDERS_PORT:-8086}"
DB_HOST="${BROWSER_ORDERS_DB_HOST:-127.0.0.1}"
DB_PORT="${BROWSER_ORDERS_DB_PORT:-3306}"
DB_USER="${BROWSER_ORDERS_DB_USER:-root}"
DB_PASSWORD="${BROWSER_ORDERS_DB_PASSWORD:-wordpress}"
DB_NAME="cetech_de_browser_orders"

WP_VERSION="7.2"
WOO_VERSION="11.4.1"
STOREFRONT_VERSION="4.6.1"
WP_CLI_VERSION="2.12.0"

# Everything comes from GitHub releases, so a slow wordpress.org can't fail the job.
# Change a version and its checksum together.
WOO_SHA256="33059bd2dec09c0574a876d29f2a03f990ab01a778d95acd086d45ff6cad298b"
STOREFRONT_SHA256="c5b492bfd33a2c50dcdfa8ffa2fe3bbce6531407313ca51e4d6b0383f1253c77"
WP_CLI_SHA256="ce34ddd838f7351d6759068d09793f26755463b4a4610a5a5c0a97b68220d85c"

SITE="$WORK/site"
DOWNLOADS="$WORK/downloads"
mkdir -p "$DOWNLOADS"

# download <url> <file> <sha256, or empty>
download() {
	local file="$DOWNLOADS/$2"
	if [[ ! -f "$file" ]]; then
		curl -fsSL --retry 4 --retry-all-errors -o "$file.part" "$1"
		mv "$file.part" "$file"
	fi
	if [[ -n "$3" ]] && ! echo "$3  $file" | sha256sum -c --status -; then
		rm -f "$file"
		echo "Wrong checksum: $1" >&2
		exit 1
	fi
}

# GitHub makes the WordPress archive on request, so its checksum may change. The version is checked below.
download "https://github.com/WordPress/WordPress/archive/refs/tags/${WP_VERSION}.tar.gz" "wordpress-${WP_VERSION}.tar.gz" ""
download "https://github.com/woocommerce/woocommerce/releases/download/${WOO_VERSION}/woocommerce.zip" "woocommerce-${WOO_VERSION}.zip" "$WOO_SHA256"
download "https://github.com/woocommerce/storefront/releases/download/${STOREFRONT_VERSION}/storefront.zip" "storefront-${STOREFRONT_VERSION}.zip" "$STOREFRONT_SHA256"
download "https://github.com/wp-cli/wp-cli/releases/download/v${WP_CLI_VERSION}/wp-cli-${WP_CLI_VERSION}.phar" "wp-cli.phar" "$WP_CLI_SHA256"

wp() {
	php -d memory_limit=512M "$DOWNLOADS/wp-cli.phar" --allow-root --path="$SITE" "$@"
}

rm -rf "$SITE"
mkdir -p "$SITE"
tar -xzf "$DOWNLOADS/wordpress-${WP_VERSION}.tar.gz" --strip-components=1 -C "$SITE"
unzip -q "$DOWNLOADS/woocommerce-${WOO_VERSION}.zip" -d "$SITE/wp-content/plugins"
unzip -q "$DOWNLOADS/storefront-${STOREFRONT_VERSION}.zip" -d "$SITE/wp-content/themes"
# The same files as a release package, without development tools.
bash "$ROOT/scripts/ci-stage-production-tree.sh" "$SITE/wp-content/plugins/cetech-woocommerce-delivery-engine" >"$WORK/plugin-build.log" 2>&1 \
	|| { cat "$WORK/plugin-build.log" >&2; exit 1; }

# The separate payment plugin beside it. It stays switched off until its own tests switch it on.
cp -R "$ROOT/manual-momo" "$SITE/wp-content/plugins/cetech-manual-momo"
# Also separate. Only scripts/shop-accounts/check.php switches it on.
cp -R "$ROOT/shop-accounts" "$SITE/wp-content/plugins/cetech-shop-accounts"

DB_HOST="$DB_HOST" DB_PORT="$DB_PORT" DB_USER="$DB_USER" DB_PASSWORD="$DB_PASSWORD" DB_NAME="$DB_NAME" php -r '
	mysqli_report( MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT );
	$db = new mysqli( getenv( "DB_HOST" ), getenv( "DB_USER" ), getenv( "DB_PASSWORD" ), "", (int) getenv( "DB_PORT" ) );
	$db->query( "DROP DATABASE IF EXISTS `" . getenv( "DB_NAME" ) . "`" );
	$db->query( "CREATE DATABASE `" . getenv( "DB_NAME" ) . "` CHARACTER SET utf8mb4" );
'
wp config create --dbname="$DB_NAME" --dbuser="$DB_USER" --dbpass="$DB_PASSWORD" --dbhost="${DB_HOST}:${DB_PORT}" --skip-check
wp config set WP_DEBUG true --raw
wp config set WP_DEBUG_LOG true --raw
wp config set WP_DEBUG_DISPLAY false --raw
wp config set WP_HTTP_BLOCK_EXTERNAL true --raw
wp config set DISABLE_WP_CRON true --raw
mkdir -p "$SITE/wp-content/mu-plugins"
echo "<?php add_filter( 'pre_wp_mail', '__return_true' ); // This shop sends no email." >"$SITE/wp-content/mu-plugins/no-mail.php"
cp "$HERE/payment-plugin.php" "$SITE/wp-content/mu-plugins/payment-plugin.php"

wp core install --url="http://127.0.0.1:${SITE_PORT}" --title="Browser orders" --admin_user=admin \
	--admin_password="$(php -r 'echo bin2hex( random_bytes( 12 ) );')" --admin_email=qa@example.com --skip-email
test "$(wp core version)" = "$WP_VERSION"
wp rewrite structure '/%postname%/'
wp theme activate storefront
wp plugin activate woocommerce
wp wc hpos enable --user=1
wp plugin activate cetech-woocommerce-delivery-engine
wp plugin activate cetech-manual-momo
wp eval-file "$HERE/configure.php" --use-include --user=1
wp eval-file "$HERE/check-delivery-setup.php" --use-include --user=1
echo "Shop ready in $SITE"
