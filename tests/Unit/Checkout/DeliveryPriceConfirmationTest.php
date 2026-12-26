<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Checkout;

use CetechDeliveryEngine\Application\Checkout\DeliveryPriceConfirmation;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateSurfaces;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDisplay;
use CetechDeliveryEngine\Application\Shipping\DeliveryGroupIdentity;
use CetechDeliveryEngine\Application\Shipping\ShippingRateCalculationGate;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Core\Requirements;
use CetechDeliveryEngine\Infrastructure\WooCommerce\Shipping\SelectedOfferShippingMethod;
use CetechDeliveryEngine\Tests\Unit\PromiseDates\FakePromiseDateProvider;
use CetechDeliveryEngine\Tests\Unit\PromiseDates\PromiseDatesTestKit;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/Support/Rest/wordpress-rest-stubs.php';

/** A changed delivery price is shown once and confirmed by placing the order again. */
final class DeliveryPriceConfirmationTest extends TestCase {

	private const NEXT_DAY = 'in_warehouse|delivery|1|abc';
	private const SAME_DAY = 'in_warehouse|delivery|2|abc';

	private const FRI = '2027-01-15';
	private const SAT = '2027-01-16';
	private const SEEN_FRI = 'The date of “Delivery to Accra (Next day)” has changed. Before: Delivery on Fri 15 Jan 2027. Now: Delivery on Sat 16 Jan 2027.';

	private bool $opens_page = false;
	private DeliveryPriceConfirmation $prices;
	private object $session;
	private object $shipping;
	private object $cart;
	private mixed $previous_wc = null;

	protected function setUp(): void {
		parent::setUp();
		if ( ! class_exists( 'WC_Shipping_Method', false ) ) {
			eval( 'class WC_Shipping_Method { public string $id=""; public int $instance_id=0; public string $title=""; public string $method_title=""; public string $method_description=""; public string $tax_status=""; public array $supports=[]; public array $instance_form_fields=[]; public function init_form_fields():void{} public function init_settings():void{} public function get_option(string $key,$default_value=""){return $default_value;} public function process_admin_options():void{} }' );
		}
		$this->previous_wc = $GLOBALS['cetech_de_test_wc'] ?? null;

		$this->session  = new class() {
			/** @var array<string, mixed> */
			public array $data = [];

			public function get( string $key, mixed $default = null ): mixed {
				return $this->data[ $key ] ?? $default;
			}

			public function set( string $key, mixed $value ): void {
				$this->data[ $key ] = $value;
			}
		};
		$this->shipping = new class() {
			/** @var list<array<string, mixed>> */
			public array $packages = [];

			public function get_packages(): array {
				return $this->packages;
			}
		};
		$this->cart     = new class() {
			/** @var array<string, mixed> */
			public array $lines = [ 'a' => [], 'b' => [] ];
			public bool $with_tax = false;

			public function get_cart(): array {
				return $this->lines;
			}

			public function display_prices_including_tax(): bool {
				return $this->with_tax;
			}
		};

		$GLOBALS['cetech_de_test_wc'] = new class( $this->session, $this->shipping, $this->cart ) {
			public function __construct( public object $session, private object $shipping, public object $cart ) {
			}

			public function shipping(): object {
				return $this->shipping;
			}
		};

		$this->prices = $this->confirmation( false );
	}

	protected function tearDown(): void {
		PromiseDatesTestKit::reset();
		$GLOBALS['cetech_de_test_wc'] = $this->previous_wc;
		parent::tearDown();
	}

	public function test_an_unchanged_price_is_never_asked_about(): void {
		$this->price( [ self::NEXT_DAY => 50 ] );
		$this->prices->remember_shown();

		self::assertNull( $this->place_classic() );
		self::assertNull( $this->place_blocks() );
	}

	public function test_a_changed_price_is_refused_once_and_then_confirmed(): void {
		$this->price( [ self::NEXT_DAY => 50 ] );
		$this->prices->remember_shown();
		$this->price( [ self::NEXT_DAY => 60 ] );

		self::assertSame(
			'The price of “Delivery to Accra (Next day)” has changed from 50.00 to 60.00. Your order has not been placed. Check the new total, then place your order again to confirm.',
			$this->place_classic()
		);
		self::assertTrue( $this->session->get( 'refresh_totals' ) );
		self::assertNull( $this->place_classic() );
	}

	public function test_a_currency_that_changes_while_the_checkout_is_open_is_confirmed(): void {
		$this->price( [ self::NEXT_DAY => 50 ] );
		$this->prices->remember_shown();
		$this->session->set( DeliveryPriceConfirmation::CURRENCY_SESSION_KEY, 'XTS' );

		self::assertStringStartsWith( 'The currency has changed from XTS to ', (string) $this->place_classic() );
		self::assertNull( $this->place_classic() );
	}

	public function test_a_page_opened_in_another_currency_starts_with_its_own_prices(): void {
		$this->price( [ self::NEXT_DAY => 50 ] );
		$this->prices->remember_shown();
		$this->session->set( DeliveryPriceConfirmation::CURRENCY_SESSION_KEY, 'XTS' );
		$this->price( [ self::NEXT_DAY => 5 ] );
		$this->prices->remember_shown();

		self::assertNull( $this->place_classic() );
	}

	public function test_a_lower_price_is_shown_first_too(): void {
		$this->price( [ self::NEXT_DAY => 50 ] );
		$this->prices->remember_shown();
		$this->price( [ self::NEXT_DAY => 45 ] );

		self::assertStringContainsString( 'from 50.00 to 45.00', (string) $this->place_blocks() );
		self::assertNull( $this->place_blocks() );
	}

	public function test_a_price_that_goes_away_is_not_called_a_price_of_nothing(): void {
		$this->price( [ self::NEXT_DAY => 50 ] );
		$this->prices->remember_shown();
		$this->price( [ self::NEXT_DAY => 0 ], 1, true );
		$message = (string) $this->place_classic();

		self::assertStringStartsWith( 'There is no delivery price yet for “Delivery to Accra (Next day)”. This order is for your products only.', $message );
		self::assertStringNotContainsString( '0.00', $message );
		self::assertNull( $this->place_classic() );

		$this->price( [ self::NEXT_DAY => 30 ] );
		self::assertStringContainsString( '“Delivery to Accra (Next day)” now has a price: 30.00.', (string) $this->place_blocks() );
	}

	public function test_free_delivery_and_a_fee_agreed_later_are_not_the_same(): void {
		$this->price( [ self::NEXT_DAY => 0 ] );
		$this->prices->remember_shown();
		$this->price( [ self::NEXT_DAY => 0 ], 1, true );

		self::assertStringContainsString( 'no delivery price yet', (string) $this->place_classic() );
	}

	public function test_a_typed_address_without_a_price_tells_the_customer_before_the_order(): void {
		$this->price( [ self::NEXT_DAY => 0 ] );
		$this->prices->remember_shown();
		$this->cart->lines = [ 'a2' => [ 'cetech_de_follows_checkout_address' => [ 'country' => 'GH' ] ] ];
		$this->price( [ 'in_warehouse|delivery|1|typed' => 0 ], 1, true );
		$this->prices->remember_shown();

		self::assertStringContainsString( 'no delivery price yet', (string) $this->place_classic() );
		self::assertNull( $this->place_classic() );

		$this->price( [ 'in_warehouse|delivery|1|typed-again' => 30 ] );
		self::assertStringContainsString( 'now has a price: 30.00.', (string) $this->place_classic() );
	}

	public function test_a_price_that_changed_during_a_page_refresh_still_needs_confirming(): void {
		$this->price( [ self::NEXT_DAY => 50 ] );
		$this->prices->remember_shown();
		$this->price( [ self::NEXT_DAY => 60 ] );
		$this->prices->remember_shown();

		self::assertStringContainsString( 'from 50.00 to 60.00', (string) $this->place_classic() );
	}

	public function test_a_price_that_moved_with_the_typed_address_is_confirmed_before_the_order(): void {
		$this->price( [ self::NEXT_DAY => 30 ] );
		$this->prices->remember_shown();
		$this->cart->lines = [ 'a2' => [ 'cetech_de_follows_checkout_address' => [ 'country' => 'GH' ] ] ];
		$this->price( [ 'in_warehouse|delivery|1|typed' => 50 ] );
		$this->prices->remember_shown();

		self::assertStringContainsString( 'The delivery price has changed from 30.00 to 50.00.', (string) $this->place_classic() );
		self::assertNull( $this->place_classic() );
	}

	public function test_a_price_that_moved_away_and_back_is_compared_with_the_one_on_screen(): void {
		$this->price( [ self::SAME_DAY => 80 ] );
		$this->prices->remember_shown();
		$this->price( [ self::SAME_DAY => 0 ] );
		$this->prices->remember_shown();
		$this->price( [ self::SAME_DAY => 80 ] );

		self::assertStringContainsString( 'from 0.00 to 80.00', (string) $this->place_classic() );
		self::assertNull( $this->place_classic() );
	}

	public function test_a_typed_address_price_still_needs_confirming_after_more_refreshes(): void {
		$this->price( [ self::NEXT_DAY => 30 ] );
		$this->prices->remember_shown();
		$this->follow_checkout_address();
		$this->price( [ 'in_warehouse|delivery|1|typed' => 50 ] );
		$this->prices->remember_shown();
		$this->prices->remember_shown();
		$this->price( [ 'in_warehouse|delivery|1|typed-more' => 50 ] );
		$this->prices->remember_shown();

		self::assertStringContainsString( 'from 30.00 to 50.00', (string) $this->place_blocks() );
		self::assertNull( $this->read_store_cart() );
		self::assertNull( $this->place_blocks() );
	}

	public function test_a_price_a_coupon_moved_before_the_address_was_typed_is_not_asked_about(): void {
		$this->show_a_coupon_price_and_then_type_the_address();

		self::assertNull( $this->place_classic() );
	}

	public function test_a_coupon_removed_after_the_address_was_typed_is_asked_about(): void {
		$this->show_a_coupon_price_and_then_type_the_address();
		$this->price( [ 'in_warehouse|delivery|1|typed' => 0 ] );
		$this->prices->remember_shown();

		self::assertStringContainsString( 'from 80.00 to 0.00', (string) $this->place_blocks() );
	}

	public function test_a_typed_address_with_the_same_price_is_not_asked_about(): void {
		$this->price( [ self::NEXT_DAY => 30 ] );
		$this->prices->remember_shown();
		$this->cart->lines = [ 'a2' => [ 'cetech_de_follows_checkout_address' => [ 'country' => 'GH' ] ] ];
		$this->price( [ 'in_warehouse|delivery|1|typed' => 30 ] );
		$this->prices->remember_shown();

		self::assertNull( $this->place_blocks() );
	}

	public function test_only_the_delivery_that_changed_is_named(): void {
		$this->price( [ self::NEXT_DAY => 50, self::SAME_DAY => 80 ] );
		$this->prices->remember_shown();
		$this->price( [ self::NEXT_DAY => 50, self::SAME_DAY => 90 ] );

		$message = (string) $this->place_classic();
		self::assertStringContainsString( '“Delivery to Accra (Same day)” has changed from 80.00 to 90.00', $message );
		self::assertStringNotContainsString( 'Next day', $message );
	}

	public function test_opposite_changes_that_leave_the_total_alone_are_both_shown(): void {
		$this->price( [ self::NEXT_DAY => 50, self::SAME_DAY => 80 ] );
		$this->prices->remember_shown();
		$this->price( [ self::NEXT_DAY => 60, self::SAME_DAY => 70 ] );

		$message = (string) $this->place_classic();
		self::assertStringContainsString( 'from 50.00 to 60.00', $message );
		self::assertStringContainsString( 'from 80.00 to 70.00', $message );
	}

	public function test_the_customers_own_change_is_a_new_price_not_a_changed_one(): void {
		$this->price( [ self::NEXT_DAY => 50 ] );
		$this->prices->remember_shown();
		$this->price( [ self::NEXT_DAY => 95 ], 2 );
		$this->prices->remember_shown();

		self::assertNull( $this->place_classic() );
	}

	public function test_a_selection_never_priced_on_screen_is_compared_by_total(): void {
		$this->price( [ self::NEXT_DAY => 50 ] );
		$this->prices->remember_shown();
		$this->price( [ self::NEXT_DAY => 50 ], 2 );
		self::assertNull( $this->place_classic() );

		$this->price( [ self::NEXT_DAY => 95 ], 3 );
		self::assertStringContainsString( 'The delivery price has changed from 50.00 to 95.00.', (string) $this->place_classic() );
		self::assertNull( $this->place_classic() );
	}

	public function test_nothing_was_shown_so_nothing_changed(): void {
		$this->price( [ self::NEXT_DAY => 50 ] );

		self::assertNull( $this->place_blocks() );
	}

	public function test_an_emptied_cart_forgets_the_prices(): void {
		$this->price( [ self::NEXT_DAY => 50 ] );
		$this->prices->remember_shown();
		$this->prices->forget_shown();
		$this->price( [ self::NEXT_DAY => 60 ] );

		self::assertNull( $this->place_classic() );
	}

	public function test_a_cart_read_never_refuses_or_uses_up_the_confirmation(): void {
		$this->price( [ self::NEXT_DAY => 50 ] );
		self::assertNull( $this->read_store_cart() );
		$this->price( [ self::NEXT_DAY => 60 ] );
		self::assertNull( $this->read_store_cart() );

		self::assertNotNull( $this->place_blocks() );
		// WooCommerce reads the cart again to answer the refusal.
		self::assertNull( $this->read_store_cart() );
	}

	public function test_a_block_order_refused_for_another_reason_keeps_the_price_question(): void {
		$this->price( [ self::NEXT_DAY => 50 ] );
		$this->prices->remember_shown();
		$this->price( [ self::NEXT_DAY => 60 ] );

		$this->begin_store_order();
		$errors = new \WP_Error();
		$errors->add( 'other', 'Address needed.' );
		$this->prices->check_store_api( $errors );
		self::assertSame( [ 'other' ], $errors->get_error_codes() );

		self::assertStringContainsString( 'from 50.00 to 60.00', (string) $this->place_blocks() );
	}

	public function test_placing_an_order_drops_the_saved_rates(): void {
		foreach ( [ 0, 1, 2 ] as $index ) {
			$this->session->set( 'shipping_for_package_' . $index, [ 'rates' => [] ] );
		}
		$this->session->set( 'other', 'kept' );
		$this->prices->forget_saved_rates();

		self::assertSame( [ 'other' => 'kept' ], array_filter( $this->session->data ) );
	}

	/** The pay page and draft updates keep their rates: only POST /checkout places an order from the cart. */
	public function test_other_store_requests_are_not_an_order(): void {
		$this->session->set( 'shipping_for_package_0', [ 'rates' => [] ] );
		foreach ( [ [ 'POST', '/wc/store/v1/checkout/12' ], [ 'PUT', '/wc/store/v1/checkout' ], [ 'POST', '/wc/store/v1/cart/update-customer' ] ] as [ $method, $route ] ) {
			$this->prices->begin_store_order( null, new \WP_REST_Request( $method, $route ) );
		}

		self::assertNotNull( $this->session->get( 'shipping_for_package_0' ) );
	}

	public function test_a_delivery_without_a_price_is_left_to_the_other_checks(): void {
		$this->price( [ self::NEXT_DAY => 50 ] );
		$this->prices->remember_shown();
		$this->shipping->packages[0]['rates'] = [];

		self::assertNull( $this->place_classic() );
	}

	public function test_shipping_the_plugin_does_not_manage_is_ignored(): void {
		$this->price( [ self::NEXT_DAY => 50 ] );
		$this->shipping->packages[] = [ 'contents' => [], 'rates' => [ 'flat' => $this->rate( 5, 'flat_rate' ) ] ];
		$this->prices->remember_shown();
		$this->shipping->packages[1]['rates']['flat'] = $this->rate( 9, 'flat_rate' );

		self::assertNull( $this->place_classic() );
	}

	public function test_amounts_include_tax_when_the_shop_shows_them_that_way(): void {
		$this->cart->with_tax = true;
		$this->price( [ self::NEXT_DAY => 50 ] );
		$this->prices->remember_shown();
		$this->price( [ self::NEXT_DAY => 60 ] );

		self::assertStringContainsString( 'from 55.00 to 66.00', (string) $this->place_classic() );
	}

	public function test_an_adopted_price_hold_keeps_its_own_confirmation(): void {
		$this->prices = $this->confirmation( true );
		$this->session->set( 'shipping_for_package_0', [ 'rates' => [] ] );
		$this->price( [ self::NEXT_DAY => 50 ] );
		$this->prices->remember_shown();
		$this->price( [ self::NEXT_DAY => 60 ] );

		self::assertNull( $this->place_classic() );
		self::assertNotNull( $this->session->get( 'shipping_for_package_0' ) );
	}

	public function test_a_date_that_moves_is_refused_once_on_both_checkouts(): void {
		foreach ( [ 'place_classic', 'place_blocks' ] as $place ) {
			$this->prices->forget_shown();
			$this->open_page( self::FRI );
			self::assertNull( $this->{$place}() );

			$this->date( self::SAT );
			self::assertSame( self::SEEN_FRI . ' Your order has not been placed. Check the new date, then place your order again to confirm. You can also choose another delivery option in your cart.', $this->{$place}() );
			self::assertNull( $this->{$place}() );
		}
	}

	public function test_a_price_and_a_date_that_both_move_are_refused_together(): void {
		$this->open_page( self::FRI );
		$this->price( [ self::NEXT_DAY => 60 ] );
		$this->date( self::SAT );

		self::assertSame(
			'The price of “Delivery to Accra (Next day)” has changed from 50.00 to 60.00. ' . self::SEEN_FRI . ' Your order has not been placed. Check the new total and the new date, then place your order again to confirm. You can also choose another delivery option in your cart.',
			$this->place_blocks()
		);
		self::assertNull( $this->place_blocks() );
	}

	public function test_a_date_that_moves_while_the_page_is_open_is_still_confirmed(): void {
		$this->open_page( self::FRI );
		$this->date( self::SAT );
		$this->prices->remember_shown();

		self::assertStringContainsString( self::SEEN_FRI, (string) $this->place_classic() );
	}

	public function test_opening_the_page_again_shows_the_new_date_but_not_an_unconfirmed_price(): void {
		$this->open_page( self::FRI );
		$this->open_page( self::SAT );
		self::assertNull( $this->place_classic() );

		$this->price( [ self::NEXT_DAY => 60 ] );
		$this->open_page( self::SAT );
		self::assertStringStartsWith( 'The price of', (string) $this->place_classic() );
	}

	public function test_typing_the_address_does_not_hide_a_moved_date(): void {
		$this->open_page( self::FRI );
		$this->shipping->packages[0]['destination'] = [ 'country' => 'GH', 'city' => 'Tema' ];
		$this->date( self::SAT );
		$this->prices->remember_shown();
		self::assertStringContainsString( self::SEEN_FRI, (string) $this->place_classic() );

		$this->shipping->packages[0]['destination'] = [ 'country' => 'GH', 'city' => 'Accra' ];
		$this->date( self::FRI );
		self::assertStringContainsString( 'Now: Delivery on Fri 15 Jan 2027.', (string) $this->place_classic(), 'typed just before the click' );
	}

	public function test_another_delivery_option_has_its_own_date(): void {
		$this->open_page( self::FRI );
		$this->price( [ self::SAME_DAY => 50 ] );
		$this->date( self::SAT );
		$this->prices->remember_shown();

		self::assertNull( $this->place_classic() );
	}

	public function test_a_date_that_appears_is_not_asked_about_and_one_that_disappears_is(): void {
		$this->price( [ self::NEXT_DAY => 50 ] );
		$this->prices->remember_shown();
		$this->date( self::FRI );
		self::assertNull( $this->place_classic() );

		$this->date( null );
		self::assertStringStartsWith( 'The date shown for “Delivery to Accra (Next day)” no longer applies: Delivery on Fri 15 Jan 2027.', (string) $this->place_classic() );
	}

	public function test_an_option_without_dates_that_closes_for_today_is_confirmed_once(): void {
		$closed = false;
		PromiseDateSurfaces::install_closed_today( static function () use ( &$closed ): bool {
			return $closed;
		} );
		$started                 = $_SERVER['REQUEST_TIME'];
		$_SERVER['REQUEST_TIME'] = strtotime( '2027-01-08 15:01:00 UTC' );

		try {
			$this->price( [ self::SAME_DAY => 80 ] );
			$this->date( null );
			$this->prices->remember_shown();
			self::assertNull( $this->place_classic() );

			$closed = true;
			self::assertStringStartsWith( 'It is too late today for “Delivery to Accra (Same day)”. New delivery day: Next delivery day after Fri 8 Jan. ', (string) $this->place_classic() );
			self::assertNull( $this->place_classic() );
		} finally {
			PromiseDateSurfaces::install_closed_today( null );
			$_SERVER['REQUEST_TIME'] = $started;
		}
	}

	private function open_page( string $date ): void {
		$this->shipping->packages ?: $this->price( [ self::NEXT_DAY => 50 ] );
		$this->date( $date );
		$this->opens_page = true;
		$this->prices->remember_shown();
		$this->opens_page = false;
	}

	/** Puts a real cart line in every package, for which the shop now promises this day. */
	private function date( ?string $date ): void {
		foreach ( array_keys( $this->shipping->packages ) as $index ) {
			$this->shipping->packages[ $index ]['contents'] = [ 'line' => PromiseDatesTestKit::cart_item() ];
		}

		PromiseDatesTestKit::install( PromiseDatesTestKit::texts( new FakePromiseDateProvider( null === $date ? null : PromiseDisplay::window( $date, $date, 'Africa/Accra', 'test-rule:v1' ) ) ) );
	}

	private function confirmation( bool $held ): DeliveryPriceConfirmation {
		return new DeliveryPriceConfirmation( new ShippingRateCalculationGate( new FeatureFlags(), new Requirements() ), static fn (): bool => $held, fn (): bool => $this->opens_page );
	}

	/** @param array<string, int> $groups Price by delivery group. */
	private function price( array $groups, int $quantity = 1, bool $fee_later = false ): void {
		$this->shipping->packages = [];
		foreach ( $groups as $group => $cost ) {
			$this->shipping->packages[] = [
				'contents'                              => [ $group => [ 'quantity' => $quantity ] ],
				'destination'                           => [ 'country' => 'GH' ],
				'rates'                                 => [ 'rate' => $this->rate( $cost, SelectedOfferShippingMethod::METHOD_ID, $fee_later ) ],
				DeliveryGroupIdentity::PACKAGE_META_KEY => [
					'managed'            => true,
					'group_id'           => $group,
					'offer_public_label' => self::NEXT_DAY === $group ? 'Next day' : 'Same day',
				],
			];
		}
	}

	private function follow_checkout_address(): void {
		$this->cart->lines = [ 'a2' => [ 'cetech_de_follows_checkout_address' => [ 'country' => 'GH' ] ] ];
	}

	private function show_a_coupon_price_and_then_type_the_address(): void {
		$this->follow_checkout_address();
		$this->price( [ self::SAME_DAY => 0 ] );
		$this->prices->remember_shown();
		$this->price( [ self::SAME_DAY => 80 ] );
		$this->prices->remember_shown();
		$this->price( [ 'in_warehouse|delivery|1|typed' => 80 ] );
		$this->prices->remember_shown();
	}

	private function rate( int $cost, string $method = SelectedOfferShippingMethod::METHOD_ID, bool $fee_later = false ): object {
		return new class( $cost, $method, $fee_later ) {
			public function __construct( private int $cost, private string $method, private bool $fee_later ) {
			}

			/** @return array<string, string> */
			public function get_meta_data(): array {
				return $this->fee_later ? [ 'cetech_de_fee_after_order' => 'yes' ] : [];
			}

			public function get_method_id(): string {
				return $this->method;
			}

			public function get_label(): string {
				return 'Delivery to Accra';
			}

			public function get_cost(): string {
				return (string) $this->cost;
			}

			public function get_shipping_tax(): float {
				return $this->cost / 10;
			}
		};
	}

	private function place_classic(): ?string {
		$errors = new \WP_Error();
		$this->prices->check_classic( [], $errors );

		return $this->message( $errors );
	}

	private function place_blocks(): ?string {
		$this->begin_store_order();

		return $this->read_store_cart();
	}

	private function begin_store_order(): void {
		$this->prices->begin_store_order( null, new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' ) );
	}

	private function read_store_cart(): ?string {
		$errors = new \WP_Error();
		$this->prices->check_store_api( $errors );

		return $this->message( $errors );
	}

	private function message( \WP_Error $errors ): ?string {
		return [] === $errors->get_error_codes() ? null : $errors->get_error_message( DeliveryPriceConfirmation::ERROR_CODE );
	}
}
