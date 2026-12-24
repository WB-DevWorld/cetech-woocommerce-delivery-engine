<?php
/**
 * Calls a running HQ the way real clients do: over HTTP, with keys and signatures. Use a throwaway
 * site only. It writes quotes, records and master data. Set-up is in hq/README.md.
 *
 *   HQ_URL=http://127.0.0.1:8099/wp-json/cetech-de/v1/hq \
 *   HQ_SHOP_KEY=… HQ_SHOP_SECRET=… HQ_BRIDGE_KEY=… HQ_BRIDGE_SECRET=… php hq/tests/live/check.php
 */

declare(strict_types=1);

require dirname( __DIR__, 2 ) . '/src/Api/Signature.php';

const CASES = __DIR__ . '/../cases/';

$failed = 0;
$passed = 0;

function prepare( string $method, string $path, ?array $body, string $who, array $headers = [], string $query = '' ): CurlHandle {
	$text = null === $body ? '' : json_encode( $body, JSON_THROW_ON_ERROR );
	$time = time();
	$headers += [
		'Expect'         => '',
		'Content-Type'   => 'application/json',
		'Authorization'  => 'Bearer ' . getenv( "HQ_{$who}_KEY" ),
		'X-HQ-Timestamp' => (string) $time,
		'X-HQ-Signature' => CetechDeliveryHq\Api\Signature::make( (string) getenv( "HQ_{$who}_SECRET" ), $time, $method, $path, $text ),
	];
	$curl = curl_init( getenv( 'HQ_URL' ) . $path . $query );
	curl_setopt_array(
		$curl,
		[
			CURLOPT_CUSTOMREQUEST  => $method,
			CURLOPT_POSTFIELDS     => $text,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_HEADER         => true,
			CURLOPT_TIMEOUT        => 60,
			CURLOPT_NOPROXY        => '*',
			CURLOPT_HTTPHEADER     => array_map( static fn ( string $name, string $value ): string => "$name: $value", array_keys( $headers ), $headers ),
		]
	);

	return $curl;
}

function read( CurlHandle $curl, string $answer ): array {
	$size = curl_getinfo( $curl, CURLINFO_HEADER_SIZE );

	return [ 'status' => curl_getinfo( $curl, CURLINFO_RESPONSE_CODE ), 'headers' => substr( $answer, 0, $size ), 'body' => json_decode( substr( $answer, $size ), true ), 'seconds' => curl_getinfo( $curl, CURLINFO_TOTAL_TIME ) ];
}

function call( string $method, string $path, ?array $body = null, string $who = 'SHOP', array $headers = [], string $query = '' ): array {
	$curl = prepare( $method, $path, $body, $who, $headers, $query );

	return read( $curl, (string) curl_exec( $curl ) );
}

/** @param list<CurlHandle> $calls */
function together( array $calls ): array {
	$multi = curl_multi_init();
	foreach ( $calls as $curl ) {
		curl_multi_add_handle( $multi, $curl );
	}
	do {
		curl_multi_exec( $multi, $running );
		curl_multi_select( $multi, 0.1 );
	} while ( $running > 0 );

	return array_map( static fn ( CurlHandle $curl ): array => read( $curl, (string) curl_multi_getcontent( $curl ) ), $calls );
}

function check( string $what, bool $holds, mixed $seen = null ): void {
	global $failed, $passed;
	$holds ? ++$passed : ++$failed;
	echo ( $holds ? 'ok    ' : 'FAIL  ' ) . $what . ( $holds ? '' : ' ' . substr( (string) json_encode( $seen ), 0, 600 ) ) . "\n";
}

function holds( mixed $expected, mixed $actual ): bool {
	if ( ! is_array( $expected ) ) {
		return $expected === $actual;
	}
	if ( ! is_array( $actual ) || ( array_is_list( $expected ) && count( $expected ) !== count( $actual ) ) ) {
		return false;
	}
	foreach ( $expected as $key => $value ) {
		if ( ! array_key_exists( $key, $actual ) || ! holds( $value, $actual[ $key ] ) ) {
			return false;
		}
	}

	return true;
}

$run      = bin2hex( random_bytes( 4 ) );
$case     = static fn ( string $name ): array => json_decode( (string) file_get_contents( CASES . $name . '.json' ), true, 32, JSON_THROW_ON_ERROR );
$cart     = $case( '01_one_line_standard' )['request']['body'];
$products = [
	[ 'product_code' => 'T-SMALL', 'delivery_class' => 'small_parcel', 'packed_weight_kg' => 0.5 ],
	[ 'product_code' => 'T-BULKY', 'delivery_class' => 'truck_load', 'packed_weight_kg' => 300 ],
	[ 'product_code' => 'T-NOFACTS', 'delivery_class' => 'small_parcel' ],
];
for ( $i = 0; $i < 3000; $i++ ) {
	$products[] = [ 'product_code' => "Bulk 50% é \"$i\"", 'delivery_class' => 'small_parcel', 'packed_weight_kg' => 1.0 ];
}
$set = static fn ( array $items ): array => [ 'source' => 'test', 'generated_at' => gmdate( 'Y-m-d\TH:i:s\Z' ), 'items' => $items ];

$sent = call( 'PUT', '/masters/products', $set( $products ), 'BRIDGE' );
check( sprintf( 'takes 3,003 products (%.1f s)', $sent['seconds'] ), 200 === $sent['status'] && 3003 === array_sum( array_intersect_key( $sent['body'], [ 'created' => 1, 'updated' => 1, 'unchanged' => 1 ] ) ), $sent );
$sent = call( 'PUT', '/masters/products', $set( $products ), 'BRIDGE' );
check( 'the same set again changes nothing', 3003 === ( $sent['body']['unchanged'] ?? 0 ), $sent );
$old  = call( 'PUT', '/masters/products', [ 'generated_at' => '2020-01-01T00:00:00Z' ] + $set( $products ), 'BRIDGE' );
check( 'refuses an older set', 'stale_masters' === ( $old['body']['code'] ?? '' ), $old );

$mixed = $set( $products );
$mixed['items'][0]['flags'] = [ 'no such mark' ];
$mixed['items'][5]['packed_weight_kg'] = 2.0;
$sent  = call( 'PUT', '/masters/products', $mixed, 'BRIDGE' );
check( 'refuses one bad product and takes the others', 200 === $sent['status'] && [ 'T-SMALL', 'unknown_value', 'flags' ] === array_values( array_intersect_key( $sent['body']['refused'][0] ?? [], [ 'product_code' => 1, 'code' => 1, 'field' => 1 ] ) ) && 1 === $sent['body']['updated'] && 3001 === $sent['body']['unchanged'], $sent );
$stop  = call( 'POST', '/quotes', $cart );
check( 'gives no price for the refused product', false === ( $stop['body']['payable'] ?? null ) && 'missing_product_facts' === $stop['body']['unpriced_lines'][0]['reason'], $stop );
$sent  = call( 'PUT', '/masters/products', $set( $products ), 'BRIDGE' );
check( 'takes it again once it is right', [] === ( $sent['body']['refused'] ?? null ) && 2 === $sent['body']['updated'], $sent );

foreach ( [ '01_one_line_standard', '02_mixed_delivery_and_pickup', '03_outside_area', '04_bulky_needs_staff_quote' ] as $name ) {
	$answer = call( 'POST', '/quotes', $case( $name )['request']['body'] );
	check( sprintf( 'agreed case %s (%d ms)', $name, 1000 * $answer['seconds'] ), 200 === $answer['status'] && holds( $case( $name )['expect'], $answer['body'] ), $answer );
}
$goods = static fn ( string $amount ): array => [ 'cart_subtotal' => [ 'amount' => $amount, 'currency' => 'XTS' ] ];
$free  = array_map( static fn ( string $amount ): array => call( 'POST', '/quotes', $goods( $amount ) + $cart ), [ '499.99', '500.00' ] );
check( 'delivers free from the order value on the price', [ '10.00', '0.00' ] === array_map( static fn ( array $a ): ?string => $a['body']['total']['amount'] ?? null, $free ) && true === $free[1]['body']['payable'], $free );
$sold  = call( 'POST', '/quotes', [ 'lines' => [ [ 'seller' => 'Second Company' ] + $cart['lines'][0] ] ] + $cart );
check( 'names the company that books the charge', [ 'Test Company', 'Second Company' ] === [ $free[0]['body']['groups'][0]['charged_by'] ?? null, $sold['body']['groups'][0]['charged_by'] ?? null ], $sold );

$quote   = call( 'POST', '/quotes', $cart )['body'];
$confirm = static fn ( array $quote, string $order, string $amount = '10.00' ): array => [ 'channel' => 'test_shop', 'store_order_id' => $order, 'charged_total' => [ 'amount' => $amount, 'currency' => 'XTS' ], 'cart_hash' => $quote['cart_hash'], 'destination' => $cart['destination'], 'lines' => $cart['lines'] ];
$path    = static fn ( array $quote ): string => '/quotes/' . $quote['quote_id'] . '/confirm';
$answer  = call( 'POST', $path( $quote ), $confirm( $quote, "$run-5", '5.00' ) );
check( 'agreed case 05_confirm_mismatch', holds( $case( '05_confirm_mismatch' )['expect'], $answer['body'] ), $answer );

$quote   = call( 'POST', '/quotes', $cart )['body'];
$answers = together( array_map( static fn (): CurlHandle => prepare( 'POST', $path( $quote ), $confirm( $quote, "$run-6" ), 'SHOP' ), range( 1, 6 ) ) );
check( 'six confirms at once give one record', [ 200 ] === array_values( array_unique( array_column( $answers, 'status' ) ) ) && 1 === count( array_unique( array_map( static fn ( array $a ): string => $a['body']['record_id'], $answers ) ) ), $answers );
$quote   = call( 'POST', '/quotes', $cart )['body'];
$answers = together( array_map( static fn ( int $n ): CurlHandle => prepare( 'POST', $path( $quote ), $confirm( $quote, "$run-7-$n" ), 'SHOP' ), range( 1, 6 ) ) );
$codes   = array_count_values( array_column( $answers, 'status' ) );
check( 'one quote raced by six orders serves one', 1 === ( $codes[200] ?? 0 ) && 5 === ( $codes[409] ?? 0 ), $codes );

$quote  = call( 'POST', '/quotes', $cart )['body'];
$order  = "$run order #8 é";
$record = call( 'POST', $path( $quote ), $confirm( $quote, $order ) )['body']['record'];
$read   = call( 'GET', '/records/test_shop/' . rawurlencode( $order ), null, 'BRIDGE' );
check( 'reads back an order whose number has spaces and signs', $record === $read['body'], [ $record, $read ] );
$events  = '/records/' . $record['record_id'] . '/events';
$event   = [ 'event_id' => 'e1', 'group_id' => $record['snapshot']['groups'][0]['group_id'], 'status' => 'delivered', 'at' => gmdate( 'Y-m-d\TH:i:s\Z' ) ];
$results = array_count_values( array_map( static fn ( array $a ): string => $a['body']['result'] ?? 'none', together( array_map( static fn (): CurlHandle => prepare( 'POST', $events, $event, 'BRIDGE' ), range( 1, 6 ) ) ) ) );
check( 'one status posted six times at once counts once', [ 'applied' => 1, 'repeat' => 5 ] == $results, $results ); // phpcs:ignore Universal.Operators.StrictComparisons
$read = call( 'GET', '/records/test_shop/' . rawurlencode( $order ), null, 'BRIDGE' );
check( 'the record shows it as delivered', 'delivered' === ( $read['body']['groups_status'][0]['status'] ?? '' ), $read );

$rules = call( 'GET', '/rule-sets/current', null, 'SHOP', [], '?channel=test_shop' );
preg_match( '/^etag: (.+?)\r?$/mi', $rules['headers'], $tag );
check( 'gives the rules, then 304', 200 === $rules['status'] && 304 === call( 'GET', '/rule-sets/current', null, 'SHOP', [ 'If-None-Match' => $tag[1] ?? '' ], '?channel=test_shop' )['status'], $rules['status'] );
$options = call( 'GET', '/options', null, 'SHOP', [], '?channel=test_shop&product_code=T-SMALL&country=GH&region=Test%20Region' );
check( 'lists the choices for one product', [ 'std', 'exp', 'pick' ] === array_column( $options['body']['offers'] ?? [], 'offer_id' ), $options );

$refusals = [
	'a wrong key'             => [ 'unauthorised', call( 'POST', '/quotes', $cart, 'SHOP', [ 'Authorization' => 'Bearer nobody-0123456789abcdef' ] ) ],
	'a wrong signature'       => [ 'bad_signature', call( 'POST', $path( $quote ), $confirm( $quote, 'x' ), 'SHOP', [ 'X-HQ-Signature' => 'no' ] ) ],
	'a shop posting a status' => [ 'forbidden_call', call( 'POST', $events, $event ) ],
	'a call that is not there' => [ 'not_found', call( 'DELETE', '/quotes', $cart ) ],
	'a body that is not JSON' => [ 'invalid_request', ( static function () use ( $cart ): array {
		$curl = prepare( 'POST', '/quotes', $cart, 'SHOP' );
		curl_setopt( $curl, CURLOPT_POSTFIELDS, '{bad' );
		return read( $curl, (string) curl_exec( $curl ) );
	} )() ],
];
foreach ( $refusals as $what => [ $code, $answer ] ) {
	check( "refuses $what", $code === ( $answer['body']['code'] ?? '' ) && $answer['status'] === $answer['body']['status'] && str_contains( strtolower( $answer['headers'] ), 'application/problem+json' ), $answer );
}

echo "\n$passed passed, $failed failed\n";
exit( $failed > 0 ? 1 : 0 );
