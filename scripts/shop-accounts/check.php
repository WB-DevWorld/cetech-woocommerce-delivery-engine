<?php
/**
 * Walks unused accounts through warning, protection and deletion on a throwaway shop that has WooCommerce,
 * the Delivery Engine and CETECH Shop Accounts. It deletes accounts: never run it on a real shop.
 *
 *   wp eval-file scripts/shop-accounts/check.php --use-include --user=1
 */

use CetechShopAccounts\Cleanup;
use CetechShopAccounts\Notices;

if ( 'http://127.0.0.1' !== preg_replace( '/:\d+$/', '', home_url() ) ) {
	WP_CLI::error( 'Only for a throwaway shop on 127.0.0.1.' );
}

$mails = [];
$mail  = true;
add_filter(
	'pre_wp_mail',
	static function ( $sent, array $atts ) use ( &$mails, &$mail ) {
		// Orders send emails too.
		if ( str_contains( $atts['subject'], 'will be deleted' ) ) {
			$mails[] = $atts;
		}
		return $mail;
	},
	PHP_INT_MAX,
	2
);

function expect( string $what, mixed $wanted, mixed $got ): void {
	if ( $wanted !== $got ) {
		WP_CLI::error( "$what: wanted " . wp_json_encode( $wanted ) . ', got ' . wp_json_encode( $got ) );
	}
	WP_CLI::log( "ok  $what" );
}
function account( string $name, string $last, array $roles = [ 'customer' ] ): int {
	$id   = wp_insert_user( [ 'user_login' => "unused-$name", 'user_pass' => wp_generate_password(), 'user_email' => "unused-$name@example.com", 'role' => $roles[0] ] );
	$user = get_userdata( $id );
	foreach ( array_slice( $roles, 1 ) as $role ) {
		$user->add_role( $role );
	}
	if ( '' !== $last ) {
		update_user_meta( $id, 'wc_last_active', (string) strtotime( $last ) );
	}
	return $id;
}
/** Runs the event that the shop runs once a day, and WooCommerce's own deletion after it. */
function daily(): void {
	do_action( 'woocommerce_cleanup_personal_data' );
	WC_Privacy::delete_inactive_accounts( 100 );
}
/** Makes a warning 31 days older, as if that time had passed. */
function pass_warning_time( int ...$ids ): void {
	foreach ( $ids as $id ) {
		$warning              = get_user_meta( $id, Cleanup::WARNING, true );
		$warning['delete_on'] = time() - DAY_IN_SECONDS;
		update_user_meta( $id, Cleanup::WARNING, $warning );
	}
}
function order( int $customer, string $status ): WC_Order {
	$order = wc_create_order( [ 'customer_id' => $customer ] );
	$order->set_billing_email( "unused-$customer@example.com" );
	$order->set_status( $status );
	$order->save();
	return $order;
}

foreach ( get_users( [ 'search' => 'unused-*', 'fields' => 'ID' ] ) as $old ) {
	wp_delete_user( (int) $old, 0 );
}

update_option( 'woocommerce_delete_inactive_accounts', [ 'number' => '', 'unit' => 'months' ] );
$gone = account( 'gone', '-30 months' );
daily();
expect( 'setting off: nobody is warned', 0, count( $mails ) );
expect( 'setting off: no notice', '', Notices::text() );

update_option( 'woocommerce_delete_inactive_accounts', [ 'number' => '24', 'unit' => 'months' ] );
$soon    = account( 'soon', '-23 months -10 days' );
$recent  = account( 'recent', '-20 months' );
$never   = account( 'never', '' );
$staff   = account( 'staff', '-30 months', [ 'customer', 'shop_manager' ] );
$open    = account( 'open', '-30 months' );
$return  = account( 'return', '-30 months' );
$back    = account( 'back', '-30 months' );
$waiting = order( $open, 'on-hold' );
$sent    = order( $return, 'completed' );
$past    = order( $gone, 'completed' );
global $wpdb;
$table = $wpdb->prefix . 'delivery_engine_returns';
expect( 'a return is recorded', 1, $wpdb->insert( $table, [ 'order_id' => $sent->get_id(), 'shipment_id' => 1, 'status' => 'received', 'reason' => 'other', 'method' => 'pickup', 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ] ) );

expect( 'the count changes nothing', [ 'warned' => 3, 'deleted' => 0, 'open' => 2, 'waiting' => 0, 'not_sent' => 0 ], Cleanup::run( true ) );
expect( 'the count sends nothing', 0, count( $mails ) );

$mail = false;
daily();
expect( 'a failed email is no warning', '', get_user_meta( $gone, Cleanup::WARNING, true ) );
$mail  = true;
$mails = [];

daily();
$to = array_column( $mails, 'to' );
sort( $to );
expect( 'warned by email', [ 'unused-back@example.com', 'unused-gone@example.com', 'unused-soon@example.com' ], $to );
$day = get_user_meta( $gone, Cleanup::WARNING, true )['delete_on'];
expect( 'the email names the day', true, str_contains( $mails[0]['subject'], wp_date( wc_date_format(), $day ) ) );
expect( 'long overdue accounts get 30 days too', true, $day >= time() + 30 * DAY_IN_SECONDS - 60 );
file_put_contents( sys_get_temp_dir() . '/cetech-account-warning.html', $mails[0]['message'] );
daily();
expect( 'nobody is warned twice', 3, count( $mails ) );
expect( 'nobody is deleted during the warning', true, (bool) get_userdata( $gone ) );

pass_warning_time( $gone, $soon, $back );
update_user_meta( $back, 'wc_last_active', (string) time() );
daily();
clean_user_cache( $gone );
expect( 'unused and warned: deleted', false, get_userdata( $gone ) );
foreach ( [ 'soon' => $soon, 'recent' => $recent, 'never' => $never, 'staff' => $staff, 'open' => $open, 'return' => $return, 'back' => $back ] as $name => $id ) {
	clean_user_cache( $id );
	expect( "kept: $name", true, (bool) get_userdata( $id ) );
}
// From the table: WooCommerce changes it there, and this process still holds the old order.
expect( 'the past order stays, as a guest order', '0', $wpdb->get_var( $wpdb->prepare( "SELECT customer_id FROM {$wpdb->prefix}wc_orders WHERE id = %d", $past->get_id() ) ) );

$waiting->update_status( 'completed' );
$wpdb->update( $table, [ 'status' => 'completed' ], [ 'order_id' => $sent->get_id() ] );
update_user_meta( $open, 'wc_last_active', (string) strtotime( '-30 months' ) );
$mails = [];
daily();
expect( 'all finished: the warning starts', 2, count( $mails ) );
pass_warning_time( $open, $return );
$reopened = order( $open, 'processing' );
update_user_meta( $open, 'wc_last_active', get_user_meta( $open, Cleanup::WARNING, true )['last_used'] );
daily();
clean_user_cache( $open );
clean_user_cache( $return );
expect( 'an order opened during the warning stops the deletion', true, (bool) get_userdata( $open ) );
expect( 'the finished return no longer keeps the account', false, get_userdata( $return ) );

wp_set_current_user( $recent );
ob_start();
Notices::pinned();
expect( 'customers see the notice', true, str_contains( (string) ob_get_clean(), '24 months' ) );
wp_set_current_user( $staff );
ob_start();
Notices::pinned();
expect( 'accounts outside the rule do not', '', ob_get_clean() );

wp_set_current_user( 0 );
$form = get_option( 'woocommerce_enable_myaccount_registration' );
foreach ( [ 'no' => true, 'yes' => false ] as $registration => $shown ) {
	update_option( 'woocommerce_enable_myaccount_registration', $registration );
	ob_start();
	do_action( 'woocommerce_after_customer_login_form' );
	expect( "under the sign-in form, registration $registration", $shown, str_contains( (string) ob_get_clean(), '24 months' ) );
}
update_option( 'woocommerce_enable_myaccount_registration', $form );
expect( 'without AccessLobby its name is not mentioned', false, str_contains( Notices::text(), 'AccessLobby' ) );
eval( 'namespace AccessLobby\\WordPress; final class Plugin {}' ); // phpcs:ignore Squiz.PHP.Eval -- stands in for the other plugin.
expect( 'with it, customers read that it stays', true, str_contains( Notices::text(), 'Your AccessLobby account stays.' ) );

foreach ( [ $waiting, $sent, $past, $reopened ] as $order ) {
	$wpdb->delete( $table, [ 'order_id' => $order->get_id() ] );
	$order->delete( true );
}
foreach ( [ $soon, $recent, $never, $staff, $open, $back ] as $id ) {
	wp_delete_user( $id, 0 );
}
WP_CLI::success( 'Unused accounts behave as the notice says.' );
