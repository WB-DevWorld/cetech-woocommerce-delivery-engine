<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\PromiseDates;

use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionCapture;
use CetechDeliveryEngine\Application\ProductRule\ProductRuleResolutionResult;
use CetechDeliveryEngine\Application\ProductRule\ResolvedProductDeliveryRule;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateProvider;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateRequest;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateSurfaces;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDisplay;
use CetechDeliveryEngine\Application\Runtime\ProductDeliveryConfigurationSourceInterface;
use CetechDeliveryEngine\Application\Runtime\ProductDeliveryRuntimeResolution;
use CetechDeliveryEngine\Application\Runtime\RuntimeConfigurationSource;
use CetechDeliveryEngine\Application\Selector\ProductDeliveryOption;
use CetechDeliveryEngine\Application\Selector\ProductDeliveryOptionsBuilder;
use CetechDeliveryEngine\Application\Selector\ProductDeliverySelectionValidator;
use CetechDeliveryEngine\Core\Requirements;
use CetechDeliveryEngine\Domain\CustomerContext\CustomerCartContext;
use CetechDeliveryEngine\Domain\DeliveryOffer\DeliveryOfferRepositoryInterface;
use CetechDeliveryEngine\Integrations\Blocks\BlocksPublicPayload;
use CetechDeliveryEngine\Presentation\Frontend\CartCustomerContextEditorRenderer;
use CetechDeliveryEngine\Presentation\Frontend\CartExternalFormBuffer;

/**
 * Gate A follow-up 2.13 (lane L1): the "Change" panel of a cart line — the Classic cart editor's
 * Delivery method list and the Blocks line editor's option list (`available_options`).
 *
 * - Switch off (or on with no promise): byte-identical to the M2 output.
 * - Switch on with a promise: each Delivery alternative carries the exact PromiseDateRangeFormatter
 *   text, and the line's current choice reads exactly like the line itself.
 */
final class PromiseDatesChangePanelTest extends PromiseDatesSurfaceHarness {

	private const KEY          = 'abcd1234abcd1234';
	private const EXPRESS_ID   = 8;
	private const STANDARD_KEY = 'in_warehouse:delivery:7';
	private const EXPRESS_KEY  = 'in_warehouse:delivery:8';

	/** @var array<string, mixed> */
	private array $saved_products = [];

	protected function setUp(): void {
		parent::setUp();
		$this->saved_products                   = $GLOBALS['cetech_de_test_wc_products'] ?? [];
		$GLOBALS['cetech_de_test_wc_products']  = [
			PromiseDatesTestKit::PRODUCT_ID => new \WC_Product( [ 'id' => PromiseDatesTestKit::PRODUCT_ID, 'type' => 'simple', 'name' => 'Promise QA Lamp' ] ),
		];
		CartExternalFormBuffer::reset();
	}

	protected function tearDown(): void {
		$GLOBALS['cetech_de_test_wc_products'] = $this->saved_products;
		CartExternalFormBuffer::reset();
		parent::tearDown();
	}

	public function test_switch_off_is_byte_identical_to_the_m2_change_panel(): void {
		$this->promise_dates( 'never' );
		$classic_before = $this->classic_editor_html();
		$blocks_before  = $this->blocks_options();

		$provider = new FakePromiseDateProvider( PromiseDatesTestKit::window() );
		$this->promise_dates( 'off', $provider );

		self::assertSame( $classic_before, $this->classic_editor_html() );
		self::assertSame( $blocks_before, $this->blocks_options() );
		self::assertSame( [], $provider->calls, 'With the switch off no promise is asked for.' );

		self::assertSame( [ 'Standard Delivery', 'Express Delivery' ], $this->classic_option_texts( $classic_before ) );
		self::assertSame(
			[
				[ self::STANDARD_KEY, '3–6 business days', 'Estimated delivery: 3–6 business days' ],
				[ self::EXPRESS_KEY, '3–6 business days', 'Estimated delivery: 3–6 business days' ],
			],
			self::option_estimates( $blocks_before )
		);
	}

	public function test_switch_on_without_a_promise_keeps_the_m2_change_panel_byte_for_byte(): void {
		$this->promise_dates( 'never' );
		$classic_before = $this->classic_editor_html();
		$blocks_before  = $this->blocks_options();

		$provider = new FakePromiseDateProvider( null );
		$this->promise_dates( 'on', $provider );

		self::assertSame( $classic_before, $this->classic_editor_html() );
		self::assertSame( $blocks_before, $this->blocks_options() );
		self::assertNotSame( [], $provider->calls );
	}

	public function test_a_failing_provider_keeps_the_m2_change_panel_and_leaks_nothing(): void {
		$this->promise_dates( 'never' );
		$classic_before = $this->classic_editor_html();
		$blocks_before  = $this->blocks_options();

		$this->promise_dates( 'on', new FakePromiseDateProvider( PromiseDatesTestKit::window(), true ) );
		$classic = $this->classic_editor_html();

		self::assertSame( $classic_before, $classic );
		self::assertSame( $blocks_before, $this->blocks_options() );
		self::assertStringNotContainsString( 'PRIVATE', $classic . wp_json_encode( $blocks_before ) );
	}

	public function test_switch_on_each_alternative_shows_its_own_exact_promise_text(): void {
		$this->promise_dates( 'on', $this->per_offer_provider( PromiseDatesTestKit::window(), PromiseDatesTestKit::one_day() ) );

		self::assertSame(
			[
				'Standard Delivery — ' . PromiseDatesTestKit::WINDOW_TEXT,
				'Express Delivery — ' . PromiseDatesTestKit::ONE_DAY_TEXT,
			],
			$this->classic_option_texts( $this->classic_editor_html() )
		);
		self::assertSame(
			[
				[ self::STANDARD_KEY, PromiseDatesTestKit::WINDOW_TEXT, PromiseDatesTestKit::WINDOW_TEXT ],
				[ self::EXPRESS_KEY, PromiseDatesTestKit::ONE_DAY_TEXT, PromiseDatesTestKit::ONE_DAY_TEXT ],
			],
			self::option_estimates( $this->blocks_options() ),
			'The Blocks option list carries the formatter text with no "Estimated delivery:" prefix.'
		);
	}

	public function test_an_alternative_without_a_promise_keeps_its_m2_text_beside_one_with_a_promise(): void {
		$this->promise_dates( 'on', $this->per_offer_provider( PromiseDatesTestKit::window(), null ) );

		self::assertSame(
			[ 'Standard Delivery — ' . PromiseDatesTestKit::WINDOW_TEXT, 'Express Delivery' ],
			$this->classic_option_texts( $this->classic_editor_html() )
		);
		self::assertSame(
			[
				[ self::STANDARD_KEY, PromiseDatesTestKit::WINDOW_TEXT, PromiseDatesTestKit::WINDOW_TEXT ],
				[ self::EXPRESS_KEY, '3–6 business days', 'Estimated delivery: 3–6 business days' ],
			],
			self::option_estimates( $this->blocks_options() )
		);
	}

	public function test_the_current_choice_reads_exactly_like_the_line_and_every_other_surface(): void {
		$provider = $this->per_offer_provider( PromiseDatesTestKit::window(), PromiseDatesTestKit::one_day() );
		$this->promise_dates( 'on', $provider, [ PromiseDatesTestKit::GROUP_ID => PromiseDatesTestKit::window() ] );

		$payload = BlocksPublicPayload::cart_item( PromiseDatesTestKit::cart_item(), $this->capture(), null, self::KEY, '₵30.00' );
		$current = array_values( array_filter( $payload['available_options'], static fn ( array $o ): bool => true === $o['selected'] ) );
		$classic = $this->classic_option_texts( $this->classic_editor_html() );

		self::assertCount( 1, $current );
		self::assertSame( self::STANDARD_KEY, $current[0]['display_key'] );
		self::assertSame( $payload['estimate_text'], $current[0]['estimate_text'], 'Blocks: the current choice in the list equals the line.' );
		self::assertSame( 'Standard Delivery — ' . $payload['estimate_text'], $classic[0] );

		$texts = array_unique( array_merge( array_values( $this->every_surface() ), [ $current[0]['estimate_text'], substr( $classic[0], strlen( 'Standard Delivery — ' ) ) ] ) );
		self::assertSame( [ PromiseDatesTestKit::WINDOW_TEXT ], array_values( $texts ) );
	}

	public function test_the_provider_is_asked_once_per_alternative_even_with_the_line_on_the_same_page(): void {
		$provider = $this->per_offer_provider( PromiseDatesTestKit::window(), PromiseDatesTestKit::one_day() );
		$this->promise_dates( 'on', $provider );

		BlocksPublicPayload::cart_item( PromiseDatesTestKit::cart_item(), $this->capture(), null, self::KEY, '₵30.00' );
		$this->classic_editor_html();
		$this->classic_editor_html();

		self::assertSame( [ PromiseDatesTestKit::OFFER_ID, self::EXPRESS_ID ], array_map( static fn ( PromiseDateRequest $r ): ?int => $r->delivery_offer_id, $provider->calls ) );
		foreach ( $provider->calls as $request ) {
			self::assertSame( 3, $request->destination_zone_id, 'The line\'s own committed destination decides the Delivery Area.' );
			self::assertSame( 5, $request->logistics_profile_id, 'Same fulfilment availability, same rule, same profile.' );
			self::assertSame( PromiseDatesTestKit::PRODUCT_ID, $request->product_id );
		}
	}

	public function test_store_pickup_alternative_keeps_its_m2_label_with_the_switch_on(): void {
		$provider = new FakePromiseDateProvider( PromiseDatesTestKit::window() );
		$this->promise_dates( 'on', $provider );
		$pickup = new ProductDeliveryOption( 'in_warehouse:store_pickup:4', 'in_warehouse', 'In warehouse', 'store_pickup', 'Store pickup', null, '', null, 'Ready in 2 hours', true, null, ProductDeliveryOption::CONTRACT_VERSION, false, 'Main showroom', null, null, 4 );

		$html = $this->render_editor_with( [ PromiseDatesSurfaceHarness::delivery_card(), $pickup ] );

		self::assertSame( [ 'Standard Delivery — ' . PromiseDatesTestKit::WINDOW_TEXT, 'Main showroom' ], $this->classic_option_texts( $html ) );
		self::assertCount( 1, $provider->calls, 'Pickup is never asked.' );
	}

	public function test_a_single_option_panel_shows_the_promise_in_its_method_summary(): void {
		$this->promise_dates( 'never' );
		$m2 = $this->render_editor_with( [ PromiseDatesSurfaceHarness::delivery_card() ] );
		$this->promise_dates( 'on', new FakePromiseDateProvider( PromiseDatesTestKit::window() ) );
		$on = $this->render_editor_with( [ PromiseDatesSurfaceHarness::delivery_card() ] );

		self::assertSame( 'Standard Delivery', self::between( $m2, '<p class="cetech-de-cart-context__method-summary">', '</p>' ) );
		self::assertSame( 'Standard Delivery — ' . PromiseDatesTestKit::WINDOW_TEXT, self::between( $on, '<p class="cetech-de-cart-context__method-summary">', '</p>' ) );
	}

	public function test_a_line_needing_reselection_asks_nothing_for_its_alternatives(): void {
		$provider = new FakePromiseDateProvider( PromiseDatesTestKit::window() );
		$this->promise_dates( 'on', $provider );
		$item = PromiseDatesTestKit::cart_item();
		$item[ CartDeliverySelectionCapture::CART_NEEDS_RESELECTION_KEY ] = true;

		self::assertSame( [], BlocksPublicPayload::cart_item( $item, $this->capture(), null, self::KEY )['available_options'] );
		self::assertNull( \CetechDeliveryEngine\Application\PromiseDates\PromiseDateSurfaces::text_for_cart_alternative( $item, PromiseDatesSurfaceHarness::delivery_card() ) );
		self::assertSame( [], $provider->calls );
	}

	/** @dataProvider states_of_today */
	public function test_the_list_leaves_out_an_option_that_is_over_for_today( ?bool $standard, ?bool $express, array $expected ): void {
		$this->promise_dates( 'never' );
		PromiseDateSurfaces::install_closed_today( static fn ( array $item, ?ProductDeliveryOption $option = null ): ?bool => self::EXPRESS_ID === $option?->delivery_offer_id ? $express : $standard );

		try {
			$html   = $this->classic_editor_html();
			$blocks = array_column( $this->blocks_options(), 'display_key' );
		} finally {
			PromiseDateSurfaces::install_closed_today( null );
		}

		self::assertSame( $expected, $blocks );
		foreach ( [ self::STANDARD_KEY, self::EXPRESS_KEY ] as $key ) {
			self::assertSame( in_array( $key, $expected, true ), str_contains( $html, 'value="' . $key . '"' ), $key );
		}
	}

	/** @return array<string, array{?bool, ?bool, list<string>}> The line has Standard Delivery. */
	public static function states_of_today(): array {
		$both = [ self::STANDARD_KEY, self::EXPRESS_KEY ];

		return [
			'both are open'                                => [ false, false, $both ],
			'the other one is over'                        => [ false, true, [ self::STANDARD_KEY ] ],
			'the chosen one is over and stays'             => [ true, false, $both ],
			'both are over, so an order is still possible' => [ true, true, $both ],
			'the other one has no price for the place'     => [ false, null, $both ],
			'none has a closing rule'                      => [ null, null, $both ],
		];
	}

	public function test_store_pickup_does_not_count_as_another_open_delivery(): void {
		$pickup  = new ProductDeliveryOption( 'in_warehouse:store_pickup:4', 'in_warehouse', 'In warehouse', 'store_pickup', 'Store pickup', null, '', null, 'Ready in 2 hours', true, null, ProductDeliveryOption::CONTRACT_VERSION, false, 'Main showroom', null, null, 4 );
		$options = [ PromiseDatesSurfaceHarness::delivery_card(), $pickup ];
		PromiseDateSurfaces::install_closed_today( static fn (): bool => true );

		try {
			self::assertSame( $options, PromiseDateSurfaces::open_for_cart_line( PromiseDatesTestKit::cart_item(), $options ) );
		} finally {
			PromiseDateSurfaces::install_closed_today( null );
		}
	}

	public function test_a_failing_check_keeps_the_whole_list(): void {
		$options = [ PromiseDatesSurfaceHarness::delivery_card(), PromiseDatesSurfaceHarness::delivery_card() ];
		PromiseDateSurfaces::install_closed_today( static fn (): bool => throw new \RuntimeException( 'PRIVATE' ) );

		try {
			self::assertSame( $options, PromiseDateSurfaces::open_for_cart_line( PromiseDatesTestKit::cart_item(), $options ) );
		} finally {
			PromiseDateSurfaces::install_closed_today( null );
		}
	}

	/**
	 * The Classic cart editor block for the standard cart line, through its real assessment path.
	 */
	private function classic_editor_html(): string {
		CartExternalFormBuffer::reset();

		return ( new CartCustomerContextEditorRenderer( $this->flags, new Requirements(), $this->capture() ) )->render_block( self::KEY, PromiseDatesTestKit::cart_item() );
	}

	/**
	 * @param list<ProductDeliveryOption> $options
	 */
	private function render_editor_with( array $options ): string {
		CartExternalFormBuffer::reset();
		$item     = PromiseDatesTestKit::cart_item();
		$renderer = new CartCustomerContextEditorRenderer( $this->flags, new Requirements(), ( new \ReflectionClass( CartDeliverySelectionCapture::class ) )->newInstanceWithoutConstructor() );

		return $renderer->render_editor( self::KEY, $item, CustomerCartContext::fromCartItem( $item ), (array) $item[ CartDeliverySelectionCapture::CART_SELECTION_KEY ], $options );
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function blocks_options(): array {
		return BlocksPublicPayload::cart_item( PromiseDatesTestKit::cart_item(), $this->capture(), null, self::KEY, '₵30.00' )['available_options'];
	}

	/**
	 * @return list<string>
	 */
	private function classic_option_texts( string $html ): array {
		preg_match_all( '/<option value="[^"]*" data-cetech-de-choice="[^"]*"(?: selected="selected")?>([^<]*)<\/option>/', $html, $matches );

		return array_map( static fn ( string $text ): string => html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ), $matches[1] );
	}

	/**
	 * @param list<array<string, mixed>> $options
	 *
	 * @return list<array{0: mixed, 1: mixed, 2: mixed}>
	 */
	private static function option_estimates( array $options ): array {
		return array_map( static fn ( array $o ): array => [ $o['display_key'], $o['estimate_text'], $o['estimate_line'] ], $options );
	}

	/**
	 * Standard Delivery (offer 7) and Express Delivery (offer 8) for the same fulfilment
	 * availability, both with the M2 text of the harness rule, through the real capture and builder.
	 */
	private function capture(): CartDeliverySelectionCapture {
		$rule       = new ResolvedProductDeliveryRule( 11, 'product', PromiseDatesTestKit::PRODUCT_ID, null, 1, 'in_warehouse', 'delivery', [ PromiseDatesTestKit::OFFER_ID, self::EXPRESS_ID ], 5, null, null, 1, null, PromiseDatesTestKit::M2_TEXT );
		$resolution = new ProductRuleResolutionResult( true, null, 'product', PromiseDatesTestKit::PRODUCT_ID, null, [], '', [], [ 'in_warehouse' => $rule ], [], [], [], null );
		$source     = $this->createMock( ProductDeliveryConfigurationSourceInterface::class );
		$source->method( 'resolve' )->willReturn( new ProductDeliveryRuntimeResolution( $resolution, RuntimeConfigurationSource::LEGACY ) );

		$offers = $this->createMock( DeliveryOfferRepositoryInterface::class );
		$offers->method( 'findById' )->willReturnCallback(
			static fn ( int $id ): ?array => match ( $id ) {
				PromiseDatesTestKit::OFFER_ID => [ 'id' => $id, 'status' => 'active', 'route' => 'local_delivery', 'public_label' => 'Standard Delivery' ],
				self::EXPRESS_ID              => [ 'id' => $id, 'status' => 'active', 'route' => 'local_delivery', 'public_label' => 'Express Delivery' ],
				default                       => null,
			}
		);

		return new CartDeliverySelectionCapture(
			$this->flags,
			new Requirements(),
			$source,
			new ProductDeliveryOptionsBuilder( $offers ),
			( new \ReflectionClass( ProductDeliverySelectionValidator::class ) )->newInstanceWithoutConstructor()
		);
	}

	/**
	 * One promise per Delivery Option (null: no promise for that option); records every call.
	 */
	private function per_offer_provider( ?PromiseDisplay $standard, ?PromiseDisplay $express ): PromiseDateProvider {
		return new class( $standard, $express ) implements PromiseDateProvider {

			/** @var list<PromiseDateRequest> */
			public array $calls = [];

			public function __construct( private ?PromiseDisplay $standard, private ?PromiseDisplay $express ) {
			}

			public function promise_for( PromiseDateRequest $request ): ?PromiseDisplay {
				$this->calls[] = $request;

				return 8 === $request->delivery_offer_id ? $this->express : $this->standard;
			}
		};
	}
}
