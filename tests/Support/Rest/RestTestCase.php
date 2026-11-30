<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support\Rest;

use CetechDeliveryEngine\Application\Api\PublicGroupReference;
use CetechDeliveryEngine\Tests\Support\RestoresWordPressFixtureGlobals;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/wordpress-rest-stubs.php';

/**
 * Base for the `cetech-de/v1` tests: loads the REST stand-ins and restores every global a test
 * touches (test doubles, `$wpdb`, the request server values), so no state leaks into other suites.
 */
abstract class RestTestCase extends TestCase {

	use RestoresWordPressFixtureGlobals;

	private mixed $saved_wpdb = null;

	private bool $had_wpdb = false;

	/** @var array<string, mixed> */
	private array $saved_server = [];

	protected function setUp(): void {
		parent::setUp();
		$this->remember_fixture_globals();
		$this->had_wpdb   = array_key_exists( 'wpdb', $GLOBALS );
		$this->saved_wpdb = $GLOBALS['wpdb'] ?? null;
		foreach ( [ 'REMOTE_ADDR', 'REQUEST_URI' ] as $key ) {
			$this->saved_server[ $key ] = $_SERVER[ $key ] ?? null;
		}
		$GLOBALS['cetech_de_test_rest_routes'] = [];
	}

	protected function tearDown(): void {
		$this->restore_fixture_globals();
		if ( $this->had_wpdb ) {
			$GLOBALS['wpdb'] = $this->saved_wpdb;
		} else {
			unset( $GLOBALS['wpdb'] );
		}
		foreach ( $this->saved_server as $key => $value ) {
			if ( null === $value ) {
				unset( $_SERVER[ $key ] );
			} else {
				$_SERVER[ $key ] = $value;
			}
		}
		parent::tearDown();
	}

	/** A site key derived at runtime; never a literal secret. */
	protected static function references( string $site = 'site-a' ): PublicGroupReference {
		return new PublicGroupReference( static fn (): string => hash( 'sha256', 'fixture-site-key|' . $site ) );
	}

	/** A rate-limit site key derived at runtime; never a literal secret. */
	protected static function site_key( string $site = 'site-a' ): \Closure {
		return static fn (): string => hash( 'sha256', 'fixture-rate-key|' . $site );
	}

	protected static function request( string $route, array $params = [], array $headers = [] ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'GET', $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( (string) $key, $value );
		}
		foreach ( $headers as $key => $value ) {
			$request->set_header( (string) $key, (string) $value );
		}

		return $request;
	}
}
