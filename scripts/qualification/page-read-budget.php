<?php
/**
 * What the plugin adds to pages that show no delivery: fewer than 10 database reads, and no database
 * connection of its own. WordPress counts neither for you: the reads are found by their call trace,
 * the connections by asking the database server.
 *
 * Run with `wp eval-file … <base URL>` on a disposable site that is served at that address. It adds
 * and removes a must-use file, and sets the switches it turns on back afterwards.
 */
declare(strict_types=1);

use CetechDeliveryEngine\Application\Configuration\ClassicCheckoutRuntimeActivation;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;

const CETECH_PAGE_READ_LIMIT = 10;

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
			if ( str_contains( (string) $query[2], "CetechDeliveryEngine\\\\" ) ) { $own[] = substr( preg_replace( "/\s+/", " ", (string) $query[0] ), 0, 160 ); }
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
			$cetech_failures[] = "{$cetech_name}: " . count( $cetech_own ) . " reads of the plugin's own:\n  " . implode( "\n  ", $cetech_own );
		}
		if ( 1 !== $cetech_open ) {
			$cetech_failures[] = "{$cetech_name}: the page opened {$cetech_open} database connections instead of 1.";
		}
	}
} finally {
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
