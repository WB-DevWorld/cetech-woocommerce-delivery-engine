<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Api;

use CetechDeliveryEngine\Application\Api\RestRouteSourceScan;
use CetechDeliveryEngine\Application\Diagnostics\ConfigurationDiagnostic;
use CetechDeliveryEngine\Application\Diagnostics\ConfigurationHealthChecker;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\Module\RestApiModule;
use CetechDeliveryEngine\Tests\Support\Rest\RestTestCase;

/**
 * L7 item 7: the health checker no longer finds its own message text, reports the plugin's own
 * REST API as intended and behind its switch, and still warns about any other registration.
 */
final class RestRouteHealthCheckTest extends RestTestCase {

	private string $tmp = '';

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['cetech_de_test_options'] = [];
	}

	protected function tearDown(): void {
		if ( '' !== $this->tmp ) {
			$this->remove( $this->tmp );
		}
		parent::tearDown();
	}

	public function test_only_real_calls_count(): void {
		$name = 'register_' . 'rest_route';

		self::assertTrue( RestRouteSourceScan::registers_routes( "<?php {$name}( 'x/v1', '/y', [] );" ) );
		self::assertTrue( RestRouteSourceScan::registers_routes( "<?php \\{$name} ( 'x/v1', '/y' );" ) );
		self::assertTrue( RestRouteSourceScan::registers_routes( "<?php call_user_func( '{$name}', 'x/v1', '/y' );" ) );
		self::assertFalse( RestRouteSourceScan::registers_routes( "<?php \$m = __( 'The code contains {$name} usage.' );" ) );
		self::assertFalse( RestRouteSourceScan::registers_routes( "<?php // {$name}( 'x' ) in a comment\n/* {$name}() */" ) );
		self::assertFalse( RestRouteSourceScan::registers_routes( "<?php \$router->{$name}( 'x' ); Router::{$name}( 'y' );" ) );
		self::assertFalse( RestRouteSourceScan::registers_routes( "<?php function {$name}( \$a ) {}" ) );
		self::assertFalse( RestRouteSourceScan::registers_routes( '<?php echo 1;' ) );
	}

	public function test_the_plugin_source_has_only_its_own_routes(): void {
		$scan = new RestRouteSourceScan( dirname( __DIR__, 3 ) . '/src' );

		self::assertSame( [], $scan->foreign_route_files(), 'The health checker and its scan must not match themselves.' );
		self::assertSame( [ 'Presentation/Rest/Controllers/RestReadController.php' ], $scan->own_route_files() );
	}

	public function test_a_registration_outside_the_own_layer_is_reported(): void {
		$name      = 'register_' . 'rest_route';
		$this->tmp = sys_get_temp_dir() . '/cetech-de-l7-scan-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->tmp . '/Presentation/Rest', 0777, true );
		mkdir( $this->tmp . '/Integrations/Other', 0777, true );
		file_put_contents( $this->tmp . '/Presentation/Rest/Own.php', "<?php {$name}( 'cetech-de/v1', '/x' );" );
		file_put_contents( $this->tmp . '/Integrations/Other/Leak.php', "<?php add_action( 'rest_api_init', static fn () => {$name}( 'leak/v1', '/private' ) );" );
		file_put_contents( $this->tmp . '/Integrations/Other/Mention.php', "<?php \$x = '{$name} is mentioned here';" );
		$scan = new RestRouteSourceScan( $this->tmp );

		self::assertSame( [ 'Integrations/Other/Leak.php' ], $scan->foreign_route_files() );
		self::assertSame( [ 'Presentation/Rest/Own.php' ], $scan->own_route_files() );
	}

	public function test_health_checker_reports_no_unexpected_route_and_the_api_switch_state(): void {
		self::define_plugin_path();
		$flags = new FeatureFlags();

		$off = $this->privacy_diagnostics( $flags );
		self::assertSame( [ 'no_public_rest_routes_in_src', 'delivery_engine_rest_api_off' ], array_map( static fn ( ConfigurationDiagnostic $d ): string => $d->code, $off ) );
		self::assertSame( [ 'info', 'info' ], array_map( static fn ( ConfigurationDiagnostic $d ): string => $d->severity->value, $off ) );

		$flags->set( RestApiModule::SWITCH, true );
		$on = $this->privacy_diagnostics( $flags );
		self::assertSame( [ 'no_public_rest_routes_in_src', 'delivery_engine_rest_api_on' ], array_map( static fn ( ConfigurationDiagnostic $d ): string => $d->code, $on ) );
		self::assertStringContainsString( '/wp-json/cetech-de/v1', $on[1]->message );
	}

	/**
	 * @return list<ConfigurationDiagnostic>
	 */
	private function privacy_diagnostics( FeatureFlags $flags ): array {
		$class   = new \ReflectionClass( ConfigurationHealthChecker::class );
		$checker = $class->newInstanceWithoutConstructor();
		$class->getProperty( 'feature_flags' )->setValue( $checker, $flags );
		$diagnostics = [];
		$method      = $class->getMethod( 'check_privacy' );
		$method->invokeArgs( $checker, [ &$diagnostics ] );

		return $diagnostics;
	}

	private static function define_plugin_path(): void {
		if ( ! defined( 'CETECH_DE_PATH' ) ) {
			define( 'CETECH_DE_PATH', dirname( __DIR__, 3 ) . DIRECTORY_SEPARATOR );
		}
		self::assertDirectoryExists( CETECH_DE_PATH . 'src/Presentation/Rest' );
	}

	private function remove( string $path ): void {
		if ( is_file( $path ) ) {
			unlink( $path );
			return;
		}
		foreach ( (array) scandir( $path ) as $entry ) {
			if ( '.' !== $entry && '..' !== $entry ) {
				$this->remove( $path . '/' . $entry );
			}
		}
		rmdir( $path );
	}
}
