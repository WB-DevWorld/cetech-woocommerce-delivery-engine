<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\PromiseDates;

/**
 * DE-PROMISE on every customer surface (lane L1): for each surface,
 * - switch off: exactly what the surface prints without M3;
 * - switch on, no promise: the same M2 text;
 * - switch on, a promise: the exact PromiseDateRangeFormatter text;
 * and one cross-surface check that every surface prints the identical text for one promise.
 */
final class PromiseDatesCustomerSurfacesTest extends PromiseDatesSurfaceHarness {

	private const M2 = [
		'product page'           => '3–6 business days',
		'variation payload'      => 'Estimated delivery: 3–6 business days',
		'Classic cart line'      => '3–6 business days',
		'cart item data'         => '3–6 business days',
		'Classic checkout plan'  => '3–6 business days',
		'Blocks cart line'       => '3–6 business days',
		'Blocks summary line'    => '3–6 business days',
		'thank-you / My Account' => '3–6 business days',
		'email HTML'             => '3–6 business days',
		'email plain text'       => '3–6 business days',
	];

	public function test_switch_off_prints_exactly_what_every_surface_printed_before(): void {
		$this->promise_dates( 'never' );
		$before = $this->every_surface();

		$provider = new FakePromiseDateProvider( PromiseDatesTestKit::window() );
		$this->promise_dates( 'off', $provider, [ PromiseDatesTestKit::GROUP_ID => PromiseDatesTestKit::window() ] );
		$off = $this->every_surface();

		self::assertSame( self::M2, $before );
		self::assertSame( $before, $off );
		self::assertSame( [], $provider->calls, 'With the switch off no promise is asked for.' );
	}

	public function test_switch_on_without_a_promise_keeps_the_m2_text_on_every_surface(): void {
		$provider = new FakePromiseDateProvider( null );
		$this->promise_dates( 'on', $provider );

		self::assertSame( self::M2, $this->every_surface() );
		self::assertNotSame( [], $provider->calls );
	}

	public function test_a_failing_provider_keeps_the_m2_text_and_leaks_nothing(): void {
		$this->promise_dates( 'on', new FakePromiseDateProvider( PromiseDatesTestKit::window(), true ) );
		$surfaces = $this->every_surface();

		self::assertSame( self::M2, $surfaces );
		self::assertStringNotContainsString( 'PRIVATE', implode( ' ', $surfaces ) );
	}

	public function test_every_surface_prints_the_identical_formatter_text_for_one_promise(): void {
		$this->promise_dates( 'on', new FakePromiseDateProvider( PromiseDatesTestKit::window() ), [ PromiseDatesTestKit::GROUP_ID => PromiseDatesTestKit::window() ] );
		$surfaces = $this->every_surface();
		$expected = PromiseDatesTestKit::formatter()->format( PromiseDatesTestKit::window() );

		self::assertSame( PromiseDatesTestKit::WINDOW_TEXT, $expected );
		self::assertSame( array_fill_keys( array_keys( self::M2 ), $expected ), $surfaces );
		self::assertCount( 1, array_unique( $surfaces ) );
	}

	public function test_a_one_day_promise_reads_the_same_everywhere_too(): void {
		$this->promise_dates( 'on', new FakePromiseDateProvider( PromiseDatesTestKit::one_day() ), [ PromiseDatesTestKit::GROUP_ID => PromiseDatesTestKit::one_day() ] );

		self::assertSame( [ PromiseDatesTestKit::ONE_DAY_TEXT ], array_values( array_unique( $this->every_surface() ) ) );
	}

	public function test_placed_orders_show_only_the_frozen_promise_never_the_current_rules(): void {
		$provider = new FakePromiseDateProvider( PromiseDatesTestKit::one_day() );
		$this->promise_dates( 'on', $provider, [ PromiseDatesTestKit::GROUP_ID => PromiseDatesTestKit::window() ] );

		self::assertSame( PromiseDatesTestKit::WINDOW_TEXT, $this->order_view() );
		self::assertSame( PromiseDatesTestKit::WINDOW_TEXT, $this->email( false ) );
		self::assertSame( PromiseDatesTestKit::WINDOW_TEXT, $this->email( true ) );
		self::assertSame( [], $provider->calls, 'Order surfaces never ask the provider.' );
	}

	public function test_a_placed_order_without_a_frozen_promise_shows_its_snapshot_text(): void {
		$provider = new FakePromiseDateProvider( PromiseDatesTestKit::window() );
		$this->promise_dates( 'on', $provider, [ 'in_warehouse|delivery|99' => PromiseDatesTestKit::window() ] );

		self::assertSame( '3–6 business days', $this->order_view() );
		self::assertSame( '3–6 business days', $this->email( false ) );
		self::assertSame( '3–6 business days', $this->email( true ) );
		self::assertSame( [], $provider->calls );
	}

	public function test_product_page_asks_once_per_offer_and_marks_the_page_uncacheable_only_with_a_date(): void {
		$marks    = [];
		$provider = new FakePromiseDateProvider( PromiseDatesTestKit::window() );
		PromiseDatesTestKit::install( PromiseDatesTestKit::texts( $provider, [], true, null, $marks ) );

		$builder = $this->product_builder();
		$builder->buildFromResolution( $this->resolution() );
		$builder->buildFromResolution( $this->resolution() );
		self::assertCount( 1, $provider->calls );
		self::assertCount( 1, $marks );
		self::assertSame( 3, $provider->calls[0]->destination_zone_id );
		self::assertSame( 5, $provider->calls[0]->logistics_profile_id );

		$none  = [];
		PromiseDatesTestKit::install( PromiseDatesTestKit::texts( new FakePromiseDateProvider( null ), [], true, null, $none ) );
		$this->product_builder()->buildFromResolution( $this->resolution() );
		self::assertSame( [], $none, 'A page without a date stays cacheable.' );
	}

	public function test_product_page_option_keeps_its_identity_availability_and_default(): void {
		$this->promise_dates( 'never' );
		$before = $this->product_option();
		$this->promise_dates( 'on', new FakePromiseDateProvider( PromiseDatesTestKit::window() ) );
		$after = $this->product_option();

		$expected                  = $before->toArray();
		$expected['estimate_text'] = PromiseDatesTestKit::WINDOW_TEXT;
		self::assertSame( $expected, $after->toArray() );
	}

	public function test_store_pickup_keeps_its_readiness_text_with_the_switch_on(): void {
		$provider = new FakePromiseDateProvider( PromiseDatesTestKit::window() );
		$this->promise_dates( 'on', $provider );
		$item    = PromiseDatesTestKit::cart_item( 'store_pickup' );
		$payload = \CetechDeliveryEngine\Integrations\Blocks\BlocksPublicPayload::cart_item( $item, null, null, 'abcd1234abcd1234' );

		self::assertSame( 'Ready in 2 hours', $payload['estimate_text'] );
		self::assertSame( 'Ready in 2 hours', $payload['summary_meta'] );
		self::assertSame( 'Ready in 2 hours', \CetechDeliveryEngine\Presentation\Shared\CustomerStorefrontCopy::delivery_plan( [ 'k' => $item ] )[0]['lines'][0]['estimate'] );
		self::assertSame( [], $provider->calls );
	}

	public function test_the_cart_line_scope_only_touches_its_own_line_and_closes(): void {
		$this->promise_dates( 'on', new FakePromiseDateProvider( PromiseDatesTestKit::window() ) );
		$other = [ 'delivery_offer_public_label' => 'Express', 'estimate_text' => '1 business day' ];
		$copy  = \CetechDeliveryEngine\Presentation\Shared\CustomerStorefrontCopy::class;

		\CetechDeliveryEngine\Application\PromiseDates\PromiseDateSurfaces::enter_cart_line( PromiseDatesTestKit::cart_item() );
		self::assertSame( 'Express · 1 business day', $copy::selection_line( 'delivery', $other, '', '' ), 'Another summary in the scope is left alone.' );
		\CetechDeliveryEngine\Application\PromiseDates\PromiseDateSurfaces::leave_cart_line();

		$own = (array) \CetechDeliveryEngine\Application\Cart\CartDeliverySelectionSessionData::normalizeSummary( PromiseDatesTestKit::cart_item()[ \CetechDeliveryEngine\Application\Cart\CartDeliverySelectionCapture::CART_SUMMARY_KEY ] );
		self::assertSame( 'Standard Delivery · 3–6 business days', $copy::selection_line( 'delivery', $own, '', '' ), 'Outside the scope the stored text is printed.' );
	}

	public function test_promise_text_never_gets_an_estimated_delivery_prefix_but_m2_text_still_does(): void {
		$this->promise_dates( 'on', new FakePromiseDateProvider( PromiseDatesTestKit::window() ) );
		$labels = \CetechDeliveryEngine\Presentation\Shared\DeliveryPresentationLabels::class;

		self::assertSame( PromiseDatesTestKit::WINDOW_TEXT, $this->variation_payload() );
		self::assertSame( 'Estimated delivery: 3–6 business days', $labels::format_product_estimate_line( PromiseDatesTestKit::M2_TEXT, 'delivery' ) );
	}
}
