<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Infrastructure\Persistence;

use CetechDeliveryEngine\Application\EmergencyControl\EmergencyOwnership;
use CetechDeliveryEngine\Application\EmergencyControl\WpdbEmergencyConfigurationOwnershipProbe;
use CetechDeliveryEngine\Infrastructure\EmergencyPause\WpdbEmergencyPauseStore;
use CetechDeliveryEngine\Infrastructure\Persistence\PageReadReuse;
use CetechDeliveryEngine\Infrastructure\WordPress\PageReadReuseWindow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../Support/Rest/wordpress-rest-stubs.php';

final class PageReadReuseTest extends TestCase {

	private mixed $wpdb = null;

	protected function setUp(): void {
		$this->wpdb = $GLOBALS['wpdb'] ?? null;
		PageReadReuse::close();
	}

	protected function tearDown(): void {
		PageReadReuse::close();
		$GLOBALS['wpdb'] = $this->wpdb;
	}

	public function test_every_question_reaches_the_database_unless_a_page_view_opened_the_reuse(): void {
		$db = $this->database();
		PageReadReuse::results( 'SELECT 1' );
		PageReadReuse::results( 'SELECT 1' );
		self::assertSame( 2, $db->reads );
	}

	public function test_a_page_view_asks_each_question_once(): void {
		$db = $this->database();
		PageReadReuse::open();
		self::assertSame( [ [ 'v' => 'first' ] ], PageReadReuse::results( 'SELECT 1' ) );
		$db->rows = [ [ 'v' => 'second' ] ];
		self::assertSame( [ [ 'v' => 'first' ] ], PageReadReuse::results( 'SELECT 1' ) );
		self::assertSame( [ [ 'v' => 'second' ] ], PageReadReuse::results( 'SELECT 2' ), 'Another question gets its own answer.' );
		self::assertSame( 2, $db->reads );
	}

	public function test_an_empty_answer_is_kept_and_a_failed_one_is_not(): void {
		$db       = $this->database();
		$db->rows = [];
		PageReadReuse::open();
		PageReadReuse::results( 'SELECT 1' );
		PageReadReuse::results( 'SELECT 1' );
		self::assertSame( 1, $db->reads );

		$db->error = 'Lost connection';
		PageReadReuse::results( 'SELECT 2' );
		$db->error = '';
		$db->rows  = [ [ 'v' => 'back' ] ];
		self::assertSame( [ [ 'v' => 'back' ] ], PageReadReuse::results( 'SELECT 2' ) );
	}

	public function test_a_write_to_the_plugins_tables_empties_it_and_other_statements_do_not(): void {
		$db     = $this->database();
		$window = new PageReadReuseWindow();
		PageReadReuse::open();
		PageReadReuse::results( 'SELECT 1' );
		foreach ( [ 'SELECT * FROM wp_delivery_engine_configuration_scopes', 'UPDATE wp_options SET option_value = 1' ] as $sql ) {
			self::assertSame( $sql, $window->forget_on_write( $sql ) );
		}
		PageReadReuse::results( 'SELECT 1' );
		self::assertSame( 1, $db->reads );

		$window->forget_on_write( 'UPDATE `wp_delivery_engine_configuration_scopes` SET status = 1' );
		PageReadReuse::results( 'SELECT 1' );
		self::assertSame( 2, $db->reads );
		self::assertTrue( PageReadReuse::is_open(), 'The new answer may be reused again.' );
	}

	public function test_a_decision_closes_it_and_leaves_the_filtered_value_alone(): void {
		$db = $this->database();
		PageReadReuse::open();
		PageReadReuse::results( 'SELECT 1' );
		self::assertFalse( ( new PageReadReuseWindow() )->close( false ) );
		PageReadReuse::results( 'SELECT 1' );
		PageReadReuse::results( 'SELECT 1' );
		self::assertSame( 3, $db->reads );
	}

	public function test_a_failed_ownership_check_stays_unresolved_and_is_asked_again(): void {
		$db        = $this->database();
		$db->error = 'Lost connection';
		PageReadReuse::open();
		$probe = new WpdbEmergencyConfigurationOwnershipProbe();
		self::assertSame( EmergencyOwnership::Unresolved, $probe->ownership( 10, null ) );

		$db->error = '';
		$db->rows  = [ [ 'id' => '1', 'scope_type' => 'global' ] ];
		self::assertSame( EmergencyOwnership::Managed, $probe->ownership( 10, null ) );
		$db->rows = [];
		self::assertSame( EmergencyOwnership::Managed, $probe->ownership( 10, null ) );
		self::assertSame( EmergencyOwnership::Unmanaged, $probe->ownership( 11, null ) );
	}

	/** @return iterable<string, array{0: string, 1: string, 2: array<string, string>, 3: bool, 4: bool}> */
	public static function requests(): iterable {
		yield 'a page' => [ 'GET', '/shop/', [], false, true ];
		yield 'a search' => [ 'GET', '/?s=drill&post_type=product', [ 's' => 'drill' ], false, true ];
		yield 'a form or order' => [ 'POST', '/checkout/', [], false, false ];
		yield 'admin, cron, ajax or the command line' => [ 'GET', '/shop/', [], true, false ];
		yield 'the API' => [ 'GET', '/wp-json/wc/store/v1/checkout', [], false, false ];
		foreach ( [ 'add-to-cart', 'remove_item', 'undo_item', 'order_again', 'cancel_order', 'pay_for_order', 'wc-ajax', 'wc-api', 'rest_route' ] as $argument ) {
			yield $argument => [ 'GET', '/?' . $argument . '=1', [ $argument => '1' ], false, false ];
		}
	}

	/** @param array<string, string> $query */
	#[DataProvider( 'requests' )]
	public function test_only_looking_at_a_page_may_reuse( string $method, string $uri, array $query, bool $background, bool $expected ): void {
		self::assertSame( $expected, PageReadReuseWindow::allows_page( [ 'REQUEST_METHOD' => $method, 'REQUEST_URI' => $uri ], $query, $background ) );
	}

	public function test_only_the_cart_question_of_the_api_opens_it_and_never_after_a_decision(): void {
		$window = new PageReadReuseWindow();
		foreach ( [ [ 'GET', '/wc/store/v1/checkout' ], [ 'POST', '/wc/store/v1/cart' ], [ 'GET', '/wc/store/v1/cart/items' ] ] as [ $method, $route ] ) {
			self::assertSame( 'as is', $window->open_for_cart_request( 'as is', null, new \WP_REST_Request( $method, $route ) ) );
			self::assertFalse( PageReadReuse::is_open(), $method . ' ' . $route );
		}

		$cart = new \WP_REST_Request( 'GET', '/wc/store/v1/cart' );
		$window->open_for_cart_request( null, null, $cart );
		self::assertTrue( PageReadReuse::is_open() );
		$window->close();
		$window->open_for_cart_request( null, null, $cart );
		self::assertFalse( PageReadReuse::is_open() );
	}

	public function test_a_single_row_is_asked_once_too_and_a_missing_one_stays_missing(): void {
		$db = $this->database();
		PageReadReuse::open();
		self::assertFalse( PageReadReuse::remembers( 'SELECT 1' ) );
		self::assertSame( [ 'v' => 'first' ], PageReadReuse::row( 'SELECT 1' ) );
		self::assertSame( [ 'v' => 'first' ], PageReadReuse::row( 'SELECT 1' ) );
		self::assertTrue( PageReadReuse::remembers( 'SELECT 1' ) );
		$db->rows = [];
		self::assertNull( PageReadReuse::row( 'SELECT 2' ) );
		self::assertNull( PageReadReuse::row( 'SELECT 2' ) );
		self::assertSame( 2, $db->reads );
	}

	/** @return iterable<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2: bool, 3: bool}> */
	public static function lookups(): iterable {
		yield 'the small cart' => [ [ 'wc-ajax' => 'get_refreshed_fragments' ], [], false, true ];
		yield 'the totals at checkout' => [ [ 'wc-ajax' => 'update_order_review' ], [], false, true ];
		yield 'placing the order' => [ [ 'wc-ajax' => 'checkout' ], [], false, false ];
		yield 'adding to the cart' => [ [ 'wc-ajax' => 'add_to_cart' ], [], false, false ];
		yield 'the small cart with something to add' => [ [ 'wc-ajax' => 'get_refreshed_fragments' ], [ 'add-to-cart' => '12' ], false, false ];
		yield 'the delivery options of a product' => [ [], [ 'action' => 'cetech_de_matching_location_options' ], true, true ];
		yield 'the same name outside admin-ajax.php' => [ [], [ 'action' => 'cetech_de_matching_location_options' ], false, false ];
		yield 'another background request' => [ [], [ 'action' => 'heartbeat' ], true, false ];
		yield 'a list where a name belongs' => [ [ 'wc-ajax' => [ 'update_order_review' ] ], [], false, false ];
		yield 'nothing' => [ [], [], false, false ];
	}

	/**
	 * @param array<string, mixed> $query
	 * @param array<string, mixed> $form
	 */
	#[DataProvider( 'lookups' )]
	public function test_a_background_request_may_reuse_only_when_it_decides_nothing( array $query, array $form, bool $admin_ajax, bool $expected ): void {
		self::assertSame( $expected, PageReadReuseWindow::allows_lookup( $query, $query + $form, $admin_ajax ) );
	}

	public function test_the_pause_is_read_once_for_a_page_and_every_time_for_a_decision(): void {
		$db       = $this->database();
		$db->rows = [ [ 'option_id' => '7', 'option_value' => 'open' ] ];
		$store    = new WpdbEmergencyPauseStore();
		PageReadReuse::open();
		self::assertSame( 'open', $store->read()?->value );
		$db->rows = [ [ 'option_id' => '7', 'option_value' => 'paused' ] ];
		self::assertSame( 'open', $store->read()?->value );
		self::assertSame( 1, $db->reads );

		( new PageReadReuseWindow() )->close();
		self::assertSame( 'paused', $store->read()?->value, 'Adding to the cart or ordering sees a pause at once.' );
	}

	/** @return iterable<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2: bool}> */
	public static function additions(): iterable {
		yield 'the form of the product page' => [ [], [ 'add-to-cart' => '12' ], true ];
		yield 'a link' => [ [ 'add-to-cart' => '12' ], [], true ];
		yield 'the button of a shop list' => [ [ 'wc-ajax' => 'add_to_cart' ], [ 'product_id' => '12' ], true ];
		yield 'another shop request with something to add' => [ [ 'wc-ajax' => 'checkout' ], [ 'add-to-cart' => '12' ], false ];
		yield 'an order with something to add' => [ [], [ 'add-to-cart' => '12', 'woocommerce-process-checkout-nonce' => 'x' ], false ];
		yield 'ordering again' => [ [], [ 'add-to-cart' => '12', 'order_again' => '7' ], false ];
		yield 'a page' => [ [], [], false ];
	}

	/**
	 * @param array<string, mixed> $query
	 * @param array<string, mixed> $form
	 */
	#[DataProvider( 'additions' )]
	public function test_adding_to_the_cart_is_recognised( array $query, array $form, bool $expected ): void {
		self::assertSame( $expected, PageReadReuseWindow::is_add_to_cart( $query, $query + $form ) );
	}

	public function test_adding_to_the_cart_reads_everything_again_at_that_moment(): void {
		$db = $this->database();
		PageReadReuse::open();
		PageReadReuse::results( 'SELECT price' );
		$db->rows = [ [ 'v' => 'raised' ] ];
		self::assertTrue( ( new PageReadReuseWindow() )->read_again( true ) );
		self::assertSame( [ [ 'v' => 'raised' ] ], PageReadReuse::results( 'SELECT price' ) );
		PageReadReuse::results( 'SELECT price' );
		self::assertSame( 2, $db->reads );
	}

	private function database(): object {
		return $GLOBALS['wpdb'] = new class() {
			public string $prefix     = 'wp_';
			public string $last_error = '';
			public string $error      = '';
			public int $reads         = 0;
			/** @var list<array<string, string>> */
			public array $rows = [ [ 'v' => 'first' ] ];

			public string $options = 'wp_options';

			public function query( string $sql ): int {
				return 0;
			}

			public function get_row( string $sql, string $output ): ?array {
				return $this->get_results( $sql, $output )[0] ?? null;
			}

			public function prepare( string $sql, mixed ...$args ): string {
				return vsprintf( $sql, $args );
			}

			public function get_results( string $sql, string $output ): array {
				unset( $sql, $output );
				++$this->reads;
				$this->last_error = $this->error;

				return '' === $this->error ? $this->rows : [];
			}
		};
	}
}
