<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\PromiseDates;

use CetechDeliveryEngine\Application\PromiseDates\PromiseDateRequest;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateSurfaces;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDisplay;
use CetechDeliveryEngine\Application\Selector\DeliveryEstimatePrecedence;
use PHPUnit\Framework\TestCase;

/**
 * PromiseSurfaceTexts: the one source of promise text for every customer surface.
 */
final class PromiseSurfaceTextsTest extends TestCase {

	protected function tearDown(): void {
		PromiseDatesTestKit::reset();
		parent::tearDown();
	}

	public function test_a_promise_is_the_exact_formatter_text_and_is_remembered_as_promise_text(): void {
		$texts = PromiseDatesTestKit::texts();
		$text  = $texts->text_for_cart_item( PromiseDatesTestKit::cart_item() );

		self::assertSame( PromiseDatesTestKit::WINDOW_TEXT, $text );
		self::assertSame( PromiseDatesTestKit::formatter()->format( PromiseDatesTestKit::window() ), $text );
		self::assertTrue( $texts->is_promise_text( PromiseDatesTestKit::WINDOW_TEXT ) );
		self::assertFalse( $texts->is_promise_text( '3–6 business days' ) );
	}

	public function test_one_day_window_uses_the_single_day_wording(): void {
		$texts = PromiseDatesTestKit::texts( new FakePromiseDateProvider( PromiseDatesTestKit::one_day() ) );

		self::assertSame( PromiseDatesTestKit::ONE_DAY_TEXT, $texts->text_for_cart_item( PromiseDatesTestKit::cart_item() ) );
	}

	public function test_the_provider_is_asked_once_per_distinct_request_per_page_request(): void {
		$provider = new FakePromiseDateProvider( PromiseDatesTestKit::window() );
		$texts    = PromiseDatesTestKit::texts( $provider );

		for ( $i = 0; $i < 5; $i++ ) {
			$texts->text_for_cart_item( PromiseDatesTestKit::cart_item() );
		}
		self::assertCount( 1, $provider->calls );

		$texts->text_for_cart_item( PromiseDatesTestKit::cart_item( 'delivery', 1, 8 ) );
		$texts->text_for_cart_item( PromiseDatesTestKit::cart_item( 'delivery', 1, 8 ) );
		self::assertCount( 2, $provider->calls, 'A second Delivery Option is a second request, asked once.' );
	}

	public function test_no_promise_means_no_text_so_the_surface_keeps_the_m2_text(): void {
		$provider = new FakePromiseDateProvider( null );
		$texts    = PromiseDatesTestKit::texts( $provider );

		self::assertNull( $texts->text_for_cart_item( PromiseDatesTestKit::cart_item() ) );
		self::assertSame( PromiseDatesTestKit::M2_TEXT, DeliveryEstimatePrecedence::with_promise( null, PromiseDatesTestKit::M2_TEXT ) );
		self::assertCount( 1, $provider->calls );
	}

	public function test_a_failing_provider_never_reaches_the_customer(): void {
		$texts = PromiseDatesTestKit::texts( new FakePromiseDateProvider( PromiseDatesTestKit::window(), true ) );

		self::assertNull( $texts->text_for_cart_item( PromiseDatesTestKit::cart_item() ) );
	}

	public function test_store_pickup_is_never_asked_and_keeps_its_readiness_text(): void {
		$provider = new FakePromiseDateProvider( PromiseDatesTestKit::window() );
		$texts    = PromiseDatesTestKit::texts( $provider );

		self::assertNull( $texts->text_for_cart_item( PromiseDatesTestKit::cart_item( 'store_pickup' ) ) );
		self::assertNull(
			$texts->promise_for(
				new PromiseDateRequest( 10, 0, PromiseDateRequest::CHOICE_STORE_PICKUP, null, null, null, 'in_store', PromiseDatesTestKit::clock() )
			)
		);
		self::assertSame( [], $provider->calls );
	}

	public function test_switch_off_asks_nothing_and_returns_nothing(): void {
		$provider = new FakePromiseDateProvider( PromiseDatesTestKit::window() );
		$frozen   = [ PromiseDatesTestKit::GROUP_ID => PromiseDatesTestKit::window() ];
		$texts    = PromiseDatesTestKit::texts( $provider, $frozen, false );

		self::assertFalse( $texts->enabled() );
		self::assertNull( $texts->text_for_cart_item( PromiseDatesTestKit::cart_item() ) );
		self::assertNull( $texts->frozen_text( 501, PromiseDatesTestKit::GROUP_ID, 'delivery' ) );
		self::assertNull( $texts->text_for_cart_alternative( PromiseDatesTestKit::cart_item(), PromiseDatesSurfaceHarness::delivery_card() ) );
		self::assertSame( [], $provider->calls );

		PromiseDateSurfaces::install( $texts );
		self::assertNull( PromiseDateSurfaces::current(), 'A switched-off texts instance is never served.' );
	}

	public function test_frozen_order_promise_is_read_by_group_and_never_recomputed(): void {
		$provider = new FakePromiseDateProvider( PromiseDatesTestKit::one_day() );
		$frozen   = new FakeFrozenOrderPromiseReader( [ PromiseDatesTestKit::GROUP_ID => PromiseDatesTestKit::window() ] );
		$texts    = new \CetechDeliveryEngine\Application\PromiseDates\PromiseSurfaceTexts(
			static fn (): bool => true,
			$provider,
			PromiseDatesTestKit::formatter(),
			$frozen,
			PromiseDatesTestKit::requests()
		);

		self::assertSame( PromiseDatesTestKit::WINDOW_TEXT, $texts->frozen_text( 501, PromiseDatesTestKit::GROUP_ID, 'delivery' ) );
		self::assertSame( PromiseDatesTestKit::WINDOW_TEXT, $texts->frozen_text( 501, PromiseDatesTestKit::GROUP_ID, 'delivery' ) );
		self::assertNull( $texts->frozen_text( 501, 'in_warehouse|delivery|9', 'delivery' ), 'Another group has no frozen promise.' );
		self::assertNull( $texts->frozen_text( 501, PromiseDatesTestKit::GROUP_ID, 'store_pickup' ) );
		self::assertNull( $texts->frozen_text( 501, null, 'delivery' ) );
		self::assertSame( [ 501 ], $frozen->orders, 'The frozen promise is read once per order.' );
		self::assertSame( [], $provider->calls, 'A placed order never asks the current rules.' );
	}

	public function test_frozen_group_matches_across_the_runtime_reselect_suffix_only(): void {
		$suffixed = PromiseDatesTestKit::GROUP_ID . '|reselect';

		$frozen_suffixed = PromiseDatesTestKit::texts( null, [ $suffixed => PromiseDatesTestKit::window() ] );
		self::assertSame( PromiseDatesTestKit::WINDOW_TEXT, $frozen_suffixed->frozen_text( 501, PromiseDatesTestKit::GROUP_ID, 'delivery' ) );

		$line_suffixed = PromiseDatesTestKit::texts( null, [ PromiseDatesTestKit::GROUP_ID => PromiseDatesTestKit::window() ] );
		self::assertSame( PromiseDatesTestKit::WINDOW_TEXT, $line_suffixed->frozen_text( 501, $suffixed, 'delivery' ) );

		$other_destination = PromiseDatesTestKit::texts( null, [ PromiseDatesTestKit::GROUP_ID . '|d1' => PromiseDatesTestKit::window() ] );
		self::assertNull( $other_destination->frozen_text( 501, PromiseDatesTestKit::GROUP_ID . '|d2', 'delivery' ) );
		self::assertNull( $other_destination->frozen_text( 501, 'in_store|store_pickup|pickup', 'delivery' ), 'A pickup group never shows a date.' );
	}

	public function test_unreadable_frozen_values_are_ignored(): void {
		$texts = PromiseDatesTestKit::texts( null, [ PromiseDatesTestKit::GROUP_ID => 'not a promise' ] ); // @phpstan-ignore-line

		self::assertNull( $texts->frozen_text( 501, PromiseDatesTestKit::GROUP_ID, 'delivery' ) );
	}

	public function test_promise_precedence_wins_only_when_there_is_a_promise(): void {
		self::assertSame( PromiseDatesTestKit::WINDOW_TEXT, DeliveryEstimatePrecedence::with_promise( PromiseDatesTestKit::WINDOW_TEXT, '3 days' ) );
		self::assertSame( '3 days', DeliveryEstimatePrecedence::with_promise( '  ', '3 days' ) );
		self::assertNull( DeliveryEstimatePrecedence::with_promise( null, null ) );
	}

	public function test_surfaces_resolve_a_lazy_install_once(): void {
		$built = 0;
		PromiseDateSurfaces::install(
			static function () use ( &$built ) {
				++$built;

				return PromiseDatesTestKit::texts();
			}
		);

		self::assertSame( 0, $built );
		self::assertNotNull( PromiseDateSurfaces::current() );
		self::assertSame( PromiseDateSurfaces::current(), PromiseDateSurfaces::current() );
		self::assertSame( 1, $built );
	}

	public function test_promise_display_from_the_fake_is_a_real_contract_value(): void {
		self::assertInstanceOf( PromiseDisplay::class, PromiseDatesTestKit::window() );
		self::assertSame( [ 'format' => 1, 'from' => '2026-12-01', 'to' => '2026-12-03', 'timezone' => 'Africa/Accra', 'rule' => 'test-rule:v1' ], PromiseDatesTestKit::window()->to_array() );
	}
}
