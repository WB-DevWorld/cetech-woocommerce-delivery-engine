<?php
/**
 * A WooCommerce REST key on the `cetech-de/v1` routes, over HTTP, as ERPNext sends it: every
 * call of one delivery, from the shipment id to `delivered`. The other REST checks set the
 * current user themselves, so they cannot show that a key signs in.
 *
 * Run with `wp eval-file … <base URL>` on a disposable site that is served at that address, with
 * the switches enable_rest_api and enable_shipment_records on. It adds and removes a user role, a
 * user, two keys and a must-use file, and sets the site's address and permalinks back afterwards.
 */
declare(strict_types=1);

use CetechDeliveryEngine\Bootstrap\Plugin;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;

$cetech_base = rtrim( (string) ( $args[0] ?? '' ), '/' );
if ( '' === $cetech_base ) {
	fwrite( STDERR, "Give the address the site is served at.\n" );
	exit( 1 );
}

// WooCommerce takes a key as a user name and password over https only. The test server has no
// certificate, so it is told about https the way a proxy in front of a shop tells it.
$cetech_https = WPMU_PLUGIN_DIR . '/cetech-test-https.php';
wp_mkdir_p( WPMU_PLUGIN_DIR );
file_put_contents( $cetech_https, "<?php\nif ( 'https' === ( \$_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '' ) ) { \$_SERVER['HTTPS'] = 'on'; }\n" );

// WP-CLI installs a site with its folder name in the address (`…:8085/clean`), although it is
// served without it. The key sign-in compares the request with the site's own address.
$cetech_addresses = [ 'home' => (string) get_option( 'home' ), 'siteurl' => (string) get_option( 'siteurl' ) ];
foreach ( array_keys( $cetech_addresses ) as $cetech_option ) {
	update_option( $cetech_option, $cetech_base );
}

$cetech_permalinks = (string) get_option( 'permalink_structure' );
$cetech_set_links  = static function ( string $structure ): void {
	global $wp_rewrite;
	$wp_rewrite->set_permalink_structure( $structure );
	flush_rewrite_rules( false );
};
$cetech_set_links( '/%postname%/' );

// The integration's own user: the two capabilities the writes need, and nothing of the shop.
add_role( 'cetech_test_integration', 'Test integration', [ 'read' => true, 'manage_shipments' => true, 'update_shipment_status' => true ] );
$cetech_user = (int) wp_insert_user( [ 'user_login' => 'cetech-test-' . wp_generate_password( 8, false ), 'user_pass' => wp_generate_password(), 'role' => 'cetech_test_integration' ] );

$cetech_key = static function ( string $permissions ) use ( $cetech_user ): string {
	global $wpdb;
	$key    = 'ck_' . wc_rand_hash();
	$secret = 'cs_' . wc_rand_hash();
	$wpdb->insert(
		$wpdb->prefix . 'woocommerce_api_keys',
		[
			'user_id'         => $cetech_user,
			'description'     => 'cetech test',
			'permissions'     => $permissions,
			'consumer_key'    => wc_api_hash( $key ),
			'consumer_secret' => $secret,
			'truncated_key'   => substr( $key, -7 ),
		]
	);

	return $key . ':' . $secret;
};

$cetech_clean_up = static function () use ( $cetech_https, $cetech_addresses, $cetech_permalinks, $cetech_set_links, $cetech_user ): void {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/user.php';
	$wpdb->delete( $wpdb->prefix . 'woocommerce_api_keys', [ 'user_id' => $cetech_user ] );
	wp_delete_user( $cetech_user );
	remove_role( 'cetech_test_integration' );
	$cetech_set_links( $cetech_permalinks );
	foreach ( $cetech_addresses as $option => $address ) {
		update_option( $option, $address );
	}
	unlink( $cetech_https );
};

$cetech_check = static function ( bool $ok, string $what ) use ( $cetech_clean_up ): void {
	if ( ! $ok ) {
		$cetech_clean_up();
		fwrite( STDERR, "REST with a WooCommerce key: {$what}\n" );
		exit( 1 );
	}
};

/** @return array{status: int, body: array<string, mixed>, replayed: bool} */
$cetech_send = static function ( string $method, string $path, string $key, ?array $body = null, ?string $idempotency_key = null ) use ( $cetech_base ): array {
	$headers = [ 'X-Forwarded-Proto' => 'https', 'Content-Type' => 'application/json' ];
	if ( '' !== $key ) {
		$headers['Authorization'] = 'Basic ' . base64_encode( $key );
	}
	if ( 'POST' === $method ) {
		$headers['Idempotency-Key'] = $idempotency_key ?? wp_generate_uuid4();
	}
	$answer = wp_remote_request(
		$cetech_base . $path,
		[ 'method' => $method, 'headers' => $headers, 'body' => null === $body ? null : (string) wp_json_encode( $body ), 'timeout' => 30, 'redirection' => 0 ]
	);
	if ( is_wp_error( $answer ) ) {
		return [ 'status' => 0, 'body' => [ 'code' => $answer->get_error_message() ], 'replayed' => false ];
	}

	return [
		'status'   => (int) wp_remote_retrieve_response_code( $answer ),
		'body'     => (array) json_decode( wp_remote_retrieve_body( $answer ), true ),
		'replayed' => 'true' === wp_remote_retrieve_header( $answer, 'idempotency-replayed' ),
	];
};
$cetech_expect = static function ( array $answer, int $status, string $what, string $code = '' ) use ( $cetech_check ): void {
	$got = (string) ( $answer['body']['code'] ?? '' );
	$cetech_check( $status === $answer['status'] && ( '' === $code || $code === $got ), "{$what} answered {$answer['status']} {$got}, not {$status} {$code}" );
};

$cetech_write = $cetech_key( 'read_write' );
$cetech_read  = $cetech_key( 'read' );
$cetech_order = wc_create_order();
$cetech_id    = Plugin::instance()->container()->get( ShipmentRepositoryInterface::class )->create(
	Shipment::create( $cetech_order->get_id(), 'smoke|delivery|1', ShipmentStatus::AwaitingFulfilment, 'in_warehouse', 'delivery', currency_code: 'GHS' )
)->id;
$cetech_api      = '/wp-json/cetech-de/v1';
$cetech_shipment = $cetech_api . '/shipments/' . $cetech_id;

// Who is let in.
$cetech_expect( $cetech_send( 'GET', $cetech_shipment, '' ), 401, 'reading without a key' );
$cetech_expect( $cetech_send( 'GET', $cetech_shipment, 'ck_wrong:cs_wrong' ), 401, 'reading with a wrong key' );
$cetech_expect( $cetech_send( 'GET', $cetech_shipment, $cetech_read ), 200, 'reading with a read key' );
$cetech_expect( $cetech_send( 'GET', '/?rest_route=/cetech-de/v1/shipments/' . $cetech_id, $cetech_read ), 200, 'reading at the plain address' );
$cetech_expect( $cetech_send( 'POST', $cetech_shipment . '/status', $cetech_read, [ 'status' => 'processing' ] ), 401, 'writing with a read key' );

// One delivery, in the order ERPNext sends it.
$cetech_answer = $cetech_send( 'GET', $cetech_api . '/orders/' . $cetech_order->get_id() . '/delivery', $cetech_write );
$cetech_expect( $cetech_answer, 200, 'reading the order' );
$cetech_expect( $cetech_send( 'POST', $cetech_shipment . '/status', $cetech_write, [ 'status' => 'dispatched' ] ), 409, 'skipping processing' );
$cetech_expect( $cetech_send( 'POST', $cetech_shipment . '/status', $cetech_write, [ 'status' => 'processing', 'expected_status' => 'awaiting_fulfilment' ] ), 200, 'processing' );

$cetech_tracking = [ 'carrier' => 'Test courier', 'tracking_number' => 'KEY-1', 'tracking_url' => 'https://example.com/KEY-1' ];
$cetech_once     = wp_generate_uuid4();
$cetech_answer   = $cetech_send( 'POST', $cetech_shipment . '/tracking', $cetech_write, $cetech_tracking, $cetech_once );
$cetech_expect( $cetech_answer, 200, 'tracking' );
$cetech_check( ! $cetech_answer['replayed'], 'the first tracking request was called a repeat' );
$cetech_answer = $cetech_send( 'POST', $cetech_shipment . '/tracking', $cetech_write, $cetech_tracking, $cetech_once );
$cetech_expect( $cetech_answer, 200, 'repeating the tracking request' );
$cetech_check( $cetech_answer['replayed'], 'the repeated tracking request ran again' );
$cetech_expect( $cetech_send( 'POST', $cetech_shipment . '/tracking', $cetech_write, [ 'tracking_number' => 'KEY-2', 'expected_tracking_number' => 'OTHER' ] ), 409, 'tracking somebody else changed', 'cetech_de_rest_tracking_conflict' );

$cetech_left = time() - 3600;
$cetech_expect( $cetech_send( 'POST', $cetech_shipment . '/status', $cetech_write, [ 'status' => 'dispatched', 'expected_status' => 'processing', 'occurred_at' => gmdate( 'Y-m-d\TH:i:s\Z', $cetech_left ) ] ), 200, 'dispatched' );
$cetech_expect( $cetech_send( 'POST', $cetech_shipment . '/status', $cetech_write, [ 'status' => 'out_for_delivery', 'expected_status' => 'dispatched' ] ), 200, 'out for delivery' );
$cetech_time = time() - 1800;
$cetech_expect( $cetech_send( 'POST', $cetech_shipment . '/status', $cetech_write, [ 'status' => 'delivered', 'expected_status' => 'out_for_delivery', 'occurred_at' => gmdate( 'Y-m-d\TH:i:s\Z', $cetech_time ) ] ), 200, 'delivered' );

$cetech_answer = $cetech_send( 'GET', $cetech_shipment, $cetech_write );
$cetech_expect( $cetech_answer, 200, 'reading the shipment back' );
$cetech_check(
	'delivered' === ( $cetech_answer['body']['status'] ?? null )
	&& 'KEY-1' === ( $cetech_answer['body']['tracking_number'] ?? null )
	&& $cetech_left === strtotime( (string) ( $cetech_answer['body']['dispatched_at'] ?? '' ) )
	&& $cetech_time === strtotime( (string) ( $cetech_answer['body']['delivered_at'] ?? '' ) ),
	'the shipment read back differs: ' . wp_json_encode( $cetech_answer['body'] )
);

$cetech_clean_up();
echo "rest_woocommerce_key=ok\n";
