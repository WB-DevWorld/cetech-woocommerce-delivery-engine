<?php
/**
 * Erases a test customer the way Tools > Erase Personal Data does, then searches every table of the
 * site for them. Run with `wp eval-file` on a disposable site with shipment records on. It fails when
 * a name, address, phone number, tracking detail or note of the customer is left anywhere.
 */
declare(strict_types=1);

use CetechDeliveryEngine\Application\Api\Idempotency\WpdbIdempotencyStore;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshot;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotReader;
use CetechDeliveryEngine\Application\Privacy\DeliveryDetailsEraser;
use CetechDeliveryEngine\Application\Privacy\DeliveryDetailsRetention;
use CetechDeliveryEngine\Application\WhatsApp\OrderConfirmationNote;
use CetechDeliveryEngine\Application\WhatsApp\WhatsAppConsent;
use CetechDeliveryEngine\Bootstrap\Plugin;
use CetechDeliveryEngine\Domain\CustomerContext\DeliveryAddress;
use CetechDeliveryEngine\Domain\Enum\ShipmentEventSource;
use CetechDeliveryEngine\Domain\Enum\ShipmentEventType;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentEvent;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use CetechDeliveryEngine\Infrastructure\Persistence\TableNames;
use Automattic\WooCommerce\Utilities\OrderUtil;

$cetech_check = static function ( bool $ok, string $what ): void {
	if ( ! $ok ) {
		fwrite( STDERR, "Personal data erase: {$what}\n" );
		exit( 1 );
	}
};
global $wpdb;
wp_set_current_user( (int) get_users( [ 'role' => 'administrator', 'fields' => 'ID', 'number' => 1 ] )[0] );
$cetech_shipments = Plugin::instance()->container()->get( ShipmentRepositoryInterface::class );

/** Every table and row of the site that holds one of the words. */
$cetech_search = static function ( array $words ): array {
	global $wpdb;
	$found = [];
	foreach ( $wpdb->get_col( 'SHOW TABLES' ) as $table ) {
		$columns = [];
		foreach ( $wpdb->get_results( "SHOW COLUMNS FROM `{$table}`" ) as $column ) {
			if ( preg_match( '/char|text|json|blob/i', $column->Type ) ) {
				$columns[] = "`{$column->Field}`";
			}
		}
		foreach ( $columns as $column ) {
			foreach ( $words as $word ) {
				$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE CONVERT({$column} USING utf8mb4) LIKE %s", '%' . $wpdb->esc_like( $word ) . '%' ) );
				if ( $count > 0 ) {
					$found[] = "{$table}.{$column}: {$word}";
				}
			}
		}
	}

	return $found;
};

/** A guest order with everything the plugin can hold about a person. */
$cetech_make = static function ( string $tag, string $email ) use ( $cetech_shipments, $cetech_check ): array {
	global $wpdb;
	$person  = [ 'first_name' => "Efua{$tag}", 'last_name' => "Testperson{$tag}", 'company' => '', 'phone' => "02000{$tag}77" ];
	$place   = [ 'country' => 'GH', 'state' => 'AA', 'city' => "Zzton{$tag}", 'postcode' => "PC{$tag}", 'address_1' => "9 Quuxroad{$tag}", 'address_2' => "Flat{$tag}zz" ];
	$address = DeliveryAddress::fromInput( $place + $person );
	$product = new WC_Product_Simple();
	$product->set_name( 'Privacy test product' );
	$product->set_regular_price( '10' );
	$product->save();
	$order = wc_create_order();
	$item  = $order->get_item( $order->add_product( $product, 1 ) );
	foreach ( [ 'billing', 'shipping' ] as $type ) {
		foreach ( $person + $place as $field => $value ) {
			$order->{"set_{$type}_{$field}"}( $value );
		}
	}
	$order->set_billing_email( $email );
	$group    = 'in_warehouse|delivery|1|' . substr( $address->identity(), 0, 16 );
	$snapshot = [
		'contract_version' => '1', 'snapshot_version' => '2', 'product_id' => $product->get_id(), 'variation_id' => null,
		'fulfilment_availability' => 'in_warehouse', 'fulfilment_choice' => 'delivery', 'delivery_offer_id' => 1, 'delivery_offer_public_label' => 'Next day',
		'delivery_offer_public_description' => null, 'estimate_text' => 'Tomorrow', 'rule_id' => null, 'destination_zone_id' => 1, 'quantity' => 1,
		'currency_code' => 'GHS', 'quoted_amount' => '50.0000', 'quote_status' => 'quoted', 'rate_card_id' => null, 'rate_card_code' => null, 'snapshotted_at' => gmdate( 'c' ),
		'delivery_group_id' => $group, 'customer_context_version' => 1, 'matching_location' => $address->matching->toArray(), 'delivery_address' => $address->toArray(),
		'matching_identity' => $address->matching->identity(), 'delivery_location_identity' => $address->identity(), 'pickup_location_id' => null,
	];
	$item->update_meta_data( OrderDeliverySnapshot::META_LINE_SNAPSHOT, wp_json_encode( $snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	$item->update_meta_data( OrderDeliverySnapshot::META_LINE_SNAPSHOT_VERSION, '2' );
	$item->save();
	$order->update_meta_data( OrderDeliverySnapshot::META_ORDER_SNAPSHOT_VERSION, '2' );
	$order->update_meta_data( WhatsAppConsent::META_KEY, [ 'agreed' => true, 'at' => gmdate( 'Y-m-d H:i:s' ), 'wording' => 1, 'phone' => "Consent{$tag}" ] );
	OrderConfirmationNote::add( $order, "Gatenote{$tag}" );
	$order->set_status( 'completed' );
	$order->save();
	$cetech_check( null !== ( new OrderDeliverySnapshotReader() )->read_line( $item )->snapshot?->delivery_address, 'the test order has no readable delivery record' );

	$shipment = $cetech_shipments->create( Shipment::create( $order->get_id(), $group, ShipmentStatus::Delivered, 'in_warehouse', 'delivery', currency_code: 'GHS' ) );
	$wpdb->update(
		TableNames::for( 'shipments' ),
		[ 'tracking_number' => "TRACK{$tag}", 'tracking_url' => "https://example.com/t/TRACK{$tag}", 'tracking_carrier_display' => "Rider{$tag}", 'public_note' => "Call Efua{$tag}", 'private_note' => "Gate of Efua{$tag}", 'eta_original' => 'Tomorrow', 'eta_current' => "When Efua{$tag} is home" ],
		[ 'id' => $shipment->id ]
	);
	$cetech_shipments->appendEvent( ShipmentEvent::create( $shipment->id, ShipmentEventType::StatusChanged, ShipmentEventSource::Staff, public_note: "Left with Efua{$tag}", internal_note: "Phone 02000{$tag}77" ) );
	$cetech_shipments->appendEvent( ShipmentEvent::create( $shipment->id, ShipmentEventType::StatusChanged, ShipmentEventSource::Staff, public_note: 'correction' ) );
	$wpdb->insert( TableNames::for( 'returns' ), [ 'order_id' => $order->get_id(), 'shipment_id' => $shipment->id, 'status' => 'completed', 'reason' => 'damaged', 'method' => 'customer_brings', 'outcome' => 'replaced', 'customer_note' => "Bring it to Efua{$tag}", 'staff_note' => "Ask Consent{$tag}", 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ] );
	$answer = [ 'request' => 'x', 'status' => 200, 'body' => [ 'order_id' => $order->get_id(), 'status' => 'delivered', 'tracking_number' => "TRACK{$tag}", 'tracking_url' => "https://example.com/t/TRACK{$tag}", 'carrier' => "Rider{$tag}" ] ];
	( new WpdbIdempotencyStore() )->claim( "privacy{$tag}", sprintf( '%012d', time() + 600 ) . '|' . json_encode( $answer ) );

	return [ $order->get_id(), $shipment->id, [ "Efua{$tag}", "Testperson{$tag}", "02000{$tag}77", "Zzton{$tag}", "Quuxroad{$tag}", "Flat{$tag}zz", "TRACK{$tag}", "Rider{$tag}", "Consent{$tag}", "Gatenote{$tag}", $address->identity(), $email ] ];
};

/** Tools > Erase (or Export) Personal Data, without the confirmation email. */
$cetech_run = static function ( string $kind, string $email ): array {
	$answers = [];
	foreach ( apply_filters( "wp_privacy_personal_data_{$kind}", [] ) as $id => $tool ) {
		for ( $page = 1, $done = false; ! $done && $page < 20; ++$page ) {
			$answer             = call_user_func( $tool['callback'], $email, $page );
			$answers[ $id ][]   = $answer;
			$done               = $answer['done'];
		}
	}

	return $answers;
};

// 1. Erase on request.
update_option( 'woocommerce_erasure_request_removes_order_data', 'yes' );
$cetech_email                                 = 'efua41@example.com';
[ $cetech_order, $cetech_id, $cetech_words ] = $cetech_make( '41', $cetech_email );
[ $cetech_other, , $cetech_other_words ]     = $cetech_make( '52', 'other52@example.com' );
$cetech_check( count( $cetech_search( $cetech_words ) ) > 15, 'the search does not find the test customer before the erase' );
$cetech_check( str_contains( (string) json_encode( $cetech_run( 'exporters', $cetech_email ) ), 'TRACK41' ), 'the export has no tracking number' );
$cetech_check( str_contains( (string) json_encode( $cetech_run( 'exporters', $cetech_email ) ), 'Gatenote41' ), 'the export has no message to the fulfilment team' );
$cetech_check( str_contains( (string) json_encode( $cetech_run( 'exporters', $cetech_email ) ), 'Bring it to Efua41' ), 'the export has no message about the return' );

$cetech_before = $cetech_search( $cetech_other_words );
$cetech_run( 'erasers', $cetech_email );
$cetech_left = $cetech_search( $cetech_words );
$cetech_check( [] === $cetech_left, "left after the erase:\n" . implode( "\n", $cetech_left ) );
$cetech_check( $cetech_before === $cetech_search( $cetech_other_words ), 'another customer lost data' );
$cetech_items = wc_get_order( $cetech_order )->get_items();
$cetech_read  = ( new OrderDeliverySnapshotReader() )->read_line( reset( $cetech_items ) );
$cetech_check( '50.0000' === $cetech_read->snapshot?->quoted_amount && null === $cetech_read->snapshot->delivery_address, 'the delivery record is not readable any more' );
$cetech_check( ShipmentStatus::Delivered === $cetech_shipments->findById( $cetech_id )?->status, 'the shipment lost its status' );
$cetech_check( [ null, 'correction' ] === array_map( static fn ( ShipmentEvent $event ): ?string => $event->public_note, $cetech_shipments->findEvents( $cetech_id ) ), 'the history lost its correction mark' );

// 2. By age: nothing without a chosen time, and only what is old and finished with one.
$cetech_eraser = Plugin::instance()->container()->get( DeliveryDetailsEraser::class );
$cetech_age    = static function ( int $order_id ): void {
	global $wpdb;
	$old = '2020-01-01 00:00:00';
	$wpdb->update( TableNames::for( 'shipments' ), [ 'updated_at' => $old ], [ 'order_id' => $order_id ] );
	$wpdb->update( TableNames::for( 'returns' ), [ 'updated_at' => $old ], [ 'order_id' => $order_id ] );
	if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
		$wpdb->update( $wpdb->prefix . 'wc_orders', [ 'date_updated_gmt' => $old ], [ 'id' => $order_id ] );
	} else {
		$wpdb->update( $wpdb->posts, [ 'post_modified_gmt' => $old ], [ 'ID' => $order_id ] );
	}
};
[ $cetech_open, $cetech_open_id ] = $cetech_make( '63', 'open63@example.com' );
[ $cetech_new ]                   = $cetech_make( '74', 'new74@example.com' );
[ $cetech_back ]                  = $cetech_make( '96', 'back96@example.com' );
$wpdb->update( TableNames::for( 'returns' ), [ 'status' => 'on_the_way' ], [ 'order_id' => $cetech_back ] );
$wpdb->update( TableNames::for( 'shipments' ), [ 'status' => 'in_transit' ], [ 'id' => $cetech_open_id ] );
$cetech_age( $cetech_other );
$cetech_age( $cetech_open );
$cetech_age( $cetech_back );
delete_option( DeliveryDetailsRetention::OPTION_NAME );
$cetech_check( 0 === $cetech_eraser->erase_expired(), 'details were removed without a chosen time' );
( new DeliveryDetailsRetention() )->save( 12 );
$cetech_check( 1 === $cetech_eraser->erase_expired(), 'the one finished old order was not the one removed' );
$cetech_check( [] === $cetech_search( [ 'TRACK52', 'Gatenote52' ] ) && [] !== $cetech_search( [ 'TRACK63' ] ) && [] !== $cetech_search( [ 'TRACK74' ] ) && [] !== $cetech_search( [ 'TRACK96' ] ), 'the wrong order was cleaned by age' );
$cetech_check( 'Efua52' === wc_get_order( $cetech_other )->get_shipping_first_name(), "the order's own address was removed by age" );
$cetech_check( 0 === $cetech_eraser->erase_expired(), 'a cleaned order was cleaned again' );
delete_option( DeliveryDetailsRetention::OPTION_NAME );

// 3. An order deleted for good.
wc_get_order( $cetech_new )->delete( true );
$cetech_left = $cetech_search( [ 'TRACK74', 'Efua74' ] );
$cetech_check( [] === $cetech_left, "left after deleting the order:\n" . implode( "\n", $cetech_left ) );

// 4. A signed-in customer's saved cart and visit.
$cetech_user = wp_insert_user( [ 'user_login' => 'privacy85', 'user_pass' => wp_generate_password(), 'user_email' => 'cart85@example.com', 'role' => 'customer' ] );
$cetech_cart = [ 'k' => [ 'product_id' => 1, 'quantity' => 1, 'cetech_de_customer_context' => [ 'delivery_address' => [ 'address_1' => '9 Quuxroad85' ] ] ] ];
update_user_meta( $cetech_user, '_woocommerce_persistent_cart_1', [ 'cart' => $cetech_cart ] );
$wpdb->insert( $wpdb->prefix . 'woocommerce_sessions', [ 'session_key' => (string) $cetech_user, 'session_value' => serialize( [ 'cart' => serialize( $cetech_cart ) ] ), 'session_expiry' => time() + 3600 ] );
$cetech_run( 'erasers', 'cart85@example.com' );
$cetech_left = $cetech_search( [ 'Quuxroad85' ] );
$cetech_check( [] === $cetech_left, "left in the cart:\n" . implode( "\n", $cetech_left ) );

update_option( 'woocommerce_erasure_request_removes_order_data', 'no' );
echo "personal_data_erase=ok\n";
