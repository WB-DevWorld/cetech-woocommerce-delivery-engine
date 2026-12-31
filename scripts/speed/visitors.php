<?php
/**
 * The speed limits of the project (decision 66) are TARGETS and AT_MOST below. Every speed check uses these.
 *
 * Guests who walk through the shop at the same time. Never places an order.
 *   php visitors.php <base> <product address> <product id> <visitors> <rounds> [name=value …]
 * pause=2 seconds between steps, stop=12 one step may take at most this, more=0.2 seconds between the visitors' starts
 * Environment: PAGE_PASSWORD (name:password), RESOLVE (host:443:address), SPLIT_KEY (ask time-split.php where the time goes)
 * Exit code: 0 = all limits met, 10 = walked, a limit missed, 1 = stopped or refused.
 */
error_reporting( E_ALL );
const TARGETS = [ 'empty cart' => 2.5, 'product page' => 2.5, 'delivery options' => 1.0, 'change of region' => 1.0, 'add to cart' => 1.0, 'add by new page' => 1.0, 'side panel' => 1.0, 'cart page' => 2.5, 'checkout page' => 2.5, 'checkout address' => 1.0 ];
const AT_MOST = [ 'empty cart' => 2.5, 'product page' => 2.5, 'delivery options' => 2.0, 'change of region' => 2.0, 'add to cart' => 2.0, 'add by new page' => 2.0, 'side panel' => 2.0, 'cart page' => 2.5, 'checkout page' => 2.5, 'checkout address' => 2.0 ];
[ , $base, $path, $id, $many, $rounds ] = $argv + [ 1 => '', '', '0', '1', '1' ];
$base = rtrim( $base, '/' );
$set  = [ 'pause' => 0.0, 'stop' => 12.0, 'more' => 0.2, 'max' => 10 ];
foreach ( array_slice( $argv, 6 ) as $pair ) { [ $name, $value ] = explode( '=', $pair, 2 ) + [ 1 => '' ]; if ( ! isset( $set[ $name ] ) ) { exit( "Unknown setting $name\n" ); } $set[ $name ] = (float) $value; }
if ( ! str_starts_with( $base, 'http' ) || (int) $id < 1 || (int) $many < 1 || (int) $many > $set['max'] ) { echo "Refused: address, product number or number of visitors.\n"; exit( 1 ); }

/** One guest. Each yield asks for a page and gets [ code, body, address ] back. */
function guest( string $base, string $path, int $id, float $pause ): Generator {
	yield [ 'empty cart', '/cart/' ]; // What a page costs before the plugin has goods to look after.
	yield $pause;
	$page = yield [ 'product page', $path . '?page-check=' . bin2hex( random_bytes( 5 ) ) ];
	if ( 1 !== preg_match( '~"cetech_de_matching_location_options"\s*,\s*"nonce"\s*:\s*"([0-9a-f]+)"~', $page[1], $nonce ) ) { return 'the product page has no delivery choice'; }
	$ask = static fn( string $region, string $town, string $area ): array => [ 'action' => 'cetech_de_matching_location_options', 'nonce' => $nonce[1], 'product_id' => $id, 'variation_id' => 0, 'country' => 'GH', 'state' => $region, 'city' => $town, 'area' => $area, 'postcode' => '', 'location_key' => '', 'quantity' => 1 ];
	yield $pause;
	yield [ 'delivery options', '/wp-admin/admin-ajax.php', $ask( 'AH', 'Kumasi', 'Adum' ) ];
	yield $pause;
	$is  = yield [ 'change of region', '/wp-admin/admin-ajax.php', $ask( 'AA', 'Accra', 'Osu' ) ];
	$way = null;
	foreach ( json_decode( $is[1], true )['data']['options'] ?? [] as $option ) {
		if ( $option['is_available'] && str_starts_with( (string) $option['delivery_offer_public_label'], 'Next day' ) ) { $way = $option; }
	}
	if ( null === $way ) { return 'no next day delivery for Accra'; }
	yield $pause;
	$form = [ 'quantity' => 1, 'cetech_de_matching_country' => 'GH', 'cetech_de_matching_state' => 'AA', 'cetech_de_matching_city' => 'Accra', 'cetech_de_matching_area' => 'Osu', 'cetech_de_matching_postcode' => '', 'cetech_de_matching_location_key' => '', 'cetech_de_delivery_option_key' => $way['display_key'], 'cetech_de_fulfilment_ui' => 'delivery', 'cetech_de_pdp_context' => json_encode( [ 'matching_location' => [ 'country' => 'GH', 'state' => 'AA', 'city' => 'Accra', 'area' => 'Osu', 'postcode' => '', 'canonical_location_key' => '' ], 'display_key' => $way['display_key'], 'fulfilment_choice' => 'delivery' ] ) ];
	if ( 1 === preg_match( '~"ajax_add_to_cart"\s*:\s*(true|"?1"?|"yes")~', $page[1] ) ) {
		// WoodMart sends the form in the background and shows the answer in its side panel. This is that request.
		$cart = yield [ 'add to cart', '/wp-admin/admin-ajax.php', $form + [ 'action' => 'woodmart_ajax_add_to_cart', 'add-to-cart' => $id ] ];
		$cart = json_decode( $cart[1], true );
		if ( ! is_array( $cart ) || empty( $cart['cart_hash'] ) || str_contains( (string) ( $cart['notices'] ?? '' ), 'error' ) ) { return 'the product was not added: ' . substr( trim( strip_tags( (string) ( $cart['notices'] ?? 'no answer that can be read' ) ) ), 0, 120 ); }
		yield $pause;
		// WooCommerce's own refresh of the panel, asked by the next page when the browser has no stored copy.
		$side = yield [ 'side panel', '/?wc-ajax=get_refreshed_fragments', [ 'time' => time() ] ];
		if ( ( json_decode( $side[1], true )['cart_hash'] ?? '' ) !== $cart['cart_hash'] ) { return 'the side panel does not show the same cart'; }
	} else {
		yield [ 'add by new page', $path, $form + [ 'add-to-cart' => $id ] ];
	}
	yield $pause;
	$cart = yield [ 'cart page', '/cart/' ];
	if ( 1 !== count( array_unique( preg_match_all( '~cart/\?remove_item=([0-9a-f]+)~', $cart[1], $found ) ? $found[1] : [] ) ) ) { return 'the cart does not hold one line'; }
	yield $pause;
	$form = yield [ 'checkout page', '/checkout/' ];
	if ( 1 !== preg_match( '~"update_order_review_nonce"\s*:\s*"([0-9a-f]+)"~', $form[1], $nonce ) ) { return 'the checkout has no form'; }
	yield $pause;
	$sum = yield [ 'checkout address', '/?wc-ajax=update_order_review', [ 'security' => $nonce[1], 'payment_method' => '', 'country' => 'GH', 'state' => 'AA', 'city' => 'Accra', 's_country' => 'GH', 's_state' => 'AA', 's_city' => 'Accra', 'address' => 'Test street', 's_address' => 'Test street', 'has_full_address' => 'true', 'post_data' => http_build_query( [ 'billing_country' => 'GH', 'billing_state' => 'AA', 'billing_city' => 'Accra' ] ) ] ];
	$text = html_entity_decode( strip_tags( (string) ( json_decode( $sum[1], true )['fragments']['.woocommerce-checkout-review-order-table'] ?? '' ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	if ( ! str_contains( $text, number_format( (float) $way['price_amount'], 2 ) ) ) { return 'the checkout does not charge the delivery price of the product page'; }
	return '';
}

$multi = curl_multi_init();
$walks = $times = $faults = [];
$stop  = '';
$left  = array_fill( 0, (int) $many, (int) $rounds );
$begin = static function ( int $n ) use ( &$walks, $base, $path, $id, $set ): void {
	$curl = curl_init();
	curl_setopt_array( $curl, [ CURLOPT_COOKIEFILE => '', CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_TIMEOUT => 60, CURLOPT_ENCODING => '', CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; page-check)' ] );
	if ( getenv( 'PAGE_PASSWORD' ) ) { curl_setopt_array( $curl, [ CURLOPT_HTTPAUTH => CURLAUTH_BASIC, CURLOPT_USERPWD => (string) getenv( 'PAGE_PASSWORD' ) ] ); }
	if ( getenv( 'RESOLVE' ) ) { curl_setopt( $curl, CURLOPT_RESOLVE, [ (string) getenv( 'RESOLVE' ) ] ); }
	$walks[ $n ] = [ 'curl' => $curl, 'walk' => guest( $base, $path, (int) $id, $set['pause'] ), 'wait' => 0.0, 'name' => null ];
};
$go = static function ( int $n ) use ( &$walks, &$faults, &$left, $multi, $base, $begin ): void {
	$one = &$walks[ $n ];
	$ask = $one['walk']->valid() ? $one['walk']->current() : null;
	if ( null === $ask ) {
		$fault = $one['walk']->getReturn();
		if ( '' !== $fault ) { $faults[] = $fault; }
		unset( $one, $walks[ $n ] );
		if ( --$left[ $n ] > 0 ) { $begin( $n ); }
		return;
	}
	if ( is_float( $ask ) ) { $one['wait'] = microtime( true ) + $ask; $one['walk']->next(); return; }
	$one['name'] = $ask[0];
	curl_setopt_array( $one['curl'], isset( $ask[2] ) ? [ CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query( $ask[2] ) ] : [ CURLOPT_HTTPGET => true ] );
	$head = [ 'Expect:' ];
	if ( getenv( 'SPLIT_KEY' ) ) { $head[] = 'X-Cetech-Split: ' . getenv( 'SPLIT_KEY' ); $head[] = 'X-Cetech-Step: ' . $ask[0]; }
	curl_setopt_array( $one['curl'], [ CURLOPT_URL => $base . $ask[1], CURLOPT_HTTPHEADER => $head ] );
	curl_multi_add_handle( $multi, $one['curl'] );
};
$start = microtime( true );
for ( $n = 0; $n < (int) $many; $n++ ) { $begin( $n ); $walks[ $n ]['wait'] = $start + $n * $set['more']; }
while ( [] !== $walks && '' === $stop ) {
	foreach ( array_keys( $walks ) as $n ) {
		while ( isset( $walks[ $n ] ) && null === $walks[ $n ]['name'] && microtime( true ) >= $walks[ $n ]['wait'] ) { $go( $n ); }
	}
	curl_multi_exec( $multi, $running );
	curl_multi_select( $multi, 0.02 );
	$running || usleep( 5000 );
	while ( $done = curl_multi_info_read( $multi ) ) {
		foreach ( $walks as $n => $one ) { if ( $one['curl'] === $done['handle'] ) { break; } }
		$code = (int) curl_getinfo( $one['curl'], CURLINFO_RESPONSE_CODE );
		$took = (float) curl_getinfo( $one['curl'], CURLINFO_TOTAL_TIME );
		$body = (string) curl_multi_getcontent( $one['curl'] );
		curl_multi_remove_handle( $multi, $one['curl'] );
		$times[ $one['name'] ][] = $took;
		$walks[ $n ]['name'] = null;
		if ( 200 !== $code || str_contains( $body, 'critical error on this website' ) ) { $stop = "{$one['name']} answered $code"; }
		elseif ( $took > $set['stop'] ) { $stop = sprintf( '%s took %.1f s', $one['name'], $took ); }
		else { $one['walk']->send( [ $code, $body ] ); }
	}
}
$missed = false;
printf( "%d visitors, %d rounds each, %.0f s\n", $many, $rounds, microtime( true ) - $start );
foreach ( $times as $name => $list ) {
	sort( $list );
	$slow   = $list[ (int) ceil( count( $list ) * 0.75 ) - 1 ]; // Three of four visits must meet the target.
	$state  = $slow <= TARGETS[ $name ] ? 'good' : ( $slow <= AT_MOST[ $name ] ? 'within the limit' : 'TOO SLOW' );
	$missed = $missed || 'TOO SLOW' === $state;
	printf( "%-17s middle %5.2f  3 of 4 %5.2f  slowest %5.2f  (%d)  target %.1f: %s\n", $name, $list[ intdiv( count( $list ), 2 ) ], $slow, end( $list ), count( $list ), TARGETS[ $name ], $state );
}
foreach ( array_count_values( $faults ) as $fault => $times_seen ) { echo "BAD  $fault ($times_seen times)\n"; }
if ( '' !== $stop ) { echo "STOPPED  $stop\n"; exit( 1 ); }
exit( [] !== $faults ? 1 : ( $missed ? 10 : 0 ) );
