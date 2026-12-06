<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\PromiseDates;

use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionCapture;
use CetechDeliveryEngine\Application\ProductRule\ProductRuleResolutionResult;
use CetechDeliveryEngine\Application\ProductRule\ResolvedProductDeliveryRule;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateRequest;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateRequestFactory;
use CetechDeliveryEngine\Application\Selector\ProductDeliveryOption;
use PHPUnit\Framework\TestCase;

/**
 * Requests are built on the server from facts the plugin holds, never from browser dates.
 */
final class PromiseDateRequestFactoryTest extends TestCase {

	public function test_product_page_option_request_carries_the_server_facts(): void {
		$request = PromiseDatesTestKit::requests( 3 )->for_product_option( $this->delivery_option(), $this->resolution( 'product', PromiseDatesTestKit::PRODUCT_ID ), PromiseDatesTestKit::clock() );

		self::assertInstanceOf( PromiseDateRequest::class, $request );
		self::assertSame( PromiseDatesTestKit::PRODUCT_ID, $request->product_id );
		self::assertSame( 0, $request->variation_id );
		self::assertSame( 'delivery', $request->fulfilment_choice );
		self::assertSame( PromiseDatesTestKit::OFFER_ID, $request->delivery_offer_id );
		self::assertSame( 3, $request->destination_zone_id );
		self::assertSame( 5, $request->logistics_profile_id );
		self::assertSame( 'in_warehouse', $request->fulfilment_availability );
		self::assertSame( 3, $request->quantity );
		self::assertSame( PromiseDatesTestKit::NOW, $request->at->format( 'Y-m-d H:i:s' ) );
	}

	public function test_variation_request_uses_the_parent_product_and_the_variation(): void {
		$request = PromiseDatesTestKit::requests()->for_product_option( $this->delivery_option(), $this->resolution( 'variation', 39710 ), PromiseDatesTestKit::clock() );

		self::assertNotNull( $request );
		self::assertSame( PromiseDatesTestKit::PRODUCT_ID, $request->product_id );
		self::assertSame( 39710, $request->variation_id );
	}

	public function test_unknown_location_leaves_the_area_unknown_instead_of_guessing(): void {
		$factory = new PromiseDateRequestFactory( static fn (): ?int => 3, static fn (): ?array => null, static fn (): ?array => null, null, static fn (): int => 1 );
		$request = $factory->for_product_option( $this->delivery_option(), $this->resolution( 'product', PromiseDatesTestKit::PRODUCT_ID ), PromiseDatesTestKit::clock() );

		self::assertNotNull( $request );
		self::assertNull( $request->destination_zone_id );
	}

	public function test_pickup_unavailable_offerless_or_unknown_target_build_no_request(): void {
		$factory = PromiseDatesTestKit::requests();
		$product = $this->resolution( 'product', PromiseDatesTestKit::PRODUCT_ID );

		self::assertNull( $factory->for_product_option( $this->pickup_option(), $product, PromiseDatesTestKit::clock() ) );
		self::assertNull( $factory->for_product_option( $this->delivery_option( null ), $product, PromiseDatesTestKit::clock() ) );
		self::assertNull( $factory->for_product_option( $this->delivery_option(), $this->resolution( 'category', 3 ), PromiseDatesTestKit::clock() ) );
		$orphan = new PromiseDateRequestFactory( null, null, null, static fn (): int => 0 );
		self::assertNull( $orphan->for_product_option( $this->delivery_option(), $this->resolution( 'variation', 39710 ), PromiseDatesTestKit::clock() ) );
	}

	public function test_cart_line_request_uses_the_captured_intent_and_the_line_destination(): void {
		$request = PromiseDatesTestKit::requests()->for_cart_item( PromiseDatesTestKit::cart_item( 'delivery', 2 ), PromiseDatesTestKit::clock() );

		self::assertNotNull( $request );
		self::assertSame( PromiseDatesTestKit::PRODUCT_ID, $request->product_id );
		self::assertSame( PromiseDatesTestKit::OFFER_ID, $request->delivery_offer_id );
		self::assertSame( 3, $request->destination_zone_id );
		self::assertSame( 5, $request->logistics_profile_id );
		self::assertSame( 'in_warehouse', $request->fulfilment_availability );
		self::assertSame( 2, $request->quantity );
	}

	public function test_cart_line_without_a_destination_falls_back_to_the_checkout_destination(): void {
		$item = PromiseDatesTestKit::cart_item();
		unset( $item[ \CetechDeliveryEngine\Domain\CustomerContext\CustomerCartContext::CART_KEY ] );
		$asked   = [];
		$factory = new PromiseDateRequestFactory(
			static function ( array $destination ) use ( &$asked ): ?int {
				$asked[] = $destination['country'];

				return 9;
			},
			null,
			static fn (): ?array => [ 'country' => 'GH', 'state' => 'AH', 'city' => 'Kumasi', 'postcode' => '' ]
		);

		self::assertSame( 9, $factory->for_cart_item( $item, PromiseDatesTestKit::clock() )?->destination_zone_id );
		self::assertSame( 9, $factory->for_cart_item( $item, PromiseDatesTestKit::clock() )?->destination_zone_id );
		self::assertSame( [ 'GH' ], $asked, 'The Delivery Area of one destination is matched once per request.' );
	}

	public function test_pickup_reselection_or_uncaptured_cart_lines_build_no_request(): void {
		$factory = PromiseDatesTestKit::requests();
		$stale   = PromiseDatesTestKit::cart_item();
		$stale[ CartDeliverySelectionCapture::CART_NEEDS_RESELECTION_KEY ] = true;
		$bare    = PromiseDatesTestKit::cart_item();
		unset( $bare[ CartDeliverySelectionCapture::CART_SELECTION_KEY ] );

		self::assertNull( $factory->for_cart_item( PromiseDatesTestKit::cart_item( 'store_pickup' ), PromiseDatesTestKit::clock() ) );
		self::assertNull( $factory->for_cart_item( $stale, PromiseDatesTestKit::clock() ) );
		self::assertNull( $factory->for_cart_item( $bare, PromiseDatesTestKit::clock() ) );
	}

	public function test_change_panel_alternative_uses_the_line_facts_and_its_own_offer(): void {
		$factory = PromiseDatesTestKit::requests();
		$item    = PromiseDatesTestKit::cart_item( 'delivery', 2 );
		$request = $factory->for_cart_alternative( $item, $this->delivery_option( 8 ), PromiseDatesTestKit::clock() );

		self::assertNotNull( $request );
		self::assertSame( PromiseDatesTestKit::PRODUCT_ID, $request->product_id );
		self::assertSame( 0, $request->variation_id );
		self::assertSame( 8, $request->delivery_offer_id );
		self::assertSame( 3, $request->destination_zone_id );
		self::assertSame( 5, $request->logistics_profile_id, 'Same fulfilment availability: the line\'s profile.' );
		self::assertSame( 'in_warehouse', $request->fulfilment_availability );
		self::assertSame( 2, $request->quantity );

		self::assertEquals( $factory->for_cart_item( $item, PromiseDatesTestKit::clock() ), $factory->for_cart_alternative( $item, $this->delivery_option(), PromiseDatesTestKit::clock() ), 'The current choice is the line\'s own request.' );
	}

	public function test_change_panel_alternative_of_another_availability_does_not_borrow_the_line_profile(): void {
		$other   = new ProductDeliveryOption( 'pre_order:delivery:9', 'pre_order', 'Pre-order', 'delivery', 'Delivery', 9, 'Standard Delivery', null, '3–6 business days', true, null );
		$request = PromiseDatesTestKit::requests()->for_cart_alternative( PromiseDatesTestKit::cart_item(), $other, PromiseDatesTestKit::clock() );

		self::assertNotNull( $request );
		self::assertNull( $request->logistics_profile_id );
		self::assertSame( 'pre_order', $request->fulfilment_availability );
	}

	public function test_change_panel_pickup_unavailable_offerless_or_stale_alternatives_build_no_request(): void {
		$factory     = PromiseDatesTestKit::requests();
		$stale       = PromiseDatesTestKit::cart_item();
		$stale[ CartDeliverySelectionCapture::CART_NEEDS_RESELECTION_KEY ] = true;
		$bare        = PromiseDatesTestKit::cart_item();
		unset( $bare[ CartDeliverySelectionCapture::CART_SELECTION_KEY ] );
		$unavailable = new ProductDeliveryOption( 'in_warehouse:delivery:8', 'in_warehouse', 'In warehouse', 'delivery', 'Delivery', 8, 'Express Delivery', null, '1 business day', false, 'not_available' );
		$at          = PromiseDatesTestKit::clock();

		self::assertNull( $factory->for_cart_alternative( PromiseDatesTestKit::cart_item(), $this->pickup_option(), $at ) );
		self::assertNull( $factory->for_cart_alternative( PromiseDatesTestKit::cart_item(), $unavailable, $at ) );
		self::assertNull( $factory->for_cart_alternative( PromiseDatesTestKit::cart_item(), $this->delivery_option( null ), $at ) );
		self::assertNull( $factory->for_cart_alternative( $stale, $this->delivery_option(), $at ) );
		self::assertNull( $factory->for_cart_alternative( $bare, $this->delivery_option(), $at ) );
		self::assertNotNull( $factory->for_cart_alternative( PromiseDatesTestKit::cart_item( 'store_pickup' ), $this->delivery_option(), $at ), 'A pickup line may still be offered a Delivery alternative.' );
	}

	public function test_browser_posted_dates_are_not_an_input(): void {
		$_REQUEST['delivery_date'] = '2026-12-01';
		$_REQUEST['promise_from']  = '2026-12-01';
		try {
			$request = PromiseDatesTestKit::requests()->for_cart_item( PromiseDatesTestKit::cart_item(), PromiseDatesTestKit::clock() );
		} finally {
			unset( $_REQUEST['delivery_date'], $_REQUEST['promise_from'] );
		}

		self::assertNotNull( $request );
		self::assertSame( PromiseDatesTestKit::NOW, $request->at->format( 'Y-m-d H:i:s' ) );
		self::assertSame(
			[ 'product_id', 'variation_id', 'fulfilment_choice', 'delivery_offer_id', 'destination_zone_id', 'logistics_profile_id', 'fulfilment_availability', 'at', 'quantity' ],
			array_keys( get_object_vars( $request ) )
		);
	}

	private function delivery_option( ?int $offer_id = PromiseDatesTestKit::OFFER_ID ): ProductDeliveryOption {
		return new ProductDeliveryOption( 'in_warehouse:delivery:' . (string) $offer_id, 'in_warehouse', 'In warehouse', 'delivery', 'Delivery', $offer_id, 'Standard Delivery', null, '3–6 business days', true, null );
	}

	private function pickup_option(): ProductDeliveryOption {
		return new ProductDeliveryOption( 'in_warehouse:store_pickup:pickup', 'in_warehouse', 'In warehouse', 'store_pickup', 'Store pickup', null, 'Main showroom', null, 'Ready in 2 hours', true, null, pickup_location_id: 4 );
	}

	private function resolution( string $type, int $id ): ProductRuleResolutionResult {
		$rule = new ResolvedProductDeliveryRule( 11, $type, $id, null, 1, 'in_warehouse', 'delivery', [ PromiseDatesTestKit::OFFER_ID ], 5, null, null, 1 );

		return new ProductRuleResolutionResult( true, null, $type, $id, null, [], '', [], [ 'in_warehouse' => $rule ], [], [], [], null );
	}
}
