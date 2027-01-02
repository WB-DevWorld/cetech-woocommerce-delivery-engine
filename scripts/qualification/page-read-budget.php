<?php
/**
 * What the plugin adds to ordinary pages. With an empty cart: fewer than 10 database reads, and no
 * database connection of its own. The same for a shop page full of products with product messages. With one
 * product in the cart: fewer than 25 reads, and none of the plugin's questions twice. WordPress counts neither for you: the reads are found by their call trace,
 * the connections by asking the database server.
 *
 * Run with `wp eval-file … <base URL>` on a disposable site that is served at that address. It adds
 * and removes a must-use file, and sets the switches it turns on back afterwards.
 */
declare(strict_types=1);

use CetechDeliveryEngine\Application\Configuration\ClassicCheckoutRuntimeActivation;
use CetechDeliveryEngine\Application\ProductMessage\ProductMessageStore;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Domain\ProductMessage\ProductMessage;
use CetechDeliveryEngine\Domain\ProductMessage\ProductMessageKind;

const CETECH_PAGE_READ_LIMIT   = 10;
const CETECH_FILLED_READ_LIMIT = 25;

$cetech_base = rtrim( (string) ( $args[0] ?? '' ), '/' );
if ( '' === $cetech_base ) {
	fwrite( STDERR, "Give the address the site is served at.\n" );
	exit( 1 );
}

$cetech_report = tempnam( sys_get_temp_dir(), 'cetech-page-reads-' );
$cetech_probe  = WPMU_PLUGIN_DIR . '/cetech-test-page-reads.php';
wp_mkdir_p( WPMU_PLUGIN_DIR );
file_put_contents(
	$cetech_probe,
	'<?php
if ( isset( $_SERVER["HTTP_X_CETECH_PAGE_READS"] ) ) {
	defined( "SAVEQUERIES" ) || define( "SAVEQUERIES", true );
	defined( "DISABLE_WP_CRON" ) || define( "DISABLE_WP_CRON", true );
	remove_action( "template_redirect", "redirect_canonical" );
	register_shutdown_function( static function (): void {
		global $wpdb;
		$own = [];
		foreach ( (array) $wpdb->queries as $query ) {
			if ( str_contains( (string) $query[2], "CetechDeliveryEngine\\\\" ) ) { $own[] = preg_replace( "/\s+/", " ", (string) $query[0] ); }
		}
		file_put_contents( ' . var_export( $cetech_report, true ) . ', json_encode( $own ) );
	} );
}
'
);

$cetech_flags    = new FeatureFlags();
$cetech_switches = [];
foreach ( ClassicCheckoutRuntimeActivation::CHAIN as $cetech_flag ) {
	$cetech_switches[ $cetech_flag ] = $cetech_flags->get( $cetech_flag );
	$cetech_flags->set( $cetech_flag, true );
}
$cetech_switches['enable_product_messages'] = $cetech_flags->get( 'enable_product_messages' );

$cetech_connections = static function (): int {
	global $wpdb;

	return (int) $wpdb->get_var( "SHOW GLOBAL STATUS LIKE 'Connections'", 1 );
};
$cetech_pages    = [
	'home' => '/',
	'page' => '/?page_id=' . (int) get_option( 'woocommerce_myaccount_page_id' ),
	'shop' => '/?post_type=product',
];
$cetech_failures = [];

try {
	foreach ( $cetech_pages as $cetech_name => $cetech_path ) {
		$cetech_own  = null;
		$cetech_open = PHP_INT_MAX;
		// The first visit fills caches. Other work on the server can only add connections, so the lowest counts.
		for ( $cetech_try = 0; $cetech_try < 4; ++$cetech_try ) {
			file_put_contents( $cetech_report, '' );
			$cetech_before   = $cetech_connections();
			$cetech_response = wp_remote_get( $cetech_base . $cetech_path, [ 'timeout' => 60, 'headers' => [ 'X-Cetech-Page-Reads' => '1' ] ] );
			usleep( 200000 );
			$cetech_open = min( $cetech_open, $cetech_connections() - $cetech_before );
			$cetech_own  = json_decode( (string) file_get_contents( $cetech_report ), true );
			if ( 200 !== wp_remote_retrieve_response_code( $cetech_response ) || ! is_array( $cetech_own ) ) {
				throw new RuntimeException( "The {$cetech_name} page could not be measured." );
			}
		}
		echo "page_reads={$cetech_name} own_reads=" . count( $cetech_own ) . " connections={$cetech_open}" . PHP_EOL;
		if ( count( $cetech_own ) >= CETECH_PAGE_READ_LIMIT ) {
			$cetech_failures[] = "{$cetech_name}: " . count( $cetech_own ) . " reads of the plugin's own:\n  " . implode( "\n  ", array_map( static fn ( string $sql ): string => substr( $sql, 0, 160 ), $cetech_own ) );
		}
		if ( 1 !== $cetech_open ) {
			$cetech_failures[] = "{$cetech_name}: the page opened {$cetech_open} database connections instead of 1.";
		}
	}

	// A shopper with goods in the cart. The product is added with the switches off, so that it needs no delivery choice.
	foreach ( ClassicCheckoutRuntimeActivation::CHAIN as $cetech_flag ) {
		$cetech_flags->set( $cetech_flag, false );
	}
	$cetech_product = new WC_Product_Simple();
	$cetech_product->set_name( 'Page read check' );
	$cetech_product->set_regular_price( '10' );
	$cetech_product->save();
	$cetech_added   = wp_remote_get( $cetech_base . '/?post_type=product&add-to-cart=' . $cetech_product->get_id(), [ 'timeout' => 60, 'redirection' => 0 ] );
	$cetech_cookies = wp_remote_retrieve_cookies( $cetech_added );
	foreach ( ClassicCheckoutRuntimeActivation::CHAIN as $cetech_flag ) {
		$cetech_flags->set( $cetech_flag, true );
	}

	$cetech_pages['cart']     = '/?page_id=' . (int) get_option( 'woocommerce_cart_page_id' );
	$cetech_pages['checkout'] = '/?page_id=' . (int) get_option( 'woocommerce_checkout_page_id' );
	foreach ( $cetech_pages as $cetech_name => $cetech_path ) {
		for ( $cetech_try = 0; $cetech_try < 2; ++$cetech_try ) {
			file_put_contents( $cetech_report, '' );
			$cetech_response = wp_remote_get( $cetech_base . $cetech_path, [ 'timeout' => 60, 'cookies' => $cetech_cookies, 'headers' => [ 'X-Cetech-Page-Reads' => '1' ] ] );
			usleep( 200000 );
		}
		$cetech_own = json_decode( (string) file_get_contents( $cetech_report ), true );
		if ( 200 !== wp_remote_retrieve_response_code( $cetech_response ) || ! is_array( $cetech_own ) ) {
			throw new RuntimeException( "The {$cetech_name} page with a product in the cart could not be measured." );
		}
		$cetech_settings = array_values( array_filter( $cetech_own, static fn ( string $sql ): bool => 1 === preg_match( '/delivery_engine_(configuration_|product_delivery_rules)/', $sql ) ) );
		$cetech_twice    = array_filter( array_count_values( $cetech_own ), static fn ( int $times ): bool => $times > 1 );
		echo "filled_cart={$cetech_name} own_reads=" . count( $cetech_own ) . ' settings_reads=' . count( $cetech_settings ) . PHP_EOL;
		if ( [] === $cetech_settings ) {
			$cetech_failures[] = "{$cetech_name}: no delivery setting was read, so the product was not in the cart.";
		}
		if ( count( $cetech_own ) >= CETECH_FILLED_READ_LIMIT ) {
			$cetech_failures[] = "{$cetech_name} with a product in the cart: " . count( $cetech_own ) . " reads of the plugin's own.";
		}
		foreach ( $cetech_twice as $cetech_sql => $cetech_times ) {
			$cetech_failures[] = "{$cetech_name} with a product in the cart: asked {$cetech_times} times: " . substr( $cetech_sql, 0, 160 );
		}
	}

	// A shop page full of products, with a message on each. The reads must not grow with the products.
	for ( $cetech_number = 0; $cetech_number < 12; ++$cetech_number ) {
		$cetech_listed = new WC_Product_Simple();
		$cetech_listed->set_name( 'Page read check ' . $cetech_number );
		$cetech_listed->set_regular_price( '10' );
		$cetech_listed->save();
		$cetech_list[] = $cetech_listed;
	}
	$cetech_messages = get_option( ProductMessageStore::OPTION, null );
	delete_option( ProductMessageStore::OPTION );
	$cetech_flags->set( 'enable_product_messages', true );
	( new ProductMessageStore() )->save( new ProductMessage( 'pageread', 1, ProductMessageKind::Notice, 'Page read check message', null, true, null, null, ProductMessage::PLACES, true, [], [], [ ProductMessage::IN_STOCK ] ) );
	for ( $cetech_try = 0; $cetech_try < 2; ++$cetech_try ) {
		file_put_contents( $cetech_report, '' );
		$cetech_response = wp_remote_get( $cetech_base . $cetech_pages['shop'], [ 'timeout' => 60, 'headers' => [ 'X-Cetech-Page-Reads' => '1' ] ] );
		usleep( 200000 );
	}
	$cetech_own   = json_decode( (string) file_get_contents( $cetech_report ), true );
	$cetech_shown = substr_count( wp_remote_retrieve_body( $cetech_response ), 'Page read check message' );
	if ( ! is_array( $cetech_own ) || $cetech_shown < 10 ) {
		throw new RuntimeException( "The shop page showed {$cetech_shown} product messages instead of at least 10." );
	}
	echo "product_messages=shop shown={$cetech_shown} own_reads=" . count( $cetech_own ) . PHP_EOL;
	if ( count( $cetech_own ) >= CETECH_PAGE_READ_LIMIT ) {
		$cetech_failures[] = 'shop with product messages: ' . count( $cetech_own ) . " reads of the plugin's own:\n  " . implode( "\n  ", array_map( static fn ( string $sql ): string => substr( $sql, 0, 160 ), $cetech_own ) );
	}
} finally {
	foreach ( $cetech_list ?? [] as $cetech_listed ) {
		$cetech_listed->delete( true );
	}
	if ( isset( $cetech_messages ) ) {
		update_option( ProductMessageStore::OPTION, $cetech_messages, false );
	} elseif ( isset( $cetech_list ) ) {
		delete_option( ProductMessageStore::OPTION );
	}
	if ( isset( $cetech_product ) ) {
		$cetech_product->delete( true );
	}
	unlink( $cetech_probe );
	unlink( $cetech_report );
	foreach ( $cetech_switches as $cetech_flag => $cetech_value ) {
		$cetech_flags->set( $cetech_flag, $cetech_value );
	}
}

if ( [] !== $cetech_failures ) {
	fwrite( STDERR, implode( "\n", $cetech_failures ) . "\n" );
	exit( 1 );
}
echo 'page_read_budget=PASS' . PHP_EOL;
