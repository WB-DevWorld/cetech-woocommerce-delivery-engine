<?php
/**
 * The REST shipment writes on a real WordPress. The unit tests use stand-ins for its request
 * classes, and WordPress casts the id in the URL to an int before the callback runs, which once
 * made every write answer 404. Run with `wp eval-file` on a disposable site with the switches
 * enable_rest_api and enable_shipment_records on.
 */
declare(strict_types=1);

use CetechDeliveryEngine\Bootstrap\Plugin;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;

$cetech_check = static function ( bool $ok, string $what ): void {
	if ( ! $ok ) {
		fwrite( STDERR, "REST shipment writes: {$what}\n" );
		exit( 1 );
	}
};

wp_set_current_user( (int) get_users( [ 'role' => 'administrator', 'fields' => 'ID', 'number' => 1 ] )[0] );
$cetech_shipments = Plugin::instance()->container()->get( ShipmentRepositoryInterface::class );
$cetech_create    = static fn ( int $order_id ): int => $cetech_shipments->create(
	Shipment::create( $order_id, 'smoke|delivery|1', ShipmentStatus::OutForDelivery, 'in_warehouse', 'delivery', currency_code: 'GHS' )
)->id;
$cetech_id    = $cetech_create( 900001 );
$cetech_other = $cetech_create( 900002 );

$cetech_post = static function ( string $path, array $body ): WP_REST_Response {
	$request = new WP_REST_Request( 'POST', '/cetech-de/v1' . $path );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_header( 'Idempotency-Key', wp_generate_uuid4() );
	$request->set_body( (string) wp_json_encode( $body ) );

	return rest_do_request( $request );
};

// The id in the body must not send the write to the other shipment.
$cetech_answer = $cetech_post( "/shipments/{$cetech_id}/tracking", [ 'id' => $cetech_other, 'tracking_number' => 'SMOKE-1' ] );
$cetech_check( 200 === $cetech_answer->get_status(), 'setting tracking answered ' . $cetech_answer->get_status() );
$cetech_check( 'SMOKE-1' === $cetech_shipments->findById( $cetech_id )?->tracking_number, 'the tracking number was not stored' );
$cetech_check( null === $cetech_shipments->findById( $cetech_other )?->tracking_number, 'an id in the body redirected the write' );

$cetech_time   = time() - 3600;
$cetech_answer = $cetech_post( "/shipments/{$cetech_id}/status", [ 'status' => 'delivered', 'occurred_at' => gmdate( 'Y-m-d\TH:i:s\Z', $cetech_time ) ] );
$cetech_check( 200 === $cetech_answer->get_status(), 'the status change answered ' . $cetech_answer->get_status() );
$cetech_check( gmdate( 'Y-m-d H:i:s', $cetech_time ) === $cetech_shipments->findById( $cetech_id )?->delivered_at, 'the delivery time was not stored' );

// Without a time, dispatched stores now.
$cetech_new = $cetech_shipments->create( Shipment::create( 900003, 'smoke|delivery|1', ShipmentStatus::Processing, 'in_warehouse', 'delivery', currency_code: 'GHS' ) )->id;
$cetech_answer = $cetech_post( "/shipments/{$cetech_new}/status", [ 'status' => 'dispatched' ] );
$cetech_check( 200 === $cetech_answer->get_status(), 'dispatching answered ' . $cetech_answer->get_status() );
$cetech_check( abs( time() - (int) strtotime( $cetech_shipments->findById( $cetech_new )?->dispatch_at . ' UTC' ) ) < 60, 'the dispatch date was not filled in' );

// Not a pay-on-delivery order here, but it must be looked up by the id in the URL.
$cetech_order  = wc_create_order();
$cetech_answer = $cetech_post( '/orders/' . $cetech_order->get_id() . '/shipments', [] );
$cetech_check( 409 === $cetech_answer->get_status(), 'creating shipments for an order answered ' . $cetech_answer->get_status() );

echo "rest_shipment_writes=ok\n";
