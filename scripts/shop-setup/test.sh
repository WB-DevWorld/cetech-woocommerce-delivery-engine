#!/usr/bin/env bash
# Tries shop-delivery.php with example.json on a throwaway shop. Never point it at a real shop.
#   bash test.sh <folder of the shop> <wp-cli.phar>
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
SITE="$1"
PHAR="$2"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

wp() {
	php -d memory_limit=512M "$PHAR" --allow-root --path="$SITE" "$@" 2>&1
}
fail() {
	echo "FAILED: $1" >&2
	exit 1
}
# expect <text> <what is tested> <arguments of the script>
expect() {
	local text="$1" what="$2" out
	shift 2
	out="$(wp eval-file "$HERE/shop-delivery.php" "$@" --user=1 || true)"
	grep -qF "$text" <<<"$out" || { echo "$out" | tail -30 >&2; fail "$what"; }
	echo "ok: $what"
}
# Everything a customer's price comes from, without the date and time of the last change.
active() {
	wp eval 'global $wpdb; foreach ( [ "delivery_offers", "destination_zones", "rate_cards" ] as $table ) {
		echo implode( ",", $wpdb->get_col( "SELECT internal_code FROM {$wpdb->prefix}delivery_engine_{$table} WHERE status = \"active\" ORDER BY id" ) ), "\n";
	}' | tail -3
}

# The options whose date rules every step of a shopper reads.
dated() {
	wp eval 'require_once ABSPATH . "wp-admin/includes/class-wp-screen.php"; require_once ABSPATH . "wp-admin/includes/screen.php"; set_current_screen( "dashboard" );
	$setup = \CetechDeliveryEngine\Bootstrap\Plugin::instance()->container()->get( \CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRulesScreenGateway::class )->setup(); global $wpdb;
	echo "dated:"; foreach ( $setup->value->delivery_option_ids as $id ) { echo " ", $wpdb->get_var( $wpdb->prepare( "SELECT internal_code FROM {$wpdb->prefix}delivery_engine_delivery_offers WHERE id = %d", $id ) ); }' --user=1 | grep -o 'dated:.*'
}

URL="$(wp option get home | tail -1)"
sed "s#https://shop.example#$URL#" "$HERE/example.json" >"$WORK/shop.json"
sed 's/"amount": "11"/"amount": 11/; s/"holidays"/"holiday"/; s/free_from_amount/free_form_amount/' "$WORK/shop.json" >"$WORK/wrong.json"
BEFORE="$(active)"
DATED_BEFORE="$(dated)"

expect 'The settings file is for https://shop.example' 'a file for another shop is refused' check "$HERE/example.json"
expect 'unknown entries: holiday; charge 0: amount as text, such as "50"; charge 0: unknown rules free_form_amount' 'wrong entries are named' apply "$WORK/wrong.json" "$WORK/record.json"
[[ ! -e "$WORK/record.json" && "$(active)" == "$BEFORE" ]] || fail 'a refused file must change nothing'
sed 's/"ex_other": {/"ex_other": { "route": "air",/' "$WORK/shop.json" >"$WORK/air.json"
expect 'Customers would never see the option ex_other' 'a route that no product allows is named' check "$WORK/air.json"
sed 's/"name": "Rest of the country",/"name": "Abroad", "country": "US",/; s/"amount": "22"/"amount": "22", "currency": "USD"/' "$WORK/shop.json" >"$WORK/abroad.json"
expect 'There are charges in USD, but no currency switcher' 'a charge that nothing can convert is named' check "$WORK/abroad.json"
expect 'Ready to apply.' 'check' check "$WORK/shop.json"
expect 'Success: Applied.' 'apply' apply "$WORK/shop.json" "$WORK/record.json"
[[ "$(active)" == $'ex_next_day,ex_other\nex_near,ex_far\nex_next_day,ex_other' ]] || fail "after apply: $(active)"
[[ "$(dated)" == 'dated: ex_next_day' ]] || fail "only the new option with a date may be in the list of the date rules: $(dated)"
echo 'ok: options that were switched off left the list of the date rules'
expect 'These settings are already here.' 'applying twice is refused' apply "$WORK/shop.json" "$WORK/second.json"
expect 'Success: Undone.' 'undo' undo "$WORK/shop.json" "$WORK/record.json"
[[ "$(active)" == "$BEFORE" ]] || fail "after undo: $(active)"
[[ "$(dated)" == "$DATED_BEFORE" ]] || fail "the list of the date rules after undo: $(dated), before: $DATED_BEFORE"
echo 'The setup script works.'
