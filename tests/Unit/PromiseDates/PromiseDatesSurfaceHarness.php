<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\PromiseDates;

use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionCapture;
use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionSessionData;
use CetechDeliveryEngine\Application\CustomerContext\CustomerBrowsingLocationStore;
use CetechDeliveryEngine\Application\DeliveryQuote\PromiseQuotePlacementActivation;
use CetechDeliveryEngine\Application\Operation\OperationReadiness;
use CetechDeliveryEngine\Application\Order\CustomerOrderDeliverySummaryBuilder;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshot;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotIntegrity;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotReader;
use CetechDeliveryEngine\Application\ProductRule\ProductRuleResolutionResult;
use CetechDeliveryEngine\Application\ProductRule\ResolvedProductDeliveryRule;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateProvider;
use CetechDeliveryEngine\Application\Runtime\ProductDeliveryConfigurationSourceInterface;
use CetechDeliveryEngine\Application\Selector\ProductDeliveryOption;
use CetechDeliveryEngine\Application\Selector\ProductDeliveryOptionsBuilder;
use CetechDeliveryEngine\Application\Shipment\CustomerShipmentQuery;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Core\Requirements;
use CetechDeliveryEngine\Domain\CustomerContext\CustomerCartContext;
use CetechDeliveryEngine\Domain\DeliveryOffer\DeliveryOfferRepositoryInterface;
use CetechDeliveryEngine\Domain\Operation\OperationConnectionFactory;
use CetechDeliveryEngine\Domain\Operation\OperationSession;
use CetechDeliveryEngine\Integrations\Blocks\BlocksPublicPayload;
use CetechDeliveryEngine\Integrations\ServicePromise\Presentation\NativePromisePdpRuntime;
use CetechDeliveryEngine\Presentation\Email\CustomerOrderDeliveryEmailSummaryRenderer;
use CetechDeliveryEngine\Presentation\Frontend\CartCustomerContextEditorRenderer;
use CetechDeliveryEngine\Presentation\Frontend\CheckoutDeliveryPlanRenderer;
use CetechDeliveryEngine\Presentation\Frontend\CustomerOrderDeliverySummaryRenderer;
use CetechDeliveryEngine\Presentation\Frontend\ProductDeliverySelectorRenderer;
use CetechDeliveryEngine\Presentation\Frontend\PromiseDates\PromiseCartLineScope;
use CetechDeliveryEngine\Presentation\Shared\DeliveryPresentationLabels;
use CetechDeliveryEngine\Tests\Unit\Shipment\ShipmentCreationFixtures;
use PHPUnit\Framework\TestCase;
use WC_Order;
use WC_Order_Item_Product;

/**
 * Reads the delivery estimate every customer surface prints, through the surface's real code:
 * the product page renderer and option payloads, the Classic cart line, the cart item data rows,
 * the Classic checkout plan, the Blocks Store API line, the thank-you / My Account summary and
 * both customer email formats.
 *
 * Unless a test says otherwise the product page surfaces are read as in the selector's AJAX option
 * payloads, the only place a product-page date is placed (Gate A follow-up 2.12); a product page
 * response that may be page-cached keeps its M2 card (PromiseDatesCacheableProductPageTest).
 */
abstract class PromiseDatesSurfaceHarness extends TestCase {

	protected FeatureFlags $flags;

	/** @var array<string, mixed> */
	private array $saved_globals = [];

	protected function setUp(): void {
		parent::setUp();
		foreach ( [ 'cetech_de_test_options', 'cetech_de_test_actions', 'cetech_de_test_filters', 'cetech_de_test_wc', 'cetech_de_test_is_view_order', 'cetech_de_test_caps', 'cetech_de_test_wc_orders', 'cetech_de_checkout_plan_rendered' ] as $key ) {
			$this->saved_globals[ $key ] = $GLOBALS[ $key ] ?? null;
		}
		$GLOBALS['cetech_de_test_options']             = [ 'date_format' => 'Y-m-d', 'time_format' => 'H:i' ];
		$GLOBALS['cetech_de_test_actions']             = [];
		$GLOBALS['cetech_de_test_filters']             = [];
		$GLOBALS['cetech_de_test_is_view_order']       = true;
		$GLOBALS['cetech_de_test_caps']['view_order']  = true;
		$GLOBALS['cetech_de_test_wc_orders']           = [];
		unset( $GLOBALS['cetech_de_checkout_plan_rendered'] );

		$this->flags = new FeatureFlags();
		foreach ( [ 'enable_product_delivery_selector', 'enable_cart_delivery_selection_capture', 'enable_checkout_delivery_selection_validation', 'enable_customer_order_delivery_summary', 'enable_customer_email_delivery_summary' ] as $flag ) {
			$this->flags->set( $flag, true );
		}
		PromiseDatesTestKit::reset();
	}

	protected function tearDown(): void {
		PromiseDatesTestKit::reset();
		foreach ( $this->saved_globals as $key => $value ) {
			if ( null === $value ) {
				unset( $GLOBALS[ $key ] );
			} else {
				$GLOBALS[ $key ] = $value;
			}
		}
		parent::tearDown();
	}

	/**
	 * The promise-date state under test: never installed (the pre-M3 code path), switched off,
	 * or switched on with the given provider and frozen order promises.
	 *
	 * @param array<string, \CetechDeliveryEngine\Application\PromiseDates\PromiseDisplay> $frozen
	 */
	protected function promise_dates( string $state, ?PromiseDateProvider $provider = null, array $frozen = [] ): void {
		$GLOBALS['cetech_de_test_actions'] = [];
		$GLOBALS['cetech_de_test_filters'] = [];
		if ( 'never' === $state ) {
			PromiseDatesTestKit::reset();

			return;
		}

		PromiseDatesTestKit::install( PromiseDatesTestKit::texts( $provider, $frozen, 'on' === $state ) );
		if ( 'on' === $state ) {
			( new PromiseCartLineScope() )->register();
		}
	}

	/**
	 * @return array<string, string>
	 */
	protected function every_surface(): array {
		return [
			'product page'            => $this->product_page(),
			'variation payload'       => $this->variation_payload(),
			'Classic cart line'       => $this->classic_cart_line(),
			'cart item data'          => $this->cart_item_data(),
			'Classic checkout plan'   => $this->classic_checkout_plan(),
			'Blocks cart line'        => $this->blocks_cart_line(),
			'Blocks summary line'     => $this->blocks_summary_line(),
			'thank-you / My Account'  => $this->order_view(),
			'email HTML'              => $this->email( false ),
			'email plain text'        => $this->email( true ),
		];
	}

	protected function product_page(): string {
		$option   = $this->product_option();
		$renderer = new ProductDeliverySelectorRenderer( $this->flags, new Requirements(), $this->createMock( ProductDeliveryConfigurationSourceInterface::class ), $this->product_builder() );
		ob_start();
		try {
			( new \ReflectionMethod( $renderer, 'render_display_options' ) )->invoke( $renderer, [ $option ] );
			$html = (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}

		return self::between( $html, '<span class="cetech-de-delivery-option__estimate">', '</span>' );
	}

	protected function variation_payload(): string {
		return DeliveryPresentationLabels::format_product_estimate_line( (string) $this->product_option()->estimate_text, 'delivery' );
	}

	protected function product_option(): ProductDeliveryOption {
		return $this->product_builder()->buildFromResolution( $this->resolution() )[0];
	}

	protected function classic_cart_line(): string {
		$item     = PromiseDatesTestKit::cart_item();
		$capture  = ( new \ReflectionClass( CartDeliverySelectionCapture::class ) )->newInstanceWithoutConstructor();
		$renderer = new CartCustomerContextEditorRenderer( $this->flags, new Requirements(), $capture );
		$html     = '';
		add_action(
			PromiseCartLineScope::CART_LINE_HOOK,
			static function ( array $cart_item, $cart_item_key ) use ( $renderer, &$html ): void {
				$html .= $renderer->render_editor(
					(string) $cart_item_key,
					$cart_item,
					CustomerCartContext::fromCartItem( $cart_item ),
					(array) CartDeliverySelectionSessionData::normalizeIntent( $cart_item[ CartDeliverySelectionCapture::CART_SELECTION_KEY ] ),
					[ PromiseDatesSurfaceHarness::delivery_card() ],
					(array) CartDeliverySelectionSessionData::normalizeSummary( $cart_item[ CartDeliverySelectionCapture::CART_SUMMARY_KEY ] ),
					'₵30.00'
				);
			},
			20,
			2
		);
		do_action( PromiseCartLineScope::CART_LINE_HOOK, $item, 'abcd1234abcd1234' );

		return self::segment( self::between( $html, 'data-cetech-de-selection-line="1">', '</p>' ), 2 );
	}

	protected function cart_item_data(): string {
		$item  = PromiseDatesTestKit::cart_item();
		$scope = new PromiseCartLineScope();
		$scope->enter_item_data( [], $item );
		try {
			$rows = CartDeliverySelectionCapture::formatPublicSummaryRows( (array) CartDeliverySelectionSessionData::normalizeSummary( $item[ CartDeliverySelectionCapture::CART_SUMMARY_KEY ] ), 'delivery' );
		} finally {
			$scope->leave_item_data( [] );
		}

		foreach ( $rows as $row ) {
			if ( DeliveryPresentationLabels::estimated_delivery() === $row['key'] ) {
				return $row['value'];
			}
		}

		return '';
	}

	protected function classic_checkout_plan(): string {
		$item                        = PromiseDatesTestKit::cart_item();
		$GLOBALS['cetech_de_test_wc'] = (object) [
			'cart' => new class( $item ) {
				/** @param array<string, mixed> $item */
				public function __construct( private array $item ) {
				}

				/** @return array<string, array<string, mixed>> */
				public function get_cart(): array {
					return [ 'abcd1234abcd1234' => $this->item ];
				}
			},
		];
		unset( $GLOBALS['cetech_de_checkout_plan_rendered'] );
		ob_start();
		( new CheckoutDeliveryPlanRenderer( $this->flags, new Requirements() ) )->render();
		$html = (string) ob_get_clean();

		return self::segment( self::between( $html, '<span class="cetech-de-delivery-plan__offer">', '</span>' ), 2 );
	}

	protected function blocks_cart_line(): string {
		return (string) BlocksPublicPayload::cart_item( PromiseDatesTestKit::cart_item(), null, null, 'abcd1234abcd1234', '₵30.00' )['estimate_text'];
	}

	protected function blocks_summary_line(): string {
		return self::segment( (string) BlocksPublicPayload::cart_item( PromiseDatesTestKit::cart_item(), null, null, 'abcd1234abcd1234', '₵30.00' )['summary_line'], 2 );
	}

	protected function order_view(): string {
		$renderer = new CustomerOrderDeliverySummaryRenderer( $this->flags, new Requirements(), $this->order_builder(), new CustomerShipmentQuery( $this->flags, ShipmentCreationFixtures::repository() ) );
		ob_start();
		$renderer->render( $this->order() );
		$html = (string) ob_get_clean();

		return self::between( $html, DeliveryPresentationLabels::estimated_delivery() . ':</span> <span class="cetech-de-order-delivery-summary__value">', '</span>' );
	}

	protected function email( bool $plain_text ): string {
		$renderer = new CustomerOrderDeliveryEmailSummaryRenderer( $this->flags, new Requirements(), $this->order_builder() );
		ob_start();
		$renderer->render( $this->order(), false, $plain_text, new \WC_Email( true ) );
		$output = (string) ob_get_clean();

		return $plain_text
			? self::between( $output, DeliveryPresentationLabels::estimated_delivery() . ': ', "\n" )
			: self::between( $output, '<strong>' . DeliveryPresentationLabels::estimated_delivery() . ':</strong> ', '</li>' );
	}

	protected function order(): WC_Order {
		$line = ShipmentCreationFixtures::line( PromiseDatesTestKit::GROUP_ID, PromiseDatesTestKit::PRODUCT_ID, 19, 'Standard Delivery', PromiseDatesTestKit::M2_TEXT, '30.0000', 'in_warehouse', 'delivery', PromiseDatesTestKit::OFFER_ID, 'Promise QA Lamp', 1, null, null, null, 'GHS', 3 );
		$item = ShipmentCreationFixtures::product_item_from_line( $line );

		return new WC_Order(
			[
				'id'    => 501,
				'items' => [
					new WC_Order_Item_Product(
						[
							'id'   => 19,
							'name' => 'Promise QA Lamp',
							'meta' => [
								OrderDeliverySnapshot::META_LINE_SNAPSHOT         => $item->get_meta( OrderDeliverySnapshot::META_LINE_SNAPSHOT, true ),
								OrderDeliverySnapshot::META_LINE_SNAPSHOT_VERSION => $item->get_meta( OrderDeliverySnapshot::META_LINE_SNAPSHOT_VERSION, true ),
							],
						]
					),
				],
			]
		);
	}

	public static function delivery_card(): ProductDeliveryOption {
		return new ProductDeliveryOption( 'in_warehouse:delivery:7', 'in_warehouse', 'In warehouse', 'delivery', 'Delivery', PromiseDatesTestKit::OFFER_ID, 'Standard Delivery', null, PromiseDatesTestKit::M2_TEXT, true, null );
	}

	protected function product_builder(): ProductDeliveryOptionsBuilder {
		$offers = $this->createMock( DeliveryOfferRepositoryInterface::class );
		$offers->method( 'findById' )->willReturn( [ 'id' => PromiseDatesTestKit::OFFER_ID, 'status' => 'active', 'route' => 'local_delivery', 'public_label' => 'Standard Delivery' ] );

		return new ProductDeliveryOptionsBuilder( $offers, null, [ $this->pdp_runtime(), 'decorate' ] );
	}

	protected function resolution(): ProductRuleResolutionResult {
		$rule = new ResolvedProductDeliveryRule( 11, 'product', PromiseDatesTestKit::PRODUCT_ID, null, 1, 'in_warehouse', 'delivery', [ PromiseDatesTestKit::OFFER_ID ], 5, null, null, 1, null, PromiseDatesTestKit::M2_TEXT );

		return new ProductRuleResolutionResult( true, null, 'product', PromiseDatesTestKit::PRODUCT_ID, null, [], '', [], [ 'in_warehouse' => $rule ], [], [], [], null );
	}

	/**
	 * The real product-page presenter. Quote-tied promise adoption is not requested (as on a site
	 * that never adopted it), so with promised dates off it returns each option as it is today.
	 */
	protected function pdp_runtime(): NativePromisePdpRuntime {
		$in_transaction = false;
		$session        = $this->createMock( OperationSession::class );
		$session->method( 'is_retired' )->willReturn( false );
		$session->method( 'in_transaction' )->willReturnCallback( static function () use ( &$in_transaction ): bool {
			return $in_transaction;
		} );
		$session->method( 'begin' )->willReturnCallback( static function () use ( &$in_transaction ): bool {
			$in_transaction = true;

			return true;
		} );
		$session->method( 'rollback' )->willReturnCallback( static function () use ( &$in_transaction ): bool {
			$in_transaction = false;

			return true;
		} );
		$session->method( 'retire' )->willReturn( true );
		$session->method( 'validate_tables' )->willReturn( true );
		$session->method( 'table_prefix' )->willReturn( 'wp_' );
		$session->method( 'site_id' )->willReturn( 1 );
		$session->method( 'prepare' )->willReturnCallback( static fn ( string $sql, mixed ...$args ): string => "'" . (string) ( $args[0] ?? '' ) . "'" );
		$session->method( 'get_results' )->willReturn( [] );
		$factory = $this->createMock( OperationConnectionFactory::class );
		$factory->method( 'open' )->willReturn( $session );
		$ready = new class() implements OperationReadiness {
			public function assert_ready( OperationSession $session ): void {
			}
		};

		return new NativePromisePdpRuntime( $factory, new PromiseQuotePlacementActivation( $factory, static fn (): bool => false, $ready ), new CustomerBrowsingLocationStore() );
	}

	protected function order_builder(): CustomerOrderDeliverySummaryBuilder {
		return new CustomerOrderDeliverySummaryBuilder( new OrderDeliverySnapshotReader(), new OrderDeliverySnapshotIntegrity() );
	}

	protected static function between( string $haystack, string $start, string $end ): string {
		$from = strpos( $haystack, $start );
		if ( false === $from ) {
			return '';
		}
		$from += strlen( $start );
		$to    = strpos( $haystack, $end, $from );

		return html_entity_decode( trim( false === $to ? substr( $haystack, $from ) : substr( $haystack, $from, $to - $from ) ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * The estimate part of a compact "<offer> · <locality> · <estimate> · <fee>" line.
	 */
	protected static function segment( string $line, int $index ): string {
		$parts = explode( ' · ', $line );

		return $parts[ $index ] ?? '';
	}
}
