<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\EmergencyPause;

use CetechDeliveryEngine\Application\EmergencyControl\EmergencyCheckoutAdmissionService;
use CetechDeliveryEngine\Application\EmergencyControl\EmergencyControlProjection;
use CetechDeliveryEngine\Application\EmergencyControl\EmergencyControlService;
use CetechDeliveryEngine\Application\EmergencyControl\EmergencyOrderQuoteValidatorInterface;
use CetechDeliveryEngine\Application\EmergencyControl\EmergencyOwnershipClassifier;
use CetechDeliveryEngine\Application\EmergencyControl\EmergencyOwnershipLatch;
use CetechDeliveryEngine\Application\ProductRule\ProductRuleResolutionResult;
use CetechDeliveryEngine\Application\Runtime\ProductDeliveryConfigurationSourceInterface;
use CetechDeliveryEngine\Application\Runtime\ProductDeliveryRuntimeResolution;
use CetechDeliveryEngine\Domain\Operation\OperationConnectionFactory;
use CetechDeliveryEngine\Domain\Operation\OperationSession;
use CetechDeliveryEngine\Infrastructure\WooCommerce\Shipping\SelectedOfferShippingMethod;
use CetechDeliveryEngine\Integrations\EmergencyControl\EmergencyCheckoutHooks;
use CetechDeliveryEngine\Integrations\EmergencyControl\EmergencyControlResponse;
use CetechDeliveryEngine\Integrations\EmergencyControl\EmergencyControlRuntime;
use CetechDeliveryEngine\Tests\Support\EmergencyPause\EmergencyPauseFixture;
use CetechDeliveryEngine\Tests\Support\EmergencyPause\PauseTestWpError;
use PHPUnit\Framework\TestCase;

/**
 * The always-registered checkout guards read the portable pause through EmergencyControlService
 * (the module's switch point): the pause blocks managed lines on Classic, Blocks/Store API and
 * order-pay with the fixed message; resume and the end time restore them; unmanaged products and
 * paid orders continue.
 */
final class EmergencyPauseCheckoutTest extends TestCase {

	private const MESSAGE = 'Delivery checkout is temporarily paused; please try again shortly.';
	private const MANAGED = 101;
	private const UNMANAGED = 102;

	private EmergencyPauseFixture $f;
	private EmergencyCheckoutHooks $hooks;
	private EmergencyControlRuntime $runtime;
	private object $quote;

	protected function setUp(): void {
		PauseTestWpError::install();
		// The same Woo base-class double as tests/Unit/EmergencyControl/CheckoutTestFixtures.php.
		if ( ! class_exists( 'WC_Shipping_Method', false ) ) { eval( 'class WC_Shipping_Method { public string $id=""; public int $instance_id=0; public string $title=""; public string $method_title=""; public string $method_description=""; public string $tax_status=""; public array $supports=[]; public array $instance_form_fields=[]; public function init_form_fields():void{} public function init_settings():void{} public function get_option(string $key,$default_value=""){return $default_value;} public function process_admin_options():void{} }' ); }
		$GLOBALS['blog_id']                    = 1;
		$GLOBALS['cetech_de_test_wc']          = null;
		$GLOBALS['cetech_de_test_notices']     = [];
		$GLOBALS['cetech_de_test_wc_products'] = [
			self::MANAGED   => new \WC_Product( [ 'id' => self::MANAGED, 'type' => 'simple' ] ),
			self::UNMANAGED => new \WC_Product( [ 'id' => self::UNMANAGED, 'type' => 'simple' ] ),
		];
		$this->f = new EmergencyPauseFixture();
		$closed  = new class() implements OperationConnectionFactory {
			public function open(): OperationSession { throw new \LogicException( 'The earlier transport must not be opened.' ); }
		};
		$control = new EmergencyControlService( $closed, static fn (): bool => false, null, null, null, false, $this->f->service() );
		$source  = new class() implements ProductDeliveryConfigurationSourceInterface {
			public function resolve( string $target_type, int $target_id ): ProductDeliveryRuntimeResolution {
				return new ProductDeliveryRuntimeResolution( new ProductRuleResolutionResult( true, null, $target_type, $target_id, null, [], '', 101 === $target_id ? [ [ 'rule_id' => 1 ] ] : [], [], [], [], [], null ), 'legacy' );
			}
		};
		$this->quote = new class() implements EmergencyOrderQuoteValidatorInterface {
			public int $validations = 0;
			public function validate_order( \WC_Order $order, string $route ): bool { ++$this->validations; return true; }
			public function fingerprint( \WC_Order $order ): ?string { return hash( 'sha256', $order->get_id() . ':' . $order->get_status() ); }
		};
		$classifier    = new EmergencyOwnershipClassifier( [ $source ] );
		$latch         = new EmergencyOwnershipLatch();
		$admission     = new EmergencyCheckoutAdmissionService( $control, $classifier, $this->quote, $latch );
		$this->runtime = new EmergencyControlRuntime( $control, $classifier, $latch, $admission );
		$this->hooks   = new EmergencyCheckoutHooks( $this->runtime );
	}

	protected function tearDown(): void {
		$GLOBALS['cetech_de_test_wc']          = null;
		$GLOBALS['cetech_de_test_wc_products'] = [];
		$GLOBALS['cetech_de_test_notices']     = [];
	}

	private function pause( ?string $end = null ): void {
		$revision = $this->f->service()->current()->record->revision;
		self::assertSame( 'saved', $this->f->service()->pause( EmergencyPauseFixture::ADMIN, $revision, 'Courier strike', $end )->status );
	}

	private function line( int $id ): array {
		return [ 'product_id' => $id, 'variation_id' => 0, 'quantity' => 1 ];
	}

	private function order( int $id = self::MANAGED, bool $paid = false ): \WC_Order {
		return new \WC_Order( [ 'id' => 17, 'paid' => $paid, 'total' => '10.00', 'items' => [ new \WC_Order_Item_Product( [ 'product_id' => $id, 'quantity' => 1 ] ) ] ] );
	}

	private function cart( int ...$ids ): void {
		$lines = [];
		foreach ( $ids as $i => $id ) {
			$lines[ 'line' . $i ] = $this->line( $id );
		}
		$GLOBALS['cetech_de_test_wc'] = (object) [ 'cart' => new class( $lines ) {
			public function __construct( private array $lines ) {}
			public function get_cart(): array { return $this->lines; }
		} ];
	}

	private function assert_fixed_message( \Closure $refusal ): void {
		try {
			$refusal();
			self::fail( 'The paused checkout must be refused.' );
		} catch ( \Exception $error ) {
			self::assertStringStartsWith( self::MESSAGE, $error->getMessage() );
			self::assertMatchesRegularExpression( '/^' . preg_quote( self::MESSAGE, '/' ) . ' Reference: [A-Za-z0-9._:-]+$/', $error->getMessage() );
			self::assertStringNotContainsString( 'Courier strike', $error->getMessage(), 'The staff reason is never shown to customers.' );
		}
	}

	private function managed_package(): array {
		return [ 'contents' => [ 'line0' => $this->line( self::MANAGED ) ] ];
	}

	private function rates(): array {
		return [ SelectedOfferShippingMethod::METHOD_ID . ':5' => new \stdClass(), 'flat_rate:1' => new \stdClass() ];
	}

	public function test_the_projection_carries_the_fixed_message_exactly(): void {
		self::assertSame( self::MESSAGE, EmergencyControlProjection::PAUSED_MESSAGE );
		self::assertSame( self::MESSAGE, EmergencyControlProjection::paused_message() );
	}

	public function test_a_pause_blocks_every_classic_and_store_api_boundary_with_the_fixed_message(): void {
		$this->pause();

		self::assertFalse( $this->hooks->validate_add_to_cart( true, self::MANAGED, 1 ) );
		self::assertStringStartsWith( self::MESSAGE, $GLOBALS['cetech_de_test_notices'][0]['message'] );
		self::assertSame( 'error', $GLOBALS['cetech_de_test_notices'][0]['type'] );
		$this->assert_fixed_message( fn () => $this->hooks->guard_item_data( [], self::MANAGED, 0 ) );
		$this->assert_fixed_message( fn () => $this->hooks->validate_store_add_to_cart( $GLOBALS['cetech_de_test_wc_products'][ self::MANAGED ], null ) );

		$this->cart( self::MANAGED, self::UNMANAGED );
		$classic = new \WP_Error();
		$this->hooks->early_classic( [], $classic );
		self::assertSame( 'cetech_de_checkout_control', $classic->get_error_code() );
		self::assertStringStartsWith( self::MESSAGE . ' Reference: ', $classic->get_error_message() );
		self::assertSame( self::MESSAGE, $classic->get_error_data()['message'] );
		self::assertSame( 'cetech.checkout.paused', $classic->get_error_data()['message_key'] );

		$blocks = new \WP_Error();
		$this->hooks->append_store_cart_errors( $blocks, null );
		self::assertSame( 'cetech_de_checkout_control', $blocks->get_error_code() );
		self::assertSame( self::MESSAGE, $blocks->get_error_data()['message'] );
		$this->assert_fixed_message( fn () => $this->hooks->early_store_api( null, null ) );

		$this->assert_fixed_message( fn () => $this->hooks->final_classic( 17, [], $this->order() ) );
		$this->assert_fixed_message( fn () => $this->hooks->final_store_api( $this->order() ) );
		self::assertSame( 0, $this->quote->validations, 'No quote work runs while paused.' );

		self::assertSame( [], $this->hooks->package_rates( $this->rates(), $this->managed_package() ), 'Managed packages get no rates.' );
	}

	public function test_order_pay_on_an_unpaid_managed_order_stops_with_the_fixed_message(): void {
		$this->pause();
		$notices = [];
		$stopped = false;
		$hooks   = new EmergencyCheckoutHooks(
			$this->runtime,
			new EmergencyControlResponse(
				static function ( string $message ) use ( &$notices ): void { $notices[] = $message; },
				static fn (): string => 'https://shop.example/checkout/',
				static fn (): bool => true,
				static function () use ( &$stopped ): never { $stopped = true; throw new \DomainException( 'stopped' ); }
			)
		);
		try {
			$hooks->before_pay( $this->order() );
			self::fail( 'Order-pay must stop.' );
		} catch ( \DomainException ) {
			self::assertTrue( $stopped );
		}
		self::assertStringStartsWith( self::MESSAGE, $notices[0] );
	}

	public function test_unmanaged_products_and_paid_orders_continue_during_the_pause(): void {
		$this->pause();
		self::assertTrue( $this->hooks->validate_add_to_cart( true, self::UNMANAGED, 1 ) );
		self::assertSame( [ 'kept' => true ], $this->hooks->guard_item_data( [ 'kept' => true ], self::UNMANAGED, 0 ) );
		$this->cart( self::UNMANAGED );
		$errors = new \WP_Error();
		$this->hooks->early_classic( [], $errors );
		self::assertSame( [], $errors->get_error_codes() );
		$unmanaged = [ 'contents' => [ 'line0' => $this->line( self::UNMANAGED ) ] ];
		$rates     = $this->rates();
		self::assertSame( $rates, $this->hooks->package_rates( $rates, $unmanaged ), 'Unmanaged packages keep every rate.' );
		$this->hooks->final_classic( 17, [], $this->order( self::MANAGED, true ) );
		$this->hooks->final_store_api( $this->order( self::UNMANAGED ) );
		self::addToAssertionCount( 1 );
	}

	public function test_resume_restores_every_boundary(): void {
		$this->pause();
		self::assertSame( 'saved', $this->f->service()->resume( EmergencyPauseFixture::ADMIN, 2 )->status );
		$this->assert_open();
	}

	public function test_the_end_time_reopens_checkout_and_records_the_automatic_resume(): void {
		$this->pause( $this->f->local( 900 ) );
		self::assertFalse( $this->hooks->validate_add_to_cart( true, self::MANAGED, 1 ) );
		$this->f->now += 900;
		$this->assert_open();
		self::assertSame( [ 'emergency_pause.pause', 'emergency_pause.auto_resume' ], $this->f->actions() );
	}

	public function test_every_decision_reads_the_store_so_a_pause_from_another_request_applies_at_once(): void {
		self::assertTrue( $this->hooks->validate_add_to_cart( true, self::MANAGED, 1 ) );
		$reads = $this->f->store->reads;
		// Another administrator's request pauses checkout; this request has no cached copy.
		$this->pause();
		self::assertFalse( $this->hooks->validate_add_to_cart( true, self::MANAGED, 1 ) );
		self::assertGreaterThan( $reads, $this->f->store->reads );
	}

	private function assert_open(): void {
		$GLOBALS['cetech_de_test_notices'] = [];
		self::assertTrue( $this->hooks->validate_add_to_cart( true, self::MANAGED, 1 ) );
		self::assertSame( [], $GLOBALS['cetech_de_test_notices'] );
		self::assertSame( [ 'kept' => true ], $this->hooks->guard_item_data( [ 'kept' => true ], self::MANAGED, 0 ) );
		$this->hooks->validate_store_add_to_cart( $GLOBALS['cetech_de_test_wc_products'][ self::MANAGED ], null );
		$this->cart( self::MANAGED );
		$errors = new \WP_Error();
		$this->hooks->early_classic( [], $errors );
		$this->hooks->append_store_cart_errors( $errors, null );
		self::assertSame( [], $errors->get_error_codes() );
		$this->hooks->early_store_api( null, null );
		$this->hooks->final_classic( 17, [], $this->order() );
		self::assertSame( 1, $this->quote->validations, 'Final placement validates the quote again.' );
		self::assertSame( [ SelectedOfferShippingMethod::METHOD_ID . ':5' ], array_keys( $this->hooks->package_rates( $this->rates(), $this->managed_package() ) ) );
	}
}
